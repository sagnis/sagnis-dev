<?php
/**
 * Verified Sagnis-authored language-pack installation (#76).
 *
 * Packs are distributed as signed release artifacts or through another trusted
 * release channel. This module verifies the pack's own manifest and every file
 * hash before copying only the two Sagnis .mo files into WP_LANG_DIR.
 *
 * @package Sagnis
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function sagnis_language_pack_allowed_locales() {
	return array( 'lt_LT', 'es_ES', 'ar' );
}

function sagnis_language_pack_locale( $locale ) {
	return is_string( $locale ) && preg_match( '/^[a-z]{2,3}(?:_[A-Z]{2,3})?$/', $locale ) ? $locale : '';
}

function sagnis_language_pack_error( $code, $message ) {
	return class_exists( 'WP_Error' ) ? new WP_Error( $code, $message ) : false;
}

/**
 * Verify a pack's internal structure and self-consistent file hashes and return extracted catalog paths.
 *
 * Note: hashes inside manifest.json are self-consistent checks only, not a signature.
 * Release authenticity must be verified by the caller via the signed release manifest.
 *
 * @param string $zip_file Pack ZIP path.
 * @param string $locale Expected locale.
 * @param string $temp_dir Extraction directory.
 * @return array|WP_Error
 */
function sagnis_verify_language_pack( $zip_file, $locale, $temp_dir ) {
	$locale = sagnis_language_pack_locale( $locale );
	if ( ! in_array( $locale, sagnis_language_pack_allowed_locales(), true ) || ! is_file( $zip_file ) ) {
		return sagnis_language_pack_error( 'sagnis_invalid_language_pack', 'Invalid Sagnis language pack or locale.' );
	}
	if ( ! class_exists( 'ZipArchive' ) ) {
		return sagnis_language_pack_error( 'sagnis_zip_unavailable', 'ZIP support is required to install a Sagnis language pack.' );
	}
	$zip = new ZipArchive();
	if ( true !== $zip->open( $zip_file ) ) {
		return sagnis_language_pack_error( 'sagnis_invalid_language_pack', 'The Sagnis language pack ZIP could not be opened.' );
	}
	$manifest_raw = $zip->getFromName( 'manifest.json' );
	$manifest     = is_string( $manifest_raw ) ? json_decode( $manifest_raw, true ) : null;
	$expected = array( 'sagnis-' . $locale . '.mo', 'sagnis-admin-' . $locale . '.mo', 'manifest.json' );
	$names = array();
	for ( $i = 0; $i < $zip->numFiles; ++$i ) { $names[] = $zip->getNameIndex( $i ); }
	if ( null === $manifest || JSON_ERROR_NONE !== json_last_error() || $names !== $expected || 1 !== (int) ( $manifest['schema_version'] ?? 0 ) || $locale !== ( $manifest['locale'] ?? '' ) || sagnis_version() !== ( $manifest['sagnis_version'] ?? '' ) || sagnis_wordpress_compatibility_version() !== ( $manifest['wp_compat'] ?? '' ) || ! is_array( $manifest['files'] ?? null ) ) {
		$zip->close();
		return sagnis_language_pack_error( 'sagnis_invalid_language_pack', 'The Sagnis language pack manifest does not match this installation.' );
	}
	if ( ! is_dir( $temp_dir ) && ! mkdir( $temp_dir, 0700, true ) ) { $zip->close(); return sagnis_language_pack_error( 'sagnis_language_pack_temp_failed', 'Could not create private language-pack staging.' ); }
	foreach ( array( 'sagnis-' . $locale . '.mo', 'sagnis-admin-' . $locale . '.mo' ) as $name ) {
		$bytes = $zip->getFromName( $name );
		$meta  = $manifest['files'][ $name ] ?? array();
		if ( ! is_string( $bytes ) || ! hash_equals( (string) ( $meta['sha256'] ?? '' ), hash( 'sha256', $bytes ) ) || (int) ( $meta['size'] ?? -1 ) !== strlen( $bytes ) ) { $zip->close(); return sagnis_language_pack_error( 'sagnis_language_pack_hash_mismatch', 'A Sagnis language catalog failed its SHA-256 verification.' ); }
		$path = $temp_dir . '/' . $name;
		if ( false === file_put_contents( $path, $bytes, LOCK_EX ) ) { $zip->close(); return sagnis_language_pack_error( 'sagnis_language_pack_temp_failed', 'Could not stage a Sagnis language catalog.' ); }
	}
	$zip->close();
	return array( 'locale' => $locale, 'files' => array( 'sagnis' => $temp_dir . '/sagnis-' . $locale . '.mo', 'sagnis-admin' => $temp_dir . '/sagnis-admin-' . $locale . '.mo' ) );
}

/**
 * Install a verified Sagnis language pack, retaining rollback files until both
 * catalogs have been copied successfully.
 *
 * Callers MUST verify the outer signed release envelope (Ed25519 release manifest)
 * and match the ZIP SHA-256 before invoking this function on a downloaded pack:
 * the per-file hashes inside manifest.json are integrity self-checks only and do
 * not authenticate the pack on their own.
 *
 * @param string $zip_file Pack ZIP path (from an already signature-verified release).
 * @param string $locale Locale.
 * @param string|null $lang_dir Override directory, defaults to WP_LANG_DIR.
 * @return true|WP_Error
 */
function sagnis_install_language_pack( $zip_file, $locale, $lang_dir = null ) {
	$lang_dir = is_string( $lang_dir ) && '' !== $lang_dir ? $lang_dir : ( defined( 'WP_LANG_DIR' ) ? WP_LANG_DIR : '' );
	if ( '' === $lang_dir || ( is_dir( $lang_dir ) && is_link( $lang_dir ) ) ) { return sagnis_language_pack_error( 'sagnis_language_pack_target_failed', 'The language-pack destination is unavailable.' ); }
	$temp = rtrim( sys_get_temp_dir(), '/\\' ) . '/sagnis-language-pack-' . bin2hex( function_exists( 'random_bytes' ) ? random_bytes( 8 ) : uniqid( '', true ) );
	$verified = sagnis_verify_language_pack( $zip_file, $locale, $temp );
	if ( ! is_array( $verified ) ) {
		foreach ( glob( $temp . '/*' ) ?: array() as $file ) { @unlink( $file ); }
		@rmdir( $temp );
		return $verified;
	}

	try {
		if ( ! is_dir( $lang_dir ) && ! mkdir( $lang_dir, 0755, true ) ) {
			return sagnis_language_pack_error( 'sagnis_language_pack_target_failed', 'Could not create the language-pack destination.' );
		}
		$installed = array();
		$backups   = array();
		$ok        = true;
		foreach ( $verified['files'] as $domain => $source ) {
			$target = rtrim( $lang_dir, '/\\' ) . '/' . basename( $source );
			if ( is_link( $target ) ) { $ok = false; break; }
			if ( is_file( $target ) ) {
				$backup = $target . '.sagnis-backup-' . bin2hex( random_bytes( 6 ) );
				if ( ! rename( $target, $backup ) ) { $ok = false; break; }
				$backups[ $target ] = $backup;
			}
			if ( ! copy( $source, $target ) ) { $ok = false; break; }
			$installed[] = $target;
		}
		if ( ! $ok ) {
			// Unlink any partial new copy at a backed-up target first, then restore backups.
			foreach ( $backups as $target => $backup ) {
				if ( is_file( $target ) ) { @unlink( $target ); }
				@rename( $backup, $target );
			}
			foreach ( $installed as $target ) {
				if ( ! isset( $backups[ $target ] ) ) { @unlink( $target ); }
			}
			return sagnis_language_pack_error( 'sagnis_language_pack_install_failed', 'The Sagnis language pack was not installed; previous catalogs were restored.' );
		}
		foreach ( $backups as $backup ) { @unlink( $backup ); }
		if ( function_exists( 'sagnis_i18n_reset_cache' ) ) { sagnis_i18n_reset_cache(); }
		return true;
	} finally {
		foreach ( glob( $temp . '/*' ) ?: array() as $file ) { @unlink( $file ); }
		@rmdir( $temp );
	}
}
