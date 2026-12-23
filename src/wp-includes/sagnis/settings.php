<?php
/**
 * Hook-based Sagnis labels, help copy, and documentation links on Settings screens.
 *
 * Covers options-general, writing, reading, discussion, media, permalink,
 * privacy, and options.php via a scoped gettext filter (no core template edits).
 *
 * Option names, field names, slugs, and .htaccess markers are never modified.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/i18n.php';

require_once __DIR__ . '/brand-tokens.php';

/**
 * Returns a Sagnis Docs anchor tag string with the given label.
 *
 * @param string $label Link label.
 * @return string
 */
function sagnis_settings_docs_link( $label ) {
	return sprintf( '<a href="%s">%s</a>', esc_url( sagnis_docs_url() ), esc_html( $label ) );
}

/**
 * Filters strings on Settings screens.
 *
 * Product labels and copy say Sagnis; WordPress.org documentation and support
 * links point to Sagnis docs and GitHub issues. Factual third-party references
 * (such as WordPress mobile apps) and text-matching examples are left unchanged.
 *
 * @param string $translation Translated text.
 * @param string $text        Original string passed to translation functions.
 * @return string
 */
function sagnis_filter_settings_gettext( $translation, $text ) {
	if ( ! is_string( $text ) ) {
		return $translation;
	}

	$screens = array(
		'options-general.php',
		'options-writing.php',
		'options-reading.php',
		'options-discussion.php',
		'options-media.php',
		'options-permalink.php',
		'options-privacy.php',
		'options.php',
	);

	if ( ! in_array( sagnis_current_script_basename(), $screens, true ) ) {
		return $translation;
	}

	$docs_url    = sagnis_docs_url();
	$support_url = sagnis_support_url();

	$map = array(
		'Though the terms refer to two different concepts, in practice, they can be the same address or different. For example, you can have the core WordPress installation files in the root directory (<code>https://example.com</code>), in which case the two URLs would be the same. Or the <a href="%s">WordPress files can be in a subdirectory</a> (<code>https://example.com/wordpress</code>). In that case, the WordPress URL and the site URL would be different.' => 'Though the terms refer to two different concepts, in practice, they can be the same address or different. For example, you can have the core Sagnis installation files in the root directory (<code>https://example.com</code>), in which case the two URLs would be the same. Or the <a href="%s">Sagnis files can be in a subdirectory</a> (<code>https://example.com/sagnis</code>). In that case, the Sagnis URL and the site URL would be different.',





	);

	$token_rules = array(
		'<a href="https://wordpress.org/support/forums/">Support forums</a>' => array( 'url' => $support_url ),
		'WordPress Address (URL)' => 'brand',
		'Just another WordPress site' => 'brand',
		'Enter the same address here unless you <a href="%s">want your site home page to be different from your WordPress installation directory</a>.' => 'brand',
		'https://developer.wordpress.org/advanced-administration/server/wordpress-in-directory/' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/documentation/article/customize-date-and-time-format/">Documentation on date and time formatting</a>.' => array( 'url' => $docs_url ),
		'Two terms you will want to know are the WordPress URL and the site URL. The WordPress URL is where the core WordPress installation files are, and the site URL is the address a visitor uses in the browser to go to your site.' => 'brand',
		'Both WordPress URL and site URL can start with either %1$s or %2$s. A URL starting with %2$s requires an SSL certificate, so be sure that you have one before changing to %2$s. With %2$s, a padlock will appear next to the address in the browser address bar. Both %2$s and the padlock signal that your site meets some basic security requirements, which can build trust with your visitors and with search engines.' => 'brand',
		'You can set the language, and WordPress will automatically download and install the translation files (available if your filesystem is writable).' => 'brand',
		'Post via email settings allow you to send your WordPress installation an email with the content of your post. You must set up a secret email account with POP3 access to use this, and any mail received at this address will be posted, so it&#8217;s a good idea to keep this address very secret.' => 'brand',
		'If desired, WordPress will automatically alert various services of your new posts.' => 'brand',
		'WordPress should correct invalidly nested XHTML automatically' => 'brand',
		'To post to WordPress by email, you must set up a secret email account with POP3 access. Any mail received at this address will be posted, so it&#8217;s a good idea to keep this address very secret. Here are three random strings you could use: %1$s, %2$s, %3$s.' => 'brand',
		'When you publish a new post, WordPress automatically notifies the following site update services. For more about this, see the <a href="%s">Update Services</a> documentation article. Separate multiple service URLs with line breaks.' => 'brand',
		'WordPress is not notifying any <a href="%1$s">Update Services</a> because of your site&#8217;s <a href="%2$s">visibility settings</a>.' => 'brand',
		'https://developer.wordpress.org/advanced-administration/wordpress/update-services/' => array( 'url' => $docs_url ),
		'https://developer.wordpress.org/advanced-administration/wordpress/feeds/' => array( 'url' => $docs_url ),
		'WordPress offers you the ability to create a custom URL structure for your permalinks and archives. Custom URL structures can improve the aesthetics, usability, and forward-compatibility of your links. A <a href="%s">number of tags are available</a>, and here are some examples to get you started.' => 'brand',
		'https://wordpress.org/documentation/article/customize-permalinks/' => array( 'url' => $docs_url ),
		'https://developer.wordpress.org/advanced-administration/server/file-permissions/' => array( 'url' => $docs_url ),
		'https://developer.wordpress.org/plugins/settings/settings-api/' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/documentation/article/settings-general-screen/">Documentation on General Settings</a>' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/documentation/article/settings-writing-screen/">Documentation on Writing Settings</a>' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/documentation/article/settings-reading-screen/">Documentation on Reading Settings</a>' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/documentation/article/settings-discussion-screen/">Documentation on Discussion Settings</a>' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/documentation/article/settings-media-screen/">Documentation on Media Settings</a>' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/documentation/article/settings-permalinks-screen/">Documentation on Permalinks Settings</a>' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/documentation/article/customize-permalinks/">Documentation on Using Permalinks</a>' => array( 'url' => $docs_url ),
		'<a href="https://developer.wordpress.org/advanced-administration/server/web-server/nginx/">Documentation on Nginx configuration</a>.' => array( 'url' => $docs_url ),
		'<a href="https://wordpress.org/documentation/article/settings-privacy-screen/">Documentation on Privacy Settings</a>' => array( 'url' => $docs_url ),
	);

	$token_result = sagnis_apply_brand_token_rules( $translation, $text, $token_rules );
	if ( null !== $token_result ) {
		return $token_result;
	}

	return isset( $map[ $text ] ) ? sagnis_i18n_t( $map[ $text ], 'sagnis-admin' ) : $translation;
}

add_filter( 'gettext', 'sagnis_filter_settings_gettext', 10, 2 );
