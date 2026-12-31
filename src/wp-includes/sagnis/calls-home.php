<?php
/**
 * Sagnis outbound WordPress.org call-home minimization and request gates.
 *
 * Hooks-first policy for issue #11:
 * - Rewrites User-Agent and strips identifying headers on all wordpress.org requests.
 * - Sends only the required plugins/themes map (slug key => Version) on update checks,
 *   omitting locale, active lists, translations metadata, and update_stats, and
 *   excluding plugins/themes with a non-WordPress.org Update URI.
 * - Blocks narrow, non-essential WordPress.org endpoints (checksums, community events,
 *   Serve Happy, Browse Happy, news feeds). Core language packs (restored in #74),
 *   plugin/theme update checks, info APIs, packages, and downloads are
 *   never blocked here (core version-check blocking remains in core-updates.php).
 * - Replaces the Serve Happy remote check with a local, documented PHP version policy.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Determines whether a hostname belongs to wordpress.org or a subdomain.
 *
 * @param string $host Hostname.
 * @return bool
 */
function sagnis_calls_home_is_wporg_host( $host ) {
	$host = strtolower( (string) $host );
	return 'wordpress.org' === $host || str_ends_with( $host, '.wordpress.org' );
}

/**
 * Returns the clean Sagnis User-Agent used for WordPress.org requests.
 *
 * Contains no site URL (home_url/site_url) and no visitor browser fingerprint.
 *
 * @return string
 */
function sagnis_calls_home_user_agent() {
	$default = sprintf(
		'Sagnis/%s (WordPress/%s compat)',
		sagnis_version(),
		sagnis_wordpress_compatibility_version()
	);

	$ua = (string) apply_filters( 'sagnis.calls_home_user_agent', $default );
	// Never allow a URL to sneak back into the WordPress.org User-Agent via filters.
	if ( str_contains( $ua, '://' ) ) {
		return $default;
	}

	return $ua;
}

/**
 * Rewrites the default WP_Http User-Agent on WordPress.org requests.
 *
 * Runs on http_headers_useragent after core sets WordPress/<ver>; <home_url>.
 * Non-WordPress.org User-Agents are returned unchanged.
 *
 * @param string $user_agent Default User-Agent.
 * @param string $url        Request URL.
 * @return string
 */
function sagnis_filter_wporg_default_user_agent( $user_agent, $url = '' ) {
	$parts = wp_parse_url( (string) $url );
	$host  = isset( $parts['host'] ) ? (string) $parts['host'] : '';

	if ( sagnis_calls_home_is_wporg_host( $host ) ) {
		return sagnis_calls_home_user_agent();
	}

	return $user_agent;
}

/**
 * Determines whether a plugin updates from WordPress.org (default rule + filter).
 *
 * Plugins declaring a non-WordPress.org Update URI header do not update from
 * WordPress.org and are never included in outbound update-check reports.
 *
 * @param string $plugin_file Plugin file key (e.g. akismet/akismet.php).
 * @param array  $data        Plugin header data.
 * @return bool
 */
function sagnis_plugin_updates_from_wporg( $plugin_file, $data ) {
	$update_uri = isset( $data['UpdateURI'] ) ? trim( (string) $data['UpdateURI'] ) : '';
	$from_wporg = true;

	if ( '' !== $update_uri ) {
		$host       = wp_parse_url( $update_uri, PHP_URL_HOST );
		$from_wporg = is_string( $host ) && sagnis_calls_home_is_wporg_host( $host );
	}

	return (bool) apply_filters( 'sagnis.plugin_updates_from_wporg', $from_wporg, $plugin_file, $data );
}

/**
 * Determines whether a theme updates from WordPress.org (default rule + filter).
 *
 * @param string $stylesheet Theme stylesheet/slug key.
 * @param array  $data       Theme header data.
 * @return bool
 */
function sagnis_theme_updates_from_wporg( $stylesheet, $data ) {
	$update_uri = isset( $data['UpdateURI'] ) ? trim( (string) $data['UpdateURI'] ) : '';
	$from_wporg = true;

	if ( '' !== $update_uri ) {
		$host       = wp_parse_url( $update_uri, PHP_URL_HOST );
		$from_wporg = is_string( $host ) && sagnis_calls_home_is_wporg_host( $host );
	}

	return (bool) apply_filters( 'sagnis.theme_updates_from_wporg', $from_wporg, $stylesheet, $data );
}

/**
 * Builds the strict minimal plugin update-check POST body.
 *
 * Sends only the `plugins` map ({file: {"Version"}}) plus the non-identifying
 * response-shape flag `all=true`. The API omits the `no_update` key when `all` is
 * not `true`, and core wp_update_plugins() unconditionally assigns
 * `$response['no_update']` before array_walk() (wp-includes/update.php:505,607),
 * which fatals on null without this flag. No locale, active list, translations
 * metadata, or update_stats fields are sent.
 *
 * Only wp.org-sourced plugins are included. Core's local $plugins array is not
 * modified, so custom Update URI handlers in core (update_plugins_{$hostname})
 * still run locally with full plugin headers.
 *
 * @param array $body Original HTTP POST body array (used only as input).
 * @return array Minimal body containing plugins and all fields.
 */
function sagnis_minimize_plugin_update_body( $body ) {
	$decoded = json_decode( (string) ( $body['plugins'] ?? '' ), true );
	$plugins = array();

	if ( is_array( $decoded ) && isset( $decoded['plugins'] ) && is_array( $decoded['plugins'] ) ) {
		foreach ( $decoded['plugins'] as $file => $data ) {
			if ( is_array( $data ) && sagnis_plugin_updates_from_wporg( (string) $file, $data ) ) {
				$plugins[ (string) $file ] = array(
					'Version' => (string) ( $data['Version'] ?? '' ),
				);
			}
		}
	}

	return array(
		'plugins' => wp_json_encode( array( 'plugins' => $plugins ) ),
		'all'     => wp_json_encode( true ),
	);
}

/**
 * Builds the strict minimal theme update-check POST body (themes field only).
 *
 * @param array $body Original HTTP POST body array.
 * @return array Minimal body containing only the themes field.
 */
function sagnis_minimize_theme_update_body( $body ) {
	$decoded = json_decode( (string) ( $body['themes'] ?? '' ), true );
	$themes  = array();

	if ( is_array( $decoded ) && isset( $decoded['themes'] ) && is_array( $decoded['themes'] ) ) {
		foreach ( $decoded['themes'] as $stylesheet => $data ) {
			if ( is_array( $data ) && sagnis_theme_updates_from_wporg( (string) $stylesheet, $data ) ) {
				$themes[ (string) $stylesheet ] = array(
					'Version' => (string) ( $data['Version'] ?? '' ),
				);
			}
		}
	}

	return array(
		'themes' => wp_json_encode( array( 'themes' => $themes ) ),
	);
}

/**
 * Extracts lowercase host and raw path parts from a URL (false-safe on parse failure).
 *
 * @param mixed $url URL to parse.
 * @return array{0:string,1:string} [ host, path ]
 */
function sagnis_calls_home_url_host_path( $url ) {
	$parts = wp_parse_url( (string) $url );
	$host  = strtolower( isset( $parts['host'] ) ? (string) $parts['host'] : '' );
	$path  = isset( $parts['path'] ) ? (string) $parts['path'] : '';
	return array( $host, $path );
}

/**
 * Sanitizes HTTP args for WordPress.org requests at priority 20 (after identity.php at 10).
 *
 * - Replaces User-Agent (including 'Sagnis/x; WordPress/y; home_url' from identity.php and
 *   core's WordPress/x; home_url) with a clean non-URL Sagnis User-Agent on *.wordpress.org.
 * - Removes wp_install and wp_blog headers case-insensitively.
 * - Minimizes plugin/theme update-check bodies to wp.org items Version-only, and translation API locale metadata.
 *
 * @param array  $parsed_args HTTP request arguments.
 * @param string $url         Request URL.
 * @return array
 */
function sagnis_filter_wporg_http_request_args( $parsed_args, $url ) {
	if ( ! is_array( $parsed_args ) ) {
		return $parsed_args;
	}

	list( $host, $path ) = sagnis_calls_home_url_host_path( $url );

	if ( ! sagnis_calls_home_is_wporg_host( $host ) ) {
		return $parsed_args;
	}

	$clean_ua                       = sagnis_calls_home_user_agent();
	$parsed_args['user-agent']      = $clean_ua;

	if ( isset( $parsed_args['headers'] ) && is_array( $parsed_args['headers'] ) ) {
		foreach ( array_keys( $parsed_args['headers'] ) as $header_key ) {
			$lower = strtolower( (string) $header_key );
			if ( 'wp_install' === $lower || 'wp_blog' === $lower ) {
				unset( $parsed_args['headers'][ $header_key ] );
			} elseif ( 'user-agent' === $lower ) {
				$parsed_args['headers'][ $header_key ] = $clean_ua;
			}
		}
	}

	if ( 'api.wordpress.org' === $host && isset( $parsed_args['body'] ) && is_array( $parsed_args['body'] ) ) {
		if ( str_starts_with( $path, '/plugins/update-check/' ) ) {
			$parsed_args['body'] = sagnis_minimize_plugin_update_body( $parsed_args['body'] );
		} elseif ( str_starts_with( $path, '/themes/update-check/' ) ) {
			$parsed_args['body'] = sagnis_minimize_theme_update_body( $parsed_args['body'] );
		} elseif ( preg_match( '#^/translations/(?:core|plugins|themes)/1\.0/#', $path ) ) {
			$is_core_translation = str_starts_with( $path, '/translations/core/' );
			$clean_body         = array(
				'locale' => sagnis_minimized_translation_locale( $parsed_args['body']['locale'] ?? '' ),
			);
			foreach ( array( 'wp_version', 'version' ) as $key ) {
				if ( isset( $parsed_args['body'][ $key ] ) && is_scalar( $parsed_args['body'][ $key ] ) ) {
					$clean_body[ $key ] = (string) $parsed_args['body'][ $key ];
				}
			}
			if ( ! $is_core_translation && isset( $parsed_args['body']['slug'] ) && is_scalar( $parsed_args['body']['slug'] ) ) {
				$clean_body['slug'] = (string) $parsed_args['body']['slug'];
			}
			$parsed_args['body'] = $clean_body;
		}
	}

	return $parsed_args;
}

/**
 * Determines whether the current request is an administrator viewing Import.
 *
 * Used to allow core/importers/1.1 only on the Import screen and never on cron,
 * AJAX, or background page loads.
 *
 * @return bool
 */
function sagnis_calls_home_is_import_screen_request() {
	if ( function_exists( 'is_admin' ) && ! is_admin() ) {
		return false;
	}

	if ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || ( defined( 'DOING_CRON' ) && DOING_CRON ) ) {
		return false;
	}

	if ( function_exists( 'wp_doing_ajax' ) && wp_doing_ajax() ) {
		return false;
	}

	if ( function_exists( 'sagnis_current_script_basename' ) ) {
		$script = sagnis_current_script_basename();
	} else {
		global $pagenow;
		$script = isset( $pagenow ) ? (string) $pagenow : '';
	}

	if ( 'import.php' !== $script ) {
		return false;
	}

	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'import' ) ) {
		return false;
	}

	return true;
}

/**
 * Blocks narrow non-essential WordPress.org HTTP endpoints.
 *
 * Registered at priority 20 so it never conflicts with core-updates.php (priority 10,
 * which handles /core/version-check). Never blocks /plugins/update-check,
 * /themes/update-check, /plugins/info, /themes/info, translation APIs, or package
 * downloads on downloads.wordpress.org (core PHP /release/ packages are blocked in core-updates.php).
 *
 * @param false|array|WP_Error $pre         Preemptive HTTP response.
 * @param array                $parsed_args HTTP request arguments.
 * @param string               $url         Request URL.
 * @return false|array|WP_Error
 */
function sagnis_block_unnecessary_wporg_http_requests( $pre, $parsed_args, $url ) {
	unset( $parsed_args );

	if ( false !== $pre || ! is_string( $url ) || '' === $url ) {
		return $pre;
	}

	list( $host, $path ) = sagnis_calls_home_url_host_path( $url );

	if ( ! sagnis_calls_home_is_wporg_host( $host ) ) {
		return $pre;
	}

	if ( 'api.wordpress.org' === $host ) {
		if ( str_starts_with( $path, '/core/checksums' ) ) {
			return new WP_Error( 'sagnis_core_checksums_blocked', 'Upstream core checksums are disabled on Sagnis.' );
		}

		if ( str_starts_with( $path, '/events/' ) || '/events' === $path ) {
			return new WP_Error( 'sagnis_community_events_blocked', 'WordPress.org community events lookups are disabled on Sagnis.' );
		}

		if ( str_starts_with( $path, '/core/serve-happy' ) ) {
			return new WP_Error( 'sagnis_serve_happy_blocked', 'Sagnis uses a local PHP version policy instead of Serve Happy.' );
		}

		if ( str_starts_with( $path, '/core/browse-happy' ) ) {
			return new WP_Error( 'sagnis_browse_happy_blocked', 'Browse Happy browser checks are disabled on Sagnis.' );
		}

		if ( ( str_starts_with( $path, '/core/importers/' ) || '/core/importers' === $path ) && ! sagnis_calls_home_is_import_screen_request() ) {
			return new WP_Error( 'sagnis_importers_api_restricted', 'Core importers are only fetched on the admin Import screen.' );
		}
	}

	// Dashboard RSS news feeds (wordpress.org/news and planet.wordpress.org).
	if ( in_array( $host, array( 'wordpress.org', 'www.wordpress.org' ), true ) && str_starts_with( $path, '/news/feed' ) ) {
		return new WP_Error( 'sagnis_news_feed_blocked', 'WordPress.org news feeds are disabled on Sagnis.' );
	}

	if ( 'planet.wordpress.org' === $host && str_starts_with( $path, '/feed' ) ) {
		return new WP_Error( 'sagnis_planet_feed_blocked', 'Planet WordPress feeds are disabled on Sagnis.' );
	}

	return $pre;
}

/**
 * Preempts the Serve Happy site transient with a local Sagnis PHP version policy.
 *
 * Because core's wp_check_php_version() checks get_site_transient( 'php_check_' . md5( PHP_VERSION ) )
 * before making any HTTP request, returning an array from pre_site_transient_php_check_<hash>
 * prevents the Serve Happy network request entirely.
 *
 * Policy defaults (both filterable):
 * - Minimum required PHP: $required_php_version from version.php (7.4 for WP 7.2 compat), filter sagnis.minimum_php_version.
 * - Recommended PHP: 8.3 (matches readme.html), filter sagnis.recommended_php_version.
 * - is_supported / is_acceptable: PHP_VERSION >= minimum required ($required_php_version).
 * - is_secure: PHP_VERSION >= 8.3, filter sagnis.secure_php_version.
 *
 * @param mixed  $pre       Preemptive transient value (false when no earlier filter matched).
 * @param string $transient Transient name.
 * @return array
 */
function sagnis_local_php_version_policy( $pre = false, $transient = '' ) {
	unset( $pre, $transient );

	global $required_php_version;
	$default_min = isset( $required_php_version ) && is_string( $required_php_version ) && '' !== $required_php_version ? $required_php_version : '7.4';

	$min_version         = (string) apply_filters( 'sagnis.minimum_php_version', $default_min );
	$recommended_version = (string) apply_filters( 'sagnis.recommended_php_version', '8.3' );
	$secure_version      = (string) apply_filters( 'sagnis.secure_php_version', '8.3' );

	$is_acceptable = version_compare( PHP_VERSION, $min_version, '>=' );

	$policy = array(
		'current_version'     => PHP_VERSION,
		'recommended_version' => $recommended_version,
		'is_supported'        => $is_acceptable,
		'is_secure'           => version_compare( PHP_VERSION, $secure_version, '>=' ),
		'is_acceptable'       => $is_acceptable,
	);

	return (array) apply_filters( 'sagnis.php_version_policy', $policy, PHP_VERSION );
}

/**
 * Sanitizes a locale value for minimized translation API bodies.
 *
 * Allows standard locale tokens such as en_US, de_DE, de_DE_formal, sr_Latn_RS;
 * falls back to en_US for empty or malformed values.
 *
 * @param mixed $locale Incoming locale value.
 * @return string
 */
function sagnis_minimized_translation_locale( $locale ) {
	if ( is_string( $locale ) && '' !== $locale ) {
		$clean = preg_replace( '/[^A-Za-z0-9_-]/', '', $locale );
		if ( is_string( $clean ) && 1 === preg_match( '/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]+){0,3}$/', $clean ) ) {
			return $clean;
		}
	}

	return 'en_US';
}

/**
 * Finds an unsafe file entry in an unpacked core language pack source directory.
 *
 * Official WordPress core language packs contain only root-level .mo, .po, and
 * translation .json script files. Symlinks and any other file extensions (such as
 * .php or executables) cause rejection before destination copy. Returns null when
 * the source is safe or not a local directory accessible to PHP (remote FS method).
 *
 * @param string $dir Unpacked package source directory.
 * @return string|null Path of first unsafe entry found, or null when safe.
 */
function sagnis_core_language_pack_find_unsafe_entry( $dir ) {
	if ( ! is_string( $dir ) || '' === $dir || ! is_dir( $dir ) ) {
		return null;
	}

	$base_real = realpath( $dir );
	if ( false === $base_real ) {
		return $dir;
	}

	$allowed_exts = (array) apply_filters( 'sagnis.core_language_pack_allowed_extensions', array( 'mo', 'po', 'json' ) );
	$allowed_exts = array_map( 'strtolower', array_filter( $allowed_exts, 'is_string' ) );

	$iterator = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::LEAVES_ONLY,
		RecursiveIteratorIterator::CATCH_GET_CHILD
	);

	foreach ( $iterator as $file ) {
		if ( ! $file instanceof SplFileInfo ) {
			continue;
		}
		$path = $file->getPathname();
		if ( $file->isLink() ) {
			return $path;
		}
		if ( $file->isDir() ) {
			continue;
		}
		$real = realpath( $path );
		if ( false === $real || ( $real !== $base_real && ! str_starts_with( $real, $base_real . DIRECTORY_SEPARATOR ) ) ) {
			return $path;
		}
		$ext = strtolower( (string) pathinfo( $path, PATHINFO_EXTENSION ) );
		if ( ! in_array( $ext, $allowed_exts, true ) ) {
			return $path;
		}
	}

	return null;
}

/**
 * Guards core language pack source trees before they are copied into wp-content/languages.
 *
 * Runs on upgrader_source_selection only for Language_Pack_Upgrader hook_extra with
 * language_update_type === 'core'. Never touches plugin/theme upgrades, plugin/theme
 * language packs, or core PHP packages (core PHP packages remain blocked separately).
 *
 * @param string|WP_Error $source        Unpacked package source path.
 * @param string          $remote_source Raw unpacked remote source path.
 * @param WP_Upgrader     $upgrader      Upgrader instance.
 * @param array           $hook_extra    Extra arguments passed by the upgrader.
 * @return string|WP_Error
 */
function sagnis_filter_core_language_pack_source( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) {
	if ( is_wp_error( $source ) || ! is_string( $source ) || ! is_array( $hook_extra ) ) {
		return $source;
	}

	if ( ! isset( $hook_extra['language_update_type'] ) || 'core' !== $hook_extra['language_update_type'] ) {
		return $source;
	}

	$unsafe = sagnis_core_language_pack_find_unsafe_entry( $source );
	if ( null !== $unsafe ) {
		return new WP_Error(
			'sagnis_unsafe_core_language_pack',
			'Core language pack contains disallowed file types or unsafe archive entries; installation aborted.'
		);
	}

	return $source;
}

/**
 * Normalizes plugin/theme update-check JSON responses to always include array keys.
 *
 * Core update.php assigns $response['plugins'] / ['themes'] / ['no_update'] directly
 * and runs array_walk() on response and no_update without isset checks. Defensive
 * backstop in case the API omits or changes a key shape despite all=true.
 *
 * @param array  $response    HTTP response array.
 * @param array  $parsed_args Request args.
 * @param string $url         Request URL.
 * @return array
 */
function sagnis_normalize_update_check_response( $response, $parsed_args = array(), $url = '' ) {
	unset( $parsed_args );

	if ( ! is_array( $response ) || empty( $response['body'] ) || ! is_string( $response['body'] ) || ! is_string( $url ) ) {
		return $response;
	}

	list( $host, $path ) = sagnis_calls_home_url_host_path( $url );

	if ( 'api.wordpress.org' !== $host ) {
		return $response;
	}

	if ( str_starts_with( $path, '/plugins/update-check/' ) ) {
		$key = 'plugins';
	} elseif ( str_starts_with( $path, '/themes/update-check/' ) ) {
		$key = 'themes';
	} else {
		return $response;
	}

	$decoded = json_decode( $response['body'], true );
	if ( ! is_array( $decoded ) || json_last_error() !== JSON_ERROR_NONE ) {
		return $response;
	}

	$changed = false;
	foreach ( array( $key, 'no_update', 'translations' ) as $field ) {
		if ( ! isset( $decoded[ $field ] ) || ! is_array( $decoded[ $field ] ) ) {
			$decoded[ $field ] = array();
			$changed           = true;
		}
	}

	if ( $changed ) {
		$response['body'] = wp_json_encode( $decoded );
	}

	return $response;
}

/**
 * Ensures cached update_plugins transient never exposes non-array response maps.
 *
 * @param mixed $value Preemptive site transient value.
 * @return mixed
 */
function sagnis_sanitize_plugins_update_transient( $value ) {
	return sagnis_calls_home_sanitize_update_transient( $value );
}

/**
 * Ensures cached update_themes transient never exposes non-array response maps.
 *
 * @param mixed $value Preemptive site transient value.
 * @return mixed
 */
function sagnis_sanitize_themes_update_transient( $value ) {
	return sagnis_calls_home_sanitize_update_transient( $value );
}

/**
 * Shared array-coercion body for preemptive update transient filters.
 *
 * @param mixed $value Preemptive site transient value.
 * @return mixed
 */
function sagnis_calls_home_sanitize_update_transient( $value ) {
	if ( is_object( $value ) && ( property_exists( $value, 'response' ) || property_exists( $value, 'no_update' ) ) ) {
		$value->response     = is_array( $value->response ?? null ) ? $value->response : array();
		$value->no_update    = is_array( $value->no_update ?? null ) ? $value->no_update : array();
		$value->translations = is_array( $value->translations ?? null ) ? $value->translations : array();
	}
	return $value;
}

add_filter( 'http_headers_useragent', 'sagnis_filter_wporg_default_user_agent', 20, 2 );
add_filter( 'http_request_args', 'sagnis_filter_wporg_http_request_args', 20, 2 );
add_filter( 'http_response', 'sagnis_normalize_update_check_response', 10, 3 );
add_filter( 'pre_site_transient_update_plugins', 'sagnis_sanitize_plugins_update_transient' );
add_filter( 'pre_site_transient_update_themes', 'sagnis_sanitize_themes_update_transient' );
add_filter( 'pre_http_request', 'sagnis_block_unnecessary_wporg_http_requests', 20, 3 );
add_filter( 'pre_site_transient_php_check_' . md5( PHP_VERSION ), 'sagnis_local_php_version_policy', 10, 2 );
add_filter( 'upgrader_source_selection', 'sagnis_filter_core_language_pack_source', 10, 4 );
