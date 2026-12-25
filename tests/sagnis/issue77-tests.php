<?php
/** Tests for the initial Sagnis-authored locale catalogs (#77). */
define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WP_LANG_DIR', sys_get_temp_dir() . '/sagnis-l10n-77-' . getmypid() );
$GLOBALS['test_locale'] = 'en_US'; $count = 0;
function t77_assert( $ok, $msg ) { global $count; if ( ! $ok ) { fwrite( STDERR, "issue77 assertion failed: {$msg}\n" ); exit( 1 ); } ++$count; }
function get_locale() { return $GLOBALS['test_locale']; }
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/sagnis/i18n.php';
foreach ( array( 'lt_LT', 'es_ES', 'ar' ) as $locale ) {
	foreach ( array( 'sagnis', 'sagnis-admin' ) as $domain ) { t77_assert( is_file( ABSPATH . "wp-includes/sagnis/languages/{$domain}-{$locale}.mo" ), "{$domain} {$locale} catalog is bundled." ); }
}
$GLOBALS['test_locale'] = 'lt_LT'; sagnis_i18n_reset_cache();
t77_assert( 'Apie Sagnis' === sagnis_i18n_t( 'About Sagnis', 'sagnis-admin' ), 'Lithuanian admin catalog translates About screen.' );
$GLOBALS['test_locale'] = 'es_ES'; sagnis_i18n_reset_cache();
t77_assert( 'Alfa' === sagnis_i18n_t( 'Alpha', 'sagnis-admin' ), 'Spanish admin catalog translates channel label.' );
$GLOBALS['test_locale'] = 'ar'; sagnis_i18n_reset_cache();
t77_assert( 'تحديثات النواة' === sagnis_i18n_t( 'Core Updates', 'sagnis-admin' ), 'Arabic admin catalog translates Updates heading.' );
t77_assert( 'Untranslated source string' === sagnis_i18n_t( 'Untranslated source string', 'sagnis-admin' ), 'Missing catalog entries fall back to English source.' );
echo "issue77 passed ({$count} assertions)\n";
