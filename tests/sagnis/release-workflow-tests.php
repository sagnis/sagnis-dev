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
$check( array( 'auto', 'beta' ) === ( $inputs['stage']['options'] ?? array() ) && false === strpos( $yaml_raw, '- rc' ) && false === strpos( $yaml_raw, '"${STAGE}" != "rc"' ), 'rc stage option and logic removed from release.yml (stages alpha/beta/stable only)' );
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

// #93 signing, 4-asset contract, and signing-secret isolation.
$build_json_str   = json_encode( $jobs['build'] );
$verify_json_str  = json_encode( $jobs['verify'] );
$mirror_json_str  = json_encode( $jobs['mirror-metadata'] ?? array() );
$publish_json_str = json_encode( $jobs['publish'] );
$check( false === strpos( (string) $build_json_str, 'SAGNIS_RELEASE_SIGNING_KEY' ), 'signing secret absent from build job' );
$check( false === strpos( (string) $verify_json_str, 'SAGNIS_RELEASE_SIGNING_KEY' ), 'signing secret absent from verify job' );
$check( false === strpos( (string) $mirror_json_str, 'SAGNIS_RELEASE_SIGNING_KEY' ), 'signing secret absent from mirror-metadata job' );
$check( false === strpos( $yaml_raw, '--trusted-keys' ), 'release.yml never overrides pinned trusted public keys' );

$signing_secret_steps = 0;
foreach ( $jobs as $jname => $job ) {
	foreach ( ( $job['steps'] ?? array() ) as $step ) {
		$sjson = json_encode( $step );
		if ( false !== strpos( (string) $sjson, 'SAGNIS_RELEASE_SIGNING_KEY' ) ) {
			++$signing_secret_steps;
			$check( 'publish' === $jname, 'SAGNIS_RELEASE_SIGNING_KEY referenced only inside publish job' );
			$step_run = (string) ( $step['run'] ?? '' );
			$check( false !== strpos( $step_run, 'umask 077' ) && false !== strpos( $step_run, 'chmod 0600' ) && false !== strpos( $step_run, 'trap cleanup_key EXIT' ), 'signing step enforces 0600 key file and EXIT trap cleanup' );
			$check( false !== strpos( $step_run, '--key="${KEY_FILE}"' ) && false === strpos( $step_run, 'set -x' ), 'key passed by 0600 file path and shell xtrace disabled' );
		}
	}
}
$check( 1 === $signing_secret_steps, 'exactly one step in release.yml handles SAGNIS_RELEASE_SIGNING_KEY' );
$check( 'release' === ( $jobs['publish']['environment'] ?? '' ) && ! isset( $jobs['mirror-metadata']['environment'] ), 'only publish requires protected release environment approval among signing/mirror jobs' );

$upload_pos = strpos( $publish_run, 'gh release upload' );
$check( false !== $upload_pos && false !== $edit_pos && $upload_pos < $edit_pos, 'signed manifest and pointer uploaded to Draft before publish flips draft=false' );
$check( false !== strpos( $publish_run, '"channel-pointer.json"' ) && false !== strpos( $publish_run, '"manifest.json"' ) && false !== strpos( $publish_run, 'Expected 4 downloaded draft assets' ), 'publish verifies exact 4-asset Draft and download-back byte equality (cmp)' );
$check( false !== strpos( $publish_run, 'sign-manifest.php' ) && false !== strpos( $publish_run, '--prior-url="https://sagnis.org/updates/channels/${CHANNEL}.json"' ) && false !== strpos( $publish_run, 'update-metadata/${CHANNEL}-latest.json' ), 'publish fetches prior signed pointers from website and mirror for verified sequence/yank carry-over' );
$check( false !== strpos( $publish_run, 'sign-manifest.php' ) && false !== strpos( $publish_run, '--prior-url' ), 'publish prior pointers verified by PHP helper with pinned public keys' );

$verify_full_runs = implode( "\n", array_map( static fn( $s ) => $s['run'] ?? '', $jobs['verify']['steps'] ) );
$check( false !== strpos( $verify_full_runs, '"manifest.json"' ) && false !== strpos( $verify_full_runs, '"channel-pointer.json"' ), 'verify anonymously downloads manifest.json and channel-pointer.json' );
$check( substr_count( $verify_full_runs, 'verify-envelope.php' ) >= 2, 'verify runs verify-envelope.php for both manifest and pointer' );
$check( false !== strpos( $verify_full_runs, 'verify-discovery.php' ) && false !== strpos( $verify_full_runs, '"1"' ), 'verify runs discovery helper with expect_signed=1' );
$mirror_runs = implode( "\n", array_map( static fn( $s ) => $s['run'] ?? '', $jobs['mirror-metadata']['steps'] ?? array() ) );
$check( false !== strpos( $mirror_runs, 'update-metadata-mirror.php' ) && false !== strpos( $mirror_runs, 'gh release download "${TAG}"' ) && false === strpos( $mirror_runs, 'gh release upload "${TAG}"' ), 'mirror-metadata copies from published official release and never modifies official product assets' );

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

// #93 companion signing/backfill/refresh workflows: parse YAML, pin actions, check secret scope and bash -n.
$parse_extra_wf = static function ( $file ) use ( $check, $root, $ruby_script ) {
	$path = $root . '/.github/workflows/' . $file;
	$check( is_file( $path ), "{$file} exists" );
	exec( 'ruby -ryaml -rjson -e ' . escapeshellarg( $ruby_script ) . ' ' . escapeshellarg( $path ) . ' 2>&1', $out, $rc );
	$parsed = json_decode( implode( "\n", $out ), true );
	$check( 0 === $rc && is_array( $parsed ), "{$file} parses with Ruby Psych" );
	$on_k = array_key_exists( 'on', $parsed ) ? 'on' : true;
	$check( isset( $parsed[ $on_k ]['workflow_dispatch'] ), "{$file} is manually dispatchable" );
	$runs = array();
	$secret_steps = 0;
	foreach ( ( $parsed['jobs'] ?? array() ) as $jname => $job ) {
		foreach ( ( $job['steps'] ?? array() ) as $step ) {
			if ( isset( $step['uses'] ) ) {
				$check( 1 === preg_match( '/^actions\/[A-Za-z0-9_.-]+@[0-9a-f]{40}$/', (string) $step['uses'] ), "{$file} action SHA pinned in {$jname}" );
			}
			if ( isset( $step['run'] ) ) { $runs[] = (string) $step['run']; }
			if ( false !== strpos( (string) json_encode( $step ), 'SAGNIS_RELEASE_SIGNING_KEY' ) ) {
				++$secret_steps;
				$check( 'release' === ( $job['environment'] ?? '' ), "{$file} signing secret only in release-environment job {$jname}" );
				$sr = (string) $step['run'];
				$check( false !== strpos( $sr, 'umask 077' ) && false !== strpos( $sr, 'chmod 0600' ) && false !== strpos( $sr, 'trap cleanup_key EXIT' ), "{$file} 0600 key handling with EXIT trap" );
			}
		}
	}
	return array( $parsed, $runs, $secret_steps );
};

list( $bf_wf, $bf_runs_list, $bf_secret_steps ) = $parse_extra_wf( 'backfill-release-manifest.yml' );
$bf_on = array_key_exists( 'on', $bf_wf ) ? 'on' : true;
$check( true === ( $bf_wf[ $bf_on ]['workflow_dispatch']['inputs']['tag']['required'] ?? false ), 'backfill workflow requires tag input' );
$check( 1 === $bf_secret_steps && 'release' === ( $bf_wf['jobs']['backfill']['environment'] ?? '' ), 'backfill signing secret confined to protected release environment job' );
$bf_runs_all = implode( "\n", $bf_runs_list );
$check( false !== strpos( $bf_runs_all, 'backfill-release-manifest.php' ) && false !== strpos( $bf_runs_all, 'verify-envelope.php' ), 'backfill workflow runs backfill script and post-verify with pinned keys' );
$check( false === strpos( $bf_runs_all, 'gh release upload' ) && false === strpos( $bf_runs_all, 'gh release edit' ) && false === strpos( $bf_runs_all, 'gh release delete' ), 'backfill workflow shell never directly mutates official releases (mirror handled by immutable PHP uploader)' );

list( $rf_wf, $rf_runs_list, $rf_secret_steps ) = $parse_extra_wf( 'refresh-channel-pointers.yml' );
$rf_on = array_key_exists( 'on', $rf_wf ) ? 'on' : true;
$check( isset( $rf_wf[ $rf_on ]['schedule'] ), 'refresh workflow has optional schedule capability' );
$check( 1 === $rf_secret_steps && 'release' === ( $rf_wf['jobs']['refresh']['environment'] ?? '' ), 'refresh signing secret confined to protected release environment job' );
$rf_runs_all = implode( "\n", $rf_runs_list );
$check( false !== strpos( $rf_runs_all, 'refresh-channel-pointers.php' ) && false === strpos( $rf_runs_all, 'gh release create' ) && false === strpos( $rf_runs_all, 'gh release upload' ), 'refresh workflow shell creates no product releases and delegates mirror uploads to mirror uploader' );
$check( false !== strpos( $rf_runs_all, 'inputs[mode]=refresh' ) && false !== strpos( $rf_runs_all, '-f mode=refresh' ), 'refresh workflow dispatches website refresh mode' );

$tmp_extra_bash = tempnam( sys_get_temp_dir(), 'sagnis-wf93-bash-' );
foreach ( array_merge( $bf_runs_list, $rf_runs_list ) as $idx => $run ) {
	file_put_contents( $tmp_extra_bash, $run );
	exec( 'bash -n ' . escapeshellarg( $tmp_extra_bash ) . ' 2>&1', $err, $rc );
	$check( 0 === $rc, "companion workflow bash block {$idx} syntax OK " . implode( ' ', $err ) );
}
unlink( $tmp_extra_bash );

// Unit/behavioral tests for signing, verify CLI, mirror rules, backfill, and refresh with throwaway keys.
$tool_test_out = array();
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/tests/release/signed-metadata-tools-tests.php' ) . ' 2>&1', $tool_test_out, $tool_test_rc );
$check( 0 === $tool_test_rc, 'signed-metadata-tools-tests.php passed: ' . implode( "\n", $tool_test_out ) );
echo implode( "\n", $tool_test_out ) . "\n";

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
foreach ( array( 'release_issue', 'dry_run', 'SAGNIS_WEBSITE_ACTIONS_TOKEN', 'sagnis.org', 'update-release-links.yml', '790d8bafc313b3d151e7bb8f0e87749a56c2038e', 'gettext', 'check_milestone=alpha.2', 'manifest.json', 'channel-pointer.json', 'update-metadata', 'backfill-release-manifest.yml', 'refresh-channel-pointers.yml', 'v1.0.0-build.20261223202905', 'sagnis-primary-2026', 'stable-<line>' ) as $needle ) {
	$check( false !== strpos( $releasing_doc, $needle ), "releasing doc mentions {$needle}" );
}
$strategy_doc = (string) file_get_contents( $root . '/docs/versioning-and-release-strategy.md' );
foreach ( array( 'update-metadata', '<pointer-key>-latest.json', 'channel-pointer.json', 'backfill-release-manifest.yml', 'refresh-channel-pointers.yml', 'manifest.json' ) as $needle ) {
	$check( false !== strpos( $strategy_doc, $needle ), "strategy doc mentions {$needle}" );
}
$notes_doc = (string) file_get_contents( $root . '/docs/releases/1.0.0.md' );
$check( '' !== $notes_doc && ! is_file( $root . '/docs/releases/1.0.0-alpha.1.md' ), 'base 1.0.0 release notes exist and legacy alpha.1 draft removed' );
foreach ( array( '1.0.0', '7.2', '790d8baf', 'SAGNIS_BRANDING_MODE', 'shasum -a 256', 'sha256sum', 'gettext', 'sagnis-admin' ) as $needle ) {
	$check( false !== strpos( $notes_doc, $needle ), "release notes mention {$needle}" );
}

echo "Rollout release workflow and packaging tests passed ({$tests_run} assertions).\n";
