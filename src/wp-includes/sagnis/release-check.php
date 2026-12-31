<?php
/**
 * Sagnis signed exact-channel update discovery and Updates offer card (#94, #6C).
 *
 * Policy:
 * - Discovers offers ONLY from Ed25519-signed channel_pointer and release_manifest
 *   envelopes verified by update-verify.php (#92) for the effective channel.
 * - Never uses unsigned GitHub Releases API or unsigned manual feeds for an offer.
 * - Never populates WP core update_core offers and never auto-installs packages.
 * - Re-verifies signatures on cached envelopes and enforces per-pointer sequence.
 * - Upstream /core/version-check/, update_core offers, auto_update_core, and /release/
 *   ZIP blocks remain in core-updates.php untouched.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/update-verify.php';
require_once __DIR__ . '/update-manifest-client.php';

function sagnis_release_update_repo() {
	$repo = 'sagnis/sagnis-dev';
	if ( defined( 'SAGNIS_UPDATE_REPO' ) && is_string( SAGNIS_UPDATE_REPO ) && '' !== SAGNIS_UPDATE_REPO ) {
		$repo = SAGNIS_UPDATE_REPO;
	}
	$repo = apply_filters( 'sagnis.update_repo', $repo );
	if ( ! is_string( $repo ) || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9-]{0,38}\/[A-Za-z0-9._-]{1,100}$/', $repo ) || false !== strpos( $repo, '..' ) ) {
		return 'sagnis/sagnis-dev';
	}
	return $repo;
}

function sagnis_release_github_web_url() {
	return 'https://github.com/' . sagnis_release_update_repo();
}

function sagnis_release_github_releases_url() {
	return sagnis_release_github_web_url() . '/releases';
}

function sagnis_release_normalize_version( $tag ) {
	$tag = is_string( $tag ) ? trim( $tag ) : '';
	return (string) preg_replace( '/^v(?=\d)/i', '', $tag );
}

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
 * Compares decimal numeric strings safely without integer overflow.
 */
function sagnis_compare_decimal_strings( $left, $right ) {
	return sagnis_update_compare_decimal_strings( $left, $right );
}

/**
 * @deprecated Legacy unsigned feed URL helper retained for compatibility only.
 * Site update offers never use unsigned manual feeds.
 */
function sagnis_release_feed_url( $channel = '' ) {
	if ( '' === $channel && function_exists( 'sagnis_get_update_channel' ) ) {
		$channel = sagnis_get_update_channel();
	}
	if ( ! is_string( $channel ) || ! in_array( $channel, array( 'alpha', 'beta', 'stable' ), true ) ) {
		return '';
	}
	$url = 'https://sagnis.org/updates/manual/' . $channel . '.json';
	$url = apply_filters( 'sagnis.update_feed_url', $url, $channel );
	return is_string( $url ) && sagnis_release_is_valid_feed_url( $url ) ? $url : '';
}

/**
 * Legacy feed host validator (never used by the signed offer client).
 */
function sagnis_release_is_valid_feed_url( $url ) {
	if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048 ) {
		return false;
	}
	$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || 'https' !== strtolower( (string) $parts['scheme'] ) || empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || false !== strpos( (string) $parts['path'], '..' ) ) {
		return false;
	}
	if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
		return false;
	}
	$hosts = array( 'sagnis.org', 'www.sagnis.org' );
	$hosts = apply_filters( 'sagnis.update_feed_hosts', $hosts );
	if ( ! is_array( $hosts ) ) {
		return false;
	}
	return in_array( strtolower( (string) $parts['host'] ), array_map( 'strtolower', array_filter( $hosts, 'is_string' ) ), true );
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
		if ( sagnis_compare_decimal_strings( $entry['build_id'], $best['build_id'] ) > 0 ) {
			$best = $entry;
		}
	}
	return $best;
}

/**
 * Compatibility filter retained for legacy callers/tests.
 */
function sagnis_release_include_prereleases() {
	$channel = function_exists( 'sagnis_get_update_channel' ) ? sagnis_get_update_channel() : '';
	$include = 'alpha' === $channel || 'beta' === $channel;
	return (bool) apply_filters( 'sagnis.update_include_prereleases', $include );
}

/**
 * Per-pointer-key transient cache key (pointer keys: alpha, beta, stable, stable-X.Y).
 */
function sagnis_release_cache_key( $channel ) {
	$key = is_string( $channel ) && sagnis_update_client_is_pointer_key( $channel ) ? $channel : 'none';
	return 'sagnis_signed_update_' . $key;
}

/**
 * Returns verified cached release status for selected channel WITHOUT performing HTTP.
 * Re-runs signature, schema, expiry, ID-match, and sequence verification on cached envelopes.
 */
function sagnis_get_cached_release_status( $channel = '' ) {
	if ( '' === $channel && function_exists( 'sagnis_get_update_channel' ) ) {
		$channel = sagnis_get_update_channel();
	}
	$selection = sagnis_update_client_pointer_selection( $channel );
	if ( null === $selection || ! function_exists( 'get_site_transient' ) ) {
		return null;
	}
	$key = sagnis_release_cache_key( $selection['pointer_key'] );
	$raw = get_site_transient( $key );
	$verified = sagnis_update_client_verify_cached_status( $raw, $selection );
	if ( null === $verified && is_array( $raw ) && function_exists( 'delete_site_transient' ) ) {
		// Drop tampered or expired cached entry so stale forged data is never served.
		delete_site_transient( $key );
	}
	return $verified;
}

/**
 * Fetches selected channel's signed pointer -> manifest status with verified cache.
 *
 * @param bool   $force_refresh Bypass time cache TTL only (never signature/replay/policy checks).
 * @param string $channel       Optional channel override ('' uses effective channel).
 */
function sagnis_get_release_status( $force_refresh = false, $channel = '' ) {
	if ( '' === $channel && function_exists( 'sagnis_get_update_channel' ) ) {
		$channel = sagnis_get_update_channel();
	}
	$selection = sagnis_update_client_pointer_selection( $channel );
	if ( null === $selection ) {
		return array( 'ok' => false, 'signed' => true, 'channel_unset' => true, 'channel' => '', 'state' => 'unavailable', 'latest' => null, 'sha256' => null, 'http_code' => 0, 'checked_at' => time() );
	}

	$disabled = apply_filters( 'sagnis.disable_release_check', false );
	if ( $disabled ) {
		return array( 'ok' => false, 'signed' => true, 'disabled' => true, 'channel' => $selection['channel'], 'pointer_key' => $selection['pointer_key'], 'state' => 'unavailable', 'latest' => null, 'sha256' => null, 'http_code' => 0, 'checked_at' => time() );
	}

	$key        = sagnis_release_cache_key( $selection['pointer_key'] );
	$cached_raw = function_exists( 'get_site_transient' ) ? get_site_transient( $key ) : null;
	if ( ! $force_refresh ) {
		$cached = sagnis_get_cached_release_status( $selection['channel'] );
		if ( null !== $cached ) {
			return $cached;
		}
	}

	$result             = sagnis_update_client_discover( $selection, (bool) $force_refresh, is_array( $cached_raw ) ? $cached_raw : null );
	$result['cache_ttl'] = sagnis_update_client_cache_ttl( $result );
	if ( function_exists( 'set_site_transient' ) ) {
		set_site_transient( $key, $result, (int) $result['cache_ttl'] );
	}
	return $result;
}

/**
 * Classifies verified release result against installed base version and Build ID.
 * Preserves legacy manual-entry classification only for release-pipeline fixtures.
 */
function sagnis_release_display_state( $result, $current_version = null, $current_build = null ) {
	if ( ! is_array( $result ) || empty( $result['ok'] ) ) {
		return 'unavailable';
	}
	if ( ! empty( $result['signed'] ) ) {
		if ( isset( $result['policy_allowed'] ) && ! $result['policy_allowed'] ) {
			return 'unavailable';
		}
		if ( isset( $result['php_ok'] ) && ! $result['php_ok'] ) {
			return 'unavailable';
		}
	}
	$latest = isset( $result['latest'] ) && is_array( $result['latest'] ) ? $result['latest'] : null;
	if ( null === $latest || empty( $latest['version'] ) ) {
		return 'no-release';
	}
	if ( null === $current_version ) {
		$current_version = function_exists( 'sagnis_version' ) ? sagnis_version() : '1.0.0';
	}
	$ver = version_compare( (string) $latest['version'], (string) $current_version, '>' ) ? 1 : ( version_compare( (string) $latest['version'], (string) $current_version, '<' ) ? -1 : 0 );
	if ( 0 !== $ver ) {
		return $ver > 0 ? 'available' : 'up-to-date';
	}
	if ( null === $current_build ) {
		$current_build = function_exists( 'sagnis_build_id' ) ? sagnis_build_id() : '';
	}
	$target_build = (string) ( $latest['build_id'] ?? '' );
	if ( '' === $target_build || $target_build === (string) $current_build ) {
		return 'up-to-date';
	}
	if ( ctype_digit( $target_build ) && ctype_digit( (string) $current_build ) ) {
		return sagnis_compare_decimal_strings( $target_build, (string) $current_build ) > 0 ? 'available' : 'up-to-date';
	}
	return ctype_digit( $target_build ) ? 'available' : 'up-to-date';
}

/**
 * Auto-update/native-apply eligibility helper for #95: pure evaluation over the
 * verified (optionally cached) status for the selected channel. Never installs.
 */
function sagnis_release_get_auto_update_eligibility( $channel = '' ) {
	if ( '' === $channel && function_exists( 'sagnis_get_update_channel' ) ) {
		$channel = sagnis_get_update_channel();
	}
	$status = sagnis_get_cached_release_status( $channel );
	if ( ! is_array( $status ) || empty( $status['ok'] ) || ! is_array( $status['manifest'] ?? null ) || ! is_array( $status['pointer'] ?? null ) ) {
		return array( 'eligible' => false, 'state' => 'unavailable', 'channel' => $channel, 'manifest' => null, 'pointer' => null, 'bump' => 'none' );
	}
	$eval = sagnis_update_client_evaluate_candidate(
		$status['manifest'],
		$status['pointer'],
		$channel,
		null,
		$status['line'] ?? null
	);
	return array(
		'eligible'         => ! empty( $eval['eligible'] ) && 'available' === $status['state'],
		'state'            => $status['state'],
		'channel'          => $channel,
		'line'             => $status['line'] ?? null,
		'manifest'         => $status['manifest'],
		'pointer'          => $status['pointer'],
		'bump'             => $eval['bump'],
		'change'           => $eval['change'],
		'base_comparison'  => $eval['base_comparison'],
		'policy_allowed'   => $eval['policy_allowed'],
		'php_ok'           => $eval['php_ok'],
		'reason'           => $eval['reason'],
	);
}

/**
 * Force-check handler: requires update_core capability AND valid nonce for action
 * `sagnis-force-check`. Deletes cached status only; never bypasses signature or
 * sequence/yank checks on the subsequent refetch.
 *
 * @return bool True when cache was invalidated by an authorized nonce request.
 */
function sagnis_release_handle_force_check() {
	if ( ! isset( $_GET['force-check'] ) || '' === $_GET['force-check'] || '0' === $_GET['force-check'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return false;
	}
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'update_core' ) ) {
		return false;
	}
	$nonce = isset( $_GET['_wpnonce'] ) && is_string( $_GET['_wpnonce'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['_wpnonce'] ) : $_GET['_wpnonce'] ) : '';
	if ( '' === $nonce || ! function_exists( 'wp_verify_nonce' ) || ! wp_verify_nonce( $nonce, 'sagnis-force-check' ) ) {
		return false;
	}
	$channel = function_exists( 'sagnis_get_update_channel' ) ? sagnis_get_update_channel() : '';
	if ( function_exists( 'delete_site_transient' ) ) {
		delete_site_transient( sagnis_release_cache_key( $channel ) );
		$selection = sagnis_update_client_pointer_selection( $channel );
		if ( null !== $selection ) {
			delete_site_transient( sagnis_release_cache_key( $selection['pointer_key'] ) );
		}
	}
	return true;
}

function sagnis_release_current_script() {
	if ( function_exists( 'sagnis_current_script_basename' ) ) {
		$script = sagnis_current_script_basename();
		if ( is_string( $script ) && '' !== $script ) { return $script; }
	}
	global $pagenow;
	return isset( $pagenow ) && is_string( $pagenow ) ? $pagenow : '';
}

/**
 * Formats a compact target build label for cards.
 */
function sagnis_release_target_label( $entry ) {
	$label = (string) ( $entry['version'] ?? '' );
	if ( ! empty( $entry['build_id'] ) ) {
		$label .= ' (Build ' . $entry['build_id'] . ')';
	}
	return $label;
}

/**
 * Fixed nonce-protected native upgrade URL contract shared with #95.
 */
function sagnis_release_upgrade_url( $version, $build_id ) {
	$url = admin_url( 'update-core.php?action=do-sagnis-core-upgrade&version=' . rawurlencode( (string) $version ) . '&build_id=' . rawurlencode( (string) $build_id ) );
	return function_exists( 'wp_nonce_url' ) ? wp_nonce_url( $url, 'sagnis-core-upgrade' ) : $url;
}

function sagnis_release_force_check_url() {
	$url = admin_url( 'update-core.php?force-check=1' );
	return function_exists( 'wp_nonce_url' ) ? wp_nonce_url( $url, 'sagnis-force-check' ) : $url;
}

/**
 * Human-readable UTC build timestamp from 14-digit Build ID or manifest issued_at.
 */
function sagnis_release_build_time_label( $build_id, $issued_at = '' ) {
	$build_id = (string) $build_id;
	if ( preg_match( '/^(\d{4})(\d{2})(\d{2})(\d{2})(\d{2})\d{2}$/D', $build_id, $m ) ) {
		return $m[1] . '-' . $m[2] . '-' . $m[3] . ' ' . $m[4] . ':' . $m[5] . ' UTC';
	}
	$ts = is_string( $issued_at ) && '' !== $issued_at ? strtotime( $issued_at ) : false;
	return false !== $ts ? gmdate( 'Y-m-d H:i', $ts ) . ' UTC' : '';
}

/**
 * Emits warning when the installed build is yanked or below minimum safe version.
 */
function sagnis_release_render_installed_policy_warning( $result ) {
	if ( empty( $result['installed_yanked'] ) && empty( $result['installed_below_minimum_safe'] ) ) {
		return;
	}
	$msg = ! empty( $result['installed_yanked'] )
		? esc_html__( 'Your installed build has been yanked from this channel. Update to a newer allowed signed build as soon as possible.', 'sagnis-admin' )
		: esc_html__( 'Your installed version is below the minimum safe version for this channel. Install a newer allowed signed build as soon as possible.', 'sagnis-admin' );
	echo '<div class="notice notice-warning inline sagnis-policy-warning" style="margin:8px 0; padding:6px 12px;"><p><strong>' . $msg . '</strong></p></div>'; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- escaped above.
}

/**
 * Renders the Sagnis-branded Updates card.
 */
function sagnis_release_render_sagnis_update_card( $current, $compat, $channel_label, $state, $latest, $result ) {
	$notice_class = 'up-to-date' === $state ? 'notice-success' : 'notice-info';
	echo '<div class="notice ' . esc_attr( $notice_class ) . ' inline sagnis-release-card sagnis-signed-update-card" data-state="' . esc_attr( $state ) . '" style="padding:12px 16px; margin:5px 20px 2px 2px; overflow-wrap:anywhere;">';
	echo '<h2 class="title" style="margin-top:0; margin-bottom:8px;">' . esc_html__( 'Sagnis Core Updates', 'sagnis-admin' ) . '</h2>';
	if ( function_exists( 'sagnis_version_details_html' ) ) {
		echo sagnis_version_details_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes fields.
	}
	sagnis_release_render_installed_policy_warning( $result );
	echo '<p><strong>' . sprintf(
		/* translators: %s: update channel label. */
		esc_html__( 'Subscribed update channel: %s', 'sagnis-admin' ),
		esc_html( $channel_label )
	) . '</strong></p>';

	$manifest = isset( $result['manifest'] ) && is_array( $result['manifest'] ) ? $result['manifest'] : null;

	if ( 'available' === $state && $manifest ) {
		$artifact  = (string) $manifest['artifact_version'];
		$zip_name  = 'sagnis-' . $artifact . '.zip';
		$wp_compat = (string) ( $manifest['wp_compat'] ?? $manifest['wp_version'] ?? $compat );
		$build_dt  = sagnis_release_build_time_label( $manifest['build_id'], $manifest['issued_at'] ?? '' );

		echo '<p><strong>' . sprintf(
			/* translators: 1: target base version, 2: channel label. */
			esc_html__( 'Sagnis %1$s is available on your %2$s channel.', 'sagnis-admin' ),
			esc_html( (string) $manifest['version'] ),
			esc_html( $channel_label )
		) . '</strong></p>';
		echo '<p>' . sprintf(
			/* translators: 1: target base version, 2: full artifact version. */
			esc_html__( 'Target version: %1$s (artifact %2$s)', 'sagnis-admin' ),
			esc_html( (string) $manifest['version'] ),
			esc_html( $artifact )
		) . '</p>';
		echo '<p>' . sprintf(
			/* translators: 1: Build ID, 2: UTC build date. */
			esc_html__( 'Build ID: %1$s · Built: %2$s', 'sagnis-admin' ),
			esc_html( (string) $manifest['build_id'] ),
			esc_html( '' !== $build_dt ? $build_dt : (string) ( $manifest['issued_at'] ?? '' ) )
		) . '</p>';
		echo '<p>' . sprintf(
			/* translators: %s: WordPress compatibility version. */
			esc_html__( 'WordPress compatibility: %s', 'sagnis-admin' ),
			esc_html( $wp_compat )
		) . ' · <strong>' . esc_html__( 'PHP check OK', 'sagnis-admin' ) . '</strong> (PHP ' . esc_html( (string) ( $manifest['requires_php'] ?? '' ) ) . '+)</p>';
		echo '<p><code class="sagnis-artifact-filename" style="overflow-wrap:anywhere;">' . esc_html( $zip_name ) . '</code></p>';

		$upgrade_url = sagnis_release_upgrade_url( (string) $manifest['version'], (string) $manifest['build_id'] );
		echo '<p><a class="button button-primary sagnis-core-upgrade-button" href="' . esc_url( $upgrade_url ) . '">' . sprintf(
			/* translators: %s: target base version. */
			esc_html__( 'Update to Sagnis %s', 'sagnis-admin' ),
			esc_html( (string) $manifest['version'] )
		) . '</a>';
		if ( ! empty( $manifest['notes_url'] ) ) {
			echo ' <a class="button sagnis-release-notes-link" href="' . esc_url( (string) $manifest['notes_url'] ) . '">' . esc_html__( 'Release notes', 'sagnis-admin' ) . '</a>';
		}
		echo ' <a class="button sagnis-manual-zip-link" href="' . esc_url( (string) $manifest['package_url'] ) . '">' . esc_html__( 'Download verified ZIP', 'sagnis-admin' ) . '</a></p>';
		echo '<p>' . esc_html__( 'Signed manifest SHA-256:', 'sagnis-admin' ) . ' <code style="overflow-wrap:anywhere;">' . esc_html( (string) $manifest['sha256'] ) . '</code></p>';
	} elseif ( 'up-to-date' === $state ) {
		echo '<p>' . esc_html__( 'You are running the latest available build on your selected channel.', 'sagnis-admin' ) . '</p>';
		$cur_bid = function_exists( 'sagnis_build_id' ) ? (string) sagnis_build_id() : '';
		echo '<p>' . sprintf(
			/* translators: 1: installed version, 2: installed Build ID, 3: channel label. */
			esc_html__( 'Installed version %1$s, Build ID %2$s on %3$s.', 'sagnis-admin' ),
			esc_html( $current ),
			esc_html( $cur_bid ),
			esc_html( $channel_label )
		) . '</p>';
	} elseif ( ! empty( $result['disabled'] ) ) {
		echo '<p>' . esc_html__( 'Channel release checks are disabled by site configuration.', 'sagnis-admin' ) . '</p>';
	} elseif ( $manifest && isset( $result['php_ok'] ) && ! $result['php_ok'] ) {
		echo '<p>' . sprintf(
			/* translators: 1: target version, 2: required PHP version, 3: installed PHP version. */
			esc_html__( 'Sagnis %1$s requires PHP %2$s or newer, but this server runs PHP %3$s. Update PHP before installing this build.', 'sagnis-admin' ),
			esc_html( (string) $manifest['version'] ),
			esc_html( (string) $manifest['requires_php'] ),
			esc_html( PHP_VERSION )
		) . '</p>';
	} elseif ( $manifest && ! empty( $result['policy_blocked'] ) ) {
		echo '<p>' . esc_html__( 'The current target build is restricted by signed release policy (yanked build or minimum-safe policy) and is not offered.', 'sagnis-admin' ) . '</p>';
	} elseif ( 'sagnis_update_expired_manifest' === ( $result['reason'] ?? '' ) ) {
		echo '<p>' . esc_html__( 'The signed channel pointer is expired and could not be refreshed from a trusted mirror. Update offers are paused until a fresh signed pointer is available.', 'sagnis-admin' ) . '</p>';
	} else {
		echo '<p>' . sprintf(
			/* translators: %s: update channel label. */
			esc_html__( 'The %s channel release feed is currently unavailable or failed signature verification. Showing your installed version with no update offer.', 'sagnis-admin' ),
			esc_html( $channel_label )
		) . '</p>';
	}

	if ( 'available' !== $state && empty( $result['disabled'] ) ) {
		echo '<p><a class="button" href="' . esc_url( sagnis_release_github_releases_url() ) . '">' . esc_html__( 'Manual releases page', 'sagnis-admin' ) . '</a></p>';
	}

	echo '<p style="color:#3D2D22;">' . esc_html__( 'WordPress.org core replacement, version checks, and automatic updates remain disabled. Sagnis signed automatic updates are separate and opt-in (off by default). Plugin and theme updates continue independently.', 'sagnis-admin' );
	if ( ! empty( $result['checked_at'] ) ) {
		echo ' ' . esc_html( 'Channel check last run (UTC): ' . gmdate( 'Y-m-d H:i:s', (int) $result['checked_at'] ) . '.' );
	}
	echo ' <a class="sagnis-force-check-link" href="' . esc_url( sagnis_release_force_check_url() ) . '">' . esc_html__( 'Check again now', 'sagnis-admin' ) . '</a></p></div>';
}

function sagnis_release_render_update_core_notice() {
	if ( 'update-core.php' !== sagnis_release_current_script() ) { return; }
	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'update_core' ) ) { return; }

	if ( function_exists( 'sagnis_get_update_channel' ) && '' === sagnis_get_update_channel() ) {
		echo sagnis_unset_channel_notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes fields.
		return;
	}

	$current       = sagnis_version();
	$compat        = sagnis_wordpress_compatibility_version();
	$channel       = sagnis_get_update_channel();
	$channel_label = function_exists( 'sagnis_channel_label' ) ? sagnis_channel_label( $channel ) : ucfirst( $channel );
	$result        = sagnis_get_release_status( false, $channel );
	$current_build = function_exists( 'sagnis_build_id' ) ? (string) sagnis_build_id() : '';
	$state         = sagnis_release_display_state( $result, $current, $current_build );
	$latest        = isset( $result['latest'] ) && is_array( $result['latest'] ) ? $result['latest'] : null;

	if ( ! function_exists( 'sagnis_branding_is_sagnis' ) || sagnis_branding_is_sagnis() ) {
		sagnis_release_render_sagnis_update_card( $current, $compat, $channel_label, $state, $latest, $result );
		return;
	}
	$notice_class = 'up-to-date' === $state ? 'notice-success' : 'notice-info';
	sagnis_release_render_neutral_update_core_notice( $current, $compat, $state, $latest, $result, $notice_class, $channel_label );
}

function sagnis_release_render_neutral_update_core_notice( $current, $compat, $state, $latest, $result, $notice_class, $channel_label = '' ) {
	$channel = function_exists( 'sagnis_get_update_channel' ) ? sagnis_get_update_channel() : '';
	if ( '' === $channel_label ) {
		$channel_label = function_exists( 'sagnis_channel_label' ) ? sagnis_channel_label( $channel ) : ucfirst( (string) $channel );
	}
	$manifest = isset( $result['manifest'] ) && is_array( $result['manifest'] ) ? $result['manifest'] : null;
	echo '<div class="notice ' . esc_attr( $notice_class ) . ' inline sagnis-release-card sagnis-signed-update-card" data-state="' . esc_attr( $state ) . '" style="padding:12px 16px; margin:5px 20px 2px 2px; overflow-wrap:anywhere;">';
	echo '<h2 class="title" style="margin-top:0; margin-bottom:8px;">' . esc_html__( 'Core Updates', 'sagnis-admin' ) . '</h2>';
	if ( function_exists( 'sagnis_version_details_html' ) ) {
		echo sagnis_version_details_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes fields.
	}
	sagnis_release_render_installed_policy_warning( $result );
	echo '<p>' . sprintf(
		/* translators: %s: update channel label. */
		esc_html__( 'Update channel: %s', 'sagnis-admin' ),
		esc_html( $channel_label )
	) . '</p>';

	if ( 'available' === $state && $manifest && $latest ) {
		$artifact = (string) $manifest['artifact_version'];
		echo '<p><strong>' . sprintf(
			/* translators: %s: release version. */
			esc_html__( 'Release version %s is available for your selected channel.', 'sagnis-admin' ),
			esc_html( (string) $latest['version'] )
		) . '</strong> ' . esc_html( sagnis_release_target_label( $latest ) ) . '</p>';
		echo '<p><code style="overflow-wrap:anywhere;">' . esc_html( 'sagnis-' . $artifact . '.zip' ) . '</code></p>';
		$upgrade_url = sagnis_release_upgrade_url( (string) $manifest['version'], (string) $manifest['build_id'] );
		echo '<p><a class="button button-primary sagnis-core-upgrade-button" href="' . esc_url( $upgrade_url ) . '">' . esc_html__( 'Update core now', 'sagnis-admin' ) . '</a></p>';
		echo '<p>' . esc_html__( 'Signed manifest SHA-256:', 'sagnis-admin' ) . ' <code style="overflow-wrap:anywhere;">' . esc_html( (string) $manifest['sha256'] ) . '</code></p>';
	} elseif ( 'up-to-date' === $state ) {
		echo '<p>' . esc_html__( 'You are running the latest available build on your selected channel.', 'sagnis-admin' ) . '</p>';
	} else {
		echo '<p>' . esc_html__( 'Release feed is currently unavailable or failed verification. Showing your installed version below.', 'sagnis-admin' ) . '</p>';
		echo '<p style="margin:0.5em 0 0.25em;">' . esc_html( sprintf( 'Installed release version: %s (WordPress compatibility %s)', $current, $compat ) ) . '</p>';
		echo '<p>' . esc_html__( 'Manual update: obtain the verified release ZIP and SHA-256 checksum from your release provider before uploading.', 'sagnis-admin' ) . '</p>';
	}

	echo '<p style="margin-bottom:0;"><a class="sagnis-force-check-link" href="' . esc_url( sagnis_release_force_check_url() ) . '">' . esc_html__( 'Check again now', 'sagnis-admin' ) . '</a></p></div>';
}

function sagnis_release_render_dashboard_notice() {
	if ( 'index.php' !== sagnis_release_current_script() ) { return; }
	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'update_core' ) ) { return; }
	$show = (bool) apply_filters( 'sagnis.dashboard_update_notice', true );
	if ( ! $show ) { return; }
	$cached = sagnis_get_cached_release_status();
	if ( null === $cached || sagnis_release_display_state( $cached ) !== 'available' || empty( $cached['latest']['version'] ) ) { return; }
	$link = function_exists( 'self_admin_url' ) ? self_admin_url( 'update-core.php' ) : 'update-core.php';
	echo '<div class="notice notice-info sagnis-release-dashboard-notice"><p>' . esc_html( 'A Sagnis update is available on your selected channel: ' . sagnis_release_target_label( $cached['latest'] ) ) . ' <a href="' . esc_url( $link ) . '">' . esc_html__( 'Review on the Updates screen', 'sagnis-admin' ) . '</a></p></div>';
}

add_action( 'load-update-core.php', 'sagnis_release_handle_force_check' );
add_action( 'admin_notices', 'sagnis_release_render_dashboard_notice' );
