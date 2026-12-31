<?php
/**
 * Release-pipeline-only manual feed selector fixtures used by tests/release/verify-discovery.php.
 *
 * Moved out of runtime release-check.php in #334. Never loaded by WordPress or offer discovery.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/src/wp-includes/sagnis/release-check.php';

/**
 * Validates https URL hosted on github.com or a GitHub subdomain.
 */
function sagnis_release_is_valid_github_url( $url ) {
	if ( ! is_string( $url ) || '' === $url ) {
		return false;
	}
	$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
		return false;
	}
	if ( 'https' !== strtolower( (string) $parts['scheme'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
		return false;
	}
	if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
		return false;
	}
	$host = strtolower( (string) $parts['host'] );
	return 'github.com' === $host || str_ends_with( $host, '.github.com' );
}
/**
 * Strict local artifact version check independent of filters.
 */
function sagnis_release_valid_artifact_for_base( $artifact, $base ) {
	if ( ! is_string( $artifact ) || ! is_string( $base ) ) {
		return false;
	}
	if ( $artifact === $base ) {
		return true;
	}
	return 1 === preg_match( '/^' . preg_quote( $base, '/' ) . '-build\.(\d{14})$/D', $artifact );
}
/**
 * Release-pipeline-only validator for a published GitHub release entry shape
 * (used by tests/release/verify-discovery.php). Never consulted by offer discovery.
 */
function sagnis_release_normalize_manual_entry( $entry, $expected_channel ) {
	if ( ! is_array( $entry ) || ! in_array( $expected_channel, array( 'alpha', 'beta', 'stable' ), true ) ) {
		return null;
	}
	if ( isset( $entry['channel'] ) && $entry['channel'] !== $expected_channel ) {
		return null;
	}
	if ( ! empty( $entry['draft'] ) ) {
		return null;
	}
	$expected_prerelease = 'stable' !== $expected_channel;
	if ( isset( $entry['prerelease'] ) && (bool) $entry['prerelease'] !== $expected_prerelease ) {
		return null;
	}

	$base = isset( $entry['version'] ) ? $entry['version'] : '';
	$base_ok = function_exists( 'sagnis_is_base_version' ) ? sagnis_is_base_version( $base ) : ( is_string( $base ) && 1 === preg_match( '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/D', $base ) );
	if ( ! $base_ok ) {
		return null;
	}
	$artifact = isset( $entry['artifact_version'] ) ? (string) $entry['artifact_version'] : '';
	if ( ! sagnis_release_valid_artifact_for_base( $artifact, $base ) ) {
		return null;
	}
	$tag = isset( $entry['tag'] ) ? (string) $entry['tag'] : '';
	if ( $tag !== 'v' . $artifact ) {
		return null;
	}

	$build_id = isset( $entry['build_id'] ) ? (string) $entry['build_id'] : '';
	if ( preg_match( '/-build\.(\d{14})$/D', $artifact, $bm ) ) {
		if ( '' !== $build_id && $build_id !== $bm[1] ) {
			return null;
		}
		$build_id = $bm[1];
	} elseif ( '' !== $build_id && ! preg_match( '/^\d{14}$/D', $build_id ) ) {
		return null;
	}

	$zip_url = isset( $entry['zip_url'] ) ? (string) $entry['zip_url'] : '';
	$sum_url = isset( $entry['checksum_url'] ) ? (string) $entry['checksum_url'] : '';
	$notes   = isset( $entry['notes_url'] ) ? (string) $entry['notes_url'] : '';
	if ( ! sagnis_release_is_valid_github_url( $zip_url ) || ! sagnis_release_is_valid_github_url( $sum_url ) || ! sagnis_release_is_valid_github_url( $notes ) ) {
		return null;
	}
	$zip_path = (string) parse_url( $zip_url, PHP_URL_PATH );
	$sum_path = (string) parse_url( $sum_url, PHP_URL_PATH );
	$notes_path = (string) parse_url( $notes, PHP_URL_PATH );
	$repo = sagnis_release_update_repo();
	$expected_zip_path = '/' . $repo . '/releases/download/' . $tag . '/sagnis-' . $artifact . '.zip';
	if ( $zip_path !== $expected_zip_path ) {
		return null;
	}
	if ( $sum_path !== $zip_path . '.sha256' ) {
		return null;
	}
	if ( 0 !== strpos( $notes_path, '/' . $repo . '/releases/tag/' ) ) {
		return null;
	}

	$sha = isset( $entry['sha256'] ) ? strtolower( (string) $entry['sha256'] ) : '';
	if ( 64 !== strlen( $sha ) || ! ctype_xdigit( $sha ) ) {
		return null;
	}

	$normalized = array(
		'channel'          => $expected_channel,
		'version'          => $base,
		'artifact_version' => $artifact,
		'build_id'         => $build_id,
		'tag'              => $tag,
		'zip_url'          => $zip_url,
		'zip_name'         => 'sagnis-' . $artifact . '.zip',
		'checksum_url'     => $sum_url,
		'sha256'           => $sha,
		'notes_url'        => $notes,
		'prerelease'       => $expected_prerelease,
	);
	foreach ( array( 'wp_version', 'wp_source_tag', 'wp_source_commit', 'gutenberg_commit', 'gutenberg_digest', 'published_at' ) as $key ) {
		if ( isset( $entry[ $key ] ) && is_string( $entry[ $key ] ) && strlen( $entry[ $key ] ) <= 128 ) {
			$normalized[ $key ] = $entry[ $key ];
		}
	}
	return $normalized;
}
/**
 * Release-pipeline-only helper selecting highest validated entry in a manual feed
 * fixture (verify-discovery.php post-publish release asset check).
 */
function sagnis_release_find_latest_manual( $feed, $expected_channel ) {
	if ( ! is_array( $feed ) || ! in_array( $expected_channel, array( 'alpha', 'beta', 'stable' ), true ) ) {
		return null;
	}
	if ( isset( $feed['channel'] ) && $feed['channel'] !== $expected_channel ) {
		return null;
	}
	if ( isset( $feed['schema'] ) && 1 !== (int) $feed['schema'] ) {
		return null;
	}
	$raw_entries = array();
	if ( isset( $feed['builds'] ) && is_array( $feed['builds'] ) ) {
		foreach ( $feed['builds'] as $entry ) {
			$raw_entries[] = $entry;
		}
	}
	if ( isset( $feed['latest'] ) && is_array( $feed['latest'] ) ) {
		$raw_entries[] = $feed['latest'];
	}

	$best = null;
	$seen = array();
	foreach ( $raw_entries as $raw ) {
		$entry = sagnis_release_normalize_manual_entry( $raw, $expected_channel );
		if ( null === $entry || isset( $seen[ $entry['tag'] ] ) ) {
			continue;
		}
		$seen[ $entry['tag'] ] = true;
		if ( null === $best ) {
			$best = $entry;
			continue;
		}
		$ver_cmp = version_compare( $entry['version'], $best['version'], '>' ) ? 1 : ( version_compare( $entry['version'], $best['version'], '<' ) ? -1 : 0 );
		if ( 0 !== $ver_cmp ) {
			if ( $ver_cmp > 0 ) { $best = $entry; }
			continue;
		}
		if ( sagnis_update_compare_decimal_strings( $entry['build_id'], $best['build_id'] ) > 0 ) {
			$best = $entry;
		}
	}
	return $best;
}
