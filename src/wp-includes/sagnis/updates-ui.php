<?php
/**
 * Sagnis labels and version reporting on the Updates screen (update-core.php).
 *
 * Hook-only via scoped gettext: no template patches. Version output preserves
 * exact %s placeholder counts so core's printf() arguments stay valid.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/i18n.php';

require_once __DIR__ . '/brand-tokens.php';

/**
 * Filters strings on update-core.php.
 *
 * @param string $translation Translated text.
 * @param string $text        Original string passed to translation functions.
 * @return string
 */
function sagnis_filter_updates_screen_gettext( $translation, $text ) {
	if ( ! is_string( $text ) || 'update-core.php' !== sagnis_current_script_basename() ) {
		return $translation;
	}

	if ( ! sagnis_branding_is_sagnis() ) {
		// Neutral update labels; keep upstream documentation/support links ($translation)
		// and %s placeholders untouched rather than substituting Sagnis links.
		$neutral_map = array(
			'WordPress Updates' => 'Core Updates',
			'Current version: %s' => 'WordPress compatibility version: %s',
			'You have the latest version of WordPress.' => 'Core updates are installed from verified signed channel builds, with manual verified ZIP fallback.',
			'An updated version of WordPress is available.' => 'A new core release version may be available on your selected channel.',
			'This site will not receive automatic updates for new versions of WordPress.' => 'Core automatic updates are opt-in and off by default. Verified signed builds can be installed natively or from a manual verified ZIP.',
			'On this screen, you can update to the latest version of WordPress, as well as update your themes, plugins, and translations.' => 'Core is updated from Ed25519-verified signed builds (native or manual verified ZIP) so WordPress.org packages cannot overwrite it, while plugin and theme updates still run from this screen.',
			'<strong>WordPress</strong> &mdash; Updating your WordPress installation is a simple one-click procedure: just <strong>click on the &#8220;Update now&#8221; button</strong> when you are notified that a new version is available.' => '<strong>Core</strong> &mdash; Core updates install verified signed builds natively after signature and SHA-256 checks, with manual verified ZIP fallback. Plugin and theme updates can be run from this screen.',
			'In most cases, WordPress will automatically apply maintenance and security updates in the background for you.' => 'Automatic core updates are off by default unless you opt in.',
			'Auto-updates can be enabled or disabled for WordPress major versions and for each individual theme or plugin. Themes or plugins with auto-updates enabled will display the estimated date of the next auto-update. Auto-updates depends on the WP-Cron task scheduling system.' => 'Core automatic updates are opt-in and off by default for verified signed channel builds; manual verified ZIP updates remain available. Auto-updates can be enabled per plugin or theme from their respective screens, and are disabled by default on new installs. Auto-updates depend on the WP-Cron task scheduling system.',
			'Please note: Third-party themes and plugins, or custom code, may override WordPress scheduling.' => 'Please note: Third-party themes and plugins, or custom code, may override scheduled tasks.',
		);

		return isset( $neutral_map[ $text ] ) ? $neutral_map[ $text ] : $translation;
	}

	$docs_url = sagnis_docs_url();

	// Keep the single %s placeholder: core passes wp_get_wp_version() (e.g. 7.2) into it.
	if ( 'Current version: %s' === $text ) {
		return 'Current Sagnis version: ' . esc_html( sagnis_version() ) . ' (WordPress compatibility %s)';
	}

	$about_link = '<a href="' . esc_url( admin_url( 'about.php' ) ) . '">About Sagnis</a>';

	$map = array(
		'You have the latest version of WordPress.' => 'Core updates are verified Ed25519-signed Sagnis builds from your selected channel, with native 1-click install and manual verified ZIP fallback.',
		'An updated version of WordPress is available.' => 'A Sagnis core update may be available on your subscribed channel.',
		'This site will not receive automatic updates for new versions of WordPress.' => 'Sagnis core auto-updates are off by default and opt-in only. When enabled, Stable installs patch builds on the same minor line and Alpha/Beta install newer same-channel builds; manual verified ZIPs remain available.',
		'On this screen, you can update to the latest version of WordPress, as well as update your themes, plugins, and translations.' => 'Sagnis is an enhancement layer on top of WordPress Core (' . $about_link . ') with its own release version and signed channel updates. Core updates install Ed25519-verified builds natively (or from manual verified ZIPs) so WordPress.org packages cannot overwrite Sagnis, while plugin and theme updates still run from this screen.',
		'<strong>WordPress</strong> &mdash; Updating your WordPress installation is a simple one-click procedure: just <strong>click on the &#8220;Update now&#8221; button</strong> when you are notified that a new version is available.' => '<strong>Sagnis Core</strong> &mdash; Core updates install Ed25519-verified builds natively after SHA-256 and signature checks, or you can install a manual verified ZIP from GitHub Releases. Plugin and theme updates can be run from this screen.',
		'In most cases, WordPress will automatically apply maintenance and security updates in the background for you.' => 'Sagnis automatic core updates do not run in the background unless you explicitly opt in for your selected channel.',
		'<a href="%1$s">Learn more about WordPress %2$s</a>.' => '<a href="%1$s">Learn more about Sagnis</a> (WordPress compatibility %2$s).',
		'Auto-updates can be enabled or disabled for WordPress major versions and for each individual theme or plugin. Themes or plugins with auto-updates enabled will display the estimated date of the next auto-update. Auto-updates depends on the WP-Cron task scheduling system.' => 'Core auto-updates in Sagnis are off by default and opt-in only for signed channel builds (Stable patch-only on the same minor line); manual verified ZIPs are always available and WordPress.org core auto-updates stay disabled. Plugin and theme auto-updates can be enabled per item and are off by default on new installs. Auto-updates depend on the WP-Cron task scheduling system.',
	);

	$token_rules = array(
		'Please note: Third-party themes and plugins, or custom code, may override WordPress scheduling.' => 'brand',
		'<a href="https://wordpress.org/documentation/article/plugins-themes-auto-updates/">Documentation on Auto-updates</a>' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/support/forums/">Support forums</a>' => array( 'url' => sagnis_support_url() ),
		'WordPress Updates' => 'brand',
		'<a href="https://wordpress.org/documentation/article/dashboard-updates-screen/">Documentation on Updating WordPress</a>' => array( 'url' => $docs_url ),
		'<a href="https://developer.wordpress.org/advanced-administration/wordpress/common-errors/">Common Errors</a>' => array( 'url' => $docs_url ),
	);

	$token_result = sagnis_apply_brand_token_rules( $translation, $text, $token_rules );
	if ( null !== $token_result ) {
		return $token_result;
	}

	return isset( $map[ $text ] ) ? sagnis_i18n_t( $map[ $text ], 'sagnis-admin' ) : $translation;
}

add_filter( 'gettext', 'sagnis_filter_updates_screen_gettext', 10, 2 );
