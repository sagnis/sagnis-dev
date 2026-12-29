<?php
/**
 * WP-CLI `eval-file` helper for #267 WP Migrate 2.7.12 free verification.
 * Run with: wp --path=<wpDir> --url=<base> eval-file issue267-wpmigrate-helper.php
 * Reads mode from getenv('WPM_MODE') and writes JSON to getenv('WPM_OUT').
 */

if ( ! defined( 'ABSPATH' ) ) {
	$wpm_dir = getenv( 'WPM_WPDIR' );
	if ( ! $wpm_dir ) {
		fwrite( STDERR, "WPM_WPDIR env required.\n" );
		exit( 2 );
	}
	$_SERVER['HTTP_HOST']      = 'localhost';
	$_SERVER['SERVER_NAME']    = 'localhost';
	$_SERVER['REQUEST_URI']    = '/';
	$_SERVER['SERVER_PORT']    = '80';
	$_SERVER['HTTPS']          = '';
	$_SERVER['REMOTE_ADDR']    = '127.0.0.1';
	require __DIR__ . '/issue267-wpcli-stubs.php';
	require rtrim( $wpm_dir, '/' ) . '/wp-load.php';
}

function s267_debug_delta( $offset ) {
	$path = trailingslashit( WP_CONTENT_DIR ) . 'debug.log';
	if ( ! file_exists( $path ) ) {
		return '';
	}
	$size = (int) filesize( $path );
	if ( $size <= $offset ) {
		return '';
	}
	$fh = fopen( $path, 'rb' );
	fseek( $fh, $offset );
	$out = fread( $fh, min( 500000, $size - $offset ) );
	fclose( $fh );
	return (string) $out;
}

function s267_table_list() {
	global $wpdb;
	$rows = $wpdb->get_col( "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME" );
	return array_values( array_map( 'strval', (array) $rows ) );
}

function s267_run_mode( $mode ) {
	global $wpdb, $wp_version;
	$dbg_path = trailingslashit( WP_CONTENT_DIR ) . 'debug.log';
	$dbg_off  = file_exists( $dbg_path ) ? (int) filesize( $dbg_path ) : 0;

	if ( 'activate' === $mode ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$res = activate_plugin( 'wp-migrate-db/wp-migrate-db.php', '', true );
		return array(
			'activate_error'   => is_wp_error( $res ) ? $res->get_error_message() : null,
			'active_sitewide'  => get_site_option( 'active_sitewide_plugins' ),
			'active_plugins'   => get_option( 'active_plugins' ),
			'blog_id'          => get_current_blog_id(),
			'is_multisite'     => is_multisite(),
		);
	}

	if ( 'seed' === $mode ) {
		$domain = (string) parse_url( home_url(), PHP_URL_HOST );
		$port   = (int) parse_url( home_url(), PHP_URL_PORT );
		if ( $port ) {
			$domain .= ':' . $port;
		}
		$id2 = domain_exists( $domain, '/wpmsub/', 1 );
		if ( ! $id2 ) {
			$id2 = wpmu_create_blog( $domain, '/wpmsub/', 'WPM Subsite Two', 1, array( 'public' => 1 ), 1 );
		}
		if ( is_wp_error( $id2 ) ) {
			return array( 'error' => 'wpmu_create_blog failed: ' . $id2->get_error_message() );
		}
		$ids   = array( 1, (int) $id2 );
		$facts = array();
		foreach ( $ids as $bid ) {
			switch_to_blog( $bid );
			update_option( 'blogname', 'WPM Site ' . $bid, true );
			update_option( 'wpm_serialized_urls', array( 'u' => home_url(), 'sub' => array( 'v' => site_url( '/a/b/' ) ) ), false );
			// Standard post via wp_insert_post.
			wp_insert_post(
				array(
					'post_title'   => 'WPM_SITE' . $bid . '_POST',
					'post_content' => 'Body for site ' . $bid . ' URL ' . home_url() . ' and path ' . home_url( '/a/b/' ),
					'post_status'  => 'publish',
					'post_author'  => 1,
					'post_type'    => 'post',
				)
			);
			// Distinct custom post type row per site directly in site's posts table (for post-type discovery test).
			$wpdb->insert(
				$wpdb->posts,
				array(
					'post_author'           => 1,
					'post_date'             => current_time( 'mysql' ),
					'post_date_gmt'         => current_time( 'mysql', 1 ),
					'post_content'          => 'CPT marker ' . $bid,
					'post_title'            => 'WPM_CPT_MARKER_' . $bid,
					'post_excerpt'          => '',
					'post_status'           => 'publish',
					'comment_status'        => 'closed',
					'ping_status'           => 'closed',
					'post_password'         => '',
					'post_name'             => 'wpm-cpt-marker-' . $bid,
					'to_ping'               => '',
					'pinged'                => '',
					'post_modified'         => current_time( 'mysql' ),
					'post_modified_gmt'     => current_time( 'mysql', 1 ),
					'post_content_filtered' => '',
					'post_parent'           => 0,
					'guid'                  => home_url( '/?p=900' . $bid ),
					'menu_order'            => 0,
					'post_type'             => 1 === $bid ? 'wpm_cpt_s1' : 'wpm_cpt_s2',
					'post_mime_type'        => '',
					'comment_count'         => 0,
				)
			);
			$tbl = $wpdb->get_blog_prefix( $bid ) . 'wpm_plugin_table';
			$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$tbl}` (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, marker VARCHAR(100) NOT NULL)" );
			$wpdb->query( "DELETE FROM `{$tbl}`" );
			$wpdb->insert( $tbl, array( 'marker' => 1 === $bid ? 'wpm-plugin-row-one' : 'wpm-plugin-row-two' ) );
			$facts[] = array(
				'blog_id'      => $bid,
				'prefix'       => $wpdb->get_blog_prefix( $bid ),
				'posts_table'  => $wpdb->posts,
				'opts_table'   => $wpdb->options,
				'home'         => home_url(),
				'siteurl'      => site_url(),
				'plugin_table' => $tbl,
			);
			restore_current_blog();
		}
		$uid = email_exists( 'wpm-editor@example.test' );
		if ( ! $uid ) {
			$uid = wpmu_create_user( 'wpmeditor', wp_generate_password( 12, false ), 'wpm-editor@example.test' );
		}
		add_user_to_blog( (int) $id2, (int) $uid, 'editor' );

		return array(
			'ok'               => true,
			'site2_id'         => (int) $id2,
			'editor_uid'       => (int) $uid,
			'wp_version'       => $wp_version,
			'php_version'      => PHP_VERSION,
			'sagnis_version'   => defined( 'SAGNIS_VERSION' ) ? SAGNIS_VERSION : null,
			'base_prefix'      => $wpdb->base_prefix,
			'site1_prefix'     => $wpdb->get_blog_prefix( 1 ),
			'site2_prefix'     => $wpdb->get_blog_prefix( (int) $id2 ),
			'sites'            => array_map( 'intval', get_sites( array( 'fields' => 'ids' ) ) ),
			'facts'            => $facts,
			'tables'           => s267_table_list(),
			'debug_log_added'  => s267_debug_delta( $dbg_off ),
		);
	}

	if ( 'post_types' === $mode ) {
		$dbgl_off = file_exists( $dbg_path ) ? (int) filesize( $dbg_path ) : 0;
		$pt_result = null;
		$pt_error  = null;
		$tables_prefix = null;
		try {
			if ( ! class_exists( 'DeliciousBrains\\WPMDB\\WPMDBDI' ) ) {
				$pt_error = array(
					'class' => 'WPMDB_Not_Loaded',
					'message' => wp_json_encode( array(
						'wpm_path_defined' => defined( 'WPMDB_PATH' ),
						'blog_id' => get_current_blog_id(),
						'active_plugins' => get_option( 'active_plugins' ),
						'sitewide' => get_site_option( 'active_sitewide_plugins' ),
					) ),
				);
			} else {
				$table_obj = \DeliciousBrains\WPMDB\WPMDBDI::getInstance()->get( \DeliciousBrains\WPMDB\Common\Sql\Table::class );
				$pt_result = $table_obj->get_post_types();
				$tables_prefix = $table_obj->get_tables( 'prefix' );
			}
		} catch ( Throwable $e ) {
			$pt_error = array( 'class' => get_class( $e ), 'message' => $e->getMessage() );
		}
		$dbgl = s267_debug_delta( $dbgl_off );
		$sql_errs = array();
		foreach ( explode( "\n", $dbgl ) as $line ) {
			if ( false !== stripos( $line, 'WordPress database error' ) ) {
				$sql_errs[] = substr( $line, 0, 300 );
			}
		}
		return array(
			'post_types'       => $pt_result,
			'post_types_error' => $pt_error,
			'tables_prefix'    => $tables_prefix,
			'base_prefix'      => $wpdb->base_prefix,
			'prefix'           => $wpdb->prefix,
			'sql_errors_in_get_post_types' => $sql_errs,
			'debug_log_added'  => s267_debug_delta( $dbg_off ),
		);
	}

	if ( 'migrate' === $mode ) {
		if ( ! function_exists( 'wpmdb_cli' ) ) {
			return array( 'migrate_error' => 'wpmdb_cli() not available (WP Migrate not loaded)', 'active_plugins' => get_option( 'active_plugins' ) );
		}
		$sub    = getenv( 'WPM_SUBMODE' ) ?: 'export';
		$outf   = (string) getenv( 'WPM_OUTFILE' );
		$find   = (string) getenv( 'WPM_FIND' );
		$rep    = (string) getenv( 'WPM_REPLACE' );
		$args   = array( $outf );
		$assoc  = array( 'action' => ( 'find_replace' === $sub ) ? 'find_replace' : 'savefile' );
		if ( 'find_replace' !== $sub ) {
			$assoc['export_dest'] = $outf;
		}
		if ( '' !== $find ) {
			$assoc['find'] = $find;
		}
		if ( '' !== $rep ) {
			$assoc['replace'] = $rep;
		}
		$m_error = null;
		$m_res   = null;
		try {
			$cli = wpmdb_cli();
			$profile = $cli->get_profile_data_from_args( $args, $assoc );
			if ( is_wp_error( $profile ) ) {
				$m_error = array( 'stage' => 'profile', 'message' => $profile->get_error_message() );
			} else {
				$m_res = $cli->cli_migration( $profile, $assoc );
				if ( is_wp_error( $m_res ) ) {
					$m_error = array( 'stage' => 'migration', 'message' => $m_res->get_error_message() );
				}
			}
		} catch ( Throwable $e ) {
			$m_error = array( 'stage' => 'exception', 'class' => get_class( $e ), 'message' => $e->getMessage() );
		}
		return array(
			'migrate_error'   => $m_error,
			'migrate_result'  => is_scalar( $m_res ) || is_array( $m_res ) ? $m_res : ( is_object( $m_res ) ? get_class( $m_res ) : null ),
			'cli_messages'    => isset( WP_CLI::$messages ) ? WP_CLI::$messages : array(),
			'outfile_exists'  => file_exists( $outf ),
			'debug_log_added' => s267_debug_delta( $dbg_off ),
		);
	}

	if ( 'check_inplace' === $mode ) {
		$out = array();
		$sites = get_sites( array( 'fields' => 'ids' ) );
		foreach ( $sites as $sid ) {
			switch_to_blog( (int) $sid );
			$out[] = array(
				'blog_id' => (int) get_current_blog_id(),
				'prefix'  => $wpdb->prefix,
				'home'    => get_option( 'home' ),
				'siteurl' => get_option( 'siteurl' ),
				'serialized' => get_option( 'wpm_serialized_urls' ),
			);
			restore_current_blog();
		}
		return array( 'options' => $out, 'tables' => s267_table_list() );
	}

	return array( 'error' => 'unknown mode ' . $mode );
}

try {
	$result = s267_run_mode( getenv( 'WPM_MODE' ) ?: 'unknown' );
} catch ( Throwable $e ) {
	$result = array( 'fatal_exception' => array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'trace' => $e->getTraceAsString() ) );
}
file_put_contents( getenv( 'WPM_OUT' ), json_encode( $result, JSON_UNESCAPED_SLASHES ) );
echo "WPM_HELPER_OK\n";
