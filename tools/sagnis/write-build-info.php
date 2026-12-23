<?php
/**
 * Writes packaged build-info.php into a staging tree without changing tracked src/.
 *
 * Usage: php tools/sagnis/write-build-info.php <destination.php>
 * Environment:
 *   SAGNIS_PACKAGE_BASE       Required base X.Y.Z (verified by package.sh).
 *   SAGNIS_ARTIFACT_VERSION   Full artifact version for this build.
 *   SAGNIS_BUILD_ID           Build identifier (dev or UTC YYYYMMDDHHMMSS).
 *   SAGNIS_BUILD_CHANNEL      Optional origin channel alpha|beta|stable.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$destination = isset( $argv[1] ) ? (string) $argv[1] : '';
$base        = getenv( 'SAGNIS_PACKAGE_BASE' ) ?: '';
$artifact    = getenv( 'SAGNIS_ARTIFACT_VERSION' ) ?: $base;
$build_id    = getenv( 'SAGNIS_BUILD_ID' ) ?: 'dev';
$channel     = getenv( 'SAGNIS_BUILD_CHANNEL' ) ?: '';
$built_at    = getenv( 'SAGNIS_BUILT_AT' ) ?: gmdate( 'Y-m-d\TH:i:s\Z' );
$commit      = getenv( 'SAGNIS_SOURCE_COMMIT' ) ?: '';

if ( '' === $destination || ! preg_match( '/^\d+\.\d+\.\d+$/D', $base ) ) {
	fwrite( STDERR, "Invalid build-info base version or destination.\n" );
	exit( 1 );
}
if ( ! in_array( $channel, array( '', 'alpha', 'beta', 'stable' ), true ) ) {
	fwrite( STDERR, "Invalid SAGNIS_BUILD_CHANNEL.\n" );
	exit( 1 );
}
if ( $artifact !== $base && ! preg_match( '/^' . preg_quote( $base, '/' ) . '-build\.\d{14}$/D', $artifact ) ) {
	fwrite( STDERR, "Artifact version must be base X.Y.Z or <base>-build.<UTC>.\n" );
	exit( 1 );
}
if ( preg_match( '/-build\.(\d{14})$/D', $artifact, $am ) && $am[1] !== $build_id ) {
	fwrite( STDERR, "Artifact build suffix does not match SAGNIS_BUILD_ID.\n" );
	exit( 1 );
}
if ( 'dev' !== $build_id && ! preg_match( '/^\d{14}$/D', $build_id ) ) {
	fwrite( STDERR, "Build ID must be 'dev' or a UTC YYYYMMDDHHMMSS timestamp.\n" );
	exit( 1 );
}

$root = dirname( __DIR__, 2 );
$baseline = json_decode( (string) file_get_contents( $root . '/wordpress-baseline.json' ), true );
$package  = json_decode( (string) file_get_contents( $root . '/package.json' ), true );
$version_php = getenv( 'SAGNIS_VERSION_PHP' ) ?: ( $root . '/src/wp-includes/version.php' );
$version_src = (string) file_get_contents( $version_php );
$compat = '';
if ( preg_match( '/^\$wp_version\s*=\s*\'([^\']+)\'/m', $version_src, $m ) ) {
	$compat = (string) preg_replace( '/-src$/', '', $m[1] );
}

if ( '' === $commit && is_dir( $root . '/.git' ) ) {
	$commit = trim( (string) shell_exec( 'git rev-parse HEAD 2>/dev/null' ) );
}
if ( ! preg_match( '/^[0-9a-f]{40}$/D', $commit ) ) {
	$commit = '';
}

$stage = 'stable' === $channel ? 'stable' : $channel;
$info = array(
	'version'          => $base,
	'build_id'         => $build_id,
	'artifact_version' => $artifact,
	'built_at'         => $built_at,
	'source_commit'    => $commit,
	'channel_origin'   => $channel,
	'stage'            => $stage,
	'wp_version'       => $compat,
	'wp_source_tag'    => (string) ( $baseline['tag'] ?? '' ),
	'wp_source_commit' => (string) ( $baseline['commit'] ?? '' ),
	'gutenberg_commit' => (string) ( $package['gutenberg']['sha'] ?? '' ),
	'gutenberg_digest' => (string) ( $package['gutenberg']['digest'] ?? '' ),
);

$export = "<?php\n/**\n * Generated release build metadata. Not edited by hand.\n */\n\nreturn " . var_export( $info, true ) . ";\n";
if ( false === file_put_contents( $destination, $export ) ) {
	fwrite( STDERR, "Unable to write build metadata to {$destination}.\n" );
	exit( 1 );
}
