<?php
/**
 * Standalone SQLite probe for Sagnis #274 replacement installers.
 * Runs via plain `php` with S274_WPDIR, S274_PAYLOAD, S274_OUT, S274_SQLITE_FILE env vars.
 * Writes JSON result file on shutdown so wp_die()/die()/exit() never loses captured data.
 */

$GLOBALS['S274_OUT_FILE']  = getenv( 'S274_OUT' );
$GLOBALS['S274_SQLITE_DB'] = getenv( 'S274_SQLITE_FILE' );
$payload_file              = getenv( 'S274_PAYLOAD' );
$GLOBALS['S274_PAYLOAD']   = json_decode( (string) @file_get_contents( $payload_file ), true );
if ( ! is_array( $GLOBALS['S274_PAYLOAD'] ) ) {
	$GLOBALS['S274_PAYLOAD'] = array();
}
$P = $GLOBALS['S274_PAYLOAD'];
$GLOBALS['S274_ACTION'] = (string) ( $P['action'] ?? 'inspect' );

if ( ! empty( $P['define_installing'] ) && ! defined( 'WP_INSTALLING' ) ) {
	define( 'WP_INSTALLING', true );
}
if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}

$host = getenv( 'S274_HTTP_HOST' ) ?: 'localhost';
$_SERVER['HTTP_HOST']   = $host;
$_SERVER['SERVER_NAME'] = preg_replace( '/:.*$/', '', $host );
$_SERVER['REQUEST_URI'] = $P['request_uri'] ?? '/wp-admin/install.php';
$_SERVER['PHP_SELF']    = '/wp-admin/install.php';
$_SERVER['SCRIPT_NAME'] = '/wp-admin/install.php';
$_SERVER['SERVER_PORT'] = (string) ( (int) parse_url( 'http://' . $host, PHP_URL_PORT ) ?: 80 );
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$GLOBALS['S274_OUT'] = array(
	'action'            => $GLOBALS['S274_ACTION'],
	'completed_normally'=> false,
);

function s274_pdo() {
	static $pdo = null;
	if ( null === $pdo && $GLOBALS['S274_SQLITE_DB'] && file_exists( $GLOBALS['S274_SQLITE_DB'] ) ) {
		$pdo = new PDO( 'sqlite:' . $GLOBALS['S274_SQLITE_DB'], null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
	}
	return $pdo;
}

function s274_physical_tables() {
	$pdo = s274_pdo();
	if ( ! $pdo ) {
		return array();
	}
	return $pdo->query( "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name" )->fetchAll( PDO::FETCH_COLUMN );
}

function s274_flush_result() {
	$out = $GLOBALS['S274_OUT'];
	$out['last_php_error'] = error_get_last();
	$logf = getenv( 'S274_HOOK_LOG' );
	if ( $logf && file_exists( $logf ) ) {
		$out['hook_log_lines'] = file( $logf, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES );
	}
	if ( function_exists( 'get_current_blog_id' ) ) {
		$out['blog_id_at_shutdown'] = get_current_blog_id();
	}
	$out['physical_wp_tables_after'] = array_values( array_filter( s274_physical_tables(), static function ( $t ) { return 0 !== strpos( $t, '_wp_sqlite_' ); } ) );
	$out['physical_driver_tables_count'] = count( array_filter( s274_physical_tables(), static function ( $t ) { return 0 === strpos( $t, '_wp_sqlite_' ); } ) );
	@file_put_contents( $GLOBALS['S274_OUT_FILE'], json_encode( $out, JSON_UNESCAPED_SLASHES ) );
}
register_shutdown_function( 's274_flush_result' );

$GLOBALS['S274_OUT']['wp_load_completed'] = false;
try {
	require rtrim( getenv( 'S274_WPDIR' ), '/' ) . '/wp-load.php';
	$GLOBALS['S274_OUT']['wp_load_completed'] = true;
} catch ( Throwable $be ) {
	$GLOBALS['S274_OUT']['wp_load_exception'] = array( 'class' => get_class( $be ), 'message' => substr( $be->getMessage(), 0, 800 ), 'file' => basename( $be->getFile() ), 'line' => $be->getLine() );
}

foreach (
	array(
		ABSPATH . 'wp-includes/class-wp-site-query.php',
		ABSPATH . 'wp-includes/ms-blogs.php',
		ABSPATH . 'wp-admin/includes/plugin.php',
		ABSPATH . 'wp-admin/includes/user.php',
		ABSPATH . 'wp-admin/includes/upgrade.php',
		ABSPATH . 'wp-admin/includes/schema.php',
		ABSPATH . 'wp-admin/includes/ms.php',
		ABSPATH . 'wp-includes/ms-functions.php',
		ABSPATH . 'wp-includes/ms-site.php',
		ABSPATH . 'wp-includes/ms-network.php',
	) as $inc
) {
	if ( file_exists( $inc ) ) {
		try { require_once $inc; } catch ( Throwable $ie ) { $GLOBALS['S274_OUT']['include_errors'][] = basename( $inc ) . ': ' . $ie->getMessage(); }
	}
}

function s274_state() {
	global $wpdb;
	return array(
		'wpdb_class'         => is_object( $wpdb ) ? get_class( $wpdb ) : null,
		'blog_id'            => function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : null,
		'is_multisite'       => function_exists( 'is_multisite' ) && is_multisite(),
		'multisite_const'    => defined( 'MULTISITE' ) && MULTISITE,
		'sagnis_width_const' => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? SAGNIS_SITE_TABLE_WIDTH : null,
		'wpdb_prefix'        => $wpdb->prefix ?? null,
		'wpdb_base_prefix'   => $wpdb->base_prefix ?? null,
		'wpdb_options_table' => $wpdb->options ?? null,
		'wpdb_posts_table'   => $wpdb->posts ?? null,
		'get_blog_prefix_0'  => method_exists( $wpdb, 'get_blog_prefix' ) ? $wpdb->get_blog_prefix( 0 ) : null,
		'get_blog_prefix_1'  => method_exists( $wpdb, 'get_blog_prefix' ) ? $wpdb->get_blog_prefix( 1 ) : null,
		'get_blog_prefix_2'  => method_exists( $wpdb, 'get_blog_prefix' ) ? $wpdb->get_blog_prefix( 2 ) : null,
		'get_blog_prefix_declaring_class' => method_exists( $wpdb, 'get_blog_prefix' ) ? ( new ReflectionMethod( $wpdb, 'get_blog_prefix' ) )->getDeclaringClass()->getName() : null,
		'wp_install_file'    => function_exists( 'wp_install' ) ? ( new ReflectionFunction( 'wp_install' ) )->getFileName() : null,
		'install_network_file' => function_exists( 'install_network' ) ? ( new ReflectionFunction( 'install_network' ) )->getFileName() : null,
		'blogname'           => function_exists( 'get_option' ) ? get_option( 'blogname' ) : null,
		'home'               => function_exists( 'home_url' ) ? home_url() : null,
		'is_blog_installed'  => function_exists( 'is_blog_installed' ) ? (bool) is_blog_installed() : null,
	);
}

$action = $GLOBALS['S274_ACTION'];
$out    = &$GLOBALS['S274_OUT'];
$admin_pass = (string) ( $P['admin_pass'] ?? 'AdminPass-12345678' );

try {
	$out['state_after_bootstrap'] = s274_state();
	if ( function_exists( 'wp_authenticate' ) ) {
		$out['state_after_bootstrap']['admin_auth_ok'] = ! is_wp_error( wp_authenticate( 'admin', $admin_pass ) );
	}
} catch ( Throwable $se ) {
	$out['state_exception'] = $se->getMessage();
}

try {
	global $wpdb;

	if ( 'inspect' === $action ) {
		$sw = array( 'caller_blog' => get_current_blog_id() );
		if ( is_multisite() ) {
			switch_to_blog( 2 );
			$sw['sub_blog_id'] = get_current_blog_id();
			$sw['sub_prefix'] = $wpdb->prefix;
			$sw['sub_options_table'] = $wpdb->options;
			$sw['sub_posts_table'] = $wpdb->posts;
			$sw['sub_users_table'] = $wpdb->users;
			restore_current_blog();
		}
		$sw['blog_after_restore'] = get_current_blog_id();
		$sw['ms_is_switched_after'] = is_multisite() && ms_is_switched();
		$out['switch_check'] = $sw;
		$out['roles_present_site1'] = array( 'admin' => (bool) get_role( 'administrator' ), 'editor' => (bool) get_role( 'editor' ) );
	} elseif ( 'install_programmatic' === $action ) {
		if ( ! function_exists( 'wp_install' ) ) {
			throw new RuntimeException( 'wp_install() not defined after bootstrap' );
		}
		$GLOBALS['S274_HOOKS_LOCAL'] = array();
		$out['pre_call_prefix'] = $wpdb->prefix;
		$out['pre_call_wp_install_file'] = ( new ReflectionFunction( 'wp_install' ) )->getFileName();
		add_action( 'wp_before_install_schema', static function () { $GLOBALS['S274_HOOKS_LOCAL'][] = 'wp_before_install_schema'; }, 9999 );
		add_action( 'sagnis.before_install_schema', static function () { $GLOBALS['S274_HOOKS_LOCAL'][] = 'sagnis.before_install_schema'; }, 9999 );
		add_action( 'wp_install', static function () { $GLOBALS['S274_HOOKS_LOCAL'][] = 'wp_install'; }, 9999 );
		$die_cb = static function () {
			return static function ( $message, $title = '' ) {
				$clean = trim( preg_replace( '/\s+/', ' ', preg_replace( '/<[^>]+>/', ' ', (string) $message ) ) );
				throw new RuntimeException( 'WP_DIE: ' . substr( $clean, 0, 700 ) );
			};
		};
		add_filter( 'wp_die_handler', $die_cb, 1 );
		$ret = null;
		$exc = null;
		try {
			$ret = wp_install( 'Prog S274 Site', 'admin', 'admin@example.test', true, '', $admin_pass, 'en_US' );
		} catch ( Throwable $e ) {
			$exc = array( 'class' => get_class( $e ), 'message' => substr( $e->getMessage(), 0, 800 ), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
		} finally {
			remove_filter( 'wp_die_handler', $die_cb, 1 );
		}
		$out['install_ret_url'] = is_array( $ret ) ? ( $ret['url'] ?? null ) : $ret;
		$out['install_exception'] = $exc;
		$out['hooks_observed_by_probe'] = $GLOBALS['S274_HOOKS_LOCAL'];
		$out['state_immediately_after_wp_install'] = s274_state();
		$out['wpdb_last_error_after_install'] = $wpdb->last_error;
		$pdo = s274_pdo();
		if ( $pdo && in_array( 'wp_sitemeta', s274_physical_tables(), true ) ) {
			$out['sitemeta_width_rows'] = $pdo->query( "SELECT meta_key, meta_value FROM wp_sitemeta WHERE meta_key = 'sagnis_site_table_width'" )->fetchAll( PDO::FETCH_ASSOC );
		} else {
			$out['sitemeta_width_rows'] = array();
		}
	} elseif ( 'create_site2' === $action ) {
		$domain = (string) parse_url( home_url(), PHP_URL_HOST );
		$port   = (int) parse_url( home_url(), PHP_URL_PORT );
		if ( $port ) {
			$domain .= ':' . $port;
		}
		$res = null;
		$exc = null;
		try {
			$res = wpmu_create_blog( $domain, '/sub2/', 'Site Two S274', 1, array( 'public' => 1 ), 1 );
		} catch ( Throwable $e ) {
			$exc = array( 'class' => get_class( $e ), 'message' => substr( $e->getMessage(), 0, 600 ) );
		}
		$out['create_blog_result'] = is_wp_error( $res ) ? array( 'wp_error' => $res->get_error_code(), 'message' => $res->get_error_message() ) : $res;
		$out['create_blog_exception'] = $exc;
		$out['blog_id_after_create_call'] = get_current_blog_id();
		if ( is_numeric( $res ) ) {
			$bid = (int) $res;
			switch_to_blog( $bid );
			update_option( 'blogname', 'Site Two S274' );
			update_option( 'home', 'http://' . $domain . '/sub2' );
			update_option( 'siteurl', 'http://' . $domain . '/sub2' );
			$pid = wp_insert_post( array( 'post_title' => 'S274_SITE2_MARKER_POST', 'post_content' => 'Site 2 content on SQLite', 'post_status' => 'publish', 'post_author' => 1, 'post_type' => 'post' ) );
			$out['site2_info'] = array( 'blog_id' => get_current_blog_id(), 'prefix' => $wpdb->prefix, 'posts_table' => $wpdb->posts, 'options_table' => $wpdb->options, 'home' => home_url(), 'inserted_post_id' => $pid, 'insert_error' => $wpdb->last_error );
			restore_current_blog();
		}
		$out['blog_after_restore'] = get_current_blog_id();
		$out['ms_is_switched_after_restore'] = is_multisite() && ms_is_switched();
		$out['prefix_after_restore'] = $wpdb->prefix;
	} elseif ( 'roles_and_switch' === $action ) {
		$login = 's274editor';
		$uid = username_exists( $login );
		if ( ! $uid ) {
			$uid = wp_create_user( $login, 'EditorPass-123456', 's274editor@example.test' );
		}
		$out['editor_uid'] = is_wp_error( $uid ) ? array( 'wp_error' => $uid->get_error_message() ) : $uid;
		$roles_info = array();
		foreach ( array( 1, 2 ) as $bid ) {
			switch_to_blog( $bid );
			if ( $uid && ! is_wp_error( $uid ) ) {
				$u = new WP_User( (int) $uid, '', $bid );
				$u->set_role( $bid === 1 ? 'administrator' : 'editor' );
			}
			$u_check = $uid && ! is_wp_error( $uid ) ? new WP_User( (int) $uid, '', $bid ) : null;
			$roles_info[ $bid ] = array(
				'blog_id' => get_current_blog_id(),
				'prefix' => $wpdb->prefix,
				'users_table' => $wpdb->users,
				'usermeta_table' => $wpdb->usermeta,
				'options_table' => $wpdb->options,
				'user_roles_option_exists' => (bool) get_option( $wpdb->prefix . 'user_roles' ),
				'admin_role_present' => (bool) get_role( 'administrator' ),
				'editor_role_present' => (bool) get_role( 'editor' ),
				'user_roles_for_editor' => $u_check ? $u_check->roles : null,
				'user_can_manage_options' => ( $u_check && $u_check->ID ) ? user_can( $u_check->ID, 'manage_options' ) : null,
			);
			restore_current_blog();
		}
		$out['roles_info'] = $roles_info;
		$out['shared_users_table_all_sites'] = ( $roles_info[1]['users_table'] === $roles_info[2]['users_table'] && $roles_info[1]['usermeta_table'] === $roles_info[2]['usermeta_table'] );
		$out['ms_is_switched_after'] = is_multisite() && ms_is_switched();
		$out['admin_auth_ok_after'] = ! is_wp_error( wp_authenticate( 'admin', $admin_pass ) );
		$pdo = s274_pdo();
		if ( $pdo ) {
			foreach ( s274_physical_tables() as $t ) {
				if ( 'usermeta' === substr( $t, -8 ) || $t === 'wp_usermeta' ) {
					$out['usermeta_capability_meta_keys'] = $pdo->query( "SELECT DISTINCT meta_key FROM \"{$t}\" WHERE meta_key LIKE '%capabilities' ORDER BY meta_key" )->fetchAll( PDO::FETCH_COLUMN );
				}
			}
		}
	} elseif ( 'schema_upgrade' === $action ) {
		$tname = $wpdb->base_prefix . 's274_delta_test';
		$sql1 = "CREATE TABLE {$tname} (\n\tid bigint(20) unsigned NOT NULL auto_increment,\n\tlabel varchar(64) NOT NULL default '',\n\tPRIMARY KEY  (id)\n)";
		$sql2 = "CREATE TABLE {$tname} (\n\tid bigint(20) unsigned NOT NULL auto_increment,\n\tlabel varchar(64) NOT NULL default '',\n\textra_col varchar(32) NOT NULL default '',\n\tPRIMARY KEY  (id)\n)";
		$r1 = null; $e1 = null; $r2 = null; $e2 = null; $r3 = null; $e3 = null;
		$wpdb->last_error = '';
		try { $r1 = dbDelta( $sql1 ); } catch ( Throwable $e ) { $e1 = $e->getMessage(); }
		$err1 = $wpdb->last_error;
		$wpdb->last_error = '';
		try { $r2 = dbDelta( $sql2 ); } catch ( Throwable $e ) { $e2 = $e->getMessage(); }
		$err2 = $wpdb->last_error;
		$wpdb->last_error = '';
		try { $r3 = dbDelta( $sql2 ); } catch ( Throwable $e ) { $e3 = $e->getMessage(); }
		$err3 = $wpdb->last_error;
		$out['dbDelta_create'] = array( 'ret' => $r1, 'exc' => $e1, 'last_error' => $err1 );
		$out['dbDelta_add_column'] = array( 'ret' => $r2, 'exc' => $e2, 'last_error' => $err2 );
		$out['dbDelta_idempotent_rerun'] = array( 'ret' => $r3, 'exc' => $e3, 'last_error' => $err3 );
		$pdo = s274_pdo();
		$out['delta_table_exists_in_sqlite'] = in_array( $tname, s274_physical_tables(), true );
		$cols = array();
		if ( $out['delta_table_exists_in_sqlite'] && $pdo ) {
			$cols = $pdo->query( "PRAGMA table_info(\"{$tname}\")" )->fetchAll( PDO::FETCH_COLUMN, 1 );
		}
		$out['delta_table_columns'] = $cols;

		$wpdb->last_error = '';
		$mk_exc = null;
		$mk_ret = null;
		ob_start();
		try {
			$mk_ret = make_db_current_silent( 'all' );
		} catch ( Throwable $me ) {
			$mk_exc = array( 'class' => get_class( $me ), 'message' => substr( $me->getMessage(), 0, 500 ) );
		}
		ob_end_clean();
		$out['make_db_current_silent'] = array( 'returned' => null !== $mk_ret || null === $mk_exc, 'exc' => $mk_exc, 'last_error' => $wpdb->last_error );
		// Verify marker options still intact after schema upgrade.
		$out['blogname_after_upgrade'] = get_option( 'blogname' );
		// Minimal DROP TABLE IF EXISTS reproduction on scratch table (cleaned via direct PDO).
		$scratch = $wpdb->base_prefix . 's274_drop_probe';
		$wpdb->query( "CREATE TABLE {$scratch} (id INT)" );
		$wpdb->query( "INSERT INTO {$scratch} (id) VALUES (1)" );
		$wpdb->last_error = '';
		$drop_ret = $wpdb->query( "DROP TABLE IF EXISTS `{$scratch}`" );
		$drop_err = $wpdb->last_error;
		$still_there = $pdo && in_array( $scratch, s274_physical_tables(), true );
		$out['minimal_drop_table_repro'] = array(
			'table_created_before' => true,
			'drop_query_returned' => $drop_ret,
			'drop_last_error' => $drop_err,
			'table_still_exists_physically_after_drop' => (bool) $still_there,
		);
		if ( $pdo && $still_there ) { $pdo->exec( "DROP TABLE \"{$scratch}\"" ); }
	} elseif ( 'delete_site' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 2 );
		$res = null;
		$exc = null;
		$wpdb->last_error = '';
		try {
			$res = wpmu_delete_blog( $bid, true );
		} catch ( Throwable $e ) {
			$exc = array( 'class' => get_class( $e ), 'message' => substr( $e->getMessage(), 0, 500 ) );
		}
		$out['delete_result'] = $res;
		$out['delete_exception'] = $exc;
		$out['delete_last_error'] = $wpdb->last_error;
		$out['blogs_rows_after'] = $wpdb->get_results( "SELECT blog_id, domain, path FROM {$wpdb->blogs} ORDER BY blog_id" );
		$out['blogname_site1_after_delete'] = get_option( 'blogname' );
		if ( ! empty( $P['site1_posts_table'] ) ) {
			$out['site1_posts_count_after_delete'] = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $P['site1_posts_table'] );
		}
	} elseif ( 'prefix_contract' === $action ) {
		$before = array( '1' => $wpdb->get_blog_prefix( 1 ), '2' => $wpdb->get_blog_prefix( 2 ) );
		$cb = static function ( $prefix, $site_id, $base_prefix ) {
			if ( $site_id < 1 ) {
				return $prefix;
			}
			return $base_prefix . str_pad( (string) $site_id, 5, '0', STR_PAD_LEFT ) . '_';
		};
		add_filter( 'wpdb_blog_prefix', $cb, 10, 3 );
		$after = array( 'get_blog_prefix_1' => $wpdb->get_blog_prefix( 1 ), 'get_blog_prefix_2' => $wpdb->get_blog_prefix( 2 ) );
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
	$out['top_exception'] = array( 'class' => get_class( $e ), 'message' => substr( $e->getMessage(), 0, 800 ), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
}
