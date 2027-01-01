<?php
/**
 * Legacy admin-ajax compatibility router contract tests (#194).
 */

$root = dirname( __DIR__, 2 );
$tests = 0;
$fail = static function ( $message ) {
	fwrite( STDERR, "FAIL: {$message}\n" );
	exit( 1 );
};
$check = static function ( $condition, $message ) use ( &$tests, $fail ) {
	$tests++;
	if ( ! $condition ) {
		$fail( $message );
	}
};

$router           = (string) file_get_contents( $root . '/src/wp-includes/sagnis/legacy-ajax.php' );
$source_index     = (string) file_get_contents( $root . '/src/index.php' );
$production_index = (string) file_get_contents( $root . '/src/_index.php' );
$patch0008        = (string) file_get_contents( $root . '/patches/core/0008-remove-admin-ajax-entrypoint.patch' );
$bootstrap        = (string) file_get_contents( $root . '/src/wp-includes/sagnis/bootstrap.php' );

$check( ! is_file( $root . '/src/wp-admin/admin-ajax.php' ), 'admin-ajax.php is no longer a physical file' );
$check( false === strpos( $source_index, 'sagnis_prepare_legacy_ajax_request' ), 'source front controller does not initialize legacy AJAX request routing' );
$check( false === strpos( $production_index, 'sagnis_prepare_legacy_ajax_request' ), 'production front controller does not initialize legacy AJAX request routing' );
$check( false === strpos( $source_index, 'sagnis_prepare_legacy_ajax_rest_request' ), 'source front controller does not pre-set REST AJAX constants' );
$check( false === strpos( $production_index, 'sagnis_prepare_legacy_ajax_rest_request' ), 'production front controller does not pre-set REST AJAX constants' );
$check( false === strpos( $source_index, "define( 'WP_ADMIN'" ), 'source front controller never defines WP_ADMIN' );
$check( false === strpos( $production_index, "define( 'WP_ADMIN'" ), 'production front controller never defines WP_ADMIN' );
$check( false === strpos( $source_index, "define( 'DOING_AJAX'" ), 'source front controller never defines DOING_AJAX' );
$check( false === strpos( $production_index, "define( 'DOING_AJAX'" ), 'production front controller never defines DOING_AJAX' );
$check( false === strpos( $source_index, 'legacy-ajax.php' ), 'source front controller stays pristine upstream' );
$check( false === strpos( $production_index, 'legacy-ajax.php' ), 'production front controller stays pristine upstream' );
$check( false === strpos( $router, 'function sagnis_prepare_legacy_ajax_rest_request' ), 'legacy pre-bootstrap request preparation helper is removed' );

$check( 1 === substr_count( $patch0008, 'diff --git ' ), '0008 patch touches exactly one file' );
$check( false !== strpos( $patch0008, 'diff --git a/src/wp-admin/admin-ajax.php b/src/wp-admin/admin-ajax.php' ), '0008 patch deletes src/wp-admin/admin-ajax.php' );
$check( false === strpos( $patch0008, 'a/src/index.php' ) && false === strpos( $patch0008, 'b/src/index.php' ), '0008 patch does not touch src/index.php' );
$check( false === strpos( $patch0008, 'a/src/_index.php' ) && false === strpos( $patch0008, 'b/src/_index.php' ), '0008 patch does not touch src/_index.php' );

$check( false !== strpos( $router, "header( 'Location: ' . \$target, true, 307 );" ), 'legacy URL uses a method-preserving 307 redirect' );
$check( false !== strpos( $router, "header( 'Deprecation: true' );" ), 'legacy URL emits the standard deprecation signal' );
$check( false !== strpos( $router, "header( 'Link: <' . \$target . '>; rel=\"successor-version\"' );" ), 'legacy URL identifies the REST successor' );
$check( false !== strpos( $router, 'str_replace( array( \'<\', \'>\' ), array( \'\', \'\' ), $query )' ), 'redirect query strips angle brackets so Link header delimiters cannot be broken' );
$check( false !== strpos( $router, "function sagnis_route_legacy_ajax_request( \$wp )" ), 'legacy URL is marked during WordPress request parsing' );
$check( false === strpos( $router, 'error_log(' ), 'legacy URL does not write unconditional raw error_log lines' );
$check( false !== strpos( $router, "_deprecated_file( 'wp-admin/admin-ajax.php', '1.0.0', '/wp-json/sagnis/v1/legacy-ajax' )" ), 'legacy URL uses core _deprecated_file deprecation channel' );
$check( strpos( $router, "header( 'Location: ' . \$target, true, 307 );" ) < strpos( $router, '_deprecated_file(' ), '307 Location header is queued before deprecation notice' );
$check( false !== strpos( $bootstrap, "add_action( 'parse_request', 'sagnis_route_legacy_ajax_request', 0 );" ), 'bootstrap hooks legacy URL into WordPress request parsing' );
$check( false !== strpos( $router, "rawurlencode( (string) \$_POST['action'] )" ), 'legacy URL carries the action when the redirect layer drops form bodies' );
$check( false !== strpos( $router, "'../wp-json/sagnis/v1/legacy-ajax'" ), 'redirect target is the versioned Sagnis route' );
$check( false !== strpos( $router, "function sagnis_register_legacy_ajax_hooks()" ), 'compatibility hook registration is deferred until WordPress loads' );
$check( false !== strpos( $bootstrap, 'sagnis_register_legacy_ajax_hooks();' ), 'bootstrap registers the compatibility hook after WordPress loads' );
$check( false !== strpos( $router, "register_rest_route(\n\t\t'sagnis/v1',\n\t\t'/legacy-ajax'" ), 'compatibility route uses the Sagnis v1 namespace' );
$check( false !== strpos( $router, "add_filter( 'admin_url', 'sagnis_filter_legacy_ajax_url'" ), 'admin-generated legacy AJAX URLs use the REST route' );
$check( false !== strpos( $router, "add_filter( 'home_url', 'sagnis_filter_legacy_ajax_url'" ), 'home-generated legacy AJAX URLs use the REST route' );
$check( false !== strpos( $router, "add_filter( 'site_url', 'sagnis_filter_legacy_ajax_url'" ), 'site-generated legacy AJAX URLs use the REST route' );
$check( false !== strpos( $router, "add_filter( 'network_admin_url', 'sagnis_filter_legacy_ajax_url'" ), 'network admin legacy AJAX URLs use the REST route' );
$check( false !== strpos( $router, "return '' !== \$query ? \$url . '?' . \$query : \$url;" ), 'generated legacy AJAX URL filters preserve query strings' );
$check( false !== strpos( $router, '$request->get_query_params()' ), 'compatibility route reads isolated REST query parameters' );
$check( false !== strpos( $router, '$request->get_body_params()' ), 'compatibility route reads isolated REST body parameters' );
$check( false === strpos( $router, '$request->get_params()' ), 'compatibility route does not conflate query and body parameters' );
$check( false === strpos( $router, 'parse_str( $request->get_body()' ), 'compatibility route never blindly parse_str() raw bodies' );
$check( false !== strpos( $router, "'permission_callback' => '__return_true'" ), 'route leaves legacy action permissions to WordPress callbacks' );
$check( false !== strpos( $router, 'wp_ajax_nopriv_' ), 'guest AJAX hooks remain supported' );
$check( false !== strpos( $router, 'wp_ajax_' ), 'authenticated third-party AJAX hooks remain supported' );
$check( false !== strpos( $router, "require_once ABSPATH . 'wp-admin/includes/ajax-actions.php'" ), 'core AJAX callbacks remain loaded' );
$check( false !== strpos( $router, "wp_die( '0', 400 )" ), 'unknown actions retain the legacy bad-request response' );
$check( false !== strpos( $router, '$_SERVER[\'QUERY_STRING\']' ), 'query parameters survive the redirect' );

/*
 * Behavioral tests for the pure parameter and core-action helpers.
 * legacy-ajax.php only declares functions at file scope, so requiring it is side-effect free.
 */
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $root . '/' );
}
require_once $root . '/src/wp-includes/sagnis/legacy-ajax.php';

// 1. GET-only custom action: query params populate get/request, never post.
$get_only = sagnis_legacy_ajax_build_superglobals(
	array( 'action' => 'my_plugin_custom_action', 'foo' => 'bar' ),
	array(),
	'',
	'',
	array(),
	'GET'
);
$check( array() === $get_only['post'], 'GET-only action leaves $_POST empty' );
$check( 'my_plugin_custom_action' === $get_only['get']['action'], 'GET-only action is available in $_GET' );
$check( 'my_plugin_custom_action' === $get_only['request']['action'] && 'bar' === $get_only['request']['foo'], 'GET-only action is available in $_REQUEST for plugin hooks' );

// 2. POST form body: body params populate post and override get in request; query never enters post.
$post_form = sagnis_legacy_ajax_build_superglobals(
	array( 'action' => 'get_action', 'shared' => 'query_only', 'q' => '1' ),
	array( 'action' => 'post_action', 'foo' => 'body_foo' ),
	'action=post_action&foo=body_foo',
	'application/x-www-form-urlencoded; charset=UTF-8',
	array(),
	'POST'
);
$check( 'post_action' === $post_form['post']['action'] && 'body_foo' === $post_form['post']['foo'], 'POST form body populates $_POST with action and foo' );
$check( false === array_key_exists( 'q', $post_form['post'] ) && false === array_key_exists( 'shared', $post_form['post'] ), 'query-only params are never merged into $_POST' );
$check( 'get_action' === $post_form['get']['action'] && 'post_action' === $post_form['request']['action'], 'POST body action overrides GET action in $_REQUEST' );

// Non-POST urlencoded bodies (PUT/PATCH) are parsed from the raw body into post.
$put_form = sagnis_legacy_ajax_build_superglobals(
	array( 'extra' => 'from_query' ),
	array(),
	'action=put_action&extra=from_body',
	'application/x-www-form-urlencoded',
	array(),
	'PUT'
);
$check( 'put_action' === $put_form['post']['action'] && 'from_body' === $put_form['post']['extra'], 'non-POST form-urlencoded body is parsed into $_POST' );
$check( 'put_action' === $put_form['request']['action'] && 'from_body' === $put_form['request']['extra'], 'PUT body values override query values in $_REQUEST' );

// 3. JSON body: decoded as JSON, never run through parse_str, and never mixed with query params.
$json_body = '{"action":"publish","note":"a&action=evil"}';
$json_res  = sagnis_legacy_ajax_build_superglobals(
	array( 'action' => 'query_action', 'note' => 'query_note' ),
	array(),
	$json_body,
	'application/json; charset=utf-8',
	array(),
	'POST'
);
$check( 'publish' === $json_res['post']['action'], 'JSON action is preserved in $_POST and not overwritten by query action' );
$check( 'a&action=evil' === $json_res['post']['note'], 'JSON field containing ampersands stays intact' );
$check( array( 'action', 'note' ) === array_keys( $json_res['post'] ), 'JSON body is never split by parse_str into garbage keys' );

$scalar_json = sagnis_legacy_ajax_build_superglobals( array(), array(), 'true', 'application/json', array(), 'POST' );
$check( array() === $scalar_json['post'], 'non-array JSON body is handled safely without populating garbage' );

// 4. multipart/form-data body: never run through parse_str (body params come from PHP/REST only).
$multipart_raw = "--boundary\r\nContent-Disposition: form-data; name=\"action\"\r\n\r\nupload&injected=1\r\n--boundary--";
$multipart_res = sagnis_legacy_ajax_build_superglobals(
	array(),
	array( 'action' => 'upload' ),
	$multipart_raw,
	'multipart/form-data; boundary=boundary',
	array( 'file' => array( 'name' => 'a.txt' ) ),
	'POST'
);
$check( array( 'action' => 'upload' ) === $multipart_res['post'], 'multipart/form-data body is never parse_str-ed into $_POST' );
$multipart_empty_body_params = sagnis_legacy_ajax_build_superglobals( array(), array(), $multipart_raw, 'multipart/form-data; boundary=boundary', array(), 'POST' );
$check( array() === $multipart_empty_body_params['post'], 'multipart raw body produces no parse_str garbage keys even when body params are empty' );

// 5. Core action allowlist selection: GET-only actions vs POST-only actions.
$check( array( 'fetch-list' ) === sagnis_legacy_ajax_core_action_registrations( array( 'action' => 'fetch-list' ), array() ), 'GET core action fetch-list registers from $_GET' );
$check( array() === sagnis_legacy_ajax_core_action_registrations( array( 'action' => 'delete-post' ), array() ), 'POST-only core action delete-post does NOT register from GET ?action=...' );
$check( array( 'delete-post' ) === sagnis_legacy_ajax_core_action_registrations( array(), array( 'action' => 'delete-post' ) ), 'POST-only core action delete-post registers from $_POST' );
$check( array( 'oembed-cache' ) === sagnis_legacy_ajax_core_action_registrations( array( 'action' => 'oembed-cache' ), array( 'action' => 'oembed-cache' ) ), 'shared core action is registered once without duplicates' );
$check( array() === sagnis_legacy_ajax_core_action_registrations( array( 'action' => array( 'delete-post' ) ), array( 'action' => array( 'fetch-list' ) ) ), 'non-scalar action parameters never register core callbacks' );

// End-to-end helper combination: a GET request targeting a POST-only core action registers nothing.
$get_delete_post = sagnis_legacy_ajax_build_superglobals( array( 'action' => 'delete-post' ), array(), '', '', array(), 'GET' );
$check( array() === sagnis_legacy_ajax_core_action_registrations( $get_delete_post['get'], $get_delete_post['post'] ), 'GET ?action=delete-post registers no core callbacks after superglobal rebuild' );


// 6. Legacy admin-ajax REST auth filter preserves cookie user against core REST nonce reset.
$check( false !== strpos( $router, "add_filter( 'rest_authentication_errors', 'sagnis_legacy_ajax_rest_authentication_errors', 9, 1 )" ), 'legacy auth filter registered at priority 9 before core rest_cookie_check_errors (10)' );

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private $msg;
		public function __construct( $msg = 'err' ) { $this->msg = $msg; }
		public function get_error_message() { return $this->msg; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
}
$GLOBALS['t194_stub_user_id'] = 7;
$GLOBALS['t194_wp_get_user_calls'] = 0;
if ( ! function_exists( 'wp_get_current_user' ) ) {
	function wp_get_current_user() {
		++$GLOBALS['t194_wp_get_user_calls'];
		return (object) array( 'ID' => $GLOBALS['t194_stub_user_id'] );
	}
}
if ( ! function_exists( 'wp_set_current_user' ) ) {
	function wp_set_current_user( $id ) { $GLOBALS['t194_stub_user_id'] = (int) $id; return null; }
}
// Simulate core rest_cookie_check_errors priority-10 callback body (rest-api.php lines 1250-1279).
function t194_core_rest_cookie_check_errors_sim( $result ) {
	if ( ! empty( $result ) ) { return $result; }
	// No _wpnonce / HTTP_X_WP_NONCE in these simulated admin-ajax requests:
	wp_set_current_user( 0 );
	return $result;
}

$saved_get = isset( $_GET ) ? $_GET : array();
$saved_uri = isset( $_SERVER['REQUEST_URI'] ) ? $_SERVER['REQUEST_URI'] : null;
unset( $_GET['rest_route'] );

$_SERVER['REQUEST_URI'] = '/wp-json/sagnis/v1/legacy-ajax';
$check( true === sagnis_legacy_ajax_is_rest_route_request(), 'legacy route detection matches pretty permalink route' );
$_SERVER['REQUEST_URI'] = '/scope:abcd-1234/wp-json/sagnis/v1/legacy-ajax?action=heartbeat';
$check( true === sagnis_legacy_ajax_is_rest_route_request(), 'legacy route detection matches Playground scoped path prefix route' );
$_SERVER['REQUEST_URI'] = '/index.php/wp-json/sagnis/v1/legacy-ajax/';
$check( true === sagnis_legacy_ajax_is_rest_route_request(), 'legacy route detection matches index.php path with trailing slash' );
$_GET['rest_route'] = '/sagnis/v1/legacy-ajax';
$check( true === sagnis_legacy_ajax_is_rest_route_request(), 'legacy route detection matches rest_route query var' );
$_GET['rest_route'] = '/wp/v2/posts';
$check( false === sagnis_legacy_ajax_is_rest_route_request(), 'legacy route detection rejects unrelated rest_route' );
unset( $_GET['rest_route'] );
$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';
$check( false === sagnis_legacy_ajax_is_rest_route_request(), 'legacy route detection rejects regular REST posts route' );
$_SERVER['REQUEST_URI'] = '/wp-admin/admin-ajax.php';
$check( false === sagnis_legacy_ajax_is_rest_route_request(), 'legacy route detection does not match non-REST admin-ajax.php' );

// Non-legacy REST routes: filter passes $result straight through without touching current user.
$_SERVER['REQUEST_URI'] = '/wp-json/wp/v2/posts';
$GLOBALS['t194_stub_user_id'] = 7;
$after_other = t194_core_rest_cookie_check_errors_sim( sagnis_legacy_ajax_rest_authentication_errors( null ) );
$check( 0 === $GLOBALS['t194_stub_user_id'], 'regular REST routes still get core rest_cookie_check_errors user reset (CSRF protection unchanged)' );
$check( null === sagnis_legacy_ajax_rest_authentication_errors( null ), 'non-legacy route filter passes null through unchanged' );

// Legacy route without _wpnonce: user stays logged in (simulated heartbeat without wp_rest nonce).
$_SERVER['REQUEST_URI'] = '/wp-json/sagnis/v1/legacy-ajax';
$GLOBALS['t194_stub_user_id'] = 7;
$GLOBALS['t194_wp_get_user_calls'] = 0;
$filtered = sagnis_legacy_ajax_rest_authentication_errors( null );
$after_chain = t194_core_rest_cookie_check_errors_sim( $filtered );
$check( true === $filtered && true === $after_chain, 'legacy route auth filter returns true (supported rest_authentication_errors success value)' );
$check( 7 === $GLOBALS['t194_stub_user_id'], 'heartbeat without wp_rest nonce keeps cookie-authenticated current user (no wp_set_current_user(0))' );
$check( $GLOBALS['t194_wp_get_user_calls'] >= 1, 'legacy route auth filter initializes current user from cookies via wp_get_current_user()' );

// Legacy route preserves explicit WP_Error from higher-priority auth filters.
$err = new WP_Error( 'external_auth_failed' );
$check( $err === sagnis_legacy_ajax_rest_authentication_errors( $err ), 'explicit WP_Error from higher-priority auth filter is preserved on legacy route' );

// Legacy route preserves external non-WP_Error result untouched.
$GLOBALS['t194_stub_user_id'] = 12;
$check( true === sagnis_legacy_ajax_rest_authentication_errors( true ) && 12 === $GLOBALS['t194_stub_user_id'], 'legacy route with authenticated user keeps current user and returns true' );

$_GET = $saved_get;
if ( null === $saved_uri ) { unset( $_SERVER['REQUEST_URI'] ); } else { $_SERVER['REQUEST_URI'] = $saved_uri; }

// Real HTTP verification of 307 redirect + core deprecation hook via PHP built-in server.
$http_tmp = sys_get_temp_dir() . '/sagnis-lajax-http-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
mkdir( $http_tmp, 0700, true );
$hook_log    = $http_tmp . '/deprecated-file-calls.jsonl';
$php_err_log = $http_tmp . '/php-error.log';
$router_file = $http_tmp . '/router.php';
$legacy_src  = var_export( $root . '/src/wp-includes/sagnis/legacy-ajax.php', true );
$hook_var    = var_export( $hook_log, true );
file_put_contents(
	$router_file,
	"<?php\ndefine( 'ABSPATH', __DIR__ );\nfunction get_query_var( \$k ) { return ( 'sagnis_legacy_ajax' === \$k && false !== strpos( (string) ( \$_SERVER['REQUEST_URI'] ?? '' ), '/wp-admin/admin-ajax.php' ) ) ? 1 : 0; }\nfunction _deprecated_file( \$file, \$version, \$replacement = '', \$message = '' ) { file_put_contents( " . $hook_var . ", json_encode( array( \$file, \$version, \$replacement ) ) . \"\\n\", FILE_APPEND ); }\nrequire " . $legacy_src . ";\nsagnis_maybe_redirect_legacy_ajax();\n"
);
$port   = random_int( 19000, 39000 );
$proc   = proc_open(
	array( PHP_BINARY, '-S', '127.0.0.1:' . $port, '-d', 'display_errors=0', '-d', 'error_log=' . $php_err_log, $router_file ),
	array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', $http_tmp . '/stdout', 'w' ), 2 => array( 'file', $http_tmp . '/stderr', 'w' ) ),
	$pipes
);
try {
	$ready = false;
	for ( $i = 0; $i < 30; ++$i ) {
		usleep( 100000 );
		$probe = @fsockopen( '127.0.0.1', $port, $errno, $errstr, 0.2 );
		if ( is_resource( $probe ) ) { fclose( $probe ); $ready = true; break; }
	}
	$check( is_resource( $proc ) && $ready, 'temporary PHP HTTP server started for legacy redirect test' );
	$raw_resp = (string) shell_exec( 'curl -sS --max-time 5 -D - -o /dev/null -X POST ' . escapeshellarg( 'http://127.0.0.1:' . $port . '/wp-admin/admin-ajax.php?action=ping&x=%3Ctag%3E' ) );
	$check( false !== stripos( $raw_resp, '307' ) && false !== stripos( $raw_resp, 'location: ../wp-json/sagnis/v1/legacy-ajax?action=ping' ), 'real HTTP response is 307 with expected relative Location header' );
	$check( false !== stripos( $raw_resp, 'Deprecation: true' ) && false === strpos( $raw_resp, '<tag>' ), 'Deprecation header emitted and angle brackets sanitized' );
	$hook_lines = file_exists( $hook_log ) ? file( $hook_log, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES ) : array();
	$decoded_hook = ( is_array( $hook_lines ) && 1 === count( $hook_lines ) ) ? json_decode( (string) $hook_lines[0], true ) : null;
$check( is_array( $decoded_hook ) && 'wp-admin/admin-ajax.php' === $decoded_hook[0] && '1.0.0' === $decoded_hook[1] && '/wp-json/sagnis/v1/legacy-ajax' === $decoded_hook[2], '_deprecated_file invoked once with expected arguments during legacy redirect request' );
	$php_err_contents = file_exists( $php_err_log ) ? (string) file_get_contents( $php_err_log ) : '';
	$check( false === strpos( $php_err_contents, 'deprecated admin-ajax.php request; use' ), 'no raw error_log deprecation line written to PHP error log' );
} finally {
	if ( is_resource( $proc ) ) { proc_terminate( $proc ); proc_close( $proc ); }
	foreach ( glob( $http_tmp . '/*' ) ?: array() as $f ) { @unlink( $f ); }
	@rmdir( $http_tmp );
}
echo "Sagnis issue #194 tests passed ({$tests} assertions).\n";
