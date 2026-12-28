<?php
/**
 * Initial database configuration contract tests (#195).
 */

$root = dirname( __DIR__, 2 );
$tests = 0;
$fail  = static function ( $message ) {
	fwrite( STDERR, "FAIL: {$message}\n" );
	exit( 1 );
};
$check = static function ( $condition, $message ) use ( &$tests, $fail ) {
	$tests++;
	if ( ! $condition ) {
		$fail( $message );
	}
};

$setup     = (string) file_get_contents( $root . '/src/wp-admin/setup-config.php' );
$installer = (string) file_get_contents( $root . '/src/wp-includes/sagnis/installer.php' );

$check( false !== strpos( $setup, "wp_nonce_field( 'sagnis_setup_config'" ), 'database form includes a Sagnis nonce' );
$check( false !== strpos( $setup, 'value="sagnis_"' ), 'database setup defaults to the Sagnis table prefix' );
$check( false !== strpos( $setup, "wp_verify_nonce( \$setup_nonce, 'sagnis_setup_config' )" ), 'database submission verifies the Sagnis nonce' );
$check( false !== strpos( $setup, "function sagnis_setup_config_post_value( \$key, \$trim = true )" ), 'database fields use a dedicated request-value helper' );
$check( false !== strpos( $setup, "sagnis_setup_config_post_value( 'pwd', false )" ), 'database passwords are not trimmed' );
$check( false !== strpos( $setup, "sagnis_setup_config_has_control_characters( \$dbname )" ), 'connection fields reject control characters' );
$check( false !== strpos( $setup, "strlen( \$prefix ) > 64" ), 'table prefixes are bounded to the identifier limit' );
$check( false !== strpos( $setup, 'Sagnis could not connect to the database with the supplied details.' ), 'connection failures use a credential-safe message' );
$check( false !== strpos( $installer, "'Set up your database connection' => 'brand'" ), 'database setup heading uses Sagnis branding rules' );
$check( false !== strpos( $installer, "defined( 'WP_INSTALLING' ) && WP_INSTALLING" ), 'installer defers persisted table-layout lookups during initial schema creation' );
$check( false !== strpos( $installer, "instanceof WP_SQLite_DB" ), 'SQLite installs defer network activation until after the initial schema exists' );

echo "Sagnis issue #195 tests passed ({$tests} assertions).\n";
