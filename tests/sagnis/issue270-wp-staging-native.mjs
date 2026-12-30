#!/usr/bin/env node
/**
 * Native MySQL/MariaDB verification of WP Staging free (Basic) 4.25.0 — Sagnis #270.
 * Executes real WP Staging task execute() methods on stock/legacy and padded Multisite
 * and measures table/prefix recognition helpers without bypassing commercial gates.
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
const reportPath = getOpt('report', '/tmp/issue270-native-report.json');
const WP_CLI_BIN = process.env.WP_CLI_BIN || getOpt('wp-cli', 'wp');
const WPS_VERSION = '4.25.0';
const log = (m) => console.log(`[issue270] ${m}`);

function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => { const p = srv.address().port; srv.close(() => resolve(p)); });
	});
}

function dbAdmin(payload) {
	const script = path.join(__dirname, 'issue228-db-admin.php');
	return JSON.parse(execFileSync('php', [script, JSON.stringify(payload)], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 }));
}

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(32).toString('hex');
	const lines = [
		'<?php', "$table_prefix = 'wp_';",
		`define('DB_NAME', ${JSON.stringify(cfg.dbName)});`, `define('DB_USER', 'root');`,
		`define('DB_PASSWORD', ${JSON.stringify(cfg.dbPass)});`, `define('DB_HOST', ${JSON.stringify(`127.0.0.1:${cfg.dbPort}`)});`,
		`define('DB_CHARSET', 'utf8mb4');`, `define('DB_COLLATE', 'utf8mb4_unicode_ci');`,
		`define('WP_DEBUG', true);`, `define('WP_DEBUG_LOG', true);`, `define('WP_DEBUG_DISPLAY', false);`,
		`define('AUTOMATIC_UPDATER_DISABLED', true);`, `define('WP_AUTO_UPDATE_CORE', false);`, `define('DISABLE_WP_CRON', true);`,
	];
	if (cfg.multisite) {
		lines.push(
			`define('WP_ALLOW_MULTISITE', true);`, `define('MULTISITE', true);`, `define('SUBDOMAIN_INSTALL', false);`,
			`define('DOMAIN_CURRENT_SITE', ${JSON.stringify(cfg.domain)});`, `define('PATH_CURRENT_SITE', '/');`,
			`define('SITE_ID_CURRENT_SITE', 1);`, `define('BLOG_ID_CURRENT_SITE', 1);`
		);
	}
	lines.push(
		`define('AUTH_KEY', '${salt()}');`, `define('SECURE_AUTH_KEY', '${salt()}');`, `define('LOGGED_IN_KEY', '${salt()}');`, `define('NONCE_KEY', '${salt()}');`,
		`define('AUTH_SALT', '${salt()}');`, `define('SECURE_AUTH_SALT', '${salt()}');`, `define('LOGGED_IN_SALT', '${salt()}');`, `define('NONCE_SALT', '${salt()}');`,
		`/* That's all, stop editing! Happy publishing. */`,
		`if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }`,
		`require_once ABSPATH . 'wp-settings.php';`, ''
	);
	fs.writeFileSync(path.join(wpDir, 'wp-config.php'), lines.join('\n'));
}

function runPhpFile(file, cwd, extraEnv = {}) {
	const r = spawnSync('php', [file], { cwd, encoding: 'utf8', env: { ...process.env, ...extraEnv }, maxBuffer: 32 * 1024 * 1024, timeout: 120000 });
	return { status: r.status, stdout: r.stdout || '', stderr: r.stderr || '' };
}

async function main() {
	const cacheDir = path.join(os.tmpdir(), 'sagnis-plugins-cache');
	fs.mkdirSync(cacheDir, { recursive: true });
	const wpsZip = path.join(cacheDir, `wp-staging.${WPS_VERSION}.zip`);
	if (!fs.existsSync(wpsZip)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', `https://downloads.wordpress.org/plugin/wp-staging.${WPS_VERSION}.zip`, '-o', wpsZip]);
	}
	const wpsSha = crypto.createHash('sha256').update(fs.readFileSync(wpsZip)).digest('hex');
	const wpVer = execFileSync(WP_CLI_BIN, ['--version'], { encoding: 'utf8' }).trim();
	log(`WP-CLI: ${wpVer}`);

	const startedContainers = [];
	const cleanup = () => {
		for (const c of startedContainers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} }
	};
	process.on('SIGINT', () => { cleanup(); process.exit(130); });
	process.on('SIGTERM', () => { cleanup(); process.exit(143); });

	const engines = {};
	for (const spec of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
		const port = await findFreePort();
		const name = `s270-${spec.key}-${process.pid}`;
		const pass = crypto.randomBytes(10).toString('hex');
		const envName = spec.key === 'mysql' ? 'MYSQL_ROOT_PASSWORD' : 'MARIADB_ROOT_PASSWORD';
		const r = spawnSync('docker', ['run', '-d', '--name', name, '-e', `${envName}=${pass}`, '-p', `127.0.0.1:${port}:3306`, spec.image], { encoding: 'utf8' });
		if (r.status !== 0) throw new Error(`docker run ${spec.image} failed: ${r.stderr}`);
		startedContainers.push(name);
		const deadline = Date.now() + 180000;
		while (Date.now() < deadline) {
			try {
				const v = dbAdmin({ host: '127.0.0.1', port, user: 'root', password: pass, action: 'version' });
				engines[spec.key] = { host: '127.0.0.1', port, user: 'root', password: pass, version: v.version, image: spec.image };
				break;
			} catch {}
			await new Promise((res) => setTimeout(res, 2000));
		}
		if (!engines[spec.key]) throw new Error(`${spec.key} never ready`);
		const eng = engines[spec.key];
		const cur = dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', sql: 'SELECT @@GLOBAL.sql_mode AS mode' }).rows[0].mode;
		const incompatible = new Set(['NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI', 'NO_BACKSLASH_ESCAPES']);
		const kept = cur.split(',').map((m) => m.trim()).filter((m) => m && !incompatible.has(m.toUpperCase()));
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', sql: `SET GLOBAL sql_mode='${kept.join(',')}'` });
		log(`${spec.key} ready: ${eng.version}`);
	}

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's270-native-'));
	const runTag = crypto.randomBytes(4).toString('hex');
	const report = {
		ticket: 270,
		started_at: new Date().toISOString(),
		product: { name: 'WP Staging', version: WPS_VERSION, edition: 'Free (Basic) edition (WordPress.org zip)', zip_sha256: wpsSha },
		wp_cli_version: wpVer,
		php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		engines: Object.fromEntries(Object.entries(engines).map(([k, v]) => [k, { version: v.version, image: v.image }])),
		environments: {},
	};

	function runWp(env, wpArgs, opts = {}) {
		const argsAll = [...wpArgs, `--path=${env.wpDir}`];
		if (!opts.noUrl) argsAll.push(`--url=${opts.url || env.mainUrl}`);
		argsAll.push('--no-color');
		const r = spawnSync(WP_CLI_BIN, argsAll, {
			cwd: env.wpDir,
			encoding: 'utf8',
			maxBuffer: 64 * 1024 * 1024,
			timeout: opts.timeout || 180000,
			env: {
				...process.env,
				HOME: env.envDir,
				WP_CLI_PACKAGES_DIR: path.join(env.envDir, 'empty-wp-cli-packages'),
				...(opts.env || {}),
			},
		});
		return { code: r.status, signal: r.signal || null, stdout: r.stdout || '', stderr: r.stderr || '' };
	}

	function runProbe(env, action, payload = {}) {
		const r = runWp(env, ['eval-file', path.join(__dirname, 'issue270-wp-staging-probe.php')], {
			noUrl: env.noUrl,
			timeout: 240000,
			env: { WPS_ACTION: String(action), WPS_JSON: JSON.stringify(payload || {}) },
		});
		const line = (r.stdout + '\n' + r.stderr).split('\n').filter((l) => l.includes('WPSJSON:')).pop();
		if (!line) {
			throw new Error(`Probe ${action} no JSON (exit ${r.code}): stderr=${r.stderr.slice(-600)} stdout=${r.stdout.slice(-600)}`);
		}
		const j = JSON.parse(line.slice(line.indexOf('WPSJSON:') + 'WPSJSON:'.length).trim());
		if (j.probe_exception) throw new Error(`Probe ${action} exception: ${j.probe_exception.message}`);
		return j;
	}

	function physicalTables(env) {
		return dbAdmin({ host: env.eng.host, port: env.eng.port, user: env.eng.user, password: env.eng.password, action: 'tables', schemas: [env.dbName] })[env.dbName] || [];
	}

	async function createSiteOn(env, pathPart, domain = 'localhost') {
		const f = path.join(env.envDir, `create-site-${pathPart.replace(/\W+/g, '_')}.php`);
		fs.writeFileSync(f, `<?php
try {
	$_SERVER['HTTP_HOST'] = '${domain}'; $_SERVER['SERVER_NAME'] = '${domain}'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['SERVER_PORT'] = '80'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	require '${env.wpDir}/wp-load.php';
	$site_id = wpmu_create_blog( '${domain}', '${pathPart}', 'Site ${pathPart}', 1, array(), 1 );
	if ( is_wp_error( $site_id ) ) { echo 'SITE_ERR:' . $site_id->get_error_message(); exit(1); }
	switch_to_blog( (int) $site_id );
	update_option( 'home', 'http://${domain}' . rtrim('${pathPart}', '/') );
	update_option( 'siteurl', 'http://${domain}' . rtrim('${pathPart}', '/') );
	restore_current_blog();
	echo 'SITE_ID=' . $site_id;
} catch ( Throwable $e ) {
	echo 'FATAL_MSG:' . $e->getMessage(); exit(2);
}
`);
		const r = runPhpFile(f, env.wpDir);
		const m = r.stdout.match(/SITE_ID=(\d+)/);
		if (!m) throw new Error(`createSiteOn failed: ${r.stderr}\n${r.stdout.slice(-500)}`);
		return Number(m[1]);
	}

	async function startEnv(key, engineKey, layout) {
		const eng = engines[engineKey];
		const dbName = `s270_${runTag}_${key}`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'drop_db', name: dbName });
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: dbName });
		const envDir = path.join(workRoot, key);
		fs.mkdirSync(envDir, { recursive: true });
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', envDir], { stdio: ['ignore', 'pipe', 'pipe'] });
		const wpDir = path.join(envDir, 'wordpress');
		const httpPort = await findFreePort();
		const base = `http://127.0.0.1:${httpPort}`;
		const isLegacy = layout === 'legacy';
		writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass: eng.password, domain: 'localhost', multisite: isLegacy });

		const router = path.join(envDir, 'router.php');
		fs.writeFileSync(router, `<?php
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$full = realpath(${JSON.stringify(wpDir)} . $path);
if (false !== $full && str_starts_with($full, ${JSON.stringify(wpDir)}) && (is_file($full) || is_dir($full))) { return false; }
chdir(${JSON.stringify(wpDir)}); require ${JSON.stringify(wpDir)} . '/index.php'; return true;
`);
		const srv = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', wpDir, router], { cwd: wpDir, detached: true, stdio: ['ignore', 'pipe', 'pipe'] });
		try {
			let up = false;
			for (let i = 0; i < 100; i++) {
				try { const r = await fetch(`${base}/wp-login.php`, { redirect: 'manual', signal: AbortSignal.timeout(3000) }); if (r.status === 200 || r.status === 302) { up = true; break; } } catch {}
				await new Promise((r) => setTimeout(r, 500));
			}
			if (!up) throw new Error(`php -S for ${key} never ready`);
			if (isLegacy) {
				const legFile = path.join(envDir, 'install-legacy.php');
				fs.writeFileSync(legFile, `<?php
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['SERVER_NAME'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['SERVER_PORT'] = '80'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('WP_INSTALLING', true);
require '${wpDir}/wp-load.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/network.php';
global $wpdb;
foreach ( $wpdb->tables( 'ms_global' ) as $k => $v ) { $wpdb->$k = $v; }
wp_install('Legacy WPS270', 'admin', 'admin@example.test', 1, '', 'AdminPass-12345678', 'en_US');
update_option('home', 'http://localhost');
update_option('siteurl', 'http://localhost');
install_network();
populate_network(1, 'localhost', 'admin@example.test', 'Legacy WPS270', '/', false);
if ( ! $wpdb->get_var("SELECT blog_id FROM $wpdb->blogs WHERE blog_id = 1") ) {
	$wpdb->insert($wpdb->blogs, array('blog_id'=>1,'site_id'=>1,'domain'=>'localhost','path'=>'/','public'=>1,'registered'=>current_time('mysql')));
}
if ( ! get_site_option('main_site') ) update_site_option('main_site', 1);
if ( ! get_site_option('site_admins') ) update_site_option('site_admins', array('admin'));
echo 'LEGACY_OK';
`);
				const rl = runPhpFile(legFile, wpDir);
				if (!rl.stdout.includes('LEGACY_OK')) throw new Error(`Legacy install failed: ${rl.stderr}\n${rl.stdout.slice(-500)}`);
			} else {
				const inst = await fetch(`${base}/wp-admin/install.php?step=2`, {
					method: 'POST',
					headers: { 'content-type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({ weblog_title: `WPS ${key}`, user_name: 'admin', admin_password: 'AdminPass-12345678', admin_password2: 'AdminPass-12345678', admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
					signal: AbortSignal.timeout(120000),
				});
				const body = await inst.text();
				if (inst.status !== 200 || (!body.includes('Success!') && !body.includes('Sagnis has been installed'))) {
					throw new Error(`Fresh install failed HTTP ${inst.status}`);
				}
				dbAdmin({ ...eng, action: 'scalar', db: dbName, sql: `UPDATE wp_blogs SET domain='localhost' WHERE blog_id=1` });
				dbAdmin({ ...eng, action: 'scalar', db: dbName, sql: `UPDATE wp_site SET domain='localhost' WHERE id=1` });
				dbAdmin({ ...eng, action: 'scalar', db: dbName, sql: "UPDATE wp_00001_options SET option_value='http://localhost' WHERE option_name IN ('siteurl','home')" });
				const cfgFile = path.join(wpDir, 'wp-config.php');
				let cfgTxt = fs.readFileSync(cfgFile, 'utf8');
				cfgTxt = cfgTxt.replace(/define\(\s*['"]DOMAIN_CURRENT_SITE['"]\s*,\s*['"][^'"]*['"]\s*\)\s*;?/g, "define('DOMAIN_CURRENT_SITE', 'localhost');");
				fs.writeFileSync(cfgFile, cfgTxt);
			}
		} finally {
			try { process.kill(-srv.pid, 'SIGKILL'); } catch {}
			try { srv.kill('SIGKILL'); } catch {}
		}

		execFileSync('unzip', ['-q', '-o', wpsZip, '-d', path.join(wpDir, 'wp-content', 'plugins')], { stdio: ['ignore', 'pipe', 'pipe'] });
		fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's270-offline.php'), `<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array('content-type'=>'application/json'),'body'=>wp_json_encode(array('plugins'=>array(),'themes'=>array(),'no_update'=>array(),'translations'=>array(),'offers'=>array())),'cookies'=>array());
}, 999, 3);
`);

		const env = { key, eng, engineKey, layout, envDir, wpDir, mainUrl: 'http://localhost', dbName, noUrl: true };
		const act = runWp(env, ['plugin', 'activate', 'wp-staging'], { noUrl: true });
		const boot = runWp(env, ['eval', 'global $wpdb; echo get_current_blog_id() . "|" . $wpdb->prefix . "|" . (class_exists("WPStaging\\\\Core\\\\WPStaging") ? "wps-loaded" : "no-wps");'], { noUrl: true });
		env.site2_id = await createSiteOn(env, '/sub2/');
		report.environments[key] = { layout, engine: eng.version, activate_exit: act.code, activate_stderr: act.stderr.slice(-400), bootstrap: boot.stdout.trim() };
		if (act.code !== 0 || !boot.stdout.includes('wps-loaded')) {
			throw new Error(`WP Staging activation failed on ${key}: ${JSON.stringify(report.environments[key])}`);
		}
		return env;
	}

	try {
		const scenarios = [
			['legacy-mysql-main', 'mysql', 'legacy', 1],
			['legacy-mysql-subsite2', 'mysql', 'legacy', 2],
			['padded-mysql-main', 'mysql', 'fresh', 1],
			['padded-mysql-subsite2', 'mysql', 'fresh', 2],
			['padded-mariadb-main', 'mariadb', 'fresh', 1],
			['padded-mariadb-subsite2', 'mariadb', 'fresh', 2],
		];
		for (const [label, engineKey, layout, contextBlog] of scenarios) {
			log(`Running ${label}`);
			const env = await startEnv(label, engineKey, layout);
			runProbe(env, 'seed_site', { blog_id: 1, tag: layout === 'legacy' ? 'leg1' : 'pad1' });
			runProbe(env, 'seed_site', { blog_id: env.site2_id, tag: layout === 'legacy' ? 'leg2' : 'pad2' });

			const tablesBefore = physicalTables(env);
			const stagingDirsBefore = fs.readdirSync(env.wpDir).filter((n) => n.toLowerCase().includes('wstest'));
			const run = runProbe(env, 'run_tasks', { switch_to: contextBlog });
			const tablesAfter = physicalTables(env);
			const stagingDirsAfter = fs.readdirSync(env.wpDir).filter((n) => n.toLowerCase().includes('wstest'));
			const pt = runProbe(env, 'prefix_and_tables', { switch_to: contextBlog });

			const addedTables = tablesAfter.filter((t) => !tablesBefore.includes(t));
			const removedTables = tablesBefore.filter((t) => !tablesAfter.includes(t));
			const newDirs = stagingDirsAfter.filter((d) => !stagingDirsBefore.includes(d));

			const taskSummary = {};
			for (const [k, t] of Object.entries(run.tasks || {})) {
				const gMsg = t.guard_message || '';
				const reachedMultisiteGate = t.guard_threw === true && t.guard_class === 'RuntimeException' && /multisite/i.test(gMsg);
				const noSideEffects = addedTables.length === 0 && removedTables.length === 0 && newDirs.length === 0;
				taskSummary[k] = {
					guard_invoked: t.guard_threw !== undefined,
					guard_threw: t.guard_threw,
					guard_class: t.guard_class || null,
					guard_message: gMsg || null,
					execute_attempt_returned: t.execute_returned !== undefined ? t.execute_returned : t.returned,
					execute_attempt_fail_reason: t.requirement_fail_reason || null,
					execute_attempt_thrown: t.execute_thrown || t.thrown || null,
					reached_multisite_free_guard: reachedMultisiteGate,
					no_side_effects: noSideEffects,
					// unsupported_path: free edition explicitly blocks this Multisite path as Pro-only (paid extension untested).
					classification: reachedMultisiteGate && noSideEffects ? 'unsupported_path' : (reachedMultisiteGate ? 'inconclusive' : 'inconclusive'),
				};
			}

			report[label] = {
				layout, engine: env.eng.version, context_blog_id: contextBlog,
				plugin_version: run.plugin_version, is_pro: run.is_pro,
				blog_restored_to_caller: run.blog_restored_to_caller,
				tasks: taskSummary,
				db_side_effects: { added_tables: addedTables, removed_tables: removedTables, new_staging_dirs: newDirs },
				prefix_and_tables: pt,
			};
			log(`${label} tasks: ${Object.entries(taskSummary).map(([k, v]) => `${k}=${v.classification}`).join(', ')}`);
		}
	} catch (err) {
		report.harness_error = String(err && err.stack || err);
		console.error(`HARNESS ERROR: ${report.harness_error}`);
	} finally {
		report.finished_at = new Date().toISOString();
		fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
		fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
		cleanup();
		log(`Report written: ${reportPath}`);
	}

	if (report.harness_error) process.exit(1);
}

main().catch((err) => {
	console.error(err && err.stack || err);
	process.exit(1);
});
