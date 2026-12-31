<?php
/**
 * Sagnis text-domain catalogs: two-domain i18n support (#75).
 *
 * Text domains:
 * - 'sagnis'       — outside / visitor-facing strings (login, public error screens,
 *                    public starter content strings saved into posts/comments).
 * - 'sagnis-admin' — inside admin panel and installer strings (dashboard, About admin
 *                    page, Updates, Settings, Profile help, help tabs, installer).
 *
 * Provides:
 * - Runtime textdomain loading via load_textdomain_mofile and init so standard
 *   __( ..., 'sagnis' ) / __( ..., 'sagnis-admin' ) calls work in non-gettext code.
 * - Non-recursive POMO .mo lookup (sagnis_i18n_t) safe to call INSIDE gettext filter
 *   callbacks (never calls __() or translate(), so zero recursion).
 * - Canonical list of Sagnis override catalog strings for .pot generation.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Namespace slug pattern for Sagnis-owned text domains (sagnis root or sagnis-* hyphens).
 *
 * Enforced on all domains (including filter-added ones) so domain strings are always
 * filesystem- and filename-safe (never slashes, dots, uppercase, spaces, or 'default').
 */
const SAGNIS_I18N_DOMAIN_SLUG_PATTERN = '/^sagnis(?:-[a-z0-9]+)*$/';

/**
 * Validates a Sagnis text-domain slug against the namespace convention.
 *
 * @param mixed $domain Candidate domain slug.
 * @return bool
 */
function sagnis_i18n_is_valid_domain_slug( $domain ) {
	if ( ! is_string( $domain ) || '' === $domain ) {
		return false;
	}
	return 1 === preg_match( SAGNIS_I18N_DOMAIN_SLUG_PATTERN, $domain );
}

/**
 * Built-in, UNFILTERED core text-domain registry — single source of truth (#75).
 *
 * Adding a new Sagnis text domain = one entry in this array (plus its scope description
 * and any override_strings source list). Runtime loader, .mo path resolution, .pot
 * generation (tools/i18n/make-pot.php), and CI checks all read this registry automatically.
 * Intentionally unfiltered so .pot generation stays deterministic in CI regardless of plugins.
 *
 * @return array Map of domain slug => { scope: string, override_strings: string[] }.
 */
function sagnis_i18n_core_registry() {
	return array (
		  'sagnis' => 
		  array (
		    'scope' => 'Outside / visitor-facing strings (login, public error screens, public starter content strings).',
		    'override_strings' => 
		    array (
		      0 => 'Learn more about troubleshooting your site.',
		      1 => 'A Sagnis Commenter',
		      2 => 'Welcome to Sagnis. This is your first post. Edit or delete it, then start writing!',
		      3 => 'As a new Sagnis user, you should go to <a href="%s">your dashboard</a> to delete this page and create new pages for your content. Have fun!',
		      4 => 'Sagnis &rsaquo; Error',
		    ),
		  ),
		  'sagnis-admin' => 
		  array (
		    'scope' => 'Inside admin panel and installer strings (dashboard, About admin page, Updates, Settings, Profile help, help tabs, installer).',
		    'override_strings' => 
		    array (
		      0 => 'Core updates are verified Ed25519-signed Sagnis builds from your selected channel, with native 1-click install and manual verified ZIP fallback.',
		      1 => 'A Sagnis core update may be available on your subscribed channel.',
		      2 => 'Sagnis core auto-updates are off by default and opt-in only. When enabled, Stable installs patch builds on the same minor line and Alpha/Beta install newer same-channel builds; manual verified ZIPs remain available.',
		      3 => 'Sagnis is an enhancement layer on top of WordPress Core (<a href="https://example.test/wp-admin/about.php">About Sagnis</a>) with its own release version and signed channel updates. Core updates install Ed25519-verified builds natively (or from manual verified ZIPs) so WordPress.org packages cannot overwrite Sagnis, while plugin and theme updates still run from this screen.',
		      4 => '<strong>Sagnis Core</strong> &mdash; Core updates install Ed25519-verified builds natively after SHA-256 and signature checks, or you can install a manual verified ZIP from GitHub Releases. Plugin and theme updates can be run from this screen.',
		      5 => 'Sagnis automatic core updates do not run in the background unless you explicitly opt in for your selected channel.',
		      6 => '<a href="%1$s">Learn more about Sagnis</a> (WordPress compatibility %2$s).',
		      7 => 'Core auto-updates in Sagnis are off by default and opt-in only for signed channel builds (Stable patch-only on the same minor line); manual verified ZIPs are always available and WordPress.org core auto-updates stay disabled. Plugin and theme auto-updates can be enabled per item and are off by default on new installs. Auto-updates depend on the WP-Cron task scheduling system.',
		      8 => 'Sagnis is an enhancement layer on top of WordPress Core: it keeps familiar publishing tools while removing dashboard clutter and unnecessary background requests. Core updates install Ed25519-signed builds from your selected channel (native or manual verified ZIP fallback), and plugin and theme updates work normally. Learn what changes and why on the <a href="https://example.test/wp-admin/about.php">About Sagnis</a> screen (or click the &#8220;Help&#8221; tab above for screen-specific help).',
		      9 => 'The left-hand navigation menu provides links to all administration screens, with submenu items displayed on hover. You can minimize this menu to a narrow icon strip by clicking on the Collapse Menu arrow at the bottom.',
		      10 => 'Links in the Toolbar at the top of the screen connect your dashboard and the front end of your site, and provide access to your profile, Sagnis documentation, and helpful administration links.',
		      11 => '<strong>At a Glance</strong> &mdash; Displays a summary of the content on your site and identifies your active theme. Your footer and the Updates screen show the Sagnis release version separately from WordPress compatibility.',
		      12 => 'Though the terms refer to two different concepts, in practice, they can be the same address or different. For example, you can have the core Sagnis installation files in the root directory (<code>https://example.com</code>), in which case the two URLs would be the same. Or the <a href="%s">Sagnis files can be in a subdirectory</a> (<code>https://example.com/sagnis</code>). In that case, the Sagnis URL and the site URL would be different.',
		      13 => 'Most of the time, plugins play nicely with Sagnis core and with other plugins. Sometimes, though, a plugin&#8217;s code will get in the way of another plugin, causing compatibility issues. If your site starts doing strange things, this may be the problem. Try deactivating all your plugins and re-activating them in various combinations until you isolate which one(s) caused the issue.',
		      14 => 'Once you&#8217;ve saved the download file, you can use the Import function in another Sagnis or WordPress installation to import the content from this site.',
		      15 => 'In earlier versions of this platform, all importers were built-in. They are now separate plugins since most people only use them once or infrequently.',
		      16 => 'Install %s importer now',
		      17 => 'Core Constants',
		      18 => 'Welcome to Sagnis, an enhancement layer on top of WordPress Core! You are installing a complete WordPress-compatible release with a quieter dashboard, fewer unnecessary calls home, and signed native core updates (manual verified ZIP fallback also available). This is an early alpha (1.0.0) with standard core language pack support, and installs as a single site by default. Fill in the details below to get started.',
		      19 => 'Table prefix (if you want to run more than one site in a single database)',
		      20 => 'If you want to run multiple installations in a single database, change this.',
		      21 => 'If this is a local website, you can set the WP_ENVIRONMENT_TYPE environment variable or constant in wp-config.php as %2$s to enable application passwords.',
		      22 => 'About Sagnis',
		    ),
		  ),
		);
}

/**
 * Returns the runtime list of registered Sagnis text domains.
 *
 * Built-in core registry keys plus optional runtime domains from the sagnis.i18n_domains
 * filter. Every domain (core or filter-added) is validated against the Sagnis namespace
 * slug pattern and deduplicated, preventing path-traversal or malformed domains.
 *
 * @return array List of validated unique domain slugs.
 */
function sagnis_i18n_domains() {
	$core_slugs = array_keys( sagnis_i18n_core_registry() );
	$domains    = function_exists( 'apply_filters' ) ? apply_filters( 'sagnis.i18n_domains', $core_slugs ) : $core_slugs;
	if ( ! is_array( $domains ) ) {
		$domains = $core_slugs;
	}

	$valid = array();
	foreach ( $domains as $d ) {
		if ( sagnis_i18n_is_valid_domain_slug( $d ) ) {
			$valid[] = $d;
		}
	}
	return array_values( array_unique( $valid ) );
}

/**
 * Validates that a domain is a currently registered Sagnis domain (falls back to 'sagnis').
 *
 * @param mixed $domain Domain slug.
 * @return string Registered domain slug (or 'sagnis' default).
 */
function sagnis_i18n_valid_domain( $domain ) {
	if ( sagnis_i18n_is_valid_domain_slug( $domain ) && in_array( $domain, sagnis_i18n_domains(), true ) ) {
		return $domain;
	}
	return 'sagnis';
}
/**
 * Bundled directory holding sagnis-<locale>.mo and sagnis-admin-<locale>.mo files.
 *
 * @return string Trailing-slashed directory path.
 */
function sagnis_i18n_lang_dir() {
	$default = sagnis_i18n_trailingslashit( ABSPATH . 'wp-includes/sagnis/languages' );
	/**
	 * Filter sagnis.i18n_lang_dir to relocate bundled Sagnis .mo catalogs (tests/relocations).
	 * @param string $dir Directory path.
	 */
	$dir = function_exists( 'apply_filters' ) ? apply_filters( 'sagnis.i18n_lang_dir', $default ) : $default;
	return rtrim( (string) $dir, '/\\' ) . '/';
}

/**
 * Internal trailing-slash helper avoiding core function stubs in standalone tests.
 *
 * @param string $path Path.
 * @return string
 */
function sagnis_i18n_trailingslashit( $path ) {
	return rtrim( (string) $path, '/\\' ) . '/';
}

/**
 * Resolves the .mo file path for a Sagnis text domain and locale.
 *
 * Standard WordPress override path in WP_LANG_DIR (e.g. wp-content/languages/sagnis-de_DE.mo)
 * takes precedence when present; otherwise bundled path under wp-includes/sagnis/languages/.
 *
 * @param string $domain Text domain.
 * @param string $locale Locale code.
 * @return string Full path to candidate .mo file (may not exist on disk).
 */
function sagnis_i18n_mofile_path( $domain, $locale ) {
	$domain = sagnis_i18n_valid_domain( $domain );
	$loc    = 'en_US';
	if ( is_string( $locale ) && preg_match( '/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]+){0,3}$/', $locale ) ) {
		$loc = $locale;
	}
	$filename = $domain . '-' . $loc . '.mo';

	if ( defined( 'WP_LANG_DIR' ) ) {
		$override = rtrim( (string) WP_LANG_DIR, '/\\' ) . '/' . $filename;
		if ( is_file( $override ) ) {
			return $override;
		}
	}

	return sagnis_i18n_lang_dir() . $filename;
}

/**
 * Resets cached POMO MO objects (for tests or after switching locale/reloading files).
 *
 * @return void
 */
function sagnis_i18n_reset_cache() {
	$GLOBALS['sagnis_i18n_mo_cache'] = array();
}

/**
 * Loads and caches a POMO MO object for a domain and locale (null when file missing/unreadable).
 *
 * @param string $domain Text domain.
 * @param string $locale Locale code.
 * @return MO|null
 */
function sagnis_i18n_mo( $domain, $locale ) {
	$domain = sagnis_i18n_valid_domain( $domain );
	if ( ! isset( $GLOBALS['sagnis_i18n_mo_cache'] ) || ! is_array( $GLOBALS['sagnis_i18n_mo_cache'] ) ) {
		$GLOBALS['sagnis_i18n_mo_cache'] = array();
	}
	if ( array_key_exists( $domain, $GLOBALS['sagnis_i18n_mo_cache'] ) && array_key_exists( $locale, $GLOBALS['sagnis_i18n_mo_cache'][ $domain ] ) ) {
		return $GLOBALS['sagnis_i18n_mo_cache'][ $domain ][ $locale ];
	}

	$mofile = sagnis_i18n_mofile_path( $domain, $locale );
	$mo     = null;
	if ( is_file( $mofile ) ) {
		if ( ! function_exists( 'array_last' ) && is_file( ABSPATH . 'wp-includes/compat.php' ) ) {
			require_once ABSPATH . 'wp-includes/compat.php';
		}
		if ( ! class_exists( 'POMO_FileReader' ) && is_file( ABSPATH . 'wp-includes/pomo/streams.php' ) ) {
			require_once ABSPATH . 'wp-includes/pomo/streams.php';
		}
		if ( ! class_exists( 'MO' ) ) {
			require_once ABSPATH . 'wp-includes/pomo/translations.php';
			require_once ABSPATH . 'wp-includes/pomo/mo.php';
		}
		if ( class_exists( 'MO' ) ) {
			$candidate = new MO();
			if ( $candidate->import_from_file( $mofile ) ) {
				$mo = $candidate;
			}
		}
	}

	$GLOBALS['sagnis_i18n_mo_cache'][ $domain ][ $locale ] = $mo;
	return $mo;
}

/**
 * Non-recursive translation lookup in Sagnis domain catalogs.
 *
 * Safe to call inside 'gettext' filter callbacks and map return values: queries POMO
 * MO directly via MO::translate(), which never runs WP's gettext filter. When no .mo
 * catalog exists for the active locale (or string not in catalog), returns $msgid
 * unchanged — standard WordPress source-string fallback.
 *
 * @param string $msgid  Source English string to look up.
 * @param string $domain Sagnis text domain ('sagnis' or 'sagnis-admin').
 * @return string
 */
/**
 * Translate a msgid through an explicit Sagnis override map using non-recursive lookup.
 *
 * Safe to call inside gettext filter callbacks. Falls back to $translation when
 * $text is not a key in $map (or maps to null).
 *
 * @param mixed  $translation Current translation.
 * @param mixed  $text        Source msgid key.
 * @param array  $map         Map of source msgid => replacement msgid.
 * @param string $domain      Sagnis catalog domain (default 'sagnis-admin').
 * @return mixed
 */
function sagnis_i18n_translate_map( $translation, $text, array $map, $domain = 'sagnis-admin' ) {
	return isset( $map[ $text ] ) ? sagnis_i18n_t( $map[ $text ], $domain ) : $translation;
}

function sagnis_i18n_t( $msgid, $domain = 'sagnis' ) {
	if ( ! is_string( $msgid ) || '' === $msgid ) {
		return $msgid;
	}
	$domain = sagnis_i18n_valid_domain( $domain );
	$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
	$mo     = sagnis_i18n_mo( $domain, $locale );
	if ( null === $mo ) {
		return $msgid;
	}
	$translated = $mo->translate( $msgid );
	return is_string( $translated ) && '' !== $translated ? $translated : $msgid;
}

/**
 * Non-recursive plural translation lookup in a Sagnis domain catalog.
 *
 * @param string $single Singular source string.
 * @param string $plural Plural source string.
 * @param int    $number Quantity used by the locale's plural rules.
 * @param string $domain Sagnis text domain.
 * @return string
 */
function sagnis_i18n_n( $single, $plural, $number, $domain = 'sagnis' ) {
	if ( ! is_string( $single ) || ! is_string( $plural ) ) {
		return $number === 1 ? $single : $plural;
	}
	$domain = sagnis_i18n_valid_domain( $domain );
	$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
	$mo     = sagnis_i18n_mo( $domain, $locale );
	if ( null === $mo ) {
		return $number === 1 ? $single : $plural;
	}
	$translated = $mo->translate_plural( $single, $plural, (int) $number );
	return is_string( $translated ) && '' !== $translated ? $translated : ( $number === 1 ? $single : $plural );
}

/**
 * load_textdomain_mofile callback mapping Sagnis text domains to bundled .mo paths.
 *
 * @param string $mofile Existing .mo path core resolved.
 * @param string $domain Text domain being loaded.
 * @return string
 */
function sagnis_i18n_filter_textdomain_mofile( $mofile, $domain ) {
	if ( ! in_array( $domain, sagnis_i18n_domains(), true ) ) {
		return $mofile;
	}
	$locale   = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
	$resolved = sagnis_i18n_mofile_path( $domain, $locale );
	return is_file( $resolved ) ? $resolved : $mofile;
}

/**
 * Eagerly loads both Sagnis text domains on init when catalogs exist on disk.
 *
 * @return void
 */
function sagnis_i18n_load_textdomains() {
	if ( ! function_exists( 'load_textdomain' ) ) {
		return;
	}
	$locale = function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US';
	foreach ( sagnis_i18n_domains() as $domain ) {
		$mofile = sagnis_i18n_mofile_path( $domain, $locale );
		if ( is_file( $mofile ) ) {
			load_textdomain( $domain, $mofile );
		}
	}
}

/**
 * Registers WordPress textdomain hooks for Sagnis domains (idempotent).
 *
 * @return void
 */
function sagnis_i18n_register_hooks() {
	static $registered = false;
	if ( $registered || ! function_exists( 'add_filter' ) ) {
		return;
	}
	$registered = true;
	add_filter( 'load_textdomain_mofile', 'sagnis_i18n_filter_textdomain_mofile', 10, 2 );
	add_action( 'init', 'sagnis_i18n_load_textdomains', 1 );
}

/**
 * Canonical Sagnis English override output strings for a domain from core registry.
 *
 * @param string $domain Sagnis text domain.
 * @return array
 */
function sagnis_catalog_override_strings( $domain = 'sagnis' ) {
	$reg = sagnis_i18n_core_registry();
	return isset( $reg[ $domain ]['override_strings'] ) && is_array( $reg[ $domain ]['override_strings'] )
		? $reg[ $domain ]['override_strings']
		: array();
}
