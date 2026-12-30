<?php
/**
 * Standalone child-process runner for one UpdraftPlus restore in Sagnis #246.
 * Invoked by Node with env vars: S246_WPDIR, S246_PAYLOAD, S246_RESULT_OUT, S246_DOMAIN.
 * Writes JSON result file (bypasses output buffers); Node also snapshots DB via mysqli independently.
 */

if ( ! defined( 'ABSPATH' ) ) {
	$domain = getenv( 'S246_DOMAIN' );
	$_SERVER['HTTP_HOST']   = $domain;
	$_SERVER['SERVER_NAME'] = preg_replace( '/:.*$/', '', $domain );
	$_SERVER['REQUEST_URI'] = '/';
	$_SERVER['SERVER_PORT'] = (string) ( (int) parse_url( 'http://' . $domain, PHP_URL_PORT ) ?: 80 );
	$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
}

$GLOBALS['s246_done_written'] = false;
$GLOBALS['s246_out_file']     = getenv( 'S246_RESULT_OUT' );
$GLOBALS['s246_extra_state']  = array();

function s246_write_result_file( $data ) {
	if ( ! $GLOBALS['s246_out_file'] ) {
		return;
	}
	file_put_contents( $GLOBALS['s246_out_file'], json_encode( $data, JSON_UNESCAPED_SLASHES ) );
}

register_shutdown_function(
	static function () {
		$log_name = null;
		$log_text = null;
		global $updraftplus;
		if ( isset( $updraftplus ) && is_object( $updraftplus ) && ! empty( $updraftplus->logfile_name ) && file_exists( $updraftplus->logfile_name ) ) {
			$log_name = basename( $updraftplus->logfile_name );
			$log_text = (string) file_get_contents( $updraftplus->logfile_name );
		}
		if ( empty( $GLOBALS['s246_done_written'] ) ) {
			s246_write_result_file(
				array_merge(
					array(
						'exited_without_normal_return' => true,
						'last_php_error'               => error_get_last(),
						'updraft_log_name'             => $log_name,
						'updraft_log_content'          => $log_text,
					),
					$GLOBALS['s246_extra_state']
				)
			);
		} else {
			// Merge log content into already-written normal result.
			$raw = @file_get_contents( $GLOBALS['s246_out_file'] );
			$j   = $raw ? json_decode( $raw, true ) : null;
			if ( is_array( $j ) ) {
				$j['updraft_log_name']    = $log_name;
				$j['updraft_log_content'] = $log_text;
				s246_write_result_file( $j );
			}
		}
	}
);

require rtrim( getenv( 'S246_WPDIR' ), '/' ) . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader-skins.php';

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

try {
	global $updraftplus, $updraftplus_restorer, $wpdb;
	$payload = json_decode( (string) file_get_contents( getenv( 'S246_PAYLOAD' ) ), true );
	$set     = isset( $payload['backup_set'] ) ? $payload['backup_set'] : array();

	$dst_dir = $updraftplus->backups_dir_location();
	if ( ! is_dir( $dst_dir ) ) {
		mkdir( $dst_dir, 0755, true );
	}
	$copied = array();
	foreach ( (array) $payload['db_files'] as $f ) {
		if ( ! empty( $f['exists'] ) ) {
			$target = trailingslashit( $dst_dir ) . basename( $f['name'] );
			copy( $f['path'], $target );
			$copied[] = array( 'name' => basename( $target ), 'size' => file_exists( $target ) ? filesize( $target ) : 0 );
		}
	}

	$updraftplus->nonce = substr( md5( uniqid( 'udr', true ) ), 0, 12 );
	$restore_options   = array(
		'updraft_restorer_replacesiteurl' => 1,
		'include_unspecified_tables'      => 1,
	);
	if ( ! empty( $payload['select_site_id'] ) ) {
		$restore_options['updraft_restore_ms_whichsites'] = (int) $payload['select_site_id'];
	}
	if ( isset( $payload['extra_options'] ) && is_array( $payload['extra_options'] ) ) {
		$restore_options = array_merge( $restore_options, $payload['extra_options'] );
	}

	if ( ! class_exists( 'Updraft_Restorer' ) ) {
		updraft_try_include_file( 'restorer.php', 'include_once' );
	}
	// Exact match to admin.php restore_backup() (line ~6203): global $updraftplus_restorer is read by migrator-lite.php.
	$updraftplus_restorer = new Updraft_Restorer( new Updraft_Restorer_Skin(), $set, false, $restore_options );
	$restorer = $updraftplus_restorer;

	$GLOBALS['s246_extra_state'] = array( 'copied_files' => $copied, 'restore_options' => $restore_options, 'stage' => 'before_perform_restore' );

	$ret = $restorer->perform_restore( array( 'db' => 'db' ), $restore_options );

	$ret_val = is_bool( $ret ) ? $ret : ( is_wp_error( $ret ) ? 'WP_Error: ' . $ret->get_error_message() : ( is_string( $ret ) ? $ret : gettype( $ret ) ) );
	$state   = ( function() { return array( 'been_restored' => $this->been_restored, 'final_import_table_prefix' => $this->final_import_table_prefix, 'import_table_prefix' => $this->import_table_prefix ); } )->call( $restorer );

	$out = array(
		'exited_without_normal_return' => false,
		'restore_ret'                  => $ret_val,
		'restore_error'                => $restore_exc ?? null,
		'restorer_state'               => $state,
		'copied_files'                 => $copied,
		'restore_options'              => $restore_options,
	);
	$GLOBALS['s246_done_written'] = true;
	s246_write_result_file( $out );
} catch ( Throwable $e ) {
	$out = array(
		'exited_without_normal_return' => false,
		'restore_ret'                  => null,
		'restore_error'                => array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() ),
		'extra_state'                  => $GLOBALS['s246_extra_state'],
	);
	$GLOBALS['s246_done_written'] = true;
	s246_write_result_file( $out );
}
