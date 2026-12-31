<?php
/**
 * Hook-based Sagnis branding for error, fatal-error, and maintenance messages.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/i18n.php';

require_once __DIR__ . '/brand-tokens.php';

/**
 * Filters default error title and troubleshooting label via gettext.
 *
 * Plain string values only — never call __() inside a gettext filter.
 *
 * @param string $translation Translated text.
 * @param string $text        Original string.
 * @return string
 */
function sagnis_filter_error_gettext( $translation, $text ) {
	if ( 'WordPress &rsaquo; Error' !== $text && 'Learn more about troubleshooting WordPress.' !== $text ) {
		return $translation;
	}

	$token_rules = array(
		'WordPress &rsaquo; Error' => 'brand',
	);

	$token_result = sagnis_apply_brand_token_rules( $translation, $text, $token_rules );
	if ( null !== $token_result ) {
		return sagnis_i18n_t( $token_result, 'sagnis' );
	}

	if ( 'Learn more about troubleshooting WordPress.' === $text ) {
		return sagnis_i18n_t( 'Learn more about troubleshooting your site.', 'sagnis' );
	}

	return $translation;
}

/**
 * Points fatal-error troubleshooting links to Sagnis resources.
 *
 * @param string $message Fatal error HTML message.
 * @return string
 */
function sagnis_filter_php_error_message( $message ) {
	if ( ! is_string( $message ) ) {
		return $message;
	}

	$message = str_replace( 'https://wordpress.org/documentation/article/faq-troubleshooting/', sagnis_docs_url(), $message );
	$message = str_replace( 'https://wordpress.org/support/forums/', sagnis_support_url(), $message );

	return $message;
}

add_filter( 'gettext', 'sagnis_filter_error_gettext', 10, 2 );
add_filter( 'wp_php_error_message', 'sagnis_filter_php_error_message' );
