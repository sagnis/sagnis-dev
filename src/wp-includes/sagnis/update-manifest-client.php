<?php
/**
 * Signed channel pointer -> release manifest update client (#94).
 *
 * Discovery uses ONLY Ed25519-signed channel_pointer and release_manifest envelopes
 * verified by update-verify.php (#92). Never falls back to unsigned GitHub API or
 * unsigned manual feeds. All network responses are verified before caching and
 * re-verified on every cache read.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/update-verify.php';

if ( ! defined( 'SAGNIS_UPDATE_CACHE_TTL_POSITIVE' ) ) {
	define( 'SAGNIS_UPDATE_CACHE_TTL_POSITIVE', 1800 );
}
if ( ! defined( 'SAGNIS_UPDATE_CACHE_TTL_NEGATIVE' ) ) {
	define( 'SAGNIS_UPDATE_CACHE_TTL_NEGATIVE', 1200 );
}

/**
 * Canonical GitHub mirror release download base URL for signed update metadata.
 */
function sagnis_update_client_mirror_base_url() {
	$repo = function_exists( 'sagnis_release_update_repo' ) ? sagnis_release_update_repo() : 'sagnis/sagnis-dev';
	return 'https://github.com/' . $repo . '/releases/download/update-metadata';
}

/**
 * Validates a pointer key (alpha, beta, stable, stable-X.Y).
 */
function sagnis_update_client_is_pointer_key( $key ) {
	return is_string( $key ) && 1 === preg_match( '/^(?:alpha|beta|stable|stable-\d+\.\d+)$/D', $key );
}

/**
 * Resolves channel pointer key and optional expected maintenance line.
 * Stable defaults to the `stable` pointer; `sagnis.stable_line_pointer` filter can
 * return a strict X.Y line string to use `stable-<X.Y>` deterministically.
 *
 * @return array{channel:string,pointer_key:string,line:?string}|null
 */
function sagnis_update_client_pointer_selection( $channel ) {
	if ( ! in_array( $channel, array( 'alpha', 'beta', 'stable' ), true ) ) {
		return null;
	}
	$pointer_key = $channel;
	$line        = null;
	if ( 'stable' === $channel ) {
		$filtered_line = apply_filters( 'sagnis.stable_line_pointer', '', $channel );
		if ( is_string( $filtered_line ) && 1 === preg_match( '/^\d+\.\d+$/D', $filtered_line ) ) {
			$line        = $filtered_line;
			$pointer_key = 'stable-' . $line;
		}
	}
	return array( 'channel' => $channel, 'pointer_key' => $pointer_key, 'line' => $line );
}

/**
 * Canonical website signed pointer URL for a pointer key.
 */
function sagnis_update_client_pointer_url( $pointer_key ) {
	if ( ! sagnis_update_client_is_pointer_key( $pointer_key ) ) {
		return '';
	}
	$url = 'https://sagnis.org/updates/channels/' . $pointer_key . '.json';
	$url = apply_filters( 'sagnis.update_pointer_url', $url, $pointer_key );
	return sagnis_update_client_is_allowed_manifest_url( $url ) ? $url : '';
}

/**
 * Canonical GitHub `update-metadata` mirror URL for a signed pointer.
 */
function sagnis_update_client_pointer_mirror_url( $pointer_key ) {
	if ( ! sagnis_update_client_is_pointer_key( $pointer_key ) ) {
		return '';
	}
	return sagnis_update_client_mirror_base_url() . '/' . $pointer_key . '-latest.json';
}

/**
 * Canonical GitHub `update-metadata` mirror URL for an immutable signed build manifest.
 */
function sagnis_update_client_manifest_mirror_url( $artifact_version ) {
	if ( ! function_exists( 'sagnis_update_is_artifact_string' ) || ! sagnis_update_is_artifact_string( $artifact_version ) ) {
		return '';
	}
	return sagnis_update_client_mirror_base_url() . '/' . $artifact_version . '.json';
}

/**
 * Whether a host string is a plain DNS hostname (never an IP literal or localhost).
 */
function sagnis_update_client_is_safe_dns_host( $host ) {
	if ( ! is_string( $host ) || '' === $host || strlen( $host ) > 253 ) {
		return false;
	}
	$host = strtolower( rtrim( $host, '.' ) );
	if ( 1 !== preg_match( '/^(?=.{1,253}$)[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/D', $host ) ) {
		return false;
	}
	if ( 'localhost' === $host || str_ends_with( $host, '.localhost' ) || str_ends_with( $host, '.local' ) || str_ends_with( $host, '.internal' ) ) {
		return false;
	}
	if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) || false !== inet_pton( $host ) ) {
		return false;
	}
	return true;
}

/**
 * Allowed website manifest hostnames after sagnis.update_allowed_manifest_hosts,
 * with IP literals and localhost/private-style names stripped fail-closed.
 *
 * @return string[]
 */
function sagnis_update_client_allowed_manifest_hosts() {
	$hosts = sagnis_update_allowed_manifest_hosts();
	$safe  = array();
	foreach ( $hosts as $h ) {
		if ( sagnis_update_client_is_safe_dns_host( $h ) ) {
			$safe[] = strtolower( rtrim( $h, '.' ) );
		}
	}
	return array_values( array_unique( $safe ) );
}

/**
 * Strict HTTPS URL on allowlisted website manifest hosts (no userinfo/query/fragment/IP).
 */
function sagnis_update_client_is_allowed_manifest_url( $url ) {
	if ( ! is_string( $url ) || 0 !== strpos( $url, 'https://' ) ) {
		return false;
	}
	return sagnis_update_is_allowed_https_url( $url, sagnis_update_client_allowed_manifest_hosts() );
}

/**
 * Whether URL is a canonical constructed GitHub update-metadata mirror URL for
 * our metadata repo (only exact pointer-manifest mirror paths are permitted).
 */
function sagnis_update_client_is_github_mirror_url( $url ) {
	if ( ! is_string( $url ) || '' === $url ) {
		return false;
	}
	$base = sagnis_update_client_mirror_base_url() . '/';
	if ( 0 !== strpos( $url, $base ) ) {
		return false;
	}
	$rest = substr( $url, strlen( $base ) );
	if ( preg_match( '/^(.+)-latest\.json$/D', $rest, $m ) ) {
		return sagnis_update_client_is_pointer_key( $m[1] ) && $url === sagnis_update_client_pointer_mirror_url( $m[1] );
	}
	if ( preg_match( '/^(.+)\.json$/D', $rest, $m ) ) {
		return sagnis_update_is_artifact_string( $m[1] ) && $url === sagnis_update_client_manifest_mirror_url( $m[1] );
	}
	return false;
}

/**
 * Master fetch URL allowlist used before any wp_remote_get call.
 */
function sagnis_update_client_is_fetchable_url( $url ) {
	return sagnis_update_client_is_allowed_manifest_url( $url ) || sagnis_update_client_is_github_mirror_url( $url );
}

/**
 * Extracts a header value from a WP HTTP response array or case-insensitive header map.
 */
function sagnis_update_client_response_header( $response, $name ) {
	if ( function_exists( 'wp_remote_retrieve_header' ) ) {
		$v = wp_remote_retrieve_header( $response, $name );
		if ( is_string( $v ) && '' !== $v ) {
			return $v;
		}
	}
	$headers = isset( $response['headers'] ) ? $response['headers'] : null;
	if ( is_array( $headers ) || $headers instanceof Traversable || ( is_object( $headers ) && $headers instanceof ArrayAccess ) ) {
		foreach ( array( $name, strtolower( $name ), strtoupper( $name ) ) as $candidate ) {
			if ( isset( $headers[ $candidate ] ) && is_scalar( $headers[ $candidate ] ) ) {
				return (string) $headers[ $candidate ];
			}
		}
		if ( is_iterable( $headers ) ) {
			foreach ( $headers as $k => $v ) {
				if ( is_string( $k ) && 0 === strcasecmp( $k, $name ) && is_scalar( $v ) ) {
					return (string) $v;
				}
			}
		}
	}
	return '';
}

/**
 * Bounded telemetry-free GET with strict URL pre-validation and optional ETag.
 *
 * @return array{code:int,body:string,etag:string,error:string}
 */
function sagnis_update_client_http_get( $url, $etag = '' ) {
	$fail = static function ( $err, $code = 0 ) {
		return array( 'code' => $code, 'body' => '', 'etag' => '', 'error' => $err );
	};
	if ( ! sagnis_update_client_is_fetchable_url( $url ) ) {
		return $fail( 'invalid_url' );
	}
	if ( ! function_exists( 'wp_remote_get' ) ) {
		return $fail( 'transport_unavailable' );
	}

	$timeout = apply_filters( 'sagnis.update_http_timeout', 8 );
	$timeout = is_numeric( $timeout ) ? max( 2.0, min( 15.0, (float) $timeout ) ) : 8.0;

	$base_version = function_exists( 'sagnis_version' ) ? sagnis_version() : ( defined( 'SAGNIS_VERSION' ) ? (string) SAGNIS_VERSION : '1.0.0' );
	$headers      = array(
		'Accept'     => 'application/json',
		'User-Agent' => 'SagnisUpdateCheck/' . $base_version,
	);
	if ( is_string( $etag ) && '' !== $etag ) {
		$clean_etag = substr( preg_replace( '/[\r\n]/', '', $etag ), 0, 255 );
		if ( '' !== $clean_etag ) {
			$headers['If-None-Match'] = $clean_etag;
		}
	}

	$max_bytes = defined( 'SAGNIS_UPDATE_MAX_MANIFEST_BYTES' ) ? SAGNIS_UPDATE_MAX_MANIFEST_BYTES : 65536;
	// Redirect hops must also pass the Sagnis fetchable URL allowlist (never leave allowlist or downgrade to HTTP).
	$redirect_guard = static function ( $location ) {
		if ( ! sagnis_update_client_is_fetchable_url( (string) $location ) ) {
			throw new WpOrg\Requests\Exception( 'Redirect target failed Sagnis update URL validation.', 'sagnis_update_redirect_blocked' );
		}
	};
	$hook_added = function_exists( 'add_action' );
	if ( $hook_added ) {
		add_action( 'requests-before_redirect', $redirect_guard, 10, 1 );
	}

	try {
		$response = wp_remote_get(
			$url,
			array(
				'method'             => 'GET',
				'timeout'            => $timeout,
				'redirection'        => 2,
				'blocking'           => true,
				'reject_unsafe_urls' => true,
				'limit_response_size' => $max_bytes + 1,
				'headers'            => $headers,
			)
		);
	} finally {
		if ( $hook_added && function_exists( 'remove_action' ) ) {
			remove_action( 'requests-before_redirect', $redirect_guard, 10 );
		}
	}
	if ( ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) || ! is_array( $response ) ) {
		return $fail( 'transport_error' );
	}
	$code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : (int) ( $response['response']['code'] ?? 0 );
	$body = function_exists( 'wp_remote_retrieve_body' ) ? (string) wp_remote_retrieve_body( $response ) : (string) ( $response['body'] ?? '' );
	if ( $code < 100 ) {
		return $fail( 'transport_error' );
	}
	if ( 304 === $code ) {
		return array( 'code' => 304, 'body' => '', 'etag' => sagnis_update_client_response_header( $response, 'etag' ), 'error' => '' );
	}
	if ( 200 !== $code ) {
		return $fail( 'http_' . $code, $code );
	}
	if ( '' === $body || strlen( $body ) > $max_bytes ) {
		return $fail( 'empty_or_oversize_body', $code );
	}
	return array( 'code' => 200, 'body' => $body, 'etag' => sagnis_update_client_response_header( $response, 'etag' ), 'error' => '' );
}

/**
 * Verifies and normalizes a pointer envelope for the selected channel/line context.
 *
 * @return array|WP_Error
 */
function sagnis_update_client_verify_pointer_envelope( $input, $selection, $now_ts = null ) {
	if ( ! is_array( $selection ) || empty( $selection['channel'] ) || empty( $selection['pointer_key'] ) ) {
		return sagnis_update_error( 'sagnis_update_invalid_channel', 'Invalid pointer selection context.' );
	}
	$p = sagnis_update_verify_channel_pointer( $input, $now_ts );
	if ( is_wp_error( $p ) ) {
		return $p;
	}
	if ( ( $p['channel'] ?? '' ) !== $selection['channel'] || ( $p['stage'] ?? '' ) !== $selection['channel'] ) {
		return sagnis_update_error( 'sagnis_update_channel_mismatch', 'Pointer channel or stage does not match selected channel.' );
	}
	if ( null !== ( $selection['line'] ?? null ) ) {
		if ( ( $p['line'] ?? null ) !== $selection['line'] ) {
			return sagnis_update_error( 'sagnis_update_line_mismatch', 'Pointer line does not match selected stable line.' );
		}
	}
	return $p;
}

/**
 * Target identity fingerprint used for equal-sequence replay comparisons.
 */
function sagnis_update_client_target_fingerprint( $pointer ) {
	return array(
		'version'          => (string) ( $pointer['version'] ?? '' ),
		'artifact_version' => (string) ( $pointer['artifact_version'] ?? '' ),
		'build_id'         => (string) ( $pointer['build_id'] ?? '' ),
	);
}

/**
 * Option key storing integer last-seen sequence for a pointer key (non-autoloaded).
 */
function sagnis_update_client_sequence_option_key( $pointer_key ) {
	return 'sagnis_last_seq_' . preg_replace( '/[^a-zA-Z0-9_.-]/', '', (string) $pointer_key );
}

/**
 * Option key storing last accepted target fingerprint (non-autoloaded).
 */
function sagnis_update_client_target_option_key( $pointer_key ) {
	return 'sagnis_last_target_' . preg_replace( '/[^a-zA-Z0-9_.-]/', '', (string) $pointer_key );
}

/**
 * Pure sequence anti-replay rule:
 * - sequence < last seen: always rejected.
 * - sequence == last seen: accepted ONLY when target version/build_id/artifact_version
 *   are identical to last accepted target (policy refresh / cached re-fetch safe).
 * - sequence > last seen: accepted.
 *
 * @return true|WP_Error
 */
function sagnis_update_client_check_sequence( $pointer_payload, $pointer_key ) {
	$seq = isset( $pointer_payload['sequence'] ) ? (int) $pointer_payload['sequence'] : 0;
	if ( $seq <= 0 ) {
		return sagnis_update_error( 'sagnis_update_replay_sequence', 'Pointer sequence must be a positive integer.' );
	}
	$last_seq = 0;
	if ( function_exists( 'get_option' ) ) {
		$stored = get_option( sagnis_update_client_sequence_option_key( $pointer_key ), 0 );
		if ( is_int( $stored ) || ( is_string( $stored ) && ctype_digit( $stored ) ) ) {
			$last_seq = max( 0, (int) $stored );
		}
	}
	if ( $seq < $last_seq ) {
		return sagnis_update_error( 'sagnis_update_replay_sequence', 'Pointer sequence is lower than last seen sequence.' );
	}
	if ( $seq === $last_seq && $last_seq > 0 ) {
		$last_target = function_exists( 'get_option' ) ? get_option( sagnis_update_client_target_option_key( $pointer_key ), null ) : null;
		if ( ! is_array( $last_target ) || $last_target !== sagnis_update_client_target_fingerprint( $pointer_payload ) ) {
			return sagnis_update_error( 'sagnis_update_replay_target_mismatch', 'Equal sequence pointer targets a different build.' );
		}
	}
	return true;
}

/**
 * Persists last-seen sequence (integer, non-autoloaded) and target fingerprint
 * only after caller verified the signed pointer and accepted its sequence.
 */
function sagnis_update_client_persist_sequence( $pointer_payload, $pointer_key ) {
	if ( ! function_exists( 'update_option' ) ) {
		return;
	}
	update_option( sagnis_update_client_sequence_option_key( $pointer_key ), (int) $pointer_payload['sequence'], false );
	update_option( sagnis_update_client_target_option_key( $pointer_key ), sagnis_update_client_target_fingerprint( $pointer_payload ), false );
}

/**
 * Builds backwards-compatible `latest` summary strictly from a verified manifest.
 */
function sagnis_update_client_latest_from_manifest( $manifest, $pointer ) {
	$artifact = (string) $manifest['artifact_version'];
	$tag      = 'v' . $artifact;
	$repo     = function_exists( 'sagnis_release_update_repo' ) ? sagnis_release_update_repo() : 'sagnis/sagnis-dev';
	return array(
		'version'          => (string) $manifest['version'],
		'artifact_version' => $artifact,
		'build_id'         => (string) $manifest['build_id'],
		'zip_url'          => (string) $manifest['package_url'],
		'package_url'      => (string) $manifest['package_url'],
		'zip_name'         => 'sagnis-' . $artifact . '.zip',
		'sha256'           => (string) $manifest['sha256'],
		'notes_url'        => isset( $manifest['notes_url'] ) ? (string) $manifest['notes_url'] : ( 'https://github.com/' . $repo . '/releases/tag/' . $tag ),
		'requires_php'     => (string) $manifest['requires_php'],
		'wp_compat'        => (string) ( $manifest['wp_compat'] ?? $manifest['wp_version'] ?? '' ),
		'wp_version'       => (string) ( $manifest['wp_version'] ?? $manifest['wp_compat'] ?? '' ),
		'sequence'         => (int) $pointer['sequence'],
		'manifest_seq'     => (int) $manifest['sequence'],
		'issued_at'        => (string) $manifest['issued_at'],
	);
}

/**
 * Pure candidate policy/offer evaluation for verified pointer + manifest.
 * Also exposes bump metadata and base comparison for #95 auto-update/native apply.
 *
 * @return array<string,mixed>
 */
function sagnis_update_client_evaluate_candidate( $manifest, $pointer, $channel, $installed_meta = null, $line = null ) {
	if ( null === $installed_meta ) {
		$installed_meta = array(
			'version'        => function_exists( 'sagnis_version' ) ? sagnis_version() : '1.0.0',
			'build_id'       => function_exists( 'sagnis_build_id' ) ? sagnis_build_id() : '',
			'artifact_version' => function_exists( 'sagnis_artifact_version' ) ? sagnis_artifact_version() : '',
			'update_channel' => $channel,
		);
	}
	$installed_base  = (string) ( $installed_meta['version'] ?? '' );
	$target_base     = is_array( $manifest ) ? (string) ( $manifest['version'] ?? '' ) : '';
	$base_cmp       = version_compare( $target_base, $installed_base, '>' ) ? 1 : ( version_compare( $target_base, $installed_base, '<' ) ? -1 : 0 );
	$php_req        = is_array( $manifest ) ? (string) ( $manifest['requires_php'] ?? '99.0' ) : '99.0';
	$php_version    = (string) ( $installed_meta['php_version'] ?? PHP_VERSION );
	$php_ok         = '' !== $php_version && version_compare( $php_version, $php_req, '>=' );

	$candidate_yanked = false;
	$min_safe_seq_ok  = false;
	$min_ver_ok       = false;
	$installed_yanked = false;
	$installed_below_min = false;

	if ( is_array( $pointer ) && isset( $pointer['minimum_safe_sequence'], $pointer['sequence'] ) ) {
		$min_safe_seq_ok  = (int) $pointer['minimum_safe_sequence'] <= (int) $pointer['sequence'];
		$yanked           = is_array( $pointer['yanked_builds'] ?? null ) ? $pointer['yanked_builds'] : array();
		$artifact         = (string) ( $manifest['artifact_version'] ?? '' );
		$candidate_yanked = sagnis_update_is_yanked_in_list( $artifact, (string) ( $manifest['version'] ?? '' ), $yanked );
		$min_version      = isset( $pointer['minimum_safe_version'] ) && is_string( $pointer['minimum_safe_version'] ) && '' !== $pointer['minimum_safe_version'] ? $pointer['minimum_safe_version'] : null;
		$min_ver_ok       = null === $min_version || ! version_compare( $target_base, $min_version, '<' );

		$inst_artifact = (string) ( $installed_meta['artifact_version'] ?? '' );
		$inst_bid      = (string) ( $installed_meta['build_id'] ?? '' );
		$inst_full     = ctype_digit( $inst_bid ) ? $installed_base . '-build.' . $inst_bid : '';
		$installed_yanked = sagnis_update_is_yanked_in_list( $inst_artifact, $installed_base, $yanked ) || ( '' !== $inst_full && in_array( $inst_full, $yanked, true ) );
		$installed_below_min = null !== $min_version && sagnis_update_is_base_version( $installed_base ) && version_compare( $installed_base, $min_version, '<' );
	}

	$channel_match = is_array( $pointer ) && in_array( $channel, array( 'alpha', 'beta', 'stable' ), true )
		&& ( $pointer['channel'] ?? '' ) === $channel && ( $pointer['stage'] ?? '' ) === $channel;
	$line_match = true;
	if ( null !== $line ) {
		$line_match = is_array( $pointer ) && ( $pointer['line'] ?? null ) === $line;
	}
	$ids_match = is_array( $manifest ) && is_array( $pointer );
	foreach ( array( 'version', 'build_id', 'artifact_version' ) as $k ) {
		if ( $ids_match && ( (string) ( $manifest[ $k ] ?? '' ) !== (string) ( $pointer[ $k ] ?? '' ) ) ) {
			$ids_match = false;
		}
	}

	$policy_allowed = $channel_match && $line_match && $ids_match && $min_safe_seq_ok && ! $candidate_yanked && $min_ver_ok;

	$context = array(
		'selected_channel' => $channel,
		'php_version'      => $php_version,
	);
	if ( null !== $line ) {
		$context['line'] = $line;
	}
	$candidate_allowed = false;
	if ( is_array( $manifest ) && is_array( $pointer ) && function_exists( 'sagnis_update_is_candidate_allowed' ) ) {
		$candidate_allowed = (bool) sagnis_update_is_candidate_allowed( $manifest, $pointer, $installed_meta, $context );
	}

	$build_id_newer = false;
	if ( 0 === $base_cmp ) {
		$cur_b = (string) ( $installed_meta['build_id'] ?? '' );
		$tgt_b = (string) ( $manifest['build_id'] ?? '' );
		if ( '' !== $tgt_b && $tgt_b !== $cur_b ) {
			if ( ctype_digit( $cur_b ) && ctype_digit( $tgt_b ) ) {
				$build_id_newer = sagnis_update_compare_decimal_strings( $tgt_b, $cur_b ) > 0;
			} elseif ( ctype_digit( $tgt_b ) ) {
				$build_id_newer = true;
			}
		}
	}

	$reason = null;
	if ( ! $channel_match || ! $line_match || ! $ids_match ) {
		$reason = 'channel_or_id_mismatch';
	} elseif ( ! $min_safe_seq_ok ) {
		$reason = 'minimum_safe_sequence';
	} elseif ( $candidate_yanked ) {
		$reason = 'candidate_yanked';
	} elseif ( ! $min_ver_ok ) {
		$reason = 'minimum_safe_version';
	} elseif ( ! $php_ok ) {
		$reason = 'requires_php';
	}

	return array(
		'channel_match'          => $channel_match,
		'line_match'             => $line_match,
		'ids_match'              => $ids_match,
		'policy_allowed'         => $policy_allowed,
		'policy_blocked'         => ! $policy_allowed,
		'candidate_yanked'       => $candidate_yanked,
		'min_safe_seq_ok'        => $min_safe_seq_ok,
		'php_ok'                 => $php_ok,
		'base_comparison'        => $base_cmp,
		'build_id_newer'         => $build_id_newer,
		'candidate_allowed'      => $candidate_allowed,
		'eligible'               => $candidate_allowed && $policy_allowed && $php_ok,
		'installed_yanked'       => $installed_yanked,
		'installed_below_minimum_safe' => $installed_below_min,
		'bump'                   => function_exists( 'sagnis_update_effective_bump' ) ? sagnis_update_effective_bump( is_array( $manifest ) ? ( $manifest['change'] ?? null ) : null ) : 'none',
		'change'                 => is_array( $manifest ) && is_array( $manifest['change'] ?? null ) ? $manifest['change'] : array(),
		'reason'                 => $reason,
	);
}

/**
 * Rebuilds derived fields and state on a verified result (or negative result).
 */
function sagnis_update_client_finalize_result( $result, $selection ) {
	$result['channel']     = $selection['channel'];
	$result['pointer_key'] = $selection['pointer_key'];
	$result['line']        = $selection['line'];
	if ( empty( $result['ok'] ) || ! is_array( $result['pointer'] ) || ! is_array( $result['manifest'] ) ) {
		$result['ok']             = false;
		$result['state']          = 'unavailable';
		$result['latest']         = null;
		$result['sha256']         = null;
		$result['sequence']       = null;
		$result['policy_allowed'] = false;
		$result['policy_blocked'] = false;
		$result['php_ok']         = false;
		return $result;
	}

	$p = $result['pointer'];
	$m = $result['manifest'];
	$eval = sagnis_update_client_evaluate_candidate( $m, $p, $selection['channel'], null, $selection['line'] );
	$result['latest']         = sagnis_update_client_latest_from_manifest( $m, $p );
	$result['sha256']         = $m['sha256'];
	$result['sequence']       = (int) $p['sequence'];
	$result['policy_allowed'] = $eval['policy_allowed'];
	$result['policy_blocked'] = $eval['policy_blocked'];
	$result['php_ok']         = $eval['php_ok'];
	$result['php_version']    = PHP_VERSION;
	$result['installed_yanked'] = $eval['installed_yanked'];
	$result['installed_below_minimum_safe'] = $eval['installed_below_minimum_safe'];
	$result['bump']           = $eval['bump'];
	$result['base_comparison'] = $eval['base_comparison'];
	$result['auto_update_eligible'] = $eval['eligible'];
	$result['reason']         = $eval['reason'];
	if ( $eval['policy_blocked'] || ! $eval['php_ok'] ) {
		$result['state'] = 'unavailable';
	} else {
		$result['state'] = ! empty( $eval['candidate_allowed'] ) ? 'available' : 'up-to-date';
	}
	return $result;
}

/**
 * Bounded cache TTL: 1800s positive (available/up-to-date), 1200s negative/unavailable,
 * filterable via sagnis.update_cache_ttl and clamped to 60..86400 seconds.
 */
function sagnis_update_client_cache_ttl( $result ) {
	$state   = is_array( $result ) ? (string) ( $result['state'] ?? 'unavailable' ) : 'unavailable';
	$default = ( ! empty( $result['ok'] ) && in_array( $state, array( 'available', 'up-to-date' ), true ) ) ? SAGNIS_UPDATE_CACHE_TTL_POSITIVE : SAGNIS_UPDATE_CACHE_TTL_NEGATIVE;
	$ttl     = apply_filters( 'sagnis.update_cache_ttl', $default, $result, $state );
	if ( is_numeric( $ttl ) && (int) $ttl > 0 ) {
		return max( 60, min( 86400, (int) $ttl ) );
	}
	return $default;
}

/**
 * Re-runs full signature, schema, expiry, ID-match, and sequence verification on a
 * cached transient entry. Returns null when cache is missing, stale, or tampered.
 */
function sagnis_update_client_verify_cached_status( $cached, $selection ) {
	if ( ! is_array( $cached ) || ( $cached['channel'] ?? '' ) !== $selection['channel'] || ( $cached['pointer_key'] ?? '' ) !== $selection['pointer_key'] ) {
		return null;
	}
	if ( ! isset( $cached['checked_at'] ) || ! is_numeric( $cached['checked_at'] ) ) {
		return null;
	}
	$age = time() - (int) $cached['checked_at'];
	$ttl = isset( $cached['cache_ttl'] ) && is_numeric( $cached['cache_ttl'] ) ? (int) $cached['cache_ttl'] : SAGNIS_UPDATE_CACHE_TTL_POSITIVE;
	if ( $age > $ttl || $age < -3600 ) {
		return null;
	}
	if ( empty( $cached['ok'] ) ) {
		// Negative cache entries never carry offers; strip any injected summary fields.
		$cached['latest']   = null;
		$cached['manifest'] = null;
		$cached['sha256']   = null;
		$cached['state']    = 'unavailable';
		return $cached;
	}
	if ( empty( $cached['signed'] ) || ! is_array( $cached['pointer_envelope'] ?? null ) || ! is_array( $cached['manifest_envelope'] ?? null ) ) {
		return null;
	}

	$p = sagnis_update_client_verify_pointer_envelope( $cached['pointer_envelope'], $selection );
	if ( is_wp_error( $p ) ) {
		return null;
	}
	$m = sagnis_update_verify_release_manifest( $cached['manifest_envelope'] );
	if ( is_wp_error( $m ) ) {
		return null;
	}
	foreach ( array( 'version', 'build_id', 'artifact_version' ) as $k ) {
		if ( $p[ $k ] !== $m[ $k ] ) {
			return null;
		}
	}

	// Sequence anti-replay re-check against persisted high-water mark (non-persisting).
	$seq_check = sagnis_update_client_check_sequence( $p, $selection['pointer_key'] );
	if ( is_wp_error( $seq_check ) ) {
		return null;
	}

	// Fail closed on tampered cached payload/summary fields (never silently repair forged data).
	$expected_latest = sagnis_update_client_latest_from_manifest( $m, $p );
	try {
		$cached_p_ok = isset( $cached['pointer'] ) && is_array( $cached['pointer'] ) && sagnis_update_canonical_json( $cached['pointer'] ) === sagnis_update_canonical_json( $p );
		$cached_m_ok = isset( $cached['manifest'] ) && is_array( $cached['manifest'] ) && sagnis_update_canonical_json( $cached['manifest'] ) === sagnis_update_canonical_json( $m );
		$cached_l_ok = isset( $cached['latest'] ) && is_array( $cached['latest'] ) && sagnis_update_canonical_json( $cached['latest'] ) === sagnis_update_canonical_json( $expected_latest );
	} catch ( Throwable $e ) {
		return null;
	}
	if ( ! $cached_p_ok || ! $cached_m_ok || ! $cached_l_ok || ( $cached['sha256'] ?? '' ) !== $m['sha256'] ) {
		return null;
	}

	$cached['pointer']          = $p;
	$cached['manifest']         = $m;
	$cached['pointer_envelope'] = $cached['pointer_envelope'];
	$cached['manifest_envelope'] = $cached['manifest_envelope'];
	return sagnis_update_client_finalize_result( $cached, $selection );
}

/**
 * Attempts one pointer URL (canonical or mirror) with optional conditional ETag.
 *
 * @return array{ok:bool,envelope:?array,payload:?array,etag:string,url:string,reason:string,http_code:int}
 */
function sagnis_update_client_fetch_pointer_from( $url, $selection, $etag = '', $cached_envelope = null ) {
	$out = static function ( $ok, $env, $payload, $etag_val, $reason, $code ) use ( $url ) {
		return array( 'ok' => $ok, 'envelope' => $env, 'payload' => $payload, 'etag' => $etag_val, 'url' => $url, 'reason' => $reason, 'http_code' => $code );
	};
	if ( '' === $url || ! sagnis_update_client_is_fetchable_url( $url ) ) {
		return $out( false, null, null, '', 'invalid_url', 0 );
	}
	$resp = sagnis_update_client_http_get( $url, $etag );
	if ( 304 === $resp['code'] ) {
		if ( is_array( $cached_envelope ) ) {
			$verified = sagnis_update_client_verify_pointer_envelope( $cached_envelope, $selection );
			if ( ! is_wp_error( $verified ) ) {
				return $out( true, $cached_envelope, $verified, '' !== $etag ? $etag : $resp['etag'], '', 304 );
			}
		}
		return $out( false, null, null, '', 'etag_304_without_valid_cache', 304 );
	}
	if ( 200 !== $resp['code'] || '' !== $resp['error'] ) {
		return $out( false, null, null, '', $resp['error'] ?: 'http_error', (int) $resp['code'] );
	}
	$env = json_decode( $resp['body'], true );
	if ( ! is_array( $env ) || JSON_ERROR_NONE !== json_last_error() || sagnis_update_is_list( $env ) ) {
		return $out( false, null, null, '', 'invalid_json', 200 );
	}
	$verified = sagnis_update_client_verify_pointer_envelope( $resp['body'], $selection );
	if ( is_wp_error( $verified ) ) {
		return $out( false, null, null, '', $verified->get_error_code(), 200 );
	}
	return $out( true, $env, $verified, $resp['etag'], '', 200 );
}

/**
 * Fetches and verifies the release manifest referenced by an accepted signed pointer.
 * Falls back to the canonical `update-metadata` mirror on primary fetch/verification
 * failure, never on a validly signed manifest whose IDs mismatch pointer.
 *
 * @return array{ok:bool,envelope:?array,payload:?array,etag:string,url:string,reason:string,http_code:int}
 */
function sagnis_update_client_fetch_manifest_for_pointer( $pointer_payload, $cached_manifest_envelope = null, $cached_manifest_etag = '', $cached_manifest_url = '' ) {
	$out = static function ( $ok, $env, $payload, $etag_val, $url, $reason, $code ) {
		return array( 'ok' => $ok, 'envelope' => $env, 'payload' => $payload, 'etag' => $etag_val, 'url' => $url, 'reason' => $reason, 'http_code' => $code );
	};

	$fetch_one = static function ( $url, $etag, $allow_304 ) use ( $pointer_payload, $cached_manifest_envelope, $out ) {
		if ( '' === $url || ! sagnis_update_client_is_fetchable_url( $url ) ) {
			return array( 'retryable' => true, 'result' => $out( false, null, null, '', $url, 'invalid_url', 0 ) );
		}
		$send_etag = $allow_304 && is_string( $etag ) ? $etag : '';
		$resp      = sagnis_update_client_http_get( $url, $send_etag );
		if ( 304 === $resp['code'] ) {
			if ( is_array( $cached_manifest_envelope ) ) {
				$mv = sagnis_update_verify_release_manifest( $cached_manifest_envelope );
				if ( ! is_wp_error( $mv ) ) {
					foreach ( array( 'version', 'build_id', 'artifact_version' ) as $k ) {
						if ( $mv[ $k ] !== $pointer_payload[ $k ] ) {
							return array( 'retryable' => false, 'result' => $out( false, null, null, '', $url, 'manifest_id_mismatch', 304 ) );
						}
					}
					return array( 'retryable' => false, 'result' => $out( true, $cached_manifest_envelope, $mv, '' !== $send_etag ? $send_etag : $resp['etag'], $url, '', 304 ) );
				}
			}
			return array( 'retryable' => true, 'result' => $out( false, null, null, '', $url, 'manifest_304_invalid_cache', 304 ) );
		}
		if ( 200 !== $resp['code'] || '' !== $resp['error'] ) {
			return array( 'retryable' => true, 'result' => $out( false, null, null, '', $url, $resp['error'] ?: 'http_error', (int) $resp['code'] ) );
		}
		$env = json_decode( $resp['body'], true );
		if ( ! is_array( $env ) || JSON_ERROR_NONE !== json_last_error() || sagnis_update_is_list( $env ) ) {
			return array( 'retryable' => true, 'result' => $out( false, null, null, '', $url, 'invalid_json', 200 ) );
		}
		$mv = sagnis_update_verify_release_manifest( $resp['body'] );
		if ( is_wp_error( $mv ) ) {
			// Bad signature or invalid schema from a mirror endpoint: try alternate mirror source.
			return array( 'retryable' => true, 'result' => $out( false, null, null, '', $url, $mv->get_error_code(), 200 ) );
		}
		foreach ( array( 'version', 'build_id', 'artifact_version' ) as $k ) {
			if ( $mv[ $k ] !== $pointer_payload[ $k ] ) {
				// Validly signed manifest for a DIFFERENT build: fail closed immediately.
				return array( 'retryable' => false, 'result' => $out( false, null, null, '', $url, 'manifest_id_mismatch', 200 ) );
			}
		}
		return array( 'retryable' => false, 'result' => $out( true, $env, $mv, $resp['etag'], $url, '', 200 ) );
	};

	$primary_etag = ( $cached_manifest_url === (string) $pointer_payload['manifest_url'] ) ? $cached_manifest_etag : '';
	$primary      = $fetch_one( (string) $pointer_payload['manifest_url'], $primary_etag, true );
	if ( $primary['result']['ok'] || ! $primary['retryable'] ) {
		return $primary['result'];
	}

	$mirror_url = sagnis_update_client_manifest_mirror_url( (string) $pointer_payload['artifact_version'] );
	$fallback   = $fetch_one( $mirror_url, '', false );
	if ( $fallback['result']['ok'] ) {
		return $fallback['result'];
	}
	return $out( false, null, null, '', (string) $pointer_payload['manifest_url'], $fallback['result']['reason'] ?: $primary['result']['reason'], (int) $fallback['result']['http_code'] );
}

/**
 * Performs full signed discovery (network path; caching handled by caller).
 */
function sagnis_update_client_discover( $selection, $force_refresh, $cached_raw ) {
	$channel     = $selection['channel'];
	$pointer_key = $selection['pointer_key'];
	$now         = time();

	$base_result = array(
		'ok'               => false,
		'signed'           => true,
		'channel'          => $channel,
		'pointer_key'      => $pointer_key,
		'line'             => $selection['line'],
		'state'            => 'unavailable',
		'pointer'          => null,
		'manifest'         => null,
		'pointer_envelope' => null,
		'manifest_envelope' => null,
		'etag_pointer'     => '',
		'etag_manifest'    => '',
		'etag_pointer_url' => '',
		'etag_manifest_url' => '',
		'pointer_source'   => '',
		'latest'           => null,
		'sha256'           => null,
		'http_code'        => 0,
		'reason'           => '',
		'checked_at'       => $now,
		'cache_ttl'        => SAGNIS_UPDATE_CACHE_TTL_NEGATIVE,
	);

	$cached_p_env   = ( is_array( $cached_raw ) && is_array( $cached_raw['pointer_envelope'] ?? null ) ) ? $cached_raw['pointer_envelope'] : null;
	$cached_p_etag  = ( is_array( $cached_raw ) && is_string( $cached_raw['etag_pointer'] ?? null ) ) ? $cached_raw['etag_pointer'] : '';
	$cached_p_url   = ( is_array( $cached_raw ) && is_string( $cached_raw['pointer_source_url'] ?? null ) ) ? $cached_raw['pointer_source_url'] : '';

	$web_url    = sagnis_update_client_pointer_url( $pointer_key );
	$mirror_url = sagnis_update_client_pointer_mirror_url( $pointer_key );

	$web_etag = ( ! $force_refresh && $cached_p_url === $web_url ) ? $cached_p_etag : '';
	$pointer_attempt = '' !== $web_url ? sagnis_update_client_fetch_pointer_from( $web_url, $selection, $web_etag, $cached_p_env ) : null;
	$used_mirror     = false;

	if ( null === $pointer_attempt || ! $pointer_attempt['ok'] ) {
		$mir_etag  = ( ! $force_refresh && $cached_p_url === $mirror_url ) ? $cached_p_etag : '';
		$mir_try   = sagnis_update_client_fetch_pointer_from( $mirror_url, $selection, $mir_etag, $cached_p_env );
		if ( $mir_try['ok'] ) {
			$pointer_attempt = $mir_try;
			$used_mirror     = true;
		} else {
			$fail            = $base_result;
			$fail['reason']  = $pointer_attempt['reason'] ?: ( $mir_try['reason'] ?: 'pointer_unavailable' );
			// Surface mirror reason when mirror also failed and gave a more specific crypto reason.
			if ( $mir_try['reason'] && ( '' === $fail['reason'] || 0 === strpos( $fail['reason'], 'http_' ) || 'transport_error' === $fail['reason'] ) ) {
				$fail['reason'] = $mir_try['reason'];
			}
			$fail['http_code'] = (int) ( $mir_try['http_code'] ?: ( $pointer_attempt['http_code'] ?? 0 ) );
			return $fail;
		}
	}

	$p_payload = $pointer_attempt['payload'];
	$seq_check = sagnis_update_client_check_sequence( $p_payload, $pointer_key );
	if ( is_wp_error( $seq_check ) ) {
		$fail          = $base_result;
		$fail['reason'] = $seq_check->get_error_code();
		$fail['http_code'] = (int) $pointer_attempt['http_code'];
		return $fail;
	}
	// Persist integer last-seen sequence + target only for accepted signed pointers.
	sagnis_update_client_persist_sequence( $p_payload, $pointer_key );

	$cached_m_env  = ( is_array( $cached_raw ) && is_array( $cached_raw['manifest_envelope'] ?? null ) ) ? $cached_raw['manifest_envelope'] : null;
	$cached_m_etag = ( is_array( $cached_raw ) && is_string( $cached_raw['etag_manifest'] ?? null ) ) ? $cached_raw['etag_manifest'] : '';
	$cached_m_url  = ( is_array( $cached_raw ) && is_string( $cached_raw['manifest_source_url'] ?? null ) ) ? $cached_raw['manifest_source_url'] : '';

	$m_attempt = sagnis_update_client_fetch_manifest_for_pointer( $p_payload, $cached_m_env, $cached_m_etag, $cached_m_url );
	if ( ! $m_attempt['ok'] ) {
		$fail             = $base_result;
		$fail['reason']   = $m_attempt['reason'] ?: 'manifest_unavailable';
		$fail['http_code'] = (int) $m_attempt['http_code'];
		// Keep verified pointer facts available for policy/expiry diagnostics without offering an update.
		$fail['pointer_envelope'] = $pointer_attempt['envelope'];
		$fail['pointer']          = $p_payload;
		$fail['etag_pointer']     = (string) $pointer_attempt['etag'];
		$fail['etag_pointer_url'] = (string) $pointer_attempt['url'];
		$fail['pointer_source']   = $used_mirror ? 'mirror' : 'website';
		$fail['pointer_source_url'] = (string) $pointer_attempt['url'];
		return $fail;
	}

	$result = array_merge( $base_result, array(
		'ok'                  => true,
		'pointer'             => $p_payload,
		'manifest'            => $m_attempt['payload'],
		'pointer_envelope'    => $pointer_attempt['envelope'],
		'manifest_envelope'   => $m_attempt['envelope'],
		'etag_pointer'        => (string) $pointer_attempt['etag'],
		'etag_manifest'       => (string) $m_attempt['etag'],
		'etag_pointer_url'    => (string) $pointer_attempt['url'],
		'etag_manifest_url'   => (string) $m_attempt['url'],
		'pointer_source_url'  => (string) $pointer_attempt['url'],
		'manifest_source_url' => (string) $m_attempt['url'],
		'pointer_source'      => $used_mirror ? 'mirror' : 'website',
		'http_code'           => 200,
		'reason'              => '',
	) );
	return sagnis_update_client_finalize_result( $result, $selection );
}
