<?php
/**
 * Standalone unit tests for #92 (6A) Ed25519 manifest/pointer verification and key tools.
 * Uses ONLY throwaway test keys; production private keys are never used.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
require_once ABSPATH . 'wp-includes/compat.php';

$GLOBALS['t6a_count'] = 0;
$GLOBALS['t6a_filters'] = array();

function t6a_assert( $cond, $message ) {
	if ( ! $cond ) { fwrite( STDERR, "issue6a assertion failed: {$message}\n" ); exit( 1 ); }
	++$GLOBALS['t6a_count'];
}
function add_filter( $tag, $cb, $priority = 10, $args = 1 ) {
	$GLOBALS['t6a_filters'][ $tag ][] = array( $cb, $priority, $args );
	return true;
}
function remove_t6a_filters( $tag = null ) {
	if ( null === $tag ) { $GLOBALS['t6a_filters'] = array(); } else { unset( $GLOBALS['t6a_filters'][ $tag ] ); }
}
function apply_filters( $tag, $value, ...$extra ) {
	$hooks = $GLOBALS['t6a_filters'][ $tag ] ?? array();
	usort( $hooks, static fn( $a, $b ) => $a[1] <=> $b[1] );
	foreach ( $hooks as $h ) {
		$args = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $h[2] - 1 ) ) );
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
function is_wp_error( $value ) { return $value instanceof WP_Error; }

require_once ABSPATH . 'wp-includes/sagnis/update-verify.php';

$NOW = strtotime( '2026-12-23T20:00:00Z' );
$VECTOR_PUBLIC = 'iojj3XQJ8ZX9UtstPLpdcspnCb8dlBIb83SIAbQPb1w=';
$VECTOR_CANONICAL = '{"artifact_version":"1.1.0-build.20261223203000","build_id":"20261223203000","change":{"gutenberg":"none","sagnis":"minor","wordpress":"patch"},"gutenberg_commit":"cccccccccccccccccccccccccccccccccccccccc","gutenberg_digest":"sha256:dddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddddd","issued_at":"2026-12-23T20:00:00Z","notes_url":"https://github.com/sagnis/sagnis-dev/releases/tag/v1.1.0-build.20261223203000","package_url":"https://github.com/sagnis/sagnis-dev/releases/download/v1.1.0-build.20261223203000/sagnis-1.1.0-build.20261223203000.zip","requires_php":"7.4","sequence":12345,"sha256":"EEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEEE","size":71037694,"source_commit":"aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa","type":"release_manifest","version":"1.1.0","wp_compat":"7.2","wp_db_version":99999,"wp_source_commit":"bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb","wp_source_tag":"7.2.0"}';
$VECTOR_SIGNATURE = '1dgPdAFfmZfscMFR/pQzbRoogK8T9TUAabxOA3aAGUglYh/oiRAmdULRbunkeXJt4jRVtAu+Ez5vJIyck4pxBA==';
$VECTOR_NOW = 1798056000;
$VECTOR_SHA = 'eeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeeee';

function t6a_keypair() {
	$kp = sodium_crypto_sign_keypair();
	return array(
		'public_b64' => base64_encode( sodium_crypto_sign_publickey( $kp ) ),
		'secret'     => sodium_crypto_sign_secretkey( $kp ),
	);
}
function t6a_register_keys( $map ) {
	remove_t6a_filters( 'sagnis.update_trusted_keys' );
	add_filter( 'sagnis.update_trusted_keys', static function ( $default ) use ( $map ) {
		return array_merge( is_array( $default ) ? $default : array(), $map );
	} );
}
function t6a_sign( $payload, $secret, $key_id = 'test-key' ) {
	return array(
		'schema_version' => 1,
		'key_id'         => $key_id,
		'payload'        => $payload,
		'signature'      => base64_encode( sodium_crypto_sign_detached( sagnis_update_canonical_json( $payload ), $secret ) ),
	);
}
function t6a_json( $env ) { return json_encode( $env, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES ); }

function t6a_release_payload( $now ) {
	$build_id = '20261223203000';
	$artifact = '1.1.0-build.' . $build_id;
	return array(
		'type'             => 'release_manifest',
		'version'          => '1.1.0',
		'artifact_version' => $artifact,
		'build_id'         => $build_id,
		'sequence'         => 1001,
		'issued_at'        => gmdate( 'Y-m-d\TH:i:s\Z', $now - 60 ),
		'source_commit'    => str_repeat( 'a', 40 ),
		'wp_compat'        => '7.2',
		'wp_source_tag'    => '7.2.0',
		'wp_source_commit' => str_repeat( 'b', 40 ),
		'gutenberg_commit' => str_repeat( 'c', 40 ),
		'gutenberg_digest' => 'sha256:' . str_repeat( 'd', 64 ),
		'wp_db_version'    => 99999,
		'requires_php'     => '7.4',
		'change'           => array( 'sagnis' => 'minor', 'wordpress' => 'none', 'gutenberg' => 'none' ),
		'package_url'      => 'https://github.com/sagnis/sagnis-dev/releases/download/v' . $artifact . '/sagnis-' . $artifact . '.zip',
		'sha256'           => str_repeat( 'e', 64 ),
		'size'             => 71037694,
		'notes_url'        => 'https://github.com/sagnis/sagnis-dev/releases/tag/v' . $artifact,
	);
}
function t6a_pointer_payload( $now, $release = null, $channel = 'alpha' ) {
	$release = $release ?: t6a_release_payload( $now );
	return array(
		'type'                  => 'channel_pointer',
		'channel'               => $channel,
		'stage'                 => $channel,
		'version'               => $release['version'],
		'artifact_version'      => $release['artifact_version'],
		'build_id'              => $release['build_id'],
		'manifest_url'          => 'https://sagnis.org/updates/builds/' . $release['artifact_version'] . '.json',
		'sequence'              => 5001,
		'issued_at'             => gmdate( 'Y-m-d\TH:i:s\Z', $now - 30 ),
		'expires_at'            => gmdate( 'Y-m-d\TH:i:s\Z', $now + 1209600 ),
		'minimum_safe_sequence' => 0,
		'yanked_builds'         => array(),
	);
}

// 1. Pinned public keys and extension.
t6a_assert( extension_loaded( 'sodium' ), 'sodium extension loaded' );
$prod_keys = sagnis_update_trusted_public_keys();
t6a_assert( isset( $prod_keys['sagnis-primary-2026'], $prod_keys['sagnis-recovery-2026'] ) && 2 === count( $prod_keys ), 'exact two production public keys pinned by default' );
foreach ( $prod_keys as $id => $pk ) {
	$raw = base64_decode( $pk, true );
	t6a_assert( false !== $raw && 32 === strlen( $raw ), "production public key {$id} decodes to 32 bytes" );
	t6a_assert( base64_encode( $raw ) === $pk, "production public key {$id} canonical base64" );
}

// 2. Canonical JSON and fixed deterministic test vector.
$vector_keys = t6a_keypair(); // separate key for normal tests below.
$key_seed_pair = sodium_crypto_sign_seed_keypair( str_repeat( "\x01", 32 ) );
t6a_register_keys( array( 'vector-key' => $VECTOR_PUBLIC ) );
$vector_env = array(
	'schema_version' => 1,
	'key_id' => 'vector-key',
	'payload' => array(
		'notes_url' => 'https://github.com/sagnis/sagnis-dev/releases/tag/v1.1.0-build.20261223203000',
		'size' => 71037694,
		'version' => '1.1.0',
		'change' => array( 'wordpress' => 'patch', 'sagnis' => 'minor', 'gutenberg' => 'none' ),
		'package_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/v1.1.0-build.20261223203000/sagnis-1.1.0-build.20261223203000.zip',
		'artifact_version' => '1.1.0-build.20261223203000',
		'build_id' => '20261223203000',
		'sha256' => strtoupper( $VECTOR_SHA ),
		'sequence' => 12345,
		'issued_at' => '2026-12-23T20:00:00Z',
		'wp_compat' => '7.2',
		'wp_source_tag' => '7.2.0',
		'wp_source_commit' => str_repeat( 'b', 40 ),
		'gutenberg_commit' => str_repeat( 'c', 40 ),
		'gutenberg_digest' => 'sha256:' . str_repeat( 'd', 64 ),
		'wp_db_version' => 99999,
		'requires_php' => '7.4',
		'source_commit' => str_repeat( 'a', 40 ),
		'type' => 'release_manifest',
	),
	'signature' => $VECTOR_SIGNATURE,
);
t6a_assert( sagnis_update_canonical_json( $vector_env['payload'] ) === $VECTOR_CANONICAL, 'canonical JSON matches exact committed byte string' );
$v_res = sagnis_update_verify_release_manifest( t6a_json( $vector_env ), $VECTOR_NOW );
t6a_assert( is_array( $v_res ) && ! is_wp_error( $v_res ), 'fixed Ed25519 signature vector verifies' );
t6a_assert( $VECTOR_SHA === $v_res['sha256'], 'sha256 normalized lowercase after verification' );
t6a_assert( base64_encode( sodium_crypto_sign_detached( $VECTOR_CANONICAL, sodium_crypto_sign_secretkey( $key_seed_pair ) ) ) === $VECTOR_SIGNATURE, 'independent fixed seed signature matches vector' );

$v2 = $vector_env;
$v2['payload']['sha256'] = strtolower( $VECTOR_SHA );
t6a_assert( is_wp_error( sagnis_update_verify_release_manifest( $v2, $VECTOR_NOW ) ), 'changing uppercase sha to lowercase breaks signature over original bytes' );

// 3. Tamper, key, base64, envelope and size failures.
t6a_register_keys( array( 'test-key' => $vector_keys['public_b64'] ) );
$rel = t6a_release_payload( $NOW );
$signed_rel = t6a_sign( $rel, $vector_keys['secret'], 'test-key' );
t6a_assert( is_array( sagnis_update_verify_release_manifest( t6a_json( $signed_rel ), $NOW ) ), 'normal signed release manifest passes' );

foreach ( array(
	'sha256' => array( 'sha256', str_repeat( 'f', 64 ) ),
	'version' => array( 'version', '1.1.1' ),
	'package_url' => array( 'package_url', 'https://github.com/sagnis/sagnis-dev/releases/download/v1.1.0-build.20261223203000/evil.zip' ),
	'size' => array( 'size', 123 ),
) as $label => $pair ) {
	$t = $signed_rel;
	$t['payload'][ $pair[0] ] = $pair[1];
	$err = sagnis_update_verify_release_manifest( $t, $NOW );
	t6a_assert( is_wp_error( $err ) && 'sagnis_update_bad_signature' === $err->get_error_code(), "tampered {$label} fails bad_signature" );
}
$t = $signed_rel;
$t['payload']['extra_signed'] = 'new';
t6a_assert( 'sagnis_update_bad_signature' === sagnis_update_verify_release_manifest( $t, $NOW )->get_error_code(), 'added unsigned field fails signature' );

$bad_sig = $signed_rel;
$raw_sig = base64_decode( $bad_sig['signature'] );
$raw_sig[0] = chr( ord( $raw_sig[0] ) ^ 1 );
$bad_sig['signature'] = base64_encode( $raw_sig );
t6a_assert( 'sagnis_update_bad_signature' === sagnis_update_verify_release_manifest( $bad_sig, $NOW )->get_error_code(), 'bitflipped signature rejected' );
$short_sig = $signed_rel;
$short_sig['signature'] = base64_encode( str_repeat( 'x', 63 ) );
t6a_assert( 'sagnis_update_bad_signature' === sagnis_update_verify_release_manifest( $short_sig, $NOW )->get_error_code(), '63-byte signature rejected cleanly' );
foreach ( array( 'not base64!!', 'YWJjZA==\n', 'YWJjZA', '' ) as $bad64 ) {
	$t = $signed_rel; $t['signature'] = $bad64;
	$e = sagnis_update_verify_release_manifest( $t, $NOW );
	t6a_assert( is_wp_error( $e ) && 'sagnis_update_bad_signature' === $e->get_error_code(), 'malformed base64 signature returns WP_Error without warnings' );
}

$unknown = $signed_rel; $unknown['key_id'] = 'not-pinned';
t6a_assert( 'sagnis_update_unknown_key' === sagnis_update_verify_release_manifest( $unknown, $NOW )->get_error_code(), 'unknown key_id rejected' );
$t6a_other = t6a_keypair();
$wrong_signer = t6a_sign( $rel, $t6a_other['secret'], 'test-key' );
t6a_assert( 'sagnis_update_bad_signature' === sagnis_update_verify_release_manifest( $wrong_signer, $NOW )->get_error_code(), 'valid signature from wrong key rejected' );

t6a_register_keys( array( 'bad-pub' => 'not-valid-base64' ) );
$badpub = t6a_sign( $rel, $vector_keys['secret'], 'bad-pub' );
t6a_assert( 'sagnis_update_unknown_key' === sagnis_update_verify_release_manifest( $badpub, $NOW )->get_error_code(), 'malformed pinned public key fails closed' );
t6a_register_keys( array( 'test-key' => $vector_keys['public_b64'] ) );

t6a_assert( 'sagnis_update_invalid_json' === sagnis_update_verify_release_manifest( '{broken', $NOW )->get_error_code(), 'invalid JSON rejected' );
t6a_assert( 'sagnis_update_manifest_too_large' === sagnis_update_verify_release_manifest( str_repeat( 'a', SAGNIS_UPDATE_MAX_MANIFEST_BYTES + 1 ), $NOW )->get_error_code(), 'oversized input rejected before decode' );
$env_extra = $signed_rel; $env_extra['extra'] = 1;
t6a_assert( 'sagnis_update_invalid_envelope' === sagnis_update_verify_release_manifest( $env_extra, $NOW )->get_error_code(), 'extra envelope key rejected' );
$schema_two = $signed_rel; $schema_two['schema_version'] = 2;
t6a_assert( 'sagnis_update_invalid_envelope' === sagnis_update_verify_release_manifest( $schema_two, $NOW )->get_error_code(), 'schema_version 2 rejected' );
$schema_str = $signed_rel; $schema_str['schema_version'] = '1';
t6a_assert( 'sagnis_update_invalid_envelope' === sagnis_update_verify_release_manifest( $schema_str, $NOW )->get_error_code(), 'string schema_version rejected' );
$list_env = array( $signed_rel );
t6a_assert( 'sagnis_update_invalid_envelope' === sagnis_update_verify_release_manifest( $list_env, $NOW )->get_error_code(), 'top-level list envelope rejected' );
$list_payload = t6a_sign( array( 'x', 'y' ), $vector_keys['secret'], 'test-key' );
t6a_assert( 'sagnis_update_invalid_payload' === sagnis_update_verify_release_manifest( $list_payload, $NOW )->get_error_code(), 'list payload rejected' );

// 4. Release manifest field validation mutations (all properly signed so schema itself is tested).
$release_cases = array(
	'bad channel suffix version' => array( array( 'version' => '1.1.0-alpha.1' ), 'sagnis_update_invalid_version' ),
	'leading zero version' => array( array( 'version' => '01.1.0' ), 'sagnis_update_invalid_version' ),
	'fourth version segment' => array( array( 'version' => '1.1.0.1' ), 'sagnis_update_invalid_version' ),
	'artifact mismatch' => array( array( 'artifact_version' => '1.1.1-build.20261223203000' ), 'sagnis_update_invalid_payload' ),
	'build id mismatch suffix' => array( array( 'build_id' => '20261223203999' ), 'sagnis_update_invalid_payload' ),
	'short build id' => array( array( 'build_id' => '20261223' ), 'sagnis_update_invalid_payload' ),
	'zero sequence' => array( array( 'sequence' => 0 ), 'sagnis_update_invalid_payload' ),
	'string sequence' => array( array( 'sequence' => '5' ), 'sagnis_update_invalid_payload' ),
	'float sequence' => array( array( 'sequence' => 5.0 ), 'sagnis_update_invalid_payload' ),
	'string db version' => array( array( 'wp_db_version' => '99999' ), 'sagnis_update_invalid_payload' ),
	'negative size' => array( array( 'size' => -1 ), 'sagnis_update_invalid_payload' ),
	'string size' => array( array( 'size' => '123' ), 'sagnis_update_invalid_payload' ),
	'short sha' => array( array( 'sha256' => str_repeat( 'a', 63 ) ), 'sagnis_update_invalid_payload' ),
	'nonhex sha' => array( array( 'sha256' => str_repeat( 'z', 64 ) ), 'sagnis_update_invalid_payload' ),
	'uppercase source commit rejected' => array( array( 'source_commit' => strtoupper( str_repeat( 'a', 40 ) ) ), 'sagnis_update_invalid_payload' ),
	'non https package' => array( array( 'package_url' => 'http://github.com/sagnis/sagnis-dev/a.zip' ), 'sagnis_update_untrusted_package_url' ),
	'userinfo package' => array( array( 'package_url' => 'https://user:pass@github.com/sagnis/sagnis-dev/a.zip' ), 'sagnis_update_untrusted_package_url' ),
	'evil host package' => array( array( 'package_url' => 'https://evil.example/a.zip' ), 'sagnis_update_untrusted_package_url' ),
	'port 8443 package' => array( array( 'package_url' => 'https://github.com:8443/sagnis/sagnis-dev/a.zip' ), 'sagnis_update_untrusted_package_url' ),
	'query package' => array( array( 'package_url' => 'https://github.com/sagnis/sagnis-dev/a.zip?x=1' ), 'sagnis_update_untrusted_package_url' ),
	'fragment package' => array( array( 'package_url' => 'https://github.com/sagnis/sagnis-dev/a.zip#x' ), 'sagnis_update_untrusted_package_url' ),
	'path traversal package' => array( array( 'package_url' => 'https://github.com/sagnis/../a.zip' ), 'sagnis_update_untrusted_package_url' ),
	'non zip package' => array( array( 'package_url' => 'https://github.com/sagnis/sagnis-dev/a.tar.gz' ), 'sagnis_update_untrusted_package_url' ),
	'bad change bump' => array( array( 'change' => array( 'sagnis' => 'huge', 'wordpress' => 'none', 'gutenberg' => 'none' ) ), 'sagnis_update_invalid_payload' ),
	'missing change key' => array( array( 'change' => array( 'sagnis' => 'minor' ) ), 'sagnis_update_invalid_payload' ),
	'bad gutenberg digest' => array( array( 'gutenberg_digest' => str_repeat( 'd', 64 ) ), 'sagnis_update_invalid_payload' ),
	'expiry string on release' => array( array( 'expires_at' => '2099-01-01T00:00:00Z' ), 'sagnis_update_invalid_payload' ),
	'wp_version mismatch' => array( array( 'wp_version' => '7.3' ), 'sagnis_update_invalid_payload' ),
);
foreach ( $release_cases as $label => $case ) {
	$payload = array_merge( $rel, $case[0] );
	$err = sagnis_update_verify_release_manifest( t6a_sign( $payload, $vector_keys['secret'], 'test-key' ), $NOW );
	t6a_assert( is_wp_error( $err ) && $case[1] === $err->get_error_code(), "release case {$label}: got " . ( is_wp_error( $err ) ? $err->get_error_code() : 'PASS' ) . " expected {$case[1]}" );
}
// Plain stable artifact allowed with separate build_id timestamp.
$stable_payload = array_merge( $rel, array( 'version' => '1.0.0', 'artifact_version' => '1.0.0', 'package_url' => 'https://github.com/sagnis/sagnis-dev/releases/download/v1.0.0/sagnis-1.0.0.zip', 'notes_url' => 'https://github.com/sagnis/sagnis-dev/releases/tag/v1.0.0' ) );
t6a_assert( is_array( sagnis_update_verify_release_manifest( t6a_sign( $stable_payload, $vector_keys['secret'], 'test-key' ), $NOW ) ), 'stable plain artifact accepted with metadata build timestamp' );
// Boundary: 10-minute future skew allowed at exactly +600, rejected at +601.
$skew_ok = array_merge( $rel, array( 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW + 600 ) ) );
t6a_assert( is_array( sagnis_update_verify_release_manifest( t6a_sign( $skew_ok, $vector_keys['secret'], 'test-key' ), $NOW ) ), 'issued_at exactly +600s skew accepted' );
$skew_bad = array_merge( $rel, array( 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW + 601 ) ) );
t6a_assert( 'sagnis_update_invalid_timestamp' === sagnis_update_verify_release_manifest( t6a_sign( $skew_bad, $vector_keys['secret'], 'test-key' ), $NOW )->get_error_code(), 'issued_at >+600s skew rejected' );

// 5. Pointer schema and cross-type confusion.
$ptr = t6a_pointer_payload( $NOW, $rel, 'alpha' );
t6a_assert( is_array( sagnis_update_verify_channel_pointer( t6a_json( t6a_sign( $ptr, $vector_keys['secret'], 'test-key' ) ), $NOW ) ), 'valid channel pointer verifies' );
$cross1 = sagnis_update_verify_manifest( t6a_sign( $ptr, $vector_keys['secret'], 'test-key' ), 'release_manifest', $NOW );
$cross2 = sagnis_update_verify_manifest( t6a_sign( $rel, $vector_keys['secret'], 'test-key' ), 'channel_pointer', $NOW );
t6a_assert( is_wp_error( $cross1 ) && 'sagnis_update_type_mismatch' === $cross1->get_error_code(), 'valid pointer rejected when release_manifest expected' );
t6a_assert( is_wp_error( $cross2 ) && 'sagnis_update_type_mismatch' === $cross2->get_error_code(), 'valid release rejected when channel_pointer expected' );

$pointer_cases = array(
	'invalid channel' => array( array( 'channel' => 'rc', 'stage' => 'rc' ), 'sagnis_update_invalid_channel' ),
	'stage mismatch' => array( array( 'channel' => 'beta', 'stage' => 'alpha' ), 'sagnis_update_invalid_channel' ),
	'line on alpha' => array( array( 'line' => '1.0' ), 'sagnis_update_invalid_payload' ),
	'bad line format' => array( array( 'channel' => 'stable', 'stage' => 'stable', 'line' => '1.0.0' ), 'sagnis_update_invalid_payload' ),
	'missing expires' => array( array( 'expires_at' => null ), 'sagnis_update_invalid_timestamp' ),
	'expires before issued' => array( array( 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW - 120 ) ), 'sagnis_update_invalid_timestamp' ),
	'expired pointer' => array( array( 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW - 1 ), 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW - 3600 ) ), 'sagnis_update_expired_manifest' ),
	'future issued pointer' => array( array( 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW + 601 ) ), 'sagnis_update_invalid_timestamp' ),
	'bad manifest url host' => array( array( 'manifest_url' => 'https://evil.example/updates/builds/' . $rel['artifact_version'] . '.json' ), 'sagnis_update_untrusted_package_url' ),
	'manifest url wrong artifact' => array( array( 'manifest_url' => 'https://sagnis.org/updates/builds/other.json' ), 'sagnis_update_untrusted_package_url' ),
	'manifest url non-https' => array( array( 'manifest_url' => 'http://sagnis.org/updates/builds/' . $rel['artifact_version'] . '.json' ), 'sagnis_update_untrusted_package_url' ),
	'yanked associative map rejected' => array( array( 'yanked_builds' => array( 'x' => $rel['artifact_version'] ) ), 'sagnis_update_invalid_payload' ),
	'yanked non-string rejected' => array( array( 'yanked_builds' => array( 123 ) ), 'sagnis_update_invalid_payload' ),
	'negative minimum safe sequence' => array( array( 'minimum_safe_sequence' => -1 ), 'sagnis_update_invalid_payload' ),
	'bad minimum safe version' => array( array( 'minimum_safe_version' => '1.0.0-alpha.1' ), 'sagnis_update_invalid_payload' ),
	'negative sequence' => array( array( 'sequence' => -3 ), 'sagnis_update_invalid_payload' ),
);
foreach ( $pointer_cases as $label => $case ) {
	$payload = array_merge( $ptr, $case[0] );
	$err = sagnis_update_verify_channel_pointer( t6a_sign( $payload, $vector_keys['secret'], 'test-key' ), $NOW );
	t6a_assert( is_wp_error( $err ) && $case[1] === $err->get_error_code(), "pointer case {$label}: got " . ( is_wp_error( $err ) ? $err->get_error_code() : 'PASS' ) . " expected {$case[1]}" );
}
// Expiry boundary: now == expires is allowed per rule now > expires.
$boundary_ptr = array_merge( $ptr, array( 'issued_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW - 3600 ), 'expires_at' => gmdate( 'Y-m-d\TH:i:s\Z', $NOW ) ) );
t6a_assert( is_array( sagnis_update_verify_channel_pointer( t6a_sign( $boundary_ptr, $vector_keys['secret'], 'test-key' ), $NOW ) ), 'pointer at exact expiry timestamp still valid' );

// 6. Policy helpers and version ordering.
t6a_assert( version_compare( '1.0.0-alpha.10', '1.0.0-alpha.2', '>' ), 'PHP version_compare alpha.10 > alpha.2 baseline contract' );
$policy_ptr = array_merge( $ptr, array( 'yanked_builds' => array( '1.0.0-build.20261223000000' ), 'minimum_safe_version' => '1.0.0' ) );
t6a_assert( ! sagnis_update_is_version_allowed_by_policy( '1.0.0-build.20261223000000', $policy_ptr ), 'yanked artifact refused by version policy helper' );
t6a_assert( ! sagnis_update_is_version_allowed_by_policy( '0.9.9', $policy_ptr ), 'below minimum_safe_version refused' );
t6a_assert( sagnis_update_is_version_allowed_by_policy( '1.0.1', $policy_ptr ), 'newer safe version allowed' );

$base_installed = array( 'version' => '1.0.0', 'build_id' => '20261223000000', 'update_channel' => 'alpha' );
$target_manifest = array_merge( $rel, array( 'version' => '1.0.0', 'artifact_version' => '1.0.0-build.20261223120000', 'build_id' => '20261223120000', 'requires_php' => '7.4' ) );
$target_pointer = t6a_pointer_payload( $NOW, $target_manifest, 'alpha' );
t6a_assert( sagnis_update_is_candidate_allowed( $target_manifest, $target_pointer, $base_installed ), 'same base newer build offered' );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $target_pointer, $base_installed, array( 'selected_channel' => 'beta' ) ), 'selected channel mismatch blocks candidate' );
$bad_pointer = array_merge( $target_pointer, array( 'build_id' => '20261223120001' ) );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $bad_pointer, $base_installed ), 'pointer/manifest build_id mismatch blocks candidate' );
$bad_art_pointer = array_merge( $target_pointer, array( 'artifact_version' => '1.0.0-build.20261223120009' ) );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $bad_art_pointer, $base_installed ), 'pointer/manifest artifact mismatch blocks candidate' );
$same_installed = array_merge( $base_installed, array( 'build_id' => $target_manifest['build_id'] ) );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $target_pointer, $same_installed ), 'same build not offered' );
$older_installed = array_merge( $base_installed, array( 'build_id' => '20261223125959' ) );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $target_pointer, $older_installed ), 'older target build not offered' );
$higher_installed = array_merge( $base_installed, array( 'version' => '2.0.0' ) );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $target_pointer, $higher_installed ), 'base downgrade blocked in normal context' );
t6a_assert( sagnis_update_is_candidate_allowed( $target_manifest, $target_pointer, $higher_installed, array( 'rollback' => true ) ), 'explicit rollback context permits base downgrade' );
$yank_ptr = array_merge( $target_pointer, array( 'yanked_builds' => array( $target_manifest['artifact_version'] ) ) );
// Bare-base yank entries match every build of that base version across policy helpers and candidate checks.
t6a_assert( sagnis_update_is_yanked_in_list( $target_manifest['artifact_version'], '1.0.0', array( '1.0.0' ) ), 'bare-base helper matches pre-stable build of that base' );
t6a_assert( ! sagnis_update_is_yanked_in_list( '1.0.1-build.20261223120000', '1.0.1', array( '1.0.0' ) ), 'bare-base helper does not cross-match different base' );
$bare_yank_policy = array( 'yanked_builds' => array( '1.0.0' ), 'minimum_safe_version' => null );
t6a_assert( ! sagnis_update_is_version_allowed_by_policy( '1.0.0', $bare_yank_policy, '1.0.0-build.20261223120000' ), 'bare-base yank blocks build via version policy helper with artifact param' );
t6a_assert( sagnis_update_is_version_allowed_by_policy( '1.0.1', $bare_yank_policy, '1.0.1-build.20261223120000' ), 'bare-base yank allows unrelated base build' );
$bare_yank_candidate_ptr = array_merge( $target_pointer, array( 'yanked_builds' => array( '1.0.0' ) ) );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $bare_yank_candidate_ptr, $base_installed ), 'bare-base yank blocks candidate pre-stable build in candidate_allowed' );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $yank_ptr, $higher_installed, array( 'rollback' => true ) ), 'yanked build blocked even in rollback context' );
$min_seq_ptr = array_merge( $target_pointer, array( 'minimum_safe_sequence' => $target_pointer['sequence'] + 1 ) );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $min_seq_ptr, $base_installed ), 'pointer below minimum_safe_sequence blocked' );
t6a_assert( ! sagnis_update_is_candidate_allowed( $target_manifest, $target_pointer, $base_installed, array( 'last_seen_sequence' => $target_pointer['sequence'] ) ), 'sequence equal to last seen rejected' );
t6a_assert( sagnis_update_is_candidate_allowed( $target_manifest, $target_pointer, $base_installed, array( 'last_seen_sequence' => $target_pointer['sequence'] - 1 ) ), 'sequence greater than last seen accepted' );
$low_php = array_merge( $target_manifest, array( 'requires_php' => '9.9' ) );
t6a_assert( ! sagnis_update_is_candidate_allowed( $low_php, $target_pointer, $base_installed, array( 'php_version' => '8.3.0' ) ), 'PHP below requires_php blocked' );
$line_target = array_merge( $target_manifest, array( 'version' => '1.1.0', 'artifact_version' => '1.1.0-build.20261223120000' ) );
$line_ptr = array_merge( t6a_pointer_payload( $NOW, $line_target, 'stable' ), array( 'line' => '1.1' ) );
$line_installed = array_merge( $base_installed, array( 'update_channel' => 'stable', 'version' => '1.0.4' ) );
t6a_assert( ! sagnis_update_is_candidate_allowed( $line_target, $line_ptr, $line_installed ), 'stable maintenance line mismatch blocked' );
t6a_assert( sagnis_update_is_candidate_allowed( $line_target, $line_ptr, $line_installed, array( 'line' => '1.1' ) ), 'stable maintenance line explicit match allowed' );

t6a_assert( sagnis_update_is_base_version( '1.2.3' ) && ! sagnis_update_is_base_version( '01.2.3' ) && sagnis_update_is_artifact_string( '1.0.0-build.20261231235959' ) && ! sagnis_update_is_artifact_string( '' ), 'base and artifact string validators' );
t6a_assert( sagnis_update_is_build_id( '20261231235959' ) && ! sagnis_update_is_build_id( '2026123123595' ) && ! sagnis_update_is_build_id( 20261231235959 ), '14-digit build_id string predicate' );
t6a_assert( sagnis_update_artifact_matches_build( '1.0.0', '1.0.0', '20261231235959' ) && sagnis_update_artifact_matches_build( '1.0.0-build.20261231235959', '1.0.0', '20261231235959' ) && ! sagnis_update_artifact_matches_build( '1.0.0-build.20261231235958', '1.0.0', '20261231235959' ), 'artifact-to-build consistency predicate' );
t6a_assert( -1 === sagnis_update_compare_versions( '1.0.0', '1.0.1' ) && 0 === sagnis_update_compare_versions( '1.0.0', '1.0.0' ) && 1 === sagnis_update_compare_versions( '1.2.0', '1.0.9' ), 'compare_versions returns integer -1/0/1' );
t6a_assert( sagnis_update_is_newer_build_id( '20261231235959', '20261231235958' ) && ! sagnis_update_is_newer_build_id( '20261231235959', '20261231235959' ) && ! sagnis_update_is_newer_build_id( '', '5' ) && ! sagnis_update_is_newer_build_id( 'abc', '5' ) && sagnis_update_is_newer_build_id( '5', 'abc' ), 'build-newer predicate truth table' );
t6a_assert( sagnis_update_is_newer_build_id( '100000000000000000000', '99999999999999999999' ) && ! sagnis_update_is_newer_build_id( '99999999999999999999', '100000000000000000000' ), 'build-newer decimal comparison avoids integer overflow' );
t6a_assert( sagnis_update_payload_ids_match( array( 'version' => '1.0.0', 'build_id' => '1', 'artifact_version' => '1.0.0-build.1' ), array( 'version' => '1.0.0', 'build_id' => '1', 'artifact_version' => '1.0.0-build.1' ) ) && ! sagnis_update_payload_ids_match( array( 'version' => '1.0.0', 'build_id' => 1, 'artifact_version' => '1.0.0-build.1' ), array( 'version' => '1.0.0', 'build_id' => '1', 'artifact_version' => '1.0.0-build.1' ) ) && ! sagnis_update_payload_ids_match( array( 'version' => '1.0.0' ), array( 'version' => '1.0.0' ) ), 'strict payload IDs match predicate' );
t6a_assert( 'major' === sagnis_update_effective_bump( array( 'sagnis' => 'patch', 'wordpress' => 'minor', 'gutenberg' => 'major' ) ), 'effective bump max is major' );
t6a_assert( 'none' === sagnis_update_effective_bump( array( 'sagnis' => 'none' ) ), 'effective bump none fallback' );

// 7. Canonical helper edge cases and deep nesting guard.
t6a_assert( '"a/b-é"' === sagnis_update_canonical_json( 'a/b-é' ), 'canonical JSON keeps slashes and unicode unescaped' );
$threw = false;
try { sagnis_update_canonical_json( INF ); } catch ( InvalidArgumentException $e ) { $threw = true; }
t6a_assert( $threw, 'non-finite float rejected by canonical helper' );
$deep = 'x';
for ( $i = 0; $i < 40; $i++ ) { $deep = array( 'k' => $deep ); }
$deep_threw = false;
try { sagnis_update_canonical_json( $deep ); } catch ( InvalidArgumentException $e ) { $deep_threw = true; }
t6a_assert( $deep_threw, 'canonical helper rejects excessive nesting depth' );
try {
	$raw_deep = str_repeat( '{"k":', 35 ) . '1' . str_repeat( '}', 35 );
	$err = sagnis_update_verify_release_manifest( $raw_deep, $NOW );
	t6a_assert( is_wp_error( $err ), 'deep raw JSON rejected cleanly' );
} catch ( Throwable $e ) {
	t6a_assert( false, 'deep raw JSON threw uncaught exception' );
}

// 8. CLI keygen (0600, stdout public only, no overwrite) and sign-payload integration.
$tmp_dir = sys_get_temp_dir() . '/sagnis-key-tools-test-' . getmypid();
mkdir( $tmp_dir, 0700, true );
$key_file = $tmp_dir . '/test-secret.b64';
$key_cmd = 'php ' . escapeshellarg( dirname( __DIR__, 2 ) . '/tools/release/keygen.php' ) . ' ' . escapeshellarg( $key_file );
exec( $key_cmd . ' 2>&1', $kg_out, $kg_rc );
$kg_stdout = implode( "\n", $kg_out );
t6a_assert( 0 === $kg_rc && is_file( $key_file ), 'keygen exits 0 and creates file' );
t6a_assert( 0600 === ( fileperms( $key_file ) & 0777 ), 'keygen file permissions are exactly 0600' );
$secret_text = trim( (string) file_get_contents( $key_file ) );
t6a_assert( 64 === strlen( base64_decode( $secret_text, true ) ) && base64_encode( base64_decode( $secret_text, true ) ) === $secret_text, 'key file holds canonical base64 64-byte Sodium secret key' );
t6a_assert( false !== strpos( $kg_stdout, $kg_stdout ) && false === strpos( $kg_stdout, $secret_text ) && 44 === strlen( trim( $kg_stdout ) ), 'keygen stdout prints only public key and never secret' );
$pub_from_cli = trim( $kg_stdout );
exec( $key_cmd . ' 2>&1', $kg_out2, $kg_rc2 );
t6a_assert( 0 !== $kg_rc2 && $secret_text === trim( (string) file_get_contents( $key_file ) ), 'keygen refuses to overwrite existing secret file' );

$payload_for_cli = t6a_release_payload( $NOW );
$payload_path = $tmp_dir . '/payload.json';
file_put_contents( $payload_path, json_encode( $payload_for_cli, JSON_PRETTY_PRINT ) );
$err_file = $tmp_dir . '/stderr.log';
$sign_cmd = 'php ' . escapeshellarg( dirname( __DIR__, 2 ) . '/tools/release/sign-payload.php' ) . ' --payload=' . escapeshellarg( $payload_path ) . ' --key=' . escapeshellarg( $key_file ) . ' --key-id=test-cli 2>' . escapeshellarg( $err_file );
exec( $sign_cmd, $sign_out, $sign_rc );
$signed_cli_text = implode( "\n", $sign_out );
t6a_assert( 0 === $sign_rc && false === strpos( $signed_cli_text, $secret_text ), 'sign-payload succeeds without leaking secret to stdout' );
t6a_register_keys( array( 'test-cli' => $pub_from_cli ) );
$verified_cli = sagnis_update_verify_release_manifest( $signed_cli_text, $NOW );
t6a_assert( is_array( $verified_cli ) && $verified_cli['artifact_version'] === $payload_for_cli['artifact_version'], 'CLI-signed envelope verifies in PHP library with CLI public key' );

$bad_key_file = $tmp_dir . '/bad-key.b64';
file_put_contents( $bad_key_file, base64_encode( 'too-short' ) );
exec( 'php ' . escapeshellarg( dirname( __DIR__, 2 ) . '/tools/release/sign-payload.php' ) . ' --payload=' . escapeshellarg( $payload_path ) . ' --key=' . escapeshellarg( $bad_key_file ) . ' 2>&1', $bk_out, $bk_rc );
t6a_assert( 0 !== $bk_rc && false === strpos( implode( "\n", $bk_out ), base64_encode( 'too-short' ) ), 'sign-payload rejects bad secret length without echoing key material' );

// Cleanup all temp test secrets/files.
foreach ( glob( $tmp_dir . '/*' ) as $file ) { unlink( $file ); }
rmdir( $tmp_dir );

// 9. WP-style Sodium capability backend and per-request memoization (added for optional sodium_compat support).
t6a_assert( 'native' === sagnis_update_classify_sodium_backend( true, true, true ), 'classifier native backend' );
t6a_assert( 'polyfill' === sagnis_update_classify_sodium_backend( false, true, true ), 'classifier polyfill backend when functions available without native extension' );
t6a_assert( 'none' === sagnis_update_classify_sodium_backend( true, false, true ), 'classifier none when verify function missing' );
t6a_assert( 'none' === sagnis_update_classify_sodium_backend( false, true, false ), 'classifier none when base64 function missing' );
t6a_assert( in_array( sagnis_update_sodium_backend(), array( 'native', 'polyfill' ), true ), 'active runtime Sodium backend is native or supported polyfill' );
t6a_assert( true === sagnis_update_sodium_available( false ), 'sodium capability available without expensive self-test' );
t6a_assert( true === sagnis_update_sodium_available( true ) && true === sagnis_update_sodium_available( true ), 'known-answer Sodium self-test passes and caches cleanly' );
t6a_assert( is_readable( ABSPATH . 'wp-includes/sodium_compat/autoload.php' ), 'WordPress bundled sodium_compat autoload exists for fallback' );

sagnis_update_reset_detached_cache();
t6a_assert( 0 === count( $GLOBALS['sagnis_update_detached_verify_cache'] ), 'detached cache reset works' );
$memo_env = t6a_sign( t6a_release_payload( $NOW ), $vector_keys['secret'], 'test-key' );
$memo_c = sagnis_update_canonical_json( $memo_env['payload'] );
$memo_s = base64_decode( $memo_env['signature'], true );
$memo_p = base64_decode( $vector_keys['public_b64'], true );
t6a_assert( true === sagnis_update_verify_detached_memoized( $memo_s, $memo_c, $memo_p ), 'memoized detached verify true for valid signature' );
t6a_assert( 1 === count( $GLOBALS['sagnis_update_detached_verify_cache'] ), 'first unique envelope populates one cache entry' );
t6a_assert( true === sagnis_update_verify_detached_memoized( $memo_s, $memo_c, $memo_p ) && 1 === count( $GLOBALS['sagnis_update_detached_verify_cache'] ), 'repeat verify reuses cache entry (no duplicate work)' );
t6a_assert( false === sagnis_update_verify_detached_memoized( $memo_s, $memo_c . 'tamper', $memo_p ) && 2 === count( $GLOBALS['sagnis_update_detached_verify_cache'] ), 'tampered message fails and memoizes false result cleanly' );

remove_t6a_filters();
echo "Sagnis #92 (6A) update-verify tests passed ({$GLOBALS['t6a_count']} assertions).\n";
