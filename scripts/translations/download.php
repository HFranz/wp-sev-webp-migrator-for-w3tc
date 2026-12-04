<?php
/**
 * composer translations:download
 *
 * Downloads the current translations from translate.wordpress.org (the single
 * source of truth) into <work_dir>/original/. Nothing is uploaded, and nothing
 * outside the work dir is touched. The previous download is only replaced once
 * every file has been downloaded and validated.
 *
 * Options:
 *   --branch=dev|stable     Override "extra.translations.branch".
 *   --locales=a/b,c/d       Override "extra.translations.locales".
 *   --no-readme             Skip the "<branch>-readme" project.
 *   --with-fuzzy            Also export fuzzy translations (marked "#, fuzzy").
 *
 * @package WporgScripts
 */

declare( strict_types=1 );

namespace WporgScripts\Translations;

require __DIR__ . '/lib.php';

const MAX_ATTEMPTS = 4;

/**
 * Downloads one URL, retrying on rate limiting (429) and server errors.
 * Returns the body, or fails with a readable message.
 */
function download( string $url, int $delay ): string {
	for ( $attempt = 1; $attempt <= MAX_ATTEMPTS; $attempt++ ) {
		$retry_after = 0;
		$handle      = curl_init( $url );

		curl_setopt_array(
			$handle,
			array(
				CURLOPT_RETURNTRANSFER => true,
				CURLOPT_FOLLOWLOCATION => false,
				CURLOPT_TIMEOUT        => 60,
				CURLOPT_USERAGENT      => 'translations-download/1.0 (+composer script)',
				CURLOPT_HEADERFUNCTION => static function ( $curl, string $header ) use ( &$retry_after ): int {
					if ( preg_match( '/^Retry-After:\s*(\d+)/i', $header, $m ) ) {
						$retry_after = (int) $m[1];
					}
					return strlen( $header );
				},
			)
		);

		$body   = curl_exec( $handle );
		$status = (int) curl_getinfo( $handle, CURLINFO_RESPONSE_CODE );
		$error  = curl_error( $handle );
		unset( $handle ); // curl_close() is a no-op since PHP 8.0 (deprecated in 8.5).

		if ( false === $body ) {
			fail( "Netzwerkfehler bei {$url}: {$error}" );
		}

		if ( 200 === $status ) {
			return (string) $body;
		}

		if ( 404 === $status ) {
			fail( "Nicht gefunden (404): {$url}\n  Projekt, Branch oder Locale/Set existiert auf translate.wordpress.org nicht. Locale-Angaben haben die Form <locale>/<set>, z. B. de/formal oder de-ch/informal." );
		}

		if ( ( 429 === $status || $status >= 500 ) && $attempt < MAX_ATTEMPTS ) {
			$wait = max( $retry_after, $delay * ( 2 ** $attempt ) );
			warn( "HTTP {$status}, neuer Versuch in {$wait} s ({$attempt}/" . ( MAX_ATTEMPTS - 1 ) . ')…' );
			sleep( $wait );
			continue;
		}

		fail( "HTTP {$status} bei {$url}" );
	}

	fail( "Download nach " . MAX_ATTEMPTS . " Versuchen fehlgeschlagen: {$url}" );
	return '';
}

$args   = parse_args( array_slice( $argv, 1 ) );
$config = load_config( $args );
require_tools( array( 'msgfmt' ) );

if ( ! extension_loaded( 'curl' ) ) {
	fail( 'Die PHP-Erweiterung "curl" wird benötigt.' );
}

$target = $config['work_dir'] . '/original';
$tmp    = $config['work_dir'] . '/original.tmp';
remove_dir( $tmp );
ensure_dir( $tmp );

$query = '?format=po';

if ( isset( $args['with-fuzzy'] ) ) {
	$query .= '&filters%5Bstatus%5D=current_or_fuzzy_or_untranslated';
}

info( "Download von translate.wordpress.org: {$config['slug']}, Branch {$config['branch']}" );

$first = true;

foreach ( projects( $config ) as $project ) {
	foreach ( $config['locales'] as $locale ) {
		if ( ! $first ) {
			sleep( $config['delay'] ); // Be gentle: translate.wordpress.org rate-limits quickly.
		}
		$first = false;

		$url  = set_url( $config['slug'], $project, $locale, 'export-translations/' ) . $query;
		$body = download( $url, $config['delay'] );

		if ( str_starts_with( ltrim( $body ), '<' ) || ! str_contains( $body, 'msgid ""' ) ) {
			remove_dir( $tmp );
			fail( "Ungültige Antwort (keine PO-Datei) von {$url}" );
		}

		$file = $tmp . '/' . file_name( $project, $locale );
		file_put_contents( $file, $body );

		$error = validate_po( $file );

		if ( null !== $error ) {
			remove_dir( $tmp );
			fail( "Heruntergeladene Datei ist ungültig ({$project} {$locale}):\n{$error}" );
		}

		info( sprintf( '  ✓ %-14s %-16s %s', $project, $locale, statistics( $file ) ) );
	}
}

remove_dir( $target );
rename( $tmp, $target );

info( "Gespeichert in {$target}" );

if ( is_dir( $config['work_dir'] . '/merged' ) ) {
	warn( 'merged/ stammt aus einem früheren Merge und wurde nicht angefasst. Für den neuen Stand: composer translations:merge -- --force' );
}
