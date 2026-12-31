<?php
/**
 * Standalone unit tests for Sagnis branding and core-update hooks.
 *
 * Run with: php tests/sagnis/brand-tests.php
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$GLOBALS['wp_version'] = '7.2';
$GLOBALS['tests_run']  = 0;

function __test_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
	++$GLOBALS['tests_run'];
}

function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['registered_filters'][] = array( $tag, $callback, $priority, $accepted_args );
	return true;
}

function add_action( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	return add_filter( $tag, $callback, $priority, $accepted_args );
}

function apply_filters( $tag, $value, ...$args ) {
	$matching = array();
	foreach ( $GLOBALS['registered_filters'] ?? array() as $entry ) {
		if ( $entry[0] === $tag ) {
			$matching[] = $entry;
		}
	}
	// Stable sort by priority.
	for ( $i = 1; $i < count( $matching ); $i++ ) {
		$cur = $matching[ $i ];
		$j   = $i - 1;
		while ( $j >= 0 && $matching[ $j ][2] > $cur[2] ) {
			$matching[ $j + 1 ] = $matching[ $j ];
			--$j;
		}
		$matching[ $j + 1 ] = $cur;
	}

	foreach ( $matching as $entry ) {
		$accepted   = isset( $entry[3] ) ? $entry[3] : 1;
		$call_args  = array_merge( array( $value ), array_slice( $args, 0, max( 0, $accepted - 1 ) ) );
		$value      = call_user_func_array( $entry[1], $call_args );
	}
	return $value;
}

function apply_filters_direct( $tag, $value ) {
	return apply_filters( $tag, $value );
}

function remove_meta_box( $id, $screen, $context ) {
	$GLOBALS['removed_meta_boxes'][] = array( $id, $screen, $context );
}

function remove_action( $tag, $callback ) {
	$GLOBALS['removed_actions'][] = array( $tag, $callback );
	return true;
}

function wp_enqueue_style( $handle, $src, $deps = array(), $version = null ) {
	$GLOBALS['enqueued_styles'][ $handle ] = compact( 'src', 'deps', 'version' );
}

function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . ltrim( $path, '/' );
}

function includes_url( $path = '' ) {
	return 'https://example.test/wp-includes/' . ltrim( $path, '/' );
}

function __( $text, $domain = 'default' ) {
	unset( $domain );
	return $text;
}

function esc_html__( $text, $domain = 'default' ) {
	return htmlspecialchars( __( $text, $domain ), ENT_QUOTES );
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_html_e( $text ) {
	echo esc_html( $text );
}

function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES );
}

function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES );
}

function esc_attr_e( $text ) {
	echo esc_attr( $text );
}

function self_admin_url( $path = '' ) {
	return admin_url( $path );
}

function is_admin() {
	return true;
}

function wp_login_url() {
	return 'https://example.test/wp-login.php';
}

function update_site_option( $option, $value ) {
	$GLOBALS['site_options'][ $option ] = $value;
	return true;
}

function wp_add_inline_script( $handle, $data, $position = 'after' ) {
	$GLOBALS['inline_scripts'][] = compact( 'handle', 'data', 'position' );
}

function wp_json_encode( $value ) {
	return json_encode( $value, JSON_UNESCAPED_UNICODE );
}

function current_user_can( $capability ) {
	return 'update_core' === $capability;
}

function wp_parse_url( $url ) {
	return parse_url( $url );
}

function wp_kses_post( $text ) {
	return $text;
}

function wp_next_scheduled( $hook ) {
	return $hook ? 1234567890 : false;
}

function wp_clear_scheduled_hook( $hook ) {
	$GLOBALS['cleared_hooks'][] = $hook;
}

function wp_get_wp_version() {
	global $wp_version;
	return $wp_version;
}

class WP_Error {
	private $code;
	private $message;

	public function __construct( $code, $message ) {
		$this->code    = $code;
		$this->message = $message;
	}

	public function get_error_code() {
		return $this->code;
	}
}

function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}

class Fake_Admin_Bar {
	private $nodes = array();

	public function seed() {
		$this->nodes = array(
			'wp-logo'         => (object) array(
				'id'    => 'wp-logo',
				'title' => 'WordPress',
				'href'  => '/wp-admin/about.php',
				'meta'  => array( 'menu_title' => 'About WordPress' ),
			),
			'about'           => (object) array( 'id' => 'about', 'title' => 'About WordPress' ),
			'documentation'   => (object) array( 'id' => 'documentation', 'title' => 'Documentation', 'href' => 'https://wordpress.org/documentation/' ),
			'support-forums'  => (object) array( 'id' => 'support-forums', 'title' => 'Support', 'href' => 'https://wordpress.org/support/forums/' ),
		);
	}

	public function get_node( $id ) {
		return $this->nodes[ $id ] ?? null;
	}

	public function add_node( $args ) {
		$existing             = $this->nodes[ $args['id'] ] ?? (object) array();
		$this->nodes[ $args['id'] ] = (object) array_merge( (array) $existing, $args );
	}
}


function get_site_icon_url( $size = 512, $url = '' ) {
	return $url;
}

class Fake_Screen_Tabs {
	public $tabs = array();
	public $sidebar = '';

	public function __construct() {
		$this->tabs['help-content'] = array(
			'id' => 'help-content',
			'title' => 'Content',
			'content' => '<p>Boxes:</p><p><strong>WordPress Events and News</strong> &mdash; News <a href="https://planet.wordpress.org/">WordPress Planet</a>.</p>',
		);
	}

	public function get_help_tab( $id ) {
		return $this->tabs[ $id ] ?? array();
	}

	public function add_help_tab( $args ) {
		$this->tabs[ $args['id'] ] = $args;
	}

	public function set_help_sidebar( $content ) {
		$this->sidebar = $content;
	}
}

function get_current_screen() {
	static $screen = null;
	if ( ! $screen ) {
		$screen = new Fake_Screen_Tabs();
	}
	return $screen;
}

require ABSPATH . 'wp-includes/sagnis/bootstrap.php';

// Version identity remains separate from $wp_version.
__test_assert( sagnis_version() === '1.0.0', 'Sagnis version matches alpha release version.' );
__test_assert( $GLOBALS['wp_version'] === '7.2', 'WordPress version global is not modified.' );
__test_assert( sagnis_wordpress_compatibility_version() === '7.2', 'Compatibility version is read separately.' );
__test_assert( sagnis_asset_url( '../escape.svg' ) === includes_url( 'sagnis/assets/escape.svg' ), 'Asset helper prevents directory traversal.' );

// Browser titles and footer labels.
__test_assert( str_ends_with( sagnis_filter_login_title( 'Log In ‹ Test — WordPress' ), 'Sagnis' ), 'Login title ends with Sagnis.' );
__test_assert( str_ends_with( sagnis_filter_admin_title( 'Dashboard ‹ Test — WordPress' ), 'Sagnis' ), 'Admin title ends with Sagnis.' );
__test_assert( ! str_contains( sagnis_filter_update_footer( 'Version 7.2' ), 'Version 7.2' ), 'Footer replaces core-only version label.' );
__test_assert( str_contains( sagnis_filter_update_footer( '' ), '1.0.0' ), 'Footer displays the Sagnis alpha version.' );

// Core update policy blocks WordPress core only.
$pre = sagnis_block_core_version_http_requests( false, array(), 'https://api.wordpress.org/core/version-check/1.7/?version=7.2' );
__test_assert( is_wp_error( $pre ) && 'sagnis_core_updates_disabled' === $pre->get_error_code(), 'Core version-check HTTP request is blocked.' );

$plugin_pre = sagnis_block_core_version_http_requests( false, array(), 'https://api.wordpress.org/plugins/update-check/1.1/' );
__test_assert( false === $plugin_pre, 'Plugin update-check HTTP requests are untouched.' );

$theme_pre = sagnis_block_core_version_http_requests( false, array(), 'https://api.wordpress.org/themes/update-check/1.1/' );
__test_assert( false === $theme_pre, 'Theme update-check HTTP requests are untouched.' );

$offers = sagnis_pre_site_transient_update_core( false );
__test_assert( isset( $offers->updates ) && array() === $offers->updates, 'Core update transient exposes no upstream offers.' );

$core_pkg = sagnis_block_upstream_core_packages( false, 'https://downloads.wordpress.org/release/wordpress-7.2.1.zip', null, array() );
__test_assert( is_wp_error( $core_pkg ), 'Upstream WordPress core archive download is blocked.' );

$plugin_pkg = sagnis_block_upstream_core_packages( false, 'https://downloads.wordpress.org/plugin/akismet.5.0.zip', null, array() );
__test_assert( false === $plugin_pkg, 'Plugin package downloads remain enabled.' );

$theme_pkg = sagnis_block_upstream_core_packages( false, 'https://downloads.wordpress.org/theme/twentynineteen.3.0.zip', null, array() );
__test_assert( false === $theme_pkg, 'Theme package downloads remain enabled.' );

__test_assert( false === sagnis_core_update_disable_auto_update( true ), 'Core auto-update filter returns false.' );
__test_assert( 'disabled' === sagnis_core_update_default_disabled_auto_update_option( 'enabled' ), 'Default core auto-update option value is disabled.' );

sagnis_core_update_disable_auto_updates_on_install();
__test_assert( 'disabled' === $GLOBALS['site_options']['auto_update_core_minor'], 'New installs store auto_update_core_minor as disabled.' );
__test_assert( 'disabled' === $GLOBALS['site_options']['auto_update_core_major'], 'New installs store auto_update_core_major as disabled.' );
__test_assert( array() === $GLOBALS['site_options']['auto_update_plugins'] && array() === $GLOBALS['site_options']['auto_update_themes'], 'New installs start with empty plugin/theme auto-update opt-in lists.' );

// Admin bar preserves node IDs while updating identity.
$bar = new Fake_Admin_Bar();
$bar->seed();
sagnis_filter_admin_bar_menu( $bar );

__test_assert( is_object( $bar->get_node( 'wp-logo' ) ), 'Admin bar wp-logo node ID is preserved.' );
__test_assert( false !== strpos( $bar->get_node( 'wp-logo' )->title, 'About Sagnis' ), 'Admin bar logo label is Sagnis.' );
__test_assert( str_contains( $bar->get_node( 'documentation' )->href, 'SAGNIS.md' ), 'Admin bar documentation points to Sagnis docs.' );

// Installer identity uses scoped gettext and style_loader_tag hooks, not template patches.
$GLOBALS['pagenow'] = 'install.php';
__test_assert( sagnis_filter_installer_gettext( 'WordPress &rsaquo; Installation', 'WordPress &rsaquo; Installation' ) === 'Sagnis &rsaquo; Installation', 'Installer _e() title is translated to Sagnis.' );
__test_assert( sagnis_filter_installer_gettext( 'WordPress', 'WordPress' ) === 'Sagnis', 'Installer #logo _e() text becomes Sagnis.' );
__test_assert( sagnis_filter_installer_gettext( 'Install WordPress', 'Install WordPress' ) === 'Install Sagnis', 'Installer submit button becomes Install Sagnis.' );
$installer_welcome_source = 'Welcome to the famous five-minute WordPress installation process! Just fill in the information below and you&#8217;ll be on your way to using the most extendable and powerful personal publishing platform in the world.';
$installer_welcome       = sagnis_filter_installer_gettext( '', $installer_welcome_source );
__test_assert( str_contains( $installer_welcome, 'enhancement layer on top of WordPress Core' ), 'Installer welcome explains Sagnis as an enhancement layer on WordPress Core.' );
__test_assert( str_contains( $installer_welcome, sagnis_version() ) && str_contains( $installer_welcome, 'signed native core updates' ) && str_contains( $installer_welcome, 'manual verified ZIP fallback' ) && str_contains( $installer_welcome, 'single site by default' ), 'Installer welcome names the Sagnis version, signed native updates with manual fallback, and early-alpha scope.' );
__test_assert( 0 === substr_count( $installer_welcome, '%s' ) && ! str_contains( $installer_welcome, 'personal publishing platform' ), 'Installer welcome keeps zero %s placeholders and drops stock boilerplate.' );
__test_assert( sagnis_filter_installer_gettext( 'WordPress has been installed. Thank you, and enjoy!', 'WordPress has been installed. Thank you, and enjoy!' ) === 'Sagnis has been installed. Thank you, and enjoy!', 'Installer success message mentions Sagnis.' );
__test_assert( ! function_exists( 'sagnis_filter_installer_file_mod_allowed' ), 'Sagnis no longer filters file_mod_allowed to skip installer language packs (#74).' );
__test_assert( true === apply_filters( 'file_mod_allowed', true, 'can_install_language_pack' ), 'Language-pack installation file_mod_allowed passes through unmodified by Sagnis.' );
__test_assert( str_contains( $installer_welcome, 'core language pack support' ) && ! str_contains( $installer_welcome, 'running in English' ), 'Installer welcome mentions restored core language pack support instead of running English-only.' );
__test_assert( sagnis_filter_installer_gettext( 'Custom plugin WordPress text', 'Custom plugin WordPress text' ) === 'Custom plugin WordPress text', 'Installer gettext does not touch unrelated strings.' );

$tag = '<link rel="stylesheet" id="install-css" href="./install.css" />' . "\n";
$filtered_tag = sagnis_filter_installer_style_loader_tag( $tag, 'install' );
__test_assert( str_starts_with( $filtered_tag, $tag ), 'Installer style_loader_tag keeps core install.css first.' );
__test_assert( str_contains( $filtered_tag, 'sagnis/assets/installer.css' ), 'Installer style_loader_tag appends Sagnis installer CSS.' );

$other_handle_tag = sagnis_filter_installer_style_loader_tag( $tag, 'buttons' );
__test_assert( $tag === $other_handle_tag, 'style_loader_tag leaves non-install handles untouched.' );

$GLOBALS['pagenow'] = 'index.php';
__test_assert( sagnis_filter_installer_gettext( 'WordPress', 'WordPress' ) === 'WordPress', 'Installer gettext is inactive on non-installer screens.' );
__test_assert( $tag === sagnis_filter_installer_style_loader_tag( $tag, 'install' ), 'Installer stylesheet is inactive outside installer screens.' );
$GLOBALS['pagenow'] = '';

// Admin hooks are registered and welcome panel replacement is deferred until admin_init.
$welcome_hooks = array_filter(
	$GLOBALS['registered_filters'],
	static fn( $entry ) => 'admin_init' === $entry[0] && 'sagnis_replace_welcome_panel_hook' === $entry[1]
);
__test_assert( count( $welcome_hooks ) === 1, 'Welcome panel replacement is registered on admin_init.' );

sagnis_hide_wordpress_news_widget();
__test_assert( in_array( array( 'dashboard_primary', 'dashboard', 'side' ), $GLOBALS['removed_meta_boxes'] ?? array(), true ), 'WordPress Events and News dashboard widget is removed.' );
__test_assert( function_exists( 'sagnis_register_news_widget' ) && function_exists( 'sagnis_render_news_widget' ), 'Sagnis Updates dashboard widget is registered in the admin module.' );
ob_start();
sagnis_render_news_widget();
$news_widget_html = ob_get_clean();
__test_assert( str_contains( $news_widget_html, 'Current Sagnis build' ) && str_contains( $news_widget_html, 'Release notes' ) && str_contains( $news_widget_html, 'Open Updates' ), 'Sagnis Updates widget renders local release and update links.' );
__test_assert( str_contains( $news_widget_html, 'github.com/sagnis/sagnis-dev/releases' ) && ! str_contains( $news_widget_html, 'wordpress.org/news' ), 'Sagnis Updates widget has no WordPress.org news feed.' );

__test_assert( true === sagnis_should_replace_about_body( false ), 'About page replacement filter enables Sagnis About content.' );
ob_start();
sagnis_render_about_body();
$about_html = ob_get_clean();
__test_assert( str_contains( $about_html, 'About Sagnis' ), 'About page includes Sagnis heading.' );
__test_assert( str_contains( $about_html, '1.0.0' ), 'About page shows Sagnis alpha version.' );
__test_assert( str_contains( $about_html, 'sagnis-about-full-build' ) && str_contains( sagnis_about_full_build_html(), 'Full build: 1.0.0' ), 'About page renders structured full-build identity line.' );
__test_assert( str_contains( $about_html, 'https://sagnis.org' ), 'About page links to sagnis.org.' );
__test_assert( str_contains( $about_html, 'https://wordpress.org/' ), 'About page keeps factual WordPress attribution.' );
__test_assert( ! str_contains( $about_html, 's.w.org/images/core' ), 'Sagnis About page does not load upstream feature images.' );
__test_assert( str_contains( $about_html, 'An enhancement layer on top of WordPress Core.' ) && str_contains( $about_html, 'not just a skin and not a divergent fork' ), 'About tagline and hero lead with the enhancement-layer definition.' );
__test_assert( str_contains( $about_html, 'Removal is an enhancement' ) && str_contains( $about_html, 'Fewer unnecessary calls home' ) && str_contains( $about_html, 'Controlled core updates and clear versions' ), 'About page covers removal/performance, data minimization, and update control.' );
__test_assert( str_contains( $about_html, 'To be clear: plugin and theme update checks and downloads still connect to WordPress.org by design' ), 'About page is honest that plugin/theme updates still contact WordPress.org.' );
__test_assert( str_contains( $about_html, 'wp_update_plugins()' ) && str_contains( $about_html, 'no_update' ) && ! str_contains( $about_html, '30128' ), 'About page cites only the shipped no_update core-bug guard, not unshipped mail-header work.' );
__test_assert( str_contains( $about_html, 'zero plugins' ) && ! str_contains( $about_html, 'Bundled plugins' ) && ! str_contains( $about_html, 'bundled plugins' ), 'About page states bundled themes are unmodified and zero plugins are bundled.' );
__test_assert( str_contains( $about_html, 'Roadmap direction on the way to 1.0' ) && str_contains( $about_html, 'not shipped in this alpha' ) && str_contains( $about_html, '#48' ) && str_contains( $about_html, '#49' ) && str_contains( $about_html, '#28' ) && str_contains( $about_html, 'Alpha 5 default hardening' ), 'About page labels roadmap items honestly and describes shipped Alpha 5 hardening.' );
__test_assert( str_contains( $about_html, '#7' ) && str_contains( $about_html, 'lt_LT' ) && str_contains( $about_html, 'es_ES' ) && str_contains( $about_html, 'Arabic (ar)' ) && str_contains( $about_html, 'Standard stock WordPress core UI language packs' ) && str_contains( $about_html, 'not presented as a new Sagnis feature' ), 'About page states restored core language-pack capability and the initial Sagnis catalog locales.' );
__test_assert( str_contains( $about_html, 'WordPress Foundation' ) && str_contains( $about_html, 'not endorsed by or affiliated with the WordPress Foundation' ) && str_contains( $about_html, 'contribution-rooted governance' ), 'About page includes non-affiliation notice and future governance note.' );
__test_assert( ! str_contains( $about_html, 'earthy' ) && ! str_contains( $about_html, 'calm' ) && ! str_contains( $about_html, 'An open-source publishing platform built on WordPress' ), 'About page no longer pitches earthy palette or visual identity.' );
__test_assert( str_contains( $about_html, 'sagnis-about-logo-card' ) && str_contains( $about_html, 'wrap about__container sagnis-about' ) && str_contains( $about_html, 'sagnis-about-resources' ) && str_contains( $about_html, admin_url( 'privacy.php' ) ), 'About page keeps logo card, wrapper classes, About nav links, and resources structure.' );

ob_start();
sagnis_render_welcome_panel();
$welcome_panel_html = ob_get_clean();
__test_assert( str_contains( $welcome_panel_html, 'enhancement layer on top of WordPress Core' ) && str_contains( $welcome_panel_html, 'href="' . admin_url( 'about.php' ) . '">About Sagnis</a>' ) && ! str_contains( $welcome_panel_html, 'earthy' ), 'Dashboard welcome panel explains Sagnis positioning and links to About Sagnis.' );

$admin_css = file_get_contents( __DIR__ . '/../../src/wp-admin/sagnis/assets/admin.css' );
__test_assert( str_contains( $admin_css, '.sagnis-about .about__header .about__header-title h1' ), 'Sagnis About CSS targets the h1 color override with sufficient specificity.' );
__test_assert( (bool) preg_match( '/\.sagnis-about \.about__header \.about__header-title h1\s*\{\s*color:\s*#FFFFFF/s', $admin_css ), 'Sagnis About h1 is explicitly white on the dark green banner.' );
__test_assert( str_contains( $admin_css, '.about-php .sagnis-about .button:not(.button-primary)' ), 'Sagnis About outline buttons are styled with Sagnis green instead of blue.' );

// Sample content and installation email identity.
__test_assert( 'Welcome to Sagnis. This is your first post. Edit or delete it, then start writing!' === sagnis_filter_sample_data_gettext( '', 'Welcome to WordPress. This is your first post. Edit or delete it, then start writing!' ), 'Hello World starter post body mentions Sagnis.' );
__test_assert( 'A Sagnis Commenter' === sagnis_filter_sample_data_gettext( '', 'A WordPress Commenter' ), 'Default sample commenter is a Sagnis commenter.' );
__test_assert( ! str_contains( sagnis_filter_sample_data_gettext( '', 'As a new WordPress user, you should go to <a href="%s">your dashboard</a> to delete this page and create new pages for your content. Have fun!' ), 'WordPress' ), 'Sample Page guidance no longer mentions WordPress.' );
__test_assert( 'commenter@sagnis.dev' === sagnis_filter_sample_comment_email( 'wapuu@wordpress.example' ), 'Sample comment email uses sagnis.dev domain.' );

$GLOBALS['pagenow'] = 'index.php';
__test_assert( 'https://wordpress.org/' === sagnis_filter_sample_data_gettext( 'https://wordpress.org/', 'https://wordpress.org/' ), 'WordPress.org URL is unchanged outside installation.' );
$GLOBALS['pagenow'] = 'install.php';
__test_assert( 'https://sagnis.dev/' === sagnis_filter_sample_data_gettext( 'https://wordpress.org/', 'https://wordpress.org/' ), 'Sample comment URL uses sagnis.dev during installation.' );
$GLOBALS['pagenow'] = '';

$fake_user = (object) array( 'user_login' => 'admin' );
$email     = sagnis_filter_installed_email( array( 'subject' => 'New WordPress Site', 'message' => '' ), $fake_user, 'My Site', 'https://example.test', 'pass' );
__test_assert( 'New Sagnis Site' === $email['subject'], 'Installation email subject is New Sagnis Site.' );
__test_assert( ! str_contains( $email['message'], 'WordPress' ) && str_contains( $email['message'], '--The Sagnis Team' ), 'Installation email body is signed by The Sagnis Team.' );
__test_assert( 'Sagnis' === sagnis_filter_mail_from_name( 'WordPress' ), 'Outgoing mail From display name is Sagnis.' );

// Editor welcome guide i18n filter injection.
sagnis_enqueue_block_editor_branding();
$last_inline = end( $GLOBALS['inline_scripts'] );
__test_assert( 'wp-i18n' === $last_inline['handle'] && 'before' === $last_inline['position'], 'Editor i18n filter attaches before wp-i18n.' );
__test_assert( str_contains( $last_inline['data'], 'In the Sagnis editor' ) && str_contains( $last_inline['data'], 'i18n.gettext' ), 'Editor i18n script maps welcome guide text to Sagnis.' );
__test_assert( str_contains( $last_inline['data'], 'SAGNIS.md' ), 'Editor i18n script points guide docs link to Sagnis documentation.' );

// Profile help text and documentation links.
$GLOBALS['pagenow'] = 'profile.php';
$shortcut_html = sagnis_filter_profile_gettext( '', '<a href="https://wordpress.org/documentation/article/keyboard-shortcuts-classic-editor/#keyboard-shortcuts-for-comments">Documentation on Keyboard Shortcuts</a>' );
__test_assert( ! str_contains( $shortcut_html, 'wordpress.org' ) && str_contains( $shortcut_html, sagnis_docs_url() ) && str_contains( $shortcut_html, 'Documentation on Keyboard Shortcuts' ), 'Profile keyboard shortcuts doc link points to Sagnis docs while preserving link label for localization.' );
$forum_html = sagnis_filter_profile_gettext( '', '<a href="https://wordpress.org/support/forums/">Support forums</a>' );
__test_assert( str_contains( $forum_html, 'github.com/sagnis/sagnis-dev/issues' ), 'Profile support link points to Sagnis issues.' );
__test_assert( ! str_contains( sagnis_filter_profile_gettext( '', 'Your profile contains information about you (your &#8220;account&#8221;) as well as some personal options related to using WordPress.' ), 'WordPress' ), 'Profile help intro mentions Sagnis.' );
$env_msg = sprintf(
	sagnis_filter_profile_gettext(
		'',
		'If this is a local website, you can <a href="%1$s">set the environment type</a> as %2$s to enable application passwords.'
	),
	'https://developer.wordpress.org/apis/wp-config-php/#wp-environment-type',
	'<code>local</code>'
);
__test_assert( ! str_contains( $env_msg, '<a ' ) && ! str_contains( $env_msg, 'wordpress.org' ) && str_contains( $env_msg, 'WP_ENVIRONMENT_TYPE' ) && str_contains( $env_msg, '<code>local</code>' ), 'Profile environment-type guidance has no documentation link and names the constant.' );
$GLOBALS['pagenow'] = 'index.php';
__test_assert( false !== strpos( sagnis_filter_profile_gettext( '<a href="https://wordpress.org/support/forums/">Support forums</a>', '<a href="https://wordpress.org/support/forums/">Support forums</a>' ), 'wordpress.org' ), 'Profile links are not changed on non-profile screens.' );

// General Settings labels.
$GLOBALS['pagenow'] = 'options-general.php';
__test_assert( 'Sagnis Address (URL)' === sagnis_filter_settings_gettext( 'WordPress Address (URL)', 'WordPress Address (URL)' ), 'Settings General label says Sagnis Address (URL).' );
__test_assert( 'Just another Sagnis site' === sagnis_filter_settings_gettext( 'Just another WordPress site', 'Just another WordPress site' ), 'Sample tagline placeholder says Sagnis.' );
__test_assert( sagnis_docs_url() === sagnis_filter_settings_gettext( '', 'https://developer.wordpress.org/advanced-administration/server/wordpress-in-directory/' ), 'Subdirectory docs link points to Sagnis docs.' );
$date_doc = sagnis_filter_settings_gettext( '', '<a href="https://wordpress.org/documentation/article/customize-date-and-time-format/">Documentation on date and time formatting</a>.' );
__test_assert( ! str_contains( $date_doc, 'wordpress.org' ) && str_contains( $date_doc, 'SAGNIS.md' ), 'Date/time format doc link points to Sagnis docs.' );
$GLOBALS['pagenow'] = 'index.php';
__test_assert( 'WordPress Address (URL)' === sagnis_filter_settings_gettext( 'WordPress Address (URL)', 'WordPress Address (URL)' ), 'Settings label replacement is scoped to Settings screens.' );

$doc_urls = array(
	'options-permalink.php' => 'https://wordpress.org/documentation/article/customize-permalinks/',
	'options-reading.php' => 'https://developer.wordpress.org/advanced-administration/wordpress/feeds/',
);
foreach ( $doc_urls as $screen => $url ) {
	$GLOBALS['pagenow'] = $screen;
	__test_assert( sagnis_docs_url() === sagnis_filter_settings_gettext( $url, $url ), "Docs URL on {$screen} points to Sagnis docs." );
}
foreach ( array( 'options-writing.php', 'options-reading.php', 'options-discussion.php', 'options-media.php', 'options-permalink.php', 'options-privacy.php' ) as $screen ) {
	$GLOBALS['pagenow'] = $screen;
	$support_link = sagnis_filter_settings_gettext( '', '<a href="https://wordpress.org/support/forums/">Support forums</a>' );
	__test_assert( ! str_contains( $support_link, 'wordpress.org' ) && str_contains( $support_link, 'github.com/sagnis/sagnis-dev/issues' ), "Support link on {$screen} points to Sagnis issues." );
}
$GLOBALS['pagenow'] = 'options-permalink.php';
__test_assert( str_starts_with( sagnis_filter_settings_gettext( '', 'WordPress offers you the ability to create a custom URL structure for your permalinks and archives. Custom URL structures can improve the aesthetics, usability, and forward-compatibility of your links. A <a href="%s">number of tags are available</a>, and here are some examples to get you started.' ), 'Sagnis offers' ), 'Permalinks intro mentions Sagnis.' );
$GLOBALS['pagenow'] = 'options-discussion.php';
__test_assert( 'keep-me' === sagnis_filter_settings_gettext( 'keep-me', 'When a comment contains any of these words in its content, author name, URL, email, IP address, or browser&#8217;s user agent string, it will be held in the <a href="edit-comments.php?comment_status=moderated">moderation queue</a>. One word or IP address per line. It will match inside words, so &#8220;press&#8221; will match &#8220;WordPress&#8221;.' ), 'Discussion moderation example left unchanged (intentional factual string-matching example).' );

// Simulate WordPress __() -> apply_filters('gettext') to catch recursion inside gettext callbacks.
$simulate_wp_gettext = static function ( $text ) use ( &$simulate_wp_gettext ) {
	static $depth = 0;
	if ( $depth > 20 ) {
		fwrite( STDERR, "Infinite gettext recursion detected for string: {$text}\n" );
		exit( 1 );
	}
	++$depth;
	$translation = $text;
	foreach ( $GLOBALS['registered_filters'] as $entry ) {
		if ( 'gettext' === $entry[0] ) {
			$translation = call_user_func( $entry[1], $translation, $text );
		}
	}
	--$depth;
	return $translation;
};

$GLOBALS['pagenow'] = 'update-core.php';
__test_assert( 'Sagnis Updates' === sagnis_filter_updates_screen_gettext( 'WordPress Updates', 'WordPress Updates' ), 'Updates screen heading is Sagnis Updates.' );
$current_line = sprintf( sagnis_filter_updates_screen_gettext( '', 'Current version: %s' ), '7.2' );
__test_assert( 'Current Sagnis version: 1.0.0 (WordPress compatibility 7.2)' === $current_line, 'Updates current version line reports Sagnis version and WordPress compatibility.' );
__test_assert( str_contains( sagnis_filter_updates_screen_gettext( '', 'This site will not receive automatic updates for new versions of WordPress.' ), 'Sagnis core' ), 'Auto-update status text describes Sagnis opt-in auto-update policy and manual ZIP fallback.' );
$updates_overview = sagnis_filter_updates_screen_gettext( '', 'On this screen, you can update to the latest version of WordPress, as well as update your themes, plugins, and translations.' );
__test_assert( str_contains( $updates_overview, 'enhancement layer on top of WordPress Core' ) && str_contains( $updates_overview, admin_url( 'about.php' ) ) && ! str_contains( $updates_overview, '%s' ), 'Updates overview help explains Sagnis and links to About Sagnis without stray placeholders.' );
$updates_howto = sagnis_filter_updates_screen_gettext( '', '<strong>WordPress</strong> &mdash; Updating your WordPress installation is a simple one-click procedure: just <strong>click on the &#8220;Update now&#8221; button</strong> when you are notified that a new version is available.' );
__test_assert( str_contains( $updates_howto, 'Sagnis Core' ) && str_contains( $updates_howto, 'SHA-256' ), 'Updates how-to help explains signed native updates, SHA-256 checks, and manual ZIP fallback.' );

// Credits and Freedoms first nav tab label scoped to about.php link.
$about_tab_source = 'What&#8217;s New';
foreach ( array( 'credits.php', 'freedoms.php' ) as $about_screen ) {
	$GLOBALS['pagenow'] = $about_screen;
	__test_assert( 'About Sagnis' === $simulate_wp_gettext( $about_tab_source ), "First nav tab says About Sagnis on {$about_screen}." );
}
$GLOBALS['pagenow'] = 'credits.php';
__test_assert( 'Contributors' === $simulate_wp_gettext( 'Contributors' ) && 'Credits' === $simulate_wp_gettext( 'Credits' ), 'Credits page H1 and active tab labels are untouched.' );
$GLOBALS['pagenow'] = 'freedoms.php';
__test_assert( 'The Four Freedoms' === $simulate_wp_gettext( 'The Four Freedoms' ), 'Freedoms page H1 is untouched.' );
foreach ( array( 'about.php', 'index.php', 'privacy.php', 'contribute.php' ) as $other_screen ) {
	$GLOBALS['pagenow'] = $other_screen;
	__test_assert( $about_tab_source === $simulate_wp_gettext( $about_tab_source ), "What's New string is left unchanged outside credits.php and freedoms.php on {$other_screen}." );
}

foreach ( array( 'options-general.php', 'options-media.php', 'options-writing.php', 'profile.php', 'install.php', 'update-core.php', 'plugins.php', 'site-health.php', 'index.php' ) as $screen ) {
	$GLOBALS['pagenow'] = $screen;
	$out = $simulate_wp_gettext( 'WordPress Address (URL)' );
	__test_assert( is_string( $out ) && '' !== $out, "Simulated __() completes without recursion on {$screen}." );
	$plain = $simulate_wp_gettext( 'A completely unrelated random UI string 12345' );
	__test_assert( 'A completely unrelated random UI string 12345' === $plain, "Unrelated string passes through unchanged on {$screen}." );
}
$GLOBALS['pagenow'] = '';
__test_assert( 'Sagnis Address (URL)' === $simulate_wp_gettext( 'WordPress Address (URL)' ) ? false : true, 'Simulation uses active pagenow scope.' );

// Privacy Policy Guide section registered at priority 2 (right after core's priority 1).
$privacy_hooks = array_values( array_filter( $GLOBALS['registered_filters'], static fn( $e ) => 'admin_init' === $e[0] && 'sagnis_add_privacy_policy_section' === $e[1] ) );
__test_assert( count( $privacy_hooks ) === 1 && 2 === $privacy_hooks[0][2], 'Sagnis privacy policy section registered on admin_init priority 2 (after WordPress section).' );
$privacy_text = sagnis_privacy_policy_text();
__test_assert( str_contains( $privacy_text, 'Sagnis distribution services' ) && str_contains( $privacy_text, 'api.wordpress.org' ) && str_contains( $privacy_text, 'GitHub' ), 'Sagnis privacy text explains core vs plugin/theme updates and GitHub downloads.' );
__test_assert( str_contains( $privacy_text, 'gravatar.com' ) && str_contains( $privacy_text, 'sagnis.org' ), 'Sagnis privacy text covers Gravatar and Sagnis links accurately.' );

$debug_info = sagnis_filter_debug_information( array( 'wp-core' => array( 'fields' => array( 'version' => array( 'label' => 'Version', 'value' => '7.2', 'debug' => '7.2' ) ) ) ) );
__test_assert( 'Sagnis version' === $debug_info['wp-core']['fields']['sagnis_version']['label'] && '1.0.0' === $debug_info['wp-core']['fields']['sagnis_version']['value'], 'Site Health debug info reports Sagnis version.' );
__test_assert( '7.2' === $debug_info['wp-core']['fields']['version']['debug'] && str_contains( $debug_info['wp-core']['fields']['version']['label'], 'compatibility' ), 'Site Health debug info labels WordPress version as compatibility version.' );

// Generator output across formats (WXR export retained).
__test_assert( str_contains( sagnis_filter_the_generator( '', 'html' ), 'content="Sagnis 1.0.0"' ) && ! str_contains( sagnis_filter_the_generator( '', 'html' ), 'WordPress' ), 'HTML generator meta reports only Sagnis.' );
__test_assert( sagnis_filter_the_generator( '', 'rss2' ) === '<generator>https://sagnis.org/?v=1.0.0</generator>', 'RSS2 generator tag points to Sagnis.' );
__test_assert( sagnis_filter_the_generator( '<generator>https://wordpress.org/?v=7.2</generator>', '' ) === '<generator>https://sagnis.org/?v=1.0.0</generator>', 'Feed hook empty-type argument also resolves to Sagnis RSS2 generator.' );
__test_assert( sagnis_filter_the_generator( '<!-- generator="WordPress/7.2" -->', '' ) === '<!-- generator="Sagnis/1.0.0" -->', 'Feed hook empty-type argument resolves HTML comment generator.' );
__test_assert( str_contains( sagnis_filter_the_generator( '', 'atom' ), '>Sagnis</generator>' ), 'Atom generator tag names Sagnis.' );
__test_assert( str_contains( sagnis_filter_the_generator( '', 'comment' ), 'Sagnis/1.0.0' ), 'Comment generator tag names Sagnis.' );
__test_assert( 'WXR-ORIG' === sagnis_filter_the_generator( 'WXR-ORIG', 'export' ), 'WXR export generator comment is retained for compatibility.' );

// HTTP User-Agent identity with compatibility suffix preserved.
$ua = sagnis_filter_http_request_user_agent( array( 'user-agent' => 'WordPress/7.2; http://example.test' ), 'https://api.example.test/' );
__test_assert( 'Sagnis/1.0.0; WordPress/7.2; http://example.test' === $ua['user-agent'], 'Default WP User-Agent reports Sagnis first and keeps WordPress compatibility token.' );
$custom_ua = sagnis_filter_http_request_user_agent( array( 'user-agent' => 'MyPlugin/1.0' ), 'https://api.example.test/' );
__test_assert( 'MyPlugin/1.0' === $custom_ua['user-agent'], 'Custom plugin User-Agent is not altered.' );

// sagnis.the_generator developer hook receives resolved $type (even when core passes '').
$captured_type      = null;
$captured_core_type = null;
add_filter(
	'sagnis.the_generator',
	static function ( $gen, $type, $core_type ) use ( &$captured_type, &$captured_core_type ) {
		$captured_type      = $type;
		$captured_core_type = $core_type;
		return $gen;
	},
	10,
	3
);
$feed_result = apply_filters( 'the_generator', '<generator>https://wordpress.org/?v=7.2</generator>', '' );
__test_assert( 'rss2' === $captured_type && '' === $captured_core_type, 'sagnis.the_generator supplies resolved rss2 type alongside raw empty core type.' );
__test_assert( $feed_result === '<generator>https://sagnis.org/?v=1.0.0</generator>', 'sagnis.the_generator returns filterable Sagnis generator markup.' );


// Error and fatal-error branding.
__test_assert( 'Sagnis &rsaquo; Error' === sagnis_filter_error_gettext( '', 'WordPress &rsaquo; Error' ), 'wp_die default title becomes Sagnis › Error.' );
__test_assert( 'Learn more about troubleshooting your site.' === sagnis_filter_error_gettext( '', 'Learn more about troubleshooting WordPress.' ), 'Fatal error troubleshooting label is product-neutral.' );
$err_html = sagnis_filter_php_error_message( '<a href="https://wordpress.org/support/forums/">support forums</a><a href="https://wordpress.org/documentation/article/faq-troubleshooting/">docs</a>' );
__test_assert( ! str_contains( $err_html, 'wordpress.org' ) && str_contains( $err_html, 'github.com/sagnis/sagnis-dev/issues' ), 'Fatal error links point to Sagnis support/docs instead of wordpress.org.' );

// Fallback favicon and embed icon.
__test_assert( 'sagnis-icon-32.png' === sagnis_site_icon_filename( 32 ), '32px icon maps to 32px PNG.' );
__test_assert( 'sagnis-icon-64.png' === sagnis_site_icon_filename( 64 ), '64px icon maps to 64px PNG.' );
$icon_1x = sagnis_filter_site_icon_url( 'https://example.test/wp-includes/images/w-logo-gray-white-bg.svg', 32, 0 );
$icon_2x = sagnis_filter_site_icon_url( 'https://example.test/wp-includes/images/w-logo-gray-white-bg.svg', 64, 0 );
__test_assert( str_contains( $icon_1x, 'sagnis-icon-32.png' ) && str_contains( $icon_2x, 'sagnis-icon-64.png' ) && $icon_1x !== $icon_2x, 'Embed 1x and 2x fallback icons return distinct Sagnis PNG URLs.' );
__test_assert( 'https://example.test/uploads/custom-icon.png' === sagnis_filter_site_icon_url( 'https://example.test/uploads/custom-icon.png', 32, 0 ), 'Admin-uploaded site icon is never overridden.' );

$png32 = file_get_contents( ABSPATH . 'wp-includes/sagnis/assets/sagnis-icon-32.png' );
__test_assert( hex2bin( '89504e47' ) === substr( $png32, 0, 4 ) && 32 === unpack( 'N', substr( $png32, 16, 4 ) )[1], 'Generated 32px icon PNG is valid and 32px wide.' );
$png512 = file_get_contents( ABSPATH . 'wp-includes/sagnis/assets/sagnis-icon-512.png' );
__test_assert( unpack( 'N', substr( $png512, 16, 4 ) )[1] === 512, 'Generated 512px icon PNG is 512px wide.' );

// Dashboard contextual help cleanup.
sagnis_dashboard_help_hooks();
$fake_screen = get_current_screen();
__test_assert( ! str_contains( $fake_screen->tabs['help-content']['content'], 'WordPress Events and News' ), 'Dashboard help removes stale WordPress Events and News section.' );
__test_assert( str_contains( $fake_screen->sidebar, 'Sagnis Documentation' ) && ! str_contains( $fake_screen->sidebar, 'wordpress.org' ), 'Dashboard help sidebar uses Sagnis docs and support links.' );
$GLOBALS['pagenow'] = 'index.php';
__test_assert( 'Welcome to your Sagnis Dashboard!' === sagnis_filter_dashboard_gettext( '', 'Welcome to your WordPress Dashboard!' ), 'Dashboard overview help title says Sagnis.' );
$dashboard_intro = $simulate_wp_gettext( 'The Dashboard is the first place you will come to every time you log into your site. It is where you will find all your WordPress tools. If you need help, just click the &#8220;Help&#8221; tab above the screen title.' );
__test_assert( str_contains( $dashboard_intro, 'enhancement layer on top of WordPress Core' ) && str_contains( $dashboard_intro, admin_url( 'about.php' ) ), 'Dashboard overview help explains Sagnis positioning and links to About Sagnis.' );

// Other admin help strings.
$GLOBALS['pagenow'] = 'plugins.php';
__test_assert( str_starts_with( sagnis_filter_admin_help_gettext( '', 'Plugins extend and expand the functionality of WordPress. Once a plugin is installed, you may activate it or deactivate it here.' ), 'Plugins extend and expand the functionality of Sagnis.' ), 'Plugins help copy mentions Sagnis.' );
$GLOBALS['pagenow'] = 'export.php';
__test_assert( ! str_contains( sagnis_filter_admin_help_gettext( '', '<a href="https://wordpress.org/documentation/article/tools-export-screen/">Documentation on Export</a>' ), 'wordpress.org' ), 'Export help doc link points to Sagnis docs.' );
$GLOBALS['pagenow'] = 'update-core.php';
__test_assert( str_starts_with( sagnis_filter_updates_screen_gettext( '', 'Auto-updates can be enabled or disabled for WordPress major versions and for each individual theme or plugin. Themes or plugins with auto-updates enabled will display the estimated date of the next auto-update. Auto-updates depends on the WP-Cron task scheduling system.' ), 'Core auto-updates in Sagnis are off by default' ), 'Updates auto-update help text accurately describes Sagnis opt-in signed core updates.' );

// Sagnis Privacy and Contribute About pages.
ob_start();
sagnis_render_about_privacy_body();
$privacy_page_html = ob_get_clean();
__test_assert( str_contains( $privacy_page_html, 'Signed core updates and privacy' ) && str_contains( $privacy_page_html, 'SagnisUpdateCheck/' ) && ! str_contains( $privacy_page_html, 'wordpress.org/about/privacy' ), 'About Privacy page is Sagnis-branded with accurate update policy.' );
ob_start();
sagnis_render_about_contribute_body();
$contribute_page_html = ob_get_clean();
__test_assert( str_contains( $contribute_page_html, 'Contribute to Sagnis' ) && ! str_contains( $contribute_page_html, 'Be the future of WordPress' ), 'Get Involved page promotes Sagnis contribution.' );

// readme.html
$readme_html = file_get_contents( __DIR__ . '/../../src/readme.html' );
__test_assert( str_contains( $readme_html, '<title>Sagnis &#8250; ReadMe</title>' ) && str_contains( $readme_html, 'license.txt' ) && ! str_contains( $readme_html, 'Matt Mullenweg' ) && ! str_contains( $readme_html, 'HelpHub' ), 'readme.html is Sagnis-branded with license attribution preserved.' );
__test_assert( str_contains( $readme_html, '<p class="readme-subtitle">An enhancement layer on top of WordPress Core.</p>' ) && ! str_contains( $readme_html, 'earthy' ), 'readme.html tagline uses enhancement-layer positioning without palette pitch.' );
__test_assert( str_contains( $readme_html, 'WordPress 7.2 compatibility' ) && str_contains( $readme_html, '1.0.0' ) && str_contains( $readme_html, 'zero plugins' ) && str_contains( $readme_html, 'not shipped in this alpha' ), 'readme.html About section covers version mapping, compatibility, zero bundled plugins, and roadmap honesty.' );
__test_assert( str_contains( $readme_html, 'not endorsed by or affiliated with the WordPress Foundation' ), 'readme.html keeps non-affiliation and trademark attribution.' );

// Repo-facing intro alignment in SAGNIS.md and README.md.
$shared_definition = 'Sagnis is an enhancement layer on top of WordPress Core, packaged as a complete WordPress-compatible release. It improves WordPress in ways not reachable through hooks and filters alone — while maintaining compatibility with the broader WordPress ecosystem.';
$sagnis_md = file_get_contents( __DIR__ . '/../../SAGNIS.md' );
$readme_md = file_get_contents( __DIR__ . '/../../README.md' );
__test_assert( str_contains( $sagnis_md, $shared_definition ) && str_contains( $readme_md, $shared_definition ), 'SAGNIS.md and README.md share the canonical enhancement-layer definition.' );
__test_assert( str_contains( $sagnis_md, '## Governance direction' ) && str_contains( $sagnis_md, 'net-positive to the project' ) && str_contains( $sagnis_md, 'not active voting rules in current alpha builds' ), 'SAGNIS.md documents future contribution-rooted governance honestly.' );
__test_assert( str_contains( $sagnis_md, '616b106293ce00eda335743991c001e58e8f3db3' ) && str_contains( $sagnis_md, '1.0.0' ), 'SAGNIS.md keeps Gutenberg lock and Sagnis version mapping intact.' );


$GLOBALS['pagenow'] = 'site-health.php';
__test_assert( 'Your site is using the dynamic %s file which is generated by Sagnis.' === sagnis_filter_admin_help_gettext( '', 'Your site is using the dynamic %s file which is generated by WordPress.' ), 'Site Health robots.txt string uses Sagnis.' );
__test_assert( 'Core Constants' === sagnis_filter_admin_help_gettext( '', 'WordPress Constants' ), 'Site Health constants label is product-neutral.' );

// Verify new body filter/action hook names and matching callbacks are registered.
$body_filter_callbacks = array();
foreach ( $GLOBALS['registered_filters'] as $entry ) {
	$body_filter_callbacks[ $entry[0] ][] = $entry[1];
}
foreach ( array(
	'sagnis.replace_about_body' => 'sagnis_should_replace_about_body',
	'sagnis.replace_about_privacy_body' => 'sagnis_should_replace_about_privacy_body',
	'sagnis.replace_about_contribute_body' => 'sagnis_should_replace_about_contribute_body',
) as $filter_name => $cb ) {
	__test_assert( in_array( $cb, $body_filter_callbacks[ $filter_name ] ?? array(), true ), "Boolean filter {$filter_name} registered with matching callback." );
}
foreach ( array(
	'sagnis.render_about_body' => 'sagnis_render_about_body',
	'sagnis.render_about_privacy_body' => 'sagnis_render_about_privacy_body',
	'sagnis.render_about_contribute_body' => 'sagnis_render_about_contribute_body',
) as $action_name => $cb ) {
	__test_assert( in_array( $cb, $body_filter_callbacks[ $action_name ] ?? array(), true ), "Render action {$action_name} registered with matching callback." );
}

// Verify sagnis.version and sagnis.home_url dot-prefixed filters run and keep function names unchanged.
$sver_cb = static function () {
	return '9.9.9-test';
};
add_filter( 'sagnis.version', $sver_cb, 10, 1 );
__test_assert( '9.9.9-test' === sagnis_version(), 'sagnis.version filter changes version output while sagnis_version() function name is unchanged.' );
$GLOBALS['registered_filters'] = array_values( array_filter( $GLOBALS['registered_filters'], static function ( $entry ) use ( $sver_cb ) {
	return ! ( 'sagnis.version' === $entry[0] && $entry[1] === $sver_cb );
} ) );

$shome_cb = static function () {
	return 'https://example-alpha.test';
};
add_filter( 'sagnis.home_url', $shome_cb, 10, 1 );
__test_assert( 'https://example-alpha.test' === sagnis_home_url(), 'sagnis.home_url filter changes home URL while sagnis_home_url() function name is unchanged.' );
$GLOBALS['registered_filters'] = array_values( array_filter( $GLOBALS['registered_filters'], static function ( $entry ) use ( $shome_cb ) {
	return ! ( 'sagnis.home_url' === $entry[0] && $entry[1] === $shome_cb );
} ) );

// Guard convention: no custom sagnis_* hook tags remain in Sagnis modules, patch-emitted hooks, or patch files.
$hook_tag_scan_files = array_merge(
	glob( ABSPATH . 'wp-includes/sagnis/*.php' ) ?: array(),
	glob( ABSPATH . 'wp-admin/sagnis/*.php' ) ?: array(),
	array(
		ABSPATH . 'wp-admin/about.php',
		ABSPATH . 'wp-admin/privacy.php',
		ABSPATH . 'wp-admin/contribute.php',
		ABSPATH . 'wp-admin/includes/upgrade.php',
	)
);
$legacy_hook_tag_re = '/\b(?:apply_filters|do_action|add_filter|add_action)\(\s*[\'"]sagnis_/';
foreach ( $hook_tag_scan_files as $scan_file ) {
	$contents = file_get_contents( $scan_file );
	__test_assert( 0 === preg_match( $legacy_hook_tag_re, (string) $contents ), 'No legacy sagnis_* hook tag in ' . basename( $scan_file ) );
}
foreach ( glob( dirname( ABSPATH ) . '/patches/core/*.patch' ) ?: array() as $patch_file ) {
	$patch_hits = 0;
	foreach ( explode( "\n", (string) file_get_contents( $patch_file ) ) as $patch_line ) {
		if ( str_starts_with( $patch_line, '+' ) && preg_match( $legacy_hook_tag_re, substr( $patch_line, 1 ) ) ) {
			++$patch_hits;
		}
	}
	__test_assert( 0 === $patch_hits, 'No added sagnis_* custom hook tag in patch ' . basename( $patch_file ) );
}

// #332 Patches table parity: every patches/core/*.patch is listed in patches/README.md and none missing.
$patch_readme   = (string) file_get_contents( dirname( ABSPATH ) . '/patches/README.md' );
$table_section  = substr( $patch_readme, strpos( $patch_readme, '## Patches' ), strpos( $patch_readme, '## Commands' ) - strpos( $patch_readme, '## Patches' ) );
$patch_files    = array_map( 'basename', glob( dirname( ABSPATH ) . '/patches/core/*.patch' ) ?: array() );
foreach ( $patch_files as $patch_basename ) {
	__test_assert( false !== strpos( $table_section, '`' . $patch_basename . '`' ), 'Patch ' . $patch_basename . ' is documented in patches/README.md table' );
}
preg_match_all( '/`([0-9]{4}-[^`]+\.patch)`/', $table_section, $readme_refs );
foreach ( array_unique( $readme_refs[1] ?? array() ) as $listed_patch ) {
	__test_assert( in_array( $listed_patch, $patch_files, true ), 'Listed patch ' . $listed_patch . ' exists in patches/core/' );
}

// Zero bundled plugins guard (#61): Gruntfile, package.sh, and CI must exclude Akismet and ship only index.php.
$repo_root = dirname( ABSPATH );
$grunt_src = (string) file_get_contents( $repo_root . '/Gruntfile.js' );
__test_assert( false === strpos( $grunt_src, 'wp-content/plugins/akismet/**' ), 'Gruntfile.js buildFiles does not copy wp-content/plugins/akismet/** into build.' );
__test_assert( false === strpos( $grunt_src, '!(index.php|akismet)' ), 'Gruntfile.js does not special-case Akismet as a kept plugin.' );
__test_assert( false !== strpos( $grunt_src, "BUILD_DIR + 'wp-content/plugins/*'" ), 'Gruntfile clean:files removes stale plugin folders from build/wp-content/plugins.' );
$pkg_sh_src = (string) file_get_contents( $repo_root . '/tools/sagnis/package.sh' );
__test_assert( false !== strpos( $pkg_sh_src, 'wp-content/plugins/akismet' ) && false !== strpos( $pkg_sh_src, 'Sagnis ships zero plugins' ), 'package.sh rejects bundled Akismet and non-index.php plugin entries.' );
$ci_src = (string) file_get_contents( $repo_root . '/.github/workflows/package.yml' );
__test_assert( false !== strpos( $ci_src, 'Archive contains bundled plugins' ), 'CI package.yml rejects bundled plugin entries in release ZIP.' );

echo 'Sagnis brand tests passed (' . $GLOBALS['tests_run'] . " assertions).\n";
