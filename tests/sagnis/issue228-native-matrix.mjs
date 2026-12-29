#!/usr/bin/env node
/**
 * Native MySQL / MariaDB verification matrix for Sagnis issue #228.
 *
 * Runs Sagnis from a packaged ZIP on native PHP (`php -S`) with real mysqli
 * connections to Docker MySQL and MariaDB servers — not Playground/SQLite.
 *
 * Usage:
 *   node tests/sagnis/issue228-native-matrix.mjs --zip=dist/sagnis-test.zip --report=/tmp/issue228-report.json
 *
 * Options:
 *   --zip=<path>       Sagnis ZIP to test (default: dist/sagnis-test.zip).
 *   --report=<path>    Write detailed JSON evidence report to this file.
 *   --envs=<id,id>     Comma-separated subset of environment IDs (default: all).
 *   --use-running-containers
 *                      Reuse already-running containers s228-mysql (port 33084)
 *                      and s228-mariadb (port 33114) with root password s228rootpass
 *                      instead of starting/removing fresh Docker containers.
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import crypto from 'node:crypto';
import net from 'node:net';
import { spawn, execFileSync, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';
import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..', '..');

const args = process.argv.slice(2);
const getOpt = (name, def = '') => {
	const eq = args.find((a) => a.startsWith(`--${name}=`));
	if (eq) return eq.slice(name.length + 3);
	const idx = args.indexOf(`--${name}`);
	if (idx !== -1 && args[idx + 1] && !args[idx + 1].startsWith('--')) return args[idx + 1];
	return def;
};

const zipArg = getOpt('zip', path.join(repoRoot, 'dist', 'sagnis-test.zip'));
const zipPath = path.resolve(zipArg);
if (!fs.existsSync(zipPath)) throw new Error(`ZIP not found: ${zipPath}`);

const reportPath = getOpt('report', '');
const envFilter = (getOpt('envs', '') || '').split(',').map((s) => s.trim()).filter(Boolean);
const useRunning = args.includes('--use-running-containers');

const HYPERDB_SHA = 'a85272821fb80fb09b8faac614b2126f6439def5';
const LDB_TAG = '5.3.2';
const QM_VERSION = '4.2.0';

const DROPIN_VERSIONS = {
	hyperdb: `HyperDB ${HYPERDB_SHA}`,
	ludicrousdb: `LudicrousDB ${LDB_TAG} (commit 72b4b8fbd7353828213885fcf3c0c88d3ab9cd52)`,
	qm: `Query Monitor ${QM_VERSION}`,
};

const ALL_ENVIRONMENTS = [
	{ id: 'mysql-clean', engine: 'mysql', layout: 'fresh', dropin: null },
	{ id: 'mariadb-clean', engine: 'mariadb', layout: 'fresh', dropin: null },
	{ id: 'mysql-legacy', engine: 'mysql', layout: 'legacy', dropin: null },
	{ id: 'mariadb-legacy', engine: 'mariadb', layout: 'legacy', dropin: null },
	{ id: 'mysql-hyperdb', engine: 'mysql', layout: 'fresh', dropin: 'hyperdb' },
	{ id: 'mariadb-hyperdb', engine: 'mariadb', layout: 'fresh', dropin: 'hyperdb' },
	{ id: 'mysql-ludicrousdb', engine: 'mysql', layout: 'fresh', dropin: 'ludicrousdb' },
	{ id: 'mariadb-ludicrousdb', engine: 'mariadb', layout: 'fresh', dropin: 'ludicrousdb' },
	{ id: 'mysql-qm', engine: 'mysql', layout: 'fresh', dropin: 'qm' },
	{ id: 'mariadb-qm', engine: 'mariadb', layout: 'fresh', dropin: 'qm' },
];
const PLAYWRIGHT_ENV_IDS = new Set(['mysql-clean', 'mariadb-clean', 'mysql-qm', 'mariadb-qm']);

function log(msg) {
	console.log(`[issue228] ${msg}`);
}

async function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => {
			const addr = srv.address();
			const port = typeof addr === 'object' && addr ? addr.port : 0;
			srv.close(() => resolve(port));
		});
	});
}

function runPhpJson(payload, scriptName = 'issue228-db-admin.php') {
	const script = path.join(__dirname, scriptName);
	const out = execFileSync('php', [script, JSON.stringify(payload)], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
	return JSON.parse(out);
}

function docker(args, opts = {}) {
	const res = spawnSync('docker', args, { encoding: 'buffer', maxBuffer: 256 * 1024 * 1024, ...opts });
	return res;
}

function downloadFile(url, dest) {
	fs.mkdirSync(path.dirname(dest), { recursive: true });
	execFileSync('curl', ['-fsSL', '--retry', '3', url, '-o', dest], { stdio: ['ignore', 'pipe', 'pipe'] });
}

function ensureDropinSources(cacheDir) {
	const sources = {};
	// HyperDB
	const hdbDir = path.join(cacheDir, `HyperDB-${HYPERDB_SHA}`);
	if (!fs.existsSync(path.join(hdbDir, 'db.php'))) {
		const tar = path.join(cacheDir, `hyperdb-${HYPERDB_SHA}.tar.gz`);
		downloadFile(`https://codeload.github.com/Automattic/HyperDB/tar.gz/${HYPERDB_SHA}`, tar);
		execFileSync('tar', ['xzf', tar, '-C', cacheDir]);
	}
	sources.hyperdb = hdbDir;

	// LudicrousDB
	const ldbRoot = path.join(cacheDir, `ludicrousdb-${LDB_TAG}`);
	if (!fs.existsSync(path.join(ldbRoot, 'ludicrousdb.php'))) {
		const tar = path.join(cacheDir, `ludicrousdb-${LDB_TAG}.tar.gz`);
		downloadFile(`https://codeload.github.com/stuttter/ludicrousdb/tar.gz/refs/tags/${LDB_TAG}`, tar);
		execFileSync('tar', ['xzf', tar, '-C', cacheDir]);
	}
	sources.ludicrousdb = ldbRoot;

	// Query Monitor
	const qmDir = path.join(cacheDir, `qm-${QM_VERSION}`, 'query-monitor');
	if (!fs.existsSync(path.join(qmDir, 'query-monitor.php'))) {
		const zip = path.join(cacheDir, `query-monitor.${QM_VERSION}.zip`);
		downloadFile(`https://downloads.wordpress.org/plugin/query-monitor.${QM_VERSION}.zip`, zip);
		const dest = path.dirname(qmDir);
		fs.mkdirSync(dest, { recursive: true });
		execFileSync('unzip', ['-q', '-o', zip, '-d', dest]);
	}
	sources.qm = qmDir;
	return sources;
}

async function ensurePristineWpSrc() {
	const cacheRoot = path.join(os.tmpdir(), 'sagnis-pristine-720-full');
	const srcDir = path.join(cacheRoot, 'wordpress-develop-790d8bafc313b3d151e7bb8f0e87749a56c2038e', 'src');
	if (!fs.existsSync(path.join(srcDir, 'wp-load.php'))) {
		fs.mkdirSync(cacheRoot, { recursive: true });
		const tar = path.join(os.tmpdir(), 'wpdev-7.2-baseline.tar.gz');
		execFileSync('curl', ['-fsSL', '--retry', '3', 'https://codeload.github.com/WordPress/wordpress-develop/tar.gz/790d8bafc313b3d151e7bb8f0e87749a56c2038e', '-o', tar]);
		execFileSync('tar', ['xzf', tar, '-C', cacheRoot]);
	}
	return srcDir;
}

async function createLegacyDatabase(env, eng) {
	const pristineSrc = await ensurePristineWpSrc();
	const bDir = fs.mkdtempSync(path.join(os.tmpdir(), 's228-legacy-build-'));
	const wpDir = path.join(bDir, 'wordpress');
	fs.mkdirSync(wpDir, { recursive: true });
	fs.cpSync(pristineSrc, wpDir, { recursive: true });
	writeWpConfig(wpDir, {
		dbName: env.dbNames[0],
		dbUser: eng.user,
		dbPass: eng.password,
		dbPort: eng.port,
	});

	const commonEnv = { ...process.env, S228_FIXTURE_DOMAIN: env.domain };
	const s1 = path.join(bDir, 's1.php');
	fs.writeFileSync(s1, `<?php
$_SERVER['HTTP_HOST'] = getenv('S228_FIXTURE_DOMAIN');
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('WP_INSTALLING', true);
require __DIR__ . '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/network.php';
global $wpdb;
foreach ( $wpdb->tables( 'ms_global' ) as $k => $v ) { $wpdb->$k = $v; }
$res = wp_install('Legacy Network', 'admin', 'admin@example.test', 1, '', 'LegacyPass123', 'en_US');
install_network();
$net = populate_network(1, getenv('S228_FIXTURE_DOMAIN'), 'admin@example.test', 'Legacy Network', '/', false);
if ( is_wp_error( $net ) && 'siteid_exists' !== $net->get_error_code() ) { fwrite(STDERR, $net->get_error_message()); exit(1); }
if ( ! $wpdb->get_var("SELECT blog_id FROM $wpdb->blogs WHERE blog_id = 1") ) {
	$wpdb->insert($wpdb->blogs, array('blog_id'=>1,'site_id'=>1,'domain'=>getenv('S228_FIXTURE_DOMAIN'),'path'=>'/','public'=>1,'registered'=>current_time('mysql')));
}
if ( ! get_site_option('main_site') ) update_site_option('main_site', 1);
if ( ! get_site_option('site_admins') ) update_site_option('site_admins', array('admin'));
echo json_encode(array('ok'=>true, 'admin_id'=>$res['user_id']));
`);
	const r1 = spawnSync('php', [s1], { cwd: bDir, encoding: 'utf8', env: commonEnv, maxBuffer: 10 * 1024 * 1024 });
	if (r1.status !== 0 || !r1.stdout.includes('"ok":true')) {
		throw new Error(`Legacy pristine step 1 failed: ${r1.stderr}\n${r1.stdout.slice(-1500)}`);
	}

	const s2 = path.join(bDir, 's2.php');
	fs.writeFileSync(s2, `<?php
$d = getenv('S228_FIXTURE_DOMAIN');
$_SERVER['HTTP_HOST'] = $d;
$_SERVER['SERVER_NAME'] = '127.0.0.1';
$_SERVER['REQUEST_URI'] = '/';
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('WP_ALLOW_MULTISITE', true); define('MULTISITE', true); define('SUBDOMAIN_INSTALL', false); define('DOMAIN_CURRENT_SITE', $d); define('PATH_CURRENT_SITE', '/'); define('SITE_ID_CURRENT_SITE', 1); define('BLOG_ID_CURRENT_SITE', 1);
require __DIR__ . '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';
$id = wpmu_create_blog($d, '/legacy-two/', 'Legacy Two', 1, array('public'=>1), 1);
global $wpdb;
if ( is_wp_error( $id ) ) { fwrite(STDERR, $id->get_error_message()); exit(1); }
echo json_encode(array('ok'=>true, 'site2_id'=>(int)$id, 'p1'=>$wpdb->get_blog_prefix(1), 'p2'=>$wpdb->get_blog_prefix((int)$id)));
`);
	const r2 = spawnSync('php', [s2], { cwd: bDir, encoding: 'utf8', env: commonEnv, maxBuffer: 10 * 1024 * 1024 });
	fs.rmSync(bDir, { recursive: true, force: true });
	const parsed = JSON.parse(r2.stdout.trim().slice(r2.stdout.trim().indexOf('{')));
	if (r2.status !== 0 || !parsed.ok || parsed.site2_id !== 2 || parsed.p1 !== 'wp_' || parsed.p2 !== 'wp_2_') {
		throw new Error(`Legacy pristine step 2 unexpected result: ${r2.stdout} ${r2.stderr}`);
	}
	return parsed;
}

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(32).toString('hex');
	const lines = [
		'<?php',
		`$table_prefix = 'wp_';`,
		`define('DB_NAME', ${JSON.stringify(cfg.dbName)});`,
		`define('DB_USER', ${JSON.stringify(cfg.dbUser)});`,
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
			`define('DOMAIN_CURRENT_SITE', ${JSON.stringify(cfg.domainCurrentSite)});`,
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

function writeRouter(workEnvDir) {
	const router = `<?php
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$root = ${JSON.stringify(path.join(workEnvDir, 'wordpress'))};
$realRoot = realpath($root);
$full = realpath($root . $path);
if (false !== $full && str_starts_with($full, $realRoot) && (is_file($full) || is_dir($full))) {
	return false;
}
chdir($root);
require $root . '/index.php';
return true;
`;
	const p = path.join(workEnvDir, 'router.php');
	fs.writeFileSync(p, router);
	return p;
}

function expectedPrefixFor(envCfg, siteId) {
	if (envCfg.layout === 'legacy') {
		return siteId === 1 ? 'wp_' : `wp_${siteId}_`;
	}
	return `wp_${String(siteId).padStart(5, '0')}_`;
}

async function main() {
	// Verify native PHP extensions exist.
	const extOut = execFileSync('php', ['-r', 'echo json_encode(["php"=>PHP_VERSION,"mysqli"=>extension_loaded("mysqli"),"pdo_mysql"=>extension_loaded("pdo_mysql")]);'], { encoding: 'utf8' });
	const phpInfo = JSON.parse(extOut);
	assert.equal(phpInfo.mysqli, true, 'Native PHP must have mysqli extension');
	assert.equal(phpInfo.pdo_mysql, true, 'Native PHP must have pdo_mysql extension');

	const dropinCache = path.join(os.tmpdir(), 'sagnis-228-dropin-cache');
	const dropinSources = ensureDropinSources(dropinCache);
	const zipSha = crypto.createHash('sha256').update(fs.readFileSync(zipPath)).digest('hex');

	// Start or locate DB containers.
	const startedContainers = [];
	const dbEngines = {};
	const engineSpecs = [
		{ key: 'mysql', name: `sagnis-228-mysql-${process.pid}`, image: process.env.S228_MYSQL_IMAGE || 'mysql:8.4', rootPass: crypto.randomBytes(12).toString('hex'), dumpBin: 'mysqldump', clientBin: 'mysql' },
		{ key: 'mariadb', name: `sagnis-228-mariadb-${process.pid}`, image: process.env.S228_MARIADB_IMAGE || 'mariadb:11.4', rootPass: crypto.randomBytes(12).toString('hex'), dumpBin: 'mariadb-dump', clientBin: 'mariadb' },
	];

	for (const spec of engineSpecs) {
		if (useRunning) {
			const port = spec.key === 'mysql' ? 33084 : 33114;
			const containerName = spec.key === 'mysql' ? 's228-mysql' : 's228-mariadb';
			const ver = runPhpJson({ host: '127.0.0.1', port, user: 'root', password: 's228rootpass', action: 'version' });
			dbEngines[spec.key] = { host: '127.0.0.1', port, user: 'root', password: 's228rootpass', container: containerName, dumpBin: spec.dumpBin, clientBin: spec.clientBin, version: ver.version, image: spec.image + ' (external container)' };
		} else {
			const port = await findFreePort();
			const runArgs = spec.key === 'mysql'
				? ['run', '-d', '--name', spec.name, '-e', `MYSQL_ROOT_PASSWORD=${spec.rootPass}`, '-p', `127.0.0.1:${port}:3306`, spec.image]
				: ['run', '-d', '--name', spec.name, '-e', `MARIADB_ROOT_PASSWORD=${spec.rootPass}`, '-p', `127.0.0.1:${port}:3306`, spec.image];
			const r = docker(runArgs);
			if (r.status !== 0) throw new Error(`Failed to start Docker ${spec.key}: ${r.stderr.toString()}`);
			startedContainers.push(spec.name);

			// Wait until TCP + root query works from host mysqli and inside container.
			const deadline = Date.now() + 180000;
			let ready = false;
			while (Date.now() < deadline) {
				try {
					runPhpJson({ host: '127.0.0.1', port, user: 'root', password: spec.rootPass, action: 'version' });
					const ping = docker(['exec', spec.name, spec.key === 'mysql' ? 'mysqladmin' : 'mariadb-admin', '-uroot', '-p' + spec.rootPass, 'ping']);
					if (ping.status === 0) { ready = true; break; }
				} catch {}
				await new Promise((res) => setTimeout(res, 2000));
			}
			if (!ready) throw new Error(`Docker ${spec.key} never became ready`);
			const ver = runPhpJson({ host: '127.0.0.1', port, user: 'root', password: spec.rootPass, action: 'version' });
			dbEngines[spec.key] = { host: '127.0.0.1', port, user: 'root', password: spec.rootPass, container: spec.name, dumpBin: spec.dumpBin, clientBin: spec.clientBin, version: ver.version, image: spec.image };
		}
		log(`Engine ready: ${spec.key} ${dbEngines[spec.key].version}`);
	}

	// Baseline global sql_mode to WordPress's own compatible modes (matching wpdb::set_sql_mode()).
	// HyperDB does not call set_sql_mode() on dataset handles, so a server-default NO_ZERO_DATE/STRICT_TRANS_TABLES
	// blocks core schema creation (even unpadded wp_blogs / wp_users) independent of Sagnis prefixes.
	const incompatible = new Set(['NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI', 'NO_BACKSLASH_ESCAPES']);
	for (const [key, eng] of Object.entries(dbEngines)) {
		const cur = runPhpJson({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', sql: 'SELECT @@GLOBAL.sql_mode AS mode' }).rows[0].mode;
		const modesBefore = cur ? cur.split(',') : [];
		const kept = modesBefore.map((m) => m.trim()).filter((m) => m && !incompatible.has(m.toUpperCase()));
		runPhpJson({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', sql: `SET GLOBAL sql_mode='${kept.join(',')}'` });
		eng.sql_mode_configured = kept.join(',');
		eng.sql_mode_before = cur;
	}

	// Track active php -S servers for cleanup.
	const activeServers = new Set();
	const cleanup = async () => {
		for (const s of activeServers) {
			try { process.kill(-s.pid, 'SIGKILL'); } catch {}
			try { s.kill('SIGKILL'); } catch {}
		}
		activeServers.clear();
		if (!useRunning) {
			for (const c of startedContainers) {
				try { docker(['rm', '-f', '-v', c]); } catch {}
			}
		}
	};
	process.on('SIGINT', async () => { await cleanup(); process.exit(130); });
	process.on('SIGTERM', async () => { await cleanup(); process.exit(143); });

	let browserInstance = null;
	const selected = ALL_ENVIRONMENTS.filter((e) => envFilter.length === 0 || envFilter.includes(e.id));
	const report = {
		ticket: 228,
		started_at: new Date().toISOString(),
		commit: execFileSync('git', ['rev-parse', 'HEAD'], { cwd: repoRoot, encoding: 'utf8' }).trim(),
		zip: { path: zipPath, sha256: zipSha, filename: path.basename(zipPath) },
		host_php: phpInfo.php,
		baseline_wp: JSON.parse(fs.readFileSync(path.join(repoRoot, 'wordpress-baseline.json'), 'utf8')).version || '7.2',
		dropin_versions: DROPIN_VERSIONS,
		databases: Object.fromEntries(Object.entries(dbEngines).map(([k, v]) => [k, { server_version: v.version, image: v.image, host: `${v.host}:${v.port}`, global_sql_mode_before: v.sql_mode_before, global_sql_mode_configured: v.sql_mode_configured }])),
		environments: [],
	};

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's228-matrix-'));
	report.work_root = workRoot;
	const runTag = crypto.randomBytes(4).toString('hex');

	async function probe(env, action, extra = {}) {
		const res = await fetch(`${env.base}/s228-probe.php?token=${env.token}`, {
			method: 'POST',
			headers: { 'content-type': 'application/json' },
			body: JSON.stringify({ action, ...extra }),
			signal: AbortSignal.timeout(120000),
		});
		const text = await res.text();
		let json;
		try { json = JSON.parse(text); } catch {
			throw new Error(`Probe ${action} returned non-JSON HTTP ${res.status}: ${text.slice(0, 800)}`);
		}
		if (res.status !== 200 || json.exception) {
			throw new Error(`Probe ${action} failed HTTP ${res.status}: ${json.exception || text.slice(0, 800)}\n${json.trace || ''}`);
		}
		return json;
	}

	function inventory(eng, schemas) {
		return runPhpJson({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'tables', schemas });
	}

	function scalar(eng, db, sql) {
		return runPhpJson({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', db, sql });
	}

	function physicalDbFor(env, tableName) {
		if (!env.multiDb) return env.dbNames[0];
		const rel = tableName.startsWith('wp_') ? tableName.slice(3) : tableName;
		if (/^\d+_/.test(rel)) {
			return rel.startsWith('00001_') ? env.dbNames[1] : env.dbNames[2];
		}
		return env.dbNames[0];
	}

	function checkNoFatalSqlErrors(env) {
		const dbgPath = path.join(env.wpDir, 'wp-content', 'debug.log');
		const dbg = fs.existsSync(dbgPath) ? fs.readFileSync(dbgPath, 'utf8') : '';
		const lines = dbg.split('\n').filter((l) =>
			/WordPress database error/i.test(l) ||
			/PHP Fatal error|Uncaught (Error|Exception|TypeError|RuntimeException|ErrorException)/i.test(l) ||
			/PHP Warning/i.test(l) ||
			/PHP Parse error/i.test(l)
		).filter((l) => !/translations_api\(\): An unexpected error occurred/i.test(l));
		return lines;
	}

	async function runOneEnvironment(envCfg) {
		const eng = dbEngines[envCfg.engine];
		const envSlug = envCfg.id.replace(/[^a-z0-9_]/g, '_');
		const dbBase = `s228_${runTag}_${envSlug}`.slice(0, 60);
		const dbNames = envCfg.dropin === 'hyperdb' || envCfg.dropin === 'ludicrousdb'
			? [`${dbBase}_g`.slice(0, 64), `${dbBase}_s1`.slice(0, 64), `${dbBase}_b`.slice(0, 64)]
			: [dbBase.slice(0, 64)];

		for (const dbName of dbNames) {
			runPhpJson({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'drop_db', name: dbName });
			runPhpJson({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: dbName });
		}

		const envDir = path.join(workRoot, envCfg.id);
		fs.mkdirSync(envDir, { recursive: true });
		execFileSync('unzip', ['-q', zipPath, '-d', envDir]);
		const wpDir = path.join(envDir, 'wordpress');
		const httpPort = await findFreePort();
		const base = `http://127.0.0.1:${httpPort}`;
		const token = crypto.randomBytes(24).toString('hex');
		const adminPassword = 'S228Pass-' + crypto.randomBytes(10).toString('hex');

		const domain = `127.0.0.1:${httpPort}`;
		writeWpConfig(wpDir, {
			dbName: dbNames[0],
			dbUser: eng.user,
			dbPass: eng.password,
			dbPort: eng.port,
			domainCurrentSite: domain,
			legacyMultisite: envCfg.layout === 'legacy',
		});

		// Block outbound non-loopback HTTP to keep update checks deterministic/offline.
		fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.writeFileSync(
			path.join(wpDir, 'wp-content', 'mu-plugins', 's228-offline.php'),
			`<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	$path = (string) wp_parse_url( $url, PHP_URL_PATH );
	$mock_body = array();
	if ( false !== strpos( $path, '/plugins/update-check' ) ) {
		$mock_body = array( 'plugins' => array(), 'no_update' => array() );
	} elseif ( false !== strpos( $path, '/themes/update-check' ) ) {
		$mock_body = array( 'themes' => array(), 'no_update' => array() );
	} elseif ( false !== strpos( $path, 'translations' ) ) {
		$mock_body = array( 'translations' => array(), 'available_translations' => array() );
	} elseif ( false !== strpos( $path, 'version-check' ) ) {
		$mock_body = array( 'offers' => array() );
	}
	return array(
		'response' => array( 'code' => 200, 'message' => 'OK' ),
		'headers' => array( 'content-type' => 'application/json' ),
		'body' => wp_json_encode( $mock_body ),
		'cookies' => array(),
	);
}, 10, 3);
`
		);

		// Install drop-in files before starting the server.
		if (envCfg.dropin === 'hyperdb') {
			fs.copyFileSync(path.join(dropinSources.hyperdb, 'db.php'), path.join(wpDir, 'wp-content', 'db.php'));
		} else if (envCfg.dropin === 'ludicrousdb') {
			fs.cpSync(dropinSources.ludicrousdb, path.join(wpDir, 'wp-content', 'plugins', 'ludicrousdb'), { recursive: true });
			fs.copyFileSync(path.join(wpDir, 'wp-content', 'plugins', 'ludicrousdb', 'ludicrousdb', 'drop-ins', 'db.php'), path.join(wpDir, 'wp-content', 'db.php'));
		} else if (envCfg.dropin === 'qm') {
			fs.cpSync(dropinSources.qm, path.join(wpDir, 'wp-content', 'plugins', 'query-monitor'), { recursive: true });
			fs.symlinkSync(path.join(wpDir, 'wp-content', 'plugins', 'query-monitor', 'wp-content', 'db.php'), path.join(wpDir, 'wp-content', 'db.php'));
		}

		if (envCfg.dropin === 'hyperdb' || envCfg.dropin === 'ludicrousdb') {
			// Three datasets: global (shared tables), site1 (partitioned primary site), blogs (all other sites).
			const hostEntry = envCfg.dropin === 'hyperdb' ? `'127.0.0.1:${eng.port}'` : `'127.0.0.1'`;
			const portLine = envCfg.dropin === 'hyperdb' ? '' : `'port' => ${eng.port},`;
			const addDb = (dataset, name) =>
				`$wpdb->add_database( array( 'host' => ${hostEntry}, ${portLine} 'user' => ${JSON.stringify(eng.user)}, 'password' => ${JSON.stringify(eng.password)}, 'name' => ${JSON.stringify(name)}, 'dataset' => '${dataset}', 'read' => 1, 'write' => 1 ) );`;
			const cfgPhp = `<?php
$wpdb->check_tcp_responsiveness = false;
${addDb('global', dbNames[0])}
${addDb('site1', dbNames[1])}
${addDb('blogs', dbNames[2])}
$wpdb->add_callback( function ( $query, $wpdb ) {
	$table = isset( $wpdb->table ) ? (string) $wpdb->table : '';
	$base  = preg_quote( $wpdb->base_prefix, '/' );
	if ( preg_match( '/^' . $base . '(\\d+)_/', $table, $m ) ) {
		return (int) $m[1] === 1 ? 'site1' : 'blogs';
	}
	return 'global';
} );
`;
			fs.writeFileSync(path.join(wpDir, 'db-config.php'), cfgPhp);
		}

		fs.copyFileSync(path.join(__dirname, 'issue228-wp-probe.php'), path.join(wpDir, 's228-probe.php'));
		const routerPath = writeRouter(envDir);

		let preLegacyEvidence = null;
		if (envCfg.layout === 'legacy') {
			preLegacyEvidence = await createLegacyDatabase({ dbNames, domain }, eng);
		}

		const serverLogs = [];
		const server = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', wpDir, routerPath], {
			cwd: wpDir,
			env: { ...process.env, S228_PROBE_TOKEN: token },
			detached: true,
			stdio: ['ignore', 'pipe', 'pipe'],
		});
		server.stdout.on('data', (d) => serverLogs.push(d.toString()));
		server.stderr.on('data', (d) => serverLogs.push(d.toString()));
		activeServers.add(server);

		const env = {
			cfg: envCfg,
			id: envCfg.id,
			engine: eng,
			dbNames,
			multiDb: dbNames.length > 1,
			wpDir,
			base,
			token,
			httpPort,
			domain,
		};

		const evidence = {
			id: envCfg.id,
			engine: envCfg.engine,
			engine_version: eng.version,
			engine_image: eng.image,
			layout: envCfg.layout,
			dropin: envCfg.dropin ? DROPIN_VERSIONS[envCfg.dropin] : 'none',
			http_sapi: null,
			versions: null,
			inventories: {},
			sites: {},
			operations: [],
			browser_checks: null,
			backup_restore: null,
			debug_log_problem_lines: [],
			php_warnings: [],
			status: 'running',
		};

		const recordWarnings = (label, obj) => {
			if (obj && Array.isArray(obj.php_warnings) && obj.php_warnings.length) {
				evidence.php_warnings.push({ step: label, warnings: obj.php_warnings.slice(0, 20) });
			}
		};

		try {
			// Wait for HTTP server.
			const deadline = Date.now() + 60000;
			let up = false;
			while (Date.now() < deadline) {
				if (server.exitCode !== null) throw new Error(`php -S exited early: ${serverLogs.join('').slice(-2000)}`);
				try {
					const r = await fetch(`${base}/wp-login.php`, { redirect: 'manual', signal: AbortSignal.timeout(5000) });
					if (r.status === 200 || r.status === 302) { up = true; break; }
				} catch {}
				await new Promise((r) => setTimeout(r, 500));
			}
			if (!up) throw new Error(`HTTP server never ready: ${serverLogs.join('').slice(-2000)}`);

			if (envCfg.layout === 'legacy') {
				evidence.legacy_fixture_built_by_pristine_wp = preLegacyEvidence;
				evidence.operations.push('legacy_fixture_built_from_pristine_wordpress');
			} else {
				const installRes = await fetch(`${base}/wp-admin/install.php?step=2`, {
					method: 'POST',
					headers: { 'content-type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({
						weblog_title: `S228 ${envCfg.id}`,
						user_name: 'admin',
						admin_password: adminPassword,
						admin_password2: adminPassword,
						admin_email: 'admin@example.test',
						pw_weak: '1',
						language: 'en_US',
						Submit: 'Install WordPress',
					}),
					signal: AbortSignal.timeout(120000),
				});
				const installBody = await installRes.text();
				if (installRes.status !== 200) {
					throw new Error(`Install HTTP ${installRes.status}: ${installBody.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').slice(0, 800)}`);
				}
				evidence.operations.push('http_install_step2_ok');
			}

			if (envCfg.dropin === 'qm') {
				const act = await probe(env, 'activate_plugin', { plugin: 'query-monitor/query-monitor.php' });
				recordWarnings('activate_qm', act);
				if (act.error || !act.network_active) throw new Error(`Failed to network-activate Query Monitor: ${JSON.stringify(act)}`);
				evidence.operations.push('query_monitor_network_activated');
			}

			// Record install/fixture-phase debug.log separately, then start clean runtime log for operations.
			const dbgInitPath = path.join(wpDir, 'wp-content', 'debug.log');
			const initLog = fs.existsSync(dbgInitPath) ? fs.readFileSync(dbgInitPath, 'utf8') : '';
			evidence.install_phase_debug_log = initLog;
			const initSqlErrors = initLog.split('\n').filter((l) => /WordPress database error/i.test(l));
			if (initSqlErrors.length) throw new Error(`SQL errors logged during install phase: ${initSqlErrors.slice(0, 5).join(' | ')}`);
			if (fs.existsSync(dbgInitPath)) fs.writeFileSync(dbgInitPath, '');

			let overview = await probe(env, 'overview');
			recordWarnings('overview_initial', overview);
			evidence.http_sapi = overview.sapi;
			evidence.versions = {
				sagnis: overview.sagnis_version,
				wordpress_compat: overview.wp_version,
				php: overview.php_version,
				db_engine: overview.db_server_version,
				dropin: envCfg.dropin ? DROPIN_VERSIONS[envCfg.dropin] : null,
			};

			// Verify baseline layout expectations on fresh vs legacy.
			const expectedSite1Prefix = expectedPrefixFor(envCfg, 1);
			if (overview.prefix !== expectedSite1Prefix) throw new Error(`Site 1 prefix ${overview.prefix} != expected ${expectedSite1Prefix}`);
			if (envCfg.layout === 'fresh' && overview.site_table_width !== 5) throw new Error(`Fresh width ${overview.site_table_width} != 5`);
			if (envCfg.layout === 'legacy' && overview.site_table_width !== 0) throw new Error(`Legacy width ${overview.site_table_width} != 0`);
			if (!overview.is_multisite) throw new Error('Network is not Multisite');
			if (envCfg.dropin === 'hyperdb' && overview.wpdb_class !== 'hyperdb') throw new Error(`Expected hyperdb class, got ${overview.wpdb_class}`);
			if (envCfg.dropin === 'ludicrousdb' && overview.wpdb_class !== 'LudicrousDB') throw new Error(`Expected LudicrousDB class, got ${overview.wpdb_class}`);
			if (envCfg.dropin === 'qm' && overview.wpdb_class !== 'QM_DB') throw new Error(`Expected QM_DB class, got ${overview.wpdb_class}`);
			for (const sharedTable of ['wp_users', 'wp_usermeta', 'wp_blogs', 'wp_sitemeta']) {
				if (!overview.global_tables.includes(sharedTable) && sharedTable !== 'wp_sitemeta') {
					// $wpdb->tables('ms_global') excludes users/usermeta; verify separately below.
				}
			}

			// Verify physical shared unpadded tables exist.
			const inv0 = inventory(eng, dbNames);
			const allTables0 = Object.values(inv0).flat();
			for (const shared of ['wp_users', 'wp_usermeta', 'wp_blogs', 'wp_sitemeta']) {
				if (!allTables0.includes(shared)) throw new Error(`Missing shared unpadded table ${shared}: ${allTables0.join(',')}`);
			}
			const expectedSite1Tables = [
				'posts', 'options', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'comments', 'commentmeta', 'links',
			].map((t) => `${expectedSite1Prefix}${t}`);
			for (const t of expectedSite1Tables) {
				const foundIn = Object.keys(inv0).filter((s) => inv0[s].includes(t));
				if (foundIn.length !== 1) throw new Error(`Expected site 1 table ${t} in exactly one DB, found in ${JSON.stringify(foundIn)}`);
				const physDb = physicalDbFor({ ...env, cfg: envCfg }, t);
				if (foundIn[0] !== physDb) throw new Error(`Table ${t} in DB ${foundIn[0]} but expected dataset DB ${physDb}`);
			}
			if (envCfg.layout === 'fresh' && allTables0.includes('wp_posts')) {
				throw new Error('Unpadded wp_posts should not exist on fresh padded layout');
			}
			if (env.multiDb) {
				const [globalTables, s1Tables] = [inv0[dbNames[0]], inv0[dbNames[1]]];
				if (!globalTables.includes('wp_users') || !globalTables.includes('wp_blogs')) throw new Error('Global tables not in global DB');
				if (globalTables.some((t) => /^wp_\d+_/.test(t))) throw new Error('Site-prefixed table leaked into global DB: ' + globalTables.filter((t) => /^wp_\d+_/.test(t)).join(','));
				if (s1Tables.length === 0 || s1Tables.some((t) => !t.startsWith('wp_00001_'))) {
					throw new Error(`Partitioned primary site DB must contain only wp_00001_* tables: ${s1Tables.join(',')}`);
				}
			}
			evidence.inventories.after_install = inv0;
			evidence.operations.push('initial_layout_inventory_verified');

			// Seed site 1 data and verify physical row storage.
			const s1MarkerName = `Site One [${envCfg.id}]`;
			const s2MarkerName = `Site Two [${envCfg.id}]`;
			const seed1 = await probe(env, 'seed_and_verify', {
				sites: [{ blog_id: 1, blogname: s1MarkerName, post_title: `SiteOnePost_${envCfg.id}` }],
			});
			recordWarnings('seed_site1', seed1);
			const s1Seed = seed1.sites[0];
			if (s1Seed.prefix !== expectedSite1Prefix || !s1Seed.post_id || s1Seed.insert_error || !s1Seed.post_titles.includes(`SiteOnePost_${envCfg.id}`)) {
				throw new Error(`Site 1 seed mismatch: ${JSON.stringify(s1Seed)}`);
			}
			const s1PostsDb = physicalDbFor(env, s1Seed.posts_table);
			const s1Count = scalar(eng, s1PostsDb, `SELECT COUNT(*) AS c FROM \`${s1Seed.posts_table}\` WHERE post_title = 'SiteOnePost_${envCfg.id}'`).rows[0];
			if (Number(s1Count.c) !== 1) throw new Error(`Physical row check failed for site 1 in DB ${s1PostsDb}: ${JSON.stringify(s1Count)}`);
			evidence.sites['1'] = { blog_id: 1, prefix: s1Seed.prefix, options_table: s1Seed.options_table, posts_table: s1Seed.posts_table, physical_db: s1PostsDb };
			evidence.operations.push('site1_seeded_and_physically_verified');

			// Create site 2 through network API with new user (or use existing legacy site 2 created by pristine fixture).
			let site2;
			if (envCfg.layout === 'legacy') {
				const legacySite2Id = overview.sites.find((id) => id > 1);
				if (!legacySite2Id) throw new Error(`Legacy network missing site 2 in overview.sites: ${JSON.stringify(overview.sites)}`);
				const legacyFacts = (await probe(env, 'seed_and_verify', {
					sites: [{ blog_id: legacySite2Id, blogname: s2MarkerName, post_title: `SiteTwoPost_${envCfg.id}` }],
				})).sites[0];
				site2 = { blog_id: legacySite2Id, ...legacyFacts };
				site2._preseeded = true;
			} else {
				const created = await probe(env, 'create_site', { domain, path: '/site-two/', title: `Site Two ${envCfg.id}`, email: `owner-${envSlug}@example.test` });
				recordWarnings('create_site2', created);
				if (created.error) throw new Error(`Create site 2 failed: ${created.error}`);
				site2 = created;
			}
			const s2id = Number(site2.blog_id);
			const expectedP2 = expectedPrefixFor(envCfg, s2id);
			if (site2.prefix !== expectedP2 || site2.posts_table !== `${expectedP2}posts` || site2.options_table !== `${expectedP2}options`) {
				throw new Error(`Site 2 table prefix mismatch: got prefix=${site2.prefix} expected=${expectedP2}`);
			}
			const s2Seed = site2._preseeded ? site2 : (await probe(env, 'seed_and_verify', {
				sites: [{ blog_id: s2id, blogname: s2MarkerName, post_title: `SiteTwoPost_${envCfg.id}` }],
			})).sites[0];
			if (s2Seed.prefix !== expectedP2 || !s2Seed.post_titles.includes(`SiteTwoPost_${envCfg.id}`)) {
				throw new Error(`Site 2 seed mismatch: ${JSON.stringify(s2Seed)}`);
			}
			if (s2Seed.user_roles_opt !== `${expectedP2}user_roles`) {
				throw new Error(`Site 2 role option key ${s2Seed.user_roles_opt} != ${expectedP2}user_roles`);
			}
			const s2PostsDb = physicalDbFor(env, s2Seed.posts_table);
			const s2Count = scalar(eng, s2PostsDb, `SELECT COUNT(*) AS c FROM \`${s2Seed.posts_table}\` WHERE post_title = 'SiteTwoPost_${envCfg.id}'`).rows[0];
			if (Number(s2Count.c) !== 1) throw new Error('Site 2 physical row not found in expected DB/table');
			// Cross-check site 1 posts table does not contain site 2's post.
			const bleedCheck = scalar(eng, s1PostsDb, `SELECT COUNT(*) AS c FROM \`${s1Seed.posts_table}\` WHERE post_title = 'SiteTwoPost_${envCfg.id}'`).rows[0];
			if (Number(bleedCheck.c) !== 0) throw new Error('Cross-site data bleed detected in site 1 posts table');
			evidence.sites[String(s2id)] = { blog_id: s2id, prefix: expectedP2, options_table: s2Seed.options_table, posts_table: s2Seed.posts_table, physical_db: s2PostsDb };

			// Site switching matrix with data isolation checks.
			const sm = await probe(env, 'switch_matrix', { sequence: [1, s2id, 1, s2id] });
			recordWarnings('switch_matrix', sm);
			if (sm.after_restore.blog_id !== 1 || sm.after_restore.prefix !== expectedSite1Prefix) {
				throw new Error(`Blog/prefix not restored after switch sequence: ${JSON.stringify(sm.after_restore)}`);
			}
			for (let i = 0; i < sm.steps.length; i++) {
				const step = sm.steps[i];
				const wantId = i % 2 === 0 ? 1 : s2id;
				const wantPrefix = expectedPrefixFor(envCfg, wantId);
				if (step.blog_id !== wantId || step.prefix !== wantPrefix || step.posts_table !== `${wantPrefix}posts`) {
					throw new Error(`Switch step ${i} wrong prefix/blog: ${JSON.stringify(step)}`);
				}
				const ownMarker = wantId === 1 ? `SiteOnePost_${envCfg.id}` : `SiteTwoPost_${envCfg.id}`;
				const otherMarker = wantId === 1 ? `SiteTwoPost_${envCfg.id}` : `SiteOnePost_${envCfg.id}`;
				const wantBlogname = wantId === 1 ? s1MarkerName : s2MarkerName;
				if (step.blogname !== wantBlogname) throw new Error(`Switch step ${i} cached blogname leaked/wrong: got ${step.blogname} expected ${wantBlogname}`);
				if (!step.post_titles.includes(ownMarker) || step.post_titles.includes(otherMarker)) {
					throw new Error(`Switch step ${i} site data isolation failed: ${JSON.stringify(step.post_titles)}`);
				}
				if (step.wpdb_last_error) throw new Error(`Switch step SQL error: ${step.wpdb_last_error}`);
			}
			evidence.operations.push('switching_and_isolation_verified');

			// Roles and users handling on subsite.
			const roles = await probe(env, 'roles_and_users', { blog_id: s2id, email: `editor-${envSlug}@example.test` });
			recordWarnings('roles_and_users', roles);
			if (roles.add_error || !roles.member || !roles.cap_meta_value || !roles.cap_meta_value.includes('editor')) {
				throw new Error(`Role assignment failed: ${JSON.stringify(roles)}`);
			}
			if (!roles.member_on_site1_too || !Array.isArray(roles.uid_blogs) || !roles.uid_blogs.includes(s2id)) throw new Error(`Membership/get_blogs_of_user failed on padded tables: ${JSON.stringify(roles)}`);
			if (roles.wrong_cap_meta_found || roles.editor_is_super || !roles.admin_super || !roles.admin_manage_options) {
				throw new Error(`Role/capability leakage or loss: ${JSON.stringify(roles)}`);
			}
			if (roles.roles_option !== `${expectedP2}user_roles`) {
				throw new Error(`Roles option key ${roles.roles_option} != ${expectedP2}user_roles`);
			}
			evidence.operations.push('roles_and_users_verified');

			// Schema upgrades on site 1 and site 2 (real wp_upgrade() in switched context).
			const invBeforeUpgrade = inventory(eng, dbNames);
			const upg = await probe(env, 'schema_upgrade', { blog_ids: [1, s2id] });
			recordWarnings('schema_upgrade', upg);
			for (const u of upg.upgrades) {
				if (u.wpdb_last_error || !u.blogname_intact || u.db_version_after < u.db_version_before) {
					throw new Error(`Schema upgrade failed: ${JSON.stringify(u)}`);
				}
			}
			const invAfterUpgrade = inventory(eng, dbNames);
			assert.deepEqual(invAfterUpgrade, invBeforeUpgrade, 'Schema upgrade must not create/rename/remove tables');
			evidence.upgrade = upg;
			evidence.operations.push('schema_upgrade_inventory_identical');

			// Throwaway site creation and deletion; verify exact tables dropped and other data preserved.
			const tempCreate = await probe(env, 'create_site', { domain, path: '/temp-delete/', title: `Temp Delete ${envCfg.id}`, email: `temp-${envSlug}@example.test` });
			recordWarnings('create_temp_site', tempCreate);
			if (tempCreate.error) throw new Error(`Temp site creation failed: ${tempCreate.error}`);
			const tempId = Number(tempCreate.blog_id);
			const tempPrefix = expectedPrefixFor(envCfg, tempId);
			const tempSeed = await probe(env, 'seed_and_verify', {
				sites: [{ blog_id: tempId, blogname: `Temp <${envCfg.id}>`, post_title: `TempPost_${envCfg.id}` }],
			});
			recordWarnings('seed_temp_site', tempSeed);
			const tempPostsDb = physicalDbFor(env, tempCreate.posts_table);
			if (!inventory(eng, dbNames)[tempPostsDb].includes(`${tempPrefix}posts`)) {
				throw new Error(`Temp site table ${tempPrefix}posts missing before deletion`);
			}
			const del = await probe(env, 'delete_site', { blog_id: tempId });
			recordWarnings('delete_site', del);
			if ((del.result !== true && del.result !== null) || del.sites_after.includes(tempId) || del.site1_row !== 'absent' || del.wpdb_last_error) {
				throw new Error(`Site deletion failed: ${JSON.stringify(del)}`);
			}
			const invAfterDelete = inventory(eng, dbNames);
			const leftoverTemp = Object.values(invAfterDelete).flat().filter((t) => t.startsWith(tempPrefix));
			if (leftoverTemp.length) {
				throw new Error(`Tables left behind after site deletion: ${leftoverTemp.join(',')}`);
			}
			// Site 1 and site 2 must still have their tables and posts.
			if (!invAfterDelete[s1PostsDb].includes(s1Seed.posts_table) || !invAfterDelete[s2PostsDb].includes(s2Seed.posts_table)) {
				throw new Error('Site deletion removed another site\'s tables!');
			}
			const s1Still = scalar(eng, s1PostsDb, `SELECT COUNT(*) AS c FROM \`${s1Seed.posts_table}\` WHERE post_title = 'SiteOnePost_${envCfg.id}'`).rows[0];
			if (Number(s1Still.c) !== 1) throw new Error('Site 1 data lost during site 3 deletion');
			evidence.operations.push('site_deletion_clean_verified');

			// Optional Playwright browser verification on selected environments.
			if (PLAYWRIGHT_ENV_IDS.has(envCfg.id)) {
				if (!browserInstance) {
					const { chromium: c } = require('playwright');
					browserInstance = await c.launch({ headless: true });
				}
				const browser = browserInstance;
				const ctx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
				const page = await ctx.newPage();
				const browserChecks = [];
				try {
					await page.goto(`${base}/wp-login.php`, { waitUntil: 'domcontentloaded', timeout: 60000 });
					await page.fill('#user_login', 'admin');
					await page.fill('#user_pass', adminPassword);
					await Promise.all([
						page.waitForNavigation({ timeout: 60000 }).catch(() => {}),
						page.click('#wp-submit'),
					]);
					if (!page.url().includes('/wp-admin/')) throw new Error('Browser login did not reach wp-admin: ' + page.url());
					browserChecks.push('admin_login_ok');

					for (const pathUrl of ['/wp-admin/network/', '/wp-admin/network/sites.php', '/wp-admin/network/site-new.php', '/wp-admin/network/users.php', '/wp-admin/network/plugins.php']) {
						const resp = await page.goto(`${base}${pathUrl}`, { waitUntil: 'domcontentloaded', timeout: 60000 });
						const bodyText = await page.locator('body').innerText();
						if (resp.status() !== 200 || /Fatal error|Uncaught |WordPress database error/i.test(bodyText)) {
							throw new Error(`Admin page ${pathUrl} failed HTTP ${resp.status()}: ${bodyText.slice(0, 300)}`);
						}
					}
					browserChecks.push('network_admin_screens_200');

					// Create a real site through the Add Site HTML form (defaults Domain = network domain, custom Path).
					const formSitePath = '/browser-added/';
					await page.goto(`${base}/wp-admin/network/site-new.php`, { waitUntil: 'domcontentloaded', timeout: 60000 });
					await page.fill('#site-path', formSitePath);
					await page.fill('#site-title', `Browser Added ${envCfg.id}`);
					await page.fill('#admin-email', `browser-${envSlug}@example.test`);
					await Promise.all([
						page.waitForNavigation({ timeout: 60000 }).catch(() => {}),
						page.click('#add-site'),
					]);
					const addText = await page.locator('body').innerText();
					if (!addText.includes('Site added')) {
						throw new Error(`Browser Add Site form failed: ${addText.slice(0, 500)}`);
					}
					browserChecks.push('network_admin_add_site_form_ok');

					if (envCfg.dropin === 'qm') {
						const qmPresent = await page.locator('#wp-admin-bar-query-monitor, #query-monitor-main, [class*="qm-"]').count();
						browserChecks.push(`query_monitor_ui_elements=${qmPresent}`);
					}
					evidence.browser_checks = browserChecks;
					// Clean up the browser-created site via API so inventories/backup only need standard sites.
					const allSitesAfterBrowser = (await probe(env, 'overview')).sites;
					const keepIds = [1, s2id];
					const extraIds = allSitesAfterBrowser.filter((id) => !keepIds.includes(id));
					for (const extraId of extraIds) {
						const extraDel = await probe(env, 'delete_site', { blog_id: extraId });
						if (extraDel.result !== true && extraDel.result !== null) throw new Error(`Failed to clean up extra site ${extraId}: ${JSON.stringify(extraDel)}`);
					}
				} finally {
					await ctx.close();
				}
			}

			// Drop-in dataset routing verification (HTTP requests through drop-in).
			if (envCfg.dropin === 'hyperdb' || envCfg.dropin === 'ludicrousdb') {
				const route = await probe(env, 'routing_probe', { site2_id: s2id });
				recordWarnings('routing_probe', route);
				if (route.site1_dataset !== 'site1' || route.site2_dataset !== 'blogs') {
					throw new Error(`Dataset routing mismatch: expected site1->site1 and site2->blogs, got ${JSON.stringify(route)}`);
				}
				if (route.site1_options !== `${expectedSite1Prefix}options` || route.site2_options !== `${expectedP2}options` || route.new_qm_errors !== 0) {
					throw new Error(`Dataset routing table/error mismatch: ${JSON.stringify(route)}`);
				}
				// Also verify a real front-end HTTP request to site 2 path returns site 2 content.
				const s2Url = `${base}/site-two/`;
				const frontRes = await fetch(s2Url, { signal: AbortSignal.timeout(30000) });
				const frontHtml = await frontRes.text();
				if (frontRes.status !== 200 || !frontHtml.includes('Site Two [' + envCfg.id + ']')) {
					throw new Error(`Site 2 front-end routing failed HTTP ${frontRes.status}`);
				}
				evidence.dataset_routing = route;
				evidence.operations.push('dataset_routing_and_subsite_front_end_verified');
			}

			if (envCfg.dropin === 'qm') {
				const route = await probe(env, 'routing_probe', { site2_id: s2id });
				recordWarnings('routing_probe_qm', route);
				if (route.qm_errors.length > 0 || route.new_qm_errors !== 0) {
					throw new Error(`Query Monitor recorded SQL errors: ${JSON.stringify(route.qm_errors)}`);
				}
				if (route.site1_options !== `${expectedSite1Prefix}options` || route.site2_options !== `${expectedP2}options`) {
					throw new Error(`QM drop-in wrong table names: ${JSON.stringify(route)}`);
				}
				evidence.qm_routing = route;
				evidence.operations.push('query_monitor_dropin_zero_db_errors_verified');
			}

			// Backup and restore fixture validation using native engine dump clients.
			const preBackupInv = inventory(eng, dbNames);
			const backupFile = path.join(envDir, `${envCfg.id}-backup.sql`);
			const dumpArgs = ['exec', '-e', `MYSQL_PWD=${eng.password}`, eng.container, eng.dumpBin, '-u' + eng.user, '--single-transaction', '--no-tablespaces', '--skip-comments'];
			if (env.multiDb) dumpArgs.push('--databases', ...dbNames);
			else dumpArgs.push(dbNames[0]);
			const dumpRes = docker(dumpArgs);
			if (dumpRes.status !== 0) throw new Error(`mysqldump failed: ${dumpRes.stderr.toString()}`);
			fs.writeFileSync(backupFile, dumpRes.stdout);

			for (const dbName of dbNames) {
				runPhpJson({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'drop_db', name: dbName });
				runPhpJson({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: dbName });
			}
			// Confirm DBs are actually empty before restore.
			const emptyInv = inventory(eng, dbNames);
			if (Object.values(emptyInv).flat().length !== 0) throw new Error('Databases not empty after drop before restore');

			const restoreArgs = ['exec', '-i', '-e', `MYSQL_PWD=${eng.password}`, eng.container, eng.clientBin, '-u' + eng.user];
			if (!env.multiDb) restoreArgs.push(dbNames[0]);
			const restoreRes = docker(restoreArgs, { input: dumpRes.stdout });
			if (restoreRes.status !== 0) {
				throw new Error(`DB restore client failed: ${restoreRes.stderr.toString()}`);
			}
			const postRestoreInv = inventory(eng, dbNames);
			assert.deepEqual(postRestoreInv, preBackupInv, 'Post-restore table inventory must match pre-backup inventory exactly');

			// Post-restore site switching and data verification.
			const smPost = await probe(env, 'switch_matrix', { sequence: [1, s2id, 1] });
			recordWarnings('switch_post_restore', smPost);
			if (smPost.steps[0].blogname !== s1MarkerName || !smPost.steps[0].post_titles.includes(`SiteOnePost_${envCfg.id}`) ||
				smPost.steps[1].blogname !== s2MarkerName || !smPost.steps[1].post_titles.includes(`SiteTwoPost_${envCfg.id}`) ||
				smPost.after_restore.prefix !== expectedSite1Prefix) {
				throw new Error(`Post-restore data/switch mismatch: ${JSON.stringify(smPost)}`);
			}

			// Create a brand new site after restore to prove post-restore site creation works cleanly.
			const postSite = await probe(env, 'create_site', { domain, path: '/after-restore/', title: `After Restore ${envCfg.id}`, email: `postrestore-${envSlug}@example.test` });
			recordWarnings('create_after_restore', postSite);
			if (postSite.error) throw new Error(`Post-restore site creation failed: ${postSite.error}`);
			const postSeed = await probe(env, 'seed_and_verify', {
				sites: [{ blog_id: Number(postSite.blog_id), blogname: `After Restore <${envCfg.id}>`, post_title: `AfterRestorePost_${envCfg.id}` }],
			});
			recordWarnings('seed_after_restore', postSeed);
			if (!postSeed.sites[0].post_titles.includes(`AfterRestorePost_${envCfg.id}`)) throw new Error('Post-restore new site seed failed');

			// Clean up post-restore test site so final inventory is clean and verify its removal too.
			const delPost = await probe(env, 'delete_site', { blog_id: Number(postSite.blog_id) });
			if (delPost.result !== true && delPost.result !== null) throw new Error('Failed to delete post-restore test site');

			evidence.backup_restore = {
				dump_bytes: dumpRes.stdout.length,
				inventory_before: preBackupInv,
				inventory_after_restore: postRestoreInv,
				inventories_equal: true,
				post_restore_switch_prefixes: smPost.steps.map((s) => s.prefix),
				post_restore_new_site_created_and_deleted: true,
			};
			evidence.inventories.final = inventory(eng, dbNames);
			evidence.operations.push('backup_restore_and_post_restore_switch_verified');

			// Final error scan of debug.log and QM errors.
			const dbgFinalPath = path.join(env.wpDir, 'wp-content', 'debug.log');
			evidence.debug_log_tail = fs.existsSync(dbgFinalPath) ? fs.readFileSync(dbgFinalPath, 'utf8').slice(-6000) : '';
			evidence.debug_log_problem_lines = checkNoFatalSqlErrors(env);
			const finalOverview = await probe(env, 'overview');
			if (finalOverview.qm_errors && finalOverview.qm_errors.length) {
				throw new Error(`Final QM errors present: ${JSON.stringify(finalOverview.qm_errors)}`);
			}
			// Filter benign non-blocking deprecation noise (third-party PHP 8.4 notices) from failing gate; report them separately.
			const hardLogLines = evidence.debug_log_problem_lines.filter((l) => !/PHP Deprecated/i.test(l));
			if (hardLogLines.length > 0) {
				throw new Error(`debug.log contains SQL/PHP errors: ${hardLogLines.slice(0, 8).join(' | ')}`);
			}
			// Non-QM fresh/legacy envs should not have recoverable SQL errors in non-QM QM queries — already checked via debug.log.

			evidence.status = 'pass';
			log(`PASS ${envCfg.id}`);
		} catch (err) {
			evidence.status = 'fail';
			evidence.failure = err instanceof Error ? err.message : String(err);
			const dbgFailPath = path.join(env.wpDir, 'wp-content', 'debug.log');
			evidence.debug_log_tail = fs.existsSync(dbgFailPath) ? fs.readFileSync(dbgFailPath, 'utf8').slice(-6000) : '';
			evidence.debug_log_problem_lines = checkNoFatalSqlErrors(env);
			try { evidence.failure_overview = await probe(env, 'overview'); } catch {}
			log(`FAIL ${envCfg.id}: ${evidence.failure}`);
		} finally {
			try { process.kill(-server.pid, 'SIGKILL'); } catch {}
			try { server.kill('SIGKILL'); } catch {}
			activeServers.delete(server);
		}

		return evidence;
	}

	const results = [];
	try {
		for (const envCfg of selected) {
			log(`Starting environment ${envCfg.id}...`);
			results.push(await runOneEnvironment(envCfg));
		}
	} finally {
		if (browserInstance) await browserInstance.close().catch(() => {});
		await cleanup();
		report.finished_at = new Date().toISOString();
		report.environments = results;
		report.summary = {
			total: results.length,
			passed: results.filter((r) => r.status === 'pass').length,
			failed: results.filter((r) => r.status !== 'pass').length,
			failed_ids: results.filter((r) => r.status !== 'pass').map((r) => r.id),
		};
		if (reportPath) {
			fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
			fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
			log(`Wrote report: ${path.resolve(reportPath)}`);
		}
	}

	if (report.summary.failed > 0) {
		console.error(`Matrix finished with ${report.summary.failed} failed environment(s): ${report.summary.failed_ids.join(', ')}`);
		process.exit(1);
	}
	console.log(`All ${results.length} #228 native DB matrix environments PASSED.`);
}

main().catch((err) => {
	console.error(err);
	process.exit(1);
});
