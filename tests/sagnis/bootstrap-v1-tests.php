<?php
/**
 * Early Bootstrap v1 contract tests (issue #50).
 *
 * Uses WordPress's real plugin.php / WP_Hook engine (plugin.php has no external
 * dependencies) and verifies:
 *  1. Patch 0001 placement order inside src/wp-settings.php.
 *  2. Load-time purity of src/wp-includes/sagnis/bootstrap.php (zero HTTP and zero
 *     option/transient writes at require time).
 *  3. Coexistence with real src/wp-includes/ms-default-filters.php loaded after
 *     Sagnis bootstrap (multisite startup order), firing admin_init and policy filters.
 *  4. Patch regression guard: 0002 is a pristine-upstream diff (no draft hooks).
 *
 * Run with: php tests/sagnis/bootstrap-v1-tests.php
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WPINC', 'wp-includes' );

$GLOBALS['wp_version']         = '7.2';
$GLOBALS['tests_run']          = 0;
$GLOBALS['spy_http_calls']     = 0;
$GLOBALS['spy_storage_writes'] = 0;
$GLOBALS['spy_admin_colors']   = array();
$GLOBALS['spy_privacy_policy'] = array();
$GLOBALS['spy_ms_counts']      = 0;

error_reporting( E_ALL );
set_error_handler(
	static function ( $severity, $message, $file, $line ) {
		if ( !( error_reporting() & $severity ) ) {
			return false;
		}
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);

function b1_assert( $cond, $message ) {
	if ( ! $cond ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
	++$GLOBALS['tests_run'];
}

// Real WordPress plugin API engine (plugin.php requires class-wp-hook.php itself).
require ABSPATH . 'wp-includes/plugin.php';

// Minimal stubs for load-time and hook callback dependencies under test.
function is_admin() {
	return true; // Load admin Sagnis bootstrap too so both bootstraps are tested.
}
function is_rtl() {
	return false;
}
function __( $text ) {
	return $text;
}
function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_url( $url ) {
	return $url;
}
function wp_kses_post( $html ) {
	return $html;
}
function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
}
function wp_parse_url( $url ) {
	return parse_url( (string) $url );
}
function get_option( $name, $default_value = false ) {
	return $default_value;
}
function get_site_option( $name, $default_value = false ) {
	return $default_value;
}
function wp_next_scheduled( $hook ) {
	return false;
}
function wp_clear_scheduled_hook( $hook ) {
	return 1;
}
function wp_admin_css_color( $key, $name, $url, $colors, $icons ) {
	$GLOBALS['_wp_admin_css_colors'][ $key ] = compact( 'name', 'url', 'colors', 'icons' );
	$GLOBALS['spy_admin_colors'][]            = $key;
}
function wp_add_privacy_policy_content( $plugin, $policy_text ) {
	$GLOBALS['spy_privacy_policy'][] = $plugin;
}
function wp_schedule_update_network_counts() {
	$GLOBALS['spy_ms_counts']++;
}
function __return_true() {
	return true;
}
function __return_false() {
	return false;
}

// Load-time side-effect spies: must never be called at module require time.
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['spy_http_calls']++;
	return array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
}
function wp_remote_post( $url, $args = array() ) {
	$GLOBALS['spy_http_calls']++;
	return array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
}
function wp_remote_request( $url, $args = array() ) {
	$GLOBALS['spy_http_calls']++;
	return array( 'response' => array( 'code' => 200 ), 'body' => '{}' );
}
function update_option( $name, $value, $autoload = null ) {
	$GLOBALS['spy_storage_writes']++;
	return true;
}
function add_option( $name, $value = '', $deprecated = '', $autoload = null ) {
	$GLOBALS['spy_storage_writes']++;
	return true;
}
function delete_option( $name ) {
	$GLOBALS['spy_storage_writes']++;
	return true;
}
function update_site_option( $name, $value ) {
	$GLOBALS['spy_storage_writes']++;
	return true;
}
function set_site_transient( $transient, $value, $expiration = 0 ) {
	$GLOBALS['spy_storage_writes']++;
	return true;
}
function delete_site_transient( $transient ) {
	$GLOBALS['spy_storage_writes']++;
	return true;
}
function set_transient( $transient, $value, $expiration = 0 ) {
	$GLOBALS['spy_storage_writes']++;
	return true;
}
function delete_transient( $transient ) {
	$GLOBALS['spy_storage_writes']++;
	return true;
}

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

// ---------------------------------------------------------------------------
// 1. Patch 0001 load-order position in wp-settings.php.
// ---------------------------------------------------------------------------
$settings_src = file_get_contents( ABSPATH . 'wp-settings.php' );
b1_assert( is_string( $settings_src ), 'Read src/wp-settings.php.' );

$pos_default_filters = strpos( $settings_src, "require ABSPATH . WPINC . '/default-filters.php';" );
$pos_sagnis_boot     = strpos( $settings_src, "require ABSPATH . WPINC . '/sagnis/bootstrap.php';" );
$pos_ms_init         = strpos( $settings_src, 'if ( is_multisite() ) {', (int) $pos_default_filters );
$pos_ms_defaults     = strpos( $settings_src, "require ABSPATH . WPINC . '/ms-default-filters.php';" );
$pos_plugins         = strpos( $settings_src, 'wp_get_active_and_valid_plugins()' );
$pos_pluggable       = strpos( $settings_src, "require ABSPATH . WPINC . '/pluggable.php';" );

b1_assert( false !== $pos_sagnis_boot, 'Patch 0001 Sagnis bootstrap require is present in wp-settings.php.' );
b1_assert(
	$pos_default_filters < $pos_sagnis_boot
	&& $pos_sagnis_boot < $pos_ms_init
	&& $pos_ms_init < $pos_ms_defaults
	&& $pos_ms_defaults < $pos_plugins
	&& $pos_plugins < $pos_pluggable,
	'Bootstrap v1 order verified: default-filters < Sagnis < multisite init < ms-default-filters < plugins < pluggable.php.'
);

// ---------------------------------------------------------------------------
// 2. Load Sagnis bootstrap and assert zero load-time HTTP or storage writes.
// ---------------------------------------------------------------------------
$GLOBALS['spy_http_calls']     = 0;
$GLOBALS['spy_storage_writes'] = 0;

require ABSPATH . 'wp-includes/sagnis/bootstrap.php';

b1_assert( 0 === $GLOBALS['spy_http_calls'], 'Bootstrap v1 makes zero HTTP requests at require time.' );
b1_assert( 0 === $GLOBALS['spy_storage_writes'], 'Bootstrap v1 performs zero option/transient writes at require time.' );

// Verify Sagnis hooks actually registered on the real WP_Hook engine.
global $wp_filter;
b1_assert( isset( $wp_filter['pre_site_transient_update_core'] ) && $wp_filter['pre_site_transient_update_core'] instanceof WP_Hook, 'pre_site_transient_update_core registered in real WP_Hook.' );
b1_assert( isset( $wp_filter['wp_mail_from_name'] ), 'wp_mail_from_name filter registered in real WP_Hook.' );
b1_assert( isset( $wp_filter['sagnis.version'] ) || function_exists( 'sagnis_version' ), 'Sagnis version function loaded without requiring legacy hook tags.' );

// ---------------------------------------------------------------------------
// 3. Load real ms-default-filters.php AFTER Sagnis bootstrap (multisite order).
// ---------------------------------------------------------------------------
require ABSPATH . 'wp-includes/ms-default-filters.php';

// admin_init fires both MS network-count scheduling and Sagnis admin_init hooks.
do_action( 'admin_init' );
b1_assert( 1 === $GLOBALS['spy_ms_counts'], 'Multisite admin_init callback ran cleanly alongside Sagnis hooks.' );
b1_assert( in_array( 'sagnis', $GLOBALS['spy_admin_colors'], true ), 'Sagnis admin color scheme registered on admin_init after ms-default-filters loaded.' );
b1_assert( in_array( 'Sagnis', $GLOBALS['spy_privacy_policy'], true ), 'Sagnis privacy policy section registered on admin_init.' );
b1_assert( has_action( 'welcome_panel', 'sagnis_render_welcome_panel' ) && ! has_action( 'welcome_panel', 'wp_welcome_panel' ), 'Sagnis welcome panel callback replaced core welcome panel cleanly.' );

// Core update protections still win after multisite default filters attached.
$core_transient = apply_filters( 'pre_site_transient_update_core', false );
b1_assert( is_object( $core_transient ) && array() === $core_transient->updates && ! empty( $core_transient->sagnis_manual_only ), 'update_core transient remains empty-offer (legacy non-wp.org flag) after ms-default-filters.' );
b1_assert( false === apply_filters( 'auto_update_core', true ), 'auto_update_core remains false.' );
b1_assert( false === apply_filters( 'allow_major_auto_core_updates', true ), 'allow_major_auto_core_updates remains false.' );
b1_assert( false === apply_filters( 'allow_minor_auto_core_updates', true ), 'allow_minor_auto_core_updates remains false.' );

// Upstream core ZIP downloads blocked, plugin packages allowed.
$blocked_core = apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/release/wordpress-7.3.zip', null, array() );
b1_assert( is_wp_error( $blocked_core ) && 'sagnis_upstream_core_package_blocked' === $blocked_core->get_error_code(), 'Upstream WordPress core ZIP blocked via pre-download filter.' );
$allowed_plugin = apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/plugin/akismet.5.7.2.zip', null, array() );
b1_assert( false === $allowed_plugin, 'Plugin package download remains allowed.' );

// Mail identity and multisite admin-color filter coexist with MS filters loaded after Sagnis.
b1_assert( 'Sagnis' === apply_filters( 'wp_mail_from_name', 'WordPress' ), 'wp_mail_from_name resolves to Sagnis after ms-default-filters.' );
b1_assert( is_string( apply_filters( 'sagnis.default_admin_color_scheme', 'sagnis' ) ), 'sagnis.default_admin_color_scheme filter callable cleanly.' );

// Load-time purity re-check after running hooks above is not expected (hooks run later);
// confirm bootstrap module list has all expected v1 modules loaded.
foreach ( array(
	'sagnis_version',
	'sagnis_filter_installed_email',
	'sagnis_block_core_version_http_requests',
	'sagnis_minimize_plugin_update_body',
	'sagnis_get_release_status',
	'sagnis_filter_admin_bar_show_site_icons',
	'sagnis_filter_sample_comment_email',
) as $fn ) {
	b1_assert( function_exists( $fn ), "Expected bootstrap v1 function {$fn}() is available." );
}

// ---------------------------------------------------------------------------
// 4. Patch regression guard: 0002 contains no intermediate draft hooks.
// ---------------------------------------------------------------------------
$p0002 = file_get_contents( dirname( ABSPATH ) . '/patches/core/0002-brand-about-page-hook.patch' );
b1_assert( is_string( $p0002 ) && ! str_contains( $p0002, 'sagnis_about_page_replaced' ) && ! str_contains( $p0002, "'sagnis_about_page'" ), 'Patch 0002 no longer contains stale intermediate draft hooks.' );
b1_assert( str_contains( $p0002, 'sagnis.replace_about_body' ) && str_contains( $p0002, 'sagnis.render_about_body' ), 'Patch 0002 emits sagnis.replace_about_body and sagnis.render_about_body.' );

echo 'Sagnis Early Bootstrap v1 contract tests passed (' . $GLOBALS['tests_run'] . " assertions).\n";
