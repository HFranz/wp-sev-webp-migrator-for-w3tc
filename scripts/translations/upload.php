<?php
/**
 * composer translations:upload
 *
 * Prepares the edited PO files from <work_dir>/merged/ for import into
 * translate.wordpress.org and prints the manual import steps.
 *
 * There is no officially supported, automatable import API on
 * translate.wordpress.org (GlotPress only offers a logged-in web form), so
 * this command deliberately uploads nothing itself: no stored credentials,
 * no browser automation, no undocumented endpoints.
 *
 * Every file is validated first; if any file is invalid, nothing is prepared.
 * Prepared files contain only entries whose translation is new or differs
 * from the download in <work_dir>/original/ (unchanged ones would be skipped
 * by GlotPress anyway); files without such entries are left out. Obsolete and
 * untranslated entries are always dropped, fuzzy entries unless --with-fuzzy
 * is given (GlotPress imports those as fuzzy, i.e. needing review).
 *
 * Options:
 *   --with-fuzzy            Keep fuzzy entries in the prepared files.
 *
 * @package WporgScripts
 */

declare( strict_types=1 );

namespace WporgScripts\Translations;

require __DIR__ . '/lib.php';

/**
 * Splits a PO file written with --no-wrap (as GlotPress exports and our merge
 * produce) into its header block and its entries, keyed by msgctxt + msgid
 * (+ msgid_plural). Each entry keeps its complete original block and its
 * msgstr line(s) for comparison.
 *
 * @return array{0: string, 1: array<string, array{block: string, msgstr: string, fuzzy: bool}>}
 */
function po_entries( string $file ): array {
	$blocks  = preg_split( '/\R{2,}/', trim( (string) file_get_contents( $file ) ) );
	$header  = '';
	$entries = array();

	foreach ( (array) $blocks as $block ) {
		$block  = (string) $block;
		$key    = '';
		$msgstr = '';
		$fuzzy  = false;

		foreach ( explode( "\n", $block ) as $line ) {
			if ( preg_match( '/^(msgctxt|msgid|msgid_plural) (".*")$/', $line, $m ) ) {
				$key .= $m[1] . ' ' . $m[2] . "\n";
			} elseif ( preg_match( '/^msgstr(\[\d+\])? ".*"$/', $line ) ) {
				$msgstr .= $line . "\n";
			} elseif ( preg_match( '/^#,.*\bfuzzy\b/', $line ) ) {
				$fuzzy = true;
			}
		}

		if ( "msgid \"\"\n" === $key ) {
			$header = $block;
		} elseif ( '' !== $key ) {
			$entries[ $key ] = array(
				'block'  => $block,
				'msgstr' => $msgstr,
				'fuzzy'  => $fuzzy,
			);
		}
	}

	return array( $header, $entries );
}

/**
 * Whether an entry has a non-empty translation.
 *
 * @param array{msgstr: string} $entry Entry from po_entries().
 */
function is_translated( array $entry ): bool {
	return (bool) preg_match( '/^msgstr(\[\d+\])? ".+"$/m', $entry['msgstr'] );
}

$args       = parse_args( array_slice( $argv, 1 ) );
$config     = load_config( $args );
$with_fuzzy = isset( $args['with-fuzzy'] );
require_tools( array( 'msgattrib', 'msgfmt' ) );

$source   = $config['work_dir'] . '/merged';
$original = $config['work_dir'] . '/original';
$target   = $config['work_dir'] . '/upload';
$files    = po_files( $source );

// Never leave a stale upload/ from an earlier run around.
remove_dir( $target );

if ( empty( $files ) ) {
	fail( "Keine Dateien in {$source}. Zuerst: composer translations:download und composer translations:merge" );
}

// 1. Validate everything before preparing anything.
$invalid = array();

foreach ( $files as $file ) {
	$error = validate_po( $file );

	if ( null !== $error ) {
		$invalid[] = basename( $file ) . ":\n" . $error;
	}
}

if ( ! empty( $invalid ) ) {
	fail( "Ungültige PO-Dateien, es wurde nichts vorbereitet:\n\n" . implode( "\n\n", $invalid ) );
}

// 2. Prepare: only new or changed translations, without obsolete entries.
ensure_dir( $target );

$prepared = array();

foreach ( $files as $file ) {
	$parsed = parse_file_name( $file );

	if ( null === $parsed ) {
		warn( 'Übersprungen (unbekannter Dateiname): ' . basename( $file ) );
		continue;
	}

	[ $project, $locale ] = $parsed;
	$out                  = $target . '/' . basename( $file );
	$original_file        = $original . '/' . basename( $file );

	// Normalize first (drop obsolete "#~" entries, unwrap), so entries can be compared line by line.
	[ $code, $output ] = run( array( 'msgattrib', '--no-obsolete', '--no-wrap', '--force-po', '--output-file=' . $out, $file ) );

	if ( 0 !== $code ) {
		fail( "msgattrib fehlgeschlagen für {$project} {$locale}:\n{$output}" );
	}

	[ $header, $entries ] = po_entries( $out );
	$original_entries     = array();

	if ( is_file( $original_file ) ) {
		[ , $original_entries ] = po_entries( $original_file );
	} else {
		warn( "Kein Download zum Vergleich für {$project} {$locale}: alle Übersetzungen werden vorbereitet." );
	}

	$fuzzy   = 0;
	$unknown = 0;
	$changed = array();

	foreach ( $entries as $key => $entry ) {
		if ( ! is_translated( $entry ) ) {
			continue;
		}

		if ( $entry['fuzzy'] ) {
			++$fuzzy;

			if ( ! $with_fuzzy ) {
				continue;
			}
		}

		$before = $original_entries[ $key ] ?? null;

		if ( null !== $before && ! $before['fuzzy'] && $before['msgstr'] === $entry['msgstr'] ) {
			continue; // Unchanged.
		}

		if ( ! empty( $original_entries ) && null === $before ) {
			++$unknown;
		}

		$changed[] = $entry['block'];
	}

	if ( empty( $changed ) ) {
		unlink( $out );
		info( sprintf( '  – %-14s %-16s keine neuen oder geänderten Übersetzungen, übersprungen', $project, $locale ) );
		continue;
	}

	file_put_contents( $out, $header . "\n\n" . implode( "\n\n", $changed ) . "\n" );

	$error = validate_po( $out );

	if ( null !== $error ) {
		remove_dir( $target );
		fail( "Vorbereitete Datei ist ungültig ({$project} {$locale}), es wurde nichts vorbereitet:\n{$error}" );
	}

	$notes = array();

	if ( $fuzzy > 0 ) {
		$notes[] = $with_fuzzy ? "{$fuzzy} fuzzy (werden als fuzzy importiert)" : "{$fuzzy} fuzzy ausgelassen";
	}

	if ( $unknown > 0 ) {
		$notes[] = "{$unknown} davon noch nicht auf translate.wordpress.org (werden ignoriert, bis der String dort existiert)";
	}

	info( sprintf( '  ✓ %-14s %-16s %d neue/geänderte Übersetzungen%s', $project, $locale, count( $changed ), $notes ? ' – ' . implode( ', ', $notes ) : '' ) );
	$prepared[] = array( $project, $locale, $out );
}

if ( empty( $prepared ) ) {
	remove_dir( $target );
	info( 'Nichts zu importieren.' );
	exit( 0 );
}

// 3. Manual import steps.
info( '' );
info( "Vorbereitet in {$target}" );
info( '' );
info( 'Kein automatischer Upload: translate.wordpress.org bietet dafür keine offizielle Schnittstelle.' );
info( 'Import je Datei (angemeldet bei WordPress.org, mit Editor-Rechten für die Locale):' );
info( '' );

foreach ( $prepared as $i => [ $project, $locale, $out ] ) {
	info( sprintf( '%2d. %s', $i + 1, set_url( $config['slug'], $project, $locale, 'import-translations/' ) ) );
	info( '    Datei: ' . basename( $out ) );
}

info( '' );
info( 'Auf jeder Import-Seite: Datei auswählen, Format „Auto Detect“ oder „Portable Object Message Catalog“,' );
info( 'als Status „Current“ wählen (nur mit Freigaberechten verfügbar), „Import“ klicken und die Meldung prüfen.' );
info( 'Unveränderte Übersetzungen werden übersprungen, nicht enthaltene bleiben unverändert – der Import löscht nichts.' );
