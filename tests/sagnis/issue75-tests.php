<?php
/**
 * Tests for two-domain Sagnis i18n ('sagnis' and 'sagnis-admin'), .mo loader, and .pot generator (#75).
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );

$fixtureBase = sys_get_temp_dir() . '/sagnis-t75-' . getmypid();
define( 'WP_LANG_DIR', $fixtureBase . '/wp-lang' );

$GLOBALS['wp_version']        = '7.2';
$GLOBALS['t75_count']         = 0;
$GLOBALS['test_locale']       = 'en_US';
$GLOBALS['pagenow']           = 'index.php';
$GLOBALS['load_domain_calls'] = array();

require_once ABSPATH . 'wp-includes/compat.php';
require_once ABSPATH . 'wp-includes/pomo/translations.php';
require_once ABSPATH . 'wp-includes/pomo/streams.php';
require_once ABSPATH . 'wp-includes/pomo/mo.php';

/**
 * Writes a valid .mo fixture file using core POMO MO exporter.
 */
function t75_write_mo( $path, $map ) {
	$mo = new MO();
	$mo->set_header( 'Content-Type', 'text/plain; charset=UTF-8' );
	$mo->set_header( 'Language', 'de_DE' );
	$mo->set_header( 'Plural-Forms', 'nplurals=2; plural=(n != 1);' );
	foreach ( $map as $k => $v ) {
		if ( '' === $k ) continue;
		$mo->add_entry( array( 'singular' => (string) $k, 'translations' => array( (string) $v ) ) );
	}
	return $mo->export_to_file( $path );
}

function t75_assert( $cond, $msg ) {
	if ( ! $cond ) {
		fwrite( STDERR, "issue75 assertion failed: {$msg}\n" );
		exit( 1 );
	}
	++$GLOBALS['t75_count'];
}

// Clean fixture directories before boot.
@mkdir( WP_LANG_DIR, 0777, true );
@mkdir( $fixtureBase . '/bundled', 0777, true );
register_shutdown_function( static function () use ( $fixtureBase ) {
	$rm = static function ( $dir ) use ( &$rm ) {
		if ( ! is_dir( $dir ) ) return;
		foreach ( scandir( $dir ) as $e ) {
			if ( '.' === $e || '..' === $e ) continue;
			$p = $dir . '/' . $e;
			is_dir( $p ) && ! is_link( $p ) ? $rm( $p ) : unlink( $p );
		}
		rmdir( $dir );
	};
	$rm( $fixtureBase );
} );

// Write binary .mo fixtures:
// - Outside sagnis-de_DE.mo in WP_LANG_DIR (override path precedence).
// - Admin sagnis-admin-de_DE.mo in bundled dir (filter-relocated path).
$outside_map = array(
	'' => "Plural-Forms: nplurals=2; plural=(n != 1);\nLanguage: de_DE\n",
	'Learn more about troubleshooting your site.' => 'Erfahren Sie mehr zur Fehlerbehebung Ihrer Website.',
	'A Sagnis Commenter' => 'Ein Sagnis-Kommentator',
	'Sagnis' => 'Sagnis-Übersetzt',
);
$admin_map = array(
	'' => "Plural-Forms: nplurals=2; plural=(n != 1);\nLanguage: de_DE\n",
	'Core updates are verified Ed25519-signed Sagnis builds from your selected channel, with native 1-click install and manual verified ZIP fallback.' => 'Core-Updates werden aus Ed25519-signierten Sagnis-Builds installiert.',
	'About Sagnis' => 'Über Sagnis',
	'Also outside-key test string' => 'Admin-domain-specific value',
);
$outside_key_same = 'Also outside-key test string';
$outside_map[ $outside_key_same ] = 'Outside-domain-specific value';
t75_write_mo( WP_LANG_DIR . '/sagnis-de_DE.mo', $outside_map );
t75_write_mo( $fixtureBase . '/bundled/sagnis-admin-de_DE.mo', $admin_map );
$GLOBALS['bundled_dir_for_filter'] = $fixtureBase . '/bundled/';

// WordPress stubs used by included modules (plugin.php supplies real hooks).
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $t, $d = null ) { return esc_html( $t ); }
function esc_html_e( $t, $d = null ) { echo esc_html( $t ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr__( $t, $d = null ) { return esc_attr( $t ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $s ) { return $s; }
function admin_url( $p = '' ) { return 'https://site.test/wp-admin/' . ltrim( (string) $p, '/' ); }
function home_url( $p = '/' ) { return 'https://site.test' . ( '/' === $p ? '/' : '/' . ltrim( (string) $p, '/' ) ); }
function content_url( $p = '' ) { return 'https://site.test/wp-content/' . ltrim( (string) $p, '/' ); }
function wp_parse_url( $u ) { return parse_url( (string) $u ); }
function get_option( $k, $d = false ) { return array_key_exists( $k, $GLOBALS['opts75'] ?? array() ) ? $GLOBALS['opts75'][ $k ] : $d; }
function get_bloginfo( $k = '' ) { return 'name' === $k ? 'Test Site' : ''; }
function get_locale() { return $GLOBALS['test_locale']; }
function is_admin() { return true; }
function is_rtl() { return false; }
function wp_get_wp_version() { return '7.2'; }
function wp_next_scheduled() { return false; }
function wp_clear_scheduled_hook() {}
function wp_enqueue_style() {}
function wp_enqueue_script() {}
function wp_add_inline_script() {}
function wp_localize_script() {}
function wp_register_style() {}
function current_user_can() { return true; }
function load_textdomain( $domain, $mofile ) {
	$GLOBALS['load_domain_calls'][] = array( $domain, $mofile );
	return true;
}
function __return_true_stub( $v ) { return $v; }

require ABSPATH . 'wp-includes/plugin.php';
// Minimal __() for non-gettext code paths that uses our test domain loader logic for Sagnis domains:
function __( $text, $domain = 'default' ) {
	if ( in_array( $domain, array( 'sagnis', 'sagnis-admin' ), true ) ) {
		return sagnis_i18n_t( $text, $domain );
	}
	return $text;
}

require ABSPATH . 'wp-includes/sagnis/brand.php';
sagnis_i18n_register_hooks();
foreach ( array( 'errors.php', 'sample-data.php', 'installer.php', 'identity.php' ) as $f ) {
	require_once ABSPATH . 'wp-includes/sagnis/' . $f;
}
require_once ABSPATH . 'wp-admin/sagnis/updates-ui.php';
require_once ABSPATH . 'wp-admin/sagnis/dashboard.php';
require_once ABSPATH . 'wp-admin/sagnis/about.php';

add_filter( 'sagnis.i18n_lang_dir', static function ( $dir ) {
	return $GLOBALS['bundled_dir_for_filter'];
}, 10, 1 );
sagnis_i18n_reset_cache();

// ---------------------------------------------------------------------------
// 1. Domain validation and .mo path resolution (override precedence + bundled).
// ---------------------------------------------------------------------------
t75_assert( array( 'sagnis', 'sagnis-admin' ) === sagnis_i18n_domains(), 'Exactly two Sagnis domains registered: sagnis and sagnis-admin.' );
t75_assert( 'sagnis' === sagnis_i18n_valid_domain( 'sagnis' ) && 'sagnis-admin' === sagnis_i18n_valid_domain( 'sagnis-admin' ) && 'sagnis' === sagnis_i18n_valid_domain( 'evil-domain' ), 'Domain validator accepts only the two domains.' );
t75_assert( WP_LANG_DIR . '/sagnis-de_DE.mo' === sagnis_i18n_mofile_path( 'sagnis', 'de_DE' ), 'WP_LANG_DIR override .mo path takes precedence when file exists.' );
t75_assert( $fixtureBase . '/bundled/sagnis-admin-de_DE.mo' === sagnis_i18n_mofile_path( 'sagnis-admin', 'de_DE' ), 'Admin .mo resolves from bundled/filter dir when no WP_LANG_DIR override exists.' );
t75_assert( str_ends_with( sagnis_i18n_mofile_path( 'sagnis-admin', '../../../etc/passwd' ), 'sagnis-admin-en_US.mo' ), 'Traversal locale string rejected and normalized to en_US filename.' );
t75_assert( is_object( sagnis_i18n_mo( 'sagnis', 'de_DE' ) ) && is_object( sagnis_i18n_mo( 'sagnis-admin', 'de_DE' ) ), 'Binary .mo fixtures import via core POMO MO class cleanly.' );

// ---------------------------------------------------------------------------
// 2. Non-recursive lookup, domain separation, English fallback.
// ---------------------------------------------------------------------------
$GLOBALS['test_locale'] = 'de_DE';
sagnis_i18n_reset_cache();
$spy_count = 0;
$spy = static function ( $t ) use ( &$spy_count ) { ++$spy_count; return $t; };
add_filter( 'gettext', $spy, 10, 1 );
$spy_count = 0;

t75_assert( 'Erfahren Sie mehr zur Fehlerbehebung Ihrer Website.' === sagnis_i18n_t( 'Learn more about troubleshooting your site.', 'sagnis' ), 'Outside lookup returns German translation from sagnis domain.' );
t75_assert( 0 === $spy_count, 'sagnis_i18n_t triggered ZERO gettext filter calls (non-recursive).' );

t75_assert( 'Outside-domain-specific value' === sagnis_i18n_t( $outside_key_same, 'sagnis' ) && 'Admin-domain-specific value' === sagnis_i18n_t( $outside_key_same, 'sagnis-admin' ), 'Same key resolves different strings per domain (namespace separation).' );
t75_assert( 'Core updates are verified Ed25519-signed Sagnis builds from your selected channel, with native 1-click install and manual verified ZIP fallback.' === sagnis_i18n_t( 'Core updates are verified Ed25519-signed Sagnis builds from your selected channel, with native 1-click install and manual verified ZIP fallback.', 'sagnis' ), 'Admin override string not in outside domain falls back to English input.' );
t75_assert( 'Non-existent key' === sagnis_i18n_t( 'Non-existent key', 'sagnis-admin' ), 'Missing catalog key falls back to msgid.' );

$GLOBALS['test_locale'] = 'fr_FR';
sagnis_i18n_reset_cache();
$spy_count = 0;
t75_assert( 'Learn more about troubleshooting your site.' === sagnis_i18n_t( 'Learn more about troubleshooting your site.', 'sagnis' ) && 0 === $spy_count, 'Locale without .mo catalog (fr_FR) falls back to English without recursion.' );
remove_filter( 'gettext', $spy, 10 );
$GLOBALS['test_locale'] = 'de_DE';
sagnis_i18n_reset_cache();

// ---------------------------------------------------------------------------
// 3. Module gettext overrides use Sagnis domain lookup without inner recursion.
// ---------------------------------------------------------------------------
$outer_count = 0;
$count_cb = static function ( $t ) use ( &$outer_count ) { ++$outer_count; return $t; };
add_filter( 'gettext', $count_cb, 999, 1 );

$GLOBALS['pagenow'] = 'update-core.php';
$out_upd = apply_filters( 'gettext', 'Sie haben die neueste WordPress-Version.', 'You have the latest version of WordPress.', 'default' );
// Map output for 'You have the latest version of WordPress.' is 'Core updates are verified Ed25519-signed Sagnis builds from your selected channel, with native 1-click install and manual verified ZIP fallback.' -> translated in admin map!
t75_assert( 'Core-Updates werden aus Ed25519-signierten Sagnis-Builds installiert.' === $out_upd, 'updates-ui Sagnis override returns admin-domain translated string in de_DE locale.' );
t75_assert( 1 === $outer_count, 'Single apply_filters(gettext) ran gettext callbacks exactly once (no nested recursion).' );

// Neutral stock branch not translated by Sagnis catalog:
$stock_filter = static fn( $m ) => 'stock';
add_filter( 'sagnis.branding_mode', $stock_filter, 999, 1 );
sagnis_reset_branding_theme_cache();
$out_stock = apply_filters( 'gettext', 'You have the latest version of WordPress.', 'You have the latest version of WordPress.', 'default' );
t75_assert( false !== strpos( $out_stock, 'Core updates' ) && 'Core-Updates werden aus Ed25519-signierten Sagnis-Builds installiert.' !== $out_stock, 'Stock mode neutral override is not replaced by Sagnis domain catalog.' );
remove_filter( 'sagnis.branding_mode', $stock_filter, 999 );
sagnis_reset_branding_theme_cache();

remove_filter( 'gettext', $count_cb, 999 );

// ---------------------------------------------------------------------------
// 4. Native textdomain hooks registered on init and load_textdomain_mofile mapping.
// ---------------------------------------------------------------------------
$GLOBALS['load_domain_calls'] = array();
$init_cbs = $wp_filter['init'] ?? null;
global $wp_filter;
// Trigger registered sagnis loader directly and via do_action('init'):
do_action( 'init' );
$domains_loaded = array_column( $GLOBALS['load_domain_calls'], 0 );
t75_assert( in_array( 'sagnis-admin', $domains_loaded, true ), 'sagnis_i18n_load_textdomains loaded sagnis-admin domain on init when .mo present.' );
// sagnis-de_DE.mo is in WP_LANG_DIR override dir — should also load via override path:
t75_assert( in_array( 'sagnis', $domains_loaded, true ), 'sagnis_i18n_load_textdomains loaded sagnis domain from WP_LANG_DIR override on init.' );
t75_assert( WP_LANG_DIR . '/sagnis-de_DE.mo' === apply_filters( 'load_textdomain_mofile', '/default/path.mo', 'sagnis' ), 'load_textdomain_mofile filter resolves sagnis domain to override .mo path.' );
t75_assert( '/untouched.mo' === apply_filters( 'load_textdomain_mofile', '/untouched.mo', 'default' ) && '/untouched.mo' === apply_filters( 'load_textdomain_mofile', '/untouched.mo', 'akismet' ), 'load_textdomain_mofile filter leaves default/plugin domains untouched.' );

// ---------------------------------------------------------------------------
// 5. Catalog override lists & .pot template separation and freshness.
// ---------------------------------------------------------------------------
$cat_out = sagnis_catalog_override_strings( 'sagnis' );
$cat_adm = sagnis_catalog_override_strings( 'sagnis-admin' );
t75_assert( 5 === count( $cat_out ) && 23 === count( $cat_adm ), 'Catalog override lists have expected measured counts (5 outside, 23 admin).' );
t75_assert( array() === array_intersect( $cat_out, $cat_adm ), 'Outside and admin override string lists are disjoint.' );

$repo = dirname( __DIR__, 2 );
// --check passes on committed .pot files:
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $repo . '/tools/i18n/make-pot.php' ) . ' --check 2>&1', $chk_out, $chk_code );
t75_assert( 0 === $chk_code, 'make-pot.php --check passes on committed .pot files: ' . implode( ' | ', $chk_out ) );

// Generate into temp dir and compare byte-identical (deterministic output):
$gen_dir = $fixtureBase . '/generated';
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $repo . '/tools/i18n/make-pot.php' ) . ' --dir=' . escapeshellarg( $gen_dir ) . ' 2>&1', $gen_out, $gen_code );
t75_assert( 0 === $gen_code, 'make-pot.php runs cleanly into temp dir.' );
t75_assert( file_get_contents( $repo . '/languages/sagnis.pot' ) === file_get_contents( $gen_dir . '/sagnis.pot' ), 'sagnis.pot generation is byte-deterministic.' );
t75_assert( file_get_contents( $repo . '/languages/sagnis-admin.pot' ) === file_get_contents( $gen_dir . '/sagnis-admin.pot' ), 'sagnis-admin.pot generation is byte-deterministic.' );

$pot_out = file_get_contents( $repo . '/languages/sagnis.pot' );
$pot_adm = file_get_contents( $repo . '/languages/sagnis-admin.pot' );
t75_assert( str_contains( $pot_out, 'X-Domain: sagnis\n' ) && str_contains( $pot_adm, 'X-Domain: sagnis-admin\n' ), 'Headers declare X-Domain for each respective domain.' );
t75_assert( str_contains( $pot_out, 'GPL-2.0' ) && str_contains( $pot_adm, 'GPL-2.0' ) && str_contains( $pot_out, 'Content-Type: text/plain; charset=UTF-8' ), 'POT headers carry GPL license and UTF-8 charset.' );

// Every override catalog string is present in its domain pot (escaped) and not in other domain pot.
foreach ( $cat_out as $m ) {
	$esc_m = addcslashes( $m, "\\\"" );
	t75_assert( str_contains( $pot_out, 'msgid "' . $esc_m . '"' ), 'Outside override msgid present in sagnis.pot: ' . substr( $m, 0, 40 ) );
}
foreach ( $cat_adm as $m ) {
	$esc_m = addcslashes( $m, "\\\"" );
	t75_assert( str_contains( $pot_adm, 'msgid "' . $esc_m . '"' ), 'Admin override msgid present in sagnis-admin.pot: ' . substr( $m, 0, 40 ) );
}
// Specific cross-contamination checks:
$admin_only = 'Core updates are verified Ed25519-signed Sagnis builds from your selected channel, with native 1-click install and manual verified ZIP fallback.';
t75_assert( str_contains( $pot_adm, $admin_only ) && ! str_contains( $pot_out, $admin_only ), 'Admin signed-update string in sagnis-admin.pot and absent from sagnis.pot.' );
t75_assert( ! str_contains( $pot_out, 'msgid "WordPress Updates"' ) && ! str_contains( $pot_adm, 'msgid "WordPress Updates"' ), 'Token-rule brand-only strings (#79) are not included as Sagnis override entries.' );

// Token check: i18n.php never calls __() / esc_html__() / translate() as global functions.
$code = '';
foreach ( token_get_all( file_get_contents( ABSPATH . 'wp-includes/sagnis/i18n.php' ) ) as $tok ) {
	if ( is_array( $tok ) && in_array( $tok[0], array( T_COMMENT, T_DOC_COMMENT ), true ) ) continue;
	$code .= is_array( $tok ) ? $tok[1] : $tok;
}
t75_assert( ! preg_match( '/(?<![>:$])\b(?:__|esc_html__|esc_attr__|translate)\s*\(/', $code ), 'i18n.php code never invokes WP translation functions (only POMO ->translate method).' );


// ---------------------------------------------------------------------------
// 6. Central domain registry, namespace slug validation, and extensibility.
// ---------------------------------------------------------------------------
$slug_cases = array(
	'sagnis'            => true,
	'sagnis-admin'      => true,
	'sagnis-branding'   => true,
	'sagnis-a1-b2'      => true,
	'default'           => false,
	'Sagnis'            => false,
	'sagnis.'           => false,
	'sagnis.admin'      => false,
	'@sagnis/'          => false,
	'sagnis_admin'      => false,
	'../sagnis'         => false,
	''                  => false,
);
foreach ( $slug_cases as $slug => $expect ) {
	t75_assert( $expect === sagnis_i18n_is_valid_domain_slug( $slug ), "Domain slug validator [{$slug}] expected " . ( $expect ? 'true' : 'false' ) );
}
t75_assert( false === sagnis_i18n_is_valid_domain_slug( null ) && false === sagnis_i18n_is_valid_domain_slug( array( 'sagnis' ) ), 'Non-string domain slugs rejected.' );

$core_reg = sagnis_i18n_core_registry();
t75_assert( array( 'sagnis', 'sagnis-admin' ) === array_keys( $core_reg ), 'Core registry keys match built-in domains.' );
foreach ( $core_reg as $d => $meta ) {
	t75_assert( isset( $meta['scope'] ) && is_string( $meta['scope'] ) && '' !== $meta['scope'] && isset( $meta['override_strings'] ) && is_array( $meta['override_strings'] ), "Registry entry {$d} has scope description and override_strings list." );
	t75_assert( sagnis_catalog_override_strings( $d ) === $meta['override_strings'], "sagnis_catalog_override_strings({$d}) reads directly from core registry." );
}

// Runtime filter can add a valid namespace domain and cannot inject invalid slugs:
$reg_filter = static function ( $domains ) {
	$domains[] = 'sagnis-future';
	$domains[] = '../../evil';
	$domains[] = 'sagnis.invalid';
	$domains[] = 'sagnis-admin'; // duplicate to test dedupe
	return $domains;
};
add_filter( 'sagnis.i18n_domains', $reg_filter, 10, 1 );
$runtime_domains = sagnis_i18n_domains();
t75_assert( in_array( 'sagnis-future', $runtime_domains, true ), 'sagnis.i18n_domains filter can register a new valid domain at runtime.' );
t75_assert( ! in_array( '../../evil', $runtime_domains, true ) && ! in_array( 'sagnis.invalid', $runtime_domains, true ), 'Invalid/traversal domains from filter rejected by namespace validator.' );
t75_assert( 1 === count( array_keys( $runtime_domains, 'sagnis-admin', true ) ), 'Duplicate domains from filter are deduplicated.' );
t75_assert( str_ends_with( sagnis_i18n_mofile_path( 'sagnis-future', 'de_DE' ), 'sagnis-future-de_DE.mo' ), '.mo filename resolution automatically works for filter-added registered domains.' );
t75_assert( 'sagnis-future' === sagnis_i18n_valid_domain( 'sagnis-future' ), 'sagnis_i18n_valid_domain accepts runtime-registered domain.' );
remove_filter( 'sagnis.i18n_domains', $reg_filter, 10 );
t75_assert( array( 'sagnis', 'sagnis-admin' ) === sagnis_i18n_domains(), 'Removing filter restores built-in domain list.' );
t75_assert( 'sagnis' === sagnis_i18n_valid_domain( 'sagnis-future' ), 'Unregistered domain slug falls back to sagnis.' );

// Prove .pot generator ignores runtime domain filters (uses unfiltered core registry):
$wrapper_file = $fixtureBase . '/pot-wrapper.php';
file_put_contents(
	$wrapper_file,
	"<?php\n"
	. "function apply_filters( \$tag, \$val ) { if ( \$tag === 'sagnis.i18n_domains' && is_array( \$val ) ) { \$val[] = 'sagnis-filter-added'; } return \$val; }\n"
	. "function add_filter() { return true; }\n"
	. "function add_action() { return true; }\n"
	. "require " . var_export( $repo . '/tools/i18n/make-pot.php', true ) . ";\n"
);
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $wrapper_file ) . ' --dir=' . escapeshellarg( $fixtureBase . '/filtered-pot' ) . ' 2>&1', $w_out, $w_code );
t75_assert( 0 === $w_code, 'make-pot.php runs cleanly even when runtime filter overrides sagnis.i18n_domains.' );
t75_assert( ! file_exists( $fixtureBase . '/filtered-pot/sagnis-filter-added.pot' ), '.pot generator ignores filter-added runtime domains (uses unfiltered core registry).' );
t75_assert( file_get_contents( $repo . '/languages/sagnis.pot' ) === file_get_contents( $fixtureBase . '/filtered-pot/sagnis.pot' ), 'Core sagnis.pot identical with or without runtime domain filter.' );

// Cross-domain uniqueness: no duplicate (context, msgid) entries across Sagnis .pot files; no orphan .pot files.
$parse_pot_entries = static function ( $pot_text ) {
	$entries = array();
	$ctx = '';
	$in_header = true;
	foreach ( explode( "\n", $pot_text ) as $line ) {
		$line = trim( $line );
		if ( str_starts_with( $line, 'msgctxt ' ) ) {
			$ctx = json_decode( substr( $line, 8 ), true );
		} elseif ( str_starts_with( $line, 'msgid ' ) ) {
			$mid = json_decode( substr( $line, 6 ), true );
			if ( '' === $mid ) {
				$in_header = true;
				continue;
			}
			$in_header = false;
			$entries[] = $ctx . "\4" . $mid;
			$ctx = '';
		}
	}
	return $entries;
};
$e_out = $parse_pot_entries( $pot_out );
$e_adm = $parse_pot_entries( $pot_adm );
t75_assert( count( $e_out ) >= 6 && count( $e_adm ) >= 26 && count( array_unique( array_merge( $e_out, $e_adm ) ) ) === count( $e_out ) + count( $e_adm ), 'No duplicate msgids across sagnis.pot and sagnis-admin.pot.' );

$orphans = array();
foreach ( glob( $repo . '/languages/sagnis*.pot' ) ?: array() as $pf ) {
	$bn = basename( $pf, '.pot' );
	if ( ! in_array( $bn, array_keys( sagnis_i18n_core_registry() ), true ) ) $orphans[] = $bn;
}
t75_assert( array() === $orphans, 'No orphaned .pot files for unregistered domains in languages/.' );

echo 'Sagnis issue #75 two-domain i18n and .pot tests passed (' . $GLOBALS['t75_count'] . " assertions).\n";
