<?php
/**
 * Build and verify Sagnis-owned locale catalogs and trusted language packs (#76/#77).
 *
 * Usage:
 *   php tools/i18n/build-language-packs.php
 *   php tools/i18n/build-language-packs.php --check
 *   php tools/i18n/build-language-packs.php --locale=lt_LT
 */
if ( PHP_SAPI !== 'cli' ) { exit( 1 ); }
$root = dirname( __DIR__, 2 );
require_once $root . '/src/wp-includes/compat.php';
require_once $root . '/src/wp-includes/pomo/streams.php';
require_once $root . '/src/wp-includes/pomo/translations.php';
require_once $root . '/src/wp-includes/pomo/po.php';
require_once $root . '/src/wp-includes/pomo/mo.php';

$opts = getopt( '', array( 'check', 'locale::' ) );
$check = isset( $opts['check'] );
$only = isset( $opts['locale'] ) && is_string( $opts['locale'] ) && '' !== $opts['locale'] ? array( $opts['locale'] ) : array( 'lt_LT', 'es_ES', 'ar' );
$catalog_dir = $root . '/languages/catalogs';
$runtime_dir = $root . '/src/wp-includes/sagnis/languages';
$pack_dir = $root . '/languages/packs';
$domains = array( 'sagnis', 'sagnis-admin' );
$version = '1.0.0';
$wp_version = '7.2';

function l10n_die( $message ) { fwrite( STDERR, $message . "\n" ); exit( 1 ); }
function l10n_hash( $file ) { return hash_file( 'sha256', $file ); }
function l10n_write_mo( $po_file, $mo_file ) {
	$po = new PO();
	if ( ! $po->import_from_file( $po_file ) ) { l10n_die( "Unable to parse {$po_file}" ); }
	$mo = new MO();
	foreach ( $po->entries as $entry ) { $mo->add_entry( $entry ); }
	$mo->set_headers( $po->headers );
	if ( ! $mo->export_to_file( $mo_file ) ) { l10n_die( "Unable to write {$mo_file}" ); }
}
function l10n_zip( $zip_file, $files, $manifest ) {
	$zip = new ZipArchive();
	if ( true !== $zip->open( $zip_file, ZipArchive::CREATE | ZipArchive::OVERWRITE ) ) { l10n_die( "Unable to create {$zip_file}" ); }
	$fixed = 1735689600; // 2025-01-01 UTC, deterministic archive timestamps.
	foreach ( $files as $name => $path ) {
		if ( ! is_file( $path ) || str_contains( $name, '..' ) || str_starts_with( $name, '/' ) ) { l10n_die( "Unsafe or missing pack member {$name}" ); }
		$zip->addFile( $path, $name );
		$zip->setMtimeName( $name, $fixed );
	}
	$manifest_json = json_encode( $manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n";
	$zip->addFromString( 'manifest.json', $manifest_json );
	$zip->setMtimeName( 'manifest.json', $fixed );
	$zip->close();
}
foreach ( $only as $locale ) {
	if ( ! preg_match( '/^[a-z]{2,3}(?:_[A-Z]{2,3})?$/', $locale ) ) { l10n_die( "Invalid locale {$locale}" ); }
	$locale_manifest = array( 'schema_version' => 1, 'pack_version' => $version, 'sagnis_version' => $version, 'wp_compat' => $wp_version, 'locale' => $locale, 'files' => array() );
	$generated = array();
	foreach ( $domains as $domain ) {
		$po_file = "{$catalog_dir}/{$domain}-{$locale}.po";
		$mo_file = "{$runtime_dir}/{$domain}-{$locale}.mo";
		if ( ! is_file( $po_file ) ) { l10n_die( "Missing catalog {$po_file}" ); }
		$tmp = tempnam( sys_get_temp_dir(), 'sagnis-mo-' );
		l10n_write_mo( $po_file, $tmp );
		$bytes = file_get_contents( $tmp );
		if ( $check ) {
			if ( ! is_file( $mo_file ) || file_get_contents( $mo_file ) !== $bytes ) { l10n_die( "Stale runtime catalog {$mo_file}; run without --check" ); }
		} else {
			file_put_contents( $mo_file, $bytes, LOCK_EX );
		}
		@unlink( $tmp );
		$source = $check ? $mo_file : $mo_file;
		$locale_manifest['files'][ $domain . '-' . $locale . '.mo' ] = array( 'sha256' => l10n_hash( $source ), 'size' => filesize( $source ) );
		$generated[ $domain . '-' . $locale . '.mo' ] = $source;
	}
	$manifest_path = "{$pack_dir}/{$locale}/manifest.json";
	$zip_path = "{$pack_dir}/sagnis-{$locale}-{$version}.zip";
	if ( ! $check ) { @mkdir( dirname( $manifest_path ), 0777, true ); file_put_contents( $manifest_path, json_encode( $locale_manifest, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n" ); l10n_zip( $zip_path, $generated, $locale_manifest ); }
	if ( $check ) {
		if ( ! is_file( $manifest_path ) || ! is_file( $zip_path ) ) { l10n_die( "Missing generated pack for {$locale}" ); }
		$stored = json_decode( file_get_contents( $manifest_path ), true );
		if ( $stored !== $locale_manifest ) { l10n_die( "Stale manifest {$manifest_path}" ); }
		$zip = new ZipArchive(); if ( true !== $zip->open( $zip_path ) || $zip->getFromName( 'manifest.json' ) !== file_get_contents( $manifest_path ) ) { l10n_die( "Pack manifest mismatch {$zip_path}" ); } $zip->close();
	}
	echo ( $check ? 'Verified ' : 'Built ' ) . "Sagnis {$locale} language pack\n";
}
