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
 * Site provisioning/group CRUD (#335-C) is intentionally not in this module.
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
 * Builds the in-memory v1 default registry for an unconfigured network (never persisted).
 *
 * @return array Default registry array.
 */
function sagnis_multilingual_build_default_registry() {
	$network        = function_exists( 'get_network' ) ? get_network() : null;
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
function sagnis_multilingual_validate_host( $raw_host, $args = array( 'allow_ip' => false, 'allow_local' => false ) ) {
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
			$network      = function_exists( 'get_network' ) ? get_network() : null;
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
	$network = function_exists( 'get_network' ) ? get_network() : null;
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
}

/**
 * Resolves uncached permalinks in the already-current blog context.
 *
 * @param int[] $post_ids Post IDs to resolve.
 * @return array Map of post_id => URL string ('' on non-string/false result).
 */
function sagnis_multilingual_resolve_urls_current_blog( array $post_ids ) {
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
function sagnis_multilingual_get_blog_home_url( $blog_id, $path = '/' ) {
	if ( ! function_exists( 'get_home_url' ) ) {
		return '';
	}
	$url = get_home_url( (int) $blog_id, (string) $path );
	return is_string( $url ) && '' !== $url ? $url : '';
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
	$network        = function_exists( 'get_network' ) ? get_network() : null;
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
	$network = function_exists( 'get_network' ) ? get_network() : null;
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

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'allowed_redirect_hosts', 'sagnis_multilingual_filter_allowed_redirect_hosts', 20, 1 );
}
