<?php
/**
 * Sagnis native multilingual registry, site-group model, topology and shared URL helpers (#335-A).
 *
 * Scope of this module slice (PR #335-A):
 * - Network sitemeta registry (`sagnis_multilingual_registry`, version 1) read/validate/write.
 * - Locale normalization, native labels and locale URL slugs.
 * - Strict host/IDN/reserved-path validators and path/subdomain/domain topology builder.
 * - Cross-blog permalink/home URL helpers with single switch and try/finally state restore.
 * - Subdomain cookie SSO domain computation/preparation and legacy host-only cookie cleanup.
 * - Core `allowed_redirect_hosts` integration for active language domains.
 *
 * Link table/CRUD (#335-B) lives in sibling `multilingual-links.php` (required below).
 * Provisioning, active lifecycle, group CRUD and WPLANG/reachability (#335-C) are appended below.
 * Including this file performs hook registration only — zero SQL or option queries at load time.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/multilingual-links.php';

/**
 * Normalizes a WordPress locale to its canonical registry identifier and checks allowlist.
 *
 * Maps '' and 'en_US' to 'en_US'. Canonical syntax is lowercase 2–3 letter language code
 * with an optional uppercase 2-letter region (`de_DE`, `ar`, `en_US`).
 *
 * @param mixed $locale Raw locale string.
 * @return string|WP_Error Canonical locale or WP_Error on invalid/disallowed locale.
 */
function sagnis_multilingual_normalize_locale( $locale ) {
	if ( ! is_string( $locale ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_locale', 'Locale must be a string.' );
	}
	$locale = trim( $locale );
	if ( '' === $locale || 'en_US' === $locale ) {
		$locale = 'en_US';
	}
	if ( ! preg_match( '/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $locale ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_locale', 'Invalid canonical locale syntax.' );
	}

	$available = array();
	if ( function_exists( 'get_available_languages' ) ) {
		$available = (array) get_available_languages();
	}
	$allowed = array_values( array_unique( array_merge( array( 'en_US' ), $available ) ) );
	/**
	 * Filters the locales allowed in the multilingual language registry.
	 *
	 * @param string[] $allowed Allowed canonical locale codes (includes 'en_US').
	 */
	$filtered = apply_filters( 'sagnis.multilingual_allowed_locales', $allowed );
	if ( is_array( $filtered ) ) {
		$allowed = $filtered;
	}
	if ( ! in_array( $locale, $allowed, true ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_locale', sprintf( 'Locale %s is not in the allowed locale list.', $locale ) );
	}
	return $locale;
}

/**
 * Returns the native-language label for a locale, falling back to the locale code.
 *
 * @param string $locale Canonical locale code.
 * @return string Native label (or filtered label).
 */
function sagnis_multilingual_get_locale_label( $locale ) {
	$locale = is_string( $locale ) ? $locale : '';
	$labels = array(
		'en_US' => 'English',
		'de_DE' => 'Deutsch',
		'fr_FR' => 'Français',
		'es_ES' => 'Español',
		'lt_LT' => 'lietuvių',
		'lv_LV' => 'latviešu',
		'et_EE' => 'eesti',
		'it_IT' => 'Italiano',
		'pt_BR' => 'Português',
		'nl_NL' => 'Nederlands',
		'pl_PL' => 'Polski',
		'cs_CZ' => 'Čeština',
		'sk_SK' => 'Slovenčina',
		'hu_HU' => 'Magyar',
		'ro_RO' => 'Română',
		'bg_BG' => 'Български',
		'el_GR' => 'Ελληνικά',
		'uk_UA' => 'Українська',
		'ru_RU' => 'Русский',
		'ja'    => '日本語',
		'zh_CN' => '简体中文',
		'zh_TW' => '繁體中文',
		'ko_KR' => '한국어',
		'ar'    => 'العربية',
		'he_IL' => 'עברית',
		'tr_TR' => 'Türkçe',
		'sv_SE' => 'Svenska',
		'da_DK' => 'Dansk',
		'nb_NO' => 'Norsk',
		'fi_FI' => 'Suomi',
	);
	$label  = isset( $labels[ $locale ] ) ? $labels[ $locale ] : $locale;
	/**
	 * Filters the native display label for a locale.
	 *
	 * @param string $label  Native label or locale code fallback.
	 * @param string $locale Canonical locale code.
	 */
	$filtered = apply_filters( 'sagnis.multilingual_locale_label', $label, $locale );
	return is_string( $filtered ) ? $filtered : $label;
}

/**
 * Computes a URL slug for a locale, avoiding already-taken slugs with regional fallback.
 *
 * `de_DE` yields `de`; when `de` is taken, falls back to `de-de` style hyphenated locale.
 *
 * @param string   $locale       Locale code.
 * @param string[] $taken_slugs  Slugs already in use.
 * @return string Lowercase slug.
 */
function sagnis_multilingual_get_locale_slug( $locale, $taken_slugs = array() ) {
	$locale = is_string( $locale ) ? str_replace( '-', '_', trim( $locale ) ) : '';
	if ( '' === $locale ) {
		$locale = 'en_US';
	}
	$parts  = explode( '_', strtolower( $locale ), 2 );
	$base   = preg_replace( '/[^a-z0-9]/', '', $parts[0] );
	$base   = '' !== $base ? $base : 'en';
	$taken  = array();
	foreach ( (array) $taken_slugs as $taken_slug ) {
		if ( is_string( $taken_slug ) && '' !== $taken_slug ) {
			$taken[ strtolower( $taken_slug ) ] = true;
		}
	}
	if ( ! isset( $taken[ $base ] ) ) {
		return $base;
	}
	$full = str_replace( '_', '-', strtolower( $locale ) );
	$full = preg_replace( '/[^a-z0-9-]/', '', $full );
	$full = trim( $full, '-' );
	if ( '' === $full ) {
		$full = $base;
	}
	$candidate = $full;
	$suffix    = 2;
	while ( isset( $taken[ $candidate ] ) ) {
		$candidate = $full . '-' . $suffix;
		++$suffix;
	}
	return $candidate;
}

/**
 * Returns a reference to the per-request static registry cache storage.
 *
 * @return array|null Cached registry array or null when uncached.
 */
function &sagnis_multilingual_registry_cache_storage() {
	static $cache = null;
	return $cache;
}

/**
 * Clears the per-request memoized registry cache (used by tests and after writes).
 *
 * @return void
 */
function sagnis_multilingual_reset_registry_cache() {
	$cache = &sagnis_multilingual_registry_cache_storage();
	$cache = null;
	if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) {
		sagnis_multilingual_reset_translations_cache();
	}
}

/**
 * Reads the main-site (blog 1) WPLANG value safely.
 *
 * @return string Raw WPLANG string ('' for English default).
 */
function sagnis_multilingual_get_main_site_wplang() {
	if ( function_exists( 'get_blog_option' ) ) {
		$value = get_blog_option( 1, 'WPLANG', '' );
		return is_string( $value ) ? $value : '';
	}
	if ( function_exists( 'get_option' ) ) {
		$current = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		if ( 1 === $current ) {
			$value = get_option( 'WPLANG', '' );
			return is_string( $value ) ? $value : '';
		}
	}
	return '';
}

/**
 * Calls core `get_network()` safely when `WP_Network` has not been loaded yet.
 *
 * Core `ms-blogs.php` loads `ms-network.php` (defining `get_network()`) even outside
 * Multisite bootstraps, while `class-wp-network.php` is only required by `ms-settings.php`
 * on Multisite requests. In Playground `runPHP` / early bootstrap contexts (for example
 * deleting starter posts before Multisite init finishes) `WP_Network` is undefined and a
 * bare `get_network()` fatals. Lazy-loads the bundled class file when missing and never
 * invokes real core `get_network()` when `WP_Network` is still unavailable.
 *
 * @return WP_Network|object|null Network object or null when unavailable.
 */
function sagnis_multilingual_safe_get_network() {
	if ( ! function_exists( 'get_network' ) ) {
		return null;
	}
	if ( ! class_exists( 'WP_Network' ) ) {
		$inc        = defined( 'WPINC' ) && is_string( WPINC ) && '' !== WPINC ? WPINC : 'wp-includes';
		$class_file = ( defined( 'ABSPATH' ) ? ABSPATH : '' ) . $inc . '/class-wp-network.php';
		if ( is_file( $class_file ) ) {
			require_once $class_file;
		}
	}
	if ( ! class_exists( 'WP_Network' ) && function_exists( 'ReflectionFunction' ) ) {
		$rf  = new ReflectionFunction( 'get_network' );
		$src = str_replace( '\\', '/', (string) $rf->getFileName() );
		if ( substr( $src, -13 ) === 'ms-network.php' ) {
			return null;
		}
	}
	return get_network();
}

/**
 * Builds the in-memory v1 default registry for an unconfigured network (never persisted).
 *
 * @return array Default registry array.
 */
function sagnis_multilingual_build_default_registry() {
	$network        = sagnis_multilingual_safe_get_network();
	$network_domain = '';
	$network_path   = '/';
	if ( is_object( $network ) ) {
		if ( isset( $network->domain ) ) {
			$network_domain = strtolower( (string) $network->domain );
		}
		if ( isset( $network->path ) && '' !== (string) $network->path ) {
			$network_path = (string) $network->path;
		}
	}
	if ( '' === $network_domain && defined( 'DOMAIN_CURRENT_SITE' ) ) {
		$network_domain = strtolower( (string) DOMAIN_CURRENT_SITE );
	}
	if ( '' === $network_domain && function_exists( 'get_blog_option' ) ) {
		$siteurl = get_blog_option( 1, 'siteurl', '' );
		if ( is_string( $siteurl ) && '' !== $siteurl ) {
			$parsed = parse_url( $siteurl, PHP_URL_HOST );
			if ( is_string( $parsed ) ) {
				$network_domain = strtolower( $parsed );
			}
		}
	}
	if ( '' === $network_domain ) {
		$network_domain = 'localhost';
	}
	if ( '/' !== substr( $network_path, 0, 1 ) ) {
		$network_path = '/' . $network_path;
	}
	if ( '/' !== substr( $network_path, -1 ) ) {
		$network_path .= '/';
	}

	$locale = sagnis_multilingual_normalize_locale( sagnis_multilingual_get_main_site_wplang() );
	if ( is_wp_error( $locale ) ) {
		$locale = 'en_US';
	}

	return array(
		'version'     => 1,
		'group_order' => array( 'default' ),
		'groups'      => array(
			'default' => array(
				'label'          => 'Default',
				'default_locale' => $locale,
				'order'          => 0,
			),
		),
		'languages'   => array(
			1 => array(
				'blog_id'    => 1,
				'site_group' => 'default',
				'locale'     => $locale,
				'topology'   => 'path',
				'domain'     => $network_domain,
				'path'       => $network_path,
				'active'     => true,
				'order'      => 0,
			),
		),
	);
}

/**
 * Canonicalizes registry field types and shapes without deciding persistence.
 *
 * @param mixed $raw Raw stored or caller-provided registry array.
 * @return array Sanitized registry array.
 */
function sagnis_multilingual_sanitize_registry_array( $raw ) {
	$out = array(
		'version'     => 1,
		'group_order' => array(),
		'groups'      => array(),
		'languages'   => array(),
	);
	if ( ! is_array( $raw ) ) {
		return $out;
	}

	$groups_raw = isset( $raw['groups'] ) && is_array( $raw['groups'] ) ? $raw['groups'] : array();
	foreach ( $groups_raw as $slug => $group ) {
		if ( ! is_string( $slug ) || '' === $slug || ! is_array( $group ) ) {
			continue;
		}
		$label = isset( $group['label'] ) && is_string( $group['label'] ) ? $group['label'] : '';
		$label = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $label ) : trim( strip_tags( $label ) );
		$out['groups'][ $slug ] = array(
			'label'          => $label,
			'default_locale' => isset( $group['default_locale'] ) && is_string( $group['default_locale'] ) ? trim( $group['default_locale'] ) : '',
			'order'          => isset( $group['order'] ) ? absint( $group['order'] ) : 0,
		);
	}

	if ( isset( $raw['group_order'] ) && is_array( $raw['group_order'] ) ) {
		foreach ( $raw['group_order'] as $slug ) {
			if ( is_string( $slug ) && isset( $out['groups'][ $slug ] ) && ! in_array( $slug, $out['group_order'], true ) ) {
				$out['group_order'][] = $slug;
			}
		}
	}
	foreach ( array_keys( $out['groups'] ) as $slug ) {
		if ( ! in_array( $slug, $out['group_order'], true ) ) {
			$out['group_order'][] = $slug;
		}
	}

	$langs_raw = isset( $raw['languages'] ) && is_array( $raw['languages'] ) ? $raw['languages'] : array();
	foreach ( $langs_raw as $key => $entry ) {
		if ( ! is_array( $entry ) ) {
			continue;
		}
		$blog_id = isset( $entry['blog_id'] ) ? absint( $entry['blog_id'] ) : absint( $key );
		if ( $blog_id < 1 ) {
			continue;
		}
		$locale_raw = isset( $entry['locale'] ) && is_string( $entry['locale'] ) ? trim( $entry['locale'] ) : '';
		$out['languages'][ $blog_id ] = array(
			'blog_id'    => $blog_id,
			'site_group' => isset( $entry['site_group'] ) && is_string( $entry['site_group'] ) ? $entry['site_group'] : '',
			'locale'     => '' === $locale_raw ? 'en_US' : $locale_raw,
			'topology'   => isset( $entry['topology'] ) && is_string( $entry['topology'] ) ? $entry['topology'] : '',
			'domain'     => isset( $entry['domain'] ) && is_string( $entry['domain'] ) ? $entry['domain'] : '',
			'path'       => isset( $entry['path'] ) && is_string( $entry['path'] ) ? $entry['path'] : '',
			'active'     => ! empty( $entry['active'] ),
			'order'      => isset( $entry['order'] ) ? absint( $entry['order'] ) : 0,
		);
	}
	return $out;
}

/**
 * Returns the network multilingual registry (in-memory default when unconfigured).
 *
 * Memoized per request. Reads sitemeta via get_site_option() and NEVER writes on read.
 *
 * @return array Normalized registry array (`version`, `group_order`, `groups`, `languages`).
 */
function sagnis_multilingual_get_registry() {
	$cache = &sagnis_multilingual_registry_cache_storage();
	if ( is_array( $cache ) ) {
		return $cache;
	}

	$raw = function_exists( 'get_site_option' ) ? get_site_option( 'sagnis_multilingual_registry', null ) : null;
	if ( is_array( $raw ) ) {
		$clean = sagnis_multilingual_sanitize_registry_array( $raw );
		if ( isset( $clean['groups']['default'], $clean['languages'][1] )
			&& 'default' === $clean['languages'][1]['site_group']
			&& in_array( 'default', $clean['group_order'], true ) ) {
			$cache = $clean;
			return $cache;
		}
	}

	$cache = sagnis_multilingual_build_default_registry();
	return $cache;
}

/**
 * Builds a registry validation WP_Error with consistent error code.
 *
 * @param string $message Specific validation failure message.
 * @return WP_Error Registry validation error.
 */
function sagnis_multilingual_invalid_registry_error( $message ) {
	return new WP_Error( 'sagnis_multilingual_invalid_registry', $message );
}

/**
 * Validates and persists the multilingual registry to network sitemeta.
 *
 * Invariants enforced:
 * - `version` saved as 1; `group_order` unique slugs matching `groups` keys exactly.
 * - Group slugs match `/^[a-z0-9][a-z0-9_-]{0,31}$/`; `default` group always exists and holds blog 1.
 * - Non-empty groups require `default_locale` matching an entry locale in that group; a newly
 *   created EMPTY non-default group may have `default_locale === ''` (and must stay `''` while empty).
 * - `blog_id = 1` exists with `site_group === 'default'` and `active === true`.
 * - Positive integer blog IDs; `site_group` exists; canonical allowlisted locale (`''` normalized to
 *   `'en_US'`); topology in path|subdomain|domain; unique `(site_group, locale)` pair; bool `active`;
 *   lowercase non-empty `domain` and `/`-delimited `path`.
 * - When `$check_wp_blogs` is true and `get_site()` returns a site object, `domain`/`path` must match it.
 *
 * @param array $registry        Candidate registry array.
 * @param bool  $check_wp_blogs  Whether to mirror-check domain/path against wp_blogs (disable for pure unit tests).
 * @return true|WP_Error True on success, WP_Error `sagnis_multilingual_invalid_registry` with no DB write on failure.
 */
function sagnis_multilingual_save_registry( array $registry, $check_wp_blogs = true ) {
	$fail   = 'sagnis_multilingual_invalid_registry_error';
	$groups = isset( $registry['groups'] ) && is_array( $registry['groups'] ) ? $registry['groups'] : array();
	$order  = isset( $registry['group_order'] ) && is_array( $registry['group_order'] ) ? $registry['group_order'] : array();
	$langs  = isset( $registry['languages'] ) && is_array( $registry['languages'] ) ? $registry['languages'] : array();

	if ( ! isset( $groups['default'] ) || ! is_array( $groups['default'] ) ) {
		return $fail( 'The default site group is required.' );
	}
	if ( empty( $order ) ) {
		return $fail( 'group_order must be a non-empty array.' );
	}
	$order_slugs = array();
	foreach ( $order as $slug ) {
		if ( ! is_string( $slug ) || ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,31}$/D', $slug ) ) {
			return $fail( 'Invalid group slug in group_order.' );
		}
		$order_slugs[] = $slug;
	}
	if ( count( $order_slugs ) !== count( array_unique( $order_slugs ) ) ) {
		return $fail( 'group_order contains duplicate group slugs.' );
	}
	$group_keys = array_map( 'strval', array_keys( $groups ) );
	$sorted_a   = $order_slugs;
	$sorted_b   = $group_keys;
	sort( $sorted_a );
	sort( $sorted_b );
	if ( $sorted_a !== $sorted_b || count( $group_keys ) !== count( $order_slugs ) ) {
		return $fail( 'group_order must list each key in groups exactly once.' );
	}
	foreach ( $group_keys as $slug ) {
		if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,31}$/D', $slug ) ) {
			return $fail( sprintf( 'Invalid group slug "%s".', $slug ) );
		}
	}

	$normalized_groups = array();
	foreach ( $order_slugs as $position => $slug ) {
		$group  = $groups[ $slug ];
		$label  = isset( $group['label'] ) && is_string( $group['label'] ) ? $group['label'] : '';
		$label  = function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $label ) : trim( strip_tags( $label ) );
		if ( '' === $label ) {
			return $fail( sprintf( 'Group "%s" label must not be empty.', $slug ) );
		}
		$default_locale = isset( $group['default_locale'] ) && is_string( $group['default_locale'] ) ? trim( $group['default_locale'] ) : '';
		$group_langs    = array();
		foreach ( $langs as $entry ) {
			if ( is_array( $entry ) && isset( $entry['site_group'] ) && $entry['site_group'] === $slug ) {
				$group_langs[] = $entry;
			}
		}
		if ( empty( $group_langs ) ) {
			if ( '' !== $default_locale ) {
				return $fail( sprintf( 'Empty group "%s" must have an empty default_locale until a language is added.', $slug ) );
			}
		} else {
			if ( '' === $default_locale ) {
				return $fail( sprintf( 'Group "%s" default_locale must not be empty.', $slug ) );
			}
			$norm_default = sagnis_multilingual_normalize_locale( $default_locale );
			if ( is_wp_error( $norm_default ) ) {
				return $fail( sprintf( 'Group "%s" has an invalid default_locale.', $slug ) );
			}
			$default_locale = $norm_default;
			$found_default  = false;
			foreach ( $group_langs as $lang_entry ) {
				$candidate_locale = isset( $lang_entry['locale'] ) && is_string( $lang_entry['locale'] ) ? $lang_entry['locale'] : '';
				$candidate_norm   = sagnis_multilingual_normalize_locale( $candidate_locale );
				if ( ! is_wp_error( $candidate_norm ) && $candidate_norm === $default_locale ) {
					$found_default = true;
					break;
				}
			}
			if ( ! $found_default ) {
				return $fail( sprintf( 'Group "%s" default_locale must match a language locale in that group.', $slug ) );
			}
		}
		$normalized_groups[ $slug ] = array(
			'label'          => $label,
			'default_locale' => $default_locale,
			'order'          => isset( $group['order'] ) ? absint( $group['order'] ) : $position,
		);
	}

	if ( ! isset( $langs[1] ) || ! is_array( $langs[1] ) ) {
		return $fail( 'languages must contain blog_id 1.' );
	}

	$normalized_langs = array();
	$seen_pairs       = array();
	foreach ( $langs as $key => $entry ) {
		if ( ! is_int( $key ) || $key < 1 || ! is_array( $entry ) ) {
			return $fail( 'Language keys must be positive integer blog IDs.' );
		}
		if ( isset( $entry['blog_id'] ) && (int) $entry['blog_id'] !== $key ) {
			return $fail( 'Language entry blog_id does not match its array key.' );
		}
		$site_group = isset( $entry['site_group'] ) && is_string( $entry['site_group'] ) ? $entry['site_group'] : '';
		if ( '' === $site_group || ! isset( $normalized_groups[ $site_group ] ) ) {
			return $fail( sprintf( 'Language %d references a missing site_group.', $key ) );
		}
		$raw_locale = isset( $entry['locale'] ) && is_string( $entry['locale'] ) ? $entry['locale'] : '';
		$locale     = sagnis_multilingual_normalize_locale( $raw_locale );
		if ( is_wp_error( $locale ) ) {
			return $fail( sprintf( 'Language %d has an invalid or disallowed locale.', $key ) );
		}
		$pair_key = $site_group . '|' . $locale;
		if ( isset( $seen_pairs[ $pair_key ] ) ) {
			return $fail( sprintf( 'Duplicate (site_group, locale) pair for %s / %s.', $site_group, $locale ) );
		}
		$seen_pairs[ $pair_key ] = true;

		$topology = isset( $entry['topology'] ) && is_string( $entry['topology'] ) ? $entry['topology'] : '';
		if ( ! in_array( $topology, array( 'path', 'subdomain', 'domain' ), true ) ) {
			return $fail( sprintf( 'Language %d has an invalid topology.', $key ) );
		}
		if ( ! isset( $entry['active'] ) || ! is_bool( $entry['active'] ) ) {
			return $fail( sprintf( 'Language %d active flag must be boolean.', $key ) );
		}
		if ( 1 === $key && ( 'default' !== $site_group || true !== $entry['active'] ) ) {
			return $fail( 'Main site blog_id 1 must stay active in the default group.' );
		}

		$domain = isset( $entry['domain'] ) && is_string( $entry['domain'] ) ? $entry['domain'] : '';
		$path   = isset( $entry['path'] ) && is_string( $entry['path'] ) ? $entry['path'] : '';
		if ( '' === $domain || strtolower( $domain ) !== $domain || preg_match( '/[\s\/]/', $domain ) ) {
			return $fail( sprintf( 'Language %d has an invalid lowercase domain.', $key ) );
		}
		if ( '' === $path || '/' !== substr( $path, 0, 1 ) || '/' !== substr( $path, -1 ) || false !== strpos( $path, '..' ) ) {
			return $fail( sprintf( 'Language %d path must start and end with /.', $key ) );
		}

		if ( $check_wp_blogs && function_exists( 'get_site' ) ) {
			$site = get_site( $key );
			if ( is_object( $site ) ) {
				$site_domain = isset( $site->domain ) ? (string) $site->domain : '';
				$site_path   = isset( $site->path ) ? (string) $site->path : '';
				if ( strtolower( $site_domain ) !== $domain || $site_path !== $path ) {
					return $fail( sprintf( 'Language %d domain/path does not match wp_blogs.', $key ) );
				}
			}
		}

		$normalized_langs[ $key ] = array(
			'blog_id'    => $key,
			'site_group' => $site_group,
			'locale'     => $locale,
			'topology'   => $topology,
			'domain'     => $domain,
			'path'       => $path,
			'active'     => (bool) $entry['active'],
			'order'      => isset( $entry['order'] ) ? absint( $entry['order'] ) : 0,
		);
	}

	$normalized = array(
		'version'     => 1,
		'group_order' => array_values( $order_slugs ),
		'groups'      => $normalized_groups,
		'languages'   => $normalized_langs,
	);

	if ( ! function_exists( 'update_site_option' ) ) {
		return $fail( 'update_site_option is unavailable.' );
	}
	update_site_option( 'sagnis_multilingual_registry', $normalized );
	sagnis_multilingual_reset_registry_cache();
	return true;
}

/**
 * Returns registry language entries filtered and sorted by order then blog_id.
 *
 * @param array $args Optional `site_group` (string, '' = all) and `active_only` (bool, default false).
 * @return array[] Sequential list of language entry arrays.
 */
function sagnis_multilingual_get_languages( $args = array() ) {
	$args       = array_merge( array( 'site_group' => '', 'active_only' => false ), is_array( $args ) ? $args : array() );
	$registry   = sagnis_multilingual_get_registry();
	$site_group = is_string( $args['site_group'] ) ? $args['site_group'] : '';
	$active     = (bool) $args['active_only'];
	$out        = array();
	foreach ( $registry['languages'] as $entry ) {
		if ( '' !== $site_group && $entry['site_group'] !== $site_group ) {
			continue;
		}
		if ( $active && true !== $entry['active'] ) {
			continue;
		}
		$out[] = $entry;
	}
	usort( $out, 'sagnis_multilingual_compare_language_order' );
	return array_values( $out );
}

/**
 * Comparator sorting language entries by `order` then `blog_id` ascending.
 *
 * @param array $a First language entry.
 * @param array $b Second language entry.
 * @return int Comparison result.
 */
function sagnis_multilingual_compare_language_order( $a, $b ) {
	if ( $a['order'] === $b['order'] ) {
		return $a['blog_id'] <=> $b['blog_id'];
	}
	return $a['order'] <=> $b['order'];
}

/**
 * Returns site groups in `group_order` order.
 *
 * @return array[] List of `array( 'slug', 'label', 'default_locale', 'order' )`.
 */
function sagnis_multilingual_get_site_groups() {
	$registry = sagnis_multilingual_get_registry();
	$out      = array();
	foreach ( $registry['group_order'] as $slug ) {
		if ( isset( $registry['groups'][ $slug ] ) ) {
			$group  = $registry['groups'][ $slug ];
			$out[]  = array(
				'slug'           => $slug,
				'label'          => $group['label'],
				'default_locale' => $group['default_locale'],
				'order'          => $group['order'],
			);
		}
	}
	return $out;
}

/**
 * Returns the language registry entry for a blog ID or null when unregistered.
 *
 * @param int|null $blog_id Blog ID (defaults to current blog ID).
 * @return array|null Language entry or null.
 */
function sagnis_multilingual_get_language_by_blog( $blog_id = null ) {
	if ( null === $blog_id ) {
		$blog_id = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 1;
	}
	$blog_id  = (int) $blog_id;
	$registry = sagnis_multilingual_get_registry();
	return isset( $registry['languages'][ $blog_id ] ) ? $registry['languages'][ $blog_id ] : null;
}

/**
 * Finds a language entry by exact (site_group, canonical locale) pair.
 *
 * @param string $site_group Site group slug.
 * @param string $locale     Locale code (`''` maps to `en_US`).
 * @return array|null Matching language entry or null.
 */
function sagnis_multilingual_find_language( $site_group, $locale ) {
	$locale = sagnis_multilingual_normalize_locale( $locale );
	if ( is_wp_error( $locale ) ) {
		return null;
	}
	foreach ( sagnis_multilingual_get_languages( array( 'site_group' => (string) $site_group ) ) as $entry ) {
		if ( $entry['locale'] === $locale ) {
			return $entry;
		}
	}
	return null;
}

/**
 * Returns a group's default_locale string.
 *
 * @param string $site_group Site group slug (default `'default'`).
 * @return string Locale code or `''` when group is missing/empty without default.
 */
/**
 * Returns true when a registered blog's site group has at least two languages (any active state).
 *
 * Pure cached-registry read (0 SQL once registry is cached). Because link clusters never
 * cross `site_group` and `UNIQUE (group_uuid, blog_id)` permits at most one row per blog in a
 * cluster, a group with fewer than two languages can never have multi-post link clusters.
 *
 * @param int $blog_id Blog ID.
 * @return bool
 */
function sagnis_multilingual_blog_group_has_multiple_languages( $blog_id ) {
	$lang = sagnis_multilingual_get_language_by_blog( $blog_id );
	if ( ! is_array( $lang ) || empty( $lang['site_group'] ) ) {
		return false;
	}
	$group_langs = sagnis_multilingual_get_languages( array( 'site_group' => (string) $lang['site_group'], 'active_only' => false ) );
	return count( $group_langs ) >= 2;
}

function sagnis_multilingual_get_group_default_locale( $site_group = 'default' ) {
	$registry = sagnis_multilingual_get_registry();
	$slug     = is_string( $site_group ) ? $site_group : 'default';
	return isset( $registry['groups'][ $slug ] ) ? (string) $registry['groups'][ $slug ]['default_locale'] : '';
}

/**
 * Returns the blog ID of a group's default-locale language.
 *
 * Fallback is `1` for the `'default'` group and `0` for an unknown or empty non-default group.
 *
 * @param string $site_group Site group slug (default `'default'`).
 * @return int Blog ID (1 or 0 on fallback).
 */
function sagnis_multilingual_get_group_default_blog_id( $site_group = 'default' ) {
	$slug    = is_string( $site_group ) ? $site_group : 'default';
	$locale  = sagnis_multilingual_get_group_default_locale( $slug );
	if ( '' !== $locale ) {
		$entry = sagnis_multilingual_find_language( $slug, $locale );
		if ( is_array( $entry ) ) {
			return (int) $entry['blog_id'];
		}
	}
	return 'default' === $slug ? 1 : 0;
}

/**
 * Internal wrapper around PHP intl idn_to_ascii (isolated for testability).
 *
 * @param string $host Unicode hostname.
 * @return string|false|null ASCII punycode on success, false on conversion failure, null when intl is unavailable.
 */
function sagnis_multilingual_idn_to_ascii( $host ) {
	if ( ! function_exists( 'idn_to_ascii' ) ) {
		return null;
	}
	$flags = defined( 'IDNA_NONTRANSITIONAL_TO_ASCII' ) ? IDNA_NONTRANSITIONAL_TO_ASCII : 0;
	return idn_to_ascii( $host, $flags );
}

/**
 * Strips an optional port suffix from a host string and lowercases it.
 *
 * Handles bracketed IPv6 (`[::1]:8080` -> `::1`).
 *
 * @param mixed $host Host with optional port.
 * @return string Lowercase hostname without port or brackets.
 */
function sagnis_multilingual_strip_host_port( $host ) {
	if ( ! is_string( $host ) ) {
		return '';
	}
	$host = strtolower( trim( $host ) );
	if ( '' === $host ) {
		return '';
	}
	if ( '[' === substr( $host, 0, 1 ) ) {
		$end = strpos( $host, ']' );
		if ( false !== $end ) {
			return substr( $host, 1, $end - 1 );
		}
	}
	if ( 1 === substr_count( $host, ':' ) ) {
		$parts = explode( ':', $host, 2 );
		return $parts[0];
	}
	return $host;
}

/**
 * Strictly validates a host/domain for language topology use.
 *
 * Accepts ASCII or Unicode IDN (converted to lowercase punycode via intl when available).
 * Rejects schemes, slashes, userinfo, query/fragment, `%`, whitespace/control characters,
 * trailing dots, `..`, localhost/`.local`/`.internal` (unless `allow_local`), IP literals
 * (unless `allow_ip`), and ports outside 1..65535. Ports are kept only when explicitly
 * supplied and allowed (`allow_port` true or matching the network domain port); default
 * ports 80/443 are omitted from the returned host.
 *
 * @param mixed $raw_host Host input without scheme or path.
 * @param array $args     Optional `allow_ip` (bool, default false), `allow_local` (bool, default false),
 *                        `allow_port` (bool, default false).
 * @return string|WP_Error Canonical lowercase host (with `:port` only when permitted and non-default), or WP_Error.
 */
function sagnis_multilingual_validate_host( $raw_host, $args = array() ) {
	$args = array_merge( array( 'allow_ip' => false, 'allow_local' => false, 'allow_port' => false ), is_array( $args ) ? $args : array() );
	if ( ! is_string( $raw_host ) || '' === $raw_host ) {
		return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Host must be a non-empty string.' );
	}
	if ( $raw_host !== trim( $raw_host ) || preg_match( '/[\s\x00-\x1F\x7F\/\\\\@?#%]/', $raw_host ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Host contains invalid characters, whitespace, paths or credentials.' );
	}
	if ( false !== stripos( $raw_host, '://' ) || false !== strpos( $raw_host, '..' ) || '.' === substr( $raw_host, -1 ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Host contains a scheme, consecutive dots or a trailing dot.' );
	}

	$domain  = strtolower( $raw_host );
	$port    = null;
	$host    = $domain;
	$is_ipv6 = false;

	if ( '[' === substr( $domain, 0, 1 ) ) {
		if ( ! preg_match( '/^\[([0-9a-f:]+)\](?::([0-9]+))?$/D', $domain, $m ) ) {
			return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Invalid bracketed IPv6 host.' );
		}
		$host    = $m[1];
		$is_ipv6 = true;
		if ( isset( $m[2] ) ) {
			$port = $m[2];
		}
		if ( ! $args['allow_ip'] || false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return new WP_Error( 'sagnis_multilingual_ip_not_allowed', 'IP-literal hosts are not allowed for this topology.' );
		}
		$host = '[' . $host . ']';
	} else {
		if ( false !== strpos( $domain, ':' ) ) {
			if ( 1 !== substr_count( $domain, ':' ) ) {
				return new WP_Error( 'sagnis_multilingual_invalid_domain', 'IPv6 addresses must be enclosed in brackets.' );
			}
			$parts = explode( ':', $domain, 2 );
			$host  = $parts[0];
			$port  = $parts[1];
		}
		if ( '' === $host || '' === $port ) {
			return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Host must not be empty.' );
		}
	}

	if ( null !== $port ) {
		if ( ! ctype_digit( $port ) || (int) $port < 1 || (int) $port > 65535 ) {
			return new WP_Error( 'sagnis_multilingual_invalid_domain_port', 'Port must be an integer between 1 and 65535.' );
		}
		$port = (int) $port;
		if ( ! $args['allow_port'] && ! in_array( $port, array( 80, 443 ), true ) ) {
			$network_port = null;
			$network      = sagnis_multilingual_safe_get_network();
			if ( is_object( $network ) && isset( $network->domain ) && 1 === substr_count( (string) $network->domain, ':' ) ) {
				$nd_parts = explode( ':', (string) $network->domain, 2 );
				if ( ctype_digit( $nd_parts[1] ) ) {
					$network_port = (int) $nd_parts[1];
				}
			}
			if ( null === $network_port || $network_port !== $port ) {
				return new WP_Error( 'sagnis_multilingual_invalid_domain_port', 'Explicit non-network port is not allowed for language domains.' );
			}
		}
	}

	if ( ! $is_ipv6 && preg_match( '/[^\x21-\x7E]/', $host ) ) {
		$converted = sagnis_multilingual_idn_to_ascii( $host );
		if ( null === $converted ) {
			return new WP_Error( 'sagnis_multilingual_idn_unsupported', 'Internationalized domain names require the PHP intl extension or explicit xn-- punycode form.' );
		}
		if ( false === $converted || '' === $converted || ! is_string( $converted ) ) {
			return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Internationalized domain name could not be converted to punycode.' );
		}
		$host = strtolower( $converted );
	}

	if ( ! $is_ipv6 ) {
		if ( ! preg_match( '/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host ) ) {
			return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Host is not a valid DNS hostname.' );
		}
		if ( ! $args['allow_ip'] && false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			return new WP_Error( 'sagnis_multilingual_ip_not_allowed', 'IP-literal hosts are not allowed for custom language domains; use path topology for IP hosts.' );
		}
		if ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 ) && preg_match( '/(?:^\d+$|^0x[0-9a-f]+$|\.\d+$)/i', $host ) ) {
			return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Host must be a canonical DNS name, not numeric or hex IP shorthand.' );
		}
		if ( ! $args['allow_local'] && ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) ) ) {
			return new WP_Error( 'sagnis_multilingual_invalid_domain', 'localhost, .local and .internal hosts are not allowed.' );
		}
	}

	$canonical = $host;
	if ( null !== $port && 80 !== $port && 443 !== $port ) {
		$canonical .= ':' . $port;
	}
	return $canonical;
}

/**
 * Checks whether a path/subdomain label is reserved by core subdirectory or illegal_names lists.
 *
 * @param string $segment Candidate label/slug relative to network base.
 * @param bool   $include_core_defaults Also check built-in subdomain illegal names fallback list.
 * @return bool True when reserved or illegal.
 */
function sagnis_multilingual_is_reserved_segment( $segment, $include_core_defaults = true ) {
	$segment = strtolower( (string) $segment );
	if ( '' === $segment ) {
		return true;
	}
	$reserved = function_exists( 'get_subdirectory_reserved_names' ) ? (array) get_subdirectory_reserved_names() : array( 'page', 'comments', 'blog', 'files', 'feed', 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'embed' );
	$illegal  = function_exists( 'get_site_option' ) ? get_site_option( 'illegal_names', array() ) : array();
	if ( is_string( $illegal ) ) {
		$illegal = preg_split( '/[\s,]+/', $illegal, -1, PREG_SPLIT_NO_EMPTY );
	}
	$names = array_merge( $reserved, is_array( $illegal ) ? $illegal : array() );
	if ( $include_core_defaults ) {
		$names = array_merge( $names, array( 'www', 'web', 'root', 'admin', 'main', 'invite', 'administrator', 'files', 'blog' ) );
	}
	foreach ( $names as $name ) {
		if ( is_string( $name ) && strtolower( $name ) === $segment ) {
			return true;
		}
	}
	return false;
}

/**
 * Checks domain_exists() and registry domain+path collisions for a candidate site address.
 *
 * @param string $domain     Lowercase domain (may include port).
 * @param string $path       Full path with leading/trailing slash.
 * @param int    $network_id Network ID.
 * @return true|WP_Error True when free or WP_Error with collision code.
 */
function sagnis_multilingual_check_topology_collision( $domain, $path, $network_id ) {
	if ( function_exists( 'domain_exists' ) && domain_exists( $domain, $path, $network_id ) ) {
		return new WP_Error( 'sagnis_multilingual_path_collision', 'That domain and path are already registered in wp_blogs.' );
	}
	foreach ( sagnis_multilingual_get_languages() as $existing ) {
		if ( strtolower( $existing['domain'] ) === strtolower( $domain ) && $existing['path'] === $path ) {
			return new WP_Error( 'sagnis_multilingual_path_collision', 'That domain and path are already assigned to a language in the registry.' );
		}
	}
	return true;
}

/**
 * Builds a validated candidate `topology`/`domain`/`path` tuple for a language.
 *
 * - `path`: `/de/` on root network, `/base/de/` on `/base/` network. `$custom_value` overrides slug
 *   (must match `/^[a-z0-9][a-z0-9-]{0,62}$/`); otherwise short language slug with `en-us`/`en-gb`
 *   style fallback when slug taken. Checks reserved names, `illegal_names`, `domain_exists` and registry.
 * - `subdomain`: `<label>.<network_domain>` (`$custom_value` label or full `.<network_domain>` host),
 *   `path = '/'`; rejects IP/localhost network hosts with WP_Error suggesting `path`, `www` and illegal labels.
 * - `domain`: validated custom host via `sagnis_multilingual_validate_host()` (IDN -> punycode, no IP/localhost),
 *   `path = '/'`; checks `domain_exists` and registry collisions.
 *
 * @param string $locale       Locale code for the language.
 * @param string $topology     One of `path` (default), `subdomain`, `domain`.
 * @param string $custom_value Optional slug override (path), subdomain label/host (subdomain), or host (domain).
 * @return array|WP_Error `array( 'topology' => ..., 'domain' => ..., 'path' => ... )` or WP_Error.
 */
function sagnis_multilingual_build_topology( $locale, $topology = 'path', $custom_value = '' ) {
	$canonical_locale = sagnis_multilingual_normalize_locale( $locale );
	if ( is_wp_error( $canonical_locale ) ) {
		return $canonical_locale;
	}
	if ( ! is_string( $topology ) || ! is_string( $custom_value ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_topology', 'Topology and custom value must be strings.' );
	}
	$network = sagnis_multilingual_safe_get_network();
	if ( ! is_object( $network ) || empty( $network->domain ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_topology', 'Network domain is unavailable.' );
	}
	$network_domain_raw = strtolower( (string) $network->domain );
	$network_path       = isset( $network->path ) && '' !== (string) $network->path ? (string) $network->path : '/';
	$network_host       = sagnis_multilingual_strip_host_port( $network_domain_raw );
	$network_port_part  = '';
	if ( 1 === substr_count( $network_domain_raw, ':' ) ) {
		$nd_parts = explode( ':', $network_domain_raw, 2 );
		if ( ctype_digit( $nd_parts[1] ) && 80 !== (int) $nd_parts[1] && 443 !== (int) $nd_parts[1] ) {
			$network_port_part = ':' . (int) $nd_parts[1];
		}
	}
	$network_id = function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 1;

	if ( 'path' === $topology ) {
		$base_path = function_exists( 'trailingslashit' ) ? trailingslashit( $network_path ) : rtrim( $network_path, '/' ) . '/';
		$slug      = $custom_value;
		if ( '' === $slug ) {
			$taken = array();
			foreach ( sagnis_multilingual_get_languages() as $existing ) {
				if ( 'path' !== $existing['topology'] || strtolower( $existing['domain'] ) !== $network_domain_raw ) {
					continue;
				}
				$rel = $existing['path'];
				if ( 0 === strpos( $rel, $base_path ) ) {
					$rel = substr( $rel, strlen( $base_path ) );
				} else {
					$rel = trim( $rel, '/' );
				}
				$seg = explode( '/', trim( $rel, '/' ) )[0];
				if ( '' !== $seg ) {
					$taken[] = strtolower( $seg );
				}
			}
			$slug = sagnis_multilingual_get_locale_slug( $canonical_locale, $taken );
		}
		if ( ! preg_match( '/^[a-z0-9][a-z0-9-]{0,62}$/D', $slug ) ) {
			return new WP_Error( 'sagnis_multilingual_invalid_topology', 'Path slug must match /^[a-z0-9][a-z0-9-]{0,62}$/.' );
		}
		if ( sagnis_multilingual_is_reserved_segment( $slug, true ) ) {
			return new WP_Error( 'sagnis_multilingual_reserved_path', sprintf( 'Path slug "%s" is reserved or illegal on this network.', $slug ) );
		}
		$domain = $network_domain_raw;
		$path   = $base_path . $slug . '/';
		$check  = sagnis_multilingual_check_topology_collision( $domain, $path, $network_id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return array( 'topology' => 'path', 'domain' => $domain, 'path' => $path );
	}

	if ( 'subdomain' === $topology ) {
		if ( false !== filter_var( $network_host, FILTER_VALIDATE_IP ) || 'localhost' === $network_host ) {
			return new WP_Error( 'sagnis_multilingual_invalid_topology', 'Subdomain topology is unavailable on IP or localhost network hosts; use path topology instead.' );
		}
		$value = strtolower( trim( $custom_value ) );
		if ( '' === $value ) {
			$label = sagnis_multilingual_get_locale_slug( $canonical_locale );
		} else {
			$suffix = '.' . $network_host;
			if ( str_ends_with( $value, $suffix ) ) {
				$label = substr( $value, 0, -strlen( $suffix ) );
			} elseif ( false !== strpos( $value, '.' ) ) {
				return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Subdomain host must end with the network domain.' );
			} else {
				$label = $value;
			}
		}
		if ( '' === $label || strlen( $label ) > 190 || ! preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D', $label ) ) {
			return new WP_Error( 'sagnis_multilingual_invalid_domain', 'Subdomain label contains invalid characters or length.' );
		}
		$first_label = explode( '.', $label )[0];
		if ( 'www' === $first_label || sagnis_multilingual_is_reserved_segment( $first_label, true ) ) {
			return new WP_Error( 'sagnis_multilingual_reserved_path', sprintf( 'Subdomain label "%s" is reserved or illegal.', $first_label ) );
		}
		$domain = $label . '.' . $network_host . $network_port_part;
		$path   = '/';
		$check  = sagnis_multilingual_check_topology_collision( $domain, $path, $network_id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return array( 'topology' => 'subdomain', 'domain' => $domain, 'path' => $path );
	}

	if ( 'domain' === $topology ) {
		$domain = sagnis_multilingual_validate_host( $custom_value, array( 'allow_ip' => false, 'allow_local' => false ) );
		if ( is_wp_error( $domain ) ) {
			return $domain;
		}
		$path  = '/';
		$check = sagnis_multilingual_check_topology_collision( $domain, $path, $network_id );
		if ( is_wp_error( $check ) ) {
			return $check;
		}
		return array( 'topology' => 'domain', 'domain' => $domain, 'path' => $path );
	}

	return new WP_Error( 'sagnis_multilingual_invalid_topology', 'Topology must be one of path, subdomain or domain.' );
}

/**
 * Returns a reference to the per-request permalink static cache storage.
 *
 * @return array Static cache keyed by blog_id then post_id.
 */
function &sagnis_multilingual_url_cache_storage() {
	static $cache = array();
	return $cache;
}

/**
 * Removes a cached permalink for a specific blog and post.
 *
 * @param int $blog_id Blog ID.
 * @param int $post_id Post ID.
 * @return void
 */
function sagnis_multilingual_url_cache_forget( $blog_id, $post_id ) {
	$cache = &sagnis_multilingual_url_cache_storage();
	$bid   = (int) $blog_id;
	$pid   = (int) $post_id;
	if ( isset( $cache[ $bid ] ) ) {
		unset( $cache[ $bid ][ $pid ] );
		if ( empty( $cache[ $bid ] ) ) {
			unset( $cache[ $bid ] );
		}
	}
}

/**
 * `clean_post_cache` callback invalidating the current blog's cached permalink for that post.
 *
 * Core fires `clean_post_cache` on post save/update/delete and explicit cache cleans, so
 * permalink cache invalidation stays precise without hooking `save_post` globally.
 *
 * @param int          $post_id Post ID.
 * @param WP_Post|null $post    Post object (unused).
 * @return void
 */
function sagnis_multilingual_on_clean_post_cache_forget_url( $post_id, $post = null ) {
	unset( $post );
	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	sagnis_multilingual_url_cache_forget( $blog_id, (int) $post_id );
	if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) {
		sagnis_multilingual_reset_translations_cache();
	}
}

/**
 * Resolves uncached permalinks in the already-current blog context.
 *
 * @param int[] $post_ids Post IDs to resolve.
 * @return array Map of post_id => URL string ('' on non-string/false result).
 */
function sagnis_multilingual_resolve_urls_current_blog( array $post_ids ) {
	$prime_ids = array();
	foreach ( $post_ids as $pid ) {
		if ( (int) $pid > 0 ) {
			$prime_ids[] = (int) $pid;
		}
	}
	if ( ! empty( $prime_ids ) && function_exists( '_prime_post_caches' ) ) {
		_prime_post_caches( $prime_ids, false, true );
	}
	$urls = array();
	foreach ( $post_ids as $post_id ) {
		$url              = get_permalink( (int) $post_id );
		$urls[ $post_id ] = is_string( $url ) ? $url : '';
	}
	return $urls;
}

/**
 * Resolves permalinks on a target blog with at most ONE switch_to_blog per call.
 *
 * Deduplicates positive IDs, serves static cache hits without switching, initializes
 * `$wp_rewrite` after switching and after restoring in `finally` (never flushes rules,
 * changes permalink structure options, or switches locale). Every requested positive ID
 * is present as a key in the returned map (`''` on resolution failure).
 *
 * @param int   $blog_id  Target blog ID.
 * @param int[] $post_ids Post IDs to resolve.
 * @return array Map of post_id => absolute URL string.
 */
function sagnis_multilingual_call_for_blog_urls( $blog_id, array $post_ids ) {
	$blog_id = (int) $blog_id;
	$ids     = array();
	foreach ( $post_ids as $raw_id ) {
		$id = absint( $raw_id );
		if ( $id > 0 ) {
			$ids[ $id ] = $id;
		}
	}
	$out     = array();
	$cache   = &sagnis_multilingual_url_cache_storage();
	$missing = array();
	foreach ( $ids as $id ) {
		$out[ $id ] = '';
		if ( isset( $cache[ $blog_id ] ) && array_key_exists( $id, $cache[ $blog_id ] ) ) {
			$out[ $id ] = $cache[ $blog_id ][ $id ];
		} else {
			$missing[] = $id;
		}
	}
	if ( empty( $missing ) ) {
		return $out;
	}

	$current_blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	if ( $blog_id === $current_blog_id || ! function_exists( 'switch_to_blog' ) ) {
		$resolved = sagnis_multilingual_resolve_urls_current_blog( $missing );
		foreach ( $resolved as $id => $url ) {
			$cache[ $blog_id ][ $id ] = $url;
			$out[ $id ]              = $url;
		}
		return $out;
	}

	try {
		switch_to_blog( $blog_id );
		if ( isset( $GLOBALS['wp_rewrite'] ) && is_object( $GLOBALS['wp_rewrite'] ) && method_exists( $GLOBALS['wp_rewrite'], 'init' ) ) {
			$GLOBALS['wp_rewrite']->init();
		}
		$resolved = sagnis_multilingual_resolve_urls_current_blog( $missing );
		foreach ( $resolved as $id => $url ) {
			$cache[ $blog_id ][ $id ] = $url;
			$out[ $id ]              = $url;
		}
	} finally {
		restore_current_blog();
		if ( isset( $GLOBALS['wp_rewrite'] ) && is_object( $GLOBALS['wp_rewrite'] ) && method_exists( $GLOBALS['wp_rewrite'], 'init' ) ) {
			$GLOBALS['wp_rewrite']->init();
		}
	}
	return $out;
}

/**
 * Returns the cross-blog permalink for a single post ('' on failure).
 *
 * @param int $blog_id Blog ID owning the post.
 * @param int $post_id Post ID.
 * @return string Absolute permalink URL or ''.
 */
function sagnis_multilingual_get_blog_permalink( $blog_id, $post_id ) {
	$blog_id = (int) $blog_id;
	$post_id = absint( $post_id );
	if ( $post_id < 1 ) {
		return '';
	}
	$urls = sagnis_multilingual_call_for_blog_urls( $blog_id, array( $post_id ) );
	return isset( $urls[ $post_id ] ) && is_string( $urls[ $post_id ] ) ? $urls[ $post_id ] : '';
}

/**
 * Returns a target blog's absolute home URL for a path without switching blogs.
 *
 * @param int    $blog_id Blog ID.
 * @param string $path    Path relative to blog home (default `'/'`).
 * @return string Absolute home URL or '' on failure.
 */
function &sagnis_multilingual_home_url_memo_storage() {
	static $memo = array();
	return $memo;
}

/**
 * @param int    $blog_id Blog ID.
 * @param string $path    Path relative to blog home.
 * @return string Absolute home URL or '' on failure.
 */
function sagnis_multilingual_get_blog_home_url( $blog_id, $path = '/' ) {
	if ( ! function_exists( 'get_home_url' ) ) {
		return '';
	}
	$blog_id = (int) $blog_id;
	$path    = (string) $path;
	$memo    = &sagnis_multilingual_home_url_memo_storage();
	$key     = $blog_id . ':' . $path;
	if ( array_key_exists( $key, $memo ) ) {
		return $memo[ $key ];
	}
	$cb  = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : $blog_id;
	$url = get_home_url( $blog_id === $cb ? null : $blog_id, $path );
	$memo[ $key ] = is_string( $url ) && '' !== $url ? $url : '';
	return $memo[ $key ];
}

/**
 * Pure computation of the cookie Domain attribute for scoped subdomain SSO.
 *
 * Returns `.<network_domain>` for the network host itself or a dot-boundary subdomain
 * (`de.example.com` matches `example.com`, `notexample.com` does not), and `''` for
 * custom domains, IP literals, localhost, or when `$sso_enabled` is false. Ports are ignored.
 *
 * @param mixed $host           Current request host (may include port).
 * @param mixed $network_domain Network domain (may include port).
 * @param bool  $sso_enabled    Whether cross-subdomain SSO cookie sharing is enabled.
 * @return string `.<network_domain>` or `''` (host-only cookie).
 */
function sagnis_multilingual_compute_cookie_domain( $host, $network_domain, $sso_enabled = true ) {
	if ( ! $sso_enabled || ! is_string( $host ) || ! is_string( $network_domain ) ) {
		return '';
	}
	$h  = sagnis_multilingual_strip_host_port( $host );
	$nd = sagnis_multilingual_strip_host_port( $network_domain );
	if ( '' === $h || '' === $nd ) {
		return '';
	}
	if ( false !== filter_var( $h, FILTER_VALIDATE_IP ) || false !== filter_var( $nd, FILTER_VALIDATE_IP ) ) {
		return '';
	}
	if ( 'localhost' === $h || 'localhost' === $nd ) {
		return '';
	}
	if ( $h === $nd ) {
		return '.' . $nd;
	}
	$suffix = '.' . $nd;
	if ( strlen( $h ) > strlen( $suffix ) && substr( $h, -strlen( $suffix ) ) === $suffix ) {
		return '.' . $nd;
	}
	return '';
}

/**
 * `muplugins_loaded` callback defining `COOKIE_DOMAIN` for subdomain SSO when appropriate.
 *
 * Runs before `wp_cookie_constants()` so core keeps our value. Respects an explicit
 * `COOKIE_DOMAIN`, non-multisite, `SUBDOMAIN_INSTALL=true`, and empty/CLI `HTTP_HOST`.
 *
 * @return void
 */
function sagnis_multilingual_prepare_cookie_domain() {
	if ( defined( 'COOKIE_DOMAIN' ) ) {
		return;
	}
	if ( ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
		return;
	}
	if ( function_exists( 'is_subdomain_install' ) && is_subdomain_install() ) {
		return;
	}
	$host = isset( $_SERVER['HTTP_HOST'] ) && is_string( $_SERVER['HTTP_HOST'] ) ? $_SERVER['HTTP_HOST'] : '';
	if ( '' === $host ) {
		return;
	}
	$network_domain = defined( 'DOMAIN_CURRENT_SITE' ) ? (string) DOMAIN_CURRENT_SITE : '';
	$network        = sagnis_multilingual_safe_get_network();
	if ( is_object( $network ) && ! empty( $network->domain ) ) {
		$network_domain = (string) $network->domain;
	}
	if ( '' === $network_domain ) {
		return;
	}
	/**
	 * Filters whether cross-subdomain login cookies (`Domain=.network-domain`) are enabled.
	 *
	 * @param bool $enabled Default true. Disable if untrusted apps run on sibling subdomains.
	 */
	$enabled   = (bool) apply_filters( 'sagnis.multilingual_subdomain_cookie_sso', true );
	$cookie_domain = sagnis_multilingual_compute_cookie_domain( $host, $network_domain, $enabled );
	if ( '' !== $cookie_domain ) {
		define( 'COOKIE_DOMAIN', $cookie_domain );
	}
}

/**
 * `clear_auth_cookie` callback clearing legacy host-only auth cookies on logout.
 *
 * Only acts when a scoped `COOKIE_DOMAIN` is in effect and headers are not yet sent.
 * Always passes `domain => ''` so host-only legacy cookies are expired, never domain cookies.
 *
 * @return void
 */
function sagnis_multilingual_clear_legacy_host_only_cookies() {
	if ( ! defined( 'COOKIE_DOMAIN' ) || '' === COOKIE_DOMAIN || headers_sent() ) {
		return;
	}
	$map = array(
		'AUTH_COOKIE'        => array( 'ADMIN_COOKIE_PATH', 'COOKIEPATH', 'PLUGINS_COOKIE_PATH' ),
		'SECURE_AUTH_COOKIE' => array( 'ADMIN_COOKIE_PATH', 'COOKIEPATH' ),
		'LOGGED_IN_COOKIE'   => array( 'COOKIEPATH', 'SITECOOKIEPATH' ),
	);
	$sent = array();
	$ssl  = function_exists( 'is_ssl' ) ? (bool) is_ssl() : false;
	foreach ( $map as $name_const => $path_consts ) {
		if ( ! defined( $name_const ) ) {
			continue;
		}
		$name = constant( $name_const );
		foreach ( $path_consts as $path_const ) {
			if ( ! defined( $path_const ) ) {
				continue;
			}
			$path = constant( $path_const );
			$key  = $name . '|' . $path;
			if ( isset( $sent[ $key ] ) ) {
				continue;
			}
			$sent[ $key ] = true;
			setcookie(
				$name,
				' ',
				array(
					'expires'  => time() - 42000,
					'path'     => $path,
					'domain'   => '',
					'secure'   => $ssl,
					'httponly' => true,
				)
			);
		}
	}
}

/**
 * Core `allowed_redirect_hosts` filter callback adding active language and network hosts.
 *
 * Hostnames are lowercased and stripped of ports, deduplicated, and never derived from request data.
 *
 * @param array $hosts Existing allowed redirect hosts.
 * @return array Filtered list of allowed hosts.
 */
function sagnis_multilingual_filter_allowed_redirect_hosts( $hosts ) {
	$hosts = is_array( $hosts ) ? $hosts : array();
	$out   = array();
	foreach ( $hosts as $host ) {
		if ( is_string( $host ) && '' !== $host ) {
			$out[] = strtolower( $host );
		}
	}
	$network = sagnis_multilingual_safe_get_network();
	if ( is_object( $network ) && ! empty( $network->domain ) ) {
		$net_host = sagnis_multilingual_strip_host_port( (string) $network->domain );
		if ( '' !== $net_host ) {
			$out[] = $net_host;
		}
	}
	foreach ( sagnis_multilingual_get_languages( array( 'active_only' => true ) ) as $entry ) {
		$host = sagnis_multilingual_strip_host_port( $entry['domain'] );
		if ( '' !== $host ) {
			$out[] = $host;
		}
	}
	return array_values( array_unique( $out ) );
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'muplugins_loaded', 'sagnis_multilingual_prepare_cookie_domain', 10, 0 );
	add_action( 'clear_auth_cookie', 'sagnis_multilingual_clear_legacy_host_only_cookies', 10, 0 );
	add_action( 'clean_post_cache', 'sagnis_multilingual_on_clean_post_cache_forget_url', 20, 2 );
}

// ---------------------------------------------------------------------------
// Site provisioning, lifecycle, group CRUD, WPLANG sync and reachability (#335-C).
// Cross-context and side-effect-free at load time; every write below is explicitly
// actor-capability-gated (`manage_network`) and never runs on a front-end GET read.
// ---------------------------------------------------------------------------

/**
 * Verifies that an actor has `manage_network` and resolves default current user ID.
 *
 * @param int $actor_user_id Actor user ID (0 falls back to current user ID).
 * @return int|WP_Error Positive actor user ID or WP_Error `sagnis_multilingual_forbidden`.
 */
function sagnis_multilingual_resolve_network_actor( $actor_user_id ) {
	$actor = (int) $actor_user_id;
	if ( $actor < 1 && function_exists( 'get_current_user_id' ) ) {
		$actor = (int) get_current_user_id();
	}
	// Core `user_can()` converts unknown IDs into WP_User(0), and `is_super_admin(0)` checks the
	// *current* super-admin on Multisite — so always require a real existing user first.
	$user_exists = true;
	if ( function_exists( 'get_userdata' ) ) {
		$u = get_userdata( $actor );
		$user_exists = is_object( $u ) && ( ! method_exists( $u, 'exists' ) || (bool) $u->exists() );
	}
	if ( $actor < 1 || ! $user_exists || ! function_exists( 'user_can' ) || ! user_can( $actor, 'manage_network' ) ) {
		return new WP_Error( 'sagnis_multilingual_forbidden', 'Network administrator permission (manage_network) is required to manage multilingual languages and site groups.' );
	}
	return $actor;
}

/**
 * Returns a reference to the scoped WPLANG locale stack for core option sanitization.
 *
 * Core `sanitize_option('WPLANG', ...)` (formatting.php) silently reverts non-empty locales
 * missing from `get_available_languages()` back to the previous `WPLANG` option. Pushing a
 * target locale here only while creating the site / updating its `WPLANG` option lets core
 * persist the exact intended locale even before its pack download finishes.
 *
 * @return string[] Stack of temporary WPLANG locales.
 */
function &sagnis_multilingual_wplang_locale_storage() {
	static $locales = array();
	return $locales;
}

/**
 * Core `get_available_languages` filter callback active only inside WPLANG write scopes.
 *
 * @param string[] $languages Installed language codes.
 * @return string[] Installed codes plus temporary target WPLANG locales when scoped.
 */
function sagnis_multilingual_filter_wplang_available_languages( $languages ) {
	$extra = sagnis_multilingual_wplang_locale_storage();
	if ( empty( $extra ) ) {
		return $languages;
	}
	$base = is_array( $languages ) ? $languages : array();
	return array_values( array_unique( array_merge( $base, $extra ) ) );
}

/**
 * Pushes a locale onto the WPLANG sanitization scope stack.
 *
 * @param string $locale Canonical locale code (`en_US` also safe; `''` not needed).
 * @return int Count pushed (always 1 on non-empty push).
 */
function sagnis_multilingual_push_wplang_locale( $locale ) {
	if ( ! is_string( $locale ) || '' === $locale ) {
		return 0;
	}
	$store   = &sagnis_multilingual_wplang_locale_storage();
	$store[] = $locale;
	return 1;
}

/**
 * Pops N locales from the WPLANG sanitization scope stack.
 *
 * @param int $count Count to pop.
 * @return void
 */
function sagnis_multilingual_pop_wplang_locale( $count ) {
	$store = &sagnis_multilingual_wplang_locale_storage();
	$keep  = max( 0, count( $store ) - (int) $count );
	$store = array_slice( $store, 0, $keep );
}

/**
 * Returns the strict allowlist of auto-assignable default member roles.
 *
 * @return string[] Allowed role slugs.
 */
function sagnis_multilingual_default_member_role_allowlist() {
	return array( 'editor', 'author', 'contributor' );
}

/**
 * Returns the validated default member role for auto-provisioned memberships (#336).
 *
 * Defaults to `'editor'` and hard-falls back to `'editor'` if stored or filtered value
 * is outside `editor|author|contributor` (never `administrator` or `super-admin`).
 *
 * @return string One of `editor`, `author`, `contributor`.
 */
function sagnis_multilingual_get_default_member_role() {
	$stored = function_exists( 'get_site_option' ) ? get_site_option( 'sagnis_multilingual_default_member_role', 'editor' ) : 'editor';
	if ( ! is_string( $stored ) || '' === $stored ) {
		$stored = 'editor';
	}
	/**
	 * Filters the default member role granted to new users on language blogs.
	 *
	 * Only `editor`, `author` and `contributor` are accepted; any other value is
	 * coerced back to `editor` so auto-granted membership can never grant admin.
	 *
	 * @param string $role Stored default member role (default `'editor'`).
	 */
	$role = apply_filters( 'sagnis.multilingual_default_member_role', $stored );
	if ( ! is_string( $role ) || ! in_array( $role, sagnis_multilingual_default_member_role_allowlist(), true ) ) {
		return 'editor';
	}
	return $role;
}

/**
 * Saves the default member role sitemeta after strict allowlist validation.
 *
 * @param mixed $role Candidate role slug.
 * @return true|WP_Error True on success, WP_Error on invalid/disallowed role.
 */
function sagnis_multilingual_save_default_member_role( $role ) {
	if ( ! is_string( $role ) || ! in_array( $role, sagnis_multilingual_default_member_role_allowlist(), true ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_default_member_role', 'Default member role must be one of editor, author or contributor.' );
	}
	if ( ! function_exists( 'update_site_option' ) ) {
		return new WP_Error( 'sagnis_multilingual_option_unavailable', 'Network option storage is unavailable.' );
	}
	update_site_option( 'sagnis_multilingual_default_member_role', $role );
	return true;
}

/**
 * Generates a UUID v4 string for the provisioning lock token.
 *
 * @return string UUID string.
 */
function sagnis_multilingual_generate_lock_uuid() {
	if ( function_exists( 'wp_generate_uuid4' ) ) {
		return (string) wp_generate_uuid4();
	}
	$bytes    = random_bytes( 16 );
	$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
	$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
	$hex      = bin2hex( $bytes );
	return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
}

/**
 * Acquires the MySQL advisory mutex serializing provisioning lock option bookkeeping (false on non-MySQL drivers).
 *
 * @return bool True when mutex is held.
 */
function sagnis_multilingual_acquire_option_mutex() {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
		return false;
	}
	$prev_sup = $wpdb->suppress_errors( true );
	try {
		$got = $wpdb->get_var( "SELECT GET_LOCK('sagnis_ml_prov_lock_mutex', 5)" );
	} catch ( \Throwable $e ) {
		$got = null;
	} finally {
		$wpdb->suppress_errors( $prev_sup );
	}
	return '1' === (string) $got || 1 === $got;
}

/**
 * Releases the MySQL advisory mutex for provisioning lock bookkeeping.
 *
 * @return void
 */
function sagnis_multilingual_release_option_mutex() {
	global $wpdb;
	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
		return;
	}
	$prev_sup = $wpdb->suppress_errors( true );
	try {
		$wpdb->get_var( "SELECT RELEASE_LOCK('sagnis_ml_prov_lock_mutex')" );
	} catch ( \Throwable $e ) {
		// Advisory mutex also auto-releases when the DB connection closes.
	} finally {
		$wpdb->suppress_errors( $prev_sup );
	}
}

/**
 * Acquires the atomic network provisioning lock (stale takeover after >120 seconds).
 *
 * Serializes option check-and-set/stale-takeover/release with a MySQL advisory mutex (`GET_LOCK`)
 * when available so concurrent processes cannot both pass `add_network_option` or delete a newer token.
 *
 * @return string|WP_Error Lock token string on success, WP_Error `sagnis_multilingual_provisioning_locked` when locked.
 */
function sagnis_multilingual_acquire_provisioning_lock() {
	$mutex_held = sagnis_multilingual_acquire_option_mutex();
	try {
		$network_id = function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 1;
		$key        = 'sagnis_multilingual_provisioning_lock';
		$token      = sagnis_multilingual_generate_lock_uuid();

		if ( add_network_option( $network_id, $key, array( 'token' => $token, 'time' => time() ) ) ) {
			return $token;
		}
		$existing = get_network_option( $network_id, $key, null );
		if ( is_array( $existing ) && isset( $existing['time'] ) && is_int( $existing['time'] ) && ( time() - $existing['time'] ) > 120 ) {
			delete_network_option( $network_id, $key );
			if ( add_network_option( $network_id, $key, array( 'token' => $token, 'time' => time() ) ) ) {
				return $token;
			}
		}
		return new WP_Error( 'sagnis_multilingual_provisioning_locked', 'Another language provisioning operation is currently running. Please retry shortly.' );
	} finally {
		if ( $mutex_held ) {
			sagnis_multilingual_release_option_mutex();
		}
	}
}

/**
 * Releases the provisioning lock only when the stored token matches `$token`.
 *
 * @param mixed $token Lock token returned by `sagnis_multilingual_acquire_provisioning_lock`.
 * @return bool True when this lock was deleted, false when missing or token mismatch.
 */
function sagnis_multilingual_release_provisioning_lock( $token ) {
	if ( ! is_string( $token ) || '' === $token ) {
		return false;
	}
	$mutex_held = sagnis_multilingual_acquire_option_mutex();
	try {
		$network_id = function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 1;
		$key        = 'sagnis_multilingual_provisioning_lock';
		$existing   = get_network_option( $network_id, $key, null );
		if ( is_array( $existing ) && isset( $existing['token'] ) && is_string( $existing['token'] ) && hash_equals( $existing['token'], $token ) ) {
			delete_network_option( $network_id, $key );
			return true;
		}
		return false;
	} finally {
		if ( $mutex_held ) {
			sagnis_multilingual_release_option_mutex();
		}
	}
}

/**
 * Returns curated common WordPress locale codes allowed pre-pack-download in provisioning.
 *
 * These are standard WordPress core translation codes, so an admin can provision them
 * before the language pack is downloaded (or when pack download fails offline). Any
 * other locale remains gated by `sagnis.multilingual_allowed_locales` / installed packs.
 *
 * @return string[] Curated canonical locale codes.
 */
function sagnis_multilingual_get_curated_locales() {
	return array(
		'ar', 'bg_BG', 'bn_BD', 'ca_ES', 'cs_CZ', 'cy', 'da_DK', 'de_DE', 'el_GR', 'en_GB',
		'es_ES', 'es_MX', 'et_EE', 'eu', 'fa_IR', 'fi_FI', 'fr_FR', 'ga_IE', 'gl_ES', 'he_IL',
		'hi_IN', 'hr_HR', 'hu_HU', 'id_ID', 'is_IS', 'it_IT', 'ja', 'ko_KR', 'lt_LT', 'lv_LV',
		'mk_MK', 'ms_MY', 'nb_NO', 'nl_NL', 'pl_PL', 'pt_BR', 'pt_PT', 'ro_RO', 'ru_RU', 'sk_SK',
		'sl_SI', 'sq', 'sr_RS', 'sv_SE', 'th', 'tr_TR', 'uk_UA', 'ur', 'vi', 'zh_CN', 'zh_TW',
	);
}

/**
 * Normalizes a locale for provisioning: first `normalize_locale`, then curated pre-pack allowlist.
 *
 * @param mixed $locale Raw locale string.
 * @return string|WP_Error Canonical locale code or WP_Error.
 */
function sagnis_multilingual_normalize_provisioning_locale( $locale ) {
	$normalized = sagnis_multilingual_normalize_locale( $locale );
	if ( ! is_wp_error( $normalized ) ) {
		return $normalized;
	}
	if ( ! is_string( $locale ) ) {
		return $normalized;
	}
	$trimmed = trim( $locale );
	if ( '' === $trimmed || 'en_US' === $trimmed ) {
		return 'en_US';
	}
	if ( ! preg_match( '/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $trimmed ) || ! in_array( $trimmed, sagnis_multilingual_get_curated_locales(), true ) ) {
		return $normalized;
	}
	/**
	 * Filters the locales allowed in the multilingual language registry.
	 *
	 * Provisioning checks that an explicit allowlist filter does not veto a curated locale.
	 *
	 * @param string[] $locales Default allowed locale codes (includes curated provisioning codes).
	 */
	$allowed = apply_filters( 'sagnis.multilingual_allowed_locales', array_values( array_unique( array_merge( array( 'en_US' ), function_exists( 'get_available_languages' ) ? (array) get_available_languages() : array(), sagnis_multilingual_get_curated_locales() ) ) ) );
	if ( is_array( $allowed ) && ! in_array( $trimmed, $allowed, true ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_locale', sprintf( 'Locale %s is not in the allowed locale list.', $trimmed ) );
	}
	return $trimmed;
}

/**
 * Returns a reference to the temporary extra allowed locales stack.
 *
 * @return string[] Flat list of temporarily allowed locale codes.
 */
function &sagnis_multilingual_extra_locales_storage() {
	static $locales = array();
	return $locales;
}

/**
 * Named filter callback extending `sagnis.multilingual_allowed_locales` during registry operations.
 *
 * @param array $locales Allowed locales passed by `normalize_locale`.
 * @return array Extended allowed locales.
 */
function sagnis_multilingual_filter_management_allowed_locales( $locales ) {
	$extra = sagnis_multilingual_extra_locales_storage();
	if ( empty( $extra ) ) {
		return $locales;
	}
	$base = is_array( $locales ) ? $locales : array();
	return array_values( array_unique( array_merge( $base, $extra ) ) );
}

/**
 * Pushes temporary extra locales onto the stack and returns pushed count for `finally` pop.
 *
 * @param string[] $locales Locale codes to push.
 * @return int Number of locales pushed.
 */
function sagnis_multilingual_push_extra_locales( array $locales ) {
	$clean = array();
	foreach ( $locales as $locale ) {
		if ( is_string( $locale ) && '' !== $locale ) {
			$clean[] = $locale;
		}
	}
	$store = &sagnis_multilingual_extra_locales_storage();
	foreach ( $clean as $locale ) {
		$store[] = $locale;
	}
	return count( $clean );
}

/**
 * Pops a number of temporary extra locales previously pushed in an operation.
 *
 * @param int $count Number of entries to remove from stack tail.
 * @return void
 */
function sagnis_multilingual_pop_extra_locales( $count ) {
	$count = (int) $count;
	if ( $count < 1 ) {
		return;
	}
	$store = &sagnis_multilingual_extra_locales_storage();
	$keep  = max( 0, count( $store ) - $count );
	$store = array_slice( $store, 0, $keep );
}

/**
 * Persists a registry from management/provisioning while allowing curated locales present in it.
 *
 * Uses `$check_wp_blogs = false` by default: callers pass topology-built or freshly written
 * `wp_blogs` domain/path values and preserve #335-A structural/group/locale invariants.
 *
 * @param array $registry        Candidate registry array.
 * @param bool  $check_wp_blogs  Whether to pass `$check_wp_blogs` through to `save_registry`.
 * @return true|WP_Error Result of `sagnis_multilingual_save_registry`.
 */
function sagnis_multilingual_save_managed_registry( array $registry, $check_wp_blogs = false ) {
	$curated = sagnis_multilingual_get_curated_locales();
	$needed  = array();
	if ( isset( $registry['languages'] ) && is_array( $registry['languages'] ) ) {
		foreach ( $registry['languages'] as $lang ) {
			if ( is_array( $lang ) && isset( $lang['locale'] ) && is_string( $lang['locale'] ) && in_array( $lang['locale'], $curated, true ) ) {
				$needed[] = $lang['locale'];
			}
		}
	}
	$count = sagnis_multilingual_push_extra_locales( $needed );
	try {
		$saved = sagnis_multilingual_save_registry( $registry, (bool) $check_wp_blogs );
	} finally {
		sagnis_multilingual_pop_extra_locales( $count );
	}
	return $saved;
}

/**
 * Computes the scheme (`http` or `https`) for language site home/siteurl URLs from main/network.
 *
 * @return string `'http'` or `'https'`.
 */
function sagnis_multilingual_get_network_home_scheme() {
	$https = function_exists( 'is_ssl' ) && is_ssl();
	if ( function_exists( 'get_blog_option' ) ) {
		$home = get_blog_option( 1, 'home', '' );
		if ( is_string( $home ) && 0 === stripos( $home, 'https://' ) ) {
			$https = true;
		}
	}
	if ( ! $https && function_exists( 'get_network_option' ) ) {
		$network_id     = function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 1;
		$network_url    = get_network_option( $network_id, 'siteurl', '' );
		if ( is_string( $network_url ) && 0 === stripos( $network_url, 'https://' ) ) {
			$https = true;
		}
	}
	return $https ? 'https' : 'http';
}

/**
 * Builds canonical blog home URL without double slashes (`/` path -> bare origin).
 *
 * @param string $scheme Scheme (`http` or `https`).
 * @param string $domain Domain (possibly with `:port`).
 * @param string $path   Blog path starting and ending with `/`.
 * @return string Canonical home/siteurl base URL without trailing slash.
 */
function sagnis_multilingual_build_home_url( $scheme, $domain, $path ) {
	$suffix = ( '/' === $path || '' === $path ) ? '' : untrailingslashit( $path );
	return untrailingslashit( (string) $scheme . '://' . (string) $domain . $suffix );
}

/**
 * Cleans up network blog caches for a blog ID safely.
 *
 * @param int $blog_id Blog ID.
 * @return void
 */
function sagnis_multilingual_clean_blog_cache_safe( $blog_id ) {
	if ( ! function_exists( 'clean_blog_cache' ) ) {
		return;
	}
	$site = function_exists( 'get_site' ) ? get_site( (int) $blog_id ) : null;
	clean_blog_cache( $site ? $site : (int) $blog_id );
}

/**
 * Provisions a new language site via `wpmu_create_blog` and adds it to the registry.
 *
 * Permission-gated by `manage_network` before any writes or lock. Idempotent for an
 * already-active `(site_group, locale)` pair (returns existing entry with zero writes);
 * refuses duplicate inactive pairs so admin reactivates instead. Pack download failure
 * is non-fatal: `WPLANG` stays the target locale and a warning string is returned.
 *
 * @param array $spec        `site_group`, `locale`, optional `topology` (`path`), `custom_value`, `title`, `domain`.
 * @param int   $actor_user_id Actor user ID (0 = current user). Must have `manage_network`.
 * @return array|WP_Error `array( 'language', 'blog_id', 'pack_downloaded', 'warning', 'already_existed' )` or WP_Error.
 */
function sagnis_multilingual_provision_language( array $spec, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}

	$site_group = isset( $spec['site_group'] ) && is_string( $spec['site_group'] ) ? $spec['site_group'] : '';
	$registry   = sagnis_multilingual_get_registry();
	if ( '' === $site_group || ! isset( $registry['groups'][ $site_group ] ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_group', 'The specified site group does not exist.' );
	}

	$raw_locale = isset( $spec['locale'] ) ? $spec['locale'] : '';
	$locale     = sagnis_multilingual_normalize_provisioning_locale( $raw_locale );
	if ( is_wp_error( $locale ) ) {
		return $locale;
	}

	// Idempotency / inactive-exists checks BEFORE topology collision and before lock/writes.
	foreach ( $registry['languages'] as $existing ) {
		if ( isset( $existing['site_group'], $existing['locale'] ) && $existing['site_group'] === $site_group && $existing['locale'] === $locale ) {
			if ( ! empty( $existing['active'] ) ) {
				return array(
					'language'         => $existing,
					'blog_id'          => (int) $existing['blog_id'],
					'pack_downloaded'  => true,
					'already_existed'  => true,
					'warning'          => '',
				);
			}
			return new WP_Error( 'sagnis_multilingual_language_inactive_exists', 'An inactive language with this locale already exists in this site group. Reactivate the existing language instead of creating a duplicate.' );
		}
	}

	$topology     = isset( $spec['topology'] ) && is_string( $spec['topology'] ) && '' !== $spec['topology'] ? $spec['topology'] : 'path';
	$custom_value = isset( $spec['custom_value'] ) && is_string( $spec['custom_value'] ) ? trim( $spec['custom_value'] ) : '';
	if ( '' === $custom_value && 'domain' === $topology && isset( $spec['domain'] ) && is_string( $spec['domain'] ) ) {
		$custom_value = trim( $spec['domain'] );
	}

	$pushed_locales    = sagnis_multilingual_push_extra_locales( array( $locale ) );
	$lock_token        = null;
	$previous_user_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	$user_switched     = false;

	try {
		$lock_token = sagnis_multilingual_acquire_provisioning_lock();
		if ( is_wp_error( $lock_token ) ) {
			$lock_error = $lock_token;
			$lock_token = null;
			return $lock_error;
		}
		sagnis_multilingual_reset_registry_cache();
		$locked_registry = sagnis_multilingual_get_registry();
		foreach ( $locked_registry['languages'] as $locked_lang ) {
			if ( isset( $locked_lang['site_group'], $locked_lang['locale'] ) && $locked_lang['site_group'] === $site_group && $locked_lang['locale'] === $locale ) {
				return ! empty( $locked_lang['active'] )
					? array( 'language' => $locked_lang, 'blog_id' => (int) $locked_lang['blog_id'], 'pack_downloaded' => true, 'already_existed' => true, 'warning' => '' )
					: new WP_Error( 'sagnis_multilingual_language_inactive_exists', 'An inactive language with this locale already exists in this site group. Reactivate the existing language instead of creating a duplicate.' );
			}
		}

		$topo = sagnis_multilingual_build_topology( $locale, $topology, $custom_value );
		if ( is_wp_error( $topo ) ) {
			return $topo;
		}

		$ensure_links = sagnis_multilingual_ensure_links_table();
		if ( is_wp_error( $ensure_links ) ) {
			return $ensure_links;
		}

		$wplang           = ( 'en_US' === $locale ) ? '' : $locale;
		$pack_downloaded  = true;
		$warning          = '';
		$available_langs  = function_exists( 'get_available_languages' ) ? (array) get_available_languages() : array();

		if ( 'en_US' !== $locale && ! in_array( $locale, $available_langs, true ) ) {
			if ( ! function_exists( 'wp_download_language_pack' ) ) {
				$translation_file = ABSPATH . 'wp-admin/includes/translation-install.php';
				if ( is_file( $translation_file ) ) {
					require_once $translation_file;
				}
			}
			$can_cap = ( function_exists( 'user_can' ) && user_can( $actor, 'install_languages' ) )
				|| ( function_exists( 'is_super_admin' ) && is_super_admin( $actor ) );
			$can_fs  = ! function_exists( 'wp_can_install_language_pack' ) || (bool) wp_can_install_language_pack();

			if ( function_exists( 'wp_download_language_pack' ) && $can_fs && $can_cap ) {
				$pack_result = wp_download_language_pack( $locale );
				$pack_ok     = ( true === $pack_result || ( is_string( $pack_result ) && '' !== $pack_result ) ) && ! is_wp_error( $pack_result );
				if ( $pack_ok ) {
					$pack_downloaded = true;
				} else {
					$pack_downloaded = false;
					$warning         = 'Core language pack for ' . $locale . ' could not be downloaded; locale set and strings will fall back to English until the pack is installed.';
				}
			} else {
				$pack_downloaded = false;
				$warning         = 'Core language pack for ' . $locale . ' could not be downloaded automatically (language installation unavailable or not permitted); locale set and strings will fall back to English until the pack is installed.';
			}
		}

		$title = isset( $spec['title'] ) && is_string( $spec['title'] ) ? trim( $spec['title'] ) : '';
		if ( '' === $title ) {
			$blogname = function_exists( 'get_blog_option' ) ? (string) get_blog_option( 1, 'blogname', '' ) : '';
			$title    = trim( ( '' !== $blogname ? $blogname . ' — ' : '' ) . sagnis_multilingual_get_locale_label( $locale ) );
		}

		$scheme          = sagnis_multilingual_get_network_home_scheme();
		$main_template   = function_exists( 'get_blog_option' ) ? (string) get_blog_option( 1, 'template', '' ) : '';
		$main_stylesheet = function_exists( 'get_blog_option' ) ? (string) get_blog_option( 1, 'stylesheet', '' ) : '';
		$domain          = $topo['domain'];
		$path            = $topo['path'];
		$url             = sagnis_multilingual_build_home_url( $scheme, $domain, $path );
		$network_id      = function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 1;

		/**
		 * Filters the options array passed as the 5th argument to `wpmu_create_blog`.
		 *
		 * `public` is forced back to `1` after filtering so language sites are never noindexed.
		 *
		 * @param array $wpmu_options Initial site options including `public` and `WPLANG`.
		 * @param array $spec         Provisioning specification passed by the caller.
		 */
		$wpmu_options = apply_filters( 'sagnis.multilingual_create_blog_options', array( 'public' => 1, 'WPLANG' => $wplang ), $spec );
		if ( ! is_array( $wpmu_options ) ) {
			$wpmu_options = array( 'WPLANG' => $wplang );
		}
		$wpmu_options['public'] = 1;

		if ( $actor !== $previous_user_id && function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( $actor );
			$user_switched = true;
		}

		$installing_before = function_exists( 'wp_installing' ) ? wp_installing() : null;
		$wp_locale_scope = sagnis_multilingual_push_wplang_locale( $locale );
		try {
			$blog_id = wpmu_create_blog( $domain, $path, $title, (int) $actor, $wpmu_options, $network_id );
		} finally {
			// Core wpmu_create_blog() enables wp_installing( true ) and never restores the prior
			// flag. Restore it here so transients written later in the same request (such as
			// Network Admin flash notices after redirect) use normal option storage.
			if ( null !== $installing_before && function_exists( 'wp_installing' ) ) {
				wp_installing( $installing_before );
			}
			sagnis_multilingual_pop_wplang_locale( $wp_locale_scope );
		}
		if ( is_wp_error( $blog_id ) ) {
			return $blog_id;
		}
		if ( ( ! is_int( $blog_id ) && ! is_numeric( $blog_id ) ) || (int) $blog_id < 1 ) {
			return new WP_Error( 'sagnis_multilingual_site_create_failed', 'WordPress did not return a valid site ID for the new language site.' );
		}
		$blog_id = (int) $blog_id;
		$home_memo = &sagnis_multilingual_home_url_memo_storage();
		foreach ( array_keys( $home_memo ) as $mk ) {
			if ( 0 === strpos( $mk, $blog_id . ':' ) ) {
				unset( $home_memo[ $mk ] );
			}
		}

		if ( function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
			$wp_locale_scope = sagnis_multilingual_push_wplang_locale( $locale );
			try {
				switch_to_blog( $blog_id );
				update_option( 'home', $url );
				update_option( 'siteurl', $url );
				update_option( 'blog_public', 1 );
				update_option( 'WPLANG', $wplang );
				update_option( 'permalink_structure', '/%year%/%monthnum%/%day%/%postname%/' );
				if ( '' !== $main_template ) {
					update_option( 'template', $main_template );
				}
				if ( '' !== $main_stylesheet ) {
					update_option( 'stylesheet', $main_stylesheet );
				}

				/**
				 * Filters extra options applied to a newly provisioned language blog.
				 *
				 * Protected keys (`home`, `siteurl`, `WPLANG`, `blog_public`) are stripped from
				 * filter output and re-asserted from the computed spec values afterwards.
				 *
				 * @param array $options Extra site options (`blogname` defaults to the language site title).
				 * @param array $spec    Provisioning specification passed by the caller.
				 */
				$extra_options = apply_filters( 'sagnis.multilingual_site_options', array( 'blogname' => $title ), $spec );
				$protected     = array( 'home', 'siteurl', 'WPLANG', 'blog_public' );
				$blogname_out  = $title;
				if ( is_array( $extra_options ) ) {
					foreach ( $extra_options as $opt_key => $opt_value ) {
						if ( ! is_string( $opt_key ) || ! preg_match( '/^[a-zA-Z0-9_-]+$/D', $opt_key ) || in_array( $opt_key, $protected, true ) ) {
							continue;
						}
						if ( 'blogname' === $opt_key ) {
							if ( is_string( $opt_value ) && '' !== trim( $opt_value ) ) {
								$blogname_out = trim( $opt_value );
							}
							continue;
						}
						update_option( $opt_key, $opt_value );
					}
				}

				// Re-assert protected and canonical options from computed values.
				update_option( 'blogname', $blogname_out );
				update_option( 'home', $url );
				update_option( 'siteurl', $url );
				update_option( 'WPLANG', $wplang );
				update_option( 'blog_public', 1 );

				// Delete only exact core starter sample post ID 1 and Sample Page ID 2.
				global $wpdb;
				if ( is_object( $wpdb ) ) {
					$posts_table = method_exists( $wpdb, 'get_blog_prefix' ) ? $wpdb->get_blog_prefix( $blog_id ) . 'posts' : $wpdb->posts;
					$prev_sup    = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
					$starter     = array();
					try {
						$starter = $wpdb->get_results( "SELECT ID, post_type, post_title FROM {$posts_table} WHERE ID IN (1, 2)" );
					} finally {
						if ( method_exists( $wpdb, 'suppress_errors' ) ) {
							$wpdb->suppress_errors( $prev_sup );
						}
					}
					if ( is_array( $starter ) && function_exists( 'wp_delete_post' ) ) {
						foreach ( $starter as $row ) {
							if ( ! is_object( $row ) || ! isset( $row->ID, $row->post_type, $row->post_title ) ) {
								continue;
							}
							$is_hello = ( 1 === (int) $row->ID && 'post' === $row->post_type && 'Hello world!' === $row->post_title );
							$is_page  = ( 2 === (int) $row->ID && 'page' === $row->post_type && 'Sample Page' === $row->post_title );
							if ( $is_hello || $is_page ) {
								wp_delete_post( (int) $row->ID, true );
							}
						}
					}
				}
			} finally {
				restore_current_blog();
				sagnis_multilingual_pop_wplang_locale( $wp_locale_scope );
			}
		}

		// Network-enable inherited stylesheet in core `allowedthemes` format (`stylesheet => true`).
		if ( '' !== $main_stylesheet && function_exists( 'get_site_option' ) && function_exists( 'update_site_option' ) ) {
			$allowed = get_site_option( 'allowedthemes', array() );
			if ( ! is_array( $allowed ) ) {
				$allowed = array();
			}
			$allowed[ $main_stylesheet ] = true;
			update_site_option( 'allowedthemes', $allowed );
		}

		sagnis_multilingual_reset_registry_cache();
		$fresh_registry = sagnis_multilingual_get_registry();
		$max_order      = -1;
		foreach ( $fresh_registry['languages'] as $lang ) {
			if ( isset( $lang['site_group'] ) && $lang['site_group'] === $site_group ) {
				$max_order = max( $max_order, (int) $lang['order'] );
			}
		}
		$entry = array(
			'blog_id'    => $blog_id,
			'site_group' => $site_group,
			'locale'     => $locale,
			'topology'   => $topo['topology'],
			'domain'     => $domain,
			'path'       => $path,
			'active'     => true,
			'order'      => $max_order + 1,
		);
		$fresh_registry['languages'][ $blog_id ] = $entry;
		if ( isset( $fresh_registry['groups'][ $site_group ] ) && '' === (string) $fresh_registry['groups'][ $site_group ]['default_locale'] ) {
			$fresh_registry['groups'][ $site_group ]['default_locale'] = $locale;
		}
		$saved = sagnis_multilingual_save_managed_registry( $fresh_registry, false );
		if ( is_wp_error( $saved ) ) {
			return $saved;
		}

		sagnis_multilingual_clean_blog_cache_safe( $blog_id );
		$url_cache = &sagnis_multilingual_url_cache_storage();
		unset( $url_cache[ $blog_id ] );

		return array(
			'language'        => $entry,
			'blog_id'         => $blog_id,
			'pack_downloaded' => $pack_downloaded,
			'warning'         => $warning,
			'already_existed' => false,
		);
	} finally {
		if ( is_string( $lock_token ) && '' !== $lock_token ) {
			sagnis_multilingual_release_provisioning_lock( $lock_token );
		}
		if ( $user_switched && function_exists( 'wp_set_current_user' ) ) {
			wp_set_current_user( $previous_user_id );
		}
		sagnis_multilingual_pop_extra_locales( $pushed_locales );
	}
}

/**
 * Toggles a language's registry `active` flag non-destructively.
 *
 * Never modifies `wp_blogs` status columns and never deletes posts/blogs. Blog 1 and
 * the current group `default_locale` language cannot be deactivated.
 *
 * @param int  $blog_id      Language blog ID.
 * @param bool $active       Desired active state.
 * @param int  $actor_user_id Actor user ID (0 = current user).
 * @return array|WP_Error Updated language entry or WP_Error.
 */
function sagnis_multilingual_set_language_active( $blog_id, $active, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$blog_id  = (int) $blog_id;
	$registry = sagnis_multilingual_get_registry();
	if ( $blog_id < 1 || ! isset( $registry['languages'][ $blog_id ] ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_language', 'The language is not registered on this network.' );
	}

	$entry = $registry['languages'][ $blog_id ];
	if ( false === (bool) $active ) {
		if ( 1 === $blog_id ) {
			return new WP_Error( 'sagnis_multilingual_main_site_protected', 'The main site language cannot be deactivated.' );
		}
		$group_default = isset( $registry['groups'][ $entry['site_group'] ] ) ? (string) $registry['groups'][ $entry['site_group'] ]['default_locale'] : '';
		if ( '' !== $group_default && $entry['locale'] === $group_default ) {
			return new WP_Error( 'sagnis_multilingual_group_default_cannot_deactivate', 'Choose another default language for this site group before deactivating its default language.' );
		}
	}

	$registry['languages'][ $blog_id ]['active'] = (bool) $active;
	$saved = sagnis_multilingual_save_managed_registry( $registry, false );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	return $registry['languages'][ $blog_id ];
}

/**
 * Sets a site group's default locale to an existing active language in that group.
 *
 * @param string $site_group   Site group slug.
 * @param string $locale       Locale code (`''` maps to `en_US`).
 * @param int    $actor_user_id Actor user ID (0 = current user).
 * @return true|WP_Error True on success, WP_Error on failure.
 */
function sagnis_multilingual_set_group_default( $site_group, $locale, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$site_group = is_string( $site_group ) ? $site_group : '';
	$registry   = sagnis_multilingual_get_registry();
	if ( '' === $site_group || ! isset( $registry['groups'][ $site_group ] ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_group', 'The specified site group does not exist.' );
	}
	$norm_locale = sagnis_multilingual_normalize_provisioning_locale( $locale );
	if ( is_wp_error( $norm_locale ) ) {
		return $norm_locale;
	}
	$found = false;
	foreach ( $registry['languages'] as $entry ) {
		if ( isset( $entry['site_group'], $entry['locale'] ) && $entry['site_group'] === $site_group && $entry['locale'] === $norm_locale && ! empty( $entry['active'] ) ) {
			$found = true;
			break;
		}
	}
	if ( ! $found ) {
		return new WP_Error( 'sagnis_multilingual_invalid_group_default', 'Group default locale must match an active language in the same site group.' );
	}

	$registry['groups'][ $site_group ]['default_locale'] = $norm_locale;
	$saved = sagnis_multilingual_save_managed_registry( $registry, false );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	return true;
}

/**
 * Creates a site group container (may be empty with `default_locale => ''` until first language).
 *
 * Signature: `sagnis_multilingual_create_group( $label, $slug = '', $actor_user_id = 0 )`.
 * When `$slug` is omitted it is derived from `$label` (lowercase `[a-z0-9_-]` hyphens, max 32).
 *
 * @param string $label        Human-readable group label (sanitized via `sanitize_text_field`).
 * @param string $slug         Optional explicit group slug (`/^[a-z0-9][a-z0-9_-]{0,31}$/`).
 * @param int    $actor_user_id Actor user ID (0 = current user).
 * @return array|WP_Error `array( 'slug', 'label', 'default_locale', 'order' )` or WP_Error.
 */
function sagnis_multilingual_create_group( $label, $slug = '', $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$clean_label = is_string( $label ) ? ( function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $label ) : trim( strip_tags( $label ) ) ) : '';
	if ( '' === $clean_label ) {
		return new WP_Error( 'sagnis_multilingual_invalid_group_label', 'Group label must not be empty.' );
	}
	if ( ! is_string( $slug ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_group_slug', 'Group slug must be a string.' );
	}
	$slug = trim( $slug );
	if ( '' === $slug ) {
		$derived = strtolower( $clean_label );
		$slug    = trim( preg_replace( '/[^a-z0-9_-]+/', '-', $derived ), '-' );
		if ( '' === $slug ) {
			$slug = 'group';
		} elseif ( ! preg_match( '/^[a-z0-9]/', $slug ) ) {
			$slug = 'group-' . $slug;
		}
		$slug = rtrim( substr( $slug, 0, 32 ), '-' );
		if ( '' === $slug ) {
			$slug = 'group';
		}
	}
	if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]{0,31}$/D', $slug ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_group_slug', 'Group slug must match /^[a-z0-9][a-z0-9_-]{0,31}$/.' );
	}

	$registry = sagnis_multilingual_get_registry();
	if ( isset( $registry['groups'][ $slug ] ) ) {
		return new WP_Error( 'sagnis_multilingual_group_exists', 'A site group with that slug already exists.' );
	}
	$max_order = 0;
	foreach ( $registry['groups'] as $group ) {
		$max_order = max( $max_order, (int) $group['order'] );
	}
	$order = ( empty( $registry['groups'] ) ? 0 : $max_order + 1 );

	$registry['groups'][ $slug ] = array(
		'label'          => $clean_label,
		'default_locale' => '',
		'order'          => $order,
	);
	$registry['group_order'][]   = $slug;

	$saved = sagnis_multilingual_save_managed_registry( $registry, false );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	return array(
		'slug'           => $slug,
		'label'          => $clean_label,
		'default_locale' => '',
		'order'          => $order,
	);
}

/**
 * Renames a site group label without changing its slug.
 *
 * @param string $site_group   Group slug.
 * @param string $new_label    New group label.
 * @param int    $actor_user_id Actor user ID (0 = current user).
 * @return true|WP_Error True on success, WP_Error on failure.
 */
function sagnis_multilingual_rename_group( $site_group, $new_label, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$site_group  = is_string( $site_group ) ? $site_group : '';
	$clean_label = is_string( $new_label ) ? ( function_exists( 'sanitize_text_field' ) ? sanitize_text_field( $new_label ) : trim( strip_tags( $new_label ) ) ) : '';
	if ( '' === $clean_label ) {
		return new WP_Error( 'sagnis_multilingual_invalid_group_label', 'Group label must not be empty.' );
	}
	$registry = sagnis_multilingual_get_registry();
	if ( '' === $site_group || ! isset( $registry['groups'][ $site_group ] ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_group', 'The specified site group does not exist.' );
	}
	$registry['groups'][ $site_group ]['label'] = $clean_label;
	$saved = sagnis_multilingual_save_managed_registry( $registry, false );
	return is_wp_error( $saved ) ? $saved : true;
}

/**
 * Reorders site groups (`group_order` permutation) and updates group order indices.
 *
 * @param string[] $ordered_slugs All existing group slugs exactly once.
 * @param int      $actor_user_id Actor user ID (0 = current user).
 * @return true|WP_Error True on success, WP_Error `sagnis_multilingual_invalid_group_order` on mismatch.
 */
function sagnis_multilingual_reorder_groups( array $ordered_slugs, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$registry = sagnis_multilingual_get_registry();
	$existing = array_map( 'strval', array_keys( $registry['groups'] ) );
	$clean    = array();
	foreach ( $ordered_slugs as $slug ) {
		if ( ! is_string( $slug ) || '' === $slug ) {
			return new WP_Error( 'sagnis_multilingual_invalid_group_order', 'Ordered group slugs must be non-empty strings.' );
		}
		$clean[] = $slug;
	}
	$sorted_a = $clean;
	$sorted_b = $existing;
	sort( $sorted_a, SORT_STRING );
	sort( $sorted_b, SORT_STRING );
	if ( count( $clean ) !== count( $existing ) || $sorted_a !== $sorted_b ) {
		return new WP_Error( 'sagnis_multilingual_invalid_group_order', 'Group order must list every existing site group slug exactly once.' );
	}

	$registry['group_order'] = array_values( $clean );
	foreach ( $clean as $position => $slug ) {
		$registry['groups'][ $slug ]['order'] = $position;
	}
	$saved = sagnis_multilingual_save_managed_registry( $registry, false );
	return is_wp_error( $saved ) ? $saved : true;
}

/**
 * Reorders language entries within one site group (`order` = position).
 *
 * @param string $site_group       Group slug.
 * @param int[]  $ordered_blog_ids All blog IDs currently in the group exactly once.
 * @param int    $actor_user_id    Actor user ID (0 = current user).
 * @return true|WP_Error True on success, WP_Error on mismatch.
 */
function sagnis_multilingual_reorder_languages( $site_group, array $ordered_blog_ids, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$site_group = is_string( $site_group ) ? $site_group : '';
	$registry   = sagnis_multilingual_get_registry();
	if ( '' === $site_group || ! isset( $registry['groups'][ $site_group ] ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_group', 'The specified site group does not exist.' );
	}
	$expected = array();
	foreach ( $registry['languages'] as $entry ) {
		if ( isset( $entry['site_group'] ) && $entry['site_group'] === $site_group ) {
			$expected[] = (int) $entry['blog_id'];
		}
	}
	$clean = array();
	foreach ( $ordered_blog_ids as $bid ) {
		if ( ( ! is_int( $bid ) && ! ( is_string( $bid ) && ctype_digit( $bid ) ) ) || (int) $bid < 1 ) {
			return new WP_Error( 'sagnis_multilingual_invalid_language_order', 'Ordered language blog IDs must be positive integers.' );
		}
		$clean[] = (int) $bid;
	}
	$sa = $clean;
	$sb = $expected;
	sort( $sa, SORT_NUMERIC );
	sort( $sb, SORT_NUMERIC );
	if ( count( $clean ) !== count( $expected ) || $sa !== $sb ) {
		return new WP_Error( 'sagnis_multilingual_invalid_language_order', 'Language order must list every blog ID in this site group exactly once.' );
	}
	foreach ( $clean as $position => $bid ) {
		$registry['languages'][ $bid ]['order'] = $position;
	}
	$saved = sagnis_multilingual_save_managed_registry( $registry, false );
	return is_wp_error( $saved ) ? $saved : true;
}

/**
 * Deletes an empty non-default site group from the registry (never touches blogs).
 *
 * @param string $site_group   Group slug.
 * @param int    $actor_user_id Actor user ID (0 = current user).
 * @return true|WP_Error True on success, WP_Error on protected/non-empty/missing group.
 */
function sagnis_multilingual_delete_group( $site_group, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$site_group = is_string( $site_group ) ? $site_group : '';
	$registry   = sagnis_multilingual_get_registry();
	if ( '' === $site_group || ! isset( $registry['groups'][ $site_group ] ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_group', 'The specified site group does not exist.' );
	}
	if ( 'default' === $site_group ) {
		return new WP_Error( 'sagnis_multilingual_default_group_protected', 'The default site group cannot be deleted.' );
	}
	foreach ( $registry['languages'] as $entry ) {
		if ( isset( $entry['site_group'] ) && $entry['site_group'] === $site_group ) {
			return new WP_Error( 'sagnis_multilingual_group_not_empty', 'Move or remove all languages in this site group before deleting it.' );
		}
	}
	unset( $registry['groups'][ $site_group ] );
	$new_group_order = array();
	foreach ( $registry['group_order'] as $slug ) {
		if ( $slug !== $site_group ) {
			$new_group_order[] = $slug;
		}
	}
	$registry['group_order'] = $new_group_order;
	$saved = sagnis_multilingual_save_managed_registry( $registry, false );
	return is_wp_error( $saved ) ? $saved : true;
}

/**
 * Checks whether a blog has any rows in the shared translation links table.
 *
 * Uses suppressed SQL errors so a missing table or schema version < 1 counts as zero links.
 *
 * @param int $blog_id Blog ID to check.
 * @return bool True when at least one link row references this blog.
 */
function sagnis_multilingual_language_has_links( $blog_id ) {
	global $wpdb;
	$blog_id = (int) $blog_id;
	if ( $blog_id < 1 || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_var' ) ) {
		return false;
	}
	$table = sagnis_multilingual_links_table();
	$prev  = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		$wpdb->last_error = '';
		$found = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE blog_id = %d LIMIT 1", $blog_id ) );
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}
	if ( ! empty( $wpdb->last_error ) || null === $found || false === $found || '' === $found ) {
		return false;
	}
	return true;
}

/**
 * Moves an unlinked non-default language to another site group (optionally changing locale slug).
 *
 * Hard guards: never blog 1, never the current group's `default_locale` language (change group
 * default first), never when the language has any translation links (unlink first), never when
 * `(target_site_group, target_locale)` is occupied. `domain`/`path` topology stays unchanged.
 *
 * @param int    $blog_id           Language blog ID.
 * @param string $target_site_group Target site group slug.
 * @param string $target_locale     Target locale (`''` keeps current language locale).
 * @param int    $actor_user_id     Actor user ID (0 = current user).
 * @return array|bool|WP_Error Updated entry, `true` for identical-group/locale no-op, or WP_Error.
 */
function sagnis_multilingual_move_language_to_group( $blog_id, $target_site_group, $target_locale = '', $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$blog_id = (int) $blog_id;
	if ( 1 === $blog_id ) {
		return new WP_Error( 'sagnis_multilingual_main_site_protected', 'The main site language cannot be moved out of the default site group.' );
	}
	$target_site_group = is_string( $target_site_group ) ? $target_site_group : '';
	$registry          = sagnis_multilingual_get_registry();
	if ( '' === $target_site_group || ! isset( $registry['groups'][ $target_site_group ] ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_group', 'The target site group does not exist.' );
	}
	if ( ! isset( $registry['languages'][ $blog_id ] ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_language', 'The language is not registered on this network.' );
	}
	$entry       = $registry['languages'][ $blog_id ];
	$raw_target  = ( '' === $target_locale || null === $target_locale ) ? $entry['locale'] : $target_locale;
	$norm_target = sagnis_multilingual_normalize_provisioning_locale( $raw_target );
	if ( is_wp_error( $norm_target ) ) {
		return $norm_target;
	}
	if ( $entry['site_group'] === $target_site_group && $entry['locale'] === $norm_target ) {
		return true;
	}
	foreach ( $registry['languages'] as $other ) {
		if ( isset( $other['site_group'], $other['locale'] ) && $other['site_group'] === $target_site_group && $other['locale'] === $norm_target && (int) $other['blog_id'] !== $blog_id ) {
			return new WP_Error( 'sagnis_multilingual_language_pair_exists', 'A language with that locale already exists in the target site group.' );
		}
	}
	$current_default = isset( $registry['groups'][ $entry['site_group'] ] ) ? (string) $registry['groups'][ $entry['site_group'] ]['default_locale'] : '';
	if ( '' !== $current_default && $entry['locale'] === $current_default ) {
		return new WP_Error( 'sagnis_multilingual_group_default_cannot_move', 'Change the site group default language before moving this language to another group.' );
	}
	if ( sagnis_multilingual_language_has_links( $blog_id ) ) {
		return new WP_Error( 'sagnis_multilingual_linked_language_cannot_move', 'This language has linked translations. Unlink them before moving the language to another site group.' );
	}

	$max_order = -1;
	foreach ( $registry['languages'] as $other ) {
		if ( isset( $other['site_group'] ) && $other['site_group'] === $target_site_group ) {
			$max_order = max( $max_order, (int) $other['order'] );
		}
	}
	$registry['languages'][ $blog_id ]['site_group'] = $target_site_group;
	$registry['languages'][ $blog_id ]['locale']     = $norm_target;
	$registry['languages'][ $blog_id ]['order']      = $max_order + 1;
	if ( '' === $registry['groups'][ $target_site_group ]['default_locale'] ) {
		$registry['groups'][ $target_site_group ]['default_locale'] = $norm_target;
	}

	$saved = sagnis_multilingual_save_managed_registry( $registry, false );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	return $registry['languages'][ $blog_id ];
}

/**
 * Dedicated domain-edit action for an existing language (`wp_blogs.domain` + `home`/`siteurl` + registry).
 *
 * Keeps topology and `path` unchanged; refuses collisions via `domain_exists()` and registry.
 *
 * @param int    $blog_id       Language blog ID.
 * @param string $domain        New lowercase host (ASCII/punycode, no scheme/path).
 * @param int    $actor_user_id Actor user ID (0 = current user).
 * @return array|WP_Error Updated language entry or WP_Error.
 */
function sagnis_multilingual_update_language_domain( $blog_id, $domain, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$blog_id  = (int) $blog_id;
	$registry = sagnis_multilingual_get_registry();
	if ( $blog_id < 1 || ! isset( $registry['languages'][ $blog_id ] ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_language', 'The language is not registered on this network.' );
	}
	$validated = sagnis_multilingual_validate_host( $domain );
	if ( is_wp_error( $validated ) ) {
		return $validated;
	}
	$entry  = $registry['languages'][ $blog_id ];
	$path   = (string) $entry['path'];
	if ( strtolower( $validated ) === strtolower( (string) $entry['domain'] ) ) {
		return $entry;
	}

	$network_id = function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 1;
	$collision  = sagnis_multilingual_check_topology_collision( $validated, $path, $network_id );
	if ( is_wp_error( $collision ) ) {
		return $collision;
	}
	if ( ! function_exists( 'wp_update_site' ) ) {
		return new WP_Error( 'sagnis_multilingual_site_update_unavailable', 'WordPress site update API is unavailable.' );
	}

	$old_home = function_exists( 'get_blog_option' ) ? (string) get_blog_option( $blog_id, 'home', '' ) : '';
	$scheme   = ( 0 === stripos( $old_home, 'https://' ) ) ? 'https' : sagnis_multilingual_get_network_home_scheme();
	$updated  = wp_update_site( $blog_id, array( 'domain' => $validated, 'path' => $path ) );
	if ( is_wp_error( $updated ) ) {
		return $updated;
	}
	if ( false === $updated ) {
		return new WP_Error( 'sagnis_multilingual_site_update_failed', 'WordPress could not update the language site domain.' );
	}

	$url = sagnis_multilingual_build_home_url( $scheme, $validated, $path );
	if ( function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
		try {
			switch_to_blog( $blog_id );
			update_option( 'home', $url );
			update_option( 'siteurl', $url );
		} finally {
			restore_current_blog();
		}
	}

	$registry['languages'][ $blog_id ]['domain'] = $validated;
	$saved = sagnis_multilingual_save_managed_registry( $registry, false );
	if ( is_wp_error( $saved ) ) {
		return $saved;
	}
	sagnis_multilingual_clean_blog_cache_safe( $blog_id );
	$url_cache = &sagnis_multilingual_url_cache_storage();
	unset( $url_cache[ $blog_id ] );
	$home_memo = &sagnis_multilingual_home_url_memo_storage();
	foreach ( array_keys( $home_memo ) as $mk ) {
		if ( 0 === strpos( $mk, $blog_id . ':' ) ) {
			unset( $home_memo[ $mk ] );
		}
	}
	return $registry['languages'][ $blog_id ];
}

/**
 * Verifies that a language blog's actual `WPLANG` option matches its registry `locale`.
 *
 * Read-only: never rewrites options. Admin UI (#336) pairs this with `resync_language_wplang`.
 *
 * @param int|null $blog_id Blog ID (default current blog ID).
 * @return array|WP_Error `array( 'blog_id', 'registry_locale', 'site_wplang', 'raw_wplang', 'consistent' )` or WP_Error.
 */
function sagnis_multilingual_verify_wplang_consistency( $blog_id = null ) {
	if ( null === $blog_id ) {
		$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	}
	$blog_id = (int) $blog_id;
	$entry   = sagnis_multilingual_get_language_by_blog( $blog_id );
	if ( ! is_array( $entry ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_language', 'The blog is not registered as a language on this network.' );
	}

	$raw = '';
	if ( function_exists( 'get_blog_option' ) ) {
		$val = get_blog_option( $blog_id, 'WPLANG', '' );
		$raw = is_string( $val ) ? $val : '';
	} elseif ( function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
		try {
			switch_to_blog( $blog_id );
			$val = get_option( 'WPLANG', '' );
			$raw = is_string( $val ) ? $val : '';
		} finally {
			restore_current_blog();
		}
	}
	$site_locale = trim( $raw );
	if ( '' === $site_locale ) {
		$site_locale = 'en_US';
	}

	return array(
		'blog_id'         => $blog_id,
		'registry_locale' => (string) $entry['locale'],
		'site_wplang'     => $site_locale,
		'raw_wplang'      => $raw,
		'consistent'      => ( $site_locale === (string) $entry['locale'] ),
	);
}

/**
 * Resyncs a language blog's `WPLANG` option to its registry locale (admin one-click action).
 *
 * Maps `en_US` -> `''` and updates ONLY the target blog option; never touches user `locale` meta.
 *
 * @param int $blog_id       Language blog ID.
 * @param int $actor_user_id Actor user ID (0 = current user).
 * @return true|WP_Error True on success, WP_Error on failure.
 */
function sagnis_multilingual_resync_language_wplang( $blog_id, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$blog_id = (int) $blog_id;
	$entry   = sagnis_multilingual_get_language_by_blog( $blog_id );
	if ( ! is_array( $entry ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_language', 'The language is not registered on this network.' );
	}
	if ( ! function_exists( 'switch_to_blog' ) || ! function_exists( 'restore_current_blog' ) ) {
		return new WP_Error( 'sagnis_multilingual_blog_switch_unavailable', 'Blog context switching is unavailable.' );
	}
	$wplang          = ( 'en_US' === $entry['locale'] ) ? '' : (string) $entry['locale'];
	$wp_locale_scope = sagnis_multilingual_push_wplang_locale( (string) $entry['locale'] );
	try {
		switch_to_blog( $blog_id );
		update_option( 'WPLANG', $wplang );
	} finally {
		restore_current_blog();
		sagnis_multilingual_pop_wplang_locale( $wp_locale_scope );
	}
	sagnis_multilingual_clean_blog_cache_safe( $blog_id );
	return true;
}

/**
 * Pure SSRF IP check: every IP in a non-empty list must be public (neither private nor reserved).
 *
 * @param mixed $ips List of IPv4/IPv6 address strings.
 * @return bool True only when list is non-empty and all entries are valid public IPs.
 */
function sagnis_multilingual_ip_in_cidr( $ip, $cidr ) {
	if ( ! function_exists( 'inet_pton' ) ) {
		return false;
	}
	$parts = explode( '/', $cidr, 2 );
	$net   = @inet_pton( $parts[0] );
	$addr  = @inet_pton( (string) $ip );
	if ( false === $net || false === $addr || strlen( $net ) !== strlen( $addr ) ) {
		return false;
	}
	$bits = isset( $parts[1] ) ? (int) $parts[1] : strlen( $net ) * 8;
	$full = intdiv( $bits, 8 );
	$rem  = $bits % 8;
	if ( $full > 0 && 0 !== strncmp( $net, $addr, $full ) ) {
		return false;
	}
	if ( $rem > 0 ) {
		$mask = ( 0xff << ( 8 - $rem ) ) & 0xff;
		if ( ( ord( $net[ $full ] ) & $mask ) !== ( ord( $addr[ $full ] ) & $mask ) ) {
			return false;
		}
	}
	return true;
}

function sagnis_multilingual_ips_are_public( $ips ) {
	if ( ! is_array( $ips ) || empty( $ips ) ) {
		return false;
	}
	$extra_blocked = array(
		'100.64.0.0/10',     // Carrier-grade NAT (Tailscale/overlay ranges).
		'198.18.0.0/15',     // Benchmarking range.
		'192.0.0.0/24',      // IETF protocol assignments.
		'192.0.2.0/24',      // TEST-NET-1 documentation.
		'198.51.100.0/24',   // TEST-NET-2 documentation.
		'203.0.113.0/24',    // TEST-NET-3 documentation.
		'224.0.0.0/4',       // Multicast.
		'64:ff9b::/96',      // NAT64 (can embed loopback/link-local IPv4).
		'64:ff9b:1::/48',    // Local-use NAT64.
		'2002::/16',         // 6to4 tunnels (embed arbitrary IPv4).
		'2001:db8::/32',     // IPv6 documentation.
		'2001:2::/48',       // IPv6 benchmarking.
	);
	foreach ( $ips as $ip ) {
		if ( ! is_string( $ip ) || '' === $ip || false === filter_var( $ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
			return false;
		}
		foreach ( $extra_blocked as $cidr ) {
			if ( sagnis_multilingual_ip_in_cidr( $ip, $cidr ) ) {
				return false;
			}
		}
	}
	return true;
}

/**
 * Forces core `wp_http_validate_url` IP-range validation during Sagnis reachability probes.
 *
 * Network language domains normally pass `http_request_host_is_external` as internal network
 * hosts via `ms_allowed_http_request_hosts`, which skips core IP-range checks. Returning false
 * only for the active probe host keeps `manage_network` reachability checks honest.
 *
 * @param bool   $is_external Current external-host flag.
 * @param string $host        Request host.
 * @return bool
 */
function sagnis_multilingual_filter_probe_host_external( $is_external, $host ) {
	$guard = isset( $GLOBALS['sagnis_multilingual_probe_host_guard'] ) ? (string) $GLOBALS['sagnis_multilingual_probe_host_guard'] : '';
	if ( '' !== $guard && strtolower( (string) $host ) === $guard ) {
		return false;
	}
	return (bool) $is_external;
}

/**
 * Resolves public-probe candidate IPs for a hostname (A and AAAA records, best-effort).
 *
 * @param string $host Validated hostname (no scheme or port).
 * @return string[] Resolved IP addresses (possibly empty on DNS failure).
 */
function sagnis_multilingual_resolve_probe_ips( $host ) {
	$ips = array();
	if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
		$ips[] = $host;
	} else {
		if ( function_exists( 'gethostbynamel' ) ) {
			$a = @gethostbynamel( $host );
			if ( is_array( $a ) ) {
				$ips = array_merge( $ips, $a );
			}
		}
		if ( function_exists( 'dns_get_record' ) && defined( 'DNS_AAAA' ) ) {
			$aaaa = @dns_get_record( $host, DNS_AAAA );
			if ( is_array( $aaaa ) ) {
				foreach ( $aaaa as $record ) {
					if ( is_array( $record ) && isset( $record['ipv6'] ) && is_string( $record['ipv6'] ) ) {
						$ips[] = $record['ipv6'];
					}
				}
			}
		}
	}
	$ips = array_values( array_unique( $ips ) );
	/**
	 * Filters resolved IPs for the admin reachability probe precheck (diagnostic/testing override).
	 *
	 * All resulting IPs are still strictly verified as public via `sagnis_multilingual_ips_are_public`.
	 *
	 * @param string[] $ips  Resolved IP addresses.
	 * @param string   $host Hostname being resolved.
	 */
	$filtered = apply_filters( 'sagnis.multilingual_probe_resolved_ips', $ips, $host );
	return is_array( $filtered ) ? array_values( array_unique( array_map( 'strval', $filtered ) ) ) : $ips;
}

/**
 * Validates that a probe target host is public-safe (not IP literal, localhost, .local, .internal, private DNS).
 *
 * @param mixed $host Hostname extracted from target URL (without port).
 * @return true|WP_Error True when safe for HTTP probe, WP_Error before any HTTP request on failure.
 */
function sagnis_multilingual_assert_public_probe_host( $host ) {
	$validated = sagnis_multilingual_validate_host( $host );
	if ( is_wp_error( $validated ) ) {
		return new WP_Error( 'sagnis_multilingual_reachability_host_blocked', 'Reachability check target host is not a public domain name.' );
	}
	$ips = sagnis_multilingual_resolve_probe_ips( $validated );
	if ( empty( $ips ) ) {
		return new WP_Error( 'sagnis_multilingual_reachability_dns_failed', 'Reachability check host could not be resolved via DNS.' );
	}
	if ( ! sagnis_multilingual_ips_are_public( $ips ) ) {
		return new WP_Error( 'sagnis_multilingual_reachability_private_ip', 'Reachability check target resolved to a private or reserved IP address.' );
	}
	return true;
}

/**
 * Optional, admin-only, synchronous HTTP reachability probe for a language URL (explicit admin POST only).
 *
 * Never writes registry/options and never changes `active`. SSRF-hardened: strict host
 * validation, public-only DNS resolution, `redirection => 0`, `wp_safe_remote_get`.
 * Returns a diagnostic array (with `http_code` and `ok`/`reachable`) for HTTP responses
 * and transport failures; `WP_Error` only for pre-request permission/URL/SSRF blocks.
 *
 * @param int $blog_id       Language blog ID.
 * @param int $actor_user_id Actor user ID (0 = current user).
 * @return array|WP_Error Diagnostic result array or WP_Error for pre-request blocks.
 */
function sagnis_multilingual_check_language_reachability( $blog_id, $actor_user_id = 0 ) {
	$actor = sagnis_multilingual_resolve_network_actor( $actor_user_id );
	if ( is_wp_error( $actor ) ) {
		return $actor;
	}
	$blog_id = (int) $blog_id;
	$entry   = sagnis_multilingual_get_language_by_blog( $blog_id );
	if ( ! is_array( $entry ) ) {
		return new WP_Error( 'sagnis_multilingual_unknown_language', 'The language is not registered on this network.' );
	}
	// Build target from registry-validated domain/path (not mutable per-blog home option path).
	$scheme = sagnis_multilingual_get_network_home_scheme();
	if ( function_exists( 'get_blog_option' ) ) {
		$blog_home = (string) get_blog_option( $blog_id, 'home', '' );
		$bh_host   = function_exists( 'wp_parse_url' ) ? wp_parse_url( $blog_home, PHP_URL_HOST ) : parse_url( $blog_home, PHP_URL_HOST );
		if ( is_string( $bh_host ) && '' !== $bh_host && 0 === strcasecmp( $bh_host, (string) $entry['domain'] ) && 0 === stripos( $blog_home, 'https://' ) ) {
			$scheme = 'https';
		}
	}
	$url = sagnis_multilingual_build_home_url( $scheme, (string) $entry['domain'], (string) $entry['path'] );
	$host = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url, PHP_URL_HOST ) : parse_url( $url, PHP_URL_HOST );
	if ( ! is_string( $host ) || '' === $host ) {
		return new WP_Error( 'sagnis_multilingual_reachability_invalid_url', 'Language home URL has no valid host.' );
	}

	$safe = sagnis_multilingual_assert_public_probe_host( $host );
	if ( is_wp_error( $safe ) ) {
		return $safe;
	}

	$loopback_note = 'Loopback or DNS reachability from this server may differ from public visitors (proxies, CDN, firewalls).';
	$GLOBALS['sagnis_multilingual_probe_host_guard'] = strtolower( $host );
	try {
		$response = wp_safe_remote_get(
			$url,
			array(
				'timeout'     => 8,
				'redirection' => 0,
				'blocking'    => true,
				'sslverify'   => true,
			)
		);
	} finally {
		$GLOBALS['sagnis_multilingual_probe_host_guard'] = '';
	}
	if ( is_wp_error( $response ) ) {
		return array(
			'url'       => $url,
			'ok'        => false,
			'reachable' => false,
			'http_code' => 0,
			'message'   => 'Reachability request failed: ' . $response->get_error_message(),
			'warning'   => $loopback_note,
		);
	}
	$code = 0;
	if ( function_exists( 'wp_remote_retrieve_response_code' ) ) {
		$code = (int) wp_remote_retrieve_response_code( $response );
	} elseif ( is_array( $response ) && isset( $response['response']['code'] ) ) {
		$code = (int) $response['response']['code'];
	}
	$ok = ( $code >= 200 && $code < 400 );

	return array(
		'url'       => $url,
		'ok'        => $ok,
		'reachable' => $ok,
		'http_code' => $code,
		'message'   => $ok ? sprintf( 'Language URL responded with HTTP %d.', $code ) : sprintf( 'Language URL responded with HTTP %d (not in the 200-399 range).', $code ),
		'warning'   => $loopback_note,
	);
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'allowed_redirect_hosts', 'sagnis_multilingual_filter_allowed_redirect_hosts', 20, 1 );
	add_filter( 'sagnis.multilingual_allowed_locales', 'sagnis_multilingual_filter_management_allowed_locales', 10, 1 );
	add_filter( 'get_available_languages', 'sagnis_multilingual_filter_wplang_available_languages', 10, 1 );
	add_filter( 'http_request_host_is_external', 'sagnis_multilingual_filter_probe_host_external', 99, 2 );
}
