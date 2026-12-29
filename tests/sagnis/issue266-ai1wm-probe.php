<?php
/**
 * HTTP probe for #266 AI1WM free-edition compatibility checks on native MySQL/MariaDB.
 * Placed at each test environment's WordPress root as s266-probe.php and called over HTTP.
 */

$token = getenv( 'S266_TOKEN' );
if ( ! $token || ! hash_equals( (string) $token, (string) ( $_GET['token'] ?? '' ) ) ) {
	http_response_code( 403 );
	header( 'Content-Type: application/json' );
	echo json_encode( array( 'error' => 'forbidden' ) );
	exit;
}

set_time_limit( 0 );
ignore_user_abort( true );

$GLOBALS['s266_json_emitted']    = false;
$GLOBALS['s266_pipeline_state']  = null;
register_shutdown_function(
	static function () {
		if ( ! empty( $GLOBALS['s266_json_emitted'] ) ) {
			return;
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json' );
		}
		$dbg = WP_CONTENT_DIR . '/debug.log';
		echo json_encode(
			array(
				'exited_before_json' => true,
				'last_php_error'     => error_get_last(),
				'pipeline_state'     => $GLOBALS['s266_pipeline_state'],
				'debug_log_tail'     => file_exists( $dbg ) ? substr( (string) file_get_contents( $dbg ), -20000 ) : '',
			),
			JSON_UNESCAPED_SLASHES
		);
	}
);

require __DIR__ . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';

$raw  = file_get_contents( 'php://input' );
$body = $raw ? json_decode( $raw, true ) : array();
if ( ! is_array( $body ) ) {
	$body = array();
}
$action = (string) ( $body['action'] ?? 'info' );

/**
 * Reads newly appended debug.log bytes since $offset.
 *
 * @param int $offset Byte offset before the step.
 * @return string
 */
function s266_debug_delta( $offset ) {
	$path = trailingslashit( WP_CONTENT_DIR ) . 'debug.log';
	if ( ! file_exists( $path ) ) {
		return '';
	}
	$size = (int) filesize( $path );
	if ( $size <= $offset ) {
		return '';
	}
	$fh = fopen( $path, 'rb' );
	if ( ! $fh ) {
		return '';
	}
	fseek( $fh, $offset );
	$data = fread( $fh, min( 400000, $size - $offset ) );
	fclose( $fh );
	return (string) $data;
}

/**
 * Direct physical table list of current DB via mysqli-independent WP query on information_schema.
 *
 * @return array
 */
function s266_tables() {
	global $wpdb;
	$rows = $wpdb->get_col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME" );
	return array_values( array_map( 'strval', (array) $rows ) );
}

/**
 * Physical site overview for table/prefix evidence (bypasses caches).
 *
 * @return array
 */
function s266_physical_summary() {
	global $wpdb;
	$tables = s266_tables();
	$out    = array(
		'blog_id'         => (int) get_current_blog_id(),
		'wpdb_prefix'     => (string) $wpdb->prefix,
		'base_prefix'     => (string) $wpdb->base_prefix,
		'width'           => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? (int) SAGNIS_SITE_TABLE_WIDTH : null,
		'is_multisite'    => is_multisite(),
		'tables'          => $tables,
		'blogs_rows'      => array(),
		'options_tables'  => array(),
		'posts_tables'    => array(),
	);
	if ( in_array( 'wp_blogs', $tables, true ) ) {
		$out['blogs_rows'] = $wpdb->get_results( 'SELECT blog_id, domain, path FROM wp_blogs ORDER BY blog_id ASC', ARRAY_A );
	}
	foreach ( $tables as $t ) {
		if ( preg_match( '/^wp_(\d+_)?options$/', $t ) ) {
			$vals = $wpdb->get_results( "SELECT option_name, option_value FROM `{$t}` WHERE option_name IN ('blogname','siteurl','home','sagnis_multisite_network')", ARRAY_A );
			$keep = array();
			foreach ( $vals as $v ) {
				if ( 'sagnis_multisite_network' === $v['option_name'] ) {
					continue;
				}
				$keep[ $v['option_name'] ] = $v['option_value'];
			}
			$out['options_tables'][ $t ] = $keep;
			$surl = $wpdb->get_var( "SELECT option_value FROM `{$t}` WHERE option_name = 's266_serialized_urls' LIMIT 1" );
			$out['serialized_url_options'][ $t ] = null !== $surl ? maybe_unserialize( $surl ) : null;
		} elseif ( preg_match( '/^wp_(\d+_)?posts$/', $t ) ) {
			$titles = $wpdb->get_col( "SELECT post_title FROM `{$t}` WHERE post_status = 'publish' AND post_type = 'post' ORDER BY ID ASC" );
			$out['posts_tables'][ $t ] = array_values( array_map( 'strval', $titles ) );
			$rows_c = $wpdb->get_results( "SELECT post_title, post_content FROM `{$t}` WHERE post_title LIKE 'S266_SITE%' ORDER BY ID ASC LIMIT 4", ARRAY_A );
			$out['post_content_rows'][ $t ] = $rows_c ?: array();
		}
	}
	foreach ( $tables as $t2 ) {
		if ( false !== strpos( $t2, 'plugin_owned' ) ) {
			$markers = $wpdb->get_col( "SELECT marker FROM `{$t2}` ORDER BY id ASC" );
			$out['plugin_owned_rows'][ $t2 ] = array_values( array_map( 'strval', (array) $markers ) );
		}
	}
	$cap_keys = $wpdb->get_col( "SELECT DISTINCT meta_key FROM wp_usermeta WHERE meta_key LIKE '%capabilities' ORDER BY meta_key" );
	$out['capability_meta_keys'] = array_values( array_map( 'strval', (array) $cap_keys ) );
	return $out;
}

/**
 * Runs one AI1WM filter queue synchronously (mirrors Ai1wm_*_Controller loop without HTTP hop).
 *
 * @param string $tag      Filter tag (ai1wm_export or ai1wm_import).
 * @param array  $params   Initial params.
 * @param int    $max_iter Hard iteration cap for safety.
 * @return array
 */
function s266_run_pipeline( $tag, $params, $max_iter = 600 ) {
	global $ai1wm_params;
	$ai1wm_params = $params;
	ai1wm_setup_environment();

	$http_calls = array();
	add_filter(
		'pre_http_request',
		static function ( $pre, $args, $url ) use ( &$http_calls ) {
			if ( count( $http_calls ) < 20 ) {
				$http_calls[] = (string) $url;
			}
			return array(
				'response' => array( 'code' => 200, 'message' => 'OK' ),
				'headers'  => array(),
				'body'     => '{}',
				'cookies'  => array(),
			);
		},
		9999,
		3
	);

	$skip_prio = ( 'ai1wm_export' === $tag ) ? 300 : 400;
	$canonical = ( 'ai1wm_export' === $tag )
		? array( 5, 10, 30, 50, 60, 100, 110, 120, 130, 140, 150, 160, 170, 180, 200, 220, 240, 250 )
		: array( 5, 10, 50, 55, 70, 75, 100, 150, 170, 200, 250, 270, 295, 300, 310, 330, 350 );
	$target_prio = isset( $params['priority'] ) ? (int) $params['priority'] : $canonical[0];

	$ran            = array();
	$visited_prios  = array();
	$iter           = 0;
	$snap           = array();
	$error          = null;
	$stall          = false;
	$prev_sig       = '';
	$same_prio_count = 0;
	$exit_reason    = 'completed_all_priorities';
	$initial_filters = ai1wm_get_filters( $tag );
	$initial_keys   = array_map( 'intval', array_keys( $initial_filters ) );
	sort( $initial_keys );

	try {
		while ( $iter < $max_iter ) {
			// Find next priority in canonical sequence >= cur target and < skip_prio.
			$next_prio = null;
			foreach ( $canonical as $p ) {
				if ( $p >= $skip_prio ) {
					break;
				}
				if ( $p >= $target_prio ) {
					$next_prio = $p;
					break;
				}
			}
			if ( null === $next_prio ) {
				break;
			}

			$filters = ai1wm_get_filters( $tag );
			if ( ! isset( $filters[ $next_prio ] ) || ! is_array( $filters[ $next_prio ] ) ) {
				$target_prio = $next_prio + 1;
				continue;
			}
			$prio = $next_prio;
			$target_prio = $prio;
			++$iter;
			$visited_prios[] = $prio;
			$params['priority'] = $prio;
			$GLOBALS['s266_pipeline_state'] = array( 'tag' => $tag, 'current_priority' => $prio, 'iteration' => $iter );

			$hooks = $filters[ $prio ];
			foreach ( $hooks as $hook ) {
				$fn_id = $hook['function'];
				$ran[] = $prio . ':' . ( is_string( $fn_id ) ? $fn_id : 'nonstring' );
				$params = call_user_func_array( $fn_id, array( $params ) );
				$ai1wm_params = $params;
			}

			if ( 'ai1wm_export' === $tag && isset( $params['storage'] ) && $prio >= 200 ) {
				$stor = ai1wm_storage_path( $params );
				foreach ( array( 'tables.csv', 'config.json', 'package.json' ) as $fn_name ) {
					$fp = $stor . '/' . $fn_name;
					if ( is_file( $fp ) ) {
						$snap[ $fn_name ] = file_get_contents( $fp );
					}
				}
				$sql_fp = ai1wm_database_path( $params );
				if ( is_file( $sql_fp ) ) {
					$snap['database.sql.full'] = file_get_contents( $sql_fp );
				}
			}

			$completed = isset( $params['completed'] ) ? (bool) $params['completed'] : true;
			if ( false === $completed ) {
				$sig = md5( wp_json_encode( array_intersect_key( $params, array_flip( array( 'query_offset', 'table_index', 'table_offset', 'total_queries_size', 'archive_bytes_offset', 'file_bytes_offset' ) ) ) ) );
				$same_prio_count = ( $sig === $prev_sig ) ? ( $same_prio_count + 1 ) : 0;
				$prev_sig = $sig;
				if ( $same_prio_count > 40 ) {
					$stall = true;
					$exit_reason = 'stall_detected';
					break;
				}
				continue;
			}
			$same_prio_count = 0;
			$target_prio = $prio + 1;
		}
		if ( $iter >= $max_iter ) {
			$exit_reason = 'max_iter_reached';
		}
	} catch ( Throwable $e ) {
		$exit_reason = 'exception';
		$error = array(
			'class'    => get_class( $e ),
			'message'  => $e->getMessage(),
			'priority' => isset( $params['priority'] ) ? $params['priority'] : null,
		);
	}

	return array(
		'iterations'         => $iter,
		'exit_reason'        => $exit_reason,
		'initial_filter_keys' => $initial_keys,
		'visited_prios'      => $visited_prios,
		'iterations_capped'  => $iter >= $max_iter,
		'stall_detected'     => $stall,
		'filters_count'      => count( $filters ),
		'ran'                => $ran,
		'hooks_run_count'    => count( $ran ),
		'params_summary'     => array_intersect_key( $params, array_flip( array( 'storage', 'archive', 'completed', 'priority', 'query_offset', 'table_index' ) ) ),
		'error'              => $error,
		'http_intercepted'   => $http_calls,
		'snap'               => $snap,
	);
}

/**
 * Computes SQL summary from captured database.sql string.
 *
 * @param string $sql SQL text.
 * @return array
 */
function s266_sql_summary( $sql ) {
	if ( '' === $sql ) {
		return array();
	}
	preg_match_all( '/CREATE TABLE[^`]*`([^`]+)`/i', $sql, $cm );
	preg_match_all( '/INSERT\s+INTO\s+`([^`]+)`/i', $sql, $im );
	return array(
		'bytes'              => strlen( $sql ),
		'create_tables'      => array_values( array_unique( $cm[1] ) ),
		'insert_tables'      => array_values( array_unique( $im[1] ) ),
		'has_site1_post'     => false !== strpos( $sql, 'S266_SITE1_UNIQUE_POST' ),
		'has_site2_post'     => false !== strpos( $sql, 'S266_SITE2_UNIQUE_POST' ),
		'has_plugin_t1_row'  => false !== strpos( $sql, 's266-plugin-row-one' ),
		'has_plugin_t2_row'  => false !== strpos( $sql, 's266-plugin-row-two' ),
	);
}

function s266_dispatch( $action, $body ) {
	global $wpdb, $wp_version;
	$dbg_path = trailingslashit( WP_CONTENT_DIR ) . 'debug.log';
	$dbg_off  = file_exists( $dbg_path ) ? (int) filesize( $dbg_path ) : 0;

	if ( 'info' === $action ) {
		$health = function_exists( 'sagnis_site_health_ai1wm_prefix_test' ) ? sagnis_site_health_ai1wm_prefix_test() : null;
		return array(
			'sagnis_version'   => defined( 'SAGNIS_VERSION' ) ? SAGNIS_VERSION : null,
			'wp_version'       => $wp_version,
			'php_version'      => PHP_VERSION,
			'db_version'       => $wpdb->get_var( 'SELECT VERSION()' ),
			'sites'            => is_multisite() ? array_map( 'intval', get_sites( array( 'fields' => 'ids', 'orderby' => 'id', 'order' => 'ASC' ) ) ) : array(),
			'ai1wm_loaded'     => function_exists( 'ai1wm_table_prefix' ),
			'ai1wm_version'    => defined( 'AI1WM_VERSION' ) ? AI1WM_VERSION : null,
			'ai1wm_multisite_ext_loaded' => defined( 'AI1WMME_PLUGIN_NAME' ),
			'ai1wm_prefix_1'   => function_exists( 'ai1wm_table_prefix' ) ? ai1wm_table_prefix( 1 ) : null,
			'ai1wm_prefix_2'   => function_exists( 'ai1wm_table_prefix' ) ? ai1wm_table_prefix( 2 ) : null,
			'ai1wm_prefix_null' => function_exists( 'ai1wm_table_prefix' ) ? ai1wm_table_prefix() : null,
			'expected_prefix_1' => $wpdb->get_blog_prefix( 1 ),
			'expected_prefix_2' => $wpdb->get_blog_prefix( 2 ),
			'site_health_status' => is_array( $health ) ? $health['status'] : null,
			'site_health_label'  => is_array( $health ) ? $health['label'] : null,
			'physical'         => s266_physical_summary(),
			'debug_log_added'  => s266_debug_delta( $dbg_off ),
		);
	}

	if ( 'activate' === $action ) {
		$res = activate_plugin( 'all-in-one-wp-migration/all-in-one-wp-migration.php', '', true );
		return array(
			'activate_error'    => is_wp_error( $res ) ? $res->get_error_message() : null,
			'network_active'    => (bool) get_site_option( 'active_sitewide_plugins' ) && isset( get_site_option( 'active_sitewide_plugins' )['all-in-one-wp-migration/all-in-one-wp-migration.php'] ),
			'debug_log_added'   => s266_debug_delta( $dbg_off ),
		);
	}

	if ( 'seed' === $action ) {
		$domain = (string) $body['domain'];
		$id2 = domain_exists( $domain, '/subtwo/', 1 );
		if ( ! $id2 ) {
			$id2 = wpmu_create_blog( $domain, '/subtwo/', 'S266 Subsite Two', 1, array( 'public' => 1 ), 1 );
		}
		$out_ids = array( 1, (int) $id2 );
		foreach ( $out_ids as $idx => $bid ) {
			switch_to_blog( $bid );
			$label = 1 === $bid ? 'One' : 'Two';
			update_option( 'blogname', 'S266 Site ' . $label, true );
			update_option( 's266_serialized_urls', array( 'url' => get_home_url(), 'nested' => array( 'u' => site_url() ) ), false );
			wp_insert_post(
				array(
					'post_title'   => 'S266_SITE' . $bid . '_UNIQUE_POST',
					'post_content' => 'Body content for site ' . $bid . ' URL ' . get_home_url(),
					'post_status'  => 'publish',
					'post_author'  => 1,
				)
			);
			// Plugin-owned custom table with distinct marker row per site.
			$tbl = $wpdb->get_blog_prefix( $bid ) . 'plugin_owned';
			$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$tbl}` (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, marker VARCHAR(100) NOT NULL)" );
			$wpdb->insert( $tbl, array( 'marker' => 1 === $bid ? 's266-plugin-row-one' : 's266-plugin-row-two' ) );
			restore_current_blog();
		}
		// Add editor role user on site 2 for role checks.
		$uid = email_exists( 's266-editor@example.test' );
		if ( ! $uid ) {
			$uid = wpmu_create_user( 's266editor', wp_generate_password( 12, false ), 's266-editor@example.test' );
		}
		if ( (int) $id2 > 0 ) {
			add_user_to_blog( (int) $id2, (int) $uid, 'editor' );
		}
		return array(
			'site2_id'   => (int) $id2,
			'editor_uid' => (int) $uid,
			'physical'   => s266_physical_summary(),
			'debug_log_added' => s266_debug_delta( $dbg_off ),
		);
	}

	if ( 'export' === $action ) {
		$stor_id = ai1wm_storage_folder();
		$params  = array(
			'secret_key' => get_option( AI1WM_SECRET_KEY ),
			'options'    => array( 'no_media' => 1, 'no_themes' => 1, 'no_plugins' => 1, 'no_cache' => 1 ),
			'storage'    => $stor_id,
			'priority'   => 5,
		);
		// Allow custom find/replace values for changed-domain test.
		if ( isset( $body['sites_filter'] ) && is_array( $body['sites_filter'] ) ) {
			$params['options']['sites'] = array_map( 'intval', $body['sites_filter'] );
		}
		if ( isset( $body['find'] ) && isset( $body['replace'] ) ) {
			$params['options']['replace'] = array( 'old_value' => array( (string) $body['find'] ), 'new_value' => array( (string) $body['replace'] ) );
		}
		$res = s266_run_pipeline( 'ai1wm_export', $params );
		$snap = $res['snap'];
		unset( $res['snap'] );

		$sql_info = isset( $snap['database.sql.full'] ) ? s266_sql_summary( $snap['database.sql.full'] ) : array();
		$tables_csv = isset( $snap['tables.csv'] ) ? array_values( array_filter( array_map( 'str_getcsv', array_filter( explode( "\n", trim( $snap['tables.csv'] ) ) ) ) ) ) : array();
		$tables_flat = array();
		foreach ( $tables_csv as $row ) {
			if ( isset( $row[0] ) && '' !== $row[0] ) {
				$tables_flat[] = $row[0];
			}
		}

		$pkg = isset( $snap['package.json'] ) ? json_decode( $snap['package.json'], true ) : null;
		$backups_dir = AI1WM_BACKUPS_PATH;
		$wpress_files = glob( trailingslashit( $backups_dir ) . '*.wpress' ) ?: array();
		usort( $wpress_files, static function ( $a, $b ) { return filemtime( $b ) <=> filemtime( $a ); } );
		$archive_path = $wpress_files ? $wpress_files[0] : null;

		return array(
			'pipeline'         => $res,
			'tables_csv'       => $tables_flat,
			'sql_summary'      => $sql_info,
			'package_keys'     => is_array( $pkg ) ? array_keys( $pkg ) : null,
			'package_blog_id'  => is_array( $pkg ) && isset( $pkg['BlogID'] ) ? $pkg['BlogID'] : null,
			'package_url'      => is_array( $pkg ) && isset( $pkg['Url'] ) ? $pkg['Url'] : null,
			'package_replace'  => is_array( $pkg ) && isset( $pkg['Replace'] ) ? $pkg['Replace'] : null,
			'archive_path'     => $archive_path,
			'archive_size'     => $archive_path ? filesize( $archive_path ) : null,
			'physical'         => s266_physical_summary(),
			'debug_log_added'  => s266_debug_delta( $dbg_off ),
		);
	}

	if ( 'import' === $action ) {
		$src_archive = (string) $body['archive_path'];
		$arch_name   = (string) ( $body['archive_name'] ?? 'import-test.wpress' );
		if ( ! is_file( $src_archive ) ) {
			return array( 'import_error_pre' => 'Source archive missing: ' . $src_archive );
		}
		$storage_id = ai1wm_storage_folder();
		$stor_dir = ai1wm_storage_path( array( 'storage' => $storage_id ) );
		if ( ! is_dir( $stor_dir ) ) {
			mkdir( $stor_dir, 0755, true );
		}
		copy( $src_archive, trailingslashit( $stor_dir ) . $arch_name );

		$params = array(
			'archive'        => $arch_name,
			'storage'        => $storage_id,
			'secret_key'     => get_option( AI1WM_SECRET_KEY ),
			'ai1wm_confirmed' => true,
			'options'        => array(),
			'priority'       => 10,
		);
		$res = s266_run_pipeline( 'ai1wm_import', $params, 3000 );

		$err_file = trailingslashit( AI1WM_STORAGE_PATH ) . 'error.log';
		$ai1wm_error_log = file_exists( $err_file ) ? substr( (string) file_get_contents( $err_file ), -8000 ) : null;

		return array(
			'pipeline'        => $res,
			'ai1wm_error_log' => $ai1wm_error_log,
			'physical'        => s266_physical_summary(),
			'debug_log_added' => s266_debug_delta( $dbg_off ),
		);
	}

	throw new RuntimeException( 'Unknown action: ' . $action );
}

header( 'Content-Type: application/json' );
try {
	$out = s266_dispatch( $action, $body );
} catch ( Throwable $e ) {
	http_response_code( 200 );
	$out = array( 'probe_exception' => $e->getMessage(), 'trace' => $e->getTraceAsString(), 'physical' => s266_physical_summary() );
}
$GLOBALS['s266_json_emitted'] = true;
echo json_encode( $out, JSON_UNESCAPED_SLASHES );
