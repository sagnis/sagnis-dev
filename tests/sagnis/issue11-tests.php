<?php
/**
 * Standalone tests for Sagnis call-home elimination and outbound data minimization (issue #11).
 *
 * Run with: php tests/sagnis/issue11-tests.php
 *
 * Uses an HTTP spy registered via pre_http_request at a late priority (9999) that only
 * sees requests that survived all Sagnis blocking filters and would hit the network.
 * A separate attempt log records every URL passed into the HTTP API before filters run,
 * so tests can also prove certain endpoints are never even attempted (e.g. checksums
 * and Serve Happy during dashboard/Site Health execution). No real network traffic is made.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$GLOBALS['wp_version']          = '7.2';
$GLOBALS['required_php_version'] = '7.4';
$GLOBALS['tests_run']           = 0;
$GLOBALS['registered_filters']  = array();
$GLOBALS['current_filter_stack'] = array();
$GLOBALS['doing_cron']          = false;
$GLOBALS['doing_ajax']          = false;
$GLOBALS['user_caps']           = array(
	'import'                 => true,
	'update_core'            => true,
	'view_site_health_checks' => true,
);
$GLOBALS['site_transients']     = array();
$GLOBALS['site_options']        = array();
$GLOBALS['removed_meta_boxes']  = array();
$GLOBALS['http_attempt_log']    = array();
$GLOBALS['network_spy_log']     = array();
$GLOBALS['gettext_depth']       = 0;

// Distinctive non-public URL markers so leaks in UA, headers, body, or query are obvious.
define( 'TEST_HOME_URL', 'https://private-home-marker.example.test/nested/site' );
define( 'TEST_SITE_URL', 'https://private-siteurl-marker.example.test/inner' );
define( 'TEST_BROWSER_UA', 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 Chrome/130.0.0.0 Safari/537.36' );

function __test_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
	++$GLOBALS['tests_run'];
}

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['registered_filters'][] = array( $tag, $callback, $priority, $accepted_args );
	return true;
}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function apply_filters( $tag, $value, ...$args ) {
	$matching = array();
	foreach ( $GLOBALS['registered_filters'] as $entry ) {
		if ( $entry[0] === $tag ) {
			$matching[] = $entry;
		}
	}

	usort(
		$matching,
		static function ( $a, $b ) {
			return $a[2] <=> $b[2];
		}
	);

	$GLOBALS['current_filter_stack'][] = $tag;
	foreach ( $matching as $entry ) {
		$accepted  = max( 1, (int) $entry[3] );
		$call_args = array_merge( array( $value ), array_slice( $args, 0, $accepted - 1 ) );
		$value     = call_user_func_array( $entry[1], $call_args );
	}
	array_pop( $GLOBALS['current_filter_stack'] );

	return $value;
}

function do_action( $tag, ...$args ) {
	apply_filters( $tag, $args ? array_shift( $args ) : null );
}

function current_filter() {
	return end( $GLOBALS['current_filter_stack'] ) ?: '';
}

function has_filter( $tag, $callback = false ) {
	foreach ( $GLOBALS['registered_filters'] as $entry ) {
		if ( $entry[0] === $tag && ( false === $callback || $entry[1] === $callback ) ) {
			return $entry[2];
		}
	}
	return false;
}

// Translation stubs with a hard recursion guard. __() runs the gettext filter so
// recursion bugs inside gettext callbacks surface immediately.
function __test_translate_raw( $text ) {
	return $text;
}

function __( $text, $domain = 'default' ) {
	unset( $domain );
	if ( ++$GLOBALS['gettext_depth'] > 8 ) {
		--$GLOBALS['gettext_depth'];
		fwrite( STDERR, "gettext recursion guard tripped on: {$text}\n" );
		exit( 1 );
	}
	$translated = apply_filters( 'gettext', $text, $text );
	--$GLOBALS['gettext_depth'];
	return is_string( $translated ) ? $translated : $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return htmlspecialchars( __( $text, $domain ), ENT_QUOTES );
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_html_e( $text ) {
	echo esc_html( $text );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES );
}

function wp_kses_post( $text ) {
	return $text;
}

function wp_json_encode( $value ) {
	return json_encode( $value, JSON_UNESCAPED_UNICODE );
}

function wp_parse_url( $url, $component = -1 ) {
	return parse_url( (string) $url, $component );
}

function home_url( $path = '/' ) {
	return TEST_HOME_URL . $path;
}

function site_url( $path = '/' ) {
	return TEST_SITE_URL . $path;
}

function get_bloginfo( $show = 'name' ) {
	if ( 'version' === $show || 'wp_version' === $show ) {
		return '7.2';
	}
	return TEST_SITE_URL;
}

function admin_url( $path = '' ) {
	return TEST_SITE_URL . '/wp-admin/' . ltrim( $path, '/' );
}

function self_admin_url( $path = '' ) {
	return admin_url( $path );
}

function includes_url( $path = '' ) {
	return TEST_SITE_URL . '/wp-includes/' . ltrim( $path, '/' );
}

function rest_url( $path = '' ) {
	return TEST_SITE_URL . '/wp-json/' . ltrim( $path, '/' );
}

function wp_login_url() {
	return TEST_SITE_URL . '/wp-login.php';
}

function is_admin() {
	return ! empty( $GLOBALS['is_admin_request'] );
}

function is_network_admin() {
	return false;
}

function is_blog_admin() {
	return true;
}

function is_user_logged_in() {
	return true;
}

function current_user_can( $capability ) {
	return ! empty( $GLOBALS['user_caps'][ $capability ] );
}

function wp_doing_cron() {
	return ! empty( $GLOBALS['doing_cron'] );
}

function wp_doing_ajax() {
	return ! empty( $GLOBALS['doing_ajax'] );
}

function wp_installing() {
	return false;
}

function get_locale() {
	return ! empty( $GLOBALS['test_locale'] ) ? $GLOBALS['test_locale'] : 'de_DE';
}

function get_user_locale() {
	return get_locale();
}

function get_available_languages() {
	return array( 'de_DE', 'fr_FR', 'es_ES' );
}

function get_option( $name, $default = false ) {
	if ( 'active_plugins' === $name ) {
		return array( 'akismet/akismet.php' );
	}
	if ( 'stylesheet' === $name ) {
		return 'twentytwentyfour';
	}
	return $default;
}

function get_site_transient( $name ) {
	if ( isset( $GLOBALS['site_transients'][ $name ] ) ) {
		return apply_filters( "site_transient_{$name}", $GLOBALS['site_transients'][ $name ] );
	}
	$pre = apply_filters( "pre_site_transient_{$name}", false );
	if ( false !== $pre ) {
		return $pre;
	}
	return false;
}

function set_site_transient( $name, $value, $expiration = 0 ) {
	$GLOBALS['site_transients'][ $name ] = $value;
	return true;
}

function get_site_option( $name, $default = false ) {
	return $GLOBALS['site_options'][ $name ] ?? $default;
}

function get_user_option( $option, $user_id = 0 ) {
	return false;
}

function get_current_user_id() {
	return 1;
}

function wp_create_nonce( $action = -1 ) {
	return 'test-nonce';
}

function update_site_option( $option, $value ) {
	$GLOBALS['site_options'][ $option ] = $value;
	return true;
}

function update_user_meta( $user_id, $key, $value ) {
	return true;
}

function remove_meta_box( $id, $screen, $context ) {
	$GLOBALS['removed_meta_boxes'][] = array( $id, $screen, $context );
}

function remove_action( $tag, $callback, $priority = 10 ) {
	return true;
}

function wp_enqueue_style( $handle, $src = '', $deps = array(), $version = false, $media = 'all' ) {
}

function wp_next_scheduled( $hook ) {
	return false;
}

function wp_clear_scheduled_hook( $hook ) {
	return 1;
}

function wp_schedule_event( $timestamp, $recurrence, $hook ) {
	return true;
}

function wp_add_privacy_policy_content( $plugin_name, $policy_text ) {
}

class WP_Error {
	private $code;
	private $message;

	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}

	public function get_error_code() {
		return $this->code;
	}

	public function get_error_message() {
		return $this->message;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) ? ( $response['response']['code'] ?? '' ) : '';
}

function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) ? (string) ( $response['body'] ?? '' ) : '';
}

/**
 * Simulates core's WP_Http::request() flow:
 * defaults -> http_request_args -> pre_http_request -> transport (spy).
 * The transport stage never makes real HTTP calls; it returns a synthetic 200 response.
 */
function __test_wp_http_request( $method, $url, $args = array() ) {
	$defaults = array(
		'method'     => $method,
		'user-agent' => 'WordPress/7.2; ' . home_url( '/' ),
		'headers'    => array(),
		'body'       => null,
		'timeout'    => 5,
	);
	$parsed_args = array_merge( $defaults, $args );

	$GLOBALS['http_attempt_log'][] = array(
		'method' => $method,
		'url'    => $url,
	);

	$parsed_args = apply_filters( 'http_request_args', $parsed_args, $url );

	$pre = apply_filters( 'pre_http_request', false, $parsed_args, $url );
	if ( false !== $pre ) {
		return $pre;
	}

	// Transport reached: log full request that would go over the wire.
	$GLOBALS['network_spy_log'][] = array(
		'method' => $method,
		'url'    => $url,
		'args'   => $parsed_args,
	);

	$body = '';
	if ( str_contains( $url, '/plugins/update-check/' ) ) {
		$body = json_encode(
			array(
				'plugins'      => array(
					'akismet/akismet.php' => array( 'new_version' => '5.7.2', 'package' => 'https://downloads.wordpress.org/plugin/akismet.5.7.2.zip' ),
				),
				'no_update'    => array(),
				'translations' => array(),
			)
		);
	} elseif ( str_contains( $url, '/themes/update-check/' ) ) {
		$body = json_encode(
			array(
				'themes'       => array( 'twentytwentyfour' => array( 'new_version' => '1.6' ) ),
				'no_update'    => array(),
				'translations' => array(),
			)
		);
	} else {
		$body = '{"ok":true}';
	}

	return array(
		'headers'  => array(),
		'body'     => $body,
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'cookies'  => array(),
	);
}

function wp_remote_get( $url, $args = array() ) {
	return __test_wp_http_request( 'GET', $url, $args );
}

function wp_remote_post( $url, $args = array() ) {
	return __test_wp_http_request( 'POST', $url, $args );
}

function wp_remote_head( $url, $args = array() ) {
	return __test_wp_http_request( 'HEAD', $url, $args );
}

/**
 * Core-shaped checksum fetch (mirrors wp-admin/includes/update.php).
 */
function get_core_checksums( $version, $locale ) {
	$url      = 'http://api.wordpress.org/core/checksums/1.0/?' . http_build_query( compact( 'version', 'locale' ), '', '&' );
	$response = wp_remote_get( $url, array( 'timeout' => 3 ) );
	if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
		return false;
	}
	return json_decode( wp_remote_retrieve_body( $response ), true );
}

/**
 * Core-shaped browser check (mirrors dashboard.php's wp_check_browser_version).
 */
function wp_check_browser_version() {
	if ( empty( $_SERVER['HTTP_USER_AGENT'] ) ) {
		return false;
	}
	$key      = md5( $_SERVER['HTTP_USER_AGENT'] );
	$response = get_site_transient( 'browser_' . $key );
	if ( false === $response ) {
		$response = wp_remote_post(
			'http://api.wordpress.org/core/browse-happy/1.1/',
			array(
				'body'       => array( 'useragent' => $_SERVER['HTTP_USER_AGENT'] ),
				'user-agent' => 'WordPress/7.2; ' . home_url( '/' ),
			)
		);
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
	}
	return array( 'upgrade' => true );
}

/**
 * Core-shaped PHP version check (mirrors wp-admin/includes/misc.php).
 * Uses the php_check_<md5> site transient first and only contacts Serve Happy if false.
 */
function wp_check_php_version() {
	$version  = PHP_VERSION;
	$key      = md5( $version );
	$response = get_site_transient( 'php_check_' . $key );

	if ( false === $response ) {
		$url      = add_query_arg( 'php_version', $version, 'http://api.wordpress.org/core/serve-happy/1.0/' );
		$response = wp_remote_get( $url );
		if ( is_wp_error( $response ) || 200 !== wp_remote_retrieve_response_code( $response ) ) {
			return false;
		}
	}

	$response['is_lower_than_future_minimum'] = version_compare( $version, '8.0', '<' );
	return $response;
}

function add_query_arg( $key, $value, $url ) {
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . rawurlencode( $key ) . '=' . rawurlencode( $value );
}

/**
 * Core-shaped plugin update check sender (captures the body core builds before filters).
 */
function __test_send_core_plugin_update_check() {
	$plugins = array(
		'akismet/akismet.php'        => array(
			'Name'        => 'Akismet',
			'PluginURI'   => 'https://akismet.com/',
			'Version'     => '5.0',
			'Description' => 'Spam protection',
			'Author'      => 'Automattic',
			'AuthorURI'   => 'https://automattic.com/',
			'TextDomain'  => 'akismet',
			'DomainPath'  => '/',
			'Network'     => false,
			'RequiresWP'  => '5.8',
			'RequiresPHP' => '7.2',
			'UpdateURI'   => '',
		),
		'external-plugin/external.php' => array(
			'Name' => 'Commercial Plugin',
			'Version' => '2.0',
			'UpdateURI' => 'https://updates.commercial-vendor.example.com/' . home_url( '/' ),
		),
		'custom-plugin/plugin.php'  => array(
			'Name'        => 'Custom Inactive Plugin',
			'PluginURI'   => '',
			'Version'     => '1.2.3',
			'Description' => 'Internal description mentioning private business details',
			'Author'      => 'Internal Team',
			'AuthorURI'   => 'https://internal-corp.example.test/',
			'TextDomain'  => 'custom-plugin',
			'DomainPath'  => '',
			'Network'     => false,
			'RequiresWP'  => '6.0',
			'RequiresPHP' => '7.4',
			'UpdateURI'   => '',
		),
	);
	$translations = array(
		'akismet' => array(
			'de_DE' => array( 'language' => 'de_DE', 'PO-Revision-Date' => '2026-01-01 10:00+0000' ),
			'en_US' => array( 'language' => 'en_US' ),
		),
	);

	$options = array(
		'timeout'    => 5,
		'body'       => array(
			'plugins'      => wp_json_encode( compact( 'plugins' ) + array( 'active' => array( 'akismet/akismet.php' ) ) ),
			'translations' => wp_json_encode( $translations ),
			'locale'       => wp_json_encode( array( 'de_DE', 'fr_FR', 'es_ES' ) ),
			'all'          => wp_json_encode( true ),
			'update_stats' => wp_json_encode( array( 'update_success' => true, 'version_old' => '1.0', 'version_new' => '2.0' ) ),
		),
		'user-agent' => 'WordPress/' . wp_get_wp_version() . '; ' . home_url( '/' ),
		'headers'    => array( 'wp_install' => home_url( '/' ), 'wp_blog' => site_url( '/' ) ),
	);

	return wp_remote_post( 'http://api.wordpress.org/plugins/update-check/1.1/', $options );
}

function __test_send_core_theme_update_check() {
	$themes = array(
		'twentytwentyfour' => array(
			'Name'       => 'Twenty Twenty-Four',
			'Title'      => 'Twenty Twenty-Four',
			'Version'    => '1.0',
			'Author'     => 'the WordPress team',
			'Author URI' => 'https://wordpress.org/',
			'UpdateURI'  => '',
			'Template'   => '',
			'Stylesheet' => 'twentytwentyfour',
		),
		'external-theme' => array(
			'Name' => 'Commercial Theme',
			'Version' => '3.1',
			'UpdateURI' => 'https://updates.theme-vendor.example.com/',
		),
		'my-secret-child'  => array(
			'Name'       => 'Client Child Theme',
			'Version'    => '0.9',
			'Stylesheet' => 'my-secret-child',
			'Template'   => 'twentytwentyfour',
		),
	);
	$request = array( 'active' => 'twentytwentyfour', 'themes' => $themes );

	$options = array(
		'timeout'    => 5,
		'body'       => array(
			'themes'       => wp_json_encode( $request ),
			'translations' => wp_json_encode( array( 'twentytwentyfour' => array( 'de_DE' => array( 'PO-Revision-Date' => 'secret' ) ) ) ),
			'locale'       => wp_json_encode( array( 'de_DE' ) ),
			'update_stats' => wp_json_encode( array( 'update_success' => true ) ),
		),
		'user-agent' => 'WordPress/' . wp_get_wp_version() . '; ' . home_url( '/' ),
		'headers'    => array( 'WP_INSTALL' => home_url( '/' ), 'WP_BLOG' => site_url( '/' ) ),
	);

	return wp_remote_post( 'https://api.wordpress.org/themes/update-check/1.1/', $options );
}

function wp_get_wp_version() {
	global $wp_version;
	return $wp_version;
}

// Load the real Sagnis runtime bootstrap (includes includes modules, admin modules because is_admin()).
$GLOBALS['is_admin_request'] = true;
$GLOBALS['pagenow']          = 'index.php';
require ABSPATH . 'wp-includes/sagnis/bootstrap.php';

// --- 1. Registration and ordering checks ---
$http_args_filters = array();
foreach ( $GLOBALS['registered_filters'] as $entry ) {
	if ( 'http_request_args' === $entry[0] && is_string( $entry[1] ) ) {
		$http_args_filters[ $entry[1] ] = $entry[2];
	}
}
__test_assert( ( $http_args_filters['sagnis_filter_http_request_user_agent'] ?? null ) === 10, 'identity.php UA filter remains at priority 10.' );
__test_assert( ( $http_args_filters['sagnis_filter_wporg_http_request_args'] ?? null ) === 20, 'calls-home UA/payload filter runs at priority 20 after identity.php.' );
__test_assert( has_filter( 'pre_http_request', 'sagnis_block_core_version_http_requests' ) < has_filter( 'pre_http_request', 'sagnis_block_unnecessary_wporg_http_requests' ), 'Core version-check blocker stays first without conflict.' );

// Confirm none of the new issue #11 callbacks are attached to gettext.
foreach ( $GLOBALS['registered_filters'] as $entry ) {
	if ( 'gettext' === $entry[0] && is_string( $entry[1] ) && str_contains( $entry[1], 'calls_home' ) ) {
		__test_assert( false, 'No issue #11 gettext filter callbacks registered.' );
	}
}
__test_assert( true, 'gettext filter guard completed without recursion.' );

// --- 2. User-Agent and header privacy on *.wordpress.org vs non-WP.org ---
$ua_args = apply_filters(
	'http_request_args',
	array( 'user-agent' => 'WordPress/7.2; ' . home_url( '/' ), 'headers' => array( 'wp_install' => TEST_SITE_URL, 'WP_BLOG' => TEST_HOME_URL ) ),
	'https://api.wordpress.org/plugins/update-check/1.1/'
);
__test_assert( str_starts_with( $ua_args['user-agent'], 'Sagnis/' . sagnis_version() ), 'WordPress.org User-Agent starts with Sagnis version.' );
__test_assert( ! str_contains( $ua_args['user-agent'], '://' ) && ! str_contains( $ua_args['user-agent'], TEST_HOME_URL ), 'WordPress.org User-Agent contains no site URL.' );
__test_assert( empty( $ua_args['headers'] ), 'wp_install and wp_blog headers removed case-insensitively.' );

foreach ( array( 'https://wordpress.org/', 'http://www.wordpress.org/', 'https://downloads.wordpress.org/plugin/x.zip', 'https://planet.wordpress.org/' ) as $host_url ) {
	$headers_only = apply_filters( 'http_headers_useragent', 'WordPress/7.2; ' . home_url( '/' ), $host_url );
	__test_assert( ! str_contains( $headers_only, 'http' ) && str_starts_with( $headers_only, 'Sagnis/' ), "http_headers_useragent cleaned for {$host_url}." );
}

$non_wporg = apply_filters( 'http_request_args', array( 'user-agent' => 'MyCustomPlugin/3.1' ), 'https://api.example.com/data' );
__test_assert( 'MyCustomPlugin/3.1' === $non_wporg['user-agent'], 'Non-WordPress.org custom User-Agent left untouched.' );
__test_assert( 'WordPress/7.2; ' . home_url( '/' ) === apply_filters( 'http_headers_useragent', 'WordPress/7.2; ' . home_url( '/' ), 'https://api.example.com/' ), 'http_headers_useragent on non-WP.org unchanged.' );

// UA with explicit headers User-Agent override also gets cleaned.
$hdr_ua = apply_filters( 'http_request_args', array( 'user-agent' => 'Mozilla/5.0 Full Browser UA', 'headers' => array( 'User-Agent' => TEST_BROWSER_UA, 'wp_install' => '1' ) ), 'https://api.wordpress.org/plugins/info/1.2/' );
__test_assert( ! str_contains( $hdr_ua['user-agent'], 'Mozilla' ) && $hdr_ua['headers']['User-Agent'] === $hdr_ua['user-agent'], 'Full browser User-Agent never forwarded to wordpress.org in args or headers.' );

// --- 3. Narrow pre_http_request blocks vs required ecosystem endpoints ---
$reset_logs = static function () {
	$GLOBALS['http_attempt_log'] = array();
	$GLOBALS['network_spy_log']  = array();
};

$blocked_urls = array(
	array( 'GET', 'https://api.wordpress.org/core/checksums/1.0/?version=7.2&locale=en_US' ),
	array( 'GET', 'http://api.wordpress.org/core/checksums/1.0/?version=7.2&locale=de_DE' ),
	array( 'GET', 'https://api.wordpress.org/events/1.0/?ip=10.0.0.1&latitude=50&longitude=8&locale=en_US&number=5' ),
	array( 'GET', 'https://api.wordpress.org/core/serve-happy/1.0/?php_version=' . PHP_VERSION ),
	array( 'POST', 'https://api.wordpress.org/core/browse-happy/1.1/' ),
	array( 'GET', 'https://wordpress.org/news/feed/' ),
	array( 'GET', 'https://planet.wordpress.org/feed/' ),
);

foreach ( $blocked_urls as $item ) {
	$reset_logs();
	[$method, $url] = $item;
	$res = 'GET' === $method ? wp_remote_get( $url ) : wp_remote_post( $url );
	__test_assert( is_wp_error( $res ), "Blocked narrow endpoint returns WP_Error: {$url}" );
	__test_assert( count( $GLOBALS['network_spy_log'] ) === 0, "Zero requests reached HTTP transport for: {$url}" );
}

// core-updates.php version-check protection must remain intact and non-conflicting.
$reset_logs();
$vc = wp_remote_post( 'https://api.wordpress.org/core/version-check/1.7/?version=7.2' );
__test_assert( is_wp_error( $vc ) && 'sagnis_core_updates_disabled' === $vc->get_error_code(), 'core-updates.php version-check block still active with its original error code.' );
__test_assert( count( $GLOBALS['network_spy_log'] ) === 0, 'Core version-check made zero transport requests.' );

// Core language pack packages are allowed through upgrader_pre_download again (#74); content guard runs post-unpack on upgrader_source_selection.
$lp_dl = apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/translation/core/7.2/de_DE.zip', null, array() );
__test_assert( false === $lp_dl, 'upgrader_pre_download no longer blocks core language pack packages (#74).' );

$allowed_urls = array(
	array( 'POST', 'https://api.wordpress.org/plugins/update-check/1.1/' ),
	array( 'POST', 'https://api.wordpress.org/themes/update-check/1.1/' ),
	array( 'GET', 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=akismet' ),
	array( 'GET', 'https://api.wordpress.org/themes/info/1.2/?action=theme_information&request[slug]=twentytwentyfour' ),
	array( 'GET', 'https://downloads.wordpress.org/plugin/akismet.5.7.2.zip' ),
	array( 'GET', 'https://downloads.wordpress.org/theme/twentytwentyfour.1.6.zip' ),
	array( 'GET', 'https://downloads.wordpress.org/translation/plugin/akismet/5.7.2/de_DE.zip' ),
	array( 'GET', 'https://downloads.wordpress.org/translation/theme/twentytwentyfour/1.6/de_DE.zip' ),
	array( 'POST', 'https://api.wordpress.org/translations/core/1.0/' ),
	array( 'GET', 'https://downloads.wordpress.org/translation/core/7.2/de_DE.zip' ),
	array( 'GET', 'https://api.wordpress.org/secret-key/1.1/salt/' ),
);

foreach ( $allowed_urls as $item ) {
	$reset_logs();
	[$method, $url] = $item;
	$res = 'POST' === $method ? wp_remote_post( $url ) : wp_remote_get( $url );
	__test_assert( ! is_wp_error( $res ) && count( $GLOBALS['network_spy_log'] ) === 1, "Required endpoint passes through to transport: {$url}" );
}

foreach ( array( 'https://downloads.wordpress.org/plugin/akismet.5.7.2.zip', 'https://downloads.wordpress.org/theme/twentytwentyfour.1.6.zip' ) as $pkg ) {
	__test_assert( false === apply_filters( 'upgrader_pre_download', false, $pkg, null, array() ), "Package download not preempted by upgrader filter: {$pkg}" );
}
__test_assert( is_wp_error( apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/release/wordpress-7.2.1.zip', null, array() ) ), 'Upstream core archive downloads remain blocked by core-updates.php.' );

// --- 4. Plugin and theme update-check payload minimization ---
$reset_logs();
$plugin_resp = __test_send_core_plugin_update_check();
__test_assert( ! is_wp_error( $plugin_resp ) && count( $GLOBALS['network_spy_log'] ) === 1, 'Plugin update check reached WordPress.org transport.' );
$sent_plugin_args = $GLOBALS['network_spy_log'][0]['args'];
$sent_plugins     = json_decode( $sent_plugin_args['body']['plugins'], true );

__test_assert( array( 'plugins', 'all' ) === array_keys( $sent_plugin_args['body'] ) && 'true' === $sent_plugin_args['body']['all'], 'Plugin update-check HTTP body contains plugins field plus response-shape all=true (no locale, translations, active, or update_stats).' );
__test_assert( array( 'plugins' ) === array_keys( $sent_plugins ), 'Plugin JSON map contains ONLY plugins key (no active list sent).' );
__test_assert( array( 'Version' ) === array_keys( $sent_plugins['plugins']['akismet/akismet.php'] ), 'Plugin entry contains Version only.' );
__test_assert( '5.0' === $sent_plugins['plugins']['akismet/akismet.php']['Version'], 'Installed wp.org plugin version preserved.' );
__test_assert( isset( $sent_plugins['plugins']['custom-plugin/plugin.php'] ), 'Plugin without Update URI (assumed wp.org) is included so inactive updates work.' );
__test_assert( ! isset( $sent_plugins['plugins']['external-plugin/external.php'] ), 'Plugin with non-WordPress.org Update URI is NOT reported to WordPress.org.' );
$ser_plugin_body = wp_json_encode( $sent_plugin_args['body'] );
__test_assert( ! str_contains( $ser_plugin_body, 'commercial-vendor.example.com' ) && ! str_contains( $ser_plugin_body, 'example.org' ) && ! str_contains( $ser_plugin_body, 'Internal description' ) && ! str_contains( $ser_plugin_body, 'internal-corp.example.test' ) && ! str_contains( $ser_plugin_body, 'PO-Revision-Date' ) && ! str_contains( $ser_plugin_body, 'de_DE' ) && ! str_contains( $ser_plugin_body, 'update_stats' ), 'No non-wp.org URLs, private metadata, translations, or stats leak in plugin update body.' );

// Per-plugin filter can exclude additional plugins from wp.org reporting.
$excl_cb = function ( $include, $file ) {
	return 'akismet/akismet.php' === $file ? false : $include;
};
add_filter( 'sagnis.plugin_updates_from_wporg', $excl_cb, 10, 2 );
$body_filtered = sagnis_minimize_plugin_update_body( array( 'plugins' => json_encode( array( 'plugins' => array( 'akismet/akismet.php' => array( 'Version' => '5.0', 'UpdateURI' => '' ) ) ) ) ) );
$decoded_filtered = json_decode( $body_filtered['plugins'], true );
__test_assert( array() === $decoded_filtered['plugins'], 'sagnis.plugin_updates_from_wporg filter can exclude a plugin.' );
$GLOBALS['registered_filters'] = array_values( array_filter( $GLOBALS['registered_filters'], static function ( $entry ) use ( $excl_cb ) {
	return ! ( 'sagnis.plugin_updates_from_wporg' === $entry[0] && $entry[1] === $excl_cb );
} ) );
$after_clean = sagnis_minimize_plugin_update_body( array( 'plugins' => '{"plugins":{"akismet/akismet.php":{"Version":"5.0","UpdateURI":""}}}' ) );
__test_assert( isset( json_decode( $after_clean['plugins'], true )['plugins']['akismet/akismet.php'] ), 'Removing test filter restores plugin inclusion.' );

// Other renamed sagnis.* call-home filters also take effect under their new tags.
$ua_cb = static function ( $ua ) {
	return 'SagnisCustomUA/1.0';
};
add_filter( 'sagnis.calls_home_user_agent', $ua_cb, 10, 1 );
__test_assert( 'SagnisCustomUA/1.0' === sagnis_calls_home_user_agent(), 'sagnis.calls_home_user_agent filter overrides wp.org User-Agent (function name unchanged).' );
$GLOBALS['registered_filters'] = array_values( array_filter( $GLOBALS['registered_filters'], static function ( $entry ) use ( $ua_cb ) {
	return ! ( 'sagnis.calls_home_user_agent' === $entry[0] && $entry[1] === $ua_cb );
} ) );

$theme_excl_cb = static function ( $include, $stylesheet ) {
	return 'twentytwentyfour' === $stylesheet ? false : $include;
};
add_filter( 'sagnis.theme_updates_from_wporg', $theme_excl_cb, 10, 2 );
$body_t_excl = sagnis_minimize_theme_update_body( array( 'themes' => '{"themes":{"twentytwentyfour":{"Version":"1.0"}}}' ) );
__test_assert( array() === json_decode( $body_t_excl['themes'], true )['themes'], 'sagnis.theme_updates_from_wporg filter can exclude a theme.' );
$GLOBALS['registered_filters'] = array_values( array_filter( $GLOBALS['registered_filters'], static function ( $entry ) use ( $theme_excl_cb ) {
	return ! ( 'sagnis.theme_updates_from_wporg' === $entry[0] && $entry[1] === $theme_excl_cb );
} ) );

$policy_cb = static function ( $policy ) {
	$policy['recommended_version'] = '8.4';
	return $policy;
};
add_filter( 'sagnis.php_version_policy', $policy_cb, 10, 1 );
$filtered_policy = sagnis_local_php_version_policy();
__test_assert( '8.4' === $filtered_policy['recommended_version'], 'sagnis.php_version_policy filter modifies local Serve Happy policy array.' );
$GLOBALS['registered_filters'] = array_values( array_filter( $GLOBALS['registered_filters'], static function ( $entry ) use ( $policy_cb ) {
	return ! ( 'sagnis.php_version_policy' === $entry[0] && $entry[1] === $policy_cb );
} ) );

$reset_logs();
$theme_resp = __test_send_core_theme_update_check();
__test_assert( ! is_wp_error( $theme_resp ) && count( $GLOBALS['network_spy_log'] ) === 1, 'Theme update check reached WordPress.org transport.' );
$sent_theme_args  = $GLOBALS['network_spy_log'][0]['args'];
$sent_themes      = json_decode( $sent_theme_args['body']['themes'], true );
__test_assert( array( 'themes' ) === array_keys( $sent_theme_args['body'] ), 'Theme update-check HTTP body contains ONLY the themes field.' );
__test_assert( array( 'themes' ) === array_keys( $sent_themes ), 'Theme JSON map contains ONLY themes key (no active stylesheet sent).' );
__test_assert( array( 'Version' ) === array_keys( $sent_themes['themes']['twentytwentyfour'] ), 'Theme entry contains Version only.' );
__test_assert( isset( $sent_themes['themes']['my-secret-child'] ), 'Theme without non-wp.org Update URI is included.' );
__test_assert( ! isset( $sent_themes['themes']['external-theme'] ), 'Theme with non-WordPress.org Update URI is NOT reported to WordPress.org.' );
__test_assert( ! str_contains( wp_json_encode( $sent_theme_args['body'] ), 'theme-vendor.example.com' ), 'Theme update body never leaks commercial update URL.' );

// Sagnis no longer forces en_US on plugin/theme update-check locale filters (#74) — core locale list flows through.
__test_assert( array( 'de_DE', 'fr_FR' ) === apply_filters( 'plugins_update_check_locales', array( 'de_DE', 'fr_FR' ) ), 'plugins_update_check_locales passes core locales through without en_US lock.' );
__test_assert( array( 'de_DE', 'fr_FR' ) === apply_filters( 'themes_update_check_locales', array( 'de_DE', 'fr_FR' ) ), 'themes_update_check_locales passes core locales through without en_US lock.' );

// Update-check body must never contain home_url, site_url, or wp_install/wp_blog headers.
foreach ( $GLOBALS['network_spy_log'] as $entry ) {
	if ( str_contains( $entry['url'], 'wordpress.org' ) ) {
		__test_assert( ! str_contains( $entry['args']['user-agent'], TEST_HOME_URL ) && ! str_contains( $entry['args']['user-agent'], TEST_SITE_URL ), 'WordPress.org request UA has no home_url/site_url.' );
		foreach ( $entry['args']['headers'] as $k => $v ) {
			__test_assert( ! in_array( strtolower( $k ), array( 'wp_install', 'wp_blog' ), true ), 'No wp_install/wp_blog header on outbound WordPress.org request.' );
		}
	}
}

// Translation API: core and plugin/theme allowed with minimal locale-aware metadata and clean UA (#74).
__test_assert( false === apply_filters( 'translations_api', false, 'core', (object) array( 'version' => '7.2' ) ), 'translations_api filter no longer short-circuits core translations (false lets core run HTTP).' );
$reset_logs();
$tr_plugin = wp_remote_post(
	'https://api.wordpress.org/translations/plugins/1.0/',
	array(
		'body' => array( 'wp_version' => '7.2', 'locale' => 'de_DE', 'version' => '5.7.2', 'slug' => 'akismet', 'extra' => home_url( '/' ) ),
	)
);
__test_assert( ! is_wp_error( $tr_plugin ) && count( $GLOBALS['network_spy_log'] ) === 1, 'Plugin translation API still allowed.' );
$tr_body = $GLOBALS['network_spy_log'][0]['args']['body'];
__test_assert( 'de_DE' === $tr_body['locale'] && ! isset( $tr_body['extra'] ) && 'akismet' === $tr_body['slug'] && '7.2' === $tr_body['wp_version'], 'Plugin translation API body minimized to wp_version, requested locale (de_DE preserved), version, slug.' );

$reset_logs();
$tr_core = wp_remote_post(
	'https://api.wordpress.org/translations/core/1.0/',
	array(
		'body' => array( 'wp_version' => '7.2', 'locale' => 'lt_LT', 'version' => '7.2', 'slug' => 'should-not-send', 'extra' => home_url( '/' ), 'translations' => array( 'leak' => 'x' ) ),
	)
);
__test_assert( ! is_wp_error( $tr_core ) && count( $GLOBALS['network_spy_log'] ) === 1, 'Core translation API allowed over HTTP transport (#74).' );
$tr_core_body = $GLOBALS['network_spy_log'][0]['args']['body'];
__test_assert( array( 'locale', 'wp_version', 'version' ) === array_keys( $tr_core_body ) && 'lt_LT' === $tr_core_body['locale'], 'Core translation API body contains only locale (lt_LT), wp_version, version — no slug, extra site URL, or translations map.' );
__test_assert( ! str_contains( $GLOBALS['network_spy_log'][0]['args']['user-agent'], home_url() ), 'Core translation API User-Agent has no site URL.' );

// --- 5. Importer API gating: only admin Import screen, never cron/AJAX/other admin pages ---
$GLOBALS['is_admin_request'] = true;
foreach ( array( 'index.php', 'plugins.php', 'update-core.php', 'site-health.php' ) as $page ) {
	$GLOBALS['pagenow'] = $page;
	$reset_logs();
	$res = wp_remote_get( 'http://api.wordpress.org/core/importers/1.1/?locale=en_US&version=7.2' );
	__test_assert( is_wp_error( $res ) && count( $GLOBALS['network_spy_log'] ) === 0, "Importer API not fetched on {$page}." );
}

$GLOBALS['pagenow']         = 'import.php';
$GLOBALS['doing_cron']      = true;
$reset_logs();
__test_assert( is_wp_error( wp_remote_get( 'https://api.wordpress.org/core/importers/1.1/?version=7.2' ) ) && 0 === count( $GLOBALS['network_spy_log'] ), 'Importer API blocked during cron even on import.php.' );
$GLOBALS['doing_cron'] = false;
$GLOBALS['doing_ajax'] = true;
$reset_logs();
__test_assert( is_wp_error( wp_remote_get( 'https://api.wordpress.org/core/importers/1.1/?version=7.2' ) ) && 0 === count( $GLOBALS['network_spy_log'] ), 'Importer API blocked during AJAX.' );
$GLOBALS['doing_ajax'] = false;
$GLOBALS['user_caps']['import'] = false;
$reset_logs();
__test_assert( is_wp_error( wp_remote_get( 'https://api.wordpress.org/core/importers/1.1/?version=7.2' ) ) && 0 === count( $GLOBALS['network_spy_log'] ), 'Importer API blocked without import capability.' );
$GLOBALS['user_caps']['import'] = true;

$reset_logs();
$res_imp = wp_remote_get( 'http://api.wordpress.org/core/importers/1.1/?locale=en_US&version=7.2' );
__test_assert( ! is_wp_error( $res_imp ) && 1 === count( $GLOBALS['network_spy_log'] ), 'Importer API allowed for administrator on import.php.' );
__test_assert( str_starts_with( $GLOBALS['network_spy_log'][0]['args']['user-agent'], 'Sagnis/' ) && ! str_contains( $GLOBALS['network_spy_log'][0]['args']['user-agent'], TEST_HOME_URL ), 'Import screen importer request uses clean Sagnis UA.' );
$GLOBALS['pagenow'] = 'index.php';

// --- 6. Local PHP policy & Browse Happy & checksums & Community Events direct functions ---
$GLOBALS['doing_cron'] = false;
$GLOBALS['doing_ajax'] = false;
$reset_logs();
$php_res = wp_check_php_version();
__test_assert( is_array( $php_res ) && isset( $php_res['is_acceptable'], $php_res['recommended_version'], $php_res['is_secure'] ), 'Local PHP policy transient returns complete Serve Happy shape.' );
__test_assert( '8.3' === $php_res['recommended_version'] && version_compare( PHP_VERSION, '8.3', '>=' ) === $php_res['is_secure'], 'Local PHP policy recommends 8.3 and marks is_secure consistently with 8.3+ runtime.' );
__test_assert( count( $GLOBALS['http_attempt_log'] ) === 0, 'Serve Happy HTTP endpoint never even attempted by wp_check_php_version().' );

$_SERVER['HTTP_USER_AGENT'] = TEST_BROWSER_UA;
$reset_logs();
$browser_res = wp_check_browser_version();
__test_assert( false === $browser_res, 'Browse Happy check returns false without contacting WordPress.org.' );
__test_assert( count( $GLOBALS['network_spy_log'] ) === 0 && count( $GLOBALS['http_attempt_log'] ) === 1, 'Browse Happy remote URL blocked before transport.' );

$reset_logs();
__test_assert( false === get_core_checksums( '7.2', 'en_US' ), 'get_core_checksums returns false without contacting WordPress.org.' );
__test_assert( count( $GLOBALS['network_spy_log'] ) === 0, 'Checksum request never reached transport.' );

$reset_logs();
$events_res = wp_remote_get( 'http://api.wordpress.org/events/1.0/?number=5&ip=203.0.113.5&locale=en_US', array( 'user-agent' => 'WordPress/7.2; ' . home_url( '/' ), 'body' => array( 'ip' => '203.0.113.5' ) ) );
__test_assert( is_wp_error( $events_res ) && 0 === count( $GLOBALS['network_spy_log'] ), 'Community events lookup blocked at pre_http_request.' );

// --- 7. Dashboard widget removal and feed filters ---
$GLOBALS['removed_meta_boxes'] = array();
$GLOBALS['is_admin_request']   = true;
$GLOBALS['pagenow']            = 'index.php';
do_action( 'wp_dashboard_setup' );
$removed_ids = array_map( static fn( $r ) => $r[0], $GLOBALS['removed_meta_boxes'] );
__test_assert( in_array( 'dashboard_primary', $removed_ids, true ), 'dashboard_primary (Events and News) meta box removed.' );
__test_assert( in_array( 'dashboard_browser_nag', $removed_ids, true ), 'dashboard_browser_nag meta box removed.' );
__test_assert( '' === apply_filters( 'dashboard_primary_feed', 'https://wordpress.org/news/feed/' ), 'dashboard_primary_feed filter returns empty string.' );
__test_assert( '' === apply_filters( 'dashboard_secondary_feed', 'https://planet.wordpress.org/feed/' ), 'dashboard_secondary_feed filter returns empty string.' );
__test_assert( '' === apply_filters( 'browse-happy-notice', '<div>Nag</div>', false ), 'Browse Happy notice suppressed.' );

// --- 8. Site Health filters and custom tests ---
$core_tests = array(
	'direct' => array(
		'wordpress_version' => array( 'label' => 'WordPress Version', 'test' => 'wordpress_version' ),
		'php_version'       => array( 'label' => 'PHP Version', 'test' => 'php_version' ),
	),
	'async'  => array(
		'dotorg_communication' => array( 'label' => 'Communication with WordPress.org', 'test' => rest_url( 'wp-site-health/v1/tests/dotorg-communication' ), 'has_rest' => true, 'async_direct_test' => array( 'WP_Site_Health', 'get_test_dotorg_communication' ) ),
		'background_updates'   => array( 'label' => 'Background updates', 'test' => rest_url( 'wp-site-health/v1/tests/background-updates' ), 'has_rest' => true, 'async_direct_test' => array( 'WP_Site_Health', 'get_test_background_updates' ) ),
	),
);
$filtered_tests = apply_filters( 'site_status_tests', $core_tests );
__test_assert( 'sagnis_site_health_version_test' === $filtered_tests['direct']['wordpress_version']['test'] && is_callable( $filtered_tests['direct']['wordpress_version']['test'] ), 'Site Health wordpress_version direct test replaced with callable Sagnis test.' );
__test_assert( str_contains( $filtered_tests['async']['dotorg_communication']['test'], 'sagnis/v1/site-health/dotorg-communication' ), 'Site Health dotorg_communication browser URL points to Sagnis REST route.' );
__test_assert( str_contains( $filtered_tests['async']['background_updates']['test'], 'sagnis/v1/site-health/background-updates' ), 'Site Health background_updates browser URL points to Sagnis REST route.' );

$reset_logs();
$direct_res = call_user_func( $filtered_tests['direct']['wordpress_version']['test'] );
$bg_res     = call_user_func( $filtered_tests['async']['background_updates']['async_direct_test'] );
__test_assert( 'good' === $direct_res['status'] && 'good' === $bg_res['status'], 'Sagnis version and background updates tests report good.' );
__test_assert( 0 === count( $GLOBALS['http_attempt_log'] ), 'Site Health background_updates test does not even attempt a checksum or version-check HTTP request.' );

// Simulate core Site Health REST response from get_test_php_version logic with local transient.
$reset_logs();
$php_test_resp = wp_check_php_version();
__test_assert( is_array( $php_test_resp ) && version_compare( PHP_VERSION, $php_test_resp['recommended_version'], '>=' ) || ! $php_test_resp['is_acceptable'] || isset( $php_test_resp['is_supported'] ), 'Local PHP response usable by Site Health get_test_php_version without warnings.' );

// dotorg probe test: transport spy should only see the plugins/info probe URL.
$reset_logs();
$dotorg_res = call_user_func( $filtered_tests['async']['dotorg_communication']['async_direct_test'] );
__test_assert( 'good' === $dotorg_res['status'] && count( $GLOBALS['network_spy_log'] ) === 1, 'Sagnis dotorg test succeeds via a single plugin API probe.' );
__test_assert( str_contains( $GLOBALS['network_spy_log'][0]['url'], 'api.wordpress.org/plugins/info/1.2/' ), 'Site Health dotorg probe targets plugins/info (what Sagnis actually uses).' );
__test_assert( ! str_contains( $dotorg_res['description'], 'gethostbyname' ) && ! isset( $dotorg_res['ip'] ), 'dotorg test leaks no extra DNS/IP detail fields.' );

// dotorg probe unreachable -> recommended, never critical.
$GLOBALS['simulate_plugins_down'] = true;
$block_plugins_info = static function ( $pre, $args, $url ) {
	if ( ! empty( $GLOBALS['simulate_plugins_down'] ) && str_contains( $url, 'plugins/info/1.2/' ) ) {
		return new WP_Error( 'http_request_failed', 'Simulated network down' );
	}
	return $pre;
};
add_filter( 'pre_http_request', $block_plugins_info, 5000, 3 );
$down_res = sagnis_site_health_dotorg_test();
__test_assert( 'recommended' === $down_res['status'], 'Unreachable WordPress.org plugin API yields recommended (not critical).' );
$GLOBALS['simulate_plugins_down'] = false;

// Simulate core's REST dotorg check passing via site_status_test_result filter.
$filtered_core_dotorg = apply_filters(
	'site_status_test_result',
	array(
		'label'       => 'Could not reach WordPress.org',
		'status'      => 'critical',
		'description' => '<p>Core test output</p>',
		'test'        => 'dotorg_communication',
	)
);
__test_assert( 'critical' !== $filtered_core_dotorg['status'], 'Core critical dotorg_communication result rewritten to non-critical by site_status_test_result.' );

// Register REST routes and verify callbacks/permissions.
$registered_routes = array();
function register_rest_route( $namespace, $route, $args ) {
	$GLOBALS['registered_rest_routes'][] = compact( 'namespace', 'route', 'args' );
	return true;
}
do_action( 'rest_api_init' );
$routes = $GLOBALS['registered_rest_routes'] ?? array();
__test_assert( count( $routes ) === 5, 'Two Sagnis Site Health routes, two domain mapping routes, and one legacy AJAX compatibility route registered on rest_api_init.' );
$callable_route = false;
foreach ( $routes as $route ) {
	if ( isset( $route['args']['callback'], $route['args']['permission_callback'] ) && is_callable( $route['args']['callback'] ) && is_callable( $route['args']['permission_callback'] ) ) {
		$callable_route = true;
		break;
	}
}
__test_assert( current_user_can( 'view_site_health_checks' ) && $callable_route, 'Site Health REST route callbacks and permission callbacks callable.' );

// --- 9. Plugin info / theme info args locale & sanitized requests ---
$info_args = apply_filters( 'plugins_api_args', (object) array( 'locale' => 'de_DE', 'slug' => 'akismet' ), 'plugin_information' );
__test_assert( is_object( $info_args ) && 'de_DE' === $info_args->locale, 'plugins_api_args preserves caller locale (de_DE) without forcing en_US.' );
$theme_info_args = apply_filters( 'themes_api_args', (object) array( 'locale' => 'fr_FR', 'slug' => 'twentytwentyfour' ), 'theme_information' );
__test_assert( is_object( $theme_info_args ) && 'fr_FR' === $theme_info_args->locale, 'themes_api_args preserves caller locale (fr_FR) without forcing en_US.' );

$reset_logs();
$pi = wp_remote_get( 'https://api.wordpress.org/plugins/info/1.2/?action=plugin_information&request[slug]=akismet&request[locale]=en_US', array( 'user-agent' => 'WordPress/7.2; ' . home_url( '/' ) ) );
__test_assert( ! is_wp_error( $pi ) && str_contains( $pi['body'], 'ok' ), 'Plugin info endpoint fully functional through HTTP spy.' );
__test_assert( ! str_contains( wp_json_encode( $GLOBALS['network_spy_log'][0]['args'] ), TEST_HOME_URL ), 'Plugin info request args contain no home_url.' );

// --- 10. Simulated normal admin page loads and cron cycles produce zero banned calls ---
$reset_logs();
foreach ( array( 'index.php', 'plugins.php', 'themes.php', 'update-core.php', 'update.php', 'site-health.php', 'import.php' ) as $screen ) {
	$GLOBALS['pagenow']         = $screen;
	$GLOBALS['is_admin_request'] = true;
	$GLOBALS['doing_cron']      = false;
	$GLOBALS['doing_ajax']      = false;

	// Fire standard admin lifecycle hooks Sagnis hooks into.
	do_action( 'admin_init' );
	do_action( 'wp_dashboard_setup' );

	// Typical code paths on these screens:
	wp_check_php_version();
	wp_check_browser_version();
	wp_remote_get( 'http://api.wordpress.org/core/checksums/1.0/?version=7.2&locale=en_US' ); // stray plugin/core check
	wp_remote_get( 'http://api.wordpress.org/events/1.0/?ip=1.2.3.4' ); // direct widget/ajax event fetch attempt
	wp_remote_get( 'https://wordpress.org/news/feed/' );
	wp_remote_get( 'https://planet.wordpress.org/feed/' );
	apply_filters( 'translations_api', false, 'core', (object) array( 'version' => '7.2' ) ); // must not preempt via filter (returns false; HTTP happens only in explicit core calls)
	wp_remote_get( 'http://api.wordpress.org/core/serve-happy/1.0/?php_version=8.2' );
	wp_remote_post( 'http://api.wordpress.org/core/browse-happy/1.1/', array( 'body' => array( 'useragent' => TEST_BROWSER_UA ) ) );
	apply_filters( 'site_status_tests', $core_tests );
}
// Cron run simulation.
$GLOBALS['doing_cron'] = true;
$GLOBALS['is_admin_request'] = false;
do_action( 'wp_version_check' );
__test_send_core_plugin_update_check();
__test_send_core_theme_update_check();
wp_remote_get( 'http://api.wordpress.org/core/checksums/1.0/?version=7.2&locale=en_US' );
wp_remote_get( 'https://api.wordpress.org/core/importers/1.1/?version=7.2' );
$GLOBALS['doing_cron'] = false;

$forbidden_substrings = array( '/core/checksums', '/events/', '/core/serve-happy/', '/core/browse-happy/', 'wordpress.org/news/feed', 'planet.wordpress.org/feed' );
foreach ( $GLOBALS['network_spy_log'] as $entry ) {
	$host = strtolower( (string) wp_parse_url( $entry['url'], PHP_URL_HOST ) );
	foreach ( $forbidden_substrings as $needle ) {
		__test_assert( ! str_contains( $entry['url'], $needle ), "HTTP spy saw zero network requests to {$needle} (found {$entry['url']})." );
	}

	if ( 'wordpress.org' === $host || str_ends_with( $host, '.wordpress.org' ) ) {
		$ua = (string) ( $entry['args']['user-agent'] ?? '' );
		__test_assert( ! str_contains( $ua, TEST_HOME_URL ) && ! str_contains( $ua, TEST_SITE_URL ) && ! str_contains( $ua, 'Mozilla/' ), "Spy verified clean UA on {$entry['url']}." );
		$encoded_args = wp_json_encode( $entry['args'] );
		__test_assert( ! str_contains( $encoded_args, TEST_HOME_URL ) && ! str_contains( $encoded_args, TEST_SITE_URL ), "Spy verified no home_url/site_url anywhere in args on {$entry['url']}." );
		foreach ( (array) ( $entry['args']['headers'] ?? array() ) as $hk => $hv ) {
			__test_assert( ! in_array( strtolower( (string) $hk ), array( 'wp_install', 'wp_blog' ), true ), "No wp_install/wp_blog header sent to {$entry['url']}." );
		}
	}
}

// Plugin and theme updates still present in simulated cron responses via transport.
$last_urls = array_column( $GLOBALS['network_spy_log'], 'url' );
__test_assert( in_array( 'http://api.wordpress.org/plugins/update-check/1.1/', $last_urls, true ) && in_array( 'https://api.wordpress.org/themes/update-check/1.1/', $last_urls, true ), 'Plugin and theme update checks ran over transport during simulated cron.' );


// Regression guard: live plugins API omits no_update without all=true; response normalizer and transient guards keep update.php array_walk() safe.
$raw_missing_no_update = array( 'body' => '{"plugins":[],"translations":[]}', 'response' => array( 'code' => 200 ) );
$norm = sagnis_normalize_update_check_response( $raw_missing_no_update, array(), 'https://api.wordpress.org/plugins/update-check/1.1/' );
$nd = json_decode( $norm['body'], true );
__test_assert( isset( $nd['no_update'] ) && is_array( $nd['no_update'] ) && is_array( $nd['plugins'] ), 'Normalizer adds missing no_update array key to plugins API response.' );
array_walk( $nd['plugins'], static function ( &$item ) {} );
array_walk( $nd['no_update'], static function ( &$item ) {} );
__test_assert( true, 'Core array_walk on normalized plugins response/no_update does not throw TypeError.' );

$raw_theme_missing = array( 'body' => '{"themes":null}', 'response' => array( 'code' => 200 ) );
$norm_t = sagnis_normalize_update_check_response( $raw_theme_missing, array(), 'https://api.wordpress.org/themes/update-check/1.1/' );
$ntd = json_decode( $norm_t['body'], true );
__test_assert( is_array( $ntd['themes'] ) && is_array( $ntd['no_update'] ) && is_array( $ntd['translations'] ), 'Normalizer coerces null/missing theme response keys to arrays.' );

$non_update = array( 'body' => '{"custom":1}' );
__test_assert( $non_update === sagnis_normalize_update_check_response( $non_update, array(), 'https://api.wordpress.org/plugins/info/1.2/' ), 'Response normalizer ignores non-update-check endpoints.' );
$non_wporg = array( 'body' => '{"plugins":1}' );
__test_assert( $non_wporg === sagnis_normalize_update_check_response( $non_wporg, array(), 'https://api.github.com/repos/sagnis/sagnis-dev/releases' ), 'Response normalizer ignores non-WordPress.org hosts.' );

$poisoned = (object) array( 'response' => null, 'no_update' => null, 'last_checked' => 123 );
$clean_t  = sagnis_sanitize_plugins_update_transient( $poisoned );
__test_assert( is_array( $clean_t->response ) && is_array( $clean_t->no_update ) && 123 === $clean_t->last_checked, 'Transient guard repairs non-array response/no_update values safely.' );
__test_assert( false === sagnis_sanitize_plugins_update_transient( false ), 'Transient guard passes false transient through unchanged.' );

echo 'Sagnis issue #11 call-home tests passed (' . $GLOBALS['tests_run'] . " assertions).\n";
