<?php
/**
 * HTTP probe for Sagnis #229 W3 Total Cache live database caching (standard driver).
 * Runs inside `php -S` via wp-content/s229-probe.php with X-S229-Payload-File header and X-S229-Token.
 */

$token_const_file = dirname( __DIR__ ) . '/wp-content/mu-plugins/s229-auth.php';
if ( is_file( $token_const_file ) ) {
	require_once $token_const_file;
}
$expected_token = defined( 'S229_PROBE_TOKEN' ) ? (string) S229_PROBE_TOKEN : '';
$given_token    = (string) ( $_SERVER['HTTP_X_S229_TOKEN'] ?? '' );
if ( '' === $expected_token || ! hash_equals( $expected_token, $given_token ) ) {
	http_response_code( 403 );
	echo 'forbidden';
	exit;
}

$payload_file            = (string) ( $_SERVER['HTTP_X_S229_PAYLOAD_FILE'] ?? '' );
$GLOBALS['S229_PAYLOAD'] = json_decode( (string) ( is_file( $payload_file ) ? file_get_contents( $payload_file ) : '' ), true );
if ( ! is_array( $GLOBALS['S229_PAYLOAD'] ) ) {
	$GLOBALS['S229_PAYLOAD'] = array();
}
$P = $GLOBALS['S229_PAYLOAD'];

if ( ! empty( $P['define_installing'] ) && ! defined( 'WP_INSTALLING' ) ) {
	define( 'WP_INSTALLING', true );
}
// W3TC deliberately refuses DB caching when WP_ADMIN is defined; leave it undefined for cache/inspect probes.
$s229_admin_actions = array( 'install_programmatic', 'create_site2', 'roles_and_switch', 'schema_upgrade', 'delete_site' );
if ( in_array( (string) ( $P['action'] ?? 'inspect' ), $s229_admin_actions, true ) && ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}
if ( ! empty( $P['define_installing'] ) ) {
	$_SERVER['REQUEST_URI'] = '/wp-admin/install.php';
	$_SERVER['PHP_SELF']    = '/wp-admin/install.php';
	$_SERVER['SCRIPT_NAME'] = '/wp-admin/install.php';
}

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$GLOBALS['S229_OUT'] = array( 'action' => (string) ( $P['action'] ?? 'inspect' ), 'completed' => false, 'flushed' => false );

function s229_send_result() {
	if ( ! empty( $GLOBALS['S229_OUT']['flushed'] ) ) {
		return;
	}
	$GLOBALS['S229_OUT']['flushed'] = true;
	$GLOBALS['S229_OUT']['last_php_error'] = error_get_last();
	global $wpdb;
	if ( isset( $wpdb ) && is_object( $wpdb ) ) {
		$err_obj = isset( $wpdb->error ) && is_object( $wpdb->error ) && method_exists( $wpdb->error, 'get_error_message' ) ? $wpdb->error->get_error_message() : ( is_string( $wpdb->error ?? null ) ? $wpdb->error : null );
		$GLOBALS['S229_OUT']['wpdb_at_shutdown'] = array( 'class' => get_class( $wpdb ), 'last_error' => $wpdb->last_error ?? null, 'error' => $err_obj );
	}
	if ( ! headers_sent() ) {
		http_response_code( 200 );
		header( 'Content-Type: application/json' );
	}
	echo "\n===S229JSON===\n" . json_encode( $GLOBALS['S229_OUT'], JSON_UNESCAPED_SLASHES );
}
register_shutdown_function( 's229_send_result' );

$GLOBALS['S229_OUT']['wp_load_completed'] = false;
try {
	require dirname( __DIR__ ) . '/wp-load.php';
	$GLOBALS['S229_OUT']['wp_load_completed'] = true;
} catch ( Throwable $be ) {
	$GLOBALS['S229_OUT']['wp_load_exception'] = array( 'class' => get_class( $be ), 'message' => substr( $be->getMessage(), 0, 700 ) );
	s229_send_result();
	return;
}

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/ms.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';

function s229_find_cache_processor( $wpdb ) {
	if ( ! method_exists( $wpdb, 'get_processors' ) ) {
		return null;
	}
	$procs = (array) $wpdb->get_processors();
	foreach ( $procs as $p ) {
		if ( is_object( $p ) && property_exists( $p, 'query_hits' ) && property_exists( $p, 'query_misses' ) ) {
			return $p;
		}
	}
	return null;
}

function s229_cache_files_count( $subdir = '' ) {
	$dir = WP_CONTENT_DIR . '/cache/db' . ( $subdir !== '' ? '/' . trim( $subdir, '/' ) : '' );
	if ( ! is_dir( $dir ) ) {
		return 0;
	}
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ) );
	$n = 0;
	foreach ( $it as $f ) {
		if ( $f->isFile() ) {
			$n++;
		}
	}
	return $n;
}

function s229_w3tc_config_state() {
	if ( ! class_exists( '\W3TC\Dispatcher' ) ) {
		return null;
	}
	try {
		$c = \W3TC\Dispatcher::config();
		return array( 'dbcache.enabled' => (bool) $c->get_boolean( 'dbcache.enabled' ), 'dbcache.engine' => $c->get_string( 'dbcache.engine' ), 'dbcache.lifetime' => $c->get_integer( 'dbcache.lifetime' ) );
	} catch ( Throwable $e ) {
		return array( 'error' => $e->getMessage() );
	}
}

$out        = &$GLOBALS['S229_OUT'];
$P          = $GLOBALS['S229_PAYLOAD'];
$action     = (string) ( $P['action'] ?? 'inspect' );
$admin_pass = (string) ( $P['admin_pass'] ?? 'AdminPass-12345678' );

try {
	global $wpdb;

	if ( 'inspect' === $action ) {
		$procs = method_exists( $wpdb, 'get_processors' ) ? array_map( 'get_class', (array) $wpdb->get_processors() ) : null;
		$out['state'] = array(
			'wpdb_class' => get_class( $wpdb ),
			'is_w3tc_wpdb' => ( $wpdb instanceof \W3TC\DbCache_WpdbBase || $wpdb instanceof \W3TC\DbCache_WpdbNew ),
			'processors' => $procs,
			'cache_processor_active' => ( null !== s229_find_cache_processor( $wpdb ) ),
			'w3tc_config' => s229_w3tc_config_state(),
			'is_multisite' => is_multisite(),
			'blog_id' => get_current_blog_id(),
			'prefix' => $wpdb->prefix,
			'base_prefix' => $wpdb->base_prefix,
			'options_table' => $wpdb->options,
			'posts_table' => $wpdb->posts,
			'users_table' => $wpdb->users,
			'get_blog_prefix_1' => $wpdb->get_blog_prefix( 1 ),
			'get_blog_prefix_2' => $wpdb->get_blog_prefix( 2 ),
			'get_blog_prefix_declaring_class' => ( new ReflectionMethod( $wpdb, 'get_blog_prefix' ) )->getDeclaringClass()->getName(),
			'home' => home_url(),
			'blogname' => get_option( 'blogname' ),
			'wp_install_file' => function_exists( 'wp_install' ) ? ( new ReflectionFunction( 'wp_install' ) )->getFileName() : null,
		);
		$out['admin_auth_ok'] = ! is_wp_error( wp_authenticate( 'admin', $admin_pass ) );
		$out['cache_files_on_disk_count'] = s229_cache_files_count();
		// Switch check on blog 1 -> 2 -> 1 (only if blog 2 exists).
		$sw = array( 'caller' => get_current_blog_id(), 'has_blog2' => (bool) $wpdb->get_var( "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id = 2" ) );
		if ( is_multisite() && $sw['has_blog2'] ) {
			switch_to_blog( 2 );
			$sw['sub_prefix'] = $wpdb->prefix;
			$sw['sub_options_table'] = $wpdb->options;
			$sw['sub_blogname'] = get_option( 'blogname' );
			restore_current_blog();
		}
		$sw['blog_after_restore'] = get_current_blog_id();
		$sw['ms_is_switched_after'] = is_multisite() && ms_is_switched();
		$out['switch_check'] = $sw;
	} elseif ( 'install_programmatic' === $action ) {
		$out['pre_call_wp_install_file'] = ( new ReflectionFunction( 'wp_install' ) )->getFileName();
		$ret = null; $exc = null;
		try {
			$ret = wp_install( 'S229 Prog W3TC', 'admin', 'admin@example.test', true, '', $admin_pass, 'en_US' );
		} catch ( Throwable $e ) {
			$exc = array( 'class' => get_class( $e ), 'message' => substr( $e->getMessage(), 0, 600 ) );
		}
		$out['install_ret_url'] = is_array( $ret ) ? ( $ret['url'] ?? null ) : $ret;
		$out['install_exception'] = $exc;
		$out['wpdb_class_after_install'] = get_class( $wpdb );
	} elseif ( 'create_site2' === $action ) {
		$domain = (string) parse_url( home_url(), PHP_URL_HOST );
		$port   = (int) parse_url( home_url(), PHP_URL_PORT );
		if ( $port ) {
			$domain .= ':' . $port;
		}
		$bid = wpmu_create_blog( $domain, '/sub2/', 'S229 Site Two', 1, array( 'public' => 1 ), 1 );
		$out['create_blog_result'] = is_wp_error( $bid ) ? array( 'wp_error' => $bid->get_error_code(), 'message' => $bid->get_error_message() ) : $bid;
		if ( is_numeric( $bid ) ) {
			$bid = (int) $bid;
			switch_to_blog( $bid );
			update_option( 'blogname', 'S229 Site Two' );
			wp_insert_post( array( 'post_title' => 'S229_SUB2_MARKER_POST', 'post_content' => 'W3TC site 2 marker', 'post_status' => 'publish', 'post_author' => 1, 'post_type' => 'post' ) );
			wp_mkdir_p( ABSPATH . 'wp-content/uploads/sites/' . $bid );
			$out['site2_info'] = array( 'blog_id' => get_current_blog_id(), 'prefix' => $wpdb->prefix, 'options_table' => $wpdb->options, 'posts_table' => $wpdb->posts, 'blogname' => get_option( 'blogname' ) );
			restore_current_blog();
		}
		$out['ms_is_switched_after'] = is_multisite() && ms_is_switched();
	} elseif ( 'roles_and_switch' === $action ) {
		$uid = username_exists( 's229editor' );
		if ( ! $uid ) {
			$uid = wp_create_user( 's229editor', 'EditorPass-123456', 's229editor@example.test' );
		}
		$out['editor_uid'] = is_wp_error( $uid ) ? $uid->get_error_message() : $uid;
		$ri = array();
		foreach ( array( 1, 2 ) as $b ) {
			switch_to_blog( $b );
			if ( $uid && ! is_wp_error( $uid ) ) {
				$u = new WP_User( (int) $uid, '', $b );
				$u->set_role( 1 === $b ? 'administrator' : 'editor' );
			}
			$u2 = ( $uid && ! is_wp_error( $uid ) ) ? new WP_User( (int) $uid, '', $b ) : null;
			$ri[ $b ] = array( 'prefix' => $wpdb->prefix, 'users_table' => $wpdb->users, 'can_manage' => ( $u2 && $u2->ID ) ? user_can( $u2->ID, 'manage_options' ) : null, 'member_of_blog' => ( $uid && ! is_wp_error( $uid ) ) ? (bool) is_user_member_of_blog( (int) $uid, $b ) : null );
			restore_current_blog();
		}
		$out['roles_info'] = $ri;
		$out['ms_is_switched_after'] = is_multisite() && ms_is_switched();
		$out['admin_auth_ok_after'] = ! is_wp_error( wp_authenticate( 'admin', $admin_pass ) );
	} elseif ( 'cache_behavior' === $action ) {
		$qp = s229_find_cache_processor( $wpdb );
		$out['cache_processor_found'] = ( null !== $qp );
		if ( $qp && method_exists( $qp, 'reset_reject_state' ) ) {
			$qp->reset_reject_state();
		}
		$out['wpdb_class'] = get_class( $wpdb );
		$out['cache_files_before'] = s229_cache_files_count();
		if ( $qp ) {
			// 1. Site 1 options direct SQL twice -> first miss, second hit expected.
			switch_to_blog( 1 );
			$sql1 = "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'";
			$qp->query_hits = 0; $qp->query_misses = 0; $qp->query_total = 0;
			$v1a = $wpdb->get_var( $sql1 );
			$after_first1 = array( 'hits' => $qp->query_hits, 'misses' => $qp->query_misses );
			$v1b = $wpdb->get_var( $sql1 );
			$after_second1 = array( 'hits' => $qp->query_hits, 'misses' => $qp->query_misses );
			restore_current_blog();

			// 2. Site 2 options direct SQL twice -> no bleed from site 1 cached value.
			switch_to_blog( 2 );
			$sql2 = "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'blogname'";
			$qp->query_hits = 0; $qp->query_misses = 0; $qp->query_total = 0;
			$v2a = $wpdb->get_var( $sql2 );
			$after_first2 = array( 'hits' => $qp->query_hits, 'misses' => $qp->query_misses );
			$v2b = $wpdb->get_var( $sql2 );
			$after_second2 = array( 'hits' => $qp->query_hits, 'misses' => $qp->query_misses );
			$out['db_cache_files_after_cold_reads'] = array(
				'total_db' => s229_cache_files_count(),
				'blog1_subdir' => s229_cache_files_count( '1' ),
				'blog2_subdir' => s229_cache_files_count( '2' ),
			);

			// 3. Update invalidation on blog 2 options.
			update_option( 'blogname', 'S229 Site Two LiveUpdated' );
			$v2_post_update_a = $wpdb->get_var( $sql2 );
			$v2_post_update_b = $wpdb->get_var( $sql2 );

			// 4. Post table update invalidation via $wpdb->update on site 2 posts table.
			$post_id = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE post_title = 'S229_SUB2_MARKER_POST' LIMIT 1" );
			$post_sql = "SELECT post_title FROM {$wpdb->posts} WHERE ID = " . (int) $post_id;
			$p_before_a = $wpdb->get_var( $post_sql );
			$p_before_b = $wpdb->get_var( $post_sql );
			$wpdb->update( $wpdb->posts, array( 'post_title' => 'S229_SUB2_MARKER_UPDATED' ), array( 'ID' => $post_id ) );
			$p_after_upd_a = $wpdb->get_var( $post_sql );
			$p_after_upd_b = $wpdb->get_var( $post_sql );
			$out['last_error_during_posts'] = $wpdb->last_error;
			restore_current_blog();

			// 5. Cross-context options edge case (informational; compare padded vs legacy).
			$s2_opt_table = $wpdb->get_blog_prefix( 2 ) . 'options';
			$sql_cross = "SELECT option_value FROM {$s2_opt_table} WHERE option_name = 'blogname'";
			$cross_before = $wpdb->get_var( $sql_cross );
			$cross_before_again = $wpdb->get_var( $sql_cross );
			switch_to_blog( 2 );
			update_option( 'blogname', 'S229 Site Two SecondUpdate' );
			restore_current_blog();
			$cross_after_update_from_blog1 = $wpdb->get_var( $sql_cross );
			$out['blog_id_before_cross_end_check'] = get_current_blog_id();

			$out['per_blog_and_invalidation'] = array(
				'site1_first_read' => $v1a,
				'site1_second_read' => $v1b,
				'site1_stats_first' => $after_first1,
				'site1_stats_second' => $after_second1,
				'site2_first_read' => $v2a,
				'site2_second_read' => $v2b,
				'site2_stats_first' => $after_first2,
				'site2_stats_second' => $after_second2,
				'site2_value_after_update_option' => $v2_post_update_a,
				'site2_value_after_update_option_second_read' => $v2_post_update_b,
				'post_title_before_update' => array( $p_before_a, $p_before_b ),
				'post_title_after_update' => array( $p_after_upd_a, $p_after_upd_b ),
				'cross_context_info' => array( 'cross_before' => $cross_before, 'cross_after_blog2_option_update' => $cross_after_update_from_blog1, 'saw_stale_value' => ( $cross_after_update_from_blog1 !== 'S229 Site Two SecondUpdate' ) ),
			);
			$out['ms_is_switched_at_end'] = is_multisite() && ms_is_switched();
			$out['cache_reject_reason_after'] = method_exists( $qp, 'get_reject_reason' ) ? $qp->get_reject_reason() : null;
		}
		$out['cache_files_after'] = s229_cache_files_count();
	} elseif ( 'prime_unique_sql' === $action || 'check_cross_request_hit' === $action ) {
		$qp = s229_find_cache_processor( $wpdb );
		$out['cache_processor_found'] = ( null !== $qp );
		$out['prime_sql_base'] = $wpdb->options;
		if ( $qp ) {
			$qp->reset_reject_state();
			$qA = "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl' AND option_id > 0 /* s229xreqA */";
			$qB = "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'post' ORDER BY ID ASC LIMIT 1 /* s229xreqB */";
			$qp->query_hits = 0; $qp->query_misses = 0; $qp->query_total = 0;
			$ra1 = $wpdb->get_var( $qA );
			$rb1 = $wpdb->get_var( $qB );
			$stats_after_2_queries = array( 'hits' => $qp->query_hits, 'misses' => $qp->query_misses );
			$out['first_pair_values'] = array( $ra1, $rb1 );
			$out['stats_after_2_queries'] = $stats_after_2_queries;
			if ( 'check_cross_request_hit' === $action ) {
				$out['cross_request_hits_ok'] = ( $stats_after_2_queries['hits'] === 2 && $stats_after_2_queries['misses'] === 0 );
			} else {
				$out['prime_first_query_miss_ok'] = ( $stats_after_2_queries['misses'] === 2 );
			}
		}
	} elseif ( 'schema_upgrade' === $action ) {
		$tname = $wpdb->base_prefix . 's229_delta_test';
		$sql1 = "CREATE TABLE {$tname} (\n\tid bigint(20) unsigned NOT NULL auto_increment,\n\tlabel varchar(64) NOT NULL default '',\n\tPRIMARY KEY  (id)\n)";
		$sql2 = "CREATE TABLE {$tname} (\n\tid bigint(20) unsigned NOT NULL auto_increment,\n\tlabel varchar(64) NOT NULL default '',\n\textra_col varchar(32) NOT NULL default '',\n\tPRIMARY KEY  (id)\n)";
		$wpdb->last_error = '';
		$r1 = null; $r2 = null; $r3 = null;
		try { $r1 = dbDelta( $sql1 ); $r2 = dbDelta( $sql2 ); $r3 = dbDelta( $sql2 ); } catch ( Throwable $e ) { $out['dbDelta_exc'] = $e->getMessage(); }
		$out['dbDelta'] = array( 'create' => $r1, 'alter' => $r2, 'rerun' => $r3, 'last_error' => $wpdb->last_error, 'cols' => $wpdb->get_col( "SHOW COLUMNS FROM {$tname}" ) );
		$wpdb->last_error = '';
		$mk_exc = null;
		ob_start();
		try { make_db_current_silent( 'all' ); } catch ( Throwable $e ) { $mk_exc = $e->getMessage(); }
		ob_end_clean();
		$out['make_db_current_silent'] = array( 'exc' => $mk_exc, 'last_error' => $wpdb->last_error );
		$up = array();
		foreach ( array( 1, 2 ) as $b ) {
			if ( 2 === $b && ! $wpdb->get_var( "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id = 2" ) ) { continue; }
			switch_to_blog( $b );
			$wpdb->last_error = '';
			ob_start();
			try { wp_upgrade(); } catch ( Throwable $e ) { $up[ $b ]['exc'] = $e->getMessage(); }
			ob_end_clean();
			$up[ $b ] = array( 'blogname' => get_option( 'blogname' ), 'last_error' => $wpdb->last_error, 'exc' => $up[ $b ]['exc'] ?? null );
			restore_current_blog();
		}
		$out['wp_upgrade'] = $up;
	} elseif ( 'delete_site' === $action ) {
		$wpdb->last_error = '';
		$exc = null;
		try { wpmu_delete_blog( (int) ( $P['blog_id'] ?? 2 ), true ); } catch ( Throwable $e ) { $exc = $e->getMessage(); }
		$out['delete_exception'] = $exc;
		$out['delete_last_error'] = $wpdb->last_error;
		$out['blogs_after'] = $wpdb->get_results( "SELECT blog_id FROM {$wpdb->blogs} ORDER BY blog_id" );
		$out['site1_blogname_after'] = get_option( 'blogname' );
		// Verify site 1 still reads fresh data via cache wrapper after deletion.
		$sql1 = "SELECT option_value FROM {$wpdb->options} WHERE option_name = 'siteurl'";
		$out['site1_siteurl_read_1'] = $wpdb->get_var( $sql1 );
		$out['site1_siteurl_read_2'] = $wpdb->get_var( $sql1 );
	}

	$out['completed'] = true;
} catch ( Throwable $e ) {
	$out['top_exception'] = array( 'class' => get_class( $e ), 'message' => substr( $e->getMessage(), 0, 800 ) );
}

s229_send_result();
