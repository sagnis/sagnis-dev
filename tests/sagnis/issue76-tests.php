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
echo "issue76 passed ({$count} assertions)\n";
