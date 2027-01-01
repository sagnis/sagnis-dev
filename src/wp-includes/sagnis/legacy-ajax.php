<?php
/**
 * Legacy admin-ajax compatibility router.
 *
 * The physical wp-admin/admin-ajax.php entry point is removed. Requests to its
 * historical URL are redirected by the front controller and arrive here via a
 * versioned REST route. The dispatcher intentionally preserves WordPress's
 * existing action hooks and response behavior.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Mark the request after WordPress has parsed its rewrite/query request.
 *
 * @param WP $wp WordPress bootstrap instance.
 */
function sagnis_route_legacy_ajax_request( $wp ) {
	if ( ! isset( $_SERVER['REQUEST_URI'] ) || false === strpos( (string) $_SERVER['REQUEST_URI'], 'admin-ajax.php' ) ) {
		return;
	}
	$request_uri = (string) $_SERVER['REQUEST_URI'];
	$path        = (string) parse_url( $request_uri, PHP_URL_PATH );

	if ( preg_match( '#/wp-admin/admin-ajax\.php$#', $path ) ) {
		$wp->query_vars['sagnis_legacy_ajax'] = 1;
	}
}

/**
 * Redirect the marked request through the REST compatibility route.
 */
function sagnis_maybe_redirect_legacy_ajax() {
	if ( ! get_query_var( 'sagnis_legacy_ajax' ) ) {
		return;
	}

	$query_string = isset( $_SERVER['QUERY_STRING'] ) ? str_replace( array( "\r", "\n" ), '', (string) $_SERVER['QUERY_STRING'] ) : '';
	$query        = '' !== $query_string ? '?' . $query_string : '';
	if ( ! isset( $_GET['action'] ) && isset( $_POST['action'] ) && is_scalar( $_POST['action'] ) ) {
		$query .= ( '' === $query ? '?' : '&' ) . 'action=' . rawurlencode( (string) $_POST['action'] );
	}
	// Strip angle brackets so untrusted query values cannot break the Link header's <...> delimiters.
	$query  = str_replace( array( '<', '>' ), array( '', '' ), $query );
	$target = '../wp-json/sagnis/v1/legacy-ajax' . $query;

	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
	header( 'Deprecation: true' );
	header( 'X-Sagnis-Deprecation: admin-ajax.php is deprecated; use /wp-json/sagnis/v1/legacy-ajax' );
	header( 'Link: <' . $target . '>; rel="successor-version"' );
	header( 'Location: ' . $target, true, 307 );

	// Standard WordPress deprecation channel after headers are queued (never breaks the 307).
	if ( function_exists( '_deprecated_file' ) ) {
		_deprecated_file( 'wp-admin/admin-ajax.php', '1.0.0', '/wp-json/sagnis/v1/legacy-ajax' );
	}
	exit;
}

/**
 * Register the compatibility REST route.
 */
function sagnis_register_legacy_ajax_route() {
	register_rest_route(
		'sagnis/v1',
		'/legacy-ajax',
		array(
			'methods'             => 'GET, POST, PUT, PATCH, DELETE',
			'callback'            => 'sagnis_dispatch_legacy_ajax',
			'permission_callback' => '__return_true',
		)
	);
}
/**
 * Whether the current REST request targets the legacy admin-ajax compatibility route.
 *
 * Pure request inspection (0 SQL); supports pretty permalinks, index.php paths, and
 * `rest_route` query-var routing (including Playground scoped path prefixes).
 *
 * @return bool True when current request targets `/sagnis/v1/legacy-ajax`.
 */
function sagnis_legacy_ajax_is_rest_route_request() {
	if ( isset( $_GET['rest_route'] ) && is_string( $_GET['rest_route'] ) ) {
		return 1 === preg_match( '#^/sagnis/v1/legacy-ajax/?$#', '/' . ltrim( $_GET['rest_route'], '/' ) );
	}
	$uri  = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	$path = (string) parse_url( $uri, PHP_URL_PATH );
	return 1 === preg_match( '#/sagnis/v1/legacy-ajax/?$#', $path );
}

/**
 * Preserves cookie-authenticated user on the legacy admin-ajax REST compatibility route.
 *
 * Core `rest_cookie_check_errors` (priority 10 on `rest_authentication_errors`) clears the current
 * user to 0 whenever `wp_rest` nonce headers/params are absent, or rejects admin-ajax action nonces
 * with 403 because they are not `wp_rest` nonces. Real `wp-admin/admin-ajax.php` never checks a
 * `wp_rest` nonce: it authenticates the auth cookie and verifies per-action nonces and capabilities
 * inside each AJAX handler (`check_ajax_referer`, `current_user_can`, etc.).
 *
 * Scoped strictly to `/sagnis/v1/legacy-ajax` (all other REST routes keep core's strict nonce rules).
 * Returning `true` short-circuits `rest_cookie_check_errors` via its non-empty `$result` guard while
 * preserving any `WP_Error` from higher-priority authentication filters. Named callback (no closures).
 *
 * @param WP_Error|null|bool $result Authentication result so far.
 * @return WP_Error|null|true Authentication result.
 */
function sagnis_legacy_ajax_rest_authentication_errors( $result ) {
	if ( ! sagnis_legacy_ajax_is_rest_route_request() ) {
		return $result;
	}
	if ( function_exists( 'is_wp_error' ) && is_wp_error( $result ) ) {
		return $result;
	}
	if ( function_exists( 'wp_get_current_user' ) ) {
		// Ensure current user is initialized from valid auth cookies via determine_current_user.
		wp_get_current_user();
	}
	return true;
}

/**
 * Register Sagnis's REST compatibility hook after WordPress is loaded.
 */
function sagnis_register_legacy_ajax_hooks() {
	add_filter( 'rest_authentication_errors', 'sagnis_legacy_ajax_rest_authentication_errors', 9, 1 );
	add_action( 'rest_api_init', 'sagnis_register_legacy_ajax_route' );
	add_filter( 'admin_url', 'sagnis_filter_legacy_ajax_url', 10, 2 );
	add_filter( 'home_url', 'sagnis_filter_legacy_ajax_url', 10, 2 );
	add_filter( 'site_url', 'sagnis_filter_legacy_ajax_url', 10, 2 );
	add_filter( 'network_admin_url', 'sagnis_filter_legacy_ajax_url', 10, 2 );
}

/**
 * Replace generated legacy AJAX URLs with the direct REST compatibility URL.
 *
 * Hard-coded legacy URLs still use the 307 compatibility redirect.
 *
 * @param string $url  Generated URL.
 * @param string $path Requested path.
 * @return string
 */
function sagnis_filter_legacy_ajax_url( $url, $path ) {
	if ( ! is_string( $path ) || '' === $path || false === strpos( $path, 'admin-ajax.php' ) ) {
		return $url;
	}
	$path_only = (string) parse_url( $path, PHP_URL_PATH );

	if ( ! preg_match( '#(?:^|/)admin-ajax\.php$#', $path_only ) ) {
		return $url;
	}

	$query = (string) parse_url( (string) $path, PHP_URL_QUERY );
	$url   = rest_url( 'sagnis/v1/legacy-ajax' );

	return '' !== $query ? $url . '?' . $query : $url;
}

/**
 * Build the legacy AJAX superglobals from isolated REST request parameters.
 *
 * Query parameters only populate `get`. Body parameters (plus decoded JSON
 * bodies for application/json, and raw form bodies for non-POST
 * application/x-www-form-urlencoded requests such as PUT/PATCH) populate
 * `post`; query parameters are never merged into `post`. `request` merges
 * cookies, query, and body parameters according to PHP's `request_order`
 * (defaulting to `GP`, so POST overrides GET).
 *
 * @param mixed  $query_params   Query string parameters.
 * @param mixed  $body_params    Parsed body parameters.
 * @param mixed  $raw_body       Raw request body.
 * @param mixed  $content_type   Request Content-Type header value.
 * @param mixed  $file_params    Uploaded file parameters.
 * @param string $request_method HTTP request method. Defaults to REQUEST_METHOD.
 * @return array{get: array, post: array, request: array, files: array}
 */
function sagnis_legacy_ajax_build_superglobals( $query_params, $body_params, $raw_body, $content_type, $file_params, $request_method = '' ) {
	$get   = is_array( $query_params ) ? $query_params : array();
	$post  = is_array( $body_params ) ? $body_params : array();
	$files = is_array( $file_params ) ? $file_params : array();

	if ( is_array( $content_type ) ) {
		$content_type = isset( $content_type['value'] ) ? (string) $content_type['value'] : '';
	}
	$mime_parts = explode( ';', strtolower( trim( (string) $content_type ) ), 2 );
	$mime       = trim( $mime_parts[0] );

	$method = '' !== (string) $request_method ? strtoupper( (string) $request_method ) : strtoupper( (string) ( $_SERVER['REQUEST_METHOD'] ?? 'POST' ) );
	$raw    = is_string( $raw_body ) ? $raw_body : '';

	if ( 'application/json' === $mime && '' !== $raw ) {
		$json_params = json_decode( $raw, true );
		if ( is_array( $json_params ) ) {
			$post = array_merge( $post, $json_params );
		}
	} elseif ( 'application/x-www-form-urlencoded' === $mime && 'POST' !== $method && '' !== $raw ) {
		$form_params = array();
		parse_str( $raw, $form_params );
		$post = array_merge( $post, $form_params );
	}

	$order        = (string) ini_get( 'request_order' );
	$order        = '' !== $order ? strtoupper( $order ) : 'GP';
	$sources      = array( 'G' => $get, 'P' => $post );
	$request_data = array();
	if ( isset( $_COOKIE ) && is_array( $_COOKIE ) && ! empty( $_COOKIE ) ) {
		$sources['C'] = $_COOKIE;
	}
	foreach ( str_split( $order ) as $source ) {
		if ( isset( $sources[ $source ] ) ) {
			$request_data = array_merge( $request_data, $sources[ $source ] );
		}
	}

	return array(
		'get'     => $get,
		'post'    => $post,
		'request' => $request_data,
		'files'   => $files,
	);
}

/**
 * Determine which core AJAX action callbacks apply to the request method.
 *
 * Mirrors wp-admin/admin-ajax.php: GET actions must arrive in `$_GET` and POST
 * actions must arrive in `$_POST`.
 *
 * @param mixed $get  Query parameters (`$_GET`).
 * @param mixed $post Body parameters (`$_POST`).
 * @return string[] Unique core action names to register on `wp_ajax_{action}`.
 */
function sagnis_legacy_ajax_core_action_registrations( $get, $post ) {
	$core_actions_get = array(
		'fetch-list',
		'ajax-tag-search',
		'imgedit-preview',
		'oembed-cache',
		'autocomplete-user',
		'dashboard-widgets',
		'logged-in',
		'rest-nonce',
	);

	$core_actions_post = array(
		'oembed-cache',
		'image-editor',
		'delete-comment',
		'delete-tag',
		'delete-link',
		'delete-meta',
		'delete-post',
		'trash-post',
		'untrash-post',
		'delete-page',
		'dim-comment',
		'add-link-category',
		'add-tag',
		'get-tagcloud',
		'get-comments',
		'replyto-comment',
		'edit-comment',
		'add-menu-item',
		'add-meta',
		'add-user',
		'closed-postboxes',
		'hidden-columns',
		'meta-box-reordering',
		'update-welcome-panel',
		'menu-get-metabox',
		'wp-link-ajax',
		'menu-locations-save',
		'menu-quick-search',
		'meta-box-order',
		'get-permalink',
		'sample-permalink',
		'inline-save',
		'inline-save-tax',
		'find_posts',
		'widgets-order',
		'save-widget',
		'delete-inactive-widgets',
		'set-post-thumbnail',
		'date_format',
		'time_format',
		'wp-remove-post-lock',
		'dismiss-wp-pointer',
		'upload-attachment',
		'get-attachment',
		'query-attachments',
		'save-attachment',
		'save-attachment-compat',
		'send-link-to-editor',
		'send-attachment-to-editor',
		'save-attachment-order',
		'media-create-image-subsizes',
		'heartbeat',
		'get-revision-diffs',
		'save-user-color-scheme',
		'update-widget',
		'query-themes',
		'parse-embed',
		'set-attachment-thumbnail',
		'parse-media-shortcode',
		'destroy-sessions',
		'install-plugin',
		'activate-plugin',
		'update-plugin',
		'crop-image',
		'generate-password',
		'save-wporg-username',
		'delete-plugin',
		'search-plugins',
		'search-install-plugins',
		'activate-plugin',
		'update-theme',
		'delete-theme',
		'install-theme',
		'get-post-thumbnail-html',
		'get-community-events',
		'edit-theme-plugin-file',
		'wp-privacy-export-personal-data',
		'wp-privacy-erase-personal-data',
		'health-check-site-status-result',
		'health-check-dotorg-communication',
		'health-check-is-in-debug-mode',
		'health-check-background-updates',
		'health-check-loopback-requests',
		'health-check-get-sizes',
		'toggle-auto-updates',
		'send-password-reset',
	);

	// Deprecated.
	$core_actions_post_deprecated = array(
		'wp-fullscreen-save-post',
		'press-this-save-post',
		'press-this-add-category',
		'health-check-dotorg-communication',
		'health-check-is-in-debug-mode',
		'health-check-background-updates',
		'health-check-loopback-requests',
	);

	$core_actions_post = array_merge( $core_actions_post, $core_actions_post_deprecated );

	$actions = array();
	if ( is_array( $get ) && isset( $get['action'] ) && is_scalar( $get['action'] ) && in_array( (string) $get['action'], $core_actions_get, true ) ) {
		$actions[] = (string) $get['action'];
	}
	if ( is_array( $post ) && isset( $post['action'] ) && is_scalar( $post['action'] ) && in_array( (string) $post['action'], $core_actions_post, true ) ) {
		$actions[] = (string) $post['action'];
	}

	return array_values( array_unique( $actions ) );
}

/**
 * Dispatch a redirected request using WordPress's legacy AJAX contract.
 *
 * DOING_AJAX and WP_ADMIN are defined only here, inside the REST route callback,
 * after REST routing and plugin bootstrap have already run.
 *
 * @param WP_REST_Request $request REST request.
 * @return never
 */
function sagnis_dispatch_legacy_ajax( $request ) {
	if ( ! defined( 'DOING_AJAX' ) ) {
		define( 'DOING_AJAX', true );
	}
	if ( ! defined( 'WP_ADMIN' ) ) {
		define( 'WP_ADMIN', true );
	}

	/*
	 * REST requests do not populate the superglobals used by admin-ajax.php.
	 * Rehydrate them from isolated query/body sources so existing AJAX callbacks
	 * receive the same input without merging query params into $_POST.
	 */
	if ( $request instanceof WP_REST_Request ) {
		$query_params = $request->get_query_params();
		$body_params  = $request->get_body_params();
		$file_params  = $request->get_file_params();
		$raw_body     = (string) $request->get_body();
		$content_type = (string) $request->get_header( 'content-type' );
		$method       = $request->get_method();
		if ( 0 === stripos( trim( $content_type ), 'application/json' ) ) {
			$json_params = $request->get_json_params();
			if ( is_array( $json_params ) ) {
				$body_params = array_merge( $body_params, $json_params );
			}
		}
	} else {
		$query_params = isset( $_GET ) && is_array( $_GET ) ? $_GET : array();
		$body_params  = isset( $_POST ) && is_array( $_POST ) ? $_POST : array();
		$file_params  = isset( $_FILES ) && is_array( $_FILES ) ? $_FILES : array();
		$raw_body     = (string) file_get_contents( 'php://input' );
		$content_type = isset( $_SERVER['CONTENT_TYPE'] ) ? (string) $_SERVER['CONTENT_TYPE'] : '';
		$method       = isset( $_SERVER['REQUEST_METHOD'] ) ? (string) $_SERVER['REQUEST_METHOD'] : 'GET';
	}

	$superglobals = sagnis_legacy_ajax_build_superglobals( $query_params, $body_params, $raw_body, $content_type, $file_params, $method );
	$_GET         = $superglobals['get'];
	$_POST        = $superglobals['post'];
	$_REQUEST     = $superglobals['request'];
	$_FILES       = $superglobals['files'];

	send_origin_headers();
	header( 'Content-Type: text/html; charset=' . get_option( 'blog_charset' ) );
	header( 'X-Robots-Tag: noindex' );

	if ( empty( $_REQUEST['action'] ) || ! is_scalar( $_REQUEST['action'] ) ) {
		wp_die( '0', 400 );
	}

	require_once ABSPATH . 'wp-admin/includes/admin.php';
	require_once ABSPATH . 'wp-admin/includes/ajax-actions.php';

	send_nosniff_header();
	nocache_headers();
	do_action( 'admin_init' );

	foreach ( sagnis_legacy_ajax_core_action_registrations( $_GET, $_POST ) as $core_action ) {
		add_action( 'wp_ajax_' . $core_action, 'wp_ajax_' . str_replace( '-', '_', $core_action ), 1 );
	}

	add_action( 'wp_ajax_nopriv_generate-password', 'wp_ajax_nopriv_generate_password' );
	add_action( 'wp_ajax_nopriv_heartbeat', 'wp_ajax_nopriv_heartbeat', 1 );
	add_action( 'wp_ajax_check_plugin_dependencies', array( 'WP_Plugin_Dependencies', 'check_plugin_dependencies_during_ajax' ) );

	$action = $_REQUEST['action'];

	if ( is_user_logged_in() ) {
		if ( ! has_action( "wp_ajax_{$action}" ) ) {
			wp_die( '0', 400 );
		}
		do_action( "wp_ajax_{$action}" );
	} else {
		if ( ! has_action( "wp_ajax_nopriv_{$action}" ) ) {
			wp_die( '0', 400 );
		}
		do_action( "wp_ajax_nopriv_{$action}" );
	}

	wp_die( '0' );
}
