#!/usr/bin/env node
/**
 * Native verification for Sagnis #275 routing/debug drop-ins:
 *  - ePHPm db-wordpress drop-in inside the real ePHPm server binary (embedded SQLite bridge).
 *  - FluxDB routing drop-in on native MySQL 8.4 and MariaDB 11.4 Docker engines (partitioned datasets).
 *
 * WP Debug Toolkit (paid proprietary package) is handled via documentation/source boundary notes on the issue
 * (not executed without a genuine package); HyperDB/LudicrousDB/Query Monitor results are linked from #228.
 *
 * Usage: node tests/sagnis/issue275-native.mjs --suite=ephpm|fluxdb|all --zip=dist/sagnis-test.zip --report=<path>
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import crypto from 'node:crypto';
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..', '..');
const args = process.argv.slice(2);
const getOpt = (n, d = '') => {
	const eq = args.find((a) => a.startsWith(`--${n}=`));
	return eq ? eq.slice(n.length + 3) : d;
};
const suite = getOpt('suite', 'all');
const zipPath = path.resolve(getOpt('zip', path.join(repoRoot, 'dist', 'sagnis-test.zip')));
const reportPath = getOpt('report', '/tmp/issue275-report.json');
const onlyScenario = getOpt('only', '');
const ADMIN_PASS = 'AdminPass-12345678';
const EPHPM_VERSION = '0.21.1';
const EPHPM_PHP_TAG = '8.3.37';
const EPHPM_DROPIN_COMMIT = 'e50d3561df2551c2c7903c463a3adddf0d6d30ce';
const FLUXDB_COMMIT = 'cd87d48edfe70734e5c8f1803e087ff5f0ffd679';
const log = (m) => console.log(`[issue275] ${m}`);

function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => { const p = srv.address().port; srv.close(() => resolve(p)); });
	});
}

function sleep(ms) { return new Promise((r) => setTimeout(r, ms)); }

function download(url, dest) {
	execFileSync('curl', ['-fsSL', '--retry', '3', url, '-o', dest], { stdio: ['ignore', 'pipe', 'pipe'] });
}

function sha256File(p) { return crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex'); }

function mysqlAdmin(payload) {
	const r = spawnSync('php', [path.join(__dirname, 'issue228-db-admin.php'), JSON.stringify(payload)], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
	if (r.status !== 0) throw new Error(`mysqlAdmin failed: ${r.stderr}`);
	return JSON.parse(r.stdout);
}

function sqliteFileSnapshot(dbFile) {
	const script = `$f = $argv[1]; if (!is_file($f)) { echo json_encode(['missing'=>true]); exit; } $p = new PDO('sqlite:' . $f); $p->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION); $t = $p->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN); $ic = $p->query('PRAGMA integrity_check')->fetchAll(PDO::FETCH_COLUMN); $wp = array_values(array_filter($t, fn($x) => str_starts_with($x, 'wp_'))); $opts = array_values(array_filter($wp, fn($x) => str_ends_with($x, 'options'))); $bn = []; foreach ($opts as $o) { $v = $p->query("SELECT option_value FROM \\"$o\\" WHERE option_name='blogname'")->fetchColumn(); $bn[$o] = $v !== false ? $v : null; } $markers = []; foreach (array_values(array_filter($wp, fn($x) => str_ends_with($x, 'posts'))) as $pt) { $rows = $p->query("SELECT post_title FROM \\"$pt\\" WHERE post_title LIKE 'S275 %MARKER_POST' ORDER BY post_title")->fetchAll(PDO::FETCH_COLUMN); if ($rows) $markers[$pt] = $rows; } $blogs = in_array('wp_blogs', $wp) ? $p->query('SELECT blog_id, domain, path FROM wp_blogs ORDER BY blog_id')->fetchAll(PDO::FETCH_ASSOC) : []; echo json_encode(['all_tables'=>$t, 'engine_tables'=>array_values(array_diff($t, $wp)), 'wp_tables'=>$wp, 'wp_table_count'=>count($wp), 'options_tables'=>$opts, 'blogname_by_options'=>$bn, 'marker_posts_by_table'=>$markers, 'blogs'=>$blogs, 'integrity_check'=>$ic]);`;
	const r = spawnSync('php', ['-r', script, dbFile], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
	try { return JSON.parse(r.stdout); } catch { return { parse_error: true, raw: r.stdout.slice(-300), err: r.stderr.slice(-300) }; }
}

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(24).toString('hex');
	const lines = [
		'<?php',
		`$table_prefix = 'wp_';`,
		`define('DB_NAME', ${JSON.stringify(cfg.dbName)});`,
		`define('DB_USER', ${JSON.stringify(cfg.dbUser)});`,
		`define('DB_PASSWORD', ${JSON.stringify(cfg.dbPass)});`,
		`define('DB_HOST', ${JSON.stringify(cfg.dbHost)});`,
		`define('DB_CHARSET', 'utf8mb4');`,
		`define('DB_COLLATE', 'utf8mb4_unicode_ci');`,
		`define('WP_DEBUG', true);`,
		`define('WP_DEBUG_LOG', true);`,
		`define('WP_DEBUG_DISPLAY', false);`,
		`define('SAVEQUERIES', true);`,
		`define('AUTOMATIC_UPDATER_DISABLED', true);`,
		`define('WP_AUTO_UPDATE_CORE', false);`,
		`define('DISABLE_WP_CRON', true);`,
	];
	if (cfg.ephmAutoload) lines.push(`define('EPHPM_DB_AUTOLOAD', ${JSON.stringify(cfg.ephmAutoload)});`);
	if (cfg.legacyWidth0) lines.push(`define('SAGNIS_SITE_TABLE_WIDTH', 0);`);
	lines.push(
		`define('AUTH_KEY', '${salt()}');`, `define('SECURE_AUTH_KEY', '${salt()}');`, `define('LOGGED_IN_KEY', '${salt()}');`, `define('NONCE_KEY', '${salt()}');`,
		`define('AUTH_SALT', '${salt()}');`, `define('SECURE_AUTH_SALT', '${salt()}');`, `define('LOGGED_IN_SALT', '${salt()}');`, `define('NONCE_SALT', '${salt()}');`,
		`/* That's all, stop editing! Happy publishing. */`,
		`if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }`,
		`require_once ABSPATH . 'wp-settings.php';`,
		'',
	);
	fs.writeFileSync(path.join(wpDir, 'wp-config.php'), lines.join('\n'));
}

function dedupeWidthConst(wpDir) {
	const p = path.join(wpDir, 'wp-config.php');
	const lines = fs.readFileSync(p, 'utf8').split('\n');
	let seen = false;
	const out = lines.filter((l) => {
		if (/define\(\s*'SAGNIS_SITE_TABLE_WIDTH'\s*,/.test(l)) {
			if (seen) return false;
			seen = true;
		}
		return true;
	});
	fs.writeFileSync(p, out.join('\n'));
}

function removeWidthConst(wpDir) {
	const p = path.join(wpDir, 'wp-config.php');
	const c = fs.readFileSync(p, 'utf8').replace(/^[ \t]*define\(\s*'SAGNIS_SITE_TABLE_WIDTH'\s*,\s*0\s*\);\s*\r?\n/gm, '');
	fs.writeFileSync(p, c);
}

function installCommonMuAndProbe(wpDir, token, hookLogFile) {
	const muDir = path.join(wpDir, 'wp-content', 'mu-plugins');
	fs.mkdirSync(muDir, { recursive: true });
	fs.writeFileSync(path.join(muDir, 's275-auth.php'), `<?php
define( 'S275_PROBE_TOKEN', ${JSON.stringify(token)} );
define( 'S275_HOOK_LOG_FILE', ${JSON.stringify(hookLogFile)} );
`);
	fs.writeFileSync(path.join(muDir, 's275-hooks.php'), `<?php
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( in_array( $host, array( '127.0.0.1', 'localhost' ), true ) ) { return $pre; }
	return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array( 'content-type' => 'application/json' ), 'body' => wp_json_encode( array( 'plugins' => array(), 'themes' => array(), 'no_update' => array(), 'available_translations' => array(), 'translations' => array(), 'offers' => array() ) ), 'cookies' => array() );
}, 999, 3 );
add_action( 'plugins_loaded', static function () {
	global $wpdb;
	@file_put_contents( S275_HOOK_LOG_FILE, json_encode( array( 'hook' => 'plugins_loaded_done', 'width_const' => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? SAGNIS_SITE_TABLE_WIDTH : null, 'wpdb_options' => isset( $wpdb ) ? $wpdb->options : null ) ) . "\\n", FILE_APPEND );
}, 999 );
add_action( 'wp_before_install_schema', static function () {
	@file_put_contents( S275_HOOK_LOG_FILE, json_encode( array( 'hook' => 'wp_before_install_schema' ) ) . "\\n", FILE_APPEND );
}, 1 );
add_action( 'wp_install', static function () {
	@file_put_contents( S275_HOOK_LOG_FILE, json_encode( array( 'hook' => 'wp_install' ) ) . "\\n", FILE_APPEND );
}, 1 );
`);
	fs.copyFileSync(path.join(__dirname, 'issue275-probe.php'), path.join(wpDir, 'wp-content', 's275-probe.php'));
}

async function httpGetText(url, timeoutMs = 30000) {
	try {
		const r = await fetch(url, { redirect: 'manual', signal: AbortSignal.timeout(timeoutMs) });
		return { status: r.status, body: await r.text(), location: r.headers.get('location') || null };
	} catch (e) {
		return { error: String(e && e.message || e), status: 0, body: '' };
	}
}

async function waitHttpUp(base, tokenPath = '/wp-login.php') {
	for (let i = 0; i < 80; i++) {
		const r = await httpGetText(base + tokenPath, 4000);
		if (r.status > 0) return true;
		await sleep(300);
	}
	return false;
}

async function runBrowserInstall(base) {
	const r0 = await httpGetText(`${base}/wp-admin/install.php`, 60000);
	const out = { step0_status: r0.status, step0_excerpt: (r0.body || '').replace(/<style[\s\S]*?<\/style>/gi, ' ').replace(/<script[\s\S]*?<\/script>/gi, ' ').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(-900), step0_error: r0.error || null };
	if (r0.status === 200) {
		const bodyParams = new URLSearchParams({
			weblog_title: 'S275 Network', user_name: 'admin', admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS,
			admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress',
		});
		try {
			const r2 = await fetch(`${base}/wp-admin/install.php?step=2`, {
				method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' },
				body: bodyParams.toString(), redirect: 'manual', signal: AbortSignal.timeout(180000),
			});
			const txt = await r2.text();
			out.step2_status = r2.status;
			out.step2_success = txt.includes('Sagnis has been installed') || txt.includes('Success!');
			const dm = txt.match(/<div class="wp-die-message">([\s\S]*?)<\/div>/);
			out.step2_die_message = dm ? dm[1].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 600) : null;
			out.step2_excerpt = txt.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 400);
		} catch (e) {
			out.step2_error = String(e && e.message || e);
		}
	}
	return out;
}

function makeProbeRunner(env, baseRef) {
	return async function runProbe(action, extra = {}, label = '') {
		const tag = label || `${action}-${Date.now()}`;
		const pf = path.join(env.envDir, `payload-${tag}-${crypto.randomBytes(3).toString('hex')}.json`);
		fs.writeFileSync(pf, JSON.stringify({ action, admin_pass: ADMIN_PASS, ...extra }));
		const url = `${baseRef.base}/wp-content/s275-probe.php`;
		try {
			const r = await fetch(url, {
				method: 'POST',
				headers: { 'X-S275-Token': env.token, 'X-S275-Payload-File': pf, 'Content-Type': 'application/octet-stream' },
				body: '{}',
				redirect: 'manual',
				signal: AbortSignal.timeout(180000),
			});
			const txt = await r.text();
			const idx = txt.indexOf('===S275JSON===');
			if (idx !== -1) {
				try {
					const parsed = JSON.parse(txt.slice(idx + '===S275JSON==='.length).trim());
					parsed._http_status = r.status;
					if (!parsed.completed) parsed._pre_json_html_excerpt = txt.slice(Math.max(0, idx - 6000), idx).replace(/<style[\s\S]*?<\/style>/gi, ' ').replace(/<script[\s\S]*?<\/script>/gi, ' ').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(-900);
					return parsed;
				} catch (e) {
					return { result_parse_error: e.message, http_status: r.status, raw_tail: txt.slice(-600) };
				}
			}
			return { result_missing: true, http_status: r.status, raw_tail: txt.slice(-600) };
		} catch (e) {
			return { fetch_error: String(e && e.message || e) };
		}
	};
}

function summarizeLifecycle(entry) {
	const fi = entry.inspect_after_install || {};
	const st = fi.state || {};
	const legacy = !!entry.expect_legacy;
	const expP1 = legacy ? 'wp_' : 'wp_00001_';
	const expP2 = legacy ? 'wp_2_' : 'wp_00002_';
	const routingOk = fi.completed === true && st.is_multisite === true && st.prefix === expP1 && st.get_blog_prefix_1 === expP1 && st.get_blog_prefix_2 === expP2;
	const installOk = entry.install_kind === 'browser'
		? !!(entry.browser_install && entry.browser_install.step2_success)
		: !!(entry.install_probe && entry.install_probe.install_ret_url && !entry.install_probe.install_exception);
	const c2 = entry.site2_creation || {};
	const c2ok = c2.create_blog_result && typeof c2.create_blog_result === 'number' && c2.ms_is_switched_after_restore === false && (c2.site2_info?.prefix === expP2);
	const rs = entry.roles_and_switch || {};
	const rolesOk = rs.completed === true && rs.shared_users_table === true && rs.ms_is_switched_after === false && rs.admin_auth_ok_after === true && rs.roles_info && rs.roles_info['1']?.user_can_manage_options === true && rs.roles_info['2']?.user_can_manage_options === false && rs.roles_info['1']?.is_user_member_of_blog === true && rs.roles_info['2']?.is_user_member_of_blog === true;
	const su = entry.schema_upgrade || {};
	const schemaBaseOk = su.completed === true && su.dbDelta_create && !su.dbDelta_create.exc && !su.dbDelta_create.last_error && su.dbDelta_add_column && !su.dbDelta_add_column.exc && su.delta_columns && su.delta_columns.includes('extra_col') && su.make_db_current_silent && !su.make_db_current_silent.exc && !su.make_db_current_silent.last_error && su.wp_upgrade_per_site && su.wp_upgrade_per_site['1'] && !su.wp_upgrade_per_site['1'].exc && !su.wp_upgrade_per_site['1'].last_error;
	const deltaRerunNonBlockingDrift = su.dbDelta_idempotent_rerun && !su.dbDelta_idempotent_rerun.exc && !(su.dbDelta_idempotent_rerun.ret && Object.keys(su.dbDelta_idempotent_rerun.ret).length === 0);
	const del = entry.delete_site || {};
	const delOk = del.completed === true && !del.delete_exception && !(del.blogs_after || []).some((b) => Number(b.blog_id) === 2) && del.site1_blogname_after != null;
	const logOk = !!(fi.logging && fi.logging.savequeries_const === true && fi.logging.queries_added_by_3_explicit_sql_queries === 3 && !fi.last_php_error);
	const out = { routingOk, installOk, c2ok, rolesOk, schemaBaseOk, deltaRerunNonBlockingDrift: !!deltaRerunNonBlockingDrift, delOk, logOk, loggingQueriesCount: fi.logging ? fi.logging.queries_logged_count : null, loggingQueriesAddedBy3: fi.logging ? fi.logging.queries_added_by_3_explicit_sql_queries : null };
	entry.lifecycle_flags = out;
	if (!installOk || !routingOk || !c2ok || !rolesOk || !schemaBaseOk || !delOk || !logOk) {
		entry.overall_classification = 'needs_review';
	} else {
		entry.overall_classification = 'verified_compatible';
		if (out.deltaRerunNonBlockingDrift) {
			entry.non_blocking_findings = (entry.non_blocking_findings || []).concat( [ 'confirmed_non_blocking_defect: dbDelta() identical rerun repeats column type change on custom delta table (type string normalization, e.g. bigint vs bigint(20) unsigned); table and columns created/altered correctly, last_error empty, wp_upgrade() and make_db_current_silent() clean.' ] );
		}
	}
	return entry.overall_classification;
}

async function runLifecycleOverHttp(env, runProbe, entry, site2ExpectedDataset, site1ExpectedDataset) {
	entry.inspect_after_install = await runProbe('inspect');
	entry.site2_creation = await runProbe('create_site2', { path: '/sub2/', blog_title: 'S275 Site Two' });
	entry.roles_and_switch = await runProbe('roles_and_switch');
	entry.schema_upgrade = await runProbe('schema_upgrade');
	entry.delete_site = await runProbe('delete_site', { blog_id: 2 });
	// Keep dataset summary if drop-in sets $wpdb->dataset (FluxDB).
	if (site2ExpectedDataset !== undefined || site1ExpectedDataset !== undefined) {
		entry.dataset_summary = {
			expected_site1: site1ExpectedDataset || null,
			expected_site2: site2ExpectedDataset || null,
			observed_inspect_routing: entry.inspect_after_install.query_routing || null,
		};
	}
	// Front-end HTTP check of site 2 before deletion? Deletion already ran above — check before deletion instead:
	// (Reordered below in caller: runSite2FrontEndCheck is invoked between roles/schema and delete_site by callers.)
	summarizeLifecycle(entry);
}

async function main() {
	const report = {
		ticket: 275,
		suite,
		started_at: new Date().toISOString(),
		zip_sha256: sha256File(zipPath),
		host_php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		ephpm: null,
		fluxdb: null,
	};
	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's275-native-'));
	const cacheDir = path.join(os.tmpdir(), 'sagnis-plugins-cache');
	fs.mkdirSync(cacheDir, { recursive: true });

	function readHookLog(hookLogFile) {
		if (!fs.existsSync(hookLogFile)) return [];
		return fs.readFileSync(hookLogFile, 'utf8').trim().split('\n').filter(Boolean).map((l) => { try { return JSON.parse(l); } catch { return l; } });
	}

	function scanDebugLog(wpDir) {
		const dbg = path.join(wpDir, 'wp-content', 'debug.log');
		if (!fs.existsSync(dbg)) return { exists: false, db_errors: [], fatal_lines: [] };
		const lines = fs.readFileSync(dbg, 'utf8').split('\n');
		return {
			exists: true,
			db_errors: lines.filter((l) => l.includes('WordPress database error')).slice(0, 20),
			fatal_lines: lines.filter((l) => /Fatal error|Uncaught|Parse error/i.test(l)).slice(0, 20),
			php_warnings_count: lines.filter((l) => l.includes('PHP Warning')).length,
			tail_lines: lines.slice(-15),
		};
	}

	// ---------------- ePHPm suite ----------------
	if (suite === 'ephpm' || suite === 'all') {
		// 1. Download official ePHPm binary for this platform/arch + SHA256SUMS verification.
		const archTag = process.arch === 'arm64' ? 'aarch64' : 'x86_64';
		const platTag = process.platform === 'darwin' ? 'macos' : 'linux';
		const assetName = `ephpm-v${EPHPM_VERSION}+php${EPHPM_PHP_TAG}-${platTag}-${archTag}.tar.gz`;
		const binCache = path.join(cacheDir, assetName);
		const baseUrl = `https://github.com/ephpm/ephpm/releases/download/v${EPHPM_VERSION}`;
		if (!fs.existsSync(binCache)) download(`${baseUrl}/${encodeURIComponent(assetName).replace(/%2B/g, '+')}`, binCache);
		// Also fetch via literal URL encoding for '+' if needed.
		if (!fs.existsSync(binCache)) download(`${baseUrl}/${assetName.replace(/\+/g, '%2B')}`, binCache);
		const sumsFile = path.join(cacheDir, `ephpm-v${EPHPM_VERSION}-SHA256SUMS`);
		if (!fs.existsSync(sumsFile)) download(`${baseUrl}/SHA256SUMS`, sumsFile);
		const expectedSha = fs.readFileSync(sumsFile, 'utf8').split('\n').map((l) => l.trim().split(/\s+/)).find((p) => p[1] === assetName)?.[0];
		const actualSha = sha256File(binCache);
		const ephpmExtract = path.join(workRoot, 'ephpm-bin');
		fs.mkdirSync(ephpmExtract, { recursive: true });
		execFileSync('tar', ['xzf', binCache, '-C', ephpmExtract]);
		const ephpmBin = path.join(ephpmExtract, `ephpm-v${EPHPM_VERSION}+php${EPHPM_PHP_TAG}-${platTag}-${archTag}`, 'ephpm');
		const ephpmBinVersion = execFileSync(ephpmBin, ['--version'], { encoding: 'utf8' }).trim();

		// 2. ePHPm db-wordpress drop-in package.
		const pkgTar = path.join(cacheDir, `ephpm-db-wordpress-${EPHPM_DROPIN_COMMIT}.tar.gz`);
		if (!fs.existsSync(pkgTar)) download(`https://codeload.github.com/ephpm/db-wordpress/tar.gz/${EPHPM_DROPIN_COMMIT}`, pkgTar);
		const pkgExtract = fs.mkdtempSync(path.join(os.tmpdir(), 's275-ephm-pkg-'));
		execFileSync('tar', ['xzf', pkgTar, '-C', pkgExtract]);
		const pkgDir = path.join(pkgExtract, `db-wordpress-${EPHPM_DROPIN_COMMIT}`);
		const dropinVersion = (fs.readFileSync(path.join(pkgDir, 'dropin', 'db.php'), 'utf8').match(/Version:\s*([^\n*]+)/) || [])[1]?.trim();

		report.ephpm = {
			binary_version: ephpmBinVersion,
			release_tag: `v${EPHPM_VERSION}+php${EPHPM_PHP_TAG}-${platTag}-${archTag}`,
			binary_asset_sha256: actualSha,
			binary_sha256_matches_official_sums: expectedSha === actualSha,
			dropin_package: 'ephpm/db-wordpress',
			dropin_package_commit: EPHPM_DROPIN_COMMIT,
			dropin_archive_sha256: sha256File(pkgTar),
			dropin_header_version: dropinVersion,
			scenarios: {},
		};

		const scenarios = [
			{ id: 'browser-padded', install_kind: 'browser', legacyWidth0: false, expect_legacy: false },
			{ id: 'programmatic-padded', install_kind: 'programmatic', legacyWidth0: false, expect_legacy: false },
			{ id: 'browser-legacy-width0', install_kind: 'browser', legacyWidth0: true, expect_legacy: true },
			{ id: 'programmatic-legacy-width0', install_kind: 'programmatic', legacyWidth0: true, expect_legacy: true },
		].filter((s) => !onlyScenario || s.id === onlyScenario);

		for (const spec of scenarios) {
			log(`ePHPm scenario ${spec.id} starting`);
			const envDir = path.join(workRoot, `ephpm-${spec.id}`);
			fs.mkdirSync(envDir, { recursive: true });
			execFileSync('unzip', ['-q', zipPath, '-d', envDir]);
			const wpDir = path.join(envDir, 'wordpress');
			const pluginDst = path.join(wpDir, 'wp-content', 'plugins', 'db-wordpress');
			fs.cpSync(pkgDir, pluginDst, { recursive: true });
			fs.copyFileSync(path.join(pluginDst, 'dropin', 'db.php'), path.join(wpDir, 'wp-content', 'db.php'));

			// Composer-equivalent PSR-4 autoloader for EPHPM_DB_AUTOLOAD.
			const vendorDir = path.join(envDir, 'vendor');
			fs.mkdirSync(vendorDir, { recursive: true });
			const autoloadPath = path.join(vendorDir, 'autoload.php');
			fs.writeFileSync(autoloadPath, `<?php
spl_autoload_register( static function ( $cls ) {
	$prefix = 'Ephpm\\\\Db\\\\WordPress\\\\';
	if ( 0 === strncmp( $cls, $prefix, strlen( $prefix ) ) ) {
		$rel = substr( $cls, strlen( $prefix ) );
		$file = ${JSON.stringify(path.join(pluginDst, 'src'))} . '/' . str_replace( '\\\\', '/', $rel ) . '.php';
		if ( is_file( $file ) ) { require_once $file; }
	}
} );
`);

			const dbFile = path.join(envDir, 'embedded.sqlite');
			writeWpConfig(wpDir, { dbName: 'ephpm', dbUser: 'ephpm', dbPass: '', dbHost: 'localhost', ephpmAutoload: autoloadPath, legacyWidth0: spec.legacyWidth0 });
			const token = crypto.randomBytes(24).toString('hex');
			const hookLogFile = path.join(envDir, 'hooks.jsonl');
			installCommonMuAndProbe(wpDir, token, hookLogFile);

			let proc = null;
			let port = null;
			let wirePort = null;
			const baseRef = { base: '' };
			const startServer = async () => {
				if (!port) port = await findFreePort();
				if (!wirePort) wirePort = await findFreePort();
				const tomlPath = path.join(envDir, 'ephpm.toml');
				fs.writeFileSync(tomlPath, `[server]
listen = "127.0.0.1:${port}"
document_root = "${wpDir}"

[db.sqlite]
path = "${dbFile}"

[db.sqlite.proxy]
mysql_listen = "127.0.0.1:${wirePort}"

[kv.redis_compat]
enabled = false

[php]
opcache_validate_timestamps = true
`);
				const logStream = fs.openSync(path.join(envDir, 'ephpm-serve.log'), 'a');
				proc = spawn(ephpmBin, ['serve', '--config', tomlPath, '-l', `127.0.0.1:${port}`], { cwd: envDir, stdio: ['ignore', logStream, logStream] });
				baseRef.base = `http://127.0.0.1:${port}`;
				const up = await waitHttpUp(baseRef.base);
				return up;
			};
			const stopServer = async () => {
				if (!proc) return;
				const p = proc;
				proc = null;
				try { p.kill('SIGTERM'); } catch {}
				await new Promise((resolve) => {
					const t = setTimeout(() => { try { p.kill('SIGKILL'); } catch {} resolve(); }, 8000);
					p.once('exit', () => { clearTimeout(t); resolve(); });
				});
			};

			const runProbe = makeProbeRunner({ envDir, token }, baseRef);
			const entry = { mode: `${spec.install_kind} install on ePHPm serve (${spec.expect_legacy ? 'legacy SAGNIS_SITE_TABLE_WIDTH=0' : 'Sagnis default padded'})`, install_kind: spec.install_kind, expect_legacy: spec.expect_legacy };

			try {
				const up = await startServer();
				entry.server_reachable_initial = up;
				if (!up) throw new Error('ePHPm server did not become reachable');
				if (spec.install_kind === 'browser') {
					entry.browser_install = await runBrowserInstall(baseRef.base);
				} else {
					entry.install_probe = await runProbe('install_programmatic', { define_installing: true });
				}
				dedupeWidthConst(wpDir);
				// Lifecycle via HTTP.
				entry.inspect_after_install = await runProbe('inspect');
				entry.site2_creation = await runProbe('create_site2', { path: '/sub2/', blog_title: 'S275 Site Two' });
				entry.roles_and_switch = await runProbe('roles_and_switch');
				entry.schema_upgrade = await runProbe('schema_upgrade');
				// Front-end HTTP check for site 2 before deleting it.
				if (entry.site2_creation.create_blog_result && typeof entry.site2_creation.create_blog_result === 'number') {
					const front = await httpGetText(`${baseRef.base}/sub2/`, 30000);
					entry.site2_front_end = { status: front.status, has_site2_title: front.body.includes('S275 Site Two'), excerpt: front.body.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300) };
				}
				entry.delete_site = await runProbe('delete_site', { blog_id: 2 });
				await stopServer();

				// Ground-truth physical SQLite file inspection while server is stopped.
				entry.physical_sqlite_after_lifecycle = sqliteFileSnapshot(dbFile);

				if (spec.expect_legacy) {
					removeWidthConst(wpDir);
					entry.legacy_const_removed_from_config = true;
					await startServer();
					entry.inspect_after_width_const_removal = await runProbe('inspect');
					entry.site3_after_width_const_removal = await runProbe('create_site2', { path: '/sub3/', blog_title: 'S275 Site Three' });
					await stopServer();
					entry.physical_sqlite_after_site3 = sqliteFileSnapshot(dbFile);
				}

				summarizeLifecycle(entry);
				// Fold physical table-drop verification into overall check.
				const phys = entry.physical_sqlite_after_lifecycle;
				const expectedSite1Options = spec.expect_legacy ? 'wp_options' : 'wp_00001_options';
				entry.physical_verification = {
					wp_tables_after: phys.wp_tables || null,
					only_site1_options_table_remains: JSON.stringify(phys.options_tables || []) === JSON.stringify([expectedSite1Options]),
					no_unpadded_site1_options_stray_on_padded: !spec.expect_legacy && !(phys.wp_tables || []).includes('wp_options'),
					site1_options_only_expected: (phys.options_tables || []).length === 1 && phys.options_tables[0] === expectedSite1Options,
					marker_posts_left_after_delete: phys.marker_posts_by_table || {},
					blogs_after: phys.blogs || null,
					integrity_check_ok: JSON.stringify(phys.integrity_check || []) === JSON.stringify(['ok']),
					engine_tables: phys.engine_tables || null,
				};
				entry.hook_events_summary = {
					wp_before_install_schema_count: readHookLog(hookLogFile).filter((h) => h && h.hook === 'wp_before_install_schema').length,
					wp_install_count: readHookLog(hookLogFile).filter((h) => h && h.hook === 'wp_install').length,
					plugins_loaded_samples: readHookLog(hookLogFile).filter((h) => h && h.hook === 'plugins_loaded_done').slice(0, 4),
				};
				entry.debug_log_summary = scanDebugLog(wpDir);
				if (entry.overall_classification !== 'needs_review') {
					const pvOk = entry.physical_verification.site1_options_only_expected && entry.physical_verification.integrity_check_ok && !Object.keys(entry.physical_verification.marker_posts_left_after_delete).length && !entry.debug_log_summary.db_errors.length;
					if (!pvOk) entry.overall_classification = 'needs_review';
				}
			} catch (e) {
				entry.harness_error = String(e && e.stack || e);
				await stopServer();
			} finally {
				await stopServer();
			}
			report.ephpm.scenarios[spec.id] = entry;
			log(`ePHPm scenario ${spec.id}: class=${entry.overall_classification} err=${entry.harness_error || 'none'} flags=${JSON.stringify(entry.lifecycle_flags || {})}`);
		}
	}

	// ---------------- FluxDB suite ----------------
	if (suite === 'fluxdb' || suite === 'all') {
		const pkgTar = path.join(cacheDir, `fluxdb-${FLUXDB_COMMIT}.tar.gz`);
		if (!fs.existsSync(pkgTar)) download(`https://codeload.github.com/AmphiBee/fluxdb/tar.gz/${FLUXDB_COMMIT}`, pkgTar);
		const pkgExtract = fs.mkdtempSync(path.join(os.tmpdir(), 's275-fluxdb-'));
		execFileSync('tar', ['xzf', pkgTar, '-C', pkgExtract]);
		const pkgDir = path.join(pkgExtract, `fluxdb-${FLUXDB_COMMIT}`);
		const fluxVersion = (fs.readFileSync(path.join(pkgDir, 'fluxdb.php'), 'utf8').match(/Version:\s*([^\n*]+)/) || [])[1]?.trim();

		// Start Docker MySQL 8.4 and MariaDB 11.4 containers (native CI Docker).
		const runTag = crypto.randomBytes(4).toString('hex');
		const containers = [];
		const cleanupContainers = () => { for (const c of containers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} } };
		process.on('SIGINT', () => { cleanupContainers(); process.exit(130); });
		process.on('SIGTERM', () => { cleanupContainers(); process.exit(143); });

		const engines = {};
		for (const eng of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
			const port = await findFreePort();
			const pass = crypto.randomBytes(10).toString('hex');
			const cname = `s275-flux-${eng.key}-${process.pid}`;
			const dr = spawnSync('docker', ['run', '-d', '--name', cname, '-e', `MYSQL_ROOT_PASSWORD=${pass}`, '-e', `MARIADB_ROOT_PASSWORD=${pass}`, '-p', `127.0.0.1:${port}:3306`, eng.image], { encoding: 'utf8' });
			if (dr.status !== 0) throw new Error(`docker run ${eng.image} failed: ${dr.stderr}`);
			containers.push(cname);
			engines[eng.key] = { key: eng.key, image: eng.image, port, pass, container: cname, host: '127.0.0.1' };
		}
		for (const eng of Object.values(engines)) {
			let ready = false;
			for (let i = 0; i < 90; i++) {
				try { const v = mysqlAdmin({ host: eng.host, port: eng.port, user: 'root', password: eng.pass, action: 'version' }); eng.version = v.version; ready = true; break; } catch {}
				await sleep(2000);
			}
			if (!ready) throw new Error(`Engine ${eng.key} never ready`);
			// Normalize global sql_mode to WordPress-compatible modes (matching #228; HyperDB-family routing classes manage dataset connections).
			const incompatible = new Set(['NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI', 'NO_BACKSLASH_ESCAPES']);
			const cur = mysqlAdmin({ host: eng.host, port: eng.port, user: 'root', password: eng.pass, action: 'scalar', sql: 'SELECT @@GLOBAL.sql_mode AS mode' }).rows[0].mode;
			const kept = (cur ? cur.split(',') : []).map((m) => m.trim()).filter((m) => m && !incompatible.has(m.toUpperCase()));
			mysqlAdmin({ host: eng.host, port: eng.port, user: 'root', password: eng.pass, action: 'scalar', sql: `SET GLOBAL sql_mode='${kept.join(',')}'` });
			eng.sql_mode_before = cur;
			eng.sql_mode_configured = kept.join(',');
			log(`FluxDB engine ${eng.key} ready: ${eng.version}`);
		}

		report.fluxdb = {
			dropin_package: 'AmphiBee/fluxdb (Packagist amphibee/fluxdb)',
			version: fluxVersion,
			commit: FLUXDB_COMMIT,
			archive_sha256: sha256File(pkgTar),
			engines: Object.fromEntries(Object.entries(engines).map(([k, v]) => [k, { image: v.image, version: v.version, sql_mode_before: v.sql_mode_before, sql_mode_configured: v.sql_mode_configured }])),
			scenarios: {},
		};

		const specs = [
			{ id: 'mysql-fluxdb-browser-padded', engine: 'mysql', install_kind: 'browser', legacyWidth0: false, expect_legacy: false },
			{ id: 'mariadb-fluxdb-browser-padded', engine: 'mariadb', install_kind: 'browser', legacyWidth0: false, expect_legacy: false },
			{ id: 'mysql-fluxdb-browser-legacy', engine: 'mysql', install_kind: 'browser', legacyWidth0: true, expect_legacy: true },
			{ id: 'mariadb-fluxdb-browser-legacy', engine: 'mariadb', install_kind: 'browser', legacyWidth0: true, expect_legacy: true },
			{ id: 'mysql-fluxdb-programmatic-padded', engine: 'mysql', install_kind: 'programmatic', legacyWidth0: false, expect_legacy: false },
		].filter((s) => !onlyScenario || s.id === onlyScenario);

		function physicalMysqlInventory(eng, dbNames) {
			const res = mysqlAdmin({ host: eng.host, port: eng.port, user: 'root', password: eng.pass, action: 'tables', schemas: dbNames });
			const out = {};
			for (const db of dbNames) {
				const all = res[db] || [];
				out[db] = all.filter((t) => !t.startsWith('_')); // exclude any internal non-WP if present (FluxDB uses no internal tables)
			}
			return out;
		}

		try {
			for (const spec of specs) {
				log(`FluxDB scenario ${spec.id} starting`);
				const eng = engines[spec.engine];
				const dbBase = `s275_${runTag}_${spec.id}`.replace(/[^a-z0-9_]/gi, '_').slice(0, 46);
				const dbNames = [dbBase + '_g', dbBase + '_s1', dbBase + '_b'];
				for (const db of dbNames) {
					mysqlAdmin({ host: eng.host, port: eng.port, user: 'root', password: eng.pass, action: 'drop_db', name: db });
					mysqlAdmin({ host: eng.host, port: eng.port, user: 'root', password: eng.pass, action: 'create_db', name: db });
				}

				const envDir = path.join(workRoot, spec.id);
				fs.mkdirSync(envDir, { recursive: true });
				execFileSync('unzip', ['-q', zipPath, '-d', envDir]);
				const wpDir = path.join(envDir, 'wordpress');
				const fluxPluginDst = path.join(wpDir, 'wp-content', 'plugins', 'fluxdb');
				fs.cpSync(pkgDir, fluxPluginDst, { recursive: true });
				fs.copyFileSync(path.join(fluxPluginDst, 'fluxdb', 'drop-ins', 'db.php'), path.join(wpDir, 'wp-content', 'db.php'));

				const port = await findFreePort();
				const base = `http://127.0.0.1:${port}`;
				writeWpConfig(wpDir, { dbName: dbNames[0], dbUser: 'root', dbPass: eng.pass, dbHost: `127.0.0.1:${eng.port}`, legacyWidth0: spec.legacyWidth0 });

				// Dataset routing config: global (8 shared tables), site1 (site 1 blog tables), blogs (all other sites).
				const cfgLines = [
					`<?php`,
					`$wpdb->charset = 'utf8mb4';`,
					`$wpdb->collate = 'utf8mb4_unicode_ci';`,
					`$wpdb->recheck_timeout = 0.1;`,
					`$wpdb->persistent = false;`,
					`$wpdb->allow_bail = false;`,
					`$wpdb->max_connections = 10;`,
					`$wpdb->check_tcp_responsiveness = false;`,
					`$wpdb->save_queries = true;`,
					`$wpdb->add_database( array( 'host' => '127.0.0.1', 'port' => ${eng.port}, 'user' => 'root', 'password' => ${JSON.stringify(eng.pass)}, 'name' => ${JSON.stringify(dbNames[0])}, 'dataset' => 'global', 'read' => 1, 'write' => 1 ) );`,
					`$wpdb->add_database( array( 'host' => '127.0.0.1', 'port' => ${eng.port}, 'user' => 'root', 'password' => ${JSON.stringify(eng.pass)}, 'name' => ${JSON.stringify(dbNames[1])}, 'dataset' => 'site1', 'read' => 1, 'write' => 1 ) );`,
					`$wpdb->add_database( array( 'host' => '127.0.0.1', 'port' => ${eng.port}, 'user' => 'root', 'password' => ${JSON.stringify(eng.pass)}, 'name' => ${JSON.stringify(dbNames[2])}, 'dataset' => 'blogs', 'read' => 1, 'write' => 1 ) );`,
					`$wpdb->add_callback( function ( $query, $wpdb ) {`,
					`	$table = isset( $wpdb->table ) ? (string) $wpdb->table : '';`,
					`	$base  = preg_quote( $wpdb->base_prefix, '/' );`,
					`	if ( preg_match( '/^' . $base . '(\\d+)_/', $table, $m ) ) { return ( (int) $m[1] === 1 ) ? 'site1' : 'blogs'; }`,
					`	if ( $wpdb->get_blog_prefix( 1 ) === $wpdb->base_prefix ) {`,
					`		$s1 = array( 'posts', 'postmeta', 'options', 'commentmeta', 'comments', 'links', 'terms', 'termmeta', 'term_taxonomy', 'term_relationships' );`,
					`		foreach ( $s1 as $s ) { if ( $table === $wpdb->base_prefix . $s ) { return 'site1'; } }`,
					`	}`,
					`	return 'global';`,
					`} );`,
					'',
				];
				fs.writeFileSync(path.join(wpDir, 'db-config.php'), cfgLines.join('\n'));

				const token = crypto.randomBytes(24).toString('hex');
				const hookLogFile = path.join(envDir, 'hooks.jsonl');
				installCommonMuAndProbe(wpDir, token, hookLogFile);

				const routerPath = path.join(envDir, 'router.php');
				fs.writeFileSync(routerPath, `<?php
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$root = ${JSON.stringify(wpDir)};
$realRoot = realpath($root);
$full = realpath($root . $path);
if (false !== $full && str_starts_with($full, $realRoot) && (is_file($full) || is_dir($full))) { return false; }
chdir($root);
require $root . '/index.php';
return true;
`);
				const serverLogStream = fs.openSync(path.join(envDir, 'php-server.log'), 'w');
				const srv = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', wpDir, routerPath], { cwd: wpDir, detached: true, stdio: ['ignore', serverLogStream, serverLogStream] });
				const baseRef = { base };
				const runProbe = makeProbeRunner({ envDir, token }, baseRef);
				const entry = { mode: `${spec.install_kind} install of FluxDB on ${eng.image} ${eng.version} with 3-dataset partitioning`, engine: eng.key, engine_version: eng.version, install_kind: spec.install_kind, expect_legacy: spec.expect_legacy, db_names: { global: dbNames[0], site1: dbNames[1], blogs: dbNames[2] } };

				try {
					const up = await waitHttpUp(base);
					entry.server_reachable_initial = up;
					if (!up) throw new Error('php -S server never became reachable');
					if (spec.install_kind === 'browser') {
						entry.browser_install = await runBrowserInstall(base);
					} else {
						entry.install_probe = await runProbe('install_programmatic', { define_installing: true });
					}
					dedupeWidthConst(wpDir);
					entry.physical_after_install = physicalMysqlInventory(eng, dbNames);
					entry.inspect_after_install = await runProbe('inspect');
					entry.site2_creation = await runProbe('create_site2', { path: '/sub2/', blog_title: 'S275 Site Two' });
					entry.physical_after_site2 = physicalMysqlInventory(eng, dbNames);
					entry.inspect_with_site2 = await runProbe('inspect');
					entry.roles_and_switch = await runProbe('roles_and_switch');
					entry.schema_upgrade = await runProbe('schema_upgrade');
					if (entry.site2_creation.create_blog_result && typeof entry.site2_creation.create_blog_result === 'number') {
						const front = await httpGetText(`${base}/sub2/`, 30000);
						entry.site2_front_end = { status: front.status, has_site2_title: front.body.includes('S275 Site Two'), excerpt: front.body.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 300) };
					}
					entry.delete_site = await runProbe('delete_site', { blog_id: 2 });
					entry.physical_after_delete = physicalMysqlInventory(eng, dbNames);

					if (spec.expect_legacy) {
						removeWidthConst(wpDir);
						entry.legacy_const_removed_from_config = true;
						entry.inspect_after_width_const_removal = await runProbe('inspect');
						entry.site3_after_width_const_removal = await runProbe('create_site2', { path: '/sub3/', blog_title: 'S275 Site Three' });
					}

					summarizeLifecycle(entry);
					// Physical dataset placement verification:
					const gTables = entry.physical_after_delete[dbNames[0]] || [];
					const s1Tables = entry.physical_after_delete[dbNames[1]] || [];
					const bTables = entry.physical_after_delete[dbNames[2]] || [];
					const expSite1Opts = spec.expect_legacy ? 'wp_options' : 'wp_00001_options';
					entry.physical_dataset_verification = {
						global_db_tables: gTables,
						site1_db_tables: s1Tables,
						blogs_db_tables_after_delete: bTables,
						global_has_expected_shared_tables_only: gTables.length >= 8 && gTables.length <= 9 && !gTables.some((t) => /^wp_\d+_/.test(t)) && gTables.includes('wp_users') && gTables.includes('wp_sitemeta') && gTables.includes('wp_blogs') && !gTables.includes(expSite1Opts) && !gTables.some((t) => t.endsWith('posts') || t.endsWith('postmeta')),
						site1_db_has_expected_options_table: s1Tables.includes(expSite1Opts),
						site2_tables_dropped_from_blogs_db: !bTables.some((t) => t.includes('00002') || t === 'wp_2_posts' || t === 'wp_2_options'),
					};
					const qr = (entry.inspect_with_site2 && entry.inspect_with_site2.query_routing) || {};
					entry.query_routing_verification = {
						observed: qr,
						expected: { site1_dataset: 'site1', site2_dataset: 'blogs', global_dataset: 'global', site1_db: dbNames[1], site2_db: dbNames[2], global_db: dbNames[0] },
						all_match: qr.dataset_for_site1_options === 'site1' && qr.dataset_for_site2_options === 'blogs' && qr.dataset_for_shared_users === 'global' && qr.db_for_site1_options === dbNames[1] && qr.db_for_site2_options === dbNames[2] && qr.db_for_shared_users === dbNames[0],
					};
					entry.hook_events_summary = {
						wp_before_install_schema_count: readHookLog(hookLogFile).filter((h) => h && h.hook === 'wp_before_install_schema').length,
						wp_install_count: readHookLog(hookLogFile).filter((h) => h && h.hook === 'wp_install').length,
					};
					entry.debug_log_summary = scanDebugLog(wpDir);
					const srvLogP = path.join(envDir, 'php-server.log');
					entry.php_server_log_tail = fs.existsSync(srvLogP) ? fs.readFileSync(srvLogP, 'utf8').split('\n').slice(-25) : [];
					if (entry.overall_classification !== 'needs_review') {
						const pv = entry.physical_dataset_verification;
						if (!pv.site1_db_has_expected_options_table || !pv.global_has_expected_shared_tables_only || !pv.site2_tables_dropped_from_blogs_db || entry.debug_log_summary.db_errors.length || !entry.query_routing_verification.all_match) {
							entry.overall_classification = 'needs_review';
						}
					}
				} catch (e) {
					entry.harness_error = String(e && e.stack || e);
				} finally {
					try { process.kill(-srv.pid, 'SIGKILL'); } catch {}
					try { srv.kill('SIGKILL'); } catch {}
				}
				report.fluxdb.scenarios[spec.id] = entry;
				log(`FluxDB scenario ${spec.id}: class=${entry.overall_classification} flags=${JSON.stringify(entry.lifecycle_flags || {})}`);
			}
		} finally {
			cleanupContainers();
		}
	}

	report.finished_at = new Date().toISOString();
	fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
	fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
	log(`Report written: ${reportPath}`);
	let needsReview = 0;
	if (report.ephpm) { for (const v of Object.values(report.ephpm.scenarios)) { if (v.overall_classification === 'needs_review' || v.harness_error) needsReview++; } }
	if (report.fluxdb) { for (const v of Object.values(report.fluxdb.scenarios)) { if (v.overall_classification === 'needs_review' || v.harness_error) needsReview++; } }
	if (needsReview > 0) { log(`FAILING: ${needsReview} scenario(s) need review`); process.exit(2); }
}

main().catch((err) => { console.error(err && err.stack || err); process.exit(1); });
