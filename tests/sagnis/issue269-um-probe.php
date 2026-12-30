<?php
/**
 * WP-CLI eval-file probe for Ultimate Multisite 2.22.1 native checks (Sagnis #269).
 * Runs inside real WP-CLI bootstrap; env M269_ACTION, M269_JSON, M269_ADMIN_PASS.
 */

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$action = (string) getenv( 'M269_ACTION' );
$params = json_decode( (string) getenv( 'M269_JSON' ), true );
if ( ! is_array( $params ) ) {
	$params = array();
}
$admin_pass = (string) getenv( 'M269_ADMIN_PASS' );

if ( ! function_exists( 's269_json_safe' ) ) {
	function s269_json_safe( $v ) {
		if ( is_wp_error( $v ) ) {
			return array( '__wp_error' => true, 'code' => $v->get_error_code(), 'message' => $v->get_error_message() );
		}
		return $v;
	}
}

$out     = array( 'action' => $action );
$blog_in = get_current_blog_id();

try {
	global $wpdb;

	if ( 'seed_site' === $action ) {
		$bid = (int) $params['blog_id'];
		$tag = (string) $params['tag'];
		if ( 1 !== $bid ) {
			switch_to_blog( $bid );
		}
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_title = %s AND post_type = 'post'", 'UM269_' . $tag . '_POST' ) );
		if ( ! $existing ) {
			$up       = wp_upload_dir();
			$rel_file = '2026/12/um-photo-' . $tag . '.jpg';
			$fpath    = trailingslashit( $up['basedir'] ) . $rel_file;
			wp_mkdir_p( dirname( $fpath ) );
			file_put_contents( $fpath, "JPEGDATA-UM-{$tag}" );
			$media_url = trailingslashit( $up['baseurl'] ) . $rel_file;
			$post_id   = wp_insert_post(
				array(
					'post_title'   => 'UM269_' . $tag . '_POST',
					'post_content' => 'Ultimate multisite content ' . $tag . ' ' . home_url() . ' ' . $media_url,
					'post_status'  => 'publish',
					'post_author'  => 1,
					'post_type'    => 'post',
				)
			);
			$att_id = wp_insert_post(
				array(
					'post_title'     => 'UM269_MEDIA_' . $tag,
					'post_status'    => 'inherit',
					'post_type'      => 'attachment',
					'guid'           => $media_url,
					'post_parent'    => $post_id,
					'post_mime_type' => 'image/jpeg',
				)
			);
			update_post_meta( $att_id, '_wp_attached_file', $rel_file );
		}
		update_option( 'um_test_urls', array( 'url' => home_url(), 'media' => site_url( '/wp-content/uploads/2026/12/um.jpg' ), 'nested' => array( 's' => site_url( '/' ) ) ), false );
		$tbl = $wpdb->prefix . 'um_plugin_table';
		$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$tbl}` (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, marker VARCHAR(100) NOT NULL)" );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$tbl}` WHERE marker = %s", 'um-' . $tag . '-row' ) );
		$wpdb->insert( $tbl, array( 'marker' => 'um-' . $tag . '-row' ) );

		$login = 'umeditor' . $bid;
		$uid   = username_exists( $login );
		if ( ! $uid ) {
			$uid = wpmu_create_user( $login, wp_generate_password( 12, false ), $login . '@example.test' );
		}
		if ( $uid && ! is_wp_error( $uid ) ) {
			add_user_to_blog( $bid, (int) $uid, 'editor' );
			$u = new WP_User( (int) $uid );
			$u->set_role( 'editor' );
		}
		if ( 1 !== $bid ) {
			restore_current_blog();
		}
		$out['ok'] = true;
	} elseif ( 'inspect_sites' === $action ) {
		$sites = array();
		foreach ( (array) $params['blog_ids'] as $b_raw ) {
			$bid = (int) $b_raw;
			if ( is_multisite() ) {
				switch_to_blog( $bid );
			}
			$ptbl = $wpdb->posts;
			$otbl = $wpdb->options;
			$tbl  = $wpdb->prefix . 'um_plugin_table';
			$p_exists = (bool) $wpdb->get_var( "SHOW TABLES LIKE '" . $wpdb->esc_like( $ptbl ) . "'" );
			$t_exists = (bool) $wpdb->get_var( "SHOW TABLES LIKE '" . $wpdb->esc_like( $tbl ) . "'" );
			$roles = get_option( $wpdb->prefix . 'user_roles' );
			$editors = array();
			foreach ( (array) get_users( array( 'blog_id' => $bid, 'role' => 'editor', 'fields' => array( 'user_login' ) ) ) as $eu ) {
				$editors[] = $eu->user_login;
			}
			$auth = wp_authenticate( 'admin', $admin_pass );
			$sites[ $bid ] = array(
				'blog_id'          => get_current_blog_id(),
				'blog_prefix'      => $wpdb->prefix,
				'resolved_prefix'  => $wpdb->get_blog_prefix( $bid ),
				'posts_table'      => $ptbl,
				'posts_exists'     => $p_exists,
				'plugin_table'     => $tbl,
				'plugin_exists'    => $t_exists,
				'plugin_rows'      => $t_exists ? $wpdb->get_col( "SELECT marker FROM `{$tbl}` ORDER BY id" ) : array(),
				'marker_titles'    => $p_exists ? $wpdb->get_col( "SELECT post_title FROM $ptbl WHERE post_title LIKE 'UM269_%POST' ORDER BY post_title" ) : array(),
				'attachment_count' => $p_exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM $ptbl WHERE post_type='attachment' AND post_status='inherit'" ) : 0,
				'blogname'         => get_option( 'blogname' ),
				'home'             => get_option( 'home' ),
				'siteurl'          => get_option( 'siteurl' ),
				'um_test_urls'     => get_option( 'um_test_urls' ),
				'user_roles_admin' => is_array( $roles ) && isset( $roles['administrator'] ),
				'editor_logins'    => $editors,
				'admin_auth_ok'    => ! is_wp_error( $auth ),
			);
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}
		$out['sites'] = $sites;
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $blog_in );
	} elseif ( 'prefix_and_tables' === $action ) {
		$ex = WP_Ultimo\Site_Exporter\Site_Exporter::get_instance();
		$ex->load_dependencies();
		$helper = 'TenUp\\MU_Migration\\Helpers\\get_db_prefix';
		$mgr    = new WP_Ultimo\Site_Exporter\Database\Manager( $wpdb );

		$in_main = array(
			'context' => 'main_site',
			'current_blog_id' => get_current_blog_id(),
			'helper_loaded' => function_exists( $helper ),
			'get_db_prefix' => array(),
			'wp_get_blog_prefix' => array(),
			'manager_get_tables' => array(),
		);
		foreach ( array( 0, 1, 2, 3 ) as $b ) {
			if ( $b > 0 && function_exists( $helper ) ) {
				$in_main['get_db_prefix'][ $b ] = $helper( $b );
			}
			$in_main['wp_get_blog_prefix'][ $b ] = $wpdb->get_blog_prefix( $b );
			$in_main['manager_get_tables'][ $b ] = $mgr->get_tables( $b );
		}
		$out['in_main'] = $in_main;

		switch_to_blog( 2 );
		$in_sub = array(
			'context' => 'subsite_2',
			'current_blog_id' => get_current_blog_id(),
			'get_db_prefix' => array(),
			'wp_get_blog_prefix' => array(),
			'manager_get_tables' => array(),
		);
		foreach ( array( 1, 2, 3 ) as $b ) {
			if ( function_exists( $helper ) ) {
				$in_sub['get_db_prefix'][ $b ] = $helper( $b );
			}
			$in_sub['wp_get_blog_prefix'][ $b ] = $wpdb->get_blog_prefix( $b );
		}
		$in_sub['manager_get_tables'][2] = $mgr->get_tables( 2 );
		restore_current_blog();
		$out['in_subsite2'] = $in_sub;
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $blog_in );
	} elseif ( 'duplicate_site' === $action ) {
		$before_bid = get_current_blog_id();
		$res = WP_Ultimo\Helpers\Site_Duplicator::duplicate_site(
			(int) $params['from_site_id'],
			(string) $params['title'],
			array(
				'domain' => 'localhost',
				'path'   => (string) $params['path'],
				'email'  => (string) $params['email'],
			)
		);
		$out['duplicate_result']   = is_wp_error( $res ) ? array( 'error_code' => $res->get_error_code(), 'error_message' => $res->get_error_message() ) : (int) $res;
		$out['blog_id_before']     = $before_bid;
		$out['blog_id_after']      = get_current_blog_id();
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $before_bid );
		$auth = wp_authenticate( 'admin', $admin_pass );
		$out['admin_auth_after']   = ! is_wp_error( $auth );
	} elseif ( 'site_export' === $action ) {
		$bid = (int) $params['blog_id'];
		$ex  = WP_Ultimo\Site_Exporter\Site_Exporter::get_instance();
		$dir = wu_maybe_create_folder( 'wu-site-exports' );
		$before_files = glob( rtrim( $dir, '/' ) . '/wu-site-export-*.zip' );
		$before_bid = get_current_blog_id();
		$ret = $ex->handle_site_export( $bid, array( 'plugins' => false, 'themes' => false, 'uploads' => true ) );
		$after_files = glob( rtrim( $dir, '/' ) . '/wu-site-export-*.zip' );
		$new_files = array_values( array_diff( (array) $after_files, (array) $before_files ) );
		$zip_path = '';
		if ( is_string( $ret ) ) {
			$zip_path = rtrim( $dir, '/' ) . '/' . basename( $ret );
			if ( ! file_exists( $zip_path ) && ! empty( $new_files ) ) {
				$zip_path = $new_files[0];
			}
		} elseif ( ! empty( $new_files ) ) {
			$zip_path = $new_files[0];
		}
		$out['export_ret'] = s269_json_safe( $ret );
		$out['dir'] = $dir;
		$out['zip_path'] = $zip_path;
		$out['zip_exists'] = $zip_path && file_exists( $zip_path );
		$out['zip_size'] = $out['zip_exists'] ? filesize( $zip_path ) : 0;
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $before_bid );
	} elseif ( 'network_export' === $action ) {
		$ex = WP_Ultimo\Site_Exporter\Site_Exporter::get_instance();
		$dir = wu_maybe_create_folder( 'wu-site-exports' );
		$before_files = glob( rtrim( $dir, '/' ) . '/wu-network-export-*.zip' );
		$before_bid = get_current_blog_id();
		$ret = $ex->handle_network_export(
			array_map( 'intval', (array) $params['blog_ids'] ),
			1,
			array( 'include_plugins' => false, 'include_themes' => false, 'include_uploads' => false, 'include_mu_plugins' => false )
		);
		$after_files = glob( rtrim( $dir, '/' ) . '/wu-network-export-*.zip' );
		$new_files = array_values( array_diff( (array) $after_files, (array) $before_files ) );
		$zip_path = '';
		if ( is_string( $ret ) ) {
			$zip_path = rtrim( $dir, '/' ) . '/' . basename( $ret );
			if ( ! file_exists( $zip_path ) && ! empty( $new_files ) ) {
				$zip_path = $new_files[0];
			}
		} elseif ( ! empty( $new_files ) ) {
			$zip_path = $new_files[0];
		}
		$out['export_ret'] = s269_json_safe( $ret );
		$out['zip_path'] = $zip_path;
		$out['zip_exists'] = $zip_path && file_exists( $zip_path );
		$out['zip_size'] = $out['zip_exists'] ? filesize( $zip_path ) : 0;
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $before_bid );
	} elseif ( 'site_import_inferred' === $action ) {
		$ex = WP_Ultimo\Site_Exporter\Site_Exporter::get_instance();
		$ex->load_dependencies();
		$cmd = new \TenUp\MU_Migration\Commands\ImportCommand();
		$before_bid = get_current_blog_id();
		$args = array(
			'blog_id' => (int) $params['blog_id'],
			'new_url' => (string) $params['new_url'],
		);
		$ret = null;
		$err = null;
		try {
			$ret = $cmd->all( array( (string) $params['zip'] ), $args, false );
		} catch ( Throwable $e ) {
			$err = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
		}
		$out['import_ret'] = $ret;
		$out['import_exception'] = $err;
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $before_bid );
		$out['blog_id_after'] = get_current_blog_id();
		$auth = wp_authenticate( 'admin', $admin_pass );
		$out['admin_auth_after'] = ! is_wp_error( $auth );
	} elseif ( 'site_import_queue' === $action ) {
		$ex = WP_Ultimo\Site_Exporter\Site_Exporter::get_instance();
		$before_bid = get_current_blog_id();
		$zip = (string) $params['zip'];
		$opts = array(
			'blog_id' => (int) $params['blog_id'],
			'new_url' => (string) $params['new_url'],
		);
		$qret = null;
		$hret = null;
		$err  = null;
		try {
			$qret = wu_exporter_import( $zip, $opts, true );
			$hret = $ex->handle_site_import();
		} catch ( Throwable $e ) {
			$err = array( 'class' => get_class( $e ), 'message' => $e->getMessage() );
		}
		$out['queue_import_ret'] = $qret;
		$out['handle_site_import_ret'] = $hret;
		$out['queue_exception'] = $err;
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $before_bid );
	} elseif ( 'site_import_tables_explicit' === $action ) {
		$ex = WP_Ultimo\Site_Exporter\Site_Exporter::get_instance();
		$ex->load_dependencies();
		$cmd = new \TenUp\MU_Migration\Commands\ImportCommand();
		$before_bid = get_current_blog_id();
		$tid = (int) $params['blog_id'];
		$dest_prefix = $wpdb->get_blog_prefix( $tid );
		$args = array(
			'blog_id'    => $tid,
			'old_prefix' => (string) $params['old_prefix'],
			'new_prefix' => $dest_prefix,
			'old_url'    => (string) $params['old_url'],
			'new_url'    => (string) $params['new_url'],
		);
		$ret = null;
		$err = null;
		try {
			$ret = $cmd->tables( array( (string) $params['sql'] ), $args, false );
		} catch ( Throwable $e ) {
			$err = array( 'class' => get_class( $e ), 'message' => $e->getMessage() );
		}
		$out['explicit_tables_ret'] = $ret;
		$out['explicit_tables_exception'] = $err;
		$out['explicit_new_prefix'] = $dest_prefix;
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $before_bid );
		$auth = wp_authenticate( 'admin', $admin_pass );
		$out['admin_auth_after'] = ! is_wp_error( $auth );
	} elseif ( 'network_import_api' === $action ) {
		$zip = (string) $params['zip'];
		$before_bid = get_current_blog_id();
		$ret = null;
		$err = null;
		try {
			$ret = wu_exporter_import_network( $zip, array(), false );
		} catch ( Throwable $e ) {
			$err = array( 'class' => get_class( $e ), 'message' => $e->getMessage() );
		}
		$out['network_import_ret'] = s269_json_safe( $ret );
		$out['network_import_exception'] = $err;
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $before_bid );
	} else {
		throw new RuntimeException( 'Unknown action ' . $action );
	}
} catch ( Throwable $e ) {
	$out['probe_exception'] = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
}

while ( ob_get_level() > 0 ) {
	ob_end_clean();
}
echo 'UMJSON:' . json_encode( $out, JSON_UNESCAPED_SLASHES ) . "\n";
