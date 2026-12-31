<?php
/**
 * Tests for #94 (6C) signed exact-channel update discovery, anti-replay, caching,
 * offer card, and upstream protections in release-check.php + update-manifest-client.php.
 *
 * Uses throwaway Ed25519 keypairs via sagnis.update_trusted_keys filter. Never uses
 * production private keys. Run with: php tests/sagnis/issue22-tests.php
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );

$GLOBALS['wp_version']          = '7.2';
$GLOBALS['tests_run']           = 0;
$GLOBALS['filters']             = array();
$GLOBALS['actions']             = array();
$GLOBALS['options']             = array();
$GLOBALS['autoload_writes']     = array();
$GLOBALS['transients']          = array();
$GLOBALS['transient_ttls']      = array();
$GLOBALS['http_calls']          = array();
$GLOBALS['http_queue']          = array();
$GLOBALS['http_routes']         = array();
$GLOBALS['url_call_counts']     = array();
$GLOBALS['caps']                = array( 'update_core' => true, 'manage_options' => true );
$GLOBALS['pagenow']             = 'update-core.php';
$GLOBALS['nonces']              = array();
$GLOBALS['nonce_url_actions']   = array();
$GLOBALS['installed_version']   = '1.0.0';
$GLOBALS['installed_build_id']  = 'dev';
$GLOBALS['installed_channel_origin'] = '';

error_reporting( E_ALL );
set_error_handler( static function ( $sev, $msg, $file, $line ) {
	if ( error_reporting() & $sev ) { throw new ErrorException( $msg, 0, $sev, $file, $line ); }
	return false;
} );

function t22_assert( $cond, $message ) {
	if ( ! $cond ) { fwrite( STDERR, "issue22 assertion failed: {$message}\n" ); exit( 1 ); }
	++$GLOBALS['tests_run'];
}
function add_filter( $tag, $cb, $p = 10, $a = 2 ) { $GLOBALS['filters'][ $tag ][] = compact( 'cb', 'p', 'a' ); return true; }
function add_action( $tag, $cb, $p = 10, $a = 1 ) { $GLOBALS['actions'][ $tag ][] = compact( 'cb', 'p', 'a' ); return true; }
function remove_action( $tag, $cb, $p = 10 ) {
	if ( ! isset( $GLOBALS['actions'][ $tag ] ) ) { return true; }
	foreach ( $GLOBALS['actions'][ $tag ] as $idx => $h ) {
		if ( $h['cb'] === $cb && (int) $h['p'] === (int) $p ) { unset( $GLOBALS['actions'][ $tag ][ $idx ] ); }
	}
	$GLOBALS['actions'][ $tag ] = array_values( $GLOBALS['actions'][ $tag ] );
	return true;
}
function apply_filters( $tag, $value, ...$extra ) {
	$hooks = $GLOBALS['filters'][ $tag ] ?? array();
	usort( $hooks, static fn( $x, $y ) => $x['p'] <=> $y['p'] );
	foreach ( $hooks as $h ) {
		$args = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $h['a'] - 1 ) ) );
		$value = call_user_func_array( $h['cb'], $args );
	}
	return $value;
}
function clear22_filter( $tag ) { unset( $GLOBALS['filters'][ $tag ] ); }
function __( $text, $domain = null ) { unset( $domain ); return (string) $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $text, $domain = null ) { unset( $domain ); return esc_html( $text ); }
function esc_html_e( $text, $domain = null ) { echo esc_html__( $text, $domain ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr_e( $text, $domain = null ) { echo esc_attr( __( $text, $domain ) ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $text ) { return (string) $text; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_parse_url( $url ) { return parse_url( (string) $url ); }
function is_admin() { return true; }
function is_rtl() { return false; }
function get_locale() { return 'en_US'; }
function get_bloginfo( $k = '' ) { return 'name' === $k ? 'Site' : ''; }
function home_url( $path = '/' ) { return 'https://site.test' . ( '/' === $path ? '/' : '/' . ltrim( (string) $path, '/' ) ); }
function admin_url( $path = '' ) { return 'https://site.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function self_admin_url( $path = '' ) { return admin_url( $path ); }
function includes_url( $path = '' ) { return 'https://site.test/wp-includes/' . ltrim( (string) $path, '/' ); }
function wp_get_wp_version() { return '7.2'; }
function current_user_can( $cap ) { return ! empty( $GLOBALS['caps'][ $cap ] ); }
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; $GLOBALS['autoload_writes'][ $key ] = $autoload; return true; }
function delete_option( $key ) { unset( $GLOBALS['options'][ $key ] ); return true; }
function wp_create_nonce( $action = -1 ) {
	$n = substr( md5( 't22-nonce-salt|' . (string) $action ), 0, 12 );
	$GLOBALS['nonces'][ $n ] = $action;
	return $n;
}
function wp_verify_nonce( $nonce, $action = -1 ) {
	return is_string( $nonce ) && isset( $GLOBALS['nonces'][ $nonce ] ) && $GLOBALS['nonces'][ $nonce ] === $action;
}
function wp_nonce_url( $actionurl, $action = -1, $name = '_wpnonce' ) {
	$GLOBALS['nonce_url_actions'][] = $action;
	$sep = false !== strpos( $actionurl, '?' ) ? '&' : '?';
	return $actionurl . $sep . $name . '=' . wp_create_nonce( $action );
}
function wp_nonce_field( $action = '', $name = '_wpnonce', $ref = true, $display = true ) {
	$field = '<input type="hidden" name="' . esc_attr( $name ) . '" value="' . esc_attr( wp_create_nonce( $action ) ) . '" />';
	if ( $display ) { echo $field; }
	return $field;
}
function check_admin_referer( $action = -1, $query_arg = '_wpnonce' ) {
	$nonce = $_REQUEST[ $query_arg ] ?? '';
	return wp_verify_nonce( is_string( $nonce ) ? $nonce : '', $action );
}
function get_site_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function set_site_transient( $key, $value, $ttl = 0 ) { $GLOBALS['transients'][ $key ] = $value; $GLOBALS['transient_ttls'][ $key ] = $ttl; return true; }
function delete_site_transient( $key ) { unset( $GLOBALS['transients'][ $key ], $GLOBALS['transient_ttls'][ $key ] ); return true; }
function wp_next_scheduled() { return false; }
function wp_clear_scheduled_hook() {}
function wp_enqueue_style() {}
function wp_enqueue_script() {}
function wp_add_inline_script() {}
function wp_add_privacy_policy_content() {}
function wp_admin_css_color() {}
function wp_unslash( $v ) { return $v; }
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['http_calls'][] = array( 'url' => $url, 'args' => $args );
	$idx = $GLOBALS['url_call_counts'][ $url ] ?? 0;
	$GLOBALS['url_call_counts'][ $url ] = $idx + 1;
	if ( isset( $GLOBALS['http_routes'][ $url ] ) ) {
		$route = $GLOBALS['http_routes'][ $url ];
		if ( is_callable( $route ) ) { return call_user_func( $route, $url, $args, $idx ); }
		return $route;
	}
	if ( ! empty( $GLOBALS['http_queue'] ) ) { return array_shift( $GLOBALS['http_queue'] ); }
	return http_response( 500, '{}' );
}
// Sequential response queue per route (falls back to 500 once exhausted).
function route_queue( $responses ) {
	$n = 0;
	return static function () use ( &$n, $responses ) {
		$r = isset( $responses[ $n ] ) ? $responses[ $n ] : http_response( 500, '{}' );
		++$n;
		return $r;
	};
}
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
function wp_remote_retrieve_header( $r, $name ) {
	$h = $r['headers'] ?? array();
	foreach ( $h as $k => $v ) { if ( 0 === strcasecmp( (string) $k, (string) $name ) ) { return $v; } }
	return '';
}
function wp_remote_post() { return new WP_Error( 'blocked', 'post blocked' ); }

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }

require ABSPATH . 'wp-includes/sagnis/bootstrap.php';
require_once ABSPATH . 'wp-includes/sagnis/core-updates.php';

function http_response( $code, $body, $headers = array() ) {
	return array( 'response' => array( 'code' => $code ), 'body' => $body, 'headers' => $headers );
}
function t22_json( $env ) { return json_encode( $env, JSON_UNESCAPED_SLASHES ); }
function t22_keypair() {
	$kp = sodium_crypto_sign_keypair();
	return array( 'public' => base64_encode( sodium_crypto_sign_publickey( $kp ) ), 'secret' => sodium_crypto_sign_secretkey( $kp ) );
}
$GLOBALS['kp1'] = t22_keypair();
$GLOBALS['kp2'] = t22_keypair();
add_filter( 'sagnis.update_trusted_keys', static function ( $keys ) {
	return array_merge( is_array( $keys ) ? $keys : array(), array(
		't22-key-one' => $GLOBALS['kp1']['public'],
		't22-key-two' => $GLOBALS['kp2']['public'],
	) );
}, 10, 1 );

function t22_sign( $payload, $secret = null, $key_id = 't22-key-one' ) {
	$secret = null !== $secret ? $secret : $GLOBALS['kp1']['secret'];
	return array(
		'schema_version' => 1,
		'key_id'         => $key_id,
		'payload'        => $payload,
		'signature'      => base64_encode( sodium_crypto_sign_detached( sagnis_update_canonical_json( $payload ), $secret ) ),
	);
}
function t22_rel( $base = '1.1.0', $build_id = '20261223120000', $seq = 50, $overrides = array() ) {
	$now = time();
	$artifact = $base; // overridden below for prerelease unless explicitly passed
	if ( isset( $overrides['artifact_version'] ) ) {
		$artifact = $overrides['artifact_version'];
	} elseif ( preg_match( '/^\d+\.\d+\.\d+$/D', $base ) && ! empty( $overrides['stable_plain'] ) ) {
		$artifact = $base;
	} else {
		$artifact = $base . '-build.' . $build_id;
	}
	unset( $overrides['stable_plain'], $overrides['artifact_version'] );
	$defaults = array(
		'type'             => 'release_manifest',
		'version'          => $base,
		'artifact_version' => $artifact,
		'build_id'         => $build_id,
		'sequence'         => $seq,
		'issued_at'        => gmdate( 'Y-m-d\TH:i:s\Z', $now - 120 ),
		'source_commit'    => str_repeat( 'a', 40 ),
		'wp_compat'        => '7.2',
		'wp_source_tag'    => '7.2.0',
		'wp_source_commit' => str_repeat( 'b', 40 ),
		'gutenberg_commit' => str_repeat( 'c', 40 ),
		'gutenberg_digest' => 'sha256:' . str_repeat( 'd', 64 ),
		'wp_db_version'    => 99999,
		'requires_php'     => '7.4',
		'change'           => array( 'sagnis' => 'patch', 'wordpress' => 'none', 'gutenberg' => 'none' ),
		'package_url'      => 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $artifact . '/sagnis-' . $artifact . '.zip',
		'sha256'           => str_repeat( 'e', 64 ),
		'size'             => 71037694,
		'notes_url'        => 'https://github.com/sagnis/sagnis-dev/releases/tag/v' . $artifact,
	);
	$p = array_merge( $defaults, $overrides );
	if ( ! isset( $overrides['package_url'] ) ) {
		$p['package_url'] = 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $p['artifact_version'] . '/sagnis-' . $p['artifact_version'] . '.zip';
	}
	if ( ! isset( $overrides['notes_url'] ) ) {
		$p['notes_url'] = 'https://github.com/sagnis/sagnis-dev/releases/tag/v' . $p['artifact_version'];
	}
	return $p;
}
function t22_ptr( $rel, $channel = 'alpha', $seq = 101, $overrides = array() ) {
	$now = time();
	$defaults = array(
		'type'                  => 'channel_pointer',
		'channel'               => $channel,
		'stage'                 => $channel,
		'version'               => $rel['version'],
		'artifact_version'      => $rel['artifact_version'],
		'build_id'              => $rel['build_id'],
		'manifest_url'          => 'https://sagnis.org/updates/builds/' . $rel['artifact_version'] . '.json',
		'sequence'              => $seq,
		'issued_at'             => gmdate( 'Y-m-d\TH:i:s\Z', $now - 60 ),
		'expires_at'            => gmdate( 'Y-m-d\TH:i:s\Z', $now + 1209600 ),
		'minimum_safe_sequence' => 0,
		'yanked_builds'         => array(),
	);
	$p = array_merge( $defaults, $overrides );
	if ( ! isset( $overrides['stage'] ) ) { $p['stage'] = $p['channel']; }
	if ( ! isset( $overrides['manifest_url'] ) ) {
		$p['manifest_url'] = 'https://sagnis.org/updates/builds/' . $p['artifact_version'] . '.json';
	}
	return $p;
}

/**
 * Serves signed pointer on canonical website URL + mirror URL, and signed manifest
 * on canonical manifest URL + mirror URL by default.
 */
function t22_serve_pair( $pointer_env, $manifest_env, $opts = array() ) {
	$artifact  = (string) ( $pointer_env['payload']['artifact_version'] ?? $manifest_env['artifact_version'] ?? '0.0.0' );
	$pkey      = $opts['pointer_key'] ?? (string) ( $pointer_env['payload']['channel'] ?? 'alpha' );
	$web_p_url = 'https://sagnis.org/updates/channels/' . $pkey . '.json';
	$mir_p_url = sagnis_update_client_pointer_mirror_url( $pkey );
	$web_m_url = $pointer_env['payload']['manifest_url'] ?? ( 'https://sagnis.org/updates/builds/' . ( $manifest_env['artifact_version'] ?? $artifact ) . '.json' );
	$mir_m_url = sagnis_update_client_manifest_mirror_url( $artifact );

	$p_etag = $opts['p_etag'] ?? '"etag-p-default"';
	$m_etag = $opts['m_etag'] ?? '"etag-m-default"';
	$p_code = $opts['p_code'] ?? 200;
	$m_code = $opts['m_code'] ?? 200;

	$p_body = is_string( $pointer_env ) ? $pointer_env : t22_json( $pointer_env );
	$m_body = is_string( $manifest_env ) ? $manifest_env : t22_json( $manifest_env );

	$GLOBALS['http_routes'][$web_p_url] = function () use ( $p_code, $p_body, $p_etag, $opts ) {
		if ( isset( $opts['p_callback'] ) ) { return call_user_func( $opts['p_callback'] ); }
		return http_response( $p_code, $p_code === 200 ? $p_body : 'err', array( 'etag' => $p_etag ) );
	};
	$GLOBALS['http_routes'][$web_m_url] = function () use ( $m_code, $m_body, $m_etag ) {
		return http_response( $m_code, $m_code === 200 ? $m_body : 'err', array( 'etag' => $m_etag ) );
	};
	if ( isset( $opts['mirror_p_env'] ) || ! isset( $opts['no_mirror_default'] ) ) {
		$mp_env  = $opts['mirror_p_env'] ?? $pointer_env;
		$mp_code = $opts['mirror_p_code'] ?? 200;
		$GLOBALS['http_routes'][$mir_p_url] = function () use ( $mp_code, $mp_env ) {
			return http_response( $mp_code, is_string( $mp_env ) ? $mp_env : t22_json( $mp_env ) );
		};
	}
	if ( ! isset( $opts['no_mirror_manifest_default'] ) ) {
		$mm_env  = $opts['mirror_m_env'] ?? $manifest_env;
		$mm_code = $opts['mirror_m_code'] ?? 200;
		$GLOBALS['http_routes'][$mir_m_url] = function () use ( $mm_code, $mm_env ) {
			return http_response( $mm_code, is_string( $mm_env ) ? $mm_env : t22_json( $mm_env ) );
		};
	}
}

function t22_clean_state( $clear_seq = true ) {
	$GLOBALS['options'] = array();
	$GLOBALS['autoload_writes'] = array();
	$GLOBALS['transients'] = array();
	$GLOBALS['transient_ttls'] = array();
	$GLOBALS['http_calls'] = array();
	$GLOBALS['http_queue'] = array();
	$GLOBALS['http_routes'] = array();
	$GLOBALS['url_call_counts'] = array();
	$GLOBALS['caps'] = array( 'update_core' => true, 'manage_options' => true );
	$GLOBALS['pagenow'] = 'update-core.php';
	$GLOBALS['installed_version'] = '1.0.0';
	$GLOBALS['installed_build_id'] = 'dev';
	$GLOBALS['installed_channel_origin'] = '';
	clear22_filter( 'sagnis.stable_line_pointer' );
	clear22_filter( 'sagnis.update_cache_ttl' );
	clear22_filter( 'sagnis.update_http_timeout' );
	clear22_filter( 'sagnis.update_pointer_url' );
	clear22_filter( 'sagnis.update_allowed_manifest_hosts' );
	clear22_filter( 'sagnis.disable_release_check' );
	clear22_filter( 'sagnis.branding_mode' );
	clear22_filter( 'sagnis.branding_root_dir' );
	sagnis_reset_build_info_cache();
	sagnis_reset_branding_theme_cache();
	unset( $_GET['force-check'], $_GET['_wpnonce'] );
}

// Installed metadata filters driven by globals for deterministic base/build comparisons.
add_filter( 'sagnis.version', static function () { return $GLOBALS['installed_version']; }, 10, 1 );
add_filter( 'sagnis.build_info', static function ( $info ) {
	$info['build_id'] = $GLOBALS['installed_build_id'];
	if ( preg_match( '/^\d{14}$/D', $info['build_id'] ) ) {
		$info['artifact_version'] = $info['version'] . '-build.' . $info['build_id'];
	} else {
		$info['artifact_version'] = $info['version'];
	}
	$info['channel_origin'] = $GLOBALS['installed_channel_origin'];
	return $info;
}, 10, 1 );

function t22_render_card() {
	ob_start();
	sagnis_release_render_update_core_notice();
	return (string) ob_get_clean();
}
function t22_card_has_primary_update( $html ) {
	return false !== strpos( $html, 'button-primary' ) && false !== strpos( $html, 'action=do-sagnis-core-upgrade' );
}

// ============================================================================
// 1. URL validation, mirror contracts, HTTP telemetry, timeout bounds.
// ============================================================================
t22_clean_state();
t22_assert( 'https://sagnis.org/updates/channels/alpha.json' === sagnis_update_client_pointer_url( 'alpha' ), 'canonical alpha pointer URL' );
t22_assert( 'https://sagnis.org/updates/channels/beta.json' === sagnis_update_client_pointer_url( 'beta' ), 'canonical beta pointer URL' );
t22_assert( 'https://sagnis.org/updates/channels/stable.json' === sagnis_update_client_pointer_url( 'stable' ), 'canonical stable pointer URL' );
t22_assert( '' === sagnis_update_client_pointer_url( 'rc' ) && '' === sagnis_update_client_pointer_url( '../x' ), 'invalid pointer keys produce empty URL' );
t22_assert( 'https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/alpha-latest.json' === sagnis_update_client_pointer_mirror_url( 'alpha' ), 'exact GitHub mirror pointer URL on update-metadata tag' );
t22_assert( 'https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/stable-1.0-latest.json' === sagnis_update_client_pointer_mirror_url( 'stable-1.0' ), 'exact mirror maintenance line pointer URL' );
t22_assert( 'https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/1.1.0-build.20261223120000.json' === sagnis_update_client_manifest_mirror_url( '1.1.0-build.20261223120000' ), 'exact mirror build manifest URL' );
t22_assert( '' === sagnis_update_client_manifest_mirror_url( '1.1.0-alpha.1' ), 'mirror manifest URL rejects non-artifact string' );

foreach ( array(
	'http://sagnis.org/updates/channels/alpha.json' => 'plain http',
	'https://user:pass@sagnis.org/updates/channels/alpha.json' => 'userinfo credentials',
	'https://user@sagnis.org/updates/channels/alpha.json' => 'username userinfo',
	'https://sagnis.org:8443/updates/channels/alpha.json' => 'non-443 port',
	'https://sagnis.org/updates/../secret.json' => 'dot segment traversal',
	'https://sagnis.org/updates/channels/alpha.json?foo=bar' => 'query string',
	'https://sagnis.org/updates/channels/alpha.json#frag' => 'fragment',
	'https://evil.example/updates/channels/alpha.json' => 'unallowlisted host',
	'https://127.0.0.1/updates/channels/alpha.json' => 'loopback IPv4',
	'https://localhost/updates/channels/alpha.json' => 'localhost hostname',
	'https://github.com/sagnis/sagnis-dev/releases/download/v1.1.0/sagnis-1.1.0.zip' => 'github non-mirror asset path',
	'https://api.github.com/repos/sagnis/sagnis-dev/releases/latest' => 'unsigned GitHub API URL',
	'https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/alpha-latest.json?x=1' => 'mirror URL with query',
	'https://sagnis.org.evil.example/updates/channels/alpha.json' => 'suffix host lookalike',
) as $bad_url => $label ) {
	t22_assert( ! sagnis_update_client_is_fetchable_url( $bad_url ), "fetch URL validator rejects {$label}" );
}
t22_assert( sagnis_update_client_is_fetchable_url( 'https://sagnis.org/updates/channels/alpha.json' ), 'canonical alpha URL accepted by fetch validator' );
t22_assert( sagnis_update_client_is_fetchable_url( 'https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/alpha-latest.json' ), 'canonical mirror pointer URL accepted' );

// Private/loopback filter injection into allowed manifest hosts is stripped.
add_filter( 'sagnis.update_allowed_manifest_hosts', static function () { return array( 'sagnis.org', 'www.sagnis.org', '127.0.0.1', 'localhost', '192.168.1.5', '10.0.0.9' ); }, 10, 1 );
t22_assert( ! in_array( '127.0.0.1', sagnis_update_client_allowed_manifest_hosts(), true ) && ! in_array( 'localhost', sagnis_update_client_allowed_manifest_hosts(), true ), 'filter-injected private/localhost hosts stripped' );
t22_assert( ! sagnis_update_client_is_fetchable_url( 'https://127.0.0.1/updates/channels/alpha.json' ), 'loopback URL still rejected with hostile host filter' );
$before_bad_http = count( $GLOBALS['http_calls'] );
$bad_get = sagnis_update_client_http_get( 'http://sagnis.org/updates/channels/alpha.json' );
t22_assert( 'invalid_url' === $bad_get['error'] && count( $GLOBALS['http_calls'] ) === $before_bad_http, 'http_get rejects non-https URL before calling wp_remote_get' );
clear22_filter( 'sagnis.update_allowed_manifest_hosts' );

// Valid custom mirror host filter is honored when strict DNS name.
add_filter( 'sagnis.update_allowed_manifest_hosts', static function ( $hosts ) { $hosts[] = 'mirror.example.com'; return $hosts; }, 10, 1 );
t22_assert( sagnis_update_client_is_allowed_manifest_url( 'https://mirror.example.com/updates/channels/alpha.json' ), 'filter-added DNS mirror host allowed for manifest URLs' );
clear22_filter( 'sagnis.update_allowed_manifest_hosts' );

// HTTP GET telemetry: GET only, no body/cookies/site URL, exact UA, bounded timeout, ETag.
$GLOBALS['http_routes']['https://sagnis.org/updates/channels/alpha.json'] = http_response( 200, '{}' );
sagnis_update_client_http_get( 'https://sagnis.org/updates/channels/alpha.json', '"abc-etag"' );
$call = $GLOBALS['http_calls'][ count( $GLOBALS['http_calls'] ) - 1 ];
$args = $call['args'];
t22_assert( 'GET' === ( $args['method'] ?? 'GET' ) && ! isset( $args['body'] ) && ! isset( $args['cookies'] ), 'HTTP request is GET-only with no body or cookies' );
t22_assert( 2 === $args['redirection'] && true === $args['reject_unsafe_urls'] && true === $args['blocking'], 'redirection<=2, reject_unsafe_urls and blocking enabled' );
t22_assert( 'application/json' === $args['headers']['Accept'] && '"abc-etag"' === $args['headers']['If-None-Match'], 'Accept json and conditional If-None-Match sent' );
t22_assert( 'SagnisUpdateCheck/1.0.0' === $args['headers']['User-Agent'] && false === strpos( $args['headers']['User-Agent'], 'http' ), 'User-Agent is SagnisUpdateCheck/<base_version> non-URL' );
t22_assert( false === strpos( json_encode( $args ), 'site.test' ), 'request arguments contain zero site URL telemetry' );
t22_assert( 8.0 === $args['timeout'] && abs( $args['timeout'] - 8.0 ) < 0.001, 'default HTTP timeout is 8 seconds' );

add_filter( 'sagnis.update_http_timeout', static fn() => 0.5 );
sagnis_update_client_http_get( 'https://sagnis.org/updates/channels/alpha.json' );
$last_args = $GLOBALS['http_calls'][ count( $GLOBALS['http_calls'] ) - 1 ]['args'];
t22_assert( 2.0 === $last_args['timeout'], 'timeout filter lower value bounded up to 2 seconds' );
clear22_filter( 'sagnis.update_http_timeout' );
add_filter( 'sagnis.update_http_timeout', static fn() => 99 );
sagnis_update_client_http_get( 'https://sagnis.org/updates/channels/alpha.json' );
$last_args = $GLOBALS['http_calls'][ count( $GLOBALS['http_calls'] ) - 1 ]['args'];
t22_assert( 15.0 === $last_args['timeout'], 'timeout filter higher value bounded down to 15 seconds' );
clear22_filter( 'sagnis.update_http_timeout' );
add_filter( 'sagnis.update_http_timeout', static fn() => 'not-a-number' );
sagnis_update_client_http_get( 'https://sagnis.org/updates/channels/alpha.json' );
$last_args = $GLOBALS['http_calls'][ count( $GLOBALS['http_calls'] ) - 1 ]['args'];
t22_assert( 8.0 === $last_args['timeout'], 'non-numeric timeout filter falls back to 8' );
clear22_filter( 'sagnis.update_http_timeout' );

// #330 L1/L2: metadata request passes limit_response_size and validates redirect hops against allowlist.
if ( ! class_exists( 'WpOrg\\Requests\\Exception' ) ) { require_once dirname( __DIR__, 2 ) . '/src/wp-includes/Requests/src/Exception.php'; }
$redir_probe_url = 'https://www.sagnis.org/updates/channels/alpha.json';
$GLOBALS['t22_redir_checks'] = null;
$GLOBALS['http_routes'][ $redir_probe_url ] = static function () {
	$cbs = $GLOBALS['actions']['requests-before_redirect'] ?? array();
	$results = array( 'callback_count' => count( $cbs ) );
	foreach ( $cbs as $h ) { call_user_func( $h['cb'], 'https://www.sagnis.org/updates/builds/1.0.0-build.20261223120000.json' ); }
	$results['good_hop_ok'] = true;
	foreach ( array( 'http://www.sagnis.org/updates/channels/alpha.json', 'https://evil.example.com/updates/channels/alpha.json' ) as $bad_hop ) {
		try {
			foreach ( $cbs as $h ) { call_user_func( $h['cb'], $bad_hop ); }
			$results['blocked'][] = false;
		} catch ( WpOrg\Requests\Exception $e ) {
			$results['blocked'][] = true;
		}
	}
	$GLOBALS['t22_redir_checks'] = $results;
	return http_response( 200, '{}' );
};
sagnis_update_client_http_get( $redir_probe_url );
$meta_args = $GLOBALS['http_calls'][ count( $GLOBALS['http_calls'] ) - 1 ]['args'];
t22_assert( isset( $meta_args['limit_response_size'] ) && (int) $meta_args['limit_response_size'] === ( defined( 'SAGNIS_UPDATE_MAX_MANIFEST_BYTES' ) ? SAGNIS_UPDATE_MAX_MANIFEST_BYTES : 65536 ) + 1, 'metadata HTTP request sets limit_response_size to max manifest bytes + 1' );
t22_assert( is_array( $GLOBALS['t22_redir_checks'] ) && 1 === $GLOBALS['t22_redir_checks']['callback_count'] && ! empty( $GLOBALS['t22_redir_checks']['good_hop_ok'] ) && array( true, true ) === $GLOBALS['t22_redir_checks']['blocked'], 'metadata redirect guard allows allowlisted HTTPS hops and blocks HTTP downgrade / non-allowlisted hosts' );
t22_assert( empty( $GLOBALS['actions']['requests-before_redirect'] ), 'metadata redirect guard hook removed after HTTP request' );
unset( $GLOBALS['http_routes'][ $redir_probe_url ] );

// ============================================================================
// 2. Valid signed pointer->manifest offer and offer card contract.
// ============================================================================
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$rel_a = t22_rel( '1.1.0', '20261223120000', 50, array( 'change' => array( 'sagnis' => 'minor', 'wordpress' => 'none', 'gutenberg' => 'none' ) ) );
$ptr_a = t22_ptr( $rel_a, 'alpha', 101 );
t22_serve_pair( t22_sign( $ptr_a ), t22_sign( $rel_a ), array( 'p_etag' => '"p-etag-1"', 'm_etag' => '"m-etag-1"' ) );

$status_a = sagnis_get_release_status();
t22_assert( true === $status_a['ok'] && true === $status_a['signed'] && 'alpha' === $status_a['channel'], 'valid signed alpha status ok' );
t22_assert( 'available' === $status_a['state'] && 'available' === sagnis_release_display_state( $status_a ), 'newer base version classified available' );
t22_assert( 2 === count( $GLOBALS['http_calls'] ), 'offer fetch made exactly 2 HTTP requests (pointer + manifest)' );
t22_assert( 'https://sagnis.org/updates/channels/alpha.json' === $GLOBALS['http_calls'][0]['url'] && 'https://sagnis.org/updates/builds/1.1.0-build.20261223120000.json' === $GLOBALS['http_calls'][1]['url'], 'canonical website pointer and build manifest URLs requested in order' );
t22_assert( '"p-etag-1"' === $status_a['etag_pointer'] && '"m-etag-1"' === $status_a['etag_manifest'], 'ETags cached for pointer and manifest' );
t22_assert( $rel_a['sha256'] === $status_a['sha256'] && $rel_a['package_url'] === $status_a['manifest']['package_url'], 'SHA-256 and package_url taken from verified manifest' );
t22_assert( 1800 === $GLOBALS['transient_ttls'][ sagnis_release_cache_key( 'alpha' ) ], 'positive available status cached for 1800s (30 min)' );
t22_assert( 101 === get_option( 'sagnis_last_seq_alpha' ) && false === $GLOBALS['autoload_writes']['sagnis_last_seq_alpha'], 'last-seen sequence persisted as non-autoloaded integer option' );

$calls_before_cached = count( $GLOBALS['http_calls'] );
$cached_read = sagnis_get_release_status( false );
t22_assert( true === $cached_read['ok'] && count( $GLOBALS['http_calls'] ) === $calls_before_cached, 'normal cached read performs zero HTTP requests' );
$calls_before_card = count( $GLOBALS['http_calls'] );
$html_avail = t22_render_card();
t22_assert( count( $GLOBALS['http_calls'] ) === $calls_before_card, 'card render from warm cache performs zero HTTP' );
t22_assert( false !== strpos( $html_avail, 'Sagnis Core Updates' ) && false !== strpos( $html_avail, 'data-state="available"' ), 'Sagnis card heading and available state rendered' );
t22_assert( false !== strpos( $html_avail, '1.1.0' ) && false !== strpos( $html_avail, '20261223120000' ) && false !== strpos( $html_avail, 'Alpha' ), 'card shows target base version, Build ID and channel label' );
t22_assert( false !== strpos( $html_avail, 'WordPress compatibility: 7.2' ) && false !== strpos( $html_avail, 'PHP check OK' ), 'card shows WP compatibility and PHP check OK' );
t22_assert( false !== strpos( $html_avail, 'overflow-wrap:anywhere' ) && false !== strpos( $html_avail, 'sagnis-1.1.0-build.20261223120000.zip' ), 'full artifact ZIP filename in wrapping code tag' );
t22_assert( false !== strpos( $html_avail, 'action=do-sagnis-core-upgrade' ) && false !== strpos( $html_avail, 'version=1.1.0' ) && false !== strpos( $html_avail, 'build_id=20261223120000' ), 'primary button URL carries action, version and build_id' );
t22_assert( in_array( 'sagnis-core-upgrade', $GLOBALS['nonce_url_actions'], true ) && false !== strpos( $html_avail, '_wpnonce=' ), 'primary button uses wp_nonce_url with sagnis-core-upgrade nonce action' );
t22_assert( false !== strpos( $html_avail, 'button button-primary' ) && false !== strpos( $html_avail, $rel_a['notes_url'] ) && false !== strpos( $html_avail, $rel_a['package_url'] ), 'primary Update button, release notes link and manual verified ZIP link present' );
t22_assert( false !== strpos( $html_avail, $rel_a['sha256'] ), 'signed SHA-256 displayed on offer card' );
t22_assert( false === strpos( $html_avail, 'downloads.wordpress.org' ) && false === strpos( $html_avail, 'api.github.com' ), 'no wp.org core download links or GitHub API URLs on card' );

// Auto-update policy candidate evaluation from verified cached state.
$elig_cached = sagnis_get_cached_release_status( 'alpha' );
$elig = sagnis_update_client_evaluate_candidate( $elig_cached['manifest'], $elig_cached['pointer'], 'alpha', null, $elig_cached['line'] ?? null );
t22_assert( ! empty( $elig_cached['ok'] ) && 'available' === $elig_cached['state'] && ! empty( $elig['eligible'] ) && 'minor' === $elig['bump'] && $elig_cached['manifest']['build_id'] === '20261223120000', 'verified cached offer evaluates eligible with bump metadata' );
t22_assert( false === sagnis_update_is_candidate_allowed( $rel_a, $ptr_a, array( 'version' => '1.1.0', 'build_id' => '20261223120000' ), array( 'selected_channel' => 'alpha' ) ), '#92 helper rejects equal build candidate' );

// ============================================================================
// 3. Same-base builds, equal/older builds, no base downgrade, up-to-date UI.
// ============================================================================
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$GLOBALS['installed_version'] = '1.1.0';
$GLOBALS['installed_build_id'] = '20261223130000';
sagnis_reset_build_info_cache();

// Same base newer Build ID.
$rel_same_newer = t22_rel( '1.1.0', '20261223140000', 60 );
t22_serve_pair( t22_sign( t22_ptr( $rel_same_newer, 'alpha', 201 ) ), t22_sign( $rel_same_newer ) );
$r_sn = sagnis_get_release_status( true, 'alpha' );
t22_assert( 'available' === $r_sn['state'] && 0 === $r_sn['base_comparison'], 'same base with newer Build ID is offered' );

// Equal Build ID not offered.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$GLOBALS['installed_version'] = '1.1.0';
$GLOBALS['installed_build_id'] = '20261223140000';
sagnis_reset_build_info_cache();
$rel_eq = t22_rel( '1.1.0', '20261223140000', 61 );
t22_serve_pair( t22_sign( t22_ptr( $rel_eq, 'alpha', 202 ) ), t22_sign( $rel_eq ) );
$r_eq = sagnis_get_release_status( true, 'alpha' );
t22_assert( 'up-to-date' === $r_eq['state'] && empty( sagnis_update_client_evaluate_candidate( $r_eq['manifest'], $r_eq['pointer'], 'alpha' )['eligible'] ), 'equal Build ID on same base is up-to-date not offered' );
$t22_uptodate_html_early = t22_render_card();
t22_assert( false !== strpos( $t22_uptodate_html_early, 'Sagnis signed automatic updates are separate and opt-in (off by default)' ) && false === strpos( $t22_uptodate_html_early, 'version checks, and auto-updates remain disabled' ), 'up-to-date footer distinguishes disabled WordPress.org auto-updates from opt-in Sagnis auto-updates' );
$html_uptodate = t22_render_card();
t22_assert( false !== strpos( $html_uptodate, 'notice-success' ) && false !== strpos( $html_uptodate, 'latest available build on your selected channel' ), 'up-to-date card uses green notice-success' );
t22_assert( false !== strpos( $html_uptodate, 'Sagnis signed automatic updates are separate and opt-in (off by default)' ) && false === strpos( $html_uptodate, 'version checks, and auto-updates remain disabled' ), 'rendered up-to-date card uses clarified auto-update footer wording' );
t22_assert( ! t22_card_has_primary_update( $html_uptodate ) && false === strpos( $html_uptodate, 'button-primary' ), 'up-to-date card has no primary Update button' );

// Older Build ID on same base and lower base never offered.
$rel_older_b = t22_rel( '1.1.0', '20261223100000', 62 );
t22_serve_pair( t22_sign( t22_ptr( $rel_older_b, 'alpha', 203 ) ), t22_sign( $rel_older_b ) );
$r_ob = sagnis_get_release_status( true, 'alpha' );
t22_assert( 'up-to-date' === $r_ob['state'], 'older Build ID on same base is not offered' );
$rel_lower = t22_rel( '1.0.5', '20261223160000', 63 );
t22_serve_pair( t22_sign( t22_ptr( $rel_lower, 'alpha', 204 ) ), t22_sign( $rel_lower ) );
$r_low = sagnis_get_release_status( true, 'alpha' );
t22_assert( 'up-to-date' === $r_low['state'] && false === strpos( t22_render_card(), 'do-sagnis-core-upgrade' ), 'lower base version never offered as update' );
$rel_higher = t22_rel( '1.1.0', '20261223165959', 64 );
t22_assert( sagnis_update_compare_decimal_strings( '100000000000000000000', '99999999999999999999' ) > 0, 'decimal build comparison avoids integer overflow' );
unset( $rel_higher );

// Dev installed build on same base gets first timestamped build offered.
$GLOBALS['installed_build_id'] = 'dev';
sagnis_reset_build_info_cache();
t22_serve_pair( t22_sign( t22_ptr( $rel_eq, 'alpha', 205 ) ), t22_sign( $rel_eq ) );
$r_dev = sagnis_get_release_status( true, 'alpha' );
t22_assert( 'available' === $r_dev['state'], 'timestamped target build offered to dev build of same base' );

// ============================================================================
// 4. Cross-channel, pointer mismatch, signature/key/type failures.
// ============================================================================
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';

// Validly signed Beta pointer served on Alpha URL -> rejected, no offer.
$rel_beta = t22_rel( '9.9.0', '20261223180000', 70 );
$ptr_beta_on_alpha = t22_ptr( $rel_beta, 'beta', 900 );
t22_serve_pair( t22_sign( $ptr_beta_on_alpha ), t22_sign( $rel_beta ) );
// Both alpha website and alpha mirror URLs get signed beta pointer.
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( t22_sign( $ptr_beta_on_alpha ) ) );
$bad_cross = sagnis_get_release_status( true, 'alpha' );
t22_assert( false === $bad_cross['ok'] && 'unavailable' === $bad_cross['state'], 'signed beta pointer on alpha URL rejected' );
$html_cross = t22_render_card();
t22_assert( ! t22_card_has_primary_update( $html_cross ) && false === strpos( $html_cross, '9.9.0' ), 'cross-channel decoy card shows no offer or target version' );

// Stage mismatch (channel alpha, stage beta) rejected by schema.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$rel_a4 = t22_rel( '1.2.0', '20261223180100' );
$ptr_stage_bad = t22_ptr( $rel_a4, 'alpha', 301, array( 'stage' => 'beta' ) );
t22_serve_pair( t22_sign( $ptr_stage_bad ), t22_sign( $rel_a4 ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( t22_sign( $ptr_stage_bad ) ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'pointer stage mismatch rejected' );

// Pointer schema for line on alpha rejected by #92.
$ptr_line_alpha = t22_ptr( $rel_a4, 'alpha', 302, array( 'line' => '1.2' ) );
t22_serve_pair( t22_sign( $ptr_line_alpha ), t22_sign( $rel_a4 ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( t22_sign( $ptr_line_alpha ) ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'line field on alpha pointer rejected' );

// Tampered payload without re-signing -> bad signature, unavailable, no Update button.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$env_tamper = t22_sign( t22_ptr( $rel_a4, 'alpha', 303 ) );
$env_tamper['payload']['build_id'] = '20990101000000';
$env_tamper['payload']['version'] = '2.0.0';
t22_serve_pair( $env_tamper, t22_sign( $rel_a4 ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( $env_tamper ) );
$r_tamper = sagnis_get_release_status( true, 'alpha' );
t22_assert( false === $r_tamper['ok'] && 'sagnis_update_bad_signature' === $r_tamper['reason'], 'tampered unsigned payload rejected as bad signature' );
$html_tamper = t22_render_card();
t22_assert( false !== strpos( $html_tamper, 'notice-info' ) && ! t22_card_has_primary_update( $html_tamper ) && false === strpos( $html_tamper, 'button-primary' ), 'tampered signature card is neutral notice-info with no Update button' );

// Short signature -> rejected.
$env_short = t22_sign( t22_ptr( $rel_a4, 'alpha', 304 ) );
$env_short['signature'] = base64_encode( 'short' );
t22_serve_pair( $env_short, t22_sign( $rel_a4 ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( $env_short ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'short detached signature rejected' );

// Unknown key_id -> rejected.
$env_unknown = t22_sign( t22_ptr( $rel_a4, 'alpha', 305 ), $GLOBALS['kp2']['secret'], 'unknown-key-99' );
t22_serve_pair( $env_unknown, t22_sign( $rel_a4 ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( $env_unknown ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'untrusted key_id rejected even with valid signature format' );

// Wrong envelope type (release_manifest served as pointer) -> rejected.
t22_serve_pair( t22_sign( $rel_a4 ), t22_sign( $rel_a4 ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( t22_sign( $rel_a4 ) ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'release_manifest envelope rejected where channel_pointer expected' );

// Unsigned GitHub Releases API response and unsigned manual feed never produce offers.
t22_serve_pair( array( 'tag_name' => 'v9.0.0' ), $rel_a4 );
$unsigned_api = array( 'tag_name' => 'v9.9.9', 'prerelease' => false, 'assets' => array( array( 'browser_download_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/v9.9.9/sagnis-9.9.9.zip' ) ) );
$GLOBALS['http_routes']['https://sagnis.org/updates/channels/alpha.json'] = http_response( 200, json_encode( $unsigned_api ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, json_encode( $unsigned_api ) );
$r_unsigned = sagnis_get_release_status( true, 'alpha' );
t22_assert( false === $r_unsigned['ok'] && ! t22_card_has_primary_update( t22_render_card() ), 'unsigned GitHub API JSON rejected and never offered' );
$manual_unsigned = array( 'schema' => 1, 'channel' => 'alpha', 'builds' => array( array( 'channel' => 'alpha', 'version' => '9.8.0', 'artifact_version' => '9.8.0' ) ) );
$GLOBALS['http_routes']['https://sagnis.org/updates/channels/alpha.json'] = http_response( 200, json_encode( $manual_unsigned ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, json_encode( $manual_unsigned ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'unsigned manual feed payload never accepted for an offer' );
foreach ( $GLOBALS['http_calls'] as $hc ) {
	t22_assert( false === strpos( $hc['url'], 'api.github.com' ) && false === strpos( $hc['url'], '/updates/manual/' ), 'client never requests GitHub API or unsigned manual feed URLs (' . $hc['url'] . ')' );
}

// Validly signed pointer for build A + validly signed manifest for build B -> rejected.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$rel_a5 = t22_rel( '1.3.0', '20261223190000', 80 );
$rel_b5 = t22_rel( '1.4.0', '20261223190100', 81 );
t22_serve_pair( t22_sign( t22_ptr( $rel_a5, 'alpha', 401 ) ), t22_sign( $rel_b5 ) );
// Mirror manifest route also serves build B so fallback cannot rescue mismatch.
$GLOBALS['http_routes'][ sagnis_update_client_manifest_mirror_url( $rel_a5['artifact_version'] ) ] = http_response( 200, t22_json( t22_sign( $rel_b5 ) ) );
$r_mis = sagnis_get_release_status( true, 'alpha' );
t22_assert( false === $r_mis['ok'] && 'manifest_id_mismatch' === $r_mis['reason'], 'validly signed mismatched manifest build rejected fail-closed' );
t22_assert( ! t22_card_has_primary_update( t22_render_card() ), 'pointer-manifest ID mismatch renders no Update button' );

// Also mismatched build_id only with same version.
$rel_b5_same_base = t22_rel( '1.3.0', '20261223195555', 82 );
t22_serve_pair( t22_sign( t22_ptr( $rel_a5, 'alpha', 402 ) ), t22_sign( $rel_b5_same_base ) );
$GLOBALS['http_routes'][ sagnis_update_client_manifest_mirror_url( $rel_a5['artifact_version'] ) ] = http_response( 200, t22_json( t22_sign( $rel_b5_same_base ) ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'matching base but different build_id between pointer and manifest rejected' );

// ============================================================================
// 5. Expiry + GitHub signed mirror fallbacks (pointer and manifest).
// ============================================================================
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$rel_m = t22_rel( '1.5.0', '20261223200000', 90 );
$exp_ptr = t22_ptr( $rel_m, 'alpha', 500, array( 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 1200000 ), 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 3600 ) ) );
$fresh_ptr = t22_ptr( $rel_m, 'alpha', 501 );
t22_serve_pair( t22_sign( $exp_ptr ), t22_sign( $rel_m ), array( 'mirror_p_env' => t22_sign( $fresh_ptr ) ) );
$r_exp_mirror = sagnis_get_release_status( true, 'alpha' );
t22_assert( true === $r_exp_mirror['ok'] && 'mirror' === $r_exp_mirror['pointer_source'] && 'available' === $r_exp_mirror['state'], 'expired website pointer falls back to fresh signed GitHub mirror pointer' );
t22_assert( 501 === (int) get_option( 'sagnis_last_seq_alpha' ), 'mirror pointer higher sequence persisted after fallback' );

// Expired website pointer AND failing mirror -> unavailable, stale/expired status, no Update.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
t22_serve_pair( t22_sign( $exp_ptr ), t22_sign( $rel_m ), array( 'mirror_p_code' => 503, 'no_mirror_default' => true ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 503, 'mirror down' );
$r_exp_dead = sagnis_get_release_status( true, 'alpha' );
t22_assert( false === $r_exp_dead['ok'] && 'sagnis_update_expired_manifest' === $r_exp_dead['reason'], 'expired pointer with dead mirror reports expired reason' );
$html_exp_dead = t22_render_card();
t22_assert( false !== strpos( $html_exp_dead, 'expired' ) && ! t22_card_has_primary_update( $html_exp_dead ) && false === strpos( $html_exp_dead, 'button-primary' ), 'expired pointer unavailable card explains stale/expired and shows no Update button' );

// Expired website pointer and expired/bad-sig mirror -> unavailable (no stale acceptance).
t22_serve_pair( t22_sign( $exp_ptr ), t22_sign( $rel_m ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( t22_sign( $exp_ptr ) ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'expired pointer on mirror also rejected (no unsigned or stale offer)' );

// Website manifest 500 -> mirror manifest signed fixture succeeds.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
t22_serve_pair( t22_sign( $fresh_ptr ), t22_sign( $rel_m ), array( 'm_code' => 500 ) );
$r_mm = sagnis_get_release_status( true, 'alpha' );
t22_assert( true === $r_mm['ok'] && 'available' === $r_mm['state'], 'website manifest HTTP 500 falls back to signed mirror manifest and offers update' );
$last_urls = array_map( static fn( $c ) => $c['url'], $GLOBALS['http_calls'] );
t22_assert( in_array( sagnis_update_client_manifest_mirror_url( $rel_m['artifact_version'] ), $last_urls, true ), 'fallback requested exact constructed update-metadata manifest URL' );

// Website manifest bad signature -> mirror manifest with matching valid signature succeeds.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$bad_m_env = t22_sign( $rel_m );
$bad_m_env['signature'] = base64_encode( str_repeat( 'x', 64 ) );
t22_serve_pair( t22_sign( $fresh_ptr ), $bad_m_env, array( 'mirror_m_env' => t22_sign( $rel_m ) ) );
$r_mb = sagnis_get_release_status( true, 'alpha' );
t22_assert( true === $r_mb['ok'] && $rel_m['sha256'] === $r_mb['sha256'], 'website manifest bad signature falls back to verified mirror manifest' );

// Website manifest fails AND mirror manifest bad signature -> unavailable.
t22_serve_pair( t22_sign( $fresh_ptr ), $bad_m_env, array( 'mirror_m_env' => $bad_m_env ) );
$r_mb_bad = sagnis_get_release_status( true, 'alpha' );
t22_assert( false === $r_mb_bad['ok'] && ! t22_card_has_primary_update( t22_render_card() ), 'bad signature on both website and mirror manifest yields unavailable card without Update button' );

// Mirror manifest signature valid but IDs mismatched -> unavailable.
t22_serve_pair( t22_sign( $fresh_ptr ), $bad_m_env, array( 'mirror_m_env' => t22_sign( $rel_b5 ) ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'mismatched IDs on fallback mirror manifest rejected' );

// Pointer manifest_url on non-build path or untrusted host rejected even with valid signature.
$bad_murl_ptr = t22_ptr( $rel_m, 'alpha', 502, array( 'manifest_url' => 'https://sagnis.org/updates/manual/alpha.json' ) );
t22_serve_pair( t22_sign( $bad_murl_ptr ), t22_sign( $rel_m ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( t22_sign( $bad_murl_ptr ) ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'signed pointer with manifest_url on /updates/manual/ path rejected by #92 path check' );
$evil_murl_ptr = t22_ptr( $rel_m, 'alpha', 503, array( 'manifest_url' => 'https://evil.example/updates/builds/' . $rel_m['artifact_version'] . '.json' ) );
t22_serve_pair( t22_sign( $evil_murl_ptr ), t22_sign( $rel_m ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 200, t22_json( t22_sign( $evil_murl_ptr ) ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], 'signed pointer with unallowlisted manifest_url host rejected' );

// ============================================================================
// 6. Yanks, minimum safe policy, PHP requirement gates.
// ============================================================================
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';

// Candidate yanked -> never offered.
$rel_y = t22_rel( '1.6.0', '20261223210000', 100 );
$ptr_y = t22_ptr( $rel_y, 'alpha', 601, array( 'yanked_builds' => array( $rel_y['artifact_version'] ) ) );
t22_serve_pair( t22_sign( $ptr_y ), t22_sign( $rel_y ) );
$r_y = sagnis_get_release_status( true, 'alpha' );
t22_assert( true === $r_y['ok'] && false === $r_y['policy_allowed'] && 'unavailable' === $r_y['state'] && 'candidate_yanked' === $r_y['reason'], 'yanked candidate artifact never offered' );
$html_y = t22_render_card();
t22_assert( false !== strpos( $html_y, 'notice-info' ) && ! t22_card_has_primary_update( $html_y ) && false === strpos( $html_y, 'button-primary' ), 'yanked candidate card is neutral with no Update button' );

// Installed build yanked -> warning banner shown even when no newer build offered.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$GLOBALS['installed_version'] = '1.6.0';
$GLOBALS['installed_build_id'] = '20261223210000';
sagnis_reset_build_info_cache();
t22_serve_pair( t22_sign( $ptr_y ), t22_sign( $rel_y ) );
sagnis_get_release_status( true, 'alpha' );
$html_iy = t22_render_card();
t22_assert( false !== strpos( $html_iy, 'sagnis-policy-warning' ) && false !== strpos( $html_iy, 'yanked' ) && ! t22_card_has_primary_update( $html_iy ), 'yanked installed build triggers warning without offering yanked build' );

// Installed build yanked while newer allowed build exists -> warning + allowed Update button.
$rel_y2 = t22_rel( '1.6.1', '20261223220000', 101 );
$ptr_y2 = t22_ptr( $rel_y2, 'alpha', 602, array( 'yanked_builds' => array( $rel_y['artifact_version'] ) ) );
t22_serve_pair( t22_sign( $ptr_y2 ), t22_sign( $rel_y2 ) );
$r_y2 = sagnis_get_release_status( true, 'alpha' );
t22_assert( 'available' === $r_y2['state'] && true === $r_y2['installed_yanked'], 'newer allowed signed build offered to site with yanked installed build' );
t22_assert( false !== strpos( t22_render_card(), 'sagnis-policy-warning' ) && t22_card_has_primary_update( t22_render_card() ), 'yanked installed warning and allowed newer Update button coexist' );

// minimum_safe_version blocks older candidate.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$ptr_msv = t22_ptr( $rel_y, 'alpha', 603, array( 'minimum_safe_version' => '1.7.0' ) );
t22_serve_pair( t22_sign( $ptr_msv ), t22_sign( $rel_y ) );
$r_msv = sagnis_get_release_status( true, 'alpha' );
t22_assert( false === $r_msv['policy_allowed'] && 'minimum_safe_version' === $r_msv['reason'] && ! t22_card_has_primary_update( t22_render_card() ), 'candidate below minimum_safe_version blocked without Update button' );

// minimum_safe_version below candidate but above installed -> offer + installed warning.
$rel_msv_new = t22_rel( '1.8.0', '20261223221000', 102 );
$ptr_msv2 = t22_ptr( $rel_msv_new, 'alpha', 604, array( 'minimum_safe_version' => '1.7.0' ) );
t22_serve_pair( t22_sign( $ptr_msv2 ), t22_sign( $rel_msv_new ) );
$r_msv2 = sagnis_get_release_status( true, 'alpha' );
t22_assert( 'available' === $r_msv2['state'] && ! empty( $r_msv2['installed_below_minimum_safe'] ), 'candidate satisfying minimum_safe_version offered with below-min installed warning' );

// minimum_safe_sequence above pointer sequence blocks candidate.
$ptr_mss = t22_ptr( $rel_msv_new, 'alpha', 605, array( 'minimum_safe_sequence' => 9999 ) );
t22_serve_pair( t22_sign( $ptr_mss ), t22_sign( $rel_msv_new ) );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['policy_allowed'], 'minimum_safe_sequence above pointer sequence blocks candidate' );

// PHP requirement too high -> informational notice without Update button.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$rel_php = t22_rel( '2.0.0', '20261223230000', 110, array( 'requires_php' => '99.0' ) );
t22_serve_pair( t22_sign( t22_ptr( $rel_php, 'alpha', 701 ) ), t22_sign( $rel_php ) );
$r_php = sagnis_get_release_status( true, 'alpha' );
t22_assert( true === $r_php['ok'] && false === $r_php['php_ok'] && 'unavailable' === $r_php['state'] && 'requires_php' === $r_php['reason'], 'PHP-too-low candidate marked unavailable php-blocked state' );
$html_php = t22_render_card();
t22_assert( false !== strpos( $html_php, 'requires PHP 99.0' ) && ! t22_card_has_primary_update( $html_php ) && false === strpos( $html_php, 'button-primary' ), 'PHP-too-low card shows informational PHP notice without Update button' );

// ============================================================================
// 7. Sequence anti-replay rules and per-pointer-key isolation.
// ============================================================================
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$rel_s1 = t22_rel( '1.10.0', '20261224010000', 120 );
$rel_s2 = t22_rel( '1.11.0', '20261224020000', 121 );

// Seed last_seq 100 via real verified fetch.
t22_serve_pair( t22_sign( t22_ptr( $rel_s1, 'alpha', 100 ) ), t22_sign( $rel_s1 ) );
t22_assert( true === sagnis_get_release_status( true, 'alpha' )['ok'] && 100 === get_option( 'sagnis_last_seq_alpha' ), 'initial sequence 100 persisted' );

// Lower sequence 99 on force refresh: HTTP happens (TTL bypassed) but replay rejected.
$GLOBALS['http_calls'] = array();
t22_serve_pair( t22_sign( t22_ptr( $rel_s2, 'alpha', 99 ) ), t22_sign( $rel_s2 ) );
$r_seq99 = sagnis_get_release_status( true, 'alpha' );
t22_assert( count( $GLOBALS['http_calls'] ) >= 1 && false === $r_seq99['ok'] && 'sagnis_update_replay_sequence' === $r_seq99['reason'], 'force-refresh bypasses time cache but rejects lower sequence pointer' );
t22_assert( 100 === get_option( 'sagnis_last_seq_alpha' ), 'rejected lower sequence never overwrites last-seen option' );

// Equal sequence 100 with DIFFERENT target -> rejected.
t22_serve_pair( t22_sign( t22_ptr( $rel_s2, 'alpha', 100 ) ), t22_sign( $rel_s2 ) );
$r_eq_diff = sagnis_get_release_status( true, 'alpha' );
t22_assert( false === $r_eq_diff['ok'] && 'sagnis_update_replay_target_mismatch' === $r_eq_diff['reason'], 'equal sequence with different target build rejected as replay' );

// Equal sequence 100 with IDENTICAL target -> accepted on forced cache refresh.
$GLOBALS['http_calls'] = array();
$rel_s1_renew = t22_rel( '1.10.0', '20261224010000', 120 );
t22_serve_pair( t22_sign( t22_ptr( $rel_s1_renew, 'alpha', 100 ) ), t22_sign( $rel_s1_renew ) );
$r_eq_same = sagnis_get_release_status( true, 'alpha' );
t22_assert( true === $r_eq_same['ok'] && count( $GLOBALS['http_calls'] ) >= 1, 'equal sequence with identical target accepted on cache refresh' );

// Also rejected for equal-seq different target on normal TTL-expired path (not only force).
$GLOBALS['transients'][ sagnis_release_cache_key( 'alpha' ) ]['checked_at'] = time() - 5000;
t22_serve_pair( t22_sign( t22_ptr( $rel_s2, 'alpha', 100 ) ), t22_sign( $rel_s2 ) );
t22_assert( false === sagnis_get_release_status( false, 'alpha' )['ok'], 'TTL-expired normal refresh also enforces equal-sequence target identity' );

// Higher sequence same target (policy refresh / renewal) -> accepted and persisted.
$ptr_renew101 = t22_ptr( $rel_s1, 'alpha', 101, array( 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() - 10 ), 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', time() + 1200000 ) ) );
t22_serve_pair( t22_sign( $ptr_renew101 ), t22_sign( $rel_s1 ) );
$r_seq101 = sagnis_get_release_status( true, 'alpha' );
t22_assert( true === $r_seq101['ok'] && 101 === get_option( 'sagnis_last_seq_alpha' ) && false === $GLOBALS['autoload_writes']['sagnis_last_seq_alpha'], 'higher sequence policy renewal accepted and persisted non-autoloaded' );

// Higher sequence new target -> accepted, higher sequence still rejects older after switch back.
t22_serve_pair( t22_sign( t22_ptr( $rel_s2, 'alpha', 105 ) ), t22_sign( $rel_s2 ) );
t22_assert( true === sagnis_get_release_status( true, 'alpha' )['ok'] && 105 === get_option( 'sagnis_last_seq_alpha' ), 'sequence 105 accepted and persisted' );

// Switch to beta channel: independent sequence option keys.
$rel_b = t22_rel( '1.20.0', '20261224030000', 130 );
t22_serve_pair( t22_sign( t22_ptr( $rel_b, 'beta', 900 ) ), t22_sign( $rel_b ) );
$GLOBALS['options']['sagnis_update_channel'] = 'beta';
$r_b_seq = sagnis_get_release_status( true, 'beta' );
t22_assert( true === $r_b_seq['ok'] && 900 === get_option( 'sagnis_last_seq_beta' ) && 105 === get_option( 'sagnis_last_seq_alpha' ), 'beta sequence counter independent of alpha counter' );

// Switch back to alpha: beta's 900 sequence does NOT trip alpha's anti-replay counter.
$rel_a_next = t22_rel( '1.12.0', '20261224040000', 122 );
t22_serve_pair( t22_sign( t22_ptr( $rel_a_next, 'alpha', 106 ) ), t22_sign( $rel_a_next ) );
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
t22_assert( true === sagnis_get_release_status( true, 'alpha' )['ok'] && 106 === get_option( 'sagnis_last_seq_alpha' ), 'switching back to alpha uses alpha sequence counter and accepts seq 106' );

// Beta pointer fetched explicitly via channel param never overwrites selected option.
sagnis_get_release_status( true, 'beta' );
t22_assert( 'alpha' === get_option( 'sagnis_update_channel' ), 'status fetches never rewrite explicit channel option' );

// Stable default uses `stable` pointer and `sagnis.stable_line_pointer` selects line pointer deterministically.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'stable';
$sel_stable = sagnis_update_client_pointer_selection( 'stable' );
t22_assert( 'stable' === $sel_stable['pointer_key'] && null === $sel_stable['line'], 'stable defaults to current stable pointer without network line guessing' );
add_filter( 'sagnis.stable_line_pointer', static fn() => '1.0' );
$sel_line = sagnis_update_client_pointer_selection( 'stable' );
t22_assert( 'stable-1.0' === $sel_line['pointer_key'] && '1.0' === $sel_line['line'] && 'https://sagnis.org/updates/channels/stable-1.0.json' === sagnis_update_client_pointer_url( 'stable-1.0' ), 'sagnis.stable_line_pointer filter selects stable-1.0 line pointer' );
$rel_line = t22_rel( '1.0.5', '20261224050000', 140, array( 'stable_plain' => true ) );
$ptr_line = t22_ptr( $rel_line, 'stable', 700, array( 'line' => '1.0' ) );
t22_serve_pair( t22_sign( $ptr_line ), t22_sign( $rel_line ), array( 'pointer_key' => 'stable-1.0' ) );
$r_line = sagnis_get_release_status( true, 'stable' );
t22_assert( true === $r_line['ok'] && 'stable-1.0' === $r_line['pointer_key'] && 'https://sagnis.org/updates/channels/stable-1.0.json' === $GLOBALS['http_calls'][0]['url'], 'maintenance line pointer fetched from stable-1.0.json and verified' );
t22_assert( 700 === get_option( 'sagnis_last_seq_stable-1.0' ) && ! isset( $GLOBALS['options']['sagnis_last_seq_stable'] ), 'line pointer sequence stored under isolated stable-1.0 option key' );

// Wrong line on stable-1.0 pointer rejected.
$ptr_wrong_line = t22_ptr( $rel_line, 'stable', 701, array( 'line' => '1.1' ) );
t22_serve_pair( t22_sign( $ptr_wrong_line ), t22_sign( $rel_line ), array( 'pointer_key' => 'stable-1.0' ) );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'stable-1.0' ) ] = http_response( 200, t22_json( t22_sign( $ptr_wrong_line ) ) );
t22_assert( false === sagnis_get_release_status( true, 'stable' )['ok'], 'line mismatch on stable-1.0 pointer rejected' );

// Invalid line filter return falls back to `stable` pointer key.
clear22_filter( 'sagnis.stable_line_pointer' );
add_filter( 'sagnis.stable_line_pointer', static fn() => 'invalid!' );
$sel_bad_line = sagnis_update_client_pointer_selection( 'stable' );
t22_assert( 'stable' === $sel_bad_line['pointer_key'] && null === $sel_bad_line['line'], 'invalid sagnis.stable_line_pointer filter value falls back to stable pointer' );

// ============================================================================
// 8. Cache signature re-verification on read, tamper detection, 304 ETag, TTL, force-check.
// ============================================================================
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$rel_c = t22_rel( '1.13.0', '20261224060000', 150 );
t22_serve_pair( t22_sign( t22_ptr( $rel_c, 'alpha', 801 ) ), t22_sign( $rel_c ), array( 'p_etag' => '"etag-cache-p"', 'm_etag' => '"etag-cache-m"' ) );
$prime = sagnis_get_release_status( true, 'alpha' );
$ck = sagnis_release_cache_key( 'alpha' );
t22_assert( true === $prime['ok'] && is_array( sagnis_get_cached_release_status( 'alpha' ) ), 'warm cache primed and verified on read' );

// Tamper cached manifest sha256 -> cached read invalidated, never forged offer.
$GLOBALS['transients'][$ck]['manifest']['sha256'] = str_repeat( '0', 64 );
t22_assert( null === sagnis_get_cached_release_status( 'alpha' ), 'tampered cached manifest sha256 invalidates cache read' );

// Tamper cached package_url in manifest envelope -> signature fails -> unavailable without network.
t22_serve_pair( t22_sign( t22_ptr( $rel_c, 'alpha', 801 ) ), t22_sign( $rel_c ), array( 'p_etag' => '"etag-cache-p"', 'm_etag' => '"etag-cache-m"' ) );
t22_assert( true === sagnis_get_release_status( true, 'alpha' )['ok'], 're-primed positive cache before package_url tamper test' );
$GLOBALS['transients'][$ck]['manifest_envelope']['payload']['package_url'] = 'https://evil.example/pwn.zip';
$GLOBALS['http_routes']['https://sagnis.org/updates/channels/alpha.json'] = http_response( 500, '' );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 500, '' );
$r_tam_c1 = sagnis_get_release_status( false, 'alpha' );
t22_assert( false === $r_tam_c1['ok'] && ! t22_card_has_primary_update( t22_render_card() ), 'tampered cached package_url fails closed to unavailable without forged offer' );

$reprime_c = static function () use ( $rel_c, $ck ) {
	t22_serve_pair( t22_sign( t22_ptr( $rel_c, 'alpha', 801 ) ), t22_sign( $rel_c ), array( 'p_etag' => '"etag-cache-p"', 'm_etag' => '"etag-cache-m"' ) );
	$r = sagnis_get_release_status( true, 'alpha' );
	t22_assert( true === $r['ok'] && is_array( $r['manifest'] ) && isset( $GLOBALS['transients'][$ck]['manifest'] ), 'cache re-primed with verified positive status' );
};

// Tamper cached top-level summary `latest` version -> cache read returns null.
$reprime_c();
$GLOBALS['transients'][$ck]['latest']['version'] = '99.99.99';
t22_assert( null === sagnis_get_cached_release_status( 'alpha' ), 'tampered cached latest version detected by summary integrity check' );

// Tamper cached pointer envelope channel/version -> rejected.
$reprime_c();
$GLOBALS['transients'][$ck]['pointer_envelope']['payload']['version'] = '8.8.8';
t22_assert( null === sagnis_get_cached_release_status( 'alpha' ), 'tampered cached pointer envelope payload rejected by signature re-verification' );

// Tamper top-level cached manifest version (outside envelope) -> rejected.
$reprime_c();
$GLOBALS['transients'][$ck]['manifest']['version'] = '8.8.8';
t22_assert( null === sagnis_get_cached_release_status( 'alpha' ), 'tampered cached manifest version field invalidates cache' );

// 304 ETag revalidation on pointer and manifest re-verifies cached envelopes.
$reprime_c();
$GLOBALS['http_calls'] = array();
// Age cache past 1800s TTL so normal read revalidates via ETag.
$GLOBALS['transients'][$ck]['checked_at'] = time() - 1900;
$ptr_url = 'https://sagnis.org/updates/channels/alpha.json';
$man_url = $prime['manifest']['version'] ? 'https://sagnis.org/updates/builds/' . $rel_c['artifact_version'] . '.json' : '';
$ptr_env_c = t22_sign( t22_ptr( $rel_c, 'alpha', 801 ) );
$rel_c_env = t22_sign( $rel_c );
$GLOBALS['http_routes'][$ptr_url] = route_queue( array( http_response( 304, '', array( 'etag' => '"etag-cache-p"' ) ) ) );
$GLOBALS['http_routes'][$man_url] = route_queue( array( http_response( 304, '', array( 'etag' => '"etag-cache-m"' ) ) ) );
// Mirror routes return 500 so test fails if primary 304 wasn't accepted.
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 500, '' );
$GLOBALS['http_routes'][ sagnis_update_client_manifest_mirror_url( $rel_c['artifact_version'] ) ] = http_response( 500, '' );
$r_304 = sagnis_get_release_status( false, 'alpha' );
t22_assert( true === $r_304['ok'] && 'available' === $r_304['state'], 'HTTP 304 ETag responses on pointer and manifest revalidate cached verified envelopes' );
t22_assert( '"etag-cache-p"' === ( $GLOBALS['http_calls'][0]['args']['headers']['If-None-Match'] ?? '' ), 'If-None-Match sent with cached pointer ETag on revalidation' );
t22_assert( '"etag-cache-m"' === ( $GLOBALS['http_calls'][1]['args']['headers']['If-None-Match'] ?? '' ), 'If-None-Match sent with cached manifest ETag on manifest fetch' );

// 304 when cache cleared -> cannot serve, falls back (mirror also 304 -> unavailable).
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$GLOBALS['http_routes'][$ptr_url] = http_response( 304, '' );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 304, '' );
t22_assert( false === sagnis_get_release_status( true, 'alpha' )['ok'], '304 with no cached envelope fails closed instead of inventing an offer' );

// TTL defaults and bounded filter behavior.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
t22_serve_pair( t22_sign( t22_ptr( $rel_c, 'alpha', 802 ) ), t22_sign( $rel_c ) );
sagnis_get_release_status( true, 'alpha' );
t22_assert( 1800 === $GLOBALS['transient_ttls'][ sagnis_release_cache_key( 'alpha' ) ], 'available offer cached 1800 seconds' );
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$GLOBALS['http_routes']['https://sagnis.org/updates/channels/alpha.json'] = http_response( 503, '' );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 503, '' );
sagnis_get_release_status( true, 'alpha' );
t22_assert( 1200 === $GLOBALS['transient_ttls'][ sagnis_release_cache_key( 'alpha' ) ], 'negative/error status cached 1200 seconds (within 15-20 min)' );
clear22_filter( 'sagnis.update_cache_ttl' );
add_filter( 'sagnis.update_cache_ttl', static fn() => 300 );
sagnis_get_release_status( true, 'alpha' );
t22_assert( 300 === $GLOBALS['transient_ttls'][ sagnis_release_cache_key( 'alpha' ) ], 'sagnis.update_cache_ttl filter overrides TTL to 300' );
add_filter( 'sagnis.update_cache_ttl', static fn() => 999999, 20 );
sagnis_get_release_status( true, 'alpha' );
t22_assert( 86400 === $GLOBALS['transient_ttls'][ sagnis_release_cache_key( 'alpha' ) ], 'sagnis.update_cache_ttl filter result bounded to maximum 86400' );
clear22_filter( 'sagnis.update_cache_ttl' );

// Cached read signature re-verified even when well within TTL: mutate envelope payload & keep valid shape.
sagnis_get_release_status( true, 'alpha' );
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
t22_serve_pair( t22_sign( t22_ptr( $rel_c, 'alpha', 803 ) ), t22_sign( $rel_c ) );
sagnis_get_release_status( true, 'alpha' );
$GLOBALS['transients'][$ck]['manifest_envelope']['payload']['size'] = 999;
t22_assert( null === sagnis_get_cached_release_status( 'alpha' ), 'in-TTL tamper of cached manifest envelope size rejected on cached read' );

// Force-check handler: capability + nonce action `sagnis-force-check` guards.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$rel_fc = t22_rel( '1.14.0', '20261224070000', 160 );
t22_serve_pair( t22_sign( t22_ptr( $rel_fc, 'alpha', 901 ) ), t22_sign( $rel_fc ) );
sagnis_get_release_status( true, 'alpha' );
$ck_fc = sagnis_release_cache_key( 'alpha' );
t22_assert( isset( $GLOBALS['transients'][$ck_fc] ), 'cache populated before force-check tests' );

$_GET['force-check'] = '1';
unset( $_GET['_wpnonce'] );
t22_assert( false === sagnis_release_handle_force_check() && isset( $GLOBALS['transients'][$ck_fc] ), 'force-check without nonce is rejected safely and cache preserved' );

$_GET['_wpnonce'] = wp_create_nonce( 'wrong-action' );
t22_assert( false === sagnis_release_handle_force_check() && isset( $GLOBALS['transients'][$ck_fc] ), 'force-check with nonce for wrong action rejected' );

$GLOBALS['caps']['update_core'] = false;
$_GET['_wpnonce'] = wp_create_nonce( 'sagnis-force-check' );
t22_assert( false === sagnis_release_handle_force_check() && isset( $GLOBALS['transients'][$ck_fc] ), 'force-check without update_core capability rejected even with valid nonce' );
$GLOBALS['caps']['update_core'] = true;

$_GET['_wpnonce'] = wp_create_nonce( 'sagnis-force-check' );
$http_before_fc = count( $GLOBALS['http_calls'] );
t22_assert( true === sagnis_release_handle_force_check() && null === sagnis_get_cached_release_status( 'alpha' ) && count( $GLOBALS['http_calls'] ) === $http_before_fc, 'valid nonce force-check clears cache without performing unverified bypass' );
unset( $_GET['force-check'], $_GET['_wpnonce'] );

// UI force-check link includes nonce and triggers refresh flow when URL visited.
$html_fc_link = t22_render_card();
t22_assert( false !== strpos( $html_fc_link, 'force-check=1' ) && in_array( 'sagnis-force-check', $GLOBALS['nonce_url_actions'], true ), 'card renders nonce-protected force-check link using sagnis-force-check action' );

// Force-check refresh still rejects replay of lower sequence.
sagnis_get_release_status( false, 'alpha' ); // warm seq 901 cache.
$rel_fc_old = t22_rel( '1.0.1', '20261224070100', 161 );
t22_serve_pair( t22_sign( t22_ptr( $rel_fc_old, 'alpha', 900 ) ), t22_sign( $rel_fc_old ) );
$_GET['force-check'] = '1';
$_GET['_wpnonce'] = wp_create_nonce( 'sagnis-force-check' );
sagnis_release_handle_force_check();
$r_fc_after = sagnis_get_release_status( false, 'alpha' );
t22_assert( false === $r_fc_after['ok'] && ! t22_card_has_primary_update( t22_render_card() ), 'nonce force-check refetch still enforces sequence anti-replay and offers no stale build' );
unset( $_GET['force-check'], $_GET['_wpnonce'] );

// ============================================================================
// 9. Unset channel, origin default channel, stock/custom modes, upstream blocks.
// ============================================================================
t22_clean_state();
$GLOBALS['http_routes']['https://sagnis.org/updates/channels/alpha.json'] = http_response( 200, t22_json( t22_sign( t22_ptr( $rel_c, 'alpha', 804 ) ) ) );
$unset_st = sagnis_get_release_status();
t22_assert( true === $unset_st['channel_unset'] && false === $unset_st['ok'] && 0 === count( $GLOBALS['http_calls'] ) && 0 === count( $GLOBALS['transients'] ), 'unknown-origin unset channel status makes zero HTTP calls and writes no cache' );
$html_unset = t22_render_card();
t22_assert( false !== strpos( $html_unset, 'Choose how quickly you want new Sagnis features.' ) && ! t22_card_has_primary_update( $html_unset ) && 0 === count( $GLOBALS['http_calls'] ), 'unset channel UI prompt shows selector and zero offers with zero HTTP' );

// Origin-defaulted Alpha (#128): fresh install with channel_origin alpha and NO option gets signed offer automatically.
$GLOBALS['installed_channel_origin'] = 'alpha';
sagnis_reset_build_info_cache();
t22_serve_pair( t22_sign( t22_ptr( $rel_c, 'alpha', 805 ) ), t22_sign( $rel_c ) );
$html_origin_offer = t22_render_card();
t22_assert( 'alpha' === sagnis_get_update_channel() && 'origin' === sagnis_update_channel_source(), 'origin alpha resolves to alpha effective channel' );
t22_assert( ! array_key_exists( 'sagnis_update_channel', $GLOBALS['options'] ), 'origin default never writes sagnis_update_channel option implicitly' );
t22_assert( t22_card_has_primary_update( $html_origin_offer ) && false !== strpos( $html_origin_offer, 'Receiving update offers from the Alpha channel by default' ), 'Alpha-origin fresh install automatically receives signed Alpha offer with default explanation' );

// Stock and custom neutral cards: functional local Update button on offer, zero Sagnis/GitHub links.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
t22_serve_pair( t22_sign( t22_ptr( $rel_c, 'alpha', 806 ) ), t22_sign( $rel_c ) );
sagnis_get_release_status( true, 'alpha' );

add_filter( 'sagnis.branding_mode', static fn() => 'stock' );
sagnis_reset_branding_theme_cache();
$http_before_stock = count( $GLOBALS['http_calls'] );
$html_stock_avail = t22_render_card();
t22_assert( count( $GLOBALS['http_calls'] ) === $http_before_stock, 'stock card served from verified cache without HTTP' );
t22_assert( t22_card_has_primary_update( $html_stock_avail ) && false !== strpos( $html_stock_avail, '1.13.0' ) && false !== strpos( $html_stock_avail, 'Alpha' ), 'stock available card shows accurate target and functional local Update button' );
t22_assert( false === strpos( $html_stock_avail, 'sagnis.org' ) && false === strpos( $html_stock_avail, 'github.com' ) && false === strpos( $html_stock_avail, 'downloads.wordpress.org' ), 'stock available card has zero sagnis.org, github.com or wp.org links' );

// Stock unavailable card from valid negative cache has zero Sagnis links and no offer button.
delete_site_transient( sagnis_release_cache_key( 'alpha' ) );
$GLOBALS['http_routes']['https://sagnis.org/updates/channels/alpha.json'] = http_response( 503, '' );
$GLOBALS['http_routes'][ sagnis_update_client_pointer_mirror_url( 'alpha' ) ] = http_response( 503, '' );
sagnis_get_release_status( true, 'alpha' );
$html_stock_down = t22_render_card();
t22_assert( false !== strpos( $html_stock_down, 'Core Updates' ) && ! t22_card_has_primary_update( $html_stock_down ) && false === strpos( $html_stock_down, 'sagnis.org' ) && false === strpos( $html_stock_down, 'github.com' ), 'stock unavailable card neutral with zero external promo links' );
clear22_filter( 'sagnis.branding_mode' );
sagnis_reset_branding_theme_cache();

// Custom branding mode with temp fixture root.
$custom_root = sys_get_temp_dir() . '/sagnis-i22-brand-' . getmypid();
mkdir( $custom_root . '/acme', 0777, true );
file_put_contents( $custom_root . '/acme/theme.json', '{"brand_name":"Acme Custom"}' );
add_filter( 'sagnis.branding_root_dir', static fn() => $custom_root );
add_filter( 'sagnis.branding_mode', static fn() => 'acme' );
sagnis_reset_branding_theme_cache();

t22_serve_pair( t22_sign( t22_ptr( $rel_c, 'alpha', 807 ) ), t22_sign( $rel_c ) );
sagnis_get_release_status( true, 'alpha' );
$html_custom_avail = t22_render_card();
t22_assert( t22_card_has_primary_update( $html_custom_avail ) && false === strpos( $html_custom_avail, 'sagnis.org' ) && false === strpos( $html_custom_avail, 'github.com' ) && false === strpos( $html_custom_avail, 'sagnis-logo' ), 'custom available card has local Update button and zero Sagnis/GitHub links or logos' );
clear22_filter( 'sagnis.branding_mode' );
clear22_filter( 'sagnis.branding_root_dir' );
sagnis_reset_branding_theme_cache();
unlink( $custom_root . '/acme/theme.json' );
rmdir( $custom_root . '/acme' );
rmdir( $custom_root );

// Disable filter prevents all HTTP.
t22_clean_state();
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
add_filter( 'sagnis.disable_release_check', static fn() => true );
$dis = sagnis_get_release_status( true, 'alpha' );
t22_assert( ! empty( $dis['disabled'] ) && false === $dis['ok'] && 0 === count( $GLOBALS['http_calls'] ), 'sagnis.disable_release_check filter prevents network calls' );
clear22_filter( 'sagnis.disable_release_check' );

// Upstream wp.org protections remain 100% active.
$offers = sagnis_pre_site_transient_update_core( false );
t22_assert( is_array( $offers->updates ) && 0 === count( $offers->updates ) && '7.2' === $offers->version_checked && true === $offers->sagnis_manual_only, 'update_core transient stays empty offers with WP compatibility version_checked' );
t22_assert( is_wp_error( apply_filters( 'pre_http_request', false, array(), 'https://api.wordpress.org/core/version-check/1.7/?version=7.2' ) ), 'wp.org core version-check pre_http_request block active' );
t22_assert( false === apply_filters( 'pre_http_request', false, array(), 'https://sagnis.org/updates/channels/alpha.json' ), 'pre_http_request version-check block does not block sagnis.org signed pointers' );
t22_assert( is_wp_error( apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/release/wordpress-7.2.1.zip', null, array() ) ), 'upstream /release/ core ZIP download blocked' );
t22_assert( false === apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/plugin/akismet.5.7.2.zip', null, array() ), 'plugin package downloads from wp.org still allowed' );
t22_assert( false === apply_filters( 'auto_update_core', true ) && false === apply_filters( 'allow_major_auto_core_updates', true ), 'auto_update_core and major auto updates stay disabled' );

// Release pipeline verify-discovery.php compatibility for prerelease and stable fixtures.
$tmp_vd = sys_get_temp_dir() . '/sagnis-i22-vd-' . getmypid();
mkdir( $tmp_vd, 0777, true );
foreach ( array(
	array( 'alpha', '1.0.0', '20261224080000' ),
	array( 'stable', '1.2.3', '' ),
) as $case ) {
	list( $ch, $base, $bid ) = $case;
	$art = $bid !== '' ? $base . '-build.' . $bid : $base;
	$tag = 'v' . $art;
	$zip = 'https://github.com/sagnis/sagnis-dev/releases/download/' . $tag . '/sagnis-' . $art . '.zip';
	$rel_json = array(
		'tag_name' => $tag, 'draft' => false, 'prerelease' => 'stable' !== $ch,
		'assets' => array(
			array( 'name' => 'sagnis-' . $art . '.zip', 'browser_download_url' => $zip ),
			array( 'name' => 'sagnis-' . $art . '.zip.sha256', 'browser_download_url' => $zip . '.sha256' ),
		),
	);
	file_put_contents( $tmp_vd . '/release.json', json_encode( $rel_json ) );
	file_put_contents( $tmp_vd . '/sum.txt', str_repeat( 'a', 64 ) . '  sagnis-' . $art . ".zip\n" );
	$out_vd = array();
	exec( 'php tests/release/verify-discovery.php ' . escapeshellarg( $tmp_vd . '/release.json' ) . ' ' . escapeshellarg( $tmp_vd . '/sum.txt' ) . ' ' . escapeshellarg( $base ) . ' ' . escapeshellarg( $art ) . ' ' . escapeshellarg( $ch ) . ' 2>&1', $out_vd, $rc_vd );
	t22_assert( 0 === $rc_vd, 'tests/release/verify-discovery.php compatibility for ' . $ch . ': ' . implode( ' ', $out_vd ) );
}
unlink( $tmp_vd . '/release.json' );
unlink( $tmp_vd . '/sum.txt' );
rmdir( $tmp_vd );

echo "Signed exact-channel update client #94 tests passed ({$GLOBALS['tests_run']} assertions).\n";
