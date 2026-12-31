<?php
/**
 * Hook-based Sagnis strings in block editor welcome guides and editor help links.
 *
 * Gutenberg's compiled JS runs strings through wp.i18n.__(), which applies the
 * client-side i18n.gettext filter. Injecting before wp-i18n guarantees the filter
 * is registered before editor bundles execute.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the inline JavaScript filter for editor i18n strings.
 *
 * Only strings in the default (WordPress core) text domain are matched so
 * third-party plugin and block text domains are never altered.
 *
 * @return string
 */
function sagnis_editor_i18n_script() {
	$strings = array(
		'In the WordPress editor, each paragraph, image, or video is presented as a distinct “block” of content.' => 'In the Sagnis editor, each paragraph, image, or video is presented as a distinct “block” of content.',
	);

	return sprintf(
		'( function( hooks ) { if ( ! hooks || typeof hooks.addFilter !== "function" ) { return; } var strings = %1$s, docsUrl = %2$s; hooks.addFilter( "i18n.gettext", "sagnis/editor-branding", function( translation, text, domain ) { if ( domain && domain !== "default" ) { return translation; } if ( strings.hasOwnProperty( text ) ) { return strings[ text ]; } if ( text === "https://wordpress.org/documentation/article/wordpress-block-editor/" ) { return docsUrl; } return translation; } ); } )( window.wp && window.wp.hooks );',
		wp_json_encode( $strings ),
		wp_json_encode( sagnis_docs_url() )
	);
}

/**
 * Registers the editor i18n filter before wp-i18n loads on block editor screens.
 */
function sagnis_enqueue_block_editor_branding() {
	wp_add_inline_script( 'wp-i18n', sagnis_editor_i18n_script(), 'before' );
}

add_action( 'enqueue_block_editor_assets', 'sagnis_enqueue_block_editor_branding' );
