<?php
/**
 * Sagnis branding modes and theme-directory loader (issue #53).
 *
 * One constant `SAGNIS_BRANDING_MODE` selects:
 * - 'sagnis' (default)  — built-in Sagnis branding (wp-content/sagnis/branding/sagnis/).
 * - 'stock'             — stock WordPress visual chrome using local core assets only,
 *                         while reporting accurate versions and keeping Sagnis
 *                         functional differences (wp-content/sagnis/branding/stock/).
 * - <custom-slug>       — end-user branding theme folder at
 *                         wp-content/sagnis/branding/<custom-slug>/ with theme.json.
 *
 * Declarative theme.json only (never executes PHP from wp-content). Slugs are
 * validated after filtering to block path traversal, and relative asset files
 * must resolve inside their theme folder via realpath().
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates a branding theme slug (strict lowercase letters, digits, hyphens).
 *
 * @param mixed $slug Candidate slug.
 * @return bool
 */
function sagnis_branding_slug_is_valid( $slug ) {
	return is_string( $slug ) && 1 === preg_match( '/^[a-z0-9][a-z0-9-]{0,62}$/', $slug );
}

/**
 * Returns the filesystem root directory containing branding themes.
 *
 * @return string
 */
function sagnis_branding_root_dir() {
	$base = defined( 'WP_CONTENT_DIR' ) ? WP_CONTENT_DIR : ABSPATH . 'wp-content';
	$root = rtrim( (string) $base, '/\\' ) . '/sagnis/branding';
	/** Filter sagnis.branding_root_dir — overrides full branding theme root (primarily for tests or relocations). */
	$root = apply_filters( 'sagnis.branding_root_dir', $root );
	return is_string( $root ) && '' !== $root ? rtrim( $root, '/\\' ) : rtrim( (string) $base, '/\\' ) . '/sagnis/branding';
}

/**
 * Returns the filesystem directory for a validated theme slug ('' if invalid).
 *
 * @param string $slug Theme slug.
 * @return string
 */
function sagnis_branding_theme_dir( $slug ) {
	if ( ! sagnis_branding_slug_is_valid( $slug ) ) {
		return '';
	}
	return sagnis_branding_root_dir() . '/' . $slug;
}

/**
 * Returns the site name used as fallback brand label for custom themes.
 *
 * @return string
 */
function sagnis_branding_site_name() {
	if ( function_exists( 'get_option' ) ) {
		$name = get_option( 'blogname' );
		if ( is_string( $name ) && '' !== trim( $name ) ) {
			return trim( $name );
		}
	}
	if ( function_exists( 'get_bloginfo' ) ) {
		$name = get_bloginfo( 'name' );
		if ( is_string( $name ) && '' !== trim( $name ) ) {
			return trim( $name );
		}
	}
	return 'Site';
}

/**
 * Clears the per-request theme cache (used after runtime filter/root changes in tests).
 */
function sagnis_reset_branding_theme_cache() {
	$GLOBALS['sagnis_branding_theme_cache'] = array();
}

/**
 * Resolves a manifest asset value to a safe URL (or '' when absent/unsafe).
 *
 * - Full http(s) URLs are allowed for images only ($allow_remote = true).
 * - Relative paths must stay inside the theme folder (realpath containment check)
 *   and may optionally be restricted to a file extension (e.g. '.css').
 *
 * @param string $slug         Theme slug.
 * @param mixed  $asset        Manifest asset value.
 * @param bool   $allow_remote Whether full http(s) URLs are permitted.
 * @param string $ext          Required lowercase file extension for relative files (e.g. '.css') or ''.
 * @return string Resolved URL or ''.
 */
function sagnis_branding_resolve_asset_url( $slug, $asset, $allow_remote = true, $ext = '' ) {
	if ( ! sagnis_branding_slug_is_valid( $slug ) || ! is_string( $asset ) || '' === trim( $asset ) ) {
		return '';
	}
	$asset = trim( $asset );

	if ( preg_match( '#^https?://#i', $asset ) ) {
		if ( ! $allow_remote ) {
			return '';
		}
		$parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $asset ) : parse_url( $asset );
		if ( is_array( $parts ) && ! empty( $parts['host'] ) ) {
			return $asset;
		}
		return '';
	}

	if ( str_starts_with( $asset, '/' ) || str_contains( $asset, '\\' ) || ! preg_match( '#^[A-Za-z0-9._/-]+$#', $asset ) ) {
		return '';
	}
	$rel = ltrim( $asset, '/' );
	if ( '' !== $ext && ! str_ends_with( strtolower( $rel ), strtolower( $ext ) ) ) {
		return '';
	}
	if ( preg_match( '#(^|/)\.\.(/|$)#', $rel ) ) {
		return '';
	}

	$dir      = sagnis_branding_theme_dir( $slug );
	$real_dir = realpath( $dir );
	$real     = realpath( $dir . '/' . $rel );
	if ( false === $real_dir || false === $real || ! is_file( $real ) ) {
		return '';
	}
	$prefix = rtrim( $real_dir, DIRECTORY_SEPARATOR ) . DIRECTORY_SEPARATOR;
	if ( $real !== $real_dir && ! str_starts_with( $real, $prefix ) ) {
		return '';
	}
	if ( '' !== $ext && ! str_ends_with( strtolower( $real ), strtolower( $ext ) ) ) {
		return '';
	}
	if ( ! function_exists( 'content_url' ) ) {
		return '';
	}

	$encoded = implode( '/', array_map( 'rawurlencode', explode( '/', $rel ) ) );
	return content_url( 'sagnis/branding/' . $slug . '/' . $encoded );
}

/**
 * Reads and normalizes theme.json from disk for a valid slug ('' fallback handled by caller).
 *
 * @param string $slug Validated slug.
 * @return array|null Normalized theme data array or null when missing/malformed.
 */
function sagnis_branding_load_theme_from_disk( $slug ) {
	$dir  = sagnis_branding_theme_dir( $slug );
	$file = $dir ? $dir . '/theme.json' : '';
	if ( ! $file || ! is_file( $file ) || ! is_readable( $file ) ) {
		return null;
	}

	$contents = file_get_contents( $file );
	$raw      = is_string( $contents ) ? json_decode( $contents, true ) : null;
	if ( ! is_array( $raw ) || JSON_ERROR_NONE !== json_last_error() ) {
		return null;
	}

	$kind = 'custom';
	if ( 'sagnis' === $slug ) {
		$kind = 'sagnis';
	} elseif ( 'stock' === $slug ) {
		$kind = 'stock';
	}

	$str = static function ( $key, $default = '' ) use ( $raw ) {
		return isset( $raw[ $key ] ) && is_string( $raw[ $key ] ) ? trim( $raw[ $key ] ) : $default;
	};

	$brand_name = $str( 'brand_name' );
	if ( '' === $brand_name ) {
		if ( 'sagnis' === $kind ) {
			$brand_name = 'Sagnis';
		} elseif ( 'stock' === $kind ) {
			$brand_name = 'WordPress';
		} else {
			$brand_name = sagnis_branding_site_name();
		}
	}

	// Custom logo: optional attachment ID takes precedence, then manifest logo (local or http(s)).
	$logo_url = '';
	if ( 'custom' === $kind ) {
		$att_id = isset( $raw['logo_attachment_id'] ) ? (int) $raw['logo_attachment_id'] : 0;
		if ( $att_id > 0 && function_exists( 'wp_get_attachment_image_src' ) ) {
			$img = wp_get_attachment_image_src( $att_id, 'full' );
			if ( is_array( $img ) && ! empty( $img[0] ) && is_string( $img[0] ) ) {
				$logo_url = $img[0];
			}
		}
		if ( '' === $logo_url ) {
			$logo_url = sagnis_branding_resolve_asset_url( $slug, $str( 'logo' ), true, '' );
		}
	}

	$favicon_url = 'custom' === $kind ? sagnis_branding_resolve_asset_url( $slug, $str( 'favicon' ), true, '' ) : '';
	$stylesheet_url = 'custom' === $kind ? sagnis_branding_resolve_asset_url( $slug, $str( 'stylesheet' ), false, '.css' ) : '';

	$accent = $str( 'accent_color' );
	if ( ! preg_match( '/^#[0-9A-Fa-f]{6}$/', $accent ) ) {
		$accent = '';
	}

	$link_url = $str( 'link_url' );
	if ( '' === $link_url || ! preg_match( '#^https?://#i', $link_url ) ) {
		$link_url = 'custom' === $kind ? ( function_exists( 'home_url' ) ? home_url( '/' ) : '' ) : '';
	}

	$logo_width  = isset( $raw['logo_width'] ) && is_numeric( $raw['logo_width'] ) ? (int) $raw['logo_width'] : 180;
	$logo_height = isset( $raw['logo_height'] ) && is_numeric( $raw['logo_height'] ) ? (int) $raw['logo_height'] : 64;
	$logo_width  = max( 16, min( 512, $logo_width ) );
	$logo_height = max( 16, min( 512, $logo_height ) );

	return array(
		'mode'            => $slug,
		'slug'            => $slug,
		'kind'            => $kind,
		'name'            => '' !== $str( 'name' ) ? $str( 'name' ) : $slug,
		'brand_name'      => $brand_name,
		'tagline'         => $str( 'tagline' ),
		'footer_text'     => '' !== $str( 'footer_text' ) ? $str( 'footer_text' ) : $brand_name,
		'link_url'        => $link_url,
		'logo_url'        => $logo_url,
		'logo_width'      => $logo_width,
		'logo_height'     => $logo_height,
		'favicon_url'     => $favicon_url,
		'accent_color'    => $accent,
		'stylesheet_url'  => $stylesheet_url,
		'dir'             => $dir,
	);
}

/**
 * Returns normalized defaults for a built-in branding slug.
 *
 * Built-in modes must remain stable when their optional on-disk manifests are
 * absent from a no-content/custom-content package.
 *
 * @param string $slug Built-in slug.
 * @return array|null
 */
function sagnis_branding_builtin_default( $slug ) {
	if ( 'stock' === $slug ) {
		return array(
			'mode'            => 'stock',
			'slug'            => 'stock',
			'kind'            => 'stock',
			'name'            => 'WordPress',
			'brand_name'      => 'WordPress',
			'tagline'         => '',
			'footer_text'     => 'WordPress',
			'link_url'        => '',
			'logo_url'        => '',
			'logo_width'      => 180,
			'logo_height'     => 64,
			'favicon_url'     => '',
			'accent_color'    => '',
			'stylesheet_url'  => '',
			'dir'             => sagnis_branding_theme_dir( 'stock' ),
			'manifest_source' => 'builtin-default',
		);
	}

	if ( 'sagnis' === $slug ) {
		return array(
			'mode'            => 'sagnis',
			'slug'            => 'sagnis',
			'kind'            => 'sagnis',
			'name'            => 'Sagnis',
			'brand_name'      => 'Sagnis',
			'tagline'         => '',
			'footer_text'     => 'Sagnis',
			'link_url'        => function_exists( 'home_url' ) ? home_url( '/' ) : '',
			'logo_url'        => '',
			'logo_width'      => 180,
			'logo_height'     => 64,
			'favicon_url'     => '',
			'accent_color'    => '',
			'stylesheet_url'  => '',
			'dir'             => sagnis_branding_theme_dir( 'sagnis' ),
			'manifest_source' => 'builtin-default',
		);
	}

	return null;
}

/**
 * Returns validated branding theme data for a slug (default: active mode).
 *
 * Falls back safely to the built-in 'sagnis' theme when the requested mode or
 * directory is invalid/missing/malformed. The sagnis.branding_mode filter value
 * is validated AFTER the filter runs so filters cannot inject traversal paths.
 *
 * @param string $slug Optional explicit slug to inspect.
 * @return array Normalized theme data array.
 */
function sagnis_branding_theme( $slug = '' ) {
	$explicit = '' !== $slug;
	$requested = $explicit ? $slug : ( defined( 'SAGNIS_BRANDING_MODE' ) && is_string( SAGNIS_BRANDING_MODE ) ? SAGNIS_BRANDING_MODE : 'sagnis' );

	if ( $explicit ) {
		$mode = $slug;
	} else {
		/** Filter sagnis.branding_mode — select branding theme by slug. */
		$mode = apply_filters( 'sagnis.branding_mode', $requested );
	}

	if ( ! sagnis_branding_slug_is_valid( $mode ) ) {
		$mode = 'sagnis';
	}

	$cache = isset( $GLOBALS['sagnis_branding_theme_cache'] ) && is_array( $GLOBALS['sagnis_branding_theme_cache'] ) ? $GLOBALS['sagnis_branding_theme_cache'] : array();
	if ( ! isset( $cache[ $mode ] ) ) {
		$loaded = sagnis_branding_load_theme_from_disk( $mode );
		if ( is_array( $loaded ) ) {
			$loaded['manifest_source'] = 'disk';
		} elseif ( 'sagnis' === $mode || 'stock' === $mode ) {
			$loaded = sagnis_branding_builtin_default( $mode );
		} elseif ( null === $loaded ) {
			$mode   = 'sagnis';
			$loaded = sagnis_branding_load_theme_from_disk( 'sagnis' );
			if ( is_array( $loaded ) ) {
				$loaded['manifest_source'] = 'disk';
			}
		}
		if ( null === $loaded ) {
			// Last-resort built-in fallback if theme.json cannot be read on disk.
			$loaded = sagnis_branding_builtin_default( 'sagnis' );
		}
		$cache[ $mode ] = $loaded;
		$GLOBALS['sagnis_branding_theme_cache'] = $cache;
	}

	$theme = $cache[ $mode ];
	/** Filter sagnis.branding_theme_data — filter theme settings array (always escaped on output). */
	$filtered_theme = apply_filters( 'sagnis.branding_theme_data', $theme, $mode );
	return is_array( $filtered_theme ) ? array_merge( $theme, $filtered_theme ) : $theme;
}

/**
 * Returns the active branding theme mode slug.
 *
 * @return string 'sagnis', 'stock', or a custom theme slug.
 */
function sagnis_branding_mode() {
	$theme = sagnis_branding_theme();
	return is_string( $theme['mode'] ) ? $theme['mode'] : 'sagnis';
}

/**
 * Whether the built-in Sagnis branding theme is active.
 *
 * @return bool
 */
function sagnis_branding_is_sagnis() {
	return 'sagnis' === sagnis_branding_mode();
}

/**
 * Whether the built-in stock-WordPress visual theme is active.
 *
 * @return bool
 */
function sagnis_branding_is_stock() {
	return 'stock' === sagnis_branding_mode();
}

/**
 * Uses Modern default/user-stored Sagnis scheme in stock and custom themes so Sagnis
 * green chrome does not fight stock WP look or a custom brand stylesheet.
 *
 * @param string $scheme Default admin color scheme slug.
 * @return string
 */
function sagnis_branding_filter_default_scheme( $scheme ) {
	return sagnis_branding_is_sagnis() ? $scheme : 'modern';
}

/**
 * Maps stored 'sagnis' admin_color to 'modern' outside Sagnis theme without DB writes.
 *
 * @param mixed $result Stored admin_color value.
 * @return mixed
 */
function sagnis_branding_filter_user_color( $result ) {
	if ( sagnis_branding_is_sagnis() ) {
		return $result;
	}
	if ( empty( $result ) || 'sagnis' === $result ) {
		return 'modern';
	}
	return $result;
}

/**
 * Enqueues a custom branding theme's local stylesheet.css inside its folder on admin screens.
 */
function sagnis_enqueue_branding_theme_stylesheet() {
	$theme = sagnis_branding_theme();
	$url   = isset( $theme['stylesheet_url'] ) && is_string( $theme['stylesheet_url'] ) ? $theme['stylesheet_url'] : '';
	if ( '' !== $url && function_exists( 'wp_enqueue_style' ) ) {
		wp_enqueue_style( 'sagnis-branding-theme', $url, array(), sagnis_version() );
	}
}

add_filter( 'sagnis.default_admin_color_scheme', 'sagnis_branding_filter_default_scheme', 5, 1 );
add_filter( 'get_user_option_admin_color', 'sagnis_branding_filter_user_color', 5, 1 );
add_action( 'admin_enqueue_scripts', 'sagnis_enqueue_branding_theme_stylesheet', 30, 0 );
