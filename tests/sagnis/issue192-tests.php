<?php
/**
 * Fresh-install Multisite contract tests (#192).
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

$installer = (string) file_get_contents( $root . '/src/wp-includes/sagnis/installer.php' );

$check( false !== strpos( $installer, "add_action( 'wp_install', 'sagnis_initialize_multisite_on_install', 100 );" ), 'fresh installation hooks the Sagnis Multisite initializer' );
$check( false !== strpos( $installer, "get_option( 'sagnis_multisite_network', false )" ), 'fresh Multisite initialization has an idempotency marker' );
$check( false !== strpos( $installer, 'install_network();' ), 'fresh installation creates the network tables' );
$check( false !== strpos( $installer, 'populate_network(' ), 'fresh installation populates the primary network site' );
$check( false !== strpos( $installer, "'sagnis_multisite_network'" ), 'fresh installation persists the network mapping' );
$check( false !== strpos( $installer, "define( 'WP_ALLOW_MULTISITE', true );" ), 'generated configuration enables Multisite' );
$check( false !== strpos( $installer, "define( 'MULTISITE', true );" ), 'generated configuration defines MULTISITE' );
$check( false !== strpos( $installer, "define( 'SUBDOMAIN_INSTALL', false );" ), 'generated configuration selects the safe root/subdirectory mode' );
$check( false !== strpos( $installer, "define( 'DOMAIN_CURRENT_SITE', '%s' );" ), 'generated configuration persists the canonical network domain' );
$check( false !== strpos( $installer, "define( 'PATH_CURRENT_SITE', '%s' );" ), 'generated configuration persists the canonical network path' );
$check( false !== strpos( $installer, "define( 'SITE_ID_CURRENT_SITE', 1 );" ), 'generated configuration pins the network ID' );
$check( false !== strpos( $installer, "define( 'BLOG_ID_CURRENT_SITE', 1 );" ), 'generated configuration pins the primary site ID' );
$check( false !== strpos( $installer, 'preg_match( "/define\\s*\\(' ), 'configuration detection avoids duplicate Multisite constants' );
$check( false !== strpos( $installer, "MULTISITE['" ), 'configuration detection accepts either PHP quote style' );

echo "Sagnis issue #192 tests passed ({$tests} assertions).\n";
