<?php
/**
 * Sagnis Dashboard help copy and contextual help hooks.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/i18n.php';

require_once __DIR__ . '/brand-tokens.php';

/**
 * Filters Dashboard contextual help strings via scoped gettext.
 *
 * Plain string values only — no __() inside this callback.
 *
 * @param string $translation Translated text.
 * @param string $text        Original string.
 * @return string
 */
function sagnis_filter_dashboard_gettext( $translation, $text ) {
	if ( ! is_string( $text ) || 'index.php' !== sagnis_current_script_basename() ) {
		return $translation;
	}

	if ( ! sagnis_branding_is_sagnis() ) {
		$neutral_map = array(
			'Welcome to your WordPress Dashboard!' => 'Welcome to your Dashboard!',
			'The Dashboard is the first place you will come to every time you log into your site. It is where you will find all your WordPress tools. If you need help, just click the &#8220;Help&#8221; tab above the screen title.' => 'Use your Dashboard to manage content, customize your site, and review updates. Core updates come from verified signed channel builds (manual ZIP fallback), while plugin and theme updates work normally. Click the &#8220;Help&#8221; tab above for screen-specific help.',
			'Links in the Toolbar at the top of the screen connect your dashboard and the front end of your site, and provide access to your profile and helpful WordPress information.' => 'Links in the Toolbar at the top of the screen connect your dashboard and the front end of your site, and provide access to your profile and site information.',
			'<strong>At a Glance</strong> &mdash; Displays a summary of the content on your site and identifies which theme and version of WordPress you are using.' => '<strong>At a Glance</strong> &mdash; Displays a summary of the content on your site and identifies the version you are running and which theme is active. Core updates use verified signed builds from your selected channel.',
		);

		return isset( $neutral_map[ $text ] ) ? $neutral_map[ $text ] : $translation;
	}

	$about_link = '<a href="' . esc_url( admin_url( 'about.php' ) ) . '">About Sagnis</a>';

	$map = array(
		'The Dashboard is the first place you will come to every time you log into your site. It is where you will find all your WordPress tools. If you need help, just click the &#8220;Help&#8221; tab above the screen title.' => 'Sagnis is an enhancement layer on top of WordPress Core: it keeps familiar publishing tools while removing dashboard clutter and unnecessary background requests. Core updates install Ed25519-signed builds from your selected channel (native or manual verified ZIP fallback), and plugin and theme updates work normally. Learn what changes and why on the ' . $about_link . ' screen (or click the &#8220;Help&#8221; tab above for screen-specific help).',
		'The left-hand navigation menu provides links to all of the WordPress administration screens, with submenu items displayed on hover. You can minimize this menu to a narrow icon strip by clicking on the Collapse Menu arrow at the bottom.' => 'The left-hand navigation menu provides links to all administration screens, with submenu items displayed on hover. You can minimize this menu to a narrow icon strip by clicking on the Collapse Menu arrow at the bottom.',
		'Links in the Toolbar at the top of the screen connect your dashboard and the front end of your site, and provide access to your profile and helpful WordPress information.' => 'Links in the Toolbar at the top of the screen connect your dashboard and the front end of your site, and provide access to your profile, Sagnis documentation, and helpful administration links.',
		'<strong>At a Glance</strong> &mdash; Displays a summary of the content on your site and identifies which theme and version of WordPress you are using.' => '<strong>At a Glance</strong> &mdash; Displays a summary of the content on your site and identifies your active theme. Your footer and the Updates screen show the Sagnis release version separately from WordPress compatibility.',
	);

	$token_rules = array(
		'Welcome to your WordPress Dashboard!' => 'brand',
	);

	$token_result = sagnis_apply_brand_token_rules( $translation, $text, $token_rules );
	if ( null !== $token_result ) {
		return $token_result;
	}

	return isset( $map[ $text ] ) ? sagnis_i18n_t( $map[ $text ], 'sagnis-admin' ) : $translation;
}

/**
 * Cleans Dashboard contextual help tabs and sidebar links via WP_Screen API.
 *
 * Runs on admin_head-index.php after _index.php registers its help tabs and
 * before admin-header.php renders them.
 */
function sagnis_dashboard_help_hooks() {
	if ( ! function_exists( 'get_current_screen' ) ) {
		return;
	}

	$screen = get_current_screen();
	if ( ! is_object( $screen ) ) {
		return;
	}

	$content_tab = $screen->get_help_tab( 'help-content' );
	if ( is_array( $content_tab ) && isset( $content_tab['content'] ) && is_string( $content_tab['content'] ) ) {
		// Remove the Events and News description because that widget is not shown on Sagnis.
		$cleaned = preg_replace( '#<p><strong>WordPress Events and News</strong>.*?</p>#s', '', $content_tab['content'] );
		if ( is_string( $cleaned ) && $cleaned !== $content_tab['content'] ) {
			$content_tab['content'] = $cleaned;
			// WP_Screen::add_help_tab() overrides an existing tab with the same ID in place.
			$screen->add_help_tab( $content_tab );
		}
	}

	if ( ! sagnis_branding_is_sagnis() ) {
		$sidebar = '<p><strong>' . esc_html__( 'For more information:' ) . '</strong></p>'
			. '<p><a href="' . esc_url( admin_url( 'about.php' ) ) . '">' . esc_html__( 'About' ) . '</a></p>'
			. '<p><a href="' . esc_url( admin_url( 'update-core.php' ) ) . '">' . esc_html__( 'Updates screen' ) . '</a></p>'
			. '<p><a href="' . esc_url( admin_url( 'credits.php' ) ) . '">' . esc_html__( 'Credits' ) . '</a></p>';

		$screen->set_help_sidebar( $sidebar );
		return;
	}

	$version_link = sprintf(
		'<a href="%s">%s</a>',
		esc_url( admin_url( 'about.php' ) ),
		esc_html( sprintf( 'Sagnis %s', sagnis_version() ) )
	);

	$sidebar = '<p><strong>' . esc_html__( 'For more information:' ) . '</strong></p>'
		. '<p><a href="' . esc_url( sagnis_docs_url() ) . '">' . esc_html__( 'Sagnis Documentation' ) . '</a></p>'
		. '<p><a href="' . esc_url( sagnis_support_url() ) . '">' . esc_html__( 'Sagnis support and issues' ) . '</a></p>'
		. '<p>' . $version_link . '</p>';

	$screen->set_help_sidebar( $sidebar );
}

add_filter( 'gettext', 'sagnis_filter_dashboard_gettext', 10, 2 );
add_action( 'admin_head-index.php', 'sagnis_dashboard_help_hooks' );
