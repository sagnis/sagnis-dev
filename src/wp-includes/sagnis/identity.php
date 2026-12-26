<?php
/**
 * Hook-based Sagnis identity for login, admin chrome, metadata, and the admin bar.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/i18n.php';

require_once __DIR__ . '/brand-tokens.php';

/**
 * Replaces a trailing WordPress browser-title suffix with Sagnis.
 *
 * @param string $browser_title Browser title produced by core.
 * @return string
 */
function sagnis_filter_browser_title( $browser_title ) {
	$browser_title = (string) $browser_title;

	if ( sagnis_branding_is_stock() ) {
		return $browser_title;
	}

	if ( ! sagnis_branding_is_sagnis() ) {
		$theme = sagnis_branding_theme();
		$brand = isset( $theme['brand_name'] ) ? (string) $theme['brand_name'] : sagnis_branding_site_name();
		if ( str_ends_with( $browser_title, 'WordPress' ) ) {
			return substr( $browser_title, 0, -strlen( 'WordPress' ) ) . $brand;
		}
		return $browser_title . ' &#8212; ' . $brand;
	}

	if ( str_ends_with( $browser_title, 'WordPress' ) ) {
		return substr( $browser_title, 0, -strlen( 'WordPress' ) ) . 'Sagnis';
	}

	return $browser_title;
}

/**
 * Filters the login page title.
 *
 * @param string $login_title Login browser title.
 * @return string
 */
function sagnis_filter_login_title( $login_title ) {
	return sagnis_filter_browser_title( $login_title );
}

/**
 * Uses the Sagnis display name for outgoing email From headers instead of WordPress.
 *
 * Leaves the From email address domain untouched for deliverability.
 *
 * @param string $from_name Existing From name.
 * @return string
 */
function sagnis_filter_mail_from_name( $from_name ) {
	if ( ! sagnis_branding_is_sagnis() ) {
		$theme = sagnis_branding_theme();
		return isset( $theme['brand_name'] ) && '' !== $theme['brand_name'] ? (string) $theme['brand_name'] : sagnis_branding_site_name();
	}

	return 'Sagnis';
}

/**
 * Wrapper for the admin title filter.
 *
 * @param string $admin_title Admin browser title.
 * @return string
 */
function sagnis_filter_admin_title( $admin_title ) {
	return sagnis_filter_browser_title( $admin_title );
}

/**
 * Returns the accessible login logo link text.
 *
 * @param string $text Existing text.
 * @return string
 */
function sagnis_login_header_text( $text ) {
	if ( sagnis_branding_is_stock() ) {
		return $text;
	}
	if ( ! sagnis_branding_is_sagnis() ) {
		$theme = sagnis_branding_theme();
		return isset( $theme['brand_name'] ) && '' !== $theme['brand_name'] ? (string) $theme['brand_name'] : sagnis_branding_site_name();
	}
	unset( $text );
	return __( 'Sagnis', 'sagnis' );
}

/**
 * Returns the login logo URL (Sagnis home by default, site home when hidden).
 *
 * @param string $url Existing login header URL.
 * @return string
 */
function sagnis_filter_login_headerurl( $url ) {
	if ( sagnis_branding_is_stock() ) {
		return $url;
	}
	if ( ! sagnis_branding_is_sagnis() ) {
		$theme = sagnis_branding_theme();
		return ! empty( $theme['link_url'] ) ? (string) $theme['link_url'] : home_url( '/' );
	}

	return sagnis_home_url();
}

/**
 * Adds a white-label body class to the login screen when branding is hidden.
 *
 * @param string[] $classes Login body classes.
 * @return string[]
 */
function sagnis_filter_login_body_class( $classes ) {
	if ( ! is_array( $classes ) || sagnis_branding_is_sagnis() ) {
		return $classes;
	}
	$classes[] = sagnis_branding_is_stock() ? 'login-sagnis-stock' : 'login-sagnis-custom';
	return $classes;
}

/**
 * Prints minimal custom-brand login logo and accent CSS (local or validated URL, escaped).
 */
function sagnis_print_custom_login_styles() {
	if ( sagnis_branding_is_sagnis() || sagnis_branding_is_stock() ) {
		return;
	}
	$theme  = sagnis_branding_theme();
	$logo   = isset( $theme['logo_url'] ) ? (string) $theme['logo_url'] : '';
	$w      = isset( $theme['logo_width'] ) ? (int) $theme['logo_width'] : 180;
	$h      = isset( $theme['logo_height'] ) ? (int) $theme['logo_height'] : 64;
	$accent = isset( $theme['accent_color'] ) ? (string) $theme['accent_color'] : '';

	echo '<style id="sagnis-custom-brand-login">';
	if ( '' !== $logo ) {
		echo '.login h1 a{background-image:url("' . esc_url( $logo ) . '")!important;background-size:contain;background-position:center center;background-repeat:no-repeat;width:' . (int) $w . 'px!important;max-width:100%;height:' . (int) $h . 'px!important;text-indent:-9999px;display:block;margin:0 auto 24px;overflow:hidden;}';
	} else {
		echo '.login h1 a{background-image:none!important;width:auto;max-width:100%;height:auto;text-indent:0;font-size:24px;font-weight:600;line-height:1.3;display:inline-block;margin:0 auto 24px;}';
	}
	if ( '' !== $accent && preg_match( '/^#[0-9A-Fa-f]{6}$/', $accent ) ) {
		echo '.login .button-primary{background-color:' . esc_attr( $accent ) . ';border-color:' . esc_attr( $accent ) . ';}';
	}
	echo '</style>' . "\n";
}

/**
 * Enqueues the Sagnis login identity stylesheet.
 */
function sagnis_login_enqueue_scripts() {
	if ( sagnis_branding_is_stock() ) {
		// Stock theme uses WordPress core login.css and local logo untouched.
		return;
	}
	if ( ! sagnis_branding_is_sagnis() ) {
		$theme = sagnis_branding_theme();
		if ( ! empty( $theme['stylesheet_url'] ) ) {
			wp_enqueue_style( 'sagnis-branding-login', (string) $theme['stylesheet_url'], array(), sagnis_version() );
		}
		return;
	}

	wp_enqueue_style(
		'sagnis-login',
		sagnis_asset_url( 'login.css' ),
		array(),
		sagnis_version()
	);
}

/**
 * Returns the Sagnis admin footer identity line.
 *
 * @return string
 */
function sagnis_filter_admin_footer_text() {
	if ( sagnis_branding_is_stock() ) {
		$text = sprintf(
			__( 'Thank you for creating with <a href="%s">WordPress</a>.' ),
			esc_url( 'https://wordpress.org/' )
		);
		return '<span id="footer-thankyou">' . $text . '</span>';
	}
	if ( ! sagnis_branding_is_sagnis() ) {
		$theme = sagnis_branding_theme();
		return '<span id="footer-thankyou">' . esc_html( (string) $theme['footer_text'] ) . '</span>';
	}

	return sprintf(
		'<span id="footer-thankyou">%s</span>',
		sprintf(
			/* translators: 1: Sagnis URL, 2: WordPress upstream URL. */
			__( 'Powered by <a href="%1$s">Sagnis</a>. Built on open-source <a href="%2$s">WordPress</a> technology.' ),
			esc_url( sagnis_home_url() ),
			esc_url( 'https://wordpress.org/' )
		)
	);
}

/**
 * Replaces core's update footer with Sagnis version and compatibility information.
 *
 * @param string $content Existing footer content.
 * @return string
 */
function sagnis_filter_update_footer( $content ) {
	unset( $content );

	$channel_label = function_exists( 'sagnis_channel_display_label' ) ? sagnis_channel_display_label() : '';
	$suffix        = '' !== $channel_label ? ' · ' . $channel_label : '';
	$compat        = sagnis_wordpress_compatibility_version();

	if ( sagnis_branding_is_stock() ) {
		return esc_html( sprintf( 'Release %1$s%2$s (WordPress %3$s compatibility)', sagnis_version(), $suffix, $compat ) );
	}
	if ( ! sagnis_branding_is_sagnis() ) {
		$theme = sagnis_branding_theme();
		return esc_html( $theme['brand_name'] . ' ' . sagnis_version() . $suffix . ' (WordPress compatibility ' . $compat . ')' );
	}

	return sprintf(
		esc_html__( 'Sagnis %1$s · %2$s (WordPress %3$s compatibility)', 'sagnis-admin' ),
		esc_html( sagnis_version() ),
		esc_html( $channel_label ),
		esc_html( $compat )
	);
}

/**
 * Replaces the dashboard At a Glance version string via its core filter.
 *
 * Core passes the WordPress version as %1$s and the theme name as %2$s.
 *
 * @param string $content Existing At a Glance version text.
 * @return string
 */
function sagnis_filter_update_right_now_text( $content ) {
	unset( $content );

	if ( ! sagnis_branding_is_sagnis() ) {
		// Preserve both %1$s (WordPress compatibility version) and %2$s (theme name) placeholders.
		return 'Release ' . esc_html( sagnis_version() ) . ' (WordPress %1$s) ' . sprintf(
			__( 'running %s theme.' ),
			'%2$s'
		);
	}

	return 'Sagnis ' . esc_html( sagnis_version() ) . ' (WordPress %1$s) ' . sprintf(
		/* translators: %s: Active theme name. */
		__( 'running %s theme.' ),
		'%2$s'
	);
}

/**
 * Updates the visible HTML generator metadata while preserving generator filters.
 *
 * @param string $generator_generator Generator markup.
 * @param string $type                Generator type.
 * @return string
 */
function sagnis_resolve_generator_type( $generator, $type ) {
	if ( is_string( $type ) && '' !== $type ) {
		return $type;
	}

	if ( is_string( $generator ) ) {
		if ( str_contains( $generator, '<generator uri=' ) ) {
			return 'atom';
		}
		if ( str_contains( $generator, '<generator>' ) ) {
			return 'rss2';
		}
		if ( str_contains( $generator, 'generatorAgent' ) ) {
			return 'rdf';
		}
		if ( str_starts_with( $generator, '<!--' ) ) {
			return 'comment';
		}
	}

	return is_string( $type ) ? $type : '';
}

/**
 * Emits the sagnis.the_generator filter at the end of core's generator pipeline.
 *
 * Unlike core's the_generator filter (where $type is '' on feed hooks), this hook
 * always supplies the resolved format as $type, with core's raw argument as $core_type.
 *
 * @param string $generator Generator markup to be printed.
 * @param string $type      Raw $type argument passed to core's filter.
 * @return string
 */
function sagnis_emit_generator_filter( $generator, $type ) {
	$resolved_type = sagnis_resolve_generator_type( $generator, $type );
	$core_type     = is_string( $type ) ? $type : '';

	if ( ! sagnis_branding_is_sagnis() ) {
		// Omit distribution generator meta in non-Sagnis themes; still fire sagnis.the_generator with ''.
		$generator = '';
	}

	return (string) apply_filters( 'sagnis.the_generator', $generator, $resolved_type, $core_type );
}

function sagnis_filter_the_generator( $generator_generator, $type ) {
	$type = sagnis_resolve_generator_type( $generator_generator, $type );

	if ( ! sagnis_branding_is_sagnis() ) {
		// Omit generator output (never fall back to upstream tags), except WXR export.
		return 'export' === $type ? $generator_generator : '';
	}
	$version = esc_attr( sagnis_version() );

	switch ( $type ) {
		case 'html':
			return '<meta name="generator" content="Sagnis ' . $version . '">';
		case 'xhtml':
			return '<meta name="generator" content="Sagnis ' . $version . '" />';
		case 'atom':
			return '<generator uri="https://sagnis.org/" version="' . $version . '">Sagnis</generator>';
		case 'rss2':
			return '<generator>https://sagnis.org/?v=' . $version . '</generator>';
		case 'rdf':
			return '<admin:generatorAgent rdf:resource="https://sagnis.org/?v=' . $version . '" />';
		case 'comment':
			return '<!-- generator="Sagnis/' . $version . '" -->';
		default:
			// 'export' and unknown types retain upstream format for WXR/importer compatibility.
			return $generator_generator;
	}
}

/**
 * Prepends Sagnis identity to WordPress HTTP User-Agent strings.
 *
 * Leaves custom plugin User-Agents untouched and preserves the trailing
 * "WordPress/x.y; siteurl" format expected by WordPress.org API services.
 *
 * @param array  $parsed_args HTTP request arguments.
 * @param string $url         Request URL.
 * @return array
 */
function sagnis_filter_http_request_user_agent( $parsed_args, $url ) {
	unset( $url );

	if ( isset( $parsed_args['user-agent'] ) && is_string( $parsed_args['user-agent'] ) && str_starts_with( $parsed_args['user-agent'], 'WordPress/' ) ) {
		$parsed_args['user-agent'] = 'Sagnis/' . sagnis_version() . '; ' . $parsed_args['user-agent'];
	}

	return $parsed_args;
}

add_filter( 'http_request_args', 'sagnis_filter_http_request_user_agent', 10, 2 );

/**
 * Rebrands the existing admin-bar WordPress menu through admin_bar_menu hooks.
 *
 * Node IDs and submenu group IDs are retained for plugin compatibility.
 *
 * @param WP_Admin_Bar $wp_admin_bar Admin bar instance.
 */
function sagnis_filter_admin_bar_menu( $wp_admin_bar ) {
	if ( ! is_object( $wp_admin_bar ) || ! method_exists( $wp_admin_bar, 'get_node' ) || ! method_exists( $wp_admin_bar, 'add_node' ) ) {
		return;
	}

	if ( sagnis_branding_is_stock() ) {
		// Full stock WordPress admin bar chrome and submenu untouched.
		return;
	}

	if ( ! sagnis_branding_is_sagnis() ) {
		$theme     = sagnis_branding_theme();
		$logo_node = $wp_admin_bar->get_node( 'wp-logo' );
		if ( is_object( $logo_node ) ) {
			$meta               = isset( $logo_node->meta ) && is_array( $logo_node->meta ) ? $logo_node->meta : array();
			$brand              = (string) $theme['brand_name'];
			$meta['menu_title'] = $brand;
			$logo_url           = isset( $theme['logo_url'] ) ? (string) $theme['logo_url'] : '';

			$title_html = '' !== $logo_url
				? '<img class="sagnis-custom-admin-logo" src="' . esc_url( $logo_url ) . '" alt="' . esc_attr( $brand ) . '" style="height:24px;max-width:180px;width:auto;display:inline-block;vertical-align:middle;" /><span class="screen-reader-text">' . esc_html( $brand ) . '</span>'
				: esc_html( $brand );

			$wp_admin_bar->add_node(
				array(
					'id'    => 'wp-logo',
					'title' => $title_html,
					'meta'  => $meta,
					'href'  => ! empty( $theme['link_url'] ) ? (string) $theme['link_url'] : admin_url(),
				)
			);
		}

		$brand_children = array( 'about', 'contribute', 'documentation', 'learn', 'support-forums', 'feedback' );
		foreach ( $brand_children as $node_id ) {
			if ( ! is_object( $wp_admin_bar->get_node( $node_id ) ) ) {
				continue;
			}
			if ( method_exists( $wp_admin_bar, 'remove_node' ) ) {
				$wp_admin_bar->remove_node( $node_id );
			}
		}
		return;
	}

	$logo_node = $wp_admin_bar->get_node( 'wp-logo' );
	if ( is_object( $logo_node ) ) {
		$meta               = isset( $logo_node->meta ) && is_array( $logo_node->meta ) ? $logo_node->meta : array();
		$meta['menu_title'] = __( 'About Sagnis' );

		$logo_args = array(
			'id'    => 'wp-logo',
			'title' => '<img class="sagnis-admin-bar-logo" src="' . esc_url( sagnis_asset_url( 'sagnis-admin-mark.svg' ) ) . '" width="24" height="24" alt="" /><span class="screen-reader-text">' . esc_html__( 'About Sagnis' ) . '</span>',
			'meta'  => $meta,
		);

		if ( ! empty( $logo_node->href ) ) {
			$logo_args['href'] = admin_url( 'about.php' );
		}

		$wp_admin_bar->add_node( $logo_args );
	}

	$child_updates = array(
		'about'          => array( 'title' => __( 'About Sagnis' ) ),
		'contribute'     => array(
			'title' => __( 'Contribute to Sagnis' ),
			'href'  => sagnis_repository_url(),
		),
		'documentation'  => array(
			'title' => __( 'Sagnis Documentation' ),
			'href'  => sagnis_docs_url(),
		),
		'learn'          => array(
			'title' => __( 'Sagnis Project' ),
			'href'  => sagnis_home_url(),
		),
		'support-forums' => array(
			'title' => __( 'Sagnis Support' ),
			'href'  => sagnis_support_url(),
		),
		'feedback'       => array(
			'title' => __( 'Report an Issue' ),
			'href'  => sagnis_support_url(),
		),
		'wporg'          => array(
			'title' => __( 'WordPress.org (upstream)' ),
		),
	);

	foreach ( $child_updates as $node_id => $changes ) {
		$node = $wp_admin_bar->get_node( $node_id );
		if ( ! is_object( $node ) ) {
			continue;
		}

		$wp_admin_bar->add_node( array_merge( array( 'id' => $node_id ), $changes ) );
	}
}

/**
 * Filters profile screen help text and documentation links via gettext.
 *
 * Scoped to profile.php and user-edit.php and exact strings only.
 *
 * @param string $translation Translated text.
 * @param string $text        Original text passed to translation functions.
 * @return string
 */
function sagnis_filter_profile_gettext( $translation, $text ) {
	if ( ! is_string( $text ) || ! in_array( sagnis_current_script_basename(), array( 'profile.php', 'user-edit.php' ), true ) ) {
		return $translation;
	}

	$strings = array(
		// Keep the environment type guidance plain text (no external documentation link) while retaining %2$s for <code>local</code>.
		'If this is a local website, you can <a href="%1$s">set the environment type</a> as %2$s to enable application passwords.' => 'If this is a local website, you can set the WP_ENVIRONMENT_TYPE environment variable or constant in wp-config.php as %2$s to enable application passwords.',
	);

	if ( isset( $strings[ $text ] ) ) {
		return sagnis_i18n_t( $strings[ $text ], 'sagnis-admin' );
	}

	$token_rules = array(
		'Your profile contains information about you (your &#8220;account&#8221;) as well as some personal options related to using WordPress.' => 'brand',
		'You can change your password, turn on keyboard shortcuts, change the color scheme of your WordPress administration screens, and turn off the WYSIWYG (Visual) editor, among other things. You can hide the Toolbar (formerly called the Admin Bar) from the front end of your site, however it cannot be disabled on the admin screens.' => 'brand',
		'You can select the language you wish to use while using the WordPress administration screen without affecting the language site visitors see.' => 'brand',
		'<a href="https://wordpress.org/documentation/article/keyboard-shortcuts-classic-editor/#keyboard-shortcuts-for-comments">Documentation on Keyboard Shortcuts</a>' => array( 'url' => sagnis_docs_url() ),
		'<a href="https://wordpress.org/documentation/article/users-your-profile-screen/">Documentation on User Profiles</a>' => array( 'url' => sagnis_docs_url() ),
		'<a href="https://wordpress.org/support/forums/">Support forums</a>' => array( 'url' => sagnis_support_url() ),
	);

	$token_result = sagnis_apply_brand_token_rules( $translation, $text, $token_rules );
	if ( null !== $token_result ) {
		return $token_result;
	}

	return $translation;
}

/**
 * Adds Sagnis release version to Site Health debug info and labels WP version clearly.
 *
 * @param array $info Site Health debug information sections.
 * @return array
 */
function sagnis_filter_debug_information( $info ) {
	if ( isset( $info['wp-core']['fields'] ) && is_array( $info['wp-core']['fields'] ) ) {
		if ( isset( $info['wp-core']['fields']['version'] ) ) {
			$info['wp-core']['fields']['version']['label'] = 'WordPress compatibility version';
		}
		$info['wp-core']['fields']['sagnis_version'] = array(
			'label' => 'Sagnis version',
			'value' => sagnis_version(),
			'debug' => sagnis_version(),
		);
		if ( function_exists( 'sagnis_version_metadata' ) ) {
			$meta = sagnis_version_metadata();
			$info['wp-core']['fields']['sagnis_artifact_version'] = array(
				'label' => __( 'Sagnis artifact version', 'sagnis-admin' ),
				'value' => sagnis_artifact_version(),
				'debug' => sagnis_artifact_version(),
			);
			$info['wp-core']['fields']['sagnis_build'] = array(
				'label' => __( 'Sagnis build and channel', 'sagnis-admin' ),
				'value' => 'Build ' . $meta['build_id'] . ' · ' . sagnis_channel_display_label(),
				'debug' => wp_json_encode( $meta ),
			);
		}
		if ( function_exists( 'sagnis_branding_theme' ) ) {
			$branding = sagnis_branding_theme();
			$info['wp-core']['fields']['sagnis_branding_mode'] = array(
				'label' => __( 'Sagnis branding mode', 'sagnis-admin' ),
				'value' => $branding['mode'],
				'debug' => $branding['mode'],
			);
			$info['wp-core']['fields']['sagnis_branding_root'] = array(
				'label' => __( 'Sagnis branding root', 'sagnis-admin' ),
				'value' => sagnis_branding_root_dir(),
				'debug' => sagnis_branding_root_dir(),
			);
			$info['wp-core']['fields']['sagnis_branding_manifest_source'] = array(
				'label' => __( 'Sagnis branding manifest source', 'sagnis-admin' ),
				'value' => isset( $branding['manifest_source'] ) ? $branding['manifest_source'] : 'disk',
				'debug' => isset( $branding['manifest_source'] ) ? $branding['manifest_source'] : 'disk',
			);
		}
	}

	return $info;
}

add_filter( 'debug_information', 'sagnis_filter_debug_information' );
add_filter( 'gettext', 'sagnis_filter_profile_gettext', 10, 2 );
add_filter( 'login_title', 'sagnis_filter_login_title' );
add_filter( 'login_headerurl', 'sagnis_filter_login_headerurl' );
add_filter( 'login_headertext', 'sagnis_login_header_text' );
add_filter( 'login_body_class', 'sagnis_filter_login_body_class' );
add_filter( 'admin_title', 'sagnis_filter_admin_title' );
add_filter( 'admin_footer_text', 'sagnis_filter_admin_footer_text' );
add_filter( 'update_footer', 'sagnis_filter_update_footer', 20 );
add_filter( 'update_right_now_text', 'sagnis_filter_update_right_now_text' );
add_filter( 'the_generator', 'sagnis_filter_the_generator', 10, 2 );
add_filter( 'the_generator', 'sagnis_emit_generator_filter', 9999, 2 );
add_filter( 'wp_mail_from_name', 'sagnis_filter_mail_from_name' );
add_action( 'login_enqueue_scripts', 'sagnis_login_enqueue_scripts' );
add_action( 'login_head', 'sagnis_print_custom_login_styles', 99 );
add_action( 'admin_bar_menu', 'sagnis_filter_admin_bar_menu', 999 );
