<?php
/**
 * Shared helpers for the translations:* Composer commands.
 *
 * CLI tooling only: never loaded by the plugin and excluded from the
 * distributed package (see .distignore).
 *
 * @package WporgScripts
 */

declare( strict_types=1 );

namespace WporgScripts\Translations;

const EXPORT_BASE = 'https://translate.wordpress.org/projects/wp-plugins';

/**
 * Plugin root directory (two levels above this file).
 */
function root_dir(): string {
	return dirname( __DIR__, 2 );
}

/**
 * Prints an informational line.
 */
function info( string $message ): void {
	fwrite( STDOUT, $message . PHP_EOL );
}

/**
 * Prints a warning line.
 */
function warn( string $message ): void {
	fwrite( STDERR, '⚠ ' . $message . PHP_EOL );
}

/**
 * Prints an error and exits with a non-zero status.
 */
function fail( string $message ): void {
	fwrite( STDERR, '✖ ' . $message . PHP_EOL );
	exit( 1 );
}

/**
 * Parses "--name=value" and "--flag" arguments.
 *
 * @param string[] $argv Raw arguments (without the script name).
 * @return array<string, string|true>
 */
function parse_args( array $argv ): array {
	$args = array();

	foreach ( $argv as $arg ) {
		if ( ! str_starts_with( $arg, '--' ) ) {
			fail( "Unbekanntes Argument: {$arg}" );
		}

		$parts             = explode( '=', substr( $arg, 2 ), 2 );
		$args[ $parts[0] ] = $parts[1] ?? true;
	}

	return $args;
}

/**
 * Loads the configuration from composer.json ("extra.translations"),
 * with command-line overrides for branch and locales.
 *
 * @param array<string, string|true> $args Parsed CLI arguments.
 * @return array{slug: string, branch: string, readme: bool, locales: string[], pot: string, work_dir: string, delay: int}
 */
function load_config( array $args ): array {
	$composer = json_decode( (string) file_get_contents( root_dir() . '/composer.json' ), true );
	$config   = $composer['extra']['translations'] ?? null;

	if ( ! is_array( $config ) ) {
		fail( 'Keine Konfiguration unter "extra.translations" in composer.json gefunden.' );
	}

	$branch  = is_string( $args['branch'] ?? null ) ? $args['branch'] : (string) ( $config['branch'] ?? 'dev' );
	$locales = is_string( $args['locales'] ?? null )
		? array_filter( array_map( 'trim', explode( ',', $args['locales'] ) ) )
		: (array) ( $config['locales'] ?? array() );

	if ( ! in_array( $branch, array( 'dev', 'stable' ), true ) ) {
		fail( "Ungültiger Branch \"{$branch}\" (erlaubt: dev, stable)." );
	}

	foreach ( $locales as $locale ) {
		if ( ! preg_match( '#^[a-z]{2,3}(-[a-z0-9]+)*/[a-z0-9-]+$#', (string) $locale ) ) {
			fail( "Ungültige Locale \"{$locale}\" (erwartet: <locale>/<set>, z. B. de/default oder de-ch/informal)." );
		}
	}

	if ( empty( $config['slug'] ) || empty( $locales ) ) {
		fail( 'In "extra.translations" müssen "slug" und mindestens eine Locale gesetzt sein.' );
	}

	return array(
		'slug'     => (string) $config['slug'],
		'branch'   => $branch,
		'readme'   => isset( $args['no-readme'] ) ? false : (bool) ( $config['readme'] ?? true ),
		'locales'  => array_values( array_map( 'strval', $locales ) ),
		'pot'      => (string) ( $config['pot'] ?? '' ),
		'work_dir' => root_dir() . '/' . trim( (string) ( $config['work_dir'] ?? 'build/translations' ), '/' ),
		'delay'    => (int) ( $config['delay'] ?? 3 ),
	);
}

/**
 * The GlotPress sub-projects to work on: the code project (= branch) and,
 * if enabled, its readme project ("<branch>-readme").
 *
 * @param array{branch: string, readme: bool} $config Configuration.
 * @return string[]
 */
function projects( array $config ): array {
	return $config['readme'] ? array( $config['branch'], $config['branch'] . '-readme' ) : array( $config['branch'] );
}

/**
 * Local file name for a project/locale pair, e.g. "dev-readme--de-ch--informal.po".
 */
function file_name( string $project, string $locale ): string {
	return $project . '--' . str_replace( '/', '--', $locale ) . '.po';
}

/**
 * Inverse of file_name(): [project, "locale/set"], or null if the name doesn't match.
 *
 * @return array{0: string, 1: string}|null
 */
function parse_file_name( string $file ): ?array {
	if ( ! preg_match( '#^(.+?)--(.+?)--(.+?)\.po$#', basename( $file ), $m ) ) {
		return null;
	}

	return array( $m[1], $m[2] . '/' . $m[3] );
}

/**
 * Whether a project is a readme project (no local POT, see merge.php).
 */
function is_readme_project( string $project ): bool {
	return str_ends_with( $project, '-readme' );
}

/**
 * GlotPress URL of a translation set, optionally with a sub-path.
 */
function set_url( string $slug, string $project, string $locale, string $path = '' ): string {
	return EXPORT_BASE . "/{$slug}/{$project}/{$locale}/{$path}";
}

/**
 * Fails unless all given command-line tools are available.
 *
 * @param string[] $tools Executable names.
 */
function require_tools( array $tools ): void {
	foreach ( $tools as $tool ) {
		$path = trim( (string) shell_exec( 'command -v ' . escapeshellarg( $tool ) . ' 2>/dev/null' ) );

		if ( '' === $path ) {
			fail( "\"{$tool}\" wurde nicht gefunden. Bitte GNU gettext installieren (z. B. apt install gettext / brew install gettext)." );
		}
	}
}

/**
 * Runs a command, returning [exit code, combined output].
 *
 * @param string[] $command Command and arguments (escaped here).
 * @return array{0: int, 1: string}
 */
function run( array $command ): array {
	$output = array();
	$code   = 0;

	exec( implode( ' ', array_map( 'escapeshellarg', $command ) ) . ' 2>&1', $output, $code );

	return array( $code, implode( PHP_EOL, $output ) );
}

/**
 * Validates a PO file with "msgfmt --check". Returns null if valid,
 * otherwise the error output.
 */
function validate_po( string $file ): ?string {
	[ $code, $output ] = run( array( 'msgfmt', '--check', '--output-file=/dev/null', $file ) );

	return 0 === $code ? null : $output;
}

/**
 * Translation statistics of a PO file, as printed by "msgfmt --statistics".
 */
function statistics( string $file ): string {
	[ , $output ] = run( array( 'msgfmt', '--statistics', '--output-file=/dev/null', $file ) );

	// Drop header warnings, keep the "N translated messages, …" line.
	$lines = array_filter( explode( PHP_EOL, $output ), static fn ( string $line ) => str_contains( $line, 'translated message' ) );

	return trim( (string) end( $lines ) );
}

/**
 * Lists the *.po files of a directory, sorted.
 *
 * @return string[]
 */
function po_files( string $dir ): array {
	$files = glob( $dir . '/*.po' );
	$files = false === $files ? array() : $files;
	sort( $files );

	return $files;
}

/**
 * Removes a directory and everything in it (only used on our own work dirs).
 */
function remove_dir( string $dir ): void {
	if ( ! is_dir( $dir ) ) {
		return;
	}

	$items = new \RecursiveIteratorIterator(
		new \RecursiveDirectoryIterator( $dir, \FilesystemIterator::SKIP_DOTS ),
		\RecursiveIteratorIterator::CHILD_FIRST
	);

	foreach ( $items as $item ) {
		$item->isDir() ? rmdir( $item->getPathname() ) : unlink( $item->getPathname() );
	}

	rmdir( $dir );
}

/**
 * Creates a directory (recursively) if it doesn't exist yet.
 */
function ensure_dir( string $dir ): void {
	if ( ! is_dir( $dir ) && ! mkdir( $dir, 0775, true ) && ! is_dir( $dir ) ) {
		fail( "Verzeichnis konnte nicht angelegt werden: {$dir}" );
	}
}
