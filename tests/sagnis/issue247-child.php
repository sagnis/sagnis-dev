<?php
/**
 * Isolated child runner for WPvivid backup/restore/staging calls that may die()/exit().
 * Env: S247_WPDIR, S247_PAYLOAD_FILE, S247_RESULT_FILE, S247_TOKEN_FILE.
 * Writes JSON result file on shutdown even if plugin calls die()/exit().
 */

$domain = getenv( 'S247_HTTP_HOST' ) ?: 'localhost';
$_SERVER['HTTP_HOST']   = $domain;
$_SERVER['SERVER_NAME'] = $domain;
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['SERVER_PORT'] = '80';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$GLOBALS['s247_state']      = array( 'stage' => 'bootstrap_start' );
$GLOBALS['s247_result_out'] = getenv( 'S247_RESULT_FILE' );

function s247_flush_state() {
	$out = $GLOBALS['s247_state'];
	$out['last_php_error'] = error_get_last();
	$out['memory_peak_mb'] = round( memory_get_peak_usage( true ) / 1048576, 1 );
	// Also snapshot task option states directly via get_option if available.
	if ( function_exists( 'get_option' ) ) {
		$rt = get_option( 'wpvivid_restore_task', null );
		if ( is_array( $rt ) ) {
			$subs = array();
			if ( isset( $rt['sub_tasks'] ) && is_array( $rt['sub_tasks'] ) ) {
				foreach ( $rt['sub_tasks'] as $k => $st ) {
					$subs[ $k ] = array( 'type' => isset( $st['type'] ) ? $st['type'] : null, 'finished' => isset( $st['finished'] ) ? $st['finished'] : null );
				}
			}
			$out['restore_task_snapshot'] = array(
				'status' => isset( $rt['status'] ) ? $rt['status'] : null,
				'error'  => isset( $rt['error'] ) ? $rt['error'] : null,
				'backup_id' => isset( $rt['backup_id'] ) ? $rt['backup_id'] : null,
				'sub_tasks' => $subs,
			);
		}
	}
	@file_put_contents( $GLOBALS['s247_result_out'], json_encode( $out, JSON_UNESCAPED_SLASHES ) );
}

register_shutdown_function( 's247_flush_state' );

if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}
require rtrim( getenv( 'S247_WPDIR' ), '/' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/theme.php';

$payload = json_decode( (string) file_get_contents( getenv( 'S247_PAYLOAD_FILE' ) ), true );
$action  = isset( $payload['action'] ) ? $payload['action'] : '';
$token_file = (string) getenv( 'S247_TOKEN_FILE' );

try {
	$GLOBALS['s247_state']['stage'] = 'dispatch_' . $action;
	wp_set_current_user( 1 );
	$_REQUEST['nonce'] = wp_create_nonce( 'wpvivid_ajax' );

	if ( 'backup' === $action ) {
		$opts = array(
			'backup_files' => isset( $payload['backup_files'] ) ? $payload['backup_files'] : 'files+db',
			'local'        => '1',
			'type'         => 'manual',
		);
		if ( ! empty( $payload['site_id'] ) ) {
			$opts['site_id'] = (int) $payload['site_id'];
		}
		$b2  = new WPvivid_Backup_2();
		$pre = $b2->pre_new_backup( $opts );
		$GLOBALS['s247_state']['pre_result'] = is_array( $pre ) ? array_intersect_key( $pre, array_flip( array( 'result', 'error' ) ) ) : $pre;
		$task_id = is_array( $pre ) && isset( $pre['task_id'] ) ? $pre['task_id'] : '';
		if ( ! $task_id ) {
			$GLOBALS['s247_state']['backup_error'] = 'No task_id from pre_new_backup';
		} else {
			$b2->current_task_id = $task_id;
			$b2->task = new WPvivid_Backup_Task_2( $task_id );
			$ret = $b2->backup();
			$GLOBALS['s247_state']['backup_ret'] = $ret;
			if ( is_array( $ret ) && $ret['result'] === 'success' ) {
				$b2->handle_backup_succeed( $task_id );
				$b2->update_backup_task_status( $task_id, false, 'completed' );
			} else {
				$b2->update_backup_task_status( $task_id, false, 'error', false, false, isset( $ret['error'] ) ? (string) $ret['error'] : 'unknown' );
			}
			$GLOBALS['s247_state']['task_id'] = $task_id;
			$item = WPvivid_Backuplist::get_backup_by_id( $task_id );
			$GLOBALS['s247_state']['task_options_dir'] = $b2->task->task['options']['dir'];
			$GLOBALS['s247_state']['task_options_backup_dir'] = $b2->task->task['options']['backup_dir'];
			$GLOBALS['s247_state']['backup_item'] = is_array( $item ) ? $item : null;
		}
	} elseif ( 'restore' === $action ) {
		$r2 = new WPvivid_Restore_2();
		$existing = get_option( 'wpvivid_restore_task', array() );
		$reuse    = ! empty( $payload['resume'] ) && is_array( $existing ) && ! empty( $existing['backup_id'] ) && file_exists( $token_file );

		if ( ! $reuse ) {
			$ro = isset( $payload['restore_options'] ) ? $payload['restore_options'] : array( 'databases' => array() );
			$ro['restore_detail_options'] = $r2->get_default_restore_options( array() );
			$init = $r2->create_restore_task( $payload['backup_id'], $ro, 0 );
			$GLOBALS['s247_state']['init_ret_summary'] = is_array( $init ) ? array(
				'result' => isset( $init['result'] ) ? $init['result'] : null,
				'error'  => isset( $init['error'] ) ? $init['error'] : null,
				'has_token' => ! empty( $init['restore_token'] ),
				'keys'   => array_keys( $init ),
			) : $init;
			if ( is_array( $init ) && ! empty( $init['restore_token'] ) ) {
				file_put_contents( $token_file, (string) $init['restore_token'] );
			}
		}

		if ( ! empty( $payload['only_init'] ) ) {
			$GLOBALS['s247_state']['done'] = true;
		} else {
			$_POST['restore_token'] = file_exists( $token_file ) ? (string) file_get_contents( $token_file ) : '';
			$_REQUEST['nonce'] = wp_create_nonce( 'wpvivid_ajax' );
			$not_success_streak = 0;
			$last_ret = null;
			for ( $i = 0; $i < 300; ++$i ) {
				$rt = get_option( 'wpvivid_restore_task', array() );
				$st = isset( $rt['status'] ) ? $rt['status'] : '';
				if ( $st === 'error' ) {
					break;
				}
				$task_done = method_exists( $r2, 'check_task_finished' ) ? $r2->check_task_finished() : false;
				if ( $task_done ) {
					break;
				}
				$last_ret = $r2->_do_restore();
				if ( is_array( $last_ret ) && isset( $last_ret['result'] ) && $last_ret['result'] !== 'success' ) {
					$not_success_streak++;
				} else {
					$not_success_streak = 0;
				}
				if ( $not_success_streak >= 5 ) {
					$GLOBALS['s247_state']['restore_stalled'] = array( 'iteration' => $i, 'last_ret' => $last_ret );
					break;
				}
			}
			$GLOBALS['s247_state']['last_do_restore_ret'] = $last_ret;

			$rt_final = get_option( 'wpvivid_restore_task', array() );
			$all_fin = method_exists( $r2, 'check_task_finished' ) ? (bool) $r2->check_task_finished() : false;
			if ( ! $all_fin && ! empty( $rt_final['sub_tasks'] ) ) {
				$all_fin = true;
				foreach ( $rt_final['sub_tasks'] as $sub ) {
					if ( empty( $sub['finished'] ) ) {
						$all_fin = false;
					}
				}
			}
			$GLOBALS['s247_state']['all_subtasks_finished_before_finish'] = $all_fin;

			if ( $all_fin && ! empty( $payload['finish'] ) && (( isset( $rt_final['status'] ) ? $rt_final['status'] : '' ) !== 'error') ) {
				$_POST['restore_token'] = file_exists( $token_file ) ? (string) file_get_contents( $token_file ) : '';
				$_REQUEST['nonce'] = wp_create_nonce( 'wpvivid_ajax' );
				// finish_restore() echoes and may exit; run inside output buffer and rely on shutdown write.
				$GLOBALS['s247_state']['calling_finish_restore'] = true;
				try {
					$r2->finish_restore();
					$GLOBALS['s247_state']['finish_returned_normally'] = true;
				} catch ( Throwable $fe ) {
					$GLOBALS['s247_state']['finish_exception'] = array( 'class' => get_class( $fe ), 'message' => $fe->getMessage() );
				}
			}
		}
	} elseif ( 'register_backup' === $action ) {
		$item = $payload['backup_item'];
		$bid  = (string) ( $payload['backup_id'] ?? '' );
		$list = WPvivid_Setting::get_option( 'wpvivid_backup_list' );
		if ( ! is_array( $list ) ) {
			$list = array();
		}
		$found = false;
		$list[ $bid ] = $item;
		WPvivid_Setting::update_option( 'wpvivid_backup_list', $list );
		$check = WPvivid_Backuplist::get_backup_by_id( $bid );
		$GLOBALS['s247_state']['registered_backup_id'] = $bid;
		$GLOBALS['s247_state']['registered_lookup_ok'] = ( $check !== false );
		$backup_rel_dir = isset( $payload['backup_rel_dir'] ) ? $payload['backup_rel_dir'] : '';
		$GLOBALS['s247_state']['dest_backup_dir_abs'] = rtrim( WP_CONTENT_DIR, '/' ) . '/' . ltrim( $backup_rel_dir, '/' );
	} elseif ( 'staging' === $action ) {
		$dir = isset( $payload['path'] ) ? $payload['path'] : 'wpv-stg';
		$prefix = isset( $payload['table_prefix'] ) ? $payload['table_prefix'] : 'wpvstg_';
		$_POST['path'] = $dir;
		$_POST['root_dir'] = '0';
		$_POST['table_prefix'] = $prefix;
		$_POST['custom_dir'] = wp_json_encode(
			array(
				'database_check' => '1',
				'database_list'  => array(),
				'themes_check'   => '1',
				'themes_list'    => array(),
				'plugins_check'  => '1',
				'plugins_list'   => array(),
				'uploads_check'  => '1',
				'uploads_list'   => array(),
				'content_check'  => '1',
				'content_list'   => array(),
				'core_check'     => '1',
				'additional_file_check' => '0',
			)
		);
		$_POST['additional_db'] = wp_json_encode( array( 'additional_database_check' => '0' ) );

		if ( ! class_exists( 'WPvivid_Staging_Free' ) ) {
			require_once WPVIVID_PLUGIN_DIR . '/includes/staging/class-wpvivid-staging.php';
		}
		global $wpvivid_plugin;
		$st = ( is_object( $wpvivid_plugin ) && isset( $wpvivid_plugin->staging ) && is_object( $wpvivid_plugin->staging ) ) ? $wpvivid_plugin->staging : new WPvivid_Staging_Free();

		if ( empty( $payload['resume'] ) ) {
			$create = $st->create_staging_task();
			$GLOBALS['s247_state']['create_result'] = $create;
			$task_id = is_array( $create ) && isset( $create['task_id'] ) ? $create['task_id'] : get_option( 'wpvivid_current_running_staging_task', '' );
		} else {
			$task_id = get_option( 'wpvivid_current_running_staging_task', '' );
		}
		$GLOBALS['s247_state']['staging_task_id'] = $task_id;

		$slices = 0;
		$last_slice = null;
		for ( $i = 0; $i < 100; ++$i ) {
			$list = get_option( 'wpvivid_staging_task_list', array() );
			$st_str = ( $task_id && isset( $list[ $task_id ]['status']['str'] ) ) ? $list[ $task_id ]['status']['str'] : 'missing';
			if ( in_array( $st_str, array( 'completed', 'error' ), true ) ) {
				break;
			}
			$slices++;
			$last_slice = $st->run_staging_task( $task_id );
			$list2 = get_option( 'wpvivid_staging_task_list', array() );
			$st_str2 = ( $task_id && isset( $list2[ $task_id ]['status']['str'] ) ) ? $list2[ $task_id ]['status']['str'] : 'missing';
			if ( in_array( $st_str2, array( 'completed', 'error' ), true ) ) {
				break;
			}
			if ( is_array( $last_slice ) && isset( $last_slice['result'] ) && $last_slice['result'] !== 'success' ) {
				break;
			}
		}
		$GLOBALS['s247_state']['staging_slices_run'] = $slices;
		$GLOBALS['s247_state']['last_staging_slice_ret'] = $last_slice;
		$list_end = get_option( 'wpvivid_staging_task_list', array() );
		$rec = ( $task_id && isset( $list_end[ $task_id ] ) ) ? $list_end[ $task_id ] : null;
		$GLOBALS['s247_state']['staging_task_status_end'] = is_array( $rec ) && isset( $rec['status'] ) ? $rec['status'] : null;
	} else {
		throw new RuntimeException( 'Unknown child action ' . $action );
	}
	$GLOBALS['s247_state']['completed_without_exit'] = true;
} catch ( Throwable $e ) {
	$GLOBALS['s247_state']['caught_exception'] = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
}
