<?php
/**
 * Runs inside real WP-CLI via `wp eval-file issue268-mu-probe.php` (WP_CLI and WP loaded).
 * Reads JSON parameters from env M268_JSON.
 */

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$action  = getenv( 'M268_ACTION' );
$params  = json_decode( (string) getenv( 'M268_JSON' ), true );
if ( ! is_array( $params ) ) {
	$params = array();
}
$result = array( 'action' => $action );

try {
	global $wpdb;

	if ( 'seed_site' === $action ) {
		$bid = (int) $params['blog_id'];
		$tag = (string) $params['tag'];
		if ( is_multisite() && 1 !== $bid ) {
			switch_to_blog( $bid );
		}
		$url_base = untrailingslashit( home_url() );

		// Insert marker post (avoid duplicate if rerun).
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_title = %s AND post_type = 'post'", 'M268_' . $tag . '_POST' ) );
		if ( ! $existing ) {
			$up     = wp_upload_dir();
			$rel_file = '2026/12/mumig-photo-' . $tag . '.jpg';
			$file_path = trailingslashit( $up['basedir'] ) . $rel_file;
			wp_mkdir_p( dirname( $file_path ) );
			file_put_contents( $file_path, "FAKEJPEGDATA-M268-{$tag}" );
			$media_url = trailingslashit( $up['baseurl'] ) . $rel_file;

			$post_id = wp_insert_post(
				array(
					'post_title'   => 'M268_' . $tag . '_POST',
					'post_content' => 'MU migration content for ' . $tag . ' home ' . home_url() . ' media ' . $media_url,
					'post_status'  => 'publish',
					'post_author'  => 1,
					'post_type'    => 'post',
				)
			);
			$att_id = wp_insert_post(
				array(
					'post_title'     => 'M268_MEDIA_' . $tag,
					'post_name'      => 'm268-media-' . $tag,
					'post_status'    => 'inherit',
					'post_type'      => 'attachment',
					'guid'           => $media_url,
					'post_parent'    => $post_id,
					'post_mime_type' => 'image/jpeg',
				)
			);
			update_post_meta( $att_id, '_wp_attached_file', $rel_file );
			update_post_meta( $att_id, '_wp_attachment_metadata', array( 'width' => 640, 'height' => 480, 'file' => $rel_file ) );
		}

		update_option( 'mumig_test_urls', array( 'url' => home_url(), 'media' => site_url( '/wp-content/uploads/2026/12/mumig-media.jpg' ), 'nested' => array( 's' => site_url( '/' ) ) ), false );

		$tbl = $wpdb->prefix . 'mumig_plugin_table';
		$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$tbl}` (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, marker VARCHAR(100) NOT NULL)" );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$tbl}` WHERE marker = %s", 'm268-' . $tag . '-plugin-row' ) );
		$wpdb->insert( $tbl, array( 'marker' => 'm268-' . $tag . '-plugin-row' ) );

		$login = 'm268editor' . $bid;
		$uid   = username_exists( $login );
		if ( ! $uid ) {
			$uid = is_multisite()
				? wpmu_create_user( $login, wp_generate_password( 12, false ), $login . '@example.test' )
				: wp_create_user( $login, wp_generate_password( 12, false ), $login . '@example.test' );
		}
		if ( $uid && ! is_wp_error( $uid ) ) {
			if ( is_multisite() ) {
				require_once ABSPATH . 'wp-admin/includes/user.php';
				add_user_to_blog( $bid, (int) $uid, 'editor' );
			}
			$uobj = new WP_User( (int) $uid );
			$uobj->set_role( 'editor' );
		}

		if ( is_multisite() && 1 !== $bid ) {
			restore_current_blog();
		}
		$result['ok'] = true;
	} elseif ( 'inspect_sites' === $action ) {
		$out = array();
		foreach ( (array) $params['blog_ids'] as $bid_raw ) {
			$bid = (int) $bid_raw;
			if ( is_multisite() ) {
				switch_to_blog( $bid );
			}
			$ptbl = $wpdb->posts;
			$otbl = $wpdb->options;
			$tbl_plugin = $wpdb->prefix . 'mumig_plugin_table';
			$esc_p = $wpdb->esc_like( $ptbl );
			$posts_exists = (bool) $wpdb->get_var( "SHOW TABLES LIKE '{$esc_p}'" );
			$opt_exists   = (bool) $wpdb->get_var( "SHOW TABLES LIKE '" . $wpdb->esc_like( $otbl ) . "'" );
			$plugin_exists = (bool) $wpdb->get_var( "SHOW TABLES LIKE '" . $wpdb->esc_like( $tbl_plugin ) . "'" );
			$titles = $posts_exists ? $wpdb->get_col( "SELECT post_title FROM $ptbl WHERE post_title LIKE 'M268_%POST' ORDER BY post_title" ) : array();
			$att_count = $posts_exists ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM $ptbl WHERE post_type = 'attachment' AND post_status = 'inherit'" ) : 0;
			$plugin_rows = $plugin_exists ? $wpdb->get_col( "SELECT marker FROM `{$tbl_plugin}` ORDER BY id" ) : array();
			$up = wp_upload_dir();
			$roles = get_option( $wpdb->prefix . 'user_roles' );
			$editors = get_users( array( 'blog_id' => $bid, 'role' => 'editor', 'fields' => array( 'ID', 'user_login' ) ) );
			$editor_logins = array();
			foreach ( (array) $editors as $eu ) {
				$editor_logins[] = $eu->user_login;
			}
			$out[ $bid ] = array(
				'blog_id'         => get_current_blog_id(),
				'blog_prefix'     => $wpdb->prefix,
				'base_prefix'     => $wpdb->base_prefix,
				'blogs_prefix'    => $wpdb->get_blog_prefix( $bid ),
				'posts_table'     => $ptbl,
				'options_table'   => $otbl,
				'posts_table_exists' => $posts_exists,
				'options_table_exists' => $opt_exists,
				'plugin_table'    => $tbl_plugin,
				'plugin_table_exists' => $plugin_exists,
				'plugin_rows'     => $plugin_rows,
				'marker_titles'   => $titles,
				'attachment_count' => $att_count,
				'upload_basedir'  => $up['basedir'],
				'blogname'        => get_option( 'blogname' ),
				'home'            => get_option( 'home' ),
				'siteurl'         => get_option( 'siteurl' ),
				'mumig_urls'      => get_option( 'mumig_test_urls' ),
				'user_roles_option_rows' => $wpdb->get_results( "SELECT option_name, LENGTH(option_value) AS len FROM $otbl WHERE option_name LIKE '%user_roles'" ),
				'user_roles_has_admin' => is_array( $roles ) && isset( $roles['administrator'] ),
				'user_roles_count' => is_array( $roles ) ? count( $roles ) : 0,
				'editor_logins'   => $editor_logins,
			);
			if ( is_multisite() ) {
				restore_current_blog();
			}
		}
		$result['sites'] = $out;
	} elseif ( 'get_db_prefix_sub2' === $action ) {
		$bid_ctx = (int) ( $params['blog_id'] ?? 2 );
		if ( is_multisite() ) {
			switch_to_blog( $bid_ctx );
		}
		$helper = 'TenUp\\MU_Migration\\Helpers\\get_db_prefix';
		$vals = array();
		if ( function_exists( $helper ) ) {
			foreach ( array( 1, 2, 3 ) as $b ) {
				$vals[ $b ] = array( 'mu_get_db_prefix' => $helper( $b ), 'wp_get_blog_prefix' => $wpdb->get_blog_prefix( $b ) );
			}
		}
		$result['prefix_check'] = array( 'context_blog_id' => get_current_blog_id(), 'wpdb_prefix' => $wpdb->prefix, 'helper_loaded' => function_exists( $helper ), 'values' => $vals );
		if ( is_multisite() ) {
			restore_current_blog();
		}
	} elseif ( 'get_db_prefix' === $action ) {
		$helper = 'TenUp\\MU_Migration\\Helpers\\get_db_prefix';
		$out = array(
			'context_blog_id' => get_current_blog_id(),
			'wpdb_prefix'     => $wpdb->prefix,
			'base_prefix'     => $wpdb->base_prefix,
			'helper_loaded'   => function_exists( $helper ),
			'values'          => array(),
		);
		if ( $out['helper_loaded'] ) {
			foreach ( array( 1, 2, 3 ) as $bid ) {
				$out['values'][ $bid ] = array(
					'mu_get_db_prefix'      => $helper( $bid ),
					'wp_get_blog_prefix'    => $wpdb->get_blog_prefix( $bid ),
				);
			}
		}
		$result['prefix_check'] = $out;
	} else {
		throw new RuntimeException( 'Unknown action ' . $action );
	}
} catch ( Throwable $e ) {
	$result['exception'] = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'line' => $e->getLine() );
}

while ( ob_get_level() > 0 ) {
	ob_end_clean();
}
echo 'M268JSON:' . json_encode( $result, JSON_UNESCAPED_SLASHES ) . "\n";
