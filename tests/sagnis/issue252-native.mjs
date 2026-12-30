#!/usr/bin/env node
/**
 * Native MySQL 8.4 / MariaDB 11.4 boundary verification for #252 site-table width and identifier limits.
 * Tests:
 *  - minimum width boundary (width 2 via sagnis.site_table_width filter) at exact site ID 99 (2 digits) and first ID beyond (100, 3 digits)
 *  - no truncation/collision, correct physical tables per blog, isolation of options/posts, Site Health headroom status
 *  - third-party additional plugin table preflight rejection with zero partial writes
 *  - exact 64-character longest identifier boundary (succeeds) vs first ID beyond (65 chars) blocked before any site/table writes,
 *    verified identically through wpmu_create_blog() and direct wp_insert_site() on both MySQL and MariaDB.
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
const reportPath = getOpt('report', '/tmp/issue252-report.json');
const ADMIN_PASS = 'AdminPass-12345678';
const log = (m) => console.log(`[issue252] ${m}`);

function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => { const p = srv.address().port; srv.close(() => resolve(p)); });
	});
}
function sleep(ms) { return new Promise((r) => setTimeout(r, ms)); }
function mysqlAdmin(payload) {
	const r = spawnSync('php', [path.join(__dirname, 'issue228-db-admin.php'), JSON.stringify(payload)], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
	if (r.status !== 0) throw new Error(`mysqlAdmin failed: ${r.stderr}`);
	return JSON.parse(r.stdout);
}
function sha256File(p) { return crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex'); }

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(24).toString('hex');
	const lines = [
		'<?php',
		`$table_prefix = ${JSON.stringify(cfg.tablePrefix)};`,
		`define('DB_NAME', ${JSON.stringify(cfg.dbName)});`,
		`define('DB_USER', 'root');`,
		`define('DB_PASSWORD', ${JSON.stringify(cfg.dbPass)});`,
		`define('DB_HOST', ${JSON.stringify(`127.0.0.1:${cfg.dbPort}`)});`,
		`define('DB_CHARSET', 'utf8mb4');`,
		`define('DB_COLLATE', 'utf8mb4_unicode_ci');`,
		`define('WP_DEBUG', true);`,
		`define('WP_DEBUG_LOG', true);`,
		`define('WP_DEBUG_DISPLAY', false);`,
		`define('AUTOMATIC_UPDATER_DISABLED', true);`,
		`define('DISABLE_WP_CRON', true);`,
	];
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
async function runBrowserInstall(base, title) {
	const r0 = await httpGet(`${base}/wp-admin/install.php`, 60000);
	const out = { step0_status: r0.status };
	if (r0.status === 200) {
		const params = new URLSearchParams({
			weblog_title: title, user_name: 'admin', admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS,
			admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress',
		});
		const r2 = await fetch(`${base}/wp-admin/install.php?step=2`, {
			method: 'POST', headers: { 'content-type': 'application/x-www-form-urlencoded' },
			body: params.toString(), redirect: 'manual', signal: AbortSignal.timeout(180000),
		});
		const txt = await r2.text();
		out.step2_status = r2.status;
		out.step2_success = txt.includes('Sagnis has been installed') || txt.includes('Success!');
	}
	return out;
}

async function main() {
	const runTag = crypto.randomBytes(4).toString('hex');
	const containers = [];
	const cleanup = () => { for (const c of containers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} } };
	process.on('SIGINT', () => { cleanup(); process.exit(130); });
	process.on('SIGTERM', () => { cleanup(); process.exit(143); });

	const engines = {};
	for (const spec of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
		const port = await findFreePort();
		const pass = crypto.randomBytes(10).toString('hex');
		const cname = `s252-${spec.key}-${process.pid}`;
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
		ticket: 252,
		started_at: new Date().toISOString(),
		zip_sha256: sha256File(zipPath),
		host_php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		engines: Object.fromEntries(Object.entries(engines).map(([k, e]) => [k, { image: e.image, version: e.version, sql_mode_before: e.sql_mode_before, sql_mode_configured: e.sql_mode_configured }])),
		scenarios: {},
	};

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's252-native-'));

	function makeEnv(eng, slug, tablePrefix, minWidthFilter) {
		const dbName = `s252_${runTag}_${slug}`.replace(/[^a-z0-9_]/gi, '_').slice(0, 58);
		mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'drop_db', name: dbName });
		mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'create_db', name: dbName });

		const envDir = path.join(workRoot, slug);
		fs.mkdirSync(envDir, { recursive: true });
		execFileSync('unzip', ['-q', zipPath, '-d', envDir]);
		const wpDir = path.join(envDir, 'wordpress');
		const httpPortPromise = findFreePort();
		return httpPortPromise.then((httpPort) => {
			const base = `http://127.0.0.1:${httpPort}`;
			writeWpConfig(wpDir, { dbName, dbPass: eng.pass, dbPort: eng.port, tablePrefix });

			fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
			const token = crypto.randomBytes(24).toString('hex');
			fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's252-auth.php'), `<?php define( 'S252_PROBE_TOKEN', ${JSON.stringify(token)} );\n`);
			let widthMu = '';
			if (minWidthFilter !== null) {
				widthMu = `add_filter( 'sagnis.site_table_width', static function () { return ${Number(minWidthFilter)}; }, 1 );\n`;
			}
			fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's252-offline.php'), `<?php
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( in_array( $host, array( '127.0.0.1', 'localhost' ), true ) ) { return $pre; }
	return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array( 'content-type' => 'application/json' ), 'body' => wp_json_encode( array( 'plugins' => array(), 'themes' => array(), 'no_update' => array(), 'translations' => array(), 'offers' => array() ) ), 'cookies' => array() );
}, 999, 3 );
${widthMu}
`);
			fs.copyFileSync(path.join(__dirname, 'issue252-probe.php'), path.join(wpDir, 'wp-content', 's252-probe.php'));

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

			let srv = null;
			const startServer = async () => {
				const logS = fs.openSync(path.join(envDir, 'php-server.log'), 'a');
				srv = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', wpDir, routerPath], { cwd: wpDir, detached: true, stdio: ['ignore', logS, logS] });
				await waitHttpUp(base);
			};
			const stopServer = async () => {
				if (!srv) return;
				const s = srv; srv = null;
				try { process.kill(-s.pid, 'SIGKILL'); } catch {}
				try { s.kill('SIGKILL'); } catch {}
				await sleep(150);
			};

			const runProbe = async (action, extra = {}) => {
				const pf = path.join(envDir, `payload-${action}-${Date.now()}-${crypto.randomBytes(3).toString('hex')}.json`);
				fs.writeFileSync(pf, JSON.stringify({ action, ...extra }));
				const r = await fetch(`${base}/wp-content/s252-probe.php`, {
					method: 'POST',
					headers: { 'X-S252-Token': token, 'X-S252-Payload-File': pf },
					body: '{}', redirect: 'manual', signal: AbortSignal.timeout(120000),
				});
				const txt = await r.text();
				const idx = txt.indexOf('===S252JSON===');
				if (idx !== -1) {
					try { return JSON.parse(txt.slice(idx + '===S252JSON==='.length).trim()); } catch (e) { return { parse_error: e.message, tail: txt.slice(-500) }; }
				}
				return { result_missing: true, http_status: r.status, tail: txt.slice(-500) };
			};

			const allTables = () => mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'tables', schemas: [dbName] })[dbName] || [];
			const sqlRows = (sql) => mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', db: dbName, sql }).rows;
			const sqlExec = (sql) => mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', db: dbName, sql });

			const blogsTable = tablePrefix + 'blogs';
			return { envDir, wpDir, dbName, base, eng, blogsTable, startServer, stopServer, runProbe, allTables, sqlRows, sqlExec };
		});
	}

	try {
		for (const engKey of ['mysql', 'mariadb']) {
			const eng = engines[engKey];

			// ---------------- Scenario 1: minimum width boundary (width 2 -> IDs 99 and 100). ----------------
			{
				const slug = `${engKey}-min-width-boundary`;
				log(`Running ${slug}`);
				const env = await makeEnv(eng, slug, 'wp_', 2);
				const entry = { engine: eng.key, engine_version: eng.version, scenario_type: 'minimum_width_boundary', configured_min_width: 2 };
				try {
					await env.startServer();
					entry.browser_install = await runBrowserInstall(env.base, 'S252 Width Boundary');
					entry.initial_inspect = await env.runProbe('inspect');

					// Create site 2 normally (width 2 -> wp_02_).
					entry.site2_create = await env.runProbe('create_blog', { path: '/site2/', title: 'S252 Blog 2' });
					// Set wp_blogs AUTO_INCREMENT to exact width boundary 99 on this fresh disposable test DB.
					env.sqlExec('ALTER TABLE `' + env.blogsTable + '` AUTO_INCREMENT = 99');

					entry.exact_boundary_site = await env.runProbe('create_blog', { path: '/site99/', title: 'S252 Blog 99' });
					entry.beyond_boundary_site = await env.runProbe('create_blog', { path: '/site100/', title: 'S252 Blog 100' });
					entry.final_inspect = await env.runProbe('inspect');

					// Physical ground-truth checks via mysqli information_schema.
					const physTables = env.allTables();
					entry.physical_checks = {
						has_site1_tables_width2: physTables.includes('wp_01_options') && physTables.includes('wp_01_posts'),
						has_site2_tables_width2: physTables.includes('wp_02_options') && physTables.includes('wp_02_posts'),
						has_99_boundary_tables: physTables.includes('wp_99_options') && physTables.includes('wp_99_posts'),
						has_100_beyond_tables: physTables.includes('wp_100_options') && physTables.includes('wp_100_posts'),
						no_unpadded_legacy_stray: !physTables.includes('wp_2_options') && !physTables.includes('wp_3_options'),
						option_table_count: physTables.filter((t) => t.endsWith('options')).length,
					};
					// Verify each blog's marker post and blogname live ONLY in its own posts/options tables.
					const blogMarkerMap = {};
					for (const t of physTables.filter((x) => x.endsWith('posts') && x !== 'wp_posts')) {
						const r = env.sqlRows(`SELECT post_title FROM \`${t}\` WHERE post_title LIKE 'S252_MARKER_POST_BLOG_%'`);
						if (r.length) blogMarkerMap[t] = r.map((x) => x.post_title);
					}
					entry.physical_marker_posts_map = blogMarkerMap;
					entry.blogs_rows_physical = env.sqlRows('SELECT blog_id, path FROM `' + env.blogsTable + '` ORDER BY blog_id');

					const bc = entry.exact_boundary_site || {};
					const b100 = entry.beyond_boundary_site || {};
					entry.flags = {
						installOk: !!(entry.browser_install && entry.browser_install.step2_success),
						persistedMinWidth2: !!(entry.initial_inspect?.state?.min_width_const === 2),
						site2Width2Prefix: entry.site2_create?.blog_info?.prefix === 'wp_02_',
						boundary99AllowedAndExact: bc.create_result === 99 && bc.blog_info?.prefix === 'wp_99_' && bc.blog_info?.options_table === 'wp_99_options',
						beyond100AllowedFullDecimal: b100.create_result === 100 && b100.blog_info?.prefix === 'wp_100_' && b100.blog_info?.options_table === 'wp_100_options' && b100.preflight_last?.exceeds_min_width === true,
						boundaryPreflightDidNotBlockBeyondMinWidth: bc.preflight_last?.valid === true && b100.preflight_last?.valid === true,
						switchedRestoredCleanly: bc.ms_is_switched_after === false && b100.ms_is_switched_after === false,
						physicalPlacementOk: Object.values(entry.physical_checks).slice(0, 5).every(Boolean) && entry.physical_checks.option_table_count === 4,
						markerPostIsolation: blogMarkerMap['wp_99_posts']?.join(',') === 'S252_MARKER_POST_BLOG_99' && blogMarkerMap['wp_100_posts']?.join(',') === 'S252_MARKER_POST_BLOG_100' && !blogMarkerMap['wp_01_posts']?.includes('S252_MARKER_POST_BLOG_100') && Object.keys(blogMarkerMap).filter((k) => blogMarkerMap[k].includes('S252_MARKER_POST_BLOG_100')).length === 1,
						siteHealthCheckPresent: !!entry.final_inspect?.site_health_headroom?.status,
					};
					entry.overall_classification = Object.values(entry.flags).every(Boolean) ? 'verified_compatible' : 'needs_review';
				} catch (e) {
					entry.harness_error = String(e && e.stack || e);
				} finally {
					await env.stopServer();
				}
				report.scenarios[slug] = entry;
				log(`${slug}: class=${entry.overall_classification} flags=${JSON.stringify(entry.flags || {})}`);
			}

			// ---------------- Scenario 2: exact 64-char identifier limit boundary vs 65-char pre-write block. ----------------
			{
				const slug = `${engKey}-identifier-limit-preflight`;
				log(`Running ${slug}`);
				// Base prefix exactly 30 chars: fixed = 30 + 1 + 18 = 49 -> max site ID digits = 15.
				const prefix30 = 'wp_' + 'p'.repeat(27);
				const env = await makeEnv(eng, slug, prefix30, 5);
				const entry = { engine: eng.key, engine_version: eng.version, scenario_type: 'identifier_length_limit_preflight', base_prefix: prefix30, min_width: 5 };
				try {
					await env.startServer();
					entry.browser_install = await runBrowserInstall(env.base, 'S252 64 Char Limit');
					entry.initial_inspect = await env.runProbe('inspect');

					// Compute expected lengths via probe info:
					// prefix30 length 30; max suffix 'term_relationships' length 18; 30 + digits + 1 + 18 <= 64 -> digits <= 15.
					const fit15 = 999999999999999;  // 15 nines -> longest table = 64 chars.
					// Set wp_blogs AUTO_INCREMENT to exact max fitting site ID.
					env.sqlExec('ALTER TABLE `' + env.blogsTable + '` AUTO_INCREMENT = 999999999999999');

					// 1) Exact 64-char boundary site creation MUST succeed on MySQL and MariaDB.
					entry.exact64_site = await env.runProbe('create_blog', { path: '/fit64/', title: 'Fit 64' });
					const physAfter64 = env.allTables();
					const blogTablePrefix64 = prefix30 + '999999999999999_';
					const len64Names = physAfter64.filter((t) => t.startsWith(blogTablePrefix64)).map((t) => ({ name: t, len: Buffer.byteLength(t) }));
					entry.physical_tables_created_for_fit64 = len64Names;

					// Candidate next site ID is now 1000000000000000 (16 digits) — verify next auto-inc via preflight result.
					// Capture table list & blog rows BEFORE blocked attempt.
					const blogsBeforeBlock = env.sqlRows('SELECT blog_id FROM `' + env.blogsTable + '` ORDER BY blog_id').map((r) => String(r.blog_id)).join(',');
					const tablesBeforeBlock = env.allTables().slice().sort();

					// 2) First ID beyond limit (1000000000000000, 16 digits -> 65-char table) MUST be blocked before any writes via wpmu_create_blog AND wp_insert_site.
					entry.beyond65_wpmu = await env.runProbe('create_blog', { path: '/overflow65/', title: 'Overflow 65' });
					const blogsAfterWpmu = env.sqlRows('SELECT blog_id FROM `' + env.blogsTable + '` ORDER BY blog_id').map((r) => String(r.blog_id)).join(',');
					const tablesAfterWpmu = env.allTables().slice().sort();

					// Direct wp_insert_site() test also blocked with zero partial writes.
					entry.beyond65_direct_wp_insert_site = await env.runProbe('direct_wp_insert_site');
					const blogsAfterDirect = env.sqlRows('SELECT blog_id FROM `' + env.blogsTable + '` ORDER BY blog_id').map((r) => String(r.blog_id)).join(',');
					const tablesAfterDirect = env.allTables().slice().sort();

					// 3) Third-party plugin-created table filter preflight check on a fresh small ID (move auto_increment back to 500).
					env.sqlExec('ALTER TABLE `' + env.blogsTable + '` AUTO_INCREMENT = 500');
					const tablesBeforePluginBlock = env.allTables().slice().sort();
					entry.plugin_table_block = await env.runProbe('create_blog', { path: '/plugblock/', title: 'Plugin Block', extra_table: 'wp_plugin_custom_' + 'z'.repeat(60) });
					const tablesAfterPluginBlock = env.allTables().slice().sort();
					const blog500Inserted = env.sqlRows('SELECT blog_id FROM `' + env.blogsTable + '` WHERE blog_id = 500').length;

					entry.flags = {
						installOk: !!(entry.browser_install && entry.browser_install.step2_success),
						persistedMinWidth5: entry.initial_inspect?.state?.min_width_const === 5,
						exact64Succeeded: entry.exact64_site?.create_result === 999999999999999 && entry.exact64_site?.preflight_last?.valid === true,
						exact64LongestLengthIs64: len64Names.length >= 10 && Math.max(...len64Names.map((x) => x.len)) === 64,
						exceedsMinWidthMetadataFlaggedButAllowed: entry.exact64_site?.preflight_last?.exceeds_min_width === true,
						wpmuBeyond65BlockedWithPreflightError: entry.beyond65_wpmu?.create_result?.wp_error === 'sagnis_site_table_identifier_too_long',
						wpmuZeroPartialWrites: blogsBeforeBlock === blogsAfterWpmu && JSON.stringify(tablesBeforeBlock) === JSON.stringify(tablesAfterWpmu),
						directInsertBeyond65Blocked: entry.beyond65_direct_wp_insert_site?.direct_insert_result?.wp_error === 'sagnis_site_table_identifier_too_long',
						directInsertZeroPartialWrites: blogsAfterWpmu === blogsAfterDirect && JSON.stringify(tablesAfterWpmu) === JSON.stringify(tablesAfterDirect),
						pluginTablePreflightBlockedWithoutWrites: entry.plugin_table_block?.create_result?.wp_error === 'sagnis_site_table_identifier_too_long' && JSON.stringify(tablesBeforePluginBlock) === JSON.stringify(tablesAfterPluginBlock) && blog500Inserted === 0,
						switchStackClean: entry.beyond65_wpmu?.ms_is_switched_after === false,
					};
					entry.overall_classification = Object.values(entry.flags).every(Boolean) ? 'verified_compatible' : 'needs_review';
				} catch (e) {
					entry.harness_error = String(e && e.stack || e);
				} finally {
					await env.stopServer();
				}
				report.scenarios[slug] = entry;
				log(`${slug}: class=${entry.overall_classification} flags=${JSON.stringify(entry.flags || {})}`);
			}
		}
	} finally {
		cleanup();
	}

	report.finished_at = new Date().toISOString();
	fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
	fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
	log(`Report written: ${reportPath}`);

	const failed = Object.values(report.scenarios).filter((s) => s.overall_classification !== 'verified_compatible' || s.harness_error);
	if (failed.length > 0) { log(`FAILING: ${failed.length} scenario(s) not verified`); process.exit(2); }
}


main().catch((err) => { console.error(err && err.stack || err); process.exit(1); });
