<?php
/**
 * Standalone child probe for WP Security Audit Log 5.7.0 free (Sagnis #272).
 * Runs via plain `php` with WP_ADMIN=true bootstrap and env payload/result files.
 * Survives plugin die()/exit() through a shutdown writer.
 */

if ( getenv( 'S272_PRIMARY_NETWORK_ID' ) ) {
	define( 'PRIMARY_NETWORK_ID', (int) getenv( 'S272_PRIMARY_NETWORK_ID' ) );
}
if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}

$domain = getenv( 'S272_HTTP_HOST' ) ?: 'localhost';
$_SERVER['HTTP_HOST']   = $domain;
$_SERVER['SERVER_NAME'] = $domain;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$payload_path = getenv( 'S272_PAYLOAD_FILE' );
$GLOBALS['s272_result_path'] = getenv( 'S272_RESULT_FILE' );
$payload      = json_decode( (string) @file_get_contents( $payload_path ), true );
if ( ! is_array( $payload ) ) {
	$payload = array();
}
$GLOBALS['S272_PAYLOAD'] = $payload;
$GLOBALS['S272_ACTION'] = isset( $payload['action'] ) ? (string) $payload['action'] : 'audit_and_state';
unset( $payload );

$GLOBALS['s272_out'] = array(
	'action'         => $GLOBALS['S272_ACTION'],
	'completed_normally' => false,
);
$GLOBALS['s272_sql_unpadded_options'] = array();
$GLOBALS['s272_sql_options_seen']     = array();
$GLOBALS['s272_warnings']             = array();
$GLOBALS['s272_capture_sql']          = false;

function s272_flush_result() {
	$out = $GLOBALS['s272_out'];
	if ( ! $out['completed_normally'] && ( $out['action'] ?? '' ) === 'run_migration' && ! isset( $out['migration_returned_normally'] ) ) {
		$out['exited_during_migration'] = true;
		try {
			global $wpdb;
			if ( is_object( $wpdb ) ) {
				$out['wpdb_last_error_at_exit'] = $wpdb->last_error;
				$out['plugin_version_at_exit'] = get_network_option( get_current_network_id(), 'wsal_plugin_version', null );
				$out['migrated_rows_in_sitemeta_at_exit'] = $wpdb->get_results( "SELECT meta_key, meta_value FROM {$wpdb->sitemeta} WHERE meta_key LIKE '%legacy-migrated-marker%'", ARRAY_A );
				$cn_t = \WSAL\Entities\Custom_Notifications_Entity::get_table_name();
				$out['cn_count_at_exit'] = s272_table_count( $cn_t );
			}
		} catch ( Throwable $ignored ) {}
	}
	$out['unpadded_wp_options_queries'] = array_values( array_unique( $GLOBALS['s272_sql_unpadded_options'] ) );
	$out['unpadded_wp_options_query_count'] = count( $GLOBALS['s272_sql_unpadded_options'] );
	$out['php_warnings'] = array_values( array_slice( $GLOBALS['s272_warnings'], 0, 40 ) );
	$out['last_php_error'] = error_get_last();
	if ( function_exists( 'is_multisite' ) ) {
		$out['final_blog_id'] = get_current_blog_id();
		$out['final_ms_is_switched'] = is_multisite() && function_exists( 'ms_is_switched' ) ? ms_is_switched() : false;
	}
	@file_put_contents( $GLOBALS['s272_result_path'], json_encode( $out, JSON_UNESCAPED_SLASHES ) );
}
register_shutdown_function( 's272_flush_result' );

require rtrim( getenv( 'S272_WPDIR' ), '/' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/user.php';

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

add_filter( 'query', function ( $sql ) {
	$is_unpadded = (bool) preg_match( '/(?<![a-zA-Z0-9_])wp_options(?![a-zA-Z0-9_])/', (string) $sql );
	if ( $is_unpadded && $GLOBALS['s272_capture_sql'] ) {
		$GLOBALS['s272_sql_unpadded_options'][] = (string) $sql;
	}
	if ( ! empty( $GLOBALS['s272_capture_sql'] ) && false !== stripos( (string) $sql, 'options' ) ) {
		$GLOBALS['s272_sql_options_seen'][] = (string) $sql;
	}
	return $sql;
}, 9999, 1 );

set_error_handler(
	static function ( $errno, $errstr ) {
		if ( $errno & ( E_WARNING | E_NOTICE | E_USER_WARNING ) ) {
			if ( count( $GLOBALS['s272_warnings'] ) < 80 ) {
				$GLOBALS['s272_warnings'][] = $errstr;
			}
		}
		return true;
	}
);

function s272_table_count( $table ) {
	global $wpdb;
	if ( ! preg_match( '/^[A-Za-z0-9_]+$/', (string) $table ) ) {
		return -1;
	}
	$exists = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
	if ( ! $exists ) {
		return 0;
	}
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$table}`" );
}

function s272_check_health( $tag_label ) {
	global $wpdb;
	$occ_table = class_exists( '\WSAL\Entities\Occurrences_Entity' ) ? \WSAL\Entities\Occurrences_Entity::get_table_name() : '';
	$cn_table  = class_exists( '\WSAL\Entities\Custom_Notifications_Entity' ) ? \WSAL\Entities\Custom_Notifications_Entity::get_table_name() : '';
	$occ_before = s272_table_count( $occ_table );
	if ( $tag_label ) {
		// Direct logger write (synchronous store_record path).
		\WSAL\Loggers\Database_Logger::log( 900001, array( 'wsal_probe_tag' => $tag_label, 'event' => 'native verification' ), microtime( true ), 1 );
		// Real WP user creation path (sensors hook user_register).
		$login = 'wsaluser_' . substr( md5( microtime() . random_int( 1, 999999 ) ), 0, 8 );
		$uid = wp_insert_user( array( 'user_login' => $login, 'user_pass' => wp_generate_password( 12, false ), 'user_email' => $login . '@example.test', 'role' => 'subscriber' ) );
		do_action( 'shutdown' );
	}
	$occ_after = s272_table_count( $occ_table );

	$auth = wp_authenticate( 'admin', 'AdminPass-12345678' );
	$admin_role = get_role( 'administrator' );
	$editor_role = get_role( 'editor' );

	$caller_blog = get_current_blog_id();
	$sub_info = null;
	if ( is_multisite() ) {
		switch_to_blog( 2 );
		$sub_info = array( 'blog_id' => get_current_blog_id(), 'prefix' => $wpdb->prefix, 'options_table' => $wpdb->options, 'roles_admin' => (bool) get_role( 'administrator' ) );
		restore_current_blog();
	}
	$after_switch_blog = get_current_blog_id();

	$wsal_tables = array_values( array_filter( $wpdb->get_col( 'SHOW TABLES' ), static function ( $t ) { return false !== stripos( $t, 'wsal' ); } ) );

	return array(
		'occurrences_table'       => $occ_table,
		'occurrences_before'      => $occ_before,
		'occurrences_after'       => $occ_after,
		'occurrences_delta'       => $occ_after - $occ_before,
		'custom_notifications_table' => $cn_table,
		'custom_notifications_count' => s272_table_count( $cn_table ),
		'metadata_count'          => class_exists( '\WSAL\Entities\Metadata_Entity' ) ? s272_table_count( \WSAL\Entities\Metadata_Entity::get_table_name() ) : -1,
		'admin_login_ok'          => ! is_wp_error( $auth ),
		'admin_role_exists'       => (bool) $admin_role,
		'editor_role_exists'      => (bool) $editor_role,
		'roles_admin_capability'  => $admin_role ? ! empty( $admin_role->capabilities['manage_options'] ) : false,
		'site2_info'              => $sub_info,
		'blog_restored_after_switch' => ( get_current_blog_id() === $caller_blog ) && ( ! is_multisite() || ! ms_is_switched() ),
		'wsal_tables'             => $wsal_tables,
	);
}

$GLOBALS['S272_CALLER_START'] = get_current_blog_id();
$GLOBALS['s272_out']['caller_blog_at_start'] = $GLOBALS['S272_CALLER_START'];

try {
	global $wpdb;

	if ( 'audit_and_state' === $GLOBALS['S272_ACTION'] ) {
		$opt_main = \WSAL\Entities\Options_Entity::get_table_name();
		switch_to_blog( 2 );
		$opt_sub = \WSAL\Entities\Options_Entity::get_table_name();
		restore_current_blog();
		$GLOBALS['s272_out']['legacy_options_table_on_main'] = $opt_main;
		$GLOBALS['s272_out']['legacy_options_table_on_subsite2'] = $opt_sub;
		$GLOBALS['s272_out']['health_before'] = s272_check_health( ! empty( $GLOBALS['S272_PAYLOAD']['skip_trigger'] ) ? '' : 'before' );
	} elseif ( 'run_migration' === $GLOBALS['S272_ACTION'] ) {
		$from_ver = (string) ( $GLOBALS['S272_PAYLOAD']['from_version'] ?? '4.4.1' );
		update_network_option( get_current_network_id(), 'wsal_plugin_version', $from_ver );
		wp_cache_flush();
		$GLOBALS['s272_out']['wsal_version_const'] = defined( 'WSAL_VERSION' ) ? WSAL_VERSION : null;
		$GLOBALS['s272_out']['pre_mig_version_helper'] = \WSAL\Helpers\WP_Helper::get_global_option( 'wsal_plugin_version', '__missing__' );
		$GLOBALS['s272_out']['pre_mig_netopt_version'] = get_network_option( get_current_network_id(), 'wsal_plugin_version', '__missing__' );
		$GLOBALS['s272_out']['migration_started_flag_before'] = \WSAL\Helpers\WP_Helper::get_global_option( \WSAL\Utils\Migration::STARTED_MIGRATION_PROCESS, '__missing__' );
		$GLOBALS['s272_out']['is_plugin_installed_helper'] = \WSAL\Helpers\WP_Helper::is_plugin_installed();
		$GLOBALS['s272_out']['version_rows_in_sitemeta_before'] = $wpdb->get_results( "SELECT site_id, meta_key, meta_value FROM {$wpdb->sitemeta} WHERE meta_key LIKE '%plugin_version%'", ARRAY_A );

		// Create legacy wsal_options table with sample rows.
		$mode = isset( $GLOBALS['S272_PAYLOAD']['legacy_table_mode'] ) ? (string) $GLOBALS['S272_PAYLOAD']['legacy_table_mode'] : 'blog_prefix';
		$legacy_tbl = '';
		if ( 'blog_prefix' === $mode ) {
			$legacy_tbl = $wpdb->get_blog_prefix( 1 ) . 'wsal_options';
		} elseif ( 'base_prefix' === $mode ) {
			$legacy_tbl = $wpdb->base_prefix . 'wsal_options';
		}
		if ( $legacy_tbl ) {
			$wpdb->query( "DROP TABLE IF EXISTS `{$legacy_tbl}`" );
			$wpdb->query( "CREATE TABLE `{$legacy_tbl}` (option_id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, option_name VARCHAR(191) NOT NULL UNIQUE, option_value LONGTEXT)" );
			$wpdb->insert( $legacy_tbl, array( 'option_name' => 'wsal-legacy-migrated-marker', 'option_value' => 'MIGRATED_MARKER_VALUE_123' ) );
			$wpdb->insert( $legacy_tbl, array( 'option_name' => 'wsal-test-network-array', 'option_value' => maybe_serialize( array( 'enabled' => true, 'origin' => 'legacy' ) ) ) );
		}
		$GLOBALS['s272_out']['legacy_table_created'] = $legacy_tbl;
		$GLOBALS['s272_out']['legacy_table_existed_before'] = $legacy_tbl ? s272_table_count( $legacy_tbl ) : 0;

		// Seed legacy notification option in main site's options table.
		if ( ! empty( $GLOBALS['S272_PAYLOAD']['seed_notification'] ) ) {
			$s1 = new ReflectionMethod( 'WSAL\\Utils\\Migrate_53', 'get_select_1_data' );
			$s1->setAccessible( true );
			$fm = new ReflectionMethod( 'WSAL\\Utils\\Migrate_53', 'notification_filter_mapper' );
			$fm->setAccessible( true );
			$s3 = new ReflectionMethod( 'WSAL\\Utils\\Migrate_53', 'get_select_3_data' );
			$s3->setAccessible( true );
			$s1_keys = array_keys( $s1->invoke( null ) );
			$fm_keys = array_keys( $fm->invoke( null ) );
			$s3_keys = array_keys( $s3->invoke( null ) );

			$cond = array(
				'select1' => $s1_keys[0],
				'select2' => $fm_keys[0],
				'select3' => $s3_keys[0],
			);
			$obj = new stdClass();
			$obj->triggers = array( 0 => $cond );
			$obj->owner = 1;
			$obj->status = 1;
			$obj->title = 'Legacy Notif Marker 1';
			$obj->email = 'admin@example.test';
			$obj->subject = 'Legacy Subject';
			$obj->body = 'Legacy Body';
			switch_to_blog( 1 );
			update_option( 'wsal_notification-legacytest1', $obj, false );
			$main_opts_tbl = $wpdb->options;
			restore_current_blog();
			$GLOBALS['s272_out']['seeded_notification_option_name'] = 'wsal_notification-legacytest1';
			$GLOBALS['s272_out']['main_options_table'] = $main_opts_tbl;
		}

		// Baseline health + custom notification count before migration.
		$cn_table = \WSAL\Entities\Custom_Notifications_Entity::get_table_name();
		$GLOBALS['s272_out']['cn_count_before'] = s272_table_count( $cn_table );
		$GLOBALS['s272_out']['health_before_migration'] = s272_check_health( 'pre-mig' );

		if ( ! empty( $GLOBALS['S272_PAYLOAD']['subsite_context'] ) ) {
			switch_to_blog( 2 );
		}
		$GLOBALS['s272_out']['blog_during_migration_start'] = get_current_blog_id();
		$GLOBALS['s272_capture_sql'] = true;
		$GLOBALS['s272_sql_options_seen'] = array();
		// Clear Abstract_Migration static stored_version cache so get_stored_version() reads our seeded version.
		$GLOBALS['s272_sql_unpadded_options'] = array();
		$rp_ver = new ReflectionProperty( 'WSAL\Utils\Abstract_Migration', 'stored_version' );
		$rp_ver->setAccessible( true );
		$rp_ver->setValue( '' );
		$mig_exc = null;
		try {
			\WSAL\Utils\Migration::migrate();
		} catch ( Throwable $e ) {
			$mig_exc = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
		}
		$GLOBALS['s272_capture_sql'] = false;
		$GLOBALS['s272_out']['migration_returned_normally'] = ( null === $mig_exc );
		$GLOBALS['s272_out']['migration_exception'] = $mig_exc;
		$GLOBALS['s272_out']['wpdb_last_error_after_migrate'] = $wpdb->last_error;
		$GLOBALS['s272_out']['version_helper_after_migrate'] = \WSAL\Helpers\WP_Helper::get_global_option( 'wsal_plugin_version', '__missing__' );
		$GLOBALS['s272_out']['blog_immediately_after_migrate'] = get_current_blog_id();
		// Unwind any blog switch left open.
		while ( is_multisite() && ms_is_switched() ) {
			restore_current_blog();
		}
		$GLOBALS['s272_out']['blog_after_unwind'] = get_current_blog_id();

		// Gather migration outcomes.
		$all_tables = $wpdb->get_col( 'SHOW TABLES' );
		$wsal_opt_tables_left = array_values( array_filter( $all_tables, static function ( $t ) { return str_ends_with( $t, 'wsal_options' ); } ) );
		$GLOBALS['s272_out']['wsal_options_tables_left_after'] = $wsal_opt_tables_left;
		$GLOBALS['s272_out']['wp_options_table_exists'] = in_array( 'wp_options', $all_tables, true );
		$sitemeta_rows = $wpdb->get_results( "SELECT meta_key, meta_value FROM {$wpdb->sitemeta} WHERE meta_key LIKE '%legacy-migrated-marker%' OR meta_key LIKE '%test-network-array%'", ARRAY_A );
		$GLOBALS['s272_out']['migrated_rows_in_sitemeta'] = $sitemeta_rows;
		$GLOBALS['s272_out']['get_network_option_marker'] = get_network_option( get_current_network_id(), 'wsal_legacy-migrated-marker', '__missing__' );
		$GLOBALS['s272_out']['helper_get_global_marker'] = \WSAL\Helpers\WP_Helper::get_global_option( 'wsal_legacy-migrated-marker', '__missing__' );
		$GLOBALS['s272_out']['plugin_version_after'] = get_network_option( get_current_network_id(), 'wsal_plugin_version', null );
		$GLOBALS['s272_out']['cn_count_after'] = s272_table_count( $cn_table );
		$cn_sample = $wpdb->get_results( "SELECT * FROM `{$cn_table}` LIMIT 5", ARRAY_A );
		$GLOBALS['s272_out']['cn_sample_rows'] = array_map(
			static function ( $r ) {
				$out = array();
				foreach ( $r as $k => $v ) {
					if ( in_array( $k, array( 'id', 'notification_title', 'title', 'name' ), true ) ) {
						$out[ $k ] = is_string( $v ) ? substr( $v, 0, 80 ) : $v;
					}
				}
				return $out;
			},
			is_array( $cn_sample ) ? $cn_sample : array()
		);
		// Notification SQL queries observed during migration.
		$notif_queries = array_values( array_filter( $GLOBALS['s272_sql_options_seen'], static function ( $q ) { return false !== stripos( $q, 'notification' ) || false !== stripos( $q, 'periodic' ); } ) );
		$GLOBALS['s272_out']['notification_options_queries'] = array_slice( array_unique( $notif_queries ), 0, 20 );

		// Direct public API check: Settings_Helper::get_notifications_setting (unconditional base_prefix options query).
		$GLOBALS['s272_sql_options_seen'] = array();
		$GLOBALS['s272_capture_sql'] = true;
		$wpdb->last_error = '';
		$gn_res = \WSAL\Helpers\Settings_Helper::get_notifications_setting( 'wsal_notification-' );
		$gn_err = $wpdb->last_error;
		$GLOBALS['s272_capture_sql'] = false;
		$GLOBALS['s272_out']['get_notifications_setting_api'] = array(
			'returned_count' => is_array( $gn_res ) ? count( $gn_res ) : ( is_null( $gn_res ) ? null : 'non-array' ),
			'is_null' => $gn_res === null,
			'wpdb_last_error' => $gn_err,
			'queries_during_call' => array_values( array_unique( $GLOBALS['s272_sql_options_seen'] ) ),
		);
		// Capture only queries that ran during get_notifications_setting by filtering notification select queries.
		$all_gns_q = array_values( array_unique( array_filter( $GLOBALS['s272_sql_options_seen'], static function ( $q ) { return false !== stripos( $q, 'wsal_notification' ); } ) ) );
		$GLOBALS['s272_out']['get_notifications_setting_api']['queries'] = $all_gns_q;

		// Health and audit logging after migration.
		$GLOBALS['s272_out']['health_after_migration'] = s272_check_health( 'post-mig' );

		// Direct public Options_Entity transfer check when legacy table still present (or test context resolution separately).
		$oe_expected_main = $wpdb->get_blog_prefix( 1 ) . 'wsal_options';
		$oe_on_main_now = \WSAL\Entities\Options_Entity::get_table_name();
		$transfer_checked = false;
		if ( $legacy_tbl && $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $legacy_tbl ) ) ) {
			$GLOBALS['s272_out']['options_entity_direct'] = array( 'ran' => true, 'table_name_now' => $oe_on_main_now );
			$transfer_checked = true;
			\WSAL\Entities\Options_Entity::transfer_options();
			$GLOBALS['s272_out']['options_entity_direct']['after_transfer_network_option_marker'] = get_network_option( get_current_network_id(), 'wsal_legacy-migrated-marker', '__missing__' );
			$GLOBALS['s272_out']['options_entity_direct']['after_transfer_sitemeta_rows'] = $wpdb->get_results( "SELECT meta_key, meta_value FROM {$wpdb->sitemeta} WHERE meta_key LIKE '%legacy-migrated-marker%'", ARRAY_A );
			$GLOBALS['s272_out']['options_entity_direct']['legacy_rows_still_in_table'] = s272_table_count( $legacy_tbl );
		}
		$GLOBALS['s272_out']['options_entity_get_table_main_vs_expected_main_prefix'] = array( 'main_ctx_table' => $oe_on_main_now, 'main_prefix_ws_options' => $oe_expected_main );
	} elseif ( 'non1_network_check' === $GLOBALS['S272_ACTION'] ) {
		// Build a network with ID 5 (set PRIMARY_NETWORK_ID=5 via env before bootstrap).
		$net_id = 5;
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM {$wpdb->site} WHERE id = %d", $net_id ) );
		if ( ! $existing ) {
			$wpdb->insert( $wpdb->site, array( 'id' => $net_id, 'domain' => 'net5.local', 'path' => '/', 'id' => $net_id ) );
		}
		$wpdb->update( $wpdb->site, array( 'domain' => 'net5.local', 'path' => '/' ), array( 'id' => $net_id ) );
		clean_network_cache( $net_id );
		// Create blogs on network 5; choose a main blog whose ID is not 5.
		if ( ! defined( 'UPLOADBLOGSDIR' ) ) { define( 'UPLOADBLOGSDIR', 'wp-content/blogs.dir' ); }
		if ( ! defined( 'BLOGUPLOADDIR' ) ) { define( 'BLOGUPLOADDIR', WP_CONTENT_DIR . '/blogs.dir/' ); }
		$b_created = array();
		for ( $i = 0; $i < 5; ++$i ) {
			$bid = wpmu_create_blog( 'net5.local', '/n5-' . $i . '/', 'Net5 Blog ' . $i, 1, array(), $net_id );
			if ( is_wp_error( $bid ) ) {
				$GLOBALS['s272_out']['wpmu_error'] = $bid->get_error_message();
				break;
			}
			$b_created[] = (int) $bid;
		}
		// Pick main blog ID != 5 from network 5 blogs.
		$main_blog_id = null;
		foreach ( $b_created as $b ) {
			if ( $b !== 5 ) {
				$main_blog_id = $b;
				break;
			}
		}
		if ( ! $main_blog_id && ! empty( $b_created ) ) {
			$main_blog_id = $b_created[0];
		}
		update_network_option( $net_id, 'main_site', $main_blog_id );
		// Also store blog with ID 5 (exists on network 1 or 5) with a distinct marker value.
		switch_to_blog( 5 );
		update_option( 'wsal_test-non1-fallback', 'VALUE_FROM_BLOG_5', false );
		$blog5_opts = $wpdb->options;
		restore_current_blog();

		switch_to_blog( $main_blog_id );
		update_option( 'wsal_test-non1-fallback', 'VALUE_FROM_MAIN_SITE_BLOG_' . $main_blog_id, false );
		$main_opts_tbl = $wpdb->options;
		restore_current_blog();

		// Ensure network 5 sitemeta has NO value for this option so get_network_option returns null and fallback runs.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->sitemeta} WHERE site_id = %d AND meta_key = %s", $net_id, 'wsal_test-non1-fallback' ) );

		// Set global current network context to network 5.
		global $current_site;
		$current_site = get_network( $net_id );

		$GLOBALS['s272_out']['network_setup'] = array(
			'created_blogs_on_net5' => $b_created,
			'chosen_network_main_blog' => $main_blog_id,
			'blog5_options_table' => $blog5_opts,
			'main_blog_options_table' => $main_opts_tbl,
			'get_main_network_id' => get_main_network_id(),
			'get_current_network_id' => get_current_network_id(),
			'get_main_site_id_5' => get_main_site_id( $net_id ),
		);

		$GLOBALS['s272_sql_options_seen'] = array();
		$GLOBALS['s272_capture_sql'] = true;
		$val = \WSAL\Helpers\WP_Helper::get_global_option( 'test-non1-fallback', '__missing_default__' );
		$GLOBALS['s272_capture_sql'] = false;
		$GLOBALS['s272_out']['get_global_option_result'] = $val;
		$queried_opts = array();
		foreach ( $GLOBALS['s272_sql_options_seen'] as $q ) {
			if ( preg_match( '/FROM\s+`?([a-zA-Z0-9_]+)`?/i', $q, $m ) ) {
				$queried_opts[] = $m[1];
			}
		}
		$GLOBALS['s272_out']['options_tables_queried_during_get_global'] = array_values( array_unique( $queried_opts ) );
		$GLOBALS['s272_out']['matches_main_blog'] = ( $val === 'VALUE_FROM_MAIN_SITE_BLOG_' . $main_blog_id );
	}

	$GLOBALS['s272_out']['completed_normally'] = true;
} catch ( Throwable $e ) {
	$GLOBALS['s272_out']['top_exception'] = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
}
