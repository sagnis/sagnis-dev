<?php
/**
 * Sagnis suggested privacy policy content, shown next to core's WordPress section.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns suggested privacy policy text specific to Sagnis distribution behavior.
 *
 * Reflects what Sagnis actually does differently from stock WordPress:
 * - No WordPress.org core update checks (signed Sagnis channel metadata checks instead).
 * - Plugin/theme update checks still contact WordPress.org.
 * - No Sagnis-run telemetry or analytics.
 * - Inherited visitor-facing services (Gravatar, embeds, pings) noted clearly.
 *
 * @return string HTML policy text.
 */
function sagnis_privacy_policy_text() {
	return '<p><strong>Sagnis distribution services.</strong> Sagnis is a downstream distribution of WordPress. Sagnis does not add its own analytics, advertising, or automated telemetry services, and does not send usage data to Sagnis project servers. Visits to <a href="https://sagnis.org/">sagnis.org</a> or the Sagnis GitHub repository from your browser occur when you choose to follow a link to them; your server also fetches public signed update metadata from sagnis.org and GitHub as described below.</p>'
		. '<p><strong>Core software updates (different from standard WordPress).</strong> Automatic WordPress.org core version-check requests and WordPress.org automatic core updates are disabled in Sagnis, and upstream WordPress.org core ZIP packages are blocked. Instead, when an administrator with update permissions opens the Updates screen (or uses the nonce-protected Check again link), Sagnis fetches the selected channel’s signed channel pointer from https://sagnis.org/updates/channels/&lt;channel&gt;.json and the referenced signed build manifest from https://sagnis.org/updates/builds/&lt;artifact_version&gt;.json, falling back to public mirrors under https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/ if the website fetch fails. These metadata checks send HTTP GET with User-Agent SagnisUpdateCheck/&lt;base_version&gt;, Accept: application/json, and optional If-None-Match ETag header — no cookies, no request body, and no site URL. Verified results are cached for 30 minutes (or 20 minutes when unavailable) and signature-reverified on every cache read. To populate the rollback build selector, the Updates screen also reads public non-draft release tag names from https://api.github.com/repos/sagnis/sagnis-dev/releases?per_page=20 (only version strings are read from that unsigned list; URLs and hashes never come from it). Sagnis automatic core updates are off by default: if you explicitly opt in, a twice-daily scheduled check discovers and applies eligible signed builds. Native one-click updates and opt-in automatic updates download the package ZIP from GitHub using User-Agent SagnisCoreUpgrade/&lt;base_version&gt; and verify its signed byte size and SHA-256 before unpacking. You can also download a verified release ZIP and checksum manually from GitHub Releases and install it yourself. Developers can disable Sagnis release discovery HTTP via the sagnis.disable_release_check filter.</p>'
		. '<p><strong>Plugin and theme update checks (minimized).</strong> Plugin and theme update checks and downloads remain enabled and connect to WordPress.org (api.wordpress.org and downloads.wordpress.org), as in standard WordPress, but Sagnis sends only the minimum fields the update-check endpoints require: plugin directory filenames or theme stylesheet slugs mapped only to their installed version numbers. Plugins and themes that declare a non-WordPress.org Update URI are excluded entirely and are not reported to WordPress.org. Sagnis does not send active-plugin lists, locale lists, translation metadata, or post-update statistics in update-check bodies, and the User-Agent sent to WordPress.org is a generic Sagnis string with no site URL. Automatic plugin and theme updates are disabled by default on new Sagnis installations. Plugin and theme installation uses directory info lookups on api.wordpress.org with locale en_US and the WordPress compatibility version, and downloads packages from downloads.wordpress.org.</p>'
		. '<p><strong>Visitor-facing third-party features.</strong> Features provided by WordPress core remain unchanged unless configured otherwise by a site administrator: Gravatar avatar lookups hash commenter email addresses and may contact gravatar.com when avatars are enabled; embedded content from other websites loads from those external providers; and, where enabled in Settings, comments may notify Update Services or allow pingbacks and trackbacks. Review Settings &rarr; Discussion and Settings &rarr; Writing to match these features to your policy.</p>';
}

/**
 * Registers the Sagnis section immediately after core's WordPress section.
 *
 * Core registers its section on admin_init priority 1; using priority 2 places
 * Sagnis next to it in both the Privacy Policy Guide and the page editor's
 * Suggested Privacy Policy Content metabox.
 */
function sagnis_add_privacy_policy_section() {
	if ( function_exists( 'wp_add_privacy_policy_content' ) ) {
		wp_add_privacy_policy_content( 'Sagnis', sagnis_privacy_policy_text() );
	}
}

add_action( 'admin_init', 'sagnis_add_privacy_policy_section', 2 );
