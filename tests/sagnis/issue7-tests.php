<?php
/** Parent localization integration checks for Alpha 4 issue #7. */
define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
$GLOBALS['test_locale'] = 'en_US';
$count = 0;
function t7_assert( $ok, $message ) { global $count; if ( ! $ok ) { fwrite( STDERR, "issue7 assertion failed: {$message}\n" ); exit( 1 ); } ++$count; }
function get_locale() { return $GLOBALS['test_locale']; }
function sagnis_version() { return '1.0.0'; }
function sagnis_wordpress_compatibility_version() { return '7.2'; }
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/sagnis/i18n.php';
require ABSPATH . 'wp-includes/sagnis/language-packs.php';

$root = dirname( __DIR__, 2 );
foreach ( sagnis_language_pack_allowed_locales() as $locale ) {
	t7_assert( is_file( $root . '/src/wp-includes/sagnis/languages/sagnis-' . $locale . '.mo' ), "bundled {$locale} visitor catalog exists" );
	t7_assert( is_file( $root . '/src/wp-includes/sagnis/languages/sagnis-admin-' . $locale . '.mo' ), "bundled {$locale} admin catalog exists" );
	t7_assert( is_file( $root . '/languages/packs/sagnis-' . $locale . '-1.0.0.zip' ), "distributed {$locale} pack exists" );
}
t7_assert( 'Sagnis' === sagnis_i18n_t( 'Sagnis', 'sagnis' ), 'Sagnis branding remains stable in the source locale' );
$GLOBALS['test_locale'] = 'fr_FR';
t7_assert( 'Sagnis &rsaquo; Error' === sagnis_i18n_t( 'Sagnis &rsaquo; Error', 'sagnis' ), 'unsupported locale falls back to the English source string' );
$readme = file_get_contents( $root . '/src/readme.html' );
t7_assert( str_contains( $readme, 'lt_LT' ) && str_contains( $readme, 'es_ES' ) && str_contains( $readme, 'ar' ), 'readme lists the initial supported catalogs' );
t7_assert( ! str_contains( $readme, 'remain planned for beta.1' ), 'readme does not describe shipped catalogs as future work' );
echo "issue7 passed ({$count} assertions)\n";
