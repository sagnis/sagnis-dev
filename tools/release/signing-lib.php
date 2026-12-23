<?php
/**
 * Shared helpers for Sagnis release manifest and channel pointer signing tools (#93).
 *
 * CLI-only support library. Never reads private keys from argv or environment values,
 * never prints key material, and always verifies envelopes with pinned public keys
 * (overridable only via the sagnis.update_trusted_keys filter for tests).
 *
 * @package Sagnis
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

if ( ! defined( 'SAGNIS_RELEASE_METADATA_TAG' ) ) {
	define( 'SAGNIS_RELEASE_METADATA_TAG', 'update-metadata' );
}
if ( ! defined( 'SAGNIS_RELEASE_POINTER_TTL' ) ) {
	define( 'SAGNIS_RELEASE_POINTER_TTL', 14 * 24 * 60 * 60 );
}
if ( ! defined( 'SAGNIS_RELEASE_DEFAULT_KEY_ID' ) ) {
	define( 'SAGNIS_RELEASE_DEFAULT_KEY_ID', 'sagnis-primary-2026' );
}

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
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
		$GLOBALS['sagnis_release_cli_filters'][ $tag ][] = array( $callback, (int) $priority, (int) $accepted_args );
		return true;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value, ...$extra ) {
		$hooks = $GLOBALS['sagnis_release_cli_filters'][ $tag ] ?? array();
		usort( $hooks, static fn( $a, $b ) => $a[1] <=> $b[1] );
		foreach ( $hooks as $hook ) {
			$args  = array_merge( array( $value ), array_slice( $extra, 0, max( 0, $hook[2] - 1 ) ) );
			$value = call_user_func_array( $hook[0], $args );
		}
		return $value;
	}
}

require_once ABSPATH . 'wp-includes/sagnis/update-verify.php';

/**
 * Registers an additional trusted public-key map via the sagnis.update_trusted_keys filter.
 * Used by unit tests with throwaway keypairs; never replaces pinned keys unless same key_id.
 */
function sagnis_release_register_trusted_keys( array $map ) {
	foreach ( $map as $kid => $pub ) {
		if ( ! is_string( $kid ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/D', $kid ) || ! is_string( $pub ) || '' === $pub ) {
			throw new InvalidArgumentException( 'Invalid trusted key map entry.' );
		}
	}
	add_filter( 'sagnis.update_trusted_keys', static function ( $default ) use ( $map ) {
		return array_merge( is_array( $default ) ? $default : array(), $map );
	} );
}

/**
 * Applies --trusted-keys CLI value (inline JSON object or path to JSON file).
 */
function sagnis_release_apply_trusted_keys_option( $raw_option ) {
	if ( null === $raw_option || '' === $raw_option ) {
		return;
	}
	if ( ! is_string( $raw_option ) ) {
		throw new InvalidArgumentException( '--trusted-keys must be a JSON string or file path.' );
	}
	$json = $raw_option;
	if ( is_file( $raw_option ) ) {
		$json = (string) file_get_contents( $raw_option );
	}
	$map = json_decode( $json, true );
	if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $map ) || sagnis_update_is_list( $map ) || array() === $map ) {
		throw new InvalidArgumentException( '--trusted-keys must decode to a non-empty JSON object mapping key IDs to base64 public keys.' );
	}
	sagnis_release_register_trusted_keys( $map );
}

/**
 * Reads a 64-byte Sodium Ed25519 secret key from a 0600 non-symlink file.
 * Key bytes are never logged or included in error messages.
 */
function sagnis_release_read_secret_key( $key_file ) {
	if ( ! is_string( $key_file ) || '' === $key_file || is_link( $key_file ) || ! is_file( $key_file ) || ! is_readable( $key_file ) ) {
		throw new InvalidArgumentException( 'Private key path must be a readable regular non-symlink file.' );
	}
	if ( ( fileperms( $key_file ) & 0777 ) !== 0600 ) {
		throw new InvalidArgumentException( 'Private key file must have exactly 0600 permissions.' );
	}
	$text = file_get_contents( $key_file );
	$b64  = is_string( $text ) ? trim( $text ) : '';
	if ( '' === $b64 || ! preg_match( '/^[A-Za-z0-9+\/]+={0,2}$/D', $b64 ) ) {
		throw new InvalidArgumentException( 'Private key file is not canonical base64.' );
	}
	$secret = base64_decode( $b64, true );
	if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) || base64_encode( $secret ) !== $b64 ) {
		throw new InvalidArgumentException( 'Private key must be a 64-byte Sodium Ed25519 secret key in base64.' );
	}
	return $secret;
}

function sagnis_release_key_id_valid( $key_id ) {
	return is_string( $key_id ) && 1 === preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/D', $key_id );
}

/**
 * Signs a payload into a deterministic canonical JSON envelope (plus trailing newline).
 */
function sagnis_release_sign_envelope( array $payload, $secret, $key_id = SAGNIS_RELEASE_DEFAULT_KEY_ID ) {
	if ( ! is_string( $secret ) || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
		throw new InvalidArgumentException( 'Invalid secret key length for signing.' );
	}
	if ( ! sagnis_release_key_id_valid( $key_id ) ) {
		throw new InvalidArgumentException( 'Invalid key_id for envelope.' );
	}
	$signature = sodium_crypto_sign_detached( sagnis_update_canonical_json( $payload ), $secret );
	$envelope  = array(
		'schema_version' => 1,
		'key_id'         => $key_id,
		'payload'        => $payload,
		'signature'      => base64_encode( $signature ),
	);
	return sagnis_update_canonical_json( $envelope ) . "\n";
}

/**
 * Verifies a signed envelope with pinned/filtered public keys and strict #92 schema.
 *
 * Safe rollover policy for channel pointers: when allow_expired is true, only the
 * wall-clock expiry check is relaxed by evaluating schema at expires_at. Signature,
 * key_id, timestamps format, expires_at > issued_at, sequence, channel/stage, and
 * yank/policy schema are ALL still enforced. Never weakens runtime verifier defaults.
 */
function sagnis_release_verify_envelope( $input, $expected_type, array $opts = array() ) {
	$allow_expired = ! empty( $opts['allow_expired'] );
	$now_ts        = isset( $opts['now_ts'] ) ? (int) $opts['now_ts'] : time();
	$effective_now = $now_ts;
	if ( $allow_expired && 'channel_pointer' === $expected_type ) {
		$decoded   = is_string( $input ) ? json_decode( $input, true ) : ( is_array( $input ) ? $input : null );
		$expires_ts = is_array( $decoded ) ? sagnis_update_parse_utc_iso( $decoded['payload']['expires_at'] ?? null ) : null;
		if ( null !== $expires_ts && $now_ts > $expires_ts ) {
			$effective_now = $expires_ts;
		}
	}
	return sagnis_update_verify_manifest( $input, $expected_type, $effective_now );
}

/**
 * Throws RuntimeException if $result is WP_Error; returns verified payload otherwise.
 */
function sagnis_release_require_valid( $result ) {
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( 'Envelope verification failed [' . $result->get_error_code() . ']: ' . $result->get_error_message() );
	}
	if ( ! is_array( $result ) ) {
		throw new RuntimeException( 'Envelope verification returned unexpected result.' );
	}
	return $result;
}

function sagnis_release_write_file( $path, $bytes ) {
	$dir = dirname( $path );
	if ( ! is_dir( $dir ) && ! mkdir( $dir, 0700, true ) && ! is_dir( $dir ) ) {
		throw new RuntimeException( 'Unable to create output directory.' );
	}
	if ( false === file_put_contents( $path, $bytes, LOCK_EX ) ) {
		throw new RuntimeException( 'Unable to write output file: ' . basename( $path ) );
	}
	return $path;
}

function sagnis_release_make_temp_dir( $prefix = 'sagnis-rel-' ) {
	$dir = sys_get_temp_dir() . '/' . $prefix . bin2hex( random_bytes( 6 ) );
	if ( ! mkdir( $dir, 0700, true ) ) {
		throw new RuntimeException( 'Unable to create private temporary directory.' );
	}
	return $dir;
}

function sagnis_release_remove_tree( $dir ) {
	if ( ! is_dir( $dir ) ) {
		return;
	}
	$it = new RecursiveIteratorIterator(
		new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
		RecursiveIteratorIterator::CHILD_FIRST
	);
	foreach ( $it as $entry ) {
		if ( $entry->isLink() || $entry->isFile() ) {
			@unlink( $entry->getPathname() );
		} else {
			@rmdir( $entry->getPathname() );
		}
	}
	@rmdir( $dir );
}

/**
 * Runs a binary with argv array (no shell) and returns stdout/stderr/exit code.
 * Used for gh and unzip so arguments are never shell-interpolated.
 */
function sagnis_release_exec_argv( array $argv, $timeout = 120 ) {
	$descriptors = array(
		0 => array( 'file', '/dev/null', 'r' ),
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	);
	$proc = proc_open( $argv, $descriptors, $pipes );
	if ( ! is_resource( $proc ) ) {
		throw new RuntimeException( 'Unable to start process: ' . (string) ( $argv[0] ?? '' ) );
	}
	stream_set_blocking( $pipes[1], false );
	stream_set_blocking( $pipes[2], false );
	$stdout   = '';
	$stderr   = '';
	$start    = microtime( true );
	$timedout = false;
	while ( true ) {
		$stdout .= (string) stream_get_contents( $pipes[1] );
		$stderr .= (string) stream_get_contents( $pipes[2] );
		$status  = proc_get_status( $proc );
		if ( ! $status['running'] ) {
			$stdout .= (string) stream_get_contents( $pipes[1] );
			$stderr .= (string) stream_get_contents( $pipes[2] );
			$code    = $status['exitcode'];
			break;
		}
		if ( microtime( true ) - $start > $timeout ) {
			proc_terminate( $proc );
			$timedout = true;
			$code     = 124;
			break;
		}
		usleep( 20000 );
	}
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$close_code = proc_close( $proc );
	if ( ! $timedout && -1 !== $close_code && ( null === $code || 0 === $code || -1 === $code ) ) {
		$code = $close_code;
	}
	return array(
		'code'    => (int) $code,
		'stdout'  => $stdout,
		'stderr'  => $stderr,
	);
}

/**
 * Unauthenticated HTTPS GET via curl binary (no tokens sent, HTTPS only).
 * Returns array(status, body). 404 is reported as status 404 (not an exception).
 */
function sagnis_release_http_get( $url ) {
	if ( ! is_string( $url ) || ! str_starts_with( $url, 'https://' ) || false !== strpos( $url, '@' ) ) {
		return array( 'status' => 0, 'body' => '', 'error' => 'Refused non-HTTPS URL.' );
	}
	$tmp = tempnam( sys_get_temp_dir(), 'sagnis-http-get-' );
	if ( false === $tmp ) {
		throw new RuntimeException( 'Unable to allocate temp file for HTTP GET.' );
	}
	try {
		$res = sagnis_release_exec_argv(
			array( 'curl', '--silent', '--show-error', '--location', '--max-time', '30', '--proto', '=https', '--proto-redir', '=https', '-o', $tmp, '-w', '%{http_code}', $url ),
			45
		);
		$status = (int) trim( $res['stdout'] );
		$body   = 200 === $status ? (string) file_get_contents( $tmp ) : '';
		return array( 'status' => $status, 'body' => $body, 'error' => $res['stderr'] );
	} finally {
		@unlink( $tmp );
	}
}

/**
 * Unauthenticated HTTPS download straight to a destination file (safe for large ZIPs).
 */
function sagnis_release_http_download( $url, $dest_file ) {
	if ( ! is_string( $url ) || ! str_starts_with( $url, 'https://' ) || false !== strpos( $url, '@' ) ) {
		return array( 'status' => 0, 'error' => 'Refused non-HTTPS URL.' );
	}
	$res = sagnis_release_exec_argv(
		array( 'curl', '--silent', '--show-error', '--location', '--max-time', '600', '--proto', '=https', '--proto-redir', '=https', '-o', $dest_file, '-w', '%{http_code}', $url ),
		620
	);
	return array( 'status' => (int) trim( $res['stdout'] ), 'error' => $res['stderr'] );
}

/**
 * Loads and verifies prior signed channel pointers from files or HTTPS URLs.
 * Never trusts unsigned JSON or unverified sequences/yanks:
 * - HTTP 404 = absent (fine for a channel never published before).
 * - HTTP 200 with invalid signature/schema = hard failure (never ignored).
 * - Transport/other HTTP errors fail closed when nothing verified is available.
 */
function sagnis_release_collect_prior_pointers( array $sources, array $opts = array() ) {
	$allow_expired = array_key_exists( 'allow_expired', $opts ) ? (bool) $opts['allow_expired'] : true;
	$fetcher       = $opts['fetcher'] ?? 'sagnis_release_http_get';
	$now_ts        = isset( $opts['now_ts'] ) ? (int) $opts['now_ts'] : time();

	$pointers      = array();
	$raws          = array();
	$errors        = array();
	$clean_absent  = 0;

	foreach ( $sources as $source ) {
		if ( ! is_string( $source ) || '' === $source ) {
			continue;
		}
		if ( str_starts_with( $source, 'https://' ) || str_starts_with( $source, 'http://' ) ) {
			$resp = $fetcher( $source );
			$status = (int) ( $resp['status'] ?? 0 );
			if ( 404 === $status ) {
				++$clean_absent;
				continue;
			}
			if ( 200 !== $status ) {
				$errors[] = 'HTTP ' . $status . ' fetching prior pointer source';
				continue;
			}
			$body = (string) ( $resp['body'] ?? '' );
		} else {
			if ( ! is_file( $source ) || ! is_readable( $source ) ) {
				$errors[] = 'Unreadable local prior pointer file: ' . basename( $source );
				continue;
			}
			$body = (string) file_get_contents( $source );
		}
		$verified = sagnis_release_verify_envelope( $body, 'channel_pointer', array( 'allow_expired' => $allow_expired, 'now_ts' => $now_ts ) );
		// Present pointer with bad signature/schema must abort, never fall back to unsigned/zero policy.
		$pointers[] = sagnis_release_require_valid( $verified );
		$raws[]     = $body;
	}

	if ( array() === $pointers && ! empty( $errors ) && $clean_absent === 0 && empty( $opts['allow_all_unreachable'] ) ) {
		throw new RuntimeException( 'Unable to fetch any prior signed pointer and none returned clean 404: ' . implode( '; ', $errors ) );
	}

	return array( 'pointers' => $pointers, 'raws' => $raws, 'errors' => $errors );
}

/**
 * Loads an optional prior signed release manifest (local file or HTTPS URL) for change classification.
 */
function sagnis_release_load_prior_manifest( $source, $fetcher = 'sagnis_release_http_get' ) {
	if ( ! is_string( $source ) || '' === $source ) {
		return null;
	}
	if ( str_starts_with( $source, 'https://' ) || str_starts_with( $source, 'http://' ) ) {
		$resp = $fetcher( $source );
		if ( 404 === (int) ( $resp['status'] ?? 0 ) ) {
			return null;
		}
		if ( 200 !== (int) ( $resp['status'] ?? 0 ) ) {
			throw new RuntimeException( 'Unable to fetch prior build manifest (HTTP ' . (int) $resp['status'] . ').' );
		}
		$raw = (string) $resp['body'];
	} else {
		if ( ! is_file( $source ) || ! is_readable( $source ) ) {
			throw new RuntimeException( 'Prior manifest file is not readable: ' . basename( $source ) );
		}
		$raw = (string) file_get_contents( $source );
	}
	return sagnis_release_require_valid( sagnis_release_verify_envelope( $raw, 'release_manifest' ) );
}

function sagnis_release_extract_zip_entry( $zip_path, $entry_name ) {
	$res = sagnis_release_exec_argv( array( 'unzip', '-p', $zip_path, $entry_name ), 120 );
	if ( 0 !== $res['code'] || '' === $res['stdout'] ) {
		throw new RuntimeException( 'Missing or unreadable entry in ZIP: ' . $entry_name );
	}
	return $res['stdout'];
}

/**
 * Reads authentic build metadata and WordPress version facts from the built ZIP.
 */
function sagnis_release_read_zip_metadata( $zip_path ) {
	if ( ! is_string( $zip_path ) || ! is_file( $zip_path ) || ! is_readable( $zip_path ) ) {
		throw new InvalidArgumentException( 'ZIP archive is not readable.' );
	}
	$test = sagnis_release_exec_argv( array( 'unzip', '-tq', $zip_path ), 120 );
	if ( 0 !== $test['code'] ) {
		throw new RuntimeException( 'ZIP integrity check (unzip -tq) failed.' );
	}
	$build_info_src = sagnis_release_extract_zip_entry( $zip_path, 'wordpress/wp-includes/sagnis/build-info.php' );
	$version_src    = sagnis_release_extract_zip_entry( $zip_path, 'wordpress/wp-includes/version.php' );

	$tmp_dir = sagnis_release_make_temp_dir( 'sagnis-zipmeta-' );
	try {
		$bi_path  = $tmp_dir . '/build-info.php';
		$ver_path = $tmp_dir . '/version.php';
		file_put_contents( $bi_path, $build_info_src );
		file_put_contents( $ver_path, $version_src );
		$build_info = ( static function ( $f ) { $d = include $f; return $d; } )( $bi_path );
		$ver_vars   = ( static function ( $f ) {
			$wp_version           = null;
			$wp_db_version        = null;
			$required_php_version = null;
			include $f;
			return array( 'wp_version' => $wp_version, 'wp_db_version' => $wp_db_version, 'required_php_version' => $required_php_version );
		} )( $ver_path );
	} finally {
		sagnis_release_remove_tree( $tmp_dir );
	}

	if ( ! is_array( $build_info ) || array() === $build_info || sagnis_update_is_list( $build_info ) ) {
		throw new RuntimeException( 'build-info.php in ZIP did not return an array.' );
	}
	$wp_db_version = is_numeric( $ver_vars['wp_db_version'] ) ? (int) $ver_vars['wp_db_version'] : 0;
	if ( $wp_db_version <= 0 && preg_match( '/\$wp_db_version\s*=\s*(\d+)\s*;/', $version_src, $m ) ) {
		$wp_db_version = (int) $m[1];
	}
	$requires_php = is_string( $ver_vars['required_php_version'] ) && '' !== $ver_vars['required_php_version']
		? $ver_vars['required_php_version']
		: ( preg_match( '/\$required_php_version\s*=\s*\'([^\']+)\'/', $version_src, $m ) ? $m[1] : '7.4' );
	$wp_compat_file = is_string( $ver_vars['wp_version'] ) && '' !== $ver_vars['wp_version']
		? (string) preg_replace( '/-src$/', '', $ver_vars['wp_version'] )
		: '';

	return array(
		'build_info'   => $build_info,
		'wp_compat_file' => $wp_compat_file,
		'wp_db_version' => $wp_db_version,
		'requires_php'  => $requires_php,
	);
}

function sagnis_release_bump_rank( $bump ) {
	$ranks = array( 'none' => 0, 'patch' => 1, 'minor' => 2, 'major' => 3 );
	return $ranks[ $bump ] ?? 0;
}

function sagnis_release_max_bump( $a, $b ) {
	return sagnis_release_bump_rank( $a ) >= sagnis_release_bump_rank( $b ) ? $a : $b;
}

function sagnis_release_is_bump( $v ) {
	return is_string( $v ) && in_array( $v, array( 'none', 'patch', 'minor', 'major' ), true );
}

/**
 * Numeric version delta classification (major/minor/patch), conservative minor fallback.
 */
function sagnis_release_numeric_bump( $old_ver, $new_ver, $fallback = 'minor' ) {
	$parts = static function ( $v ) {
		$clean = preg_replace( '/[^0-9.].*$/', '', (string) $v );
		$bits  = array_map( 'intval', array_filter( explode( '.', $clean ), 'strlen' ) );
		return array( (int) ( $bits[0] ?? 0 ), (int) ( $bits[1] ?? 0 ), (int) ( $bits[2] ?? 0 ) );
	};
	list( $oa, $ob, $oc ) = $parts( $old_ver );
	list( $na, $nb, $nc ) = $parts( $new_ver );
	if ( $na !== $oa ) { return 'major'; }
	if ( $nb !== $ob ) { return 'minor'; }
	if ( $nc !== $oc ) { return 'patch'; }
	return $fallback;
}

/**
 * Conservative change classification for release_manifest payloads.
 * Never labels an upstream WordPress minor/major transition as patch.
 */
function sagnis_release_classify_change( array $current, $prior_manifest = null, array $overrides = array() ) {
	$base_change = array( 'sagnis' => 'patch', 'wordpress' => 'patch', 'gutenberg' => 'patch' );
	if ( is_array( $prior_manifest ) && ! empty( $prior_manifest['version'] ) ) {
		$sagnis_bump = sagnis_release_numeric_bump( $prior_manifest['version'], $current['version'], 'patch' );
		if ( ! version_compare( (string) $current['version'], (string) $prior_manifest['version'], '>' ) ) {
			$sagnis_bump = 'patch'; // Same base version with a new immutable build.
		}
		$wp_bump = 'none';
		if ( (string) ( $prior_manifest['wp_source_tag'] ?? '' ) !== (string) $current['wp_source_tag'] ) {
			$wp_bump = sagnis_release_numeric_bump( (string) ( $prior_manifest['wp_source_tag'] ?? '' ), (string) $current['wp_source_tag'], 'minor' );
		} elseif ( (string) ( $prior_manifest['wp_compat'] ?? '' ) !== (string) $current['wp_compat'] ) {
			$wp_bump = sagnis_release_numeric_bump( (string) $prior_manifest['wp_compat'], (string) $current['wp_compat'], 'minor' );
		}
		$gb_bump = 'none';
		if ( (string) ( $prior_manifest['gutenberg_commit'] ?? '' ) !== (string) $current['gutenberg_commit'] || (string) ( $prior_manifest['gutenberg_digest'] ?? '' ) !== (string) $current['gutenberg_digest'] ) {
			$gb_bump = in_array( $wp_bump, array( 'minor', 'major' ), true ) ? $wp_bump : 'minor';
		}
		$base_change = array( 'sagnis' => $sagnis_bump, 'wordpress' => $wp_bump, 'gutenberg' => $gb_bump );
	}

	$change = $base_change;
	foreach ( array( 'sagnis', 'wordpress', 'gutenberg' ) as $part ) {
		if ( isset( $overrides[ $part ] ) && '' !== $overrides[ $part ] ) {
			if ( ! sagnis_release_is_bump( $overrides[ $part ] ) ) {
				throw new InvalidArgumentException( 'Invalid change bump override for ' . $part . '.' );
			}
			if ( 'sagnis' === $part ) {
				$change[ $part ] = $overrides[ $part ];
			} else {
				// Never allow an override to under-label detected upstream changes.
				$change[ $part ] = sagnis_release_max_bump( $base_change[ $part ], $overrides[ $part ] );
			}
		}
	}
	return $change;
}

/**
 * Optional explicit change directives in release notes (never loose keyword guesses).
 * Recognizes lines like "WordPress change: minor" or "- Sagnis change: patch".
 */
function sagnis_release_apply_notes_change( array $change, $notes_text ) {
	if ( ! is_string( $notes_text ) || '' === $notes_text ) {
		return $change;
	}
	$map = array( 'sagnis' => 'sagnis', 'wordpress' => 'wordpress', 'gutenberg' => 'gutenberg' );
	if ( preg_match_all( '/^\s*(?:[-*]\s*)?(sagnis|wordpress|gutenberg)\s+change(?:\s+classification)?\s*:\s*(none|patch|minor|major)\s*$/mi', $notes_text, $matches, PREG_SET_ORDER ) ) {
		foreach ( $matches as $m ) {
			$part = $map[ strtolower( $m[1] ) ];
			$val  = strtolower( $m[2] );
			if ( 'sagnis' === $part ) {
				$change[ $part ] = $val;
			} else {
				$change[ $part ] = sagnis_release_max_bump( $change[ $part ], $val );
			}
		}
	}
	return $change;
}

/**
 * Builds a #92 release_manifest payload (no expires_at).
 */
function sagnis_release_build_manifest_payload( array $facts, array $change, $sequence = null, $now_ts = null ) {
	$now_ts    = null === $now_ts ? time() : (int) $now_ts;
	$sequence  = null === $sequence ? $now_ts : (int) $sequence;
	$digest    = (string) ( $facts['gutenberg_digest'] ?? '' );
	if ( ! str_starts_with( $digest, 'sha256:' ) ) {
		$digest = 'sha256:' . ltrim( $digest, ':' );
	}
	$wp_source_tag = (string) preg_replace( '/^v/', '', (string) ( $facts['wp_source_tag'] ?? '' ) );
	$payload = array(
		'type'             => 'release_manifest',
		'version'          => (string) $facts['version'],
		'artifact_version' => (string) $facts['artifact_version'],
		'build_id'         => (string) $facts['build_id'],
		'sequence'         => $sequence,
		'issued_at'        => gmdate( 'Y-m-d\TH:i:s\Z', $now_ts ),
		'source_commit'    => strtolower( (string) $facts['source_commit'] ),
		'wp_compat'        => (string) $facts['wp_compat'],
		'wp_version'       => (string) $facts['wp_compat'],
		'wp_source_tag'    => $wp_source_tag,
		'wp_source_commit' => strtolower( (string) $facts['wp_source_commit'] ),
		'gutenberg_commit' => strtolower( (string) $facts['gutenberg_commit'] ),
		'gutenberg_digest' => strtolower( $digest ),
		'wp_db_version'    => (int) $facts['wp_db_version'],
		'requires_php'     => (string) $facts['requires_php'],
		'change'           => $change,
		'package_url'      => (string) $facts['package_url'],
		'sha256'           => strtolower( (string) $facts['sha256'] ),
		'size'             => (int) $facts['size'],
		'notes_url'        => (string) $facts['notes_url'],
	);
	return sagnis_release_require_valid( sagnis_update_validate_release_manifest_payload( $payload, $now_ts ) );
}

/**
 * Builds a #92 channel_pointer payload with +14d expiry and monotonic sequence.
 */
function sagnis_release_build_pointer_payload( array $target, array $policy = array(), $now_ts = null ) {
	$now_ts   = null === $now_ts ? time() : (int) $now_ts;
	$channel  = (string) ( $target['channel'] ?? '' );
	$payload  = array(
		'type'                 => 'channel_pointer',
		'channel'              => $channel,
		'stage'                => $channel,
		'version'              => (string) ( $target['version'] ?? '' ),
		'artifact_version'     => (string) ( $target['artifact_version'] ?? '' ),
		'build_id'             => (string) ( $target['build_id'] ?? '' ),
		'manifest_url'         => 'https://sagnis.org/updates/builds/' . (string) ( $target['artifact_version'] ?? '' ) . '.json',
		'sequence'             => 0,
		'issued_at'            => gmdate( 'Y-m-d\TH:i:s\Z', $now_ts ),
		'expires_at'           => gmdate( 'Y-m-d\TH:i:s\Z', $now_ts + SAGNIS_RELEASE_POINTER_TTL ),
		'minimum_safe_sequence' => max( 0, (int) ( $policy['minimum_safe_sequence'] ?? 0 ) ),
		'yanked_builds'        => array_values( array_unique( array_values( array_filter( (array) ( $policy['yanked_builds'] ?? array() ), 'sagnis_update_is_artifact_string' ) ) ) ),
	);
	if ( isset( $target['line'] ) && '' !== $target['line'] ) {
		$payload['line'] = (string) $target['line'];
	}
	if ( isset( $policy['minimum_safe_version'] ) && is_string( $policy['minimum_safe_version'] ) && '' !== $policy['minimum_safe_version'] ) {
		$payload['minimum_safe_version'] = $policy['minimum_safe_version'];
	}
	$prev_seq       = (int) ( $policy['prev_sequence'] ?? 0 );
	$min_safe_seq   = (int) $payload['minimum_safe_sequence'];
	$payload['sequence'] = max( $now_ts, $prev_seq + 1, $min_safe_seq );

	return sagnis_release_require_valid( sagnis_update_validate_channel_pointer_payload( $payload, $now_ts ) );
}

/**
 * Derives pointer key (alpha, beta, stable, or stable-X.Y) from a pointer payload.
 */
function sagnis_release_pointer_key_from_payload( array $payload ) {
	$key = (string) ( $payload['channel'] ?? '' );
	if ( isset( $payload['line'] ) && '' !== $payload['line'] && 'stable' === $key ) {
		$key .= '-' . $payload['line'];
	}
	return $key;
}

function sagnis_release_parse_pointer_key( $pointer_key ) {
	if ( ! is_string( $pointer_key ) || ! preg_match( '/^(alpha|beta|stable)(?:-(\d+\.\d+))?$/D', $pointer_key, $m ) ) {
		throw new InvalidArgumentException( 'Invalid pointer key: expected alpha, beta, stable, or stable-X.Y.' );
	}
	if ( isset( $m[2] ) && '' !== $m[2] && 'stable' !== $m[1] ) {
		throw new InvalidArgumentException( 'Line suffix is allowed only on stable pointers.' );
	}
	return array( 'channel' => $m[1], 'line' => $m[2] ?? null );
}
