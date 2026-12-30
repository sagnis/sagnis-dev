<?php
/**
 * HTTP probe for Sagnis #275 routing/debug drop-ins (ePHPm and FluxDB).
 * Runs inside the target HTTP server (ephpm serve or php -S) via wp-content/s275-probe.php.
 * Payload JSON file path passed via X-S275-Payload-File header; token in X-S275-Token header.
 * Always writes JSON result after ===S275JSON=== on shutdown so exit/wp_die never loses evidence.
 */

$token_const_file = dirname( __DIR__ ) . '/wp-content/mu-plugins/s275-auth.php';
if ( is_file( $token_const_file ) ) {
	require_once $token_const_file;
}
$expected_token = defined( 'S275_PROBE_TOKEN' ) ? (string) S275_PROBE_TOKEN : '';
$given_token    = (string) ( $_SERVER['HTTP_X_S275_TOKEN'] ?? '' );
if ( '' === $expected_token || ! hash_equals( $expected_token, $given_token ) ) {
	http_response_code( 403 );
	echo 'forbidden';
	exit;
}

$payload_file          = (string) ( $_SERVER['HTTP_X_S275_PAYLOAD_FILE'] ?? '' );
$GLOBALS['S275_PAYLOAD'] = json_decode( (string) ( is_file( $payload_file ) ? file_get_contents( $payload_file ) : '' ), true );
if ( ! is_array( $GLOBALS['S275_PAYLOAD'] ) ) {
	$GLOBALS['S275_PAYLOAD'] = array();
}
$P = $GLOBALS['S275_PAYLOAD'];

if ( ! empty( $P['define_installing'] ) && ! defined( 'WP_INSTALLING' ) ) {
	define( 'WP_INSTALLING', true );
}
if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}
if ( ! empty( $P['define_installing'] ) ) {
	$_SERVER['REQUEST_URI'] = '/wp-admin/install.php';
	$_SERVER['PHP_SELF']    = '/wp-admin/install.php';
	$_SERVER['SCRIPT_NAME'] = '/wp-admin/install.php';
}

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$GLOBALS['S275_OUT'] = array(
	'action'   => (string) ( $P['action'] ?? 'inspect' ),
	'completed'=> false,
	'flushed'  => false,
);

function s275_send_result() {
	if ( ! empty( $GLOBALS['S275_OUT']['flushed'] ) ) {
		return;
	}
	$GLOBALS['S275_OUT']['flushed'] = true;
	$GLOBALS['S275_OUT']['last_php_error'] = error_get_last();
	$GLOBALS['S275_OUT']['blog_id_at_shutdown'] = function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : null;
	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) ) {
		$err_obj = isset( $wpdb->error ) && is_object( $wpdb->error ) && method_exists( $wpdb->error, 'get_error_message' ) ? $wpdb->error->get_error_message() : ( is_string( $wpdb->error ?? null ) ? $wpdb->error : null );
		$GLOBALS['S275_OUT']['wpdb_diag_at_shutdown'] = array(
			'class' => get_class( $wpdb ),
			'last_error' => $wpdb->last_error ?? null,
			'error_prop' => $err_obj,
			'last_connection' => $wpdb->last_connection ?? null,
			'dataset' => $wpdb->dataset ?? null,
			'table_prop' => $wpdb->table ?? null,
			'show_errors' => $wpdb->show_errors ?? null,
			'fluxdb_server_datasets' => isset( $wpdb->fluxdb_servers ) && is_array( $wpdb->fluxdb_servers ) ? array_keys( $wpdb->fluxdb_servers ) : null,
			'fluxdb_table' => $wpdb->table ?? null,
		);
	}
	if ( ! headers_sent() ) {
		http_response_code( 200 );
		header( 'Content-Type: application/json' );
	}
	echo "\n===S275JSON===\n" . json_encode( $GLOBALS['S275_OUT'], JSON_UNESCAPED_SLASHES );
}
register_shutdown_function( 's275_send_result' );

$GLOBALS['S275_OUT']['wp_load_completed'] = false;
try {
	require dirname( __DIR__ ) . '/wp-load.php';
	$GLOBALS['S275_OUT']['wp_load_completed'] = true;
} catch ( Throwable $be ) {
	$GLOBALS['S275_OUT']['wp_load_exception'] = array( 'class' => get_class( $be ), 'message' => substr( $be->getMessage(), 0, 800 ) );
	s275_send_result();
	return;
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/ms.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';

$out = &$GLOBALS['S275_OUT'];
$P   = $GLOBALS['S275_PAYLOAD'];
$action = (string) ( $P['action'] ?? 'inspect' );
$admin_pass = (string) ( $P['admin_pass'] ?? 'AdminPass-12345678' );

function s275_base_state() {
	global $wpdb;
	return array(
		'wpdb_class' => get_class( $wpdb ),
		'is_multisite' => is_multisite(),
		'blog_id' => get_current_blog_id(),
		'prefix' => $wpdb->prefix,
		'base_prefix' => $wpdb->base_prefix,
		'options_table' => $wpdb->options,
		'posts_table' => $wpdb->posts,
		'users_table' => $wpdb->users,
		'usermeta_table' => $wpdb->usermeta,
		'get_blog_prefix_0' => $wpdb->get_blog_prefix( 0 ),
		'get_blog_prefix_1' => $wpdb->get_blog_prefix( 1 ),
		'get_blog_prefix_2' => $wpdb->get_blog_prefix( 2 ),
		'get_blog_prefix_declaring_class' => ( new ReflectionMethod( $wpdb, 'get_blog_prefix' ) )->getDeclaringClass()->getName(),
		'wp_install_file' => function_exists( 'wp_install' ) ? ( new ReflectionFunction( 'wp_install' ) )->getFileName() : null,
		'sagnis_width_const' => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? SAGNIS_SITE_TABLE_WIDTH : null,
		'db_version' => method_exists( $wpdb, 'db_version' ) ? $wpdb->db_version() : null,
		'db_server_info' => method_exists( $wpdb, 'db_server_info' ) ? $wpdb->db_server_info() : null,
		'home' => home_url(),
		'blogname' => get_option( 'blogname' ),
		'is_blog_installed' => function_exists( 'is_blog_installed' ) ? (bool) is_blog_installed() : null,
		'dataset_after_options_query' => null,
	);
}

try {
	global $wpdb;

	// Query logging baseline.
	if ( property_exists( $wpdb, 'save_queries' ) ) {
		$wpdb->save_queries = true;
	}
	$wpdb->queries = array();
	$wpdb->last_error = '';

	if ( 'inspect' === $action ) {
		$out['state'] = s275_base_state();
		// Explicit site 1 options query dataset (FluxDB $wpdb->dataset).
		$s1_direct = $wpdb->get_row( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'" );
		$s1_dataset = isset( $wpdb->dataset ) ? $wpdb->dataset : null;
		$s1_dbname  = isset( $wpdb->last_used_server['name'] ) ? $wpdb->last_used_server['name'] : null;
		$s1_table_after_query = isset( $wpdb->table ) ? $wpdb->table : null;
		$users_cnt = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
		$users_dataset = isset( $wpdb->dataset ) ? $wpdb->dataset : null;
		$users_dbname  = isset( $wpdb->last_used_server['name'] ) ? $wpdb->last_used_server['name'] : null;
		$sw = array( 'caller_blog' => get_current_blog_id() );
		$s2_dataset = null;
		$s2_dbname  = null;
		if ( is_multisite() ) {
			$has_blog2 = (bool) $wpdb->get_var( "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id = 2" );
			$sw['blog2_row_exists'] = $has_blog2;
			if ( $has_blog2 ) {
				switch_to_blog( 2 );
				$sw['sub_blog_id'] = get_current_blog_id();
				$sw['sub_prefix'] = $wpdb->prefix;
				$sw['sub_options_table'] = $wpdb->options;
				$sw['sub_posts_table'] = $wpdb->posts;
				$sw['sub_users_table'] = $wpdb->users;
				$sw['sub_blogname'] = get_option( 'blogname' );
				$wpdb->get_row( "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'" );
				$s2_dataset = isset( $wpdb->dataset ) ? $wpdb->dataset : null;
				$s2_dbname  = isset( $wpdb->last_used_server['name'] ) ? $wpdb->last_used_server['name'] : null;
				$sw['dataset_for_site2_options'] = $s2_dataset;
				$sw['ms_is_switched_inside'] = ms_is_switched();
				restore_current_blog();
			}
		}
		$sw['blog_after_restore'] = get_current_blog_id();
		$sw['ms_is_switched_after'] = is_multisite() && ms_is_switched();
		$sw['prefix_after_restore'] = $wpdb->prefix;
		$out['switch_check'] = $sw;
		$out['query_routing'] = array(
			'dataset_for_site1_options' => $s1_dataset,
			'db_for_site1_options' => $s1_dbname,
			'dataset_for_site2_options' => $s2_dataset,
			'db_for_site2_options' => $s2_dbname,
			'dataset_for_shared_users' => $users_dataset,
			'db_for_shared_users' => $users_dbname,
			'table_prop_on_site1' => $s1_table_after_query,
		);
		$q_before = is_array( $wpdb->queries ) ? count( $wpdb->queries ) : 0;
		$wpdb->get_var( 'SELECT 11 AS s275_probe_a' );
		$wpdb->get_var( 'SELECT 22 AS s275_probe_b' );
		$wpdb->get_var( 'SELECT 33 AS s275_probe_c' );
		$q_after = is_array( $wpdb->queries ) ? count( $wpdb->queries ) : 0;
		$out['logging'] = array(
			'savequeries_const' => defined( 'SAVEQUERIES' ) && SAVEQUERIES,
			'queries_logged_count' => $q_after,
			'queries_added_by_3_explicit_sql_queries' => $q_after - $q_before,
			'first_logged_entry' => ( is_array( $wpdb->queries ) && ! empty( $wpdb->queries[0] ) ) ? $wpdb->queries[0] : null,
			'last_error' => $wpdb->last_error,
		);
		$out['admin_auth_ok'] = ! is_wp_error( wp_authenticate( 'admin', $admin_pass ) );
		$out['roles_site1'] = array( 'administrator' => (bool) get_role( 'administrator' ), 'editor' => (bool) get_role( 'editor' ) );
	} elseif ( 'install_programmatic' === $action ) {
		$out['pre_call_wp_install_file'] = ( new ReflectionFunction( 'wp_install' ) )->getFileName();
		$out['pre_call_prefix'] = $wpdb->prefix;
		$ret = null;
		$exc = null;
		$die_cb = static function () {
			return static function ( $message, $title = '' ) {
				$clean = trim( preg_replace( '/\s+/', ' ', preg_replace( '/<[^>]+>/', ' ', (string) $message ) ) );
				throw new RuntimeException( 'WP_DIE: ' . substr( $clean, 0, 600 ) );
			};
		};
		add_filter( 'wp_die_handler', $die_cb, 1 );
		try {
			$ret = wp_install( 'S275 Prog Site', 'admin', 'admin@example.test', true, '', $admin_pass, 'en_US' );
		} catch ( Throwable $e ) {
			$exc = array( 'class' => get_class( $e ), 'message' => substr( $e->getMessage(), 0, 700 ) );
		} finally {
			remove_filter( 'wp_die_handler', $die_cb, 1 );
		}
		$out['install_ret_url'] = is_array( $ret ) ? ( $ret['url'] ?? null ) : $ret;
		$out['install_exception'] = $exc;
		$out['last_error_after_install'] = $wpdb->last_error;
		$out['state_immediately_after_install'] = s275_base_state();
	} elseif ( 'create_site2' === $action ) {
		$domain = (string) parse_url( home_url(), PHP_URL_HOST );
		$port   = (int) parse_url( home_url(), PHP_URL_PORT );
		if ( $port ) {
			$domain .= ':' . $port;
		}
		$blog_title = (string) ( $P['blog_title'] ?? 'S275 Site Two' );
		$path       = (string) ( $P['path'] ?? '/sub2/' );
		$bid = wpmu_create_blog( $domain, $path, $blog_title, 1, array( 'public' => 1 ), 1 );
		$out['create_blog_result'] = is_wp_error( $bid ) ? array( 'wp_error' => $bid->get_error_code(), 'message' => $bid->get_error_message() ) : $bid;
		if ( is_numeric( $bid ) ) {
			$bid = (int) $bid;
			switch_to_blog( $bid );
			update_option( 'blogname', $blog_title );
			$home_for_sub = (string) parse_url( home_url(), PHP_URL_SCHEME ) . '://' . $domain . untrailingslashit( $path );
			update_option( 'home', $home_for_sub );
			update_option( 'siteurl', $home_for_sub );
			$pid = wp_insert_post( array( 'post_title' => $blog_title . '_MARKER_POST', 'post_content' => 'Subsite marker content', 'post_status' => 'publish', 'post_author' => 1, 'post_type' => 'post' ) );
			// Ensure uploads base dirs exist so site deletion cleanup has no core filesystem opendir warning.
			$up = wp_upload_dir();
			if ( ! empty( $up['basedir'] ) ) { wp_mkdir_p( $up['basedir'] ); }
			wp_mkdir_p( ABSPATH . 'wp-content/uploads/sites/' . $bid );
			$out['site2_info'] = array( 'blog_id' => get_current_blog_id(), 'prefix' => $wpdb->prefix, 'options_table' => $wpdb->options, 'posts_table' => $wpdb->posts, 'dataset' => isset( $wpdb->dataset ) ? $wpdb->dataset : null, 'home' => home_url(), 'inserted_post_id' => $pid, 'insert_error' => $wpdb->last_error );
			restore_current_blog();
		}
		$out['blog_after_restore'] = get_current_blog_id();
		$out['ms_is_switched_after_restore'] = is_multisite() && ms_is_switched();
		$out['prefix_after_restore'] = $wpdb->prefix;
	} elseif ( 'roles_and_switch' === $action ) {
		$uid = username_exists( 's275editor' );
		if ( ! $uid ) {
			$uid = wp_create_user( 's275editor', 'EditorPass-123456', 's275editor@example.test' );
		}
		$out['editor_uid'] = is_wp_error( $uid ) ? array( 'wp_error' => $uid->get_error_message() ) : $uid;
		$ri = array();
		foreach ( array( 1, 2 ) as $b ) {
			switch_to_blog( $b );
			if ( $uid && ! is_wp_error( $uid ) ) {
				$u = new WP_User( (int) $uid, '', $b );
				$u->set_role( 1 === $b ? 'administrator' : 'editor' );
			}
			$u2 = ( $uid && ! is_wp_error( $uid ) ) ? new WP_User( (int) $uid, '', $b ) : null;
			$ri[ $b ] = array(
				'blog_id' => get_current_blog_id(),
				'prefix' => $wpdb->prefix,
				'users_table' => $wpdb->users,
				'usermeta_table' => $wpdb->usermeta,
				'options_table' => $wpdb->options,
				'role_opt_present' => (bool) get_option( $wpdb->prefix . 'user_roles' ),
				'admin_role_present' => (bool) get_role( 'administrator' ),
				'editor_role_present' => (bool) get_role( 'editor' ),
				'user_roles_for_editor' => $u2 ? $u2->roles : null,
				'user_can_manage_options' => ( $u2 && $u2->ID ) ? user_can( $u2->ID, 'manage_options' ) : null,
				'is_user_member_of_blog' => ( $uid && ! is_wp_error( $uid ) ) ? (bool) is_user_member_of_blog( (int) $uid, $b ) : null,
			);
			restore_current_blog();
		}
		$out['roles_info'] = $ri;
		$out['shared_users_table'] = ( $ri[1]['users_table'] === $ri[2]['users_table'] && $ri[1]['usermeta_table'] === $ri[2]['usermeta_table'] );
		$out['ms_is_switched_after'] = is_multisite() && ms_is_switched();
		$out['admin_auth_ok_after'] = ! is_wp_error( wp_authenticate( 'admin', $admin_pass ) );
		$out['capability_meta_keys'] = $wpdb->get_col( "SELECT DISTINCT meta_key FROM {$wpdb->usermeta} WHERE meta_key LIKE '%capabilities'" );
		sort( $out['capability_meta_keys'] );
	} elseif ( 'schema_upgrade' === $action ) {
		$tname = $wpdb->base_prefix . 's275_delta_test';
		$sql1 = "CREATE TABLE {$tname} (\n\tid bigint(20) unsigned NOT NULL auto_increment,\n\tlabel varchar(64) NOT NULL default '',\n\tPRIMARY KEY  (id)\n)";
		$sql2 = "CREATE TABLE {$tname} (\n\tid bigint(20) unsigned NOT NULL auto_increment,\n\tlabel varchar(64) NOT NULL default '',\n\textra_col varchar(32) NOT NULL default '',\n\tPRIMARY KEY  (id)\n)";
		$wpdb->last_error = '';
		$r1 = null; $e1 = null; $r2 = null; $e2 = null; $r3 = null; $e3 = null;
		try { $r1 = dbDelta( $sql1 ); } catch ( Throwable $ex ) { $e1 = $ex->getMessage(); }
		$err1 = $wpdb->last_error;
		$wpdb->last_error = '';
		try { $r2 = dbDelta( $sql2 ); } catch ( Throwable $ex ) { $e2 = $ex->getMessage(); }
		$err2 = $wpdb->last_error;
		$wpdb->last_error = '';
		try { $r3 = dbDelta( $sql2 ); } catch ( Throwable $ex ) { $e3 = $ex->getMessage(); }
		$err3 = $wpdb->last_error;
		$out['dbDelta_create'] = array( 'ret' => $r1, 'exc' => $e1, 'last_error' => $err1 );
		$out['dbDelta_add_column'] = array( 'ret' => $r2, 'exc' => $e2, 'last_error' => $err2 );
		$out['dbDelta_idempotent_rerun'] = array( 'ret' => $r3, 'exc' => $e3, 'last_error' => $err3 );
		$out['delta_columns'] = $wpdb->get_col( "SHOW COLUMNS FROM {$tname}" );

		$wpdb->last_error = '';
		$mk_exc = null;
		ob_start();
		try { make_db_current_silent( 'all' ); } catch ( Throwable $me ) { $mk_exc = array( 'class' => get_class( $me ), 'message' => substr( $me->getMessage(), 0, 400 ) ); }
		ob_end_clean();
		$out['make_db_current_silent'] = array( 'exc' => $mk_exc, 'last_error' => $wpdb->last_error );

		// Core wp_upgrade() per site (as in #228 schema upgrades).
		$up_info = array();
		foreach ( array( 1, 2 ) as $b ) {
			if ( 2 === $b && ! $wpdb->get_var( "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id = 2" ) ) {
				continue;
			}
			switch_to_blog( $b );
			$dbv_before = (string) get_option( 'db_version' );
			$bn_before  = (string) get_option( 'blogname' );
			$wpdb->last_error = '';
			$u_exc = null;
			ob_start();
			try { wp_upgrade(); } catch ( Throwable $ue ) { $u_exc = $ue->getMessage(); }
			ob_end_clean();
			$up_info[ $b ] = array( 'db_version_before' => $dbv_before, 'db_version_after' => (string) get_option( 'db_version' ), 'blogname_before' => $bn_before, 'blogname_after' => (string) get_option( 'blogname' ), 'exc' => $u_exc, 'last_error' => $wpdb->last_error );
			restore_current_blog();
		}
		$out['wp_upgrade_per_site'] = $up_info;
		$out['blogname_site1_after'] = get_option( 'blogname' );
		$out['ms_is_switched_after'] = is_multisite() && ms_is_switched();
	} elseif ( 'delete_site' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 2 );
		$exc = null;
		$wpdb->last_error = '';
		try {
			wpmu_delete_blog( $bid, true );
		} catch ( Throwable $de ) {
			$exc = array( 'class' => get_class( $de ), 'message' => substr( $de->getMessage(), 0, 500 ) );
		}
		$out['delete_exception'] = $exc;
		$out['delete_last_error'] = $wpdb->last_error;
		$out['blogs_after'] = $wpdb->get_results( "SELECT blog_id, domain, path FROM {$wpdb->blogs} ORDER BY blog_id" );
		$out['site1_blogname_after'] = get_option( 'blogname' );
		$out['site1_options_table_after'] = $wpdb->options;
	}

	$out['completed'] = true;
} catch ( Throwable $e ) {
	$out['top_exception'] = array( 'class' => get_class( $e ), 'message' => substr( $e->getMessage(), 0, 800 ), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
}

s275_send_result();
