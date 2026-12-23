<?php
/**
 * Tests for restoring core language packs, installer language choice, and locale-aware
 * translation plumbing with call-home minimization and core PHP update blocks (issue #74).
 *
 * Run with: php tests/sagnis/issue74-tests.php
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$GLOBALS['wp_version']        = '7.2';
$GLOBALS['test_locale']       = 'en_US';
$GLOBALS['test_user_locale']  = 'en_US';
$GLOBALS['t74_count']         = 0;

function t74_assert( $cond, $msg ) {
	if ( ! $cond ) {
		fwrite( STDERR, "issue74 assertion failed: {$msg}\n" );
		exit( 1 );
	}
	++$GLOBALS['t74_count'];
}

// Minimal WP stubs used by included modules at call time (plugin.php provides real hook engine).
function __( $t, $d = null ) { return $t; }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $t, $d = null ) { return esc_html( $t ); }
function esc_html_e( $t, $d = null ) { echo esc_html( $t ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr__( $t, $d = null ) { return esc_attr( $t ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $s ) { return $s; }
function admin_url( $p = '' ) { return 'https://site.test/wp-admin/' . ltrim( (string) $p, '/' ); }
function home_url( $p = '/' ) { return 'https://site.test' . $p; }
function site_url( $p = '' ) { return 'https://site.test' . $p; }
function wp_json_encode( $v ) { return json_encode( $v ); }
function wp_parse_url( $u ) { return parse_url( (string) $u ); }
function get_locale() { return $GLOBALS['test_locale']; }
function get_user_locale() { return $GLOBALS['test_user_locale']; }
function wp_get_wp_version() { return '7.2'; }
function get_bloginfo( $k = '' ) { return 'name' === $k ? 'Test Site' : ''; }
function is_admin() { return true; }
function wp_doing_cron() { return false; }
function current_user_can( $c ) { return true; }
function wp_next_scheduled( $h ) { return false; }
function wp_clear_scheduled_hook( $h ) { return 0; }
function sagnis_version() { return '1.0.0-alpha.1'; }
function sagnis_wordpress_compatibility_version() { return '7.2'; }
function sagnis_branding_is_sagnis() { return true; }
function sagnis_docs_url() { return 'https://github.com/sagnis/sagnis-dev/blob/main/SAGNIS.md'; }
function sagnis_support_url() { return 'https://github.com/sagnis/sagnis-dev/issues'; }

class WP_Error {
	private $code;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
}
function is_wp_error( $t ) { return $t instanceof WP_Error; }

require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/sagnis/calls-home.php';
require ABSPATH . 'wp-includes/sagnis/installer.php';
require ABSPATH . 'wp-includes/sagnis/core-updates.php';
require ABSPATH . 'wp-includes/sagnis/updates-ui.php';
require ABSPATH . 'wp-includes/sagnis/dashboard.php';

// Temp fixture directory cleanup.
$fixtureRoot = sys_get_temp_dir() . '/sagnis-lp74-' . getmypid();
$rm_tree = static function ( $dir ) use ( &$rm_tree ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	foreach ( scandir( $dir ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$p = $dir . '/' . $entry;
		if ( is_dir( $p ) && ! is_link( $p ) ) {
			$rm_tree( $p );
		} else {
			unlink( $p );
		}
	}
	rmdir( $dir );
};
$rm_tree( $fixtureRoot );
mkdir( $fixtureRoot, 0777, true );
register_shutdown_function( static function () use ( $fixtureRoot, $rm_tree ) { $rm_tree( $fixtureRoot ); } );

// ---------------------------------------------------------------------------
// 1. Installer language selection restored (file_mod_allowed no longer filtered).
// ---------------------------------------------------------------------------
t74_assert( ! function_exists( 'sagnis_filter_installer_file_mod_allowed' ), 'Legacy installer file_mod_allowed skip function removed.' );
t74_assert( false === has_filter( 'file_mod_allowed', 'sagnis_filter_installer_file_mod_allowed' ), 'No file_mod_allowed hook registered by Sagnis installer module.' );
t74_assert( true === apply_filters( 'file_mod_allowed', true, 'can_install_language_pack' ), 'wp_is_file_mod_allowed( can_install_language_pack ) input true passes through.' );
t74_assert( false === apply_filters( 'file_mod_allowed', false, 'can_install_language_pack' ), 'wp_is_file_mod_allowed( can_install_language_pack ) input false is respected (not forced true).' );
t74_assert( true === apply_filters( 'file_mod_allowed', true, 'plugin' ), 'Plugin file_mod_allowed context unaffected.' );

$welcome_src = 'Welcome to the famous five-minute WordPress installation process! Just fill in the information below and you&#8217;ll be on your way to using the most extendable and powerful personal publishing platform in the world.';
$GLOBALS['pagenow'] = 'install.php';
$welcome_out = sagnis_filter_installer_gettext( 'Lorem ipsum localized text', $welcome_src );
t74_assert( str_contains( $welcome_out, 'enhancement layer on top of WordPress Core' ) && ! str_contains( $welcome_out, 'running in English' ) && ! str_contains( $welcome_out, 'Lorem ipsum' ), 'Installer welcome map keyed on $text msgid (not $translation) and no longer claims English-only.' );
t74_assert( 'Lorem ipsum localized text' === sagnis_filter_installer_gettext( 'Lorem ipsum localized text', 'An unmapped core installer string' ), 'Unmapped installer strings return $translation (so core pack translations display for unmapped strings).' );

// ---------------------------------------------------------------------------
// 2. Core language pack endpoints allowed while core PHP/version endpoints blocked.
// ---------------------------------------------------------------------------
$pre_allowed = array(
	'https://api.wordpress.org/translations/core/1.0/',
	'https://api.wordpress.org/translations/core/1.0/?version=7.2',
	'https://downloads.wordpress.org/translation/core/7.2/de_DE.zip',
	'https://downloads.wordpress.org/translation/core/7.2/lt_LT.zip',
	'https://downloads.wordpress.org/translation/plugin/akismet/5.7.2/de_DE.zip',
);
foreach ( $pre_allowed as $url ) {
	t74_assert( false === apply_filters( 'pre_http_request', false, array( 'method' => 'POST' ), $url ), "pre_http_request allows translation endpoint: {$url}" );
}
t74_assert( false === apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/translation/core/7.2/de_DE.zip', null, array( 'type' => 'core' ) ), 'upgrader_pre_download does not preempt core language pack URL.' );

t74_assert( is_wp_error( apply_filters( 'pre_http_request', false, array(), 'https://api.wordpress.org/core/version-check/1.7/?version=7.2' ) ), 'Core version-check HTTP endpoint remains blocked.' );
t74_assert( is_wp_error( apply_filters( 'pre_http_request', false, array(), 'https://api.wordpress.org/core/checksums/1.0/?version=7.2' ) ), 'Core checksums HTTP endpoint remains blocked.' );
t74_assert( is_wp_error( apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/release/wordpress-7.2.zip', null, array() ) ), 'Upstream core PHP ZIP package remains blocked on upgrader_pre_download.' );
t74_assert( is_wp_error( apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/wordpress-7.2.1.zip', null, array() ) ), 'Root-path upstream core ZIP filename remains blocked.' );
$uc = sagnis_pre_site_transient_update_core( false );
t74_assert( is_object( $uc ) && array() === $uc->updates && ! empty( $uc->sagnis_manual_only ), 'update_core transient still has empty updates and sagnis_manual_only.' );
t74_assert( false === apply_filters( 'auto_update_core', true ), 'auto_update_core remains false.' );

// ---------------------------------------------------------------------------
// 3. Translation API request body minimization preserves locale, strips leaks.
// ---------------------------------------------------------------------------
$plugin_tr = sagnis_filter_wporg_http_request_args(
	array(
		'user-agent' => 'WordPress/7.2; https://site.test',
		'headers'    => array( 'wp_blog' => '1', 'Content-Type' => 'application/x-www-form-urlencoded' ),
		'body'       => array( 'wp_version' => '7.2', 'locale' => 'de_DE', 'version' => '5.7.2', 'slug' => 'akismet', 'extra' => 'https://site.test', 'translations' => array( 'x' => 1 ) ),
	),
	'https://api.wordpress.org/translations/plugins/1.0/'
);
t74_assert( array( 'locale', 'wp_version', 'version', 'slug' ) === array_keys( $plugin_tr['body'] ), 'Plugin translation body keys strictly minimized to locale, wp_version, version, slug.' );
t74_assert( 'de_DE' === $plugin_tr['body']['locale'], 'Plugin translation body preserves de_DE locale instead of forcing en_US.' );
t74_assert( ! isset( $plugin_tr['body']['extra'] ) && ! str_contains( json_encode( $plugin_tr['body'] ), 'site.test' ), 'Plugin translation body never leaks extra site URL.' );
t74_assert( ! str_contains( $plugin_tr['user-agent'], 'http' ) && ! isset( $plugin_tr['headers']['wp_blog'] ), 'Translation request gets clean non-URL UA and strips wp_blog header.' );

$theme_tr = sagnis_filter_wporg_http_request_args( array( 'body' => array( 'locale' => 'lt_LT', 'version' => '1.6', 'wp_version' => '7.2', 'slug' => 'twentytwentyfour' ) ), 'https://api.wordpress.org/translations/themes/1.0/' );
t74_assert( 'lt_LT' === $theme_tr['body']['locale'], 'Theme translation body preserves lt_LT locale.' );

$core_tr = sagnis_filter_wporg_http_request_args( array( 'body' => array( 'wp_version' => '7.2', 'locale' => 'es_ES', 'version' => '7.2', 'slug' => 'no-slug-for-core', 'extra' => 'https://site.test' ) ), 'https://api.wordpress.org/translations/core/1.0/' );
t74_assert( array( 'locale', 'wp_version', 'version' ) === array_keys( $core_tr['body'] ) && 'es_ES' === $core_tr['body']['locale'], 'Core translation body has only locale/wp_version/version with es_ES preserved and no slug/extra.' );
$bad_tr = sagnis_filter_wporg_http_request_args( array( 'body' => array( 'locale' => '../../evil<script>', 'version' => '7.2', 'wp_version' => '7.2' ) ), 'https://api.wordpress.org/translations/core/1.0/' );
t74_assert( 'en_US' === $bad_tr['body']['locale'], 'Malformed/traversal locale value sanitized to safe en_US fallback.' );
t74_assert( 'en_US' === sagnis_minimized_translation_locale( '' ) && 'de_DE_formal' === sagnis_minimized_translation_locale( 'de_DE_formal' ) && 'en_US' === sagnis_minimized_translation_locale( array( 'de_DE' ) ), 'Locale sanitizer handles empty, valid formal suffix, and non-string array inputs.' );

// Filters no longer preempt translations_api or force en_US on info/update locale args.
t74_assert( false === apply_filters( 'translations_api', false, 'core', (object) array( 'version' => '7.2' ) ), 'translations_api filter is not preempted by Sagnis.' );
t74_assert( array( 'de_DE', 'fr_FR' ) === apply_filters( 'plugins_update_check_locales', array( 'de_DE', 'fr_FR' ) ), 'plugins_update_check_locales passes locale list through.' );
t74_assert( array( 'fr_FR' ) === apply_filters( 'themes_update_check_locales', array( 'fr_FR' ) ), 'themes_update_check_locales passes locale list through.' );
$obj_args = apply_filters( 'plugins_api_args', (object) array( 'locale' => 'de_DE', 'slug' => 'akismet' ), 'plugin_information' );
t74_assert( is_object( $obj_args ) && 'de_DE' === $obj_args->locale, 'plugins_api_args preserves locale without forcing en_US.' );
$arr_args = apply_filters( 'themes_api_args', array( 'locale' => 'lt_LT' ), 'query_themes' );
t74_assert( is_array( $arr_args ) && 'lt_LT' === $arr_args['locale'], 'themes_api_args preserves array locale without forcing en_US.' );

// ---------------------------------------------------------------------------
// 4. Sagnis gettext callbacks safe with non-en_US $translation and no nested __().
// ---------------------------------------------------------------------------
global $wp_filter;
$gettext_cbs = array();
foreach ( (array) ( $wp_filter['gettext']->callbacks ?? array() ) as $prio_cbs ) {
	foreach ( $prio_cbs as $cb_entry ) {
		$gettext_cbs[] = $cb_entry['function'];
	}
}
t74_assert( count( $gettext_cbs ) >= 3, 'Multiple Sagnis gettext callbacks registered in harness for reflection guard.' );
foreach ( $gettext_cbs as $cb ) {
	$ref = new ReflectionFunction( $cb );
	$lines = file( $ref->getFileName() );
	$body = implode( '', array_slice( $lines, $ref->getStartLine() - 1, $ref->getEndLine() - $ref->getStartLine() + 1 ) );
	t74_assert( ! preg_match( '/\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\s*\(/', $body ), $ref->getName() . ' does not call translation functions inside gettext callback.' );
	t74_assert( is_callable( $cb ), $ref->getName() . ' is callable.' );
}
$GLOBALS['pagenow'] = 'update-core.php';
// Token rule (#79): replaces brand inside localized $translation, keeping localized sentence.
t74_assert( 'Mise à jour de Sagnis' === sagnis_filter_updates_screen_gettext( 'Mise à jour de WordPress', 'WordPress Updates' ), 'Updates token rule translates brand inside localized $translation.' );
$u_map = array( 'Current version: %s', '<a href="%1$s">Learn more about WordPress %2$s</a>.' );
foreach ( $u_map as $msgid ) {
	$out = sagnis_filter_updates_screen_gettext( 'SIM_TRANS ' . $msgid, $msgid );
	t74_assert( is_string( $out ) && ! str_contains( $out, 'SIM_TRANS' ) && substr_count( $out, '%s' ) === substr_count( $msgid, '%s' ) && substr_count( $out, '%1$s' ) === substr_count( $msgid, '%1$s' ) && substr_count( $out, '%2$s' ) === substr_count( $msgid, '%2$s' ), "Full-sentence map override for [{$msgid}] keys on \$text and preserves placeholder counts." );
}

// ---------------------------------------------------------------------------
// 5. Core language-pack source-selection content guard.
// ---------------------------------------------------------------------------
t74_assert( false !== has_filter( 'upgrader_source_selection', 'sagnis_filter_core_language_pack_source' ), 'Core language-pack source-selection guard is registered.' );
$core_hook_extra = array( 'language_update_type' => 'core', 'language_update' => (object) array( 'language' => 'de_DE' ) );

// 5a. Clean official-shaped pack contents allowed unchanged.
$clean_dir = $fixtureRoot . '/clean';
mkdir( $clean_dir, 0777, true );
foreach ( array( 'de_DE.mo', 'admin-de_DE.mo', 'de_DE.po', 'admin-de_DE.po', 'de_DE-0123456789abcdef0123456789abcdef.json' ) as $fn ) {
	file_put_contents( $clean_dir . '/' . $fn, 'content-' . $fn );
}
t74_assert( $clean_dir === apply_filters( 'upgrader_source_selection', $clean_dir, $clean_dir, null, $core_hook_extra ), 'Clean core language pack directory with .mo/.po/.json files passes source-selection guard unchanged.' );

// 5b. Non-core language_update_type (plugin) not touched by core pack guard even with php file (upstream plugin unpack rules apply instead).
$plugin_dir = $fixtureRoot . '/plugin-type';
mkdir( $plugin_dir, 0777, true );
file_put_contents( $plugin_dir . '/readme.php', '<?php // plugin domain lang pack test fixture' );
t74_assert( $plugin_dir === apply_filters( 'upgrader_source_selection', $plugin_dir, $plugin_dir, null, array( 'language_update_type' => 'plugin' ) ), 'Guard scoped strictly to core language packs (does not touch plugin update hooks).' );

// 5c. Unsafe cases: .php at root, .php in subdir, .htaccess, symlink, .phtml.
$cases = array(
	'root-php'   => array( 'files' => array( 'evil.php' ) ),
	'sub-php'    => array( 'sub' => array( 'evil.php' ) ),
	'htaccess'   => array( 'files' => array( '.htaccess' ) ),
	'phtml'      => array( 'files' => array( 'shell.phtml' ) ),
	'symlink'    => array( 'symlink' => true ),
);
foreach ( $cases as $name => $spec ) {
	$dir = $fixtureRoot . '/' . $name;
	mkdir( $dir, 0777, true );
	file_put_contents( $dir . '/de_DE.mo', 'ok' );
	foreach ( (array) ( $spec['files'] ?? array() ) as $f ) {
		file_put_contents( $dir . '/' . $f, 'bad' );
	}
	if ( ! empty( $spec['sub'] ) ) {
		mkdir( $dir . '/includes', 0777, true );
		foreach ( (array) $spec['sub'] as $sf ) {
			file_put_contents( $dir . '/includes/' . $sf, 'bad' );
		}
	}
	if ( ! empty( $spec['symlink'] ) ) {
		$target = $fixtureRoot . '/outside-target.mo';
		file_put_contents( $target, 'outside' );
		$made = symlink( $target, $dir . '/linked.mo' );
		t74_assert( $made, 'Fixture symlink created for guard test.' );
	}
	$res = apply_filters( 'upgrader_source_selection', $dir, $dir, null, $core_hook_extra );
	t74_assert( is_wp_error( $res ) && 'sagnis_unsafe_core_language_pack' === $res->get_error_code(), "Unsafe core language pack fixture [{$name}] rejected with WP_Error before destination copy." );
}

// WP_Error input returned untouched.
$err_in = new WP_Error( 'upstream_unpack_error' );
t74_assert( $err_in === apply_filters( 'upgrader_source_selection', $err_in, '', null, $core_hook_extra ), 'Upstream WP_Error source passes through untouched by guard.' );

echo 'Sagnis issue #74 language-pack restoration tests passed (' . $GLOBALS['t74_count'] . " assertions).\n";
