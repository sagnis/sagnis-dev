<?php
/**
 * Hook-based Sagnis identity for installer, configuration, upgrade, and repair screens.
 *
 * Uses gettext and wp_admin_css filters instead of modifying upstream template markup.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/ms-layout.php';

/**
 * Chooses and records a layout before WordPress creates the first site.
 */
function sagnis_prepare_site_table_layout() {
	static $sagnis_preparing = false;

	global $wpdb;

	if ( $sagnis_preparing || is_multisite() || defined( 'SAGNIS_SITE_TABLE_WIDTH' ) || is_blog_installed() ) {
		return;
	}

	// Early bootstrap runs during wp-settings.php before admin schema/upgrade
	// helpers are loaded. Require them conditionally so unit tests can provide
	// their own dbDelta/wp_get_db_schema stubs.
	if ( ! function_exists( 'dbDelta' ) || ! function_exists( 'wp_get_db_schema' ) ) {
		require_once ABSPATH . 'wp-admin/includes/schema.php';
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	}

	// Another preparatory call already persisted the layout width: adopt it
	// without inserting duplicate sitemeta rows or rewriting existing tables.
	$existing_width = sagnis_get_site_table_width();
	if ( $existing_width > 0 ) {
		if ( ! defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ) {
			define( 'SAGNIS_SITE_TABLE_WIDTH', $existing_width );
		}
		sagnis_register_site_table_prefix( $existing_width );
		sagnis_bind_primary_site_tables();
		if ( function_exists( 'wp_roles' ) ) {
			wp_roles()->for_site( 1 );
		}
		return;
	}

	$sagnis_preparing = true;

	/*
	 * Reserve space for the suffix and its separator within MySQL's
	 * 64-character identifier limit. The prefix contains ASCII only.
	 */
	$max_width = 64 - strlen( $wpdb->base_prefix ) - 1 - max( array_map( 'strlen', $wpdb->tables( 'blog', false ) ) );

	/**
	 * Filters the minimum site ID width for a fresh Sagnis network.
	 *
	 * Register in the early installer bootstrap (for example via a
	 * preinitialized hook in wp-config.php). This runs only before creating
	 * the layout; subsequent requests use the persisted width.
	 *
	 * @param int $width Default minimum width of five digits.
	 */
	$width = apply_filters( 'sagnis.site_table_width', 5 );
	if ( ! is_int( $width ) || $width < 1 || $width > $max_width ) {
		wp_die( esc_html__( 'The Sagnis site table width is invalid for this database prefix.' ) );
	}

	sagnis_bind_network_tables();
	dbDelta( wp_get_db_schema( 'ms_global' ) );

	if ( ! $wpdb->insert(
		$wpdb->sitemeta,
		array(
			'site_id'    => 1,
			'meta_key'   => 'sagnis_site_table_width',
			'meta_value' => $width,
		)
	) ) {
		wp_die( esc_html__( 'Sagnis could not save the site table layout.' ) );
	}

	define( 'SAGNIS_SITE_TABLE_WIDTH', $width );
	sagnis_register_site_table_prefix( $width );
	sagnis_bind_primary_site_tables();
	// $wp_roles->role_key may have been computed before the padded prefix filter
	// was registered. Refresh it before populate_roles() writes the option.
	if ( function_exists( 'wp_roles' ) ) {
		wp_roles()->for_site( 1 );
	}
	$sagnis_preparing = false;
}

/**
 * Multisite get_option() ignores WP_HOME/WP_SITEURL constants unlike single-site.
 * On Playground, HTTP requests define these constants to the public scoped URL
 * while DB options may hold internal loopback URLs from install/runPHP. Honor the
 * constants on Multisite requests so site, admin, and asset URLs stay on the public URL.
 */
function sagnis_multisite_constant_blog_is_main() {
	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : (int) ( $GLOBALS['blog_id'] ?? 1 );
	return $blog_id <= 1;
}

function sagnis_multisite_constant_home_option( $pre ) {
	if ( is_multisite() && sagnis_multisite_constant_blog_is_main() && defined( 'WP_HOME' ) && is_string( WP_HOME ) && '' !== WP_HOME ) {
		return untrailingslashit( WP_HOME );
	}
	return $pre;
}

function sagnis_multisite_constant_siteurl_option( $pre ) {
	if ( is_multisite() && sagnis_multisite_constant_blog_is_main() && defined( 'WP_SITEURL' ) && is_string( WP_SITEURL ) && '' !== WP_SITEURL ) {
		return untrailingslashit( WP_SITEURL );
	}
	return $pre;
}
add_filter( 'pre_option_home', 'sagnis_multisite_constant_home_option', 1 );
add_filter( 'pre_option_siteurl', 'sagnis_multisite_constant_siteurl_option', 1 );

/**
 * Runs layout preparation on fresh WP_INSTALLING bootstraps before wp-load.php
 * returns to install.php or a direct caller invokes wp_install(). Hooked at
 * plugins_loaded so l10n.php and core classes are loaded (admin includes need
 * get_locale()) while no site tables have been created yet.
 */
function sagnis_prepare_layout_on_installing_bootstrap() {
	if (
		defined( 'WP_INSTALLING' ) && WP_INSTALLING
		&& ! defined( 'SAGNIS_SITE_TABLE_WIDTH' )
		&& ! is_multisite()
		&& function_exists( 'is_blog_installed' ) && ! is_blog_installed()
		&& 0 === sagnis_get_site_table_width()
	) {
		sagnis_run_before_install_schema_once();
		sagnis_prepare_site_table_layout();
	}
}
add_action( 'plugins_loaded', 'sagnis_prepare_layout_on_installing_bootstrap', 1 );

require_once __DIR__ . '/i18n.php';

require_once __DIR__ . '/brand-tokens.php';

/**
 * Returns the current script filename when WordPress's $pagenow global is not yet populated.
 *
 * Installer and setup pages can run _e() before wp-admin/admin.php assigns $pagenow.
 *
 * @return string
 */
function sagnis_current_script_basename() {
	global $pagenow;

	if ( is_string( $pagenow ) && '' !== $pagenow ) {
		return $pagenow;
	}

	$script = isset( $_SERVER['PHP_SELF'] ) ? (string) $_SERVER['PHP_SELF'] : '';
	if ( '' === $script && isset( $_SERVER['SCRIPT_FILENAME'] ) ) {
		$script = (string) $_SERVER['SCRIPT_FILENAME'];
	}

	return basename( (string) $script );
}

/**
 * Checks whether the current request is an installation or setup flow screen.
 *
 * @return bool
 */
function sagnis_is_installer_request() {
	return in_array(
		sagnis_current_script_basename(),
		array( 'install.php', 'setup-config.php', 'upgrade.php', 'repair.php' ),
		true
	);
}

/**
 * Filters translated strings on installation and setup screens only.
 *
 * Exact-string matching on installer pages avoids globally replacing the
 * WordPress brand name in plugin/theme UIs or compatibility notices.
 *
 * @param string $translation Translated text.
 * @param string $text        Original text passed to translation functions.
 * @return string
 */
function sagnis_filter_installer_gettext( $translation, $text ) {
	if ( ! sagnis_is_installer_request() || ! is_string( $text ) ) {
		return $translation;
	}

	$map = array(
		'Welcome to the famous five-minute WordPress installation process! Just fill in the information below and you&#8217;ll be on your way to using the most extendable and powerful personal publishing platform in the world.' => 'Welcome to Sagnis, an enhancement layer on top of WordPress Core! You are installing a complete WordPress-compatible release with a quieter dashboard, fewer unnecessary calls home, and signed native core updates (manual verified ZIP fallback also available). This is an early alpha (' . sagnis_version() . ') with standard core language pack support, and installs as a single site by default. Fill in the details below to get started.',
		'Table prefix (if you want to run more than one WordPress in a single database)' => 'Table prefix (if you want to run more than one site in a single database)',
		'If you want to run multiple WordPress installations in a single database, change this.' => 'If you want to run multiple installations in a single database, change this.',
	);

	$token_rules = array(
		'WordPress' => 'brand',
		'WordPress &rsaquo; Installation' => 'brand',
		'WordPress &rsaquo; Setup Configuration File' => 'brand',
		'WordPress &rsaquo; Update' => 'brand',
		'Install WordPress' => 'brand',
		'Your WordPress database is already up to date!' => 'brand',
		'WordPress has been installed. Thank you, and enjoy!' => 'brand',
		'You appear to have already installed WordPress. To reinstall please clear your old database tables first.' => 'brand',
		'Welcome to WordPress. Before getting started, you will need to know the following items.' => 'brand',
		'Set up your database connection' => 'brand',
		'The name of the database you want to use with WordPress.' => 'brand',
		'All right, sparky! You&#8217;ve made it through this part of the installation. WordPress can now communicate with your database. If you are ready, time now to&hellip;' => 'brand',
	);

	$token_result = sagnis_apply_brand_token_rules( $translation, $text, $token_rules );
	if ( null !== $token_result ) {
		return $token_result;
	}

	return isset( $map[ $text ] ) ? sagnis_i18n_t( $map[ $text ], 'sagnis-admin' ) : $translation;
}

/**
 * Returns language-specific strings used before a language pack is loaded.
 *
 * The installer language chooser is rendered before the selected package can
 * be downloaded, so its label and document title cannot use the normal
 * gettext catalog yet. Keep the small chooser surface localized here and
 * fall back to English for locales without an explicit Sagnis entry.
 *
 * @param string $locale Locale code.
 * @return array{label:string,title:string}
 */
function sagnis_installer_language_chooser_strings( $locale ) {
	$strings = array(
		'en_US' => array(
			'label' => 'Select a default language',
			'title' => 'Sagnis › Installation',
		),
		'lt_LT' => array(
			'label' => 'Pasirinkite numatytąją kalbą',
			'title' => 'Sagnis › Diegimas',
		),
		'es_ES' => array(
			'label' => 'Selecciona un idioma predeterminado',
			'title' => 'Sagnis › Instalación',
		),
		'ar'    => array(
			'label' => 'اختر لغة افتراضية',
			'title' => 'Sagnis › التثبيت',
		),
	);

	return isset( $strings[ $locale ] ) ? $strings[ $locale ] : $strings['en_US'];
}

/**
 * Keeps the login request on the site's selected locale before authentication.
 *
 * The login screen cannot use get_user_locale() until a user has logged in.
 * Use the site's persisted WPLANG as the anonymous-request fallback while
 * still allowing an explicit wp_lang URL or cookie to take precedence in Core.
 *
 * @param string|null $locale Short-circuit locale, or null to continue Core's logic.
 * @return string|null
 */
function sagnis_login_pre_determine_locale( $locale ) {
	if ( ! empty( $locale ) || ! isset( $GLOBALS['pagenow'] ) || 'wp-login.php' !== $GLOBALS['pagenow'] ) {
		return $locale;
	}

	if ( ! empty( $_GET['wp_lang'] ) || ! empty( $_COOKIE['wp_lang'] ) || ! function_exists( 'get_option' ) ) {
		return $locale;
	}

	$site_locale = get_option( 'WPLANG', '' );
	if ( empty( $site_locale ) && function_exists( 'get_site_option' ) ) {
		$site_locale = get_site_option( 'WPLANG', '' );
	}

	if ( ! is_string( $site_locale ) || '' === $site_locale ) {
		return $locale;
	}

	return sanitize_locale_name( $site_locale );
}

/**
 * Appends the Sagnis stylesheet after core's install style link tag.
 *
 * Core's install.php, setup-config.php, and upgrade.php call
 * wp_admin_css( 'install', true ), which prints through WP_Styles because
 * the 'install' handle is registered. Filtering style_loader_tag for the
 * 'install' handle places Sagnis rules immediately after install.css.
 *
 * @param string $tag    Stylesheet HTML tag markup.
 * @param string $handle Registered style handle.
 * @return string
 */
function sagnis_filter_installer_style_loader_tag( $tag, $handle ) {
	if ( 'install' !== $handle || ! sagnis_is_installer_request() ) {
		return $tag;
	}

	return $tag . sprintf(
		'<link rel="stylesheet" id="sagnis-install-css" href="%s" />' . "\n",
		esc_url( sagnis_asset_url( 'installer.css' ) )
	);
}

/**
 * Fires sagnis.before_install_schema at most once per request.
 *
 * Replaces the former direct do_action() in install.php (narrowed 0010 patch).
 * On HTTP installs it runs during plugins_loaded before schema creation; on
 * programmatic wp_install() calls it runs from wp_before_install_schema.
 */
function sagnis_run_before_install_schema_once() {
	if ( ! empty( $GLOBALS['sagnis_before_install_schema_fired'] ) ) {
		return;
	}

	$GLOBALS['sagnis_before_install_schema_fired'] = true;
	do_action( 'sagnis.before_install_schema' );
}

/**
 * Stores the selected site locale on the newly created administrator user.
 *
 * Runs on wp_install after Core persists WPLANG, replacing former patch 0009.
 *
 * @param WP_User $user The newly created site owner.
 */
function sagnis_store_install_user_locale( $user ) {
	if ( ! is_object( $user ) || ! isset( $user->ID ) || ! is_numeric( $user->ID ) ) {
		return;
	}

	$wplang = get_option( 'WPLANG' );
	if ( ! is_string( $wplang ) || '' === $wplang ) {
		return;
	}

	$locale = function_exists( 'sanitize_locale_name' ) ? sanitize_locale_name( $wplang ) : (string) $wplang;
	if ( '' !== $locale ) {
		update_user_meta( (int) $user->ID, 'locale', $locale );
	}
}

/**
 * Appends wp_lang to the installer login URL so login uses the site locale.
 *
 * Replaces the localized login link markup from former patch 0009.
 *
 * @param string $login_url Login URL.
 * @param string $redirect Optional redirect path supplied to wp_login_url().
 * @return string
 */
function sagnis_add_install_login_lang_param( $login_url, $redirect = '' ) {
	$script = isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) ? $GLOBALS['pagenow'] : '';
	if ( 'install.php' !== $script && ( ! function_exists( 'sagnis_current_script_basename' ) || 'install.php' !== sagnis_current_script_basename() ) ) {
		return $login_url;
	}

	$wplang = get_option( 'WPLANG' );
	if ( ! is_string( $wplang ) || '' === $wplang ) {
		return $login_url;
	}

	return add_query_arg( 'wp_lang', $wplang, $login_url );
}

/**
 * Converts a fresh Sagnis installation into a one-site network.
 *
 * Core's installer creates the first site's tables before firing `wp_install`.
 * At that point the current request is still single-site, so this callback
 * creates the network tables and main-site records, then persists the
 * multisite constants for the next request. Existing installations and
 * already-configured multisite installations are never changed.
 *
 * @param WP_User $user The newly-created site administrator.
 */
function sagnis_repair_install_user_capabilities( $user_id ) {
	global $wpdb;

	$site_prefix = $wpdb->get_blog_prefix( 1 );
	$cap_key     = $site_prefix . 'capabilities';
	$level_key   = $site_prefix . 'user_level';
	$legacy_keys = array_unique(
		array(
			$cap_key,
			$wpdb->prefix . 'capabilities',
			$wpdb->base_prefix . 'capabilities',
		)
	);
	$placeholders = implode( ', ', array_fill( 0, count( $legacy_keys ), '%s' ) );
	$rows         = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT meta_key, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key IN ( {$placeholders} )",
			array_merge( array( (int) $user_id ), $legacy_keys )
		)
	);
	$capabilities = array( 'administrator' => true );
	foreach ( (array) $rows as $row ) {
		$value = maybe_unserialize( $row->meta_value );
		if ( is_array( $value ) && ! empty( $value ) ) {
			$capabilities = $value;
			break;
		}
	}

	$wpdb->delete( $wpdb->usermeta, array( 'user_id' => (int) $user_id, 'meta_key' => $cap_key ), array( '%d', '%s' ) );
	$wpdb->insert(
		$wpdb->usermeta,
		array(
			'user_id'    => (int) $user_id,
			'meta_key'   => $cap_key,
			'meta_value' => maybe_serialize( $capabilities ),
		),
		array( '%d', '%s', '%s' )
	);

	$wpdb->delete( $wpdb->usermeta, array( 'user_id' => (int) $user_id, 'meta_key' => $level_key ), array( '%d', '%s' ) );
	$wpdb->insert(
		$wpdb->usermeta,
		array(
			'user_id'    => (int) $user_id,
			'meta_key'   => $level_key,
			'meta_value' => '10',
		),
		array( '%d', '%s', '%s' )
	);
}

function sagnis_initialize_multisite_on_install( $user, $allow_sqlite = false ) {
	static $activating = false;

	if ( $activating || is_multisite() || ! $user instanceof WP_User ) {
		return;
	}

	if ( is_array( get_option( 'sagnis_multisite_network', false ) ) ) {
		return;
	}

	// install_network() and populate_network() live in schema.php (not network.php).
	// Load every dependency explicitly so this works from wp_install, init, or runPHP.
	require_once ABSPATH . WPINC . '/ms-network.php';
	require_once ABSPATH . WPINC . '/ms-functions.php';
	require_once ABSPATH . 'wp-admin/includes/schema.php';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	require_once ABSPATH . 'wp-admin/includes/network.php';
	if ( ! function_exists( 'install_network' ) || ! function_exists( 'populate_network' ) ) {
		return;
	}

	global $wpdb;

	/*
	 * WordPress Playground's SQLite driver does not support the network
	 * population sequence while the initial install request is still in
	 * progress. Leave that install single-site; the supported activation path
	 * can enable the one-site network after the schema exists.
	 */
	if ( class_exists( 'WP_SQLite_DB' ) && $wpdb instanceof WP_SQLite_DB && ! $allow_sqlite ) {
		register_shutdown_function(
			static function () use ( $user ) {
				$previous_installing = wp_installing( false );
				try {
					sagnis_initialize_multisite_on_install( $user, true );
				} finally {
					wp_installing( $previous_installing );
				}
			}
		);
		return;
	}

	$activating = true;
	try {
		// Core normally assigns these table names during the multisite bootstrap.
		// The installer is still single-site for this request, so assign them
		// explicitly before calling the network population API.
		sagnis_bind_network_tables();

		// WordPress Multisite ignores WP_HOME/WP_SITEURL constants in get_option(),
		// whereas single-site Playground relies on them over DB options. Sync DB
		// options before populating the network so siteurl, home, network domain,
		// and asset URLs all use the public scoped URL, not internal 127.0.0.1 ports.
		if ( defined( 'WP_HOME' ) && is_string( WP_HOME ) && '' !== WP_HOME ) {
			update_option( 'home', untrailingslashit( WP_HOME ) );
		}
		if ( defined( 'WP_SITEURL' ) && is_string( WP_SITEURL ) && '' !== WP_SITEURL ) {
			update_option( 'siteurl', untrailingslashit( WP_SITEURL ) );
		}

		$home = wp_parse_url( get_option( 'home' ) );
		if ( empty( $home['host'] ) ) {
			wp_die( esc_html__( 'Sagnis could not determine the installation domain for the multisite network.' ) );
		}

		$domain = $home['host'];
		if ( ! empty( $home['port'] ) ) {
			$domain .= ':' . $home['port'];
		}

		$path = empty( $home['path'] ) ? '/' : trailingslashit( $home['path'] );

		install_network();
		$network = populate_network(
			1,
			$domain,
			$user->user_email,
			get_option( 'blogname' ),
			$path,
			false
		);

		if ( is_wp_error( $network ) && ! in_array( 'siteid_exists', $network->get_error_codes(), true ) ) {
			wp_die( esc_html( $network->get_error_message() ) );
		}

		$suppress = $wpdb->suppress_errors( true );
		$has_main_site = $wpdb->get_var( "SELECT blog_id FROM $wpdb->blogs WHERE blog_id = 1 LIMIT 1" );
		$wpdb->suppress_errors( $suppress );
		if ( ! $has_main_site ) {
			$wpdb->insert(
				$wpdb->blogs,
				array(
					'blog_id'   => 1,
					'site_id'   => 1,
					'domain'    => $domain,
					'path'      => $path,
					'public'    => 1,
					'registered' => current_time( 'mysql' ),
				)
			);
		}
		if ( ! get_site_option( 'main_site' ) ) {
			update_site_option( 'main_site', 1 );
		}

		$site_admins = get_site_option( 'site_admins' );
		$site_admins = is_array( $site_admins ) ? $site_admins : array();
		if ( ! in_array( $user->user_login, $site_admins, true ) ) {
			$site_admins[] = $user->user_login;
			update_site_option( 'site_admins', array_unique( $site_admins ) );
		}

		sagnis_bind_primary_site_tables();
		if ( function_exists( 'wp_roles' ) ) {
			wp_roles()->for_site( 1 );
		}
		sagnis_repair_install_user_capabilities( $user->ID );

		update_option(
			'sagnis_multisite_network',
			array(
				'domain' => $domain,
				'path'   => $path,
			),
			true
		);

		wp_cache_flush();
	} finally {
		$activating = false;
	}

	$config_path = ABSPATH . 'wp-config.php';
	if ( ! file_exists( $config_path ) && file_exists( dirname( ABSPATH ) . '/wp-config.php' ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
		$config_path = dirname( ABSPATH ) . '/wp-config.php';
	}
	$config      = file_exists( $config_path ) ? file_get_contents( $config_path ) : false;

	if ( false === $config || preg_match( '/define\s*\(\s*[\'"]MULTISITE[\'"]/', $config ) ) {
		return;
	}

	$config_constants = sprintf(
		"\n/* Sagnis: fresh installations run as a one-site network. */\ndefine( 'WP_ALLOW_MULTISITE', true );\ndefine( 'MULTISITE', true );\ndefine( 'SUBDOMAIN_INSTALL', false );\n\$base = '%s';\ndefine( 'DOMAIN_CURRENT_SITE', '%s' );\ndefine( 'PATH_CURRENT_SITE', '%s' );\ndefine( 'SITE_ID_CURRENT_SITE', 1 );\ndefine( 'BLOG_ID_CURRENT_SITE', 1 );\n",
		addcslashes( $path, "\\'" ),
		addcslashes( $domain, "\\'" ),
		addcslashes( $path, "\\'" )
	);
	if ( defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ) {
		$config_constants .= sprintf( "define( 'SAGNIS_SITE_TABLE_WIDTH', %d );\n", SAGNIS_SITE_TABLE_WIDTH );
	}

	$config = sagnis_insert_multisite_config_constants( $config, $config_constants );

	// Persistence on Playground is backed by the database marker above when
	// wp-config.php lives only in a worker's virtual filesystem.
	if ( ! sagnis_write_wp_config_atomic( $config_path, $config ) ) {
		error_log( 'Sagnis: unable to atomically persist multisite constants to wp-config.php.' );
	}
}

/**
 * Initializes the one-site network from wp_install with SQLite conversion allowed.
 *
 * Replaces the direct upgrade.php call from narrowed 0012 patch; install.php
 * keeps its explicit call for database drop-ins that override wp_install().
 *
 * @param WP_User $user The newly created site owner.
 */
function sagnis_initialize_multisite_from_wp_install( $user ) {
	sagnis_initialize_multisite_on_install( $user, true );
}

/**
 * Writes wp-config.php atomically via a same-directory temp file and rename.
 *
 * Concurrent readers never observe a truncated file, and the existing file
 * is left untouched if writing or renaming fails.
 *
 * @param string $config_path Target wp-config.php path.
 * @param string $contents    Full contents to write.
 * @return bool True on success, false on failure.
 */
function sagnis_write_wp_config_atomic( $config_path, $contents ) {
	if ( ! is_string( $config_path ) || '' === $config_path || ! is_string( $contents ) ) {
		return false;
	}

	$tmp   = $config_path . '.sagnis-tmp-' . bin2hex( random_bytes( 6 ) );
	$bytes = @file_put_contents( $tmp, $contents, LOCK_EX );
	if ( false === $bytes || strlen( $contents ) !== $bytes ) {
		@unlink( $tmp );
		return false;
	}

	$mode = file_exists( $config_path ) ? ( fileperms( $config_path ) & 0777 ) : 0640;
	if ( ! $mode ) {
		$mode = 0640;
	}
	@chmod( $tmp, $mode );

	if ( ! @rename( $tmp, $config_path ) ) {
		@unlink( $tmp );
		return false;
	}

	return true;
}

/**
 * Inserts Multisite constants into wp-config.php before wp-settings.php loads.
 *
 * Uses the first occurrence of the stop-editing marker when present; otherwise
 * inserts before the wp-settings.php require/include line so constants are never
 * appended after WordPress has already bootstrapped (#305). When neither exists,
 * keeps constants inside PHP tags by placing them before a trailing `?>`.
 *
 * @param string $config    Current wp-config.php contents.
 * @param string $constants Multisite constant definitions block.
 * @return string
 */
function sagnis_insert_multisite_config_constants( $config, $constants ) {
	$marker = "/* That's all, stop editing! Happy publishing. */";
	$pos    = strpos( $config, $marker );
	if ( false !== $pos ) {
		return substr_replace( $config, $constants . "\n" . $marker, $pos, strlen( $marker ) );
	}
	if ( preg_match( '/^[ \t]*(?:require_once|require|include_once|include)\b[^\r\n]*wp-settings\.php[^\r\n]*$/m', $config, $m, PREG_OFFSET_CAPTURE ) ) {
		$pos = $m[0][1];
		return substr( $config, 0, $pos ) . rtrim( $constants, "\n" ) . "\n\n" . substr( $config, $pos );
	}

	$trimmed = rtrim( $config );
	if ( '?>' === substr( $trimmed, -2 ) ) {
		$close_pos = strrpos( $trimmed, '?>' );
		return substr_replace( $config, "\n" . $constants . "\n", $close_pos, 0 );
	}

	return rtrim( $config, "\n" ) . "\n" . $constants;
}

add_filter( 'gettext', 'sagnis_filter_installer_gettext', 10, 2 );
add_filter( 'style_loader_tag', 'sagnis_filter_installer_style_loader_tag', 10, 2 );
add_filter( 'pre_determine_locale', 'sagnis_login_pre_determine_locale', 1 );
add_action( 'wp_before_install_schema', 'sagnis_run_before_install_schema_once', 10 );
add_action( 'sagnis.before_install_schema', 'sagnis_prepare_site_table_layout' );
add_action( 'wp_install', 'sagnis_store_install_user_locale', 20 );
add_action( 'wp_install', 'sagnis_initialize_multisite_from_wp_install', 100 );
add_filter( 'login_url', 'sagnis_add_install_login_lang_param', 10, 2 );
