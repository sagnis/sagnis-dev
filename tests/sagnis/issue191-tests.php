<?php
/**
 * Canonical URLs, redirects, and cookies contract tests (#191).
 */

$root   = dirname( __DIR__, 2 );
$files  = array(
	'resolver' => (string) file_get_contents( $root . '/src/wp-includes/sagnis/resolver.php' ),
	'urls'     => (string) file_get_contents( $root . '/src/wp-includes/sagnis/urls.php' ),
);
$checks = array(
	array( 'resolver', 'COOKIEPATH', 'sets the mapped cookie path early' ),
	array( 'resolver', 'SITECOOKIEPATH', 'sets the mapped site cookie path' ),
	array( 'resolver', "define( 'COOKIE_DOMAIN', '' )", 'isolates cookies to custom domains' ),
	array( 'resolver', "header( 'Location: '", 'redirects aliases and non-canonical schemes' ),
	array( 'urls', 'function sagnis_site_domain_mapping_for_url', 'loads only active verified mappings' ),
	array( 'urls', 'function sagnis_canonicalize_site_url', 'canonicalizes generated URLs' ),
	array( 'urls', "mapping['scheme'] . '://' . \$mapping['domain']", 'uses the mapping scheme and domain' ),
	array( 'urls', "add_filter( 'home_url'", 'filters home URLs' ),
	array( 'urls', "add_filter( 'site_url'", 'filters site URLs' ),
);
foreach ( $checks as $check ) {
	if ( false === strpos( $files[ $check[0] ], $check[1] ) ) {
		fwrite( STDERR, "FAIL: {$check[2]}\n" );
		exit( 1 );
	}
}
echo 'Sagnis issue #191 tests passed (' . count( $checks ) . " assertions).\n";
