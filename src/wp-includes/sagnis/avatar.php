<?php
/**
 * Sagnis privacy-preserving avatar defaults.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Whether the administrator explicitly enabled Gravatar integration.
 *
 * @return bool
 */
function sagnis_gravatar_enabled() {
	return defined( 'SAGNIS_ENABLE_GRAVATAR' ) && (bool) SAGNIS_ENABLE_GRAVATAR;
}

/**
 * Whether an avatar default is an explicitly supplied remote URL.
 *
 * Explicit URLs remain available to themes and plugins. Sagnis only replaces
 * WordPress's email-based provider defaults when Gravatar is disabled.
 *
 * @param mixed $default Avatar default.
 * @return bool
 */
function sagnis_avatar_default_is_remote_url( $default ) {
	return is_string( $default ) && (bool) preg_match( '#^https?://#i', $default );
}

/**
 * Returns the local neutral avatar URL.
 *
 * @return string
 */
function sagnis_local_avatar_url() {
	return sagnis_asset_url( 'avatar-mystery.svg' );
}

/**
 * Forces the privacy-preserving default when Gravatar is disabled.
 *
 * @param mixed $value Existing option value.
 * @return mixed
 */
function sagnis_filter_avatar_default_option( $value ) {
	return sagnis_gravatar_enabled() ? $value : 'mystery';
}

/**
 * Keeps avatar_default from being changed behind the administrator's back.
 *
 * @param mixed  $value     New value.
 * @param mixed  $old_value Previous value.
 * @param string $option    Option name.
 * @return mixed
 */
function sagnis_filter_avatar_default_update( $value, $old_value, $option ) {
	unset( $old_value, $option );
	return sagnis_gravatar_enabled() ? $value : 'mystery';
}

/**
 * Removes provider and generated-avatar choices from the default-avatar UI.
 *
 * @param string[] $defaults Default avatar choices.
 * @return string[]
 */
function sagnis_filter_avatar_defaults( $defaults ) {
	if ( sagnis_gravatar_enabled() ) {
		return $defaults;
	}

	return array(
		'mystery' => isset( $defaults['mystery'] ) ? $defaults['mystery'] : __( 'Mystery Person' ),
	);
}

/**
 * Replaces WordPress's email-based avatar URL with a local asset by default.
 *
 * WordPress may normalize an email and compute an in-process hash before this
 * filter runs, but the hash is never sent to Gravatar in the default Sagnis
 * configuration. A post-resolution filter preserves plugin-provided avatar
 * overrides that run later in the normal WordPress filter chain.
 *
 * @param array $args        Resolved avatar arguments.
 * @param mixed $id_or_email Avatar identifier.
 * @return array
 */
function sagnis_filter_avatar_data( $args, $id_or_email ) {
	unset( $id_or_email );

	if ( sagnis_gravatar_enabled() || ! is_array( $args ) ) {
		return $args;
	}

	if ( isset( $args['default'] ) && sagnis_avatar_default_is_remote_url( $args['default'] ) ) {
		return $args;
	}

	$args['url']          = sagnis_local_avatar_url();
	$args['found_avatar'] = false;

	return $args;
}

add_filter( 'default_option_avatar_default', 'sagnis_filter_avatar_default_option' );
add_filter( 'pre_option_avatar_default', 'sagnis_filter_avatar_default_option' );
add_filter( 'pre_update_option_avatar_default', 'sagnis_filter_avatar_default_update', 10, 3 );
add_filter( 'avatar_defaults', 'sagnis_filter_avatar_defaults' );
add_filter( 'get_avatar_data', 'sagnis_filter_avatar_data', 10, 2 );
