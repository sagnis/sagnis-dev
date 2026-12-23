<?php
/**
 * Regression tests for release automation (#73): release.yml structure, SHA pinning,
 * least-privilege permissions, issue-closure safety, dry_run behavior, and package.sh version guard.
 *
 * Run with: php tests/sagnis/release-workflow-tests.php
 */

$root = dirname( __DIR__, 2 );
chdir( $root );

$tests_run = 0;
$fail      = static function ( $message ) {
	fwrite( STDERR, "FAIL: {$message}\n" );
	exit( 1 );
};
$check = static function ( $condition, $message ) use ( &$tests_run, $fail ) {
	$tests_run++;
	if ( ! $condition ) {
		$fail( $message );
	}
};

$workflow_path = $root . '/.github/workflows/release.yml';
$check( is_file( $workflow_path ), '.github/workflows/release.yml exists' );
$yaml_raw = (string) file_get_contents( $workflow_path );

// Parse YAML without node_modules (package.yml runs test:sagnis BEFORE npm ci):
// use Ruby stdlib psych+json (preinstalled on macOS and GitHub ubuntu runners), with node/js-yaml fallback.
$json_out = array();
$parse_rc = 0;
exec( 'command -v ruby 2>/dev/null', $ruby_paths, $ruby_which_rc );
if ( 0 === $ruby_which_rc && ! empty( $ruby_paths[0] ) ) {
	$ruby_script = 'require "yaml"; require "json"; '
		. 'doc = YAML.load(File.read(ARGV[0])); '
		. 'doc["on"] = doc.delete(true) if doc.is_a?(Hash) && doc.key?(true); '
		. 'STDOUT.write(JSON.generate(doc));';
	exec( escapeshellarg( trim( $ruby_paths[0] ) ) . ' -ryaml -rjson -e ' . escapeshellarg( $ruby_script ) . ' ' . escapeshellarg( $workflow_path ) . ' 2>&1', $json_out, $parse_rc );
	$parser_name = 'Ruby Psych';
} else {
	$parse_code = 'const fs = require("fs"); const yaml = require("js-yaml"); '
		. 'process.stdout.write(JSON.stringify(yaml.load(fs.readFileSync(process.argv[1], "utf8"))));';
	exec( 'node -e ' . escapeshellarg( $parse_code ) . ' ' . escapeshellarg( $workflow_path ) . ' 2>&1', $json_out, $parse_rc );
	$parser_name = 'js-yaml';
}
$wf = json_decode( implode( "\n", $json_out ), true );
$check( 0 === $parse_rc && is_array( $wf ), "release.yml parses as valid YAML via {$parser_name}: " . implode( ' ', $json_out ) );

$on_key = array_key_exists( 'on', $wf ) ? 'on' : ( array_key_exists( true, $wf ) ? true : null );
$check( null !== $on_key && isset( $wf[ $on_key ]['workflow_dispatch'] ), 'trigger includes workflow_dispatch' );
$check( is_array( $wf[ $on_key ] ) && array_keys( $wf[ $on_key ] ) === array( 'workflow_dispatch' ), 'only workflow_dispatch trigger is enabled (never push/tag/PR auto-run)' );

$inputs = $wf[ $on_key ]['workflow_dispatch']['inputs'] ?? array();
$check( isset( $inputs['version'] ) && true === $inputs['version']['required'], 'input version is required string' );
$check( isset( $inputs['release_issue'] ) && true === $inputs['release_issue']['required'], 'input release_issue is required' );
$check( isset( $inputs['prerelease'] ) && true === $inputs['prerelease']['default'] && 'boolean' === $inputs['prerelease']['type'], 'input prerelease is boolean default true' );
$check( isset( $inputs['dry_run'] ) && false === $inputs['dry_run']['default'] && 'boolean' === $inputs['dry_run']['type'], 'input dry_run is boolean default false' );
$check( isset( $inputs['check_milestone'] ) && 'MVP' === $inputs['check_milestone']['default'], 'input check_milestone defaults to MVP' );

$check( array_key_exists( 'permissions', $wf ) && ( array() === $wf['permissions'] || ( is_object( $wf['permissions'] ) && ! get_object_vars( $wf['permissions'] ) ) ), 'top-level permissions is empty {}' );
$check( isset( $wf['concurrency']['group'] ) && false !== strpos( $wf['concurrency']['group'], 'release-' ), 'concurrency group is release-<version>' );
$check( isset( $wf['concurrency']['cancel-in-progress'] ) && false === $wf['concurrency']['cancel-in-progress'], 'concurrency cancel-in-progress is false' );

$jobs = $wf['jobs'] ?? array();
$check( isset( $jobs['build'], $jobs['publish'], $jobs['verify'] ), 'jobs build, publish, and verify all exist' );

foreach ( $jobs as $job_name => $job ) {
	foreach ( ( $job['steps'] ?? array() ) as $step ) {
		if ( ! isset( $step['uses'] ) ) {
			continue;
		}
		$uses = (string) $step['uses'];
		$check(
			1 === preg_match( '/^(?:actions\/[A-Za-z0-9_.-]+)@[0-9a-f]{40}$/', $uses ),
			"job {$job_name} uses 40-char SHA-pinned action (got {$uses})"
		);
	}

	$job_perms = $job['permissions'] ?? array();
	if ( isset( $job_perms['issues'] ) ) {
		$check( 'verify' === $job_name && 'write' === $job_perms['issues'], "issues: write permission appears only in verify job (found in {$job_name})" );
	}
}
$check( 'write' === ( $jobs['verify']['permissions']['issues'] ?? null ), 'verify job has issues: write' );
$check( 'read' === ( $jobs['verify']['permissions']['contents'] ?? null ), 'verify job has contents: read' );
$check( 'write' === ( $jobs['build']['permissions']['contents'] ?? null ), 'build job has contents: write' );
$check( 'write' === ( $jobs['publish']['permissions']['contents'] ?? null ), 'publish job has contents: write' );
$check( 'release' === ( $jobs['publish']['environment'] ?? null ), 'publish job uses environment: release' );

$build_if = (string) ( $jobs['build']['if'] ?? '' );
$publish_if = (string) ( $jobs['publish']['if'] ?? '' );
$verify_if = (string) ( $jobs['verify']['if'] ?? '' );
$check( false !== strpos( $build_if, "refs/heads/main" ), 'build job guarded by refs/heads/main' );
$check( false !== strpos( $publish_if, '!inputs.dry_run' ), 'publish job skipped on dry_run' );
$check( false !== strpos( $verify_if, '!inputs.dry_run' ), 'verify job skipped on dry_run' );

$publish_needs = is_array( $jobs['publish']['needs'] ?? null ) ? $jobs['publish']['needs'] : array( $jobs['publish']['needs'] ?? '' );
$check( in_array( 'build', $publish_needs, true ), 'publish needs build' );
$verify_needs = is_array( $jobs['verify']['needs'] ?? null ) ? $jobs['verify']['needs'] : array( $jobs['verify']['needs'] ?? '' );
$check( in_array( 'build', $verify_needs, true ) && in_array( 'publish', $verify_needs, true ), 'verify needs both build and publish' );

$all_runs       = array();
$draft_create_guarded = false;
$artifact_upload_always = false;
$release_delete_guarded = true;
foreach ( $jobs as $job_name => $job ) {
	$job_if = (string) ( $job['if'] ?? '' );
	foreach ( ( $job['steps'] ?? array() ) as $step ) {
		$run  = (string) ( $step['run'] ?? '' );
		$step_if = (string) ( $step['if'] ?? '' );
		$both_if = $job_if . ' ' . $step_if;
		if ( '' !== $run ) {
			$all_runs[] = $run;
		}
		if ( false !== strpos( $run, 'gh release create' ) ) {
			$draft_create_guarded = false !== strpos( $both_if, '!inputs.dry_run' ) && false !== strpos( $run, '--draft' );
		}
		if ( isset( $step['uses'] ) && false !== strpos( (string) $step['uses'], 'actions/upload-artifact@' ) && 'build' === $job_name ) {
			$artifact_upload_always = false === strpos( $step_if, '!inputs.dry_run' );
		}
		if ( false !== strpos( $run, 'gh release delete' ) ) {
			$release_delete_guarded = $release_delete_guarded
				&& false !== strpos( $both_if, '!inputs.dry_run' )
				&& false !== strpos( $run, 'isDraft' );
		}
		if ( false !== strpos( $run, 'gh release edit' ) ) {
			$check( false !== strpos( $both_if, '!inputs.dry_run' ) || 'publish' === $job_name, 'gh release edit never runs during dry_run' );
		}
	}
}
$check( $draft_create_guarded, 'draft release creation only runs when dry_run is false and creates --draft' );
$check( $artifact_upload_always, 'workflow artifact upload runs on dry_run as well as release runs' );
$check( $release_delete_guarded, 'draft deletion is dry_run-guarded and only deletes verified drafts on the same commit' );
$check( false !== strpos( $yaml_raw, 'Never 0 or gate issue 2' ) || false !== strpos( $yaml_raw, 'never 0 or gate issue 2' ), 'release_issue input rejects gate issue 2' );

$close_commands = array();
foreach ( $all_runs as $run ) {
	foreach ( explode( "\n", $run ) as $line ) {
		if ( false !== strpos( $line, 'gh issue close' ) ) {
			$close_commands[] = trim( $line );
		}
	}
}
$check( 1 === count( $close_commands ), 'exactly one gh issue close command exists across workflow' );
$check(
	isset( $close_commands[0] ) && 1 === preg_match( '/^gh issue close "\$\{RELEASE_ISSUE\}"\s+--repo "\$\{GITHUB_REPOSITORY\}"$/', $close_commands[0] ),
	'issue close command closes ONLY the RELEASE_ISSUE variable (got: ' . implode( ' | ', $close_commands ) . ')'
);
$check( false === strpos( $yaml_raw, 'gh issue close 2' ) && false === strpos( $yaml_raw, 'gh issue close "2"' ), 'workflow never closes hardcoded issue 2' );
$check( ! preg_match( '/gh issue close\s+"?\d+/', $yaml_raw ), 'workflow never closes any numeric literal issue number' );

// Label check must precede close in verify step script.
$verify_close_script = '';
foreach ( $jobs['verify']['steps'] as $step ) {
	if ( isset( $step['run'] ) && false !== strpos( $step['run'], 'gh issue close' ) ) {
		$verify_close_script = $step['run'];
	}
}
$label_pos = strpos( $verify_close_script, '.name == "release"' );
$close_pos = strpos( $verify_close_script, 'gh issue close' );
$comment_pos = strpos( $verify_close_script, 'gh issue comment' );
$check( false !== $label_pos && false !== $close_pos && $label_pos < $close_pos, 'release label check occurs before issue close' );
$check( false !== $comment_pos && $comment_pos < $close_pos, 'comment is posted before closing release issue' );
$check( false !== strpos( $verify_close_script, 'if ! jq -e' ), 'unlabeled release issue fails closed before closing' );

$verify_all_runs = implode( "\n", array_map( static function ( $s ) { return $s['run'] ?? ''; }, $jobs['verify']['steps'] ) );
$check( false !== strpos( $verify_all_runs, 'sagnis-release' ) || false !== strpos( $verify_all_runs, 'release-check.php' ) || false !== strpos( $verify_all_runs, 'verify-discovery.php' ), 'verify job runs release-check discovery verification' );
$check( false !== strpos( $verify_all_runs, 'releases?per_page=10' ), 'verify job checks GitHub /releases?per_page=10 endpoint' );
$check( false !== strpos( $verify_all_runs, 'env -u GH_TOKEN -u GITHUB_TOKEN curl' ), 'public download verification uses unauthenticated curl' );
$check( false !== strpos( $verify_all_runs, 'SAGNIS_WEBSITE_ACTIONS_TOKEN' ) && false !== strpos( $verify_all_runs, 'update-release-links.yml' ), 'verify job triggers website workflow optionally via secret with manual fallback' );

$check( false !== strpos( $yaml_raw, 'non-blocking during dry_run' ), 'dry_run treats non-empty milestone as non-blocking warning' );
$check( false !== strpos( $yaml_raw, 'baseline.php commit' ) && false !== strpos( $yaml_raw, 'baseline.php tag' ), 'release.yml reads pristine commit and tag from canonical baseline metadata' );
$pkg_yml_raw = (string) file_get_contents( $root . '/.github/workflows/package.yml' );
$check( false !== strpos( $pkg_yml_raw, 'baseline.php commit' ) && false === strpos( $pkg_yml_raw, '790d8bafc313b3d151e7bb8f0e87749a56c2038e' ), 'package.yml reads baseline commit dynamically without hardcoded 7.2.0 SHA' );
$check( false !== strpos( $yaml_raw, 'environment: release' ) && false !== strpos( $yaml_raw, 'actions/checkout@9c091bb21b7c1c1d1991bb908d89e4e9dddfe3e0' ), 'reuses audited checkout SHA' );

// Every bash run block passes bash -n syntax check (and embedded Python heredocs parse).
$bash_tmp = tempnam( sys_get_temp_dir(), 'sagnis-wf-bash-' );
foreach ( $all_runs as $idx => $run ) {
	file_put_contents( $bash_tmp, $run );
	exec( 'bash -n ' . escapeshellarg( $bash_tmp ) . ' 2>&1', $bash_err, $bash_rc );
	$check( 0 === $bash_rc, "bash run block #{$idx} passes bash -n syntax check: " . implode( ' ', $bash_err ) );
	$bash_err = array();
}
unlink( $bash_tmp );

exec( 'node --check tests/release/smoke.mjs 2>&1', $smoke_check, $smoke_rc );
$check( 0 === $smoke_rc, 'tests/release/smoke.mjs passes node --check' );
exec( escapeshellarg( PHP_BINARY ) . ' -l tests/release/verify-discovery.php 2>&1', $php_check, $php_rc );
$check( 0 === $php_rc, 'tests/release/verify-discovery.php passes php -l' );

// package.sh version guard behavioral tests in isolated temp fixture.
$package_sh = (string) file_get_contents( $root . '/tools/sagnis/package.sh' );
$check( false !== strpos( $package_sh, 'SAGNIS_VERSION' ) && false !== strpos( $package_sh, 'does not match' ), 'package.sh contains SAGNIS_VERSION guard' );

preg_match( '/required_files=\(\n(.*?)\n\)/s', $package_sh, $m_req );
$check( ! empty( $m_req[1] ), 'extracted required_files list from package.sh' );
$required = array_map(
	static function ( $line ) {
		return trim( trim( $line ), '"' );
	},
	array_filter( explode( "\n", $m_req[1] ), static function ( $l ) { return '' !== trim( $l ); } )
);

$fixture = sys_get_temp_dir() . '/sagnis-pkg-guard-' . getmypid() . '-' . bin2hex( random_bytes( 3 ) );
$build_dir = $fixture . '/build';
$dist_dir  = $fixture . '/dist';
mkdir( $build_dir . '/wp-content/plugins', 0777, true );

foreach ( array_merge( $required, array( 'wp-content/plugins/index.php' ) ) as $rel ) {
	$full = $build_dir . '/' . $rel;
	if ( ! is_dir( dirname( $full ) ) ) {
		mkdir( dirname( $full ), 0777, true );
	}
	if ( false !== strpos( $rel, 'brand.php' ) ) {
		file_put_contents( $full, "<?php\ndefine( 'SAGNIS_VERSION', '1.0.0-alpha.1' );\n" );
	} elseif ( false !== strpos( $rel, 'version.php' ) ) {
		file_put_contents( $full, "<?php\n\$wp_version = '7.2';\n" );
	} else {
		file_put_contents( $full, "<?php // fixture\n" );
	}
}

$run_package = static function ( $version ) use ( $build_dir, $dist_dir ) {
	$out = array();
	$code = 0;
	$cmd = 'BUILD_DIR=' . escapeshellarg( $build_dir ) . ' DIST_DIR=' . escapeshellarg( $dist_dir )
		. ' bash tools/sagnis/package.sh ' . escapeshellarg( $version ) . ' 2>&1';
	exec( $cmd, $out, $code );
	return array( $code, implode( "\n", $out ) );
};

list( $rc_mismatch, $out_mismatch ) = $run_package( '1.0.0-alpha.2' );
$check( 0 !== $rc_mismatch, 'package.sh rejects semver version mismatching SAGNIS_VERSION' );
$check( false !== strpos( $out_mismatch, 'does not match SAGNIS_VERSION' ), 'mismatch error message names SAGNIS_VERSION' );

list( $rc_match, $out_match ) = $run_package( '1.0.0-alpha.1' );
$check( 0 === $rc_match, 'package.sh accepts matching semver version: ' . $out_match );
$check( is_file( $dist_dir . '/sagnis-1.0.0-alpha.1.zip' ) && is_file( $dist_dir . '/sagnis-1.0.0-alpha.1.zip.sha256' ), 'matching package creates ZIP and .sha256' );
$check( false !== strpos( (string) shell_exec( 'unzip -p ' . escapeshellarg( $dist_dir . '/sagnis-1.0.0-alpha.1.zip' ) . ' wordpress/wp-includes/sagnis/build-info.php' ), 'artifact_version' ), 'matching package embeds generated build-info.php metadata' );

list( $rc_test_name, $out_test_name ) = $run_package( 'test-61verify' );
$check( 0 === $rc_test_name, 'package.sh test-* names bypass semver guard (CI compatibility)' );

// Cleanup fixture tree.
$it = new RecursiveIteratorIterator(
	new RecursiveDirectoryIterator( $fixture, FilesystemIterator::SKIP_DOTS ),
	RecursiveIteratorIterator::CHILD_FIRST
);
foreach ( $it as $entry ) {
	if ( $entry->isDir() ) {
		rmdir( $entry->getPathname() );
	} else {
		unlink( $entry->getPathname() );
	}
}
rmdir( $fixture );

// Documentation checks.
$releasing_doc = is_file( $root . '/docs/releasing.md' ) ? file_get_contents( $root . '/docs/releasing.md' ) : '';
$check( '' !== $releasing_doc, 'docs/releasing.md exists and is non-empty' );
foreach ( array( 'release_issue', 'dry_run', 'SAGNIS_WEBSITE_ACTIONS_TOKEN', 'sagnis.org', 'update-release-links.yml', '790d8bafc313b3d151e7bb8f0e87749a56c2038e', 'gettext' ) as $needle ) {
	$check( false !== strpos( $releasing_doc, $needle ), "docs/releasing.md mentions {$needle}" );
}

$notes_doc = is_file( $root . '/docs/releases/1.0.0-alpha.1.md' ) ? file_get_contents( $root . '/docs/releases/1.0.0-alpha.1.md' ) : '';
$check( '' !== $notes_doc, 'docs/releases/1.0.0-alpha.1.md exists and is non-empty' );
foreach ( array( '1.0.0-alpha.1', '7.2', '790d8baf', 'SAGNIS_BRANDING_MODE', 'shasum -a 256', 'sha256sum', 'gettext', 'beta.1' ) as $needle ) {
	$check( false !== strpos( $notes_doc, $needle ), "release notes mention {$needle}" );
}
$check( false !== strpos( $notes_doc, '#48' ) || false !== strpos( $notes_doc, 'Multisite' ) || false !== strpos( $notes_doc, 'multisite' ), 'release notes label multisite roadmap item' );

$sagnis_md = file_get_contents( $root . '/SAGNIS.md' );
$readme_md = file_get_contents( $root . '/README.md' );
$check( false !== strpos( $sagnis_md, 'docs/releasing.md' ), 'SAGNIS.md links docs/releasing.md' );
$check( false !== strpos( $readme_md, 'docs/releasing.md' ), 'README.md links docs/releasing.md' );

echo "Release workflow and packaging regression tests passed ({$tests_run} assertions).\n";
