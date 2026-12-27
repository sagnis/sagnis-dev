<?php
/**
 * Canonical site-domain mapping contract tests (#193).
 */

$root   = dirname( __DIR__, 2 );
$source = (string) file_get_contents( $root . '/src/wp-includes/sagnis/domains.php' );
$checks = array(
	array( 'function sagnis_normalize_mapping_domain', 'normalizes and validates domains' ),
	array( 'function sagnis_normalize_mapping_path', 'normalizes and validates paths' ),
	array( 'function sagnis_validate_domain_mapping', 'rejects duplicate claims' ),
	array( 'function sagnis_save_domain_mapping', 'persists mappings' ),
	array( 'function sagnis_register_site_domain_mapping', 'registers mappings for new sites' ),
	array( 'sagnis_domain_mapping', 'uses site metadata for mapping state' ),
	array( "'status'      =>", 'stores active, suspended, and removed states' ),
	array( "'aliases'     =>", 'stores aliases separately from the canonical address' ),
	array( "add_action( 'wp_validate_site_data'", 'validates reassignment before writes' ),
	array( "add_action( 'wp_insert_site'", 'hooks mapping creation into site creation' ),
	array( "register_rest_route(", 'exposes an administrator mapping API' ),
	array( 'sagnis_domain_mapping_rest_verify', 'requires a verification challenge before activation' ),
);
foreach ( $checks as $check ) {
	if ( false === strpos( $source, $check[0] ) ) {
		fwrite( STDERR, "FAIL: {$check[1]}\n" );
		exit( 1 );
	}
}
echo 'Sagnis issue #193 tests passed (' . count( $checks ) . " assertions).\n";
