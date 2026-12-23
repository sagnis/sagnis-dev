<?php
/**
 * Sagnis pre-#6 manual channel release checks against sagnis.org channel feeds.
 *
 * Policy:
 * - Reads only the explicit selected channel's unsigned manual feed.
 * - Never compares against WordPress compatibility version and never offers another channel.
 * - Never populates WP core update_core offers and never auto-installs packages.
 * - Cached per channel; reads perform HTTP only from update checks/cards on the Updates screen.
 * - Signed pointers replace these manual feeds in #6 (#94).
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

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
 * Returns default or filtered manual feed URL for an explicit channel.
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
 * Validates feed URL against strict https host allowlist.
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
 * Performs a bounded GET with non-URL User-Agent and no body/cookies.
 */
function sagnis_release_http_get( $url, $accept = 'application/json' ) {
	if ( ! function_exists( 'wp_remote_get' ) || ( 'sagnis.org' !== strtolower( (string) ( parse_url( $url, PHP_URL_HOST ) ?: '' ) ) && ! sagnis_release_is_valid_github_url( $url ) && ! sagnis_release_is_valid_feed_url( $url ) ) ) {
		return array( 'error' => 'transport_error' );
	}
	$timeout = 8;
	$timeout = apply_filters( 'sagnis.update_http_timeout', $timeout );
	if ( ! is_numeric( $timeout ) || (float) $timeout <= 0 || (float) $timeout > 30 ) {
		$timeout = 8;
	}
	$version = function_exists( 'sagnis_version' ) ? sagnis_version() : '1.0.0';
	$response = wp_remote_get(
		$url,
		array(
			'timeout'           => (float) $timeout,
			'redirection'       => 2,
			'blocking'          => true,
			'reject_unsafe_urls' => true,
			'headers'           => array(
				'Accept'     => $accept,
				'User-Agent' => 'SagnisReleaseCheck/' . $version,
			),
		)
	);
	if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
		return array( 'error' => 'transport_error' );
	}
	if ( ! is_array( $response ) ) {
		return array( 'error' => 'transport_error' );
	}
	$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : (int) ( $response['response']['code'] ?? 0 );
	$body = function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : (string) ( $response['body'] ?? '' );
	if ( $code < 100 ) {
		return array( 'error' => 'transport_error' );
	}
	return array( 'body' => $body, 'code' => $code );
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
	$left = ltrim( (string) $left, '0' );
	$right = ltrim( (string) $right, '0' );
	if ( '' === $left ) { $left = '0'; }
	if ( '' === $right ) { $right = '0'; }
	$len_cmp = strlen( $left ) <=> strlen( $right );
	if ( 0 !== $len_cmp ) { return $len_cmp; }
	return strcmp( $left, $right );
}

/**
 * Normalizes one unsigned manual feed build record or returns null.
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
 * Finds highest validated build inside one channel feed only.
 */
function sagnis_find_latest_manual_release( $feed, $expected_channel ) {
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
 * Compatibility filter retained for legacy callers/tests. New discovery never uses global GitHub prerelease flags.
 */
function sagnis_release_include_prereleases() {
	$channel = function_exists( 'sagnis_get_update_channel' ) ? sagnis_get_update_channel() : '';
	$include = 'alpha' === $channel || 'beta' === $channel;
	return (bool) apply_filters( 'sagnis.update_include_prereleases', $include );
}

/**
 * Returns cached release data for selected channel without performing HTTP.
 */
function sagnis_release_cache_key( $channel ) {
	return 'sagnis_manual_release_feed_' . ( in_array( $channel, array( 'alpha', 'beta', 'stable' ), true ) ? $channel : 'none' );
}

function sagnis_get_cached_release_status( $channel = '' ) {
	if ( ! function_exists( 'get_site_transient' ) ) {
		return null;
	}
	if ( '' === $channel && function_exists( 'sagnis_get_update_channel' ) ) {
		$channel = sagnis_get_update_channel();
	}
	if ( '' === $channel ) {
		return null;
	}
	$cached = get_site_transient( sagnis_release_cache_key( $channel ) );
	if ( ! is_array( $cached ) || ! isset( $cached['checked_at'] ) || ( $cached['channel'] ?? '' ) !== $channel ) {
		return null;
	}
	return $cached;
}

/**
 * Fetches selected channel's manual feed, with per-channel cache.
 */
function sagnis_get_release_status( $force_refresh = false, $channel = '' ) {
	if ( '' === $channel && function_exists( 'sagnis_get_update_channel' ) ) {
		$channel = sagnis_get_update_channel();
	}
	if ( ! in_array( $channel, array( 'alpha', 'beta', 'stable' ), true ) ) {
		return array( 'ok' => false, 'channel_unset' => true, 'channel' => '', 'latest' => null, 'sha256' => null, 'http_code' => 0, 'checked_at' => time() );
	}

	$disabled = apply_filters( 'sagnis.disable_release_check', false );
	if ( $disabled ) {
		return array( 'ok' => false, 'disabled' => true, 'channel' => $channel, 'latest' => null, 'sha256' => null, 'http_code' => 0, 'checked_at' => time() );
	}

	$key = sagnis_release_cache_key( $channel );
	if ( $force_refresh && function_exists( 'delete_site_transient' ) ) {
		delete_site_transient( $key );
	}
	if ( ! $force_refresh ) {
		$cached = sagnis_get_cached_release_status( $channel );
		if ( null !== $cached ) {
			return $cached;
		}
	}

	$url  = sagnis_release_feed_url( $channel );
	$resp = '' !== $url ? sagnis_release_http_get( $url ) : array( 'error' => 'invalid_feed_url' );
	$result = array(
		'ok'         => false,
		'channel'    => $channel,
		'latest'     => null,
		'sha256'     => null,
		'http_code'  => isset( $resp['code'] ) ? (int) $resp['code'] : 0,
		'checked_at' => time(),
	);
	if ( ! isset( $resp['error'] ) && 200 === (int) ( $resp['code'] ?? 0 ) && strlen( (string) $resp['body'] ) <= 512 * 1024 ) {
		$decoded = json_decode( (string) $resp['body'], true );
		if ( is_array( $decoded ) && JSON_ERROR_NONE === json_last_error() && isset( $decoded['channel'] ) && $decoded['channel'] === $channel ) {
			$latest = sagnis_find_latest_manual_release( $decoded, $channel );
			$result['ok'] = true;
			$result['latest'] = $latest;
			if ( is_array( $latest ) ) {
				$result['sha256'] = $latest['sha256'];
			}
		}
	}

	$state = sagnis_release_display_state( $result );
	$ttl = in_array( $state, array( 'available', 'up-to-date' ), true ) || $result['ok'] ? 1800 : 1200;
	$ttl = apply_filters( 'sagnis.update_cache_ttl', $ttl, $result, $state );
	if ( ! is_numeric( $ttl ) || (int) $ttl <= 0 ) { $ttl = 1200; }
	if ( function_exists( 'set_site_transient' ) ) {
		set_site_transient( $key, $result, (int) $ttl );
	}
	return $result;
}

/**
 * Classifies verified feed result against installed base and Build ID.
 */
function sagnis_release_display_state( $result, $current_version = null, $current_build = null ) {
	if ( ! is_array( $result ) || empty( $result['ok'] ) ) {
		return 'unavailable';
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
	// A published timestamp build is newer than a development build of the same base.
	return ctype_digit( $target_build ) ? 'available' : 'up-to-date';
}

function sagnis_release_handle_force_check() {
	if ( ! isset( $_GET['force-check'] ) || '' === $_GET['force-check'] || '0' === $_GET['force-check'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}
	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'update_core' ) ) {
		return;
	}
	$channel = function_exists( 'sagnis_get_update_channel' ) ? sagnis_get_update_channel() : '';
	if ( function_exists( 'delete_site_transient' ) && '' !== $channel ) {
		delete_site_transient( sagnis_release_cache_key( $channel ) );
	}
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
	$label = (string) $entry['version'];
	if ( ! empty( $entry['build_id'] ) ) {
		$label .= ' (Build ' . $entry['build_id'] . ')';
	}
	return $label;
}

function sagnis_release_render_update_core_notice() {
	if ( 'update-core.php' !== sagnis_release_current_script() ) { return; }
	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'update_core' ) ) { return; }

	if ( function_exists( 'sagnis_get_update_channel' ) && '' === sagnis_get_update_channel() ) {
		echo sagnis_unset_channel_notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes fields.
		return;
	}

	$current = sagnis_version();
	$compat  = sagnis_wordpress_compatibility_version();
	$channel = sagnis_get_update_channel();
	$channel_label = function_exists( 'sagnis_channel_label' ) ? sagnis_channel_label( $channel ) : ucfirst( $channel );
	$result  = sagnis_get_release_status( false, $channel );
	$state   = sagnis_release_display_state( $result, $current );
	$latest  = isset( $result['latest'] ) && is_array( $result['latest'] ) ? $result['latest'] : null;
	$notice_class = 'up-to-date' === $state ? 'notice-success' : 'notice-info';

	if ( ! sagnis_branding_is_sagnis() ) {
		sagnis_release_render_neutral_update_core_notice( $current, $compat, $state, $latest, $result, $notice_class );
		return;
	}

	echo '<div class="notice ' . esc_attr( $notice_class ) . ' inline sagnis-release-card" style="padding:12px 16px; margin:5px 20px 2px 2px; overflow-wrap:anywhere;">';
	echo '<h2 class="title" style="margin-top:0; margin-bottom:8px;">' . esc_html__( 'Sagnis Core Updates', 'sagnis-admin' ) . '</h2>';
	if ( function_exists( 'sagnis_version_details_html' ) ) {
		echo sagnis_version_details_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes fields.
	}

	if ( 'available' === $state && $latest ) {
		echo '<p><strong>' . esc_html( sprintf( 'Sagnis %s is available on your %s channel.', $latest['version'], $channel_label ) ) . '</strong> ';
		echo esc_html( 'New build: ' . sagnis_release_target_label( $latest ) ) . '</p>';
	} elseif ( 'up-to-date' === $state ) {
		echo '<p>' . esc_html__( 'You are running the latest available build on your selected channel.', 'sagnis-admin' ) . '</p>';
	} elseif ( 'no-release' === $state ) {
		echo '<p>' . esc_html( sprintf( 'No published build is listed on your %s channel yet.', $channel_label ) ) . '</p>';
	} elseif ( ! empty( $result['disabled'] ) ) {
		echo '<p>' . esc_html__( 'Channel release checks are disabled by site configuration.', 'sagnis-admin' ) . '</p>';
	} else {
		echo '<p>' . esc_html( sprintf( '%s channel release feed is currently unavailable. Showing your installed version: %s.', $channel_label, $current ) ) . '</p>';
	}

	echo '<p style="margin:0.5em 0 0.25em;">' . esc_html( sprintf( 'Current Sagnis version: %s (WordPress compatibility %s)', $current, $compat ) ) . '</p>';
	if ( $latest ) {
		echo '<p><strong>' . esc_html( sprintf( 'Latest %s channel build: %s', $channel_label, sagnis_release_target_label( $latest ) ) ) . '</strong></p>';
		echo '<p><code style="overflow-wrap:anywhere;">' . esc_html( $latest['zip_name'] ) . '</code></p>';
		echo '<p>';
		echo '<a class="' . esc_attr( 'available' === $state ? 'button button-primary' : 'button' ) . '" href="' . esc_url( $latest['zip_url'] ) . '">' . esc_html( sprintf( 'Download Sagnis %s ZIP', $latest['version'] ) ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $latest['notes_url'] ) . '">' . esc_html__( 'Release notes', 'sagnis-admin' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $latest['checksum_url'] ) . '">' . esc_html__( 'SHA-256 checksum file', 'sagnis-admin' ) . '</a>';
		echo '</p>';
		echo '<p>' . esc_html( 'Published SHA-256: ' ) . '<code style="overflow-wrap:anywhere;">' . esc_html( (string) $result['sha256'] ) . '</code></p>';
		echo '<p><strong>' . esc_html__( 'Manual installation steps', 'sagnis-admin' ) . '</strong></p>';
		echo '<ol style="margin-left:1.5em; list-style:decimal;">';
		echo '<li>' . esc_html__( 'Back up your database and wp-content/ directory first.', 'sagnis-admin' ) . '</li>';
		echo '<li>' . esc_html__( 'Download the channel build ZIP and its .sha256 file, then verify SHA-256 before uploading.', 'sagnis-admin' ) . '</li>';
		$upgrade_link = function_exists( 'admin_url' ) ? admin_url( 'upgrade.php' ) : '';
		echo '<li>' . esc_html__( 'Unpack and replace core files while keeping wp-config.php and wp-content/ intact. Run the database upgrade if prompted:', 'sagnis-admin' );
		if ( '' !== $upgrade_link ) {
			echo ' <a href="' . esc_url( $upgrade_link ) . '">wp-admin/upgrade.php</a>.';
		} else {
			echo ' wp-admin/upgrade.php.';
		}
		echo '</li></ol>';
	}

	echo '<p style="color:#3D2D22;">' . esc_html__( 'WordPress.org core replacement, version checks, and auto-updates remain disabled. Plugin and theme updates continue independently.', 'sagnis-admin' );
	if ( ! empty( $result['checked_at'] ) ) {
		echo ' ' . esc_html( 'Channel check last run (UTC): ' . gmdate( 'Y-m-d H:i:s', (int) $result['checked_at'] ) . '.' );
	}
	echo '</p></div>';
}

function sagnis_release_render_neutral_update_core_notice( $current, $compat, $state, $latest, $result, $notice_class ) {
	$channel = sagnis_get_update_channel();
	$channel_label = function_exists( 'sagnis_channel_label' ) ? sagnis_channel_label( $channel ) : ucfirst( $channel );
	echo '<div class="notice ' . esc_attr( $notice_class ) . ' inline sagnis-release-card" style="padding:12px 16px; margin:5px 20px 2px 2px; overflow-wrap:anywhere;">';
	echo '<h2 class="title" style="margin-top:0; margin-bottom:8px;">' . esc_html__( 'Manual Core Updates', 'sagnis-admin' ) . '</h2>';
	if ( function_exists( 'sagnis_version_details_html' ) ) {
		echo sagnis_version_details_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes fields.
	}
	if ( 'available' === $state && $latest ) {
		echo '<p><strong>' . esc_html( sprintf( 'Release version %s is available for manual download.', $latest['version'] ) ) . '</strong> ' . esc_html( sagnis_release_target_label( $latest ) ) . '</p>';
	} elseif ( 'up-to-date' === $state ) {
		echo '<p>' . esc_html__( 'You are running the latest available build on your selected channel.', 'sagnis-admin' ) . '</p>';
	} elseif ( 'no-release' === $state ) {
		echo '<p>' . esc_html( sprintf( 'No published build is listed on the %s channel yet.', $channel_label ) ) . '</p>';
	} else {
		echo '<p>' . esc_html__( 'Release feed is currently unavailable. Showing your installed version below.', 'sagnis-admin' ) . '</p>';
	}
	echo '<p style="margin:0.5em 0 0.25em;">' . esc_html( sprintf( 'Installed release version: %s (WordPress compatibility %s)', $current, $compat ) ) . '</p>';
	if ( $latest ) {
		echo '<p><code style="overflow-wrap:anywhere;">' . esc_html( $latest['zip_name'] ) . '</code></p><p>';
		echo '<a class="' . esc_attr( 'available' === $state ? 'button button-primary' : 'button' ) . '" href="' . esc_url( $latest['zip_url'] ) . '">' . esc_html__( 'Download release ZIP', 'sagnis-admin' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $latest['notes_url'] ) . '">' . esc_html__( 'Release notes', 'sagnis-admin' ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $latest['checksum_url'] ) . '">' . esc_html__( 'SHA-256 checksum file', 'sagnis-admin' ) . '</a></p>';
		echo '<p>' . esc_html( 'SHA-256: ' ) . '<code style="overflow-wrap:anywhere;">' . esc_html( (string) $result['sha256'] ) . '</code></p>';
		echo '<p>' . esc_html__( 'Back up the site, verify SHA-256, and replace core files while keeping wp-config.php and wp-content/ intact. Run wp-admin/upgrade.php if prompted.', 'sagnis-admin' ) . '</p>';
	} else {
		echo '<p>' . esc_html__( 'Manual update: obtain the verified release ZIP and SHA-256 checksum from your release provider before uploading.', 'sagnis-admin' ) . '</p>';
	}
	echo '</div>';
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
