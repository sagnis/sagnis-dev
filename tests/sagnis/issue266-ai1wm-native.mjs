#!/usr/bin/env node
/**
 * Live native MySQL/MariaDB verification of AI1WM 7.115 (free edition, without Multisite Extension)
 * for Sagnis issue #266.
 *
 * Drives AI1WM's real export/import model filter queues synchronously in native PHP over HTTP
 * (`s266_run_pipeline`) using AI1WM's own REST-mode parameters (including `ai1wm_confirmed`),
 * avoiding loopback HTTP step chaining. Records plugin failures/incompatibilities as structured
 * evidence data — exits non-zero only if the test harness itself cannot run.
 *
 * Usage: node tests/sagnis/issue266-ai1wm-native.mjs --zip=dist/sagnis-test.zip --report=/tmp/issue266-report.json
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import crypto from 'node:crypto';
import { spawn, execFileSync, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..', '..');
const args = process.argv.slice(2);
const getOpt = (n, d = '') => {
	const eq = args.find((a) => a.startsWith(`--${n}=`));
	return eq ? eq.slice(n.length + 3) : d;
};

const zipPath = path.resolve(getOpt('zip', path.join(repoRoot, 'dist', 'sagnis-test.zip')));
const reportPath = getOpt('report', '/tmp/issue266-native-report.json');
const AI1WM_VERSION = '7.115';
const AI1WM_ZIP_URL = `https://downloads.wordpress.org/plugin/all-in-one-wp-migration.${AI1WM_VERSION}.zip`;
const WP_BASELINE_COMMIT = '790d8bafc313b3d151e7bb8f0e87749a56c2038e';

const log = (m) => console.log(`[issue266] ${m}`);

function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => {
			const p = srv.address().port;
			srv.close(() => resolve(p));
		});
	});
}

function dbAdmin(payload) {
	const script = path.join(__dirname, 'issue228-db-admin.php');
	const out = execFileSync('php', [script, JSON.stringify(payload)], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
	return JSON.parse(out);
}

function dockerRunContainer(name, image, port, rootPass, envName, extraFlags = []) {
	const args = ['run', '-d', '--name', name, '-e', `${envName}=${rootPass}`, '-p', `127.0.0.1:${port}:3306`, ...extraFlags, image];
	const r = spawnSync('docker', args, { encoding: 'utf8' });
	if (r.status !== 0) throw new Error(`docker run failed for ${image}: ${r.stderr}`);
}

function ensureAi1wmZip() {
	const dir = path.join(os.tmpdir(), 'sagnis-plugins-cache');
	fs.mkdirSync(dir, { recursive: true });
	const zip = path.join(dir, `all-in-one-wp-migration.${AI1WM_VERSION}.zip`);
	if (!fs.existsSync(zip)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', AI1WM_ZIP_URL, '-o', zip]);
	}
	return zip;
}

async function ensurePristineWpSrc() {
	const cacheRoot = path.join(os.tmpdir(), 'sagnis-pristine-720-full');
	const srcDir = path.join(cacheRoot, `wordpress-develop-${WP_BASELINE_COMMIT}`, 'src');
	if (!fs.existsSync(path.join(srcDir, 'wp-load.php'))) {
		fs.mkdirSync(cacheRoot, { recursive: true });
		const tar = path.join(os.tmpdir(), 'wpdev-7.2-baseline.tar.gz');
		execFileSync('curl', ['-fsSL', '--retry', '3', `https://codeload.github.com/WordPress/wordpress-develop/tar.gz/${WP_BASELINE_COMMIT}`, '-o', tar]);
		execFileSync('tar', ['xzf', tar, '-C', cacheRoot]);
	}
	return srcDir;
}

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(32).toString('hex');
	const lines = [
		'<?php',
		"$table_prefix = 'wp_';",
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
		`define('WP_AUTO_UPDATE_CORE', false);`,
		`define('DISABLE_WP_CRON', true);`,
	];
	if (cfg.legacyMultisite) {
		lines.push(
			`define('WP_ALLOW_MULTISITE', true);`,
			`define('MULTISITE', true);`,
			`define('SUBDOMAIN_INSTALL', false);`,
			`define('DOMAIN_CURRENT_SITE', ${JSON.stringify(cfg.domain)});`,
			`define('PATH_CURRENT_SITE', '/');`,
			`define('SITE_ID_CURRENT_SITE', 1);`,
			`define('BLOG_ID_CURRENT_SITE', 1);`
		);
	}
	lines.push(
		`define('AUTH_KEY', '${salt()}');`,
		`define('SECURE_AUTH_KEY', '${salt()}');`,
		`define('LOGGED_IN_KEY', '${salt()}');`,
		`define('NONCE_KEY', '${salt()}');`,
		`define('AUTH_SALT', '${salt()}');`,
		`define('SECURE_AUTH_SALT', '${salt()}');`,
		`define('LOGGED_IN_SALT', '${salt()}');`,
		`define('NONCE_SALT', '${salt()}');`,
		`/* That's all, stop editing! Happy publishing. */`,
		`if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }`,
		`require_once ABSPATH . 'wp-settings.php';`,
		''
	);
	fs.writeFileSync(path.join(wpDir, 'wp-config.php'), lines.join('\n'));
}

async function buildLegacyDb(eng, dbName, domain, dbPass) {
	const pristineSrc = await ensurePristineWpSrc();
	const bDir = fs.mkdtempSync(path.join(os.tmpdir(), 's266-legacy-'));
	const wpDir = path.join(bDir, 'wordpress');
	fs.mkdirSync(wpDir, { recursive: true });
	fs.cpSync(pristineSrc, wpDir, { recursive: true });
	writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass, domain });
	const s1 = path.join(bDir, 's1.php');
	fs.writeFileSync(s1, `<?php
$_SERVER['HTTP_HOST'] = getenv('S266_DOMAIN'); $_SERVER['SERVER_NAME'] = '127.0.0.1'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('WP_INSTALLING', true);
require __DIR__ . '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/network.php';
global $wpdb;
foreach ( $wpdb->tables( 'ms_global' ) as $k => $v ) { $wpdb->$k = $v; }
wp_install('Legacy S266', 'admin', 'admin@example.test', 1, '', 'S266Pass-12345678', 'en_US');
install_network();
populate_network(1, getenv('S266_DOMAIN'), 'admin@example.test', 'Legacy S266', '/', false);
if ( ! $wpdb->get_var("SELECT blog_id FROM $wpdb->blogs WHERE blog_id = 1") ) {
	$wpdb->insert($wpdb->blogs, array('blog_id'=>1,'site_id'=>1,'domain'=>getenv('S266_DOMAIN'),'path'=>'/','public'=>1,'registered'=>current_time('mysql')));
}
if ( ! get_site_option('main_site') ) update_site_option('main_site', 1);
if ( ! get_site_option('site_admins') ) update_site_option('site_admins', array('admin'));
echo 'OK';
`);
	const r = spawnSync('php', [s1], { cwd: bDir, encoding: 'utf8', env: { ...process.env, S266_DOMAIN: domain } });
	fs.rmSync(bDir, { recursive: true, force: true });
	if (r.status !== 0 || !r.stdout.includes('OK')) throw new Error(`Legacy fixture step1 failed: ${r.stderr}\n${r.stdout.slice(-1000)}`);
}

function writeRouter(envDir, wpDir) {
	const p = path.join(envDir, 'router.php');
	fs.writeFileSync(p, `<?php
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$full = realpath(${JSON.stringify(wpDir)} . $path);
if (false !== $full && str_starts_with($full, ${JSON.stringify(wpDir)}) && (is_file($full) || is_dir($full))) { return false; }
chdir(${JSON.stringify(wpDir)});
require ${JSON.stringify(wpDir)} . '/index.php';
return true;
`);
	return p;
}

async function main() {
	const ext = JSON.parse(execFileSync('php', ['-r', 'echo json_encode(["php"=>PHP_VERSION,"mysqli"=>extension_loaded("mysqli")]);'], { encoding: 'utf8' }));
	if (!ext.mysqli) throw new Error('Native PHP mysqli extension required');

	const ai1wmZip = ensureAi1wmZip();
	const zipSha = crypto.createHash('sha256').update(fs.readFileSync(zipPath)).digest('hex');
	const runTag = crypto.randomBytes(4).toString('hex');

	const startedContainers = [];
	const activeServers = new Set();
	const cleanup = async () => {
		for (const s of activeServers) { try { process.kill(-s.pid, 'SIGKILL'); } catch {} try { s.kill('SIGKILL'); } catch {} }
		for (const c of startedContainers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} }
	};
	process.on('SIGINT', async () => { await cleanup(); process.exit(130); });
	process.on('SIGTERM', async () => { await cleanup(); process.exit(143); });

	const engines = {};
	const engSpecs = [
		{ key: 'mysql', image: process.env.S266_MYSQL_IMAGE || 'mysql:8.4', envName: 'MYSQL_ROOT_PASSWORD', pass: crypto.randomBytes(10).toString('hex'), binPing: 'mysqladmin' },
		{ key: 'mariadb', image: process.env.S266_MARIADB_IMAGE || 'mariadb:11.4', envName: 'MARIADB_ROOT_PASSWORD', pass: crypto.randomBytes(10).toString('hex'), binPing: 'mariadb-admin' },
	];
	for (const spec of engSpecs) {
		const port = await findFreePort();
		const name = `s266-${spec.key}-${process.pid}`;
		dockerRunContainer(name, spec.image, port, spec.pass, spec.envName);
		startedContainers.push(name);
		const deadline = Date.now() + 180000;
		let ready = false;
		while (Date.now() < deadline) {
			try {
				const v = dbAdmin({ host: '127.0.0.1', port, user: 'root', password: spec.pass, action: 'version' });
				engines[spec.key] = { host: '127.0.0.1', port, user: 'root', password: spec.pass, version: v.version, image: spec.image };
				ready = true; break;
			} catch {}
			await new Promise((r) => setTimeout(r, 2000));
		}
		if (!ready) throw new Error(`${spec.key} container never became ready`);
		// Baseline WordPress-compatible global sql_mode for deterministic schema behavior.
		const cur = dbAdmin({ host: '127.0.0.1', port, user: 'root', password: spec.pass, action: 'scalar', sql: 'SELECT @@GLOBAL.sql_mode AS mode' }).rows[0].mode;
		const incompatible = new Set(['NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI', 'NO_BACKSLASH_ESCAPES']);
		const kept = cur.split(',').map((m) => m.trim()).filter((m) => m && !incompatible.has(m.toUpperCase()));
		dbAdmin({ host: '127.0.0.1', port, user: 'root', password: spec.pass, action: 'scalar', sql: `SET GLOBAL sql_mode='${kept.join(',')}'` });
		log(`${spec.key} ready: ${engines[spec.key].version} sql_mode=${kept.join(',')}`);
	}

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's266-native-'));
	const report = {
		ticket: 266,
		started_at: new Date().toISOString(),
		ai1wm_version: AI1WM_VERSION,
		ai1wm_edition: 'free (no Multisite Extension)',
		multisite_extension_status: 'not installed (paid proprietary extension; per user direction testing free edition and recording paid-extension gaps)',
		zip: { sha256: zipSha, filename: path.basename(zipPath) },
		engines: Object.fromEntries(Object.entries(engines).map(([k, v]) => [k, { version: v.version, image: v.image }])),
		scenarios: {},
	};

	async function startEnv(key, engineKey, layout) {
		const eng = engines[engineKey];
		const dbName = `s266_${runTag}_${key}`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'drop_db', name: dbName });
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: dbName });

		const envDir = path.join(workRoot, key);
		fs.mkdirSync(envDir, { recursive: true });
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', envDir], { stdio: ['ignore', 'pipe', 'pipe'] });
		const wpDir = path.join(envDir, 'wordpress');
		execFileSync('unzip', ['-q', '-o', ai1wmZip, '-d', path.join(wpDir, 'wp-content', 'plugins')], { stdio: ['ignore', 'pipe', 'pipe'] });
		const httpPort = await findFreePort();
		const base = `http://127.0.0.1:${httpPort}`;
		const domain = `127.0.0.1:${httpPort}`;
		const token = crypto.randomBytes(20).toString('hex');
		const password = 'S266Pass-' + crypto.randomBytes(6).toString('hex');

		writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass: eng.password, domain, legacyMultisite: layout === 'legacy' });
		if (layout === 'legacy') {
			await buildLegacyDb(eng, dbName, domain, eng.password);
		}

		// Enable Application Passwords locally and offline-mock non-loopback HTTP to avoid external stalls.
		fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's266-test.php'), `<?php
add_filter('wp_is_application_passwords_available', '__return_true');
add_filter('wp_is_application_passwords_available_for_user', '__return_true');
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	$mock = array('plugins'=>array(),'themes'=>array(),'no_update'=>array(),'translations'=>array(),'available_translations'=>array(),'offers'=>array(),'updates'=>array(),'upgrade'=>array());
	return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array('content-type'=>'application/json'),'body'=>wp_json_encode($mock),'cookies'=>array());
}, 999, 3);
`);
		fs.copyFileSync(path.join(__dirname, 'issue266-ai1wm-probe.php'), path.join(wpDir, 's266-probe.php'));
		const router = writeRouter(envDir, wpDir);

		const server = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', wpDir, router], {
			cwd: wpDir,
			env: { ...process.env, S266_TOKEN: token },
			detached: true,
			stdio: ['ignore', 'pipe', 'pipe'],
		});
		activeServers.add(server);

		try {
			{
				const deadline = Date.now() + 60000;
				let up = false;
				while (Date.now() < deadline) {
					if (server.exitCode !== null) throw new Error(`php -S exited early with code ${server.exitCode}`);
					try {
						const r = await fetch(`${base}/wp-login.php`, { redirect: 'manual', signal: AbortSignal.timeout(5000) });
						if (r.status === 200 || r.status === 302 || r.status === 404) { up = true; break; }
					} catch {}
					await new Promise((r) => setTimeout(r, 500));
				}
				if (!up) throw new Error('php -S server did not become ready within 60s');
			}
			if (layout !== 'legacy') {
				const inst = await fetch(`${base}/wp-admin/install.php?step=2`, {
					method: 'POST',
					headers: { 'content-type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({ weblog_title: `S266 ${key}`, user_name: 'admin', admin_password: password, admin_password2: password, admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
					signal: AbortSignal.timeout(120000),
				});
				if (inst.status !== 200) throw new Error(`Fresh install HTTP ${inst.status}`);
			}
			// Activate AI1WM network-wide via authenticated cookie or temp helper? Use REST with Application Password.
			// Create an application password and network-activate plugin via a small setup endpoint? Simpler: activate via wp-admin network/plugins UI or direct DB option update via scalar.
			return { key, base, token, domain, dbName, eng, wpDir, server, password, layout, engineKey };
		} catch (err) {
			try { process.kill(-server.pid, 'SIGKILL'); } catch {}
			throw err;
		}
	}

	async function probe(env, action, extra = {}) {
		const r = await fetch(`${env.base}/s266-probe.php?token=${env.token}`, {
			method: 'POST',
			headers: { 'content-type': 'application/json' },
			body: JSON.stringify({ action, ...extra }),
			signal: AbortSignal.timeout(240000),
		});
		const txt = await r.text();
		try { return JSON.parse(txt); } catch {
			throw new Error(`Probe ${action} non-JSON HTTP ${r.status}: ${txt.slice(0, 600)}`);
		}
	}

	function dbTables(eng, dbName) {
		return dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'tables', schemas: [dbName] })[dbName];
	}

	// Activate AI1WM network-wide directly via SQL option (active_sitewide_plugins) to avoid login loopbacks.
	function summarizeExport(label, info, exp) {
		const p = info.physical;
		const sqlErrs = String(exp.debug_log_added || '').split('\n').filter((l) => /WordPress database error/i.test(l));
		const phpWarns = String(exp.debug_log_added || '').split('\n').filter((l) => /PHP Warning/i.test(l) && !/Deprecated/i.test(l));
		return {
			label,
			ai1wm_prefix_1: info.ai1wm_prefix_1,
			ai1wm_prefix_2: info.ai1wm_prefix_2,
			expected_prefix_1: info.expected_prefix_1,
			expected_prefix_2: info.expected_prefix_2,
			site_health_status: info.site_health_status,
			site_health_label: info.site_health_label,
			pipeline_error: exp.pipeline ? exp.pipeline.error : (exp.probe_exception || exp.last_php_error || exp.error || (exp.exited_before_json ? 'exited_before_json' : null)),
			exited_before_json: exp.exited_before_json || false,
			pipeline_iterations: exp.pipeline ? exp.pipeline.iterations : (exp.pipeline_state && exp.pipeline_state.iteration) || null,
			pipeline_stall: exp.pipeline ? exp.pipeline.stall_detected : null,
			pipeline_params: exp.pipeline ? exp.pipeline.params_summary : (exp.pipeline_state && exp.pipeline_state.params_offsets) || null,
			pipeline_capped: exp.pipeline ? exp.pipeline.iterations_capped : null,
			tables_csv: exp.tables_csv || null,
			sql_summary: exp.sql_summary || null,
			package_blog_id: exp.package_blog_id,
			package_url: exp.package_url,
			archive_name: exp.archive_path ? path.basename(exp.archive_path) : null,
			archive_path: exp.archive_path,
			archive_size: exp.archive_size,
			sql_errors_in_log: sqlErrs,
			php_warnings_count_in_log: phpWarns.length,
			sample_php_warnings: phpWarns.slice(0, 6),
			physical_sites_after: p ? { tables_count: p.tables.length, blogs_rows: p.blogs_rows } : null,
		};
	}

	function summarizeImport(label, exp) {
		const p = exp.physical || {};
		const dbg = String(exp.debug_log_added || '');
		const sqlErrs = dbg.split('\n').filter((l) => /WordPress database error/i.test(l));
		const phpFatals = dbg.split('\n').filter((l) => /Fatal error|Uncaught /i.test(l));
		const pluginTables = (p.tables || []).filter((t) => t.includes('plugin_owned'));
		return {
			label,
			pipeline_error: exp.pipeline ? exp.pipeline.error : (exp.probe_exception || exp.import_error_pre || exp.last_php_error || (exp.exited_before_json ? 'exited_before_json' : null)),
			pipeline_ran: exp.pipeline ? exp.pipeline.ran : null,
			visited_prios: exp.pipeline ? exp.pipeline.visited_prios : null,
			exit_reason: exp.pipeline ? exp.pipeline.exit_reason : null,
			initial_filter_keys: exp.pipeline ? exp.pipeline.initial_filter_keys : null,
			stall_detected: exp.pipeline ? exp.pipeline.stall_detected : null,
			filters_count: exp.pipeline ? exp.pipeline.filters_count : null,
			params_summary: exp.pipeline ? exp.pipeline.params_summary : null,
			exited_before_json: exp.exited_before_json || false,
			pipeline_capped: exp.pipeline ? exp.pipeline.iterations_capped : null,
			pipeline_iterations: exp.pipeline ? exp.pipeline.iterations : null,
			ai1wm_error_log: exp.ai1wm_error_log || null,
			tables_count: (p.tables || []).length,
			tables: p.tables || [],
			blogs_rows: p.blogs_rows || [],
			options_tables: p.options_tables || {},
			posts_tables: p.posts_tables || {},
			capability_meta_keys: p.capability_meta_keys || [],
			plugin_owned_tables: pluginTables,
			plugin_owned_rows: p.plugin_owned_rows || {},
			serialized_url_options: p.serialized_url_options || {},
			post_content_rows: p.post_content_rows || {},
			sql_errors_count: sqlErrs.length,
			sample_sql_errors: sqlErrs.slice(0, 10),
			php_fatal_lines: phpFatals.slice(0, 5),
		};
	}

	async function stopEnv(env) {
		try { process.kill(-env.server.pid, 'SIGKILL'); } catch {}
		try { env.server.kill('SIGKILL'); } catch {}
		activeServers.delete(env.server);
	}

	try {
		// 1. Source exports: fresh padded on MySQL, fresh padded on MariaDB, legacy on MySQL.
		const sources = {};
		for (const [key, engKey, layout] of [['padded-source-mysql', 'mysql', 'fresh'], ['padded-source-mariadb', 'mariadb', 'fresh'], ['legacy-source-mysql', 'mysql', 'legacy']]) {
			log(`Running source export scenario: ${key}`);
			try {
				const env = await startEnv(key, engKey, layout);
				try {
					await probe(env, 'activate');
					const info0 = await probe(env, 'info');
					if (!info0.ai1wm_loaded) throw new Error('AI1WM did not load after activate_plugin: ' + JSON.stringify({ sites: info0.sites, active_err: info0 }));
					const seed = await probe(env, 'seed', { domain: env.domain });
					const info = await probe(env, 'info');
					const exp = await probe(env, 'export');
					sources[key] = summarizeExport(key, info, exp);
					sources[key].source_seed = { site2_id: seed.site2_id, editor_uid: seed.editor_uid };
					sources[key].initial_info = { width: info.physical.width, is_multisite: info.physical.is_multisite, sites: info.sites, initial_tables: info.physical.tables };
					if (key === 'padded-source-mysql') {
						log('Running site-2 subsite export via options.sites on same padded MySQL source');
						const subExp = await probe(env, 'export', { sites_filter: [seed.site2_id] });
						report.scenarios['padded-subsite2-export-mysql'] = summarizeExport('padded-subsite2-export-mysql', info, subExp);
					}
				} finally {
					await stopEnv(env);
				}
			} catch (err) {
				sources[key] = { label: key, harness_error: String(err && err.stack || err) };
			}
			report.scenarios[key] = sources[key];
		}

		// 2. Disposable destination imports using real exported archives.
		const importPlans = [
			['import-padded-from-padded-mysql', 'mysql', 'fresh', 'padded-source-mysql'],
			['import-padded-from-legacy-mysql', 'mysql', 'fresh', 'legacy-source-mysql'],
			['import-legacy-from-legacy-mysql', 'mysql', 'legacy', 'legacy-source-mysql'],
		];
		for (const [key, engKey, layout, srcKey] of importPlans) {
			log(`Running import scenario: ${key} <- ${srcKey}`);
			try {
				const env = await startEnv(key, engKey, layout);
				try {
					await probe(env, 'activate');
					const infoBefore = await probe(env, 'info');
					const srcInfo = sources[srcKey];
					const expImport = await probe(env, 'import', {
						archive_path: srcInfo.archive_path,
						archive_name: `from-${srcKey}.wpress`,
					});
					const externalTables = dbTables(env.eng, env.dbName);
					report.scenarios[key] = summarizeImport(key, expImport);
					report.scenarios[key].source_label = srcKey;
					report.scenarios[key].before_import_sites = infoBefore.sites;
					report.scenarios[key].external_inventory_tables_count = externalTables.length;
					report.scenarios[key].external_inventory_tables = externalTables;
				} finally {
					await stopEnv(env);
				}
			} catch (err) {
				report.scenarios[key] = { label: key, harness_error: String(err && err.stack || err) };
			}
		}
	} finally {
		await cleanup();
		report.finished_at = new Date().toISOString();
		fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
		fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
		log(`Report written: ${reportPath}`);
	}
	// Fail CI only on harness/probe malfunctions, not on plugin incompatibility results.
	const harnessProblems = [];
	for (const [k, v] of Object.entries(report.scenarios)) {
		if (!v) { harnessProblems.push(`${k}: missing result`); continue; }
		if (v.harness_error) harnessProblems.push(`${k}: ${v.harness_error.split('\n')[0]}`);
		if (v.probe_exception || v.exited_before_json) harnessProblems.push(`${k}: probe exception or early exit`);
	}
	if (harnessProblems.length) {
		console.error(`Harness failures detected (${harnessProblems.length}): ${harnessProblems.join('; ')}`);
		process.exit(1);
	}
}

main().catch((err) => {
	console.error(err);
	process.exit(1);
});
