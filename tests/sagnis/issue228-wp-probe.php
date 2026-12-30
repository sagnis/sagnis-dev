<?php
/**
 * HTTP probe for Sagnis #228 native MySQL/MariaDB matrix.
 * Copied into each test site's root as s228-probe.php and called over HTTP
 * so native mysqli, wp-content/db.php drop-ins, and web SAPI are all exercised.
 */

if ( ! defined( 'WP_INSTALLING' ) ) {
	// Probe runs against an already-installed site.
}

$expected_token = getenv( 'S228_PROBE_TOKEN' );
if ( ! $expected_token || ! hash_equals( (string) $expected_token, (string) ( $_GET['token'] ?? '' ) ) ) {
	http_response_code( 403 );
	header( 'Content-Type: application/json' );
	echo json_encode( array( 'error' => 'forbidden' ) );
	exit;
}

define( 'WP_USE_THEMES', false );
require __DIR__ . '/wp-load.php';

require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/network.php';
require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';

$raw_input = file_get_contents( 'php://input' );
$body      = $raw_input ? json_decode( $raw_input, true ) : array();
if ( ! is_array( $body ) ) {
	$body = array();
}
$action = (string) ( $body['action'] ?? 'overview' );

// Run with a logged-in super administrator (token already gates this endpoint).
wp_set_current_user( 1 );

$GLOBALS['s228_captured_errors'] = array();
set_error_handler(
	static function ( $errno, $errstr, $errfile = '', $errline = 0 ) {
		if ( error_reporting() & $errno ) {
			$GLOBALS['s228_captured_errors'][] = array( 'errno' => $errno, 'message' => $errstr, 'file' => basename( (string) $errfile ), 'line' => $errline );
		}
		return true;
	},
	E_WARNING | E_USER_WARNING | E_DEPRECATED
);

/**
 * Returns QM-logged database errors (entries with WP_Error result in $wpdb->queries).
 *
 * @return array
 */
function s228_qm_errors() {
	global $wpdb;
	$out = array();
	if ( isset( $wpdb->queries ) && is_array( $wpdb->queries ) ) {
		foreach ( $wpdb->queries as $q ) {
			if ( isset( $q['result'] ) && is_wp_error( $q['result'] ) ) {
				$out[] = $q['result']->get_error_message();
			}
		}
	}
	return $out;
}

/**
 * Collects per-blog prefix/table facts in current blog context.
 *
 * @return array
 */
function s228_blog_facts() {
	global $wpdb;
	$role_opt = $wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%user_roles' ORDER BY option_id LIMIT 1" );
	$titles   = $wpdb->get_col( "SELECT post_title FROM {$wpdb->posts} WHERE post_status = 'publish' ORDER BY ID ASC" );
	return array(
		'blog_id'         => (int) get_current_blog_id(),
		'prefix'          => (string) $wpdb->prefix,
		'base_prefix'     => (string) $wpdb->base_prefix,
		'options_table'   => (string) $wpdb->options,
		'posts_table'     => (string) $wpdb->posts,
		'blogname'        => (string) get_option( 'blogname' ),
		'siteurl'         => (string) get_option( 'siteurl' ),
		'post_titles'     => array_values( array_map( 'strval', $titles ) ),
		'user_roles_opt'  => $role_opt ? (string) $role_opt : null,
		'dataset'         => isset( $wpdb->dataset ) ? $wpdb->dataset : null,
		'last_table'      => isset( $wpdb->last_table ) ? $wpdb->last_table : null,
		'wpdb_last_error' => (string) $wpdb->last_error,
	);
}

function s228_dispatch_action( $action, $body ) {
	global $wpdb, $wp_version;

	switch ( $action ) {
		case 'overview':
			global $wpdb, $wp_version;
			$version = $wpdb->get_var( 'SELECT VERSION()' );
			$width   = $wpdb->get_var( "SELECT meta_value FROM {$wpdb->sitemeta} WHERE site_id = 1 AND meta_key = 'sagnis_site_table_width' LIMIT 1" );
			$result  = array(
				'sagnis_version'      => defined( 'SAGNIS_VERSION' ) ? SAGNIS_VERSION : null,
				'wp_version'          => $wp_version,
				'php_version'         => PHP_VERSION,
				'sapi'                => PHP_SAPI,
				'db_server_version'   => (string) $version,
				'wpdb_class'          => get_class( $wpdb ),
				'is_multisite'        => is_multisite(),
				'base_prefix'         => $wpdb->base_prefix,
				'prefix'              => $wpdb->prefix,
				'site_table_width'    => null !== $width ? (int) $width : 0,
				'sites'               => array_map( 'intval', get_sites( array( 'fields' => 'ids', 'orderby' => 'id', 'order' => 'ASC' ) ) ),
				'global_tables'       => array_values( $wpdb->tables( 'ms_global' ) ),
				'dataset'             => isset( $wpdb->dataset ) ? $wpdb->dataset : null,
				'dataset_dbs'         => null,
				'qm_class'            => class_exists( 'QM_DB' ),
				'qm_errors'           => s228_qm_errors(),
				'wpdb_last_error'     => (string) $wpdb->last_error,
			);
			break;

		case 'seed_and_verify':
			$out = array();
			foreach ( (array) $body['sites'] as $item ) {
				$id = (int) $item['blog_id'];
				switch_to_blog( $id );
				$prev_err = $wpdb->last_error;
				update_option( 'blogname', (string) $item['blogname'], true );
				$post_id = wp_insert_post(
					array(
						'post_title'   => (string) $item['post_title'],
						'post_content' => 'Content for site ' . $id,
						'post_status'  => 'publish',
						'post_author'  => 1,
					),
					true
				);
				$facts            = s228_blog_facts();
				$facts['post_id'] = is_wp_error( $post_id ) ? 0 : (int) $post_id;
				$facts['insert_error'] = is_wp_error( $post_id ) ? $post_id->get_error_message() : null;
				$out[]            = $facts;
				restore_current_blog();
			}
			$result = array( 'sites' => $out, 'current_blog_after' => (int) get_current_blog_id(), 'prefix_after' => $wpdb->prefix, 'qm_errors' => s228_qm_errors() );
			break;

		case 'switch_matrix':
			// Sequential and nested switches with explicit restore pairing.
			$steps = array();
			foreach ( (array) $body['sequence'] as $id ) {
				switch_to_blog( (int) $id );
				$steps[] = s228_blog_facts();
			}
			for ( $i = 0; $i < count( (array) $body['sequence'] ); ++$i ) {
				restore_current_blog();
			}
			$result = array(
				'steps'          => $steps,
				'after_restore'  => s228_blog_facts(),
				'qm_errors'      => s228_qm_errors(),
			);
			break;

		case 'create_site':
			$network_id = (int) get_current_network_id();
			$email      = (string) $body['email'];
			$password   = 'S228Pass-' . wp_generate_password( 10, false );
			$user_id    = email_exists( $email );
			$user_created = false;
			if ( ! $user_id ) {
				$uname = 'u' . substr( md5( $email ), 0, 10 );
				$user_id = wpmu_create_user( $uname, $password, $email );
				$user_created = true;
			}
			if ( ! $user_id || is_wp_error( $user_id ) ) {
				$result = array( 'error' => 'user_create_failed', 'user_id' => $user_id );
				break;
			}
			$blog_id = wpmu_create_blog(
				(string) $body['domain'],
				(string) $body['path'],
				(string) $body['title'],
				(int) $user_id,
				array( 'public' => 1 ),
				$network_id
			);
			if ( is_wp_error( $blog_id ) ) {
				$result = array( 'error' => $blog_id->get_error_message(), 'user_created' => $user_created, 'user_id' => $user_id );
				break;
			}
			switch_to_blog( (int) $blog_id );
			$facts = s228_blog_facts();
			restore_current_blog();
			$facts['owner_user_id']    = (int) $user_id;
			$facts['user_created']     = $user_created;
			$facts['owner_is_member']  = is_user_member_of_blog( (int) $user_id, (int) $blog_id );
			$facts['sites_after']      = array_map( 'intval', get_sites( array( 'fields' => 'ids', 'orderby' => 'id', 'order' => 'ASC' ) ) );
			$result = $facts;
			break;

		case 'roles_and_users':
			$blog_id = (int) $body['blog_id'];
			$email   = (string) $body['email'];
			$uid     = email_exists( $email );
			if ( ! $uid ) {
				$uid = wpmu_create_user( 'role' . substr( md5( $email ), 0, 10 ), wp_generate_password( 12, false ), $email );
			}
			$add_res = add_user_to_blog( $blog_id, (int) $uid, 'editor' );
			$add_err = is_wp_error( $add_res ) ? $add_res->get_error_message() : null;

			switch_to_blog( $blog_id );
			$cap_meta_key  = $wpdb->prefix . 'capabilities';
			$cap_meta      = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", (int) $uid, $cap_meta_key ) );
			$roles_opt_row = $wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%user_roles' ORDER BY option_id LIMIT 1" );
			$unrelated_key = 'wp_capabilities' !== $cap_meta_key ? 'wp_capabilities' : 'wp_99999_capabilities';
			$wrong_meta    = $wpdb->get_var( $wpdb->prepare( "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s", (int) $uid, $unrelated_key ) );
			$target_facts  = s228_blog_facts();
			restore_current_blog();

			wp_set_current_user( 1 );
			$admin_site1_manage = current_user_can( 'manage_options' );
			$admin_site1_super  = is_super_admin( 1 );
			$editor_super       = is_super_admin( (int) $uid );
			$uid_blogs         = array_map( 'intval', array_keys( get_blogs_of_user( (int) $uid, false ) ) );

			$result = array(
				'user_id'              => (int) $uid,
				'blog_id'              => $blog_id,
				'add_error'            => $add_err,
				'member'               => is_user_member_of_blog( (int) $uid, $blog_id ),
				'member_on_site1_too'  => is_user_member_of_blog( 1, 1 ),
				'uid_blogs'            => $uid_blogs,
				'expected_cap_key'     => $cap_meta_key,
				'cap_meta_value'       => $cap_meta,
				'wrong_cap_meta_found' => null !== $wrong_meta,
				'roles_option'         => $roles_opt_row ? (string) $roles_opt_row : null,
				'editor_is_super'      => $editor_super,
				'admin_super'          => $admin_site1_super,
				'admin_manage_options' => $admin_site1_manage,
				'capabilities_table'   => $wpdb->usermeta,
				'facts'                => $target_facts,
				'qm_errors'            => s228_qm_errors(),
			);
			break;

		case 'delete_site':
			$target = (int) $body['blog_id'];
			$wpdb->last_error = '';
			$res = wpmu_delete_blog( $target, true );
			$result = array(
				'deleted_blog_id' => $target,
				'result'          => $res,
				'sites_after'     => array_map( 'intval', get_sites( array( 'fields' => 'ids', 'orderby' => 'id', 'order' => 'ASC' ) ) ),
				'site1_row'       => null !== $wpdb->get_row( "SELECT blog_id FROM {$wpdb->blogs} WHERE blog_id = {$target}" ) ? 'still-present' : 'absent',
				'wpdb_last_error' => (string) $wpdb->last_error,
				'qm_errors'       => s228_qm_errors(),
			);
			break;

		case 'schema_upgrade':
			$out = array();
			foreach ( (array) $body['blog_ids'] as $id ) {
				$id = (int) $id;
				switch_to_blog( $id );
				$before_ver  = (int) get_option( 'db_version' );
				$before_name = (string) get_option( 'blogname' );
				$wpdb->last_error = '';
				wp_upgrade();
				$out[] = array(
					'blog_id'         => $id,
					'prefix'          => (string) $wpdb->prefix,
					'db_version_before' => $before_ver,
					'db_version_after'  => (int) get_option( 'db_version' ),
					'blogname_intact' => $before_name === (string) get_option( 'blogname' ),
					'wpdb_last_error' => (string) $wpdb->last_error,
				);
				restore_current_blog();
			}
			$result = array( 'upgrades' => $out, 'qm_errors' => s228_qm_errors() );
			break;

		case 'routing_probe':
			global $wpdb;
			$before_qm = count( s228_qm_errors() );
			// Exercise shared table query, site 1 query, and subsite query via WP APIs.
			$u_count  = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->users}" );
			$s1_facts = null;
			switch_to_blog( 1 );
			$wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_id = 1" );
			$s1_opts = (string) $wpdb->options;
			$s1_val  = (string) get_option( 'siteurl' );
			$s1_ds   = isset( $wpdb->dataset ) ? $wpdb->dataset : null;
			restore_current_blog();

			$site2_id = (int) $body['site2_id'];
			switch_to_blog( $site2_id );
			$s2_opts = (string) $wpdb->options;
			$s2_ds   = isset( $wpdb->dataset ) ? $wpdb->dataset : null;
			$wpdb->get_var( "SELECT option_name FROM {$wpdb->options} WHERE option_id = 1" );
			restore_current_blog();

			$result = array(
				'wpdb_class'     => get_class( $wpdb ),
				'users_table'    => (string) $wpdb->users,
				'blogs_table'    => (string) $wpdb->blogs,
				'users_count'    => $u_count,
				'site1_options'  => $s1_opts,
				'site1_siteurl'  => $s1_val,
				'site1_dataset'  => $s1_ds,
				'site2_options'  => $s2_opts,
				'site2_dataset'  => $s2_ds,
				'current_dataset' => isset( $wpdb->dataset ) ? $wpdb->dataset : null,
				'new_qm_errors'  => count( s228_qm_errors() ) - $before_qm,
				'qm_errors'      => s228_qm_errors(),
			);
			break;

		case 'activate_plugin':
			$plugin = (string) $body['plugin'];
			$act    = activate_plugin( $plugin, '', true );
			$active = get_site_option( 'active_sitewide_plugins', array() );
			$result = array(
				'error'          => is_wp_error( $act ) ? $act->get_error_message() : null,
				'network_active' => isset( $active[ $plugin ] ),
			);
			break;

		default:
			throw new RuntimeException( 'Unknown action: ' . $action );
	}

	return $result;
}

try {
	$result                  = s228_dispatch_action( $action, $body );
	$result['php_warnings']  = $GLOBALS['s228_captured_errors'];
	header( 'Content-Type: application/json' );
	echo json_encode( $result, JSON_UNESCAPED_SLASHES );
} catch ( Throwable $e ) {
	http_response_code( 500 );
	header( 'Content-Type: application/json' );
	echo json_encode( array( 'exception' => $e->getMessage(), 'trace' => $e->getTraceAsString(), 'php_warnings' => $GLOBALS['s228_captured_errors'] ) );
}
