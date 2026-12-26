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

/**
 * Prepare the REST compatibility request before WordPress loads plugins.
 */
function sagnis_prepare_legacy_ajax_rest_request() {
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
	$path        = (string) parse_url( $request_uri, PHP_URL_PATH );

	if ( ! preg_match( '#/wp-json/sagnis/v1/legacy-ajax$#', $path ) ) {
		return;
	}

	if ( ! defined( 'DOING_AJAX' ) ) {
		define( 'DOING_AJAX', true );
	}
	if ( ! defined( 'WP_ADMIN' ) ) {
		define( 'WP_ADMIN', true );
	}
}

/**
 * Mark the request after WordPress has parsed its rewrite/query request.
 *
 * @param WP $wp WordPress bootstrap instance.
 */
function sagnis_route_legacy_ajax_request( $wp ) {
	$request_uri = isset( $_SERVER['REQUEST_URI'] ) ? (string) $_SERVER['REQUEST_URI'] : '';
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
	$target = '../wp-json/sagnis/v1/legacy-ajax' . $query;

	header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
	header( 'Deprecation: true' );
	header( 'X-Sagnis-Deprecation: admin-ajax.php is deprecated; use /wp-json/sagnis/v1/legacy-ajax' );
	header( 'Link: <' . $target . '>; rel="successor-version"' );
	error_log( 'Sagnis: deprecated admin-ajax.php request; use /wp-json/sagnis/v1/legacy-ajax' );
	header( 'Location: ' . $target, true, 307 );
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
 * Register Sagnis's REST compatibility hook after WordPress is loaded.
 */
function sagnis_register_legacy_ajax_hooks() {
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
	$path_only = (string) parse_url( (string) $path, PHP_URL_PATH );

	if ( ! preg_match( '#(?:^|/)admin-ajax\.php$#', $path_only ) ) {
		return $url;
	}

	$query = (string) parse_url( (string) $path, PHP_URL_QUERY );
	$url   = rest_url( 'sagnis/v1/legacy-ajax' );

	return '' !== $query ? $url . '?' . $query : $url;
}

/**
 * Dispatch a redirected request using WordPress's legacy AJAX contract.
 *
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
	 * Rehydrate them so existing AJAX callbacks receive the same input.
	 */
	$body_params = $request instanceof WP_REST_Request ? $request->get_params() : array();
	if ( $request instanceof WP_REST_Request && '' !== $request->get_body() ) {
		$raw_body_params = array();
		parse_str( $request->get_body(), $raw_body_params );
		$body_params = array_merge( $body_params, $raw_body_params );
	}
	$file_params = $request instanceof WP_REST_Request ? $request->get_file_params() : array();
	$_POST       = array_merge( $_POST, $body_params );
	$_REQUEST    = array_merge( $_REQUEST, $_POST );
	$_FILES      = array_merge( $_FILES, $file_params );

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

	if ( ! empty( $_GET['action'] ) && in_array( $_GET['action'], $core_actions_get, true ) ) {
		add_action( 'wp_ajax_' . $_GET['action'], 'wp_ajax_' . str_replace( '-', '_', $_GET['action'] ), 1 );
	}

	if ( ! empty( $_POST['action'] ) && in_array( $_POST['action'], $core_actions_post, true ) ) {
		add_action( 'wp_ajax_' . $_POST['action'], 'wp_ajax_' . str_replace( '-', '_', $_POST['action'] ), 1 );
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
