<?php
/**
 * Regression tests for rollout-branch release automation (#73, #104).
 * Runs without npm install (before npm ci in package.yml).
 */

$root = dirname( __DIR__, 2 );
chdir( $root );
$tests_run = 0;
$fail = static function ( $message ) {
	fwrite( STDERR, "FAIL: {$message}\n" );
	exit( 1 );
};
$check = static function ( $condition, $message ) use ( &$tests_run, $fail ) {
	$tests_run++;
	if ( ! $condition ) { $fail( $message ); }
};

$workflow_path = $root . '/.github/workflows/release.yml';
$check( is_file( $workflow_path ), 'release.yml exists' );
$yaml_raw = (string) file_get_contents( $workflow_path );
$ruby_script = 'require "yaml"; require "json"; doc = YAML.load(File.read(ARGV[0])); doc["on"] = doc.delete(true) if doc.is_a?(Hash) && doc.key?(true); STDOUT.write(JSON.generate(doc));';
exec( 'ruby -ryaml -rjson -e ' . escapeshellarg( $ruby_script ) . ' ' . escapeshellarg( $workflow_path ) . ' 2>&1', $json_out, $parse_rc );
$wf = json_decode( implode( "\n", $json_out ), true );
$check( 0 === $parse_rc && is_array( $wf ), 'release.yml parses with Ruby Psych' );

$on_key = array_key_exists( 'on', $wf ) ? 'on' : true;
$check( array( 'workflow_dispatch' ) === array_keys( $wf[ $on_key ] ), 'manual workflow_dispatch only' );
$inputs = $wf[ $on_key ]['workflow_dispatch']['inputs'] ?? array();
$check( true === ( $inputs['version']['required'] ?? false ), 'base version input required' );
$check( true === ( $inputs['release_issue']['required'] ?? false ), 'release_issue required' );
$check( ! array_key_exists( 'prerelease', $inputs ), 'legacy prerelease input removed; derived from branch' );
$check( false === ( $inputs['dry_run']['default'] ?? null ) && 'boolean' === $inputs['dry_run']['type'], 'dry_run boolean default false' );
$check( 'MVP' === ( $inputs['check_milestone']['default'] ?? '' ), 'check_milestone defaults MVP' );
$check( 'auto' === ( $inputs['stage']['default'] ?? '' ), 'stage defaults auto' );
$check( array() === $wf['permissions'], 'top-level permissions empty' );
$check( false === $wf['concurrency']['cancel-in-progress'], 'release runs never cancel in progress' );

$jobs = $wf['jobs'];
$check( isset( $jobs['build'], $jobs['publish'], $jobs['verify'] ), 'build/publish/verify jobs present' );
foreach ( $jobs as $job_name => $job ) {
	foreach ( ( $job['steps'] ?? array() ) as $step ) {
		if ( isset( $step['uses'] ) ) {
			$check( 1 === preg_match( '/^actions\/[A-Za-z0-9_.-]+@[0-9a-f]{40}$/', (string) $step['uses'] ), "{$job_name} action SHA pinned" );
		}
	}
	$perms = $job['permissions'] ?? array();
	if ( isset( $perms['issues'] ) ) {
		$check( 'verify' === $job_name && 'write' === $perms['issues'], 'issues:write only on verify' );
	}
}
$check( 'write' === $jobs['verify']['permissions']['issues'] && 'read' === $jobs['verify']['permissions']['contents'], 'verify least permissions' );
$check( 'release' === $jobs['publish']['environment'] && 'write' === $jobs['publish']['permissions']['contents'], 'publish protected release environment' );
$build_if = (string) $jobs['build']['if'];
foreach ( array( 'refs/heads/main', 'refs/heads/alpha', 'refs/heads/beta', 'refs/heads/stable' ) as $branch_ref ) {
	$check( false !== strpos( $build_if, $branch_ref ), "build job allows workflow ref {$branch_ref}" );
}
$check( false !== strpos( (string) $jobs['publish']['if'], '!inputs.dry_run' ) && false !== strpos( (string) $jobs['verify']['if'], '!inputs.dry_run' ), 'publish and verify skipped on dry run' );

$all_runs = array();
$draft_create_guarded = false;
$artifact_upload_always = false;
$release_delete_guarded = true;
foreach ( $jobs as $job_name => $job ) {
	$job_if = (string) ( $job['if'] ?? '' );
	foreach ( ( $job['steps'] ?? array() ) as $step ) {
		$run = (string) ( $step['run'] ?? '' );
		$step_if = (string) ( $step['if'] ?? '' );
		if ( '' !== $run ) { $all_runs[] = $run; }
		if ( false !== strpos( $run, 'gh release create' ) ) {
			$draft_create_guarded = false !== strpos( $job_if . ' ' . $step_if, '!inputs.dry_run' ) && false !== strpos( $run, '--draft' );
		}
		if ( isset( $step['uses'] ) && false !== strpos( (string) $step['uses'], 'actions/upload-artifact@' ) && 'build' === $job_name ) {
			$artifact_upload_always = false === strpos( $step_if, '!inputs.dry_run' );
		}
		if ( false !== strpos( $run, 'gh release delete' ) ) {
			$release_delete_guarded = $release_delete_guarded && false !== strpos( $run, 'isDraft' ) && false !== strpos( $job_if . ' ' . $step_if, '!inputs.dry_run' );
		}
	}
}
$check( $draft_create_guarded, 'draft creation guarded by dry_run=false and --draft' );
$check( $artifact_upload_always, 'workflow artifact uploaded during dry runs' );
$check( $release_delete_guarded, 'draft deletion checks isDraft and dry_run' );
$check( false !== strpos( $yaml_raw, 'Official non-dry-run releases are forbidden from main' ), 'non-dry-run release from main rejected' );
$check( false === strpos( $yaml_raw, 'inputs.prerelease' ), 'workflow never reads obsolete inputs.prerelease' );
foreach ( array( 'CHANNEL="alpha"', 'CHANNEL="beta"', 'CHANNEL="stable"', 'PRERELEASE_BOOL="true"', 'PRERELEASE_BOOL="false"' ) as $map_fragment ) {
	$check( false !== strpos( $yaml_raw, $map_fragment ), "channel mapping includes {$map_fragment}" );
}
$check( false !== strpos( $yaml_raw, 'ARTIFACT_VERSION="${VERSION}-build.${BUILD_ID}"' ) && false !== strpos( $yaml_raw, 'ARTIFACT_VERSION="${VERSION}"' ), 'pre-stable build tag vs plain stable tag mapping' );

$close_commands = array();
foreach ( $all_runs as $run ) {
	foreach ( explode( "\n", $run ) as $line ) {
		if ( false !== strpos( $line, 'gh issue close' ) ) { $close_commands[] = trim( $line ); }
	}
}
$check( 1 === count( $close_commands ) && $close_commands[0] === 'gh issue close "${RELEASE_ISSUE}" --repo "${GITHUB_REPOSITORY}"', 'exactly one close command closes only RELEASE_ISSUE' );
$check( ! preg_match( '/gh issue close\s+"?\d+/', $yaml_raw ), 'no literal issue close commands' );
$close_script = '';
foreach ( $jobs['verify']['steps'] as $step ) {
	if ( false !== strpos( $step['run'] ?? '', 'gh issue close' ) ) { $close_script = $step['run']; }
}
$check( strpos( $close_script, '.name == "release"' ) < strpos( $close_script, 'gh issue close' ), 'release label check precedes close' );
$check( strpos( $close_script, 'gh issue comment' ) < strpos( $close_script, 'gh issue close' ), 'comment precedes close' );

$verify_runs = implode( "\n", array_map( static fn( $s ) => $s['run'] ?? '', $jobs['verify']['steps'] ) );
$check( false !== strpos( $verify_runs, 'env -u GH_TOKEN -u GITHUB_TOKEN curl' ), 'public verification uses anonymous curl' );
$check( false !== strpos( $verify_runs, 'releases/tags/${TAG}' ) && false === strpos( $verify_runs, 'releases?per_page=10' ), 'verify checks exact published tag, not global releases ranking' );
$check( false !== strpos( $verify_runs, 'verify-discovery.php' ) && false !== strpos( $verify_runs, '"${CHANNEL}"' ), 'verify runs exact-channel discovery helper' );
$check( false !== strpos( $yaml_raw, 'inputs[channel]' ) && false !== strpos( $yaml_raw, 'inputs[tag]' ) && false !== strpos( $yaml_raw, 'inputs[version]' ), 'website dispatch passes channel, full tag and base version' );
$check( false !== strpos( $yaml_raw, 'baseline.php commit' ) && false !== strpos( $yaml_raw, 'baseline.php version' ), 'release workflow uses canonical baseline metadata' );
$check( false !== strpos( $yaml_raw, 'build-info.php' ) && false !== strpos( $yaml_raw, 'docs/releases/${VERSION}.md' ), 'package verifies build-info and uses base notes file' );
$check( false === strpos( $yaml_raw, 'grep -Eq "^\\$wp_version' ) && false !== strpos( $yaml_raw, 'version_php' ) || false !== strpos( $yaml_raw, 'VERSION_PHP_TMP' ), 'release archive wp_version check uses PHP parser instead of broken shell dollar escaping' );

$pkg_yml = (string) file_get_contents( $root . '/.github/workflows/package.yml' );
foreach ( array( 'main', 'alpha', 'beta', 'stable' ) as $branch ) {
	$check( false !== strpos( $pkg_yml, "- {$branch}\n" ), "package.yml triggers on {$branch}" );
}

// Untagged Draft tag semantics: targetCommitish checked pre-publish, tag ref peeled only after publish.
$draft_verify_run = '';
$draft_create_run = '';
$publish_run = '';
foreach ( $jobs['build']['steps'] as $step ) {
	if ( false !== strpos( $step['name'] ?? '', 'Verify draft assets' ) ) { $draft_verify_run = (string) $step['run']; }
	if ( false !== strpos( $step['name'] ?? '', 'Create or safely refresh draft' ) ) { $draft_create_run = (string) $step['run']; }
}
foreach ( $jobs['publish']['steps'] as $step ) { $publish_run .= "\n" . (string) ( $step['run'] ?? '' ); }
$check( false !== strpos( $draft_verify_run, 'targetCommitish' ) && false === strpos( $draft_verify_run, 'git/ref/tags' ), 'Draft verification uses targetCommitish and does not require nonexistent tag ref' );
$check( false !== strpos( $draft_create_run, 'resolve_target_commit' ) && false !== strpos( $draft_create_run, '.targetCommitish' ), 'Draft reuse handles untagged Draft targetCommitish' );
$edit_pos = strpos( $publish_run, 'gh release edit' );
$tag_ref_pos = strpos( $publish_run, 'git/ref/tags' );
$check( false !== $edit_pos && false !== $tag_ref_pos && $edit_pos < $tag_ref_pos, 'publish peels tag ref only after publishing Draft' );

// Every bash block passes bash -n, and embedded Python heredocs compile.
$tmp_bash = tempnam( sys_get_temp_dir(), 'sagnis-wf104-bash-' );
foreach ( $all_runs as $idx => $run ) {
	file_put_contents( $tmp_bash, $run );
	exec( 'bash -n ' . escapeshellarg( $tmp_bash ) . ' 2>&1', $err, $rc );
	$check( 0 === $rc, "bash block {$idx} syntax OK " . implode( ' ', $err ) );
	$err = array();
	if ( preg_match_all( "/python3 .*?<<'PY'\n(.*?)\n\\s*PY/s", $run, $matches ) ) {
		foreach ( $matches[1] as $py_code ) {
			// YAML common indentation leaves Python code aligned; trim common leading whitespace per line safely with textwrap.dedent.
			$code_file = tempnam( sys_get_temp_dir(), 'sagnis-wf104-py-' ) . '.py';
			$runner = 'import sys,textwrap,base64; open(sys.argv[1],"w").write(textwrap.dedent(base64.b64decode("' . base64_encode( $py_code ) . '").decode()))';
			exec( 'python3 -c ' . escapeshellarg( $runner ) . ' ' . escapeshellarg( $code_file ), $po, $prc );
			exec( 'python3 -m py_compile ' . escapeshellarg( $code_file ) . ' 2>&1', $pe, $rc2 );
			$check( 0 === $rc2, "embedded Python syntax OK: " . implode( ' ', $pe ) );
			unlink( $code_file );
		}
	}
}
unlink( $tmp_bash );
exec( 'node --check tests/release/smoke.mjs 2>&1', $sc, $src );
$check( 0 === $src, 'smoke.mjs syntax OK' );
exec( 'php -l tests/release/verify-discovery.php 2>&1', $pc, $prc );
$check( 0 === $prc, 'verify-discovery.php syntax OK' );

// package.sh behavioral tests on isolated fixture with base brand version.
$pkg_sh = (string) file_get_contents( $root . '/tools/sagnis/package.sh' );
$check( false !== strpos( $pkg_sh, 'must not contain channel/prerelease suffixes' ), 'package.sh explicitly rejects suffix versions' );
preg_match( '/required_files=\(\n(.*?)\n\)/s', $pkg_sh, $m );
$required = array_filter( array_map( static fn( $line ) => trim( trim( $line ), '"' ), explode( "\n", $m[1] ) ) );
$fixture = sys_get_temp_dir() . '/sagnis-pkg104-' . getmypid();
$build_dir = $fixture . '/build';
$dist_dir  = $fixture . '/dist';
foreach ( array_merge( $required, array( 'wp-content/plugins/index.php' ) ) as $rel ) {
	$full = $build_dir . '/' . $rel;
	if ( ! is_dir( dirname( $full ) ) ) { mkdir( dirname( $full ), 0777, true ); }
	if ( 'wp-includes/sagnis/brand.php' === $rel ) {
		file_put_contents( $full, "<?php\ndefine( 'SAGNIS_VERSION', '1.0.0' );\n" );
	} elseif ( 'wp-includes/version.php' === $rel ) {
		file_put_contents( $full, "<?php\n\$wp_version = '7.2';\n" );
	} else {
		file_put_contents( $full, "<?php\n" );
	}
}
$run_pkg = static function ( $version, $extra_env = '' ) use ( $build_dir, $dist_dir ) {
	$out = array();
	exec( $extra_env . ' BUILD_DIR=' . escapeshellarg( $build_dir ) . ' DIST_DIR=' . escapeshellarg( $dist_dir ) . ' bash tools/sagnis/package.sh ' . escapeshellarg( $version ) . ' 2>&1', $out, $code );
	return array( $code, implode( "\n", $out ) );
};
list( $rc_mismatch, $out_mismatch ) = $run_pkg( '1.0.1' );
$check( 0 !== $rc_mismatch && false !== strpos( $out_mismatch, 'does not match SAGNIS_VERSION' ), 'base mismatch rejected' );
list( $rc_suffix ) = $run_pkg( '1.0.0-alpha.1' );
$check( 0 !== $rc_suffix, '-alpha suffix rejected by package.sh' );
list( $rc_wrong_build_base ) = $run_pkg( '1.0.1-build.20261223142500' );
$check( 0 !== $rc_wrong_build_base, 'build tag with wrong base rejected' );
list( $rc_base ) = $run_pkg( '1.0.0' );
$check( 0 === $rc_base && is_file( $dist_dir . '/sagnis-1.0.0.zip' ), 'plain base package succeeds' );
list( $rc_build ) = $run_pkg( '1.0.0-build.20261223142500', 'SAGNIS_BUILD_CHANNEL=alpha' );
$zip = $dist_dir . '/sagnis-1.0.0-build.20261223142500.zip';
$check( 0 === $rc_build && is_file( $zip ) && is_file( $zip . '.sha256' ), 'full build package and checksum created' );
$tmp_info = tempnam( sys_get_temp_dir(), 'bi104-' ) . '.php';
file_put_contents( $tmp_info, shell_exec( 'unzip -p ' . escapeshellarg( $zip ) . ' wordpress/wp-includes/sagnis/build-info.php' ) );
$info = include $tmp_info;
unlink( $tmp_info );
$check( '1.0.0-build.20261223142500' === ( $info['artifact_version'] ?? '' ) && '20261223142500' === ( $info['build_id'] ?? '' ) && 'alpha' === ( $info['channel_origin'] ?? '' ), 'packaged build-info matches artifact/build/channel' );
list( $rc_test ) = $run_pkg( 'test-104verify' );
$check( 0 === $rc_test, 'non-semver CI test label remains allowed' );

$it = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $fixture, FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
foreach ( $it as $entry ) { $entry->isDir() ? rmdir( $entry->getPathname() ) : unlink( $entry->getPathname() ); }
rmdir( $fixture );

$releasing_doc = (string) file_get_contents( $root . '/docs/releasing.md' );
foreach ( array( 'release_issue', 'dry_run', 'SAGNIS_WEBSITE_ACTIONS_TOKEN', 'sagnis.org', 'update-release-links.yml', '790d8bafc313b3d151e7bb8f0e87749a56c2038e', 'gettext', 'check_milestone=alpha.2' ) as $needle ) {
	$check( false !== strpos( $releasing_doc, $needle ), "releasing doc mentions {$needle}" );
}
$notes_doc = (string) file_get_contents( $root . '/docs/releases/1.0.0.md' );
$check( '' !== $notes_doc && ! is_file( $root . '/docs/releases/1.0.0-alpha.1.md' ), 'base 1.0.0 release notes exist and legacy alpha.1 draft removed' );
foreach ( array( '1.0.0', '7.2', '790d8baf', 'SAGNIS_BRANDING_MODE', 'shasum -a 256', 'sha256sum', 'gettext', 'sagnis-admin' ) as $needle ) {
	$check( false !== strpos( $notes_doc, $needle ), "release notes mention {$needle}" );
}

echo "Rollout release workflow and packaging tests passed ({$tests_run} assertions).\n";
