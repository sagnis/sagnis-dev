#!/usr/bin/env php
<?php
/**
 * Signs a JSON payload object into a canonical Sagnis envelope.
 *
 * Usage: php tools/release/sign-payload.php --payload=<payload.json> --key=<private-key.b64> [--key-id=<id>]
 * Private key is read from file (never argv) and never printed.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
}
require_once ABSPATH . 'wp-includes/sagnis/update-verify.php';

$opts = getopt( '', array( 'payload:', 'key:', 'key-id::' ) );
$payload_file = isset( $opts['payload'] ) && is_string( $opts['payload'] ) ? $opts['payload'] : '';
$key_file     = isset( $opts['key'] ) && is_string( $opts['key'] ) ? $opts['key'] : '';
$key_id       = isset( $opts['key-id'] ) && is_string( $opts['key-id'] ) && '' !== $opts['key-id'] ? $opts['key-id'] : 'sagnis-primary-2026';

if ( '' === $payload_file || '' === $key_file || ! is_readable( $payload_file ) || ! is_readable( $key_file ) || ! preg_match( '/^[a-z0-9][a-z0-9-]{0,63}$/D', $key_id ) || ! extension_loaded( 'sodium' ) ) {
	fwrite( STDERR, "Invalid arguments or unreadable input files.\n" );
	exit( 1 );
}
$key_text = trim( (string) file_get_contents( $key_file ) );
if ( '' === $key_text || preg_match( '/\s/', $key_text ) || base64_encode( (string) base64_decode( $key_text, true ) ) !== $key_text ) {
	fwrite( STDERR, "Key file is not canonical base64.\n" );
	exit( 1 );
}
$secret = base64_decode( $key_text, true );
unset( $key_text );
if ( false === $secret || SODIUM_CRYPTO_SIGN_SECRETKEYBYTES !== strlen( $secret ) ) {
	fwrite( STDERR, "Secret key length is invalid.\n" );
	exit( 1 );
}
$payload = json_decode( (string) file_get_contents( $payload_file ), true, 32 );
if ( JSON_ERROR_NONE !== json_last_error() || ! is_array( $payload ) || array() === $payload || sagnis_cli_is_list( $payload ) ) {
	fwrite( STDERR, "Payload file must contain a non-empty JSON object.\n" );
	exit( 1 );
}

function sagnis_cli_is_list( $value ) {
	return $value === array() || array_keys( $value ) === range( 0, count( $value ) - 1 );
}

try {
	$canonical = sagnis_update_canonical_json( $payload );
	$signature = sodium_crypto_sign_detached( $canonical, $secret );
} catch ( Throwable $e ) {
	fwrite( STDERR, "Signing failed: " . $e->getMessage() . "\n" );
	exit( 1 );
} finally {
	unset( $secret );
}
$envelope = array(
	'schema_version' => 1,
	'key_id'         => $key_id,
	'payload'        => $payload,
	'signature'      => base64_encode( $signature ),
);
echo json_encode( $envelope, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n";
