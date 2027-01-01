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
$check( 3 === substr_count( $blueprint, '"step":' ), 'preview Blueprint has unzip and two runPHP setup steps' );
$check( 2 === substr_count( $blueprint, '"step": "runPHP"' ), 'preview Blueprint has exactly two runPHP steps' );
$check( false !== strpos( $blueprint, 'runPHP' ), 'preview Blueprint performs post-install setup' );
$check( false !== strpos( $blueprint, "require_once '/wordpress/wp-load.php'" ), 'preview setup loads WordPress after extraction' );
$check( false !== strpos( $blueprint, 'sagnis_initialize_multisite_on_install' ), 'preview setup activates the Sagnis one-site network after extraction' );
$check( false !== strpos( $blueprint, 'get_users' ), 'preview setup preserves the installed administrator during network activation' );
$check( false !== strpos( $blueprint, 'Sagnis PR Preview' ), 'preview setup sets the Sagnis site title' );
$check( false !== strpos( $blueprint, '{{ARTIFACT_URL:sagnis}}' ), 'preview Blueprint uses the published artifact placeholder' );
$check( false !== strpos( $blueprint, '"landingPage": "/"' ), 'preview opens the front-end multilingual demo home page' );

$bp = json_decode( $blueprint, true );
$check( is_array( $bp ) && JSON_ERROR_NONE === json_last_error(), 'preview Blueprint block is valid JSON' );
$check( array( 'php' => '8.3', 'wp' => '7.2' ) === ( $bp['preferredVersions'] ?? null ), 'preview Blueprint keeps the PHP 8.3 and WP 7.2 preferredVersions' );
$check( true === ( $bp['login'] ?? null ), 'preview Blueprint enables auto-login for reviewers' );
$check( '/' === ( $bp['landingPage'] ?? null ), 'preview Blueprint lands on the front-end root URL' );
$check( isset( $bp['steps'] ) && is_array( $bp['steps'] ) && 3 === count( $bp['steps'] ), 'preview Blueprint steps array has exactly 3 steps' );
$check( 'unzip' === ( $bp['steps'][0]['step'] ?? null ), 'preview Blueprint first step is unzip' );
$check( 'runPHP' === ( $bp['steps'][1]['step'] ?? null ), 'preview Blueprint second step is runPHP network activation' );
$check( 'runPHP' === ( $bp['steps'][2]['step'] ?? null ), 'preview Blueprint third step is runPHP multilingual demo seeding' );
$check( '{{ARTIFACT_URL:sagnis}}' === ( $bp['steps'][0]['zipFile']['url'] ?? null ) && '/' === ( $bp['steps'][0]['extractToPath'] ?? null ), 'preview Blueprint unzip extracts the artifact placeholder over root' );
$activation_code = (string) ( $bp['steps'][1]['code'] ?? '' );
$seed_code       = (string) ( $bp['steps'][2]['code'] ?? '' );
$check( false !== strpos( $activation_code, 'sagnis_initialize_multisite_on_install' ) && false === strpos( $seed_code, 'sagnis_initialize_multisite_on_install' ), 'multisite activation is isolated in step 2 and absent from fresh-request seeding in step 3' );
$check( false !== strpos( $seed_code, "require_once '/wordpress/wp-load.php'" ), 'multilingual seeding step loads WordPress itself in a fresh request' );
$check( false !== strpos( $seed_code, 'sagnis_multilingual_provision_language' ), 'multilingual seeding provisions the German site via the production API' );
$check( false !== strpos( $seed_code, "PATH_CURRENT_SITE'" ), 'multilingual seeding derives request URI from PATH_CURRENT_SITE so Playground scoped path prefixes (/scope:.../) resolve blog 1 without redirect exit' );
$check( false === strpos( $seed_code, "\$_SERVER['REQUEST_URI'] = '/';" ), 'multilingual seeding never hardcodes request URI to root / which breaks scoped Playground Multisite bootstrap' );
$check( false !== strpos( $seed_code, 'sagnis_multilingual_create_group' ), 'demo seeds a second site group via the production create_group API' );
$check( false !== strpos( $seed_code, "'shop'" ), 'demo creates the second site group with slug shop' );
$check( false !== strpos( $seed_code, "'es_ES'" ) && false !== strpos( $seed_code, "'fr_FR'" ), 'demo second group provisions Spanish es_ES and French fr_FR sites to prove group isolation' );
$check( false !== strpos( $seed_code, 'sagnis_multilingual_set_group_default' ), 'demo sets group default locales via production API' );
$check( false !== strpos( $seed_code, 'settings.php?page=sagnis-multilingual' ), 'demo pages link directly to the Network Admin Multilingual & Site Groups management UI' );
$check( false !== strpos( $seed_code, 'sagnis_multilingual_link_into_cluster' ), 'multilingual seeding links page pairs via the production translation link API' );
$check( false !== strpos( $seed_code, "'de_DE'" ) && false !== strpos( $seed_code, "'topology' => 'path'" ), 'multilingual seeding targets locale de_DE with path topology' );
$check( false !== strpos( $seed_code, 'page_on_front' ) && false !== strpos( $seed_code, 'show_on_front' ), 'multilingual seeding sets per-language static front pages' );
$check( false !== strpos( $seed_code, 'sagnis_language_switcher' ), 'multilingual seeding includes the language switcher shortcode in page content' );
$check( false !== strpos( $seed_code, 'switch_to_blog' ) && false !== strpos( $seed_code, 'restore_current_blog' ), 'multilingual seeding switches and restores blog context around per-site writes' );
$check( false !== strpos( $seed_code, 'flush_rules' ) && false !== strpos( $seed_code, 'permalink_structure' ), 'multilingual seeding sets clean permalinks and flushes rewrite rules' );
$check( false !== strpos( $seed_code, "'pre_wp_mail'" ) && false !== strpos( $seed_code, '__return_true' ), 'multilingual seeding suppresses outbound email during provisioning' );
$check( false !== strpos( $seed_code, 'ueber-uns' ) && false !== strpos( $seed_code, 'startseite' ), 'multilingual seeding uses distinct German page slugs' );

echo "Sagnis Playground preview workflow tests passed ({$tests} assertions).\n";
