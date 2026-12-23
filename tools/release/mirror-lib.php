<?php
/**
 * Non-product metadata mirror helpers for tag `update-metadata` on sagnis-dev.
 *
 * Rules enforced here:
 * - Never create/upload to product tags; the ONLY tag ever passed to gh release
 *   create/upload in this file is the literal SAGNIS_RELEASE_METADATA_TAG.
 * - Mirror never receives ZIP archives.
 * - Build manifests (<artifact_version>.json) are immutable: never passed --clobber,
 *   and an existing asset with different bytes aborts the run.
 * - Pointers (<pointer-key>-latest.json) are uploaded with --clobber ONLY after the
 *   existing mirror pointer's signature and schema verify and the incoming verified
 *   sequence is strictly higher.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

require_once __DIR__ . '/signing-lib.php';

function sagnis_mirror_gh( array $args, $runner = null ) {
	$argv = array_merge( array( 'gh' ), $args );
	if ( is_callable( $runner ) ) {
		return $runner( $argv );
	}
	return sagnis_release_exec_argv( $argv, 180 );
}

function sagnis_mirror_get_release( $repo, $tag, $runner = null ) {
	$res = sagnis_mirror_gh( array( 'api', 'repos/' . $repo . '/releases/tags/' . rawurlencode( $tag ) ), $runner );
	if ( 0 !== (int) $res['code'] ) {
		$err = (string) ( $res['stderr'] ?? '' );
		if ( false !== stripos( $err, 'HTTP 404' ) || false !== stripos( $err, 'Not Found' ) ) {
			return null;
		}
		throw new RuntimeException( 'gh api release lookup failed for tag ' . $tag . ': ' . trim( $err ) );
	}
	$rel = json_decode( (string) $res['stdout'], true );
	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $rel ) || ( $rel['tag_name'] ?? '' ) !== $tag ) {
		throw new RuntimeException( 'Unexpected release JSON from GitHub API for tag ' . $tag );
	}
	return $rel;
}

function sagnis_mirror_ensure_metadata_release( $repo, $runner = null ) {
	$rel = sagnis_mirror_get_release( $repo, SAGNIS_RELEASE_METADATA_TAG, $runner );
	if ( null === $rel ) {
		$create = sagnis_mirror_gh( array(
			'release', 'create', SAGNIS_RELEASE_METADATA_TAG,
			'--repo', $repo,
			'--prerelease',
			'--title', 'Sagnis update metadata mirror',
			'--notes', 'Reserved non-product mirror for signed Sagnis build manifests and renewed channel pointers. Never product releases.',
		), $runner );
		if ( 0 !== (int) $create['code'] ) {
			throw new RuntimeException( 'Unable to create reserved update-metadata prerelease mirror: ' . trim( (string) $create['stderr'] ) );
		}
		$rel = sagnis_mirror_get_release( $repo, SAGNIS_RELEASE_METADATA_TAG, $runner );
	}
	if ( ! is_array( $rel ) || ( $rel['tag_name'] ?? '' ) !== SAGNIS_RELEASE_METADATA_TAG || ( $rel['prerelease'] ?? false ) !== true || ( $rel['draft'] ?? true ) !== false ) {
		throw new RuntimeException( 'update-metadata mirror must exist as a non-draft prerelease.' );
	}
	return $rel;
}

function sagnis_mirror_find_asset( array $rel, $name ) {
	foreach ( is_array( $rel['assets'] ?? null ) ? $rel['assets'] : array() as $asset ) {
		if ( is_array( $asset ) && ( $asset['name'] ?? '' ) === $name ) {
			return $asset;
		}
	}
	return null;
}

function sagnis_mirror_asset_bytes( $repo, array $asset, $runner = null ) {
	if ( empty( $asset['id'] ) ) {
		throw new RuntimeException( 'Mirror asset metadata lacks numeric id.' );
	}
	$res = sagnis_mirror_gh( array( 'api', '-H', 'Accept: application/octet-stream', 'repos/' . $repo . '/releases/assets/' . (int) $asset['id'] ), $runner );
	if ( 0 !== (int) $res['code'] || '' === (string) $res['stdout'] ) {
		throw new RuntimeException( 'Unable to download existing mirror asset bytes.' );
	}
	return (string) $res['stdout'];
}

function sagnis_mirror_stage_and_upload( $repo, $bytes, $asset_name, $clobber, $runner ) {
	if ( ! preg_match( '/^[A-Za-z0-9._-]+\.json$/D', $asset_name ) || ! str_ends_with( $asset_name, '.json' ) || str_contains( $asset_name, '..' ) ) {
		throw new RuntimeException( 'Refused non-JSON mirror asset filename.' );
	}
	$tmp_dir = sagnis_release_make_temp_dir( 'sagnis-mirror-stage-' );
	try {
		$staged = $tmp_dir . '/' . $asset_name;
		sagnis_release_write_file( $staged, $bytes );
		$args = array( 'release', 'upload', SAGNIS_RELEASE_METADATA_TAG, $staged, '--repo', $repo );
		if ( $clobber ) {
			$args[] = '--clobber';
		}
		$res = sagnis_mirror_gh( $args, $runner );
		if ( 0 !== (int) $res['code'] ) {
			throw new RuntimeException( 'gh release upload to update-metadata failed: ' . trim( (string) $res['stderr'] ) );
		}
	} finally {
		sagnis_release_remove_tree( $tmp_dir );
	}
}

/**
 * Uploads an immutable signed build manifest as <artifact_version>.json to update-metadata.
 */
function sagnis_mirror_upload_build_manifest( $repo, $file_path, $artifact_version, $runner = null ) {
	if ( ! sagnis_update_is_artifact_string( $artifact_version ) ) {
		throw new InvalidArgumentException( 'Invalid artifact_version for mirror build manifest.' );
	}
	if ( ! is_file( $file_path ) ) {
		throw new InvalidArgumentException( 'Signed manifest file missing.' );
	}
	$raw = (string) file_get_contents( $file_path );
	if ( '' === $raw || strlen( $raw ) > SAGNIS_UPDATE_MAX_MANIFEST_BYTES ) {
		throw new RuntimeException( 'Signed manifest byte size is invalid.' );
	}
	$payload = sagnis_release_require_valid( sagnis_release_verify_envelope( $raw, 'release_manifest' ) );
	if ( $payload['artifact_version'] !== $artifact_version ) {
		throw new RuntimeException( 'Manifest artifact_version does not match requested mirror filename.' );
	}

	$rel        = sagnis_mirror_ensure_metadata_release( $repo, $runner );
	$asset_name = $artifact_version . '.json';
	$existing   = sagnis_mirror_find_asset( $rel, $asset_name );
	if ( null !== $existing ) {
		$existing_bytes = sagnis_mirror_asset_bytes( $repo, $existing, $runner );
		if ( ! hash_equals( $raw, $existing_bytes ) ) {
			throw new RuntimeException( 'Immutable mirror manifest ' . $asset_name . ' already exists with different bytes; refusing overwrite.' );
		}
		return array( 'uploaded' => false, 'skipped_identical' => true, 'asset' => $asset_name );
	}

	sagnis_mirror_stage_and_upload( $repo, $raw, $asset_name, false, $runner );
	return array( 'uploaded' => true, 'skipped_identical' => false, 'asset' => $asset_name );
}

/**
 * Uploads a signed current pointer mirror as <pointer-key>-latest.json with safe --clobber rules.
 */
function sagnis_mirror_upload_pointer( $repo, $file_path, $pointer_key, $runner = null, array $verify_opts = array() ) {
	$expected = sagnis_release_parse_pointer_key( $pointer_key );
	if ( ! is_file( $file_path ) ) {
		throw new InvalidArgumentException( 'Signed pointer file missing.' );
	}
	$raw = (string) file_get_contents( $file_path );
	if ( '' === $raw || strlen( $raw ) > SAGNIS_UPDATE_MAX_MANIFEST_BYTES ) {
		throw new RuntimeException( 'Signed pointer byte size is invalid.' );
	}
	$payload = sagnis_release_require_valid( sagnis_release_verify_envelope( $raw, 'channel_pointer', $verify_opts ) );
	if ( $payload['channel'] !== $expected['channel'] || (string) ( $payload['line'] ?? '' ) !== (string) ( $expected['line'] ?? '' ) ) {
		throw new RuntimeException( 'Pointer payload channel/line does not match mirror pointer key.' );
	}

	$rel        = sagnis_mirror_ensure_metadata_release( $repo, $runner );
	$asset_name = $pointer_key . '-latest.json';
	$existing   = sagnis_mirror_find_asset( $rel, $asset_name );
	$clobber    = false;
	if ( null !== $existing ) {
		$existing_raw = sagnis_mirror_asset_bytes( $repo, $existing, $runner );
		// Existing pointer must verify signature and schema (rollover allows expired timestamps, never bad signatures).
		$existing_payload = sagnis_release_require_valid( sagnis_release_verify_envelope( $existing_raw, 'channel_pointer', array( 'allow_expired' => true ) ) );
		if ( (int) $payload['sequence'] <= (int) $existing_payload['sequence'] ) {
			throw new RuntimeException( 'Incoming pointer sequence (' . $payload['sequence'] . ') is not higher than existing mirror sequence (' . $existing_payload['sequence'] . ').' );
		}
		$clobber = true; // Verified signature and strictly higher sequence only.
	}

	sagnis_mirror_stage_and_upload( $repo, $raw, $asset_name, $clobber, $runner );
	return array( 'uploaded' => true, 'clobber' => $clobber, 'asset' => $asset_name );
}
