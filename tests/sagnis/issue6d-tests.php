<?php
/**
 * Standalone tests for #95 (6D) verified native apply, rollback DB guard, and opt-in auto-updates.
 *
 * Runs without npm install; wired into `npm run test:sagnis` (#96).
 * Uses throwaway Ed25519 keypairs only, a sandbox ABSPATH in sys_get_temp_dir(), and
 * deterministic WP/HTTP stubs. Run with: php tests/sagnis/issue6d-tests.php
 */

$repo_root = dirname( __DIR__, 2 );

// Sandbox site root so simulated Core_Upgrader file writes never touch tracked src/.
$sandbox = sys_get_temp_dir() . '/sagnis-6d-unit-' . getmypid() . '-' . substr( md5( microtime() ), 0, 8 );
mkdir( $sandbox . '/wp-content/uploads', 0700, true );
mkdir( $sandbox . '/wp-content/sagnis/branding/custom-keep', 0700, true );
mkdir( $sandbox . '/wp-content/plugins/marker-plugin', 0700, true );
mkdir( $sandbox . '/wp-includes/sagnis', 0700, true );
mkdir( $sandbox . '/wp-admin/includes', 0700, true );

register_shutdown_function( static function () use ( $sandbox ) {
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $sandbox, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $item ) {
		if ( $item->isLink() || $item->isFile() ) { @unlink( $item->getPathname() ); } else { @rmdir( $item->getPathname() ); }
	}
	@rmdir( $sandbox );
} );

define( 'ABSPATH', $sandbox . '/' );
define( 'WPINC', 'wp-includes' );
define( 'WP_CONTENT_DIR', $sandbox . '/wp-content' );
define( 'WP_LANG_DIR', $sandbox . '/wp-content/languages' );
define( 'SAGNIS_VERSION', '1.0.0' );
define( 'SAGNIS_BUILD_ID', '20261223090000' );
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

$GLOBALS['tests_run']     = 0;
$GLOBALS['filters']       = array();
$GLOBALS['actions']       = array();
$GLOBALS['options']       = array();
$GLOBALS['site_options']  = array();
$GLOBALS['autoload_log']  = array();
$GLOBALS['transients']    = array();
$GLOBALS['site_transients'] = array();
$GLOBALS['scheduled']     = array();
$GLOBALS['http_calls']    = array();
$GLOBALS['http_handler']  = null;
$GLOBALS['caps']          = array( 'update_core' => true, 'manage_options' => true );
$GLOBALS['nonces']        = array();
$GLOBALS['uid']           = 1;
$GLOBALS['installed_version'] = '1.0.0';
$GLOBALS['installed_build_id'] = '20261223090000';
$GLOBALS['wp_installing'] = false;
$GLOBALS['wp_upgrade_calls'] = 0;
$GLOBALS['wp_upgrade_fail'] = false;
$GLOBALS['spy_upgrader']  = array( 'filter_calls' => 0, 'upgrade_calls' => 0, 'last_package_arg' => null, 'last_pre_download_reply' => null );

error_reporting( E_ALL );
set_error_handler( static function ( $sev, $msg, $file, $line ) {
	if ( error_reporting() & $sev ) { throw new ErrorException( $msg, 0, $sev, $file, $line ); }
	return false;
} );

function t6d_assert( $cond, $message ) {
	if ( ! $cond ) {
		if ( null !== $GLOBALS['t6d_last_debug'] ) { fwrite( STDERR, 'DEBUG: ' . substr( json_encode( is_wp_error( $GLOBALS['t6d_last_debug'] ) ? array( 'err' => $GLOBALS['t6d_last_debug']->get_error_code(), 'msg' => $GLOBALS['t6d_last_debug']->get_error_message() ) : ( is_array( $GLOBALS['t6d_last_debug'] ) ? array_intersect_key( $GLOBALS['t6d_last_debug'], array_flip( array( 'success', 'code', 'message', 'reason', 'version', 'build_id' ) ) ) : $GLOBALS['t6d_last_debug'] ) ), 0, 800 ) . "\n" ); }
		fwrite( STDERR, "issue6d assertion failed: {$message}\n" ); exit( 1 );
	}
	++$GLOBALS['tests_run'];
}

function add_filter( $tag, $cb, $p = 10, $a = 1 ) { $GLOBALS['filters'][ $tag ][] = compact( 'cb', 'p', 'a' ); return true; }
function add_action( $tag, $cb, $p = 10, $a = 1 ) { $GLOBALS['actions'][ $tag ][] = compact( 'cb', 'p', 'a' ); return true; }
function remove_action( $tag, $cb, $p = 10 ) {
	if ( ! isset( $GLOBALS['actions'][ $tag ] ) ) { return true; }
	foreach ( $GLOBALS['actions'][ $tag ] as $idx => $h ) {
		if ( $h['cb'] === $cb && (int) $h['p'] === (int) $p ) { unset( $GLOBALS['actions'][ $tag ][ $idx ] ); }
	}
	$GLOBALS['actions'][ $tag ] = array_values( $GLOBALS['actions'][ $tag ] );
	return true;
}
function remove_filter( $tag, $cb, $p = 10 ) {
	if ( ! isset( $GLOBALS['filters'][ $tag ] ) ) { return true; }
	foreach ( $GLOBALS['filters'][ $tag ] as $idx => $h ) {
		if ( $h['cb'] === $cb && (int) $h['p'] === (int) $p ) { unset( $GLOBALS['filters'][ $tag ][ $idx ] ); }
	}
	$GLOBALS['filters'][ $tag ] = array_values( $GLOBALS['filters'][ $tag ] );
	return true;
}
function remove_all_filters( $tag = null ) {
	if ( null === $tag ) { $GLOBALS['filters'] = array(); } else { unset( $GLOBALS['filters'][ $tag ] ); }
}
function apply_filters( $tag, $value, ...$extra ) {
	$hooks = $GLOBALS['filters'][ $tag ] ?? array();
	usort( $hooks, static function ( $x, $y ) { return $x['p'] <=> $y['p']; } );
	foreach ( $hooks as $h ) {
		$args = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $h['a'] - 1 ) ) );
		$value = call_user_func_array( $h['cb'], $args );
	}
	return $value;
}
function do_action( $tag, ...$args ) {
	$hooks = $GLOBALS['actions'][ $tag ] ?? array();
	usort( $hooks, static function ( $x, $y ) { return $x['p'] <=> $y['p']; } );
	foreach ( $hooks as $h ) {
		call_user_func_array( $h['cb'], array_slice( $args, 0, max( 0, $h['a'] ) ) );
	}
}
function __( $t, $d = 'default' ) { return (string) $t; }
function _e( $t, $d = 'default' ) { echo $t; }
function esc_html__( $t, $d = 'default' ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr__( $t, $d = 'default' ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $t ) { return (string) $t; }
function checked( $checked, $current = true, $display = true ) {
	$out = ( (string) $checked === (string) $current ) ? ' checked="checked"' : '';
	if ( $display ) { echo $out; }
	return $out;
}
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function wp_unslash( $v ) { return is_string( $v ) ? stripslashes( $v ) : $v; }
function wp_parse_url( $u ) { return parse_url( (string) $u ); }
function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, is_array( $args ) ? $args : array() ); }
function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function self_admin_url( $path = '' ) { return admin_url( $path ); }
function home_url( $path = '/' ) { return 'https://example.test' . $path; }
function get_locale() { return 'en_US'; }
function is_admin() { return true; }
function get_bloginfo( $k = '' ) { return 'Test Site'; }
function get_temp_dir() { return sys_get_temp_dir(); }
function wp_generate_password( $len = 12, $a = false, $b = false ) { return substr( str_repeat( bin2hex( random_bytes( 32 ) ), 2 ), 0, $len ); }
function get_current_user_id() { return $GLOBALS['uid']; }
function wp_get_referer() { return admin_url( 'update-core.php' ); }
function wp_validate_redirect( $url, $fallback = '' ) {
	$host = parse_url( (string) $url, PHP_URL_HOST );
	return ( $host === 'example.test' ) ? $url : $fallback;
}
function wp_safe_redirect( $url ) { $GLOBALS['last_redirect'] = $url; return true; }
function wp_http_validate_url( $url ) { return (string) $url; }
function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['options'] ) ? $GLOBALS['options'][ $k ] : $default; }
function update_option( $k, $v, $autoload = null ) {
	$GLOBALS['options'][ $k ] = $v;
	$GLOBALS['autoload_log'][ $k ] = $autoload;
	return true;
}
function delete_option( $k ) { unset( $GLOBALS['options'][ $k ] ); return true; }
function get_site_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['site_options'] ) ? $GLOBALS['site_options'][ $k ] : $default; }
function update_site_option( $k, $v ) { $GLOBALS['site_options'][ $k ] = $v; return true; }
function get_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_transient( $k, $v, $ttl = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function delete_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; }
function get_site_transient( $k ) { return $GLOBALS['site_transients'][ $k ] ?? false; }
function set_site_transient( $k, $v, $ttl = 0 ) { $GLOBALS['site_transients'][ $k ] = $v; return true; }
function delete_site_transient( $k ) { unset( $GLOBALS['site_transients'][ $k ] ); return true; }
function wp_cache_flush() {}
function wp_cache_delete( $k = '', $g = '' ) {}
function wp_opcache_invalidate( $f, $force = false ) { if ( function_exists( 'opcache_invalidate' ) ) { @opcache_invalidate( $f, true ); } }
function current_user_can( $cap ) { return ! empty( $GLOBALS['caps'][ $cap ] ); }
function wp_create_nonce( $action = -1 ) {
	$n = substr( md5( 'nonce-salt|' . (string) $action ), 0, 12 );
	$GLOBALS['nonces'][ $n ] = $action;
	return $n;
}
function wp_verify_nonce( $nonce, $action = -1 ) {
	return is_string( $nonce ) && isset( $GLOBALS['nonces'][ $nonce ] ) && $GLOBALS['nonces'][ $nonce ] === $action;
}
function wp_nonce_url( $url, $action = -1, $name = '_wpnonce' ) {
	return $url . ( false !== strpos( $url, '?' ) ? '&' : '?' ) . $name . '=' . wp_create_nonce( $action );
}
function wp_nonce_field( $action = -1, $name = '_wpnonce', $referer = true, $echo = true ) {
	$html = '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
	if ( $echo ) { echo $html; }
	return $html;
}
function wp_next_scheduled( $hook, $args = array() ) { return $GLOBALS['scheduled'][ $hook ] ?? false; }
function wp_schedule_event( $ts, $recurrence, $hook, $args = array() ) {
	$GLOBALS['scheduled'][ $hook ] = $ts;
	$GLOBALS['schedule_recurrences'][ $hook ] = $recurrence;
	return true;
}
function wp_clear_scheduled_hook( $hook, $args = array() ) { unset( $GLOBALS['scheduled'][ $hook ] ); return true; }
function wp_installing( $set = null ) {
	if ( null !== $set ) { $old = $GLOBALS['wp_installing']; $GLOBALS['wp_installing'] = (bool) $set; return $old; }
	return $GLOBALS['wp_installing'];
}
function wp_upgrade() {
	++$GLOBALS['wp_upgrade_calls'];
	if ( $GLOBALS['wp_upgrade_fail'] ) { return; }
	update_option( 'db_version', (int) $GLOBALS['wp_db_version'], false );
}

class WP_Error {
	private $code;
	private $message;
	private $data;
	public function __construct( $code = '', $message = '', $data = null ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
	public function get_error_data( $code = '' ) { return $this->data; }
	public function add( $code, $message, $data = '' ) {}
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }

function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? (int) ( $r['response']['code'] ?? 0 ) : 0; }
function wp_remote_retrieve_body( $r ) { return is_array( $r ) ? (string) ( $r['body'] ?? '' ) : ''; }
function wp_remote_retrieve_header( $r, $name ) {
	$h = is_array( $r ) ? ( $r['headers'] ?? array() ) : array();
	foreach ( $h as $k => $v ) { if ( 0 === strcasecmp( (string) $k, (string) $name ) ) { return is_array( $v ) ? reset( $v ) : (string) $v; } }
	return '';
}
function wp_remote_get( $url, $args = array() ) {
	$args = array_merge( array( 'timeout' => 5, 'redirection' => 5 ), $args );
	// Simulate WP pre_http_request filter pipeline (upstream wp.org blocks).
	$pre = apply_filters( 'pre_http_request', false, $args, $url );
	if ( false !== $pre ) {
		$GLOBALS['http_calls'][] = array( 'url' => $url, 'args' => $args, 'preempted' => is_wp_error( $pre ) ? $pre->get_error_code() : 'filtered' );
		return $pre;
	}
	$GLOBALS['http_calls'][] = array( 'url' => $url, 'args' => $args );
	if ( is_callable( $GLOBALS['http_handler'] ) ) {
		$resp = call_user_func( $GLOBALS['http_handler'], $url, $args );
	} else {
		$resp = new WP_Error( 'no_route', 'No test route for ' . $url );
	}
	if ( is_array( $resp ) && ! empty( $args['stream'] ) && ! empty( $args['filename'] ) && isset( $resp['body'] ) ) {
		file_put_contents( $args['filename'], (string) $resp['body'] );
		$resp['body'] = '';
	}
	return $resp;
}

function http_json_response( $arr, $code = 200 ) {
	return array( 'response' => array( 'code' => $code ), 'body' => json_encode( $arr, JSON_UNESCAPED_SLASHES ), 'headers' => array() );
}
function http_raw_response( $body, $code = 200 ) {
	return array( 'response' => array( 'code' => $code ), 'body' => (string) $body, 'headers' => array( 'Content-Type' => 'application/octet-stream' ) );
}
function count_package_http_calls() {
	$n = 0;
	foreach ( $GLOBALS['http_calls'] as $c ) {
		if ( str_ends_with( $c['url'], '.zip' ) ) { ++$n; }
	}
	return $n;
}
function count_staging_dirs() {
	$dirs = glob( sys_get_temp_dir() . '/sagnis-staging-*' ) ?: array();
	return count( array_filter( $dirs, 'is_dir' ) );
}

// Load real core-updates.php -> must load core-upgrader.php itself.
require_once $repo_root . '/src/wp-includes/sagnis/versioning.php';
require_once $repo_root . '/src/wp-includes/sagnis/core-updates.php';

function sagnis_wordpress_compatibility_version() { return '7.2'; }
function sagnis_version() { return $GLOBALS['installed_version']; }
function sagnis_branding_is_sagnis() { return true; }
function wp_get_wp_version() { return '7.2'; }

// Base wp_db_version = 64486 in sandbox DB and version.php.
update_option( 'db_version', 64486, false );
file_put_contents( ABSPATH . 'wp-includes/version.php', "<?php\n\$wp_version = '7.2';\n\$wp_db_version = 64486;\n" );
file_put_contents( ABSPATH . 'wp-includes/sagnis/build-info.php', "<?php\nreturn array('version' => '1.0.0', 'build_id' => '20261223090000', 'artifact_version' => '1.0.0-build.20261223090000');\n" );
file_put_contents( ABSPATH . 'wp-config.php', "<?php // WP-CONFIG-MARKER-DO-NOT-TOUCH\n" );
file_put_contents( ABSPATH . 'wp-content/uploads/keep.txt', "KEEP-UPLOAD-MARKER\n" );
file_put_contents( ABSPATH . 'wp-content/sagnis/branding/custom-keep/theme.json', '{"custom":"keep-me-theme"}' );
file_put_contents( ABSPATH . 'wp-content/plugins/marker-plugin/plugin.php', "<?php // custom plugin marker\n" );
file_put_contents( ABSPATH . 'wp-admin/includes/update-core.php', "<?php // placeholder update-core\n" );

// Test Ed25519 keys (throwaway only).
$kp = sodium_crypto_sign_keypair();
$secret_key = sodium_crypto_sign_secretkey( $kp );
$public_b64 = base64_encode( sodium_crypto_sign_publickey( $kp ) );
add_filter( 'sagnis.update_trusted_keys', static function ( $keys ) use ( $public_b64 ) {
	return array_merge( is_array( $keys ) ? $keys : array(), array( 't6d-test-key' => $public_b64 ) );
}, 10, 1 );

function t6d_sign( $payload ) {
	global $secret_key;
	return array(
		'schema_version' => 1,
		'key_id'         => 't6d-test-key',
		'payload'        => $payload,
		'signature'      => base64_encode( sodium_crypto_sign_detached( sagnis_update_canonical_json( $payload ), $secret_key ) ),
	);
}

function t6d_manifest( $version = '1.0.1', $build_id = '20261223120000', $overrides = array() ) {
	$now = time() - 30;
	$artifact = isset( $overrides['artifact_version'] ) ? $overrides['artifact_version'] : $version . '-build.' . $build_id;
	$p = array_merge( array(
		'type'             => 'release_manifest',
		'version'          => $version,
		'artifact_version' => $artifact,
		'build_id'         => $build_id,
		'sequence'         => $now,
		'issued_at'        => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
		'source_commit'    => str_repeat( 'a', 40 ),
		'wp_compat'        => '7.2',
		'wp_version'       => '7.2',
		'wp_source_tag'    => '7.2.0',
		'wp_source_commit' => str_repeat( 'b', 40 ),
		'gutenberg_commit' => str_repeat( 'c', 40 ),
		'gutenberg_digest' => 'sha256:' . str_repeat( 'd', 64 ),
		'wp_db_version'    => 64486,
		'requires_php'     => '7.4',
		'change'           => array( 'sagnis' => 'patch', 'wordpress' => 'none', 'gutenberg' => 'none' ),
		'package_url'      => 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $artifact . '/sagnis-' . $artifact . '.zip',
		'sha256'           => str_repeat( '0', 64 ),
		'size'             => 12345,
	), $overrides );
	return $p;
}

function t6d_next_seq() {
	static $seq = 10000;
	$seq += 10;
	return $seq;
}

function t6d_pointer( $manifest, $channel = 'alpha', $seq = null, $overrides = array() ) {
	$now = time() - 20;
	$seq = null === $seq ? (int) $manifest['sequence'] + 10 : (int) $seq;
	return array_merge( array(
		'type'                 => 'channel_pointer',
		'channel'              => $channel,
		'stage'                => $channel,
		'version'              => $manifest['version'],
		'artifact_version'     => $manifest['artifact_version'],
		'build_id'             => $manifest['build_id'],
		'manifest_url'         => 'https://sagnis.org/updates/builds/' . $manifest['artifact_version'] . '.json',
		'sequence'             => $seq,
		'issued_at'            => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
		'expires_at'           => gmdate( 'Y-m-d\TH:i:s\Z', $now + 14 * 86400 ),
		'minimum_safe_sequence' => 0,
		'yanked_builds'        => array(),
	), $overrides );
}

/**
 * Serves signed envelopes and optional package body through the HTTP stub.
 */
function t6d_serve_channel( $manifest, $pointer, $zip_bytes = null ) {
	$GLOBALS['http_handler'] = static function ( $url, $args ) use ( $manifest, $pointer, $zip_bytes ) {
		if ( str_ends_with( $url, '/updates/channels/' . $pointer['channel'] . '.json' ) || str_ends_with( $url, '/' . $pointer['channel'] . '-latest.json' ) ) {
			return http_json_response( t6d_sign( $pointer ) );
		}
		if ( $url === $pointer['manifest_url'] || str_ends_with( $url, '/' . $manifest['artifact_version'] . '.json' ) ) {
			return http_json_response( t6d_sign( $manifest ) );
		}
		if ( $url === $manifest['package_url'] && null !== $zip_bytes ) {
			return http_raw_response( $zip_bytes, 200 );
		}
		return http_raw_response( '{}', 404 );
	};
}

/**
 * Builds a valid minimal Sagnis ZIP matching given manifest identity.
 */
function t6d_build_zip( $version, $build_id, $db_version = 64486, $extra_files = array(), $bad_top_root = null ) {
	$artifact = $version . '-build.' . $build_id;
	$root = null !== $bad_top_root ? $bad_top_root : 'wordpress';
	$tmp  = tempnam( sys_get_temp_dir(), 't6dzip' ) . '.zip';
	$zip  = new ZipArchive();
	$zip->open( $tmp, ZipArchive::OVERWRITE | ZipArchive::CREATE );
	$bi = array( 'version' => $version, 'build_id' => $build_id, 'artifact_version' => $artifact, 'channel_origin' => 'alpha' );
	$zip->addFromString( $root . '/readme.html', 'Sagnis' );
	$zip->addFromString( $root . '/wp-admin/includes/update-core.php', "<?php // test update core stub\n" );
	$zip->addFromString( $root . '/wp-includes/version.php', "<?php\n\$wp_version = '7.2';\n\$wp_db_version = {$db_version};\n\$required_php_version = '7.4';\n" );
	$zip->addFromString( $root . '/wp-includes/sagnis/brand.php', "<?php\nif (!defined('SAGNIS_VERSION')) define('SAGNIS_VERSION', '{$version}');\n" );
	$zip->addFromString( $root . '/wp-includes/sagnis/build-info.php', "<?php\nreturn " . var_export( $bi, true ) . ";\n" );
	foreach ( $extra_files as $rel => $contents ) {
		$zip->addFromString( $root . '/' . ltrim( $rel, '/' ), $contents );
	}
	$zip->close();
	$bytes = (string) file_get_contents( $tmp );
	unlink( $tmp );
	return $bytes;
}

/**
 * Test-only simulated Core_Upgrader class: invokes scoped `upgrader_pre_download`,
 * extracts the verified local ZIP, validates structure, and applies only core dirs.
 */
class T6D_Simulated_Core_Upgrader {
	public $skin;
	public static $last_result_mode = '';
	public static $fail_code = '';
	public $sagnis_working_dir = null;

	public function __construct( $skin = null ) { $this->skin = $skin; }

	public function upgrade( $current, $args = array() ) {
		++$GLOBALS['spy_upgrader']['upgrade_calls'];
		$reply = apply_filters( 'upgrader_pre_download', false, $current->packages->full, $this, array() );
		$GLOBALS['spy_upgrader']['last_pre_download_reply'] = $reply;
		if ( is_wp_error( $reply ) ) { return $reply; }
		if ( ! is_string( $reply ) || ! is_file( $reply ) ) { return new WP_Error( 'no_package', 'No local package' ); }
		if ( '' !== self::$fail_code ) { return new WP_Error( self::$fail_code, 'Simulated upgrader refusal' ); }

		$work = sys_get_temp_dir() . '/t6d-unpack-' . bin2hex( random_bytes( 6 ) );
		mkdir( $work, 0700, true );
		$this->sagnis_working_dir = $work;
		$za = new ZipArchive();
		$za->open( $reply );
		$za->extractTo( $work );
		$za->close();

		$src_sel = apply_filters( 'upgrader_source_selection', $work, $work, $this, array() );
		if ( is_wp_error( $src_sel ) ) { sagnis_core_upgrade_remove_dir( $work ); return $src_sel; }

		$manifest = $GLOBALS['sagnis_core_upgrade_manifest'];
		$valid = sagnis_validate_core_package_tree( $work, $manifest );
		if ( is_wp_error( $valid ) ) { sagnis_core_upgrade_remove_dir( $work ); return $valid; }

		$from = $work . '/wordpress/';
		$to   = rtrim( ABSPATH, '/' ) . '/';
		// Mirror core skip rules: never overwrite wp-config.php or wp-content/.
		$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $from, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::SELF_FIRST );
		foreach ( $it as $item ) {
			$rel = substr( $item->getPathname(), strlen( $from ) );
			if ( 'wp-config.php' === $rel || str_starts_with( $rel, 'wp-content' ) || str_starts_with( $rel, 'wp-content/' ) ) { continue; }
			$dest = $to . $rel;
			if ( $item->isDir() ) {
				if ( ! is_dir( $dest ) ) { mkdir( $dest, 0755, true ); }
			} else {
				if ( ! is_dir( dirname( $dest ) ) ) { mkdir( dirname( $dest ), 0755, true ); }
				copy( $item->getPathname(), $dest );
			}
		}
		// Also update sandbox wp-config.php check — intentionally not copied above.
		sagnis_core_upgrade_remove_dir( $work );
		$this->sagnis_working_dir = null;
		return '7.2';
	}
}

add_filter( 'sagnis.core_upgrader_class', static function ( $default ) {
	++$GLOBALS['spy_upgrader']['filter_calls'];
	return 'T6D_Simulated_Core_Upgrader';
} );

function t6d_reset_runner_spy() {
	$GLOBALS['spy_upgrader']['filter_calls'] = 0;
	$GLOBALS['spy_upgrader']['upgrade_calls'] = 0;
	$GLOBALS['spy_upgrader']['last_pre_download_reply'] = null;
}

// =====================================================================
// 1. Module load, options, constants, cron schedule/no-op (22 assertions)
// =====================================================================
t6d_assert( function_exists( 'sagnis_run_signed_core_upgrade' ), 'core-upgrader.php loaded via core-updates.php require_once' );
t6d_assert( function_exists( 'sagnis_resolve_signed_upgrade_target' ) && function_exists( 'sagnis_stage_verified_package' ), 'runner helpers loaded' );
t6d_assert( false === get_option( 'sagnis_auto_core_updates', false ), 'auto-update option default false' );
t6d_assert( false === sagnis_auto_core_updates_enabled(), 'auto-update resolves disabled by default' );
t6d_assert( ! array_key_exists( 'sagnis_auto_core_updates', $GLOBALS['options'] ), 'reading auto-update default does not write option' );

sagnis_set_auto_core_updates( true );
t6d_assert( true === sagnis_auto_core_updates_enabled() && true === get_option( 'sagnis_auto_core_updates' ), 'toggle enables option' );
t6d_assert( false === $GLOBALS['autoload_log']['sagnis_auto_core_updates'], 'auto-update option stored non-autoloaded' );
t6d_assert( is_int( wp_next_scheduled( 'sagnis_signed_core_update' ) ), 'enabling schedules custom cron hook' );
t6d_assert( 'twicedaily' === ( $GLOBALS['schedule_recurrences']['sagnis_signed_core_update'] ?? '' ), 'scheduled recurrence is twicedaily' );

sagnis_set_auto_core_updates( false );
t6d_assert( false === wp_next_scheduled( 'sagnis_signed_core_update' ), 'disabling clears scheduled cron event' );
t6d_assert( false === sagnis_auto_core_updates_enabled(), 'option false resolves disabled' );

// WordPress real wp_options scalar round-trip returns string '1' / '' / '0'.
foreach ( array( array( '1', true ), array( '', false ), array( '0', false ), array( 'yes', false ), array( 1, true ) ) as $case ) {
	$GLOBALS['options']['sagnis_auto_core_updates'] = $case[0];
	t6d_assert( $case[1] === sagnis_auto_core_updates_enabled(), 'auto-update boolean option DB round-trip value ' . json_encode( $case[0] ) . ' resolves ' . ( $case[1] ? 'true' : 'false' ) );
}
$GLOBALS['options']['sagnis_auto_core_updates'] = false;

$GLOBALS['http_calls'] = array();
$cron_off = sagnis_core_upgrade_handle_signed_update_cron();
$GLOBALS['t6d_last_debug'] = $cron_off;
t6d_assert( true === $cron_off['skipped'] && 'disabled' === $cron_off['reason'], 'cron no-op when disabled returns skipped' );
t6d_assert( 0 === count( $GLOBALS['http_calls'] ), 'disabled cron performs zero HTTP requests' );
t6d_assert( false === get_option( 'sagnis_auto_core_update_last_result', false ), 'disabled cron does not write last-result option' );

// Source must never require native extension specifically.
$core_upgrader_src = (string) file_get_contents( $repo_root . '/src/wp-includes/sagnis/core-upgrader.php' );
t6d_assert( false === strpos( $core_upgrader_src, "extension_loaded( 'sodium' )" ) && false === strpos( $core_upgrader_src, "extension_loaded('sodium')" ), 'native apply never requires native sodium extension (polyfill compatible)' );
t6d_assert( false === strpos( $core_upgrader_src, '$_REQUEST' ) && false === strpos( $core_upgrader_src, "\$_GET['package']" ) && false === strpos( $core_upgrader_src, "\$_POST['package']" ), 'runner module never reads untrusted package request parameters' );

// Constant overrides tested in child processes (clean constants scope).
$const_cases = array(
	array( 'define("SAGNIS_AUTO_CORE_UPDATES", true);', false, true ),
	array( 'define("SAGNIS_AUTO_CORE_UPDATES", false);', true, false ),
	array( 'define("SAGNIS_AUTO_CORE_UPDATES", "yes");', true, true ),
	array( 'define("SAGNIS_AUTO_CORE_UPDATES", "no");', false, false ),
);
foreach ( $const_cases as $idx => $case ) {
	list( $const_def, $opt_val, $expected_bool ) = $case;
	$runner = tempnam( sys_get_temp_dir(), 't6drun' ) . '.php';
	$opt_php = $opt_val ? 'true' : 'false';
	$body = <<<PHP
<?php
define("ABSPATH", "/tmp/");
define("WPINC", "wp-includes");
\$GLOBALS["opt"] = {$opt_php};
function add_action(...\$a){}
function add_filter(...\$a){}
function apply_filters(\$t, \$v, ...\$r){ return \$v; }
function get_option(\$k, \$d = false){ return \$GLOBALS["opt"]; }
function update_option(\$k, \$v, \$a = null){ \$GLOBALS["opt"] = \$v; return true; }
function is_wp_error(\$x){ return false; }
function wp_next_scheduled(\$h){ return false; }
class WP_Error { public function __construct(\$c = "", \$m = ""){} }
{$const_def}
require '{$repo_root}/src/wp-includes/sagnis/core-upgrader.php';
echo sagnis_auto_core_updates_enabled() ? 'yes' : 'no';
PHP;
	file_put_contents( $runner, $body );
	$out = trim( (string) shell_exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $runner ) . ' 2>&1' ) );
	t6d_assert( ( $expected_bool ? 'yes' : 'no' ) === $out, "SAGNIS_AUTO_CORE_UPDATES constant override case {$idx}: expected " . ( $expected_bool ? 'yes' : 'no' ) . " got {$out}" );
	unlink( $runner );
}

// =====================================================================
// 2. Sodium unavailable simulation seam fails closed before network (4)
// =====================================================================
add_filter( 'sagnis.core_upgrade_sodium_available', static function () { return false; } );
$GLOBALS['http_calls'] = array();
t6d_reset_runner_spy();
$sod_fail = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.1', 'build_id' => '20261223120000' ) );
$GLOBALS['t6d_last_debug'] = $sod_fail;
t6d_assert( false === $sod_fail['success'] && 'sagnis_update_sodium_missing' === $sod_fail['code'], 'unavailable Sodium/polyfill refuses with sagnis_update_sodium_missing' );
t6d_assert( false !== stripos( $sod_fail['message'], 'signature' ), 'sodium failure message explains signature verification cleanly' );
t6d_assert( 0 === count( $GLOBALS['http_calls'] ), 'sodium-unavailable refusal happens before any HTTP download or manifest fetch' );
t6d_assert( 0 === $GLOBALS['spy_upgrader']['filter_calls'] && 0 === $GLOBALS['spy_upgrader']['upgrade_calls'], 'sodium-unavailable refusal never invokes Core_Upgrader' );
remove_all_filters( 'sagnis.core_upgrade_sodium_available' );

// =====================================================================
// 3. Admin handler capability, nonce, and POST-only rollback guards (24)
// =====================================================================
$nonce_upgrade = wp_create_nonce( 'sagnis-core-upgrade' );
$nonce_roll    = wp_create_nonce( 'sagnis-core-rollback' );
$nonce_auto    = wp_create_nonce( 'sagnis-auto-core-updates' );

t6d_assert( null === sagnis_core_upgrade_maybe_handle_request( false ), 'other update-core actions ignored by Sagnis handler' );

$_GET = array( 'action' => 'do-sagnis-core-upgrade', 'version' => '1.0.1', 'build_id' => '20261223120000' );
$GLOBALS['http_calls'] = array(); t6d_reset_runner_spy();
$r_missing_nonce = sagnis_core_upgrade_maybe_handle_request( false );
t6d_assert( false === $r_missing_nonce['success'] && 'sagnis_bad_nonce' === $r_missing_nonce['code'], 'missing nonce on do-sagnis-core-upgrade refused' );
t6d_assert( 0 === count( $GLOBALS['http_calls'] ) && 0 === $GLOBALS['spy_upgrader']['filter_calls'], 'missing nonce triggers zero HTTP and zero runner calls' );

$_GET['_wpnonce'] = wp_create_nonce( 'wrong-action' );
$r_wrong_nonce = sagnis_core_upgrade_maybe_handle_request( false );
t6d_assert( 'sagnis_bad_nonce' === $r_wrong_nonce['code'] && 0 === count( $GLOBALS['http_calls'] ), 'wrong-action nonce refused with zero HTTP' );

$_GET['_wpnonce'] = $nonce_upgrade;
$GLOBALS['caps']['update_core'] = false;
$r_cap = sagnis_core_upgrade_maybe_handle_request( false );
t6d_assert( false === $r_cap['success'] && 'sagnis_update_forbidden' === $r_cap['code'], 'wrong capability with valid nonce refused' );
t6d_assert( 0 === count( $GLOBALS['http_calls'] ) && 0 === $GLOBALS['spy_upgrader']['filter_calls'], 'wrong capability triggers zero HTTP and runner calls' );
$GLOBALS['caps']['update_core'] = true;

$_GET['version'] = '1.0.0-alpha.1'; // prerelease suffix invalid for base version
$r_bad_ver = sagnis_core_upgrade_maybe_handle_request( false );
t6d_assert( 'sagnis_invalid_target_version' === $r_bad_ver['code'] && 0 === count( $GLOBALS['http_calls'] ), 'non-base version string rejected' );
$_GET['version'] = '1.0.1'; $_GET['build_id'] = '123';
$r_bad_bid = sagnis_core_upgrade_maybe_handle_request( false );
t6d_assert( 'sagnis_invalid_target_version' === $r_bad_bid['code'], 'non-14-digit build_id rejected' );

// Rollback POST guards.
$_SERVER['REQUEST_METHOD'] = 'GET';
$_POST = array( 'action' => 'sagnis_rollback_core', 'artifact_version' => '1.0.0-build.20261223120000', 'sagnis_rollback_nonce' => $nonce_roll );
$GLOBALS['http_calls'] = array(); t6d_reset_runner_spy();
$r_get_roll = sagnis_core_upgrade_handle_rollback_post( false );
t6d_assert( false === $r_get_roll['success'] && 'sagnis_invalid_request_method' === $r_get_roll['code'], 'GET rollback rejected (POST-only enforced)' );
t6d_assert( 0 === count( $GLOBALS['http_calls'] ) && 0 === $GLOBALS['spy_upgrader']['filter_calls'], 'GET rollback touches zero network/runner' );

$_SERVER['REQUEST_METHOD'] = 'POST';
$_POST['sagnis_rollback_nonce'] = 'bad-nonce';
$r_bad_roll_nonce = sagnis_core_upgrade_handle_rollback_post( false );
t6d_assert( 'sagnis_bad_nonce' === $r_bad_roll_nonce['code'] && 0 === count( $GLOBALS['http_calls'] ), 'rollback bad nonce refused before fetch' );

$_POST['sagnis_rollback_nonce'] = $nonce_roll;
$GLOBALS['caps']['update_core'] = false;
$r_roll_cap = sagnis_core_upgrade_handle_rollback_post( false );
t6d_assert( 'sagnis_update_forbidden' === $r_roll_cap['code'] && 0 === count( $GLOBALS['http_calls'] ), 'rollback requires update_core capability' );
$GLOBALS['caps']['update_core'] = true;

// Auto-update toggle guards.
$_POST = array( 'action' => 'sagnis_auto_core_updates', 'enabled' => '1' );
$r_auto_non = sagnis_core_update_handle_auto_updates_post( false );
t6d_assert( 'sagnis_bad_nonce' === $r_auto_non['code'] && false === get_option( 'sagnis_auto_core_updates', false ), 'auto-update toggle without nonce refused' );
$_POST['sagnis_auto_updates_nonce'] = $nonce_auto;
$r_auto_ok = sagnis_core_update_handle_auto_updates_post( false );
t6d_assert( true === $r_auto_ok['success'] && true === sagnis_auto_core_updates_enabled() && false !== wp_next_scheduled( 'sagnis_signed_core_update' ), 'valid nonce POST enables auto-updates and schedules cron' );
$_POST = array( 'action' => 'sagnis_auto_core_updates', 'sagnis_auto_updates_nonce' => $nonce_auto );
$r_auto_off = sagnis_core_update_handle_auto_updates_post( false );
t6d_assert( true === $r_auto_off['success'] && false === sagnis_auto_core_updates_enabled() && false === wp_next_scheduled( 'sagnis_signed_core_update' ), 'valid POST without checkbox disables auto-updates and clears cron' );

// Clean up shared test globals.
$_GET = array(); $_POST = array(); $_SERVER['REQUEST_METHOD'] = 'GET';

// =====================================================================
// 4. Forward resolution from verified signed state & attacker params ignored (30+)
// =====================================================================
update_option( 'db_version', 64486, false );
update_option( 'sagnis_update_channel', 'alpha', false );
$base_zip = t6d_build_zip( '1.0.0', '20261223120000', 64486 );
$m_a2 = t6d_manifest( '1.0.0', '20261223120000', array( 'size' => strlen( $base_zip ), 'sha256' => hash( 'sha256', $base_zip ) ) );
$p_a2 = t6d_pointer( $m_a2, 'alpha', 500 );
t6d_serve_channel( $m_a2, $p_a2, $base_zip );

$resolved_a2 = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'forward', 'version' => '1.0.0', 'build_id' => '20261223120000' ) );
$GLOBALS['t6d_last_debug'] = $resolved_a2;
t6d_assert( is_array( $resolved_a2 ) && 'forward' === $resolved_a2['mode'] && '20261223120000' === $resolved_a2['manifest']['build_id'], 'same base newer Build ID forward target resolves from fresh verified signed state' );
t6d_assert( (int) get_option( 'sagnis_last_seq_alpha', 0 ) === (int) $p_a2['sequence'], 'last-seen sequence persisted from verified pointer' );

// Warm cache + fresh force refresh: plant a different cached transient; resolver must still fetch fresh HTTP.
$GLOBALS['http_calls'] = array();
$GLOBALS['site_transients'][ sagnis_release_cache_key( 'alpha' ) ] = array( 'ok' => false, 'channel' => 'alpha', 'checked_at' => time() );
$r_fresh = sagnis_run_signed_core_upgrade(
	array(
		'mode' => 'forward', 'version' => '1.0.0', 'build_id' => '20261223120000',
		'package' => 'https://evil.invalid/p.zip', 'package_url' => 'https://evil.invalid/p2.zip', 'url' => 'https://evil.invalid/u.zip',
		'sha256' => str_repeat( 'f', 64 ), 'manifest_url' => 'https://evil.invalid/m.json',
	)
);
$GLOBALS['t6d_last_debug'] = $r_fresh;
t6d_assert( true === $r_fresh['success'] && 'ok' === $r_fresh['code'], 'same-base newer Build ID native apply succeeds via signed package only' );
t6d_assert( '1.0.0' === $r_fresh['version'] && '20261223120000' === $r_fresh['build_id'] && '1.0.0-build.20261223120000' === $r_fresh['artifact_version'], 'runner result reports exact target base, build_id, and artifact_version' );
$evil_called = false; $pkg_urls = array();
foreach ( $GLOBALS['http_calls'] as $c ) {
	if ( false !== strpos( $c['url'], 'evil.invalid' ) ) { $evil_called = true; }
	if ( str_ends_with( $c['url'], '.zip' ) ) { $pkg_urls[] = $c; }
}
t6d_assert( ! $evil_called, 'attacker-supplied package/url/manifest_url params never requested over HTTP' );
t6d_assert( 1 === count( $pkg_urls ) && $pkg_urls[0]['url'] === $m_a2['package_url'], 'exactly one ZIP download to signed manifest package_url' );
t6d_assert( true === ( $pkg_urls[0]['args']['stream'] ?? false ) && 120 === (int) $pkg_urls[0]['args']['timeout'] && true === $pkg_urls[0]['args']['reject_unsafe_urls'] && false === strpos( json_encode( $pkg_urls[0]['args']['headers'] ?? array() ), 'http' ), 'package download uses streaming, bounded timeout, reject_unsafe_urls, and non-URL User-Agent' );

$installed_rec = get_option( 'sagnis_installed_build', array() );
t6d_assert( is_array( $installed_rec ) && '20261223120000' === $installed_rec['build_id'] && false === $GLOBALS['autoload_log']['sagnis_installed_build'], 'sagnis_installed_build recorded non-autoloaded with exact target build' );
t6d_assert( 'alpha' === ( $installed_rec['channel_origin'] ?? '' ) && 1 === preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/', (string) $installed_rec['installed_at'] ), 'installed metadata records channel_origin and ISO UTC installed_at' );
t6d_assert( 'WP-CONFIG-MARKER-DO-NOT-TOUCH' === trim( (string) file_get_contents( ABSPATH . 'wp-config.php' ), " \n\t" ) || false !== strpos( (string) file_get_contents( ABSPATH . 'wp-config.php' ), 'WP-CONFIG-MARKER-DO-NOT-TOUCH' ), 'wp-config.php preserved' );
t6d_assert( 'KEEP-UPLOAD-MARKER' === trim( (string) file_get_contents( ABSPATH . 'wp-content/uploads/keep.txt' ) ) && false !== strpos( (string) file_get_contents( ABSPATH . 'wp-content/sagnis/branding/custom-keep/theme.json' ), 'keep-me-theme' ) && is_file( ABSPATH . 'wp-content/plugins/marker-plugin/plugin.php' ), 'uploads, custom branding folders, and plugins preserved' );

// Version mismatch / build mismatch / same build / older build refusals.
$mismatch_cases = array(
	array( array( 'mode' => 'forward', 'version' => '1.0.1', 'build_id' => '20261223120000' ), 'sagnis_upgrade_target_mismatch' ),
	array( array( 'mode' => 'forward', 'version' => '1.0.0', 'build_id' => '20261223129999' ), 'sagnis_upgrade_target_mismatch' ),
	array( array( 'mode' => 'forward', 'version' => '1.0.0', 'build_id' => '20261223090000' ), 'sagnis_upgrade_target_mismatch' ), // pointer only offers target A2; same build request != pointer target
);
foreach ( $mismatch_cases as $mc ) {
	$GLOBALS['http_calls'] = array(); t6d_reset_runner_spy();
	$res = sagnis_run_signed_core_upgrade( $mc[0] );
$GLOBALS['t6d_last_debug'] = $res;
	t6d_assert( false === $res['success'] && $mc[1] === $res['code'], 'mismatched requested version/build refused: ' . json_encode( $mc[0] ) );
	t6d_assert( 0 === count_package_http_calls() && 0 === $GLOBALS['spy_upgrader']['upgrade_calls'], 'mismatch refusal downloads zero ZIP packages and invokes zero upgrader runs' );
}

// Same base, older Build ID signed pointer target vs newer installed build:
$m_old_build = t6d_manifest( '1.0.0', '20261223080000', array( 'size' => strlen( $base_zip ), 'sha256' => hash( 'sha256', $base_zip ) ) );
$p_old_build = t6d_pointer( $m_old_build, 'alpha', t6d_next_seq() );
t6d_serve_channel( $m_old_build, $p_old_build, $base_zip );
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $res_old_b = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.0', 'build_id' => '20261223080000' ) );
$GLOBALS['t6d_last_debug'] = $res_old_b;
t6d_assert( false === $res_old_b['success'] && 'sagnis_target_not_newer' === $res_old_b['code'], 'older Build ID forward target refused (explicit forward never downgrades build)' );

// Target identical to installed build (when installed build_id equals target):
$m_same = t6d_manifest( '1.0.1', '20261223120000', array( 'size' => strlen( $base_zip ), 'sha256' => hash( 'sha256', $base_zip ) ) );
$p_same = t6d_pointer( $m_same, 'alpha', t6d_next_seq() );
t6d_serve_channel( $m_same, $p_same, $base_zip );
$ctx_same = array( 'installed_meta' => array( 'version' => '1.0.1', 'build_id' => '20261223120000', 'artifact_version' => '1.0.1-build.20261223120000', 'php_version' => PHP_VERSION ) );
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $res_same = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.1', 'build_id' => '20261223120000' ), $ctx_same );
$GLOBALS['t6d_last_debug'] = $res_same;
t6d_assert( false === $res_same['success'] && 'sagnis_target_not_newer' === $res_same['code'], 'forward target equal to current version and Build ID refused' );

// Yanked candidate refused.
$m_yank = t6d_manifest( '1.0.2', '20261223130000', array( 'size' => strlen( $base_zip ), 'sha256' => hash( 'sha256', $base_zip ) ) );
$p_yank = t6d_pointer( $m_yank, 'alpha', t6d_next_seq(), array( 'yanked_builds' => array( $m_yank['artifact_version'] ) ) );
t6d_serve_channel( $m_yank, $p_yank, $base_zip );
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $res_yank = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.2', 'build_id' => '20261223130000' ) );
$GLOBALS['t6d_last_debug'] = $res_yank;
t6d_assert( false === $res_yank['success'] && 'sagnis_target_policy_blocked' === $res_yank['code'] && 0 === count_package_http_calls(), 'yanked candidate refused before ZIP download' );

// minimum_safe_sequence > sequence and minimum_safe_version above candidate refused.
$seq_ms_val = t6d_next_seq();
$p_min_seq = t6d_pointer( $m_a2, 'alpha', $seq_ms_val, array( 'minimum_safe_sequence' => $seq_ms_val + 500 ) );
t6d_serve_channel( $m_a2, $p_min_seq, $base_zip );
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $res_msq = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.0', 'build_id' => '20261223120000' ) );
$GLOBALS['t6d_last_debug'] = $res_msq;
t6d_assert( false === $res_msq['success'] && 'sagnis_target_policy_blocked' === $res_msq['code'], 'minimum_safe_sequence policy refusal enforced' );

$p_min_ver = t6d_pointer( $m_a2, 'alpha', t6d_next_seq(), array( 'minimum_safe_version' => '2.0.0' ) );
t6d_serve_channel( $m_a2, $p_min_ver, $base_zip );
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $res_mv = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.0', 'build_id' => '20261223120000' ) );
$GLOBALS['t6d_last_debug'] = $res_mv;
t6d_assert( false === $res_mv['success'] && 'sagnis_target_policy_blocked' === $res_mv['code'], 'minimum_safe_version policy refusal enforced' );

// PHP too low refused.
$m_php99 = t6d_manifest( '1.0.3', '20261223140000', array( 'requires_php' => '99.0', 'size' => strlen( $base_zip ), 'sha256' => hash( 'sha256', $base_zip ) ) );
$p_php99 = t6d_pointer( $m_php99, 'alpha', t6d_next_seq() );
t6d_serve_channel( $m_php99, $p_php99, $base_zip );
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $res_php = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.3', 'build_id' => '20261223140000' ) );
$GLOBALS['t6d_last_debug'] = $res_php;
t6d_assert( false === $res_php['success'] && 'sagnis_php_requirement_failed' === $res_php['code'] && 0 === count_package_http_calls(), 'requires_php incompatible candidate refused before download' );

// Cross-channel pointer on alpha URL and bad signature refused without clearing last-seq option.
$m_beta = t6d_manifest( '1.1.0', '20261223150000' );
$p_beta = t6d_pointer( $m_beta, 'beta', t6d_next_seq() );
$last_seq_before = get_option( 'sagnis_last_seq_alpha' );
$GLOBALS['http_handler'] = static function ( $url ) use ( $p_beta, $m_beta ) {
	if ( false !== strpos( $url, 'alpha.json' ) || false !== strpos( $url, 'alpha-latest.json' ) ) { return http_json_response( t6d_sign( $p_beta ) ); }
	return http_raw_response( '{}', 404 );
};
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $res_cross = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.1.0', 'build_id' => '20261223150000' ) );
$GLOBALS['t6d_last_debug'] = $res_cross;
t6d_assert( false === $res_cross['success'] && 'sagnis_update_status_unverified' === $res_cross['code'] && 0 === count_package_http_calls(), 'cross-channel signed Beta pointer never offered on Alpha channel' );
t6d_assert( get_option( 'sagnis_last_seq_alpha' ) === $last_seq_before, 'rejected cross-channel pointer does not corrupt last-seen sequence' );

$GLOBALS['http_handler'] = static function ( $url ) use ( $m_a2 ) {
	$env = t6d_sign( $m_a2 );
	$env['signature'] = str_repeat( 'A', 88 ); // tampered signature
	if ( false !== strpos( $url, 'alpha' ) && false !== strpos( $url, 'channels' ) ) {
		// Serve malformed signature pointer too.
		return http_json_response( $env );
	}
	return http_json_response( $env );
};
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $res_badsig = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.0', 'build_id' => '20261223120000' ) );
$GLOBALS['t6d_last_debug'] = $res_badsig;
t6d_assert( false === $res_badsig['success'] && 'sagnis_update_status_unverified' === $res_badsig['code'] && 0 === count_package_http_calls(), 'invalid signature on signed feed fails closed without ZIP download' );

// Replay sequence lower than last seen refused by client.
$p_low_seq = t6d_pointer( $m_a2, 'alpha', max( 1, (int) $last_seq_before - 50 ) );
t6d_serve_channel( $m_a2, $p_low_seq, $base_zip );
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $res_replay = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.0', 'build_id' => '20261223120000' ) );
$GLOBALS['t6d_last_debug'] = $res_replay;
t6d_assert( false === $res_replay['success'] && 'sagnis_update_status_unverified' === $res_replay['code'], 'lower sequence replay pointer refused during fresh forward resolution' );

// =====================================================================
// 5. Rollback artifact validation, canonical URLs, DB guard, yanks (32)
// =====================================================================
$bad_artifacts = array( '../1.0.0', '1.0.0/../../evil', 'https://evil.test/x.json', 'https://user:pass@sagnis.org/updates/builds/1.0.0.json', 'user:pass@1.0.0', '1.0.0-build.12345', '1.0.0-build.2026122312000a', '1.0.0 ', '1.0.0-rc.1', '1.0.0?a=1', '1.0.0#frag', '', '1.0.0.json', '1.0.0/build.20261223120000' );
foreach ( $bad_artifacts as $bad ) {
	$GLOBALS['http_calls'] = array();
	$u = sagnis_rollback_manifest_urls( $bad );
	$res = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $bad ) );
$GLOBALS['t6d_last_debug'] = $res;
	t6d_assert( array() === $u && is_wp_error( $res ) && 'sagnis_invalid_artifact_version' === $res->get_error_code() && 0 === count( $GLOBALS['http_calls'] ), 'invalid rollback artifact rejected with zero HTTP: ' . $bad );
}

$urls_rb = sagnis_rollback_manifest_urls( '1.0.0-build.20261223120000' );
t6d_assert( array(
	'https://sagnis.org/updates/builds/1.0.0-build.20261223120000.json',
	'https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/1.0.0-build.20261223120000.json',
) === $urls_rb, 'rollback manifest URLs constructed strictly from canonical website + GitHub update-metadata constants' );

// Restore installed DB and pointer (policy pointer points to a different newer build; rollback target is older build).
$pointer_now = t6d_pointer( t6d_manifest( '1.1.0', '20261223200000' ), 'alpha', t6d_next_seq() );
$m_rb = t6d_manifest( '1.0.0', '20261223120000', array( 'size' => strlen( $base_zip ), 'sha256' => hash( 'sha256', $base_zip ), 'sequence' => 600 ) );
$rb_env_json = json_encode( t6d_sign( $m_rb ), JSON_UNESCAPED_SLASHES );

$serve_rb = static function ( $primary_ok ) use ( $m_rb, $pointer_now, $rb_env_json, $base_zip ) {
	$GLOBALS['http_handler'] = static function ( $url ) use ( $m_rb, $pointer_now, $rb_env_json, $base_zip, $primary_ok ) {
		if ( $url === 'https://sagnis.org/updates/builds/' . $m_rb['artifact_version'] . '.json' ) {
			return $primary_ok ? http_raw_response( $rb_env_json, 200 ) : http_raw_response( 'not found', 404 );
		}
		if ( $url === 'https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/' . $m_rb['artifact_version'] . '.json' ) {
			return http_raw_response( $rb_env_json, 200 );
		}
		if ( false !== strpos( $url, '/updates/channels/alpha.json' ) || false !== strpos( $url, 'alpha-latest.json' ) ) {
			return http_json_response( t6d_sign( $pointer_now ) );
		}
		if ( $url === $m_rb['package_url'] ) {
			return http_raw_response( $base_zip, 200 );
		}
		return http_raw_response( '{}', 404 );
	};
};

update_option( 'db_version', 64486, false );
$serve_rb( true );
$rb_res = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $rb_res;
t6d_assert( is_array( $rb_res ) && 'rollback' === $rb_res['mode'] && $m_rb['artifact_version'] === $rb_res['manifest']['artifact_version'], 'explicit rollback resolves older immutable signed manifest bypassing newer-build check only' );
t6d_assert( count_package_http_calls() === 0, 'rollback resolution performs zero package downloads (metadata phase only)' );

// Fallback to canonical GitHub update-metadata mirror when primary website 404s.
$serve_rb( false );
$GLOBALS['http_calls'] = array();
$rb_mirror = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $rb_mirror;
t6d_assert( is_array( $rb_mirror ) && $m_rb['artifact_version'] === $rb_mirror['manifest']['artifact_version'], 'rollback falls back to canonical GitHub update-metadata mirror' );
$urls_hit = array_map( static fn( $c ) => $c['url'], $GLOBALS['http_calls'] );
t6d_assert( in_array( 'https://sagnis.org/updates/builds/' . $m_rb['artifact_version'] . '.json', $urls_hit, true ) && in_array( 'https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/' . $m_rb['artifact_version'] . '.json', $urls_hit, true ), 'rollback tried primary website URL then exact mirror URL only' );

// Invalid signature rollback manifest refused.
$bad_env = t6d_sign( $m_rb );
$bad_env['payload']['size'] = (int) $m_rb['size'] + 1; // tamper payload after signing
$bad_env['payload']['size'] = (int) $m_rb['size']; // restore field but signature mismatch already from above? Recompute broken:
$bad_env = t6d_sign( $m_rb );
$bad_env['signature'] = base64_encode( str_repeat( "\x00", 64 ) );
$serve_bad_sig_rb = static function ( $url ) use ( $bad_env, $pointer_now ) {
	if ( false !== strpos( $url, '.json' ) && false === strpos( $url, '/channels/' ) ) {
		if ( false === strpos( $url, 'alpha.json' ) && false === strpos( $url, 'alpha-latest.json' ) ) { return http_json_response( $bad_env ); }
	}
	if ( false !== strpos( $url, 'alpha' ) ) { return http_json_response( t6d_sign( $pointer_now ) ); }
	return http_raw_response( '{}', 404 );
};
$GLOBALS['http_handler'] = $serve_bad_sig_rb;
$bad_sig_rb = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $bad_sig_rb;
t6d_assert( is_wp_error( $bad_sig_rb ) && 'sagnis_rollback_manifest_unverified' === $bad_sig_rb->get_error_code(), 'tampered signature rollback manifest refused (no mirror fallback rescue for bad signature)' );

// Mismatched artifact_version inside validly signed manifest refused.
$m_other = t6d_manifest( '1.0.0', '20261223999999', array( 'size' => strlen( $base_zip ), 'sha256' => hash( 'sha256', $base_zip ) ) );
$GLOBALS['http_handler'] = static function ( $url ) use ( $m_other, $pointer_now ) {
	if ( false !== strpos( $url, 'alpha' ) ) { return http_json_response( t6d_sign( $pointer_now ) ); }
	return http_json_response( t6d_sign( $m_other ) );
};
$mismatch_rb = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $mismatch_rb;
t6d_assert( is_wp_error( $mismatch_rb ) && 'sagnis_rollback_manifest_unverified' === $mismatch_rb->get_error_code(), 'signed manifest for a different artifact_version never matches requested rollback artifact' );

// DB schema rollback guard refuses T < C before any download and before runner invocation.
$serve_rb( true );
update_option( 'db_version', 99999, false );
$GLOBALS['http_calls'] = array(); t6d_reset_runner_spy();
$db_guard_res = sagnis_run_signed_core_upgrade( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $db_guard_res;
t6d_assert( false === $db_guard_res['success'] && 'sagnis_db_schema_rollback_blocked' === $db_guard_res['code'], 'DB schema rollback T<C refused with sagnis_db_schema_rollback_blocked' );
t6d_assert( 0 === count_package_http_calls() && 0 === $GLOBALS['spy_upgrader']['filter_calls'] && 0 === $GLOBALS['spy_upgrader']['upgrade_calls'], 'DB guard refuses before any package download or Core_Upgrader invocation' );
t6d_assert( false !== stripos( $db_guard_res['message'], 'database' ) && false !== stripos( $db_guard_res['message'], 'backup' ), 'DB guard message explains non-reversed DB migrations and recommends backup restore' );

// Filter override allows resolution past DB guard.
$override_cb = static function () { return true; };
add_filter( 'sagnis.allow_db_schema_rollback', $override_cb );
$override_res = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $override_res;
t6d_assert( is_array( $override_res ) && 'rollback' === $override_res['mode'], 'sagnis.allow_db_schema_rollback filter can explicitly permit metadata resolution override' );
remove_filter( 'sagnis.allow_db_schema_rollback', $override_cb );
update_option( 'db_version', 64486, false );

// Unavailable yank policy refuses by default unless sagnis.allow_unchecked_rollback_policy filter true.
$GLOBALS['http_handler'] = static function ( $url ) use ( $m_rb, $rb_env_json ) {
	if ( false !== strpos( $url, 'alpha' ) ) { return http_raw_response( 'down', 503 ); }
	return http_raw_response( $rb_env_json, 200 );
};
$unchecked_res = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $unchecked_res;
t6d_assert( is_wp_error( $unchecked_res ) && 'sagnis_rollback_policy_unavailable' === $unchecked_res->get_error_code(), 'rollback refused by default when current yank policy cannot be verified' );
$allow_unchecked_cb = static function () { return true; };
add_filter( 'sagnis.allow_unchecked_rollback_policy', $allow_unchecked_cb );
$unchecked_allowed = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $unchecked_allowed;
t6d_assert( is_array( $unchecked_allowed ), 'explicit sagnis.allow_unchecked_rollback_policy filter allows unchecked policy only when opted in' );
remove_filter( 'sagnis.allow_unchecked_rollback_policy', $allow_unchecked_cb );

// Yanked rollback target refused by default; sagnis.allow_yanked_rollback filter controls.
$p_yank_rb = $pointer_now;
$p_yank_rb['yanked_builds'] = array( $m_rb['artifact_version'] );
t6d_serve_channel( $m_rb, $p_yank_rb, $base_zip );
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $yanked_rb_res = sagnis_run_signed_core_upgrade( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $yanked_rb_res;
t6d_assert( false === $yanked_rb_res['success'] && 'sagnis_rollback_target_yanked' === $yanked_rb_res['code'] && 0 === count_package_http_calls(), 'yanked rollback target refused by default before package download' );
$allow_y_cb = static function () { return true; };
add_filter( 'sagnis.allow_yanked_rollback', $allow_y_cb );
$allow_y_res = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $allow_y_res;
t6d_assert( is_array( $allow_y_res ), 'sagnis.allow_yanked_rollback filter allows yanked rollback override explicitly' );
remove_filter( 'sagnis.allow_yanked_rollback', $allow_y_cb );

// #330 L4: bare-base yank entry yanks pre-stable rollback builds of that base.
$p_bare_yank_rb = $pointer_now;
$p_bare_yank_rb['yanked_builds'] = array( (string) $m_rb['version'] );
t6d_serve_channel( $m_rb, $p_bare_yank_rb, $base_zip );
$bare_yank_rb_res = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $bare_yank_rb_res;
t6d_assert( is_wp_error( $bare_yank_rb_res ) && 'sagnis_rollback_target_yanked' === $bare_yank_rb_res->get_error_code(), 'bare-base yanked_builds entry blocks rollback of pre-stable build' );

// #330 L3: minimum_safe_version enforced on rollback by default with explicit filter override.
$p_min_rb = $pointer_now;
$p_min_rb['yanked_builds'] = array();
$p_min_rb['minimum_safe_version'] = '1.0.1';
t6d_serve_channel( $m_rb, $p_min_rb, $base_zip );
$min_rb_res = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $min_rb_res;
t6d_assert( is_wp_error( $min_rb_res ) && 'sagnis_rollback_target_below_minimum_safe' === $min_rb_res->get_error_code(), 'rollback to build below minimum_safe_version refused by default' );
$allow_min_rb_cb = static function () { return true; };
add_filter( 'sagnis.allow_below_minimum_safe_rollback', $allow_min_rb_cb );
$min_rb_allowed = sagnis_resolve_signed_upgrade_target( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $min_rb_allowed;
t6d_assert( is_array( $min_rb_allowed ) && 'rollback' === $min_rb_allowed['mode'], 'sagnis.allow_below_minimum_safe_rollback filter explicitly overrides floor on rollback' );
remove_filter( 'sagnis.allow_below_minimum_safe_rollback', $allow_min_rb_cb );

// #330 L1/L2: package staging passes limit_response_size and enforces HTTPS-only redirect hops (hooks cleaned up).
if ( ! class_exists( 'WpOrg\\Requests\\Exception' ) ) { require_once dirname( __DIR__, 2 ) . '/src/wp-includes/Requests/src/Exception.php'; }
$serve_stg = static function ( $url ) use ( $m_rb, $base_zip ) {
	if ( $url === $m_rb['package_url'] ) {
		return http_raw_response( $base_zip, 200 );
	}
	return http_raw_response( '{}', 404 );
};
$GLOBALS['http_handler'] = $serve_stg;
$GLOBALS['http_calls'] = array();
$stg_ok = sagnis_stage_verified_package( $m_rb );
$GLOBALS['t6d_last_debug'] = $stg_ok;
t6d_assert( is_array( $stg_ok ) && isset( $stg_ok['dir'] ), 'staging fixture package downloads cleanly for size-cap check' );
if ( is_array( $stg_ok ) && isset( $stg_ok['dir'] ) ) { sagnis_core_upgrade_remove_dir( $stg_ok['dir'] ); }
$pkg_http_args = array();
foreach ( $GLOBALS['http_calls'] as $c ) { if ( str_ends_with( $c['url'], '.zip' ) ) { $pkg_http_args = $c['args']; } }
t6d_assert( (int) ( $pkg_http_args['limit_response_size'] ?? 0 ) === (int) $m_rb['size'] + 1, 'package streaming request passes limit_response_size of signed size + 1' );

$redirect_test_state = array( 'https_blocked' => false, 'hook_present_during' => false );
$GLOBALS['http_handler'] = static function ( $url, $args ) use ( &$redirect_test_state ) {
	if ( str_ends_with( $url, '.zip' ) ) {
		$cbs = $GLOBALS['actions']['requests-before_redirect'] ?? array();
		$redirect_test_state['hook_present_during'] = count( $cbs ) > 0;
		try {
			foreach ( $cbs as $h ) { call_user_func( $h['cb'], 'http://github.com/insecure-download.zip' ); }
		} catch ( WpOrg\Requests\Exception $e ) {
			$redirect_test_state['https_blocked'] = true;
		}
	}
	return http_raw_response( '{}', 404 );
};
$GLOBALS['http_calls'] = array();
$stg_redir = sagnis_stage_verified_package( $m_rb );
t6d_assert( is_wp_error( $stg_redir ) && $redirect_test_state['hook_present_during'] && $redirect_test_state['https_blocked'], 'package redirect guard blocks HTTP downgrade hop and fails download safely' );
t6d_assert( empty( $GLOBALS['actions']['requests-before_redirect'] ), 'package redirect guard hook removed in finally after staging attempt' );

// Rollback DB == current succeeds and never calls wp_upgrade downgrade when T_db == C.
update_option( 'db_version', 64486, false );
$GLOBALS['wp_upgrade_calls'] = 0;
$serve_rb( true );
t6d_reset_runner_spy();
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $rb_apply = sagnis_run_signed_core_upgrade( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $rb_apply;
t6d_assert( true === $rb_apply['success'] && $rb_apply['build_id'] === $m_rb['build_id'], 'explicit rollback to same-DB verified build applies cleanly' );
t6d_assert( 0 === $GLOBALS['wp_upgrade_calls'] && 64486 === (int) get_option( 'db_version' ), 'rollback with T_db == C never invokes DB schema migration' );

// Explicit reinstall of current build via rollback path works.
$curr_artifact = '1.0.0-build.20261223120000';
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $reinstall_res = sagnis_run_signed_core_upgrade( array( 'mode' => 'rollback', 'artifact_version' => $curr_artifact ) );
$GLOBALS['t6d_last_debug'] = $reinstall_res;
t6d_assert( true === $reinstall_res['success'] && '1.0.0-build.20261223120000' === $reinstall_res['artifact_version'], 'explicit reinstall of same current build supported via rollback/reinstall path' );

// =====================================================================
// 6. Staging size/hash mismatch before Core_Upgrader, structure, swap defense (26)
// =====================================================================
$s_tmp_dir = sys_get_temp_dir() . '/t6d-hash-test-' . bin2hex( random_bytes( 4 ) );
mkdir( $s_tmp_dir, 0700, true );
$s_file = $s_tmp_dir . '/p.zip';
file_put_contents( $s_file, $base_zip );
$ok_hash = sagnis_verify_staged_package( $s_file, $m_rb );
t6d_assert( true === $ok_hash, 'exact staged package passes size and hash_equals verification' );
file_put_contents( $s_file, substr( $base_zip, 0, -5 ) );
$sz_err = sagnis_verify_staged_package( $s_file, $m_rb );
t6d_assert( is_wp_error( $sz_err ) && 'sagnis_package_size_mismatch' === $sz_err->get_error_code(), 'byte size mismatch rejected with sagnis_package_size_mismatch' );

$tampered_zip = $base_zip;
$tampered_zip[10] = $tampered_zip[10] === 'a' ? 'b' : 'a'; // same length, changed byte
file_put_contents( $s_file, $tampered_zip );
$hash_err = sagnis_verify_staged_package( $s_file, $m_rb );
t6d_assert( is_wp_error( $hash_err ) && 'sagnis_package_hash_mismatch' === $hash_err->get_error_code(), 'same-size tampered bytes rejected by constant-time hash_equals' );

// Runner aborts on hash mismatch and size mismatch BEFORE Core_Upgrader.
$m_tamper_manifest = t6d_manifest( '1.0.5', '20261223160000', array( 'size' => strlen( $base_zip ), 'sha256' => hash( 'sha256', $base_zip ) ) );
$p_tamper_ptr = t6d_pointer( $m_tamper_manifest, 'alpha', t6d_next_seq() );
t6d_serve_channel( $m_tamper_manifest, $p_tamper_ptr, $tampered_zip );
$staging_before = count_staging_dirs();
$GLOBALS['http_calls'] = array(); t6d_reset_runner_spy();
$run_tamper = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.5', 'build_id' => '20261223160000' ) );
$GLOBALS['t6d_last_debug'] = $run_tamper;
t6d_assert( false === $run_tamper['success'] && 'sagnis_package_hash_mismatch' === $run_tamper['code'], 'runner aborts on tampered ZIP hash mismatch' );
t6d_assert( 0 === $GLOBALS['spy_upgrader']['filter_calls'] && 0 === $GLOBALS['spy_upgrader']['upgrade_calls'], 'Core_Upgrader is never instantiated/invoked on hash mismatch' );
t6d_assert( $staging_before === count_staging_dirs(), 'staging temp directory cleaned up on hash mismatch failure' );

$truncated = substr( $base_zip, 0, -100 );
t6d_serve_channel( $m_tamper_manifest, $p_tamper_ptr, $truncated );
t6d_reset_runner_spy();
$run_trunc = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.5', 'build_id' => '20261223160000' ) );
$GLOBALS['t6d_last_debug'] = $run_trunc;
t6d_assert( false === $run_trunc['success'] && 'sagnis_package_size_mismatch' === $run_trunc['code'] && 0 === $GLOBALS['spy_upgrader']['filter_calls'], 'runner aborts on size mismatch before Core_Upgrader invocation' );
t6d_assert( $staging_before === count_staging_dirs(), 'staging temp directory cleaned up on size mismatch failure' );

// Structure checks on unpacked dirs.
$struct_dir = sys_get_temp_dir() . '/t6d-struct-' . bin2hex( random_bytes( 4 ) );
mkdir( $struct_dir, 0700, true );
$good_zip_bytes = t6d_build_zip( '1.0.6', '20261223170000', 64486 );
$m_struct = t6d_manifest( '1.0.6', '20261223170000', array( 'size' => strlen( $good_zip_bytes ), 'sha256' => hash( 'sha256', $good_zip_bytes ) ) );

// Plugin-shaped archive missing wordpress/ root.
$plugin_zip = t6d_build_zip( '1.0.6', '20261223170000', 64486, array(), 'my-plugin' );
$plugin_zip_path = $struct_dir . '/plugin.zip'; file_put_contents( $plugin_zip_path, $plugin_zip );
$za = new ZipArchive(); $za->open( $plugin_zip_path ); $za->extractTo( $struct_dir . '/plugin-extract' ); $za->close();
$plugin_check = sagnis_validate_core_package_tree( $struct_dir . '/plugin-extract', $m_struct );
t6d_assert( is_wp_error( $plugin_check ) && 'sagnis_invalid_package_structure' === $plugin_check->get_error_code(), 'plugin-shaped archive (no wordpress/ root) refused' );

// Missing wp-includes/sagnis dir.
$no_sagnis_zip = t6d_build_zip( '1.0.6', '20261223170000', 64486 );
// Build manually stripped of sagnis metadata:
$za = new ZipArchive(); $za->open( $struct_dir . '/strip.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE );
$za->addFromString( 'wordpress/readme.html', 'x' );
$za->addFromString( 'wordpress/wp-includes/version.php', "<?php \$wp_db_version = 64486;\n" );
$za->addFromString( 'wordpress/wp-admin/index.php', 'x' );
$za->close();
$za->open( $struct_dir . '/strip.zip' ); $za->extractTo( $struct_dir . '/strip-extract' ); $za->close();
$strip_check = sagnis_validate_core_package_tree( $struct_dir . '/strip-extract', $m_struct );
t6d_assert( is_wp_error( $strip_check ), 'archive missing Sagnis dirs and metadata refused' );

// Build-info mismatch refused.
$mismatched_build_zip = t6d_build_zip( '1.0.6', '20261223170000', 64486, array( 'wp-includes/sagnis/build-info.php' => "<?php\nreturn " . var_export( array( 'version' => '1.0.6', 'build_id' => '20990101000000', 'artifact_version' => '1.0.6-build.20990101000000' ), true ) . ";\n" ) );
$za = new ZipArchive(); $za->open( $struct_dir . '/mism.zip', ZipArchive::CREATE | ZipArchive::OVERWRITE );
$za->addFromString( 'placeholder', 'x' ); $za->close(); unlink( $struct_dir . '/mism.zip' );
file_put_contents( $struct_dir . '/mismatched.zip', $mismatched_build_zip );
$za->open( $struct_dir . '/mismatched.zip' ); $za->extractTo( $struct_dir . '/mism-extract' ); $za->close();
$mism_check = sagnis_validate_core_package_tree( $struct_dir . '/mism-extract', $m_struct );
t6d_assert( is_wp_error( $mism_check ) && 'sagnis_package_build_info_mismatch' === $mism_check->get_error_code(), 'build-info build_id/artifact mismatch with signed manifest refused' );

// Also via runner + spy upgrader: valid-signed manifest but structurally mismatched ZIP aborts cleanly and cleans unpacked dir.
$m_struct_bad = t6d_manifest( '1.0.7', '20261223171000', array( 'size' => strlen( $mismatched_build_zip ), 'sha256' => hash( 'sha256', $mismatched_build_zip ) ) );
// mismatched_build_zip is for 1.0.6 so hash/size match package bytes served, but manifest is 1.0.7 -> structure check catches mismatch before copying.
$p_struct_bad = t6d_pointer( $m_struct_bad, 'alpha', t6d_next_seq() );
$plugin_only_zip = t6d_build_zip( '1.0.7', '20261223171000', 64486, array(), 'plugin-root' );
$m_struct_bad2 = t6d_manifest( '1.0.7', '20261223171000', array( 'size' => strlen( $plugin_only_zip ), 'sha256' => hash( 'sha256', $plugin_only_zip ) ) );
$p_struct_bad2 = t6d_pointer( $m_struct_bad2, 'alpha', t6d_next_seq() );
t6d_serve_channel( $m_struct_bad2, $p_struct_bad2, $plugin_only_zip );
$before_ver_file = (string) file_get_contents( ABSPATH . 'wp-includes/version.php' );
$run_bad_struct = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.7', 'build_id' => '20261223171000' ) );
$GLOBALS['t6d_last_debug'] = $run_bad_struct;
t6d_assert( false === $run_bad_struct['success'] && 'sagnis_core_upgrader_failed' === $run_bad_struct['code'], 'plugin-shaped package rejected by runner through upgrader' );
t6d_assert( $before_ver_file === (string) file_get_contents( ABSPATH . 'wp-includes/version.php' ), 'site files unchanged when structure validation fails' );

// Package-swap defense filter behavior.
$hostile_cb = static function ( $reply ) { return '/tmp/attacker-swapped.zip'; };
// Active globals manually to unit-test pre_download filter directly.
$staging_test_zip = $s_tmp_dir . '/staging-exact.zip';
file_put_contents( $staging_test_zip, $base_zip );
$GLOBALS['sagnis_core_upgrade_active'] = true;
$GLOBALS['sagnis_core_upgrade_staging_zip'] = $staging_test_zip;
$GLOBALS['sagnis_core_upgrade_package_url'] = $m_rb['package_url'];
$GLOBALS['sagnis_core_upgrade_package_size'] = (int) $m_rb['size'];
$GLOBALS['sagnis_core_upgrade_package_sha256'] = (string) $m_rb['sha256'];
$swapped = sagnis_core_upgrade_pre_download_filter( '/tmp/attacker-swapped.zip', $m_rb['package_url'], null, array() );
t6d_assert( $staging_test_zip === $swapped, 'pre_download swap filter overrides earlier substituted file path with exact verified staging ZIP' );
$bad_pkg_reply = sagnis_core_upgrade_pre_download_filter( false, 'https://evil.test/other.zip', null, array() );
t6d_assert( is_wp_error( $bad_pkg_reply ), 'pre_download refuses unexpected package URL during active apply' );
$GLOBALS['sagnis_core_upgrade_active'] = false;
t6d_assert( '/tmp/untouched.zip' === sagnis_core_upgrade_pre_download_filter( '/tmp/untouched.zip', 'https://other.test/x.zip' ), 'outside active flag pre_download filter leaves replies untouched' );

// Full apply with hostile upgrader_pre_download filter at priority 50 cannot swap ZIP; wp.org block active before/during/after.
t6d_serve_channel( $m_rb, t6d_pointer( $m_rb, 'alpha', t6d_next_seq() ), $base_zip );
update_option( 'db_version', 64486, false );
add_filter( 'upgrader_pre_download', $hostile_cb, 50, 1 );
$up_pkg_after_swap_test = null;
try {
	$run_swap = sagnis_run_signed_core_upgrade( array( 'mode' => 'rollback', 'artifact_version' => $m_rb['artifact_version'] ) );
$GLOBALS['t6d_last_debug'] = $run_swap;
	$up_pkg_after_swap_test = $GLOBALS['spy_upgrader']['last_pre_download_reply'];
} finally {
	remove_filter( 'upgrader_pre_download', $hostile_cb, 50 );
}
t6d_assert( true === $run_swap['success'] && ! is_wp_error( $up_pkg_after_swap_test ) && basename( (string) $up_pkg_after_swap_test ) === 'package.zip', 'hostile priority-50 upgrader_pre_download filter cannot substitute package during apply' );
t6d_assert( empty( $GLOBALS['sagnis_core_upgrade_active'] ) && count_staging_dirs() === $staging_before, 'active flag and staging directory fully cleaned after swap-defense test' );

$upstream_block = apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/release/wordpress-7.2.zip', null, array() );
t6d_assert( is_wp_error( $upstream_block ) && 'sagnis_upstream_core_package_blocked' === $upstream_block->get_error_code(), 'wp.org /release/ core ZIP downloads remain blocked outside Sagnis apply' );

// upgrader_source_selection hook scoped behavior.
$outside_src = apply_filters( 'upgrader_source_selection', $struct_dir, '', null, array() );
t6d_assert( $struct_dir === $outside_src, 'upgrader_source_selection untouched outside active Sagnis apply' );
$GLOBALS['sagnis_core_upgrade_active'] = true;
$GLOBALS['sagnis_core_upgrade_manifest'] = $m_rb;
$scoped_src_err = sagnis_core_upgrade_source_selection_filter( $struct_dir . '/plugin-extract' );
t6d_assert( is_wp_error( $scoped_src_err ), 'upgrader_source_selection rejects invalid structure when active flag set' );
$GLOBALS['sagnis_core_upgrade_active'] = false;

// Explicit sagnis_update_channel option never overwritten by install.
update_option( 'sagnis_update_channel', 'alpha', false );
delete_option( 'sagnis_update_channel' );
update_option( 'sagnis_update_channel', 'beta', false );
add_filter( 'sagnis.update_channel', static function () { return 'beta'; } );
// Install target explicitly on beta with preserved explicit channel subscription:
$m_b = t6d_manifest( '1.0.2', '20261223180000', array( 'size' => strlen( $base_zip ), 'sha256' => hash( 'sha256', $base_zip ) ) );
// Rebuild zip for 1.0.2 to match manifest build info:
$zip_102 = t6d_build_zip( '1.0.2', '20261223180000', 64486 );
$m_b = t6d_manifest( '1.0.2', '20261223180000', array( 'size' => strlen( $zip_102 ), 'sha256' => hash( 'sha256', $zip_102 ) ) );
$p_b = t6d_pointer( $m_b, 'beta', t6d_next_seq() );
$GLOBALS['http_handler'] = static function ( $url ) use ( $m_b, $p_b, $zip_102 ) {
	if ( false !== strpos( $url, 'beta.json' ) || false !== strpos( $url, 'beta-latest.json' ) ) { return http_json_response( t6d_sign( $p_b ) ); }
	if ( $url === $p_b['manifest_url'] || false !== strpos( $url, $m_b['artifact_version'] . '.json' ) ) { return http_json_response( t6d_sign( $m_b ) ); }
	if ( $url === $m_b['package_url'] ) { return http_raw_response( $zip_102 ); }
	return http_raw_response( '{}', 404 );
};
$explicit_channel_before = get_option( 'sagnis_update_channel' );
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $run_beta = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.2', 'build_id' => '20261223180000' ), array( 'channel' => 'beta' ) );
$GLOBALS['t6d_last_debug'] = $run_beta;
t6d_assert( true === $run_beta['success'], 'verified forward upgrade on explicit Beta subscription applies cleanly' );
t6d_assert( 'beta' === get_option( 'sagnis_update_channel' ) && $explicit_channel_before === get_option( 'sagnis_update_channel' ), 'explicit sagnis_update_channel option never overwritten by native apply' );
t6d_assert( 'beta' === ( get_option( 'sagnis_installed_build', array() )['channel_origin'] ?? '' ), 'installed metadata records target originating channel' );
remove_all_filters( 'sagnis.update_channel' );
delete_option( 'sagnis_update_channel' );

// Auto-update site options and upstream filters remain disabled after apply.
t6d_assert( 'disabled' === get_site_option( 'auto_update_core_dev' ) && 'disabled' === get_site_option( 'auto_update_core_minor' ) && 'disabled' === get_site_option( 'auto_update_core_major' ), 'auto_update_core site options enforced disabled after upgrade' );
t6d_assert( false === apply_filters( 'auto_update_core', true ), 'auto_update_core filter remains false after upgrade' );
$upd_transient_obj = apply_filters( 'pre_site_transient_update_core', null );
t6d_assert( is_object( $upd_transient_obj ) && array() === $upd_transient_obj->updates && ! empty( $upd_transient_obj->sagnis_manual_only ), 'update_core transient offers remain empty with legacy non-wp.org flag' );

// Fresh wp_install metadata hook records build info without touching subscription channel.
$GLOBALS['sagnis_build_info_cache'] = null;
add_filter( 'sagnis.build_info', static function ( $info ) {
	$info['version'] = '1.0.2'; $info['build_id'] = '20261223180000'; $info['artifact_version'] = '1.0.2-build.20261223180000'; $info['channel_origin'] = 'alpha';
	return $info;
} );
$GLOBALS['options']['sagnis_update_channel'] = 'stable'; // simulate pre-existing explicit setting in test
$explicit_before_install = get_option( 'sagnis_update_channel' );
sagnis_core_upgrade_record_build_metadata_on_wp_install();
t6d_assert( '1.0.2' === ( get_option( 'sagnis_installed_build', array() )['version'] ?? '' ) && get_option( 'sagnis_update_channel' ) === $explicit_before_install, 'wp_install hook records sagnis_installed_build without touching explicit sagnis_update_channel' );
remove_all_filters( 'sagnis.build_info' );
delete_option( 'sagnis_update_channel' );
$GLOBALS['sagnis_build_info_cache'] = null;

// =====================================================================
// 7. DB upgrade execution on forward T_db > C and failure handling (8)
// =====================================================================
$db_bump_zip = t6d_build_zip( '1.0.3', '20261223190000', 64500 );
$m_dbb = t6d_manifest( '1.0.3', '20261223190000', array( 'wp_db_version' => 64500, 'size' => strlen( $db_bump_zip ), 'sha256' => hash( 'sha256', $db_bump_zip ) ) );
$p_dbb = t6d_pointer( $m_dbb, 'alpha', t6d_next_seq() );
t6d_serve_channel( $m_dbb, $p_dbb, $db_bump_zip );
update_option( 'db_version', 64486, false );
$GLOBALS['wp_upgrade_calls'] = 0;
$GLOBALS['wp_upgrade_fail'] = false;
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $run_dbb = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.3', 'build_id' => '20261223190000' ) );
$GLOBALS['t6d_last_debug'] = $run_dbb;
t6d_assert( true === $run_dbb['success'] && 1 === $GLOBALS['wp_upgrade_calls'], 'forward update with T_db > C runs wp_upgrade() once' );
t6d_assert( 64500 === (int) get_option( 'db_version' ) && 64486 === $run_dbb['db_version_before'] && 64500 === $run_dbb['db_version_after'], 'DB option updated to target schema version after wp_upgrade' );

// Simulate DB failure reporting cleanly (use version.php revert or db option lower + fail flag).
file_put_contents( ABSPATH . 'wp-includes/version.php', "<?php\n\$wp_version = '7.2';\n\$wp_db_version = 64486;\n" );
$m_dbb_fail = t6d_manifest( '1.0.4', '20261223191000', array( 'wp_db_version' => 64500, 'size' => strlen( $db_bump_zip ), 'sha256' => hash( 'sha256', $db_bump_zip ) ) );
// Build zip with 1.0.4 db 64500:
$db_fail_zip = t6d_build_zip( '1.0.4', '20261223191000', 64500 );
$m_dbb_fail['size'] = strlen( $db_fail_zip ); $m_dbb_fail['sha256'] = hash( 'sha256', $db_fail_zip );
$p_dbb_fail = t6d_pointer( $m_dbb_fail, 'alpha', t6d_next_seq() );
t6d_serve_channel( $m_dbb_fail, $p_dbb_fail, $db_fail_zip );
update_option( 'db_version', 64486, false );
$GLOBALS['wp_upgrade_fail'] = true;
$GLOBALS['http_calls'] = array(); $GLOBALS['t6d_last_debug'] = null; $run_dbfail = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => '1.0.4', 'build_id' => '20261223191000' ) );
$GLOBALS['t6d_last_debug'] = $run_dbfail;
$GLOBALS['wp_upgrade_fail'] = false;
t6d_assert( false === $run_dbfail['success'] && 'sagnis_db_upgrade_failed' === $run_dbfail['code'], 'runner reports clean failure when wp_upgrade does not update schema option' );
update_option( 'db_version', 64486, false );

// =====================================================================
// 8. Auto-update policy (stable patch-only, no channel crossing) + cron (28)
// =====================================================================
$inst_stable = array( 'version' => '1.0.0', 'build_id' => '20261223090000', 'artifact_version' => '1.0.0-build.20261223090000', 'db_version' => 64486, 'php_version' => PHP_VERSION );
$m_sp = t6d_manifest( '1.0.1', '20261224090000', array( 'change' => array( 'sagnis' => 'patch', 'wordpress' => 'patch', 'gutenberg' => 'none' ) ) );
$p_sp = t6d_pointer( $m_sp, 'stable', t6d_next_seq() );
t6d_assert( true === sagnis_core_update_is_auto_update_target_eligible( $m_sp, $p_sp, 'stable', $inst_stable ), 'stable patch bump on same major.minor auto-update allowed when opted in' );

$m_s_minor_numeric_patch = t6d_manifest( '1.0.1', '20261224090100', array( 'change' => array( 'sagnis' => 'patch', 'wordpress' => 'minor', 'gutenberg' => 'none' ) ) );
t6d_assert( false === sagnis_core_update_is_auto_update_target_eligible( $m_s_minor_numeric_patch, t6d_pointer( $m_s_minor_numeric_patch, 'stable', t6d_next_seq() ), 'stable', $inst_stable ), 'stable patch version containing upstream minor change metadata refused' );

$m_s_gut_major = t6d_manifest( '1.0.2', '20261224090200', array( 'change' => array( 'sagnis' => 'patch', 'wordpress' => 'none', 'gutenberg' => 'major' ) ) );
t6d_assert( false === sagnis_core_update_is_auto_update_target_eligible( $m_s_gut_major, t6d_pointer( $m_s_gut_major, 'stable', t6d_next_seq() ), 'stable', $inst_stable ), 'stable patch version containing Gutenberg major bump refused' );

$m_s_new_minor = t6d_manifest( '1.1.0', '20261224090300', array( 'change' => array( 'sagnis' => 'minor', 'wordpress' => 'none', 'gutenberg' => 'none' ) ) );
t6d_assert( false === sagnis_core_update_is_auto_update_target_eligible( $m_s_new_minor, t6d_pointer( $m_s_new_minor, 'stable', t6d_next_seq() ), 'stable', $inst_stable ), 'stable minor bump refused' );
$m_s_major = t6d_manifest( '2.0.0', '20261224090400', array( 'change' => array( 'sagnis' => 'major', 'wordpress' => 'none', 'gutenberg' => 'none' ) ) );
t6d_assert( false === sagnis_core_update_is_auto_update_target_eligible( $m_s_major, t6d_pointer( $m_s_major, 'stable', t6d_next_seq() ), 'stable', $inst_stable ), 'stable major bump refused' );

$inst_alpha = array( 'version' => '1.0.0', 'build_id' => '20261223090000', 'artifact_version' => '1.0.0-build.20261223090000', 'db_version' => 64486, 'php_version' => PHP_VERSION );
t6d_assert( true === sagnis_core_update_is_auto_update_target_eligible( $m_s_new_minor, t6d_pointer( $m_s_new_minor, 'alpha', t6d_next_seq() ), 'alpha', $inst_alpha ), 'alpha same-channel minor bump allowed when opted in' );
t6d_assert( false === sagnis_core_update_is_auto_update_target_eligible( $m_s_new_minor, t6d_pointer( $m_s_new_minor, 'beta', t6d_next_seq() ), 'alpha', $inst_alpha ), 'auto-update never crosses alpha to beta pointer' );

// Alpha build promoted to beta manifest has no channel field (channel-independent), pointer channel controls:
$m_cross_b = t6d_manifest( '1.0.2', '20261224090500', array( 'channel' => 'beta' ) );
t6d_assert( false === sagnis_core_update_is_auto_update_target_eligible( $m_cross_b, t6d_pointer( $m_cross_b, 'beta', t6d_next_seq() ), 'alpha', $inst_alpha ), 'manifest/pointer channel mismatch rejected by auto policy' );

// Same build or older not auto-installed.
$m_sp_old = t6d_manifest( '1.0.0', '20261223090000' );
t6d_assert( false === sagnis_core_update_is_auto_update_target_eligible( $m_sp_old, t6d_pointer( $m_sp_old, 'stable', t6d_next_seq() ), 'stable', $inst_stable ), 'auto-update never installs same version and Build ID' );

// Auto policy PHP and DB guards.
$m_auto_php = t6d_manifest( '1.0.2', '20261224091000', array( 'requires_php' => '99.0' ) );
t6d_assert( false === sagnis_core_update_is_auto_update_target_eligible( $m_auto_php, t6d_pointer( $m_auto_php, 'alpha', t6d_next_seq() ), 'alpha', $inst_alpha ), 'auto policy enforces PHP requirement' );
$m_auto_db = t6d_manifest( '1.0.2', '20261224091100', array( 'wp_db_version' => 60000 ) );
t6d_assert( false === sagnis_core_update_is_auto_update_target_eligible( $m_auto_db, t6d_pointer( $m_auto_db, 'alpha', t6d_next_seq() ), 'alpha', $inst_alpha ), 'auto policy refuses DB-older incompatible target' );

// Cron live: alpha opt-in installs newer verified build.
$cron_zip = t6d_build_zip( '1.0.8', '20261224200000', 64486 );
$m_cron = t6d_manifest( '1.0.8', '20261224200000', array( 'size' => strlen( $cron_zip ), 'sha256' => hash( 'sha256', $cron_zip ) ) );
$p_cron = t6d_pointer( $m_cron, 'alpha', t6d_next_seq() );
t6d_serve_channel( $m_cron, $p_cron, $cron_zip );
// Effective channel for cron comes from sagnis_get_update_channel() -> alpha via build origin.
add_filter( 'sagnis.update_channel', static function () { return 'alpha'; } );
sagnis_set_auto_core_updates( true );
$GLOBALS['http_calls'] = array();
$cron_run = sagnis_core_upgrade_handle_signed_update_cron();
$GLOBALS['t6d_last_debug'] = $cron_run;
$last_auto = get_option( 'sagnis_auto_core_update_last_result', array() );
t6d_assert( true === $cron_run['success'] && '20261224200000' === $cron_run['build_id'], 'opted-in alpha cron installs newer verified same-channel build' );
t6d_assert( is_array( $last_auto ) && true === $last_auto['success'] && false === $GLOBALS['autoload_log']['sagnis_auto_core_update_last_result'], 'cron result recorded non-autoloaded for diagnostics' );
t6d_assert( false === strpos( json_encode( $last_auto ), 'http' ), 'cron result audit record contains no package/manifest URLs' );
$version_check_http = 0;
foreach ( $GLOBALS['http_calls'] as $c ) { if ( false !== strpos( $c['url'], 'version-check' ) || false !== strpos( $c['url'], 'wordpress.org' ) ) { ++$version_check_http; } }
t6d_assert( 0 === $version_check_http, 'auto-update cron never calls wp.org version-check endpoints' );

// Cron live on stable refuses minor bump fixture without installing.
$s_zip_minor = t6d_build_zip( '1.1.0', '20261224210000', 64486 );
$m_s_cron_minor = t6d_manifest( '1.1.0', '20261224210000', array( 'size' => strlen( $s_zip_minor ), 'sha256' => hash( 'sha256', $s_zip_minor ), 'change' => array( 'sagnis' => 'minor', 'wordpress' => 'none', 'gutenberg' => 'none' ) ) );
$p_s_cron_minor = t6d_pointer( $m_s_cron_minor, 'stable', t6d_next_seq() );
t6d_serve_channel( $m_s_cron_minor, $p_s_cron_minor, $s_zip_minor );
remove_all_filters( 'sagnis.update_channel' );
add_filter( 'sagnis.update_channel', static function () { return 'stable'; } );
update_option( 'sagnis_update_channel', 'stable', false );
$build_before_stable_cron = (string) file_get_contents( ABSPATH . 'wp-includes/sagnis/build-info.php' );
$http_before_minor_cron = count_package_http_calls();
$cron_stable_minor = sagnis_core_upgrade_handle_signed_update_cron();
$GLOBALS['t6d_last_debug'] = $cron_stable_minor;
t6d_assert( false === $cron_stable_minor['success'] && true === $cron_stable_minor['skipped'] && 0 === ( count_package_http_calls() - $http_before_minor_cron ), 'stable cron refuses minor bump fixture without downloading ZIP' );
t6d_assert( $build_before_stable_cron === (string) file_get_contents( ABSPATH . 'wp-includes/sagnis/build-info.php' ), 'site build files unchanged after refused stable minor auto-update' );

// Cron live on stable installs patch build fixture (artifact = plain base like stable tags or full artifact).
$zip_104 = t6d_build_zip( '1.0.4', '20261224220000', 64486 );
// Make stable artifact equal plain version `1.0.4`? build-info artifact in zip is version-build.id; test stable pointer with full artifact and patch change:
$m_s_cron_patch = t6d_manifest( '1.0.4', '20261224220000', array( 'size' => strlen( $zip_104 ), 'sha256' => hash( 'sha256', $zip_104 ), 'change' => array( 'sagnis' => 'patch', 'wordpress' => 'patch', 'gutenberg' => 'none' ) ) );
$p_s_cron_patch = t6d_pointer( $m_s_cron_patch, 'stable', t6d_next_seq() );
// Stable line rule: installed base from build-info (1.1.0 after alpha minor? Cron alpha installed 1.0.8, so installed version from build-info.php is 1.0.8, target 1.0.4 is older!). Use 1.0.9 patch target > 1.0.8.
$zip_109 = t6d_build_zip( '1.0.9', '20261224221000', 64486 );
$m_s_cron_patch = t6d_manifest( '1.0.9', '20261224221000', array( 'size' => strlen( $zip_109 ), 'sha256' => hash( 'sha256', $zip_109 ), 'change' => array( 'sagnis' => 'patch', 'wordpress' => 'patch', 'gutenberg' => 'none' ) ) );
$p_s_cron_patch = t6d_pointer( $m_s_cron_patch, 'stable', t6d_next_seq() );
t6d_serve_channel( $m_s_cron_patch, $p_s_cron_patch, $zip_109 );
$cron_stable_patch = sagnis_core_upgrade_handle_signed_update_cron();
$GLOBALS['t6d_last_debug'] = $cron_stable_patch;
t6d_assert( true === $cron_stable_patch['success'] && '1.0.9' === $cron_stable_patch['version'], 'stable cron installs eligible patch build on same major.minor line' );

remove_all_filters( 'sagnis.update_channel' );
delete_option( 'sagnis_update_channel' );
sagnis_set_auto_core_updates( false );

// =====================================================================
// 9. .pot freshness and CI workflow step contract (4)
// =====================================================================
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $repo_root . '/tools/i18n/make-pot.php' ) . ' --check 2>&1', $pot_out, $pot_code );
t6d_assert( 0 === $pot_code, 'make-pot.php --check passes: ' . implode( ' | ', $pot_out ) );

$pkg_yml = (string) file_get_contents( $repo_root . '/.github/workflows/package.yml' );
$pkg_json_6d = json_decode( (string) file_get_contents( $repo_root . '/package.json' ), true );
t6d_assert( 1 === substr_count( (string) ( $pkg_json_6d['scripts']['test:sagnis'] ?? '' ), 'php tests/sagnis/issue6d-tests.php' ), 'package.json test:sagnis runs issue6d-tests.php exactly once (#96 consolidation)' );
t6d_assert( false === strpos( $pkg_yml, 'php tests/sagnis/issue6d-tests.php' ) && false !== strpos( $pkg_yml, 'npm run test:sagnis' ), 'package.yml runs issue6d via npm run test:sagnis without a duplicate standalone step' );

// Zero-arg hook registrations must use accepted_args=0 so optional $perform_redirect defaults are preserved.
$action_reg_checks = array(
	'load-update-core.php',
	'admin_post_sagnis_rollback_core',
	'admin_post_sagnis_auto_core_updates',
	SAGNIS_AUTO_CORE_UPDATES_CRON_HOOK,
	'wp_install',
);
foreach ( $action_reg_checks as $hook_tag ) {
	$found_a0 = false;
	foreach ( $GLOBALS['actions'][ $hook_tag ] ?? array() as $reg ) {
		if ( 0 === (int) $reg['a'] ) { $found_a0 = true; }
	}
	t6d_assert( $found_a0, "hook {$hook_tag} registered with accepted_args=0 so perform_redirect=true is preserved under do_action" );
}

t6d_assert( 0 === count_staging_dirs(), 'no leftover sagnis-staging-* temp directories after all tests' );

$upgrader_src = (string) file_get_contents( dirname( __DIR__, 2 ) . '/src/wp-includes/sagnis/core-upgrader.php' );
t6d_assert( false === strpos( $upgrader_src, 'Rollback or reinstall an earlier Sagnis build:' ) && false !== strpos( $upgrader_src, 'Roll back or reinstall a Sagnis build:' ), 'rollback label covers both rollback and current-build reinstall' );
t6d_assert( false === strpos( $upgrader_src, 'Every selected artifact is downloaded only from canonical signed-manifest URLs' ) && false !== strpos( $upgrader_src, 'The package ZIP is downloaded from the signed package URL and verified by size and SHA-256' ), 'rollback description accurately separates manifest Ed25519 verify from ZIP SHA-256 verify' );
t6d_assert( false !== strpos( $upgrader_src, 'max-width:100%; box-sizing:border-box;' ), 'rollback select constrained to mobile container width' );
t6d_assert( false !== strpos( $upgrader_src, "(string) \$manifest['artifact_version']" ), 'success messages identify full artifact_version rather than ambiguous base version' );

echo 'Sagnis #95 (6D) core-upgrader tests passed (' . $GLOBALS['tests_run'] . ' assertions).' . "\n";
