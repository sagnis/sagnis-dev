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

// Rollback negative cases: failure on second domain never leaves partial install or wrong originals, and cleans temp dirs.
$temp_dir_count = static function () { return count( glob( rtrim( sys_get_temp_dir(), '/\\' ) . '/sagnis-language-pack-*' ) ?: array() ); };

// Case 1: pre-existing target 1 restored from backup when target 2 is a symlink.
$target1 = sys_get_temp_dir() . '/sagnis-pack-rb1-' . getmypid();
@mkdir( $target1, 0755, true );
file_put_contents( $target1 . '/sagnis-lt_LT.mo', 'ORIGINAL-CATALOG-1' );
$dummy_link_target = $target1 . '/dummy-target.mo';
file_put_contents( $dummy_link_target, 'DUMMY' );
symlink( $dummy_link_target, $target1 . '/sagnis-admin-lt_LT.mo' );
$count_before = $temp_dir_count();
$rb1 = sagnis_install_language_pack( $pack, 'lt_LT', $target1 );
t76_assert( is_wp_error( $rb1 ) && 'sagnis_language_pack_install_failed' === $rb1->get_error_code(), 'Install aborts cleanly when second target is a symlink.' );
t76_assert( file_get_contents( $target1 . '/sagnis-lt_LT.mo' ) === 'ORIGINAL-CATALOG-1', 'Rollback restores original pre-existing first catalog byte-for-byte.' );
t76_assert( is_link( $target1 . '/sagnis-admin-lt_LT.mo' ) && file_get_contents( $target1 . '/dummy-target.mo' ) === 'DUMMY', 'Symlink target and symlink entry left intact without modification.' );
$leftover_backups = glob( $target1 . '/*.sagnis-backup-*' ) ?: array();
t76_assert( array() === $leftover_backups && $temp_dir_count() === $count_before, 'No backup or temp staging leftovers remain after failed rollback.' );
@unlink( $target1 . '/sagnis-admin-lt_LT.mo' );
foreach ( glob( $target1 . '/*' ) ?: array() as $file ) { @unlink( $file ); }
@rmdir( $target1 );

// Case 2: brand-new first file copied before second target fails is unlinked on rollback (not left half-installed).
$target2 = sys_get_temp_dir() . '/sagnis-pack-rb2-' . getmypid();
@mkdir( $target2, 0755, true );
file_put_contents( $dummy2 = $target2 . '/dummy.mo', 'DUMMY2' );
symlink( $dummy2, $target2 . '/sagnis-admin-lt_LT.mo' );
$rb2 = sagnis_install_language_pack( $pack, 'lt_LT', $target2 );
t76_assert( is_wp_error( $rb2 ) && ! file_exists( $target2 . '/sagnis-lt_LT.mo' ), 'Newly copied first catalog is removed on rollback so no partial install remains.' );
@unlink( $target2 . '/sagnis-admin-lt_LT.mo' );
foreach ( glob( $target2 . '/*' ) ?: array() as $file ) { @unlink( $file ); }
@rmdir( $target2 );

echo "issue76 passed ({$count} assertions)\n";
