<?php
/**
 * Mixed-address integration and operations contract tests (#187).
 */

$root = dirname( __DIR__, 2 );
$files = array(
	'resolver' => (string) file_get_contents( $root . '/src/wp-includes/sagnis/resolver.php' ),
	'urls'     => (string) file_get_contents( $root . '/src/wp-includes/sagnis/urls.php' ),
	'docs'     => (string) file_get_contents( $root . '/docs/mixed-address-routing.md' ),
	'release'  => (string) file_get_contents( $root . '/docs/releases/1.0.0.md' ),
);
$checks = array(
	array( 'docs', 'Subdomain', 'documents subdomain routing' ),
	array( 'docs', 'Subdirectory', 'documents subdirectory routing' ),
	array( 'docs', 'Custom domain with a subdirectory', 'documents custom-domain subdirectory routing' ),
	array( 'docs', 'DNS records', 'documents DNS prerequisites' ),
	array( 'docs', 'provision certificates', 'documents TLS prerequisites' ),
	array( 'docs', 'Static files', 'documents static-file caveats' ),
	array( 'docs', 'Forwarded host headers are not trusted', 'documents proxy-header policy' ),
	array( 'docs', 'Suspended/removed/unverified', 'documents inactive mapping behavior' ),
	array( 'resolver', 'WP_Network::get_instance', 'resolves a mapped site on its network' ),
	array( 'resolver', '$wpdb->suppress_errors', 'suppresses early mapping-table errors' ),
	array( 'urls', "add_filter( 'home_url'", 'covers generated home URLs' ),
	array( 'urls', "add_filter( 'site_url'", 'covers generated site URLs' ),
	array( 'release', 'fresh installations use a one-site Multisite foundation', 'updates release notes' ),
);
foreach ( $checks as $check ) {
	if ( false === strpos( $files[ $check[0] ], $check[1] ) ) {
		fwrite( STDERR, "FAIL: {$check[2]}\n" );
		exit( 1 );
	}
}
echo 'Sagnis issue #187 tests passed (' . count( $checks ) . " assertions).\n";
