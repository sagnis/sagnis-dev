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
	if ( ! is_string( $artifact ) || ! is_string( $build_id ) || ! preg_match( '/^\d{14}$/D', $build_id ) ) {
		return $bad();
	}
	if ( $artifact === $base ) {
		// Stable artifacts may still carry build metadata timestamp as build_id.
	} elseif ( $artifact === $base . '-build.' . $build_id ) {
		// Pre-stable full artifact version.
	} else {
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
	if ( ! is_string( $build_id ) || ! preg_match( '/^\d{14}$/D', $build_id ) || ! is_string( $artifact ) || ( $artifact !== $p['version'] && $artifact !== $p['version'] . '-build.' . $build_id ) ) {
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
	if ( ! extension_loaded( 'sodium' ) || ! function_exists( 'sodium_crypto_sign_verify_detached' ) ) {
		return sagnis_update_error( 'sagnis_update_sodium_missing', 'PHP sodium extension is required for update verification.' );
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
		$valid = sodium_crypto_sign_verify_detached( $signature, $canonical, $public_key );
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
 * Pure policy check: version allowed by pointer yanked/minimum-safe policy.
 */
function sagnis_update_is_version_allowed_by_policy( $version, $pointer_payload ) {
	if ( ! is_string( $version ) || '' === $version || ! is_array( $pointer_payload ) ) {
		return false;
	}
	if ( ! empty( $pointer_payload['yanked_builds'] ) && is_array( $pointer_payload['yanked_builds'] ) && in_array( $version, $pointer_payload['yanked_builds'], true ) ) {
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
	foreach ( array( 'version', 'build_id', 'artifact_version' ) as $key ) {
		if ( ! isset( $manifest[ $key ], $pointer[ $key ] ) || $manifest[ $key ] !== $pointer[ $key ] ) {
			return false;
		}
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
	if ( in_array( $artifact, $yanked, true ) ) {
		return false;
	}
	$version_policy = array( 'minimum_safe_version' => $pointer['minimum_safe_version'] ?? null, 'yanked_builds' => array() );
	if ( ! sagnis_update_is_version_allowed_by_policy( (string) $manifest['version'], $version_policy ) ) {
		return false;
	}

	$rollback = ! empty( $context['rollback'] );
	if ( ! $rollback ) {
		$cmp = version_compare( (string) $manifest['version'], $installed_base, '>' ) ? 1 : ( version_compare( (string) $manifest['version'], $installed_base, '<' ) ? -1 : 0 );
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

/**
 * Backwards-compatible pure version-only offer helper. Release payloads are channel-independent.
 */
function sagnis_update_is_version_offered( $payload, $current_version, $channel = null, $installed_channel = null ) {
	unset( $installed_channel );
	if ( ! is_array( $payload ) || ! isset( $payload['version'] ) || ! version_compare( (string) $payload['version'], (string) $current_version, '>' ) ) {
		return false;
	}
	if ( null !== $channel && ! in_array( $channel, array( 'alpha', 'beta', 'stable' ), true ) ) {
		return false;
	}
	return true;
}

/**
 * Strict monotonic pointer sequence freshness (higher only).
 */
function sagnis_update_manifest_sequence_is_fresh( $sequence, $last_seen_sequence ) {
	return is_int( $sequence ) && is_int( $last_seen_sequence ) && $sequence > 0 && $sequence > $last_seen_sequence;
}
