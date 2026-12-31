<?php
/**
 * Standalone PostgreSQL probe for Sagnis #273.
 * Runs via plain `php` with WP_ADMIN=true (and WP_INSTALLING for programmatic installs).
 * Writes JSON result file on shutdown so plugin wp_die()/die()/exit() never loses captured data.
 */

$GLOBALS['S273_OUT_FILE'] = getenv( 'S273_OUT' );
$payload_file             = getenv( 'S273_PAYLOAD' );
$GLOBALS['S273_PAYLOAD']  = json_decode( (string) @file_get_contents( $payload_file ), true );
if ( ! is_array( $GLOBALS['S273_PAYLOAD'] ) ) {
	$GLOBALS['S273_PAYLOAD'] = array();
}
$P = &$GLOBALS['S273_PAYLOAD'];
$GLOBALS['S273_ACTION'] = (string) ( $P['action'] ?? 'inspect' );

if ( ! empty( $P['define_installing'] ) && ! defined( 'WP_INSTALLING' ) ) {
	define( 'WP_INSTALLING', true );
}
if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}

$host = getenv( 'S273_HTTP_HOST' ) ?: 'localhost';
$_SERVER['HTTP_HOST']   = $host;
$_SERVER['SERVER_NAME'] = preg_replace( '/:.*$/', '', $host );
$_SERVER['REQUEST_URI'] = $P['request_uri'] ?? '/';
$_SERVER['SERVER_PORT'] = (string) ( (int) parse_url( 'http://' . $host, PHP_URL_PORT ) ?: 80 );
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$GLOBALS['S273_OUT'] = array(
	'action' => $GLOBALS['S273_ACTION'],
	'completed_normally' => false,
	'fired_hooks_at_start_file' => null,
);

function s273_flush_result() {
	$out = $GLOBALS['S273_OUT'];
	$out['last_php_error'] = error_get_last();
	$logf = getenv( 'S273_HOOK_LOG' );
	if ( $logf && file_exists( $logf ) ) {
		$out['hook_log_lines'] = file( $logf, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
	}
	if ( function_exists( 'is_multisite' ) ) {
		$out['blog_id_at_shutdown'] = get_current_blog_id();
	}
	@file_put_contents( $GLOBALS['S273_OUT_FILE'], json_encode( $out, JSON_UNESCAPED_SLASHES ) );
}
register_shutdown_function( 's273_flush_result' );

try {
	require rtrim( getenv( 'S273_WPDIR' ), '/' ) . '/wp-load.php';
	$GLOBALS['S273_OUT']['wp_load_completed'] = true;
} catch ( Throwable $be ) {
	$GLOBALS['S273_OUT']['wp_load_exception'] = array( 'class' => get_class( $be ), 'message' => $be->getMessage(), 'file' => basename( $be->getFile() ), 'line' => $be->getLine() );
	$GLOBALS['S273_OUT']['wp_load_completed'] = false;
}
foreach ( array(
	ABSPATH . 'wp-includes/class-wp-site.php',
	ABSPATH . 'wp-includes/class-wp-site-query.php',
	ABSPATH . 'wp-includes/ms-blogs.php',
	ABSPATH . 'wp-admin/includes/plugin.php',
	ABSPATH . 'wp-admin/includes/user.php',
	ABSPATH . 'wp-admin/includes/upgrade.php',
	ABSPATH . 'wp-admin/includes/schema.php',
	ABSPATH . 'wp-includes/ms-functions.php',
	ABSPATH . 'wp-includes/ms-site.php',
	ABSPATH . 'wp-includes/ms-network.php',
	ABSPATH . 'wp-admin/includes/network.php',
) as $inc ) {
	if ( file_exists( $inc ) ) {
		try { require_once $inc; } catch ( Throwable $ie ) { $GLOBALS['S273_OUT']['include_errors'][] = basename( $inc ) . ': ' . $ie->getMessage(); }
	}
}

$action = $GLOBALS['S273_ACTION'];
$out    = &$GLOBALS['S273_OUT'];

if ( function_exists( 'get_option' ) ) {
	$out['state_after_bootstrap'] = s273_state( isset( $wpdb ) ? $wpdb : null );
}

function s273_state( $w ) {
	global $wpdb;
	$w = $wpdb;
	$opt_exists = '';
	if ( $w && isset( $w->options ) ) {
		$opt_exists = $w->options;
	}
	return array(
		'wpdb_class'          => is_object( $w ) ? get_class( $w ) : null,
		'blog_id'             => get_current_blog_id(),
		'is_multisite'        => is_multisite(),
		'defined_multisite'   => defined( 'MULTISITE' ) && MULTISITE,
		'domain_current_site' => defined( 'DOMAIN_CURRENT_SITE' ) ? DOMAIN_CURRENT_SITE : null,
		'sagnis_width_const'  => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? SAGNIS_SITE_TABLE_WIDTH : null,
		'wpdb_prefix'         => $w->prefix ?? null,
		'wpdb_base_prefix'    => $w->base_prefix ?? null,
		'wpdb_options_table'  => $w->options ?? null,
		'wpdb_posts_table'    => $w->posts ?? null,
		'get_blog_prefix_0'   => ( $w && method_exists( $w, 'get_blog_prefix' ) ) ? $w->get_blog_prefix( 0 ) : null,
		'get_blog_prefix_1'   => ( $w && method_exists( $w, 'get_blog_prefix' ) ) ? $w->get_blog_prefix( 1 ) : null,
		'get_blog_prefix_2'   => ( $w && method_exists( $w, 'get_blog_prefix' ) ) ? $w->get_blog_prefix( 2 ) : null,
		'blog_prefix_filter_registered' => (int) has_filter( 'wpdb_blog_prefix' ),
		'wp_install_file'     => ( function_exists( 'wp_install' ) ? ( new ReflectionFunction( 'wp_install' ) )->getFileName() : null ),
		'install_network_file'=> ( function_exists( 'install_network' ) ? ( new ReflectionFunction( 'install_network' ) )->getFileName() : null ),
		'wpdb_get_blog_prefix_declaring_class' => ( $w && method_exists( $w, 'get_blog_prefix' ) ) ? ( new ReflectionMethod( $w, 'get_blog_prefix' ) )->getDeclaringClass()->getName() : null,
		'is_blog_installed'   => function_exists( 'is_blog_installed' ) ? (bool) is_blog_installed() : null,
		'blogname'            => function_exists( 'get_option' ) ? get_option( 'blogname' ) : null,
		'home'                => function_exists( 'home_url' ) ? home_url() : null,
		'admin_auth_ok'       => function_exists( 'wp_authenticate' ) ? ( ! is_wp_error( wp_authenticate( 'admin', (string) ( $GLOBALS['S273_PAYLOAD']['admin_pass'] ?? '' ) ) ) ) : null,
	);
}

try {
	global $wpdb;
	$admin_pass = (string) ( $P['admin_pass'] ?? 'AdminPass-12345678' );

	if ( 'inspect' === $action ) {
		// Site switching check.
		$caller = get_current_blog_id();
		$sw = array( 'caller_blog' => $caller );
		if ( is_multisite() ) {
			switch_to_blog( 2 );
			$sw['sub_blog_id'] = get_current_blog_id();
			$sw['sub_prefix'] = $wpdb->prefix;
			$sw['sub_options_table'] = $wpdb->options;
			$sw['sub_users_table'] = $wpdb->users;
			restore_current_blog();
		}
		$sw['blog_after_restore'] = get_current_blog_id();
		$sw['ms_is_switched_after'] = is_multisite() && ms_is_switched();
		$out['switch_check'] = $sw;
		$out['state_after_bootstrap']['admin_auth_ok'] = ! is_wp_error( wp_authenticate( 'admin', $admin_pass ) );
		$out['roles'] = array( 'admin' => (bool) get_role( 'administrator' ), 'editor' => (bool) get_role( 'editor' ) );
		// Manual $wpdb->set_blog_id prefix resolution check (does NOT query).
		if ( method_exists( $wpdb, 'set_blog_id' ) ) {
			$old_bid = get_current_blog_id();
			$wpdb->set_blog_id( 2 );
			$out['manual_set_blog_id_2'] = array( 'blogid_prop' => $wpdb->blogid, 'prefix' => $wpdb->prefix, 'posts_table' => $wpdb->posts, 'options_table' => $wpdb->options, 'users_table' => $wpdb->users );
			$wpdb->set_blog_id( $old_bid );
		}
	} elseif ( 'install_programmatic' === $action ) {
		if ( ! function_exists( 'wp_install' ) ) { throw new RuntimeException( 'wp_install not available' ); }
		$out['pre_call_prefix'] = $wpdb->prefix;
		$out['pre_call_wp_install_file'] = ( new ReflectionFunction( 'wp_install' ) )->getFileName();
		$GLOBALS['S273_HOOKS_FIRED'] = array();
		add_action( 'wp_before_install_schema', static function () { $GLOBALS['S273_HOOKS_FIRED'][] = 'wp_before_install_schema'; }, 1 );
		add_action( 'wp_install', static function () { $GLOBALS['S273_HOOKS_FIRED'][] = 'wp_install'; }, 1 );
		$GLOBALS['s273_install_ret'] = null;
		$GLOBALS['s273_install_exc'] = null;
		try {
			$GLOBALS['s273_install_ret'] = wp_install(
				'Prog S273 Site',
				'admin',
				'admin@example.test',
				true,
				'',
				$admin_pass,
				'en_US'
			);
		} catch ( Throwable $e ) {
			$GLOBALS['s273_install_exc'] = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
		}
		$out['install_ret'] = $GLOBALS['s273_install_ret'];
		$out['install_exception'] = $GLOBALS['s273_install_exc'];
		$out['hooks_fired_in_call'] = $GLOBALS['S273_HOOKS_FIRED'];
		$out['state_immediately_after_wp_install'] = s273_state( $wpdb );
		$out['sitemeta_width_rows'] = $wpdb->get_results( "SELECT meta_key, meta_value FROM {$wpdb->sitemeta} WHERE meta_key = 'sagnis_site_table_width'" );
		$out['wpdb_last_error_after_install'] = $wpdb->last_error;
	} elseif ( 'create_site2' === $action ) {
		$domain = isset( $P['domain'] ) ? (string) $P['domain'] : (string) parse_url( home_url(), PHP_URL_HOST );
		$port   = (int) parse_url( home_url(), PHP_URL_PORT );
		if ( $port ) {
			$domain .= ':' . $port;
		}
		$res = wpmu_create_blog( $domain, '/sub2/', 'Site Two PG', 1, array( 'public' => 1 ), 1 );
		$out['create_blog_result'] = is_wp_error( $res ) ? array( 'wp_error' => $res->get_error_code(), 'message' => $res->get_error_message() ) : $res;
		if ( is_numeric( $res ) ) {
			$bid = (int) $res;
			switch_to_blog( $bid );
			update_option( 'blogname', 'Site Two PG' );
			update_option( 'home', 'http://' . $domain . '/sub2' );
			update_option( 'siteurl', 'http://' . $domain . '/sub2' );
			wp_insert_post( array( 'post_title' => 'PG_SITE2_MARKER_POST', 'post_content' => 'Site 2 content on PostgreSQL', 'post_status' => 'publish', 'post_author' => 1, 'post_type' => 'post' ) );
			$out['site2_info'] = array( 'blog_id' => get_current_blog_id(), 'prefix' => $wpdb->prefix, 'posts_table' => $wpdb->posts, 'options_table' => $wpdb->options, 'home' => home_url() );
			restore_current_blog();
		}
		$out['blog_restored'] = ! ( is_multisite() && ms_is_switched() );
	} elseif ( 'roles_and_switch' === $action ) {
		// Add a shared editor user to site 1 and site 2; verify shared users table and per-site roles.
		$login = 'pgeditor';
		$uid = username_exists( $login );
		if ( ! $uid ) {
			$uid = wp_create_user( $login, 'EditorPass-123456', 'pgeditor@example.test' );
		}
		$out['editor_uid'] = is_wp_error( $uid ) ? $uid->get_error_message() : $uid;
		$roles_info = array();
		foreach ( array( 1, 2 ) as $bid ) {
			switch_to_blog( $bid );
			if ( $uid && ! is_wp_error( $uid ) ) {
				$u = new WP_User( (int) $uid );
				$u->set_role( $bid === 1 ? 'administrator' : 'editor' );
			}
			$roles_info[ $bid ] = array(
				'blog_id' => get_current_blog_id(),
				'prefix' => $wpdb->prefix,
				'users_table' => $wpdb->users,
				'usermeta_table' => $wpdb->usermeta,
				'user_count' => count( get_users( array( 'blog_id' => $bid, 'fields' => array( 'ID' ) ) ) ),
				'admin_role_present' => (bool) get_role( 'administrator' ),
				'user_roles_option_name' => $wpdb->prefix . 'user_roles',
			);
			restore_current_blog();
		}
		$out['roles_info'] = $roles_info;
		$out['shared_users_table_all_sites'] = (bool) ( ( $roles_info[1]['users_table'] ?? '' ) === ( $roles_info[2]['users_table'] ?? '' ) );
		$out['roles_table_after'] = s273_state( $wpdb );
	} elseif ( 'schema_upgrade' === $action ) {
		// 1) Custom dbDelta create + column alter (WordPress dbDelta on this backend).
		$tname = $wpdb->base_prefix . 's273_delta_test';
		$sql1 = "CREATE TABLE {$tname} (\n\tid bigint(20) unsigned NOT NULL auto_increment,\n\tlabel varchar(64) NOT NULL default '',\n\tPRIMARY KEY  (id)\n)";
		$r1 = null;
		$exc1 = null;
		try {
			$r1 = dbDelta( $sql1 );
		} catch ( Throwable $e ) {
			$exc1 = $e->getMessage();
		}
		$sql2 = "CREATE TABLE {$tname} (\n\tid bigint(20) unsigned NOT NULL auto_increment,\n\tlabel varchar(64) NOT NULL default '',\n\textra_col varchar(32) NOT NULL default '',\n\tPRIMARY KEY  (id)\n)";
		$r2 = null;
		$exc2 = null;
		try {
			$r2 = dbDelta( $sql2 );
		} catch ( Throwable $e ) {
			$exc2 = $e->getMessage();
		}
		$out['dbDelta_create'] = array( 'ret' => $r1, 'exception' => $exc1, 'last_error' => $wpdb->last_error );
		$out['dbDelta_alter'] = array( 'ret' => $r2, 'exception' => $exc2, 'last_error' => $wpdb->last_error );

		// 2) WordPress schema upgrade idempotency via make_db_current_silent / wp_upgrade on current blog.
		$wpdb->last_error = '';
		$up_exc = null;
		ob_start();
		try {
			make_db_current_silent( 'all' );
			$out['make_db_current_silent_returned'] = true;
		} catch ( Throwable $ue ) {
			$up_exc = array( 'class' => get_class( $ue ), 'message' => $ue->getMessage(), 'line' => $ue->getLine() );
		}
		$make_html = ob_get_clean();
		$out['make_db_current_silent_exception'] = $up_exc;
		$out['make_db_current_silent_last_error'] = $wpdb->last_error;
		$out['make_db_current_silent_html_tail'] = substr( (string) $make_html, -400 );
		// Idempotency of replacement installer schema helper on an existing table (wrapped wp_die handler).
		if ( function_exists( 'postgresql_make_db_current_silent' ) ) {
			$pg_silent_exc = null;
			try {
				postgresql_make_db_current_silent( 'blog' );
				$out['pg_silent_rerun_succeeded_on_existing_schema'] = true;
			} catch ( Throwable $pe ) {
				$pg_silent_exc = substr( $pe->getMessage(), 0, 500 );
			}
			$out['pg_silent_rerun_succeeded_on_existing_schema'] = isset( $out['pg_silent_rerun_succeeded_on_existing_schema'] ) ? $out['pg_silent_rerun_succeeded_on_existing_schema'] : false;
			$out['pg_silent_rerun_exception'] = $pg_silent_exc;
		}
		$out['show_tables_like_site'] = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $wpdb->site ) ) );
	} elseif ( 'delete_site' === $action ) {
		require_once ABSPATH . 'wp-admin/includes/ms.php';
		$bid = (int) ( $P['blog_id'] ?? 2 );
		$res = null;
		$exc = null;
		try {
			$res = wpmu_delete_blog( $bid, true );
		} catch ( Throwable $e ) {
			$exc = array( 'class' => get_class( $e ), 'message' => $e->getMessage() );
		}
		$out['delete_result'] = $res;
		$out['delete_exception'] = $exc;
		$out['delete_last_error'] = $wpdb->last_error;
		$out['blogs_rows_after'] = $wpdb->get_results( "SELECT blog_id, domain, path FROM {$wpdb->blogs} ORDER BY blog_id" );
	} elseif ( 'seed_network_rows' === $action ) {
		// Data-only seeding into existing empty global network tables to measure runtime site lifecycle
		// after fresh wp_install aborted during network table creation. Does not rename or alter existing tables.
		$domain = (string) ( $P['domain'] ?? 'localhost' );
		if ( function_exists( 'sagnis_site_table_bind_network_tables' ) ) { sagnis_site_table_bind_network_tables(); }
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->blogs} WHERE blog_id = 1" ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->site} WHERE id = 1" ) );
		$wpdb->insert( $wpdb->site, array( 'id' => 1, 'domain' => $domain, 'path' => '/' ) );
		$wpdb->insert( $wpdb->blogs, array( 'blog_id' => 1, 'site_id' => 1, 'domain' => $domain, 'path' => '/', 'public' => 1, 'registered' => current_time( 'mysql' ) ) );
		update_site_option( 'main_site', 1 );
		update_site_option( 'site_admins', array( 'admin' ) );
		$out['seeded_network_rows'] = array( 'blogs_insert_error' => $wpdb->last_error, 'blog_1_id' => $wpdb->get_var( "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id = 1" ) );
	} elseif ( 'prefix_contract' === $action ) {
		// Direct unit verification of $wpdb->get_blog_prefix and wpdb_blog_prefix filter with this backend class.
		$before = array( 1 => $wpdb->get_blog_prefix( 1 ), 2 => $wpdb->get_blog_prefix( 2 ) );
		$cb = static function ( $prefix, $site_id, $base_prefix ) {
			if ( $site_id < 1 ) {
				return $prefix;
			}
			return $base_prefix . str_pad( (string) $site_id, 5, '0', STR_PAD_LEFT ) . '_';
		};
		add_filter( 'wpdb_blog_prefix', $cb, 10, 3 );
		$after = array(
			'get_blog_prefix_1' => $wpdb->get_blog_prefix( 1 ),
			'get_blog_prefix_2' => $wpdb->get_blog_prefix( 2 ),
		);
		$old_bid = get_current_blog_id();
		$wpdb->set_blog_id( 2 );
		$after['after_set_blog_id_2_posts_table'] = $wpdb->posts;
		$after['after_set_blog_id_2_options_table'] = $wpdb->options;
		$after['users_table_still_global'] = $wpdb->users;
		$wpdb->set_blog_id( $old_bid );
		remove_filter( 'wpdb_blog_prefix', $cb, 10 );
		$out['before_filter'] = $before;
		$out['with_filter'] = $after;
	}

	$out['completed_normally'] = true;
} catch ( Throwable $e ) {
	$out['top_exception'] = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
}
