<?php
/**
 * Multisite membership lookup on resolved Sagnis site table prefixes (#301).
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves `is_user_member_of_blog` capability meta keys via get_blog_prefix().
 *
 * Core WordPress computes the key from `$wpdb->base_prefix` (e.g. `wp_2_capabilities`),
 * which misses users on padded layouts whose role meta lives in
 * `wp_00002_capabilities` or `wp_00001_capabilities`. The `is_user_member_of_blog`
 * filter only runs after WordPress has validated both the user and the blog, so
 * here we only re-check the capability meta key when the resolved key differs.
 *
 * @param bool $is_member Whether the user is a member of the blog.
 * @param int  $user_id   User ID.
 * @param int  $blog_id   Blog ID.
 * @return bool
 */
function sagnis_filter_is_user_member_of_blog( $is_member, $user_id, $blog_id ) {
	global $wpdb;

	if ( ! isset( $wpdb ) || ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_blog_prefix' ) ) {
		return $is_member;
	}

	$user_id = (int) $user_id;
	$blog_id = (int) $blog_id;
	if ( $user_id < 1 || $blog_id < 1 ) {
		return $is_member;
	}

	$resolved_key    = $wpdb->get_blog_prefix( $blog_id ) . 'capabilities';
	$core_default_key = 1 === $blog_id ? $wpdb->base_prefix . 'capabilities' : $wpdb->base_prefix . $blog_id . '_capabilities';

	// Legacy/unpadded layout uses the exact key core already checked.
	if ( $resolved_key === $core_default_key ) {
		return $is_member;
	}

	$caps = get_user_meta( $user_id, $resolved_key, true );
	return is_array( $caps );
}
add_filter( 'is_user_member_of_blog', 'sagnis_filter_is_user_member_of_blog', 10, 3 );
