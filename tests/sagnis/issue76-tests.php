<?php
/** Tests for deterministic trusted Sagnis language-pack generation (#76). */
define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
$count = 0;
function t76_assert( $ok, $msg ) { global $count; if ( ! $ok ) { fwrite( STDERR, "issue76 assertion failed: {$msg}\n" ); exit( 1 ); } ++$count; }
$root = dirname( __DIR__, 2 );
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/tools/i18n/build-language-packs.php' ) . ' --check 2>&1', $out, $code );
t76_assert( 0 === $code, 'All committed locale packs regenerate byte-for-byte from their PO catalogs.' );
foreach ( array( 'lt_LT', 'es_ES', 'ar' ) as $locale ) {
	$manifest = json_decode( file_get_contents( $root . "/languages/packs/{$locale}/manifest.json" ), true );
	t76_assert( 1 === $manifest['schema_version'] && $locale === $manifest['locale'] && '7.2' === $manifest['wp_compat'], "{$locale} manifest records schema, locale, and WP compatibility." );
	$zip = new ZipArchive();
	t76_assert( true === $zip->open( $root . "/languages/packs/sagnis-{$locale}-1.0.0.zip" ), "{$locale} pack opens as ZIP." );
	$names = array(); for ( $i = 0; $i < $zip->numFiles; ++$i ) { $names[] = $zip->getNameIndex( $i ); }
	t76_assert( array( "sagnis-{$locale}.mo", "sagnis-admin-{$locale}.mo", 'manifest.json' ) === $names, "{$locale} pack contains only the two catalogs and manifest." );
	foreach ( $names as $name ) { t76_assert( false === str_contains( $name, '..' ) && '/' !== $name[0], "{$locale} pack member {$name} has no traversal path." ); }
	t76_assert( file_get_contents( $root . "/languages/packs/{$locale}/manifest.json" ) === $zip->getFromName( 'manifest.json' ), "{$locale} embedded manifest matches the trusted sidecar." );
	$zip->close();
}

// Verified install and rollback path: only the two expected domain files are copied.
$GLOBALS['wp_version'] = '7.2';
function sagnis_version() { return '1.0.0'; }
function sagnis_wordpress_compatibility_version() { return '7.2'; }
function sagnis_i18n_reset_cache() {}
class WP_Error { private $code; public function __construct( $code = '' ) { $this->code = $code; } public function get_error_code() { return $this->code; } }
function is_wp_error( $value ) { return $value instanceof WP_Error; }
require_once $root . '/src/wp-includes/sagnis/language-packs.php';
$target = sys_get_temp_dir() . '/sagnis-pack-install-' . getmypid();
@mkdir( $target, 0755, true );
$pack = $root . '/languages/packs/sagnis-lt_LT-1.0.0.zip';
$installed = sagnis_install_language_pack( $pack, 'lt_LT', $target );
t76_assert( true === $installed && is_file( $target . '/sagnis-lt_LT.mo' ) && is_file( $target . '/sagnis-admin-lt_LT.mo' ), 'Verified pack installs both Sagnis catalogs.' );
$bad = $root . '/languages/packs/sagnis-lt_LT-1.0.0-bad.zip';
copy( $pack, $bad );
$zip_bad = new ZipArchive(); $zip_bad->open( $bad ); $zip_bad->addFromString( 'evil.php', '<?php' ); $zip_bad->close();
$rejected = sagnis_install_language_pack( $bad, 'lt_LT', $target );
t76_assert( is_wp_error( $rejected ) && 'sagnis_invalid_language_pack' === $rejected->get_error_code(), 'Pack with an unexpected member is rejected before install.' );
@unlink( $bad ); foreach ( glob( $target . '/*' ) ?: array() as $file ) { @unlink( $file ); } @rmdir( $target );

echo "issue76 passed ({$count} assertions)\n";
