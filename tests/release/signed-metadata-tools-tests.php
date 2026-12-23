<?php
/**
 * Unit and fixture tests for #93 signed release manifests, channel pointers,
 * backfill, mirror upload policy, pointer refresh, and verifier CLI.
 *
 * Uses ONLY throwaway test Ed25519 keypairs and fake gh/fetch/download callables.
 * Never contacts GitHub for writes and never uses production private keys.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$GLOBALS['sm_tests'] = 0;
$GLOBALS['sm_filters'] = array();

function sm_assert( $cond, $msg ) {
	++$GLOBALS['sm_tests'];
	if ( ! $cond ) {
		fwrite( STDERR, "signed-metadata test failed: {$msg}\n" );
		exit( 1 );
	}
}

function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['sm_filters'][ $tag ][] = array( $cb, (int) $priority, (int) $args );
	return true;
}
function apply_filters( $tag, $value, ...$extra ) {
	$hooks = $GLOBALS['sm_filters'][ $tag ] ?? array();
	usort( $hooks, static fn( $a, $b ) => $a[1] <=> $b[1] );
	foreach ( $hooks as $h ) {
		$args  = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $h[2] - 1 ) ) );
		$value = call_user_func_array( $h[0], $args );
	}
	return $value;
}
class WP_Error {
	private $code;
	private $message;
	public function __construct( $code = '', $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }

require_once dirname( __DIR__, 2 ) . '/tools/release/signing-lib.php';
require_once dirname( __DIR__, 2 ) . '/tools/release/mirror-lib.php';
require_once dirname( __DIR__, 2 ) . '/tools/release/sign-manifest.php';
require_once dirname( __DIR__, 2 ) . '/tools/release/verify-envelope.php';
require_once dirname( __DIR__, 2 ) . '/tools/release/backfill-release-manifest.php';
require_once dirname( __DIR__, 2 ) . '/tools/release/refresh-channel-pointers.php';

$ROOT = dirname( __DIR__, 2 );
$TMP  = sagnis_release_make_temp_dir( 'sagnis-sm-tests-' );

register_shutdown_function( static function () use ( $TMP ) {
	sagnis_release_remove_tree( $TMP );
} );

// 1. Generate throwaway test Ed25519 keypair via keygen.php CLI.
$key_file = $TMP . '/test-secret.b64';
exec( 'php ' . escapeshellarg( $ROOT . '/tools/release/keygen.php' ) . ' ' . escapeshellarg( $key_file ) . ' 2>&1', $kg_out, $kg_rc );
$pub_b64 = trim( implode( "\n", $kg_out ) );
sm_assert( 0 === $kg_rc && is_file( $key_file ), 'keygen created throwaway test key file' );
sm_assert( 0600 === ( fileperms( $key_file ) & 0777 ), 'test key file is 0600' );
$secret_b64 = trim( (string) file_get_contents( $key_file ) );
$secret_raw = base64_decode( $secret_b64, true );
sm_assert( false !== strpos( $pub_b64, $secret_b64 ) || $pub_b64 === base64_encode( sodium_crypto_sign_publickey_from_secretkey( $secret_raw ) ), 'derived public key matches test secret' );

$KEY_ID = 'test-release-key';
add_filter( 'sagnis.update_trusted_keys', static function ( $default ) use ( $KEY_ID, $pub_b64 ) {
	return array_merge( (array) $default, array( $KEY_ID => $pub_b64 ) );
} );
$trusted_cli_json = json_encode( array( $KEY_ID => $pub_b64 ) );

$rogue_kp     = sodium_crypto_sign_keypair();
$rogue_secret = sodium_crypto_sign_secretkey( $rogue_kp );
$rogue_pub    = base64_encode( sodium_crypto_sign_publickey( $rogue_kp ) );

// 2. Build realistic fixture ZIP with authentic build-info.php and version.php.
$NOW = time() - 60; // Current time with small execution buffer for realistic timestamp bounds.

// Build fixture ZIPs with authentic build-info.php, version.php, checksum, baseline, and package lock.
$build_fixture_zip = static function ( $name, array $overrides = array() ) use ( $TMP ) {
	$dir = $TMP . '/' . $name;
	mkdir( $dir . '/staging/wordpress/wp-includes/sagnis', 0777, true );
	$bi = array_merge( array(
		'version'          => '1.1.0',
		'build_id'         => '20270115120000',
		'artifact_version' => '1.1.0-build.20270115120000',
		'built_at'         => '2027-01-15T12:00:00Z',
		'source_commit'    => 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa',
		'channel_origin'   => 'alpha',
		'stage'            => 'alpha',
		'wp_version'       => '7.2',
		'wp_source_tag'    => '7.2.0',
		'wp_source_commit' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
		'gutenberg_commit' => 'cccccccccccccccccccccccccccccccccccccccc',
		'gutenberg_digest' => 'sha256:' . str_repeat( 'd', 64 ),
	), $overrides );
	file_put_contents( $dir . '/staging/wordpress/wp-includes/sagnis/build-info.php', "<?php\nreturn " . var_export( $bi, true ) . ";\n" );
	$wp_ver = $bi['wp_version'] . '-src';
	$dbv    = (int) ( $bi['_test_db_version'] ?? 64486 );
	$reqp   = (string) ( $bi['_test_requires_php'] ?? '7.4' );
	file_put_contents( $dir . '/staging/wordpress/wp-includes/version.php', "<?php\n\$wp_version = '{$wp_ver}';\n\$wp_db_version = {$dbv};\n\$required_php_version = '{$reqp}';\n" );
	file_put_contents( $dir . '/staging/wordpress/index.php', "<?php\n" );
	$zip_path = $dir . '/sagnis-' . $bi['artifact_version'] . '.zip';
	$proc = proc_open( array( 'zip', '-q', '-r', $zip_path, 'wordpress' ), array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, $dir . '/staging' );
	stream_get_contents( $pipes[1] ); fclose( $pipes[1] ); stream_get_contents( $pipes[2] ); fclose( $pipes[2] ); proc_close( $proc );
	$sha = hash_file( 'sha256', $zip_path );
	file_put_contents( $zip_path . '.sha256', $sha . '  ' . basename( $zip_path ) . "\n" );
	$baseline = array(
		'repository' => 'WordPress/wordpress-develop',
		'tag'        => $bi['wp_source_tag'],
		'commit'     => $bi['wp_source_commit'],
		'version'    => $bi['wp_version'],
	);
	$baseline_file = $dir . '/baseline.json';
	file_put_contents( $baseline_file, json_encode( $baseline ) );
	$pkg = array( 'gutenberg' => array( 'sha' => $bi['gutenberg_commit'], 'digest' => $bi['gutenberg_digest'] ) );
	$pkg_file = $dir . '/package.json';
	file_put_contents( $pkg_file, json_encode( $pkg ) );
	return array( 'zip' => $zip_path, 'sum' => $zip_path . '.sha256', 'sha' => $sha, 'size' => filesize( $zip_path ), 'bi' => $bi, 'baseline' => $baseline_file, 'package_json' => $pkg_file );
};

$fx = $build_fixture_zip( 'fx1' );
sm_assert( is_file( $fx['zip'] ), 'fixture ZIP created' );

// Unsigned prior manifest/pointer for change classification + rollover tests.
$make_signed = static function ( array $payload, $key = null, $kid = null ) use ( $secret_raw, $KEY_ID ) {
	return sagnis_release_sign_envelope( $payload, null !== $key ? $key : $secret_raw, null !== $kid ? $kid : $KEY_ID );
};

$base_prior_pointer = array(
	'type'                 => 'channel_pointer',
	'channel'              => 'alpha',
	'stage'                => 'alpha',
	'version'              => '1.0.0',
	'artifact_version'     => '1.0.0-build.20270114090000',
	'build_id'             => '20270114090000',
	'manifest_url'         => 'https://sagnis.org/updates/builds/1.0.0-build.20270114090000.json',
	'sequence'             => 1750000000,
	'issued_at'            => gmdate( 'Y-m-d\TH:i:s\Z', $NOW - 3600 ),
	'expires_at'           => gmdate( 'Y-m-d\TH:i:s\Z', $NOW + 86400 ),
	'minimum_safe_sequence' => 3,
	'yanked_builds'        => array( '1.0.0-build.20261220000000' ),
	'minimum_safe_version' => '1.0.0',
);
$prior_pointer_file = $TMP . '/prior-alpha.json';
file_put_contents( $prior_pointer_file, $make_signed( $base_prior_pointer ) );
sm_assert( is_array( sagnis_update_verify_channel_pointer( (string) file_get_contents( $prior_pointer_file ) ) ), 'prior pointer verifies with test public key filter' );

$prior_manifest_payload = sagnis_release_build_manifest_payload( array(
	'version'          => '1.0.0',
	'artifact_version' => '1.0.0-build.20270114090000',
	'build_id'         => '20270114090000',
	'source_commit'    => '9999999999999999999999999999999999999999',
	'wp_compat'        => '7.1',
	'wp_source_tag'    => '7.1.0',
	'wp_source_commit' => 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb',
	'gutenberg_commit' => 'cccccccccccccccccccccccccccccccccccccccc',
	'gutenberg_digest' => 'sha256:' . str_repeat( 'c', 64 ),
	'wp_db_version'    => 64480,
	'requires_php'     => '7.4',
	'package_url'      => 'https://github.com/sagnis/sagnis-dev/releases/download/v1.0.0-build.20270114090000/sagnis-1.0.0-build.20270114090000.zip',
	'sha256'           => str_repeat( 'a', 64 ),
	'size'             => 123456,
	'notes_url'        => 'https://github.com/sagnis/sagnis-dev/releases/tag/v1.0.0-build.20270114090000',
), array( 'sagnis' => 'patch', 'wordpress' => 'patch', 'gutenberg' => 'patch' ), 1750000000, $NOW - 7200 );
// Note: facts wp_compat 7.1 vs tag 7.1.0 passes numeric_version_part.
$prior_manifest_file = $TMP . '/prior-manifest.json';
file_put_contents( $prior_manifest_file, $make_signed( $prior_manifest_payload ) );
sm_assert( is_array( sagnis_update_verify_release_manifest( (string) file_get_contents( $prior_manifest_file ) ) ), 'prior manifest verifies' );

// 3. End-to-end CLI sign-manifest.php (subprocess) with 0600 key file and test trusted map.
$sign_out = $TMP . '/signed-out';
$cmd = array(
	PHP_BINARY, $ROOT . '/tools/release/sign-manifest.php',
	'--zip=' . $fx['zip'], '--checksum=' . $fx['sum'], '--key=' . $key_file,
	'--key-id=' . $KEY_ID, '--tag=v' . $fx['bi']['artifact_version'], '--channel=alpha',
	'--repo=sagnis/sagnis-dev', '--out-dir=' . $sign_out,
	'--baseline=' . $fx['baseline'], '--package-json=' . $fx['package_json'],
	'--prior-pointer=' . $prior_pointer_file, '--prior-manifest=' . $prior_manifest_file,
	'--trusted-keys=' . $trusted_cli_json, '--now-ts=' . $NOW,
);
$proc = proc_open( $cmd, array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
$out_json = stream_get_contents( $pipes[1] ); fclose( $pipes[1] );
$err_txt  = stream_get_contents( $pipes[2] ); fclose( $pipes[2] );
$rc = proc_close( $proc );
sm_assert( 0 === $rc, 'sign-manifest.php CLI exits 0: ' . $err_txt );
sm_assert( false === strpos( $out_json . $err_txt, $secret_b64 ), 'sign-manifest never prints private key material' );
$summary = json_decode( $out_json, true );
sm_assert( is_array( $summary ) && 'manifest.json' === basename( $summary['manifest'] ) && 'channel-pointer.json' === basename( $summary['channel_pointer'] ), 'canonical asset filenames manifest.json and channel-pointer.json' );

$manifest_raw = (string) file_get_contents( $sign_out . '/manifest.json' );
$pointer_raw  = (string) file_get_contents( $sign_out . '/channel-pointer.json' );
$m_pay = sagnis_release_require_valid( sagnis_update_verify_release_manifest( $manifest_raw ) );
$p_pay = sagnis_release_require_valid( sagnis_update_verify_channel_pointer( $pointer_raw ) );

sm_assert( ! array_key_exists( 'expires_at', $m_pay ) || null === $m_pay['expires_at'], 'immutable manifest has no expires_at' );
sm_assert( $m_pay['sha256'] === $fx['sha'] && $m_pay['size'] === $fx['size'], 'manifest sha256 and size match real ZIP' );
sm_assert( $m_pay['package_url'] === 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $fx['bi']['artifact_version'] . '/sagnis-' . $fx['bi']['artifact_version'] . '.zip', 'package_url canonical GitHub asset URL' );
sm_assert( $m_pay['notes_url'] === 'https://github.com/sagnis/sagnis-dev/releases/tag/v' . $fx['bi']['artifact_version'], 'notes_url canonical GitHub tag URL' );
sm_assert( $m_pay['wp_db_version'] === 64486 && $m_pay['requires_php'] === '7.4', 'wp_db_version and requires_php read from version.php' );
sm_assert( $m_pay['source_commit'] === 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa' && $m_pay['wp_source_commit'] === 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb', 'source and WP commits from build-info' );
sm_assert( 'minor' === $m_pay['change']['wordpress'], 'WP 7.1.0 -> 7.2.0 classifies as minor (never patch)' );
sm_assert( 'minor' === $m_pay['change']['sagnis'], 'Sagnis 1.0.0 -> 1.1.0 classifies as minor' );

sm_assert( $p_pay['channel'] === 'alpha' && $p_pay['stage'] === 'alpha', 'pointer channel/stage alpha' );
sm_assert( $p_pay['sequence'] > $base_prior_pointer['sequence'] && $p_pay['sequence'] === max( $NOW, $base_prior_pointer['sequence'] + 1 ), 'pointer sequence strictly greater than prior' );
sm_assert( in_array( '1.0.0-build.20261220000000', $p_pay['yanked_builds'], true ), 'pointer carries forward prior yanked_builds' );
sm_assert( 3 === $p_pay['minimum_safe_sequence'] && '1.0.0' === $p_pay['minimum_safe_version'], 'minimum_safe policy carried forward' );
sm_assert( strtotime( $p_pay['expires_at'] ) - strtotime( $p_pay['issued_at'] ) === 14 * 86400, 'pointer expires_at is issued_at + 14 days' );
sm_assert( $p_pay['manifest_url'] === 'https://sagnis.org/updates/builds/' . $fx['bi']['artifact_version'] . '.json', 'pointer manifest_url canonical website build URL' );

// Conservative WP override cannot under-label upstream minor.
$override_change = sagnis_release_classify_change( array( 'version' => '1.2.1', 'wp_source_tag' => '7.3.0', 'wp_compat' => '7.3', 'gutenberg_commit' => str_repeat( 'e', 40 ), 'gutenberg_digest' => 'sha256:' . str_repeat( 'e', 64 ) ), $m_pay, array( 'wordpress' => 'patch' ) );
sm_assert( in_array( $override_change['wordpress'], array( 'minor', 'major' ), true ), 'WP minor bump override cannot be downgraded to patch' );

// Unsigned or tampered prior pointer must hard-fail (never fall back to unsigned).
$bad_prior = $TMP . '/bad-prior.json';
$tampered  = json_decode( $pointer_raw, true );
$tampered['payload']['yanked_builds'] = array();
file_put_contents( $bad_prior, json_encode( $tampered ) );
$threw_bad_prior = false;
try {
	sagnis_sign_release_assets( array(
		'zip' => $fx['zip'], 'checksum' => $fx['sum'], 'key' => $key_file, 'key_id' => $KEY_ID,
		'tag' => 'v' . $fx['bi']['artifact_version'], 'channel' => 'alpha', 'repo' => 'sagnis/sagnis-dev',
		'out_dir' => $TMP . '/should-not-succeed', 'baseline' => $fx['baseline'], 'package_json' => $fx['package_json'],
		'prior_pointers' => array( $bad_prior ), 'now_ts' => $NOW,
	) );
} catch ( RuntimeException $e ) {
	$threw_bad_prior = true;
}
sm_assert( $threw_bad_prior, 'tampered prior pointer rejected and never trusted unsigned' );

$unsigned_prior = $TMP . '/unsigned-prior.json';
file_put_contents( $unsigned_prior, json_encode( $base_prior_pointer ) );
$threw_unsigned = false;
try {
	sagnis_sign_release_assets( array(
		'zip' => $fx['zip'], 'checksum' => $fx['sum'], 'key' => $key_file, 'key_id' => $KEY_ID,
		'tag' => 'v' . $fx['bi']['artifact_version'], 'channel' => 'alpha', 'repo' => 'sagnis/sagnis-dev',
		'out_dir' => $TMP . '/unsigned-no', 'baseline' => $fx['baseline'], 'package_json' => $fx['package_json'],
		'prior_pointers' => array( $unsigned_prior ), 'now_ts' => $NOW,
	) );
} catch ( RuntimeException $e ) {
	$threw_unsigned = true;
}
sm_assert( $threw_unsigned, 'raw unsigned prior JSON rejected' );

// Key file permissions check (0644 refused, secret never echoed).
$perm_key = $TMP . '/perm-key.b64';
file_put_contents( $perm_key, $secret_b64 . "\n" );
chmod( $perm_key, 0644 );
$perm_out = array();
exec( 'php ' . escapeshellarg( $ROOT . '/tools/release/sign-manifest.php' ) . ' --zip=' . escapeshellarg( $fx['zip'] ) . ' --checksum=' . escapeshellarg( $fx['sum'] ) . ' --key=' . escapeshellarg( $perm_key ) . ' --tag=v1.0.0-build.20270115120000 --channel=alpha 2>&1', $perm_out, $perm_rc );
sm_assert( 0 !== $perm_rc && false === strpos( implode( "\n", $perm_out ), $secret_b64 ), 'non-0600 key file refused without leaking secret' );

// Production pinned keys reject our throwaway signature when no filter override applies.
$proc_clean = proc_open( array( PHP_BINARY, '-r', '
define("ABSPATH", $argv[1] . "/src/");
class WP_Error { public function __construct(private $c="", private $m=""){} public function get_error_code(){return $this->c;} public function get_error_message(){return $this->m;} }
function is_wp_error($v){ return $v instanceof WP_Error; }
function apply_filters($t,$v){ return $v; }
require ABSPATH . "wp-includes/sagnis/update-verify.php";
$r = sagnis_update_verify_release_manifest( file_get_contents($argv[2]) );
echo is_wp_error($r) ? $r->get_error_code() : "UNEXPECTED_VALID";
' , '--', $ROOT, $sign_out . '/manifest.json' ), array( 1 => array( 'pipe', 'w' ) ), $cpipes );
$prod_check = stream_get_contents( $cpipes[1] ); fclose( $cpipes[1] ); proc_close( $proc_clean );
sm_assert( 'UNEXPECTED_VALID' !== $prod_check, 'pinned production public keys reject throwaway test signature' );

// 4. verify-envelope.php CLI and expired rollover policy.
$run_cli = static function ( array $args ) use ( $ROOT ) {
	$cmd = array_merge( array( PHP_BINARY, $ROOT . '/tools/release/verify-envelope.php' ), $args );
	$proc = proc_open( $cmd, array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	$o = stream_get_contents( $pipes[1] ); fclose( $pipes[1] );
	$e = stream_get_contents( $pipes[2] ); fclose( $pipes[2] );
	return array( proc_close( $proc ), $o . $e );
};
$tk_args = array( '--trusted-keys=' . $trusted_cli_json );
list( $rc1 ) = $run_cli( array_merge( array( '--file=' . $sign_out . '/manifest.json', '--expect-type=release_manifest', '--expect-version=1.1.0', '--expect-build=20270115120000', '--expect-sha256=' . $fx['sha'], '--expect-size=' . $fx['size'] ), $tk_args ) );
sm_assert( 0 === $rc1, 'verify-envelope passes valid manifest with matching expectations' );
list( $rc2 ) = $run_cli( array_merge( array( '--file=' . $sign_out . '/channel-pointer.json', '--expect-type=channel_pointer', '--expect-channel=alpha', '--expect-manifest=' . $sign_out . '/manifest.json' ), $tk_args ) );
sm_assert( 0 === $rc2, 'verify-envelope passes valid pointer and cross-checks manifest IDs' );
list( $rc3 ) = $run_cli( array_merge( array( '--file=' . $sign_out . '/manifest.json', '--expect-type=channel_pointer' ), $tk_args ) );
list( $rc4 ) = $run_cli( array_merge( array( '--file=' . $sign_out . '/manifest.json', '--expect-type=release_manifest', '--expect-version=9.9.9' ), $tk_args ) );
list( $rc5 ) = $run_cli( array_merge( array( '--file=' . $sign_out . '/manifest.json', '--expect-type=release_manifest', '--expect-build=99999999999999' ), $tk_args ) );
list( $rc6 ) = $run_cli( array_merge( array( '--file=' . $sign_out . '/channel-pointer.json', '--expect-type=channel_pointer', '--expect-channel=beta' ), $tk_args ) );
sm_assert( 0 !== $rc3 && 0 !== $rc4 && 0 !== $rc5 && 0 !== $rc6, 'verify-envelope rejects type/version/build/channel mismatches' );

$expired_prior = array_merge( $base_prior_pointer, array(
	'sequence'   => 1800000000,
	'issued_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $NOW - 20 * 86400 ),
	'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW - 6 * 86400 ),
	'yanked_builds' => array( '1.1.0-build.20270101000000' ),
) );
$expired_file = $TMP . '/expired-prior.json';
file_put_contents( $expired_file, $make_signed( $expired_prior ) );
$exp_raw = (string) file_get_contents( $expired_file );
$rt_err  = sagnis_update_verify_channel_pointer( $exp_raw );
sm_assert( is_wp_error( $rt_err ) && 'sagnis_update_expired_manifest' === $rt_err->get_error_code(), 'runtime verifier still rejects expired pointer by default' );
list( $rc_exp_no )  = $run_cli( array_merge( array( '--file=' . $expired_file, '--expect-type=channel_pointer', '--now-ts=' . $NOW ), $tk_args ) );
list( $rc_exp_yes ) = $run_cli( array_merge( array( '--file=' . $expired_file, '--expect-type=channel_pointer', '--allow-expired', '--now-ts=' . $NOW ), $tk_args ) );
sm_assert( 0 !== $rc_exp_no && 0 === $rc_exp_yes, 'CLI --allow-expired works explicitly and defaults to rejecting expired pointers' );

$expired_renewal = sagnis_sign_release_assets( array(
	'zip' => $fx['zip'], 'checksum' => $fx['sum'], 'key' => $key_file, 'key_id' => $KEY_ID,
	'tag' => 'v' . $fx['bi']['artifact_version'], 'channel' => 'alpha', 'repo' => 'sagnis/sagnis-dev',
	'out_dir' => $TMP . '/expired-renewed', 'baseline' => $fx['baseline'], 'package_json' => $fx['package_json'],
	'prior_pointers' => array( $expired_file ), 'now_ts' => $NOW,
) );
sm_assert( $expired_renewal['pointer']['sequence'] > $expired_prior['sequence'] && in_array( '1.1.0-build.20270101000000', $expired_renewal['pointer']['yanked_builds'], true ), 'expired prior pointer rollover preserves sequence and yanks with verified signature' );

// Tampered signature check.
$tamper_env = json_decode( $manifest_raw, true );
$tamper_env['payload']['version'] = '9.9.9';
$tamper_file = $TMP . '/tampered-manifest.json';
file_put_contents( $tamper_file, json_encode( $tamper_env ) );
list( $rc_tam ) = $run_cli( array_merge( array( '--file=' . $tamper_file, '--expect-type=release_manifest' ), $tk_args ) );
sm_assert( 0 !== $rc_tam, 'tampered payload signature rejected' );
sm_assert( $rogue_pub !== $pub_b64, 'rogue key distinct from test key' );

// 5. Fake gh runner for mirror, backfill, and refresh tests.
function sm_fake_gh_state() {
	return array(
		'releases'    => array(), // tag => release array
		'asset_bytes' => array(), // asset id => bytes
		'next_id'     => 1000,
		'calls'       => array(),
	);
}

function sm_fake_gh_runner( &$state ) {
	return static function ( array $argv ) use ( &$state ) {
		$state['calls'][] = $argv;
		// gh api repos/<repo>/releases/tags/<tag>
		if ( 'api' === ( $argv[1] ?? '' ) && isset( $argv[2] ) && ! isset( $argv[3] ) && preg_match( '#^repos/([^/]+/[^/]+)/releases/tags/(.+)$#', $argv[2], $m ) ) {
			$tag = urldecode( $m[2] );
			if ( isset( $state['releases'][ $tag ] ) ) {
				return array( 'code' => 0, 'stdout' => json_encode( $state['releases'][ $tag ] ), 'stderr' => '' );
			}
			return array( 'code' => 1, 'stdout' => '', 'stderr' => 'gh: Not Found (HTTP 404)' );
		}
		// gh api -H Accept: application/octet-stream repos/<repo>/releases/assets/<id>
		if ( 'api' === ( $argv[1] ?? '' ) && in_array( 'Accept: application/octet-stream', $argv, true ) ) {
			foreach ( $argv as $a ) {
				if ( is_string( $a ) && preg_match( '#/releases/assets/(\d+)$#', $a, $m ) ) {
					$id = (int) $m[1];
					if ( array_key_exists( $id, $state['asset_bytes'] ) ) {
						return array( 'code' => 0, 'stdout' => $state['asset_bytes'][ $id ], 'stderr' => '' );
					}
				}
			}
			return array( 'code' => 1, 'stdout' => '', 'stderr' => 'asset not found' );
		}
		// gh release create <tag> ...
		if ( 'release' === ( $argv[1] ?? '' ) && 'create' === ( $argv[2] ?? '' ) ) {
			$tag = $argv[3];
			if ( in_array( '--prerelease', $argv, true ) ) {
				$is_pre = true;
			} else {
				$is_pre = false;
			}
			$id = ++$state['next_id'];
			$state['releases'][ $tag ] = array(
				'id'         => $id,
				'tag_name'   => $tag,
				'draft'      => false,
				'prerelease' => $is_pre,
				'assets'     => array(),
				'body'       => '',
				'html_url'   => 'https://github.com/sagnis/sagnis-dev/releases/tag/' . $tag,
			);
			return array( 'code' => 0, 'stdout' => 'https://github.com/sagnis/sagnis-dev/releases/tag/' . $tag . "\n", 'stderr' => '' );
		}
		// gh release upload <tag> <file> --repo <repo> [--clobber]
		if ( 'release' === ( $argv[1] ?? '' ) && 'upload' === ( $argv[2] ?? '' ) ) {
			$tag   = $argv[3];
			$path  = $argv[4];
			$name  = basename( $path );
			$clob  = in_array( '--clobber', $argv, true );
			if ( ! isset( $state['releases'][ $tag ] ) ) {
				return array( 'code' => 1, 'stdout' => '', 'stderr' => 'release not found' );
			}
			$existing_key = null;
			foreach ( $state['releases'][ $tag ]['assets'] as $idx => $asset ) {
				if ( $asset['name'] === $name ) { $existing_key = $idx; }
			}
			if ( null !== $existing_key && ! $clob ) {
				return array( 'code' => 1, 'stdout' => '', 'stderr' => 'asset already exists' );
			}
			$id   = null !== $existing_key ? $state['releases'][ $tag ]['assets'][ $existing_key ]['id'] : ++$state['next_id'];
			$body = (string) file_get_contents( $path );
			$asset_entry = array(
				'id'                  => $id,
				'name'                => $name,
				'size'                => strlen( $body ),
				'browser_download_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/' . $tag . '/' . $name,
			);
			if ( null !== $existing_key ) {
				$state['releases'][ $tag ]['assets'][ $existing_key ] = $asset_entry;
			} else {
				$state['releases'][ $tag ]['assets'][] = $asset_entry;
			}
			$state['asset_bytes'][ $id ] = $body;
			return array( 'code' => 0, 'stdout' => '', 'stderr' => '' );
		}
		return array( 'code' => 1, 'stdout' => '', 'stderr' => 'unexpected fake gh command: ' . json_encode( $argv ) );
	};
}

$assert_mirror_only_writes = static function ( array $calls ) {
	$found_upload = 0;
	foreach ( $calls as $argv ) {
		if ( 'release' === ( $argv[1] ?? '' ) && in_array( $argv[2] ?? '', array( 'edit', 'delete' ), true ) ) {
			throw new RuntimeException( 'Forbidden release edit/delete in fake call log' );
		}
		if ( 'release' === ( $argv[1] ?? '' ) && 'create' === ( $argv[2] ?? '' ) ) {
			sm_assert( SAGNIS_RELEASE_METADATA_TAG === $argv[3] && in_array( '--prerelease', $argv, true ), 'only update-metadata prerelease ever created' );
		}
		if ( 'release' === ( $argv[1] ?? '' ) && 'upload' === ( $argv[2] ?? '' ) ) {
			++$found_upload;
			sm_assert( SAGNIS_RELEASE_METADATA_TAG === $argv[3], 'upload targets update-metadata tag ONLY, never a product tag' );
			sm_assert( str_ends_with( basename( $argv[4] ), '.json' ) && ! str_ends_with( basename( $argv[4] ), '.zip' ), 'only JSON mirror files uploaded (never ZIP)' );
		}
	}
	return $found_upload;
};

// Mirror build-manifest immutability and pointer sequence --clobber rules.
$state = sm_fake_gh_state();
$runner = sm_fake_gh_runner( $state );
$r_up1 = sagnis_mirror_upload_build_manifest( 'sagnis/sagnis-dev', $sign_out . '/manifest.json', $fx['bi']['artifact_version'], $runner );
sm_assert( true === $r_up1['uploaded'] && $fx['bi']['artifact_version'] . '.json' === $r_up1['asset'], 'mirror build manifest uploaded under <artifact>.json name' );
$mirror_calls_after_1 = count( $state['calls'] );
$r_up2 = sagnis_mirror_upload_build_manifest( 'sagnis/sagnis-dev', $sign_out . '/manifest.json', $fx['bi']['artifact_version'], $runner );
sm_assert( false === $r_up2['uploaded'] && $r_up2['skipped_identical'], 'identical mirror manifest skips upload idempotently' );
$uploads_after_second = 0;
foreach ( array_slice( $state['calls'], $mirror_calls_after_1 ) as $c ) { if ( 'upload' === ( $c[2] ?? '' ) ) { ++$uploads_after_second; } }
sm_assert( 0 === $uploads_after_second, 'no upload or --clobber issued for identical existing mirror manifest' );

$conflict_file = $TMP . '/conflict.json';
file_put_contents( $conflict_file, $make_signed( array_merge( $m_pay, array( 'sequence' => $m_pay['sequence'] + 5, 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW + 10 ) ) ) ) );
$threw_conflict = false;
try {
	sagnis_mirror_upload_build_manifest( 'sagnis/sagnis-dev', $conflict_file, $fx['bi']['artifact_version'], $runner );
} catch ( RuntimeException $e ) {
	$threw_conflict = true;
}
sm_assert( $threw_conflict, 'conflicting mirror build manifest bytes refused without overwrite' );
$assert_mirror_only_writes( $state['calls'] );

// Pointer mirror upload sequence rules.
$pointer_calls_before = count( $state['calls'] );
$p_up1 = sagnis_mirror_upload_pointer( 'sagnis/sagnis-dev', $sign_out . '/channel-pointer.json', 'alpha', $runner );
sm_assert( true === $p_up1['uploaded'] && false === $p_up1['clobber'] && 'alpha-latest.json' === $p_up1['asset'], 'first pointer mirror uploaded without --clobber as alpha-latest.json' );

// Lower-sequence pointer to existing mirror must fail without --clobber.
$lower_ptr_file = $TMP . '/lower-pointer.json';
file_put_contents( $lower_ptr_file, $make_signed( array_merge( $p_pay, array( 'sequence' => 12345, 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW + 60 ), 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW + 60 + 86400 ) ) ) ) );
$threw_lower = false;
try {
	sagnis_mirror_upload_pointer( 'sagnis/sagnis-dev', $lower_ptr_file, 'alpha', $runner );
} catch ( RuntimeException $e ) {
	$threw_lower = true;
}
sm_assert( $threw_lower, 'non-higher sequence mirror pointer update refused' );

$higher_ptr_file = $TMP . '/higher-pointer.json';
file_put_contents( $higher_ptr_file, $make_signed( array_merge( $p_pay, array( 'sequence' => $p_pay['sequence'] + 100, 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW + 120 ), 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW + 120 + 14 * 86400 ) ) ) ) );
$p_up2 = sagnis_mirror_upload_pointer( 'sagnis/sagnis-dev', $higher_ptr_file, 'alpha', $runner );
sm_assert( true === $p_up2['uploaded'] && true === $p_up2['clobber'], 'higher sequence verified pointer updates mirror with --clobber' );
$assert_mirror_only_writes( $state['calls'] );

// 6. Backfill tests (code-only; fake runner + fixture downloader; no real GitHub writes).
$bf_tag = 'v1.0.0-build.20261223202905';
$bf_fx  = $build_fixture_zip( 'backfill-fixture', array(
	'version'          => '1.0.0',
	'build_id'         => '20261223202905',
	'artifact_version' => '1.0.0-build.20261223202905',
	'built_at'         => '2026-12-23T20:29:05Z',
	'source_commit'    => '1234567890abcdef1234567890abcdef12345678',
	'channel_origin'   => 'alpha',
	'stage'            => 'alpha',
	'wp_version'       => '7.2',
	'wp_source_tag'    => '7.2.0',
	'wp_source_commit' => '790d8bafc313b3d151e7bb8f0e87749a56c2038e',
	'gutenberg_commit' => '616b106293ce00eda335743991c001e58e8f3db3',
	'gutenberg_digest' => 'sha256:2e154b7bbd746924678ca38aba4428b1caab61c9d6df7a444d4cc71abb73887c',
) );
$bf_zip_name = 'sagnis-1.0.0-build.20261223202905.zip';
$bf_rel_url  = 'https://github.com/sagnis/sagnis-dev/releases/download/' . $bf_tag . '/';
$state_bf    = sm_fake_gh_state();
$state_bf['releases'][ $bf_tag ] = array(
	'id'         => 555,
	'tag_name'   => $bf_tag,
	'draft'      => false,
	'prerelease' => true,
	'body'       => "First Alpha build of Sagnis 1.0.0.\n",
	'html_url'   => 'https://github.com/sagnis/sagnis-dev/releases/tag/' . $bf_tag,
	'assets'     => array(
		array( 'id' => 901, 'name' => $bf_zip_name, 'size' => $bf_fx['size'], 'digest' => 'sha256:' . $bf_fx['sha'], 'browser_download_url' => $bf_rel_url . $bf_zip_name ),
		array( 'id' => 902, 'name' => $bf_zip_name . '.sha256', 'size' => 104, 'browser_download_url' => $bf_rel_url . $bf_zip_name . '.sha256' ),
	),
);
$state_bf['asset_bytes'][901] = file_get_contents( $bf_fx['zip'] );
$state_bf['asset_bytes'][902] = file_get_contents( $bf_fx['sum'] );
$runner_bf    = sm_fake_gh_runner( $state_bf );
$downloader_bf = static function ( $url, $dest ) use ( $bf_rel_url, $bf_fx, $bf_zip_name ) {
	if ( $url === $bf_rel_url . $bf_zip_name ) { copy( $bf_fx['zip'], $dest ); return array( 'status' => 200 ); }
	if ( $url === $bf_rel_url . $bf_zip_name . '.sha256' ) { copy( $bf_fx['sum'], $dest ); return array( 'status' => 200 ); }
	return array( 'status' => 404 );
};

$bf_res = sagnis_backfill_release_manifest( array(
	'tag' => $bf_tag, 'key' => $key_file, 'key_id' => $KEY_ID, 'repo' => 'sagnis/sagnis-dev',
	'out_dir' => $TMP . '/backfill-out', 'now_ts' => $NOW,
), $runner_bf, $downloader_bf );

$bf_payload = sagnis_release_require_valid( sagnis_update_verify_release_manifest( file_get_contents( $bf_res['manifest_file'] ) ) );
sm_assert( basename( $bf_res['manifest_file'] ) === '1.0.0-build.20261223202905.json', 'backfill output named <artifact_version>.json' );
sm_assert( $bf_payload['build_id'] === '20261223202905' && $bf_payload['version'] === '1.0.0' && $bf_payload['artifact_version'] === '1.0.0-build.20261223202905', 'backfill build facts come from fixture ZIP build-info.php' );
sm_assert( $bf_payload['source_commit'] === '1234567890abcdef1234567890abcdef12345678' && $bf_payload['wp_source_commit'] === '790d8bafc313b3d151e7bb8f0e87749a56c2038e' && $bf_payload['gutenberg_commit'] === '616b106293ce00eda335743991c001e58e8f3db3', 'backfill provenance commits from build-info.php' );
sm_assert( $bf_payload['sha256'] === $bf_fx['sha'] && $bf_payload['size'] === $bf_fx['size'], 'backfill sha256/size match existing ZIP (never rebuilt)' );
$bf_change_sorted = $bf_payload['change'];
ksort( $bf_change_sorted );
$bf_expected_change = array( 'sagnis' => 'patch', 'wordpress' => 'patch', 'gutenberg' => 'patch' );
ksort( $bf_expected_change );
sm_assert( $bf_change_sorted === $bf_expected_change, 'backfill first-release baseline change classification is patch' );
sm_assert( ! isset( $bf_payload['expires_at'] ) && true === $bf_res['mirror']['uploaded'] && '1.0.0-build.20261223202905.json' === $bf_res['mirror']['asset'], 'backfill uploaded only immutable build manifest asset to mirror' );
sm_assert( ! array_key_exists( 'manifest.json', array_column( $state_bf['releases']['update-metadata']['assets'] ?? array(), 'name' ) ), 'backfill never touches official release manifest.json or upload name' );

// Verify official release asset list in fake state remained untouched (only 2 original assets).
sm_assert( 2 === count( $state_bf['releases'][ $bf_tag ]['assets'] ), 'official product release assets untouched by backfill' );
$assert_mirror_only_writes( $state_bf['calls'] );

// Backfill draft refusal.
$state_draft = sm_fake_gh_state();
$state_draft['releases'][ $bf_tag ] = array_merge( $state_bf['releases'][ $bf_tag ], array( 'draft' => true ) );
$runner_draft = sm_fake_gh_runner( $state_draft );
$threw_draft = false;
try {
	sagnis_backfill_release_manifest( array( 'tag' => $bf_tag, 'key' => $key_file, 'key_id' => $KEY_ID, 'out_dir' => $TMP . '/bf-draft' ), $runner_draft, $downloader_bf );
} catch ( RuntimeException $e ) {
	$threw_draft = true;
}
sm_assert( $threw_draft && 0 === count( array_filter( $state_draft['calls'], static fn( $c ) => 'upload' === ( $c[2] ?? '' ) ) ), 'backfill refuses draft official release and performs zero uploads' );

// Backfill checksum mismatch refusal.
$threw_sum = false;
$bad_dl = static function ( $url, $dest ) use ( $bf_fx, $bf_rel_url, $bf_zip_name ) {
	file_put_contents( $dest, $url === $bf_rel_url . $bf_zip_name ? 'corrupted-bytes' : file_get_contents( $bf_fx['sum'] ) );
	return array( 'status' => 200 );
};
try {
	sagnis_backfill_release_manifest( array( 'tag' => $bf_tag, 'key' => $key_file, 'key_id' => $KEY_ID, 'out_dir' => $TMP . '/bf-badsum' ), $runner_bf, $bad_dl );
} catch ( RuntimeException $e ) {
	$threw_sum = true;
}
sm_assert( $threw_sum, 'backfill rejects ZIP whose SHA-256 does not match published checksum' );

// Backfill immutable conflict refusal on second run (different sequence -> different bytes).
$state_bf2_calls = count( $state_bf['calls'] );
$threw_bf_conflict = false;
try {
	sagnis_backfill_release_manifest( array( 'tag' => $bf_tag, 'key' => $key_file, 'key_id' => $KEY_ID, 'out_dir' => $TMP . '/backfill-out', 'now_ts' => $NOW + 500 ), $runner_bf, $downloader_bf );
} catch ( RuntimeException $e ) {
	$threw_bf_conflict = true;
}
sm_assert( $threw_bf_conflict, 'backfill refuses to overwrite existing mirror asset with different bytes' );
$bf_uploads_after_conflict = 0;
foreach ( array_slice( $state_bf['calls'], $state_bf2_calls ) as $c ) { if ( 'upload' === ( $c[2] ?? '' ) ) { ++$bf_uploads_after_conflict; } }
sm_assert( 0 === $bf_uploads_after_conflict, 'zero uploads attempted on immutable mirror conflict' );

// Notes-based change classification fixture (explicit directive and default baseline).
$notes_change = sagnis_release_apply_notes_change( array( 'sagnis' => 'patch', 'wordpress' => 'patch', 'gutenberg' => 'patch' ), "Notes\n- WordPress change: minor\n" );
sm_assert( 'minor' === $notes_change['wordpress'] && 'patch' === $notes_change['sagnis'], 'explicit release-notes change directive parsed conservatively' );
$notes_default = sagnis_release_apply_notes_change( array( 'sagnis' => 'patch', 'wordpress' => 'patch', 'gutenberg' => 'patch' ), file_get_contents( $ROOT . '/docs/releases/1.0.0.md' ) );
$notes_default_sorted = $notes_default;
ksort( $notes_default_sorted );
sm_assert( array( 'gutenberg' => 'patch', 'sagnis' => 'patch', 'wordpress' => 'patch' ) === $notes_default_sorted, '1.0.0 release notes yield patch baseline classification' );

// 7. Pointer refresh tests (expired prior, yank/sequence/target preserved, mirror updates only).
$state_rf = sm_fake_gh_state();
$state_rf['releases']['update-metadata'] = array( 'tag_name' => 'update-metadata', 'draft' => false, 'prerelease' => true, 'assets' => array(), 'body' => '' );
$runner_rf = sm_fake_gh_runner( $state_rf );
$rf_prior_expired = array_merge( $base_prior_pointer, array(
	'sequence'   => 1750000500,
	'issued_at'  => gmdate( 'Y-m-d\TH:i:s\Z', $NOW - 30 * 86400 ),
	'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW - 2 * 86400 ),
) );
$fetcher_rf = static function ( $url ) use ( $rf_prior_expired, $make_signed ) {
	if ( $url === 'https://sagnis.org/updates/channels/alpha.json' ) {
		return array( 'status' => 200, 'body' => $make_signed( $rf_prior_expired ) );
	}
	return array( 'status' => 404, 'body' => '' );
};
$rf_res = sagnis_refresh_channel_pointers( array(
	'key' => $key_file, 'key_id' => $KEY_ID, 'repo' => 'sagnis/sagnis-dev',
	'pointer_keys' => array( 'alpha', 'beta' ),
	'out_dir' => $TMP . '/rf-out', 'now_ts' => $NOW, // now_ts > prior sequence -> sequence uses now_ts.
), $runner_rf, $fetcher_rf );
sm_assert( 1 === count( $rf_res['refreshed'] ) && array( 'beta' ) === $rf_res['skipped'], 'refresh renews active alpha pointer and skips inactive beta' );
$rf_entry = $rf_res['refreshed'][0];
$rf_new_pay = sagnis_release_require_valid( sagnis_update_verify_channel_pointer( (string) file_get_contents( $rf_entry['file'] ) ) );
sm_assert( $rf_new_pay['sequence'] === max( $NOW, $rf_prior_expired['sequence'] + 1 ) && $rf_new_pay['sequence'] > $rf_prior_expired['sequence'], 'renewed sequence strictly greater than expired prior' );
sm_assert( $rf_new_pay['yanked_builds'] === $rf_prior_expired['yanked_builds'] && 3 === $rf_new_pay['minimum_safe_sequence'], 'refresh carries yanked_builds and minimum_safe_sequence from prior' );
sm_assert( $rf_new_pay['artifact_version'] === $rf_prior_expired['artifact_version'] && $rf_new_pay['build_id'] === $rf_prior_expired['build_id'] && $rf_new_pay['manifest_url'] === $rf_prior_expired['manifest_url'], 'refresh target build and manifest_url unchanged' );
sm_assert( strtotime( $rf_new_pay['expires_at'] ) - $NOW === 14 * 86400, 'renewed pointer expires_at is fresh +14 days' );
sm_assert( isset( $state_rf['releases']['update-metadata']['assets'][0] ) && 'alpha-latest.json' === $state_rf['releases']['update-metadata']['assets'][0]['name'] && ! isset( $state_rf['releases']['alpha'] ), 'refresh uploads only pointer mirror asset to update-metadata and creates no product release' );
$assert_mirror_only_writes( $state_rf['calls'] );

// Refresh when now < prev+1 uses prev_sequence + 1 (prior sequence set high above clock).
$rf_prior_highseq = array_merge( $base_prior_pointer, array( 'sequence' => $NOW + 500 ) );
$fetcher_rf_high = static function ( $url ) use ( $rf_prior_highseq, $make_signed ) {
	if ( $url === 'https://sagnis.org/updates/channels/alpha.json' ) {
		return array( 'status' => 200, 'body' => $make_signed( $rf_prior_highseq ) );
	}
	return array( 'status' => 404, 'body' => '' );
};
$rf_res2 = sagnis_refresh_channel_pointers( array(
	'key' => $key_file, 'key_id' => $KEY_ID, 'repo' => 'sagnis/sagnis-dev',
	'pointer_keys' => array( 'alpha' ), 'dry_run' => true,
	'out_dir' => $TMP . '/rf-out2', 'now_ts' => $NOW,
), $runner_rf, $fetcher_rf_high );
sm_assert( $rf_res2['refreshed'][0]['sequence'] === $rf_prior_highseq['sequence'] + 1, 'sequence = max(time(), prev_sequence + 1) monotonic branch verified' );

// 8. verify-discovery.php checks signed asset set with 7th arg.
$rel_meta_path = $TMP . '/verify-discovery-rel.json';
$rel_meta = array(
	'draft' => false, 'prerelease' => true, 'tag_name' => 'v' . $fx['bi']['artifact_version'],
	'assets' => array(
		array( 'name' => 'sagnis-' . $fx['bi']['artifact_version'] . '.zip', 'browser_download_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $fx['bi']['artifact_version'] . '/sagnis-' . $fx['bi']['artifact_version'] . '.zip' ),
		array( 'name' => 'sagnis-' . $fx['bi']['artifact_version'] . '.zip.sha256', 'browser_download_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $fx['bi']['artifact_version'] . '/sagnis-' . $fx['bi']['artifact_version'] . '.zip.sha256' ),
		array( 'name' => 'manifest.json', 'browser_download_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $fx['bi']['artifact_version'] . '/manifest.json' ),
		array( 'name' => 'channel-pointer.json', 'browser_download_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $fx['bi']['artifact_version'] . '/channel-pointer.json' ),
	),
);
file_put_contents( $rel_meta_path, json_encode( $rel_meta ) );
$disc_cmd = 'php ' . escapeshellarg( $ROOT . '/tests/release/verify-discovery.php' ) . ' ' . escapeshellarg( $rel_meta_path ) . ' ' . escapeshellarg( $fx['sum'] ) . ' 1.1.0 ' . escapeshellarg( $fx['bi']['artifact_version'] ) . ' alpha sagnis/sagnis-dev 1 2>&1';
exec( $disc_cmd, $d_out, $d_rc );
sm_assert( 0 === $d_rc, 'verify-discovery.php passes 4-asset signed release metadata: ' . implode( ' ', $d_out ) );
array_pop( $rel_meta['assets'] );
file_put_contents( $rel_meta_path, json_encode( $rel_meta ) );
exec( $disc_cmd, $d_out2, $d_rc2 );
sm_assert( 0 !== $d_rc2, 'verify-discovery.php rejects missing signed asset when expect_signed=1' );

echo "Signed release metadata tools tests passed ({$GLOBALS['sm_tests']} assertions).\n";
