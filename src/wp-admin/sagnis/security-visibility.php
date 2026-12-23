<?php
/**
 * Sagnis Site Health security visibility checks (hidden administrators and plugins).
 *
 * Compares direct database/filesystem ground truth against the filtered lists
 * returned by WP_User_Query/get_users(), the Plugins list table filters, and
 * get_option()/get_site_option() for active plugin lists. All findings are
 * reported as 'recommended' (review) rather than 'critical' (accusation), and
 * detailed evidence is restricted to full administrators without exposing
 * user email addresses or logins. See docs/security-visibility-check.md.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Determines whether the current viewer may see detailed discrepancy evidence.
 *
 * On multisite, network-wide details are additionally limited to super admins
 * so a single-site administrator cannot enumerate network administrator IDs or
 * network-only plugin paths.
 *
 * @return bool
 */
function sagnis_security_visibility_can_view_details() {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_options' ) ) {
		return false;
	}

	if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'is_super_admin' ) && ! is_super_admin() ) {
		return false;
	}

	return true;
}

/**
 * Escapes text for HTML output (with standalone fallback).
 *
 * @param string $text Raw text.
 * @return string
 */
function sagnis_security_visibility_esc_html( $text ) {
	if ( function_exists( 'esc_html' ) ) {
		return esc_html( (string) $text );
	}
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

/**
 * Escapes a URL for an href attribute (with standalone fallback).
 *
 * @param string $url URL.
 * @return string
 */
function sagnis_security_visibility_esc_url( $url ) {
	if ( function_exists( 'esc_url' ) ) {
		return esc_url( (string) $url );
	}
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
}

/**
 * Translates a string in the admin text domain (with standalone fallback).
 *
 * @param string $text Text to translate.
 * @return string
 */
function sagnis_security_visibility_translate( $text ) {
	if ( function_exists( '__' ) ) {
		return __( $text, 'sagnis-admin' );
	}
	return $text;
}

/**
 * Safely unserializes a serialized array value without instantiating objects.
 *
 * @param mixed $value Raw option/meta value.
 * @return mixed
 */
function sagnis_security_visibility_maybe_unserialize( $value ) {
	if ( function_exists( 'maybe_unserialize' ) ) {
		return maybe_unserialize( $value );
	}

	if ( is_string( $value ) ) {
		$trimmed = trim( $value );
		if ( str_starts_with( $trimmed, 'a:' ) || str_starts_with( $trimmed, 's:' ) || str_starts_with( $trimmed, 'b:' ) || str_starts_with( $trimmed, 'i:' ) ) {
			$unserialized = unserialize( $value, array( 'allowed_classes' => false ) );
			return false !== $unserialized || 'b:0;' === $trimmed ? $unserialized : $value;
		}
	}

	return $value;
}

/**
 * Normalizes an option value or plugin key collection to a sorted list of strings.
 *
 * Supports sequential lists of strings (active_plugins) and associative maps
 * keyed by plugin file with non-string values (active_sitewide_plugins timestamps).
 *
 * @param mixed $value Input list or map.
 * @return string[]
 */
function sagnis_security_visibility_normalize_strings( $value ) {
	if ( ! is_array( $value ) ) {
		return array();
	}

	$items = array();
	foreach ( $value as $key => $item ) {
		if ( is_string( $item ) && '' !== $item ) {
			$items[] = $item;
		} elseif ( is_string( $key ) && '' !== $key ) {
			$items[] = $key;
		}
	}

	$items = array_values( array_unique( $items ) );
	sort( $items, SORT_STRING );

	return $items;
}

/**
 * Sorts and deduplicates an integer ID list.
 *
 * @param mixed $ids Raw IDs.
 * @return int[]
 */
function sagnis_security_visibility_normalize_ids( $ids ) {
	if ( ! is_array( $ids ) ) {
		return array();
	}

	$clean = array();
	foreach ( $ids as $id ) {
		if ( is_numeric( $id ) && (int) $id > 0 ) {
			$clean[] = (int) $id;
		}
	}

	$clean = array_values( array_unique( $clean ) );
	sort( $clean, SORT_NUMERIC );

	return $clean;
}

/**
 * Extracts numeric user IDs from get_users() results without retaining logins or emails.
 *
 * @param mixed $users Array of WP_User objects, stdClass objects, arrays, or IDs.
 * @return int[]
 */
function sagnis_security_visibility_extract_user_ids( $users ) {
	if ( ! is_array( $users ) ) {
		return array();
	}

	$ids = array();
	foreach ( $users as $user ) {
		if ( is_object( $user ) ) {
			if ( isset( $user->ID ) ) {
				$ids[] = (int) $user->ID;
			} elseif ( isset( $user->id ) ) {
				$ids[] = (int) $user->id;
			}
		} elseif ( is_array( $user ) ) {
			if ( isset( $user['ID'] ) ) {
				$ids[] = (int) $user['ID'];
			} elseif ( isset( $user['id'] ) ) {
				$ids[] = (int) $user['id'];
			}
		} elseif ( is_numeric( $user ) ) {
			$ids[] = (int) $user;
		}
	}

	return sagnis_security_visibility_normalize_ids( $ids );
}

/**
 * Formats a bounded comma-separated list of escaped values for evidence HTML.
 *
 * @param array $items  Items (IDs or strings).
 * @param int   $limit  Maximum items to display inline.
 * @return string
 */
function sagnis_security_visibility_format_item_list( $items, $limit = 25 ) {
	$items = is_array( $items ) ? array_values( $items ) : array();
	$total = count( $items );
	$shown = array_slice( $items, 0, max( 1, (int) $limit ) );
	$parts = array();

	foreach ( $shown as $item ) {
		$parts[] = '<code>' . sagnis_security_visibility_esc_html( (string) $item ) . '</code>';
	}

	$html = implode( ', ', $parts );
	if ( $total > count( $shown ) ) {
		$html .= sprintf(
			' <em>(%s %d more)</em>',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'and' ) ),
			$total - count( $shown )
		);
	}

	return $html;
}

/**
 * Builds standard action links markup for Site Health results.
 *
 * @param array $links Pairs of array( url, label ).
 * @return string
 */
function sagnis_security_visibility_build_actions( $links ) {
	$anchors = array();
	foreach ( $links as $link ) {
		if ( ! is_array( $link ) || count( $link ) < 2 ) {
			continue;
		}
		$anchors[] = '<a href="' . sagnis_security_visibility_esc_url( $link[0] ) . '">' . sagnis_security_visibility_esc_html( $link[1] ) . '</a>';
	}

	return $anchors ? '<p>' . implode( ' | ', $anchors ) . '</p>' : '';
}

/**
 * Assembles a complete Site Health test result structure.
 *
 * @param string $test_slug Test identifier (matches the direct test array key).
 * @param string $label     Result heading.
 * @param string $status    'good' or 'recommended'.
 * @param string $desc      Description HTML.
 * @param string $actions   Actions HTML.
 * @return array
 */
function sagnis_security_visibility_result( $test_slug, $label, $status, $desc, $actions ) {
	return array(
		'label'       => $label,
		'status'      => $status,
		'badge'       => array(
			'label' => sagnis_security_visibility_translate( 'Security' ),
			'color' => 'good' === $status ? 'green' : 'orange',
		),
		'description' => $desc,
		'actions'     => $actions,
		'test'        => $test_slug,
	);
}

/**
 * Reads administrator user IDs directly from users/usermeta tables, bypassing WP_User_Query.
 *
 * Selects only user IDs (never user_email or user_login) and does not apply any
 * WordPress user query filters. Plugin filters on raw wpdb queries themselves
 * remain an inherent limitation documented in docs/security-visibility-check.md.
 *
 * @return int[]|null Admin IDs, or null when wpdb is unavailable.
 */
function sagnis_security_visibility_raw_admin_ids() {
	global $wpdb;

	if ( ! is_object( $wpdb ) || empty( $wpdb->users ) || empty( $wpdb->usermeta ) || ! method_exists( $wpdb, 'get_col' ) || ! method_exists( $wpdb, 'prepare' ) ) {
		return null;
	}

	$prefix   = isset( $wpdb->prefix ) && is_string( $wpdb->prefix ) && '' !== $wpdb->prefix ? $wpdb->prefix : 'wp_';
	$meta_key = $prefix . 'capabilities';
	$like     = '%s:13:"administrator";%';

	$sql = $wpdb->prepare(
		"SELECT DISTINCT u.ID FROM {$wpdb->users} u INNER JOIN {$wpdb->usermeta} um ON u.ID = um.user_id WHERE um.meta_key = %s AND um.meta_value LIKE %s ORDER BY u.ID ASC",
		$meta_key,
		$like
	);

	return sagnis_security_visibility_normalize_ids( $wpdb->get_col( $sql ) );
}

/**
 * Reads a raw option value from the blog options table without option filters.
 *
 * @param string $option_name Option name.
 * @return mixed Raw string value or null/false when missing or unavailable.
 */
function sagnis_security_visibility_raw_option_value( $option_name ) {
	global $wpdb;

	if ( ! is_object( $wpdb ) || empty( $wpdb->options ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
		return null;
	}

	return $wpdb->get_var(
		$wpdb->prepare(
			"SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1",
			(string) $option_name
		)
	);
}

/**
 * Reads a raw network sitemeta value without network option filters.
 *
 * @param string $meta_key Meta key.
 * @return mixed Raw string value or null when unavailable.
 */
function sagnis_security_visibility_raw_sitemeta_value( $meta_key ) {
	global $wpdb;

	if ( ! is_object( $wpdb ) || empty( $wpdb->sitemeta ) || ! method_exists( $wpdb, 'get_var' ) || ! method_exists( $wpdb, 'prepare' ) ) {
		return null;
	}

	return $wpdb->get_var(
		$wpdb->prepare(
			"SELECT meta_value FROM {$wpdb->sitemeta} WHERE meta_key = %s LIMIT 1",
			(string) $meta_key
		)
	);
}

/**
 * Site Health direct test: administrator account visibility vs raw database records.
 *
 * Compares raw administrator IDs from $wpdb->users/usermeta against get_users()
 * (role=administrator) and the query args produced by users_list_table_query_args.
 * On multisite it also checks the network site_admins option against raw sitemeta
 * for option-filter tampering (without listing logins or emails).
 *
 * @return array Site Health test result.
 */
function sagnis_site_health_hidden_admin_accounts_test() {
	$test_slug = 'sagnis_hidden_admin_accounts';
	$actions   = sagnis_security_visibility_build_actions(
		array(
			array( admin_url( 'users.php' ), sagnis_security_visibility_translate( 'Review Users screen' ) ),
			array( admin_url( 'site-health.php?tab=debug' ), sagnis_security_visibility_translate( 'Open Site Health Info' ) ),
		)
	);
	$can_details = sagnis_security_visibility_can_view_details();
	$raw_ids     = sagnis_security_visibility_raw_admin_ids();
	$raw_ids     = is_array( $raw_ids ) ? $raw_ids : array();

	$base_args    = array(
		'role'   => 'administrator',
		'fields' => array( 'ID', 'user_login' ),
		'number' => -1,
	);
	$normal_users = function_exists( 'get_users' ) ? get_users( $base_args ) : array();
	$normal_ids   = sagnis_security_visibility_extract_user_ids( $normal_users );

	$list_args          = function_exists( 'apply_filters' ) ? apply_filters( 'users_list_table_query_args', $base_args ) : $base_args;
	$list_args_valid    = is_array( $list_args );
	$list_ids           = $normal_ids;
	if ( $list_args_valid && $list_args !== $base_args ) {
		$list_ids = sagnis_security_visibility_extract_user_ids( function_exists( 'get_users' ) ? get_users( $list_args ) : array() );
	} elseif ( ! $list_args_valid ) {
		$list_ids = array();
	}

	$missing_normal = array_values( array_diff( $raw_ids, $normal_ids ) );
	$missing_list   = array_values( array_diff( $raw_ids, $list_ids ) );
	$count_mismatch = count( $normal_ids ) !== count( $raw_ids ) || count( $list_ids ) !== count( $raw_ids );

	$is_multisite       = function_exists( 'is_multisite' ) && is_multisite();
	$super_opt_changed  = false;
	$super_raw_count    = 0;
	$super_filtered_count = 0;
	if ( $is_multisite && function_exists( 'get_site_option' ) ) {
		$raw_super_value = sagnis_security_visibility_raw_sitemeta_value( 'site_admins' );
		if ( null !== $raw_super_value ) {
			$raw_super       = sagnis_security_visibility_normalize_strings( sagnis_security_visibility_maybe_unserialize( $raw_super_value ) );
			$filtered_super  = sagnis_security_visibility_normalize_strings( get_site_option( 'site_admins', array() ) );
			$super_raw_count = count( $raw_super );
			$super_filtered_count = count( $filtered_super );
			$super_opt_changed    = $raw_super !== $filtered_super;
		}
	}

	$has_issue = ! empty( $missing_normal ) || ! empty( $missing_list ) || $count_mismatch || ! $list_args_valid || $super_opt_changed;

	if ( ! $has_issue ) {
		$desc = $can_details
			? sprintf(
				'<p>%s <strong>%d</strong> %s</p><p>%s</p>',
				sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Found' ) ),
				count( $raw_ids ),
				sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'administrator accounts directly in the database, and get_users() plus the Users list table query filters return the exact same user IDs.' ) ),
				sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'User email addresses are never read or displayed by this check. Code that also filters raw database queries or suppresses Site Health itself can evade hook-based comparisons.' ) )
			)
			: '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Administrator accounts returned by WordPress user queries match the direct database records.' ) ) . '</p>';

		return sagnis_security_visibility_result(
			$test_slug,
			sagnis_security_visibility_translate( 'Administrator accounts are visible in user lists' ),
			'good',
			$desc,
			$actions
		);
	}

	if ( ! $can_details ) {
		$desc = '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Some administrator account records differ between direct database checks and the lists returned by WordPress user queries. Security, membership, or hosting plugins sometimes filter user lists intentionally, while malicious code can hide administrator accounts. A user with full management permissions (manage_options) should review the administrator accounts.' ) ) . '</p>';
		$desc .= '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'This is a review signal, not proof of a compromise.' ) ) . '</p>';

		return sagnis_security_visibility_result(
			$test_slug,
			sagnis_security_visibility_translate( 'Administrator account visibility needs review' ),
			'recommended',
			$desc,
			$actions
		);
	}

	$items   = array();
	$items[] = sprintf(
		'%s <strong>%d</strong>; get_users(): <strong>%d</strong>; %s: <strong>%d</strong>.',
		sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Administrators in raw database:' ) ),
		count( $raw_ids ),
		count( $normal_ids ),
		sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'after users_list_table_query_args' ) ),
		count( $list_ids )
	);

	if ( ! empty( $missing_normal ) ) {
		$items[] = sprintf(
			'%s %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Database administrator user IDs absent from get_users() results:' ) ),
			sagnis_security_visibility_format_item_list( $missing_normal )
		);
	}

	if ( ! empty( $missing_list ) ) {
		$items[] = sprintf(
			'%s %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Database administrator user IDs absent after users_list_table_query_args:' ) ),
			sagnis_security_visibility_format_item_list( $missing_list )
		);
	}

	if ( $count_mismatch && empty( $missing_normal ) && empty( $missing_list ) ) {
		$items[] = sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'The count of administrator IDs returned by user queries differs from the database count (duplicate or extra non-administrator IDs may be injected).' ) );
	}

	if ( ! $list_args_valid ) {
		$items[] = sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'A filter on users_list_table_query_args returned a non-array value, breaking the Users list query arguments.' ) );
	}

	if ( $super_opt_changed ) {
		$items[] = sprintf(
			'%s <strong>%d</strong> %s <strong>%d</strong> %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Network site_admins option differs from raw site meta: raw count' ) ),
			$super_raw_count,
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'vs filtered get_site_option() count' ) ),
			$super_filtered_count,
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( '(super-admin usernames are not displayed).' ) )
		);
	}

	$desc = '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Direct database queries bypass WP_User_Query hooks, so the difference below comes from code filtering user queries or user query arguments:' ) ) . '</p>';
	$desc .= '<ul><li>' . implode( '</li><li>', $items ) . '</li></ul>';
	$desc .= '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Why this can be legitimate: security, membership, and hosting plugins may intentionally filter administrator visibility with pre_user_query, pre_get_users, users_pre_query, users_list_table_query_args, or found_users_query (for example to hide other admins from non-super-admins). Review which active plugin or mu-plugin adds those filters before assuming a compromise. Only user IDs and counts are shown; administrator emails and logins are never output.' ) ) . '</p>';

	return sagnis_security_visibility_result(
		$test_slug,
		sagnis_security_visibility_translate( 'Administrator accounts may be hidden from user lists' ),
		'recommended',
		$desc,
		$actions
	);
}

/**
 * Site Health direct test: plugin inventory and active option visibility.
 *
 * Compares unfiltered get_plugins(), get_mu_plugins(), and get_dropins() against
 * all_plugins and plugins_list results, and compares get_option('active_plugins')
 * (and multisite active_sitewide_plugins) against raw database values.
 *
 * @return array Site Health test result.
 */
function sagnis_site_health_hidden_plugins_test() {
	$test_slug = 'sagnis_hidden_plugins';
	$actions   = sagnis_security_visibility_build_actions(
		array(
			array( admin_url( 'plugins.php' ), sagnis_security_visibility_translate( 'Review Plugins screen' ) ),
			array( admin_url( 'site-health.php?tab=debug' ), sagnis_security_visibility_translate( 'Open Site Health Info' ) ),
		)
	);

	if ( ! function_exists( 'get_plugins' ) && defined( 'ABSPATH' ) && file_exists( ABSPATH . 'wp-admin/includes/plugin.php' ) ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
	}

	$can_details = sagnis_security_visibility_can_view_details();
	$is_multisite = function_exists( 'is_multisite' ) && is_multisite();

	$raw_plugins = function_exists( 'get_plugins' ) ? (array) get_plugins() : array();
	$raw_keys    = array();
	foreach ( array_keys( $raw_plugins ) as $plugin_file ) {
		$raw_keys[] = (string) $plugin_file;
	}
	sort( $raw_keys, SORT_STRING );

	$filtered_all         = function_exists( 'apply_filters' ) ? apply_filters( 'all_plugins', $raw_plugins ) : $raw_plugins;
	$all_plugins_invalid  = ! is_array( $filtered_all );
	if ( ! is_array( $filtered_all ) ) {
		$filtered_all = array();
	}

	$filtered_all_keys = array();
	foreach ( array_keys( $filtered_all ) as $plugin_file ) {
		$filtered_all_keys[] = (string) $plugin_file;
	}
	sort( $filtered_all_keys, SORT_STRING );

	$mu_plugins = function_exists( 'get_mu_plugins' ) ? (array) get_mu_plugins() : array();
	$dropins    = function_exists( 'get_dropins' ) ? (array) get_dropins() : array();
	$mu_keys    = array_map( 'strval', array_keys( $mu_plugins ) );
	$dropin_keys = array_map( 'strval', array_keys( $dropins ) );
	sort( $mu_keys, SORT_STRING );
	sort( $dropin_keys, SORT_STRING );

	$raw_active_value = sagnis_security_visibility_raw_option_value( 'active_plugins' );
	$raw_active       = null !== $raw_active_value
		? sagnis_security_visibility_normalize_strings( sagnis_security_visibility_maybe_unserialize( $raw_active_value ) )
		: array();
	$filtered_active  = function_exists( 'get_option' )
		? sagnis_security_visibility_normalize_strings( get_option( 'active_plugins', array() ) )
		: array();

	// Build list-table groups mirroring WP_Plugins_List_Table::prepare_items().
	$show_mu = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'show_advanced_plugins', true, 'mustuse' ) : true;
	$show_dropins = function_exists( 'apply_filters' ) ? (bool) apply_filters( 'show_advanced_plugins', true, 'dropins' ) : true;

	$active_group   = array();
	$inactive_group = array();
	foreach ( $filtered_all as $plugin_file => $data ) {
		$file = (string) $plugin_file;
		if ( in_array( $file, $raw_active, true ) ) {
			$active_group[ $file ] = $data;
		} else {
			$inactive_group[ $file ] = $data;
		}
	}

	$groups = array(
		'all'      => $filtered_all,
		'active'   => $active_group,
		'inactive' => $inactive_group,
		'mustuse'  => $show_mu ? $mu_plugins : array(),
		'dropins'  => $show_dropins ? $dropins : array(),
	);
	$filtered_groups       = function_exists( 'apply_filters' ) ? apply_filters( 'plugins_list', $groups ) : $groups;
	$plugins_list_invalid  = ! is_array( $filtered_groups );
	if ( ! is_array( $filtered_groups ) ) {
		$filtered_groups = array();
	}

	$group_keys = static function ( $group_array, $key ) {
		if ( ! is_array( $group_array ) || ! isset( $group_array[ $key ] ) || ! is_array( $group_array[ $key ] ) ) {
			return array();
		}
		return array_map( 'strval', array_keys( $group_array[ $key ] ) );
	};

	$listed_all_keys      = $group_keys( $filtered_groups, 'all' );
	$listed_active_keys   = $group_keys( $filtered_groups, 'active' );
	$listed_mu_keys       = $group_keys( $filtered_groups, 'mustuse' );
	$listed_dropin_keys   = $group_keys( $filtered_groups, 'dropins' );

	$removed_by_all_plugins      = array_values( array_diff( $raw_keys, $filtered_all_keys ) );
	$removed_by_plugins_list     = array_values( array_diff( $filtered_all_keys, $listed_all_keys ) );
	$all_missing_from_table      = array_values( array_unique( array_merge( $removed_by_all_plugins, $removed_by_plugins_list ) ) );
	sort( $all_missing_from_table, SORT_STRING );

	// Active plugins that run on the site but disappear from the visible 'all' list.
	$hidden_active = array_values( array_intersect( $all_missing_from_table, $raw_active ) );

	// Plugins visible in 'all' but removed from the 'active' tab (single site).
	$hidden_from_active_tab = array();
	if ( ! $is_multisite ) {
		$visible_active_keys = array_values( array_intersect( $filtered_all_keys, $raw_active ) );
		$hidden_from_active_tab = array_values( array_diff( $visible_active_keys, $listed_active_keys ) );
	}

	$missing_mu      = $show_mu ? array_values( array_diff( $mu_keys, $listed_mu_keys ) ) : array();
	$missing_dropins = $show_dropins ? array_values( array_diff( $dropin_keys, $listed_dropin_keys ) ) : array();

	// Allow known intentional self-hiding plugins (e.g. verified host management agent) to be explicitly ignored.
	$allowed_hidden = function_exists( 'apply_filters' )
		? sagnis_security_visibility_normalize_strings( apply_filters( 'sagnis.security_visibility_allowed_hidden_plugins', array() ) )
		: array();
	if ( ! empty( $allowed_hidden ) ) {
		$removed_by_all_plugins  = array_values( array_diff( $removed_by_all_plugins, $allowed_hidden ) );
		$removed_by_plugins_list = array_values( array_diff( $removed_by_plugins_list, $allowed_hidden ) );
		$all_missing_from_table  = array_values( array_diff( $all_missing_from_table, $allowed_hidden ) );
		$hidden_active           = array_values( array_diff( $hidden_active, $allowed_hidden ) );
		$hidden_from_active_tab  = array_values( array_diff( $hidden_from_active_tab, $allowed_hidden ) );
		$missing_mu              = array_values( array_diff( $missing_mu, $allowed_hidden ) );
		$missing_dropins         = array_values( array_diff( $missing_dropins, $allowed_hidden ) );
	}

	$active_added_by_filter   = array_values( array_diff( $filtered_active, $raw_active ) );
	$active_removed_by_filter = array_values( array_diff( $raw_active, $filtered_active ) );
	$active_opt_changed       = $raw_active !== $filtered_active;

	$sitewide_opt_changed = false;
	$sitewide_added       = array();
	$sitewide_removed     = array();
	if ( $is_multisite && function_exists( 'get_site_option' ) ) {
		$raw_sitewide_value = sagnis_security_visibility_raw_sitemeta_value( 'active_sitewide_plugins' );
		if ( null !== $raw_sitewide_value ) {
			$raw_sitewide = sagnis_security_visibility_normalize_strings( sagnis_security_visibility_maybe_unserialize( $raw_sitewide_value ) );
			$filtered_sitewide = sagnis_security_visibility_normalize_strings( get_site_option( 'active_sitewide_plugins', array() ) );
			if ( $raw_sitewide !== $filtered_sitewide ) {
				$sitewide_opt_changed = true;
				$sitewide_added   = array_values( array_diff( $filtered_sitewide, $raw_sitewide ) );
				$sitewide_removed = array_values( array_diff( $raw_sitewide, $filtered_sitewide ) );
			}
		}
	}

	$has_issue = ! empty( $removed_by_all_plugins )
		|| ! empty( $removed_by_plugins_list )
		|| ! empty( $hidden_from_active_tab )
		|| ! empty( $missing_mu )
		|| ! empty( $missing_dropins )
		|| $active_opt_changed
		|| $sitewide_opt_changed
		|| $all_plugins_invalid
		|| $plugins_list_invalid;

	$inventory_note = sprintf(
		'<p>%s <strong>%d</strong> %s <strong>%d</strong> %s <strong>%d</strong> %s</p>',
		sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Inventoried' ) ),
		count( $raw_keys ),
		sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'filesystem plugins,' ) ),
		count( $mu_keys ),
		sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'must-use plugins, and' ) ),
		count( $dropin_keys ),
		sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'drop-ins.' ) )
	);

	if ( ! $has_issue ) {
		$desc = $inventory_note;
		$desc .= '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'The unfiltered get_plugins(), get_mu_plugins(), and get_dropins() inventories match the results after the all_plugins and plugins_list filters, and the active_plugins option matches the raw database value.' ) ) . '</p>';
		$desc .= '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Code that filters raw database queries or suppresses Site Health itself can evade hook-based checks.' ) ) . '</p>';

		return sagnis_security_visibility_result(
			$test_slug,
			sagnis_security_visibility_translate( 'Plugin lists and active plugins match unfiltered sources' ),
			'good',
			$desc,
			$actions
		);
	}

	if ( ! $can_details ) {
		$desc = $inventory_note;
		$desc .= '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'One or more plugin lists or active plugin settings differ from direct filesystem and database records. Hosting, security, or management plugins often filter plugin visibility intentionally, while malicious code can hide plugins from wp-admin. A user with full management permissions (manage_options) should review installed and active plugins.' ) ) . '</p>';
		$desc .= '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'This is a review signal, not proof of malware.' ) ) . '</p>';

		return sagnis_security_visibility_result(
			$test_slug,
			sagnis_security_visibility_translate( 'Plugin visibility needs administrator review' ),
			'recommended',
			$desc,
			$actions
		);
	}

	$items = array();

	if ( ! empty( $hidden_active ) ) {
		$items[] = sprintf(
			'<strong>%s</strong> (%d): %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Active plugins missing from the visible plugin list' ) ),
			count( $hidden_active ),
			sagnis_security_visibility_format_item_list( $hidden_active )
		);
	}

	if ( ! empty( $removed_by_all_plugins ) ) {
		$items[] = sprintf(
			'%s (%d): %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Removed from the all_plugins filter' ) ),
			count( $removed_by_all_plugins ),
			sagnis_security_visibility_format_item_list( $removed_by_all_plugins )
		);
	}

	if ( ! empty( $removed_by_plugins_list ) ) {
		$items[] = sprintf(
			'%s (%d): %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Removed from the plugins_list “all” group' ) ),
			count( $removed_by_plugins_list ),
			sagnis_security_visibility_format_item_list( $removed_by_plugins_list )
		);
	}

	if ( ! empty( $hidden_from_active_tab ) ) {
		$items[] = sprintf(
			'%s (%d): %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Active plugins hidden from the “Active” view by plugins_list' ) ),
			count( $hidden_from_active_tab ),
			sagnis_security_visibility_format_item_list( $hidden_from_active_tab )
		);
	}

	if ( ! empty( $missing_mu ) ) {
		$items[] = sprintf(
			'%s (%d): %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Must-use plugins absent from the list table group' ) ),
			count( $missing_mu ),
			sagnis_security_visibility_format_item_list( $missing_mu )
		);
	}

	if ( ! empty( $missing_dropins ) ) {
		$items[] = sprintf(
			'%s (%d): %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Drop-ins absent from the list table group' ) ),
			count( $missing_dropins ),
			sagnis_security_visibility_format_item_list( $missing_dropins )
		);
	}

	if ( $all_plugins_invalid ) {
		$items[] = sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'An all_plugins filter callback returned a non-array value.' ) );
	}
	if ( $plugins_list_invalid ) {
		$items[] = sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'A plugins_list filter callback returned a non-array value.' ) );
	}

	if ( $active_opt_changed ) {
		$detail = '';
		if ( ! empty( $active_removed_by_filter ) ) {
			$detail .= sprintf(
				' %s %s',
				sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'In raw DB but removed by get_option filters:' ) ),
				sagnis_security_visibility_format_item_list( $active_removed_by_filter )
			);
		}
		if ( ! empty( $active_added_by_filter ) ) {
			$detail .= sprintf(
				' %s %s',
				sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Added at runtime by option_active_plugins/pre_option filters (not in DB):' ) ),
				sagnis_security_visibility_format_item_list( $active_added_by_filter )
			);
		}
		$items[] = sprintf(
			'<strong>%s</strong> %s %d %s %d.%s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'active_plugins option mismatch:' ) ),
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'raw DB count' ) ),
			count( $raw_active ),
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'vs filtered count' ) ),
			count( $filtered_active ),
			$detail
		);
	}

	if ( $sitewide_opt_changed ) {
		$items[] = sprintf(
			'<strong>%s</strong> %s %s',
			sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Network active_sitewide_plugins option differs from raw sitemeta.' ) ),
			! empty( $sitewide_removed ) ? sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Removed by filters:' ) ) . ' ' . sagnis_security_visibility_format_item_list( $sitewide_removed ) : '',
			! empty( $sitewide_added ) ? sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Added by filters:' ) ) . ' ' . sagnis_security_visibility_format_item_list( $sitewide_added ) : ''
		);
	}

	$desc = '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Compared unfiltered plugin discovery and raw database options against the filtered lists used by the Plugins screen:' ) ) . '</p>';
	$desc .= '<ul><li>' . implode( '</li><li>', $items ) . '</li></ul>';

	if ( empty( $hidden_active ) && ! $active_opt_changed && ! $sitewide_opt_changed ) {
		$desc .= '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'None of the differing plugins are in the raw database active_plugins list, which is consistent with a benign UI filter hiding inactive plugins rather than concealing running code.' ) ) . '</p>';
	}

	$desc .= '<p>' . sagnis_security_visibility_esc_html( sagnis_security_visibility_translate( 'Why this can be legitimate: hosting, security, and management plugins frequently hide themselves or filter lists through all_plugins, plugins_list, option_active_plugins, or pre_option_active_plugins. Treat this warning as an investigation prompt, not proof of malware. Audit active plugins, mu-plugins, and recently modified code. If a verified host plugin intentionally self-hides, add its plugin file to the sagnis.security_visibility_allowed_hidden_plugins filter (plugin list omissions only).' ) ) . '</p>';

	return sagnis_security_visibility_result(
		$test_slug,
		sagnis_security_visibility_translate( 'Plugin lists or active plugin settings differ from raw sources' ),
		'recommended',
		$desc,
		$actions
	);
}

/**
 * Registers Sagnis security visibility checks as direct Site Health tests.
 *
 * Direct tests run synchronously when site-health.php loads (an is_admin()
 * context), so they work on the standard Site Health Status screen without
 * needing custom REST or admin-ajax routes. skip_cron is set because these
 * admin-only checks compare what an administrator sees on admin screens.
 *
 * @param array $tests Site Health tests array.
 * @return array
 */
function sagnis_filter_security_visibility_site_status_tests( $tests ) {
	if ( ! is_array( $tests ) ) {
		return $tests;
	}

	if ( ! isset( $tests['direct'] ) || ! is_array( $tests['direct'] ) ) {
		$tests['direct'] = array();
	}

	$tests['direct']['sagnis_hidden_admin_accounts'] = array(
		'label'     => sagnis_security_visibility_translate( 'Administrator account visibility' ),
		'test'      => 'sagnis_site_health_hidden_admin_accounts_test',
		'skip_cron' => true,
	);

	$tests['direct']['sagnis_hidden_plugins'] = array(
		'label'     => sagnis_security_visibility_translate( 'Plugin list and active plugin visibility' ),
		'test'      => 'sagnis_site_health_hidden_plugins_test',
		'skip_cron' => true,
	);

	return $tests;
}

add_filter( 'site_status_tests', 'sagnis_filter_security_visibility_site_status_tests' );
