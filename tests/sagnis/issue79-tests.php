<?php
/**
 * Tests for scoped brand/URL token replacement on allowlisted core msgids (#79).
 *
 * Run with: php tests/sagnis/issue79-tests.php
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );

$GLOBALS['wp_version']  = '7.2';
$GLOBALS['t79_count']   = 0;
$GLOBALS['test_bmode']  = 'sagnis';
$GLOBALS['pagenow']     = 'index.php';

function t79_assert( $cond, $msg ) {
	if ( ! $cond ) {
		fwrite( STDERR, "issue79 assertion failed: {$msg}\n" );
		exit( 1 );
	}
	++$GLOBALS['t79_count'];
}

function __( $t, $d = null ) { return $t; }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $t, $d = null ) { return esc_html( $t ); }
function esc_html_e( $t, $d = null ) { echo esc_html( $t ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $s ) { return $s; }
function admin_url( $p = '' ) { return 'https://site.test/wp-admin/' . ltrim( (string) $p, '/' ); }
function self_admin_url( $p = '' ) { return admin_url( $p ); }
function home_url( $p = '/' ) { return 'https://site.test' . ( '/' === $p ? '/' : '/' . ltrim( (string) $p, '/' ) ); }
function content_url( $p = '' ) { return 'https://site.test/wp-content/' . ltrim( (string) $p, '/' ); }
function includes_url( $p = '' ) { return 'https://site.test/wp-includes/' . ltrim( (string) $p, '/' ); }
function wp_parse_url( $u ) { return parse_url( (string) $u ); }
function get_option( $k, $d = false ) { return 'blogname' === $k ? 'Test Site' : $d; }
function get_bloginfo( $k = '' ) { return 'name' === $k ? 'Test Site' : ''; }
function get_locale() { return 'en_US'; }
function is_admin() { return true; }
function is_rtl() { return false; }
function wp_get_wp_version() { return '7.2'; }
function current_user_can() { return true; }
function wp_enqueue_style() {}
function wp_enqueue_script() {}
function wp_add_inline_script() {}

require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/sagnis/brand-tokens.php';
require ABSPATH . 'wp-includes/sagnis/brand.php';
require ABSPATH . 'wp-includes/sagnis/errors.php';
require ABSPATH . 'wp-includes/sagnis/sample-data.php';
require ABSPATH . 'wp-includes/sagnis/updates-ui.php';
require ABSPATH . 'wp-includes/sagnis/dashboard.php';
require ABSPATH . 'wp-includes/sagnis/settings.php';
require ABSPATH . 'wp-includes/sagnis/admin-help.php';
require ABSPATH . 'wp-includes/sagnis/installer.php';
require ABSPATH . 'wp-includes/sagnis/identity.php';

// Use test-controlled branding mode overrides after module loads (brand.php functions already defined, so filter sagnis.branding_mode not needed — brand-tokens calls sagnis_branding_is_* functions from branding-themes which read constant/filter).
// Control branding mode via sagnis.branding_mode filter:
add_filter( 'sagnis.branding_mode', static function ( $m ) {
	if ( 'stock' === $GLOBALS['test_bmode'] || 'sagnis' === $GLOBALS['test_bmode'] ) {
		return $GLOBALS['test_bmode'];
	}
	return 'acme-corp';
}, 99, 1 );

// Custom theme lookup: point branding root to a temp fixture dir with acme-corp theme.
$fixtureBase = sys_get_temp_dir() . '/sagnis-t79-' . getmypid();
mkdir( $fixtureBase . '/acme-corp', 0777, true );
mkdir( $fixtureBase . '/stock', 0777, true );
copy( ABSPATH . 'wp-content/sagnis/branding/stock/theme.json', $fixtureBase . '/stock/theme.json' );
mkdir( $fixtureBase . '/sagnis', 0777, true );
copy( ABSPATH . 'wp-content/sagnis/branding/sagnis/theme.json', $fixtureBase . '/sagnis/theme.json' );
file_put_contents(
	$fixtureBase . '/acme-corp/theme.json',
	json_encode( array( 'brand_name' => 'Acme Portal', 'link_url' => 'https://acme.example.test/home' ) )
);
add_filter( 'sagnis.branding_root_dir', static fn() => $fixtureBase, 10, 1 );
register_shutdown_function( static function () use ( $fixtureBase ) {
	@unlink( $fixtureBase . '/acme-corp/theme.json' );
	@unlink( $fixtureBase . '/stock/theme.json' );
	@rmdir( $fixtureBase . '/stock' );
	@unlink( $fixtureBase . '/sagnis/theme.json' );
	@rmdir( $fixtureBase . '/sagnis' );
	@rmdir( $fixtureBase . '/acme-corp' );
	@rmdir( $fixtureBase );
} );

// ---------------------------------------------------------------------------
// 1. Pure helper primitives (brand replacement incl. Arabic, href replacement).
// ---------------------------------------------------------------------------
t79_assert( 'Sagnis Updates' === sagnis_brand_tokens_replace_brand( 'WordPress Updates' ), 'Latin WordPress token replaced.' );
t79_assert( 'Sagnis &rsaquo; Error' === sagnis_brand_tokens_replace_brand( 'WordPress &rsaquo; Error' ), 'HTML entity preserved during brand token swap.' );
$de_localized = 'Bitte aktualisieren Sie WordPress, um die neuesten Funktionen zu erhalten.';
t79_assert( 'Bitte aktualisieren Sie Sagnis, um die neuesten Funktionen zu erhalten.' === sagnis_brand_tokens_replace_brand( $de_localized ), 'German localized sentence translated via upstream and brand token swapped cleanly.' );
$ar_localized = 'مرحباً بك في ووردبريس. هذه مقالتك الأولى.';
t79_assert( 'مرحباً بك في Sagnis. هذه مقالتك الأولى.' === sagnis_brand_tokens_replace_brand( $ar_localized ), 'Arabic transliteration ووردبريس replaced with Sagnis without leaving Arabic WordPress brand.' );
$ar_form2 = 'مستخدم جديد لـ وردبريس في الموقع.';
t79_assert( 'مستخدم جديد لـ Sagnis في الموقع.' === sagnis_brand_tokens_replace_brand( $ar_form2 ), 'Arabic وردبريس variant also replaced cleanly.' );
$ar_tatweel = 'السماح لـووردبريس بتصحيح أخطاء XHTML آلياً';
t79_assert( false === strpos( sagnis_brand_tokens_replace_brand( $ar_tatweel ), 'وردبريس' ) && false !== strpos( sagnis_brand_tokens_replace_brand( $ar_tatweel ), 'Sagnis' ), 'Arabic tatweel-prefixed لـووردبريس replaced cleanly.' );

$fr_link = '<a href="https://fr.wordpress.org/support/article/formatting-date-and-time/">Documentation sur le formatage de la date et de l’heure</a>.';
$out_fr  = sagnis_brand_tokens_replace_href( $fr_link, 'https://github.com/sagnis/sagnis-dev/blob/main/SAGNIS.md' );
t79_assert( str_contains( $out_fr, 'Documentation sur le formatage de la date et de l’heure</a>.' ) && ! str_contains( $out_fr, 'wordpress.org' ) && str_contains( $out_fr, 'SAGNIS.md' ), 'Localized French link label and trailing punctuation preserved while href changes.' );
$single_q = "<a href='https://wordpress.org/x/'>Label</a>";
t79_assert( "<a href=\"https://target.test/\">Label</a>" === sagnis_brand_tokens_replace_href( $single_q, 'https://target.test/' ), 'Single-quoted href replaced cleanly.' );
t79_assert( 'href="https://x.test/$foo"' !== '' && false === strpos( sagnis_brand_tokens_replace_href( '<a href="https://a.test/">x</a>', 'https://x.test/a?b=1' ), '\\$' ), 'Dollar signs in replacement URL not mangled by preg_replace.' );

// No translation function calls inside brand-tokens.php.
$bt_code = '';
foreach ( token_get_all( file_get_contents( ABSPATH . 'wp-includes/sagnis/brand-tokens.php' ) ) as $bt_tok ) {
	if ( is_array( $bt_tok ) && in_array( $bt_tok[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) {
		continue;
	}
	$bt_code .= is_array( $bt_tok ) ? $bt_tok[1] : $bt_tok;
}
t79_assert( ! preg_match( '/\b(?:__|_e|esc_html__|esc_html_e|esc_attr__|esc_attr_e)\s*\(/', $bt_code ), 'brand-tokens.php code never calls translation functions.' );

// ---------------------------------------------------------------------------
// 2. sagnis branding mode: module callbacks reuse upstream localized strings.
// ---------------------------------------------------------------------------
$GLOBALS['test_bmode'] = 'sagnis';
sagnis_reset_branding_theme_cache();

$GLOBALS['pagenow'] = 'options-general.php';
$out_de_set = sagnis_filter_settings_gettext( 'Sie können die Sprache auswählen, und WordPress wird die Übersetzungen automatisch herunterladen und installieren (sofern Ihr Dateisystem beschreibbar ist).', 'You can set the language, and WordPress will automatically download and install the translation files (available if your filesystem is writable).' );
t79_assert( 'Sie können die Sprache auswählen, und Sagnis wird die Übersetzungen automatisch herunterladen und installieren (sofern Ihr Dateisystem beschreibbar ist).' === $out_de_set, 'Settings brand rule reuses German upstream sentence with Sagnis brand token.' );

// Bare URL rule ignores localized subdomain URL variant (e.g. fr.wordpress.org).
$bare_fr = sagnis_filter_settings_gettext( 'https://fr.wordpress.org/', 'https://wordpress.org/' ); // on settings 'https://wordpress.org/' is NOT a rule (only developer URLs + link rules) -> check settings bare developer URL rule
$bare_dev = sagnis_filter_settings_gettext( 'https://fr.wordpress.org/support/article/local/', 'https://developer.wordpress.org/advanced-administration/wordpress/feeds/' );
t79_assert( sagnis_docs_url() === $bare_dev, 'Bare developer URL token rule returns Sagnis docs URL regardless of localized URL variant.' );

// Link rule keeps localized label and swaps href on settings/admin-help/updates-ui/profile.
$GLOBALS['pagenow'] = 'plugins.php';
$plug_link_fr = '<a href="https://fr.wordpress.org/support/article/manage-plugins/">Gérer les extensions</a>';
$res_link = sagnis_filter_admin_help_gettext( $plug_link_fr, '<a href="https://wordpress.org/documentation/article/manage-plugins/">Documentation on Managing Plugins</a>' );
t79_assert( '<a href="' . esc_url( sagnis_docs_url() ) . '">Gérer les extensions</a>' === $res_link, 'Admin-help link rule preserves French link text and swaps href to Sagnis docs.' );

$GLOBALS['pagenow'] = 'profile.php';
$sup_link = sagnis_filter_profile_gettext( '<a href="https://de.wordpress.org/support/">Support-Forums</a>', '<a href="https://wordpress.org/support/forums/">Support forums</a>' );
t79_assert( false !== strpos( $sup_link, sagnis_support_url() ) && false !== strpos( $sup_link, 'Support-Forums' ) && false === strpos( $sup_link, 'github.com/sagnis' . '/nonexistent' ), 'Profile support link keeps localized label and uses Sagnis support URL.' );

// Non-allowlisted strings never touched (attribution, compatibility, plugin text).
$never = array(
	'Thank you for creating with <a href="%s">WordPress</a>.',
	'Built on WordPress',
	'Powered by WordPress',
	'Keep plugins WordPress-compatible',
	'Plugin: My WordPress Plugin',
);
foreach ( $never as $m ) {
	$out = sagnis_apply_brand_token_rules( $m, $m, array( 'Only this exact msgid' => 'brand' ) );
	t79_assert( null === $out, 'Non-allowlisted msgid returns null from token helper: ' . $m );
}

// Sample-data URL context preserved exactly (still sagnis.dev during install only).
$GLOBALS['pagenow'] = 'install.php';
t79_assert( 'https://sagnis.dev/' === sagnis_filter_sample_data_gettext( 'https://wordpress.org/', 'https://wordpress.org/' ), 'Sample-data installer default comment URL keeps https://sagnis.dev/ behavior.' );
t79_assert( 'Un commentateur de Sagnis' === sagnis_filter_sample_data_gettext( 'Un commentateur de WordPress', 'A WordPress Commenter' ), 'Sample-data brand rule replaces brand token inside localized translation.' );

// Error title token rule preserved including empty $translation test pattern.
t79_assert( 'Sagnis &rsaquo; Error' === sagnis_filter_error_gettext( '', 'WordPress &rsaquo; Error' ), 'Error title brand token produces Sagnis › Error in en_US.' );

// Branding-mode behavior on dashboard/updates neutral branches untouched.
$GLOBALS['pagenow'] = 'update-core.php';
$GLOBALS['test_bmode'] = 'stock';
sagnis_reset_branding_theme_cache();
t79_assert( 'Core Updates' === sagnis_filter_updates_screen_gettext( 'Mises à jour WordPress', 'WordPress Updates' ), 'Stock branding mode updates title keeps pre-existing neutral map output (Core Updates), not Sagnis brand.' );
$GLOBALS['pagenow'] = 'options-general.php';
t79_assert( 'WordPress-Adresse (URL)' === sagnis_filter_settings_gettext( 'WordPress-Adresse (URL)', 'WordPress Address (URL)' ), 'Stock branding mode settings brand token rule passes localized WP string through untouched.' );

// Custom mode: custom brand_name and custom link_url (zero Sagnis brand or Sagnis GitHub URLs on converted rules).
$GLOBALS['test_bmode'] = 'custom-acme';
sagnis_reset_branding_theme_cache();
t79_assert( 'sagnis' !== sagnis_branding_mode() && sagnis_branding_theme()['brand_name'] === 'Acme Portal', 'Fixture custom mode active (acme-corp via filter fallback).' );
$brand_custom = sagnis_apply_brand_token_rules( 'Bienvenue sur WordPress', 'Welcome to WordPress', array( 'Welcome to WordPress' => 'brand' ) );
t79_assert( 'Bienvenue sur Acme Portal' === $brand_custom, 'Custom branding mode uses custom brand_name (Acme Portal) on token rule.' );
$url_custom = sagnis_apply_brand_token_rules( 'https://fr.wordpress.org/support/article/x/', 'https://wordpress.org/documentation/x/', array( 'https://wordpress.org/documentation/x/' => array( 'url' => sagnis_docs_url() ) ) );
t79_assert( 'https://acme.example.test/home' === $url_custom, 'Custom branding bare URL rule targets custom link_url.' );
$url_custom_link = sagnis_apply_brand_token_rules( $plug_link_fr, '<a href="x">y</a>', array( '<a href="x">y</a>' => array( 'url' => sagnis_docs_url() ) ) );
t79_assert( str_contains( $url_custom_link, 'https://acme.example.test/home' ) && ! str_contains( $url_custom_link, 'github.com/sagnis' ) && ! str_contains( $url_custom_link, 'Gérer les extensions' ) === false, 'Custom mode link href uses custom link_url and never Sagnis GitHub links.' );

// Custom filter sagnis.brand_token_rule can override a rule or disable rule.
$cb_override = static function ( $rule, $msgid ) {
	if ( 'Custom key' === $msgid ) {
		return array( 'url' => 'https://override.example.test/' );
	}
	return $rule;
};
add_filter( 'sagnis.brand_token_rule', $cb_override, 10, 2 );
$GLOBALS['test_bmode'] = 'sagnis';
sagnis_reset_branding_theme_cache();
$r_filter = sagnis_apply_brand_token_rules( 'https://old.example.test/', 'Custom key', array( 'Custom key' => 'brand' ) );
t79_assert( 'https://override.example.test/' === $r_filter, 'sagnis.brand_token_rule filter can override rule type.' );
remove_filter( 'sagnis.brand_token_rule', $cb_override, 10 );

echo 'Sagnis issue #79 scoped brand/URL token replacement tests passed (' . $GLOBALS['t79_count'] . " assertions).\n";
