#!/usr/bin/env php
<?php
/**
 * Generates a Sodium Ed25519 keypair. Writes ONLY the secret to a 0600 file and
 * prints ONLY the base64 public key to stdout.
 *
 * Usage: php tools/release/keygen.php <private-key-file>
 * Never overwrites an existing file.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}
$path = isset( $argv[1] ) ? (string) $argv[1] : '';
if ( '' === $path || '' === trim( $path ) || ! extension_loaded( 'sodium' ) ) {
	fwrite( STDERR, "Usage: php tools/release/keygen.php <private-key-file> (requires sodium)\n" );
	exit( 1 );
}
if ( file_exists( $path ) || is_link( $path ) ) {
	fwrite( STDERR, "Refusing to overwrite existing key file: {$path}\n" );
	exit( 1 );
}
if ( ! is_dir( dirname( $path ) ) || ! is_writable( dirname( $path ) ) ) {
	fwrite( STDERR, "Parent directory is missing or not writable.\n" );
	exit( 1 );
}

umask( 0077 );
$keypair    = sodium_crypto_sign_keypair();
$public_b64 = base64_encode( sodium_crypto_sign_publickey( $keypair ) );
$secret_b64 = base64_encode( sodium_crypto_sign_secretkey( $keypair ) );
$written    = file_put_contents( $path, $secret_b64 . "\n", LOCK_EX );
if ( false === $written ) {
	fwrite( STDERR, "Unable to write private key file.\n" );
	exit( 1 );
}
chmod( $path, 0600 );
$perms = fileperms( $path ) & 0777;
if ( 0600 !== $perms ) {
	@unlink( $path );
	fwrite( STDERR, "Failed to enforce 0600 permissions; removed file.\n" );
	exit( 1 );
}
unset( $secret_b64, $keypair );
echo $public_b64 . "\n";
