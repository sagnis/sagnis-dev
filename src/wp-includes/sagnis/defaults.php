<?php
/**
 * Sagnis default behavior hardening.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Defaults new content to closed comments and pingbacks without changing
 * existing stored options.
 *
 * @param mixed  $value  Existing default value.
 * @param string $option Option name.
 * @return mixed
 */
function sagnis_filter_default_discussion_option( $value, $option = '' ) {
	return in_array( $option, array( 'default_comment_status', 'default_ping_status' ), true ) ? 'closed' : $value;
}

/**
 * Keeps pingbacks and trackbacks off for new installations by default.
 *
 * @param mixed  $value  Existing default value.
 * @param string $option Option name.
 * @return mixed
 */
function sagnis_filter_default_ping_feature_option( $value, $option = '' ) {
	if ( 'default_pingback_flag' === $option ) {
		return (bool) apply_filters( 'sagnis.pingbacks_enabled', false ) ? $value : 0;
	}

	if ( 'use_trackback' === $option ) {
		return (bool) apply_filters( 'sagnis.trackbacks_enabled', false ) ? $value : 0;
	}

	return $value;
}

function sagnis_set_default_discussion_options( $user ) {
	unset( $user );
	if ( 'closed' !== get_option( 'default_comment_status' ) ) {
		update_option( 'default_comment_status', 'closed' );
	}
	if ( 'closed' !== get_option( 'default_ping_status' ) ) {
		update_option( 'default_ping_status', 'closed' );
	}
	update_option( 'default_pingback_flag', (bool) apply_filters( 'sagnis.pingbacks_enabled', false ) ? 1 : 0 );
	update_option( 'use_trackback', (bool) apply_filters( 'sagnis.trackbacks_enabled', false ) ? 1 : 0 );
}

function sagnis_filter_random_content_redirect( $enabled ) {
	return (bool) apply_filters( 'sagnis.random_content_redirect_enabled', false ) ? (bool) $enabled : false;
}

function sagnis_maybe_flush_random_content_rules() {
	if ( defined( 'WP_INSTALLING' ) && WP_INSTALLING ) {
		return;
	}

	$option = 'sagnis_random_content_rules_hardened_v1';
	// Store completion flag in an autoloaded blog option so steady-state requests cost zero SQL queries.
	$done = get_option( $option, false );
	if ( $done ) {
		return;
	}
	if ( function_exists( 'is_multisite' ) && is_multisite() && get_site_option( $option, false ) ) {
		// One-time migration of flag stored in network sitemeta by earlier builds (string matches core option type).
		update_option( $option, '1', true );
		return;
	}

	flush_rewrite_rules( false );
	update_option( $option, '1', true );
}

add_filter( 'default_option_default_comment_status', 'sagnis_filter_default_discussion_option', 10, 2 );
add_filter( 'default_option_default_ping_status', 'sagnis_filter_default_discussion_option', 10, 2 );
add_filter( 'default_site_option_default_comment_status', 'sagnis_filter_default_discussion_option', 10, 2 );
add_filter( 'default_site_option_default_ping_status', 'sagnis_filter_default_discussion_option', 10, 2 );
add_filter( 'default_option_default_pingback_flag', 'sagnis_filter_default_ping_feature_option', 10, 2 );
add_filter( 'default_option_use_trackback', 'sagnis_filter_default_ping_feature_option', 10, 2 );
add_filter( 'default_site_option_default_pingback_flag', 'sagnis_filter_default_ping_feature_option', 10, 2 );
add_filter( 'default_site_option_use_trackback', 'sagnis_filter_default_ping_feature_option', 10, 2 );
add_filter( 'wp_enable_random_content_redirect', 'sagnis_filter_random_content_redirect' );
add_action( 'wp_install', 'sagnis_set_default_discussion_options' );
add_action( 'init', 'sagnis_maybe_flush_random_content_rules', 99 );
