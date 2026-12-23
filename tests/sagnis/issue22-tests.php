<?php
/**
 * Tests for #104 manual exact-channel feeds in release-check.php (pre-#6 transport).
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );

$GLOBALS['wp_version'] = '7.2';
$GLOBALS['tests_run'] = 0;
$GLOBALS['filters'] = array();
$GLOBALS['actions'] = array();
$GLOBALS['options'] = array();
$GLOBALS['transients'] = array();
$GLOBALS['transient_ttls'] = array();
$GLOBALS['http_calls'] = array();
$GLOBALS['http_queue'] = array();
$GLOBALS['caps'] = array( 'update_core' => true, 'manage_options' => true );
$GLOBALS['pagenow'] = 'update-core.php';

error_reporting( E_ALL );
set_error_handler( static function ( $sev, $msg, $file, $line ) {
	if ( error_reporting() & $sev ) { throw new ErrorException( $msg, 0, $sev, $file, $line ); }
	return false;
} );

function t22_assert( $cond, $message ) {
	if ( ! $cond ) { fwrite( STDERR, "issue22 assertion failed: {$message}\n" ); exit( 1 ); }
	++$GLOBALS['tests_run'];
}
function add_filter( $tag, $cb, $p = 10, $a = 2 ) { $GLOBALS['filters'][ $tag ][] = compact( 'cb', 'p', 'a' ); return true; }
function add_action( $tag, $cb, $p = 10, $a = 1 ) { $GLOBALS['actions'][ $tag ][] = compact( 'cb', 'p', 'a' ); return true; }
function apply_filters( $tag, $value, ...$extra ) {
	$hooks = $GLOBALS['filters'][ $tag ] ?? array();
	usort( $hooks, static fn( $x, $y ) => $x['p'] <=> $y['p'] );
	foreach ( $hooks as $h ) {
		$args = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $h['a'] - 1 ) ) );
		$value = call_user_func_array( $h['cb'], $args );
	}
	return $value;
}
function clear22_filter( $tag ) { unset( $GLOBALS['filters'][ $tag ] ); }
function __( $text, $domain = null ) { unset( $domain ); return (string) $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $text, $domain = null ) { unset( $domain ); return esc_html( $text ); }
function esc_html_e( $text, $domain = null ) { echo esc_html__( $text, $domain ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr_e( $text, $domain = null ) { echo esc_attr( __( $text, $domain ) ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $text ) { return (string) $text; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function wp_parse_url( $url ) { return parse_url( (string) $url ); }
function is_admin() { return true; }
function is_rtl() { return false; }
function get_locale() { return 'en_US'; }
function get_bloginfo( $k = '' ) { return 'name' === $k ? 'Site' : ''; }
function home_url( $path = '/' ) { return 'https://site.test' . ( '/' === $path ? '/' : '/' . ltrim( (string) $path, '/' ) ); }
function admin_url( $path = '' ) { return 'https://site.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function self_admin_url( $path = '' ) { return admin_url( $path ); }
function includes_url( $path = '' ) { return 'https://site.test/wp-includes/' . ltrim( (string) $path, '/' ); }
function wp_get_wp_version() { return '7.2'; }
function current_user_can( $cap ) { return ! empty( $GLOBALS['caps'][ $cap ] ); }
function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['options'] ) ? $GLOBALS['options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; return true; }
function wp_nonce_field( $action = '', $name = '_wpnonce', $ref = true, $display = true ) { return '<input type="hidden" name="sagnis_update_channel_nonce" value="n" />'; }
function get_site_transient( $key ) { return $GLOBALS['transients'][ $key ] ?? false; }
function set_site_transient( $key, $value, $ttl = 0 ) { $GLOBALS['transients'][ $key ] = $value; $GLOBALS['transient_ttls'][ $key ] = $ttl; return true; }
function delete_site_transient( $key ) { unset( $GLOBALS['transients'][ $key ], $GLOBALS['transient_ttls'][ $key ] ); return true; }
function wp_next_scheduled() { return false; }
function wp_clear_scheduled_hook() {}
function wp_enqueue_style() {}
function wp_enqueue_script() {}
function wp_add_inline_script() {}
function wp_add_privacy_policy_content() {}
function wp_admin_css_color() {}
function wp_unslash( $v ) { return $v; }
function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['http_calls'][] = array( 'url' => $url, 'args' => $args );
	return array_shift( $GLOBALS['http_queue'] ) ?: array( 'response' => array( 'code' => 500 ), 'body' => '{}' );
}
function wp_remote_retrieve_response_code( $r ) { return $r['response']['code'] ?? 0; }
function wp_remote_retrieve_body( $r ) { return $r['body'] ?? ''; }
function wp_remote_post() { return new WP_Error( 'blocked', 'post blocked' ); }
function http_api_debug() {}

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }

require ABSPATH . 'wp-includes/sagnis/bootstrap.php';
require_once ABSPATH . 'wp-includes/sagnis/core-updates.php';

function http_response( $code, $body ) { return array( 'response' => array( 'code' => $code ), 'body' => $body ); }
function build_entry( $channel, $version, $build_id, $overrides = array() ) {
	$artifact = 'stable' === $channel ? $version : $version . '-build.' . $build_id;
	$tag = 'v' . $artifact;
	$zip = 'https://github.com/sagnis/sagnis-dev/releases/download/' . $tag . '/sagnis-' . $artifact . '.zip';
	return array_merge( array(
		'channel' => $channel, 'version' => $version, 'artifact_version' => $artifact, 'build_id' => 'stable' === $channel ? '' : $build_id,
		'tag' => $tag, 'zip_url' => $zip, 'checksum_url' => $zip . '.sha256',
		'notes_url' => 'https://github.com/sagnis/sagnis-dev/releases/tag/' . $tag,
		'sha256' => str_repeat( 'a', 64 ), 'prerelease' => 'stable' !== $channel,
	), $overrides );
}
function feed_for( $channel, $entries ) {
	$entries = is_array( $entries ) ? $entries : array( $entries );
	return array( 'schema' => 1, 'channel' => $channel, 'latest' => $entries[0] ?? null, 'builds' => $entries );
}
function reset22_http() { $GLOBALS['http_calls'] = array(); $GLOBALS['http_queue'] = array(); }

// Feed URL and host validation.
foreach ( array( 'alpha', 'beta', 'stable' ) as $channel ) {
	t22_assert( 'https://sagnis.org/updates/manual/' . $channel . '.json' === sagnis_release_feed_url( $channel ), "default feed URL for {$channel}" );
}
t22_assert( '' === sagnis_release_feed_url( 'nightly' ) && '' === sagnis_release_feed_url( '' ), 'invalid/unset feed channel rejected' );
foreach ( array(
	'http://sagnis.org/updates/manual/alpha.json',
	'https://user:pass@sagnis.org/updates/manual/alpha.json',
	'https://sagnis.org:8443/updates/manual/alpha.json',
	'https://evil.example/updates/manual/alpha.json',
	'https://sagnis.org/../evil.json',
) as $bad_url ) {
	t22_assert( ! sagnis_release_is_valid_feed_url( $bad_url ), "unsafe feed URL rejected: {$bad_url}" );
}
add_filter( 'sagnis.update_feed_url', static fn( $url, $channel ) => 'https://evil.example/' . $channel . '.json' );
t22_assert( '' === sagnis_release_feed_url( 'alpha' ), 'filtered untrusted feed host rejected fail-closed' );
clear22_filter( 'sagnis.update_feed_url' );

// Entry normalization rejects malformed/cross-channel/non-GitHub records.
$valid_alpha = build_entry( 'alpha', '1.1.0', '20261223120000' );
t22_assert( is_array( sagnis_release_normalize_manual_entry( $valid_alpha, 'alpha' ) ), 'valid alpha entry normalized' );
$mutations = array(
	'wrong channel' => array( 'channel' => 'beta' ),
	'draft' => array( 'draft' => true ),
	'prerelease mismatch' => array( 'prerelease' => false ),
	'bad base' => array( 'version' => '1.1' ),
	'base mismatch artifact' => array( 'artifact_version' => '1.2.0-build.20261223120000' ),
	'bad build id' => array( 'build_id' => '2026' ),
	'tag mismatch' => array( 'tag' => 'v1.1.0' ),
	'zip filename mismatch' => array( 'zip_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/v1.1.0-build.20261223120000/sagnis-other.zip' ),
	'zip non-https' => array( 'zip_url' => 'http://github.com/sagnis/sagnis-dev/releases/download/v1.1.0-build.20261223120000/sagnis-1.1.0-build.20261223120000.zip' ),
	'zip userinfo' => array( 'zip_url' => 'https://user:pass@github.com/sagnis/sagnis-dev/releases/download/v1.1.0-build.20261223120000/sagnis-1.1.0-build.20261223120000.zip' ),
	'checksum mismatch' => array( 'checksum_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/v1.1.0-build.20261223120000/other.sha256' ),
	'notes wrong host' => array( 'notes_url' => 'https://sagnis.org/notes' ),
	'bad sha' => array( 'sha256' => 'xyz' ),
);
foreach ( $mutations as $label => $changes ) {
	t22_assert( null === sagnis_release_normalize_manual_entry( array_merge( $valid_alpha, $changes ), 'alpha' ), "entry normalization rejects {$label}" );
}

// Build selection is exact-channel and build-aware.
$older_base = build_entry( 'alpha', '1.0.0', '20261223130000' );
$older_build = build_entry( 'alpha', '1.1.0', '20261223113000' );
$best_build = build_entry( 'alpha', '1.1.0', '20261223140000' );
$wrong_channel_higher = build_entry( 'beta', '99.0.0', '20990101000000' );
$draft_higher = build_entry( 'alpha', '99.0.0', '20990101000000', array( 'draft' => true ) );
$feed = feed_for( 'alpha', array( $older_base, $best_build, $older_build, $wrong_channel_higher, $draft_higher ) );
$best = sagnis_find_latest_manual_release( $feed, 'alpha' );
t22_assert( $best['build_id'] === '20261223140000', 'highest build selected while wrong-channel and draft ignored' );
t22_assert( null === sagnis_find_latest_manual_release( $feed, 'beta' ), 'feed channel mismatch rejected even with valid entries' );
t22_assert( sagnis_compare_decimal_strings( '100000000000000000000', '99999999999999999999' ) > 0, 'decimal string comparison avoids integer overflow' );

// Display state compares base and build appropriately.
t22_assert( 'available' === sagnis_release_display_state( array( 'ok' => true, 'latest' => $best ), '1.1.0', '20261223130000' ), 'same base newer build is available' );
t22_assert( 'up-to-date' === sagnis_release_display_state( array( 'ok' => true, 'latest' => $best ), '1.1.0', '20261223140000' ), 'same build is up-to-date' );
t22_assert( 'up-to-date' === sagnis_release_display_state( array( 'ok' => true, 'latest' => $best ), '1.2.0', '20261223000000' ), 'higher installed base not offered older base' );
t22_assert( 'available' === sagnis_release_display_state( array( 'ok' => true, 'latest' => $best ), '1.0.9', 'dev' ), 'newer base offered to dev build' );
t22_assert( 'unavailable' === sagnis_release_display_state( array( 'ok' => false, 'latest' => $best ) ), 'failed check unavailable' );
t22_assert( 'no-release' === sagnis_release_display_state( array( 'ok' => true, 'latest' => null ) ), 'empty valid feed is no-release' );

// Unset channel makes zero HTTP calls and caches nothing.
$GLOBALS['options'] = array();
$GLOBALS['transients'] = array();
reset22_http();
$unset = sagnis_get_release_status();
t22_assert( ! empty( $unset['channel_unset'] ) && 0 === count( $GLOBALS['http_calls'] ) && 0 === count( $GLOBALS['transients'] ), 'unset channel status returns without HTTP or cache write' );

// Per-channel fetching and cache isolation.
$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$alpha_newer = build_entry( 'alpha', '1.1.0', '20261223140000' );
$alpha_payload = feed_for( 'alpha', array( $alpha_newer ) );
$GLOBALS['http_queue'][] = http_response( 200, json_encode( $alpha_payload ) );
$r_alpha = sagnis_get_release_status();
t22_assert( true === $r_alpha['ok'] && 'alpha' === $r_alpha['channel'] && $r_alpha['sha256'] === str_repeat( 'a', 64 ), 'alpha feed fetched and SHA-256 taken from feed entry' );
t22_assert( 'https://sagnis.org/updates/manual/alpha.json' === $GLOBALS['http_calls'][0]['url'], 'alpha feed URL requested' );
$args = $GLOBALS['http_calls'][0]['args'];
t22_assert( ! isset( $args['body'] ) && ! isset( $args['cookies'] ) && ! isset( $args['body'] ) && 'SagnisReleaseCheck/1.0.0' === $args['headers']['User-Agent'], 'feed GET has no body/cookies and non-URL UA' );
t22_assert( (bool) $args['reject_unsafe_urls'] && (float) $args['timeout'] <= 8 && 'https://site.test' !== $args['headers']['User-Agent'], 'feed GET uses bounded timeout and safe URL setting' );
t22_assert( 1800 === $GLOBALS['transient_ttls'][ sagnis_release_cache_key( 'alpha' ) ], 'valid feed cached 30 minutes' );
$before_calls = count( $GLOBALS['http_calls'] );
sagnis_get_release_status();
t22_assert( count( $GLOBALS['http_calls'] ) === $before_calls, 'alpha cache hit avoids HTTP' );

// Wrong-channel payload is rejected and negative-cached.
$GLOBALS['http_queue'][] = http_response( 200, json_encode( feed_for( 'beta', array( $alpha_newer ) ) ) );
$wrong = sagnis_get_release_status( true, 'alpha' );
t22_assert( false === $wrong['ok'] && 1200 === $GLOBALS['transient_ttls'][ sagnis_release_cache_key( 'alpha' ) ], 'beta feed body on alpha request rejected and cached briefly' );

// Populate independent beta cache, then switch selected channel to beta reads beta cache only.
$beta_entry = build_entry( 'beta', '1.0.0', '20261223150000' );
$GLOBALS['http_queue'][] = http_response( 200, json_encode( feed_for( 'beta', array( $beta_entry ) ) ) );
$r_beta = sagnis_get_release_status( false, 'beta' );
t22_assert( true === $r_beta['ok'] && 'beta' === $r_beta['latest']['channel'], 'beta feed fetched separately' );
$GLOBALS['options']['sagnis_update_channel'] = 'beta';
$beta_cached = sagnis_get_release_status();
t22_assert( $beta_cached['latest']['build_id'] === '20261223150000', 'switching to beta reads beta cache rather than alpha cache' );
t22_assert( 'alpha' === sagnis_get_cached_release_status( 'alpha' )['channel'] && 'beta' === sagnis_get_cached_release_status( 'beta' )['channel'], 'alpha and beta cache entries coexist' );

// Force-check clears only selected channel cache.
$_GET['force-check'] = '1';
sagnis_release_handle_force_check();
t22_assert( null === sagnis_get_cached_release_status( 'beta' ) && null !== sagnis_get_cached_release_status( 'alpha' ), 'force-check clears only selected channel transient' );
unset( $_GET['force-check'] );
$GLOBALS['caps']['update_core'] = false;
$_GET['force-check'] = '1';
$GLOBALS['transients'][ sagnis_release_cache_key( 'beta' ) ] = $r_beta;
sagnis_release_handle_force_check();
t22_assert( null !== sagnis_get_cached_release_status( 'beta' ), 'force-check requires update_core capability' );
unset( $_GET['force-check'] );
$GLOBALS['caps']['update_core'] = true;

// Disable filter prevents network.
add_filter( 'sagnis.disable_release_check', static fn() => true );
$before = count( $GLOBALS['http_calls'] );
$dis = sagnis_get_release_status( true, 'alpha' );
t22_assert( ! empty( $dis['disabled'] ) && count( $GLOBALS['http_calls'] ) === $before, 'disable filter prevents network calls' );
clear22_filter( 'sagnis.disable_release_check' );

// UI rendering: unset prompt, available, up-to-date, unavailable, neutral mode.
$GLOBALS['options'] = array();
$GLOBALS['transients'] = array();
reset22_http();
ob_start(); sagnis_release_render_update_core_notice(); $html_unset = ob_get_clean();
t22_assert( false !== strpos( $html_unset, 'Choose how quickly you want new Sagnis features.' ) && false === strpos( $html_unset, 'Download Sagnis' ) && 0 === count( $GLOBALS['http_calls'] ), 'UI unset prompt offers no download and performs no HTTP' );

$GLOBALS['options']['sagnis_update_channel'] = 'alpha';
$GLOBALS['http_queue'][] = http_response( 200, json_encode( feed_for( 'alpha', array( $alpha_newer ) ) ) );
ob_start(); sagnis_release_render_update_core_notice(); $html_avail = ob_get_clean();
t22_assert( false !== strpos( $html_avail, 'Download Sagnis 1.1.0 ZIP' ) && false !== strpos( $html_avail, $alpha_newer['zip_url'] ) && false !== strpos( $html_avail, $alpha_newer['checksum_url'] ), 'available card links verified feed ZIP and checksum' );
t22_assert( false !== strpos( $html_avail, 'Alpha' ) && false !== strpos( $html_avail, '20261223140000' ) && false === strpos( $html_avail, 'api.github.com' ), 'card displays channel and Build ID without GitHub API calls' );

// Current build matches feed build -> up-to-date.
add_filter( 'sagnis.build_info', static function ( $info ) { $info['build_id'] = '20261223140000'; $info['artifact_version'] = '1.0.0-build.20261223140000'; return $info; } );
sagnis_reset_build_info_cache();
// Use same-base build fixture matching current build for up-to-date test.
$same_base = build_entry( 'alpha', '1.0.0', '20261223140000' );
delete_site_transient( sagnis_release_cache_key( 'alpha' ) );
$GLOBALS['http_queue'][] = http_response( 200, json_encode( feed_for( 'alpha', array( $same_base ) ) ) );
ob_start(); sagnis_release_render_update_core_notice(); $html_uptodate = ob_get_clean();
t22_assert( false !== strpos( $html_uptodate, 'latest available build on your selected channel' ), 'same base and same build renders up-to-date' );
clear22_filter( 'sagnis.build_info' );
sagnis_reset_build_info_cache();

// Unavailable feed renders no download button.
delete_site_transient( sagnis_release_cache_key( 'alpha' ) );
$GLOBALS['http_queue'][] = http_response( 503, 'down' );
ob_start(); sagnis_release_render_update_core_notice(); $html_down = ob_get_clean();
t22_assert( false !== strpos( $html_down, 'release feed is currently unavailable' ) && false === strpos( $html_down, 'Download Sagnis' ), 'unavailable card shows status without download button' );

// Stock/custom neutral card has no sagnis.org links or Sagnis promo links.
add_filter( 'sagnis.branding_mode', static fn() => 'stock' );
sagnis_reset_branding_theme_cache();
$GLOBALS['transients'][ sagnis_release_cache_key( 'alpha' ) ] = array( 'ok' => false, 'channel' => 'alpha', 'latest' => null, 'checked_at' => time() );
ob_start(); sagnis_release_render_update_core_notice(); $html_stock = ob_get_clean();
t22_assert( false !== strpos( $html_stock, 'Manual Core Updates' ) && false === strpos( $html_stock, 'sagnis.org' ) && false === strpos( $html_stock, 'github.com/sagnis' ), 'stock unavailable card is neutral with zero Sagnis links' );
clear22_filter( 'sagnis.branding_mode' );
sagnis_reset_branding_theme_cache();

// Upstream blocks unchanged.
$offers = sagnis_pre_site_transient_update_core( false );
t22_assert( is_array( $offers->updates ) && 0 === count( $offers->updates ) && $offers->version_checked === '7.2' && true === $offers->sagnis_manual_only, 'update_core transient stays empty offers with WP version_checked' );
t22_assert( is_wp_error( apply_filters( 'pre_http_request', false, array(), 'https://api.wordpress.org/core/version-check/1.7/?version=7.2' ) ), 'wp.org core version-check remains blocked' );
t22_assert( is_wp_error( apply_filters( 'upgrader_pre_download', false, 'https://downloads.wordpress.org/release/wordpress-7.2.1.zip', null, array() ) ), 'upstream core ZIP remains blocked' );
t22_assert( false === apply_filters( 'auto_update_core', true ), 'auto_update_core stays false' );

// Test verify-discovery.php against a simulated published release.
$tmp = sys_get_temp_dir() . '/sagnis-disc104-' . getmypid();
mkdir( $tmp, 0777, true );
$e = build_entry( 'alpha', '1.0.0', '20261223160000' );
$payload = array(
	'tag_name' => $e['tag'], 'draft' => false, 'prerelease' => true,
	'assets' => array(
		array( 'name' => $e['zip_name'] ?? ( 'sagnis-' . $e['artifact_version'] . '.zip' ), 'browser_download_url' => $e['zip_url'] ),
		array( 'name' => 'sagnis-' . $e['artifact_version'] . '.zip.sha256', 'browser_download_url' => $e['checksum_url'] ),
	),
);
file_put_contents( $tmp . '/release.json', json_encode( $payload ) );
file_put_contents( $tmp . '/sum.txt', str_repeat( 'a', 64 ) . '  sagnis-' . $e['artifact_version'] . ".zip\n" );
exec( 'php tests/release/verify-discovery.php ' . escapeshellarg( $tmp . '/release.json' ) . ' ' . escapeshellarg( $tmp . '/sum.txt' ) . ' 1.0.0 ' . escapeshellarg( $e['artifact_version'] ) . ' alpha 2>&1', $vo, $vrc );
t22_assert( 0 === $vrc, 'verify-discovery.php passes valid published release fixture: ' . implode( ' ', $vo ) );
$p2 = $payload; $p2['prerelease'] = false; $p2['draft'] = true;
file_put_contents( $tmp . '/release.json', json_encode( $p2 ) );
exec( 'php tests/release/verify-discovery.php ' . escapeshellarg( $tmp . '/release.json' ) . ' ' . escapeshellarg( $tmp . '/sum.txt' ) . ' 1.0.0 ' . escapeshellarg( $e['artifact_version'] ) . ' alpha 2>&1', $vo2, $vrc2 );
t22_assert( 0 !== $vrc2, 'verify-discovery.php rejects draft/mismatched release metadata' );
unlink( $tmp . '/release.json' ); unlink( $tmp . '/sum.txt' ); rmdir( $tmp );

echo "Channel manual release feed tests passed ({$GLOBALS['tests_run']} assertions).\n";
