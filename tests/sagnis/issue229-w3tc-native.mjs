#!/usr/bin/env node
/**
 * Native MySQL/MariaDB verification of W3 Total Cache standard database cache driver — Sagnis #229.
 * Tests live database caching (`dbcache` enabled, engine `file`, `wp-content/db.php` drop-in active) on padded and legacy networks.
 * MSSQL legacy driver file checked for unmodified loadability + prefix method source boundary (live MSSQL tracked in #248).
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
const zipPath = path.resolve(getOpt('zip', path.join(repoRoot, 'dist', 'sagnis-test.zip')));
const reportPath = getOpt('report', '/tmp/issue229-report.json');
const onlyScenario = getOpt('only', '');
const W3TC_TAG = '2.11.1';
const W3TC_COMMIT = '099308dad956054e48f9ff43e8d39818ff387c1d';
const ADMIN_PASS = 'AdminPass-12345678';
const log = (m) => console.log(`[issue229] ${m}`);

function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => { const p = srv.address().port; srv.close(() => resolve(p)); });
	});
}
function sleep(ms) { return new Promise((r) => setTimeout(r, ms)); }
function sha256File(p) { return crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex'); }
function mysqlAdmin(payload) {
	const r = spawnSync('php', [path.join(__dirname, 'issue228-db-admin.php'), JSON.stringify(payload)], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
	if (r.status !== 0) throw new Error(`mysqlAdmin failed: ${r.stderr}`);
	return JSON.parse(r.stdout);
}

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(24).toString('hex');
	const lines = [
		'<?php',
		`$table_prefix = 'wp_';`,
		`define('DB_NAME', ${JSON.stringify(cfg.dbName)});`,
		`define('DB_USER', 'root');`,
		`define('DB_PASSWORD', ${JSON.stringify(cfg.dbPass)});`,
		`define('DB_HOST', ${JSON.stringify(`127.0.0.1:${cfg.dbPort}`)});`,
		`define('DB_CHARSET', 'utf8mb4');`,
		`define('DB_COLLATE', 'utf8mb4_unicode_ci');`,
		`define('WP_DEBUG', true);`,
		`define('WP_DEBUG_LOG', true);`,
		`define('WP_DEBUG_DISPLAY', false);`,
		`define('SAVEQUERIES', false);`,
		`define('AUTOMATIC_UPDATER_DISABLED', true);`,
		`define('WP_AUTO_UPDATE_CORE', false);`,
		`define('DISABLE_WP_CRON', true);`,
	];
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
		if (/define\(\s*'SAGNIS_SITE_TABLE_WIDTH'\s*,/.test(l)) { if (seen) return false; seen = true; }
		return true;
	});
	fs.writeFileSync(p, out.join('\n'));
}

function removeWidthConst(wpDir) {
	const p = path.join(wpDir, 'wp-config.php');
	const c = fs.readFileSync(p, 'utf8').replace(/^[ \t]*define\(\s*'SAGNIS_SITE_TABLE_WIDTH'\s*,\s*0\s*\);\s*\r?\n/gm, '');
	fs.writeFileSync(p, c);
}

async function httpGet(url, timeoutMs = 30000) {
	try {
		const r = await fetch(url, { redirect: 'manual', signal: AbortSignal.timeout(timeoutMs) });
		return { status: r.status, body: await r.text() };
	} catch (e) { return { status: 0, body: '', error: String(e && e.message || e) }; }
}

async function waitHttpUp(base) {
	for (let i = 0; i < 80; i++) {
		const r = await httpGet(base + '/wp-login.php', 4000);
		if (r.status > 0) return true;
		await sleep(300);
	}
	return false;
}

async function runBrowserInstall(base) {
	const r0 = await httpGet(`${base}/wp-admin/install.php`, 60000);
	const out = { step0_status: r0.status };
	if (r0.status === 200) {
		const params = new URLSearchParams({
			weblog_title: 'S229 W3TC Network', user_name: 'admin', admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS,
			admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress',
		});
		try {
			const r2 = await fetch(`${base}/wp-admin/install.php?step=2`, {
				method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' },
				body: params.toString(), redirect: 'manual', signal: AbortSignal.timeout(180000),
			});
			const txt = await r2.text();
			out.step2_status = r2.status;
			out.step2_success = txt.includes('Sagnis has been installed') || txt.includes('Success!');
			out.step2_excerpt = txt.replace(/<style[\s\S]*?<\/style>/gi, ' ').replace(/<script[\s\S]*?<\/script>/gi, ' ').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(-500);
		} catch (e) { out.step2_error = String(e && e.message || e); }
	}
	return out;
}

async function main() {
	// Product tarball (tag 2.11.1 on BoldGrid/w3-total-cache GitHub mirror; same 2.11.1 release version as WP.org).
	const cacheDir = path.join(os.tmpdir(), 'sagnis-plugins-cache');
	fs.mkdirSync(cacheDir, { recursive: true });
	const w3tgz = path.join(cacheDir, `w3-total-cache-${W3TC_TAG}-gh.tar.gz`);
	if (!fs.existsSync(w3tgz)) execFileSync('curl', ['-fsSL', '--retry', '3', `https://codeload.github.com/BoldGrid/w3-total-cache/tar.gz/${W3TC_COMMIT}`, '-o', w3tgz]);
	const w3Extract = fs.mkdtempSync(path.join(os.tmpdir(), 's229-w3tc-'));
	execFileSync('tar', ['xzf', w3tgz, '-C', w3Extract]);
	const w3Src = path.join(w3Extract, `w3-total-cache-${W3TC_COMMIT}`);

	// Offline unmodified MSSQL driver load check on host PHP.
	const mssqlCheck = JSON.parse(execFileSync('php', [path.join(__dirname, 'issue229-mssql-prefix-check.php'), path.join(w3Src, 'lib', 'Db', 'mssql.php')], { encoding: 'utf8' }).trim());

	// Docker engines.
	const runTag = crypto.randomBytes(4).toString('hex');
	const containers = [];
	const cleanup = () => { for (const c of containers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} } };
	process.on('SIGINT', () => { cleanup(); process.exit(130); });
	process.on('SIGTERM', () => { cleanup(); process.exit(143); });

	const engines = {};
	for (const spec of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
		const port = await findFreePort();
		const pass = crypto.randomBytes(10).toString('hex');
		const cname = `s229-${spec.key}-${process.pid}`;
		const dr = spawnSync('docker', ['run', '-d', '--name', cname, '-e', `MYSQL_ROOT_PASSWORD=${pass}`, '-e', `MARIADB_ROOT_PASSWORD=${pass}`, '-p', `127.0.0.1:${port}:3306`, spec.image], { encoding: 'utf8' });
		if (dr.status !== 0) throw new Error(`docker run failed: ${dr.stderr}`);
		containers.push(cname);
		engines[spec.key] = { key: spec.key, image: spec.image, port, pass };
	}
	for (const eng of Object.values(engines)) {
		let ok = false;
		for (let i = 0; i < 90; i++) {
			try { eng.version = mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'version' }).version; ok = true; break; } catch {}
			await sleep(2000);
		}
		if (!ok) throw new Error(`Engine ${eng.key} not ready`);
		const incompatible = new Set(['NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI', 'NO_BACKSLASH_ESCAPES']);
		const cur = mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', sql: 'SELECT @@GLOBAL.sql_mode AS mode' }).rows[0].mode;
		const kept = (cur ? cur.split(',') : []).map((m) => m.trim()).filter((m) => m && !incompatible.has(m.toUpperCase()));
		mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', sql: `SET GLOBAL sql_mode='${kept.join(',')}'` });
		eng.sql_mode_before = cur;
		eng.sql_mode_configured = kept.join(',');
		log(`Engine ${eng.key} ${eng.version} ready`);
	}

	const report = {
		ticket: 229,
		started_at: new Date().toISOString(),
		product: {
			name: 'W3 Total Cache (standard database cache driver / dbcache)',
			version: W3TC_TAG,
			tag_commit: W3TC_COMMIT,
			upstream: 'https://github.com/BoldGrid/w3-total-cache/tree/2.11.1 (also WordPress.org release 2.11.1)',
			tarball_sha256: sha256File(w3tgz),
		},
		mssql_driver_unmodified_load_check: mssqlCheck,
		engines: Object.fromEntries(Object.entries(engines).map(([k, e]) => [k, { image: e.image, version: e.version, sql_mode_before: e.sql_mode_before, sql_mode_configured: e.sql_mode_configured }])),
		scenarios: {},
	};

	const specs = [
		{ id: 'mysql-w3tc-browser-padded', engine: 'mysql', install_kind: 'browser', legacyWidth0: false, expect_legacy: false },
		{ id: 'mariadb-w3tc-browser-padded', engine: 'mariadb', install_kind: 'browser', legacyWidth0: false, expect_legacy: false },
		{ id: 'mysql-w3tc-programmatic-padded', engine: 'mysql', install_kind: 'programmatic', legacyWidth0: false, expect_legacy: false },
		{ id: 'mysql-w3tc-browser-legacy', engine: 'mysql', install_kind: 'browser', legacyWidth0: true, expect_legacy: true },
		{ id: 'mariadb-w3tc-browser-legacy', engine: 'mariadb', install_kind: 'browser', legacyWidth0: true, expect_legacy: true },
	].filter((s) => !onlyScenario || s.id === onlyScenario);

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's229-native-'));

	function physicalTables(eng, dbName) {
		return mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'tables', schemas: [dbName] })[dbName] || [];
	}

	function makeProbe(base, token, envDir) {
		return async function runProbe(action, extra = {}) {
			const pf = path.join(envDir, `payload-${action}-${Date.now()}-${crypto.randomBytes(3).toString('hex')}.json`);
			fs.writeFileSync(pf, JSON.stringify({ action, admin_pass: ADMIN_PASS, ...extra }));
			try {
				const r = await fetch(`${base}/wp-content/s229-probe.php`, {
					method: 'POST',
					headers: { 'X-S229-Token': token, 'X-S229-Payload-File': pf },
					body: '{}', redirect: 'manual', signal: AbortSignal.timeout(180000),
				});
				const txt = await r.text();
				const idx = txt.indexOf('===S229JSON===');
				if (idx !== -1) {
					try { const p = JSON.parse(txt.slice(idx + '===S229JSON==='.length).trim()); p._http_status = r.status; return p; } catch (e) { return { parse_error: e.message, tail: txt.slice(-500) }; }
				}
				return { result_missing: true, http_status: r.status, pre: txt.replace(/<style[\s\S]*?<\/style>/gi, ' ').replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').slice(-700) };
			} catch (e) { return { fetch_error: String(e && e.message || e) }; }
		};
	}

	try {
		for (const spec of specs) {
			log(`Scenario ${spec.id} starting`);
			const eng = engines[spec.engine];
			const dbName = `s229_${runTag}_${spec.id.replace(/-/g, '_')}`.slice(0, 60);
			mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'drop_db', name: dbName });
			mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'create_db', name: dbName });

			const envDir = path.join(workRoot, spec.id);
			fs.mkdirSync(envDir, { recursive: true });
			execFileSync('unzip', ['-q', zipPath, '-d', envDir]);
			const wpDir = path.join(envDir, 'wordpress');
			fs.cpSync(w3Src, path.join(wpDir, 'wp-content', 'plugins', 'w3-total-cache'), { recursive: true });

			const httpPort = await findFreePort();
			const base = `http://127.0.0.1:${httpPort}`;
			const hostWithPort = `127.0.0.1:${httpPort}`;
			writeWpConfig(wpDir, { dbName, dbPass: eng.pass, dbPort: eng.port, legacyWidth0: spec.legacyWidth0 });

			// Offline + mail-block mu-plugin + auth token file + probe copy.
			fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
			const token = crypto.randomBytes(24).toString('hex');
			fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's229-auth.php'), `<?php define( 'S229_PROBE_TOKEN', ${JSON.stringify(token)} );\n`);
			fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's229-offline.php'), `<?php
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( in_array( $host, array( '127.0.0.1', 'localhost' ), true ) ) { return $pre; }
	return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array( 'content-type' => 'application/json' ), 'body' => wp_json_encode( array( 'plugins' => array(), 'themes' => array(), 'no_update' => array(), 'available_translations' => array(), 'translations' => array(), 'offers' => array() ) ), 'cookies' => array() );
}, 999, 3 );
`);
			fs.copyFileSync(path.join(__dirname, 'issue229-w3tc-probe.php'), path.join(wpDir, 'wp-content', 's229-probe.php'));

			// Note: router must serve /wp-admin/install.php directly (it exists as real file -> return false).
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

			// Start helper to spawn php -S and stop it cleanly.
			let srv = null;
			const startServer = () => {
				const logS = fs.openSync(path.join(envDir, 'php-server.log'), 'a');
				srv = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', wpDir, routerPath], { cwd: wpDir, detached: true, stdio: ['ignore', logS, logS] });
			};
			const stopServer = async () => {
				if (!srv) return;
				const s = srv; srv = null;
				try { process.kill(-s.pid, 'SIGKILL'); } catch {}
				try { s.kill('SIGKILL'); } catch {}
				await sleep(150);
			};

			const runProbe = makeProbe(base, token, envDir);
			const entry = { mode: `${spec.install_kind} install on ${eng.image} ${eng.version} with W3TC live DB cache (engine 'file', wp-content/db.php drop-in)`, engine: eng.key, engine_version: eng.version, install_kind: spec.install_kind, expect_legacy: spec.expect_legacy, db_name: dbName };

			try {
				// Phase 1: fresh install WITHOUT W3TC db.php drop-in (baseline Sagnis install on stock wpdb).
				startServer();
				await waitHttpUp(base);
				if (spec.install_kind === 'browser') {
					entry.pre_w3tc_browser_install = await runBrowserInstall(base);
				} else {
					entry.pre_w3tc_install_probe = await runProbe('install_programmatic', { define_installing: true });
				}
				entry.physical_tables_after_initial_install = physicalTables(eng, dbName);
				await stopServer();

				// Phase 2: enable dbcache via W3TC Config API and install wp-content/db.php drop-in.
				dedupeWidthConst(wpDir);
				const enablerResFile = path.join(envDir, 'enable-cache-result.json');
				const enablerRun = spawnSync('php', [path.join(__dirname, 'issue229-enable-cache.php'), wpDir, hostWithPort, enablerResFile], {
					cwd: wpDir, encoding: 'utf8', timeout: 120000,
					env: { ...process.env, HTTP_HOST: hostWithPort },
				});
				entry.cache_enabler = {
					exit_code: enablerRun.status,
					stdout_tail: (enablerRun.stdout || '').slice(-500),
					stderr_tail: (enablerRun.stderr || '').slice(-500),
					result: fs.existsSync(enablerResFile) ? JSON.parse(fs.readFileSync(enablerResFile, 'utf8')) : null,
				};
				fs.copyFileSync(path.join(wpDir, 'wp-content', 'plugins', 'w3-total-cache', 'wp-content', 'db.php'), path.join(wpDir, 'wp-content', 'db.php'));

				// Phase 3: full lifecycle over HTTP with W3TC drop-in + live DB cache active.
				startServer();
				await waitHttpUp(base);
				entry.inspect_after_dropin = await runProbe('inspect');
				entry.site2_creation = await runProbe('create_site2');
				entry.roles_and_switch = await runProbe('roles_and_switch');
				entry.cache_behavior = await runProbe('cache_behavior');
				entry.prime_cross_request_cache = await runProbe('prime_unique_sql');
				entry.check_cross_request_cache = await runProbe('check_cross_request_hit');
				entry.schema_upgrade = await runProbe('schema_upgrade');
				entry.delete_site = await runProbe('delete_site', { blog_id: 2 });
				entry.inspect_final = await runProbe('inspect');
				await stopServer();

				entry.physical_tables_after_delete = physicalTables(eng, dbName);
				// Also read site 1 blogname directly from physical MySQL to cross-check cache vs DB.
				const optTable = spec.expect_legacy ? 'wp_options' : 'wp_00001_options';
				entry.physical_site1_blogname_direct_mysql = mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', db: dbName, sql: `SELECT option_value FROM \`${optTable}\` WHERE option_name='blogname'` }).rows[0]?.option_value || null;

				if (spec.expect_legacy) {
					removeWidthConst(wpDir);
					startServer();
					await waitHttpUp(base);
					entry.inspect_after_width_const_removal = await runProbe('inspect');
					await stopServer();
				}

				// Classification of standard driver live database cache scenario.
				const expP1 = spec.expect_legacy ? 'wp_' : 'wp_00001_';
				const expP2 = spec.expect_legacy ? 'wp_2_' : 'wp_00002_';
				const st = (entry.inspect_after_dropin && entry.inspect_after_dropin.state) || {};
				const initInstallOk = entry.install_kind === 'browser'
					? !!(entry.pre_w3tc_browser_install && entry.pre_w3tc_browser_install.step2_success)
					: !!(entry.pre_w3tc_install_probe && entry.pre_w3tc_install_probe.install_ret_url && !entry.pre_w3tc_install_probe.install_exception);
				const w3tcActive = st.wpdb_class === 'W3TC\\DbCache_WpdbNew' && st.cache_processor_active === true && st.w3tc_config && st.w3tc_config['dbcache.enabled'] === true && st.w3tc_config['dbcache.engine'] === 'file';
				const prefixOk = st.is_multisite === true && st.prefix === expP1 && st.get_blog_prefix_1 === expP1 && st.get_blog_prefix_2 === expP2 && st.options_table === expP1 + 'options';
				const cb = (entry.cache_behavior && entry.cache_behavior.per_blog_and_invalidation) || {};
				const s1StatsOk = cb.site1_stats_first && cb.site1_stats_first.misses >= 1 && cb.site1_stats_second && cb.site1_stats_second.hits >= 1;
				const s2StatsOk = cb.site2_stats_first && cb.site2_stats_first.misses >= 1 && cb.site2_stats_second && cb.site2_stats_second.hits >= 1;
				const s1Name = entry.install_kind === 'browser' ? 'S229 W3TC Network' : 'S229 Prog W3TC';
				const noBleedOk = cb.site1_first_read === s1Name && cb.site2_first_read === 'S229 Site Two';
				const invOk = cb.site2_value_after_update_option === 'S229 Site Two LiveUpdated' && JSON.stringify(cb.post_title_after_update || []) === JSON.stringify(['S229_SUB2_MARKER_UPDATED', 'S229_SUB2_MARKER_UPDATED']);
				const dcf = entry.cache_behavior ? entry.cache_behavior.db_cache_files_after_cold_reads : null;
				const diskCacheOk = !!(dcf && dcf.total_db > 0 && dcf.blog1_subdir > 0 && dcf.blog2_subdir > 0 && entry.check_cross_request_cache && entry.check_cross_request_cache.cross_request_hits_ok === true);
				const c2 = entry.site2_creation || {};
				const rs = entry.roles_and_switch || {};
				const su = entry.schema_upgrade || {};
				const sd = entry.delete_site || {};
				const s2BeforeCount = (entry.physical_tables_after_delete || []).filter((t) => expP2 !== expP1 && t.startsWith(expP2)).length;
				const flags = {
					initInstallOk: !!initInstallOk,
					w3tcActive: !!w3tcActive,
					prefixOk,
					s1StatsOk: !!s1StatsOk,
					s2StatsOk: !!s2StatsOk,
					noBleedOk,
					invOk,
					diskCacheOk: !!diskCacheOk,
					site2Created: !!(c2.create_blog_result && typeof c2.create_blog_result === 'number' && c2.site2_info && c2.site2_info.prefix === expP2 && c2.ms_is_switched_after === false),
					rolesOk: !!(rs.completed && rs.roles_info && rs.roles_info['1'].can_manage === true && rs.roles_info['2'].can_manage === false && rs.ms_is_switched_after === false && rs.admin_auth_ok_after),
					schemaOk: !!(su.completed && !su.dbDelta_exc && su.dbDelta && su.dbDelta.cols && su.dbDelta.cols.includes('extra_col') && su.make_db_current_silent && !su.make_db_current_silent.exc && !su.make_db_current_silent.last_error && su.wp_upgrade && su.wp_upgrade['1'] && !su.wp_upgrade['1'].last_error && su.wp_upgrade['2'] && !su.wp_upgrade['2'].last_error),
					deletionOk: !!(sd.completed && !sd.delete_exception && !(sd.blogs_after || []).some((b) => Number(b.blog_id) === 2) && s2BeforeCount === 0),
				};
				entry.flags = flags;
				const allPass = Object.values(flags).every(Boolean);
				entry.overall_classification = allPass ? 'verified_compatible' : 'needs_review';
				// Debug log scan for SQL errors.
				const dbgP = path.join(wpDir, 'wp-content', 'debug.log');
				const dbgLines = fs.existsSync(dbgP) ? fs.readFileSync(dbgP, 'utf8').split('\n') : [];
				entry.debug_log_db_error_lines = dbgLines.filter((l) => l.includes('WordPress database error')).slice(0, 10);
				entry.debug_log_fatal_lines = dbgLines.filter((l) => /Fatal error|Parse error|Uncaught Error/i.test(l)).slice(0, 10);
			} catch (e) {
				entry.harness_error = String(e && e.stack || e);
			} finally {
				await stopServer();
			}
			report.scenarios[spec.id] = entry;
			log(`Scenario ${spec.id}: class=${entry.overall_classification} flags=${JSON.stringify(entry.flags || {})} err=${entry.harness_error || 'none'}`);
		}
	} finally {
		cleanup();
	}

	report.finished_at = new Date().toISOString();
	fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
	fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
	log(`Report written: ${reportPath}`);

	const failed = Object.values(report.scenarios).filter((s) => s.overall_classification !== 'verified_compatible' || s.harness_error);
	if (failed.length > 0) { log(`FAILING: ${failed.length} scenario(s) not verified_compatible`); process.exit(2); }
}

main().catch((err) => { console.error(err && err.stack || err); process.exit(1); });
