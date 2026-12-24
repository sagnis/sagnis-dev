<?php
/** End-to-end catalog/fallback checks for the Alpha 4 localization gate (#78). */
define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
$GLOBALS['test_locale'] = 'ar'; $count = 0;
function t78_assert( $ok, $msg ) { global $count; if ( ! $ok ) { fwrite( STDERR, "issue78 assertion failed: {$msg}\n" ); exit( 1 ); } ++$count; }
function get_locale() { return $GLOBALS['test_locale']; }
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/sagnis/i18n.php';
require ABSPATH . 'wp-includes/sagnis/language-packs.php';
t78_assert( 'ar' === get_locale(), 'RTL locale selection is represented without altering source locale.' );
t78_assert( array( 'lt_LT', 'es_ES', 'ar' ) === sagnis_language_pack_allowed_locales(), 'Initial Sagnis catalog locale set is explicit and stable.' );
t78_assert( 'خطأ في Sagnis' === sagnis_i18n_t( 'Sagnis &rsaquo; Error', 'sagnis' ), 'Arabic visitor-facing catalog renders an RTL-safe Sagnis error translation.' );
t78_assert( 'تنزيل ZIP موثق' === sagnis_i18n_t( 'Download verified ZIP', 'sagnis-admin' ), 'Arabic Updates action is translated.' );
t78_assert( 'لدى Sagnis عنصر واحد' === sagnis_i18n_n( 'Sagnis has %s item', 'Sagnis has %s items', 1, 'sagnis' ), 'Arabic one-item plural form resolves.' );
t78_assert( 'لدى Sagnis %s عناصر' === sagnis_i18n_n( 'Sagnis has %s item', 'Sagnis has %s items', 5, 'sagnis' ), 'Arabic few-item plural form resolves.' );
$GLOBALS['test_locale'] = 'lt_LT'; sagnis_i18n_reset_cache();
t78_assert( 'Sveiki atvykę į Sagnis. Tai jūsų pirmasis įrašas. Redaguokite arba ištrinkite jį ir pradėkite rašyti!' === sagnis_i18n_t( 'Welcome to Sagnis. This is your first post. Edit or delete it, then start writing!', 'sagnis' ), 'Lithuanian starter content translation is available.' );
t78_assert( 'Sagnis turi %s elementą' === sagnis_i18n_n( 'Sagnis has %s item', 'Sagnis has %s items', 1, 'sagnis' ), 'Lithuanian singular plural form resolves.' );
t78_assert( 'Sagnis turi %s elementų' === sagnis_i18n_n( 'Sagnis has %s item', 'Sagnis has %s items', 11, 'sagnis' ), 'Lithuanian many plural form resolves.' );
$GLOBALS['test_locale'] = 'fr_FR'; sagnis_i18n_reset_cache();
t78_assert( 'About Sagnis' === sagnis_i18n_t( 'About Sagnis', 'sagnis-admin' ), 'Unsupported locale falls back cleanly to English without a fatal.' );
echo "issue78 passed ({$count} assertions)\n";
