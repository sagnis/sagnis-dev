<?php
/**
 * Sagnis core release version checks against GitHub Releases (issue #22).
 *
 * Policy:
 * - Checks GitHub Releases (never WordPress.org) for Sagnis release versions.
 * - Compares against sagnis_version() only (never against $wp_version / WP 7.2).
 * - Uses /releases?per_page=10 instead of /releases/latest (which omits prereleases
 *   and 404s when only prereleases are published).
 * - Manual prerelease update model: never populates WP core `update_core` offers,
 *   never auto-installs core packages, and never changes auto-update protections.
 * - Caches successes for 12 hours and failures/no-release results for 20 minutes.
 * - Dashboard notices never perform HTTP requests and never fire on failure.
 *
 * All custom filters use the sagnis.* namespace per #33.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns the GitHub repository slug (owner/repo) to query for Sagnis releases.
 *
 * @return string
 */
function sagnis_release_update_repo() {
	$repo = 'sagnis/sagnis-dev';
	if ( defined( 'SAGNIS_UPDATE_REPO' ) && is_string( SAGNIS_UPDATE_REPO ) && '' !== SAGNIS_UPDATE_REPO ) {
		$repo = SAGNIS_UPDATE_REPO;
	}

	/** Filter sagnis.update_repo. */
	$repo = apply_filters( 'sagnis.update_repo', $repo );

	if ( ! is_string( $repo ) || ! preg_match( '/^[A-Za-z0-9][A-Za-z0-9-]{0,38}\/[A-Za-z0-9._-]{1,100}$/', $repo ) || false !== strpos( $repo, '..' ) ) {
		return 'sagnis/sagnis-dev';
	}

	return $repo;
}

/**
 * Returns the GitHub web base URL for the configured update repository.
 *
 * @return string
 */
function sagnis_release_github_web_url() {
	return 'https://github.com/' . sagnis_release_update_repo();
}

/**
 * Returns the GitHub Releases page URL for the configured update repository.
 *
 * @return string
 */
function sagnis_release_github_releases_url() {
	return sagnis_release_github_web_url() . '/releases';
}

/**
 * Returns the GitHub REST API base URL.
 *
 * @return string
 */
function sagnis_release_github_api_base() {
	$base = 'https://api.github.com';
	if ( defined( 'SAGNIS_GITHUB_API_BASE' ) && is_string( SAGNIS_GITHUB_API_BASE ) && '' !== SAGNIS_GITHUB_API_BASE ) {
		$base = SAGNIS_GITHUB_API_BASE;
	}

	/** Filter sagnis.update_api_base_url. */
	$base = apply_filters( 'sagnis.update_api_base_url', $base );

	return is_string( $base ) && '' !== $base ? rtrim( $base, '/' ) : 'https://api.github.com';
}

/**
 * Normalizes a release tag into a comparable Sagnis version (strips leading v).
 *
 * @param mixed $tag Release tag name.
 * @return string
 */
function sagnis_release_normalize_version( $tag ) {
	$tag = is_string( $tag ) ? trim( $tag ) : '';
	return (string) preg_replace( '/^v(?=\d)/i', '', $tag );
}

/**
 * Whether prerelease GitHub releases are included by default for this site.
 *
 * Defaults to true when the installed Sagnis version is an alpha/beta/rc build.
 *
 * @return bool
 */
function sagnis_release_include_prereleases() {
	$current = sagnis_version();
	$include = (bool) preg_match( '/-(?:alpha|beta|rc)(?:[.-]|\d|$)/i', $current );

	/** Filter sagnis.update_include_prereleases. */
	return (bool) apply_filters( 'sagnis.update_include_prereleases', $include, $current );
}

/**
 * Validates that a URL is an https URL on github.com (or a GitHub subdomain).
 *
 * Used for release notes and browser_download_url links from GitHub API data so
 * unexpected external hosts are never rendered as trusted update downloads.
 *
 * @param mixed $url URL to validate.
 * @return bool
 */
function sagnis_release_is_valid_github_url( $url ) {
	if ( ! is_string( $url ) || '' === $url ) {
		return false;
	}

	$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['scheme'] ) || empty( $parts['host'] ) || empty( $parts['path'] ) ) {
		return false;
	}

	if ( 'https' !== strtolower( (string) $parts['scheme'] ) ) {
		return false;
	}

	$host = strtolower( (string) $parts['host'] );
	return 'github.com' === $host || str_ends_with( $host, '.github.com' );
}

/**
 * Finds the best downloadable Sagnis release in a GitHub releases list (pure).
 *
 * - Ignores drafts and (unless included) prereleases.
 * - Ignores malformed/non-numeric version tags.
 * - Requires a matching sagnis-<version>.zip asset hosted on GitHub; releases
 *   without it are treated as unavailable for download and skipped.
 * - Attaches the sagnis-<version>.zip.sha256 asset URL when present.
 * - Returns the highest release according to version_compare().
 *
 * @param mixed $releases           Decoded GitHub releases array.
 * @param bool  $include_prereleases Whether to include prereleases.
 * @return array|null Best release record or null when none is usable.
 */
function sagnis_find_latest_sagnis_release( $releases, $include_prereleases ) {
	if ( ! is_array( $releases ) ) {
		return null;
	}

	$best = null;

	foreach ( $releases as $release ) {
		if ( ! is_array( $release ) || ! empty( $release['draft'] ) ) {
			continue;
		}

		$is_prerelease = ! empty( $release['prerelease'] );
		if ( $is_prerelease && ! $include_prereleases ) {
			continue;
		}

		$tag     = isset( $release['tag_name'] ) && is_string( $release['tag_name'] ) ? trim( $release['tag_name'] ) : '';
		$version = sagnis_release_normalize_version( $tag );
		if ( '' === $version || ! preg_match( '/^\d+(?:\.\d+)*/', $version ) ) {
			continue;
		}

		$assets     = isset( $release['assets'] ) && is_array( $release['assets'] ) ? $release['assets'] : array();
		$zip_name   = 'sagnis-' . $version . '.zip';
		$zip_url    = null;
		$zip_real   = $zip_name;
		$checksums  = array(
			'sagnis-' . $version . '.zip.sha256',
			'sagnis-' . $version . '.sha256',
		);
		$checksum_url = null;

		foreach ( $assets as $asset ) {
			if ( ! is_array( $asset ) || ! isset( $asset['name'] ) || ! is_string( $asset['name'] ) || empty( $asset['browser_download_url'] ) ) {
				continue;
			}
			$name = $asset['name'];
			if ( 0 === strcasecmp( $name, $zip_name ) && sagnis_release_is_valid_github_url( $asset['browser_download_url'] ) ) {
				$zip_url  = $asset['browser_download_url'];
				$zip_real = $name;
			}
			foreach ( $checksums as $cname ) {
				if ( null === $checksum_url && 0 === strcasecmp( $name, $cname ) && sagnis_release_is_valid_github_url( $asset['browser_download_url'] ) ) {
					$checksum_url = $asset['browser_download_url'];
				}
			}
		}

		if ( ! is_string( $zip_url ) || '' === $zip_url ) {
			continue;
		}

		$notes_url = isset( $release['html_url'] ) && sagnis_release_is_valid_github_url( $release['html_url'] )
			? $release['html_url']
			: sagnis_release_github_web_url() . '/releases/tag/' . rawurlencode( $tag );

		$candidate = array(
			'version'      => $version,
			'tag'          => $tag,
			'prerelease'   => $is_prerelease,
			'notes_url'    => $notes_url,
			'zip_url'      => $zip_url,
			'zip_name'     => $zip_real,
			'checksum_url' => $checksum_url,
		);

		if ( null === $best || version_compare( $candidate['version'], $best['version'], '>' ) ) {
			$best = $candidate;
		}
	}

	return $best;
}

/**
 * Classifies the current display state for a fetched/cached result (pure).
 *
 * Recomputed against the live sagnis_version() on every read so a manual ZIP
 * upgrade never leaves a stale "update available" banner from cache.
 *
 * @param array|null $result         Cached/fetched result data.
 * @param string     $current_version Installed Sagnis version.
 * @return string 'available', 'up-to-date', 'no-release', or 'unavailable'.
 */
function sagnis_release_display_state( $result, $current_version ) {
	if ( ! is_array( $result ) || empty( $result['ok'] ) ) {
		return 'unavailable';
	}

	$latest = isset( $result['latest'] ) && is_array( $result['latest'] ) ? $result['latest'] : null;
	if ( null === $latest || empty( $latest['version'] ) ) {
		return 'no-release';
	}

	return version_compare( $latest['version'], (string) $current_version, '>' ) ? 'available' : 'up-to-date';
}

/**
 * Performs a single GitHub HTTP GET with short timeout and identifying headers.
 *
 * Only called for api.github.com or GitHub release asset URLs. Not used for any
 * dashboard-only read.
 *
 * @param string $url    URL to fetch.
 * @param string $accept Accept header value.
 * @return array{body:string,code:int,error:string}|array{error:string} Simplified response.
 */
function sagnis_release_http_get( $url, $accept = 'application/vnd.github+json' ) {
	if ( ! function_exists( 'wp_remote_get' ) ) {
		return array( 'error' => 'transport_error' );
	}

	$timeout = 5;
	/** Filter sagnis.update_http_timeout (seconds). */
	$timeout = apply_filters( 'sagnis.update_http_timeout', $timeout );
	if ( ! is_numeric( $timeout ) || (float) $timeout <= 0 || (float) $timeout > 30 ) {
		$timeout = 5;
	}

	$response = wp_remote_get(
		$url,
		array(
			'timeout'           => (float) $timeout,
			'redirection'       => 2,
			'blocking'          => true,
			'reject_unsafe_urls' => true,
			'headers'           => array(
				'Accept'             => $accept,
				'X-GitHub-Api-Version' => '2022-11-28',
				'User-Agent'         => 'SagnisReleaseCheck/' . sagnis_version(),
			),
		)
	);

	if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
		return array( 'error' => 'transport_error' );
	}

	if ( ! is_array( $response ) ) {
		return array( 'error' => 'transport_error' );
	}

	$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : 0;
	$body = function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : '';
	if ( $code < 100 ) {
		return array( 'error' => 'transport_error' );
	}

	return array(
		'body' => $body,
		'code' => $code,
	);
}

/**
 * Fetches the SHA-256 hex digest text from a GitHub checksum asset URL.
 *
 * @param string $url Checksum asset download URL.
 * @return string|null 64-char lowercase hex digest or null when unavailable.
 */
function sagnis_release_fetch_checksum_hex( $url ) {
	if ( ! is_string( $url ) || '' === $url || ! sagnis_release_is_valid_github_url( $url ) ) {
		return null;
	}

	$resp = sagnis_release_http_get( $url, 'text/plain, */*' );
	if ( isset( $resp['error'] ) || ( $resp['code'] ?? 0 ) !== 200 || ! isset( $resp['body'] ) ) {
		return null;
	}

	$body = $resp['body'];
	if ( strlen( $body ) > 4096 ) {
		return null;
	}

	if ( preg_match( '/\b([a-f0-9]{64})\b/i', $body, $m ) ) {
		return strtolower( $m[1] );
	}

	return null;
}

/**
 * Returns cached release-check data without performing any HTTP requests.
 *
 * @return array|null Cached result array or null when not cached.
 */
function sagnis_get_cached_release_status() {
	if ( ! function_exists( 'get_site_transient' ) ) {
		return null;
	}

	$cached = get_site_transient( 'sagnis_github_core_releases' );
	return is_array( $cached ) && isset( $cached['checked_at'] ) ? $cached : null;
}

/**
 * Returns Sagnis release-check status from GitHub Releases, cached in a site transient.
 *
 * Caches successful checks for 12 hours and negative/error results for 20 minutes.
 *
 * @param bool $force_refresh Skip existing cache and perform a fresh check.
 * @return array Status data array with keys ok, latest, sha256, http_code, checked_at.
 */
function sagnis_get_release_status( $force_refresh = false ) {
	/** Filter sagnis.disable_release_check to disable outbound GitHub release version checks entirely. */
	$disabled = apply_filters( 'sagnis.disable_release_check', false );
	if ( $disabled ) {
		return array(
			'ok'         => false,
			'disabled'   => true,
			'latest'     => null,
			'sha256'     => null,
			'http_code'  => 0,
			'checked_at' => time(),
		);
	}

	if ( function_exists( 'delete_site_transient' ) && $force_refresh ) {
		delete_site_transient( 'sagnis_github_core_releases' );
	}

	$cached = sagnis_get_cached_release_status();
	if ( null !== $cached && ! $force_refresh ) {
		return $cached;
	}

	$api_url = sagnis_release_github_api_base() . '/repos/' . sagnis_release_update_repo() . '/releases?per_page=10';
	$resp    = sagnis_release_http_get( $api_url );

	$result = array(
		'ok'        => false,
		'latest'    => null,
		'sha256'    => null,
		'http_code' => isset( $resp['code'] ) ? (int) $resp['code'] : 0,
		'checked_at' => time(),
	);

	if ( isset( $resp['error'] ) || 200 !== (int) $resp['code'] ) {
		$result['ok'] = false;
	} else {
		$decoded = json_decode( (string) $resp['body'], true );
		if ( is_array( $decoded ) && JSON_ERROR_NONE === json_last_error() ) {
			$latest = sagnis_find_latest_sagnis_release( $decoded, sagnis_release_include_prereleases() );
			$result['ok']     = true;
			$result['latest'] = $latest;
			if ( is_array( $latest ) && ! empty( $latest['checksum_url'] ) ) {
				$result['sha256'] = sagnis_release_fetch_checksum_hex( $latest['checksum_url'] );
			}
		}
	}

	$current = sagnis_version();
	$state   = sagnis_release_display_state( $result, $current );

	$ttl = in_array( $state, array( 'available', 'up-to-date' ), true ) ? 43200 : 1200; // 12 hours / 20 minutes.
	/** Filter sagnis.update_cache_ttl. */
	$ttl = apply_filters( 'sagnis.update_cache_ttl', $ttl, $result, $state );
	if ( ! is_numeric( $ttl ) || (int) $ttl <= 0 ) {
		$ttl = 1200;
	}

	if ( function_exists( 'set_site_transient' ) ) {
		set_site_transient( 'sagnis_github_core_releases', $result, (int) $ttl );
	}

	return $result;
}

/**
 * Clears the Sagnis GitHub release cache on update-core.php?force-check=1.
 */
function sagnis_release_handle_force_check() {
	if ( ! isset( $_GET['force-check'] ) || '' === $_GET['force-check'] || '0' === $_GET['force-check'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended
		return;
	}

	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'update_core' ) ) {
		return;
	}

	if ( function_exists( 'delete_site_transient' ) ) {
		delete_site_transient( 'sagnis_github_core_releases' );
	}
}

/**
 * Returns the current script basename for admin screen checks.
 *
 * @return string
 */
function sagnis_release_current_script() {
	if ( function_exists( 'sagnis_current_script_basename' ) ) {
		$script = sagnis_current_script_basename();
		if ( is_string( $script ) && '' !== $script ) {
			return $script;
		}
	}

	global $pagenow;
	return isset( $pagenow ) && is_string( $pagenow ) ? $pagenow : '';
}

/**
 * Renders the Sagnis GitHub Releases status and manual download card on update-core.php.
 */
function sagnis_release_render_update_core_notice() {
	if ( 'update-core.php' !== sagnis_release_current_script() ) {
		return;
	}

	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'update_core' ) ) {
		return;
	}

	// New rollout model: channel is explicit and never inferred. Until #104 supplies
	// per-channel feeds, unset preferences render a prompt and no update offer.
	if ( function_exists( 'sagnis_get_update_channel' ) && '' === sagnis_get_update_channel() ) {
		echo sagnis_unset_channel_notice_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes every field.
		return;
	}

	$current  = sagnis_version();
	$compat   = sagnis_wordpress_compatibility_version();
	$result   = sagnis_get_release_status( false );
	$state    = sagnis_release_display_state( $result, $current );
	$latest   = isset( $result['latest'] ) && is_array( $result['latest'] ) ? $result['latest'] : null;
	$rel_url  = sagnis_release_github_releases_url();

	$notice_class = 'notice-info';
	if ( 'up-to-date' === $state ) {
		$notice_class = 'notice-success';
	}

	if ( ! sagnis_branding_is_sagnis() ) {
		sagnis_release_render_neutral_update_core_notice( $current, $compat, $state, $latest, $result, $notice_class );
		return;
	}

	echo '<div class="notice ' . esc_attr( $notice_class ) . ' inline sagnis-release-card" style="padding:12px 16px; margin:5px 20px 2px 2px;">';
	echo '<h2 class="title" style="margin-top:0; margin-bottom:8px;">' . esc_html( __( 'Sagnis Core Updates', 'sagnis-admin' ) ) . '</h2>';
	if ( function_exists( 'sagnis_version_details_html' ) ) {
		echo sagnis_version_details_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes every field.
	}

	if ( 'available' === $state && $latest ) {
		echo '<p><strong>' . esc_html( sprintf( 'Sagnis %s is available for manual download.', $latest['version'] ) ) . '</strong> ';
		echo esc_html( sprintf( 'You are running Sagnis %s (WordPress compatibility %s).', $current, $compat ) ) . '</p>';
	} elseif ( 'up-to-date' === $state ) {
		echo '<p>' . esc_html( 'You are running the latest available Sagnis release.' ) . '</p>';
	} elseif ( ! empty( $result['disabled'] ) ) {
		echo '<p>' . esc_html( 'GitHub release version checks are disabled by site configuration. Current Sagnis version: ' . $current . '.' ) . ' ';
		echo '<a href="' . esc_url( $rel_url ) . '">' . esc_html( 'Open GitHub Releases' ) . '</a>.</p>';
	} else {
		// Covers transport errors, non-200 (404/403/etc.), invalid JSON, and no downloadable ZIP asset.
		echo '<p>' . esc_html( 'Sagnis version check is currently unavailable (or no public releases are published yet). Showing your installed version: ' . $current . '.' ) . ' ';
		echo '<a href="' . esc_url( $rel_url ) . '">' . esc_html( 'Open GitHub Releases' ) . '</a>.</p>';
	}

	echo '<p style="margin:0.5em 0 0.25em;">' . esc_html( sprintf( 'Current Sagnis version: %s (WordPress compatibility %s)', $current, $compat ) ) . '</p>';
	if ( $latest ) {
		$label = 'Latest Sagnis release on GitHub: ' . $latest['version'] . ( ! empty( $latest['prerelease'] ) ? ' (prerelease)' : '' );
		echo '<p style="margin:0.25em 0 0.75em;">' . esc_html( $label ) . '</p>';
	}

	if ( $latest ) {
		echo '<p>';
		$btn_class = 'available' === $state ? 'button button-primary' : 'button';
		echo '<a class="' . esc_attr( $btn_class ) . '" href="' . esc_url( $latest['zip_url'] ) . '">' . esc_html( sprintf( 'Download Sagnis %s ZIP', $latest['version'] ) ) . '</a> ';
		echo '<a class="button" href="' . esc_url( $latest['notes_url'] ) . '">' . esc_html( 'Release notes' ) . '</a>';
		if ( ! empty( $latest['checksum_url'] ) ) {
			echo ' <a class="button" href="' . esc_url( $latest['checksum_url'] ) . '">' . esc_html( 'SHA-256 checksum file' ) . '</a>';
		}
		echo '</p>';

		if ( ! empty( $result['sha256'] ) ) {
			echo '<p>' . esc_html( 'Published SHA-256 for ' . $latest['zip_name'] . ': ' ) . '<code>' . esc_html( $result['sha256'] ) . '</code></p>';
		}

		echo '<p><strong>' . esc_html( 'Manual installation steps (prerelease policy):' ) . '</strong></p>';
		echo '<ol style="margin-left:1.5em; list-style:decimal;">';
		echo '<li>' . esc_html( 'Back up your database and wp-content/ directory first.' ) . '</li>';
		echo '<li>' . esc_html( 'Download the Sagnis release ZIP above' . ( ! empty( $latest['checksum_url'] ) ? ' and its .sha256 checksum file' : '' ) . ' from GitHub Releases.' ) . '</li>';
		if ( ! empty( $latest['checksum_url'] ) || ! empty( $result['sha256'] ) ) {
			echo '<li>' . esc_html( 'Verify the archive checksum (for example: shasum -a 256 ' . $latest['zip_name'] . ' and compare the hex digest above or in the .sha256 file).' ) . '</li>';
		}
		echo '<li>';
		$upgrade_link = function_exists( 'admin_url' ) ? admin_url( 'upgrade.php' ) : '';
		if ( '' !== $upgrade_link ) {
			echo esc_html( 'Unpack the ZIP and upload the core files to your site, keeping your existing wp-content/ folder and wp-config.php intact (replace upstream WordPress core files with Sagnis core files). Then visit ' ) . '<a href="' . esc_url( $upgrade_link ) . '">' . esc_html( 'wp-admin/upgrade.php' ) . '</a>' . esc_html( ' if prompted to update the database.' );
		} else {
			echo esc_html( 'Unpack the ZIP and upload the core files to your site, keeping your existing wp-content/ folder and wp-config.php intact (replace upstream WordPress core files with Sagnis core files). Then run wp-admin/upgrade.php if prompted to update the database.' );
		}
		echo '</li>';
		echo '</ol>';
	}

	echo '<p style="color:#3D2D22;">';
	echo esc_html( 'Core auto-updates and WordPress.org core version checks are disabled so upstream WordPress packages cannot overwrite Sagnis. Plugin and theme update checks below still work normally.' );
	if ( ! empty( $result['checked_at'] ) ) {
		echo ' ' . esc_html( 'Sagnis release check last run (UTC): ' . gmdate( 'Y-m-d H:i:s', (int) $result['checked_at'] ) . '.' );
	}
	echo '</p>';

	echo '</div>';
}

/**
 * Renders the neutral white-label manual-update card on update-core.php.
 *
 * Keeps the manual update policy and release/compatibility version facts clear.
 * Only direct functional GitHub Releases download asset links (ZIP and SHA-256
 * checksum file, when a release is known) remain — labeled neutrally, with no
 * generic GitHub repository links, sagnis.org links, or Sagnis logos.
 *
 * @param string      $current      Installed release version.
 * @param string      $compat       WordPress compatibility version.
 * @param string      $state        Release display state.
 * @param array|null  $latest       Latest release record or null.
 * @param array       $result       Cached/fetched release status.
 * @param string      $notice_class Notice CSS class.
 */
function sagnis_release_render_neutral_update_core_notice( $current, $compat, $state, $latest, $result, $notice_class ) {
	echo '<div class="notice ' . esc_attr( $notice_class ) . ' inline sagnis-release-card" style="padding:12px 16px; margin:5px 20px 2px 2px;">';
	echo '<h2 class="title" style="margin-top:0; margin-bottom:8px;">' . esc_html( 'Manual Core Updates' ) . '</h2>';
	if ( function_exists( 'sagnis_version_details_html' ) ) {
		echo sagnis_version_details_html(); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- helper escapes every field.
	}

	if ( 'available' === $state && $latest ) {
		echo '<p><strong>' . esc_html( sprintf( 'Release version %s is available for manual download.', $latest['version'] ) ) . '</strong> ';
		echo esc_html( sprintf( 'You are running release version %s (WordPress compatibility %s).', $current, $compat ) ) . '</p>';
	} elseif ( 'up-to-date' === $state ) {
		echo '<p>' . esc_html( 'You are running the latest available release version.' ) . '</p>';
	} elseif ( ! empty( $result['disabled'] ) ) {
		echo '<p>' . esc_html( 'Release version checks are disabled by site configuration. Installed release version: ' . $current . '.' ) . '</p>';
	} else {
		echo '<p>' . esc_html( 'Release version check is currently unavailable (or no public releases are published yet). Installed release version: ' . $current . '.' ) . '</p>';
	}

	echo '<p style="margin:0.5em 0 0.25em;">' . esc_html( sprintf( 'Installed release version: %s (WordPress compatibility %s)', $current, $compat ) ) . '</p>';
	if ( $latest ) {
		$label = 'Latest release version on GitHub: ' . $latest['version'] . ( ! empty( $latest['prerelease'] ) ? ' (prerelease)' : '' );
		echo '<p style="margin:0.25em 0 0.75em;">' . esc_html( $label ) . '</p>';
	}

	if ( $latest ) {
		echo '<p>';
		$btn_class = 'available' === $state ? 'button button-primary' : 'button';
		echo '<a class="' . esc_attr( $btn_class ) . '" href="' . esc_url( $latest['zip_url'] ) . '">' . esc_html( 'Download release ZIP' ) . '</a>';
		if ( ! empty( $latest['checksum_url'] ) ) {
			echo ' <a class="button" href="' . esc_url( $latest['checksum_url'] ) . '">' . esc_html( 'SHA-256 checksum file' ) . '</a>';
		}
		echo '</p>';

		if ( ! empty( $result['sha256'] ) ) {
			echo '<p>' . esc_html( 'Published SHA-256 checksum for the release ZIP: ' ) . '<code>' . esc_html( $result['sha256'] ) . '</code></p>';
		}

		echo '<p><strong>' . esc_html( 'Manual installation steps:' ) . '</strong></p>';
		echo '<ol style="margin-left:1.5em; list-style:decimal;">';
		echo '<li>' . esc_html( 'Back up your database and wp-content/ directory first.' ) . '</li>';
		echo '<li>' . esc_html( 'Download the release ZIP above' . ( ! empty( $latest['checksum_url'] ) ? ' and its .sha256 checksum file' : '' ) . ' from GitHub Releases.' ) . '</li>';
		if ( ! empty( $latest['checksum_url'] ) || ! empty( $result['sha256'] ) ) {
			echo '<li>' . esc_html( 'Verify the SHA-256 checksum of the downloaded release ZIP (for example with shasum -a 256) and compare it with the hex digest above or in the .sha256 file.' ) . '</li>';
		}
		echo '<li>';
		$upgrade_link = function_exists( 'admin_url' ) ? admin_url( 'upgrade.php' ) : '';
		if ( '' !== $upgrade_link ) {
			echo esc_html( 'Unpack the ZIP and upload the core files to your site, keeping your existing wp-content/ folder and wp-config.php intact (replace upstream WordPress core files with the release core files). Then visit ' ) . '<a href="' . esc_url( $upgrade_link ) . '">' . esc_html( 'wp-admin/upgrade.php' ) . '</a>' . esc_html( ' if prompted to update the database.' );
		} else {
			echo esc_html( 'Unpack the ZIP and upload the core files to your site, keeping your existing wp-content/ folder and wp-config.php intact (replace upstream WordPress core files with the release core files). Then run wp-admin/upgrade.php if prompted to update the database.' );
		}
		echo '</li>';
		echo '</ol>';
	} else {
		echo '<p>' . esc_html( 'Manual update: obtain the verified release ZIP and its SHA-256 checksum from your release provider, verify the checksum, then upload the core files over the existing installation (keeping wp-content/ and wp-config.php intact) and run wp-admin/upgrade.php if prompted.' ) . '</p>';
	}

	echo '<p style="color:#3D2D22;">';
	echo esc_html( 'Core auto-updates and WordPress.org core version checks are disabled so upstream WordPress packages cannot overwrite this installation. Plugin and theme update checks below still work normally.' );
	if ( ! empty( $result['checked_at'] ) ) {
		echo ' ' . esc_html( 'Release check last run (UTC): ' . gmdate( 'Y-m-d H:i:s', (int) $result['checked_at'] ) . '.' );
	}
	echo '</p>';

	echo '</div>';
}

/**
 * Renders a lightweight dashboard notice only when a cached newer Sagnis release exists.
 *
 * Never performs HTTP requests and never displays anything on failed checks.
 */
function sagnis_release_render_dashboard_notice() {
	if ( 'index.php' !== sagnis_release_current_script() ) {
		return;
	}

	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'update_core' ) ) {
		return;
	}

	$show = true;
	/** Filter sagnis.dashboard_update_notice. */
	$show = apply_filters( 'sagnis.dashboard_update_notice', $show );
	if ( ! $show ) {
		return;
	}

	$cached = sagnis_get_cached_release_status();
	$state  = sagnis_release_display_state( $cached, sagnis_version() );
	if ( 'available' !== $state || empty( $cached['latest']['version'] ) ) {
		return;
	}

	$link = function_exists( 'self_admin_url' ) ? self_admin_url( 'update-core.php' ) : 'update-core.php';
	if ( ! sagnis_branding_is_sagnis() ) {
		echo '<div class="notice notice-info sagnis-release-dashboard-notice">';
		echo '<p>' . esc_html( sprintf( 'A new release version (%s) is available for manual download (you are running %s). ', $cached['latest']['version'], sagnis_version() ) ) . '<a href="' . esc_url( $link ) . '">' . esc_html( 'Review on the Updates screen' ) . '</a></p>';
		echo '</div>';
		return;
	}

	echo '<div class="notice notice-info sagnis-release-dashboard-notice">';
	echo '<p>' . esc_html( sprintf( 'Sagnis %s is available for manual download (you are running Sagnis %s). ', $cached['latest']['version'], sagnis_version() ) ) . '<a href="' . esc_url( $link ) . '">' . esc_html( 'Review on the Sagnis Updates screen' ) . '</a></p>';
	echo '</div>';
}

add_action( 'load-update-core.php', 'sagnis_release_handle_force_check' );
add_action( 'admin_notices', 'sagnis_release_render_dashboard_notice' );
