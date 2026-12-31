<?php
/**
 * Sagnis native multilingual front-end routing, hreflang SEO, and language switcher (#337).
 *
 * Scope of this module (Wave 2 of Alpha 11, on top of #335 registry and link helpers):
 * - Singular-only reciprocal `hreflang` alternates with 3-tier `x-default` and URL sanitizer.
 * - Public language switcher data/render APIs (`sagnis_multilingual_switcher_items`,
 *   `sagnis_multilingual_render_switcher`), dynamic block, shortcode, and placement hooks.
 * - Untranslated switcher fallback modes (`homepage`, `omit`, `archive`) bounded by site group.
 * - Inactive-language 301 redirects on `template_redirect` priority 1 (before canonical redirect).
 * - Self-contained network admin settings card and `admin_post_` save handler.
 *
 * URL policy: zero `home_url`/`site_url`/`wp_get_canonical_url`/`redirect_canonical`/sitemap filters.
 * Every cross-language link is an absolute URL from #335 cross-blog URL helpers or #335 translation
 * lookups. Including this file performs hook registration only — zero SQL or option reads at load.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/multilingual.php';

/**
 * Converts a canonical WordPress locale to a BCP-47-style hreflang code.
 *
 * Examples: `de_DE` -> `de-DE`, `en_US` -> `en-US`, `ar` -> `ar`.
 *
 * @param string $locale Canonical locale code.
 * @return string Hyphenated language tag.
 */
function sagnis_multilingual_hreflang_code( $locale ) {
	return str_replace( '_', '-', (string) $locale );
}

/**
 * Purely checks that a URL string is absolute HTTP or HTTPS with a non-empty host.
 *
 * Uses `wp_parse_url()` (or `parse_url()` fallback) only; never resolves DNS or calls
 * `wp_http_validate_url()`.
 *
 * @param mixed $url Candidate URL.
 * @return bool True when URL has http/https scheme and host.
 */
function sagnis_multilingual_is_http_url( $url ) {
	if ( ! is_string( $url ) || '' === $url ) {
		return false;
	}
	$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || ! isset( $parts['scheme'] ) ) {
		return false;
	}
	$scheme = strtolower( (string) $parts['scheme'] );
	return 'http' === $scheme || 'https' === $scheme;
}

/**
 * Sanitizes a map of `hreflang => URL` pairs before rendering `<link rel="alternate">` tags.
 *
 * Accepts `x-default` or `/^[a-z]{2,3}(?:-[A-Za-z]{2,4})?$/` keys and http(s) absolute URLs.
 * Preserves insertion order with `x-default` forced last. Never performs network lookups.
 *
 * @param array $links Raw map of hreflang codes to URLs.
 * @return array Sanitized map of hreflang codes to URLs.
 */
function sagnis_multilingual_sanitize_hreflang_links( array $links ) {
	$clean = array();
	foreach ( $links as $hreflang => $url ) {
		$code = (string) $hreflang;
		$key_ok = ( 'x-default' === $code || 1 === preg_match( '/^[a-z]{2,3}(?:-[A-Za-z]{2,4})?$/', $code ) );
		if ( ! $key_ok || ! sagnis_multilingual_is_http_url( $url ) ) {
			continue;
		}
		$clean[ $code ] = $url;
	}
	if ( array_key_exists( 'x-default', $clean ) ) {
		$x_default = $clean['x-default'];
		unset( $clean['x-default'] );
		$clean['x-default'] = $x_default;
	}
	return $clean;
}

/**
 * Reads a network sitemeta option with per-request static memoization.
 *
 * @param string $key     Option key.
 * @param mixed  $default Default value when option missing.
 * @return mixed Stored or default option value.
 */
function sagnis_multilingual_get_routing_site_option( $key, $default = null ) {
	$cache = &sagnis_multilingual_routing_option_cache_ref();
	$key   = (string) $key;
	if ( ! array_key_exists( $key, $cache ) ) {
		$cache[ $key ] = function_exists( 'get_site_option' ) ? get_site_option( $key, $default ) : $default;
	}
	return $cache[ $key ];
}

/**
 * Clears static per-request routing option memoization (used after admin saves and in tests).
 *
 * @return void
 */
function sagnis_multilingual_reset_routing_option_cache() {
	$cache = &sagnis_multilingual_routing_option_cache_ref();
	$cache = array();
}

/**
 * Returns a reference to the shared per-request routing option cache array.
 *
 * @return array Reference to memoized routing option values.
 */
function &sagnis_multilingual_routing_option_cache_ref() {
	static $cache = array();
	return $cache;
}

/**
 * Returns the validated automatic switcher placement mode (`footer`, `menu`, or `none`).
 *
 * @return string Placement mode.
 */
function sagnis_multilingual_get_switcher_auto_mode() {
	$mode = sagnis_multilingual_get_routing_site_option( 'sagnis_multilingual_switcher_auto', 'footer' );
	return in_array( $mode, array( 'footer', 'menu', 'none' ), true ) ? (string) $mode : 'footer';
}

/**
 * Resolves the untranslated fallback mode for one target language context.
 *
 * Reads `sagnis_multilingual_fallback_mode` from network sitemeta (memoized per request), applies
 * the `sagnis.multilingual_fallback_mode` filter with context, and validates against allowlist.
 *
 * @param array $context Context containing `blog_id`, `post_id`, and `target_language`.
 * @return string One of `homepage`, `omit`, or `archive`.
 */
function sagnis_multilingual_resolve_fallback_mode( array $context ) {
	$mode = sagnis_multilingual_get_routing_site_option( 'sagnis_multilingual_fallback_mode', 'homepage' );
	if ( ! is_string( $mode ) || ! in_array( $mode, array( 'homepage', 'omit', 'archive' ), true ) ) {
		$mode = 'homepage';
	}
	/**
	 * Filters the untranslated switcher fallback mode for a target language.
	 *
	 * @param string $mode    Fallback mode (`homepage`, `omit`, or `archive`).
	 * @param array  $context Context with `blog_id` (target blog ID), `post_id` (source singular post ID), and `target_language` (language entry array).
	 */
	$filtered = apply_filters( 'sagnis.multilingual_fallback_mode', $mode, $context );
	return ( is_string( $filtered ) && in_array( $filtered, array( 'homepage', 'omit', 'archive' ), true ) ) ? $filtered : 'homepage';
}

/**
 * Computes a target language blog's posts index URL for the `archive` fallback mode.
 *
 * Uses `page_for_posts` permalink via #335 cross-blog permalink helper when `show_on_front === 'page'`
 * and `page_for_posts > 0`, otherwise falls back to the target blog homepage URL.
 *
 * @param int $blog_id Target blog ID.
 * @return string Absolute URL string.
 */
function sagnis_multilingual_get_posts_index_url( $blog_id ) {
	$blog_id = (int) $blog_id;
	if ( $blog_id < 1 ) {
		return '';
	}
	$show_on_front  = 'posts';
	$page_for_posts = 0;
	if ( function_exists( 'get_blog_option' ) ) {
		$show_on_front  = get_blog_option( $blog_id, 'show_on_front', 'posts' );
		$page_for_posts = (int) get_blog_option( $blog_id, 'page_for_posts', 0 );
	} elseif ( $blog_id === (int) get_current_blog_id() && function_exists( 'get_option' ) ) {
		$show_on_front  = get_option( 'show_on_front', 'posts' );
		$page_for_posts = (int) get_option( 'page_for_posts', 0 );
	}
	if ( 'page' === $show_on_front && $page_for_posts > 0 ) {
		$url = sagnis_multilingual_get_blog_permalink( $blog_id, $page_for_posts );
		if ( is_string( $url ) && sagnis_multilingual_is_http_url( $url ) ) {
			return $url;
		}
	}
	return (string) sagnis_multilingual_get_blog_home_url( $blog_id, '/' );
}

/**
 * Prints reciprocal singular-only `hreflang` alternate tags on `wp_head` (priority 5).
 *
 * Never emits homepage URLs as post translations. Active languages in the current blog's
 * `site_group` with published linked counterparts only, plus deterministic 3-tier `x-default`.
 *
 * @return void
 */
function sagnis_multilingual_print_hreflang() {
	if ( ( function_exists( 'is_admin' ) && is_admin() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	/**
	 * Filters whether Sagnis front-end `hreflang` alternate links are enabled.
	 *
	 * @param bool $enabled Default true. Return false when an SEO plugin emits `hreflang` instead.
	 */
	$enabled = apply_filters( 'sagnis.multilingual_hreflang_enabled', true );
	if ( ! $enabled ) {
		return;
	}

	if ( ! function_exists( 'is_singular' ) || ! is_singular() ) {
		return;
	}
	$post_type = function_exists( 'get_post_type' ) ? get_post_type() : '';
	if ( ! is_string( $post_type ) || ! in_array( $post_type, sagnis_multilingual_get_linkable_post_types(), true ) ) {
		return;
	}

	$current_blog_id = (int) get_current_blog_id();
	$entry           = sagnis_multilingual_get_language_by_blog( $current_blog_id );
	if ( ! is_array( $entry ) || empty( $entry['active'] ) ) {
		return;
	}

	$group        = (string) $entry['site_group'];
	$active_langs = sagnis_multilingual_get_languages( array( 'site_group' => $group, 'active_only' => true ) );
	if ( count( $active_langs ) < 2 ) {
		return;
	}

	$active_lang_by_blog = array();
	foreach ( $active_langs as $lang ) {
		$active_lang_by_blog[ (int) $lang['blog_id'] ] = $lang;
	}

	$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
	if ( $post_id <= 0 && function_exists( 'get_the_ID' ) ) {
		$post_id = (int) get_the_ID();
	}
	if ( $post_id <= 0 ) {
		return;
	}

	$siblings = sagnis_multilingual_get_translations(
		$current_blog_id,
		$post_id,
		array(
			'include_self'    => false,
			'published_only'  => true,
			'with_urls'       => true,
		)
	);

	$self_url = (string) get_permalink( $post_id );
	$links    = array();
	$links[ sagnis_multilingual_hreflang_code( $entry['locale'] ) ] = $self_url;

	$default_locale    = (string) sagnis_multilingual_get_group_default_locale( $group );
	$default_sibling_u = '';
	foreach ( (array) $siblings as $sibling ) {
		if ( ! is_array( $sibling ) || ! isset( $sibling['blog_id'] ) ) {
			continue;
		}
		$target_blog_id = (int) $sibling['blog_id'];
		if ( $target_blog_id === $current_blog_id || ! isset( $active_lang_by_blog[ $target_blog_id ] ) ) {
			continue;
		}
		$sibling_url = isset( $sibling['url'] ) && is_string( $sibling['url'] ) ? $sibling['url'] : '';
		if ( '' === $sibling_url ) {
			continue;
		}
		$sibling_locale = (string) $sibling['locale'];
		$links[ sagnis_multilingual_hreflang_code( $sibling_locale ) ] = $sibling_url;
		if ( '' === $default_sibling_u && '' !== $default_locale && $sibling_locale === $default_locale ) {
			$default_sibling_u = $sibling_url;
		}
	}

	if ( '' !== $default_sibling_u ) {
		$x_default_url = $default_sibling_u;
	} elseif ( (string) $entry['locale'] === $default_locale && '' !== $self_url ) {
		$x_default_url = $self_url;
	} else {
		$default_blog_id = (int) sagnis_multilingual_get_group_default_blog_id( $group );
		$x_default_url   = $default_blog_id > 0 ? (string) sagnis_multilingual_get_blog_home_url( $default_blog_id, '/' ) : '';
	}
	if ( '' !== $x_default_url ) {
		$links['x-default'] = $x_default_url;
	}

	/**
	 * Filters the map of `hreflang` codes to absolute URLs before sanitization and rendering.
	 *
	 * @param array $links Map of `hreflang` codes (`en-US`, `de-DE`, `x-default`, etc.) to absolute URLs.
	 */
	$filtered_links = apply_filters( 'sagnis.multilingual_hreflang_links', $links );
	$links          = sagnis_multilingual_sanitize_hreflang_links( is_array( $filtered_links ) ? $filtered_links : array() );
	if ( empty( $links ) ) {
		return;
	}

	foreach ( $links as $hreflang => $url ) {
		echo '<link rel="alternate" hreflang="' . esc_attr( $hreflang ) . '" href="' . esc_url( $url ) . '" />' . "\n";
	}
}

/**
 * Builds language switcher item arrays for the current blog's site group.
 *
 * Public template API (keep-set). Each item has exactly:
 * `blog_id` (int), `locale` (string canonical locale), `label` (string native label),
 * `url` (string absolute URL), `is_current` (bool), `is_fallback` (bool).
 *
 * On singular views, linked published translations link to their permalinks and missing target
 * translations apply the fallback mode (`homepage` default, `omit`, `archive`). Non-singular views
 * link every active group language to its own homepage with `is_fallback => false`. Returns an
 * empty array for unregistered blogs or groups with fewer than 2 active languages.
 *
 * @param array $args Optional `include_current` (bool, default true), `site_group` (ignored cross-group override; always current blog's group), `current_post_id` (int override, default 0).
 * @return array Sequential list of switcher item arrays.
 */
function sagnis_multilingual_switcher_items( $args = array() ) {
	$defaults = array( 'include_current' => true, 'site_group' => '', 'current_post_id' => 0 );
	$args     = function_exists( 'wp_parse_args' ) ? wp_parse_args( is_array( $args ) ? $args : array(), $defaults ) : array_merge( $defaults, is_array( $args ) ? $args : array() );

	$current_blog_id = (int) get_current_blog_id();
	$current_lang    = sagnis_multilingual_get_language_by_blog( $current_blog_id );
	if ( ! is_array( $current_lang ) ) {
		return array();
	}

	// Hard site-group boundary: cross-group overrides via args are intentionally ignored.
	$group        = (string) $current_lang['site_group'];
	$active_langs = sagnis_multilingual_get_languages( array( 'site_group' => $group, 'active_only' => true ) );
	if ( count( $active_langs ) < 2 ) {
		return array();
	}

	$is_singular_view = function_exists( 'is_singular' ) && is_singular();
	$post_type        = ( $is_singular_view && function_exists( 'get_post_type' ) ) ? get_post_type() : '';
	$post_type_ok     = is_string( $post_type ) && in_array( $post_type, sagnis_multilingual_get_linkable_post_types(), true );

	$explicit_post_id = isset( $args['current_post_id'] ) && null !== $args['current_post_id'] ? (int) $args['current_post_id'] : 0;
	$post_id          = 0;
	$singular_context = false;
	if ( $explicit_post_id > 0 ) {
		$post_id          = $explicit_post_id;
		$singular_context = true;
	} elseif ( $is_singular_view && $post_type_ok && function_exists( 'get_queried_object_id' ) ) {
		$post_id          = (int) get_queried_object_id();
		$singular_context = $post_id > 0;
	}

	$linked_urls_by_blog = array();
	if ( $singular_context && $post_id > 0 ) {
		$siblings = sagnis_multilingual_get_translations(
			$current_blog_id,
			$post_id,
			array(
				'include_self'    => false,
				'published_only'  => true,
				'with_urls'       => true,
			)
		);
		foreach ( (array) $siblings as $sibling ) {
			if ( is_array( $sibling ) && isset( $sibling['blog_id'] ) && isset( $sibling['url'] ) && is_string( $sibling['url'] ) && '' !== $sibling['url'] ) {
				$linked_urls_by_blog[ (int) $sibling['blog_id'] ] = $sibling['url'];
			}
		}
	}

	$items = array();
	foreach ( $active_langs as $lang ) {
		$target_blog_id = (int) $lang['blog_id'];
		$is_current     = ( $target_blog_id === $current_blog_id );
		if ( empty( $args['include_current'] ) && $is_current ) {
			continue;
		}

		$url         = '';
		$is_fallback = false;
		if ( $singular_context && $post_id > 0 ) {
			if ( $is_current ) {
				$url = (string) get_permalink( $post_id );
			} elseif ( isset( $linked_urls_by_blog[ $target_blog_id ] ) ) {
				$url = $linked_urls_by_blog[ $target_blog_id ];
			} else {
				$mode = sagnis_multilingual_resolve_fallback_mode(
					array(
						'blog_id'          => $target_blog_id,
						'post_id'          => $post_id,
						'target_language'  => $lang,
					)
				);
				if ( 'omit' === $mode ) {
					continue;
				}
				$is_fallback = true;
				if ( 'archive' === $mode ) {
					$url = sagnis_multilingual_get_posts_index_url( $target_blog_id );
				} else {
					$url = (string) sagnis_multilingual_get_blog_home_url( $target_blog_id, '/' );
				}
			}
		} else {
			$url = (string) sagnis_multilingual_get_blog_home_url( $target_blog_id, '/' );
		}

		$items[] = array(
			'blog_id'     => $target_blog_id,
			'locale'      => (string) $lang['locale'],
			'label'       => (string) sagnis_multilingual_get_locale_label( $lang['locale'] ),
			'url'         => (string) $url,
			'is_current'  => $is_current,
			'is_fallback' => $is_fallback,
		);
	}

	/**
	 * Filters the language switcher item list before URL validation.
	 *
	 * @param array $items        Sequential list of switcher item arrays (`blog_id`, `locale`, `label`, `url`, `is_current`, `is_fallback`).
	 * @param array $args         Merged arguments passed to `sagnis_multilingual_switcher_items()`.
	 * @param array $current_lang Current blog's language registry entry array.
	 */
	$filtered_items = apply_filters( 'sagnis.multilingual_switcher_items', $items, $args, $current_lang );
	if ( ! is_array( $filtered_items ) ) {
		return array();
	}

	$clean_items = array();
	foreach ( $filtered_items as $item ) {
		if ( ! is_array( $item ) || ! isset( $item['url'] ) || ! sagnis_multilingual_is_http_url( $item['url'] ) ) {
			continue;
		}
		$clean_items[] = $item;
	}
	return array_values( $clean_items );
}

/**
 * Renders the escaped language switcher navigation markup.
 *
 * Public template API (keep-set). Returns an HTML string and never echoes. Returns `''` when
 * fewer than 2 switcher items exist.
 *
 * @param array $args Optional switcher item arguments (`include_current`, `site_group`, `current_post_id`).
 * @return string Escaped `<nav>` HTML string or empty string.
 */
function sagnis_multilingual_render_switcher( $args = array() ) {
	$items = sagnis_multilingual_switcher_items( $args );
	if ( count( $items ) < 2 ) {
		return '';
	}

	$html  = '<nav class="sagnis-language-switcher" aria-label="' . esc_attr( __( 'Languages', 'sagnis' ) ) . '">';
	$html .= '<ul class="sagnis-language-switcher-list">';
	foreach ( $items as $item ) {
		$code        = sagnis_multilingual_hreflang_code( isset( $item['locale'] ) ? $item['locale'] : '' );
		$is_current  = ! empty( $item['is_current'] );
		$li_class    = 'sagnis-language-switcher-item' . ( $is_current ? ' is-current' : '' );
		$html       .= '<li class="' . esc_attr( $li_class ) . '">';
		$html       .= '<a href="' . esc_url( $item['url'] ) . '" hreflang="' . esc_attr( $code ) . '" lang="' . esc_attr( $code ) . '"';
		if ( $is_current ) {
			$html .= ' aria-current="page"';
		}
		$html .= '>' . esc_html( (string) $item['label'] ) . '</a></li>';
	}
	$html .= '</ul></nav>';
	return $html . "\n";
}

/**
 * `init` callback registering the switcher shortcode and dynamic block type.
 *
 * @return void
 */
function sagnis_multilingual_register_switcher_endpoints() {
	if ( function_exists( 'add_shortcode' ) ) {
		add_shortcode( 'sagnis_language_switcher', 'sagnis_multilingual_shortcode_switcher' );
	}
	if ( function_exists( 'register_block_type' ) ) {
		register_block_type(
			'sagnis/language-switcher',
			array(
				'api_version'     => 3,
				'attributes'      => array(
					'showCurrent' => array(
						'type'    => 'boolean',
						'default' => true,
					),
				),
				'render_callback' => 'sagnis_multilingual_render_block_switcher',
			)
		);
	}
}

/**
 * Dynamic block `sagnis/language-switcher` render callback. Returns HTML, never echoes.
 *
 * @param array  $block_attributes Block attributes (`showCurrent` bool default true).
 * @param string $content          Inner block content (unused).
 * @return string Escaped switcher HTML.
 */
function sagnis_multilingual_render_block_switcher( $block_attributes = array(), $content = '' ) {
	unset( $content );
	$attrs        = is_array( $block_attributes ) ? $block_attributes : array();
	$include_curr = ! isset( $attrs['showCurrent'] ) || false !== $attrs['showCurrent'];
	return (string) sagnis_multilingual_render_switcher( array( 'include_current' => $include_curr ) );
}

/**
 * Shortcode `[sagnis_language_switcher]` handler. Returns HTML, never echoes.
 *
 * @param array $atts Shortcode attributes (`show_current` `'1'` default, `'0'` excludes current).
 * @return string Escaped switcher HTML.
 */
function sagnis_multilingual_shortcode_switcher( $atts = array() ) {
	$defaults = array( 'show_current' => '1' );
	$raw      = is_array( $atts ) ? $atts : array();
	$parsed   = function_exists( 'shortcode_atts' ) ? shortcode_atts( $defaults, $raw, 'sagnis_language_switcher' ) : array_merge( $defaults, $raw );
	$val      = isset( $parsed['show_current'] ) ? $parsed['show_current'] : '1';
	$include  = ! ( false === $val || 0 === $val || '0' === $val || '' === $val );
	return (string) sagnis_multilingual_render_switcher( array( 'include_current' => $include ) );
}

/**
 * `wp_footer` (priority 20) callback auto-printing the switcher once when placement is `footer`.
 *
 * Bails on admin, feeds, REST requests, non-registry blogs, inactive languages, and groups with
 * fewer than 2 active languages.
 *
 * @return void
 */
function sagnis_multilingual_footer_switcher() {
	static $printed = false;
	if ( $printed ) {
		return;
	}
	if ( ( function_exists( 'is_admin' ) && is_admin() ) || ( function_exists( 'is_feed' ) && is_feed() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	if ( 'footer' !== sagnis_multilingual_get_switcher_auto_mode() ) {
		return;
	}
	$entry = sagnis_multilingual_get_language_by_blog( (int) get_current_blog_id() );
	if ( ! is_array( $entry ) || empty( $entry['active'] ) ) {
		return;
	}

	$html = sagnis_multilingual_render_switcher();
	if ( is_string( $html ) && '' !== $html ) {
		$printed = true;
		echo $html;
	}
}

/**
 * `wp_nav_menu_items` filter (priority 20) appending switcher items to the target classic menu.
 *
 * Only active when `sagnis_multilingual_switcher_auto` is `'menu'` and the menu's `theme_location`
 * matches the `sagnis.multilingual_switcher_menu_location` filter (default `'primary'`).
 *
 * @param string   $items Menu item HTML markup.
 * @param stdClass $args  Menu arguments (`theme_location`).
 * @return string Filtered menu item HTML markup.
 */
function sagnis_multilingual_nav_menu_switcher( $items, $args = null ) {
	if ( ! is_string( $items ) || ( function_exists( 'is_admin' ) && is_admin() ) ) {
		return $items;
	}
	if ( 'menu' !== sagnis_multilingual_get_switcher_auto_mode() ) {
		return $items;
	}
	$entry = sagnis_multilingual_get_language_by_blog( (int) get_current_blog_id() );
	if ( ! is_array( $entry ) || empty( $entry['active'] ) ) {
		return $items;
	}

	$location = '';
	if ( is_object( $args ) && isset( $args->theme_location ) ) {
		$location = (string) $args->theme_location;
	} elseif ( is_array( $args ) && isset( $args['theme_location'] ) ) {
		$location = (string) $args['theme_location'];
	}
	/**
	 * Filters which classic nav menu theme location receives the automatic language switcher.
	 *
	 * @param string $location Target theme location slug (default `'primary'`).
	 */
	$target_location = apply_filters( 'sagnis.multilingual_switcher_menu_location', 'primary' );
	if ( ! is_string( $target_location ) || $location !== $target_location ) {
		return $items;
	}

	$switcher_items = sagnis_multilingual_switcher_items();
	if ( count( $switcher_items ) < 2 ) {
		return $items;
	}

	$append = '';
	foreach ( $switcher_items as $item ) {
		$code   = sagnis_multilingual_hreflang_code( isset( $item['locale'] ) ? $item['locale'] : '' );
		$append .= '<li class="menu-item sagnis-language-menu-item">';
		$append .= '<a href="' . esc_url( $item['url'] ) . '" hreflang="' . esc_attr( $code ) . '" lang="' . esc_attr( $code ) . '"';
		if ( ! empty( $item['is_current'] ) ) {
			$append .= ' aria-current="page"';
		}
		$append .= '>' . esc_html( (string) $item['label'] ) . '</a></li>';
	}
	return $items . $append;
}

/**
 * Normalizes a URL for redirect loop comparison (lowercase scheme/host, no trailing slash on path).
 *
 * @param string $url URL string.
 * @return string Normalized comparison string.
 */
function sagnis_multilingual_normalize_url_for_compare( $url ) {
	$url = trim( (string) $url );
	if ( '' === $url ) {
		return '';
	}
	$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $url ) : parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
		return rtrim( strtolower( $url ), '/' );
	}
	$scheme = isset( $parts['scheme'] ) ? strtolower( (string) $parts['scheme'] ) : 'http';
	$host   = strtolower( (string) $parts['host'] );
	$port   = isset( $parts['port'] ) ? ':' . (int) $parts['port'] : '';
	$path   = isset( $parts['path'] ) ? rtrim( (string) $parts['path'], '/' ) : '';
	$query  = isset( $parts['query'] ) ? '?' . $parts['query'] : '';
	return $scheme . '://' . $host . $port . $path . $query;
}

/**
 * Computes the current full request URL for the inactive-language redirect loop guard.
 *
 * @return string Current request absolute URL.
 */
function sagnis_multilingual_current_request_url() {
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '/';
	if ( isset( $_SERVER['HTTP_HOST'] ) && '' !== (string) $_SERVER['HTTP_HOST'] ) {
		$scheme = ( function_exists( 'is_ssl' ) && is_ssl() ) ? 'https' : 'http';
		return $scheme . '://' . (string) $_SERVER['HTTP_HOST'] . $request_uri;
	}
	if ( function_exists( 'home_url' ) ) {
		return (string) home_url( $request_uri );
	}
	return '';
}

/**
 * `template_redirect` (priority 1) callback 301-redirecting inactive language front-end URLs.
 *
 * Redirects to the published `default_locale` counterpart permalink on singular views when one
 * exists, otherwise to the group default language homepage. Skips non-GET/HEAD, admin, REST,
 * previews, and self-redirects (loop guard). Runs before core `redirect_canonical` (priority 10).
 *
 * @return void
 */
function sagnis_multilingual_maybe_redirect_inactive_language() {
	if ( ( function_exists( 'is_admin' ) && is_admin() ) || ( defined( 'REST_REQUEST' ) && REST_REQUEST ) ) {
		return;
	}
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
	if ( 'GET' !== $method && 'HEAD' !== $method ) {
		return;
	}

	$blog_id = (int) get_current_blog_id();
	$entry   = sagnis_multilingual_get_language_by_blog( $blog_id );
	if ( ! is_array( $entry ) || ! empty( $entry['active'] ) ) {
		return;
	}
	if ( function_exists( 'is_preview' ) && is_preview() ) {
		return;
	}

	$group           = (string) $entry['site_group'];
	$default_blog_id = (int) sagnis_multilingual_get_group_default_blog_id( $group );
	if ( $default_blog_id <= 0 ) {
		return;
	}
	$default_locale = (string) sagnis_multilingual_get_group_default_locale( $group );

	$dest = '';
	if ( function_exists( 'is_singular' ) && is_singular() ) {
		$post_type = function_exists( 'get_post_type' ) ? get_post_type() : '';
		if ( is_string( $post_type ) && in_array( $post_type, sagnis_multilingual_get_linkable_post_types(), true ) ) {
			$post_id = function_exists( 'get_queried_object_id' ) ? (int) get_queried_object_id() : 0;
			if ( $post_id > 0 ) {
				$siblings = sagnis_multilingual_get_translations(
					$blog_id,
					$post_id,
					array(
						'include_self'    => false,
						'published_only'  => true,
						'with_urls'       => true,
					)
				);
				foreach ( (array) $siblings as $sibling ) {
					if ( is_array( $sibling ) && isset( $sibling['locale'], $sibling['url'] ) && $sibling['locale'] === $default_locale && is_string( $sibling['url'] ) && '' !== $sibling['url'] ) {
						$dest = $sibling['url'];
						break;
					}
				}
			}
		}
	}
	if ( '' === $dest ) {
		$dest = (string) sagnis_multilingual_get_blog_home_url( $default_blog_id, '/' );
	}
	if ( '' === $dest ) {
		return;
	}

	$current_url = sagnis_multilingual_current_request_url();
	if ( '' !== $current_url && sagnis_multilingual_normalize_url_for_compare( $dest ) === sagnis_multilingual_normalize_url_for_compare( $current_url ) ) {
		return;
	}

	wp_redirect( $dest, 301 );
	exit;
}

/**
 * Renders the Front-end switcher & fallback network settings card on `sagnis.multilingual_admin_settings_cards`.
 *
 * Uses its own standalone form posting to `admin_post.php` with its own nonce action so it is
 * completely self-contained and independent of #336's settings forms. Requires `manage_network`.
 *
 * @return void
 */
function sagnis_multilingual_render_routing_settings_card() {
	if ( ! current_user_can( 'manage_network' ) ) {
		return;
	}

	$auto     = get_site_option( 'sagnis_multilingual_switcher_auto', 'footer' );
	$fallback = get_site_option( 'sagnis_multilingual_fallback_mode', 'homepage' );
	if ( ! in_array( $auto, array( 'footer', 'menu', 'none' ), true ) ) {
		$auto = 'footer';
	}
	if ( ! in_array( $fallback, array( 'homepage', 'omit', 'archive' ), true ) ) {
		$fallback = 'homepage';
	}
	?>
	<div class="card sagnis-multilingual-routing-card">
		<h2><?php esc_html_e( 'Front-end language switcher and fallback', 'sagnis-admin' ); ?></h2>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<input type="hidden" name="action" value="sagnis_multilingual_switcher_settings" />
			<?php wp_nonce_field( 'sagnis-multilingual-switcher-settings', '_wpnonce', true, true ); ?>
			<p>
				<label for="sagnis_multilingual_switcher_auto"><strong><?php esc_html_e( 'Switcher placement', 'sagnis-admin' ); ?></strong></label><br />
				<select name="switcher_auto" id="sagnis_multilingual_switcher_auto">
					<option value="footer"<?php echo 'footer' === $auto ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Automatic footer switcher (default)', 'sagnis-admin' ); ?></option>
					<option value="menu"<?php echo 'menu' === $auto ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Classic navigation menu (primary location or filtered location)', 'sagnis-admin' ); ?></option>
					<option value="none"<?php echo 'none' === $auto ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Manual placement only (block / shortcode / PHP)', 'sagnis-admin' ); ?></option>
				</select>
			</p>
			<p>
				<label for="sagnis_multilingual_fallback_mode"><strong><?php esc_html_e( 'Untranslated switcher fallback', 'sagnis-admin' ); ?></strong></label><br />
				<select name="fallback_mode" id="sagnis_multilingual_fallback_mode">
					<option value="homepage"<?php echo 'homepage' === $fallback ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Link untranslated switcher items to target language homepage (default)', 'sagnis-admin' ); ?></option>
					<option value="omit"<?php echo 'omit' === $fallback ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Hide untranslated items in switcher', 'sagnis-admin' ); ?></option>
					<option value="archive"<?php echo 'archive' === $fallback ? ' selected="selected"' : ''; ?>><?php esc_html_e( 'Link untranslated items to target language posts index', 'sagnis-admin' ); ?></option>
				</select>
			</p>
			<p class="submit">
				<button type="submit" class="button button-primary"><?php esc_html_e( 'Save switcher settings', 'sagnis-admin' ); ?></button>
			</p>
		</form>
	</div>
	<?php
}

/**
 * `admin_post_sagnis_multilingual_switcher_settings` handler saving #337 sitemeta options.
 *
 * Checks `manage_network`, POST method, and nonce; validates both values against strict allowlists
 * (falling back to safe defaults on invalid input), updates the two sitemeta options, and redirects
 * back to the network Multilingual settings page before exiting.
 *
 * @return void
 */
function sagnis_multilingual_handle_switcher_settings() {
	if ( ! current_user_can( 'manage_network' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage network settings.', 'sagnis-admin' ), 403 );
	}
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : 'GET';
	if ( 'POST' !== $method ) {
		wp_die( esc_html__( 'Invalid request method for switcher settings.', 'sagnis-admin' ), 405 );
	}
	check_admin_referer( 'sagnis-multilingual-switcher-settings' );

	$auto_raw     = isset( $_POST['switcher_auto'] ) ? (string) $_POST['switcher_auto'] : '';
	$fallback_raw = isset( $_POST['fallback_mode'] ) ? (string) $_POST['fallback_mode'] : '';
	$auto         = in_array( $auto_raw, array( 'footer', 'menu', 'none' ), true ) ? $auto_raw : 'footer';
	$fallback     = in_array( $fallback_raw, array( 'homepage', 'omit', 'archive' ), true ) ? $fallback_raw : 'homepage';

	update_site_option( 'sagnis_multilingual_switcher_auto', $auto );
	update_site_option( 'sagnis_multilingual_fallback_mode', $fallback );
	sagnis_multilingual_reset_routing_option_cache();

	wp_safe_redirect( network_admin_url( 'settings.php?page=sagnis-multilingual' ) );
	exit;
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'wp_head', 'sagnis_multilingual_print_hreflang', 5, 0 );
	add_action( 'init', 'sagnis_multilingual_register_switcher_endpoints', 10, 0 );
	add_action( 'wp_footer', 'sagnis_multilingual_footer_switcher', 20, 0 );
	add_action( 'template_redirect', 'sagnis_multilingual_maybe_redirect_inactive_language', 1, 0 );
}
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'wp_nav_menu_items', 'sagnis_multilingual_nav_menu_switcher', 20, 2 );
}

if ( function_exists( 'is_admin' ) && is_admin() ) {
	add_action( 'sagnis.multilingual_admin_settings_cards', 'sagnis_multilingual_render_routing_settings_card', 10, 0 );
	add_action( 'admin_post_sagnis_multilingual_switcher_settings', 'sagnis_multilingual_handle_switcher_settings', 10, 0 );
}
