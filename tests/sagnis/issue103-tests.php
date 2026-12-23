<?php
/**
 * Tests for versioning foundation #103: base versions, Build IDs, channel preferences,
 * UI/footer formatting, build metadata packaging, and canonical baseline metadata.
 *
 * Run with: php tests/sagnis/issue103-tests.php
 */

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
$release_fixture = array(
	'schema' => 1, 'channel' => 'alpha',
	'builds' => array(
		array(
			'channel' => 'alpha', 'version' => '1.1.0', 'artifact_version' => $artifact, 'build_id' => '20261223120000',
			'tag' => 'v' . $artifact, 'zip_url' => $zip, 'checksum_url' => $zip . '.sha256',
			'notes_url' => 'https://github.com/sagnis/sagnis-dev/releases/tag/v' . $artifact, 'sha256' => str_repeat( 'b', 64 ), 'prerelease' => true,
		),
	),
);
$GLOBALS['http_queue'][] = array( 'response' => array( 'code' => 200 ), 'body' => json_encode( $release_fixture ) );
ob_start();
sagnis_release_render_update_core_notice();
$alpha_card = ob_get_clean();
v103_assert( false !== strpos( $alpha_card, 'Download Sagnis 1.1.0 ZIP' ) && false !== strpos( $alpha_card, 'sagnis-version-identity' ), 'explicit Alpha preference renders channel manual card plus identity UI' );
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
foreach ( array_merge( $required, array( 'wp-content/plugins/index.php' ) ) as $rel ) {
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

$pot_check = array();
exec( 'php ' . escapeshellarg( $root . '/tools/i18n/make-pot.php' ) . ' --check 2>&1', $pot_check, $pot_code );
v103_assert( 0 === $pot_code, 'generated .pot files are current' );

echo "Sagnis versioning foundation #103 tests passed ({$GLOBALS['tests_run']} assertions).\n";
