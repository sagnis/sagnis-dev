<?php
/**
 * Tests for #96 (6E): offline verify-manifest CLI and channel policy yank signer.
 *
 * Runs standalone via `php tests/sagnis/issue6e-tests.php` without npm install or
 * WordPress bootstrap. Uses throwaway Ed25519 keypairs only; never touches network.
 */

$repo_root = dirname( __DIR__, 2 );
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $repo_root . '/src/' );
}

$tmp = sys_get_temp_dir() . '/sagnis-issue6e-' . getmypid() . '-' . substr( md5( microtime() ), 0, 8 );
mkdir( $tmp, 0700, true );

register_shutdown_function( static function () use ( $tmp ) {
	if ( ! is_dir( $tmp ) ) { return; }
	$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $tmp, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
	foreach ( $it as $entry ) {
		if ( $entry->isLink() || $entry->isFile() ) { @unlink( $entry->getPathname() ); } else { @rmdir( $entry->getPathname() ); }
	}
	@rmdir( $tmp );
} );

require_once $repo_root . '/tools/release/verify-manifest-lib.php';
require_once $repo_root . '/tools/release/signing-lib.php';
require_once $repo_root . '/tools/release/update-channel-policy.php';

$tests_run = 0;
$t6e_assert = static function ( $cond, $message ) use ( &$tests_run ) {
	if ( ! $cond ) {
		fwrite( STDERR, "issue6e assertion failed: {$message}\n" );
		exit( 1 );
	}
	++$tests_run;
};

$keypair_a = sodium_crypto_sign_keypair();
$pub_a_b64 = base64_encode( sodium_crypto_sign_publickey( $keypair_a ) );
$sec_a     = sodium_crypto_sign_secretkey( $keypair_a );

$keypair_b = sodium_crypto_sign_keypair();
$pub_b_b64 = base64_encode( sodium_crypto_sign_publickey( $keypair_b ) );

$keypair_rec = sodium_crypto_sign_keypair();
$pub_rec_b64 = base64_encode( sodium_crypto_sign_publickey( $keypair_rec ) );
$sec_rec     = sodium_crypto_sign_secretkey( $keypair_rec );

$key_file_a = $tmp . '/primary-test-key.b64';
file_put_contents( $key_file_a, base64_encode( $sec_a ) . "\n" );
chmod( $key_file_a, 0600 );

$test_keys = array( 'sagnis-primary-2026' => $pub_a_b64 );

// Minimal valid release_manifest fixture fields (independent of product SAGNIS_VERSION).
$base_ver = '1.4.0';
$build_id = '20261224103000';
$artifact = $base_ver . '-build.' . $build_id;
$tag      = 'v' . $artifact;
$zip_bytes = 'fake-sagnis-zip-payload-for-offline-cli-tests-' . str_repeat( 'Z', 4096 );
$zip_file  = $tmp . '/sagnis-' . $artifact . '.zip';
file_put_contents( $zip_file, $zip_bytes );
$zip_sha = hash( 'sha256', $zip_bytes );

$make_manifest_payload = static function ( $overrides = array() ) use ( $base_ver, $build_id, $artifact, $tag, $zip_sha, $zip_bytes ) {
	$now = time() - 60;
	return array_merge( array(
		'type'             => 'release_manifest',
		'version'          => $base_ver,
		'artifact_version' => $artifact,
		'build_id'         => $build_id,
		'sequence'         => $now,
		'issued_at'        => gmdate( 'Y-m-d\TH:i:s\Z', $now ),
		'source_commit'    => str_repeat( 'a', 40 ),
		'wp_compat'        => '7.2',
		'wp_version'       => '7.2',
		'wp_source_tag'    => '7.2.0',
		'wp_source_commit' => '790d8bafc313b3d151e7bb8f0e87749a56c2038e',
		'gutenberg_commit' => str_repeat( 'b', 40 ),
		'gutenberg_digest' => 'sha256:' . str_repeat( 'c', 64 ),
		'wp_db_version'    => 64486,
		'requires_php'     => '7.4',
		'change'           => array( 'sagnis' => 'minor', 'wordpress' => 'none', 'gutenberg' => 'none' ),
		'package_url'      => 'https://github.com/sagnis/sagnis-dev/releases/download/' . $tag . '/sagnis-' . $artifact . '.zip',
		'sha256'           => $zip_sha,
		'size'             => strlen( $zip_bytes ),
		'notes_url'        => 'https://github.com/sagnis/sagnis-dev/releases/tag/' . $tag,
	), $overrides );
};

$sign_env = static function ( array $payload, $secret, $key_id = 'sagnis-primary-2026' ) {
	return json_encode( array(
		'schema_version' => 1,
		'key_id'         => $key_id,
		'payload'        => $payload,
		'signature'      => base64_encode( sodium_crypto_sign_detached( sagnis_update_canonical_json( $payload ), $secret ) ),
	), JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT ) . "\n";
};

$manifest_payload = $make_manifest_payload();
$manifest_file    = $tmp . '/manifest.json';
file_put_contents( $manifest_file, $sign_env( $manifest_payload, $sec_a ) );

// 1. Sodium availability & WP-style optionality classifier.
$t6e_assert( sagnis_update_sodium_available( true ), 'Ed25519 verification self-test passes via native sodium or sodium_compat fallback' );
$t6e_assert( 'none' !== sagnis_update_sodium_backend(), 'active sodium backend reported (native or polyfill)' );
$t6e_assert( 'polyfill' === sagnis_update_classify_sodium_backend( false, true, true ), 'bundled sodium_compat polyfill backend is supported (native extension not mandatory)' );
$t6e_assert( 'native' === sagnis_update_classify_sodium_backend( true, true, true ), 'native sodium extension backend classified as native' );

// 2. Pure callable success paths with injected test key map.
$r_ok = sagnis_verify_manifest_cli_main(
	array( $manifest_file, '--expect-version=' . $base_ver, '--expect-build=' . $build_id, '--check-zip=' . $zip_file ),
	$test_keys
);
$t6e_assert( true === $r_ok['ok'] && 0 === $r_ok['exit_code'] && null !== $r_ok['payload'], 'pure callable passes valid signature + version + build + ZIP size/SHA-256' );
$t6e_assert( str_contains( $r_ok['message'], 'OK release_manifest' ) && str_contains( $r_ok['message'], $artifact ), 'success message includes envelope type and exact artifact version' );

$r_space = sagnis_verify_manifest_cli_main( array( $manifest_file, '--expect-version', $base_ver, '--check-zip', $zip_file ), $test_keys );
$t6e_assert( true === $r_space['ok'], 'space-separated option values supported' );

$r_noopt = sagnis_verify_manifest_cli_main( array( $manifest_file ), $test_keys );
$t6e_assert( true === $r_noopt['ok'], 'manifest-only invocation verifies signature and schema without optional flags' );

// 3. Version/build mismatch and malformed expectations.
$r_wrong_ver = sagnis_verify_manifest_cli_main( array( $manifest_file, '--expect-version=1.4.1' ), $test_keys );
$t6e_assert( 1 === $r_wrong_ver['exit_code'] && str_contains( $r_wrong_ver['message'], 'Base version mismatch' ), 'wrong --expect-version fails with specific reason' );

$r_bad_ver = sagnis_verify_manifest_cli_main( array( $manifest_file, '--expect-version=1.4.0-alpha.1' ), $test_keys );
$t6e_assert( 1 === $r_bad_ver['exit_code'] && str_contains( $r_bad_ver['message'], 'X.Y.Z' ), 'prerelease-suffixed --expect-version rejected' );

$r_wrong_build = sagnis_verify_manifest_cli_main( array( $manifest_file, '--expect-build=20261224103001' ), $test_keys );
$t6e_assert( 1 === $r_wrong_build['exit_code'] && str_contains( $r_wrong_build['message'], 'Build ID mismatch' ), 'wrong --expect-build fails with specific reason' );

$r_bad_build = sagnis_verify_manifest_cli_main( array( $manifest_file, '--expect-build=12345' ), $test_keys );
$t6e_assert( 1 === $r_bad_build['exit_code'] && str_contains( $r_bad_build['message'], '14-digit' ), 'malformed --expect-build rejected' );

// 4. ZIP tampering (same-size content change and size change) and missing ZIP.
$bad_zip_same = $tmp . '/bad-same-size.zip';
file_put_contents( $bad_zip_same, substr_replace( $zip_bytes, 'Q', 10, 1 ) );
$r_zip_hash = sagnis_verify_manifest_cli_main( array( $manifest_file, '--check-zip=' . $bad_zip_same ), $test_keys );
$t6e_assert( 1 === $r_zip_hash['exit_code'] && str_contains( $r_zip_hash['message'], 'SHA-256 hash mismatch' ), 'same-size tampered ZIP fails hash_equals SHA-256 check' );

$bad_zip_size = $tmp . '/bad-size.zip';
file_put_contents( $bad_zip_size, substr( $zip_bytes, 0, -10 ) );
$r_zip_size = sagnis_verify_manifest_cli_main( array( $manifest_file, '--check-zip=' . $bad_zip_size ), $test_keys );
$t6e_assert( 1 === $r_zip_size['exit_code'] && str_contains( $r_zip_size['message'], 'ZIP size mismatch' ), 'truncated ZIP fails exact byte size check' );

$r_zip_missing = sagnis_verify_manifest_cli_main( array( $manifest_file, '--check-zip=' . $tmp . '/absent.zip' ), $test_keys );
$t6e_assert( 1 === $r_zip_missing['exit_code'] && str_contains( $r_zip_missing['message'], 'does not exist' ), 'missing --check-zip file fails cleanly' );

// 5. Signature, key, type, and schema failures.
$tampered_payload = array_merge( $manifest_payload, array( 'version' => '9.9.9' ) );
$tampered_file    = $tmp . '/tampered-payload.json';
file_put_contents( $tampered_file, $sign_env( $tampered_payload, $sec_a ) );
// Re-sign a different version string with valid signature to isolate version check, and raw tamper for signature:
$env_arr = json_decode( (string) file_get_contents( $manifest_file ), true );
$env_arr['payload']['version'] = '9.9.9';
$raw_tamper_file = $tmp . '/raw-tamper.json';
file_put_contents( $raw_tamper_file, json_encode( $env_arr ) );
$r_badsig = sagnis_verify_manifest_cli_main( array( $raw_tamper_file ), $test_keys );
$t6e_assert( 1 === $r_badsig['exit_code'] && str_contains( $r_badsig['message'], 'sagnis_update_bad_signature' ), 'tampered payload after signing fails signature check' );

$r_prod_key_reject = sagnis_verify_manifest_cli_main( array( $manifest_file ), null );
$t6e_assert( 1 === $r_prod_key_reject['exit_code'] && str_contains( $r_prod_key_reject['message'], 'sagnis_update_bad_signature' ), 'default (null override) uses pinned production key for sagnis-primary-2026 and rejects test-signed signature' );

$wrong_key_env = $tmp . '/wrong-signer-key.json';
file_put_contents( $wrong_key_env, $sign_env( $manifest_payload, sodium_crypto_sign_secretkey( $keypair_b ), 'sagnis-primary-2026' ) );
$r_wrong_signer = sagnis_verify_manifest_cli_main( array( $wrong_key_env ), $test_keys );
$t6e_assert( 1 === $r_wrong_signer['exit_code'] && str_contains( $r_wrong_signer['message'], 'sagnis_update_bad_signature' ), 'signature by wrong private key under matching key_id fails verification' );

$unknown_kid_file = $tmp . '/unknown-kid.json';
file_put_contents( $unknown_kid_file, $sign_env( $manifest_payload, $sec_a, 'attacker-key-2099' ) );
$r_unkid = sagnis_verify_manifest_cli_main( array( $unknown_kid_file ), $test_keys );
$t6e_assert( 1 === $r_unkid['exit_code'] && str_contains( $r_unkid['message'], 'sagnis_update_unknown_key' ), 'unknown key_id rejected even with extra keys merged only for pinned IDs' );

$malformed_file = $tmp . '/malformed.json';
file_put_contents( $malformed_file, '{"schema_version":1,"payload":' );
$r_malformed = sagnis_verify_manifest_cli_main( array( $malformed_file ), $test_keys );
$t6e_assert( 1 === $r_malformed['exit_code'] && str_contains( $r_malformed['message'], 'sagnis_update_invalid_json' ), 'malformed JSON rejected' );

$list_file = $tmp . '/list-envelope.json';
file_put_contents( $list_file, '["not","an","object"]' );
$r_list = sagnis_verify_manifest_cli_main( array( $list_file ), $test_keys );
$t6e_assert( 1 === $r_list['exit_code'] && str_contains( $r_list['message'], 'sagnis_update_invalid_envelope' ), 'JSON list envelope rejected' );

$ptr_payload = sagnis_release_build_pointer_payload(
	array( 'channel' => 'alpha', 'version' => $base_ver, 'artifact_version' => $artifact, 'build_id' => $build_id ),
	array( 'prev_sequence' => 100 )
);
$ptr_as_manifest_file = $tmp . '/pointer-not-manifest.json';
file_put_contents( $ptr_as_manifest_file, $sign_env( $ptr_payload, $sec_a ) );
$r_ptr_type = sagnis_verify_manifest_cli_main( array( $ptr_as_manifest_file ), $test_keys );
$t6e_assert( 1 === $r_ptr_type['exit_code'] && str_contains( $r_ptr_type['message'], 'sagnis_update_type_mismatch' ), 'channel_pointer payload rejected by release_manifest CLI (payload.type enforced)' );

// 6. File/argument errors and insecure override flags rejected.
$r_no_file = sagnis_verify_manifest_cli_main( array( $tmp . '/no-such-manifest.json' ), $test_keys );
$t6e_assert( 1 === $r_no_file['exit_code'] && str_contains( $r_no_file['message'], 'does not exist' ), 'non-existent manifest file fails cleanly' );

$empty_file = $tmp . '/empty.json';
file_put_contents( $empty_file, '' );
$r_empty = sagnis_verify_manifest_cli_main( array( $empty_file ), $test_keys );
$t6e_assert( 1 === $r_empty['exit_code'] && str_contains( $r_empty['message'], 'empty' ), 'empty manifest file fails cleanly' );

$r_no_args = sagnis_verify_manifest_cli_main( array(), $test_keys );
$t6e_assert( 1 === $r_no_args['exit_code'] && str_contains( $r_no_args['message'], 'Missing required' ), 'missing positional manifest argument fails with usage hint' );

$r_bad_flag = sagnis_verify_manifest_cli_main( array( $manifest_file, '--trusted-keys={"sagnis-primary-2026":"' . $pub_a_b64 . '"}' ), $test_keys );
$t6e_assert( 1 === $r_bad_flag['exit_code'] && str_contains( $r_bad_flag['message'], 'Unknown option' ) && false === strpos( $r_bad_flag['message'], $pub_a_b64 ), 'user-facing --trusted-keys override flag refused without echoing supplied key material' );

$r_env_flag = sagnis_verify_manifest_cli_main( array( $manifest_file, '--test-key=' . $tmp ), $test_keys );
$t6e_assert( 1 === $r_env_flag['exit_code'], '--test-key CLI flag refused' );

$r_empty_opt = sagnis_verify_manifest_cli_main( array( $manifest_file, '--expect-version=' ), $test_keys );
$t6e_assert( 1 === $r_empty_opt['exit_code'], 'empty option value refused' );

$r_extra_pos = sagnis_verify_manifest_cli_main( array( $manifest_file, 'extra.json' ), $test_keys );
$t6e_assert( 1 === $r_extra_pos['exit_code'], 'extra positional argument refused' );

$r_help = sagnis_verify_manifest_cli_main( array( '--help' ) );
$t6e_assert( 0 === $r_help['exit_code'] && str_contains( $r_help['message'], 'verify-manifest.php' ), '--help exits 0 with usage text' );

// 7. Real CLI binary subprocess tests (pinned keys only; no override flags/env exist).
$cli_bin = $repo_root . '/tools/release/verify-manifest.php';
$t6e_assert( is_file( $cli_bin ) && ( fileperms( $cli_bin ) & 0111 ) !== 0, 'tools/release/verify-manifest.php exists and is executable (chmod 755)' );
$t6e_assert( 0755 === ( fileperms( $cli_bin ) & 0777 ), 'tools/release/verify-manifest.php permissions are exactly 0755' );

$run_cli = static function ( array $args, $env_extra = array() ) use ( $cli_bin, $repo_root ) {
	$descriptors = array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
	$env = array_merge( $_ENV, array( 'PATH' => getenv( 'PATH' ) ), $env_extra );
	$proc = proc_open( array_merge( array( PHP_BINARY, $cli_bin ), $args ), $descriptors, $pipes, $repo_root, $env );
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$code = proc_close( $proc );
	return array( 'code' => $code, 'stdout' => $stdout, 'stderr' => $stderr );
};

$p1 = $run_cli( array( $manifest_file, '--expect-version=' . $base_ver, '--check-zip=' . $zip_file ) );
$t6e_assert( 1 === $p1['code'] && str_contains( $p1['stderr'], 'sagnis_update_bad_signature' ), 'subprocess verifier rejects test-signed manifest against pinned production key with exit 1' );
$p1b = $run_cli( array( $unknown_kid_file ) );
$t6e_assert( 1 === $p1b['code'] && str_contains( $p1b['stderr'], 'sagnis_update_unknown_key' ), 'subprocess verifier rejects unknown key_id with exit 1' );

// Tampered production-looking envelope claiming pinned key_id sagnis-primary-2026 with forged signature.
$prod_look = array(
	'schema_version' => 1,
	'key_id'         => 'sagnis-primary-2026',
	'payload'        => $manifest_payload,
	'signature'      => base64_encode( random_bytes( 64 ) ),
);
$prod_look_file = $tmp . '/forged-prod-manifest.json';
file_put_contents( $prod_look_file, json_encode( $prod_look ) );
$p2 = $run_cli( array( $prod_look_file ) );
$t6e_assert( 1 === $p2['code'] && str_contains( $p2['stderr'], 'sagnis_update_bad_signature' ), 'subprocess verifier rejects forged sagnis-primary-2026 signature with exit 1' );

$p3 = $run_cli( array( $manifest_file, '--trusted-keys=' . json_encode( $test_keys ) ) );
$t6e_assert( 1 === $p3['code'] && str_contains( $p3['stderr'], 'pinned trusted keys cannot be overridden' ) && false === strpos( $p3['stderr'], $pub_a_b64 ), 'real CLI refuses --trusted-keys override even if caller supplies key JSON' );

$p4 = $run_cli( array() );
$t6e_assert( 1 === $p4['code'] && '' !== trim( $p4['stderr'] ), 'real CLI missing arguments exits 1 with stderr reason' );

$p5 = $run_cli( array( $tmp . '/does-not-exist.json' ) );
$t6e_assert( 1 === $p5['code'], 'real CLI nonexistent file exits 1' );

$p6 = $run_cli( array( '--help' ) );
$t6e_assert( 0 === $p6['code'] && str_contains( $p6['stdout'], 'Usage:' ), 'real CLI --help exits 0 and prints usage on stdout' );

$p7 = $run_cli( array( $manifest_file ), array( 'SAGNIS_VERIFY_ALLOW_TEST_KEYS' => '1', 'SAGNIS_VERIFY_TEST_TRUSTED_KEY' => $pub_a_b64 ) );
$t6e_assert( 1 === $p7['code'], 'environment variables cannot override pinned keys in real CLI verifier' );

// 8. Channel policy yank/update signer unit tests (offline signing, monotonic policy).
$now_ts = time() - 30;
$mk_prior = static function ( array $overrides = array() ) use ( $base_ver, $build_id, $artifact, $now_ts ) {
	$base = sagnis_release_build_pointer_payload(
		array( 'channel' => 'alpha', 'version' => $base_ver, 'artifact_version' => $artifact, 'build_id' => $build_id ),
		array( 'prev_sequence' => 5000, 'minimum_safe_sequence' => 100, 'yanked_builds' => array( '1.3.9-build.20261201000000' ), 'minimum_safe_version' => '1.3.9' ),
		$now_ts
	);
	return array_merge( $base, $overrides );
};

$prior_payload = $mk_prior();
$prior_file    = $tmp . '/prior-alpha.json';
file_put_contents( $prior_file, sagnis_release_sign_envelope( $prior_payload, $sec_a ) );

$out_dir_1 = $tmp . '/policy-out-1';
$pol_res = sagnis_update_channel_policy_sign( array(
	'prior'                  => array( $prior_file ),
	'key'                    => $key_file_a,
	'yank'                   => array( $artifact ),
	'trusted_keys'           => $test_keys,
	'now_ts'                 => $now_ts + 100,
	'out'                    => $out_dir_1 . '/alpha-latest.json',
) );
$pol_p = $pol_res['payload'];
$t6e_assert( 'alpha' === $pol_res['pointer_key'] && is_file( $pol_res['file'] ), 'policy signer writes alpha-latest.json output' );
$t6e_assert( in_array( $artifact, $pol_p['yanked_builds'], true ) && in_array( '1.3.9-build.20261201000000', $pol_p['yanked_builds'], true ), 'yanked_builds includes newly yanked build AND carries forward prior yanks' );
$t6e_assert( (int) $pol_p['sequence'] > (int) $prior_payload['sequence'], 'policy update pointer sequence strictly increases' );
$t6e_assert( (int) $pol_p['minimum_safe_sequence'] === 100 && $pol_p['minimum_safe_version'] === '1.3.9', 'minimum_safe_sequence and minimum_safe_version carried forward' );
$exp_issued = sagnis_update_parse_utc_iso( $pol_p['issued_at'] );
$exp_exp    = sagnis_update_parse_utc_iso( $pol_p['expires_at'] );
$t6e_assert( null !== $exp_issued && $exp_exp - $exp_issued === 14 * 24 * 3600, 'policy update pointer expires_at is issued_at + 14 days' );
$t6e_assert( $pol_p['artifact_version'] === $artifact && $pol_p['version'] === $base_ver && $pol_p['build_id'] === $build_id, 'pure policy yank keeps prior target IDs unchanged when no target manifest supplied' );

// Verify written policy pointer with pinned/filtered keys.
$vk_cb = static function ( $keys ) use ( $test_keys ) { return array_merge( $keys, $test_keys ); };
add_filter( 'sagnis.update_trusted_keys', $vk_cb, 10, 1 );
$pol_verify = sagnis_update_verify_channel_pointer( (string) file_get_contents( $pol_res['file'] ), $now_ts + 200 );
remove_filter( 'sagnis.update_trusted_keys', $vk_cb, 10 );
$t6e_assert( is_array( $pol_verify ) && $pol_verify['sequence'] === $pol_p['sequence'], 'policy signer output passes strict non-expired sagnis_update_verify_channel_pointer' );

// Policy floors cannot be lowered.
$pol_floor = sagnis_update_channel_policy_sign( array(
	'prior'                  => array( $prior_file ),
	'key'                    => $key_file_a,
	'minimum_safe_sequence'  => 5,
	'minimum_safe_version'   => '1.0.0',
	'trusted_keys'           => $test_keys,
	'now_ts'                 => $now_ts + 300,
	'out'                    => $tmp . '/policy-floor.json',
) );
$t6e_assert( 100 === (int) $pol_floor['payload']['minimum_safe_sequence'] && '1.3.9' === $pol_floor['payload']['minimum_safe_version'], 'minimum_safe_sequence/version floors never decrease from lower CLI input' );

// Target manifest retargeting to a newer signed build on same channel.
$new_build = '20261224120000';
$new_art   = $base_ver . '-build.' . $new_build;
$tm_file   = $tmp . '/new-build-manifest.json';
file_put_contents( $tm_file, $sign_env( $make_manifest_payload( array( 'artifact_version' => $new_art, 'build_id' => $new_build ) ), $sec_a ) );
$pol_rt = sagnis_update_channel_policy_sign( array(
	'prior'           => array( $prior_file ),
	'key'             => $key_file_a,
	'target_manifest' => $tm_file,
	'yank'            => array( $artifact ),
	'trusted_keys'    => $test_keys,
	'now_ts'          => $now_ts + 400,
	'out'             => $tmp . '/retarget.json',
) );
$t6e_assert( $new_art === $pol_rt['payload']['artifact_version'] && $new_build === $pol_rt['payload']['build_id'] && in_array( $artifact, $pol_rt['payload']['yanked_builds'], true ), 'target manifest retargets pointer to new verified build while carrying yank on bad old build' );

$expect_throw = static function ( $fn, $label ) use ( $t6e_assert ) {
	try {
		$fn();
	} catch ( Throwable $e ) {
		$t6e_assert( true, $label . ' (threw: ' . substr( $e->getMessage(), 0, 60 ) . ')' );
		return;
	}
	$t6e_assert( false, $label . ' (expected exception not thrown)' );
};

$expect_throw( static function () use ( $prior_file, $key_file_a, $test_keys ) {
	sagnis_update_channel_policy_sign( array( 'prior' => array( $prior_file ), 'key' => $key_file_a, 'trusted_keys' => $test_keys, 'yank' => array( $prior_file ) ) );
}, 'invalid --yank string rejected' );

$expect_throw( static function () use ( $prior_file, $key_file_a, $test_keys, $now_ts, $prior_payload ) {
	sagnis_update_channel_policy_sign( array( 'prior' => array( $prior_file ), 'key' => $key_file_a, 'trusted_keys' => $test_keys, 'sequence' => $prior_payload['sequence'], 'now_ts' => $now_ts ) );
}, 'non-increasing explicit sequence rejected' );

$expect_throw( static function () use ( $prior_file, $tmp, $test_keys, $now_ts ) {
	$bad_mode = $tmp . '/insecure-key.b64';
	file_put_contents( $bad_mode, base64_encode( str_repeat( 'k', 64 ) ) );
	chmod( $bad_mode, 0644 );
	sagnis_update_channel_policy_sign( array( 'prior' => array( $prior_file ), 'key' => $bad_mode, 'trusted_keys' => $test_keys, 'now_ts' => $now_ts + 10 ) );
}, 'non-0600 private key file refused by policy signer' );

// Forged prior pointer (tampered payload) must abort rather than reset yanks/sequence.
$bad_prior_file = $tmp . '/forged-prior.json';
$bad_prior_env  = json_decode( $sign_env( $prior_payload, $sec_a ), true );
$bad_prior_env['payload']['yanked_builds'] = array();
file_put_contents( $bad_prior_file, json_encode( $bad_prior_env ) );
$expect_throw( static function () use ( $bad_prior_file, $key_file_a, $test_keys, $now_ts ) {
	sagnis_update_channel_policy_sign( array( 'prior' => array( $bad_prior_file ), 'key' => $key_file_a, 'trusted_keys' => $test_keys, 'now_ts' => $now_ts + 20 ) );
}, 'prior pointer with invalid signature refused (never silently resets yanks)' );

// Recovery key ID support.
$rec_key_file = $tmp . '/recovery-test-key.b64';
file_put_contents( $rec_key_file, base64_encode( $sec_rec ) . "\n" );
chmod( $rec_key_file, 0600 );
$pol_rec = sagnis_update_channel_policy_sign( array(
	'prior'        => array( $prior_file ),
	'key'          => $rec_key_file,
	'key_id'       => 'sagnis-recovery-2026',
	'trusted_keys' => array( 'sagnis-primary-2026' => $pub_a_b64, 'sagnis-recovery-2026' => $pub_rec_b64 ),
	'now_ts'       => $now_ts + 500,
	'out'          => $tmp . '/recovery-policy.json',
) );
$t6e_assert( $pol_rec['payload']['sequence'] > $prior_payload['sequence'] && str_contains( (string) file_get_contents( $pol_rec['file'] ), '"sagnis-recovery-2026"' ), 'recovery key signs channel policy envelope with key_id sagnis-recovery-2026' );

// Policy CLI wrapper missing args and insecure flags exit 1.
$pol_cli_out = array();
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $repo_root . '/tools/release/update-channel-policy.php' ) . ' --prior=' . escapeshellarg( $prior_file ) . ' 2>&1', $pol_cli_out, $pol_cli_rc );
$t6e_assert( 0 !== $pol_cli_rc, 'policy CLI without --key exits nonzero' );

echo "Sagnis #96 (6E) offline verifier and channel policy tool tests passed ({$tests_run} assertions).\n";
