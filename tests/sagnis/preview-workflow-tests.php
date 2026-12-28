<?php
/**
 * WordPress Playground preview workflow contract tests.
 */

$root = dirname( __DIR__, 2 );
$tests = 0;
$fail = static function ( $message ) {
	fwrite( STDERR, "FAIL: {$message}\n" );
	exit( 1 );
};
$check = static function ( $condition, $message ) use ( &$tests, $fail ) {
	$tests++;
	if ( ! $condition ) {
		$fail( $message );
	}
};

$parse = static function ( $path ) {
	$script = 'require "yaml"; require "json"; $d = YAML.load(File.read(ARGV[0])); $d["on"] = $d.delete(true) if $d.is_a?(Hash) && $d.key?(true); STDOUT.write(JSON.generate($d));';
	$output = array();
	$status = 0;
	exec( 'ruby -ryaml -rjson -e ' . escapeshellarg( $script ) . ' ' . escapeshellarg( $path ) . ' 2>&1', $output, $status );
	return 0 === $status ? json_decode( implode( "\n", $output ), true ) : null;
};

$build = $parse( $root . '/.github/workflows/pr-preview-build.yml' );
$publish = $parse( $root . '/.github/workflows/pr-preview-publish.yml' );
$check( is_array( $build ) && is_array( $publish ), 'preview workflows parse with Ruby Psych' );
$branches = $build['on']['pull_request']['branches'] ?? array();
foreach ( array( 'main', 'alpha', 'beta', 'stable' ) as $branch ) {
	$check( in_array( $branch, $branches, true ), "preview build includes {$branch} pull requests" );
}

$blueprint = (string) ( $publish['jobs']['preview']['with']['blueprint'] ?? '' );
$check( false !== strpos( $blueprint, '"step": "unzip"' ), 'preview Blueprint unzips the package' );
$check( 2 === substr_count( $blueprint, '"step":' ), 'preview Blueprint has unzip and setup steps' );
$check( false !== strpos( $blueprint, 'runPHP' ), 'preview Blueprint performs post-install setup' );
$check( false !== strpos( $blueprint, "require_once '/wordpress/wp-load.php'" ), 'preview setup loads WordPress after extraction' );
$check( false !== strpos( $blueprint, 'sagnis_initialize_multisite_on_install' ), 'preview setup activates the Sagnis one-site network after extraction' );
$check( false !== strpos( $blueprint, 'get_users' ), 'preview setup preserves the installed administrator during network activation' );
$check( false !== strpos( $blueprint, 'Sagnis PR Preview' ), 'preview setup sets the Sagnis site title' );
$check( false !== strpos( $blueprint, '{{ARTIFACT_URL:sagnis}}' ), 'preview Blueprint uses the published artifact placeholder' );
$check( false !== strpos( $blueprint, '"landingPage": "/wp-admin/"' ), 'preview still opens the dashboard' );

echo "Sagnis Playground preview workflow tests passed ({$tests} assertions).\n";
