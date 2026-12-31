<?php
/**
 * Regression tests for installer/login localization issues #220 and #221.
 *
 * Run with: php tests/sagnis/issue220-221-tests.php
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$GLOBALS['sagnis_i18n_domains_test'] = array();

function t220_221_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "issue220-221 assertion failed: {$message}\n" );
		exit( 1 );
	}
	++$GLOBALS['t220_221_count'];
}

$GLOBALS['t220_221_count'] = 0;

function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { return $text; }
function esc_html( $text ) { return (string) $text; }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function get_option( $key, $default = false ) { return 'WPLANG' === $key ? ( $GLOBALS['t220_221_wp_lang'] ?? $default ) : $default; }
function is_multisite() { return false; }
function sanitize_locale_name( $locale ) { return preg_replace( '/[^A-Za-z0-9_]/', '', (string) $locale ); }
function update_user_meta( $user_id, $key, $value ) { $GLOBALS['t220_221_user_meta'][] = array( $user_id, $key, $value ); return true; }
function add_query_arg( $key, $value, $url ) {
	$sep = false === strpos( (string) $url, '?' ) ? '?' : '&';
	return $url . $sep . rawurlencode( (string) $key ) . '=' . rawurlencode( (string) $value );
}

require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/sagnis/installer.php';

$lt = sagnis_installer_language_chooser_strings( 'lt_LT' );
t220_221_assert( 'Pasirinkite numatytąją kalbą' === $lt['label'], 'Lithuanian chooser label is localized.' );
t220_221_assert( 'Sagnis › Diegimas' === $lt['title'], 'Lithuanian installer title is localized.' );

$en = sagnis_installer_language_chooser_strings( 'en_US' );
t220_221_assert( 'Select a default language' === $en['label'], 'English chooser label remains unchanged.' );
t220_221_assert( 'Sagnis › Installation' === $en['title'], 'English installer title remains branded.' );

$fallback = sagnis_installer_language_chooser_strings( 'xx_XX' );
t220_221_assert( $en === $fallback, 'Unknown locales safely fall back to English chooser strings.' );

$translation_form = file_get_contents( ABSPATH . 'wp-admin/includes/translation-install.php' );
t220_221_assert(
	str_contains( $translation_form, 'id="language-chooser-title"' ) &&
	str_contains( $translation_form, 'data-label="%s"' ) &&
	str_contains( $translation_form, 'data-title="%s"' ),
	'Installer language options carry localized chooser label and title metadata.'
);

$chooser_script = file_get_contents( ABSPATH . 'js/_enqueues/lib/language-chooser.js' );
t220_221_assert(
	str_contains( $chooser_script, "title.text( option.data( 'label' ) )" ) &&
	str_contains( $chooser_script, "document.title = option.data( 'title' )" ),
	'Language chooser updates the visible label and document title on selection.'
);

$install_screen = file_get_contents( ABSPATH . 'wp-admin/install.php' );
t220_221_assert(
	! str_contains( $install_screen, 'update_user_meta(' ) && ! str_contains( $install_screen, '$login_url =' ),
	'Installer template stays free of retired 0009 inline locale/login markup.'
);
t220_221_assert(
	20 === has_action( 'wp_install', 'sagnis_installer_store_user_locale' ) &&
	10 === has_filter( 'login_url', 'sagnis_installer_add_login_lang_param' ),
	'Locale persistence and login URL localization are registered as runtime hooks.'
);

$GLOBALS['t220_221_user_meta']  = array();
$GLOBALS['t220_221_wp_lang']    = 'lt_LT';
$GLOBALS['pagenow']             = 'install.php';
sagnis_installer_store_user_locale( (object) array( 'ID' => 42 ) );
t220_221_assert(
	array( array( 42, 'locale', 'lt_LT' ) ) === $GLOBALS['t220_221_user_meta'],
	'wp_install locale callback persists WPLANG on the new admin user.'
);
sagnis_installer_store_user_locale( null );
t220_221_assert( 1 === count( $GLOBALS['t220_221_user_meta'] ), 'Locale callback ignores invalid user arguments.' );
t220_221_assert(
	'https://example.test/wp-login.php?wp_lang=lt_LT' === sagnis_installer_add_login_lang_param( 'https://example.test/wp-login.php' ),
	'login_url filter adds wp_lang on install.php.'
);
$GLOBALS['pagenow'] = 'wp-login.php';
t220_221_assert(
	'https://example.test/wp-login.php' === sagnis_installer_add_login_lang_param( 'https://example.test/wp-login.php' ),
	'login_url filter leaves non-installer login URLs unchanged.'
);

$GLOBALS['pagenow'] = 'wp-login.php';
$GLOBALS['t220_221_wp_lang'] = 'lt_LT';
$login_locale = sagnis_installer_login_pre_determine_locale( null );
t220_221_assert( 'lt_LT' === $login_locale, 'Anonymous login requests use the persisted site locale.' );
$GLOBALS['t220_221_wp_lang'] = '';
t220_221_assert( null === sagnis_installer_login_pre_determine_locale( null ), 'Login locale fallback leaves an empty site locale unchanged.' );
t220_221_assert(
	str_contains( file_get_contents( ABSPATH . 'wp-includes/sagnis/installer.php' ), "add_filter( 'pre_determine_locale', 'sagnis_installer_login_pre_determine_locale', 1 )" ),
	'Login locale fallback is registered before Core determines the request locale.'
);

echo "Sagnis issues #220/#221 localization tests passed ({$GLOBALS['t220_221_count']} assertions).\n";
