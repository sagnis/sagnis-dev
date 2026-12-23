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

add_filter( 'gettext', 'sagnis_filter_installer_gettext', 10, 2 );
add_filter( 'style_loader_tag', 'sagnis_filter_installer_style_loader_tag', 10, 2 );
