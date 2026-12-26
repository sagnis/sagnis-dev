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

$check( ! is_file( $root . '/src/wp-admin/admin-ajax.php' ), 'admin-ajax.php is no longer a physical file' );
$check( false === strpos( $source_index, 'sagnis_prepare_legacy_ajax_request' ), 'source front controller does not initialize AJAX constants' );
$check( false === strpos( $production_index, 'sagnis_prepare_legacy_ajax_request' ), 'production front controller does not initialize AJAX constants' );
$check( false !== strpos( $source_index, 'sagnis_prepare_legacy_ajax_rest_request();' ), 'source front controller initializes only the REST compatibility request' );
$check( false !== strpos( $production_index, 'sagnis_prepare_legacy_ajax_rest_request();' ), 'production front controller initializes only the REST compatibility request' );
$check( false !== strpos( $router, "header( 'Location: ' . \$target, true, 307 );" ), 'legacy URL uses a method-preserving 307 redirect' );
$check( false !== strpos( $router, "header( 'Deprecation: true' );" ), 'legacy URL emits the standard deprecation signal' );
$check( false !== strpos( $router, "header( 'Link: <' . \$target . '>; rel=\"successor-version\"' );" ), 'legacy URL identifies the REST successor' );
$check( false !== strpos( $router, "function sagnis_route_legacy_ajax_request( \$wp )" ), 'legacy URL is marked during WordPress request parsing' );
$check( false !== strpos( $router, "function sagnis_prepare_legacy_ajax_rest_request()" ), 'REST compatibility request prepares admin bootstrap constants' );
$check( false !== strpos( $router, "error_log( 'Sagnis: deprecated admin-ajax.php request" ), 'legacy URL logs its deprecation' );
$check( false !== strpos( (string) file_get_contents( $root . '/src/wp-includes/sagnis/bootstrap.php' ), "add_action( 'parse_request', 'sagnis_route_legacy_ajax_request', 0 );" ), 'bootstrap hooks legacy URL into WordPress request parsing' );
$check( false !== strpos( $router, "rawurlencode( (string) \$_POST['action'] )" ), 'legacy URL carries the action when the redirect layer drops form bodies' );
$check( false !== strpos( $router, "'../wp-json/sagnis/v1/legacy-ajax'" ), 'redirect target is the versioned Sagnis route' );
$check( false !== strpos( $router, "function sagnis_register_legacy_ajax_hooks()" ), 'compatibility hook registration is deferred until WordPress loads' );
$check( false !== strpos( (string) file_get_contents( $root . '/src/wp-includes/sagnis/bootstrap.php' ), 'sagnis_register_legacy_ajax_hooks();' ), 'bootstrap registers the compatibility hook after WordPress loads' );
$check( false !== strpos( $router, "register_rest_route(\n\t\t'sagnis/v1',\n\t\t'/legacy-ajax'" ), 'compatibility route uses the Sagnis v1 namespace' );
$check( false !== strpos( $router, "add_filter( 'admin_url', 'sagnis_filter_legacy_ajax_url'" ), 'admin-generated legacy AJAX URLs use the REST route' );
$check( false !== strpos( $router, "add_filter( 'home_url', 'sagnis_filter_legacy_ajax_url'" ), 'home-generated legacy AJAX URLs use the REST route' );
$check( false !== strpos( $router, "add_filter( 'site_url', 'sagnis_filter_legacy_ajax_url'" ), 'site-generated legacy AJAX URLs use the REST route' );
$check( false !== strpos( $router, "add_filter( 'network_admin_url', 'sagnis_filter_legacy_ajax_url'" ), 'network admin legacy AJAX URLs use the REST route' );
$check( false !== strpos( $router, "return '' !== \$query ? \$url . '?' . \$query : \$url;" ), 'generated legacy AJAX URL filters preserve query strings' );
$check( false !== strpos( $router, '$request->get_params()' ), 'compatibility route restores REST parameters for legacy callbacks' );
$check( false !== strpos( $router, 'parse_str( $request->get_body()' ), 'compatibility route parses raw form bodies for legacy callbacks' );
$check( false !== strpos( $router, "'permission_callback' => '__return_true'" ), 'route leaves legacy action permissions to WordPress callbacks' );
$check( false !== strpos( $router, 'wp_ajax_nopriv_' ), 'guest AJAX hooks remain supported' );
$check( false !== strpos( $router, 'wp_ajax_' ), 'authenticated third-party AJAX hooks remain supported' );
$check( false !== strpos( $router, "require_once ABSPATH . 'wp-admin/includes/ajax-actions.php'" ), 'core AJAX callbacks remain loaded' );
$check( false !== strpos( $router, "wp_die( '0', 400 )" ), 'unknown actions retain the legacy bad-request response' );
$check( false !== strpos( $router, '$_SERVER[\'QUERY_STRING\']' ), 'query parameters survive the redirect' );

echo "Sagnis issue #194 tests passed ({$tests} assertions).\n";
