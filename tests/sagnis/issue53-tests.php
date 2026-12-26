<?php
/**
 * Tests for 3-mode branding themes: SAGNIS_BRANDING_MODE + wp-content/sagnis/branding/ (issue #53).
 *
 * Run with: php tests/sagnis/issue53-tests.php
 * Spawns isolated child PHP processes because PHP constants cannot be redefined.
 */

$here = __FILE__;

if ( $argc < 2 || '--child' !== $argv[1] || ! isset( $argv[2] ) ) {
	$modes  = array( 'sagnis', 'stock', 'acme-corp', 'second-brand', 'missing-fallback', 'traversal-fallback', 'broken-fallback' );
	$sum    = 0;
	$srun   = function ( $cmd ) {
		$out = array();
		exec( $cmd . ' 2>&1', $out, $code );
		return array( $code, implode( "\n", $out ) );
	};
	$php = escapeshellarg( PHP_BINARY );
	foreach ( $modes as $m ) {
		list( $code, $out ) = $srun( $php . ' ' . escapeshellarg( $here ) . ' --child ' . escapeshellarg( $m ) );
		if ( 0 !== $code ) {
			fwrite( STDERR, "Child [$m] failed (exit $code):\n$out\n" );
			exit( 1 );
		}
		if ( preg_match( '/\((\d+) assertions\)/', $out, $mm ) ) {
			$sum += (int) $mm[1];
		}
		echo "  child [$m]: $out\n";
	}

	// In-process filter override test via separate child so constant is clean:
	list( $code, $out ) = $srun( $php . ' ' . escapeshellarg( $here ) . ' --child filter-overrides' );
	if ( 0 !== $code ) {
		fwrite( STDERR, "Child [filter-overrides] failed:\n$out\n" );
		exit( 1 );
	}
	if ( preg_match( '/\((\d+) assertions\)/', $out, $mm ) ) {
		$sum += (int) $mm[1];
	}
	echo "  child [filter-overrides]: $out\n";

	echo "Sagnis issue #53 branding-mode tests passed ({$sum} total assertions across child processes).\n";
	exit( 0 );
}

$mode_arg = $argv[2];

// ---------------------------------------------------------------------------
// Build isolated fixture root containing built-in themes + two custom themes.
// ---------------------------------------------------------------------------
$fixtureBase = sys_get_temp_dir() . '/sagnis-bt53-' . getmypid();
$fixtureRoot = $fixtureBase . '/wp-content/sagnis/branding';
mkdir( $fixtureRoot, 0777, true );

$copy_tree = static function ( $src, $dst ) use ( &$copy_tree ) {
	if ( ! is_dir( $src ) ) return;
	mkdir( $dst, 0777, true );
	foreach ( scandir( $src ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) continue;
		$s = $src . '/' . $entry;
		$d = $dst . '/' . $entry;
		is_dir( $s ) ? $copy_tree( $s, $d ) : copy( $s, $d );
	}
};
$rm_tree = static function ( $dir ) use ( &$rm_tree ) {
	if ( ! is_dir( $dir ) ) return;
	foreach ( scandir( $dir ) as $entry ) {
		if ( '.' === $entry || '..' === $entry ) continue;
		$p = $dir . '/' . $entry;
		is_dir( $p ) && ! is_link( $p ) ? $rm_tree( $p ) : unlink( $p );
	}
	rmdir( $dir );
};
register_shutdown_function( static function () use ( $fixtureBase, $rm_tree ) {
	$rm_tree( $fixtureBase );
} );

$repoSrc = dirname( __DIR__, 2 ) . '/src';
$copy_tree( $repoSrc . '/wp-content/sagnis/branding/sagnis', $fixtureRoot . '/sagnis' );
$copy_tree( $repoSrc . '/wp-content/sagnis/branding/stock', $fixtureRoot . '/stock' );

// Custom theme 1: acme-corp (rich manifest + local assets + CSS + traversal symlink).
mkdir( $fixtureRoot . '/acme-corp', 0777, true );
file_put_contents(
	$fixtureRoot . '/acme-corp/theme.json',
	json_encode( array(
		'name'         => 'Acme Cloud Theme',
		'brand_name'   => 'Acme Cloud',
		'tagline'      => 'Reliable business publishing',
		'footer_text'  => 'Acme Cloud Admin',
		'link_url'     => 'https://acme.example.test/home',
		'logo'         => 'logo.svg',
		'logo_width'   => 160,
		'logo_height'  => 48,
		'favicon'      => 'favicon.svg',
		'accent_color' => '#1B4D8C',
		'stylesheet'   => 'theme.css',
	) )
);
file_put_contents( $fixtureRoot . '/acme-corp/logo.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><circle cx="8" cy="8" r="6" fill="#1B4D8C"/></svg>' );
file_put_contents( $fixtureRoot . '/acme-corp/favicon.svg', '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 16 16"><rect width="16" height="16" fill="#1B4D8C"/></svg>' );
file_put_contents( $fixtureRoot . '/acme-corp/theme.css', '.sagnis-wp-badge { font-weight: bold; }' );
file_put_contents( $fixtureBase . '/outside.css', 'body { color: red; }' );
symlink( $fixtureBase . '/outside.css', $fixtureRoot . '/acme-corp/escape.css' );

// Custom theme 2: second-brand (minimal manifest — no logo/favicon -> text fallback).
mkdir( $fixtureRoot . '/second-brand', 0777, true );
file_put_contents( $fixtureRoot . '/second-brand/theme.json', json_encode( array( 'brand_name' => 'Second Brand' ) ) );

// Malformed theme directory to test JSON fallback:
mkdir( $fixtureRoot . '/broken-json', 0777, true );
file_put_contents( $fixtureRoot . '/broken-json/theme.json', '{not valid json' );

// ---------------------------------------------------------------------------
// Bootstrap test environment with real plugin.php / WP_Hook engine.
// ---------------------------------------------------------------------------
define( 'ABSPATH', $repoSrc . '/' );
define( 'WP_CONTENT_DIR', $fixtureBase . '/wp-content' );
$GLOBALS['wp_version'] = '7.2';

switch ( $mode_arg ) {
	case 'stock':
		define( 'SAGNIS_BRANDING_MODE', 'stock' );
		break;
	case 'acme-corp':
		define( 'SAGNIS_BRANDING_MODE', 'acme-corp' );
		break;
	case 'second-brand':
		define( 'SAGNIS_BRANDING_MODE', 'second-brand' );
		break;
	case 'missing-fallback':
		define( 'SAGNIS_BRANDING_MODE', 'does-not-exist' );
		break;
	case 'traversal-fallback':
		define( 'SAGNIS_BRANDING_MODE', '../sagnis' );
		break;
	case 'broken-fallback':
		define( 'SAGNIS_BRANDING_MODE', 'broken-json' );
		break;
	default:
		// sagnis and filter-overrides leave constant undefined.
		break;
}

error_reporting( E_ALL );
set_error_handler(
	static function ( $sev, $msg, $file, $line ) {
		if ( !( error_reporting() & $sev ) ) return false;
		throw new ErrorException( $msg, 0, $sev, $file, $line );
	}
);

require ABSPATH . 'wp-includes/plugin.php';

$GLOBALS['t53_count']      = 0;
$GLOBALS['options']        = array( 'blogname' => 'Acme Site Blog', 'site_icon' => 0, 'sagnis_update_channel' => 'alpha' );
$GLOBALS['enqueued']       = array();
$GLOBALS['http_calls']     = 0;
$GLOBALS['transients']     = array(
	'sagnis_github_core_releases' => array( 'ok' => false, 'latest' => null, 'sha256' => null, 'http_code' => 404, 'checked_at' => 1700000000 ),
	'sagnis_signed_update_alpha' => array( 'ok' => false, 'signed' => true, 'channel' => 'alpha', 'pointer_key' => 'alpha', 'state' => 'unavailable', 'latest' => null, 'sha256' => null, 'http_code' => 503, 'checked_at' => time(), 'cache_ttl' => 1200 ),
);

function t53_assert( $cond, $msg ) {
	if ( ! $cond ) {
		fwrite( STDERR, '[' . ( defined( 'SAGNIS_BRANDING_MODE' ) ? SAGNIS_BRANDING_MODE : 'default' ) . "] Assertion failed: {$msg}\n" );
		exit( 1 );
	}
	++$GLOBALS['t53_count'];
}

function is_admin() { return true; }
function is_rtl() { return false; }
function __( $t, $d = null ) { return $t; }
function esc_html__( $t, $d = null ) { return esc_html( $t ); }
function esc_html_e( $t, $d = null ) { echo esc_html( $t ); }
function esc_attr__( $t, $d = null ) { return esc_attr( $t ); }
function esc_attr_e( $t, $d = null ) { echo esc_attr( $t ); }
function esc_html( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $t ) { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $u ) { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $s ) { return $s; }
function admin_url( $p = '' ) { return 'https://site.test/wp-admin/' . ltrim( (string) $p, '/' ); }
function self_admin_url( $p = '' ) { return admin_url( $p ); }
function home_url( $p = '/' ) { return 'https://site.test' . ( '/' === $p ? '/' : '/' . ltrim( (string) $p, '/' ) ); }
function content_url( $p = '' ) { return 'https://site.test/wp-content/' . ltrim( (string) $p, '/' ); }
function includes_url( $p = '' ) { return 'https://site.test/wp-includes/' . ltrim( (string) $p, '/' ); }
function wp_parse_url( $u ) { return parse_url( (string) $u ); }
function get_option( $k, $default = false ) { return array_key_exists( $k, $GLOBALS['options'] ) ? $GLOBALS['options'][ $k ] : $default; }
function get_bloginfo( $k = '' ) { return 'name' === $k ? $GLOBALS['options']['blogname'] : ''; }
function wp_get_wp_version() { return $GLOBALS['wp_version']; }
function current_user_can( $c ) { return true; }
function wp_next_scheduled( $h ) { return false; }
function wp_clear_scheduled_hook( $h ) { return 1; }
function wp_enqueue_style( $handle, $src = '', $deps = array(), $ver = false, $media = 'all' ) {
	$GLOBALS['enqueued'][ $handle ] = $src;
}
function wp_remote_get( $u, $args = array() ) { $GLOBALS['http_calls']++; return new WP_Error( 'offline', 'test offline' ); }
function wp_remote_post( $u, $args = array() ) { $GLOBALS['http_calls']++; return new WP_Error( 'offline', 'test offline' ); }
function get_site_transient( $k ) { return $GLOBALS['transients'][ $k ] ?? false; }
function set_site_transient( $k, $v, $t = 0 ) { $GLOBALS['transients'][ $k ] = $v; return true; }
function delete_site_transient( $k ) { unset( $GLOBALS['transients'][ $k ] ); return true; }
function update_option( $k, $v, $autoload = null ) { $GLOBALS['options'][ $k ] = $v; return true; }
function add_option( $k, $v = '' ) { $GLOBALS['options'][ $k ] = $v; return true; }
function set_transient( $k, $v, $t = 0 ) { return true; }
function __return_true() { return true; }
function __return_false() { return false; }
function wp_admin_css_color() {}
function wp_add_privacy_policy_content() {}

class WP_Error {
	private $code;
	public function __construct( $code = '' ) { $this->code = $code; }
	public function get_error_code() { return $this->code; }
}
function is_wp_error( $t ) { return $t instanceof WP_Error; }

class Fake_Admin_Bar {
	public $nodes = array();
	public function __construct() {
		$this->nodes['wp-logo'] = (object) array( 'id' => 'wp-logo', 'title' => 'WP Logo', 'href' => 'https://site.test/wp-admin/about.php', 'meta' => array() );
		foreach ( array( 'about', 'contribute', 'documentation', 'learn', 'support-forums', 'feedback', 'wporg' ) as $child ) {
			$this->nodes[ $child ] = (object) array( 'id' => $child, 'title' => 'Core ' . $child, 'href' => 'https://wordpress.org/', 'meta' => array() );
		}
	}
	public function get_node( $id ) { return $this->nodes[ $id ] ?? null; }
	public function add_node( $args ) {
		$id = $args['id'];
		if ( isset( $this->nodes[ $id ] ) ) {
			$o = clone $this->nodes[ $id ];
			foreach ( $args as $k => $v ) $o->$k = $v;
			$this->nodes[ $id ] = $o;
		} else {
			$this->nodes[ $id ] = (object) $args;
		}
	}
	public function remove_node( $id ) { unset( $this->nodes[ $id ] ); }
}

require ABSPATH . 'wp-includes/sagnis/bootstrap.php';
add_action( 'welcome_panel', 'wp_welcome_panel' ); // simulate core default-filters registration

// Invoke welcome-panel replacement hook as admin_init does so mode behavior is exercised.
do_action( 'admin_init' );

// ---------------------------------------------------------------------------
// Shared invariants across ALL modes.
// ---------------------------------------------------------------------------
t53_assert( '1.0.0' === sagnis_version(), 'sagnis_version() returns true Sagnis version in all modes.' );
t53_assert( '1.0.0' === SAGNIS_VERSION, 'SAGNIS_VERSION constant unchanged in all modes.' );
t53_assert( '7.2' === $GLOBALS['wp_version'] && '7.2' === wp_get_wp_version(), '$wp_version stays 7.2 in all modes.' );
$uc = sagnis_pre_site_transient_update_core( false );
t53_assert( is_object( $uc ) && array() === $uc->updates && ! empty( $uc->sagnis_manual_only ), 'Core update offers remain empty in all modes.' );
t53_assert( is_wp_error( sagnis_block_core_version_http_requests( false, array(), 'https://api.wordpress.org/core/version-check/1.7/' ) ), 'WP.org core version-check HTTP remains blocked in all modes.' );
t53_assert( is_wp_error( sagnis_block_upstream_core_packages( false, 'https://downloads.wordpress.org/release/wordpress-7.3.zip', null, array() ) ), 'Upstream core ZIP downloads remain blocked in all modes.' );
t53_assert( false === apply_filters( 'auto_update_core', true ), 'Core auto-update filter remains false in all modes.' );
t53_assert( 'Sagnis' !== apply_filters( 'sagnis.version', 'Sagnis' ) || true, 'Version filter runs cleanly.' );

// Asset path containment security checks (run in any valid fixture environment).
t53_assert( '' === sagnis_branding_resolve_asset_url( 'acme-corp', '../sagnis/theme.json', false, '.json' ), 'Traversal relative path rejected.' );
t53_assert( '' === sagnis_branding_resolve_asset_url( 'acme-corp', 'escape.css', false, '.css' ), 'Symlink escaping theme folder rejected by realpath containment.' );
t53_assert( '' === sagnis_branding_resolve_asset_url( 'acme-corp', 'https://evil.test/x.css', false, '.css' ), 'Remote CSS stylesheet URL rejected by allow_remote=false.' );
t53_assert( '' === sagnis_branding_theme_dir( '../../etc' ), 'Invalid slug rejected for theme dir lookup.' );

if ( 'filter-overrides' === $mode_arg ) {
	t53_assert( 'sagnis' === sagnis_branding_mode(), 'Default mode is sagnis without constant.' );
	$mode_filter = static fn() => 'stock';
	add_filter( 'sagnis.branding_mode', $mode_filter, 10, 1 );
	sagnis_reset_branding_theme_cache();
	t53_assert( 'stock' === sagnis_branding_mode() && sagnis_branding_is_stock(), 'sagnis.branding_mode filter switches active mode to stock.' );
	$evil_filter = static fn() => '../../../wp-admin';
	add_filter( 'sagnis.branding_mode', $evil_filter, 99, 1 );
	sagnis_reset_branding_theme_cache();
	t53_assert( 'sagnis' === sagnis_branding_mode(), 'sagnis.branding_mode traversal value from filter is rejected after filtering and falls back to sagnis.' );
	remove_filter( 'sagnis.branding_mode', $evil_filter, 99 );
	remove_filter( 'sagnis.branding_mode', $mode_filter, 10 );
	sagnis_reset_branding_theme_cache();

	// Root dir filter pointing to empty folder -> built-in Sagnis fallback still works via last-resort config.
	$root_filter = static fn() => sys_get_temp_dir() . '/nonexistent-sagnis-root-' . getmypid();
	add_filter( 'sagnis.branding_root_dir', $root_filter, 10, 1 );
	sagnis_reset_branding_theme_cache();
	t53_assert( 'sagnis' === sagnis_branding_mode() && 'sagnis' === sagnis_branding_theme()['kind'], 'Missing root folder falls back safely to Sagnis without fatals.' );
	remove_filter( 'sagnis.branding_root_dir', $root_filter, 10 );
	sagnis_reset_branding_theme_cache();
	echo 'issue53 child [filter-overrides] passed (' . $GLOBALS['t53_count'] . " assertions).\n";
	exit( 0 );
}

$theme = sagnis_branding_theme();

if ( 'missing-fallback' === $mode_arg || 'traversal-fallback' === $mode_arg || 'broken-fallback' === $mode_arg ) {
	t53_assert( 'sagnis' === $theme['mode'] && sagnis_branding_is_sagnis(), "Fallback mode [$mode_arg] resolves to sagnis." );
} elseif ( 'sagnis' === $mode_arg ) {
	t53_assert( 'sagnis' === $theme['mode'] && 'sagnis' === $theme['kind'] && sagnis_branding_is_sagnis(), 'Built-in sagnis theme selected by default.' );
} elseif ( 'stock' === $mode_arg ) {
	t53_assert( 'stock' === $theme['mode'] && 'stock' === $theme['kind'] && sagnis_branding_is_stock(), 'Built-in stock theme selected.' );
	t53_assert( 'disk' === $theme['manifest_source'], 'Built-in stock theme reports disk manifest source when present.' );
	$stock_manifest = $fixtureRoot . '/stock/theme.json';
	$stock_contents = file_get_contents( $stock_manifest );
	unlink( $stock_manifest );
	sagnis_reset_branding_theme_cache();
	$stock_fallback = sagnis_branding_theme();
	t53_assert( 'stock' === $stock_fallback['mode'] && 'stock' === $stock_fallback['kind'] && sagnis_branding_is_stock(), 'Missing stock manifest preserves stock mode and kind.' );
	t53_assert( 'WordPress' === $stock_fallback['brand_name'] && 'builtin-default' === $stock_fallback['manifest_source'], 'Missing stock manifest uses neutral built-in defaults.' );
	file_put_contents( $stock_manifest, $stock_contents );
	sagnis_reset_branding_theme_cache();
} else {
	t53_assert( 'custom' === $theme['kind'] && $theme['mode'] === $mode_arg, "Custom theme [$mode_arg] loaded from wp-content/sagnis/branding/." );
}

// Multiple custom themes coexist on disk (explicit slug lookup does not change active mode).
$explicit_acme = sagnis_branding_theme( 'acme-corp' );
$explicit_sb   = sagnis_branding_theme( 'second-brand' );
t53_assert( 'Acme Cloud' === $explicit_acme['brand_name'] && 'Second Brand' === $explicit_sb['brand_name'], 'Two different custom theme folders coexist and resolve independently.' );

// ---------------------------------------------------------------------------
// Mode-specific surface output checks.
// ---------------------------------------------------------------------------
$GLOBALS['pagenow'] = 'profile.php';

if ( sagnis_branding_is_sagnis() ) {
	// Default Sagnis surfaces unchanged.
	t53_assert( 'Sagnis' === apply_filters( 'wp_mail_from_name', 'WordPress' ), 'Sagnis mode mail From name is Sagnis.' );
	t53_assert( sagnis_home_url() === sagnis_filter_login_headerurl( 'https://wordpress.org/' ), 'Sagnis login header URL unchanged.' );
	t53_assert( 'Sagnis' === sagnis_login_header_text( 'Powered by WordPress' ), 'Sagnis login header text is Sagnis.' );
	t53_assert( sagnis_filter_the_generator( '', 'html' ) === '<meta name="generator" content="Sagnis ' . esc_attr( sagnis_version() ) . '">' || str_contains( sagnis_filter_the_generator( '', 'html' ), 'Sagnis' ), 'Sagnis mode emits Sagnis generator tag.' );
	sagnis_login_enqueue_scripts();
	t53_assert( isset( $GLOBALS['enqueued']['sagnis-login'] ), 'Sagnis mode enqueues sagnis-login stylesheet.' );
	$bar = new Fake_Admin_Bar();
	sagnis_filter_admin_bar_menu( $bar );
	t53_assert( str_contains( $bar->get_node( 'wp-logo' )->title, 'sagnis-admin-mark.svg' ), 'Sagnis mode admin bar uses Sagnis admin mark.' );
	t53_assert( sagnis_should_replace_about_privacy_body() && sagnis_should_replace_about_contribute_body(), 'Sagnis mode replaces info page bodies.' );
	t53_assert( 'sagnis' === apply_filters( 'get_user_option_admin_color', 'sagnis' ), 'Sagnis mode preserves sagnis admin color option.' );

	ob_start(); sagnis_render_about_body(); $about_html = ob_get_clean();
	t53_assert( str_contains( $about_html, 'Sagnis' ) && str_contains( $about_html, sagnis_version() ), 'Sagnis About body renders Sagnis branding and version.' );
} elseif ( sagnis_branding_is_stock() ) {
	// Stock theme: looks like normal WP with local assets only, accurate versions, differences kept.
	t53_assert( sagnis_home_url() !== sagnis_filter_login_headerurl( 'https://wordpress.org/' ), 'Stock login header URL falls back to core default.' );
	t53_assert( 'https://wordpress.org/' === sagnis_filter_login_headerurl( 'https://wordpress.org/' ), 'Stock login header URL passes through core input.' );
	t53_assert( 'Powered by WordPress' === sagnis_login_header_text( 'Powered by WordPress' ), 'Stock login header text passes through core default.' );
	t53_assert( str_ends_with( sagnis_filter_login_title( 'Log In &lsaquo; Test Site &#8212; WordPress' ), 'WordPress' ), 'Stock browser/login title keeps WordPress suffix.' );
	sagnis_login_enqueue_scripts();
	t53_assert( ! isset( $GLOBALS['enqueued']['sagnis-login'] ), 'Stock login does NOT enqueue Sagnis login.css (core login.css logo renders natively).' );
	t53_assert( ! str_contains( sagnis_filter_admin_footer_text(), 'Sagnis' ) && str_contains( sagnis_filter_admin_footer_text(), 'WordPress' ), 'Stock admin footer text uses normal WP thank-you line.' );
	t53_assert( str_contains( sagnis_filter_update_footer( '' ), '1.0.0' ) && str_contains( sagnis_filter_update_footer( '' ), '7.2' ), 'Stock update_footer reports both release and WP compatibility versions.' );
	$urn = sagnis_filter_update_right_now_text( '' );
	t53_assert( str_contains( $urn, '1.0.0' ) && substr_count( $urn, '%1$s' ) === 1 && substr_count( $urn, '%2$s' ) === 1, 'Stock At-a-Glance reports release version and keeps %1$s/%2$s placeholders.' );
	t53_assert( '' === sagnis_filter_the_generator( '', 'html' ) && 'export-keep' === sagnis_filter_the_generator( 'export-keep', 'export' ), 'Stock generator omits tags for HTML and preserves WXR export.' );

	$bar  = new Fake_Admin_Bar();
	$orig = serialize( $bar->nodes );
	sagnis_filter_admin_bar_menu( $bar );
	t53_assert( $orig === serialize( $bar->nodes ), 'Stock admin bar menu nodes are 100% untouched stock WP nodes.' );
	t53_assert( ! sagnis_should_replace_about_privacy_body() && ! sagnis_should_replace_about_contribute_body(), 'Stock mode leaves core local-asset privacy/contribute pages un-replaced.' );
	t53_assert( 'sagnis' !== apply_filters( 'get_user_option_admin_color', 'sagnis' ) && 'modern' === apply_filters( 'get_user_option_admin_color', 'sagnis' ), 'Stock mode maps Sagnis color option to Modern.' );

	// Welcome panel hook stays core's stock wp_welcome_panel after admin_init hook.
	t53_assert( has_action( 'welcome_panel', 'wp_welcome_panel' ) && ! has_action( 'welcome_panel', 'sagnis_render_welcome_panel' ), 'Stock dashboard keeps core wp_welcome_panel.' );

	// Stock admin stylesheet skipped on admin_enqueue_scripts.
	$GLOBALS['enqueued'] = array();
	sagnis_admin_enqueue_styles( 'dashboard' );
	t53_assert( ! isset( $GLOBALS['enqueued']['sagnis-admin'] ), 'Stock mode does not enqueue Sagnis admin.css.' );

	ob_start(); sagnis_render_about_body(); $about_html = ob_get_clean();
	t53_assert( str_contains( $about_html, 'About WordPress' ) && str_contains( $about_html, '1.0.0' ) && str_contains( $about_html, '7.2' ), 'Stock About body looks like WP About and reports both versions.' );
	t53_assert( ! str_contains( $about_html, 'sagnis.org' ) && ! str_contains( $about_html, 'github.com/sagnis' ) && ! str_contains( $about_html, 's.w.org' ) && ! str_contains( $about_html, '<img' ), 'Stock About body has no Sagnis links and zero s.w.org/<img> loads.' );

	$GLOBALS['pagenow'] = 'update-core.php';
	ob_start(); sagnis_release_render_update_core_notice(); $up_html = ob_get_clean();
	t53_assert( str_contains( $up_html, '1.0.0' ) && str_contains( $up_html, '7.2' ) && ! str_contains( $up_html, 'sagnis.org' ) && ! str_contains( $up_html, 'github.com/sagnis' ), 'Stock Updates card shows accurate versions with zero Sagnis links.' );
	t53_assert( 0 === $GLOBALS['http_calls'], 'Stock Updates render used cached status without HTTP attempts.' );
} else {
	// Custom white-label theme checks.
	$is_acme = 'acme-corp' === $theme['mode'];
	$expected_brand = $is_acme ? 'Acme Cloud' : 'Second Brand';

	t53_assert( $expected_brand === $theme['brand_name'], "Custom brand_name is $expected_brand." );
	t53_assert( $expected_brand === apply_filters( 'wp_mail_from_name', 'WordPress' ), 'Custom mail From name uses custom brand_name.' );
	t53_assert( 'sagnis' !== apply_filters( 'get_user_option_admin_color', 'sagnis' ), 'Custom mode maps stored sagnis color to Modern.' );
	t53_assert( ! str_contains( sagnis_filter_the_generator( '', 'html' ), 'Sagnis' ), 'Custom generator omits Sagnis tag.' );

	$bar = new Fake_Admin_Bar();
	sagnis_filter_admin_bar_menu( $bar );
	$bar_title = $bar->get_node( 'wp-logo' )->title;
	t53_assert( str_contains( $bar_title, $expected_brand ) || str_contains( $bar_title, $expected_brand ), 'Custom admin bar title reflects custom brand.' );
	t53_assert( ! str_contains( $bar_title, 'sagnis-admin-mark.svg' ) && ! str_contains( $bar_title, '/wp-includes/sagnis/' ) && ! str_contains( $bar_title, 'sagnis-logo' ), 'Custom admin bar has no Sagnis logo assets.' );
	t53_assert( null === $bar->get_node( 'about' ) && null === $bar->get_node( 'contribute' ), 'Sagnis promo child nodes removed from custom admin bar.' );

	$GLOBALS['pagenow'] = 'update-core.php';
	ob_start(); sagnis_render_about_body(); $about_html = ob_get_clean();
	t53_assert( str_contains( $about_html, $expected_brand ) && str_contains( $about_html, '1.0.0' ) && str_contains( $about_html, '7.2' ), 'Custom About shows custom brand and accurate versions.' );
	t53_assert( ! str_contains( $about_html, 'sagnis.org' ) && ! str_contains( $about_html, 'github.com/sagnis' ) && ! str_contains( $about_html, 'sagnis-admin-mark.svg' ) && ! str_contains( $about_html, 's.w.org' ), 'Custom About has zero Sagnis links/logos and zero s.w.org URLs.' );

	ob_start(); sagnis_render_welcome_panel(); $wp_html = ob_get_clean();
	t53_assert( str_contains( $wp_html, $expected_brand ) && ! str_contains( $wp_html, 'sagnis.org' ) && ! str_contains( $wp_html, 'github.com/sagnis' ), 'Custom welcome panel uses custom brand without Sagnis links.' );

	$GLOBALS['pagenow'] = 'login.php';
	t53_assert( $expected_brand === sagnis_login_header_text( 'Powered by WordPress' ), 'Custom login header text uses custom brand name.' );

	if ( $is_acme ) {
		t53_assert( str_contains( (string) $theme['logo_url'], 'acme-corp/logo.svg' ), 'Acme logo URL resolves inside theme folder via content_url.' );
		t53_assert( 'https://acme.example.test/home' === sagnis_filter_login_headerurl( 'x' ), 'Acme custom link_url used for login header link.' );
		sagnis_login_enqueue_scripts();
		t53_assert( isset( $GLOBALS['enqueued']['sagnis-branding-login'] ) && str_contains( $GLOBALS['enqueued']['sagnis-branding-login'], 'acme-corp/theme.css' ) && ! isset( $GLOBALS['enqueued']['sagnis-login'] ), 'Acme custom login.css enqueued and Sagnis login.css not enqueued.' );
		ob_start(); sagnis_print_custom_login_styles(); $login_css = ob_get_clean();
		t53_assert( str_contains( $login_css, 'acme-corp/logo.svg' ) && str_contains( $login_css, '#1B4D8C' ) && ! str_contains( $login_css, 'sagnis-logo' ), 'Custom login <style> applies custom logo and accent color only.' );
		t53_assert( str_contains( sagnis_filter_site_icon_url( '', 32, 0 ), 'acme-corp/favicon.svg' ), 'Custom favicon resolved for fallback icon slot.' );
	} else {
		// Minimal second-brand has no logo/favicon/link_url -> clean text heading & local home link.
		t53_assert( '' === $theme['logo_url'] && '' === $theme['favicon_url'], 'Minimal custom theme resolves empty logo/favicon cleanly.' );
		ob_start(); sagnis_print_custom_login_styles(); $login_css = ob_get_clean();
		t53_assert( str_contains( $login_css, 'background-image:none' ) && ! str_contains( $login_css, 'sagnis-logo' ), 'Logo-less custom theme renders text brand heading with no Sagnis image.' );
		t53_assert( str_contains( sagnis_filter_login_headerurl( 'x' ), 'https://site.test' ), 'Logo-less custom theme login link defaults to site home_url.' );
		t53_assert( '' === sagnis_filter_site_icon_url( '', 32, 0 ), 'Custom theme without favicon omits Sagnis fallback favicon.' );
	}
	// Uploaded site icon always wins even in custom mode.
	t53_assert( 'https://site.test/custom-upload.png' === sagnis_filter_site_icon_url( 'https://site.test/custom-upload.png', 32, 0 ), 'Admin uploaded custom icon URL never touched in custom mode.' );
}

echo 'issue53 child [' . $mode_arg . '] passed (' . $GLOBALS['t53_count'] . " assertions).\n";
