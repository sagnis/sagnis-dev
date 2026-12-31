<?php
/**
 * HTTP probe for #335-C native MySQL/MariaDB provisioning/lifecycle verification.
 *
 * Deployed by `tests/sagnis/issue335-native.mjs` to `<wpDir>/issue335-native-probe.php`
 * and guarded by a random per-environment `S335_TOKEN` constant in an mu-plugin.
 * Never part of the packaged ZIP or production runtime.
 */

$token_file = __DIR__ . '/wp-content/mu-plugins/s335-token.php';
if ( is_file( $token_file ) ) {
	require_once $token_file;
}
$expected_token = defined( 'S335_TOKEN' ) ? (string) S335_TOKEN : '';
$got_token      = isset( $_SERVER['HTTP_X_S335_TOKEN'] ) ? (string) $_SERVER['HTTP_X_S335_TOKEN'] : '';
if ( '' === $expected_token || ! hash_equals( $expected_token, $got_token ) ) {
	http_response_code( 403 );
	echo 'forbidden';
	exit;
}

$payload_file = isset( $_SERVER['HTTP_X_S335_PAYLOAD_FILE'] ) ? (string) $_SERVER['HTTP_X_S335_PAYLOAD_FILE'] : '';
$P            = json_decode( (string) ( is_file( $payload_file ) ? file_get_contents( $payload_file ) : '' ), true );
if ( ! is_array( $P ) ) {
	$P = array();
}
@unlink( $payload_file );

if ( ! defined( 'WP_ADMIN' ) ) {
	define( 'WP_ADMIN', true );
}
@set_time_limit( 180 );

$GLOBALS['S335_OUT']      = array( 'action' => (string) ( $P['action'] ?? 'inspect' ), 'completed' => false, 'php_warnings' => array(), 'flushed' => false );
$GLOBALS['S335_CAPTURE']  = '';

if ( function_exists( 'ob_start' ) ) {
	ob_start();
}

set_error_handler(
	static function ( $severity, $message, $file = '', $line = 0 ) {
		// Respect the `@` operator (core suppresses intentional best-effort @unlink cleanup calls).
		if ( ! ( error_reporting() & $severity ) ) {
			return true;
		}
		if ( ( $severity & ( E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE ) ) !== 0 ) {
			$GLOBALS['S335_OUT']['php_warnings'][] = array( 'severity' => $severity, 'message' => $message, 'file' => $file, 'line' => $line );
		}
		return true;
	},
	E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE
);

/**
 * Recursively converts WP_Error objects into plain arrays for JSON transport.
 *
 * @param mixed $value Value to normalize.
 * @return mixed JSON-safe value.
 */
function s335_clean_value( $value ) {
	if ( is_wp_error( $value ) ) {
		return array(
			'wp_error' => (string) $value->get_error_code(),
			'code'     => (string) $value->get_error_code(),
			'message'  => (string) $value->get_error_message(),
		);
	}
	if ( is_array( $value ) ) {
		$out = array();
		foreach ( $value as $k => $v ) {
			$out[ $k ] = s335_clean_value( $v );
		}
		return $out;
	}
	return $value;
}

/**
 * Collects per-blog options, table prefix and content counts without leaking blog context.
 *
 * @param int $blog_id Blog ID.
 * @return array Blog inspection array.
 */
function s335_collect_blog_info( $blog_id ) {
	global $wpdb;
	$blog_id = (int) $blog_id;
	$info    = array(
		'blog_id'         => $blog_id,
		'get_blog_prefix' => method_exists( $wpdb, 'get_blog_prefix' ) ? $wpdb->get_blog_prefix( $blog_id ) : '',
	);
	$site_row = $wpdb->get_row( $wpdb->prepare( "SELECT blog_id, domain, path, public, archived, spam, deleted FROM {$wpdb->blogs} WHERE blog_id = %d LIMIT 1", $blog_id ) );
	$info['wp_blogs_row'] = $site_row;

	if ( function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
		try {
			switch_to_blog( $blog_id );
			$info['current_prefix']       = $wpdb->prefix;
			$info['options_table']        = $wpdb->options;
			$info['posts_table']          = $wpdb->posts;
			$info['WPLANG']               = get_option( 'WPLANG', null );
			$info['home']                 = get_option( 'home', '' );
			$info['siteurl']              = get_option( 'siteurl', '' );
			$info['template']             = get_option( 'template', '' );
			$info['stylesheet']           = get_option( 'stylesheet', '' );
			$info['blogname']             = get_option( 'blogname', '' );
			$info['permalink_structure']  = get_option( 'permalink_structure', '' );
			$info['blog_public']          = get_option( 'blog_public', null );
			$posts                        = $wpdb->get_results( "SELECT ID, post_type, post_status, post_title FROM {$wpdb->posts} ORDER BY ID ASC" );
			$info['posts']                = is_array( $posts ) ? $posts : array();
			$info['posts_count']          = is_array( $posts ) ? count( $posts ) : -1;
			$info['comments_count']       = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->comments}" );
		} finally {
			restore_current_blog();
		}
	}

	// Postmeta mirror counts via direct prefixed SQL (never blog-padded wrongly).
	$pm_table = $wpdb->get_blog_prefix( $blog_id ) . 'postmeta';
	$meta_rows = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, COUNT(*) AS cnt FROM {$pm_table} WHERE meta_key = %s GROUP BY post_id", '_sagnis_translation_group' ) );
	$meta_map  = array();
	if ( is_array( $meta_rows ) ) {
		foreach ( $meta_rows as $mr ) {
			$meta_map[ (int) $mr->post_id ] = (int) $mr->cnt;
		}
	}
	$info['group_meta_counts']       = $meta_map;
	$info['after_restore_blog_id']   = get_current_blog_id();
	$info['ms_is_switched_after']    = function_exists( 'ms_is_switched' ) ? ms_is_switched() : null;
	return $info;
}

/**
 * Returns shutdown-safe JSON flush callback.
 *
 * @return void
 */
function s335_native_flush() {
	if ( ! empty( $GLOBALS['S335_OUT']['flushed'] ) ) {
		return;
	}
	$GLOBALS['S335_OUT']['flushed'] = true;
	if ( function_exists( 'ob_get_level' ) && ob_get_level() > 0 ) {
		$GLOBALS['S335_CAPTURE'] = (string) ob_get_clean();
	}
	$last = error_get_last();
	if ( is_array( $last ) && isset( $last['type'] ) && E_ERROR === (int) $last['type'] ) {
		$GLOBALS['S335_OUT']['fatal_shutdown_error'] = $last;
	}
	if ( ! empty( $GLOBALS['S335_CAPTURE'] ) ) {
		$GLOBALS['S335_OUT']['pre_output_tail'] = substr( (string) $GLOBALS['S335_CAPTURE'], -1200 );
	}
	$GLOBALS['S335_OUT']['ms_is_switched_final'] = function_exists( 'ms_is_switched' ) ? ms_is_switched() : null;
	if ( ! headers_sent() ) {
		http_response_code( 200 );
		header( 'Content-Type: application/json; charset=utf-8' );
	}
	echo "\n===S335JSON===\n" . wp_json_encode( s335_clean_value( $GLOBALS['S335_OUT'] ), JSON_UNESCAPED_SLASHES );
}
register_shutdown_function( 's335_native_flush' );

require_once __DIR__ . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/ms.php';

$action = (string) ( $P['action'] ?? 'inspect' );

try {
	global $wpdb;
	$actor = isset( $P['actor_user_id'] ) ? (int) $P['actor_user_id'] : 1;
	if ( $actor > 0 ) {
		wp_set_current_user( $actor );
	}

	$snapshot_common = static function () use ( $wpdb ) {
		$net = get_network();
		$domain_mapping_count = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->base_prefix}blogmeta WHERE meta_key = 'sagnis_domain_mapping'" );
		$registry_rows        = $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->sitemeta} WHERE meta_key = 'sagnis_multilingual_registry'" );
		$blogs_rows           = $wpdb->get_results( "SELECT blog_id, domain, path, public, archived, spam, deleted FROM {$wpdb->blogs} ORDER BY blog_id ASC" );
		return array(
			'is_multisite'               => is_multisite(),
			'subdomain_install_const'    => defined( 'SUBDOMAIN_INSTALL' ) ? (bool) SUBDOMAIN_INSTALL : null,
			'is_subdomain_install'       => is_subdomain_install(),
			'domain_current_site'        => defined( 'DOMAIN_CURRENT_SITE' ) ? (string) DOMAIN_CURRENT_SITE : null,
			'network'                    => is_object( $net ) ? array( 'domain' => (string) $net->domain, 'path' => (string) $net->path ) : null,
			'current_blog_id'            => get_current_blog_id(),
			'base_prefix'                => $wpdb->base_prefix,
			'blogs_table'                => $wpdb->blogs,
			'sitemeta_table'             => $wpdb->sitemeta,
			'blogs_count'                => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->blogs}" ),
			'blogs_rows'                 => is_array( $blogs_rows ) ? $blogs_rows : array(),
			'registry'                   => sagnis_multilingual_get_registry(),
			'groups'                     => sagnis_multilingual_get_site_groups(),
			'languages'                  => sagnis_multilingual_get_languages(),
			'registry_db_row_count'      => (int) $registry_rows,
			'registry_stored_option'     => get_site_option( 'sagnis_multilingual_registry', null ),
			'link_table_name'            => sagnis_multilingual_links_table(),
			'link_schema_version'        => (int) get_site_option( 'sagnis_translation_schema_version', 0 ),
			'mail_count'                 => (int) get_site_option( 's335_mail_counter', 0 ),
			'lock'                       => get_network_option( get_current_network_id(), 'sagnis_multilingual_provisioning_lock', false ),
			'domain_mapping_row_count'   => null === $domain_mapping_count ? 0 : (int) $domain_mapping_count,
			'width_const'                => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? (int) SAGNIS_SITE_TABLE_WIDTH : null,
			'width_sitemeta'             => get_site_option( 'sagnis_site_table_width', null ),
			'blog1_wplang'               => get_blog_option( 1, 'WPLANG', '' ),
			'blog1_home'                 => get_blog_option( 1, 'home', '' ),
			'blog1_siteurl'              => get_blog_option( 1, 'siteurl', '' ),
			'blog1_template'             => get_blog_option( 1, 'template', '' ),
			'blog1_stylesheet'           => get_blog_option( 1, 'stylesheet', '' ),
			'allowedthemes'              => get_site_option( 'allowedthemes', array() ),
			'blog1_sagnis_network_opt'   => get_blog_option( 1, 'sagnis_multisite_network', null ),
			'user1_locale_meta'          => get_user_meta( 1, 'locale', true ),
			'default_member_role'        => sagnis_multilingual_get_default_member_role(),
			'cookie_domain_const'        => defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : null,
			'available_languages'        => array_values( (array) get_available_languages() ),
			'ms_is_switched'             => function_exists( 'ms_is_switched' ) ? ms_is_switched() : null,
		);
	};

	if ( 'baseline' === $action || 'inspect' === $action ) {
		sagnis_multilingual_reset_registry_cache();
		$GLOBALS['S335_OUT']['state'] = $snapshot_common();
	} elseif ( 'inspect_blog' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 1 );
		$GLOBALS['S335_OUT']['blog_info']           = s335_collect_blog_info( $bid );
		$GLOBALS['S335_OUT']['wplang_consistency']  = sagnis_multilingual_verify_wplang_consistency( $bid );
	} elseif ( 'provision' === $action ) {
		$spec         = isset( $P['spec'] ) && is_array( $P['spec'] ) ? $P['spec'] : array();
		$prov_actor   = isset( $P['actor_user_id'] ) ? (int) $P['actor_user_id'] : 1;
		$before_blogs = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->blogs}" );
		$before_langs = count( sagnis_multilingual_get_languages() );
		$res          = sagnis_multilingual_provision_language( $spec, $prov_actor );
		$after_blogs  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->blogs}" );
		$after_langs  = count( sagnis_multilingual_get_languages() );
		sagnis_multilingual_reset_registry_cache();
		$GLOBALS['S335_OUT']['result']                = $res;
		$GLOBALS['S335_OUT']['blogs_count_before']    = $before_blogs;
		$GLOBALS['S335_OUT']['blogs_count_after']     = $after_blogs;
		$GLOBALS['S335_OUT']['langs_count_before']    = $before_langs;
		$GLOBALS['S335_OUT']['langs_count_after']     = $after_langs;
		$GLOBALS['S335_OUT']['lock_after']            = get_network_option( get_current_network_id(), 'sagnis_multilingual_provisioning_lock', false );
		$GLOBALS['S335_OUT']['current_blog_after']    = get_current_blog_id();
		$GLOBALS['S335_OUT']['ms_is_switched_after']  = function_exists( 'ms_is_switched' ) ? ms_is_switched() : null;
		$GLOBALS['S335_OUT']['current_user_after']    = get_current_user_id();
		$GLOBALS['S335_OUT']['mail_count_after']      = (int) get_site_option( 's335_mail_counter', 0 );
		if ( is_array( $res ) && ! empty( $res['blog_id'] ) ) {
			$GLOBALS['S335_OUT']['blog_info'] = s335_collect_blog_info( (int) $res['blog_id'] );
		}
	} elseif ( 'seed_post' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 1 );
		$pid = 0;
		try {
			switch_to_blog( $bid );
			$pid = wp_insert_post(
				array(
					'post_title'   => (string) ( $P['title'] ?? 'S335 Test Post' ),
					'post_content' => 'Multilingual native verification content.',
					'post_status'  => (string) ( $P['post_status'] ?? 'publish' ),
					'post_author'  => 1,
					'post_type'    => (string) ( $P['post_type'] ?? 'post' ),
				),
				true
			);
		} finally {
			restore_current_blog();
		}
		$GLOBALS['S335_OUT']['post_id']          = is_wp_error( $pid ) ? 0 : (int) $pid;
		$GLOBALS['S335_OUT']['insert_result']    = $pid;
		$GLOBALS['S335_OUT']['current_blog_after'] = get_current_blog_id();
	} elseif ( 'link_pair' === $action ) {
		$ba = (int) ( $P['blog_a'] ?? 1 );
		$pa = (int) ( $P['post_a'] ?? 0 );
		$bb = (int) ( $P['blog_b'] ?? 1 );
		$pb = (int) ( $P['post_b'] ?? 0 );
		$res = sagnis_multilingual_link_into_cluster( $ba, $pa, $bb, $pb );
		$lt  = sagnis_multilingual_links_table();
		$GLOBALS['S335_OUT']['result']      = $res;
		$GLOBALS['S335_OUT']['link_rows']   = $wpdb->get_results( "SELECT * FROM {$lt} ORDER BY id ASC" );
		$GLOBALS['S335_OUT']['link_count']  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt}" );
	} elseif ( 'lookup_translations' === $action ) {
		$bid  = (int) ( $P['blog_id'] ?? 1 );
		$pid  = (int) ( $P['post_id'] ?? 0 );
		$args = isset( $P['args'] ) && is_array( $P['args'] ) ? $P['args'] : array();
		$GLOBALS['S335_OUT']['translations'] = sagnis_multilingual_get_translations( $bid, $pid, $args );
		$GLOBALS['S335_OUT']['blog_info_a']  = s335_collect_blog_info( $bid );
	} elseif ( 'create_editor_user' === $action ) {
		$login = 's335editor_' . substr( md5( (string) microtime() . wp_rand() ), 0, 8 );
		$uid   = wp_insert_user(
			array(
				'user_login' => $login,
				'user_pass'  => wp_generate_password( 24, true, true ),
				'user_email' => $login . '@example.test',
				'role'       => 'editor',
			)
		);
		$GLOBALS['S335_OUT']['user_id'] = is_wp_error( $uid ) ? 0 : (int) $uid;
		$GLOBALS['S335_OUT']['can_manage_network'] = (int) $GLOBALS['S335_OUT']['user_id'] > 0 ? user_can( (int) $GLOBALS['S335_OUT']['user_id'], 'manage_network' ) : null;
	} elseif ( 'set_flag' === $action ) {
		$allowed_flags = array( 's335_block_http', 's335_block_site_insert' );
		$key = isset( $P['key'] ) ? (string) $P['key'] : '';
		if ( ! in_array( $key, $allowed_flags, true ) ) {
			$GLOBALS['S335_OUT']['result'] = new WP_Error( 'invalid_flag', 'Flag is not allowed by probe.' );
		} else {
			$val = (bool) ( $P['value'] ?? false );
			update_site_option( $key, $val );
			$GLOBALS['S335_OUT']['result']   = get_site_option( $key, false );
			$GLOBALS['S335_OUT']['flag_key'] = $key;
		}
	} elseif ( 'drift_wplang' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 2 );
		$wpl = isset( $P['wplang'] ) ? (string) $P['wplang'] : '';
		try {
			switch_to_blog( $bid );
			update_option( 'WPLANG', $wpl );
		} finally {
			restore_current_blog();
		}
		$GLOBALS['S335_OUT']['wplang_consistency'] = sagnis_multilingual_verify_wplang_consistency( $bid );
		$GLOBALS['S335_OUT']['blog1_wplang_after'] = get_blog_option( 1, 'WPLANG', '' );
		$GLOBALS['S335_OUT']['user1_locale_after'] = get_user_meta( 1, 'locale', true );
	} elseif ( 'call_api' === $action ) {
		$map = array(
			'set_language_active'            => 'sagnis_multilingual_set_language_active',
			'set_group_default'              => 'sagnis_multilingual_set_group_default',
			'create_group'                   => 'sagnis_multilingual_create_group',
			'rename_group'                   => 'sagnis_multilingual_rename_group',
			'reorder_groups'                 => 'sagnis_multilingual_reorder_groups',
			'reorder_languages'              => 'sagnis_multilingual_reorder_languages',
			'delete_group'                   => 'sagnis_multilingual_delete_group',
			'move_language_to_group'         => 'sagnis_multilingual_move_language_to_group',
			'update_language_domain'         => 'sagnis_multilingual_update_language_domain',
			'resync_language_wplang'         => 'sagnis_multilingual_resync_language_wplang',
			'verify_wplang_consistency'      => 'sagnis_multilingual_verify_wplang_consistency',
			'check_language_reachability'    => 'sagnis_multilingual_check_language_reachability',
			'save_default_member_role'       => 'sagnis_multilingual_save_default_member_role',
			'get_default_member_role'        => 'sagnis_multilingual_get_default_member_role',
		);
		$method = isset( $P['method'] ) ? (string) $P['method'] : '';
		if ( ! isset( $map[ $method ] ) || ! function_exists( $map[ $method ] ) ) {
			$GLOBALS['S335_OUT']['result'] = new WP_Error( 'invalid_api_method', 'Method is not in the probe API allowlist.' );
		} else {
			$args = isset( $P['args'] ) && is_array( $P['args'] ) ? array_values( $P['args'] ) : array();
			$GLOBALS['S335_OUT']['result'] = call_user_func_array( $map[ $method ], $args );
		}
	} else {
		$GLOBALS['S335_OUT']['result'] = new WP_Error( 'unknown_probe_action', 'Unknown probe action: ' . $action );
	}

	$GLOBALS['S335_OUT']['completed'] = true;
} catch ( Throwable $e ) {
	$GLOBALS['S335_OUT']['fatal_caught'] = get_class( $e ) . ': ' . $e->getMessage();
	$GLOBALS['S335_OUT']['fatal_trace']  = substr( $e->getTraceAsString(), 0, 2000 );
}

s335_native_flush();
exit( 0 );
