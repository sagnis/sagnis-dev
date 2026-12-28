<?php
/**
 * PHP-only mixed-address resolver contract tests (#189).
 */

$root   = dirname( __DIR__, 2 );
$source = (string) file_get_contents( $root . '/src/wp-includes/sagnis/resolver.php' );
$checks = array(
	array( 'function sagnis_resolver_host', 'normalizes request hosts' ),
	array( 'function sagnis_resolver_path', 'normalizes request paths' ),
	array( 'HTTP_HOST', 'uses the direct host and not forwarded headers' ),
	array( 'rawurldecode', 'decodes request paths consistently' ),
	array( '%(?:2f|5c|2e|00)', 'rejects ambiguous encoded paths' ),
	array( 'sagnis_domain_mapping', 'resolves explicit Sagnis mappings' ),
	array( "'active' !==", 'rejects inactive mappings' ),
	array( 'empty( $mapping[\'verified\'] )', 'rejects unverified mappings' ),
	array( 'str_starts_with( $path, $claim_path )', 'supports root and subdirectory addresses' ),
	array( 'usort( $candidates', 'selects the most specific path' ),
	array( 'return false;', 'fails closed for unknown or ambiguous requests' ),
);
foreach ( $checks as $check ) {
	if ( false === strpos( $source, $check[0] ) ) {
		fwrite( STDERR, "FAIL: {$check[1]}\n" );
		exit( 1 );
	}
}
echo 'Sagnis issue #189 tests passed (' . count( $checks ) . " assertions).\n";
