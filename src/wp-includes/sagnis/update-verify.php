<?php
/**
 * Pure Ed25519 signature, canonical JSON, schema, and policy helpers for Sagnis builds.
 *
 * Channel-independent `release_manifest` envelopes describe immutable artifacts.
 * `channel_pointer` envelopes select and gate a specific build on an exact channel.
 * No network, options, or writes happen in this file.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! defined( 'SAGNIS_UPDATE_MAX_MANIFEST_BYTES' ) ) {
	define( 'SAGNIS_UPDATE_MAX_MANIFEST_BYTES', 65536 );
}
if ( ! defined( 'SAGNIS_UPDATE_CLOCK_SKEW_SECONDS' ) ) {
	define( 'SAGNIS_UPDATE_CLOCK_SKEW_SECONDS', 600 );
}

/**
 * Pinned production public keys (base64 Ed25519 public keys). Never private keys.
 * Overridable for tests/enterprise via sagnis.update_trusted_keys filter only.
 *
 * @return array<string,string>
 */
function sagnis_update_trusted_public_keys() {
	$keys = array(
		'sagnis-primary-2026' => '73C7FQR1v6rODs7uMgL+hecmxM+917qoUPqTuje7HIU=',
		'sagnis-recovery-2026' => 'OYvVxDIWJNpcvtUz4Ry7UOt0pjoFPftXn6KTMyRttnw=',
	);
	$filtered = apply_filters( 'sagnis.update_trusted_keys', $keys );
	return is_array( $filtered ) ? $filtered : $keys;
}

function sagnis_update_error( $code, $message ) {
	return new WP_Error( $code, $message );
}

/**
 * Whether array is a JSON-list style sequential array (empty included).
 */
function sagnis_update_is_list( $value ) {
	if ( ! is_array( $value ) ) {
		return false;
	}
	if ( array() === $value ) {
		return true;
	}
	return array_keys( $value ) === range( 0, count( $value ) - 1 );
}

/**
 * Recursively normalize arrays for canonical JSON (ksort object keys only).
 */
function sagnis_update_canonicalize_value( $value, $depth = 0 ) {
	if ( $depth > 32 ) {
		throw new InvalidArgumentException( 'Maximum canonical JSON depth exceeded.' );
	}
	if ( is_array( $value ) ) {
		$is_list = sagnis_update_is_list( $value );
		if ( ! $is_list ) {
			ksort( $value, SORT_STRING );
		}
		$out = array();
		foreach ( $value as $k => $v ) {
			$out[ $k ] = sagnis_update_canonicalize_value( $v, $depth + 1 );
		}
		return $out;
	}
	if ( is_float( $value ) && ! is_finite( $value ) ) {
		throw new InvalidArgumentException( 'Non-finite float is not canonical JSON.' );
	}
	if ( is_object( $value ) || is_resource( $value ) ) {
		throw new InvalidArgumentException( 'Unsupported value type in canonical JSON.' );
	}
	return $value;
}

/**
 * Canonical UTF-8 JSON bytes (sorted object keys, no whitespace).
 *
 * @throws InvalidArgumentException On unsupported values or encoding failure.
 */
function sagnis_update_canonical_json( $value ) {
	$normalized = sagnis_update_canonicalize_value( $value );
	$flags      = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION;
	$encoded    = json_encode( $normalized, $flags );
	if ( false === $encoded || JSON_ERROR_NONE !== json_last_error() ) {
		throw new InvalidArgumentException( 'Canonical JSON encoding failed: ' . json_last_error_msg() );
	}
	return $encoded;
}

/**
 * Ensures global Sodium functions exist, loading WordPress's bundled sodium_compat
 * when native extension is absent. Returns whether verify + base64 functions exist.
 */
function sagnis_update_ensure_sodium_functions() {
	$has_verify = function_exists( 'sodium_crypto_sign_verify_detached' );
	$has_base64 = function_exists( 'sodium_base642bin' );
	if ( ( ! $has_verify || ! $has_base64 ) && defined( 'ABSPATH' ) ) {
		$autoload = rtrim( (string) ABSPATH, '/\\' ) . '/wp-includes/sodium_compat/autoload.php';
		if ( is_readable( $autoload ) ) {
			require_once $autoload;
		}
	}
	return function_exists( 'sodium_crypto_sign_verify_detached' )
		&& function_exists( 'sodium_base642bin' )
		&& defined( 'SODIUM_BASE64_VARIANT_ORIGINAL' );
}

/**
 * Pure classifier used by capability checks, UI, and deterministic tests.
 *
 * @param bool $native_loaded Whether native PHP sodium extension is loaded.
 * @param bool $has_verify    Whether global verify_detached function exists.
 * @param bool $has_base64    Whether global base642bin function exists.
 * @return string 'native', 'polyfill', or 'none'.
 */
function sagnis_update_classify_sodium_backend( $native_loaded, $has_verify, $has_base64 ) {
	if ( ! $has_verify || ! $has_base64 ) {
		return 'none';
	}
	return $native_loaded ? 'native' : 'polyfill';
}

/**
 * Active Sodium backend after ensuring WP's bundled polyfill is available.
 */
function sagnis_update_sodium_backend() {
	$ok = sagnis_update_ensure_sodium_functions();
	return sagnis_update_classify_sodium_backend(
		extension_loaded( 'sodium' ),
		$ok && function_exists( 'sodium_crypto_sign_verify_detached' ),
		$ok && function_exists( 'sodium_base642bin' )
	);
}

/**
 * Resets per-request detached verification cache (for tests).
 */
function sagnis_update_reset_detached_cache() {
	$GLOBALS['sagnis_update_detached_verify_cache'] = array();
}

/**
 * Per-request memoized detached Ed25519 verification. Native Sodium is used when
 * present; WordPress's global polyfill is used transparently when native is absent.
 */
function sagnis_update_verify_detached_memoized( $signature, $message, $public_key ) {
	if ( ! is_string( $signature ) || ! is_string( $message ) || ! is_string( $public_key ) ) {
		return false;
	}
	if ( ! isset( $GLOBALS['sagnis_update_detached_verify_cache'] ) || ! is_array( $GLOBALS['sagnis_update_detached_verify_cache'] ) || count( $GLOBALS['sagnis_update_detached_verify_cache'] ) > 64 ) {
		$GLOBALS['sagnis_update_detached_verify_cache'] = array();
	}
	$key = hash( 'sha256', $signature . "\0" . $message . "\0" . $public_key, true );
	if ( isset( $GLOBALS['sagnis_update_detached_verify_cache'][ $key ] ) ) {
		return $GLOBALS['sagnis_update_detached_verify_cache'][ $key ];
	}
	try {
		$valid = (bool) sodium_crypto_sign_verify_detached( $signature, $message, $public_key );
	} catch ( Throwable $e ) {
		$valid = false;
	}
	$GLOBALS['sagnis_update_detached_verify_cache'][ $key ] = $valid;
	return $valid;
}

/**
 * Known-answer Ed25519 self-test on active global backend (cached per request when true).
 */
function sagnis_update_sodium_available( $self_test = false ) {
	if ( 'none' === sagnis_update_sodium_backend() ) {
		return false;
	}
	if ( ! $self_test ) {
		return true;
	}
	static $self_test_ok = null;
	if ( null !== $self_test_ok ) {
		return $self_test_ok;
	}
	$public = base64_decode( '6kpsY+KcUgq+9VB7Ey7F+ZVHdq6+vnuSQh7qaRRG0iw=', true );
	$sig    = base64_decode( 'gxmfIG+qrtCuu6x4P527fu7FhehsVWvsKgSw/hP0wrwGrhPjkJC3X5g/MuLKep45eRCT4rLbk4kZBpuX1j6GDw==', true );
	if ( false === $public || false === $sig ) {
		$self_test_ok = false;
		return $self_test_ok;
	}
	$self_test_ok = sagnis_update_verify_detached_memoized( $sig, 'sagnis-sodium-self-test-v1', $public );
	return $self_test_ok;
}

/**
 * Strict canonical base64 decode using Sodium. Returns WP_Error on malformed data.
 */
function sagnis_update_base64_decode( $value ) {
	if ( ! is_string( $value ) || '' === $value || preg_match( '/\s/', $value ) ) {
		return sagnis_update_error( 'sagnis_update_invalid_base64', 'Signature or key is not valid strict base64.' );
	}
	try {
		$decoded = sodium_base642bin( $value, SODIUM_BASE64_VARIANT_ORIGINAL );
	} catch ( Throwable $e ) {
		return sagnis_update_error( 'sagnis_update_invalid_base64', 'Signature or key is not valid strict base64.' );
	}
	if ( base64_encode( $decoded ) !== $value ) {
		return sagnis_update_error( 'sagnis_update_invalid_base64', 'Base64 value is not in canonical padded form.' );
	}
	return $decoded;
}

function sagnis_update_is_base_version( $version ) {
	return is_string( $version ) && 1 === preg_match( '/^(0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$/D', $version );
}

function sagnis_update_is_artifact_string( $artifact ) {
	if ( ! is_string( $artifact ) || '' === $artifact ) {
		return false;
	}
	return 1 === preg_match( '/^(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)\.(?:0|[1-9]\d*)(?:-build\.\d{14})?$/D', $artifact );
}

/**
 * Parses strict UTC ISO-8601 timestamp YYYY-MM-DDTHH:MM:SSZ.
 *
 * @return int|null Unix timestamp or null on invalid calendar value.
 */
function sagnis_update_parse_utc_iso( $value ) {
	if ( ! is_string( $value ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D', $value ) ) {
		return null;
	}
	$ts = strtotime( $value );
	if ( false === $ts || gmdate( 'Y-m-d\TH:i:s\Z', $ts ) !== $value ) {
		return null;
	}
	return $ts;
}

function sagnis_update_is_hex_sha( $value ) {
	return is_string( $value ) && 1 === preg_match( '/^[0-9a-f]{40}$/D', $value );
}

function sagnis_update_is_numeric_version_part( $value ) {
	return is_string( $value ) && 1 === preg_match( '/^\d+\.\d+(?:\.\d+)?$/D', $value );
}

function sagnis_update_compare_decimal_strings( $left, $right ) {
	$left  = ltrim( (string) $left, '0' );
	$right = ltrim( (string) $right, '0' );
	if ( '' === $left ) { $left = '0'; }
	if ( '' === $right ) { $right = '0'; }
	$cmp = strlen( $left ) <=> strlen( $right );
	return 0 !== $cmp ? $cmp : strcmp( $left, $right );
}

/**
 * Whether a value is a 14-digit UTC build ID string.
 */
function sagnis_update_is_build_id( $value ) {
	return is_string( $value ) && 1 === preg_match( '/^\d{14}$/D', $value );
}

/**
 * Whether an artifact version matches a base version directly or as base-build.<build_id>.
 */
function sagnis_update_artifact_matches_build( $artifact, $base, $build_id ) {
	return is_string( $artifact ) && is_string( $base ) && sagnis_update_is_build_id( $build_id )
		&& ( $artifact === $base || $artifact === $base . '-build.' . $build_id );
}

/**
 * Strict three-key identity match (version, build_id, artifact_version) between verified payloads.
 */
function sagnis_update_payload_ids_match( $manifest, $pointer ) {
	if ( ! is_array( $manifest ) || ! is_array( $pointer ) ) {
		return false;
	}
	foreach ( array( 'version', 'build_id', 'artifact_version' ) as $key ) {
		if ( ! isset( $manifest[ $key ], $pointer[ $key ] ) || $manifest[ $key ] !== $pointer[ $key ] ) {
			return false;
		}
	}
	return true;
}

/**
 * Whether a target build ID is newer than the installed build ID on the same base version.
 * Numeric digit strings compare by decimal value; non-digit current builds are older than digit targets.
 */
function sagnis_update_is_newer_build_id( $target_build, $current_build ) {
	$target_build  = (string) $target_build;
	$current_build = (string) $current_build;
	if ( '' === $target_build || $target_build === $current_build ) {
		return false;
	}
	if ( ctype_digit( $target_build ) && ctype_digit( $current_build ) ) {
		return sagnis_update_compare_decimal_strings( $target_build, $current_build ) > 0;
	}
	return ctype_digit( $target_build );
}

/**
 * Three-way version_compare returning integer -1, 0, or 1.
 */
function sagnis_update_compare_versions( $left, $right ) {
	$left  = (string) $left;
	$right = (string) $right;
	return version_compare( $left, $right, '>' ) ? 1 : ( version_compare( $left, $right, '<' ) ? -1 : 0 );
}

function sagnis_update_allowed_package_hosts() {
	$hosts = array( 'github.com' );
	$filtered = apply_filters( 'sagnis.update_allowed_package_hosts', $hosts );
	return is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : $hosts;
}

function sagnis_update_allowed_manifest_hosts() {
	$hosts = array( 'sagnis.org', 'www.sagnis.org' );
	$filtered = apply_filters( 'sagnis.update_allowed_manifest_hosts', $hosts );
	return is_array( $filtered ) ? array_values( array_filter( $filtered, 'is_string' ) ) : $hosts;
}

/**
 * Strict HTTPS URL on host allowlist; no userinfo, fragments, or non-443 ports.
 */
function sagnis_update_is_allowed_https_url( $url, $hosts ) {
	if ( ! is_string( $url ) || '' === $url || strlen( $url ) > 2048 || 0 !== strpos( strtolower( $url ), 'https://' ) ) {
		return false;
	}
	$parts = parse_url( $url );
	if ( ! is_array( $parts ) || empty( $parts['host'] ) || empty( $parts['path'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) || isset( $parts['fragment'] ) || isset( $parts['query'] ) || false !== strpos( (string) $parts['path'], '..' ) ) {
		return false;
	}
	if ( isset( $parts['port'] ) && 443 !== (int) $parts['port'] ) {
		return false;
	}
	$host = strtolower( (string) $parts['host'] );
	foreach ( $hosts as $allowed ) {
		if ( is_string( $allowed ) && $host === strtolower( $allowed ) ) {
			return true;
		}
	}
	return false;
}

function sagnis_update_validate_change( $change ) {
	if ( ! is_array( $change ) ) {
		return false;
	}
	$allowed = array( 'none', 'patch', 'minor', 'major' );
	foreach ( array( 'sagnis', 'wordpress', 'gutenberg' ) as $part ) {
		if ( ! isset( $change[ $part ] ) || ! is_string( $change[ $part ] ) || ! in_array( $change[ $part ], $allowed, true ) ) {
			return false;
		}
	}
	return true;
}

function sagnis_update_effective_bump( $change ) {
	$rank = array( 'none' => 0, 'patch' => 1, 'minor' => 2, 'major' => 3 );
	$best = 'none';
	if ( ! is_array( $change ) ) { return $best; }
	foreach ( $change as $v ) {
		if ( is_string( $v ) && isset( $rank[ $v ] ) && $rank[ $v ] > $rank[ $best ] ) {
			$best = $v;
		}
	}
	return $best;
}

/**
 * Validates release manifest payload fields after signature verification.
 *
 * @return array|WP_Error Normalized payload or WP_Error.
 */
function sagnis_update_validate_release_manifest_payload( $p, $now_ts ) {
	if ( ! is_array( $p ) || sagnis_update_is_list( $p ) || ( $p['type'] ?? '' ) !== 'release_manifest' ) {
		return sagnis_update_error( 'sagnis_update_type_mismatch', 'Expected release_manifest payload.' );
	}
	$bad = static function ( $code = 'sagnis_update_invalid_payload', $msg = 'Release manifest payload field validation failed.' ) {
		return sagnis_update_error( $code, $msg );
	};

	$base = $p['version'] ?? null;
	if ( ! sagnis_update_is_base_version( $base ) ) {
		return $bad( 'sagnis_update_invalid_version', 'Invalid base product version.' );
	}
	$artifact = $p['artifact_version'] ?? null;
	$build_id = $p['build_id'] ?? null;
	if ( ! sagnis_update_artifact_matches_build( $artifact, $base, $build_id ) ) {
		return $bad();
	}
	if ( ! is_int( $p['sequence'] ?? null ) || $p['sequence'] <= 0 ) {
		return $bad();
	}
	$issued_ts = sagnis_update_parse_utc_iso( $p['issued_at'] ?? null );
	if ( null === $issued_ts || $issued_ts > $now_ts + SAGNIS_UPDATE_CLOCK_SKEW_SECONDS ) {
		return $bad( 'sagnis_update_invalid_timestamp', 'Manifest issued_at is invalid or too far in the future.' );
	}
	if ( isset( $p['expires_at'] ) && null !== $p['expires_at'] ) {
		return $bad( 'sagnis_update_invalid_payload', 'Immutable release manifests must not have a short expiry.' );
	}
	foreach ( array( 'source_commit', 'wp_source_commit', 'gutenberg_commit' ) as $hash_field ) {
		if ( ! sagnis_update_is_hex_sha( $p[ $hash_field ] ?? null ) ) {
			return $bad();
		}
	}
	if ( ! sagnis_update_is_numeric_version_part( $p['wp_compat'] ?? null ) || ! sagnis_update_is_numeric_version_part( $p['wp_source_tag'] ?? null ) || ! sagnis_update_is_numeric_version_part( $p['requires_php'] ?? null ) ) {
		return $bad();
	}
	if ( isset( $p['wp_version'] ) && $p['wp_version'] !== $p['wp_compat'] ) {
		return $bad();
	}
	if ( isset( $p['requires_mysql'] ) && ! sagnis_update_is_numeric_version_part( $p['requires_mysql'] ) ) {
		return $bad();
	}
	if ( ! is_string( $p['gutenberg_digest'] ?? null ) || ! preg_match( '/^sha256:[0-9a-f]{64}$/D', $p['gutenberg_digest'] ) ) {
		return $bad();
	}
	if ( ! is_int( $p['wp_db_version'] ?? null ) || $p['wp_db_version'] <= 0 ) {
		return $bad();
	}
	if ( ! sagnis_update_validate_change( $p['change'] ?? null ) ) {
		return $bad();
	}
	if ( ! sagnis_update_is_allowed_https_url( $p['package_url'] ?? null, sagnis_update_allowed_package_hosts() ) || ! str_ends_with( (string) $p['package_url'], '.zip' ) ) {
		return $bad( 'sagnis_update_untrusted_package_url', 'Package URL is not on an allowlisted HTTPS host or does not end in .zip.' );
	}
	$sha = $p['sha256'] ?? null;
	if ( ! is_string( $sha ) || 64 !== strlen( $sha ) || ! ctype_xdigit( $sha ) ) {
		return $bad();
	}
	if ( ! is_int( $p['size'] ?? null ) || $p['size'] <= 0 ) {
		return $bad();
	}
	if ( isset( $p['notes_url'] ) ) {
		$note_hosts = array_merge( sagnis_update_allowed_package_hosts(), sagnis_update_allowed_manifest_hosts() );
		if ( ! sagnis_update_is_allowed_https_url( $p['notes_url'], $note_hosts ) ) {
			return $bad( 'sagnis_update_untrusted_package_url', 'Release notes URL failed HTTPS host validation.' );
		}
	}
	$p['sha256'] = strtolower( $sha );
	if ( ! isset( $p['wp_version'] ) ) {
		$p['wp_version'] = $p['wp_compat'];
	}
	return $p;
}

/**
 * Validates channel pointer payload fields after signature verification.
 */
function sagnis_update_validate_channel_pointer_payload( $p, $now_ts ) {
	if ( ! is_array( $p ) || sagnis_update_is_list( $p ) || ( $p['type'] ?? '' ) !== 'channel_pointer' ) {
		return sagnis_update_error( 'sagnis_update_type_mismatch', 'Expected channel_pointer payload.' );
	}
	$bad = static function ( $code = 'sagnis_update_invalid_payload', $msg = 'Channel pointer payload field validation failed.' ) {
		return sagnis_update_error( $code, $msg );
	};
	$channel = $p['channel'] ?? null;
	if ( ! is_string( $channel ) || ! in_array( $channel, array( 'alpha', 'beta', 'stable' ), true ) || ( $p['stage'] ?? null ) !== $channel ) {
		return $bad( 'sagnis_update_invalid_channel', 'Channel must be alpha, beta, or stable and match pointer stage.' );
	}
	if ( isset( $p['line'] ) && ( ! is_string( $p['line'] ) || ! preg_match( '/^\d+\.\d+$/D', $p['line'] ) || 'stable' !== $channel ) ) {
		return $bad();
	}
	if ( ! sagnis_update_is_base_version( $p['version'] ?? null ) ) {
		return $bad( 'sagnis_update_invalid_version', 'Invalid target base version.' );
	}
	$artifact = $p['artifact_version'] ?? null;
	$build_id = $p['build_id'] ?? null;
	if ( ! sagnis_update_artifact_matches_build( $artifact, $p['version'], $build_id ) ) {
		return $bad();
	}
	if ( ! is_int( $p['sequence'] ?? null ) || $p['sequence'] <= 0 || ! is_int( $p['minimum_safe_sequence'] ?? null ) || $p['minimum_safe_sequence'] < 0 ) {
		return $bad();
	}
	$issued_ts  = sagnis_update_parse_utc_iso( $p['issued_at'] ?? null );
	$expires_ts = sagnis_update_parse_utc_iso( $p['expires_at'] ?? null );
	if ( null === $issued_ts || null === $expires_ts || $expires_ts <= $issued_ts || $issued_ts > $now_ts + SAGNIS_UPDATE_CLOCK_SKEW_SECONDS ) {
		return $bad( 'sagnis_update_invalid_timestamp', 'Pointer timestamps are invalid or too far in the future.' );
	}
	if ( $now_ts > $expires_ts ) {
		return $bad( 'sagnis_update_expired_manifest', 'Channel pointer has expired.' );
	}
	if ( ! sagnis_update_is_allowed_https_url( $p['manifest_url'] ?? null, sagnis_update_allowed_manifest_hosts() ) || parse_url( $p['manifest_url'], PHP_URL_PATH ) !== '/updates/builds/' . $artifact . '.json' ) {
		return $bad( 'sagnis_update_untrusted_package_url', 'Pointer manifest_url failed host or build-path validation.' );
	}
	$yanked = $p['yanked_builds'] ?? null;
	if ( ! is_array( $yanked ) || ! sagnis_update_is_list( $yanked ) || count( $yanked ) > 500 ) {
		return $bad();
	}
	foreach ( $yanked as $item ) {
		if ( ! sagnis_update_is_artifact_string( $item ) ) {
			return $bad();
		}
	}
	if ( isset( $p['minimum_safe_version'] ) && null !== $p['minimum_safe_version'] && ! sagnis_update_is_base_version( $p['minimum_safe_version'] ) ) {
		return $bad();
	}
	return $p;
}

/**
 * Verifies envelope signature and strict schema for expected payload type.
 *
 * @param string|array $input         Raw JSON string or decoded envelope array.
 * @param string       $expected_type 'release_manifest' or 'channel_pointer'.
 * @param int|null     $now_ts        Injectable Unix timestamp for deterministic checks.
 * @return array|WP_Error Normalized signed payload only after all checks pass.
 */
function sagnis_update_verify_manifest( $input, $expected_type = 'release_manifest', $now_ts = null ) {
	if ( ! sagnis_update_sodium_available( false ) ) {
		return sagnis_update_error( 'sagnis_update_sodium_missing', 'PHP Sodium signature functions are unavailable (native extension and sodium_compat fallback).' );
	}
	if ( ! in_array( $expected_type, array( 'release_manifest', 'channel_pointer' ), true ) ) {
		return sagnis_update_error( 'sagnis_update_invalid_payload', 'Unsupported expected manifest type.' );
	}
	if ( is_string( $input ) ) {
		if ( strlen( $input ) > SAGNIS_UPDATE_MAX_MANIFEST_BYTES ) {
			return sagnis_update_error( 'sagnis_update_manifest_too_large', 'Manifest exceeds maximum byte size.' );
		}
		$envelope = json_decode( $input, true, 32 );
		if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $envelope ) ) {
			return sagnis_update_error( 'sagnis_update_invalid_json', 'Manifest JSON could not be parsed.' );
		}
	} elseif ( is_array( $input ) ) {
		try {
			if ( strlen( sagnis_update_canonical_json( $input ) ) > SAGNIS_UPDATE_MAX_MANIFEST_BYTES ) {
				return sagnis_update_error( 'sagnis_update_manifest_too_large', 'Manifest exceeds maximum byte size.' );
			}
		} catch ( Throwable $e ) {
			return sagnis_update_error( 'sagnis_update_invalid_json', 'Manifest array could not be encoded.' );
		}
		$envelope = $input;
	} else {
		return sagnis_update_error( 'sagnis_update_invalid_json', 'Manifest must be JSON string or array.' );
	}

	if ( sagnis_update_is_list( $envelope ) ) {
		return sagnis_update_error( 'sagnis_update_invalid_envelope', 'Envelope must be a JSON object.' );
	}
	$keys = array_keys( $envelope );
	sort( $keys, SORT_STRING );
	if ( array( 'key_id', 'payload', 'schema_version', 'signature' ) !== $keys || 1 !== ( $envelope['schema_version'] ?? null ) || ! is_int( $envelope['schema_version'] ) ) {
		return sagnis_update_error( 'sagnis_update_invalid_envelope', 'Envelope has invalid keys or schema_version.' );
	}
	$key_id = $envelope['key_id'];
	if ( ! is_string( $key_id ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/D', $key_id ) ) {
		return sagnis_update_error( 'sagnis_update_unknown_key', 'Invalid key_id.' );
	}
	$trusted = sagnis_update_trusted_public_keys();
	if ( ! isset( $trusted[ $key_id ] ) || ! is_string( $trusted[ $key_id ] ) ) {
		return sagnis_update_error( 'sagnis_update_unknown_key', 'Envelope key_id is not pinned.' );
	}
	$public_key = sagnis_update_base64_decode( $trusted[ $key_id ] );
	if ( is_wp_error( $public_key ) || 32 !== strlen( $public_key ) ) {
		return sagnis_update_error( 'sagnis_update_unknown_key', 'Pinned public key encoding is invalid.' );
	}
	$signature = sagnis_update_base64_decode( $envelope['signature'] ?? null );
	if ( is_wp_error( $signature ) || 64 !== strlen( $signature ) ) {
		return sagnis_update_error( 'sagnis_update_bad_signature', 'Detached signature is malformed.' );
	}
	$payload = $envelope['payload'] ?? null;
	if ( ! is_array( $payload ) || sagnis_update_is_list( $payload ) || array() === $payload ) {
		return sagnis_update_error( 'sagnis_update_invalid_payload', 'Envelope payload must be an object.' );
	}
	try {
		$canonical = sagnis_update_canonical_json( $payload );
	} catch ( Throwable $e ) {
		return sagnis_update_error( 'sagnis_update_invalid_json', 'Payload cannot be canonicalized.' );
	}
	try {
		$valid = sagnis_update_verify_detached_memoized( $signature, $canonical, $public_key );
	} catch ( Throwable $e ) {
		return sagnis_update_error( 'sagnis_update_bad_signature', 'Signature verification failed.' );
	}
	if ( ! $valid ) {
		return sagnis_update_error( 'sagnis_update_bad_signature', 'Detached signature does not match canonical payload.' );
	}

	$now = null === $now_ts ? time() : (int) $now_ts;
	return 'release_manifest' === $expected_type
		? sagnis_update_validate_release_manifest_payload( $payload, $now )
		: sagnis_update_validate_channel_pointer_payload( $payload, $now );
}

function sagnis_update_verify_release_manifest( $input, $now_ts = null ) {
	return sagnis_update_verify_manifest( $input, 'release_manifest', $now_ts );
}

function sagnis_update_verify_channel_pointer( $input, $now_ts = null ) {
	return sagnis_update_verify_manifest( $input, 'channel_pointer', $now_ts );
}

/**
 * Whether an artifact/base is matched by pointer yanked_builds entries.
 *
 * Exact artifact strings match single builds; a bare base X.Y.Z entry matches
 * every build of that base version (release runbook contract).
 *
 * @param string $artifact_version Full artifact version (e.g. 1.0.0-build.<UTC> or Stable X.Y.Z).
 * @param string $base_version     Base product version X.Y.Z.
 * @param mixed  $yanked           Pointer yanked_builds array.
 * @return bool
 */
function sagnis_update_is_yanked_in_list( $artifact_version, $base_version, $yanked ) {
	if ( ! is_array( $yanked ) || empty( $yanked ) ) {
		return false;
	}
	if ( is_string( $artifact_version ) && '' !== $artifact_version && in_array( $artifact_version, $yanked, true ) ) {
		return true;
	}
	return is_string( $base_version ) && '' !== $base_version && in_array( $base_version, $yanked, true );
}

/**
 * Pure policy check: version allowed by pointer yanked/minimum-safe policy.
 */
function sagnis_update_is_version_allowed_by_policy( $version, $pointer_payload, $artifact_version = '' ) {
	if ( ! is_string( $version ) || '' === $version || ! is_array( $pointer_payload ) ) {
		return false;
	}
	$artifact = ( is_string( $artifact_version ) && '' !== $artifact_version ) ? $artifact_version : $version;
	if ( sagnis_update_is_yanked_in_list( $artifact, $version, $pointer_payload['yanked_builds'] ?? array() ) ) {
		return false;
	}
	if ( isset( $pointer_payload['minimum_safe_version'] ) && is_string( $pointer_payload['minimum_safe_version'] ) && '' !== $pointer_payload['minimum_safe_version'] && version_compare( $version, $pointer_payload['minimum_safe_version'], '<' ) ) {
		return false;
	}
	return true;
}

/**
 * Pure policy helper for update candidates. Caller must have verified signatures.
 * Returns true/false. Explicit rollback bypasses newer-build/version check only.
 */
function sagnis_update_is_candidate_allowed( $manifest, $pointer, $installed_meta, $context = array() ) {
	if ( ! is_array( $manifest ) || ! is_array( $pointer ) || ! is_array( $installed_meta ) ) {
		return false;
	}
	if ( ! sagnis_update_payload_ids_match( $manifest, $pointer ) ) {
		return false;
	}
	$selected_channel = (string) ( $context['selected_channel'] ?? ( $installed_meta['update_channel'] ?? '' ) );
	if ( ! in_array( $selected_channel, array( 'alpha', 'beta', 'stable' ), true ) || ( $pointer['channel'] ?? '' ) !== $selected_channel || ( $manifest['channel'] ?? $selected_channel ) !== $selected_channel ) {
		return false;
	}
	$installed_base = (string) ( $installed_meta['version'] ?? '' );
	if ( ! sagnis_update_is_base_version( $installed_base ) ) {
		return false;
	}
	$installed_line = implode( '.', array_slice( explode( '.', $installed_base ), 0, 2 ) );
	$line = (string) ( $context['line'] ?? $installed_line );
	if ( ! empty( $pointer['line'] ) && $pointer['line'] !== $line ) {
		return false;
	}
	if ( (int) ( $pointer['minimum_safe_sequence'] ?? 0 ) > (int) ( $pointer['sequence'] ?? 0 ) ) {
		return false;
	}
	if ( isset( $context['last_seen_sequence'] ) && (int) $pointer['sequence'] <= (int) $context['last_seen_sequence'] ) {
		return false;
	}
	$artifact = (string) $manifest['artifact_version'];
	$yanked = is_array( $pointer['yanked_builds'] ?? null ) ? $pointer['yanked_builds'] : array();
	if ( sagnis_update_is_yanked_in_list( $artifact, (string) $manifest['version'], $yanked ) ) {
		return false;
	}
	$version_policy = array( 'minimum_safe_version' => $pointer['minimum_safe_version'] ?? null, 'yanked_builds' => array() );
	if ( ! sagnis_update_is_version_allowed_by_policy( (string) $manifest['version'], $version_policy ) ) {
		return false;
	}

	$rollback = ! empty( $context['rollback'] );
	if ( ! $rollback ) {
		$cmp = sagnis_update_compare_versions( $manifest['version'], $installed_base );
		if ( $cmp < 0 ) {
			return false;
		}
		if ( 0 === $cmp ) {
			$current_build = (string) ( $installed_meta['build_id'] ?? '' );
			$target_build  = (string) $manifest['build_id'];
			if ( ctype_digit( $current_build ) && sagnis_update_compare_decimal_strings( $target_build, $current_build ) <= 0 ) {
				return false;
			}
		}
	}

	$php = (string) ( $context['php_version'] ?? ( $installed_meta['php_version'] ?? PHP_VERSION ) );
	return version_compare( $php, (string) $manifest['requires_php'], '>=' );
}

