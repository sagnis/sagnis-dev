<?php
/**
 * HTTP probe for #246 UpdraftPlus 1.26.17 Multisite restore verification on native MySQL/MariaDB.
 * Placed at each environment root as s246-probe.php.
 * Uses fresh mysqli connections in physical snapshots so post-restore $wpdb state cannot skew evidence.
 */

$token = getenv( 'S246_TOKEN' );
if ( ! $token || ! hash_equals( (string) $token, (string) ( $_GET['token'] ?? '' ) ) ) {
	http_response_code( 403 );
	header( 'Content-Type: application/json' );
	echo json_encode( array( 'error' => 'forbidden' ) );
	exit;
}

ob_start();
require __DIR__ . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/misc.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader-skins.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$GLOBALS['s246_json_emitted'] = false;
$GLOBALS['s246_result']       = null;
$GLOBALS['s246_dbg_off']      = file_exists( WP_CONTENT_DIR . '/debug.log' ) ? (int) filesize( WP_CONTENT_DIR . '/debug.log' ) : 0;

register_shutdown_function(
	static function () {
		if ( ! empty( $GLOBALS['s246_json_emitted'] ) ) {
			return;
		}
		while ( ob_get_level() > 0 ) {
			ob_end_clean();
		}
		if ( ! headers_sent() ) {
			header( 'Content-Type: application/json' );
		}
		$out = is_array( $GLOBALS['s246_result'] ) ? $GLOBALS['s246_result'] : array();
		$out['exited_before_json'] = true;
		$out['last_php_error']     = error_get_last();
		try { $out['physical_after'] = s246_mysqli_snapshot(); } catch ( Throwable $e ) { $out['snapshot_error'] = $e->getMessage(); }
		$out['debug_log_added'] = s246_debug_delta( $GLOBALS['s246_dbg_off'] );
		$out['updraft_log_tail'] = s246_ud_log_tail();
		echo json_encode( $out, JSON_UNESCAPED_SLASHES );
	}
);

function s246_mysqli_snapshot() {
	$m = mysqli_connect( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
	if ( ! $m ) {
		return array( 'connect_failed' => mysqli_connect_error() );
	}
	mysqli_set_charset( $m, 'utf8mb4' );
	$db = $m->real_escape_string( DB_NAME );
	$res = mysqli_query( $m, "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = '{$db}' ORDER BY TABLE_NAME" );
	$tables = array();
	while ( $r = mysqli_fetch_row( $res ) ) {
		$tables[] = $r[0];
	}
	$out = array( 'tables' => $tables, 'blogs_rows' => array(), 'options' => array(), 'posts' => array(), 'plugin_rows' => array(), 'capability_meta_keys' => array() );
	if ( in_array( 'wp_blogs', $tables, true ) ) {
		$r2 = mysqli_query( $m, 'SELECT blog_id, domain, path FROM wp_blogs ORDER BY blog_id ASC' );
		if ( $r2 ) {
			while ( $row = mysqli_fetch_assoc( $r2 ) ) {
				$out['blogs_rows'][] = $row;
			}
		}
	}
	foreach ( $tables as $t ) {
		if ( preg_match( '/^wp_(\d+_)?options$/', $t ) ) {
			$q = mysqli_query( $m, "SELECT option_name, option_value FROM `{$t}` WHERE option_name IN ('blogname','home','siteurl','ud_test_urls')" );
			$vals = array();
			if ( $q ) {
				while ( $row = mysqli_fetch_assoc( $q ) ) {
					if ( 'ud_test_urls' === $row['option_name'] ) {
						$vals[ $row['option_name'] ] = maybe_unserialize( $row['option_value'] );
					} else {
						$vals[ $row['option_name'] ] = $row['option_value'];
					}
				}
			}
			$out['options'][ $t ] = $vals;
		} elseif ( preg_match( '/^wp_(\d+_)?posts$/', $t ) ) {
			$q = mysqli_query( $m, "SELECT post_title, post_content FROM `{$t}` WHERE post_title LIKE 'UD_SITE%' ORDER BY ID ASC" );
			$rows = array();
			if ( $q ) {
				while ( $row = mysqli_fetch_assoc( $q ) ) {
					$rows[] = $row;
				}
			}
			$out['posts'][ $t ] = $rows;
		} elseif ( false !== strpos( $t, 'ud_plugin_table' ) ) {
			$q = mysqli_query( $m, "SELECT marker FROM `{$t}` ORDER BY id ASC" );
			$markers = array();
			if ( $q ) {
				while ( $row = mysqli_fetch_row( $q ) ) {
					$markers[] = (string) $row[0];
				}
			}
			$out['plugin_rows'][ $t ] = $markers;
		}
	}
	$q = mysqli_query( $m, "SELECT DISTINCT meta_key FROM wp_usermeta WHERE meta_key LIKE '%capabilities' ORDER BY meta_key" );
	if ( $q ) {
		while ( $row = mysqli_fetch_row( $q ) ) {
			$out['capability_meta_keys'][] = $row[0];
		}
	}
	mysqli_close( $m );
	return $out;
}

function s246_debug_delta( $offset ) {
	$path = WP_CONTENT_DIR . '/debug.log';
	if ( ! file_exists( $path ) ) {
		return '';
	}
	$size = (int) filesize( $path );
	if ( $size <= $offset ) {
		return '';
	}
	$fh = fopen( $path, 'rb' );
	fseek( $fh, $offset );
	$data = fread( $fh, min( 400000, $size - $offset ) );
	fclose( $fh );
	return (string) $data;
}

function s246_ud_log_tail() {
	global $updraftplus;
	if ( ! is_object( $updraftplus ) || ! method_exists( $updraftplus, 'backups_dir_location' ) ) {
		return '';
	}
	$dir = $updraftplus->backups_dir_location();
	$files = glob( trailingslashit( $dir ) . 'log.*.txt' ) ?: array();
	if ( ! $files ) {
		return '';
	}
	usort( $files, static function ( $a, $b ) { return filemtime( $b ) <=> filemtime( $a ); } );
	$txt = (string) file_get_contents( $files[0] );
	return substr( $txt, -30000 );
}

function s246_dispatch( $action, $body ) {
	global $wpdb, $wp_version, $updraftplus;
	$dbg_off = file_exists( WP_CONTENT_DIR . '/debug.log' ) ? (int) filesize( WP_CONTENT_DIR . '/debug.log' ) : 0;

	if ( 'activate' === $action ) {
		$act = activate_plugin( 'updraftplus/updraftplus.php', '', true );
		return array( 'activate_error' => is_wp_error( $act ) ? $act->get_error_message() : null, 'debug_log_added' => s246_debug_delta( $dbg_off ) );
	}

	if ( 'source_backup' === $action ) {
		$act = true;
		$domain = (string) $body['domain'];
		$id2 = domain_exists( $domain, '/udsub/', 1 );
		if ( ! $id2 ) {
			$id2 = wpmu_create_blog( $domain, '/udsub/', 'UD Subsite Two', 1, array( 'public' => 1 ), 1 );
		}
		foreach ( array( 1, (int) $id2 ) as $bid ) {
			switch_to_blog( $bid );
			$label = 1 === $bid ? 'One' : 'Two';
			update_option( 'blogname', 'UD Site ' . $label, true );
			update_option( 'ud_test_urls', array( 'url' => home_url(), 'media' => site_url( '/wp-content/uploads/2026/12/ud-photo.jpg' ), 'nested' => array( 's' => site_url( '/sub-path/' ) ) ), false );
			wp_insert_post(
				array(
					'post_title'   => 'UD_SITE' . $bid . '_POST',
					'post_content' => 'Content site ' . $bid . ' home ' . home_url() . ' media ' . site_url( '/wp-content/uploads/2026/12/ud-photo.jpg' ),
					'post_status'  => 'publish',
					'post_author'  => 1,
					'post_type'    => 'post',
				)
			);
			$tbl = $wpdb->get_blog_prefix( $bid ) . 'ud_plugin_table';
			$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$tbl}` (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, marker VARCHAR(100) NOT NULL)" );
			$wpdb->insert( $tbl, array( 'marker' => 1 === $bid ? 'ud-row-one' : 'ud-row-two' ) );
			restore_current_blog();
		}
		$uid = email_exists( 'ud-editor@example.test' );
		if ( ! $uid ) {
			$uid = wpmu_create_user( 'udeditor', wp_generate_password( 12, false ), 'ud-editor@example.test' );
		}
		if ( (int) $id2 > 0 ) {
			add_user_to_blog( (int) $id2, (int) $uid, 'editor' );
		}

		UpdraftPlus_Options::update_updraft_option( 'updraft_service', array() );
		$boot_err = null;
		$boot_ret = null;
		$bnonce   = '';
		$jobstatus_final = '';
		$resumptions_run = array();
		$GLOBALS['s246_result'] = array( 'stage_at_exit' => 'before_boot' );
		try {
			if ( ! is_object( $updraftplus ) ) {
				throw new RuntimeException( 'Global $updraftplus object not available' );
			}
			// Non-boolean '1' skips UpdraftPlus's scheduled boolean schedule-combining branch.
			$boot_ret = $updraftplus->boot_backup( false, '1', false, false, false );
			$bnonce = (string) $updraftplus->nonce;
			$resumptions_run[] = 0;
			$jobstatus_final = (string) $updraftplus->jobdata_get( 'jobstatus' );
			for ( $r = 1; $r <= 20 && '' !== $jobstatus_final && 'finished' !== $jobstatus_final; ++$r ) {
				wp_clear_scheduled_hook( 'updraft_backup_resume' );
				$updraftplus->backup_resume( $r, $bnonce );
				$resumptions_run[] = $r;
				$jobstatus_final = (string) $updraftplus->jobdata_get( 'jobstatus' );
			}
			wp_clear_scheduled_hook( 'updraft_backup_resume' );
		} catch ( Throwable $e ) {
			$boot_err = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
		}

		// Read history uncached via fresh mysqli (wp_sitemeta on Multisite).
		$hist_raw = '';
		$m_hist = mysqli_connect( DB_HOST, DB_USER, DB_PASSWORD, DB_NAME );
		if ( $m_hist ) {
			$q_h = mysqli_query( $m_hist, "SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = 1 AND meta_key = 'updraft_backup_history' ORDER BY meta_id DESC LIMIT 1" );
			if ( $q_h && ( $row_h = mysqli_fetch_row( $q_h ) ) ) {
				$hist_raw = (string) $row_h[0];
			}
			mysqli_close( $m_hist );
		}
		$hist_site = $hist_raw ? maybe_unserialize( $hist_raw ) : array();
		$hist_ud   = UpdraftPlus_Options::get_updraft_option( 'updraft_backup_history', array() );
		$hist      = is_array( $hist_site ) && ! empty( $hist_site ) ? $hist_site : ( is_array( $hist_ud ) ? $hist_ud : array() );
		ksort( $hist );
		$hkeys = array_keys( $hist );
		$latest_ts = $hist ? (string) end( $hkeys ) : null;
		$set = $latest_ts ? $hist[ $latest_ts ] : null;

		// Match backup set by current backup nonce too, if history has multiple.
		if ( $bnonce ) {
			foreach ( $hist as $ts => $candidate ) {
				if ( isset( $candidate['nonce'] ) && $candidate['nonce'] === $bnonce ) {
					$set = $candidate;
					$latest_ts = (string) $ts;
					break;
				}
			}
		}

		$dir = is_object( $updraftplus ) ? $updraftplus->backups_dir_location() : '';
		$all_files = array();
		if ( $dir && is_dir( $dir ) ) {
			foreach ( scandir( $dir ) as $fn ) {
				if ( in_array( $fn, array( '.', '..' ), true ) || strpos( $fn, '.' ) === 0 || preg_match( '/^(log\.|index\.|\.htaccess|web\.config|robots\.)/', $fn ) ) {
					continue;
				}
				$fp = $dir . '/' . $fn;
				if ( is_file( $fp ) ) {
					$all_files[] = array( 'name' => $fn, 'path' => $fp, 'size' => filesize( $fp ), 'mtime' => filemtime( $fp ) );
				}
			}
		}
		// Select DB archive files from set['db'] filenames if listed, else all non-zip archive files matching nonce.
		$db_files = array();
		$set_db_names = array();
		if ( $set && isset( $set['db'] ) && is_array( $set['db'] ) ) {
			foreach ( $set['db'] as $fn ) {
				if ( is_string( $fn ) ) $set_db_names[] = $fn;
			}
		}
		foreach ( $all_files as $af ) {
			if ( $set_db_names && in_array( $af['name'], $set_db_names, true ) ) {
				$db_files[] = array( 'name' => $af['name'], 'path' => $af['path'], 'exists' => true, 'size' => $af['size'] );
			} elseif ( ! $set_db_names && $bnonce && strpos( $af['name'], $bnonce ) !== false && ! preg_match( '/\.zip$/', $af['name'] ) ) {
				$db_files[] = array( 'name' => $af['name'], 'path' => $af['path'], 'exists' => true, 'size' => $af['size'] );
			}
		}
		return array(
			'activate_error'  => is_wp_error( $act ) ? $act->get_error_message() : null,
			'boot_ret'        => $boot_ret,
			'boot_error'      => $boot_err,
			'bnonce'          => $bnonce,
			'jobstatus_final' => $jobstatus_final,
			'resumptions_run' => $resumptions_run,
			'backup_dir_all_files' => $all_files,
			'ud_errors_count' => is_object( $updraftplus ) && method_exists( $updraftplus, 'error_count' ) ? $updraftplus->error_count() : null,
			'ud_global'       => is_object( $updraftplus ) ? get_class( $updraftplus ) : null,
			'backup_set'      => $set,
			'latest_ts'       => $latest_ts,
			'db_files'        => $db_files,
			'backups_dir'     => $dir,
			'site2_id'        => (int) $id2,
			'versions'        => array(
				'sagnis' => defined( 'SAGNIS_VERSION' ) ? SAGNIS_VERSION : null,
				'wp'     => $wp_version,
				'php'    => PHP_VERSION,
				'db'     => $wpdb->get_var( 'SELECT VERSION()' ),
				'updraft' => defined( 'UPDRAFTPLUS_VERSION' ) ? UPDRAFTPLUS_VERSION : null,
			),
			'prefixes'        => array(
				'expected_p1' => $wpdb->get_blog_prefix( 1 ),
				'expected_p2' => $wpdb->get_blog_prefix( (int) $id2 ),
				'raw_p2'      => $wpdb->base_prefix . '2_',
				'base_prefix' => $wpdb->base_prefix,
			),
			'physical_before' => s246_mysqli_snapshot(),
			'debug_log_added' => s246_debug_delta( $dbg_off ),
		);
	}

	if ( 'restore' === $action ) {
		$set = isset( $body['backup_set'] ) && is_array( $body['backup_set'] ) ? $body['backup_set'] : array();
		// Ensure files array lists basenames (backup_set['db'] contains filenames or indexed basenames).
		$dst_dir = $updraftplus->backups_dir_location();
		if ( ! is_dir( $dst_dir ) ) {
			mkdir( $dst_dir, 0755, true );
		}
		$copied = array();
		if ( isset( $body['db_files'] ) && is_array( $body['db_files'] ) ) {
			foreach ( $body['db_files'] as $f ) {
				if ( ! empty( $f['exists'] ) ) {
					$target = trailingslashit( $dst_dir ) . basename( $f['name'] );
					copy( $f['path'], $target );
					$copied[] = array( 'name' => basename( $target ), 'size' => file_exists( $target ) ? filesize( $target ) : 0 );
				}
			}
		}
		// Set fresh nonce for restore logging/jobdata.
		$updraftplus->nonce = substr( md5( uniqid( 'udrestore', true ) ), 0, 12 );
		$updraftplus->log( 'Starting #246 test restore' );

		$restore_options = array(
			'updraft_restorer_replacesiteurl' => 1,
			'include_unspecified_tables'      => 1,
		);
		if ( ! empty( $body['select_site_id'] ) ) {
			$restore_options['updraft_restore_ms_whichsites'] = (int) $body['select_site_id'];
		}
		if ( isset( $body['extra_options'] ) && is_array( $body['extra_options'] ) ) {
			$restore_options = array_merge( $restore_options, $body['extra_options'] );
		}

		$before_snap = s246_mysqli_snapshot();
		$ret         = null;
		$ret_wp_error = null;
		$restore_exc = null;
		try {
			if ( ! class_exists( 'Updraft_Restorer' ) ) {
				updraft_try_include_file( 'restorer.php', 'include_once' );
			}
			$skin = class_exists( 'WP_Upgrader_Skin' ) ? new WP_Upgrader_Skin() : null;
			$restorer = new Updraft_Restorer( $skin, $set, false, $restore_options );
			$GLOBALS['updraft_restorer'] = $restorer;
			$ret = $restorer->perform_restore( array( 'db' => 'db' ), $restore_options );
		} catch ( Throwable $e ) {
			$restore_exc = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'line' => $e->getLine(), 'file' => basename( $e->getFile() ) );
		}

		$result = array(
			'copied_files'    => $copied,
			'restore_options' => $restore_options,
			'restore_ret'     => is_bool( $ret ) ? $ret : ( is_wp_error( $ret ) ? 'WP_Error: ' . $ret->get_error_message() : ( is_string( $ret ) ? $ret : gettype( $ret ) ) ),
			'restore_exception' => $restore_exc,
			'physical_before' => $before_snap,
			'physical_after'  => s246_mysqli_snapshot(),
			'debug_log_added' => s246_debug_delta( $dbg_off ),
			'updraft_log_tail' => s246_ud_log_tail(),
			'restor_log_full' => ( isset( $updraftplus->logfile_name ) && file_exists( $updraftplus->logfile_name ) ) ? (string) file_get_contents( $updraftplus->logfile_name ) : null,
			'restor_state'    => isset( $restorer ) && is_object( $restorer ) ? ( function() { return array( 'been_restored' => $this->been_restored, 'final_import_table_prefix' => $this->final_import_table_prefix, 'import_table_prefix' => $this->import_table_prefix, 'skin' => is_object( $this->skin ) ? get_class( $this->skin ) : gettype( $this->skin ) ); } )->call( $restorer ) : null,
		);
		$GLOBALS['s246_result'] = $result;
		return $result;
	}

	throw new RuntimeException( 'Unknown action: ' . $action );
}

$raw = file_get_contents( 'php://input' );
$body = $raw ? json_decode( $raw, true ) : array();
if ( ! is_array( $body ) ) {
	$body = array();
}

header( 'Content-Type: application/json' );
try {
	$out = s246_dispatch( (string) ( $body['action'] ?? '' ), $body );
} catch ( Throwable $e ) {
	$out = array( 'probe_exception' => $e->getMessage(), 'trace' => $e->getTraceAsString(), 'physical_after' => s246_mysqli_snapshot() );
}
$GLOBALS['s246_result']       = $out;
while ( ob_get_level() > 0 ) {
	ob_end_clean();
}
$GLOBALS['s246_json_emitted'] = true;
echo json_encode( $out, JSON_UNESCAPED_SLASHES );
