<?php
/**
 * Offline release_manifest verifier library (#96 / 6E).
 *
 * Pure callable helper used by the user-facing `verify-manifest.php` wrapper and
 * by unit tests. Never bootstraps WordPress, never performs network requests, and
 * never accepts trusted-key overrides from CLI flags or environment variables.
 *
 * @package Sagnis
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', rtrim( dirname( __DIR__, 2 ) . '/src', '/\\' ) . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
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
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ) { return $value instanceof WP_Error; }
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['sagnis_verify_cli_filters'][ $tag ][] = array( $callback, (int) $priority, (int) $accepted_args );
		return true;
	}
}

if ( ! function_exists( 'remove_filter' ) ) {
	function remove_filter( $tag, $callback, $priority = 10 ) {
		if ( empty( $GLOBALS['sagnis_verify_cli_filters'][ $tag ] ) || ! is_array( $GLOBALS['sagnis_verify_cli_filters'][ $tag ] ) ) {
			return false;
		}
		$removed = false;
		foreach ( $GLOBALS['sagnis_verify_cli_filters'][ $tag ] as $i => $entry ) {
			if ( $entry[0] === $callback && (int) $entry[1] === (int) $priority ) {
				unset( $GLOBALS['sagnis_verify_cli_filters'][ $tag ][ $i ] );
				$removed = true;
			}
		}
		if ( $removed ) {
			$GLOBALS['sagnis_verify_cli_filters'][ $tag ] = array_values( $GLOBALS['sagnis_verify_cli_filters'][ $tag ] );
		}
		return $removed;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value, ...$extra ) {
		$hooks = isset( $GLOBALS['sagnis_verify_cli_filters'][ $tag ] ) && is_array( $GLOBALS['sagnis_verify_cli_filters'][ $tag ] )
			? $GLOBALS['sagnis_verify_cli_filters'][ $tag ]
			: array();
		if ( array() === $hooks ) {
			return $value; // Pure pass-through when no callbacks registered.
		}
		usort( $hooks, static function ( $a, $b ) { return $a[1] <=> $b[1]; } );
		foreach ( $hooks as $hook ) {
			$args  = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $hook[2] - 1 ) ) );
			$value = call_user_func_array( $hook[0], $args );
		}
		return $value;
	}
}

require_once ABSPATH . 'wp-includes/sagnis/update-verify.php';

/**
 * Ensures Sodium verification functions exist (native extension or bundled sodium_compat).
 */
function sagnis_verify_cli_bootstrap_sodium() {
	if ( function_exists( 'sodium_crypto_sign_verify_detached' ) && function_exists( 'sodium_base642bin' ) ) {
		return true;
	}
	$autoload = rtrim( (string) ABSPATH, '/\\' ) . '/wp-includes/sodium_compat/autoload.php';
	if ( is_readable( $autoload ) ) {
		require_once $autoload;
	}
	return sagnis_update_sodium_available( false );
}

/**
 * Pure offline verification runner. Returns result array without printing or exiting.
 *
 * @param string[]               $args                  CLI arguments after script name.
 * @param array<string,string>|null $trusted_keys_override Test-only key map injected by unit tests in-process.
 *                                                       Never exposed by the CLI wrapper.
 * @return array{ok:bool,exit_code:int,message:string,payload:array|null}
 */
function sagnis_verify_manifest_cli_main( $args, $trusted_keys_override = null ) {
	$fail = static function ( $reason ) {
		return array( 'ok' => false, 'exit_code' => 1, 'message' => 'FAIL: ' . $reason, 'payload' => null );
	};

	if ( ! is_array( $args ) ) {
		return $fail( 'Arguments must be an array of CLI strings.' );
	}

	$manifest_file = null;
	$expect_version = null;
	$expect_build   = null;
	$check_zip      = null;

	$count = count( $args );
	for ( $i = 0; $i < $count; $i++ ) {
		$arg = $args[ $i ];
		if ( ! is_string( $arg ) || '' === $arg ) {
			return $fail( 'Arguments must be non-empty strings.' );
		}
		if ( '--help' === $arg || '-h' === $arg ) {
			return array(
				'ok'         => true,
				'exit_code'  => 0,
				'message'    => 'Usage: php tools/release/verify-manifest.php <manifest.json> [--expect-version=X.Y.Z] [--expect-build=YYYYMMDDHHMMSS] [--check-zip=sagnis-<artifact_version>.zip]',
				'payload'    => null,
			);
		}
		if ( 0 === strpos( $arg, '--' ) ) {
			$eq  = strpos( $arg, '=' );
			$opt = false !== $eq ? substr( $arg, 2, $eq - 2 ) : substr( $arg, 2 );
			$val = false !== $eq ? substr( $arg, $eq + 1 ) : null;
			if ( ! in_array( $opt, array( 'expect-version', 'expect-build', 'check-zip' ), true ) ) {
				return $fail( 'Unknown option "--' . $opt . '". Only --expect-version, --expect-build, and --check-zip are supported; pinned trusted keys cannot be overridden.' );
			}
			if ( null === $val ) {
				$next = $i + 1 < $count ? $args[ $i + 1 ] : null;
				if ( ! is_string( $next ) || '' === $next || 0 === strpos( $next, '-' ) ) {
					return $fail( 'Option "--' . $opt . '" requires a value (use --' . $opt . '=<value>).' );
				}
				$val = $next;
				++$i;
			}
			if ( '' === $val ) {
				return $fail( 'Option "--' . $opt . '" must not have an empty value.' );
			}
			if ( 'expect-version' === $opt ) {
				$expect_version = $val;
			} elseif ( 'expect-build' === $opt ) {
				$expect_build = $val;
			} else {
				$check_zip = $val;
			}
		} elseif ( 0 === strpos( $arg, '-' ) && '-' !== $arg ) {
			return $fail( 'Unknown option "' . $arg . '".' );
		} else {
			if ( null !== $manifest_file ) {
				return $fail( 'Unexpected extra positional argument "' . $arg . '"; pass exactly one manifest.json path.' );
			}
			$manifest_file = $arg;
		}
	}

	if ( null === $manifest_file || '' === $manifest_file ) {
		return $fail( 'Missing required <manifest.json> argument. Usage: php tools/release/verify-manifest.php <manifest.json> [--expect-version=X.Y.Z] [--expect-build=BUILD_ID] [--check-zip=package.zip]' );
	}
	if ( is_link( $manifest_file ) && ! is_file( $manifest_file ) ) {
		return $fail( 'Manifest path is a broken symlink or non-existent file: ' . $manifest_file );
	}
	if ( ! is_file( $manifest_file ) || ! is_readable( $manifest_file ) ) {
		return $fail( 'Manifest file does not exist or is not readable: ' . $manifest_file );
	}
	if ( ! sagnis_verify_cli_bootstrap_sodium() || ! sagnis_update_sodium_available( true ) ) {
		return $fail( 'Ed25519 verification is unavailable: neither native PHP sodium extension nor WordPress bundled sodium_compat is usable.' );
	}

	$raw = file_get_contents( $manifest_file );
	if ( false === $raw ) {
		return $fail( 'Could not read manifest file: ' . $manifest_file );
	}
	if ( '' === $raw ) {
		return $fail( 'Manifest file is empty.' );
	}

	$filter_cb = null;
	if ( null !== $trusted_keys_override ) {
		if ( ! is_array( $trusted_keys_override ) || array() === $trusted_keys_override ) {
			return $fail( 'Injected trusted key map must be a non-empty array (in-process test seam only).' );
		}
		$filter_cb = static function ( $default ) use ( $trusted_keys_override ) {
			return array_merge( is_array( $default ) ? $default : array(), $trusted_keys_override );
		};
		add_filter( 'sagnis.update_trusted_keys', $filter_cb, 10, 1 );
	}

	try {
		$verified = sagnis_update_verify_release_manifest( $raw );
	} finally {
		if ( null !== $filter_cb && function_exists( 'remove_filter' ) ) {
			remove_filter( 'sagnis.update_trusted_keys', $filter_cb, 10 );
		}
	}

	if ( is_wp_error( $verified ) ) {
		return $fail( 'Signature or schema verification failed [' . $verified->get_error_code() . ']: ' . $verified->get_error_message() );
	}
	if ( ! is_array( $verified ) || ( $verified['type'] ?? '' ) !== 'release_manifest' ) {
		return $fail( 'Verified payload is not a release_manifest envelope payload.' );
	}

	if ( null !== $expect_version ) {
		if ( ! sagnis_update_is_base_version( $expect_version ) ) {
			return $fail( '--expect-version must be strict base SemVer X.Y.Z (got "' . $expect_version . '").' );
		}
		if ( (string) $verified['version'] !== $expect_version ) {
			return $fail( 'Base version mismatch: manifest version is ' . $verified['version'] . ', expected ' . $expect_version . '.' );
		}
	}

	if ( null !== $expect_build ) {
		if ( ! preg_match( '/^\d{14}$/D', $expect_build ) ) {
			return $fail( '--expect-build must be a 14-digit UTC Build ID (got "' . $expect_build . '").' );
		}
		if ( (string) $verified['build_id'] !== $expect_build ) {
			return $fail( 'Build ID mismatch: manifest build_id is ' . $verified['build_id'] . ', expected ' . $expect_build . '.' );
		}
	}

	if ( null !== $check_zip ) {
		if ( ! is_file( $check_zip ) || ! is_readable( $check_zip ) ) {
			return $fail( '--check-zip file does not exist or is not readable: ' . $check_zip );
		}
		clearstatcache( true, $check_zip );
		$actual_size   = (int) filesize( $check_zip );
		$expected_size = (int) $verified['size'];
		if ( $actual_size !== $expected_size ) {
			return $fail( 'ZIP size mismatch for ' . basename( $check_zip ) . ': file is ' . $actual_size . ' bytes, manifest expects ' . $expected_size . ' bytes.' );
		}
		$actual_sha = strtolower( (string) hash_file( 'sha256', $check_zip ) );
		$expect_sha = strtolower( (string) $verified['sha256'] );
		if ( ! hash_equals( $expect_sha, $actual_sha ) ) {
			return $fail( 'ZIP SHA-256 hash mismatch for ' . basename( $check_zip ) . ': computed sha256 does not match signed manifest sha256.' );
		}
	}

	$detail = array(
		'OK release_manifest',
		'artifact_version=' . $verified['artifact_version'],
		'version=' . $verified['version'],
		'build_id=' . $verified['build_id'],
	);
	if ( null !== $check_zip ) {
		$detail[] = 'zip_verified=' . basename( $check_zip );
	}
	$detail[] = 'sodium=' . sagnis_update_sodium_backend();

	return array(
		'ok'        => true,
		'exit_code' => 0,
		'message'   => implode( ' ', $detail ),
		'payload'   => $verified,
	);
}
