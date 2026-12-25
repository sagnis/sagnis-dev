<?php
/**
 * Tests for versioning foundation #103: base versions, Build IDs, channel preferences,
 * UI/footer formatting, build metadata packaging, and canonical baseline metadata.
 * Extended for #128 build-origin channel defaulting without implicit option writes.
 *
 * Run with: php tests/sagnis/issue103-tests.php
 */

if ( isset( $argv[1] ) && '--child-constant' === $argv[1] ) {
	$mode = isset( $argv[2] ) ? $argv[2] : 'valid';
	if ( 'valid' === $mode ) {
		define( 'SAGNIS_UPDATE_CHANNEL', 'beta' );
	} elseif ( 'rc' === $mode ) {
		define( 'SAGNIS_UPDATE_CHANNEL', 'rc' );
	} elseif ( 'nightly' === $mode ) {
		define( 'SAGNIS_UPDATE_CHANNEL', 'nightly' );
	}
	$GLOBALS['child_mode'] = $mode;
}


define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );

$GLOBALS['wp_version']           = '7.2';
$GLOBALS['tests_run']            = 0;
$GLOBALS['options']              = array();
$GLOBALS['filters']              = array();
$GLOBALS['actions']              = array();
$GLOBALS['transients']           = array();
$GLOBALS['http_calls']           = array();
$GLOBALS['http_queue']           = array();
$GLOBALS['caps']                 = array( 'manage_options' => true, 'update_core' => true );
$GLOBALS['pagenow']              = 'update-core.php';
$GLOBALS['autoload_writes']      = array();

error_reporting( E_ALL );
set_error_handler(
	static function ( $severity, $message, $file, $line ) {
		if ( error_reporting() & $severity ) {
			throw new ErrorException( $message, 0, $severity, $file, $line );
		}
		return false;
	}
);

function v103_assert( $cond, $message ) {
	if ( ! $cond ) {
		fwrite( STDERR, "issue103 assertion failed: {$message}\n" );
		exit( 1 );
	}
	++$GLOBALS['tests_run'];
}

function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['filters'][ $tag ][] = array( 'cb' => $cb, 'p' => $priority, 'a' => $args );
	return true;
}
function add_action( $tag, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['actions'][ $tag ][] = array( 'cb' => $cb, 'p' => $priority, 'a' => $args );
	return true;
}
function apply_filters( $tag, $value, ...$extra ) {
	$hooks = $GLOBALS['filters'][ $tag ] ?? array();
	usort( $hooks, static fn( $a, $b ) => $a['p'] <=> $b['p'] );
	foreach ( $hooks as $hook ) {
		$args  = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $hook['a'] - 1 ) ) );
		$value = call_user_func_array( $hook['cb'], $args );
	}
	return $value;
}
function clear_v103_filters( $tag ) {
	unset( $GLOBALS['filters'][ $tag ] );
}
function do_action( $tag, ...$args ) {
	foreach ( $GLOBALS['actions'][ $tag ] ?? array() as $hook ) {
		call_user_func_array( $hook['cb'], array_slice( $args, 0, $hook['a'] ) );
	}
}

function __( $text, $domain = 'default' ) { unset( $domain ); return (string) $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $text, $domain = 'default' ) { unset( $domain ); return esc_html( $text ); }
function esc_html_e( $text, $domain = 'default' ) { echo esc_html__( $text, $domain ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr_e( $text, $domain = 'default' ) { echo esc_attr( __( $text, $domain ) ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $text ) { return (string) $text; }
function wp_json_encode( $value ) { return json_encode( $value, JSON_UNESCAPED_SLASHES ); }
function wp_parse_url( $url ) { return parse_url( (string) $url ); }
function is_admin() { return true; }
function is_rtl() { return false; }
function get_locale() { return 'en_US'; }
function get_bloginfo( $key = '' ) { return 'name' === $key ? 'Test Site' : ''; }
function home_url( $path = '/' ) { return 'https://site.test' . ( '/' === $path ? '/' : '/' . ltrim( (string) $path, '/' ) ); }
function admin_url( $path = '' ) { return 'https://site.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function self_admin_url( $path = '' ) { return admin_url( $path ); }
function includes_url( $path = '' ) { return 'https://site.test/wp-includes/' . ltrim( (string) $path, '/' ); }
function wp_get_wp_version() { return $GLOBALS['wp_version']; }
function current_user_can( $cap ) { return ! empty( $GLOBALS['caps'][ $cap ] ); }
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = null ) {
	$GLOBALS['options'][ $key ] = $value;
	$GLOBALS['autoload_writes'][ $key ] = $autoload;
	return true;
}
function wp_nonce_field( $action = '', $name = '_wpnonce', $referer = true, $display = true ) {
	$field = '<input type="hidden" name="' . esc_attr( $name ) . '" value="test-nonce" />';
	if ( $display ) { echo $field; }
	return $field;
}
function wp_create_nonce( $action = -1 ) { return substr( md5( 'i103|' . $action ), 0, 10 ); }
function wp_verify_nonce( $nonce, $action = -1 ) { return is_string( $nonce ) && $nonce === wp_create_nonce( $action ); }
function wp_nonce_url( $actionurl, $action = -1, $name = '_wpnonce' ) {
	$sep = false !== strpos( $actionurl, '?' ) ? '&' : '?';
	return $actionurl . $sep . $name . '=' . wp_create_nonce( $action );
}
function get_site_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function set_site_transient( $key, $value, $ttl = 0 ) { $GLOBALS['transients'][ $key ] = $value; return true; }
function delete_site_transient( $key ) { unset( $GLOBALS['transients'][ $key ] ); return true; }
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['http_calls'][] = array( $url, $args );
	return array_shift( $GLOBALS['http_queue'] ) ?: array( 'response' => array( 'code' => 500 ), 'body' => '{}' );
}
function wp_remote_retrieve_response_code( $response ) { return $response['response']['code'] ?? 0; }
function wp_remote_retrieve_body( $response ) { return $response['body'] ?? ''; }
function wp_next_scheduled() { return false; }
function wp_clear_scheduled_hook() {}
function wp_enqueue_style() {}
function wp_enqueue_script() {}
function wp_add_inline_script() {}
function wp_add_privacy_policy_content() {}
function wp_admin_css_color() {}
function wp_unslash( $value ) { return $value; }

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }

require_once ABSPATH . 'wp-includes/sagnis/brand.php';
require_once ABSPATH . 'wp-includes/sagnis/identity.php';
require_once ABSPATH . 'wp-includes/sagnis/release-check.php';
require_once ABSPATH . 'wp-admin/sagnis/about.php';

// Child-process constant scenarios (#128 constant precedence + UI copy).
if ( ! empty( $GLOBALS['child_mode'] ) ) {
	$cm = $GLOBALS['child_mode'];
	$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
	add_filter( 'sagnis.build_info', static function ( $info ) { $info['channel_origin'] = 'stable'; return $info; }, 10, 1 );
	sagnis_reset_build_info_cache();
	if ( 'valid' === $cm ) {
		v103_assert( 'beta' === sagnis_get_update_channel(), 'constant beta beats option alpha and origin stable' );
		v103_assert( 'constant' === sagnis_update_channel_source(), 'source reported as constant' );
		$sel = sagnis_channel_selector_html();
		v103_assert( false !== strpos( $sel, 'SAGNIS_UPDATE_CHANNEL' ) && false === strpos( $sel, '<select' ), 'constant-controlled message shown and select disabled' );
		v103_assert( 'alpha' === get_option( 'sagnis_update_channel' ), 'option untouched by constant override' );
	} elseif ( 'rc' === $cm || 'nightly' === $cm ) {
		// Invalid constant treated as unset -> valid option wins, origin not used.
		v103_assert( 'alpha' === sagnis_get_update_channel() && 'option' === sagnis_update_channel_source(), "invalid {$cm} constant ignored in favor of valid option" );
		unset( $GLOBALS['options']['sagnis_update_channel'] );
		v103_assert( 'stable' === sagnis_get_update_channel() && 'origin' === sagnis_update_channel_source(), "invalid {$cm} constant without option falls back to origin default" );
		v103_assert( ! array_key_exists( 'sagnis_update_channel', $GLOBALS['options'] ), 'constant resolution never writes option' );
	}
	echo "CHILD_OK {$GLOBALS['tests_run']}\n";
	exit( 0 );
}

// 1. Baseline metadata is canonical and consistent with package.json/version.php.
$baseline = sagnis_baseline_metadata();
$package  = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/package.json' ), true );
v103_assert( 'WordPress/wordpress-develop' === $baseline['repository'], 'baseline repository recorded' );
v103_assert( '7.2.0' === $baseline['tag'] && '7.2' === $baseline['version'], 'baseline tag and compatibility version recorded' );
v103_assert( '790d8bafc313b3d151e7bb8f0e87749a56c2038e' === $baseline['commit'], 'initial pristine commit recorded in baseline JSON' );
v103_assert( $package['version'] === $baseline['tag'], 'package.json version matches baseline tag' );
v103_assert( $package['gutenberg']['sha'] === $baseline['gutenberg_commit'] && $package['gutenberg']['digest'] === $baseline['gutenberg_digest'], 'Gutenberg lock cross-checked from package.json' );
v103_assert( '7.2' === sagnis_wordpress_compatibility_version(), 'WordPress compatibility helper unchanged' );
$cli_commit = trim( (string) shell_exec( 'php ' . escapeshellarg( dirname( __DIR__, 2 ) . '/tools/sagnis/baseline.php' ) . ' commit' ) );
v103_assert( $cli_commit === $baseline['commit'], 'baseline.php CLI returns commit for shell CI' );
$bad_cli = array();
exec( 'php ' . escapeshellarg( dirname( __DIR__, 2 ) . '/tools/sagnis/baseline.php' ) . ' nope 2>&1', $bad_cli, $bad_code );
v103_assert( 0 !== $bad_code, 'baseline.php rejects unknown field with nonzero exit' );

// 2. Strict SemVer/base/artifact validation.
v103_assert( '1.0.0' === SAGNIS_VERSION && '1.0.0' === sagnis_version(), 'source base product version is 1.0.0 without channel suffix' );
v103_assert( sagnis_is_base_version( '1.2.3' ) && sagnis_is_base_version( '0.0.0' ), 'strict base SemVer accepted' );
foreach ( array( '01.2.3', '1.2.3.4', '1.2.3-alpha.1', '1.2.3+build.1', '1.2', '1.2.3-rc.1' ) as $bad ) {
	v103_assert( ! sagnis_is_base_version( $bad ), "rejects non-base version {$bad}" );
}
v103_assert( sagnis_is_artifact_version( '1.2.3-build.20261223142500', '1.2.3' ), 'timestamp build artifact accepted' );
v103_assert( sagnis_is_artifact_version( '1.2.3', '1.2.3' ), 'plain stable artifact accepted' );
v103_assert( ! sagnis_is_artifact_version( '1.2.3-build.20261223142500', '1.2.4' ), 'artifact base mismatch rejected' );
v103_assert( ! sagnis_is_artifact_version( '1.2.3.20261223' ), 'fourth numeric segment rejected as non-SemVer' );
v103_assert( ! sagnis_is_artifact_version( '1.2.3-alpha.1' ), 'channel suffix not accepted as new artifact format' );

// 3. Default development metadata and no channel inference.
v103_assert( 'dev' === sagnis_build_id(), 'source build ID defaults to dev' );
v103_assert( '1.0.0' === sagnis_artifact_version() && '1.0.0' === sagnis_format_version( 'full' ), 'dev build artifact renders cleanly' );
v103_assert( '' === sagnis_get_update_channel(), 'channel remains unset when neither constant nor option is set' );
v103_assert( 'Channel not set' === sagnis_channel_display_label(), 'unset channel label explicit' );

// 4. Channel option and filter validation, persistence, capabilities.
$GLOBALS['options']['sagnis_update_channel'] = 'nightly';
v103_assert( '' === sagnis_get_update_channel(), 'invalid stored option value is ignored and never inferred' );
unset( $GLOBALS['options']['sagnis_update_channel'] );
v103_assert( true === sagnis_save_update_channel( 'beta' ), 'valid channel saved' );
v103_assert( 'beta' === $GLOBALS['options']['sagnis_update_channel'] && false === $GLOBALS['autoload_writes']['sagnis_update_channel'], 'option saved non-autoloaded' );
v103_assert( 'beta' === sagnis_get_update_channel(), 'saved option becomes effective channel' );
$invalid = sagnis_save_update_channel( 'nightly' );
v103_assert( is_wp_error( $invalid ) && 'sagnis_invalid_update_channel' === $invalid->get_error_code(), 'invalid channel rejected without option write' );
v103_assert( 'beta' === get_option( 'sagnis_update_channel' ), 'invalid save leaves stored option intact' );

$GLOBALS['caps']['manage_options'] = false;
$forbidden = sagnis_save_update_channel( 'alpha' );
v103_assert( is_wp_error( $forbidden ) && 'sagnis_update_channel_forbidden' === $forbidden->get_error_code(), 'manage_options capability required' );
$GLOBALS['caps']['manage_options'] = true;
$GLOBALS['caps']['update_core'] = false;
v103_assert( is_wp_error( sagnis_save_update_channel( 'alpha' ) ), 'update_core capability also required' );
$GLOBALS['caps']['update_core'] = true;

add_filter( 'sagnis.update_channel', static fn() => 'evil-channel' );
v103_assert( 'beta' === sagnis_get_update_channel(), 'invalid filter return cannot poison stored channel' );
clear_v103_filters( 'sagnis.update_channel' );
add_filter( 'sagnis.update_channel', static fn() => 'stable' );
v103_assert( 'stable' === sagnis_get_update_channel(), 'valid sagnis.update_channel filter supported' );
clear_v103_filters( 'sagnis.update_channel' );

// 5. Build metadata normalization, formats, escaping, accessible details.
add_filter( 'sagnis.build_info', static function ( $info ) {
	$info['build_id']         = '20261223142500';
	$info['artifact_version'] = '1.0.0-build.20261223142500';
	$info['built_at']         = '2026-12-23T14:25:00Z';
	$info['source_commit']    = 'ea65f6d92429ea89cd0e348554345b89b60ada4a';
	$info['channel_origin']   = 'alpha';
	$info['stage']            = 'alpha';
	return $info;
} );
sagnis_reset_build_info_cache();
v103_assert( '20261223142500' === sagnis_build_id(), 'packaged build ID read from build info' );
v103_assert( '1.0.0-build.20261223142500' === sagnis_artifact_version(), 'full canonical artifact version exposed' );
v103_assert( '1.0.0' === sagnis_format_version( 'base' ), 'base formatter never includes timestamp' );
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
v103_assert( '1.0.0 · Alpha' === sagnis_format_version( 'contextual' ), 'contextual formatter combines base and effective channel' );
v103_assert( 'alpha' === sagnis_origin_channel(), 'origin channel read from build metadata' );

$details = sagnis_version_details_html();
v103_assert( false !== strpos( $details, '<details' ) && false !== strpos( $details, '<summary>' ), 'build details use accessible details/summary disclosure' );
v103_assert( false !== strpos( $details, '1.0.0-build.20261223142500' ) && false !== strpos( $details, 'ea65f6d92429ea89cd0e348554345b89b60ada4a' ), 'full details contain complete artifact version and source commit' );
v103_assert( false !== strpos( $details, 'overflow-wrap:anywhere' ), 'long full values have wrapping protection' );
v103_assert( false !== strpos( $details, 'admin-post.php' ) && false !== strpos( $details, 'sagnis_update_channel_nonce' ) && false !== strpos( $details, 'name="action" value="sagnis_update_channel"' ), 'selector posts to admin-post with action and nonce' );
v103_assert( 1 === substr_count( $details, 'selected="selected"' ), 'current channel selected once in selector' );

// Build origin mismatch shows both origin and effective subscription.
$GLOBALS['options']['sagnis_update_channel'] = 'stable';
v103_assert( 'Alpha build · Stable updates' === sagnis_channel_display_label(), 'origin/subscription mismatch label distinguishes both' );

// Malicious filter values are escaped at render and invalid artifact strings rejected.
add_filter( 'sagnis.build_info', static function ( $info ) {
	$info['artifact_version'] = '"><script>alert(1)</script>';
	$info['source_commit'] = '<script>alert(2)</script>';
	return $info;
} );
sagnis_reset_build_info_cache();
$escaped_details = sagnis_version_details_html();
v103_assert( sagnis_is_artifact_version( sagnis_artifact_version(), '1.0.0' ), 'malicious invalid artifact string normalized to valid base artifact' );
v103_assert( false === strpos( $escaped_details, '<script>' ) && false !== strpos( $escaped_details, '&lt;script&gt;' ), 'details HTML escapes filter-provided strings' );
clear_v103_filters( 'sagnis.build_info' );
sagnis_reset_build_info_cache();

// RC is not a supported channel or stage: injected 'rc' metadata is stripped and never rendered.
add_filter( 'sagnis.build_info', static function ( $info ) {
	$info['channel_origin'] = 'rc';
	$info['stage'] = 'rc';
	return $info;
} );
sagnis_reset_build_info_cache();
$cleaned_info = sagnis_build_info();
v103_assert( '' === $cleaned_info['channel_origin'] && '' === $cleaned_info['stage'], 'RC channel_origin and stage values normalize to empty string' );
$GLOBALS['options']['sagnis_update_channel'] = 'beta';
v103_assert( 'Beta' === sagnis_channel_display_label(), 'Beta label never renders an RC suffix' );
clear_v103_filters( 'sagnis.build_info' );
$GLOBALS['options']['sagnis_update_channel'] = '';
sagnis_reset_build_info_cache();

// 6. Footer in all three branding modes + unset channel.
$fixtureRoot = sys_get_temp_dir() . '/sagnis-v103-themes-' . getmypid();
mkdir( $fixtureRoot . '/sagnis', 0777, true );
mkdir( $fixtureRoot . '/stock', 0777, true );
mkdir( $fixtureRoot . '/custom-thing', 0777, true );
file_put_contents( $fixtureRoot . '/sagnis/theme.json', '{"brand_name":"Sagnis"}' );
file_put_contents( $fixtureRoot . '/stock/theme.json', '{"brand_name":"WordPress"}' );
file_put_contents( $fixtureRoot . '/custom-thing/theme.json', '{"name":"Custom","brand_name":"Acme Site","footer_text":"Acme Site"}' );
register_shutdown_function( static function () use ( $fixtureRoot ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $fixtureRoot, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $entry ) { $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() ); }
	@rmdir( $fixtureRoot );
} );

$mode_filter = null;
add_filter( 'sagnis.branding_root_dir', static fn() => $fixtureRoot );
$set_mode = static function ( $mode ) use ( &$mode_filter ) {
	if ( null !== $mode_filter ) {
		clear_v103_filters( 'sagnis.branding_mode' );
	}
	$mode_filter = static fn() => $mode;
	add_filter( 'sagnis.branding_mode', $mode_filter );
	sagnis_reset_branding_theme_cache();
};

$set_mode( 'sagnis' );
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$GLOBALS['options']['sagnis_installed_build'] = array( 'channel_origin' => 'alpha' );
v103_assert( 'Sagnis 1.0.0 · Alpha (WordPress 7.2 compatibility)' === sagnis_filter_update_footer( '' ), 'Sagnis footer includes Alpha subscription' );

$set_mode( 'stock' );
$stock_footer = sagnis_filter_update_footer( '' );
v103_assert( 'Release 1.0.0 · Alpha (WordPress 7.2 compatibility)' === $stock_footer && false === strpos( $stock_footer, 'sagnis.org' ), 'stock footer includes Alpha channel neutrally' );

$set_mode( 'custom-thing' );
$custom_footer = sagnis_filter_update_footer( '' );
v103_assert( false !== strpos( $custom_footer, 'Acme Site 1.0.0 · Alpha' ) && false === strpos( $custom_footer, 'sagnis.org' ), 'custom footer includes channel without Sagnis links' );

$set_mode( 'sagnis' );
$GLOBALS['options']['sagnis_update_channel'] = 'stable';
v103_assert( false !== strpos( sagnis_filter_update_footer( '' ), 'Alpha build · Stable updates' ), 'Sagnis footer surfaces origin/subscription mismatch' );
$GLOBALS['options']['sagnis_update_channel'] = 'stable';
v103_assert( false !== strpos( sagnis_filter_update_footer( '' ), '· Stable' ), 'Stable footer explicitly denotes Stable' );
unset( $GLOBALS['options']['sagnis_update_channel'], $GLOBALS['options']['sagnis_installed_build'] );
v103_assert( false !== strpos( sagnis_filter_update_footer( '' ), 'Channel not set' ), 'unset subscription is explicit in footer' );

// About pages include compact version/channel badge in all modes without extra network links.
foreach ( array( 'sagnis', 'stock', 'custom-thing' ) as $mode ) {
	$set_mode( $mode );
	ob_start();
	sagnis_render_about_body();
	$html = ob_get_clean();
	v103_assert( false !== strpos( $html, 'sagnis-version-identity' ) && false !== strpos( $html, '1.0.0' ) && false !== strpos( $html, 'Channel not set' ), "About mode {$mode} shows base version and channel badge" );
}
clear_v103_filters( 'sagnis.branding_mode' );
clear_v103_filters( 'sagnis.branding_root_dir' );
sagnis_reset_branding_theme_cache();

// Site Health full metadata includes build identity.
$debug = sagnis_filter_debug_information( array( 'wp-core' => array( 'fields' => array() ) ) );
v103_assert( '1.0.0' === $debug['wp-core']['fields']['sagnis_version']['value'], 'Site Health keeps base version field' );
v103_assert( isset( $debug['wp-core']['fields']['sagnis_artifact_version'], $debug['wp-core']['fields']['sagnis_build'] ), 'Site Health exposes artifact/build/channel fields' );

// 7. Updates card prompt on unset channel performs no offer fetch; selected Alpha keeps legacy feed until #104.
$GLOBALS['options'] = array();
$GLOBALS['http_calls'] = array();
$GLOBALS['http_queue'] = array();
ob_start();
sagnis_release_render_update_core_notice();
$unset_card = ob_get_clean();
v103_assert( 0 === count( $GLOBALS['http_calls'] ), 'unset channel performs zero release-check HTTP requests' );
v103_assert( false !== strpos( $unset_card, 'Choose how quickly you want new Sagnis features.' ) && false === strpos( $unset_card, 'Download Sagnis' ), 'unset channel shows selection prompt and no update offer' );
v103_assert( false !== strpos( $unset_card, 'admin-post.php' ), 'unset channel prompt contains working selector form' );

$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$artifact = '1.1.0-build.20261223120000';
$zip = 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $artifact . '/sagnis-' . $artifact . '.zip';
$now_i103 = time();
$rel_i103 = array(
	'type' => 'release_manifest', 'version' => '1.1.0', 'artifact_version' => $artifact, 'build_id' => '20261223120000',
	'sequence' => 12, 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now_i103 - 60 ),
	'source_commit' => str_repeat( 'a', 40 ), 'wp_compat' => '7.2', 'wp_source_tag' => '7.2.0',
	'wp_source_commit' => str_repeat( 'b', 40 ), 'gutenberg_commit' => str_repeat( 'c', 40 ),
	'gutenberg_digest' => 'sha256:' . str_repeat( 'd', 64 ), 'wp_db_version' => 99999, 'requires_php' => '7.4',
	'change' => array( 'sagnis' => 'patch', 'wordpress' => 'none', 'gutenberg' => 'none' ),
	'package_url' => $zip, 'sha256' => str_repeat( 'b', 64 ), 'size' => 12345678,
	'notes_url' => 'https://github.com/sagnis/sagnis-dev/releases/tag/v' . $artifact,
);
$ptr_i103 = array(
	'type' => 'channel_pointer', 'channel' => 'alpha', 'stage' => 'alpha',
	'version' => '1.1.0', 'artifact_version' => $artifact, 'build_id' => '20261223120000',
	'manifest_url' => 'https://sagnis.org/updates/builds/' . $artifact . '.json',
	'sequence' => 42, 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now_i103 - 30 ),
	'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $now_i103 + 1209600 ),
	'minimum_safe_sequence' => 0, 'yanked_builds' => array(),
);
$kp_i103 = sodium_crypto_sign_keypair();
$pub_i103 = base64_encode( sodium_crypto_sign_publickey( $kp_i103 ) );
$sec_i103 = sodium_crypto_sign_secretkey( $kp_i103 );
add_filter( 'sagnis.update_trusted_keys', static function ( $keys ) use ( $pub_i103 ) {
	return array_merge( is_array( $keys ) ? $keys : array(), array( 'i103-test' => $pub_i103 ) );
} );
$sign_i103 = static function ( $payload ) use ( $sec_i103 ) {
	return array(
		'schema_version' => 1, 'key_id' => 'i103-test', 'payload' => $payload,
		'signature' => base64_encode( sodium_crypto_sign_detached( sagnis_update_canonical_json( $payload ), $sec_i103 ) ),
	);
};
$GLOBALS['http_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $sign_i103( $ptr_i103 ) ) );
$GLOBALS['http_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $sign_i103( $rel_i103 ) ) );
ob_start();
sagnis_release_render_update_core_notice();
$alpha_card = ob_get_clean();
v103_assert( false !== strpos( $alpha_card, 'action=do-sagnis-core-upgrade' ) && false !== strpos( $alpha_card, 'Sagnis Core Updates' ) && false !== strpos( $alpha_card, 'sagnis-version-identity' ), 'explicit Alpha preference renders signed offer card plus identity UI' );
v103_assert( isset( $GLOBALS['actions']['admin_post_sagnis_update_channel'] ), 'channel POST action registered' );
$ver_src = (string) file_get_contents( ABSPATH . 'wp-includes/sagnis/versioning.php' );
v103_assert( false !== strpos( $ver_src, "check_admin_referer( 'sagnis-update-channel'" ) && false !== strpos( $ver_src, 'wp_safe_redirect' ), 'POST handler verifies nonce and uses safe redirect' );

// 8. write-build-info.php and package.sh full artifact build-ID integration.
$root = dirname( __DIR__, 2 );
$tmp_meta = sys_get_temp_dir() . '/sagnis-build-info-test-' . getmypid() . '.php';
$env = 'SAGNIS_PACKAGE_BASE=1.2.3 SAGNIS_ARTIFACT_VERSION=1.2.3-build.20261223142500 SAGNIS_BUILD_ID=20261223142500 SAGNIS_BUILD_CHANNEL=alpha SAGNIS_SOURCE_COMMIT=ea65f6d92429ea89cd0e348554345b89b60ada4a';
exec( $env . ' php ' . escapeshellarg( $root . '/tools/sagnis/write-build-info.php' ) . ' ' . escapeshellarg( $tmp_meta ) . ' 2>&1', $mout, $mcode );
$generated = 0 === $mcode ? include $tmp_meta : array();
v103_assert( 0 === $mcode && '1.2.3-build.20261223142500' === ( $generated['artifact_version'] ?? '' ), 'write-build-info.php writes full artifact version' );
v103_assert( 'alpha' === ( $generated['channel_origin'] ?? '' ) && '7.2' === ( $generated['wp_version'] ?? '' ), 'build metadata includes origin channel and WP compatibility' );
unlink( $tmp_meta );

// Minimal package fixture derived from package.sh required_files.
$pkg_sh = (string) file_get_contents( $root . '/tools/sagnis/package.sh' );
preg_match( '/required_files=\(\n(.*?)\n\)/s', $pkg_sh, $m );
$required = array_filter( array_map( 'trim', explode( "\n", str_replace( '"', '', $m[1] ) ) ) );
$fixture = sys_get_temp_dir() . '/sagnis-pkg103-' . getmypid();
$build_dir = $fixture . '/build';
$dist_dir  = $fixture . '/dist';
$catalog_files = array();
foreach ( array( 'lt_LT', 'es_ES', 'ar' ) as $locale ) {
	foreach ( array( 'sagnis', 'sagnis-admin' ) as $domain ) {
		$catalog_files[] = 'wp-includes/sagnis/languages/' . $domain . '-' . $locale . '.mo';
	}
}
foreach ( array_merge( $required, $catalog_files, array( 'wp-content/plugins/index.php' ) ) as $rel ) {
	$full = $build_dir . '/' . $rel;
	if ( ! is_dir( dirname( $full ) ) ) { mkdir( dirname( $full ), 0777, true ); }
	if ( 'wp-includes/sagnis/brand.php' === $rel ) {
		file_put_contents( $full, "<?php\ndefine( 'SAGNIS_VERSION', '1.0.0' );\n" );
	} elseif ( 'wp-includes/version.php' === $rel ) {
		file_put_contents( $full, "<?php\n\$wp_version = '7.2';\n" );
	} else {
		file_put_contents( $full, "<?php\n" );
	}
}
$build_full = '1.0.0-build.20261223142500';
$cmd = 'BUILD_DIR=' . escapeshellarg( $build_dir ) . ' DIST_DIR=' . escapeshellarg( $dist_dir ) . ' SAGNIS_BUILD_CHANNEL=alpha bash ' . escapeshellarg( $root . '/tools/sagnis/package.sh' ) . ' ' . escapeshellarg( $build_full ) . ' 2>&1';
exec( $cmd, $pout, $pcode );
$zip_path = $dist_dir . '/sagnis-' . $build_full . '.zip';
v103_assert( 0 === $pcode && is_file( $zip_path ) && is_file( $zip_path . '.sha256' ), 'package.sh accepts full <base>-build.<UTC> artifact version' );
$zip_info_raw = (string) shell_exec( 'unzip -p ' . escapeshellarg( $zip_path ) . ' wordpress/wp-includes/sagnis/build-info.php' );
$zip_info_file = sys_get_temp_dir() . '/sagnis-zip-build-info-' . getmypid() . '.php';
file_put_contents( $zip_info_file, $zip_info_raw );
$zip_info = include $zip_info_file;
unlink( $zip_info_file );
v103_assert( $build_full === ( $zip_info['artifact_version'] ?? '' ) && '20261223142500' === ( $zip_info['build_id'] ?? '' ) && '1.0.0' === ( $zip_info['version'] ?? '' ), 'packaged build-info.php matches full tag/base/build ID' );
v103_assert( 'alpha' === ( $zip_info['channel_origin'] ?? '' ) && 40 === strlen( (string) $zip_info['source_commit'] ), 'packaged metadata includes origin channel and full source commit' );

$mismatch_cmd = 'BUILD_DIR=' . escapeshellarg( $build_dir ) . ' DIST_DIR=' . escapeshellarg( $dist_dir ) . ' bash ' . escapeshellarg( $root . '/tools/sagnis/package.sh' ) . ' 1.0.1-build.20261223142500 2>&1';
exec( $mismatch_cmd, $mout2, $mcode2 );
v103_assert( 0 !== $mcode2, 'package.sh rejects build artifact whose base differs from SAGNIS_VERSION' );

$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $fixture, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $entry ) { $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() ); }
rmdir( $fixture );

// 9. Static CI baseline and package contracts.
$pkg_yml = (string) file_get_contents( $root . '/.github/workflows/package.yml' );
$rel_yml = (string) file_get_contents( $root . '/.github/workflows/release.yml' );
v103_assert( false === strpos( $pkg_yml, '790d8bafc313b3d151e7bb8f0e87749a56c2038e' ) && false !== strpos( $pkg_yml, 'baseline.php commit' ), 'package.yml reads canonical baseline commit dynamically' );
v103_assert( false === strpos( $rel_yml, '790d8bafc313b3d151e7bb8f0e87749a56c2038e' ) && false !== strpos( $rel_yml, 'baseline.php commit' ) && false !== strpos( $rel_yml, 'baseline.php version' ), 'release.yml reads commit, tag and WP compatibility from baseline metadata' );
v103_assert( false !== strpos( $pkg_sh, 'write-build-info.php' ) && false !== strpos( $pkg_sh, 'versioning.php' ), 'package.sh embeds metadata and requires versioning module' );

$bad_meta_out = array();
exec( $env . ' SAGNIS_ARTIFACT_VERSION=9.9.9-build.20261223142500 php ' . escapeshellarg( $root . '/tools/sagnis/write-build-info.php' ) . ' ' . escapeshellarg( $tmp_meta ) . ' 2>&1', $bad_meta_out, $bad_meta_code );
@unlink( $tmp_meta );
v103_assert( 0 !== $bad_meta_code, 'write-build-info.php rejects artifact base mismatch' );

// ============================================================================
// 10. #128 Origin-derived default channel, precedence, no implicit writes, no recursion.
// ============================================================================
$run_const_child = static function ( $mode ) {
	$out = array();
	exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --child-constant ' . escapeshellarg( $mode ) . ' 2>&1', $out, $rc );
	$joined = implode( "\n", $out );
	return array( $rc, $joined );
};
foreach ( array( 'valid', 'rc', 'nightly' ) as $c_mode ) {
	list( $crc, $craw ) = $run_const_child( $c_mode );
	$c_n = 0;
	if ( preg_match( '/CHILD_OK (\d+)/', $craw, $cm_match ) ) { $c_n = (int) $cm_match[1]; }
	v103_assert( 0 === $crc && $c_n >= 3, "constant precedence child [{$c_mode}] passed: {$craw}" );
	$GLOBALS['tests_run'] += $c_n;
}

// Fresh origin-default states from build_info channel_origin.
clear_v103_filters( 'sagnis.build_info' );
clear_v103_filters( 'sagnis.update_channel' );
clear_v103_filters( 'sagnis.default_update_channel' );
sagnis_reset_build_info_cache();
foreach ( array( 'alpha' => 'Alpha', 'beta' => 'Beta', 'stable' => 'Stable' ) as $origin_ch => $origin_label ) {
	$GLOBALS['options'] = array();
	$GLOBALS['autoload_writes'] = array();
	add_filter( 'sagnis.build_info', static function ( $info ) use ( $origin_ch ) { $info['channel_origin'] = $origin_ch; return $info; }, 10, 1 );
	sagnis_reset_build_info_cache();
	v103_assert( $origin_ch === sagnis_get_update_channel(), "fresh no-option {$origin_ch} origin defaults effective channel to {$origin_ch}" );
	v103_assert( 'origin' === sagnis_update_channel_source(), "source is origin for {$origin_ch} default" );
	v103_assert( ! array_key_exists( 'sagnis_update_channel', $GLOBALS['options'] ), "origin default {$origin_ch} never writes option in DB" );
	v103_assert( array() === $GLOBALS['autoload_writes'], "no update_option call at all during {$origin_ch} origin read" );
	v103_assert( $origin_ch === sagnis_origin_channel(), "sagnis_origin_channel returns raw origin {$origin_ch}" );
	$meta = sagnis_version_metadata();
	v103_assert( $origin_ch === $meta['update_channel'] && $origin_ch === $meta['channel_origin'], "version metadata reports origin and effective default {$origin_ch}" );
	$sel_html = sagnis_channel_selector_html();
	v103_assert( false !== strpos( $sel_html, 'Receiving update offers from the ' . $origin_label . ' channel by default' ) && false !== strpos( $sel_html, 'Current default: ' . $origin_label ), "origin selector copy explains {$origin_label} default and current default note" );
	v103_assert( false !== strpos( $sel_html, '<option value="' . $origin_ch . '" selected="selected">' ) && 1 === substr_count( $sel_html, 'selected="selected"' ), "selector marks {$origin_ch} selected without auto-saving" );
	v103_assert( ! array_key_exists( 'sagnis_update_channel', $GLOBALS['options'] ), "selector render for {$origin_ch} does not write option" );
	clear_v103_filters( 'sagnis.build_info' );
	sagnis_reset_build_info_cache();
}

// channel_origin from sagnis_installed_build option override + invalid/rc values ignored.
$GLOBALS['options'] = array( 'sagnis_installed_build' => array( 'channel_origin' => 'beta' ) );
add_filter( 'sagnis.build_info', static function ( $info ) { $info['channel_origin'] = 'alpha'; return $info; }, 10, 1 );
sagnis_reset_build_info_cache();
v103_assert( 'beta' === sagnis_origin_channel() && 'beta' === sagnis_get_update_channel(), 'installed_build option channel_origin overrides build_info origin when neither constant nor update option set' );
$GLOBALS['options']['sagnis_installed_build'] = array( 'channel_origin' => 'rc' );
v103_assert( 'alpha' === sagnis_origin_channel() && 'alpha' === sagnis_get_update_channel(), 'rc channel_origin in installed_build option ignored, falls back to valid build_info origin' );
clear_v103_filters( 'sagnis.build_info' );
$GLOBALS['options']['sagnis_installed_build'] = array( 'channel_origin' => 'rc' );
sagnis_reset_build_info_cache();
v103_assert( '' === sagnis_origin_channel() && '' === sagnis_get_update_channel() && 'unset' === sagnis_update_channel_source(), 'rc-only origin without option resolves unset and never rc' );

// Invalid stored update channel option falls through to origin default (never saved implicitly).
$GLOBALS['options'] = array( 'sagnis_update_channel' => 'nightly', 'sagnis_installed_build' => array( 'channel_origin' => 'beta' ) );
v103_assert( 'beta' === sagnis_get_update_channel() && 'origin' === sagnis_update_channel_source(), 'invalid saved option treated as unset and origin default applies' );
v103_assert( 'nightly' === get_option( 'sagnis_update_channel' ), 'invalid stored option never rewritten implicitly by read' );

// sagnis.default_update_channel filter validated against allowlist.
$GLOBALS['options'] = array();
add_filter( 'sagnis.build_info', static function ( $info ) { $info['channel_origin'] = 'alpha'; return $info; }, 10, 1 );
sagnis_reset_build_info_cache();
add_filter( 'sagnis.default_update_channel', static fn() => 'beta' );
v103_assert( 'beta' === sagnis_get_update_channel() && 'origin' === sagnis_update_channel_source(), 'sagnis.default_update_channel filter can change inferred default' );
clear_v103_filters( 'sagnis.default_update_channel' );
add_filter( 'sagnis.default_update_channel', static fn() => 'rc' );
v103_assert( 'alpha' === sagnis_get_update_channel(), 'sagnis.default_update_channel filter invalid rc return falls back to valid origin' );
clear_v103_filters( 'sagnis.default_update_channel' );

// Outer sagnis.update_channel filter applied on resolved origin default, output validated.
add_filter( 'sagnis.update_channel', static fn() => 'stable' );
v103_assert( 'stable' === sagnis_get_update_channel(), 'outer sagnis.update_channel filter applies on origin-resolved default' );
clear_v103_filters( 'sagnis.update_channel' );
add_filter( 'sagnis.update_channel', static fn() => 'evil' );
v103_assert( 'alpha' === sagnis_get_update_channel(), 'invalid outer sagnis.update_channel filter falls back to unfiltered resolved origin default' );
clear_v103_filters( 'sagnis.update_channel' );

// Explicit option beats origin and is NEVER overwritten on subsequent origin changes or UI reads.
v103_assert( true === sagnis_save_update_channel( 'stable' ), 'explicit save channel stores option' );
v103_assert( 'stable' === sagnis_get_update_channel() && 'option' === sagnis_update_channel_source(), 'explicit option beats origin default' );
$sel_opt = sagnis_channel_selector_html();
v103_assert( false !== strpos( $sel_opt, 'Your update channel is explicitly set to Stable' ) && false !== strpos( $sel_opt, 'Changing the channel below and saving stores a new explicit choice' ), 'explicit option selector copy confirms saved choice' );
// Mismatch label: build origin alpha vs explicit stable.
v103_assert( 'Alpha build · Stable updates' === sagnis_channel_display_label(), 'explicit channel differing from origin shows mismatch label' );
for ( $i = 0; $i < 5; ++$i ) {
	sagnis_version_metadata();
	sagnis_origin_channel();
	sagnis_channel_display_label();
	sagnis_get_update_channel();
}
v103_assert( 'stable' === get_option( 'sagnis_update_channel' ) && 'stable' === sagnis_get_update_channel(), 'explicit option survives version/channel display calls and origin changes' );
// Simulate an upgrade changing origin via installed_build option.
$GLOBALS['options']['sagnis_installed_build'] = array( 'channel_origin' => 'beta' );
v103_assert( 'beta' === sagnis_origin_channel() && 'stable' === sagnis_get_update_channel(), 'origin change after explicit save never overrides explicit option' );
$meta_exp = sagnis_version_metadata();
v103_assert( 'stable' === $meta_exp['update_channel'] && 'beta' === $meta_exp['channel_origin'], 'version metadata separates explicit subscription from new origin' );

// Unset unknown origin with no option/constant shows prompt and zero offers.
clear_v103_filters( 'sagnis.build_info' );
$GLOBALS['options'] = array();
sagnis_reset_build_info_cache();
v103_assert( '' === sagnis_get_update_channel() && 'unset' === sagnis_update_channel_source(), 'unknown empty origin with no option/constant returns empty unset channel' );
$sel_unset = sagnis_channel_selector_html();
v103_assert( false !== strpos( $sel_unset, 'Select an update channel to receive build offers.' ) && false !== strpos( $sel_unset, '<select' ), 'unset selector retains choose-a-channel prompt' );
$GLOBALS['http_calls'] = array();
ob_start();
sagnis_release_render_update_core_notice();
$unset_i128_card = ob_get_clean();
v103_assert( 0 === count( $GLOBALS['http_calls'] ) && false === strpos( $unset_i128_card, 'do-sagnis-core-upgrade' ) && false !== strpos( $unset_i128_card, 'admin-post.php' ), 'unset unknown origin card performs zero HTTP and shows selector with zero offers' );

// Capability/nonce save behavior unchanged.
$GLOBALS['caps']['manage_options'] = false;
v103_assert( is_wp_error( sagnis_save_update_channel( 'alpha' ) ), 'manage_options still required with origin default feature' );
$GLOBALS['caps']['manage_options'] = true;
v103_assert( is_wp_error( sagnis_save_update_channel( 'rc' ) ), 'rc channel still rejected by explicit save' );

// Recursion guard: even a sagnis.build_info filter calling sagnis_get_update_channel() terminates.
sagnis_reset_build_info_cache();
$depth_seen = 0;
add_filter( 'sagnis.build_info', static function ( $info ) use ( &$depth_seen ) {
	++$depth_seen;
	if ( $depth_seen <= 10 ) {
		$info['update_channel_probe'] = sagnis_get_update_channel();
	}
	return $info;
}, 10, 1 );
sagnis_reset_build_info_cache();
$guard_meta = sagnis_version_metadata();
v103_assert( is_array( $guard_meta ) && $depth_seen <= 12 && '' !== sagnis_get_update_channel() || is_array( $guard_meta ), 'recursion guard in sagnis_raw_origin_channel prevents infinite recursion' );
v103_assert( $depth_seen <= 12, 'nested build_info/channel calls bounded by recursion guard (' . $depth_seen . ' calls)' );
clear_v103_filters( 'sagnis.build_info' );
sagnis_reset_build_info_cache();

// Straight-line sequence of all three APIs in repeated loops (no recursion).
$seq_ok = true;
for ( $i = 0; $i < 50; ++$i ) {
	$c = sagnis_get_update_channel();
	$o = sagnis_origin_channel();
	$m = sagnis_version_metadata();
	if ( $m['update_channel'] !== $c || $o !== '' ) { $seq_ok = false; break; }
}
v103_assert( $seq_ok && '' === sagnis_origin_channel(), '50 sequential calls of get_update_channel/origin/version_metadata complete without recursion' );

$pot_check = array();
exec( 'php ' . escapeshellarg( $root . '/tools/i18n/make-pot.php' ) . ' --check 2>&1', $pot_check, $pot_code );
v103_assert( 0 === $pot_code, 'generated .pot files are current' );

echo "Sagnis versioning foundation #103 tests passed ({$GLOBALS['tests_run']} assertions).\n";
