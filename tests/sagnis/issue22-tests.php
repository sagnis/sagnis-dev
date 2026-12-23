<?php
/**
 * Standalone unit tests for issue #22 GitHub Releases Sagnis version checks.
 *
 * Run with: php tests/sagnis/issue22-tests.php
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$GLOBALS['wp_version']             = '7.2';
$GLOBALS['tests_run']              = 0;
$GLOBALS['filters']                = array();
$GLOBALS['actions']                = array();
$GLOBALS['transients']             = array();
$GLOBALS['transient_ttls']         = array();
$GLOBALS['http_calls']             = array();
$GLOBALS['http_queue']             = array();
$GLOBALS['current_user_can_update'] = true;
$GLOBALS['pagenow']                = 'update-core.php';

error_reporting( E_ALL );
set_error_handler(
	static function ( $severity, $message, $file, $line ) {
		if ( !( error_reporting() & $severity ) ) {
			return false;
		}
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);

function __t_assert( $cond, $msg ) {
	if ( ! $cond ) {
		fwrite( STDERR, "Assertion failed: {$msg}\n" );
		exit( 1 );
	}
	++$GLOBALS['tests_run'];
}

function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['filters'][ $tag ][] = array( 'cb' => $cb, 'p' => $priority, 'a' => $args );
	return true;
}
function add_action( $tag, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['actions'][ $tag ][] = array( 'cb' => $cb, 'p' => $priority, 'a' => $args );
	return true;
}
function apply_filters( $tag, $value, ...$extra ) {
	if ( empty( $GLOBALS['filters'][ $tag ] ) ) {
		return $value;
	}
	$hooks = $GLOBALS['filters'][ $tag ];
	usort( $hooks, static fn( $x, $y ) => $x['p'] <=> $y['p'] );
	foreach ( $hooks as $h ) {
		$args  = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $h['a'] - 1 ) ) );
		$value = call_user_func_array( $h['cb'], $args );
	}
	return $value;
}
function remove_all_test_filters( $tag = null ) {
	if ( null === $tag ) {
		$GLOBALS['filters'] = array();
	} else {
		unset( $GLOBALS['filters'][ $tag ] );
	}
}
function __( $text, $domain = null ) { return $text; }
function esc_html__( $text, $domain = null ) { unset( $domain ); return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_attr( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_url( $url ) { return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' ); }
function wp_kses_post( $html ) { return $html; }
function wp_parse_url( $url ) { return parse_url( (string) $url ); }
function wp_json_encode( $data ) { return json_encode( $data ); }
function is_admin() { return true; }
function current_user_can( $cap ) {
	if ( 'update_core' === $cap ) {
		return (bool) $GLOBALS['current_user_can_update'];
	}
	return true;
}
function admin_url( $path = '' ) { return 'https://site.test/wp-admin/' . ltrim( $path, '/' ); }
function self_admin_url( $path = '' ) { return admin_url( $path ); }
function wp_get_wp_version() { return $GLOBALS['wp_version']; }

function get_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['options'] ?? array() ) ? $GLOBALS['options'][ $key ] : $default; }
function update_option( $key, $value, $autoload = null ) { $GLOBALS['options'][ $key ] = $value; return true; }

function get_site_transient( $key ) {
	return $GLOBALS['transients'][ $key ] ?? false;
}
function set_site_transient( $key, $value, $ttl = 0 ) {
	$GLOBALS['transients'][ $key ]     = $value;
	$GLOBALS['transient_ttls'][ $key ] = $ttl;
	return true;
}
function delete_site_transient( $key ) {
	unset( $GLOBALS['transients'][ $key ], $GLOBALS['transient_ttls'][ $key ] );
	return true;
}

class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) {
		$this->code    = $code;
		$this->message = $message;
	}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

function wp_remote_get( $url, $args = array() ) {
	$GLOBALS['http_calls'][] = array( 'url' => $url, 'args' => $args );
	if ( ! empty( $GLOBALS['http_queue'] ) ) {
		$item = array_shift( $GLOBALS['http_queue'] );
		return is_callable( $item ) ? $item( $url, $args ) : $item;
	}
	return new WP_Error( 'http_request_failed', 'No mock queued (unexpected HTTP attempt)' );
}
function wp_remote_retrieve_response_code( $response ) {
	return is_array( $response ) ? ( $response['response']['code'] ?? 0 ) : 0;
}
function wp_remote_retrieve_body( $response ) {
	return is_array( $response ) ? ( $response['body'] ?? '' ) : '';
}

function mock_http_response( $code, $body, $headers = array() ) {
	return array( 'response' => array( 'code' => $code ), 'body' => $body, 'headers' => $headers );
}

function make_release_fixture( $tag, $opts = array() ) {
	$version = preg_replace( '/^v(?=\d)/i', '', $tag );
	$zip     = $opts['zip_name'] ?? ( 'sagnis-' . $version . '.zip' );
	$sum     = $opts['checksum_name'] ?? ( $zip . '.sha256' );
	$assets  = array();
	if ( $opts['with_zip'] ?? true ) {
		$assets[] = array(
			'name'                 => $zip,
			'browser_download_url' => $opts['zip_url'] ?? ( 'https://github.com/sagnis/sagnis-dev/releases/download/' . $tag . '/' . $zip ),
		);
	}
	if ( $opts['with_checksum'] ?? true ) {
		$assets[] = array(
			'name'                 => $sum,
			'browser_download_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/' . $tag . '/' . $sum,
		);
	}
	return array(
		'tag_name'    => $tag,
		'name'        => $tag,
		'draft'       => $opts['draft'] ?? false,
		'prerelease'  => $opts['prerelease'] ?? ( false !== stripos( $tag, 'alpha' ) || false !== stripos( $tag, 'beta' ) ),
		'html_url'    => 'https://github.com/sagnis/sagnis-dev/releases/tag/' . $tag,
		'assets'      => $assets,
	);
}

function reset_mocks() {
	$GLOBALS['http_calls']     = array();
	$GLOBALS['http_queue']     = array();
	$GLOBALS['transients']     = array();
	$GLOBALS['transient_ttls'] = array();
	$GLOBALS['pagenow']        = 'update-core.php';
	$GLOBALS['current_user_can_update'] = true;
	$_GET                      = array();
}

$GLOBALS['options'] = array( 'sagnis_update_channel' => 'alpha' );
add_filter( 'sagnis.version', static function () { return '1.0.0-alpha.1'; } );
require ABSPATH . 'wp-includes/sagnis/bootstrap.php';

$CHECKSUM_HEX = str_repeat( 'ab', 32 ); // 64 hex chars.

// ---------------------------------------------------------------------------
// 1. Pure selection: prerelease ordering, drafts, ZIP asset presence, URLs.
// ---------------------------------------------------------------------------
$releases = array(
	make_release_fixture( 'v1.0.0-alpha.1' ),
	make_release_fixture( 'v1.0.0-alpha.2' ),
	make_release_fixture( 'v1.0.0-alpha.10' ), // SemVer numeric minor prerelease > alpha.2.
	make_release_fixture( '1.0.0-beta.1' ),
	make_release_fixture( '9.9.9-draft', array( 'draft' => true ) ),
);
$best_pre = sagnis_find_latest_sagnis_release( $releases, true );
__t_assert( is_array( $best_pre ) && '1.0.0-beta.1' === $best_pre['version'], 'Prerelease selection includes beta over alpha.10 and strips leading v.' );
__t_assert( 'sagnis-1.0.0-beta.1.zip' === $best_pre['zip_name'] && str_ends_with( $best_pre['zip_name'], '.zip' ), 'Selected release carries matching sagnis-<version>.zip asset.' );

$only_alpha = array( make_release_fixture( 'v1.0.0-alpha.2' ), make_release_fixture( 'v1.0.0-alpha.10' ), make_release_fixture( 'v1.0.0-alpha.1' ) );
$best_alpha = sagnis_find_latest_sagnis_release( $only_alpha, true );
__t_assert( '1.0.0-alpha.10' === $best_alpha['version'], 'version_compare orders 1.0.0-alpha.10 above 1.0.0-alpha.2.' );

$best_no_pre = sagnis_find_latest_sagnis_release( $releases, false );
__t_assert( null === $best_no_pre, 'When prereleases excluded and only prereleases published, selection returns null cleanly.' );
$mixed_with_stable = array_merge( $releases, array( make_release_fixture( '1.0.0', array( 'prerelease' => false ) ) ) );
__t_assert( '1.0.0' === sagnis_find_latest_sagnis_release( $mixed_with_stable, false )['version'], 'When prereleases excluded, stable release is selected.' );

// Missing ZIP asset is skipped in favor of a lower valid release.
$missing_zip = array(
	make_release_fixture( '1.0.0-beta.2', array( 'with_zip' => false ) ),
	make_release_fixture( '1.0.0-beta.1' ),
);
__t_assert( '1.0.0-beta.1' === sagnis_find_latest_sagnis_release( $missing_zip, true )['version'], 'Release lacking matching ZIP asset is skipped and next valid release chosen.' );

// Wrong-version ZIP asset is not matched.
$wrong_zip = array( make_release_fixture( '1.0.0-beta.2', array( 'zip_name' => 'sagnis-other.zip', 'with_checksum' => false ) ) );
__t_assert( null === sagnis_find_latest_sagnis_release( $wrong_zip, true ), 'Mismatched ZIP filename is not treated as downloadable Sagnis release.' );

// Non-HTTPS or external download URLs rejected.
$evil_zip = array( make_release_fixture( '1.0.0-beta.3', array( 'zip_url' => 'https://evil.example.com/sagnis-1.0.0-beta.3.zip' ) ) );
__t_assert( null === sagnis_find_latest_sagnis_release( $evil_zip, true ), 'Non-GitHub ZIP download URL rejected.' );
$http_zip = array( make_release_fixture( '1.0.0-beta.3', array( 'zip_url' => 'http://github.com/sagnis/sagnis-dev/releases/download/x/sagnis-1.0.0-beta.3.zip' ) ) );
__t_assert( null === sagnis_find_latest_sagnis_release( $http_zip, true ), 'Plain HTTP GitHub download URL rejected.' );

// Malformed tag skipped.
__t_assert( null === sagnis_find_latest_sagnis_release( array( array( 'tag_name' => 'nightly-build', 'assets' => array() ) ), true ), 'Non-version tag skipped.' );

// Playground PR preview artifacts live on a `ci-artifacts` prerelease with pr-<N>-<sha>-*.zip assets and must never be treated as Sagnis releases.
$preview_release = array(
	array(
		'tag_name'    => 'ci-artifacts',
		'prerelease'  => true,
		'draft'       => false,
		'assets'      => array(
			array(
				'name'                 => 'pr-61-0123456789abcdef0123456789abcdef01234567-sagnis.zip',
				'browser_download_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/ci-artifacts/pr-61-0123456789abcdef0123456789abcdef01234567-sagnis.zip',
			),
		),
	),
);
__t_assert( null === sagnis_find_latest_sagnis_release( $preview_release, true ), 'Playground ci-artifacts prerelease is never selected as a Sagnis release.' );
$mixed_preview_and_alpha = array_merge( $preview_release, array( make_release_fixture( '1.0.0-alpha.1' ) ) );
__t_assert( '1.0.0-alpha.1' === sagnis_find_latest_sagnis_release( $mixed_preview_and_alpha, true )['version'], 'Real Sagnis alpha release still selected alongside ci-artifacts prerelease.' );

// Display state classification uses Sagnis version (never WP 7.2).
$cur = '1.0.0-alpha.1';
$latest_alpha2 = sagnis_find_latest_sagnis_release( array( make_release_fixture( 'v1.0.0-alpha.2' ) ), true );
__t_assert( 'available' === sagnis_release_display_state( array( 'ok' => true, 'latest' => $latest_alpha2 ), $cur ), 'Newer Sagnis alpha.2 > installed alpha.1 classified available.' );
__t_assert( 'up-to-date' === sagnis_release_display_state( array( 'ok' => true, 'latest' => array( 'version' => '1.0.0-alpha.1' ) ), $cur ), 'Same version classified up-to-date.' );
__t_assert( 'up-to-date' === sagnis_release_display_state( array( 'ok' => true, 'latest' => array( 'version' => '1.0.0-alpha.1' ) ), '1.0.0-alpha.5' ), 'Installed Sagnis version newer than GitHub classified up-to-date (not an upstream offer).' );

// Default prerelease inclusion reflects alpha SAGNIS_VERSION and sagnis.update_include_prereleases filter.
__t_assert( true === sagnis_release_include_prereleases(), 'Installed 1.0.0-alpha.1 includes prereleases by default.' );
add_filter( 'sagnis.update_include_prereleases', static fn() => false );
__t_assert( false === sagnis_release_include_prereleases(), 'sagnis.update_include_prereleases filter can override channel inclusion.' );
remove_all_test_filters( 'sagnis.update_include_prereleases' );

// ---------------------------------------------------------------------------
// 2. HTTP check, checksum fetch, positive/negative caching, and force refresh.
// ---------------------------------------------------------------------------
reset_mocks();

$api_body_alpha2 = json_encode( array( make_release_fixture( 'v1.0.0-alpha.2' ) ) );
$GLOBALS['http_queue'] = array(
	mock_http_response( 200, $api_body_alpha2 ),
	mock_http_response( 200, $CHECKSUM_HEX . "  sagnis-1.0.0-alpha.2.zip\n" ),
);
$res = sagnis_get_release_status();
__t_assert( true === $res['ok'] && '1.0.0-alpha.2' === $res['latest']['version'] && $CHECKSUM_HEX === $res['sha256'], 'Live-shaped mocked GitHub releases + .zip.sha256 fetch yields latest version and checksum hex.' );
__t_assert( count( $GLOBALS['http_calls'] ) === 2, 'Exactly two HTTP calls made on cache miss (releases list + checksum asset).' );
$first_call = $GLOBALS['http_calls'][0];
__t_assert( 'https://api.github.com/repos/sagnis/sagnis-dev/releases?per_page=10' === $first_call['url'], 'Queries /releases?per_page=10 rather than /releases/latest.' );
__t_assert( str_contains( $first_call['args']['headers']['Accept'], 'application/vnd.github+json' ) && ! empty( $first_call['args']['headers']['User-Agent'] ) && (float) $first_call['args']['timeout'] <= 5, 'GitHub request sends Accept, User-Agent, and short timeout <= 5s.' );
__t_assert( 43200 === $GLOBALS['transient_ttls']['sagnis_github_core_releases'], 'Successful release check cached for 12 hours (43200s).' );

// Cached second read performs zero HTTP calls.
$res_cached = sagnis_get_release_status();
__t_assert( count( $GLOBALS['http_calls'] ) === 2 && '1.0.0-alpha.2' === $res_cached['latest']['version'], 'Second read served from site transient with no additional HTTP requests.' );

// Manual upgrade protection: cached result reclassified against new installed version.
add_filter( 'sagnis.version', static fn() => '1.0.0-alpha.2' );
__t_assert( 'up-to-date' === sagnis_release_display_state( sagnis_get_release_status(), sagnis_version() ), 'Cached newer release becomes up-to-date after manual version bump without refetching.' );
__t_assert( count( $GLOBALS['http_calls'] ) === 2, 'Reclassification after manual upgrade used cache only.' );
remove_all_test_filters( 'sagnis.version' );
add_filter( 'sagnis.version', static function () { return '1.0.0-alpha.1'; } );

// pre_site_transient_update_core remains empty-offer and reflects Sagnis check timestamp.
$offers = sagnis_pre_site_transient_update_core( false );
__t_assert( array() === $offers->updates && ! empty( $offers->sagnis_manual_only ) && (int) $res['checked_at'] === (int) $offers->last_checked, 'update_core transient still exposes zero core offers and uses Sagnis check timestamp.' );
__t_assert( '7.2' === $offers->version_checked, 'update_core version_checked stays WordPress compatibility version 7.2.' );
__t_assert( false === apply_filters( 'auto_update_core', true ) && false === apply_filters( 'allow_major_auto_core_updates', true ), 'Core auto-update filters remain hard-disabled.' );

// Error / 404 / 403 / timeout / invalid JSON paths: negative cached 20 min (1200s).
$error_cases = array(
	'404'          => mock_http_response( 404, '{"message":"Not Found"}' ),
	'403 rate limit' => mock_http_response( 403, '{"message":"API rate limit exceeded"}' ),
	'500'          => mock_http_response( 500, 'server error' ),
	'invalid json' => mock_http_response( 200, '<html>not json</html>' ),
	'timeout'      => new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out' ),
);
foreach ( $error_cases as $label => $mock ) {
	reset_mocks();
	$GLOBALS['http_queue'] = array( $mock );
	$r1 = sagnis_get_release_status();
	__t_assert( false === $r1['ok'] && 'unavailable' === sagnis_release_display_state( $r1, '1.0.0-alpha.1' ), "Error case {$label} maps to unavailable state." );
	__t_assert( 1200 === $GLOBALS['transient_ttls']['sagnis_github_core_releases'], "Error case {$label} negative-cached for 20 minutes (1200s)." );
	$after_calls = count( $GLOBALS['http_calls'] );
	$r2 = sagnis_get_release_status();
	__t_assert( count( $GLOBALS['http_calls'] ) === $after_calls && $r2 == $r1, "Error case {$label} second call served from negative cache without HTTP." );
	// Force refresh bypasses negative cache.
	$GLOBALS['http_queue'][] = $mock;
	$before_force = count( $GLOBALS['http_calls'] );
	sagnis_get_release_status( true );
	__t_assert( count( $GLOBALS['http_calls'] ) === $before_force + 1, "Force refresh bypasses negative cache for {$label}." );
}

// Empty releases array (200 []) or list with no matching ZIP asset -> no-release state + fallback card.
foreach ( array( 'empty_array' => '[]', 'no_zip_asset' => json_encode( array( make_release_fixture( '1.0.0-beta.1', array( 'with_zip' => false ) ) ) ) ) as $label => $body ) {
	reset_mocks();
	$GLOBALS['http_queue'] = array( mock_http_response( 200, $body ) );
	$r = sagnis_get_release_status();
	__t_assert( true === $r['ok'] && null === $r['latest'] && 'no-release' === sagnis_release_display_state( $r, '1.0.0-alpha.1' ), "{$label} yields clean no-release state." );
	__t_assert( 1200 === $GLOBALS['transient_ttls']['sagnis_github_core_releases'], "{$label} cached briefly (1200s) not 12h." );
	$card = '';
	ob_start();
	sagnis_release_render_update_core_notice();
	$card = ob_get_clean();
	__t_assert( str_contains( $card, 'Sagnis version check is currently unavailable (or no public releases are published yet). Showing your installed version: 1.0.0-alpha.1.' ), "Fallback card for {$label} shows exact fallback message and installed Sagnis version." );
	__t_assert( ! str_contains( $card, 'do-core-upgrade' ) && ! str_contains( $card, 'downloads.wordpress.org' ), 'Fallback card never contains WP.org core upgrade forms or package links.' );
	__t_assert( ! str_contains( $card, '<ul' ), "Fallback card for {$label} renders no orphan <ul> bullet list (issue #83)." );
	__t_assert( 1 === substr_count( $card, '<a href="https://github.com/sagnis/sagnis-dev/releases"' ), "Fallback card for {$label} has exactly one link to GitHub Releases URL (no duplicate links, issue #83)." );
}

// force-check=1 clears transient via load-update-core handler, with capability check.
reset_mocks();
$GLOBALS['transients']['sagnis_github_core_releases'] = array( 'ok' => false, 'checked_at' => time() );
$_GET['force-check'] = '1';
$GLOBALS['current_user_can_update'] = false;
sagnis_release_handle_force_check();
__t_assert( isset( $GLOBALS['transients']['sagnis_github_core_releases'] ), 'force-check without update_core capability does not clear cache.' );
$GLOBALS['current_user_can_update'] = true;
sagnis_release_handle_force_check();
__t_assert( ! isset( $GLOBALS['transients']['sagnis_github_core_releases'] ), 'force-check=1 on load-update-core clears Sagnis release transient for authorized admin.' );
$_GET = array();

// Custom repo slug filter + validation fallback.
add_filter( 'sagnis.update_repo', static fn() => 'myfork/sagnis-fork' );
__t_assert( 'myfork/sagnis-fork' === sagnis_release_update_repo(), 'sagnis.update_repo filter changes repo slug.' );
$GLOBALS['http_queue'] = array( mock_http_response( 404, '{}' ) );
sagnis_get_release_status( true );
$calls_list = $GLOBALS['http_calls'];
__t_assert( str_contains( end( $calls_list )['url'], '/repos/myfork/sagnis-fork/releases?per_page=10' ), 'Repo slug filter reflected in GitHub API request URL.' );
remove_all_test_filters( 'sagnis.update_repo' );
add_filter( 'sagnis.update_repo', static fn() => 'bad-repo../../evil' );
__t_assert( 'sagnis/sagnis-dev' === sagnis_release_update_repo(), 'Malformed repo slug filter input rejected and falls back safely.' );
remove_all_test_filters( 'sagnis.update_repo' );

// Opt-out filter sagnis.disable_release_check makes zero HTTP and writes no transient.
reset_mocks();
add_filter( 'sagnis.disable_release_check', static fn() => true );
$dis = sagnis_get_release_status( true );
__t_assert( ! empty( $dis['disabled'] ) && array() === $GLOBALS['http_calls'] && ! isset( $GLOBALS['transients']['sagnis_github_core_releases'] ), 'sagnis.disable_release_check performs zero GitHub HTTP and skips caching.' );
$dis_card = '';
ob_start();
sagnis_release_render_update_core_notice();
$dis_card = ob_get_clean();
__t_assert( str_contains( $dis_card, 'GitHub release version checks are disabled by site configuration.' ) && array() === $GLOBALS['http_calls'], 'Disabled state card renders explanation without making HTTP requests.' );
remove_all_test_filters( 'sagnis.disable_release_check' );

// ---------------------------------------------------------------------------
// 3. Rendered update-core.php card states and dashboard notice behavior.
// ---------------------------------------------------------------------------
function render_core_card() {
	ob_start();
	sagnis_release_render_update_core_notice();
	return ob_get_clean();
}

// Available state.
reset_mocks();
$GLOBALS['http_queue'] = array(
	mock_http_response( 200, json_encode( array( make_release_fixture( 'v1.0.0-alpha.2' ) ) ) ),
	mock_http_response( 200, $CHECKSUM_HEX . "  sagnis-1.0.0-alpha.2.zip\n" ),
);
$html = render_core_card();
__t_assert( str_contains( $html, 'Current Sagnis version: 1.0.0-alpha.1 (WordPress compatibility 7.2)' ), 'Available card reports installed Sagnis and WordPress compatibility versions.' );
__t_assert( str_contains( $html, 'Latest Sagnis release on GitHub: 1.0.0-alpha.2 (prerelease)' ) && str_contains( $html, 'Sagnis 1.0.0-alpha.2 is available' ), 'Available card reports available Sagnis version and prerelease flag.' );
__t_assert( str_contains( $html, 'https://github.com/sagnis/sagnis-dev/releases/download/v1.0.0-alpha.2/sagnis-1.0.0-alpha.2.zip' ), 'Available card links directly to GitHub Sagnis ZIP asset.' );
__t_assert( str_contains( $html, '/releases/tag/v1.0.0-alpha.2' ) && str_contains( $html, 'sagnis-1.0.0-alpha.2.zip.sha256' ) && str_contains( $html, $CHECKSUM_HEX ), 'Available card links release notes and checksum asset and shows SHA-256 hex.' );
__t_assert( str_contains( $html, 'wp-content/' ) && str_contains( $html, 'wp-config.php' ) && str_contains( $html, 'https://site.test/wp-admin/upgrade.php' ), 'Available card provides manual install guidance preserving wp-content and wp-config.' );
__t_assert( ! str_contains( $html, 'do-core-upgrade' ) && ! str_contains( $html, 'downloads.wordpress.org/release/' ) && ! str_contains( $html, 'api.wordpress.org/core/version-check' ), 'Card never offers a WordPress.org core package or core upgrader form.' );
__t_assert( ! str_contains( $html, '<ul' ), 'Available card renders version lines without orphan <ul> bullets (#83).' );
__t_assert( str_contains( $html, '<h2 class="title" style="margin-top:0;' ) && str_contains( $html, 'margin:5px 20px 2px 2px;' ), 'Card heading has zero top margin override and card aligns horizontally with .wrap (#83 top gap fix).' );

// sagnis_core_update_policy_notice delegates to card (no duplicate policy boxes on page).
ob_start();
sagnis_core_update_policy_notice();
$via_core_fn = ob_get_clean();
__t_assert( $via_core_fn === $html && substr_count( $via_core_fn, 'sagnis-release-card' ) === 1, 'sagnis_core_update_policy_notice renders exactly one Sagnis release card.' );

// Up-to-date state (same version mocked).
reset_mocks();
$GLOBALS['http_queue'] = array(
	mock_http_response( 200, json_encode( array( make_release_fixture( 'v1.0.0-alpha.1' ) ) ) ),
	mock_http_response( 200, $CHECKSUM_HEX ),
);
$html = render_core_card();
__t_assert( str_contains( $html, 'You are running the latest available Sagnis release.' ) && str_contains( $html, 'Current Sagnis version: 1.0.0-alpha.1 (WordPress compatibility 7.2)' ), 'Up-to-date card shows exact up-to-date message and Sagnis version line.' );

// Unavailable 404/403/timeout/invalid card checks.
foreach ( $error_cases as $label => $mock ) {
	reset_mocks();
	$GLOBALS['http_queue'] = array( $mock );
	$html = render_core_card();
	__t_assert( str_contains( $html, 'Sagnis version check is currently unavailable (or no public releases are published yet). Showing your installed version: 1.0.0-alpha.1.' ), "Rendered card for {$label} shows exact fallback copy." );
	__t_assert( str_contains( $html, 'https://github.com/sagnis/sagnis-dev/releases' ) && ! str_contains( $html, 'Current Sagnis version: 7.2' ), "Fallback card for {$label} links GitHub Releases and never labels WP 7.2 as Sagnis version." );
	__t_assert( ! str_contains( $html, '<ul' ) && 1 === substr_count( $html, '<a href="https://github.com/sagnis/sagnis-dev/releases"' ), "Fallback card for {$label} has no <ul> and exactly one Releases link (#83)." );
}

// Capability and screen guards.
reset_mocks();
$GLOBALS['current_user_can_update'] = false;
__t_assert( '' === render_core_card(), 'Card is not rendered for users without update_core capability.' );
$GLOBALS['current_user_can_update'] = true;
$GLOBALS['pagenow'] = 'index.php';
__t_assert( '' === render_core_card(), 'Card is not rendered on non-update-core screens.' );

// Dashboard notice reads cache only (zero HTTP on dashboard, never shown on failure).
$GLOBALS['pagenow'] = 'index.php';
ob_start();
sagnis_release_render_dashboard_notice();
$dash_none = ob_get_clean();
__t_assert( '' === $dash_none && array() === $GLOBALS['http_calls'], 'Dashboard notice shows nothing and makes zero HTTP requests when no cached update exists.' );

$GLOBALS['transients']['sagnis_github_core_releases'] = array(
	'ok'      => true,
	'latest'  => array( 'version' => '1.0.0-alpha.9', 'zip_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/x/sagnis-1.0.0-alpha.9.zip' ),
	'sha256'  => null,
	'checked_at' => time(),
);
ob_start();
sagnis_release_render_dashboard_notice();
$dash_yes = ob_get_clean();
__t_assert( str_contains( $dash_yes, 'Sagnis 1.0.0-alpha.9 is available' ) && str_contains( $dash_yes, 'update-core.php' ) && array() === $GLOBALS['http_calls'], 'Dashboard notice shows cached newer Sagnis release with link and still zero HTTP.' );

echo 'Sagnis issue #22 release-check tests passed (' . $GLOBALS['tests_run'] . " assertions).\n";
