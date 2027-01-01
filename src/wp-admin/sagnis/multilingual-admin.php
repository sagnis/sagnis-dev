<?php
/**
 * Sagnis Network Admin multilingual settings screen and editor translation linking UI (#336).
 *
 * Pure admin module loaded only from `src/wp-admin/sagnis/admin-bootstrap.php` (Option B, #333).
 * Consumes #335 registry/provisioning APIs and link-table service contracts.
 *
 * Permission model:
 * - Network language/group management: `manage_network` + per-action nonces on admin_post handlers.
 * - Editorial linking/creation/unlink: standard post capabilities (`edit_post`, `edit_posts`) on
 *   source and target blogs with nonces; non-super-admin target membership auto-provisioned with
 *   a hard-allowlisted role (`editor`, `author`, or `contributor` — never `administrator`).
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once ABSPATH . 'wp-includes/sagnis/multilingual.php';

// ---------------------------------------------------------------------------
// Menu and shared helpers.
// ---------------------------------------------------------------------------

/**
 * Registers the Multilingual submenu under Network Admin Settings.
 *
 * @return void
 */
function sagnis_multilingual_admin_menu() {
	add_submenu_page(
		'settings.php',
		__( 'Multilingual & Site Groups', 'sagnis-admin' ),
		__( 'Multilingual', 'sagnis-admin' ),
		'manage_network',
		'sagnis-multilingual',
		'sagnis_multilingual_admin_render_page'
	);
}

/**
 * Returns the Network Admin settings page URL.
 *
 * @return string
 */
function sagnis_multilingual_admin_settings_url() {
	return network_admin_url( 'settings.php?page=sagnis-multilingual' );
}

/**
 * Reads a trimmed string POST value (unslashed).
 *
 * @param string $key POST field name.
 * @return string
 */
function sagnis_multilingual_admin_post_string( $key ) {
	if ( ! isset( $_POST[ $key ] ) || ! is_string( $_POST[ $key ] ) ) {
		return '';
	}
	$val = wp_unslash( $_POST[ $key ] );
	return is_string( $val ) ? trim( $val ) : '';
}

/**
 * Formats a locale display label with its locale code when the native label differs.
 *
 * @param string $locale Canonical locale code.
 * @return string Display string (escape on output).
 */
function sagnis_multilingual_admin_format_locale_label( $locale ) {
	$locale = (string) $locale;
	$label  = (string) sagnis_multilingual_get_locale_label( $locale );
	if ( '' === $label || $label === $locale ) {
		return $locale;
	}
	// translators: 1: native language label, 2: locale code.
	return sprintf( __( '%1$s (%2$s)', 'sagnis-admin' ), $label, $locale );
}

/**
 * Returns a translated post status label from a literal allowlisted map.
 *
 * Never passes a variable to `__()`. Unknown statuses fall back to the raw status slug.
 *
 * @param string $status Post status slug.
 * @return string Translated label or raw status slug (escape on output).
 */
function sagnis_multilingual_admin_post_status_label( $status ) {
	switch ( (string) $status ) {
		case 'publish':
			return __( 'Publish', 'sagnis-admin' );
		case 'draft':
			return __( 'Draft', 'sagnis-admin' );
		case 'pending':
			return __( 'Pending', 'sagnis-admin' );
		case 'future':
			return __( 'Future', 'sagnis-admin' );
		case 'trash':
			return __( 'Trash', 'sagnis-admin' );
		case 'private':
			return __( 'Private', 'sagnis-admin' );
		default:
			return (string) $status;
	}
}

/**
 * Returns the admin edit URL for a post on a specific blog.
 *
 * @param int $blog_id Target blog ID.
 * @param int $post_id Target post ID.
 * @return string Unescaped admin URL (escape with `esc_url` at HTML output).
 */
function sagnis_multilingual_admin_edit_url( $blog_id, $post_id ) {
	static $bases = array();
	$bid = (int) $blog_id;
	if ( ! isset( $bases[ $bid ] ) ) {
		$bases[ $bid ] = get_admin_url( $bid, '' );
	}
	return $bases[ $bid ] . 'post.php?post=' . (int) $post_id . '&action=edit';
}

// ---------------------------------------------------------------------------
// Per-user admin notices (transients keyed by user ID, blog-aware write option).
// ---------------------------------------------------------------------------

/**
 * Returns the per-user notice transient key.
 *
 * @param int $user_id User ID.
 * @return string
 */
function sagnis_multilingual_admin_notice_key( $user_id ) {
	return 'sagnis_mt_admin_notice_' . (int) $user_id;
}

/**
 * Stores a notice item for a user (merging with unread notices in transient storage).
 *
 * @param array    $item    Notice item (`type`, `message`, optional `url`, `link_text`).
 * @param int|null $blog_id Optional blog context for transient storage (for cross-blog redirects).
 * @return void
 */
function sagnis_multilingual_admin_store_notice_item( array $item, $blog_id = null ) {
	$uid = (int) get_current_user_id();
	if ( $uid < 1 ) {
		return;
	}
	$type = isset( $item['type'] ) ? (string) $item['type'] : 'info';
	if ( ! in_array( $type, array( 'success', 'error', 'warning', 'info' ), true ) ) {
		$type = 'info';
	}
	$item['type'] = $type;
	$key          = sagnis_multilingual_admin_notice_key( $uid );
	$switched     = false;
	try {
		if ( null !== $blog_id && (int) $blog_id > 0 && (int) $blog_id !== (int) get_current_blog_id() && function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
			switch_to_blog( (int) $blog_id );
			$switched = true;
		}
		$existing = get_transient( $key );
		if ( ! is_array( $existing ) ) {
			$existing = array();
		}
		$existing[] = $item;
		if ( count( $existing ) > 25 ) {
			$existing = array_slice( $existing, -25 );
		}
		set_transient( $key, $existing, 60 );
	} finally {
		if ( $switched ) {
			restore_current_blog();
		}
	}
}

/**
 * Adds an escaped-text notice to the current user's flash notice transient.
 *
 * @param string      $type    One of `success`, `error`, `warning`, `info` (unknown coerced to `info`).
 * @param string      $message Plain-text message (escaped with `esc_html` at render time).
 * @param int|null    $blog_id Optional blog context where notice will be read after redirect.
 * @return void
 */
function sagnis_multilingual_admin_add_notice( $type, $message, $blog_id = null ) {
	sagnis_multilingual_admin_store_notice_item(
		array(
			'type'    => $type,
			'message' => (string) $message,
		),
		$blog_id
	);
}

/**
 * Adds a notice with an additional safe link (URL escaped with `esc_url`).
 *
 * @param string      $type      Notice type (`success`, `error`, `warning`, `info`).
 * @param string      $message   Plain-text message.
 * @param string      $url       Link URL.
 * @param string      $link_text Link label text.
 * @param int|null    $blog_id   Optional blog context for transient storage.
 * @return void
 */
function sagnis_multilingual_admin_add_notice_with_link( $type, $message, $url, $link_text, $blog_id = null ) {
	sagnis_multilingual_admin_store_notice_item(
		array(
			'type'      => $type,
			'message'   => (string) $message,
			'url'       => (string) $url,
			'link_text' => (string) $link_text,
		),
		$blog_id
	);
}

/**
 * Renders and clears unread per-user flash notices (at most once per page request).
 *
 * @return void
 */
function sagnis_multilingual_admin_render_notices() {
	static $rendered = false;
	if ( $rendered ) {
		return;
	}
	$rendered = true;

	$uid = (int) get_current_user_id();
	if ( $uid < 1 || ! function_exists( 'get_transient' ) || ! function_exists( 'delete_transient' ) ) {
		return;
	}
	$key     = sagnis_multilingual_admin_notice_key( $uid );
	$notices = get_transient( $key );
	if ( false !== $notices && null !== $notices && is_array( $notices ) ) {
		delete_transient( $key );
	}
	if ( ! is_array( $notices ) || empty( $notices ) ) {
		return;
	}
	$allowed_types = array( 'success', 'error', 'warning', 'info' );
	foreach ( $notices as $notice ) {
		if ( ! is_array( $notice ) || ! isset( $notice['message'] ) || '' === (string) $notice['message'] ) {
			continue;
		}
		$type = isset( $notice['type'] ) && in_array( $notice['type'], $allowed_types, true ) ? (string) $notice['type'] : 'info';
		?>
		<div class="notice notice-<?php echo esc_attr( $type ); ?> is-dismissible">
			<p>
				<?php echo esc_html( (string) $notice['message'] ); ?>
				<?php if ( ! empty( $notice['url'] ) ) : ?>
					<a href="<?php echo esc_url( (string) $notice['url'] ); ?>"><?php echo esc_html( isset( $notice['link_text'] ) && '' !== $notice['link_text'] ? (string) $notice['link_text'] : __( 'View', 'sagnis-admin' ) ); ?></a>
				<?php endif; ?>
			</p>
		</div>
		<?php
	}
}

/**
 * Hook callback for `network_admin_notices` and `admin_notices` rendering flash notices.
 *
 * @return void
 */
function sagnis_multilingual_admin_admin_notices() {
	$page = isset( $_GET['page'] ) ? (string) $_GET['page'] : '';
	if ( 'sagnis-multilingual' !== $page && ! sagnis_multilingual_admin_group_has_multiple_languages() ) {
		return;
	}
	sagnis_multilingual_admin_render_notices();
}

/**
 * Adds an error notice from a `WP_Error` result, or a success notice otherwise.
 *
 * @param mixed  $result          Result of a Wave 1 service call (`WP_Error` or success value).
 * @param string $success_message Success message when not a `WP_Error`.
 * @return bool True when result was not an error.
 */
function sagnis_multilingual_admin_flash_service_result( $result, $success_message ) {
	if ( is_wp_error( $result ) ) {
		sagnis_multilingual_admin_add_notice( 'error', (string) $result->get_error_message() );
		return false;
	}
	sagnis_multilingual_admin_add_notice( 'success', (string) $success_message );
	return true;
}

// ---------------------------------------------------------------------------
// Network management admin_post handlers.
// ---------------------------------------------------------------------------

/**
 * Shared entry wrapper for Network Admin management `admin_post` handlers.
 *
 * Enforces `manage_network` capability, POST-only method, and nonce before running the
 * named worker callback. Catches unexpected `Throwable` failures without leaking raw SQL
 * or stack traces into UI notices, flashes notices, redirects back, and exits.
 *
 * @param string   $nonce_action   Expected nonce action string.
 * @param callable $worker_cb      Named worker function accepting `$actor_user_id`.
 * @return void (terminates via exit)
 */
function sagnis_multilingual_admin_run_network_action( $nonce_action, $worker_cb ) {
	if ( ! current_user_can( 'manage_network' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage multilingual settings.', 'sagnis-admin' ), 403 );
	}
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : '';
	if ( 'POST' !== $method ) {
		wp_die( esc_html__( 'Multilingual settings changes require a POST request.', 'sagnis-admin' ), 405 );
	}
	check_admin_referer( $nonce_action );

	$uid = (int) get_current_user_id();
	try {
		call_user_func( $worker_cb, $uid );
	} catch ( \Throwable $e ) {
		sagnis_multilingual_admin_add_notice(
			'error',
			__( 'The multilingual action could not be completed due to an unexpected error. No partial settings were intentionally applied.', 'sagnis-admin' )
		);
	}

	wp_safe_redirect( sagnis_multilingual_admin_settings_url() );
	exit;
}

/**
 * Worker: create a site group.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_create_group( $uid ) {
	$label = sagnis_multilingual_admin_post_string( 'label' );
	$slug  = sagnis_multilingual_admin_post_string( 'slug' );
	$res   = sagnis_multilingual_create_group( $label, $slug, $uid );
	sagnis_multilingual_admin_flash_service_result( $res, __( 'Site group created.', 'sagnis-admin' ) );
}

/**
 * Worker: rename a site group label.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_rename_group( $uid ) {
	$slug  = sagnis_multilingual_admin_post_string( 'site_group' );
	$label = sagnis_multilingual_admin_post_string( 'label' );
	if ( '' === $label ) {
		$label = sagnis_multilingual_admin_post_string( 'new_label' );
	}
	$res = sagnis_multilingual_rename_group( $slug, $label, $uid );
	sagnis_multilingual_admin_flash_service_result( $res, __( 'Site group renamed.', 'sagnis-admin' ) );
}

/**
 * Comparator sorting numeric position rows by `pos` ascending then original index `orig`.
 *
 * @param array $a First row.
 * @param array $b Second row.
 * @return int Comparison result.
 */
function sagnis_multilingual_admin_compare_position_rows( $a, $b ) {
	if ( (int) $a['pos'] === (int) $b['pos'] ) {
		return (int) $a['orig'] <=> (int) $b['orig'];
	}
	return (int) $a['pos'] <=> (int) $b['pos'];
}

/**
 * Worker: reorder site groups from numeric `position[<slug>]` inputs.
 *
 * Ties are broken deterministically by current `group_order` position.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_reorder_groups( $uid ) {
	$positions = ( isset( $_POST['position'] ) && is_array( $_POST['position'] ) ) ? $_POST['position'] : array();
	$groups    = sagnis_multilingual_get_site_groups();
	$items     = array();
	$i         = 0;
	foreach ( $groups as $g ) {
		$slug  = (string) $g['slug'];
		$pos   = isset( $positions[ $slug ] ) && is_numeric( $positions[ $slug ] ) ? (int) $positions[ $slug ] : ( $i + 1 );
		$items[] = array(
			'slug' => $slug,
			'pos'  => $pos,
			'orig' => $i,
		);
		++$i;
	}
	usort( $items, 'sagnis_multilingual_admin_compare_position_rows' );
	$ordered = array();
	foreach ( $items as $item ) {
		$ordered[] = $item['slug'];
	}
	if ( ! empty( $ordered ) ) {
		$res = sagnis_multilingual_reorder_groups( $ordered, $uid );
		sagnis_multilingual_admin_flash_service_result( $res, __( 'Site group order saved.', 'sagnis-admin' ) );
	}
}

/**
 * Worker: delete an empty non-default site group.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_delete_group( $uid ) {
	$slug = sagnis_multilingual_admin_post_string( 'site_group' );
	$res  = sagnis_multilingual_delete_group( $slug, $uid );
	sagnis_multilingual_admin_flash_service_result( $res, __( 'Site group deleted. Sites and posts were not deleted.', 'sagnis-admin' ) );
}

/**
 * Worker: set a site group's default locale.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_set_group_default( $uid ) {
	$slug   = sagnis_multilingual_admin_post_string( 'site_group' );
	$locale = sagnis_multilingual_admin_post_string( 'locale' );
	$res    = sagnis_multilingual_set_group_default( $slug, $locale, $uid );
	sagnis_multilingual_admin_flash_service_result( $res, __( 'Group default language updated.', 'sagnis-admin' ) );
}

/**
 * Worker: provision a new language blog via Wave 1 `provision_language`.
 *
 * Only non-empty `custom_value` and `title` keys are forwarded so Wave 1 defaults apply cleanly.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_add_language( $uid ) {
	$site_group = sagnis_multilingual_admin_post_string( 'site_group' );
	$locale     = sagnis_multilingual_admin_post_string( 'locale' );
	$custom_loc = sagnis_multilingual_admin_post_string( 'locale_custom' );
	if ( '' !== $custom_loc ) {
		$locale = $custom_loc;
	}
	$topology = sagnis_multilingual_admin_post_string( 'topology' );
	if ( ! in_array( $topology, array( 'path', 'subdomain', 'domain' ), true ) ) {
		$topology = 'path';
	}
	$spec = array(
		'site_group' => $site_group,
		'locale'     => $locale,
		'topology'   => $topology,
	);
	$custom_value = sagnis_multilingual_admin_post_string( 'custom_value' );
	if ( '' !== $custom_value ) {
		$spec['custom_value'] = $custom_value;
	}
	$title = sagnis_multilingual_admin_post_string( 'title' );
	if ( '' !== $title ) {
		$spec['title'] = $title;
	}

	$res = sagnis_multilingual_provision_language( $spec, $uid );
	if ( is_wp_error( $res ) ) {
		sagnis_multilingual_admin_add_notice( 'error', (string) $res->get_error_message() );
		return;
	}

	$blog_id = (int) $res['blog_id'];
	if ( ! empty( $res['already_existed'] ) ) {
		sagnis_multilingual_admin_add_notice_with_link(
			'info',
			sprintf(
				// translators: %d: language blog ID.
				__( 'That language already exists in the selected site group (site #%d).', 'sagnis-admin' ),
				$blog_id
			),
			get_admin_url( $blog_id ),
			__( 'Open language site admin', 'sagnis-admin' )
		);
	} else {
		sagnis_multilingual_admin_add_notice_with_link(
			'success',
			sprintf(
				// translators: 1: locale code, 2: new language blog ID.
				__( 'Language %1$s added (blog #%2$d).', 'sagnis-admin' ),
				(string) $res['language']['locale'],
				$blog_id
			),
			get_admin_url( $blog_id ),
			__( 'Open language site admin', 'sagnis-admin' )
		);
	}

	if ( ! empty( $res['warning'] ) ) {
		sagnis_multilingual_admin_add_notice( 'warning', (string) $res['warning'] );
	}
	if ( ! empty( $res['pack_downloaded'] ) ) {
		sagnis_multilingual_admin_add_notice( 'success', __( 'Core language pack is installed.', 'sagnis-admin' ) );
	} else {
		sagnis_multilingual_admin_add_notice( 'info', __( 'Core language pack was not downloaded; use Download core language pack to retry later.', 'sagnis-admin' ) );
	}
}

/**
 * Worker: toggle a language active/inactive state.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_toggle_language( $uid ) {
	$blog_id = isset( $_POST['blog_id'] ) ? absint( $_POST['blog_id'] ) : 0;
	$active  = isset( $_POST['active'] ) && ( '1' === (string) $_POST['active'] || 1 === $_POST['active'] || true === $_POST['active'] );
	$res     = sagnis_multilingual_set_language_active( $blog_id, $active, $uid );
	sagnis_multilingual_admin_flash_service_result( $res, $active ? __( 'Language activated.', 'sagnis-admin' ) : __( 'Language deactivated.', 'sagnis-admin' ) );
}

/**
 * Worker: reorder languages within one site group from `position[<blog_id>]`.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_reorder_languages( $uid ) {
	$site_group = sagnis_multilingual_admin_post_string( 'site_group' );
	$positions  = ( isset( $_POST['position'] ) && is_array( $_POST['position'] ) ) ? $_POST['position'] : array();
	$langs      = sagnis_multilingual_get_languages( array( 'site_group' => $site_group, 'active_only' => false ) );
	$items      = array();
	$i          = 0;
	foreach ( $langs as $lang ) {
		$bid     = (int) $lang['blog_id'];
		$items[] = array(
			'blog_id' => $bid,
			'pos'     => isset( $positions[ $bid ] ) && is_numeric( $positions[ $bid ] ) ? (int) $positions[ $bid ] : ( $i + 1 ),
			'orig'    => $i,
		);
		++$i;
	}
	usort( $items, 'sagnis_multilingual_admin_compare_position_rows' );
	$ordered = array();
	foreach ( $items as $item ) {
		$ordered[] = $item['blog_id'];
	}
	if ( ! empty( $ordered ) ) {
		$res = sagnis_multilingual_reorder_languages( $site_group, $ordered, $uid );
		sagnis_multilingual_admin_flash_service_result( $res, __( 'Language order saved.', 'sagnis-admin' ) );
	} else {
		sagnis_multilingual_admin_add_notice( 'warning', __( 'There are no languages to reorder in this site group.', 'sagnis-admin' ) );
	}
}

/**
 * Worker: save default member role (hard-allowlisted inside Wave 1 service).
 *
 * @param int $uid Acting user ID (unused beyond gate; Wave 1 save helper validates role).
 * @return void
 */
function sagnis_multilingual_admin_do_save_default_role( $uid ) {
	unset( $uid );
	$role = sagnis_multilingual_admin_post_string( 'role' );
	$res  = sagnis_multilingual_save_default_member_role( $role );
	sagnis_multilingual_admin_flash_service_result( $res, __( 'Default member role saved.', 'sagnis-admin' ) );
}

/**
 * Worker: resync language blog `WPLANG` to registry locale.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_resync_wplang( $uid ) {
	$blog_id = isset( $_POST['blog_id'] ) ? absint( $_POST['blog_id'] ) : 0;
	$res     = sagnis_multilingual_resync_language_wplang( $blog_id, $uid );
	sagnis_multilingual_admin_flash_service_result( $res, __( 'Site WPLANG synchronized to the registry locale.', 'sagnis-admin' ) );
}

/**
 * Worker: retry core language pack download without touching registry or WPLANG.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_retry_pack( $uid ) {
	$blog_id = isset( $_POST['blog_id'] ) ? absint( $_POST['blog_id'] ) : 0;
	$lang    = $blog_id > 0 ? sagnis_multilingual_get_language_by_blog( $blog_id ) : null;
	if ( ! is_array( $lang ) ) {
		sagnis_multilingual_admin_add_notice( 'error', __( 'The selected language is not registered on this network.', 'sagnis-admin' ) );
		return;
	}
	$locale = (string) $lang['locale'];
	if ( 'en_US' === $locale ) {
		sagnis_multilingual_admin_add_notice( 'info', __( 'en_US uses built-in WordPress strings and does not need a language pack.', 'sagnis-admin' ) );
		return;
	}
	$can_cap = current_user_can( 'install_languages' ) || ( function_exists( 'is_super_admin' ) && is_super_admin( $uid ) );
	if ( ! $can_cap ) {
		sagnis_multilingual_admin_add_notice( 'error', __( 'You are not allowed to install language packs on this network.', 'sagnis-admin' ) );
		return;
	}
	if ( ! function_exists( 'wp_download_language_pack' ) ) {
		$tf = ABSPATH . 'wp-admin/includes/translation-install.php';
		if ( is_file( $tf ) ) {
			require_once $tf;
		}
	}
	$can_fs = function_exists( 'wp_can_install_language_pack' ) ? (bool) wp_can_install_language_pack() : true;
	if ( ! $can_fs || ! function_exists( 'wp_download_language_pack' ) ) {
		sagnis_multilingual_admin_add_notice( 'warning', __( 'Language pack installation is currently unavailable on this filesystem.', 'sagnis-admin' ) );
		return;
	}
	$res = wp_download_language_pack( $locale );
	if ( is_wp_error( $res ) ) {
		sagnis_multilingual_admin_add_notice( 'warning', $res->get_error_message() );
		return;
	}
	if ( true === $res || ( is_string( $res ) && '' !== $res ) ) {
		sagnis_multilingual_admin_add_notice( 'success', sprintf( __( 'Core language pack for %s downloaded.', 'sagnis-admin' ), $locale ) );
	} else {
		sagnis_multilingual_admin_add_notice( 'warning', sprintf( __( 'Core language pack for %s could not be downloaded.', 'sagnis-admin' ), $locale ) );
	}
}

/**
 * Worker: run non-blocking domain reachability diagnostic and flash result.
 *
 * Never mutates registry `active` or other settings.
 *
 * @param int $uid Acting user ID.
 * @return void
 */
function sagnis_multilingual_admin_do_reachability( $uid ) {
	$blog_id = isset( $_POST['blog_id'] ) ? absint( $_POST['blog_id'] ) : 0;
	$res     = sagnis_multilingual_check_language_reachability( $blog_id, $uid );
	if ( is_wp_error( $res ) ) {
		sagnis_multilingual_admin_add_notice( 'warning', $res->get_error_message() );
		return;
	}
	$code = isset( $res['http_code'] ) ? (int) $res['http_code'] : 0;
	$msg  = isset( $res['message'] ) ? (string) $res['message'] : '';
	$text = sprintf(
		/* translators: 1: reachability message, 2: HTTP status code. */
		__( 'Reachability result: %1$s (HTTP %2$d)', 'sagnis-admin' ),
		$msg,
		$code
	);
	if ( ! empty( $res['ok'] ) ) {
		sagnis_multilingual_admin_add_notice( 'info', $text );
	} else {
		sagnis_multilingual_admin_add_notice( 'warning', $text );
	}
}

/** @return void Admin-post entry for `sagnis_multilingual_create_group`. */
function sagnis_multilingual_admin_handle_create_group() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-create_group', 'sagnis_multilingual_admin_do_create_group' );
}

/** @return void Admin-post entry for `sagnis_multilingual_rename_group`. */
function sagnis_multilingual_admin_handle_rename_group() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-rename_group', 'sagnis_multilingual_admin_do_rename_group' );
}

/** @return void Admin-post entry for `sagnis_multilingual_reorder_groups`. */
function sagnis_multilingual_admin_handle_reorder_groups() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-reorder_groups', 'sagnis_multilingual_admin_do_reorder_groups' );
}

/** @return void Admin-post entry for `sagnis_multilingual_delete_group`. */
function sagnis_multilingual_admin_handle_delete_group() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-delete_group', 'sagnis_multilingual_admin_do_delete_group' );
}

/** @return void Admin-post entry for `sagnis_multilingual_set_group_default`. */
function sagnis_multilingual_admin_handle_set_group_default() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-set_group_default', 'sagnis_multilingual_admin_do_set_group_default' );
}

/** @return void Admin-post entry for `sagnis_multilingual_add_language`. */
function sagnis_multilingual_admin_handle_add_language() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-add_language', 'sagnis_multilingual_admin_do_add_language' );
}

/** @return void Admin-post entry for `sagnis_multilingual_toggle_language`. */
function sagnis_multilingual_admin_handle_toggle_language() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-toggle_language', 'sagnis_multilingual_admin_do_toggle_language' );
}

/** @return void Admin-post entry for `sagnis_multilingual_reorder_languages`. */
function sagnis_multilingual_admin_handle_reorder_languages() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-reorder_languages', 'sagnis_multilingual_admin_do_reorder_languages' );
}

/** @return void Admin-post entry for `sagnis_multilingual_save_default_role`. */
function sagnis_multilingual_admin_handle_save_default_role() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-save_default_role', 'sagnis_multilingual_admin_do_save_default_role' );
}

/** @return void Admin-post entry for `sagnis_multilingual_resync_wplang`. */
function sagnis_multilingual_admin_handle_resync_wplang() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-resync_wplang', 'sagnis_multilingual_admin_do_resync_wplang' );
}

/** @return void Admin-post entry for `sagnis_multilingual_retry_pack`. */
function sagnis_multilingual_admin_handle_retry_pack() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-retry_pack', 'sagnis_multilingual_admin_do_retry_pack' );
}

/** @return void Admin-post entry for `sagnis_multilingual_reachability`. */
function sagnis_multilingual_admin_handle_reachability() {
	sagnis_multilingual_admin_run_network_action( 'sagnis-multilingual-reachability', 'sagnis_multilingual_admin_do_reachability' );
}

// ---------------------------------------------------------------------------
// Network Admin settings screen renderers.
// ---------------------------------------------------------------------------

/**
 * Renders the full Network Admin Multilingual settings screen.
 *
 * @return void
 */
function sagnis_multilingual_admin_render_page() {
	if ( ! current_user_can( 'manage_network' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to manage multilingual settings.', 'sagnis-admin' ), 403 );
	}
	?>
	<div class="wrap sagnis-multilingual-settings">
		<h1><?php esc_html_e( 'Multilingual & Site Groups', 'sagnis-admin' ); ?></h1>
		<?php
		sagnis_multilingual_admin_render_notices();
		sagnis_multilingual_admin_render_groups_card();
		sagnis_multilingual_admin_render_languages_card();
		sagnis_multilingual_admin_render_add_language_card();
		sagnis_multilingual_admin_render_editorial_defaults_card();

		/**
		 * Fires at the bottom of the Network Admin Multilingual settings screen for extension cards.
		 *
		 * Zero arguments are passed to listeners (e.g. the #337 switcher/fallback settings card).
		 * Listeners read their own options and render self-contained cards and forms.
		 *
		 * @param mixed ...$args Zero arguments passed; extension callbacks read their own options.
		 */
		do_action( 'sagnis.multilingual_admin_settings_cards' );
		?>
	</div>
	<?php
}

/**
 * Renders the Site groups management card and its forms (no nested `<form>` tags).
 *
 * @return void
 */
function sagnis_multilingual_admin_render_groups_card() {
	$groups = sagnis_multilingual_get_site_groups();
	$post_action_url = admin_url( 'admin-post.php' );
	?>
	<h2><?php esc_html_e( 'Site groups', 'sagnis-admin' ); ?></h2>
	<p><?php esc_html_e( 'Site groups isolate language sets (for example a main brand group and a separate brand group). Deleting a group never deletes sites or posts.', 'sagnis-admin' ); ?></p>
	<table class="widefat striped">
		<thead>
			<tr>
				<th scope="col"><?php esc_html_e( 'Label', 'sagnis-admin' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Slug', 'sagnis-admin' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Default language', 'sagnis-admin' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Content languages', 'sagnis-admin' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Position', 'sagnis-admin' ); ?></th>
				<th scope="col"><?php esc_html_e( 'Actions', 'sagnis-admin' ); ?></th>
			</tr>
		</thead>
		<tbody>
			<?php if ( empty( $groups ) ) : ?>
				<tr><td colspan="6"><?php esc_html_e( 'No site groups found.', 'sagnis-admin' ); ?></td></tr>
			<?php endif; ?>
			<?php foreach ( $groups as $g_index => $g ) :
				$slug       = (string) $g['slug'];
				$langs_all  = sagnis_multilingual_get_languages( array( 'site_group' => $slug, 'active_only' => false ) );
				$langs_act  = sagnis_multilingual_get_languages( array( 'site_group' => $slug, 'active_only' => true ) );
				$lang_count = count( $langs_all );
				$rename_fid = 'sagnis-mt-group-rename-' . $slug;
				$def_fid    = 'sagnis-mt-group-default-' . $slug;
				$can_delete = ( 'default' !== $slug && 0 === $lang_count );
				?>
				<tr>
					<td>
						<label class="screen-reader-text" for="<?php echo esc_attr( 'sagnis-mt-label-' . $slug ); ?>"><?php esc_html_e( 'Group label', 'sagnis-admin' ); ?></label>
						<input type="text" id="<?php echo esc_attr( 'sagnis-mt-label-' . $slug ); ?>" name="label" value="<?php echo esc_attr( $g['label'] ); ?>" class="regular-text" required="required" form="<?php echo esc_attr( $rename_fid ); ?>" />
					</td>
					<td><code><?php echo esc_html( $slug ); ?></code></td>
					<td>
						<select name="locale" form="<?php echo esc_attr( $def_fid ); ?>" <?php disabled( empty( $langs_act ) ); ?>>
							<?php foreach ( $langs_act as $gl ) : ?>
								<option value="<?php echo esc_attr( $gl['locale'] ); ?>" <?php selected( $g['default_locale'], $gl['locale'] ); ?>><?php echo esc_html( sagnis_multilingual_admin_format_locale_label( $gl['locale'] ) ); ?></option>
							<?php endforeach; ?>
						</select>
						<button type="submit" class="button" form="<?php echo esc_attr( $def_fid ); ?>" <?php disabled( empty( $langs_act ) ); ?>><?php esc_html_e( 'Set default', 'sagnis-admin' ); ?></button>
						<?php if ( empty( $langs_all ) ) : ?>
							<p class="description"><?php esc_html_e( 'Add a language before setting a group default.', 'sagnis-admin' ); ?></p>
						<?php endif; ?>
					</td>
					<td><?php echo (int) $lang_count; ?></td>
					<td>
						<label class="screen-reader-text" for="<?php echo esc_attr( 'sagnis-mt-gpos-' . $slug ); ?>"><?php esc_html_e( 'Group position', 'sagnis-admin' ); ?></label>
						<input type="number" id="<?php echo esc_attr( 'sagnis-mt-gpos-' . $slug ); ?>" name="position[<?php echo esc_attr( $slug ); ?>]" value="<?php echo (int) ( $g_index + 1 ); ?>" min="1" step="1" class="small-text" form="sagnis-mt-reorder-groups-form" />
					</td>
					<td>
						<button type="submit" class="button" form="<?php echo esc_attr( $rename_fid ); ?>"><?php esc_html_e( 'Rename', 'sagnis-admin' ); ?></button>
						<?php if ( $can_delete ) : ?>
							<form method="post" action="<?php echo esc_url( $post_action_url ); ?>" style="display:inline-block">
								<input type="hidden" name="action" value="sagnis_multilingual_delete_group" />
								<input type="hidden" name="site_group" value="<?php echo esc_attr( $slug ); ?>" />
								<?php wp_nonce_field( 'sagnis-multilingual-delete_group', '_wpnonce', true, true ); ?>
								<button type="submit" class="button"><?php esc_html_e( 'Delete group', 'sagnis-admin' ); ?></button>
							</form>
						<?php else : ?>
							<button type="button" class="button" disabled="disabled" title="<?php esc_attr_e( 'Only empty non-default groups can be deleted.', 'sagnis-admin' ); ?>"><?php esc_html_e( 'Delete group', 'sagnis-admin' ); ?></button>
						<?php endif; ?>
					</td>
				</tr>
			<?php endforeach; ?>
		</tbody>
	</table>

	<?php foreach ( $groups as $g ) :
		$slug       = (string) $g['slug'];
		$rename_fid = 'sagnis-mt-group-rename-' . $slug;
		$def_fid    = 'sagnis-mt-group-default-' . $slug;
		?>
		<form id="<?php echo esc_attr( $rename_fid ); ?>" method="post" action="<?php echo esc_url( $post_action_url ); ?>">
			<input type="hidden" name="action" value="sagnis_multilingual_rename_group" />
			<input type="hidden" name="site_group" value="<?php echo esc_attr( $slug ); ?>" />
			<?php wp_nonce_field( 'sagnis-multilingual-rename_group', '_wpnonce', true, true ); ?>
		</form>
		<form id="<?php echo esc_attr( $def_fid ); ?>" method="post" action="<?php echo esc_url( $post_action_url ); ?>">
			<input type="hidden" name="action" value="sagnis_multilingual_set_group_default" />
			<input type="hidden" name="site_group" value="<?php echo esc_attr( $slug ); ?>" />
			<?php wp_nonce_field( 'sagnis-multilingual-set_group_default', '_wpnonce', true, true ); ?>
		</form>
	<?php endforeach; ?>

	<form id="sagnis-mt-reorder-groups-form" method="post" action="<?php echo esc_url( $post_action_url ); ?>">
		<input type="hidden" name="action" value="sagnis_multilingual_reorder_groups" />
		<?php wp_nonce_field( 'sagnis-multilingual-reorder_groups', '_wpnonce', true, true ); ?>
		<p class="submit"><button type="submit" class="button"><?php esc_html_e( 'Save group order', 'sagnis-admin' ); ?></button></p>
	</form>

	<h3><?php esc_html_e( 'Add site group', 'sagnis-admin' ); ?></h3>
	<form method="post" action="<?php echo esc_url( $post_action_url ); ?>">
		<input type="hidden" name="action" value="sagnis_multilingual_create_group" />
		<?php wp_nonce_field( 'sagnis-multilingual-create_group', '_wpnonce', true, true ); ?>
		<p>
			<label for="sagnis-mt-new-group-label"><?php esc_html_e( 'Label', 'sagnis-admin' ); ?></label><br />
			<input type="text" id="sagnis-mt-new-group-label" name="label" class="regular-text" required="required" />
		</p>
		<p>
			<label for="sagnis-mt-new-group-slug"><?php esc_html_e( 'Slug (optional)', 'sagnis-admin' ); ?></label><br />
			<input type="text" id="sagnis-mt-new-group-slug" name="slug" class="regular-text" pattern="[a-z0-9][a-z0-9_\-]{0,31}" />
			<span class="description"><?php esc_html_e( 'Lowercase letters, digits, hyphens or underscores (1–32 chars). Derived from the label when blank; immutable after creation.', 'sagnis-admin' ); ?></span>
		</p>
		<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Add site group', 'sagnis-admin' ); ?></button></p>
	</form>
	<hr />
	<?php
}

/**
 * Renders the Languages card grouped by site group, with topology/WPLANG/pack/status controls.
 *
 * @return void
 */
function sagnis_multilingual_admin_render_languages_card() {
	$groups           = sagnis_multilingual_get_site_groups();
	$post_action_url  = admin_url( 'admin-post.php' );
	$available_packs  = function_exists( 'get_available_languages' ) ? (array) get_available_languages() : array();
	?>
	<h2><?php esc_html_e( 'Content languages', 'sagnis-admin' ); ?></h2>
	<?php foreach ( $groups as $g ) :
		$slug  = (string) $g['slug'];
		$langs = sagnis_multilingual_get_languages( array( 'site_group' => $slug, 'active_only' => false ) );
		?>
		<h3><?php echo esc_html( $g['label'] ); ?> (<code><?php echo esc_html( $slug ); ?></code>)</h3>
		<?php if ( empty( $langs ) ) : ?>
			<p><?php esc_html_e( 'No languages in this group yet.', 'sagnis-admin' ); ?></p>
		<?php else : ?>
			<table class="widefat striped">
				<thead>
					<tr>
						<th scope="col"><?php esc_html_e( 'Position', 'sagnis-admin' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Language', 'sagnis-admin' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Site group', 'sagnis-admin' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Site', 'sagnis-admin' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Topology', 'sagnis-admin' ); ?></th>
						<th scope="col">WPLANG</th>
						<th scope="col"><?php esc_html_e( 'Core pack', 'sagnis-admin' ); ?></th>
						<th scope="col"><?php esc_html_e( 'Status', 'sagnis-admin' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<?php
					$lang_order_fid = 'sagnis-mt-lang-order-' . $slug;
					$default_bid    = sagnis_multilingual_get_group_default_blog_id( $slug );
					foreach ( $langs as $l_index => $lang ) :
						$bid    = (int) $lang['blog_id'];
						$active = ! empty( $lang['active'] );
						$locale = (string) $lang['locale'];
						?>
						<tr>
							<td>
								<label class="screen-reader-text" for="<?php echo esc_attr( 'sagnis-mt-lpos-' . $bid ); ?>"><?php esc_html_e( 'Language position', 'sagnis-admin' ); ?></label>
								<input type="number" id="<?php echo esc_attr( 'sagnis-mt-lpos-' . $bid ); ?>" name="position[<?php echo (int) $bid; ?>]" value="<?php echo (int) ( $l_index + 1 ); ?>" min="1" step="1" class="small-text" form="<?php echo esc_attr( $lang_order_fid ); ?>" />
							</td>
							<td><?php echo esc_html( sagnis_multilingual_admin_format_locale_label( $locale ) ); ?> <code><?php echo esc_html( $locale ); ?></code></td>
							<td><code><?php echo esc_html( (string) $lang['site_group'] ); ?></code></td>
							<td>
								<a href="<?php echo esc_url( get_admin_url( $bid ) ); ?>"><?php esc_html_e( 'Edit site dashboard', 'sagnis-admin' ); ?> (#<?php echo (int) $bid; ?>)</a>
								&middot;
								<a href="<?php echo esc_url( network_admin_url( 'site-info.php?id=' . $bid ) ); ?>"><?php esc_html_e( 'Site info', 'sagnis-admin' ); ?></a>
							</td>
							<td>
								<?php if ( 'path' === $lang['topology'] ) : ?>
									<?php esc_html_e( 'Subdirectory', 'sagnis-admin' ); ?>
									<code><?php echo esc_html( (string) $lang['domain'] . (string) $lang['path'] ); ?></code>
								<?php elseif ( 'subdomain' === $lang['topology'] ) : ?>
									<?php esc_html_e( 'Subdomain', 'sagnis-admin' ); ?>
									<code><?php echo esc_html( (string) $lang['domain'] ); ?></code>
								<?php else : ?>
									<?php esc_html_e( 'Custom domain', 'sagnis-admin' ); ?>
									<code><?php echo esc_html( (string) $lang['domain'] ); ?></code>
								<?php endif; ?>
								<br />
								<form method="post" action="<?php echo esc_url( $post_action_url ); ?>" style="display:inline-block;margin-top:4px">
									<input type="hidden" name="action" value="sagnis_multilingual_reachability" />
									<input type="hidden" name="blog_id" value="<?php echo (int) $bid; ?>" />
									<?php wp_nonce_field( 'sagnis-multilingual-reachability', '_wpnonce', true, true ); ?>
									<button type="submit" class="button button-small"><?php esc_html_e( 'Check reachability', 'sagnis-admin' ); ?></button>
								</form>
							</td>
							<td>
								<?php $wplang = sagnis_multilingual_verify_wplang_consistency( $bid ); ?>
								<?php if ( is_wp_error( $wplang ) ) : ?>
									<span class="description"><?php echo esc_html( $wplang->get_error_message() ); ?></span>
								<?php elseif ( ! empty( $wplang['consistent'] ) ) : ?>
									<span><?php esc_html_e( 'Consistent', 'sagnis-admin' ); ?></span>
								<?php else : ?>
									<strong><?php esc_html_e( 'WPLANG mismatch', 'sagnis-admin' ); ?></strong>
									<span class="description">(<?php echo esc_html( (string) $wplang['site_wplang'] ); ?>)</span>
									<form method="post" action="<?php echo esc_url( $post_action_url ); ?>" style="display:inline-block">
										<input type="hidden" name="action" value="sagnis_multilingual_resync_wplang" />
										<input type="hidden" name="blog_id" value="<?php echo (int) $bid; ?>" />
										<?php wp_nonce_field( 'sagnis-multilingual-resync_wplang', '_wpnonce', true, true ); ?>
										<button type="submit" class="button button-small"><?php esc_html_e( 'Sync WPLANG', 'sagnis-admin' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( 'en_US' === $locale || in_array( $locale, $available_packs, true ) ) : ?>
									<?php esc_html_e( 'Core language pack installed', 'sagnis-admin' ); ?>
								<?php else : ?>
									<strong><?php esc_html_e( 'Core language pack missing', 'sagnis-admin' ); ?></strong>
									<form method="post" action="<?php echo esc_url( $post_action_url ); ?>" style="display:inline-block">
										<input type="hidden" name="action" value="sagnis_multilingual_retry_pack" />
										<input type="hidden" name="blog_id" value="<?php echo (int) $bid; ?>" />
										<?php wp_nonce_field( 'sagnis-multilingual-retry_pack', '_wpnonce', true, true ); ?>
										<button type="submit" class="button button-small"><?php esc_html_e( 'Download core language pack', 'sagnis-admin' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
							<td>
								<?php if ( $active ) : ?>
									<strong><?php esc_html_e( 'Active', 'sagnis-admin' ); ?></strong>
								<?php else : ?>
									<?php esc_html_e( 'Inactive', 'sagnis-admin' ); ?>
								<?php endif; ?>
								<br />
								<?php if ( 1 === $bid ) : ?>
									<span class="description"><?php esc_html_e( 'Main site language stays active.', 'sagnis-admin' ); ?></span>
								<?php elseif ( $active && (int) $default_bid === $bid ) : ?>
									<span class="description"><?php esc_html_e( 'Group default language stays active.', 'sagnis-admin' ); ?></span>
								<?php else : ?>
									<form method="post" action="<?php echo esc_url( $post_action_url ); ?>" style="display:inline-block">
										<input type="hidden" name="action" value="sagnis_multilingual_toggle_language" />
										<input type="hidden" name="blog_id" value="<?php echo (int) $bid; ?>" />
										<input type="hidden" name="active" value="<?php echo $active ? '0' : '1'; ?>" />
										<?php wp_nonce_field( 'sagnis-multilingual-toggle_language', '_wpnonce', true, true ); ?>
										<button type="submit" class="button button-small"><?php echo $active ? esc_html__( 'Deactivate', 'sagnis-admin' ) : esc_html__( 'Activate', 'sagnis-admin' ); ?></button>
									</form>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
			<form id="<?php echo esc_attr( $lang_order_fid ); ?>" method="post" action="<?php echo esc_url( $post_action_url ); ?>">
				<input type="hidden" name="action" value="sagnis_multilingual_reorder_languages" />
				<input type="hidden" name="site_group" value="<?php echo esc_attr( $slug ); ?>" />
				<?php wp_nonce_field( 'sagnis-multilingual-reorder_languages', '_wpnonce', true, true ); ?>
				<p class="submit"><button type="submit" class="button"><?php esc_html_e( 'Save language order', 'sagnis-admin' ); ?></button></p>
			</form>
		<?php endif; ?>
	<?php endforeach; ?>
	<hr />
	<?php
}

/**
 * Returns the dropdown locale choices for Add Language (curated + installed + filter).
 *
 * @return string[] Sanitized canonical locale codes.
 */
function sagnis_multilingual_admin_add_language_locale_choices() {
	$base = array( 'en_US' );
	if ( function_exists( 'sagnis_multilingual_get_curated_locales' ) ) {
		$base = array_merge( $base, (array) sagnis_multilingual_get_curated_locales() );
	}
	if ( function_exists( 'get_available_languages' ) ) {
		$base = array_merge( $base, (array) get_available_languages() );
	}
	$base = array_values( array_unique( $base ) );
	$clean = array();
	foreach ( $base as $loc ) {
		if ( is_string( $loc ) && preg_match( '/^[a-z]{2,3}(?:_[A-Z]{2})?$/D', $loc ) ) {
			$clean[ $loc ] = $loc;
		}
	}
	if ( ! isset( $clean['en_US'] ) ) {
		array_unshift( $clean, 'en_US' );
	}
	return array_values( $clean );
}

/**
 * Renders the Add language card with topology fields and static DNS/TLS checklist.
 *
 * @return void
 */
function sagnis_multilingual_admin_render_add_language_card() {
	$groups          = sagnis_multilingual_get_site_groups();
	$locale_choices  = sagnis_multilingual_admin_add_language_locale_choices();
	$post_action_url = admin_url( 'admin-post.php' );
	?>
	<h2><?php esc_html_e( 'Add language', 'sagnis-admin' ); ?></h2>
	<form method="post" action="<?php echo esc_url( $post_action_url ); ?>">
		<input type="hidden" name="action" value="sagnis_multilingual_add_language" />
		<?php wp_nonce_field( 'sagnis-multilingual-add_language', '_wpnonce', true, true ); ?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="sagnis-mt-add-group"><?php esc_html_e( 'Site group', 'sagnis-admin' ); ?></label></th>
				<td>
					<select id="sagnis-mt-add-group" name="site_group" required="required">
						<?php foreach ( $groups as $g ) : ?>
							<option value="<?php echo esc_attr( $g['slug'] ); ?>"><?php echo esc_html( $g['label'] ); ?> (<?php echo esc_html( $g['slug'] ); ?>)</option>
						<?php endforeach; ?>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sagnis-mt-add-locale"><?php esc_html_e( 'Language / locale', 'sagnis-admin' ); ?></label></th>
				<td>
					<select id="sagnis-mt-add-locale" name="locale">
						<?php foreach ( $locale_choices as $loc ) : ?>
							<option value="<?php echo esc_attr( $loc ); ?>" <?php selected( 'de_DE', $loc ); ?>><?php echo esc_html( sagnis_multilingual_admin_format_locale_label( $loc ) ); ?></option>
						<?php endforeach; ?>
					</select>
					<p>
						<label for="sagnis-mt-add-locale-custom"><?php esc_html_e( 'Custom locale code (optional — overrides dropdown above, e.g. fr_CA)', 'sagnis-admin' ); ?></label>
						<input type="text" id="sagnis-mt-add-locale-custom" name="locale_custom" class="small-text" pattern="[a-z]{2,3}(_[A-Z]{2})?" style="width:8em" />
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sagnis-mt-add-topology"><?php esc_html_e( 'Topology', 'sagnis-admin' ); ?></label></th>
				<td>
					<select id="sagnis-mt-add-topology" name="topology">
						<option value="path" selected="selected"><?php esc_html_e( 'Subdirectory (/xx/)', 'sagnis-admin' ); ?></option>
						<option value="subdomain"><?php esc_html_e( 'Subdomain de.example.com', 'sagnis-admin' ); ?></option>
						<option value="domain"><?php esc_html_e( 'Custom domain', 'sagnis-admin' ); ?></option>
					</select>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sagnis-mt-add-custom-value"><?php esc_html_e( 'Custom topology value', 'sagnis-admin' ); ?></label></th>
				<td>
					<input type="text" id="sagnis-mt-add-custom-value" name="custom_value" class="regular-text" />
					<p class="description"><?php esc_html_e( 'Path slug / subdomain label / custom domain host — leave blank for default from locale', 'sagnis-admin' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="sagnis-mt-add-title"><?php esc_html_e( 'Site title override', 'sagnis-admin' ); ?></label></th>
				<td>
					<input type="text" id="sagnis-mt-add-title" name="title" class="regular-text" />
					<p class="description"><?php esc_html_e( 'Optional. Defaults to network site name plus language label when left blank.', 'sagnis-admin' ); ?></p>
				</td>
			</tr>
		</table>
		<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Add language', 'sagnis-admin' ); ?></button></p>
	</form>
	<div class="notice notice-info inline">
		<p><strong><?php esc_html_e( 'DNS and TLS checklist (required before subdomain or custom-domain sites can be reached)', 'sagnis-admin' ); ?></strong></p>
		<ul>
			<li><?php esc_html_e( 'Subdirectory (/de/) works immediately without DNS changes on the main domain.', 'sagnis-admin' ); ?></li>
			<li><?php esc_html_e( 'Subdomain: point an A or CNAME DNS record (or wildcard record) for the subdomain to this server, issue a TLS certificate covering it (or a wildcard cert), and point the web-server vhost to Sagnis.', 'sagnis-admin' ); ?></li>
			<li><?php esc_html_e( 'Custom domain: point A / AAAA / CNAME records to this server, install a TLS certificate covering the domain, and allow DNS propagation before switching visitors.', 'sagnis-admin' ); ?></li>
			<li><?php esc_html_e( 'Sagnis does not automate DNS records or TLS certificate issuance. Use Check reachability on a language row after DNS propagates; reachability results never change active status.', 'sagnis-admin' ); ?></li>
		</ul>
	</div>
	<hr />
	<?php
}

/**
 * Renders the Editorial defaults card (default member role allowlist).
 *
 * @return void
 */
function sagnis_multilingual_admin_render_editorial_defaults_card() {
	$current_role = sagnis_multilingual_get_default_member_role();
	?>
	<h2><?php esc_html_e( 'Editorial defaults', 'sagnis-admin' ); ?></h2>
	<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
		<input type="hidden" name="action" value="sagnis_multilingual_save_default_role" />
		<?php wp_nonce_field( 'sagnis-multilingual-save_default_role', '_wpnonce', true, true ); ?>
		<p>
			<label for="sagnis-mt-default-role"><?php esc_html_e( 'Default member role on target blogs', 'sagnis-admin' ); ?></label>
			<select id="sagnis-mt-default-role" name="role">
				<option value="editor" <?php selected( $current_role, 'editor' ); ?>><?php esc_html_e( 'Editor', 'sagnis-admin' ); ?></option>
				<option value="author" <?php selected( $current_role, 'author' ); ?>><?php esc_html_e( 'Author', 'sagnis-admin' ); ?></option>
				<option value="contributor" <?php selected( $current_role, 'contributor' ); ?>><?php esc_html_e( 'Contributor', 'sagnis-admin' ); ?></option>
			</select>
		</p>
		<p class="description"><?php esc_html_e( 'Applied when non-super-admin users create or link translations on a language blog they do not belong to. Never grants Administrator or super-admin.', 'sagnis-admin' ); ?></p>
		<p class="submit"><button type="submit" class="button button-primary"><?php esc_html_e( 'Save editorial defaults', 'sagnis-admin' ); ?></button></p>
	</form>
	<?php
}

// ---------------------------------------------------------------------------
// Editor metabox (HTML5 external forms — zero nested `<form>` tags).
// ---------------------------------------------------------------------------

/**
 * Whether the current blog belongs to a language in a site group with >= 2 languages.
 *
 * Uses static-cached registry reads only (`get_languages` issues no SQL).
 *
 * @param int|null $blog_id Blog ID (default current blog).
 * @return bool
 */
function sagnis_multilingual_admin_group_has_multiple_languages( $blog_id = null ) {
	$lang = sagnis_multilingual_get_language_by_blog( $blog_id );
	if ( ! is_array( $lang ) || empty( $lang['site_group'] ) ) {
		return false;
	}
	$langs = sagnis_multilingual_get_languages( array( 'site_group' => (string) $lang['site_group'], 'active_only' => false ) );
	return count( $langs ) >= 2;
}

/**
 * Registers the Translations metabox on linkable post types where multilingual is active.
 *
 * @param string      $post_type Current screen post type (unused; registers for all linkable types).
 * @param WP_Post|null $post      Current post object (unused).
 * @return void
 */
function sagnis_multilingual_admin_register_metaboxes( $post_type = '', $post = null ) {
	unset( $post_type, $post );
	if ( ! sagnis_multilingual_admin_group_has_multiple_languages() ) {
		return;
	}
	foreach ( sagnis_multilingual_get_linkable_post_types() as $pt ) {
		if ( function_exists( 'post_type_exists' ) && ! post_type_exists( $pt ) ) {
			continue;
		}
		add_meta_box(
			'sagnis-multilingual-translations',
			__( 'Translations', 'sagnis-admin' ),
			'sagnis_multilingual_admin_render_metabox',
			$pt,
			'side',
			'default'
		);
	}
}

/**
 * Builds deterministic external form IDs for an editor action on a target language blog.
 *
 * @param string $kind        Form kind (`create`, `duplicate`, `link_existing`, `unlink`).
 * @param int    $source_post_id Source post ID.
 * @param int    $target_blog_id Target blog ID.
 * @return string Deterministic form HTML `id` attribute value.
 */
function sagnis_multilingual_admin_metabox_form_id( $kind, $source_post_id, $target_blog_id ) {
	return 'sagnis-mt-' . (string) $kind . '-' . (int) $source_post_id . '-' . (int) $target_blog_id;
}

/**
 * Queries up to 50 recent non-linked candidate posts on a target blog of the same post type.
 *
 * Runs 1 direct prefixed `$wpdb` query (no `switch_to_blog`) using a correlated `NOT EXISTS`
 * subquery on the network link table so already-linked posts are omitted. Excludes `trash`,
 * `auto-draft`, and `inherit` rows.
 *
 * @param int    $target_blog_id Target blog ID.
 * @param string $post_type      Source post type.
 * @return array[] Sequential list of `array( 'ID' => int, 'post_title' => string, 'post_status' => string )`.
 */
function sagnis_multilingual_admin_get_link_candidates( $target_blog_id, $post_type, $viewer_id = 0 ) {
	global $wpdb;
	$target_blog_id = (int) $target_blog_id;
	$post_type      = (string) $post_type;
	if ( $target_blog_id < 1 || '' === $post_type || ! is_object( $wpdb ) ) {
		return array();
	}
	$posts_table = $wpdb->get_blog_prefix( $target_blog_id ) . 'posts';
	$links_table = sagnis_multilingual_links_table();
	if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $posts_table ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $links_table ) ) {
		return array();
	}
	$visibility_sql = '';
	$prepare_args   = array( $post_type );
	if ( $viewer_id > 0 && ! ( function_exists( 'is_super_admin' ) && is_super_admin( $viewer_id ) ) && ( ! function_exists( 'is_user_member_of_blog' ) || ! is_user_member_of_blog( $viewer_id, $target_blog_id ) ) ) {
		// Non-members of target blog only see published candidates or their own posts (never others' private/draft titles).
		$visibility_sql = ' AND ( p.post_status = %s OR p.post_author = %d )';
		$prepare_args[] = 'publish';
		$prepare_args[] = (int) $viewer_id;
	}
	$prepare_args[] = $target_blog_id;
	$sql = $wpdb->prepare(
		"SELECT p.ID, p.post_title, p.post_status FROM {$posts_table} p WHERE p.post_type = %s AND p.post_status NOT IN ('trash', 'auto-draft', 'inherit')" . $visibility_sql . " AND NOT EXISTS ( SELECT 1 FROM {$links_table} l WHERE l.blog_id = %d AND l.post_id = p.ID ) ORDER BY p.ID DESC LIMIT 50",
		$prepare_args
	);
	$prev = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		$rows = $wpdb->get_results( $sql );
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}
	if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
		return array();
	}
	$out = array();
	foreach ( $rows as $row ) {
		$arr = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
		if ( empty( $arr['ID'] ) ) {
			continue;
		}
		$out[] = array(
			'ID'          => (int) $arr['ID'],
			'post_title'  => isset( $arr['post_title'] ) ? (string) $arr['post_title'] : '',
			'post_status' => isset( $arr['post_status'] ) ? (string) $arr['post_status'] : '',
		);
	}
	return $out;
}

/**
 * Renders the Translations metabox body (contains NO `<form>` elements).
 *
 * All buttons and link-existing controls use HTML5 `form="<id>"` attributes referencing
 * external `<form>` elements rendered on `admin_footer` at priority 20.
 *
 * @param WP_Post     $post    Source post object.
 * @param array|mixed $metabox Metabox context array (unused).
 * @return void
 */
function sagnis_multilingual_admin_render_metabox( $post, $metabox = null ) {
	unset( $metabox );
	if ( ! is_object( $post ) || empty( $post->ID ) ) {
		return;
	}
	$current_blog_id = (int) get_current_blog_id();
	$cur_lang        = sagnis_multilingual_get_language_by_blog( $current_blog_id );
	if ( ! is_array( $cur_lang ) || ! sagnis_multilingual_admin_group_has_multiple_languages( $current_blog_id ) ) {
		return;
	}
	$site_group   = (string) $cur_lang['site_group'];
	$registry     = sagnis_multilingual_get_registry();
	$group_label  = isset( $registry['groups'][ $site_group ]['label'] ) ? (string) $registry['groups'][ $site_group ]['label'] : $site_group;
	$post_id      = (int) $post->ID;
	$post_type    = isset( $post->post_type ) ? (string) $post->post_type : 'post';
	$group_langs  = sagnis_multilingual_get_languages( array( 'site_group' => $site_group, 'active_only' => false ) );
	$translations = sagnis_multilingual_get_translations( $current_blog_id, $post_id, array( 'published_only' => false, 'with_urls' => false ) );
	?>
	<div class="sagnis-mt-metabox">
		<p>
			<strong><?php esc_html_e( 'This blog language:', 'sagnis-admin' ); ?></strong>
			<?php echo esc_html( sagnis_multilingual_admin_format_locale_label( (string) $cur_lang['locale'] ) ); ?>
			<code><?php echo esc_html( (string) $cur_lang['locale'] ); ?></code><br />
			<strong><?php esc_html_e( 'Site group:', 'sagnis-admin' ); ?></strong>
			<?php echo esc_html( $group_label ); ?> (<code><?php echo esc_html( $site_group ); ?></code>)
		</p>
		<?php foreach ( $group_langs as $lang ) :
			$bid = (int) $lang['blog_id'];
			if ( $bid === $current_blog_id ) {
				continue;
			}
			$active = ! empty( $lang['active'] );
			$linked = isset( $translations[ $bid ] ) && is_array( $translations[ $bid ] ) ? $translations[ $bid ] : null;
			if ( null === $linked && ! $active ) {
				continue;
			}
			$locale_label = sagnis_multilingual_admin_format_locale_label( (string) $lang['locale'] );
			?>
			<div class="sagnis-mt-metabox-lang" style="margin-bottom:14px;border-top:1px solid #dcdcde;padding-top:8px">
				<p style="margin:4px 0">
					<strong><?php echo esc_html( $locale_label ); ?></strong> <code><?php echo esc_html( (string) $lang['locale'] ); ?></code>
					<?php if ( ! $active ) : ?>
						<em>(<?php esc_html_e( 'Language inactive', 'sagnis-admin' ); ?>)</em>
					<?php endif; ?>
				</p>
				<?php if ( null !== $linked ) :
					$linked_pid = (int) $linked['post_id'];
					$status     = isset( $linked['status'] ) ? (string) $linked['status'] : '';
					$edit_url   = sagnis_multilingual_admin_edit_url( $bid, $linked_pid );
					$unlink_fid = sagnis_multilingual_admin_metabox_form_id( 'unlink', $post_id, $bid );
					?>
					<p style="margin:4px 0">
						<?php esc_html_e( 'Status:', 'sagnis-admin' ); ?>
						<strong><?php echo esc_html( sagnis_multilingual_admin_post_status_label( $status ) ); ?></strong>
					</p>
					<p style="margin:4px 0">
						<a class="button" href="<?php echo esc_url( $edit_url ); ?>"><?php esc_html_e( 'Edit', 'sagnis-admin' ); ?></a>
						<button type="submit" form="<?php echo esc_attr( $unlink_fid ); ?>" class="button"><?php esc_html_e( 'Unlink', 'sagnis-admin' ); ?></button>
					</p>
					<?php if ( 'trash' === $status ) : ?>
						<p class="description"><?php esc_html_e( 'Unlink before creating a fresh copy.', 'sagnis-admin' ); ?></p>
					<?php endif; ?>
				<?php else :
					$create_fid = sagnis_multilingual_admin_metabox_form_id( 'create', $post_id, $bid );
					$dup_fid    = sagnis_multilingual_admin_metabox_form_id( 'duplicate', $post_id, $bid );
					$link_fid   = sagnis_multilingual_admin_metabox_form_id( 'link_existing', $post_id, $bid );
					$candidates = sagnis_multilingual_admin_get_link_candidates( $bid, $post_type, get_current_user_id() );
					?>
					<p style="margin:4px 0">
						<button type="submit" form="<?php echo esc_attr( $create_fid ); ?>" class="button"><?php esc_html_e( 'Create translation', 'sagnis-admin' ); ?></button>
						<button type="submit" form="<?php echo esc_attr( $dup_fid ); ?>" class="button"><?php esc_html_e( 'Duplicate from source', 'sagnis-admin' ); ?></button>
					</p>
					<div class="sagnis-mt-link-existing" style="margin-top:6px">
						<label for="<?php echo esc_attr( 'sagnis-mt-sel-' . $bid ); ?>" class="screen-reader-text"><?php esc_html_e( 'Link existing post', 'sagnis-admin' ); ?></label>
						<select id="<?php echo esc_attr( 'sagnis-mt-sel-' . $bid ); ?>" name="existing_post_id" form="<?php echo esc_attr( $link_fid ); ?>" style="max-width:100%;width:100%">
							<option value="">&mdash;</option>
							<?php foreach ( $candidates as $cand ) :
								$ctitle = '' !== $cand['post_title'] ? $cand['post_title'] : __( '(no title)', 'sagnis-admin' );
								$clabel = sprintf(
									/* translators: 1: post title, 2: post ID, 3: post status label. */
									__( '%1$s (%2$d) — %3$s', 'sagnis-admin' ),
									$ctitle,
									(int) $cand['ID'],
									sagnis_multilingual_admin_post_status_label( $cand['post_status'] )
								);
								?>
								<option value="<?php echo (int) $cand['ID']; ?>"><?php echo esc_html( $clabel ); ?></option>
							<?php endforeach; ?>
						</select>
						<p style="margin:4px 0">
							<label for="<?php echo esc_attr( 'sagnis-mt-man-' . $bid ); ?>" class="screen-reader-text"><?php esc_html_e( 'Manual post ID (optional)', 'sagnis-admin' ); ?></label>
							<input type="number" id="<?php echo esc_attr( 'sagnis-mt-man-' . $bid ); ?>" name="existing_post_id_manual" form="<?php echo esc_attr( $link_fid ); ?>" min="1" step="1" class="small-text" placeholder="<?php esc_attr_e( 'Post ID', 'sagnis-admin' ); ?>" style="width:6em" />
							<button type="submit" form="<?php echo esc_attr( $link_fid ); ?>" class="button"><?php esc_html_e( 'Link existing post', 'sagnis-admin' ); ?></button>
						</p>
					</div>
				<?php endif; ?>
			</div>
		<?php endforeach; ?>
		<p class="description"><?php esc_html_e( 'Duplicate copies title, content, and excerpt once into a new draft — later edits stay independent. It never auto-publishes and does not copy featured images, media library items, custom fields, or SEO meta. Create translation inserts a draft with the source title and empty content.', 'sagnis-admin' ); ?></p>
		<p class="description"><?php esc_html_e( 'Unlink removes translation grouping only — posts are never deleted or trashed by unlinking. Only languages in the same site group are offered here.', 'sagnis-admin' ); ?></p>
	</div>
	<?php
}

/**
 * Renders one external `<form>` for an editor metabox action (only hidden fields inside).
 *
 * @param string $form_id      External form HTML ID.
 * @param string $action_slug  `admin_post_{$action_slug}` action value.
 * @param string $nonce_action Nonce action verified by handler.
 * @param array  $fields       Map of hidden field name => scalar value.
 * @param string $confirm_msg  Optional JS confirm message (rendered safely via wp_json_encode + esc_attr).
 * @return void
 */
function sagnis_multilingual_admin_render_external_form( $form_id, $action_slug, $nonce_action, $fields, $confirm_msg = '' ) {
	$onsubmit = '';
	if ( '' !== (string) $confirm_msg ) {
		$js = 'return confirm(' . wp_json_encode( (string) $confirm_msg ) . ');';
		$onsubmit = ' onsubmit="' . esc_attr( $js ) . '"';
	}
	?>
	<form id="<?php echo esc_attr( $form_id ); ?>" method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>"<?php echo $onsubmit; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Built with wp_json_encode and esc_attr above. ?>>
		<input type="hidden" name="action" value="<?php echo esc_attr( $action_slug ); ?>" />
		<?php foreach ( $fields as $fname => $fval ) : ?>
			<input type="hidden" name="<?php echo esc_attr( $fname ); ?>" value="<?php echo esc_attr( (string) $fval ); ?>" />
		<?php endforeach; ?>
		<?php wp_nonce_field( $nonce_action, '_wpnonce', true, true ); ?>
	</form>
	<?php
}

/**
 * `admin_footer` (priority 20) callback rendering all external metabox forms outside `<form id="post">`.
 *
 * @return void
 */
function sagnis_multilingual_admin_render_editor_forms() {
	if ( ! function_exists( 'get_current_screen' ) || ! function_exists( 'is_admin' ) || ! is_admin() ) {
		return;
	}
	$screen = get_current_screen();
	if ( ! is_object( $screen ) || ! isset( $screen->base ) || 'post' !== $screen->base ) {
		return;
	}
	$post_type = isset( $screen->post_type ) ? (string) $screen->post_type : '';
	if ( '' === $post_type || ! in_array( $post_type, sagnis_multilingual_get_linkable_post_types(), true ) ) {
		return;
	}
	if ( ! sagnis_multilingual_admin_group_has_multiple_languages() ) {
		return;
	}
	global $post;
	if ( ! is_object( $post ) || empty( $post->ID ) ) {
		return;
	}
	$current_blog_id = (int) get_current_blog_id();
	$cur_lang        = sagnis_multilingual_get_language_by_blog( $current_blog_id );
	if ( ! is_array( $cur_lang ) ) {
		return;
	}
	$site_group  = (string) $cur_lang['site_group'];
	$post_id     = (int) $post->ID;
	$group_langs = sagnis_multilingual_get_languages( array( 'site_group' => $site_group, 'active_only' => false ) );
	$translations = sagnis_multilingual_get_translations( $current_blog_id, $post_id, array( 'published_only' => false, 'with_urls' => false ) );

	$base_fields = array(
		'source_blog_id' => $current_blog_id,
		'source_post_id' => $post_id,
	);

	foreach ( $group_langs as $lang ) {
		$bid = (int) $lang['blog_id'];
		if ( $bid === $current_blog_id ) {
			continue;
		}
		$linked = isset( $translations[ $bid ] ) && is_array( $translations[ $bid ] ) ? $translations[ $bid ] : null;
		if ( null !== $linked ) {
			$fid = sagnis_multilingual_admin_metabox_form_id( 'unlink', $post_id, $bid );
			sagnis_multilingual_admin_render_external_form(
				$fid,
				'sagnis_multilingual_unlink_translation',
				'sagnis-multilingual-unlink-translation',
				$base_fields + array(
					'target_blog_id' => $bid,
					'target_post_id' => (int) $linked['post_id'],
				),
				__( 'Unlink these translations? Posts are not deleted.', 'sagnis-admin' )
			);
			continue;
		}
		if ( empty( $lang['active'] ) ) {
			continue;
		}
		sagnis_multilingual_admin_render_external_form(
			sagnis_multilingual_admin_metabox_form_id( 'create', $post_id, $bid ),
			'sagnis_multilingual_create_translation',
			'sagnis-multilingual-create-translation',
			$base_fields + array(
				'target_blog_id' => $bid,
				'mode'           => 'create',
			)
		);
		sagnis_multilingual_admin_render_external_form(
			sagnis_multilingual_admin_metabox_form_id( 'duplicate', $post_id, $bid ),
			'sagnis_multilingual_create_translation',
			'sagnis-multilingual-create-translation',
			$base_fields + array(
				'target_blog_id' => $bid,
				'mode'           => 'duplicate',
			)
		);
		sagnis_multilingual_admin_render_external_form(
			sagnis_multilingual_admin_metabox_form_id( 'link_existing', $post_id, $bid ),
			'sagnis_multilingual_link_existing',
			'sagnis-multilingual-link-existing',
			$base_fields + array(
				'target_blog_id' => $bid,
			)
		);
	}
}

// ---------------------------------------------------------------------------
// Editor capability, membership, and link action handlers.
// ---------------------------------------------------------------------------

/**
 * Enforces POST method, nonce, and a logged-in user ID for editor actions.
 *
 * @param string $nonce_action Expected nonce action.
 * @return int Acting user ID (> 0).
 */
function sagnis_multilingual_admin_editor_guard( $nonce_action ) {
	$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( (string) $_SERVER['REQUEST_METHOD'] ) : '';
	if ( 'POST' !== $method ) {
		wp_die( esc_html__( 'Translation link actions require a POST request.', 'sagnis-admin' ), 405 );
	}
	check_admin_referer( $nonce_action );
	$uid = (int) get_current_user_id();
	if ( $uid < 1 ) {
		wp_die( esc_html__( 'You must be logged in to link translations.', 'sagnis-admin' ), 403 );
	}
	return $uid;
}

/**
 * Shared failure path: store an error flash notice for source blog and redirect to source editor (exits).
 *
 * @param string $message         Notice message.
 * @param int    $source_blog_id  Source blog ID.
 * @param int    $source_post_id  Source post ID.
 * @return void (exits)
 */
function sagnis_multilingual_admin_fail_editor_redirect( $message, $source_blog_id, $source_post_id ) {
	sagnis_multilingual_admin_add_notice( 'error', (string) $message, $source_blog_id );
	sagnis_multilingual_admin_redirect_to_post_editor( (int) $source_blog_id, (int) $source_post_id );
}

/**
 * Shared validation preamble for Create/Duplicate and Link existing handlers.
 *
 * Checks source/target same-group pair validity, `edit_post` on source post, and target membership
 * with the source post type's edit/create primitive capabilities.
 *
 * @param int $source_blog_id Source blog ID.
 * @param int $source_post_id Source post ID.
 * @param int $target_blog_id Target blog ID.
 * @param int $uid            Acting user ID.
 * @return array|WP_Error Pair info array or WP_Error to report via `fail_editor_redirect`.
 */
function sagnis_multilingual_admin_validate_editor_link_request( $source_blog_id, $source_post_id, $target_blog_id, $uid ) {
	$pair = sagnis_multilingual_admin_validate_editor_pair( $source_blog_id, $source_post_id, $target_blog_id, true );
	if ( is_wp_error( $pair ) ) {
		return $pair;
	}
	if ( ! sagnis_multilingual_admin_user_can_edit_on_blog( $source_blog_id, $uid, $source_post_id ) ) {
		return new WP_Error( 'sagnis_multilingual_source_permission_denied', __( 'You do not have permission to edit the source post.', 'sagnis-admin' ) );
	}
	$pt = isset( $pair['source_post']->post_type ) ? (string) $pair['source_post']->post_type : '';
	$membership = sagnis_multilingual_admin_ensure_target_membership( $target_blog_id, $uid, $pt );
	if ( is_wp_error( $membership ) ) {
		return $membership;
	}
	return $pair;
}

/**
 * Redirects to a post editor URL on a specific blog and exits.
 *
 * @param int $blog_id Blog ID.
 * @param int $post_id Post ID.
 * @return void (exits)
 */
function sagnis_multilingual_admin_redirect_to_post_editor( $blog_id, $post_id ) {
	$url = ( (int) $blog_id > 0 && (int) $post_id > 0 )
		? sagnis_multilingual_admin_edit_url( (int) $blog_id, (int) $post_id )
		: admin_url( 'edit.php' );
	wp_safe_redirect( $url );
	exit;
}

/**
 * Validates source/target registry languages, same-group boundary, and source post object.
 *
 * Capability checks are performed by callers with `user_can` inside blog contexts.
 *
 * @param int  $source_blog_id Source blog ID.
 * @param int  $source_post_id Source post ID.
 * @param int  $target_blog_id Target blog ID.
 * @param bool $require_active Whether target language must be active.
 * @return array|WP_Error Array with `source_language`, `target_language`, `source_post` or WP_Error.
 */
function sagnis_multilingual_admin_validate_editor_pair( $source_blog_id, $source_post_id, $target_blog_id, $require_active = true ) {
	$source_blog_id = (int) $source_blog_id;
	$source_post_id = (int) $source_post_id;
	$target_blog_id = (int) $target_blog_id;
	if ( $source_blog_id < 1 || $source_post_id < 1 || $target_blog_id < 1 || $source_blog_id === $target_blog_id ) {
		return new WP_Error( 'sagnis_multilingual_invalid_ids', __( 'Select a different target language site to link a translation.', 'sagnis-admin' ) );
	}
	$src_lang = sagnis_multilingual_get_language_by_blog( $source_blog_id );
	$tgt_lang = sagnis_multilingual_get_language_by_blog( $target_blog_id );
	if ( ! is_array( $src_lang ) || ! is_array( $tgt_lang ) ) {
		return new WP_Error( 'sagnis_multilingual_unregistered_blog', __( 'Both sites must be registered language blogs in the multilingual registry.', 'sagnis-admin' ) );
	}
	if ( (string) $src_lang['site_group'] !== (string) $tgt_lang['site_group'] ) {
		return new WP_Error( 'sagnis_multilingual_cross_group_forbidden', __( 'Translations can only be linked within the same site group.', 'sagnis-admin' ) );
	}
	if ( $require_active && empty( $tgt_lang['active'] ) ) {
		return new WP_Error( 'sagnis_multilingual_language_inactive', __( 'The target language is inactive. Activate it in Network Admin before creating or linking translations.', 'sagnis-admin' ) );
	}

	$source_post = null;
	try {
		switch_to_blog( $source_blog_id );
		$source_post = get_post( $source_post_id );
	} finally {
		restore_current_blog();
	}
	if ( ! is_object( $source_post ) || ! isset( $source_post->post_type ) ) {
		return new WP_Error( 'sagnis_multilingual_post_not_found', __( 'The source post could not be found on the source blog.', 'sagnis-admin' ) );
	}
	if ( ! in_array( $source_post->post_type, sagnis_multilingual_get_linkable_post_types(), true ) ) {
		return new WP_Error( 'sagnis_multilingual_post_type_mismatch', __( 'This post type cannot participate in multilingual translation links.', 'sagnis-admin' ) );
	}

	return array(
		'source_language' => $src_lang,
		'target_language' => $tgt_lang,
		'source_post'     => $source_post,
	);
}

/**
 * Checks `user_can( $user_id, 'edit_post', $post_id )` in a specific blog context with try/finally restore.
 *
 * @param int $blog_id   Blog ID to switch to.
 * @param int $user_id   User ID.
 * @param int $post_id   Post ID.
 * @return bool
 */
function sagnis_multilingual_admin_user_can_edit_on_blog( $blog_id, $user_id, $post_id ) {
	$ok = false;
	try {
		switch_to_blog( (int) $blog_id );
		$post = get_post( (int) $post_id );
		$ok   = is_object( $post ) && user_can( (int) $user_id, 'edit_post', (int) $post_id );
	} finally {
		restore_current_blog();
	}
	return (bool) $ok;
}

/**
 * Returns post type primitive capability names (`edit_posts`, `create_posts`, `edit_others_posts`).
 *
 * Falls back to generic post primitives when `get_post_type_object` is unavailable in minimal runtimes.
 *
 * @param string $post_type Post type name (empty = generic post primitives).
 * @return array Array of 3 strings: edit cap, create cap, edit-others cap.
 */
function sagnis_multilingual_admin_post_type_primitive_caps( $post_type ) {
	$edit_cap   = 'edit_posts';
	$create_cap = 'edit_posts';
	$others_cap = 'edit_others_posts';
	if ( is_string( $post_type ) && '' !== $post_type && function_exists( 'get_post_type_object' ) ) {
		$pto = get_post_type_object( $post_type );
		if ( is_object( $pto ) && isset( $pto->cap ) && is_object( $pto->cap ) ) {
			if ( isset( $pto->cap->edit_posts ) && is_string( $pto->cap->edit_posts ) && '' !== $pto->cap->edit_posts ) {
				$edit_cap = $pto->cap->edit_posts;
			}
			if ( isset( $pto->cap->create_posts ) && is_string( $pto->cap->create_posts ) && '' !== $pto->cap->create_posts ) {
				$create_cap = $pto->cap->create_posts;
			}
			if ( isset( $pto->cap->edit_others_posts ) && is_string( $pto->cap->edit_others_posts ) && '' !== $pto->cap->edit_others_posts ) {
				$others_cap = $pto->cap->edit_others_posts;
			}
		}
	}
	return array( $edit_cap, $create_cap, $others_cap );
}

/**
 * Ensures a non-super-admin user has target-blog membership and `edit_posts` capability.
 *
 * Super-admins bypass per-blog role checks. Non-super-admins who lack membership or `edit_posts`
 * are added via `add_user_to_blog` with `sagnis_multilingual_get_default_member_role()` (hard
 * allowlist `editor|author|contributor` — never `administrator`), then capabilities are re-checked.
 *
 * @param int $target_blog_id Target blog ID.
 * @param int $user_id        Acting user ID.
 * @param string $post_type   Optional post type whose edit/create primitive caps must also pass.
 * @return true|WP_Error True when permitted, WP_Error otherwise.
 */
function sagnis_multilingual_admin_ensure_target_membership( $target_blog_id, $user_id, $post_type = '' ) {
	$target_blog_id = (int) $target_blog_id;
	$user_id        = (int) $user_id;
	if ( $target_blog_id < 1 || $user_id < 1 ) {
		return new WP_Error( 'sagnis_multilingual_invalid_ids', __( 'Invalid user or target blog for membership provisioning.', 'sagnis-admin' ) );
	}
	if ( function_exists( 'is_super_admin' ) && is_super_admin( $user_id ) ) {
		return true;
	}

	$out = true;
	try {
		switch_to_blog( $target_blog_id );
		if ( ! is_user_member_of_blog( $user_id, $target_blog_id ) || ! user_can( $user_id, 'edit_posts' ) ) {
			$role = sagnis_multilingual_get_default_member_role();
			if ( ! in_array( $role, array( 'editor', 'author', 'contributor' ), true ) ) {
				$role = 'editor';
			}
			$added = add_user_to_blog( $target_blog_id, $user_id, $role );
			if ( is_wp_error( $added ) ) {
				$out = new WP_Error(
					'sagnis_multilingual_target_membership_failed',
					sprintf(
						/* translators: %s: underlying membership error message. */
						__( 'Could not grant membership on the target language site: %s', 'sagnis-admin' ),
						$added->get_error_message()
					)
				);
			}
		}
		if ( true === $out ) {
			list( $edit_cap, $create_cap ) = sagnis_multilingual_admin_post_type_primitive_caps( $post_type );
			if ( ! user_can( $user_id, 'edit_posts' ) || ( '' !== $post_type && ( ! user_can( $user_id, $edit_cap ) || ! user_can( $user_id, $create_cap ) ) ) ) {
				$out = new WP_Error( 'sagnis_multilingual_target_permission_denied', __( 'You do not have permission to edit content on the target language site.', 'sagnis-admin' ) );
			}
		}
	} finally {
		restore_current_blog();
	}
	return $out;
}

/**
 * Resolves the `post_author` ID for a new Create/Duplicate draft on the target blog.
 *
 * Preserves source author only when acting user has `edit_others_posts` on the target blog and
 * source author exists (and is or becomes a member with `'author'` role). Otherwise acting user ID.
 *
 * @param WP_Post $source_post    Source post object.
 * @param int     $target_blog_id Target blog ID.
 * @param int     $user_id        Acting user ID.
 * @return int Author user ID.
 */
function sagnis_multilingual_admin_resolve_draft_author( $source_post, $target_blog_id, $user_id ) {
	$author_id = (int) $user_id;
	$source_author_id = ( is_object( $source_post ) && isset( $source_post->post_author ) ) ? (int) $source_post->post_author : 0;
	if ( $source_author_id < 1 ) {
		return $author_id;
	}
	$pt_for_caps = ( is_object( $source_post ) && isset( $source_post->post_type ) ) ? (string) $source_post->post_type : '';
	$others_cap  = sagnis_multilingual_admin_post_type_primitive_caps( $pt_for_caps );
	try {
		switch_to_blog( (int) $target_blog_id );
		if ( user_can( (int) $user_id, $others_cap[2] ) ) {
			$author_user = function_exists( 'get_userdata' ) ? get_userdata( $source_author_id ) : false;
			if ( is_object( $author_user ) ) {
				$has_caps = is_user_member_of_blog( $source_author_id, $target_blog_id ) && user_can( $source_author_id, 'edit_posts' );
				if ( ! $has_caps ) {
					$added = add_user_to_blog( (int) $target_blog_id, $source_author_id, 'author' );
					if ( is_wp_error( $added ) ) {
						return $author_id;
					}
				}
				if ( user_can( $source_author_id, 'edit_posts' ) ) {
					$author_id = $source_author_id;
				}
			}
		}
	} finally {
		restore_current_blog();
	}
	return (int) $author_id;
}

/**
 * Handles `admin_post_sagnis_multilingual_create_translation` (modes `create` and `duplicate`).
 *
 * Non-super-admin editors with `edit_post` on source create a draft on target (never auto-published,
 * never copying meta/featured images/slug, strings slashed via `wp_slash`), then link it atomically via
 * `sagnis_multilingual_link_into_cluster`. On link failure only the brand-new draft is force-deleted.
 * Already-linked target slots redirect idempotently to the existing linked post without inserting.
 *
 * @return void (exits via redirect)
 */
function sagnis_multilingual_admin_handle_create_translation() {
	$uid = sagnis_multilingual_admin_editor_guard( 'sagnis-multilingual-create-translation' );

	$source_blog_id = isset( $_POST['source_blog_id'] ) ? absint( $_POST['source_blog_id'] ) : 0;
	$source_post_id = isset( $_POST['source_post_id'] ) ? absint( $_POST['source_post_id'] ) : 0;
	$target_blog_id = isset( $_POST['target_blog_id'] ) ? absint( $_POST['target_blog_id'] ) : 0;
	$mode           = isset( $_POST['mode'] ) && is_string( $_POST['mode'] ) ? sanitize_key( wp_unslash( $_POST['mode'] ) ) : '';

	if ( ! in_array( $mode, array( 'create', 'duplicate' ), true ) ) {
		sagnis_multilingual_admin_fail_editor_redirect( __( 'Invalid translation creation mode.', 'sagnis-admin' ), $source_blog_id, $source_post_id );
	}

	$pair = sagnis_multilingual_admin_validate_editor_link_request( $source_blog_id, $source_post_id, $target_blog_id, $uid );
	if ( is_wp_error( $pair ) ) {
		sagnis_multilingual_admin_fail_editor_redirect( $pair->get_error_message(), $source_blog_id, $source_post_id );
	}

	// Idempotency: never insert a second draft when the target blog already occupies a slot in source's cluster.
	$existing_translations = sagnis_multilingual_get_translations( $source_blog_id, $source_post_id, array( 'published_only' => false, 'with_urls' => false ) );
	if ( isset( $existing_translations[ $target_blog_id ]['post_id'] ) && (int) $existing_translations[ $target_blog_id ]['post_id'] > 0 ) {
		$existing_pid = (int) $existing_translations[ $target_blog_id ]['post_id'];
		sagnis_multilingual_admin_add_notice( 'info', __( 'This translation is already linked on the target language site. Opening the existing post.', 'sagnis-admin' ), $target_blog_id );
		sagnis_multilingual_admin_redirect_to_post_editor( $target_blog_id, $existing_pid );
	}

	$source_post = $pair['source_post'];
	$pt          = (string) $source_post->post_type;

	// Verify target post type is registered on target blog BEFORE inserting anything.
	$pt_exists = false;
	try {
		switch_to_blog( $target_blog_id );
		$pt_exists = function_exists( 'post_type_exists' ) ? post_type_exists( $pt ) : true;
	} finally {
		restore_current_blog();
	}
	if ( ! $pt_exists ) {
		sagnis_multilingual_admin_fail_editor_redirect(
			sprintf(
				/* translators: %s: post type slug. */
				__( 'Post type "%s" is not registered on the target language blog. Activate the plugin there first.', 'sagnis-admin' ),
				$pt
			),
			$source_blog_id,
			$source_post_id
		);
	}

	$author_id = sagnis_multilingual_admin_resolve_draft_author( $source_post, $target_blog_id, $uid );
	$is_dup    = ( 'duplicate' === $mode );

	$postarr = array(
		'post_type'    => $pt,
		'post_status'  => 'draft',
		'post_name'    => '',
		'post_title'   => wp_slash( (string) $source_post->post_title ),
		'post_content' => $is_dup ? wp_slash( (string) $source_post->post_content ) : '',
		'post_excerpt' => $is_dup ? wp_slash( (string) $source_post->post_excerpt ) : '',
		'post_author'  => (int) $author_id,
	);

	if ( $is_dup ) {
		/**
		 * Filters the post fields passed to `wp_insert_post` for Duplicate from source.
		 *
		 * Protected invariants (`post_status = 'draft'`, `post_name = ''`, and `post_type`)
		 * are re-asserted by the caller after this filter runs.
		 *
		 * @param array   $postarr        Candidate post data (strings already slashed with `wp_slash`).
		 * @param WP_Post $source_post    Source post object.
		 * @param array   $target_language Target language registry entry.
		 */
		$filtered = apply_filters( 'sagnis.multilingual_duplicate_post_data', $postarr, $source_post, $pair['target_language'] );
		if ( is_array( $filtered ) ) {
			$postarr = $filtered;
		}
	}

	// Re-assert protected invariants regardless of filter or caller input.
	$postarr['post_status'] = 'draft';
	$postarr['post_name']   = '';
	$postarr['post_type']   = $pt;
	$postarr['post_author'] = (int) $author_id;
	if ( ! isset( $postarr['post_title'] ) || ! is_string( $postarr['post_title'] ) ) {
		$postarr['post_title'] = wp_slash( (string) $source_post->post_title );
	}
	if ( ! isset( $postarr['post_content'] ) || ! is_string( $postarr['post_content'] ) ) {
		$postarr['post_content'] = '';
	}
	if ( ! isset( $postarr['post_excerpt'] ) || ! is_string( $postarr['post_excerpt'] ) ) {
		$postarr['post_excerpt'] = '';
	}

	$new_post_id = 0;
	$insert_err  = null;
	try {
		switch_to_blog( $target_blog_id );
		$inserted = wp_insert_post( $postarr, true );
		if ( is_wp_error( $inserted ) ) {
			$insert_err = $inserted;
		} elseif ( is_numeric( $inserted ) && (int) $inserted > 0 ) {
			$new_post_id = (int) $inserted;
		} else {
			$insert_err = new WP_Error( 'sagnis_multilingual_insert_failed', __( 'WordPress could not create the target draft post.', 'sagnis-admin' ) );
		}
	} catch ( \Throwable $e ) {
		$insert_err = new WP_Error( 'sagnis_multilingual_insert_failed', __( 'WordPress could not create the target draft post due to an unexpected error.', 'sagnis-admin' ) );
	} finally {
		restore_current_blog();
	}

	if ( null !== $insert_err || $new_post_id < 1 ) {
		sagnis_multilingual_admin_add_notice(
			'error',
			$insert_err instanceof WP_Error ? (string) $insert_err->get_error_message() : __( 'Could not create target draft.', 'sagnis-admin' ),
			$source_blog_id
		);
		sagnis_multilingual_admin_redirect_to_post_editor( $source_blog_id, $source_post_id );
	}

	$provenance = $is_dup
		? array( 'source_blog_id' => (int) $source_blog_id, 'source_post_id' => (int) $source_post_id )
		: array( 'source_blog_id' => null, 'source_post_id' => null );

	try {
		$link_res = sagnis_multilingual_link_into_cluster(
			(int) $source_blog_id,
			(int) $source_post_id,
			(int) $target_blog_id,
			(int) $new_post_id,
			$provenance,
			'manual'
		);
	} catch ( \Throwable $e ) {
		$link_res = new WP_Error( 'sagnis_multilingual_insert_failed', __( 'WordPress could not create the target draft post due to an unexpected error.', 'sagnis-admin' ) );
	}

	if ( is_wp_error( $link_res ) ) {
		// Clean up ONLY the brand-new target draft created by this request — never source or existing posts.
		try {
			switch_to_blog( (int) $target_blog_id );
			wp_delete_post( (int) $new_post_id, true );
		} catch ( \Throwable $e ) {
			// Ignore cleanup errors; original link error is reported to the admin.
		} finally {
			restore_current_blog();
		}
		sagnis_multilingual_admin_fail_editor_redirect( (string) $link_res->get_error_message(), $source_blog_id, $source_post_id );
	}

	if ( ! empty( $link_res['created'] ) ) {
		/**
		 * Fires after an editor Create/Duplicate action inserts a draft and links it into the source cluster.
		 *
		 * Fires once per newly inserted and newly linked target row (idempotent no-op redirects do not fire it).
		 *
		 * @param int    $target_blog_id Target language blog ID.
		 * @param int    $new_post_id    Newly inserted target draft post ID.
		 * @param int    $source_blog_id Source blog ID.
		 * @param int    $source_post_id Source post ID.
		 * @param string $mode           Creation mode (`create` or `duplicate`).
		 */
		do_action( 'sagnis.multilingual_translation_created', (int) $target_blog_id, (int) $new_post_id, (int) $source_blog_id, (int) $source_post_id, (string) $mode );
	}

	sagnis_multilingual_admin_add_notice(
		'success',
		$is_dup ? __( 'Duplicated translation draft linked. Edit and publish it on this language site when ready.', 'sagnis-admin' ) : __( 'Linked translation draft created.', 'sagnis-admin' ),
		$target_blog_id
	);
	sagnis_multilingual_admin_redirect_to_post_editor( (int) $target_blog_id, (int) $new_post_id );
}

/**
 * Handles `admin_post_sagnis_multilingual_link_existing`.
 *
 * Links two existing posts without ever creating or modifying posts (`post_content`, `post_status`,
 * and `post_author` untouched; provenance NULL). Requires `edit_post` on both posts on their respective
 * blogs and membership with `edit_posts` on the target blog. Redirects back to source editor.
 *
 * @return void (exits via redirect)
 */
function sagnis_multilingual_admin_handle_link_existing() {
	$uid = sagnis_multilingual_admin_editor_guard( 'sagnis-multilingual-link-existing' );

	$source_blog_id = isset( $_POST['source_blog_id'] ) ? absint( $_POST['source_blog_id'] ) : 0;
	$source_post_id = isset( $_POST['source_post_id'] ) ? absint( $_POST['source_post_id'] ) : 0;
	$target_blog_id = isset( $_POST['target_blog_id'] ) ? absint( $_POST['target_blog_id'] ) : 0;
	$manual_id      = isset( $_POST['existing_post_id_manual'] ) ? absint( $_POST['existing_post_id_manual'] ) : 0;
	$select_id      = isset( $_POST['existing_post_id'] ) && is_numeric( $_POST['existing_post_id'] ) ? absint( $_POST['existing_post_id'] ) : 0;
	$target_post_id = $manual_id > 0 ? $manual_id : $select_id;

	if ( $target_post_id < 1 ) {
		sagnis_multilingual_admin_fail_editor_redirect( __( 'Choose a candidate post or enter a valid post ID to link.', 'sagnis-admin' ), $source_blog_id, $source_post_id );
	}

	$pair = sagnis_multilingual_admin_validate_editor_link_request( $source_blog_id, $source_post_id, $target_blog_id, $uid );
	if ( is_wp_error( $pair ) ) {
		sagnis_multilingual_admin_fail_editor_redirect( $pair->get_error_message(), $source_blog_id, $source_post_id );
	}

	$target_error = null;
	try {
		switch_to_blog( $target_blog_id );
		$target_post = get_post( $target_post_id );
		if ( ! is_object( $target_post ) ) {
			$target_error = new WP_Error( 'sagnis_multilingual_post_not_found', __( 'The selected post does not exist on the target language blog.', 'sagnis-admin' ) );
		} elseif ( ! user_can( $uid, 'edit_post', $target_post_id ) ) {
			$target_error = new WP_Error( 'sagnis_multilingual_target_permission_denied', __( 'You do not have permission to edit the selected target post.', 'sagnis-admin' ) );
		} elseif ( (string) $target_post->post_type !== (string) $pair['source_post']->post_type ) {
			$target_error = new WP_Error( 'sagnis_multilingual_post_type_mismatch', __( 'The selected target post has a different post type than the source post.', 'sagnis-admin' ) );
		} elseif ( in_array( (string) $target_post->post_status, array( 'trash', 'auto-draft' ), true ) ) {
			$target_error = new WP_Error( 'sagnis_multilingual_invalid_target_status', __( 'Trashed or auto-draft posts cannot be linked as translations.', 'sagnis-admin' ) );
		}
	} finally {
		restore_current_blog();
	}

	if ( is_wp_error( $target_error ) ) {
		sagnis_multilingual_admin_fail_editor_redirect( (string) $target_error->get_error_message(), $source_blog_id, $source_post_id );
	}

	// Never merge/relink a target post that already belongs to a translation cluster (candidate select omits these too).
	$pre_target_link = sagnis_multilingual_get_post_link_row( (int) $target_blog_id, (int) $target_post_id );
	if ( is_array( $pre_target_link ) ) {
		sagnis_multilingual_admin_fail_editor_redirect( __( 'The selected post is already linked in a translation group. Unlink it before linking it here.', 'sagnis-admin' ), $source_blog_id, $source_post_id );
	}

	$link_res = sagnis_multilingual_link_into_cluster(
		(int) $source_blog_id,
		(int) $source_post_id,
		(int) $target_blog_id,
		(int) $target_post_id,
		array(
			'source_blog_id' => null,
			'source_post_id' => null,
		),
		'manual'
	);

	if ( is_wp_error( $link_res ) ) {
		$code = (string) $link_res->get_error_code();
		if ( in_array( $code, array( 'sagnis_multilingual_post_already_linked', 'sagnis_multilingual_blog_already_in_cluster', 'sagnis_multilingual_posts_in_different_clusters' ), true ) ) {
			sagnis_multilingual_admin_add_notice( 'error', __( 'The selected post or the target language is already linked in another translation group. Unlink first if you want to change links.', 'sagnis-admin' ), $source_blog_id );
		} else {
			sagnis_multilingual_admin_add_notice( 'error', (string) $link_res->get_error_message(), $source_blog_id );
		}
		sagnis_multilingual_admin_redirect_to_post_editor( $source_blog_id, $source_post_id );
	}

	sagnis_multilingual_admin_add_notice( 'success', __( 'Existing post linked as a translation. Neither post was modified.', 'sagnis-admin' ), $source_blog_id );
	sagnis_multilingual_admin_redirect_to_post_editor( (int) $source_blog_id, (int) $source_post_id );
}

/**
 * Handles `admin_post_sagnis_multilingual_unlink_translation`.
 *
 * Unlink semantics: removes ONLY the target language row's membership in its translation cluster
 * (and its `_sagnis_translation_group` mirror). Other linked members remain linked to each other,
 * and neither source nor target posts are deleted, trashed, or content-modified.
 *
 * Capability rule: `edit_post` on source post AND `edit_post` on target linked post (super-admins
 * pass via core `user_can`). Non-active languages can be unlinked.
 *
 * @return void (exits via redirect)
 */
function sagnis_multilingual_admin_handle_unlink_translation() {
	$uid = sagnis_multilingual_admin_editor_guard( 'sagnis-multilingual-unlink-translation' );

	$source_blog_id = isset( $_POST['source_blog_id'] ) ? absint( $_POST['source_blog_id'] ) : 0;
	$source_post_id = isset( $_POST['source_post_id'] ) ? absint( $_POST['source_post_id'] ) : 0;
	$target_blog_id = isset( $_POST['target_blog_id'] ) ? absint( $_POST['target_blog_id'] ) : 0;

	if ( $source_blog_id < 1 || $source_post_id < 1 || $target_blog_id < 1 || $source_blog_id === $target_blog_id ) {
		sagnis_multilingual_admin_fail_editor_redirect( __( 'Invalid translation unlink request.', 'sagnis-admin' ), $source_blog_id, $source_post_id );
	}

	$src_lang = sagnis_multilingual_get_language_by_blog( $source_blog_id );
	$tgt_lang = sagnis_multilingual_get_language_by_blog( $target_blog_id );
	if ( ! is_array( $src_lang ) || ! is_array( $tgt_lang ) || (string) $src_lang['site_group'] !== (string) $tgt_lang['site_group'] ) {
		sagnis_multilingual_admin_fail_editor_redirect( __( 'Both sites must belong to the same site group.', 'sagnis-admin' ), $source_blog_id, $source_post_id );
	}

	if ( ! sagnis_multilingual_admin_user_can_edit_on_blog( $source_blog_id, $uid, $source_post_id ) ) {
		sagnis_multilingual_admin_fail_editor_redirect( __( 'You do not have permission to edit the source post.', 'sagnis-admin' ), $source_blog_id, $source_post_id );
	}

	// Locate the target language's current linked post in the source cluster (never trust forged IDs).
	$translations = sagnis_multilingual_get_translations( $source_blog_id, $source_post_id, array( 'published_only' => false, 'with_urls' => false ) );
	$target_post_id = isset( $translations[ $target_blog_id ]['post_id'] ) ? (int) $translations[ $target_blog_id ]['post_id'] : 0;
	if ( $target_post_id < 1 ) {
		sagnis_multilingual_admin_add_notice( 'info', __( 'That language is not currently linked to this post.', 'sagnis-admin' ), $source_blog_id );
		sagnis_multilingual_admin_redirect_to_post_editor( $source_blog_id, $source_post_id );
	}

	if ( ! sagnis_multilingual_admin_user_can_edit_on_blog( $target_blog_id, $uid, $target_post_id ) ) {
		sagnis_multilingual_admin_fail_editor_redirect( __( 'You do not have permission to edit the linked target post, so it cannot be unlinked.', 'sagnis-admin' ), $source_blog_id, $source_post_id );
	}

	$res = sagnis_multilingual_unlink_post( (int) $target_blog_id, (int) $target_post_id );
	if ( is_wp_error( $res ) ) {
		sagnis_multilingual_admin_fail_editor_redirect( (string) $res->get_error_message(), $source_blog_id, $source_post_id );
	}

	sagnis_multilingual_admin_add_notice( 'success', __( 'Translation unlinked. Neither post was deleted or trashed.', 'sagnis-admin' ), $source_blog_id );
	sagnis_multilingual_admin_redirect_to_post_editor( (int) $source_blog_id, (int) $source_post_id );
}

// ---------------------------------------------------------------------------
// List table columns, one-shot batch priming, and `NOT EXISTS` link-state filter.
// ---------------------------------------------------------------------------

/**
 * Registers per-linkable-post-type column filters/actions on `admin_init` using named callbacks.
 *
 * @return void
 */
function sagnis_multilingual_admin_register_list_hooks() {
	foreach ( sagnis_multilingual_get_linkable_post_types() as $pt ) {
		$pt = (string) $pt;
		if ( '' === $pt || ! preg_match( '/^[a-z0-9_\-]+$/D', $pt ) ) {
			continue;
		}
		add_filter( 'manage_' . $pt . '_posts_columns', 'sagnis_multilingual_admin_add_columns', 10, 1 );
		add_action( 'manage_' . $pt . '_posts_custom_column', 'sagnis_multilingual_admin_render_column', 10, 2 );
	}
}

/**
 * Returns by-reference static storage for per-page primed batch translation entries.
 *
 * @return array Map of `input_post_id => ( blog_id => entry_array )`.
 */
function &sagnis_multilingual_admin_list_cache_storage() {
	static $primed = array();
	return $primed;
}

/**
 * Whether current admin screen is a multilingual-enabled linkable `edit.php` list table.
 *
 * @return bool
 */
function sagnis_multilingual_admin_list_context_active() {
	if ( function_exists( 'is_admin' ) && ! is_admin() ) {
		return false;
	}
	if ( ! function_exists( 'get_current_screen' ) ) {
		return false;
	}
	$screen = get_current_screen();
	if ( ! is_object( $screen ) || ! isset( $screen->base ) || 'edit' !== $screen->base ) {
		return false;
	}
	$post_type = isset( $screen->post_type ) ? (string) $screen->post_type : '';
	if ( '' === $post_type || ! in_array( $post_type, sagnis_multilingual_get_linkable_post_types(), true ) ) {
		return false;
	}
	return sagnis_multilingual_admin_group_has_multiple_languages( (int) get_current_blog_id() );
}

/**
 * `manage_{$post_type}_posts_columns` callback adding the Translations column when active.
 *
 * @param array $columns Existing columns.
 * @return array
 */
function sagnis_multilingual_admin_add_columns( $columns ) {
	if ( ! sagnis_multilingual_admin_list_context_active() || ! is_array( $columns ) ) {
		return $columns;
	}
	$columns['sagnis_translations'] = __( 'Translations', 'sagnis-admin' );
	return $columns;
}

/**
 * `the_posts` (priority 20, 2 args) callback priming one batch lookup for the current page.
 *
 * Calls `sagnis_multilingual_batch_get_translations` once per page (independent of post count),
 * caches results in static storage, and returns `$posts` byte-identical.
 *
 * @param WP_Post[] $posts   Query result posts.
 * @param WP_Query  $wp_query Query object.
 * @return WP_Post[]
 */
function sagnis_multilingual_admin_prime_list_translations( $posts, $wp_query ) {
	if ( ! is_array( $posts ) || empty( $posts ) || ! sagnis_multilingual_admin_list_context_active() ) {
		return $posts;
	}
	if ( ! is_object( $wp_query ) || ! method_exists( $wp_query, 'is_main_query' ) || ! $wp_query->is_main_query() ) {
		return $posts;
	}
	$ids = array();
	foreach ( $posts as $p ) {
		if ( is_object( $p ) && ! empty( $p->ID ) ) {
			$ids[] = (int) $p->ID;
		}
	}
	if ( empty( $ids ) ) {
		return $posts;
	}
	$batch = sagnis_multilingual_batch_get_translations(
		(int) get_current_blog_id(),
		$ids,
		array( 'published_only' => false )
	);
	$cache = &sagnis_multilingual_admin_list_cache_storage();
	foreach ( $batch as $input_pid => $siblings ) {
		$cache[ (int) $input_pid ] = is_array( $siblings ) ? $siblings : array();
	}
	return $posts;
}

/**
 * `manage_{$post_type}_posts_custom_column` callback rendering compact linked language badges.
 *
 * Reads only static batch cache when primed (0 extra SQL queries and 0 `switch_to_blog` per row);
 * falls back to a single `get_translations` lookup only on an unprimed cache miss.
 *
 * @param string $column_name Column key.
 * @param int    $post_id     Post ID on current blog.
 * @return void
 */
function sagnis_multilingual_admin_render_column( $column_name, $post_id ) {
	if ( 'sagnis_translations' !== $column_name ) {
		return;
	}
	$post_id = (int) $post_id;
	$cache   = &sagnis_multilingual_admin_list_cache_storage();
	if ( ! array_key_exists( $post_id, $cache ) ) {
		$cache[ $post_id ] = sagnis_multilingual_get_translations( (int) get_current_blog_id(), $post_id, array( 'published_only' => false, 'with_urls' => false ) );
	}
	$siblings = is_array( $cache[ $post_id ] ) ? $cache[ $post_id ] : array();
	if ( empty( $siblings ) ) {
		?><span class="description"><?php esc_html_e( 'No links yet', 'sagnis-admin' ); ?></span><?php
		return;
	}
	$bits = array();
	foreach ( $siblings as $s ) {
		if ( ! is_array( $s ) || empty( $s['post_id'] ) ) {
			continue;
		}
		$locale = isset( $s['locale'] ) && '' !== $s['locale'] ? (string) $s['locale'] : '??';
		$short  = strtoupper( substr( $locale, 0, 2 ) );
		$url    = sagnis_multilingual_admin_edit_url( (int) $s['blog_id'], (int) $s['post_id'] );
		$label  = sagnis_multilingual_admin_post_status_label( isset( $s['status'] ) ? (string) $s['status'] : '' );
		$bits[] = '<code>' . esc_html( $short ) . '</code> <a href="' . esc_url( $url ) . '">' . esc_html( $label ) . '</a>';
	}
	echo implode( '<br />', $bits ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Parts escaped above.
}

/**
 * `restrict_manage_posts` callback rendering the exact 2-option link-state filter on `top` only.
 *
 * @param string $post_type Current list post type.
 * @param string $which     Filter placement (`top` or `bottom`).
 * @return void
 */
function sagnis_multilingual_admin_restrict_manage_posts( $post_type, $which = 'top' ) {
	if ( 'top' !== $which || ! sagnis_multilingual_admin_list_context_active() ) {
		return;
	}
	if ( is_string( $post_type ) && '' !== $post_type && ! in_array( $post_type, sagnis_multilingual_get_linkable_post_types(), true ) ) {
		return;
	}
	$current = 'all';
	if ( isset( $_GET['sagnis_link_state'] ) && is_string( $_GET['sagnis_link_state'] ) ) {
		$current = sanitize_key( wp_unslash( $_GET['sagnis_link_state'] ) );
	}
	if ( ! in_array( $current, array( 'all', 'unlinked' ), true ) ) {
		$current = 'all';
	}
	?>
	<label class="screen-reader-text" for="sagnis_link_state"><?php esc_html_e( 'Filter by translation link state', 'sagnis-admin' ); ?></label>
	<select name="sagnis_link_state" id="sagnis_link_state">
		<option value="all" <?php selected( $current, 'all' ); ?>><?php esc_html_e( 'All items', 'sagnis-admin' ); ?></option>
		<option value="unlinked" <?php selected( $current, 'unlinked' ); ?>><?php esc_html_e( 'Not linked yet', 'sagnis-admin' ); ?></option>
	</select>
	<?php
}

/**
 * `posts_where` callback appending a correlated `NOT EXISTS` predicate for `sagnis_link_state=unlinked`.
 *
 * Guards `is_admin()`, main query, `edit.php` linkable screen, >=2 group languages, and exact
 * sanitized value `'unlinked'`. Adds no `GROUP BY` and preserves pagination `found_posts` totals.
 *
 * @param string   $where    Current WHERE clause.
 * @param WP_Query $wp_query Query object.
 * @return string
 */
function sagnis_multilingual_admin_posts_where( $where, $wp_query ) {
	global $wpdb;
	if ( ! is_string( $where ) || ! is_object( $wpdb ) || ! sagnis_multilingual_admin_list_context_active() ) {
		return $where;
	}
	if ( ! method_exists( $wp_query, 'is_main_query' ) || ! $wp_query->is_main_query() ) {
		return $where;
	}
	$val = ( isset( $_GET['sagnis_link_state'] ) && is_string( $_GET['sagnis_link_state'] ) )
		? sanitize_key( wp_unslash( $_GET['sagnis_link_state'] ) )
		: '';
	if ( 'unlinked' !== $val ) {
		return $where;
	}
	$links_table = sagnis_multilingual_links_table();
	$posts_table = isset( $wpdb->posts ) ? (string) $wpdb->posts : '';
	if ( ! preg_match( '/^[A-Za-z0-9_]+$/D', $links_table ) || ! preg_match( '/^[A-Za-z0-9_]+$/D', $posts_table ) ) {
		return $where;
	}
	$where .= $wpdb->prepare(
		' AND NOT EXISTS ( SELECT 1 FROM ' . $links_table . ' l WHERE l.blog_id = %d AND l.post_id = ' . $posts_table . '.ID )',
		array( (int) get_current_blog_id() )
	);
	return $where;
}

// ---------------------------------------------------------------------------
// Hook registration (named callbacks with explicit priority and accepted_args).
// ---------------------------------------------------------------------------

add_action( 'network_admin_menu', 'sagnis_multilingual_admin_menu', 10, 0 );
add_action( 'network_admin_notices', 'sagnis_multilingual_admin_admin_notices', 10, 0 );
add_action( 'admin_notices', 'sagnis_multilingual_admin_admin_notices', 10, 0 );
add_action( 'admin_init', 'sagnis_multilingual_admin_register_list_hooks', 20, 0 );

add_action( 'admin_post_sagnis_multilingual_create_group', 'sagnis_multilingual_admin_handle_create_group', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_rename_group', 'sagnis_multilingual_admin_handle_rename_group', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_reorder_groups', 'sagnis_multilingual_admin_handle_reorder_groups', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_delete_group', 'sagnis_multilingual_admin_handle_delete_group', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_set_group_default', 'sagnis_multilingual_admin_handle_set_group_default', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_add_language', 'sagnis_multilingual_admin_handle_add_language', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_toggle_language', 'sagnis_multilingual_admin_handle_toggle_language', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_reorder_languages', 'sagnis_multilingual_admin_handle_reorder_languages', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_save_default_role', 'sagnis_multilingual_admin_handle_save_default_role', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_resync_wplang', 'sagnis_multilingual_admin_handle_resync_wplang', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_retry_pack', 'sagnis_multilingual_admin_handle_retry_pack', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_reachability', 'sagnis_multilingual_admin_handle_reachability', 10, 0 );

add_action( 'admin_post_sagnis_multilingual_create_translation', 'sagnis_multilingual_admin_handle_create_translation', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_link_existing', 'sagnis_multilingual_admin_handle_link_existing', 10, 0 );
add_action( 'admin_post_sagnis_multilingual_unlink_translation', 'sagnis_multilingual_admin_handle_unlink_translation', 10, 0 );

add_action( 'add_meta_boxes', 'sagnis_multilingual_admin_register_metaboxes', 10, 2 );
add_action( 'admin_footer', 'sagnis_multilingual_admin_render_editor_forms', 20, 0 );

add_filter( 'the_posts', 'sagnis_multilingual_admin_prime_list_translations', 20, 2 );
add_action( 'restrict_manage_posts', 'sagnis_multilingual_admin_restrict_manage_posts', 10, 2 );
add_filter( 'posts_where', 'sagnis_multilingual_admin_posts_where', 10, 2 );
