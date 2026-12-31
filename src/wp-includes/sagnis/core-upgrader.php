<?php
/**
 * Verified native apply, explicit rollback, and opt-in auto-updates for Sagnis (#95 / 6D).
 *
 * Security contract:
 * - Targets come ONLY from freshly verified signed manifests or explicit validated
 *   artifact versions fetched from canonical URLs and verified with #92 Ed25519
 *   `release_manifest` signatures. Request URL/hash parameters are never used.
 * - Ed25519 verification uses native PHP `sodium` or bundled `sodium_compat` polyfill. Signature checks are never weakened or bypassed.
 * - Package byte size and SHA-256 from the verified signed manifest are enforced
 *   with `hash_equals` before `Core_Upgrader` unpacks a single file.
 * - Unpacked archives must be Sagnis `wordpress/` trees with matching build-info.
 * - Upstream WordPress.org core version checks, `update_core` offers, auto-update
 *   filters, and `/release/` package blocks remain untouched and active.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/release-check.php';

if ( ! defined( 'SAGNIS_AUTO_CORE_UPDATES_CRON_HOOK' ) ) {
	define( 'SAGNIS_AUTO_CORE_UPDATES_CRON_HOOK', 'sagnis_signed_core_update' );
}

/**
 * Whether Ed25519 Sodium support (native extension OR bundled sodium_compat polyfill)
 * is available for signed verification. Never restricted to the native PHP extension.
 * Test seam `sagnis.core_upgrade_sodium_available` filter only simulates unavailable crypto.
 *
 * @return bool
 */
function sagnis_core_upgrade_has_sodium() {
	$available = sagnis_update_sodium_available( true );
	$filtered  = apply_filters( 'sagnis.core_upgrade_sodium_available', $available );
	return is_bool( $filtered ) ? $filtered : $available;
}

/**
 * Resolves whether Sagnis opt-in signed auto-updates are enabled.
 * `SAGNIS_AUTO_CORE_UPDATES` boolean constant overrides the stored option strictly.
 *
 * @return bool
 */
function sagnis_auto_core_updates_enabled() {
	if ( defined( 'SAGNIS_AUTO_CORE_UPDATES' ) ) {
		$const = constant( 'SAGNIS_AUTO_CORE_UPDATES' );
		if ( true === $const ) {
			return true;
		}
		if ( false === $const ) {
			return false;
		}
	}
	if ( ! function_exists( 'get_option' ) ) {
		return false;
	}
	$stored = get_option( 'sagnis_auto_core_updates', false );
	// WordPress scalar option round-trip stores boolean true as '1' in wp_options.
	return true === $stored || 1 === $stored || '1' === $stored;
}

/**
 * Synchronizes the custom twice-daily cron event with the resolved auto-update setting.
 *
 * @return bool True when schedule matches setting after sync.
 */
function sagnis_core_update_sync_auto_updates_schedule() {
	if ( ! function_exists( 'wp_next_scheduled' ) ) {
		return false;
	}
	$enabled   = sagnis_auto_core_updates_enabled();
	$scheduled = (bool) wp_next_scheduled( SAGNIS_AUTO_CORE_UPDATES_CRON_HOOK );

	if ( $enabled && ! $scheduled && function_exists( 'wp_schedule_event' ) ) {
		wp_schedule_event( time(), 'twicedaily', SAGNIS_AUTO_CORE_UPDATES_CRON_HOOK );
	} elseif ( ! $enabled && $scheduled && function_exists( 'wp_clear_scheduled_hook' ) ) {
		wp_clear_scheduled_hook( SAGNIS_AUTO_CORE_UPDATES_CRON_HOOK );
	}

	return (bool) wp_next_scheduled( SAGNIS_AUTO_CORE_UPDATES_CRON_HOOK ) === $enabled;
}

/**
 * Persists opt-in setting non-autoloaded and synchronizes cron schedule.
 *
 * @param bool $enabled Whether auto-updates are enabled.
 * @return true
 */
function sagnis_set_auto_core_updates( $enabled ) {
	if ( function_exists( 'update_option' ) ) {
		update_option( 'sagnis_auto_core_updates', (bool) $enabled, false );
	}
	sagnis_core_update_sync_auto_updates_schedule();
	return true;
}

/**
 * Keeps schedule state aligned when controlled by the SAGNIS_AUTO_CORE_UPDATES constant.
 */
function sagnis_core_update_auto_updates_admin_init_sync() {
	if ( defined( 'SAGNIS_AUTO_CORE_UPDATES' ) || sagnis_auto_core_updates_enabled() ) {
		sagnis_core_update_sync_auto_updates_schedule();
	}
}

/**
 * Builds current installed metadata for candidate eligibility checks.
 *
 * @return array<string,string>
 */
function sagnis_core_upgrade_installed_meta() {
	$version  = function_exists( 'sagnis_version' ) ? (string) sagnis_version() : '0.0.0';
	$build_id = function_exists( 'sagnis_build_id' ) ? (string) sagnis_build_id() : '';
	$artifact = function_exists( 'sagnis_artifact_version' ) ? (string) sagnis_artifact_version() : '';
	$origin   = function_exists( 'sagnis_origin_channel' ) ? (string) sagnis_origin_channel() : '';

	if ( function_exists( 'sagnis_build_info' ) ) {
		$info = sagnis_build_info();
		if ( is_array( $info ) ) {
			if ( ! empty( $info['version'] ) ) {
				$version = (string) $info['version'];
			}
			if ( isset( $info['build_id'] ) ) {
				$build_id = (string) $info['build_id'];
			}
			if ( ! empty( $info['artifact_version'] ) ) {
				$artifact = (string) $info['artifact_version'];
			}
		}
	}
	if ( '' === $artifact ) {
		$artifact = $version;
	}

	$db_version = function_exists( 'get_option' ) ? (int) get_option( 'db_version', 0 ) : 0;
	return array(
		'version'          => $version,
		'build_id'         => $build_id,
		'artifact_version' => $artifact,
		'update_channel'   => function_exists( 'sagnis_get_update_channel' ) ? (string) sagnis_get_update_channel() : '',
		'channel_origin'   => $origin,
		'db_version'       => (string) $db_version,
		'php_version'      => PHP_VERSION,
	);
}

/**
 * Pure Sagnis auto-update eligibility policy.
 *
 * Alpha/Beta: newer eligible same-channel signed builds.
 * Stable: additionally requires identical major.minor line and effective bump
 * `patch` or `none` from signed manifest `change` (never minor/major).
 * Never crosses channels, never accepts yanked/unsigned/PHP- or DB-incompatible builds.
 *
 * @param array      $manifest      Verified release manifest payload.
 * @param array      $pointer       Verified channel pointer payload.
 * @param string     $channel       Effective selected channel.
 * @param array|null $installed_meta Installed metadata override (defaults to running install).
 * @return array{eligible:bool,reason:string,bump:string}
 */
function sagnis_evaluate_auto_update_policy( $manifest, $pointer, $channel, $installed_meta = null ) {
	$deny = static function ( $reason, $bump = 'none' ) {
		return array( 'eligible' => false, 'reason' => $reason, 'bump' => $bump );
	};
	if ( ! is_array( $manifest ) || ! is_array( $pointer ) || ! in_array( $channel, array( 'alpha', 'beta', 'stable' ), true ) ) {
		return $deny( 'invalid_input' );
	}
	if ( ( $pointer['channel'] ?? '' ) !== $channel || ( $pointer['stage'] ?? '' ) !== $channel ) {
		return $deny( 'channel_mismatch' );
	}
	if ( isset( $manifest['channel'] ) && $manifest['channel'] !== $channel ) {
		return $deny( 'channel_mismatch' );
	}
	$bump = function_exists( 'sagnis_update_effective_bump' ) ? sagnis_update_effective_bump( $manifest['change'] ?? null ) : 'none';

	if ( null === $installed_meta ) {
		$installed_meta = sagnis_core_upgrade_installed_meta();
	}
	$installed_base = (string) ( $installed_meta['version'] ?? '' );
	$target_base    = (string) ( $manifest['version'] ?? '' );
	if ( ! sagnis_update_is_base_version( $installed_base ) || ! sagnis_update_is_base_version( $target_base ) ) {
		return $deny( 'invalid_version', $bump );
	}

	$php_version = (string) ( $installed_meta['php_version'] ?? PHP_VERSION );
	if ( version_compare( $php_version, (string) ( $manifest['requires_php'] ?? '99.0' ), '<' ) ) {
		return $deny( 'requires_php', $bump );
	}

	$installed_db = isset( $installed_meta['db_version'] ) ? (int) $installed_meta['db_version'] : ( function_exists( 'get_option' ) ? (int) get_option( 'db_version', 0 ) : 0 );
	if ( $installed_db > 0 && (int) ( $manifest['wp_db_version'] ?? 0 ) < $installed_db ) {
		return $deny( 'db_schema_older', $bump );
	}

	if ( ! function_exists( 'sagnis_update_client_evaluate_candidate' ) ) {
		return $deny( 'client_unavailable', $bump );
	}
	$eval = sagnis_update_client_evaluate_candidate( $manifest, $pointer, $channel, $installed_meta );
	if ( empty( $eval['eligible'] ) || empty( $eval['policy_allowed'] ) || empty( $eval['candidate_allowed'] ) || empty( $eval['php_ok'] ) ) {
		return $deny( (string) ( $eval['reason'] ?: 'not_eligible' ), $bump );
	}

	if ( 'stable' === $channel ) {
		$installed_line = implode( '.', array_slice( explode( '.', $installed_base ), 0, 2 ) );
		$target_line    = implode( '.', array_slice( explode( '.', $target_base ), 0, 2 ) );
		if ( $installed_line !== $target_line ) {
			return $deny( 'stable_different_minor_line', $bump );
		}
		if ( ! in_array( $bump, array( 'patch', 'none' ), true ) ) {
			return $deny( 'stable_non_patch_bump', $bump );
		}
	}

	return array( 'eligible' => true, 'reason' => '', 'bump' => $bump );
}

/**
 * Boolean convenience wrapper for Sagnis auto-update policy.
 */
function sagnis_core_update_is_auto_update_target_eligible( $manifest, $pointer, $channel = '', $installed_meta = null ) {
	if ( '' === $channel ) {
		$channel = function_exists( 'sagnis_get_update_channel' ) ? (string) sagnis_get_update_channel() : '';
	}
	$res = sagnis_evaluate_auto_update_policy( $manifest, $pointer, $channel, $installed_meta );
	return ! empty( $res['eligible'] );
}

/**
 * Records a bounded, non-sensitive result summary of the last Sagnis auto-update run.
 *
 * @param array $result Runner or status result summary.
 */
function sagnis_core_update_record_auto_update_result( $result ) {
	if ( ! function_exists( 'update_option' ) ) {
		return;
	}
	$record = array(
		'timestamp'      => time(),
		'ran_at'         => gmdate( 'Y-m-d\TH:i:s\Z' ),
		'success'        => ! empty( $result['success'] ),
		'code'           => isset( $result['code'] ) ? sanitize_key( (string) $result['code'] ) : ( ! empty( $result['success'] ) ? 'ok' : 'unknown_error' ),
		'target_build_id' => isset( $result['build_id'] ) && is_scalar( $result['build_id'] ) ? (string) $result['build_id'] : null,
		'version'        => isset( $result['version'] ) && is_scalar( $result['version'] ) ? (string) $result['version'] : null,
	);
	update_option( 'sagnis_auto_core_update_last_result', $record, false );
}

/**
 * Cron callback for `sagnis_signed_core_update`. Default OFF.
 *
 * @return array Summary of action taken (never installs when disabled or ineligible).
 */
function sagnis_core_upgrade_handle_signed_update_cron() {
	if ( ! sagnis_auto_core_updates_enabled() ) {
		return array( 'skipped' => true, 'reason' => 'disabled', 'success' => false );
	}
	if ( ! sagnis_core_upgrade_has_sodium() ) {
		$fail = array( 'success' => false, 'code' => 'sagnis_update_sodium_missing' );
		sagnis_core_update_record_auto_update_result( $fail );
		return $fail;
	}
	$channel = function_exists( 'sagnis_get_update_channel' ) ? (string) sagnis_get_update_channel() : '';
	if ( ! in_array( $channel, array( 'alpha', 'beta', 'stable' ), true ) || ! function_exists( 'sagnis_get_release_status' ) ) {
		$fail = array( 'success' => false, 'code' => 'sagnis_update_channel_unset' );
		sagnis_core_update_record_auto_update_result( $fail );
		return $fail;
	}

	$status = sagnis_get_release_status( true, $channel );
	if ( ! is_array( $status ) || empty( $status['ok'] ) || ! is_array( $status['manifest'] ?? null ) || ! is_array( $status['pointer'] ?? null ) ) {
		$fail = array(
			'success' => false,
			'code'    => 'sagnis_auto_status_unavailable',
			'reason'  => is_array( $status ) ? (string) ( $status['reason'] ?? '' ) : '',
		);
		sagnis_core_update_record_auto_update_result( $fail );
		return $fail;
	}

	$policy = sagnis_evaluate_auto_update_policy( $status['manifest'], $status['pointer'], $channel );
	if ( empty( $policy['eligible'] ) ) {
		$skip = array(
			'success'  => false,
			'skipped'  => true,
			'code'     => 'sagnis_auto_ineligible_' . sanitize_key( $policy['reason'] ),
			'reason'   => $policy['reason'],
			'bump'     => $policy['bump'],
			'build_id' => (string) ( $status['manifest']['build_id'] ?? '' ),
			'version'  => (string) ( $status['manifest']['version'] ?? '' ),
		);
		sagnis_core_update_record_auto_update_result( $skip );
		return $skip;
	}

	$result = sagnis_run_signed_core_upgrade(
		array(
			'mode'     => 'forward',
			'version'  => (string) $status['manifest']['version'],
			'build_id' => (string) $status['manifest']['build_id'],
		),
		array(
			'context' => 'cron',
			'channel' => $channel,
		)
	);
	sagnis_core_update_record_auto_update_result( $result );
	return $result;
}

/**
 * Pure authorization check shared by forward, rollback, and toggle handlers.
 *
 * @param string $method         HTTP method.
 * @param mixed  $nonce          Submitted nonce.
 * @param string $nonce_action   Expected WP nonce action.
 * @param bool   $require_post   Whether POST method is mandatory.
 * @return true|WP_Error
 */
function sagnis_verify_core_upgrade_access( $method, $nonce, $nonce_action, $require_post = false ) {
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'update_core' ) ) {
		return sagnis_update_error( 'sagnis_update_forbidden', __( 'Sorry, you are not allowed to update this site.', 'sagnis-admin' ) );
	}
	if ( $require_post && strtoupper( (string) $method ) !== 'POST' ) {
		return sagnis_update_error( 'sagnis_invalid_request_method', __( 'This update action requires a POST request.', 'sagnis-admin' ) );
	}
	$nonce = is_string( $nonce ) ? $nonce : '';
	if ( '' === $nonce || ! function_exists( 'wp_verify_nonce' ) || ! wp_verify_nonce( $nonce, $nonce_action ) ) {
		return sagnis_update_error( 'sagnis_bad_nonce', __( 'The security token for this update action is missing or invalid. No files were changed.', 'sagnis-admin' ) );
	}
	return true;
}

/**
 * Per-user non-public transient key for one-shot admin result notices.
 */
function sagnis_core_upgrade_notice_key() {
	$uid = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	return 'sagnis_core_upgrade_notice_' . $uid;
}

function sagnis_core_upgrade_store_notice( $result ) {
	$entry = array(
		'success' => ! empty( $result['success'] ),
		'code'    => (string) ( $result['code'] ?? '' ),
		'message' => isset( $result['message'] ) ? (string) $result['message'] : '',
	);
	if ( function_exists( 'set_transient' ) ) {
		set_transient( sagnis_core_upgrade_notice_key(), $entry, 10 * MINUTE_IN_SECONDS );
	} elseif ( function_exists( 'update_option' ) ) {
		update_option( sagnis_core_upgrade_notice_key(), $entry, false );
	}
}

function sagnis_core_upgrade_take_notice() {
	$key = sagnis_core_upgrade_notice_key();
	$val = null;
	if ( function_exists( 'get_transient' ) ) {
		$val = get_transient( $key );
		if ( false !== $val && function_exists( 'delete_transient' ) ) {
			delete_transient( $key );
		}
	} elseif ( function_exists( 'get_option' ) ) {
		$val = get_option( $key, false );
		if ( is_array( $val ) && function_exists( 'delete_option' ) ) {
			delete_option( $key );
		}
	}
	return is_array( $val ) ? $val : null;
}

function sagnis_core_upgrade_safe_return_url() {
	$url = function_exists( 'wp_get_referer' ) ? wp_get_referer() : '';
	if ( is_string( $url ) && '' !== $url && function_exists( 'wp_validate_redirect' ) ) {
		return wp_validate_redirect( $url, admin_url( 'update-core.php' ) );
	}
	return admin_url( 'update-core.php' );
}

function sagnis_core_upgrade_finish_admin_request( $result, $perform_redirect, $url = '' ) {
	if ( ! $perform_redirect ) {
		return $result;
	}
	sagnis_core_upgrade_store_notice( $result );
	$target = '' !== $url ? $url : admin_url( 'update-core.php' );
	if ( function_exists( 'wp_safe_redirect' ) ) {
		wp_safe_redirect( $target );
	}
	exit;
}

/**
 * Handles `update-core.php?action=do-sagnis-core-upgrade` before any admin output.
 *
 * @param bool $perform_redirect Whether to store notice, redirect, and exit on handled requests.
 * @return array|null Result array (when $perform_redirect=false), null when action not matched.
 */
function sagnis_core_upgrade_maybe_handle_request( $perform_redirect = true ) {
	if ( ! isset( $_GET['action'] ) || 'do-sagnis-core-upgrade' !== $_GET['action'] ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce checked immediately below.
		return null;
	}
	$nonce = isset( $_GET['_wpnonce'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['_wpnonce'] ) : (string) $_GET['_wpnonce'] ) : '';
	$access = sagnis_verify_core_upgrade_access( $_SERVER['REQUEST_METHOD'] ?? 'GET', $nonce, 'sagnis-core-upgrade', false );
	if ( is_wp_error( $access ) ) {
		$result = array(
			'success' => false,
			'code'    => $access->get_error_code(),
			'message' => $access->get_error_message(),
		);
		return sagnis_core_upgrade_finish_admin_request( $result, $perform_redirect );
	}

	// Only strict version and build_id are read. package/package_url/url/sha256/manifest_url are ignored.
	$version  = isset( $_GET['version'] ) && is_string( $_GET['version'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['version'] ) : $_GET['version'] ) : '';
	$build_id = isset( $_GET['build_id'] ) && is_string( $_GET['build_id'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['build_id'] ) : $_GET['build_id'] ) : '';

	$result = sagnis_run_signed_core_upgrade(
		array(
			'mode'     => 'forward',
			'version'  => $version,
			'build_id' => $build_id,
		),
		array( 'source' => 'admin-1click' )
	);
	return sagnis_core_upgrade_finish_admin_request( $result, $perform_redirect );
}

/**
 * POST-only admin-post handler for explicit rollback / current-build reinstall.
 *
 * @param bool $perform_redirect Whether to store notice, redirect, and exit.
 * @return array|null Result array when $perform_redirect=false.
 */
function sagnis_core_upgrade_handle_rollback_post( $perform_redirect = true ) {
	$method = $_SERVER['REQUEST_METHOD'] ?? '';
	$nonce  = isset( $_POST['sagnis_rollback_nonce'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_POST['sagnis_rollback_nonce'] ) : (string) $_POST['sagnis_rollback_nonce'] ) : '';
	if ( '' === $nonce && isset( $_POST['_wpnonce'] ) ) {
		$nonce = (string) $_POST['_wpnonce'];
	}
	$access = sagnis_verify_core_upgrade_access( $method, $nonce, 'sagnis-core-rollback', true );
	if ( is_wp_error( $access ) ) {
		$result = array(
			'success' => false,
			'code'    => $access->get_error_code(),
			'message' => $access->get_error_message(),
		);
		return sagnis_core_upgrade_finish_admin_request( $result, $perform_redirect, sagnis_core_upgrade_safe_return_url() );
	}

	$artifact = isset( $_POST['artifact_version'] ) && is_string( $_POST['artifact_version'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_POST['artifact_version'] ) : $_POST['artifact_version'] ) : '';
	$result   = sagnis_run_signed_core_upgrade(
		array(
			'mode'             => 'rollback',
			'artifact_version' => $artifact,
		),
		array( 'source' => 'admin-rollback' )
	);
	return sagnis_core_upgrade_finish_admin_request( $result, $perform_redirect, sagnis_core_upgrade_safe_return_url() );
}

/**
 * POST-only admin-post handler for opt-in Sagnis auto-update toggle.
 *
 * @param bool $perform_redirect Whether to store notice, redirect, and exit.
 * @return array|null Result array when $perform_redirect=false.
 */
function sagnis_core_update_handle_auto_updates_post( $perform_redirect = true ) {
	$method = $_SERVER['REQUEST_METHOD'] ?? '';
	$nonce  = isset( $_POST['sagnis_auto_updates_nonce'] ) ? ( function_exists( 'wp_unslash' ) ? wp_unslash( $_POST['sagnis_auto_updates_nonce'] ) : (string) $_POST['sagnis_auto_updates_nonce'] ) : '';
	if ( '' === $nonce && isset( $_POST['_wpnonce'] ) ) {
		$nonce = (string) $_POST['_wpnonce'];
	}
	$access = sagnis_verify_core_upgrade_access( $method, $nonce, 'sagnis-auto-core-updates', true );
	if ( is_wp_error( $access ) ) {
		$result = array(
			'success' => false,
			'code'    => $access->get_error_code(),
			'message' => $access->get_error_message(),
		);
		return sagnis_core_upgrade_finish_admin_request( $result, $perform_redirect, sagnis_core_upgrade_safe_return_url() );
	}

	$enabled = ! empty( $_POST['enabled'] );
	sagnis_set_auto_core_updates( $enabled );
	$result = array(
		'success' => true,
		'code'    => 'ok',
		'message' => $enabled
			? __( 'Automatic Sagnis updates are now enabled on your selected channel. WordPress.org core auto-updates remain disabled.', 'sagnis-admin' )
			: __( 'Automatic Sagnis updates have been disabled.', 'sagnis-admin' ),
	);
	return sagnis_core_upgrade_finish_admin_request( $result, $perform_redirect, sagnis_core_upgrade_safe_return_url() );
}

/**
 * Bounded candidate artifact version list for the rollback selector.
 * Only version strings from non-draft published GitHub releases (and the filter)
 * are read; URLs, hashes, or other release metadata are never trusted.
 *
 * @return string[] Validated unique artifact version strings (max 20).
 */
function sagnis_get_rollback_candidate_artifacts() {
	$candidates = array();
	$repo       = function_exists( 'sagnis_release_update_repo' ) ? sagnis_release_update_repo() : 'sagnis/sagnis-dev';
	$api_url    = 'https://api.github.com/repos/' . $repo . '/releases?per_page=20';
	if ( function_exists( 'wp_remote_get' ) && function_exists( 'wp_http_validate_url' ) && wp_http_validate_url( $api_url ) ) {
		$base_version = function_exists( 'sagnis_version' ) ? sagnis_version() : '1.0.0';
		$response     = wp_remote_get(
			$api_url,
			array(
				'timeout'            => 6,
				'redirection'        => 2,
				'blocking'           => true,
				'reject_unsafe_urls' => true,
				'headers'            => array(
					'Accept'     => 'application/vnd.github+json',
					'User-Agent' => 'SagnisUpdateCheck/' . $base_version,
				),
			)
		);
		if ( ! is_wp_error( $response ) && (int) wp_remote_retrieve_response_code( $response ) === 200 ) {
			$entries = json_decode( (string) wp_remote_retrieve_body( $response ), true );
			if ( is_array( $entries ) ) {
				foreach ( $entries as $entry ) {
					if ( ! is_array( $entry ) || ! empty( $entry['draft'] ) || ! isset( $entry['tag_name'] ) || ! is_string( $entry['tag_name'] ) ) {
						continue;
					}
					$artifact = function_exists( 'sagnis_release_normalize_version' ) ? sagnis_release_normalize_version( $entry['tag_name'] ) : preg_replace( '/^v/i', '', $entry['tag_name'] );
					if ( in_array( $artifact, array( 'update-metadata', 'ci-artifacts' ), true ) || ! sagnis_update_is_artifact_string( $artifact ) ) {
						continue;
					}
					if ( ! in_array( $artifact, $candidates, true ) ) {
						$candidates[] = $artifact;
					}
				}
			}
		}
	}

	$filtered = apply_filters( 'sagnis.update_rollback_candidates', $candidates );
	if ( is_array( $filtered ) ) {
		$clean = array();
		foreach ( $filtered as $item ) {
			if ( is_string( $item ) && sagnis_update_is_artifact_string( $item ) && ! in_array( $item, $clean, true ) ) {
				$clean[] = $item;
			}
		}
		$candidates = $clean;
	}
	return array_slice( array_values( $candidates ), 0, 20 );
}

/**
 * Renders one-shot upgrade result notice and rollback + opt-in auto-update controls
 * on the Updates screen, below the existing signed update offer card.
 */
function sagnis_core_upgrade_render_admin_notices() {
	$script = function_exists( 'sagnis_release_current_script' ) ? sagnis_release_current_script() : ( $GLOBALS['pagenow'] ?? '' );
	if ( 'update-core.php' !== $script ) {
		return;
	}
	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'update_core' ) ) {
		return;
	}

	$notice = sagnis_core_upgrade_take_notice();
	if ( is_array( $notice ) && ! empty( $notice['message'] ) ) {
		$class = ! empty( $notice['success'] ) ? 'notice-success' : 'notice-error';
		echo '<div class="notice ' . esc_attr( $class ) . ' sagnis-core-upgrade-result is-dismissible" data-code="' . esc_attr( (string) ( $notice['code'] ?? '' ) ) . '"><p>' . esc_html( (string) $notice['message'] ) . '</p></div>';
	}

	$auto_result = get_option( 'sagnis_auto_core_update_last_result', null );
	$has_sodium  = sagnis_core_upgrade_has_sodium();
	$enabled    = sagnis_auto_core_updates_enabled();
	$constant   = defined( 'SAGNIS_AUTO_CORE_UPDATES' );

	echo '<div class="notice notice-info inline sagnis-rollback-auto-card" style="padding:12px 16px; margin:5px 20px 2px 2px; overflow-wrap:anywhere;">';
	echo '<h3 class="title" style="margin-top:0; margin-bottom:8px;">' . esc_html__( 'Sagnis Rollback and Automatic Updates', 'sagnis-admin' ) . '</h3>';

	if ( ! $has_sodium ) {
		echo '<p class="sagnis-sodium-missing"><strong>' . esc_html__( 'Verified native updates are unavailable because Ed25519 verification (PHP Sodium or sodium_compat) is not working on this server. Signature verification is never skipped.', 'sagnis-admin' ) . '</strong></p>';
	}

	// Opt-in auto-updates form (default off).
	if ( $constant ) {
		echo '<p class="description">' . esc_html__( 'Automatic Sagnis updates are controlled by the SAGNIS_AUTO_CORE_UPDATES configuration constant.', 'sagnis-admin' ) . '</p>';
	} else {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sagnis-auto-updates-form" style="margin:0 0 12px;">';
		echo '<input type="hidden" name="action" value="sagnis_auto_core_updates" />';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( 'sagnis-auto-core-updates', 'sagnis_auto_updates_nonce', true, true );
		}
		echo '<label><input type="checkbox" name="enabled" value="1" class="sagnis-auto-core-updates-checkbox"' . checked( $enabled, true, false ) . ( $has_sodium ? '' : ' disabled="disabled"' ) . ' /> ' . esc_html__( 'Automatically install verified Sagnis updates from my selected channel', 'sagnis-admin' ) . '</label> ';
		echo '<button type="submit" class="button button-small sagnis-auto-core-updates-save">' . esc_html__( 'Save automatic update setting', 'sagnis-admin' ) . '</button>';
		echo '</form>';
		echo '<p class="description">' . esc_html__( 'Off by default. Stable automatic updates only install patch builds on the same major.minor line; Alpha and Beta install newer builds from the same channel. Never crosses channels.', 'sagnis-admin' ) . '</p>';
	}
	if ( is_array( $auto_result ) && ! empty( $auto_result['ran_at'] ) ) {
		echo '<p class="description sagnis-auto-last-run">' . esc_html(
			sprintf(
				/* translators: 1: UTC timestamp, 2: result code. */
				__( 'Last automatic update run: %1$s (result: %2$s).', 'sagnis-admin' ),
				(string) $auto_result['ran_at'],
				(string) ( $auto_result['code'] ?? '' )
			)
		) . '</p>';
	}

	// Rollback / reinstall form.
	$candidates = sagnis_get_rollback_candidate_artifacts();
	$current_artifact = function_exists( 'sagnis_artifact_version' ) ? (string) sagnis_artifact_version() : '';
	if ( sagnis_update_is_artifact_string( $current_artifact ) && ! in_array( $current_artifact, $candidates, true ) ) {
		array_unshift( $candidates, $current_artifact );
		$candidates = array_slice( $candidates, 0, 21 );
	}
	if ( ! empty( $candidates ) ) {
		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" class="sagnis-rollback-form" style="margin-top:10px;">';
		echo '<input type="hidden" name="action" value="sagnis_rollback_core" />';
		if ( function_exists( 'wp_nonce_field' ) ) {
			wp_nonce_field( 'sagnis-core-rollback', 'sagnis_rollback_nonce', true, true );
		}
		echo '<label for="sagnis_rollback_artifact"><strong>' . esc_html__( 'Roll back or reinstall a Sagnis build:', 'sagnis-admin' ) . '</strong></label><br />';
		echo '<select id="sagnis_rollback_artifact" name="artifact_version" class="sagnis-rollback-artifact-select" style="margin:6px 0; max-width:100%; box-sizing:border-box;">';
		foreach ( $candidates as $candidate ) {
			$label = $candidate;
			if ( $candidate === $current_artifact ) {
				$label .= ' (' . __( 'current build — reinstall', 'sagnis-admin' ) . ')';
			}
			echo '<option value="' . esc_attr( $candidate ) . '">' . esc_html( $label ) . '</option>';
		}
		echo '</select><br />';
		echo '<button type="submit" class="button button-secondary sagnis-rollback-submit"' . ( $has_sodium ? '' : ' disabled="disabled"' ) . '>' . esc_html__( 'Install selected build', 'sagnis-admin' ) . '</button>';
		echo '<p class="description">' . esc_html__( 'Signed manifests are fetched only from canonical allowlisted URLs and verified with Ed25519. The package ZIP is downloaded from the signed package URL and verified by size and SHA-256 before unpacking. Yanked builds or targets with an older database schema than the current database are refused (WordPress database migrations are not reversed automatically).', 'sagnis-admin' ) . '</p>';
		echo '</form>';
	}
	echo '</div>';
}

/**
 * Canonical signed build manifest URLs constructed ONLY from validated artifact string.
 *
 * @param string $artifact_version Validated artifact version.
 * @return string[] Primary website URL and GitHub update-metadata mirror URL (or empty if invalid).
 */
function sagnis_rollback_manifest_urls( $artifact_version ) {
	if ( ! is_string( $artifact_version ) || ! sagnis_update_is_artifact_string( $artifact_version ) ) {
		return array();
	}
	$primary = 'https://sagnis.org/updates/builds/' . $artifact_version . '.json';
	$mirror  = function_exists( 'sagnis_update_client_manifest_mirror_url' )
		? sagnis_update_client_manifest_mirror_url( $artifact_version )
		: 'https://github.com/sagnis/sagnis-dev/releases/download/update-metadata/' . $artifact_version . '.json';
	$urls = array( $primary );
	if ( is_string( $mirror ) && '' !== $mirror && $mirror !== $primary && sagnis_update_client_is_fetchable_url( $mirror ) ) {
		$urls[] = $mirror;
	}
	return $urls;
}

/**
 * Resolves a forward or rollback target into a verified manifest + policy context.
 *
 * @param array $target_spec Target descriptor (`mode`, `version`/`build_id` or `artifact_version`).
 * @param array $context     Optional context overrides (for tests/policy checks).
 * @return array|WP_Error Array with `manifest`, `pointer`, `mode`, `channel`, or WP_Error.
 */
function sagnis_resolve_signed_upgrade_target( $target_spec, $context = array() ) {
	if ( ! is_array( $target_spec ) ) {
		return sagnis_update_error( 'sagnis_invalid_target', __( 'Invalid update target specification.', 'sagnis-admin' ) );
	}
	$mode = isset( $target_spec['mode'] ) && is_string( $target_spec['mode'] ) ? $target_spec['mode'] : 'forward';

	if ( 'forward' === $mode ) {
		$version  = isset( $target_spec['version'] ) && is_string( $target_spec['version'] ) ? $target_spec['version'] : '';
		$build_id = isset( $target_spec['build_id'] ) && is_string( $target_spec['build_id'] ) ? $target_spec['build_id'] : '';
		if ( ! sagnis_update_is_base_version( $version ) || 1 !== preg_match( '/^\d{14}$/D', $build_id ) ) {
			return sagnis_update_error( 'sagnis_invalid_target_version', __( 'Requested version or Build ID is invalid.', 'sagnis-admin' ) );
		}
		$channel = isset( $context['channel'] ) && sagnis_update_channel_is_valid( $context['channel'] ) ? $context['channel'] : ( function_exists( 'sagnis_get_update_channel' ) ? sagnis_get_update_channel() : '' );
		if ( ! sagnis_update_channel_is_valid( $channel ) || ! function_exists( 'sagnis_get_release_status' ) ) {
			return sagnis_update_error( 'sagnis_update_channel_unset', __( 'Select an update channel before installing a Sagnis update.', 'sagnis-admin' ) );
		}

		// Fresh signed fetch: bypasses cache TTL only; keeps last-seen sequence anti-replay options intact.
		$status = sagnis_get_release_status( true, $channel );
		if ( ! is_array( $status ) || empty( $status['ok'] ) || empty( $status['signed'] ) || ! is_array( $status['manifest'] ?? null ) || ! is_array( $status['pointer'] ?? null ) ) {
			$reason = is_array( $status ) ? (string) ( $status['reason'] ?? '' ) : '';
			return sagnis_update_error(
				'sagnis_update_status_unverified',
				sprintf(
					/* translators: %s: verification status reason. */
					__( 'Fresh signed release information could not be verified (%s). No files were changed.', 'sagnis-admin' ),
					'' !== $reason ? $reason : 'unavailable'
				)
			);
		}
		$manifest = $status['manifest'];
		$pointer  = $status['pointer'];
		if ( ( $status['channel'] ?? $channel ) !== $channel || ( $pointer['channel'] ?? '' ) !== $channel || ( $pointer['stage'] ?? '' ) !== $channel ) {
			return sagnis_update_error( 'sagnis_update_channel_mismatch', __( 'Signed channel pointer does not match the selected update channel.', 'sagnis-admin' ) );
		}
		if ( $manifest['version'] !== $version || $manifest['build_id'] !== $build_id ) {
			return sagnis_update_error( 'sagnis_upgrade_target_mismatch', __( 'The freshly verified channel target does not match the requested version and Build ID. No files were changed.', 'sagnis-admin' ) );
		}
		if ( $manifest['version'] !== $pointer['version'] || $manifest['build_id'] !== $pointer['build_id'] || $manifest['artifact_version'] !== $pointer['artifact_version'] ) {
			return sagnis_update_error( 'sagnis_upgrade_pointer_mismatch', __( 'Verified manifest and channel pointer target identifiers do not match.', 'sagnis-admin' ) );
		}

		$selection     = function_exists( 'sagnis_update_client_pointer_selection' ) ? sagnis_update_client_pointer_selection( $channel ) : null;
		$line          = is_array( $selection ) ? ( $selection['line'] ?? null ) : null;
		$installed_meta = isset( $context['installed_meta'] ) && is_array( $context['installed_meta'] ) ? $context['installed_meta'] : sagnis_core_upgrade_installed_meta();
		$eval          = sagnis_update_client_evaluate_candidate( $manifest, $pointer, $channel, $installed_meta, $line );
		if ( empty( $eval['php_ok'] ) ) {
			return sagnis_update_error(
				'sagnis_php_requirement_failed',
				sprintf(
					/* translators: %s: minimum required PHP version. */
					__( 'This Sagnis build requires PHP %s or newer. No files were changed.', 'sagnis-admin' ),
					(string) $manifest['requires_php']
				)
			);
		}
		if ( ! empty( $eval['candidate_yanked'] ) || empty( $eval['policy_allowed'] ) ) {
			return sagnis_update_error( 'sagnis_target_policy_blocked', __( 'This build is blocked by signed channel policy (yanked or minimum-safe restriction).', 'sagnis-admin' ) );
		}
		if ( empty( $eval['candidate_allowed'] ) || empty( $eval['eligible'] ) ) {
			return sagnis_update_error( 'sagnis_target_not_newer', __( 'The target is not newer than the installed build or is not eligible for a forward update.', 'sagnis-admin' ) );
		}

		$db_error = sagnis_check_db_schema_rollback_guard( $manifest );
		if ( is_wp_error( $db_error ) ) {
			return $db_error;
		}

		return array(
			'mode'     => 'forward',
			'channel'  => $channel,
			'manifest' => $manifest,
			'pointer'  => $pointer,
			'status'   => $status,
		);
	}

	if ( 'rollback' !== $mode && 'reinstall' !== $mode ) {
		return sagnis_update_error( 'sagnis_invalid_target', __( 'Unknown Sagnis update mode.', 'sagnis-admin' ) );
	}

	$artifact = isset( $target_spec['artifact_version'] ) && is_string( $target_spec['artifact_version'] ) ? $target_spec['artifact_version'] : '';
	if ( ! sagnis_update_is_artifact_string( $artifact ) ) {
		return sagnis_update_error( 'sagnis_invalid_artifact_version', __( 'Invalid artifact version selected for rollback. No files were changed.', 'sagnis-admin' ) );
	}

	$manifest   = null;
	$last_error = null;
	foreach ( sagnis_rollback_manifest_urls( $artifact ) as $manifest_url ) {
		if ( ! sagnis_update_client_is_fetchable_url( $manifest_url ) ) {
			continue;
		}
		$resp = sagnis_update_client_http_get( $manifest_url );
		if ( ! is_array( $resp ) || 200 !== (int) ( $resp['code'] ?? 0 ) || '' !== (string) ( $resp['error'] ?? '' ) ) {
			$last_error = sagnis_update_error( 'sagnis_rollback_manifest_http', __( 'Could not retrieve the signed build manifest from an allowlisted source.', 'sagnis-admin' ) );
			continue;
		}
		$verified = sagnis_update_verify_release_manifest( (string) $resp['body'] );
		if ( is_wp_error( $verified ) ) {
			$last_error = $verified;
			continue;
		}
		if ( $verified['artifact_version'] !== $artifact ) {
			$last_error = sagnis_update_error( 'sagnis_rollback_artifact_mismatch', __( 'Signed manifest artifact version does not match the requested artifact.', 'sagnis-admin' ) );
			continue;
		}
		$manifest = $verified;
		break;
	}
	if ( null === $manifest ) {
		if ( is_wp_error( $last_error ) ) {
			return sagnis_update_error( 'sagnis_rollback_manifest_unverified', $last_error->get_error_message() );
		}
		return sagnis_update_error( 'sagnis_rollback_manifest_unverified', __( 'Signed rollback manifest could not be verified.', 'sagnis-admin' ) );
	}

	// Explicit rollback must not be able to smuggle a different version/build_id pairing.
	if ( $manifest['artifact_version'] !== $manifest['version'] && $manifest['artifact_version'] !== $manifest['version'] . '-build.' . $manifest['build_id'] ) {
		return sagnis_update_error( 'sagnis_rollback_artifact_mismatch', __( 'Manifest version and build metadata are inconsistent.', 'sagnis-admin' ) );
	}
	if ( version_compare( PHP_VERSION, (string) $manifest['requires_php'], '<' ) ) {
		return sagnis_update_error(
			'sagnis_php_requirement_failed',
			sprintf(
				/* translators: %s: minimum required PHP version. */
				__( 'This Sagnis build requires PHP %s or newer. No files were changed.', 'sagnis-admin' ),
				(string) $manifest['requires_php']
			)
		);
	}

	// Current channel pointer supplies verified yank policy; refuse when policy cannot be verified unless filtered.
	$channel = isset( $context['channel'] ) && sagnis_update_channel_is_valid( $context['channel'] ) ? $context['channel'] : ( function_exists( 'sagnis_get_update_channel' ) ? sagnis_get_update_channel() : '' );
	$pointer = null;
	if ( sagnis_update_channel_is_valid( $channel ) && function_exists( 'sagnis_get_release_status' ) ) {
		$policy_status = sagnis_get_release_status( true, $channel );
		// `discover()` populates `pointer` only after full signature, channel, expiry, and sequence verification.
		if ( is_array( $policy_status ) && is_array( $policy_status['pointer'] ?? null ) ) {
			$pointer = $policy_status['pointer'];
		} elseif ( function_exists( 'sagnis_get_cached_release_status' ) ) {
			$cached = sagnis_get_cached_release_status( $channel );
			if ( is_array( $cached ) && ! empty( $cached['ok'] ) && is_array( $cached['pointer'] ?? null ) ) {
				$pointer = $cached['pointer'];
			}
		}
	}
	if ( null === $pointer ) {
		$allow_unchecked = (bool) apply_filters( 'sagnis.allow_unchecked_rollback_policy', false, $manifest );
		if ( ! $allow_unchecked ) {
			return sagnis_update_error( 'sagnis_rollback_policy_unavailable', __( 'Current channel yank policy could not be verified, so rollback is paused for safety. No files were changed.', 'sagnis-admin' ) );
		}
	} else {
		$full_id  = $manifest['version'] . '-build.' . $manifest['build_id'];
		$yanked   = is_array( $pointer['yanked_builds'] ?? null ) ? $pointer['yanked_builds'] : array();
		$is_yanked = sagnis_update_is_yanked_in_list( $artifact, (string) $manifest['version'], $yanked ) || in_array( $full_id, $yanked, true );
		if ( $is_yanked && ! (bool) apply_filters( 'sagnis.allow_yanked_rollback', false, $manifest, $pointer ) ) {
			return sagnis_update_error( 'sagnis_rollback_target_yanked', __( 'The selected build has been yanked on this channel and cannot be installed for rollback.', 'sagnis-admin' ) );
		}
		$min_safe = isset( $pointer['minimum_safe_version'] ) && is_string( $pointer['minimum_safe_version'] ) ? trim( $pointer['minimum_safe_version'] ) : '';
		if ( '' !== $min_safe && version_compare( (string) $manifest['version'], $min_safe, '<' ) && ! (bool) apply_filters( 'sagnis.allow_below_minimum_safe_rollback', false, $manifest, $pointer, $min_safe ) ) {
			return sagnis_update_error(
				'sagnis_rollback_target_below_minimum_safe',
				sprintf(
					/* translators: %s: minimum safe base version from signed channel policy. */
					__( 'The selected build is below the channel minimum safe version (%s) and cannot be installed for rollback.', 'sagnis-admin' ),
					$min_safe
				)
			);
		}
	}

	$db_error = sagnis_check_db_schema_rollback_guard( $manifest );
	if ( is_wp_error( $db_error ) ) {
		return $db_error;
	}

	return array(
		'mode'     => 'rollback',
		'channel'  => $channel,
		'manifest' => $manifest,
		'pointer'  => $pointer,
	);
}

/**
 * Shared DB schema rollback guard (`T < C` refused unless explicit filter opts in).
 *
 * @param array $manifest Verified release manifest payload.
 * @return true|WP_Error
 */
function sagnis_check_db_schema_rollback_guard( $manifest ) {
	$t = isset( $manifest['wp_db_version'] ) ? (int) $manifest['wp_db_version'] : 0;
	$c = function_exists( 'get_option' ) ? (int) get_option( 'db_version', 0 ) : 0;
	if ( $t < $c && ! (bool) apply_filters( 'sagnis.allow_db_schema_rollback', false, $manifest, $c ) ) {
		return sagnis_update_error(
			'sagnis_db_schema_rollback_blocked',
			sprintf(
				/* translators: 1: target database schema version, 2: current database schema version. */
				__( 'Rollback refused: this build uses database schema version %1$s, older than your current database schema version %2$s. WordPress database migrations are not reversed automatically by file swaps; restore a database backup to roll back safely. No files were changed.', 'sagnis-admin' ),
				$t,
				$c
			)
		);
	}
	return true;
}

/**
 * Verifies a staged package file against signed manifest size and SHA-256.
 *
 * @param string $file     Local staging file path.
 * @param array  $manifest Verified release manifest payload.
 * @return true|WP_Error
 */
function sagnis_verify_staged_package( $file, $manifest ) {
	if ( ! is_string( $file ) || ! is_file( $file ) || ! is_readable( $file ) ) {
		return sagnis_update_error( 'sagnis_package_missing', __( 'The staged update package is missing.', 'sagnis-admin' ) );
	}
	clearstatcache( true, $file );
	$expected_size = (int) ( $manifest['size'] ?? 0 );
	$actual_size   = (int) filesize( $file );
	if ( $expected_size <= 0 || $actual_size !== $expected_size ) {
		return sagnis_update_error( 'sagnis_package_size_mismatch', __( 'Downloaded package size does not match the signed manifest. Installation aborted before unpacking.', 'sagnis-admin' ) );
	}
	$expected_sha = strtolower( (string) ( $manifest['sha256'] ?? '' ) );
	$actual_sha   = strtolower( (string) hash_file( 'sha256', $file ) );
	if ( 64 !== strlen( $expected_sha ) || ! hash_equals( $expected_sha, $actual_sha ) ) {
		return sagnis_update_error( 'sagnis_package_hash_mismatch', __( 'Downloaded package SHA-256 checksum does not match the signed manifest. Installation aborted before unpacking.', 'sagnis-admin' ) );
	}
	return true;
}

/**
 * Recursively removes a directory tree without shell execution.
 */
function sagnis_core_upgrade_remove_dir( $dir ) {
	if ( ! is_string( $dir ) || '' === $dir || ! is_dir( $dir ) ) {
		return;
	}
	global $wp_filesystem;
	if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'delete' ) ) {
		if ( $wp_filesystem->delete( $dir, true ) ) {
			return;
		}
	}
	$items = scandir( $dir );
	if ( is_array( $items ) ) {
		foreach ( $items as $item ) {
			if ( '.' === $item || '..' === $item ) {
				continue;
			}
			$path = rtrim( $dir, '/' ) . '/' . $item;
			if ( is_link( $path ) || is_file( $path ) ) {
				@unlink( $path );
			} elseif ( is_dir( $path ) ) {
				sagnis_core_upgrade_remove_dir( $path );
			}
		}
	}
	@rmdir( $dir );
}

/**
 * Downloads the signed manifest's package into a private 0700 staging directory
 * and verifies byte size + SHA-256 before returning the staging path.
 *
 * @param array $manifest Verified release manifest payload.
 * @return array|WP_Error `dir` and `file` paths, or WP_Error (staging cleaned on error).
 */
function sagnis_stage_verified_package( $manifest ) {
	$package_url = isset( $manifest['package_url'] ) ? (string) $manifest['package_url'] : '';
	if ( ! sagnis_update_is_allowed_https_url( $package_url, sagnis_update_allowed_package_hosts() ) || ! str_ends_with( $package_url, '.zip' ) ) {
		return sagnis_update_error( 'sagnis_untrusted_package_url', __( 'The signed manifest package URL is not on an allowlisted HTTPS host.', 'sagnis-admin' ) );
	}
	if ( ! function_exists( 'wp_remote_get' ) ) {
		return sagnis_update_error( 'sagnis_transport_unavailable', __( 'HTTP transport is unavailable for package download.', 'sagnis-admin' ) );
	}

	$temp_base = function_exists( 'get_temp_dir' ) ? get_temp_dir() : sys_get_temp_dir();
	$temp_base = rtrim( (string) $temp_base, '/' );
	$nonce_dir = function_exists( 'wp_generate_password' ) ? wp_generate_password( 12, false, false ) : substr( bin2hex( random_bytes( 6 ) ), 0, 12 );
	$dir       = $temp_base . '/sagnis-staging-' . $nonce_dir;
	if ( ! @mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
		return sagnis_update_error( 'sagnis_staging_mkdir_failed', __( 'Could not create a private staging directory for the update package.', 'sagnis-admin' ) );
	}
	@chmod( $dir, 0700 );
	$file = $dir . '/package.zip';
	if ( ! @touch( $file ) ) {
		sagnis_core_upgrade_remove_dir( $dir );
		return sagnis_update_error( 'sagnis_staging_file_failed', __( 'Could not create a staging file for the update package.', 'sagnis-admin' ) );
	}
	@chmod( $file, 0600 );

	$outcome = null;
	// Redirect hops for GitHub release assets must stay on HTTPS (never downgrade to cleartext HTTP).
	$redirect_guard = static function ( $location ) {
		if ( 0 !== stripos( (string) $location, 'https://' ) ) {
			throw new WpOrg\Requests\Exception( 'Package download redirects must use HTTPS.', 'sagnis_package_redirect_insecure' );
		}
	};
	$hook_added = function_exists( 'add_action' );
	if ( $hook_added ) {
		add_action( 'requests-before_redirect', $redirect_guard, 10, 1 );
	}
	try {
		$response = wp_remote_get(
			$package_url,
			array(
				'method'             => 'GET',
				'timeout'            => 120,
				'stream'             => true,
				'filename'           => $file,
				'redirection'        => 3,
				'reject_unsafe_urls' => true,
				'limit_response_size' => max( 1, (int) ( $manifest['size'] ?? 0 ) ) + 1,
				'blocking'           => true,
				'headers'            => array(
					'User-Agent' => 'SagnisCoreUpgrade/' . (string) $manifest['version'],
				),
			)
		);
		if ( is_wp_error( $response ) ) {
			$code = $response->get_error_code();
			$outcome = 'sagnis_upstream_core_package_blocked' === $code
				? $response
				: sagnis_update_error( 'sagnis_package_download_failed', __( 'Package download failed before unpacking. No files were changed.', 'sagnis-admin' ) );
		} else {
			$http_code = function_exists( 'wp_remote_retrieve_response_code' ) ? (int) wp_remote_retrieve_response_code( $response ) : (int) ( $response['response']['code'] ?? 0 );
			if ( 200 !== $http_code ) {
				$outcome = sagnis_update_error( 'sagnis_package_download_http_error', __( 'Package download returned an unexpected HTTP status. No files were changed.', 'sagnis-admin' ) );
			} else {
				$verified = sagnis_verify_staged_package( $file, $manifest );
				$outcome  = is_wp_error( $verified ) ? $verified : array( 'dir' => $dir, 'file' => $file );
			}
		}
	} catch ( Throwable $e ) {
		$outcome = sagnis_update_error( 'sagnis_package_download_failed', __( 'Package download failed before unpacking. No files were changed.', 'sagnis-admin' ) );
	} finally {
		if ( $hook_added && function_exists( 'remove_action' ) ) {
			remove_action( 'requests-before_redirect', $redirect_guard, 10 );
		}
	}

	if ( is_wp_error( $outcome ) ) {
		sagnis_core_upgrade_remove_dir( $dir );
		return $outcome;
	}
	@chmod( $file, 0600 );
	return $outcome;
}

/**
 * Reads build-info.php in an isolated closure without polluting global scope.
 */
function sagnis_core_upgrade_read_build_info_from_path( $file ) {
	if ( ! is_string( $file ) || ! is_file( $file ) || ! is_readable( $file ) ) {
		return null;
	}
	if ( function_exists( 'wp_opcache_invalidate' ) ) {
		wp_opcache_invalidate( $file, true );
	} elseif ( function_exists( 'opcache_invalidate' ) ) {
		@opcache_invalidate( $file, true );
	}
	$data = ( static function ( $path ) {
		return include $path;
	} )( $file );
	return is_array( $data ) ? $data : null;
}

/**
 * Reads `$wp_db_version` from a WordPress version.php file via token parsing (never mutates globals).
 *
 * @return int|null
 */
function sagnis_core_upgrade_read_db_version_from_version_php( $file ) {
	if ( ! is_string( $file ) || ! is_file( $file ) || ! is_readable( $file ) ) {
		return null;
	}
	$code   = (string) file_get_contents( $file );
	$tokens = token_get_all( $code );
	$n      = count( $tokens );
	for ( $i = 0; $i < $n; $i++ ) {
		$t = $tokens[ $i ];
		if ( is_array( $t ) && T_VARIABLE === $t[0] && '$wp_db_version' === $t[1] ) {
			for ( $j = $i + 1; $j < min( $n, $i + 12 ); $j++ ) {
				$tj = $tokens[ $j ];
				if ( is_array( $tj ) && T_WHITESPACE === $tj[0] ) {
					continue;
				}
				if ( $tj === '=' ) {
					for ( $k = $j + 1; $k < min( $n, $j + 12 ); $k++ ) {
						$tk = $tokens[ $k ];
						if ( is_array( $tk ) && T_WHITESPACE === $tk[0] ) {
							continue;
						}
						if ( is_array( $tk ) && T_LNUMBER === $tk[0] && ctype_digit( $tk[1] ) ) {
							return (int) $tk[1];
						}
						break;
					}
				}
				break;
			}
		}
	}
	if ( preg_match( '/\$wp_db_version\s*=\s*(\d+)\s*;/', $code, $m ) ) {
		return (int) $m[1];
	}
	return null;
}

/**
 * Validates unpacked Sagnis source tree structure and signed build identity.
 *
 * @param string $source_dir Directory containing top-level `wordpress/` root.
 * @param array  $manifest   Verified release manifest payload.
 * @return true|WP_Error
 */
function sagnis_validate_core_package_tree( $source_dir, $manifest ) {
	if ( ! is_string( $source_dir ) || '' === $source_dir || ! is_dir( $source_dir ) ) {
		return sagnis_update_error( 'sagnis_invalid_package_structure', __( 'Unpacked package directory is invalid.', 'sagnis-admin' ) );
	}
	$root = rtrim( $source_dir, '/' ) . '/wordpress';
	if ( ! is_dir( $root ) ) {
		return sagnis_update_error( 'sagnis_invalid_package_structure', __( 'Package must contain a top-level wordpress/ directory; plugin or theme archives are refused.', 'sagnis-admin' ) );
	}
	foreach ( array( 'wp-admin', 'wp-includes', 'wp-includes/sagnis' ) as $dir ) {
		if ( ! is_dir( $root . '/' . $dir ) ) {
			return sagnis_update_error( 'sagnis_invalid_package_structure', __( 'Package is missing required Sagnis core directories.', 'sagnis-admin' ) );
		}
	}
	foreach ( array( 'readme.html', 'wp-admin/includes/update-core.php', 'wp-includes/version.php', 'wp-includes/sagnis/brand.php', 'wp-includes/sagnis/build-info.php' ) as $rel ) {
		if ( ! is_file( $root . '/' . $rel ) ) {
			return sagnis_update_error( 'sagnis_invalid_package_structure', __( 'Package is missing required Sagnis core files.', 'sagnis-admin' ) );
		}
	}

	$bi = sagnis_core_upgrade_read_build_info_from_path( $root . '/wp-includes/sagnis/build-info.php' );
	if ( ! is_array( $bi ) ) {
		return sagnis_update_error( 'sagnis_package_build_info_mismatch', __( 'Package build-info.php is invalid.', 'sagnis-admin' ) );
	}
	foreach ( array( 'version', 'build_id', 'artifact_version' ) as $key ) {
		if ( (string) ( $bi[ $key ] ?? '' ) !== (string) ( $manifest[ $key ] ?? '' ) ) {
			return sagnis_update_error( 'sagnis_package_build_info_mismatch', __( 'Package build metadata does not match the verified signed manifest. Installation refused.', 'sagnis-admin' ) );
		}
	}
	$db_from_version = sagnis_core_upgrade_read_db_version_from_version_php( $root . '/wp-includes/version.php' );
	if ( null === $db_from_version || $db_from_version <= 0 ) {
		return sagnis_update_error( 'sagnis_invalid_package_structure', __( 'Package version.php database schema metadata is invalid.', 'sagnis-admin' ) );
	}
	if ( isset( $manifest['wp_db_version'] ) && $db_from_version !== (int) $manifest['wp_db_version'] ) {
		return sagnis_update_error( 'sagnis_package_build_info_mismatch', __( 'Package database schema version does not match the verified signed manifest.', 'sagnis-admin' ) );
	}
	return true;
}

/**
 * Scoped `upgrader_pre_download` filter enforcing exact verified staging identity.
 * Registered only while our Core_Upgrader run is active (at late priority 9999 so
 * package-swap filters cannot substitute a different path after us).
 *
 * @param false|string|WP_Error $reply      Preemptive download reply.
 * @param string                $package    Requested package URL.
 * @param WP_Upgrader|null      $upgrader   Upgrader instance.
 * @param array                 $hook_extra Extra arguments.
 * @return false|string|WP_Error
 */
function sagnis_core_upgrade_pre_download_filter( $reply, $package, $upgrader = null, $hook_extra = array() ) {
	unset( $upgrader, $hook_extra );
	if ( empty( $GLOBALS['sagnis_core_upgrade_active'] ) ) {
		return $reply;
	}

	// Never override the upstream WordPress.org core package block.
	if ( is_wp_error( $reply ) && 'sagnis_upstream_core_package_blocked' === $reply->get_error_code() ) {
		return $reply;
	}

	$expected_url  = (string) ( $GLOBALS['sagnis_core_upgrade_package_url'] ?? '' );
	$staging_zip   = (string) ( $GLOBALS['sagnis_core_upgrade_staging_zip'] ?? '' );
	$expected_hash = (string) ( $GLOBALS['sagnis_core_upgrade_package_sha256'] ?? '' );

	if ( ! is_string( $package ) || ( $package !== $expected_url && $package !== $staging_zip ) ) {
		return sagnis_update_error( 'sagnis_package_swap_blocked', __( 'Package identity mismatch during Sagnis apply; refusing unexpected package source.', 'sagnis-admin' ) );
	}
	if ( is_wp_error( $reply ) ) {
		return $reply;
	}
	$verified = sagnis_verify_staged_package( $staging_zip, array( 'size' => (int) ( $GLOBALS['sagnis_core_upgrade_package_size'] ?? 0 ), 'sha256' => $expected_hash ) );
	if ( is_wp_error( $verified ) ) {
		return $verified;
	}
	// Always return OUR verified staging path, never a path substituted by another filter.
	return $staging_zip;
}

/**
 * Scoped `upgrader_source_selection` filter validating source tree when active.
 */
function sagnis_core_upgrade_source_selection_filter( $source, $remote_source = '', $upgrader = null, $hook_extra = array() ) {
	unset( $remote_source, $upgrader, $hook_extra );
	if ( empty( $GLOBALS['sagnis_core_upgrade_active'] ) ) {
		return $source;
	}
	$manifest = isset( $GLOBALS['sagnis_core_upgrade_manifest'] ) && is_array( $GLOBALS['sagnis_core_upgrade_manifest'] ) ? $GLOBALS['sagnis_core_upgrade_manifest'] : array();
	$check    = sagnis_validate_core_package_tree( $source, $manifest );
	return is_wp_error( $check ) ? $check : $source;
}

/**
 * Installs Core_Upgrader subclass (after Core_Upgrader class is available).
 */
function sagnis_core_upgrade_ensure_upgrader_subclass() {
	if ( ! class_exists( 'Core_Upgrader' ) ) {
		require_once ABSPATH . 'wp-admin/includes/class-wp-upgrader.php';
		require_once ABSPATH . 'wp-admin/includes/class-core-upgrader.php';
	}
	if ( ! class_exists( 'Sagnis_Core_Upgrader' ) && class_exists( 'Core_Upgrader' ) ) {
		/**
		 * Internal Core_Upgrader subclass that validates unpacked Sagnis structure
		 * after unpack and before `update_core()` copies a single file into ABSPATH.
		 */
		class Sagnis_Core_Upgrader extends Core_Upgrader {
			/**
			 * Tracks unpacked working directory for guaranteed cleanup.
			 *
			 * @var string|null
			 */
			public $sagnis_working_dir = null;

			public function unpack_package( $package, $delete_package = true ) {
				global $wp_filesystem;
				$working_dir = parent::unpack_package( $package, false );
				if ( is_wp_error( $working_dir ) ) {
					return $working_dir;
				}
				$this->sagnis_working_dir = $working_dir;
				$manifest = isset( $GLOBALS['sagnis_core_upgrade_manifest'] ) && is_array( $GLOBALS['sagnis_core_upgrade_manifest'] ) ? $GLOBALS['sagnis_core_upgrade_manifest'] : array();
				$check    = sagnis_validate_core_package_tree( $working_dir, $manifest );
				if ( is_wp_error( $check ) ) {
					if ( is_object( $wp_filesystem ) && method_exists( $wp_filesystem, 'delete' ) ) {
						$wp_filesystem->delete( $working_dir, true );
					} else {
						sagnis_core_upgrade_remove_dir( $working_dir );
					}
					$this->sagnis_working_dir = null;
					return $check;
				}
				return $working_dir;
			}
		}
	}
}

/**
 * Pure/programmatic verified Sagnis core upgrade runner for admin, cron, tests, WP-CLI.
 *
 * @param array                  $target_spec     Target (`mode` forward/rollback, `version`+`build_id` or `artifact_version`).
 * @param WP_Upgrader_Skin|array|null $skin_or_context Skin instance or context array (may include `'skin'`).
 * @param array                  $context         Extra context (merged when second arg is context array).
 * @return array Structured result with `success`, `code`, `message`, version/build metadata, and DB versions.
 */
function sagnis_run_signed_core_upgrade( $target_spec, $skin_or_context = array(), $context = array() ) {
	$skin = null;
	if ( is_object( $skin_or_context ) && ( ! class_exists( 'WP_Upgrader_Skin' ) || $skin_or_context instanceof WP_Upgrader_Skin ) ) {
		$skin = $skin_or_context;
	} elseif ( is_array( $skin_or_context ) ) {
		$context = array_merge( $skin_or_context, is_array( $context ) ? $context : array() );
		if ( isset( $context['skin'] ) && is_object( $context['skin'] ) ) {
			$skin = $context['skin'];
		}
	}

	$c_db_before = function_exists( 'get_option' ) ? (int) get_option( 'db_version', 0 ) : 0;
	$base_result = array(
		'success'            => false,
		'code'               => 'sagnis_unknown_error',
		'message'            => '',
		'version'            => null,
		'build_id'           => null,
		'artifact_version'   => null,
		'mode'               => is_array( $target_spec ) && isset( $target_spec['mode'] ) ? (string) $target_spec['mode'] : 'forward',
		'channel'            => null,
		'db_version_before'  => $c_db_before,
		'db_version_after'   => $c_db_before,
		'messages'           => array(),
	);
	$fail = static function ( $code, $message, $extra = array() ) use ( $base_result ) {
		return array_merge( $base_result, array( 'success' => false, 'code' => $code, 'message' => $message ), $extra );
	};

	// 1. Sodium capability check (native extension or bundled sodium_compat polyfill).
	// Never download/unpack or touch files when Ed25519 verification is unavailable.
	if ( ! sagnis_core_upgrade_has_sodium() ) {
		return $fail(
			'sagnis_update_sodium_missing',
			__( 'Verified Sagnis updates require Ed25519 signature verification, which is unavailable because neither PHP Sodium nor the sodium_compat library is working on this server. No download or installation was attempted.', 'sagnis-admin' )
		);
	}

	// 2. Target resolution exclusively from verified signed manifests.
	$resolved = sagnis_resolve_signed_upgrade_target( $target_spec, $context );
	if ( is_wp_error( $resolved ) ) {
		return $fail( $resolved->get_error_code(), $resolved->get_error_message() );
	}
	$manifest = $resolved['manifest'];
	$mode     = $resolved['mode'];
	$channel  = $resolved['channel'];
	$meta     = array(
		'version'          => (string) $manifest['version'],
		'build_id'         => (string) $manifest['build_id'],
		'artifact_version' => (string) $manifest['artifact_version'],
		'mode'             => $mode,
		'channel'          => $channel,
	);
	$fail = static function ( $code, $message, $extra = array() ) use ( $base_result, $meta ) {
		return array_merge( $base_result, $meta, array( 'success' => false, 'code' => $code, 'message' => $message ), $extra );
	};

	// 3. Staging download + pre-unpack size/SHA-256 verification.
	$staging = sagnis_stage_verified_package( $manifest );
	if ( is_wp_error( $staging ) ) {
		return $fail( $staging->get_error_code(), $staging->get_error_message() );
	}
	$staging_dir  = (string) $staging['dir'];
	$staging_file = (string) $staging['file'];

	$previous_globals = array();
	$token            = bin2hex( random_bytes( 16 ) );
	$feedback_log     = array();
	$upgrader         = null;
	$prev_installing  = null;
	$upgrader_error   = null;

	try {
		// 4. Scoped package-swap defense and source-selection guard.
		$previous_globals = array(
			'active'       => $GLOBALS['sagnis_core_upgrade_active'] ?? false,
			'token'        => $GLOBALS['sagnis_core_upgrade_token'] ?? null,
			'zip'          => $GLOBALS['sagnis_core_upgrade_staging_zip'] ?? null,
			'url'          => $GLOBALS['sagnis_core_upgrade_package_url'] ?? null,
			'size'         => $GLOBALS['sagnis_core_upgrade_package_size'] ?? null,
			'sha'          => $GLOBALS['sagnis_core_upgrade_package_sha256'] ?? null,
			'manifest'     => $GLOBALS['sagnis_core_upgrade_manifest'] ?? null,
		);
		$GLOBALS['sagnis_core_upgrade_active']       = true;
		$GLOBALS['sagnis_core_upgrade_token']        = $token;
		$GLOBALS['sagnis_core_upgrade_staging_zip']  = $staging_file;
		$GLOBALS['sagnis_core_upgrade_package_url']  = (string) $manifest['package_url'];
		$GLOBALS['sagnis_core_upgrade_package_size'] = (int) $manifest['size'];
		$GLOBALS['sagnis_core_upgrade_package_sha256'] = (string) $manifest['sha256'];
		$GLOBALS['sagnis_core_upgrade_manifest']     = $manifest;

		add_filter( 'upgrader_pre_download', 'sagnis_core_upgrade_pre_download_filter', 9999, 4 );
		add_filter( 'upgrader_source_selection', 'sagnis_core_upgrade_source_selection_filter', 9999, 4 );

		if ( function_exists( 'set_time_limit' ) ) {
			@set_time_limit( 300 );
		}

		$upgrader_class = apply_filters( 'sagnis.core_upgrader_class', null );
		if ( ! is_string( $upgrader_class ) || '' === $upgrader_class ) {
			// Cron, front-end, and WP-CLI contexts do not pre-load admin file/update APIs
			// (request_filesystem_credentials(), WP_Filesystem(), unzip_file(), wp_version_check()).
			$admin_includes = array( 'file.php', 'update.php', 'plugin.php' );
			foreach ( $admin_includes as $inc_file ) {
				$inc_path = rtrim( ABSPATH, '/' ) . '/wp-admin/includes/' . $inc_file;
				if ( is_file( $inc_path ) ) {
					require_once $inc_path;
				}
			}
			sagnis_core_upgrade_ensure_upgrader_subclass();
			$upgrader_class = class_exists( 'Sagnis_Core_Upgrader' ) ? 'Sagnis_Core_Upgrader' : 'Core_Upgrader';
		}
		if ( ! class_exists( $upgrader_class ) ) {
			throw new RuntimeException( 'Core upgrader class is not available.' );
		}

		// Suppress upstream wp_version_check() HTTP calls during Core_Upgrader completion
		// (Core_Upgrader calls wp_version_check() and fires upgrader_process_complete -> wp_version_check).
		// Reversible via wp_installing( $prev ); never changes auto_update_core filters or version-check block filters.
		if ( function_exists( 'wp_installing' ) ) {
			$prev_installing = wp_installing( true );
		}

		if ( null === $skin ) {
			$skin = class_exists( 'Automatic_Upgrader_Skin' ) ? new Automatic_Upgrader_Skin() : null;
		}

		// Core_Upgrader::upgrade() contract (see class-core-upgrader.php):
		// - $current->response must exist and not be 'latest' ('upgrade' or 'reinstall').
		// - $current->packages is an object; `full` URL is passed to download_package(),
		//   which runs `upgrader_pre_download` (our filter returns exact local staging ZIP).
		// - `partial`, `no_content`, `new_bundled`, `rollback` false force full package choice.
		// - `pre_check_md5` false avoids wp.org checksum API requests (hash verified from signed manifest).
		$current            = new stdClass();
		$current->response  = ( 'rollback' === $mode || 'reinstall' === $mode ) ? 'reinstall' : 'upgrade';
		$current->version   = (string) $manifest['version'];
		$current->current   = (string) $manifest['version'];
		$current->package   = (string) $manifest['package_url'];
		$current->locale    = 'en_US';
		$current->url       = '';
		$current->packages  = new stdClass();
		$current->packages->full       = (string) $manifest['package_url'];
		$current->packages->partial    = false;
		$current->packages->no_content = false;
		$current->packages->new_bundled = false;
		$current->packages->rollback   = false;

		$upgrader = new $upgrader_class( $skin );
		$run_args = array(
			'pre_check_md5'                => false,
			'attempt_rollback'             => false,
			'do_rollback'                  => false,
			'allow_relaxed_file_ownership' => true,
		);
		try {
			$apply_result = $upgrader->upgrade( $current, $run_args );
		} catch ( Throwable $e ) {
			$upgrader_error = $e;
			$apply_result   = false;
		} finally {
			if ( null !== $prev_installing && function_exists( 'wp_installing' ) ) {
				wp_installing( $prev_installing );
				$prev_installing = null;
			}
		}
		$messages = array();
		if ( is_object( $skin ) && method_exists( $skin, 'get_upgrade_messages' ) ) {
			$messages = (array) $skin->get_upgrade_messages();
		}

		if ( null !== $upgrader_error || is_wp_error( $apply_result ) || false === $apply_result ) {
			$detail_code = is_wp_error( $apply_result ) ? $apply_result->get_error_code() : 'upgrade_failed';
			$clean_detail = sanitize_key( (string) $detail_code );
			return $fail(
				'sagnis_core_upgrader_failed',
				sprintf(
					/* translators: %s: core upgrader error code. */
					__( 'Core_Upgrader could not apply the verified package (error: %s).', 'sagnis-admin' ),
					$clean_detail
				),
				array( 'messages' => $messages )
			);
		}

		// 5. Post-copy verification of installed build metadata and DB schema.
		$wpinc           = defined( 'WPINC' ) ? WPINC : 'wp-includes';
		$build_info_file = rtrim( ABSPATH, '/' ) . '/' . $wpinc . '/sagnis/build-info.php';
		$version_file    = rtrim( ABSPATH, '/' ) . '/' . $wpinc . '/version.php';
		$installed_bi   = sagnis_core_upgrade_read_build_info_from_path( $build_info_file );
		if ( ! is_array( $installed_bi ) ||
			(string) ( $installed_bi['version'] ?? '' ) !== (string) $manifest['version'] ||
			(string) ( $installed_bi['build_id'] ?? '' ) !== (string) $manifest['build_id'] ||
			(string) ( $installed_bi['artifact_version'] ?? '' ) !== (string) $manifest['artifact_version'] ) {
			return $fail( 'sagnis_installed_metadata_mismatch', __( 'Installed build metadata does not match the signed target manifest after file copy.', 'sagnis-admin' ), array( 'messages' => $messages ) );
		}
		if ( function_exists( 'sagnis_reset_build_info_cache' ) ) {
			sagnis_reset_build_info_cache();
		}

		$t_db = sagnis_core_upgrade_read_db_version_from_version_php( $version_file );
		if ( null === $t_db || $t_db <= 0 ) {
			$t_db = (int) $manifest['wp_db_version'];
		}
		$c_db = function_exists( 'get_option' ) ? (int) get_option( 'db_version', $c_db_before ) : $c_db_before;

		if ( $t_db > $c_db ) {
			$db_ok = false;
			try {
				if ( ! function_exists( 'wp_upgrade' ) ) {
					$upgrade_php = rtrim( ABSPATH, '/' ) . '/wp-admin/includes/upgrade.php';
					if ( is_file( $upgrade_php ) ) {
						require_once $upgrade_php;
					}
				}
				if ( function_exists( 'wp_upgrade' ) ) {
					$GLOBALS['wp_db_version'] = $t_db;
					wp_upgrade();
					if ( function_exists( 'wp_cache_flush' ) ) {
						wp_cache_flush();
					}
					if ( function_exists( 'wp_cache_delete' ) ) {
						wp_cache_delete( 'alloptions', 'options' );
					}
					$c_db_after = (int) get_option( 'db_version', 0 );
					$db_ok      = ( $c_db_after >= $t_db );
					$c_db       = $c_db_after;
				}
			} catch ( Throwable $e ) {
				$db_ok = false;
			}
			if ( ! $db_ok ) {
				return $fail( 'sagnis_db_upgrade_failed', __( 'Files were updated, but the WordPress database upgrade step did not complete cleanly. Run the database upgrader manually from wp-admin/upgrade.php before continuing.', 'sagnis-admin' ), array( 'messages' => $messages, 'db_version_after' => $c_db ) );
			}
		}

		// Never run DB downgrade on rollback (blocked earlier unless explicitly filtered; still never call wp_upgrade to lower schema).
		// 6. Record verified install metadata non-autoloaded; preserve explicit sagnis_update_channel option untouched.
		$record_origin = $channel;
		if ( 'forward' !== $mode ) {
			if ( isset( $installed_bi['channel_origin'] ) && sagnis_update_channel_is_valid( $installed_bi['channel_origin'] ) ) {
				$record_origin = (string) $installed_bi['channel_origin'];
			} elseif ( isset( $resolved['pointer']['channel'] ) && sagnis_update_channel_is_valid( $resolved['pointer']['channel'] ) ) {
				$record_origin = (string) $resolved['pointer']['channel'];
			}
		}
		if ( ! sagnis_update_channel_is_valid( $record_origin ) ) {
			$prev_record = get_option( 'sagnis_installed_build', array() );
			if ( is_array( $prev_record ) && isset( $prev_record['channel_origin'] ) && sagnis_update_channel_is_valid( $prev_record['channel_origin'] ) ) {
				$record_origin = (string) $prev_record['channel_origin'];
			} else {
				$record_origin = '';
			}
		}
		$record = array(
			'version'         => (string) $manifest['version'],
			'build_id'        => (string) $manifest['build_id'],
			'artifact_version' => (string) $manifest['artifact_version'],
			'channel_origin'  => $record_origin,
			'source_commit'   => (string) ( $manifest['source_commit'] ?? '' ),
			'wp_db_version'   => (int) max( $t_db, $c_db ),
			'installed_at'    => gmdate( 'Y-m-d\TH:i:s\Z' ),
		);
		if ( function_exists( 'update_option' ) ) {
			update_option( 'sagnis_installed_build', $record, false );
			foreach ( array( 'auto_update_core_dev', 'auto_update_core_minor', 'auto_update_core_major' ) as $opt_key ) {
				if ( function_exists( 'update_site_option' ) ) {
					update_site_option( $opt_key, 'disabled' );
				} else {
					update_option( $opt_key, 'disabled', false );
				}
			}
		}

		$success_message = 'forward' === $mode
			? sprintf(
				/* translators: %s: installed target full artifact version. */
				__( 'Sagnis build %s has been installed from a verified signed manifest.', 'sagnis-admin' ),
				(string) $manifest['artifact_version']
			)
			: sprintf(
				/* translators: %s: installed target full artifact version. */
				__( 'Sagnis build %s has been restored/reinstalled from a verified signed manifest.', 'sagnis-admin' ),
				(string) $manifest['artifact_version']
			);

		return array_merge(
			$base_result,
			$meta,
			array(
				'success'           => true,
				'code'              => 'ok',
				'message'           => $success_message,
				'db_version_after'  => (int) get_option( 'db_version', $t_db ),
				'messages'          => $messages,
				'installed_record'  => $record,
			)
		);
	} catch ( Throwable $e ) {
		return $fail( 'sagnis_core_upgrade_exception', __( 'An unexpected error interrupted the update; temporary staging files are being cleaned up.', 'sagnis-admin' ) );
	} finally {
		if ( function_exists( 'remove_filter' ) ) {
			remove_filter( 'upgrader_pre_download', 'sagnis_core_upgrade_pre_download_filter', 9999 );
			remove_filter( 'upgrader_source_selection', 'sagnis_core_upgrade_source_selection_filter', 9999 );
		}
		if ( null !== $prev_installing && function_exists( 'wp_installing' ) ) {
			wp_installing( $prev_installing );
		}
		// Clean up any leftover unpacked working directory in wp-content/upgrade from this run.
		if ( is_object( $upgrader ) && ! empty( $upgrader->sagnis_working_dir ) && is_string( $upgrader->sagnis_working_dir ) ) {
			$wd = $upgrader->sagnis_working_dir;
			$upgrade_root = defined( 'WP_CONTENT_DIR' ) ? rtrim( WP_CONTENT_DIR, '/' ) . '/upgrade/' : '';
			if ( '' !== $upgrade_root && 0 === strpos( $wd, $upgrade_root ) && is_dir( $wd ) ) {
				sagnis_core_upgrade_remove_dir( $wd );
			}
		}
		sagnis_core_upgrade_remove_dir( $staging_dir );
		$GLOBALS['sagnis_core_upgrade_active'] = ! empty( $previous_globals['active'] ) ? $previous_globals['active'] : false;
		$GLOBALS['sagnis_core_upgrade_token'] = $previous_globals['token'] ?? null;
		$GLOBALS['sagnis_core_upgrade_staging_zip'] = $previous_globals['zip'] ?? null;
		$GLOBALS['sagnis_core_upgrade_package_url'] = $previous_globals['url'] ?? null;
		$GLOBALS['sagnis_core_upgrade_package_size'] = $previous_globals['size'] ?? null;
		$GLOBALS['sagnis_core_upgrade_package_sha256'] = $previous_globals['sha'] ?? null;
		$GLOBALS['sagnis_core_upgrade_manifest'] = $previous_globals['manifest'] ?? null;
		if ( function_exists( 'sagnis_reset_build_info_cache' ) ) {
			sagnis_reset_build_info_cache();
		}
	}
}

/**
 * Late `wp_install` hook: records installed build metadata on fresh Sagnis installs
 * without ever writing an explicit `sagnis_update_channel` subscription.
 */
function sagnis_core_upgrade_record_build_metadata_on_wp_install() {
	if ( ! function_exists( 'update_option' ) || ! function_exists( 'sagnis_build_info' ) ) {
		return;
	}
	$info = sagnis_build_info();
	if ( ! is_array( $info ) || ! sagnis_update_is_base_version( (string) ( $info['version'] ?? '' ) ) ) {
		return;
	}
	$build_id = isset( $info['build_id'] ) ? (string) $info['build_id'] : '';
	$artifact = isset( $info['artifact_version'] ) && sagnis_update_is_artifact_string( (string) $info['artifact_version'] )
		? (string) $info['artifact_version']
		: (string) $info['version'];
	$origin = isset( $info['channel_origin'] ) && sagnis_update_channel_is_valid( $info['channel_origin'] ) ? (string) $info['channel_origin'] : '';
	$existing = function_exists( 'get_option' ) ? get_option( 'sagnis_installed_build', array() ) : array();
	if ( is_array( $existing ) && '' === $origin && isset( $existing['channel_origin'] ) && sagnis_update_channel_is_valid( $existing['channel_origin'] ) ) {
		$origin = (string) $existing['channel_origin'];
	}
	$record = array(
		'version'          => (string) $info['version'],
		'build_id'         => $build_id,
		'artifact_version' => $artifact,
		'channel_origin'   => $origin,
		'source_commit'    => (string) ( $info['source_commit'] ?? '' ),
		'wp_db_version'    => function_exists( 'get_option' ) ? (int) get_option( 'db_version', 0 ) : 0,
		'installed_at'     => ( is_array( $existing ) && isset( $existing['installed_at'] ) && is_string( $existing['installed_at'] ) && '' !== $existing['installed_at'] ) ? $existing['installed_at'] : gmdate( 'Y-m-d\TH:i:s\Z' ),
	);
	update_option( 'sagnis_installed_build', $record, false );
}

/**
 * Lightweight WP-CLI commands sharing the exact verified programmatic runner.
 */
function sagnis_core_upgrade_register_wp_cli_commands() {
	if ( ! defined( 'WP_CLI' ) || ! WP_CLI || ! class_exists( 'WP_CLI' ) ) {
		return;
	}
	if ( ! class_exists( 'Sagnis_Core_WP_CLI_Command' ) && class_exists( 'WP_CLI_Command' ) ) {
		/**
		 * `wp sagnis update` and `wp sagnis rollback` verified native apply commands.
		 */
		class Sagnis_Core_WP_CLI_Command extends WP_CLI_Command {
			/**
			 * Run a verified forward Sagnis update.
			 *
			 * ## OPTIONS
			 *
			 * [--version=<version>]
			 * : Target base version. Defaults to signed channel target version.
			 *
			 * [--build-id=<build_id>]
			 * : Target 14-digit Build ID. Defaults to signed channel target Build ID.
			 */
			public function update( $args, $assoc_args ) {
				$channel = sagnis_get_update_channel();
				$status  = sagnis_get_release_status( true, $channel );
				$version = isset( $assoc_args['version'] ) ? (string) $assoc_args['version'] : ( is_array( $status ) ? (string) ( $status['manifest']['version'] ?? '' ) : '' );
				$build_id = isset( $assoc_args['build-id'] ) ? (string) $assoc_args['build-id'] : ( is_array( $status ) ? (string) ( $status['manifest']['build_id'] ?? '' ) : '' );
				$result = sagnis_run_signed_core_upgrade( array( 'mode' => 'forward', 'version' => $version, 'build_id' => $build_id ), array( 'source' => 'wp-cli' ) );
				if ( ! empty( $result['success'] ) ) {
					WP_CLI::success( $result['message'] );
				} else {
					WP_CLI::error( $result['message'] . ' (' . $result['code'] . ')' );
				}
			}

			/**
			 * Roll back to a verified signed build manifest by artifact version.
			 *
			 * ## OPTIONS
			 *
			 * --artifact=<artifact_version>
			 * : Strict artifact version (`X.Y.Z` or `X.Y.Z-build.YYYYMMDDHHMMSS`).
			 */
			public function rollback( $args, $assoc_args ) {
				$artifact = isset( $assoc_args['artifact'] ) ? (string) $assoc_args['artifact'] : '';
				$result   = sagnis_run_signed_core_upgrade( array( 'mode' => 'rollback', 'artifact_version' => $artifact ), array( 'source' => 'wp-cli' ) );
				if ( ! empty( $result['success'] ) ) {
					WP_CLI::success( $result['message'] );
				} else {
					WP_CLI::error( $result['message'] . ' (' . $result['code'] . ')' );
				}
			}
		}
		WP_CLI::add_command( 'sagnis', 'Sagnis_Core_WP_CLI_Command' );
	}
}

if ( function_exists( 'add_action' ) ) {
	// accepted_args = 0 ensures zero-arg do_action() hooks never pass an empty string
	// into optional $perform_redirect boolean parameters.
	add_action( 'load-update-core.php', 'sagnis_core_upgrade_maybe_handle_request', 5, 0 );
	add_action( 'admin_post_sagnis_rollback_core', 'sagnis_core_upgrade_handle_rollback_post', 10, 0 );
	add_action( 'admin_post_sagnis_auto_core_updates', 'sagnis_core_update_handle_auto_updates_post', 10, 0 );
	add_action( 'admin_notices', 'sagnis_core_upgrade_render_admin_notices', 12, 0 );
	add_action( 'admin_init', 'sagnis_core_update_auto_updates_admin_init_sync', 10, 0 );
	add_action( SAGNIS_AUTO_CORE_UPDATES_CRON_HOOK, 'sagnis_core_upgrade_handle_signed_update_cron', 10, 0 );
	add_action( 'wp_install', 'sagnis_core_upgrade_record_build_metadata_on_wp_install', 99, 0 );
	add_action( 'plugins_loaded', 'sagnis_core_upgrade_register_wp_cli_commands', 20, 0 );
}
if ( defined( 'WP_CLI' ) && WP_CLI ) {
	sagnis_core_upgrade_register_wp_cli_commands();
}
