#!/usr/bin/env node
/**
 * Native MySQL/MariaDB verification for WP Migrate 2.7.12 (free Lite edition) — Sagnis #267.
 *
 * Drives WP Migrate's official synchronous CLI engine `wpmdb_cli()->cli_migration()` and
 * `wp eval-file` helper scripts on native PHP with Docker MySQL/MariaDB. No loopback HTTP
 * pipelines. Plugin defects are recorded as data; harness failures fail CI.
 *
 * Usage: node tests/sagnis/issue267-wpmigrate-native.mjs --zip=dist/sagnis-test.zip --report=/tmp/issue267-report.json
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
const reportPath = getOpt('report', '/tmp/issue267-native-report.json');
const WPM_VERSION = '2.7.12';
const WPCLI_VERSION = '3.0.1';
const WP_BASELINE_COMMIT = '790d8bafc313b3d151e7bb8f0e87749a56c2038e';
const log = (m) => console.log(`[issue267] ${m}`);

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

	function normalizeForWpCli(env, eng) {
		const cfgPath = path.join(env.wpDir, 'wp-config.php');
		let cfg = fs.readFileSync(cfgPath, 'utf8');
		// Ensure explicit self-contained Multisite block with portless localhost domain before wp-settings.php.
		cfg = cfg.replace(/define\s*\(\s*['"](WP_ALLOW_MULTISITE|MULTISITE|SUBDOMAIN_INSTALL|DOMAIN_CURRENT_SITE|PATH_CURRENT_SITE|SITE_ID_CURRENT_SITE|BLOG_ID_CURRENT_SITE)['"][^;]*;\n?/g, '');
		const msBlock = "define( 'WP_ALLOW_MULTISITE', true );\ndefine( 'MULTISITE', true );\ndefine( 'SUBDOMAIN_INSTALL', false );\ndefine( 'DOMAIN_CURRENT_SITE', 'localhost' );\ndefine( 'PATH_CURRENT_SITE', '/');\ndefine( 'SITE_ID_CURRENT_SITE', 1 );\ndefine( 'BLOG_ID_CURRENT_SITE', 1 );\n";
		cfg = cfg.replace("require_once ABSPATH . 'wp-settings.php';", msBlock + "require_once ABSPATH . 'wp-settings.php';");
		fs.writeFileSync(cfgPath, cfg);

		const call = (sql, db) => dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', db: db || env.dbName, sql });
		call("UPDATE wp_blogs SET domain = 'localhost'");
		call("UPDATE wp_sitemeta SET meta_value = 'http://localhost' WHERE meta_key = 'siteurl'");
		// Update existing options tables home/siteurl to portless localhost (site 1 root, others /wpmsub path assigned by seed later).
		const tables = dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'tables', schemas: [env.dbName] })[env.dbName];
		for (const t of tables.filter((x) => /^wp_(\d+_)?options$/.test(x))) {
			if (t === 'wp_options' || t === 'wp_00001_options') {
				call(`UPDATE \`${t}\` SET option_value = 'http://localhost' WHERE option_name IN ('home','siteurl')`);
			}
		}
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

async function buildLegacyDb(eng, dbName, domain) {
	const pristineSrc = await ensurePristineWpSrc();
	const bDir = fs.mkdtempSync(path.join(os.tmpdir(), 's267-legacy-'));
	const wpDir = path.join(bDir, 'wordpress');
	fs.mkdirSync(wpDir, { recursive: true });
	fs.cpSync(pristineSrc, wpDir, { recursive: true });
	writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass: eng.password, domain });
	const s1 = path.join(bDir, 's1.php');
	fs.writeFileSync(s1, `<?php
$_SERVER['HTTP_HOST'] = getenv('WPM_DOMAIN'); $_SERVER['SERVER_NAME'] = '127.0.0.1'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('WP_INSTALLING', true);
require __DIR__ . '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/network.php';
global $wpdb;
foreach ( $wpdb->tables( 'ms_global' ) as $k => $v ) { $wpdb->$k = $v; }
wp_install('Legacy WPM', 'admin', 'admin@example.test', 1, '', 'WPMPass-12345678', 'en_US');
install_network();
populate_network(1, getenv('WPM_DOMAIN'), 'admin@example.test', 'Legacy WPM', '/', false);
if ( ! $wpdb->get_var("SELECT blog_id FROM $wpdb->blogs WHERE blog_id = 1") ) {
	$wpdb->insert($wpdb->blogs, array('blog_id'=>1,'site_id'=>1,'domain'=>getenv('WPM_DOMAIN'),'path'=>'/','public'=>1,'registered'=>current_time('mysql')));
}
if ( ! get_site_option('main_site') ) update_site_option('main_site', 1);
if ( ! get_site_option('site_admins') ) update_site_option('site_admins', array('admin'));
echo 'OK';
`);
	const r = spawnSync('php', [s1], { cwd: bDir, encoding: 'utf8', env: { ...process.env, WPM_DOMAIN: domain } });
	fs.rmSync(bDir, { recursive: true, force: true });
	if (r.status !== 0 || !r.stdout.includes('OK')) throw new Error(`Legacy fixture failed: ${r.stderr}\n${r.stdout.slice(-800)}`);
}

function parseSqlDump(sql) {
	const createTables = [];
	for (const m of sql.matchAll(/CREATE TABLE(?: IF NOT EXISTS)? `([^`]+)`/gi)) createTables.push(m[1]);
	const ptLine = (sql.split('\n').find((l) => l.startsWith('# Post Types:')) || '').replace(/^# Post Types:\s*/, '');
	return {
		bytes: sql.length,
		create_tables: Array.from(new Set(createTables)),
		post_types_header: ptLine,
		table_prefix_header: (sql.split('\n').find((l) => l.startsWith('# Table Prefix:')) || ''),
		subsite_export_header: (sql.split('\n').find((l) => l.startsWith('# Subsite Export:')) || ''),
		has_site1_post: sql.includes('WPM_SITE1_POST'),
		has_site2_post: sql.includes('WPM_SITE2_POST'),
		has_plugin_row_one: sql.includes('wpm-plugin-row-one'),
		has_plugin_row_two: sql.includes('wpm-plugin-row-two'),
	};
}

async function main() {
	const wpmZipPath = path.join(os.tmpdir(), 'sagnis-plugins-cache', `wp-migrate-db.${WPM_VERSION}.zip`);
	execFileSync('mkdir', ['-p', path.dirname(wpmZipPath)]);
	if (!fs.existsSync(wpmZipPath)) execFileSync('curl', ['-fsSL', '--retry', '3', `https://downloads.wordpress.org/plugin/wp-migrate-db.${WPM_VERSION}.zip`, '-o', wpmZipPath]);
	const wpmZip = wpmZipPath;
	log('WP Migrate zip ready');

	const startedContainers = [];
	const cleanup = () => { for (const c of startedContainers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} } };
	process.on('SIGINT', () => { cleanup(); process.exit(130); });
	process.on('SIGTERM', () => { cleanup(); process.exit(143); });

	const engines = {};
	for (const spec of [{ key: 'mysql', image: 'mysql:8.4', envName: 'MYSQL_ROOT_PASSWORD', client: 'mysql' }, { key: 'mariadb', image: 'mariadb:11.4', envName: 'MARIADB_ROOT_PASSWORD', client: 'mariadb' }]) {
		const port = await findFreePort();
		const name = `s267-${spec.key}-${process.pid}`;
		const pass = crypto.randomBytes(10).toString('hex');
		const r = spawnSync('docker', ['run', '-d', '--name', name, '-e', `${spec.envName}=${pass}`, '-p', `127.0.0.1:${port}:3306`, spec.image], { encoding: 'utf8' });
		if (r.status !== 0) throw new Error(`docker run ${spec.image} failed: ${r.stderr}`);
		startedContainers.push(name);
		const deadline = Date.now() + 180000;
		while (Date.now() < deadline) {
			try {
				const v = dbAdmin({ host: '127.0.0.1', port, user: 'root', password: pass, action: 'version' });
				engines[spec.key] = { host: '127.0.0.1', port, user: 'root', password: pass, version: v.version, image: spec.image, container: name, clientBin: spec.client };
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

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's267-native-'));
	const report = {
		ticket: 267,
		started_at: new Date().toISOString(),
		product: { version: WPM_VERSION, edition: 'Lite / free (no Pro or Multisite Tools addon)', zip_sha256: crypto.createHash('sha256').update(fs.readFileSync(wpmZip)).digest('hex') },
		driver: 'wpmdb_cli()->cli_migration() (WP Migrate synchronous CLI engine) invoked via plain php wp-load.php with WP_CLI output/progress stubs',
		sagnis_zip: path.basename(zipPath),
		engines: Object.fromEntries(Object.entries(engines).map(([k, v]) => [k, { version: v.version, image: v.image }])),
		pro_scope_gap: 'WP Migrate Pro and Pro Multisite Tools addon are paid proprietary packages (not provided); single-subsite export/import, push/pull to standalone, and Pro import CLI marked unsupported_path (untested Pro gap) per maintainer direction.',
		environments: {},
	};

	function runHelper(env, mode, extraEnv = {}) {
		const outFile = path.join(env.envDir, `helper-${mode}-${Date.now()}-${Math.random().toString(36).slice(2, 6)}.json`);
		const dbgPath = path.join(env.wpDir, 'wp-content', 'debug.log');
		const before = fs.existsSync(dbgPath) ? fs.statSync(dbgPath).size : 0;
		const r = spawnSync('php', [path.join(__dirname, 'issue267-wpmigrate-helper.php')], {
			cwd: env.wpDir,
			encoding: 'utf8',
			env: { ...process.env, WPM_MODE: mode, WPM_OUT: outFile, WPM_WPDIR: env.wpDir, ...extraEnv },
			maxBuffer: 32 * 1024 * 1024,
		});
		const after = fs.existsSync(dbgPath) ? fs.statSync(dbgPath).size : 0;
		let delta = '';
		if (after > before) {
			const fd = fs.openSync(dbgPath, 'r');
			const buf = Buffer.alloc(Math.min(after - before, 500000));
			fs.readSync(fd, buf, 0, buf.length, before);
			fs.closeSync(fd);
			delta = buf.toString('utf8');
		}
		if (!fs.existsSync(outFile)) {
			const outStr = String(r.stdout || '');
			const mMsg = outStr.match(/<div[^>]*class="[^"]*wp-die-message[^"]*"[^>]*>([\s\S]*?)<\/div>/) || outStr.match(/<p[^>]*>([\s\S]*?)<\/p>/);
			throw new Error(`Helper ${mode} failed exit=${r.status}: stderr=${(r.stderr || '').slice(0, 1000)} htmlMsg=${mMsg ? mMsg[1].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 600) : outStr.slice(0, 600)}`);
		}
		const parsed = JSON.parse(fs.readFileSync(outFile, 'utf8'));
		if (parsed.fatal_exception) throw new Error(`Helper ${mode} exception: ${parsed.fatal_exception.class}: ${parsed.fatal_exception.message}\n${parsed.fatal_exception.trace.slice(0, 1000)}`);
		const sqlErrors = delta.split('\n').filter((l) => /WordPress database error/i.test(l));
		return { ...parsed, _cli_exit: r.status, _log_sql_errors: sqlErrors, _log_fatal_count: delta.split('\n').filter((l) => /Fatal error|Uncaught /.test(l)).length };
	}

	function runMigrate(env, submode, outfile, find = '', replace = '') {
		return runHelper(env, 'migrate', { WPM_SUBMODE: submode, WPM_OUTFILE: outfile, WPM_FIND: find, WPM_REPLACE: replace });
	}

	async function makeSource(key, engKey, layout) {
		const eng = engines[engKey];
		const dbName = `s267_${runTag}_${key}`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: dbName });
		const envDir = path.join(workRoot, key);
		fs.mkdirSync(envDir, { recursive: true });
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', envDir], { stdio: ['ignore', 'pipe', 'pipe'] });
		const wpDir = path.join(envDir, 'wordpress');
		execFileSync('unzip', ['-q', '-o', wpmZip, '-d', path.join(wpDir, 'wp-content', 'plugins')], { stdio: ['ignore', 'pipe', 'pipe'] });

		const port = await findFreePort();
		const base = `http://127.0.0.1:${port}`;
		const domain = `127.0.0.1:${port}`;
		const password = 'WPMpass-' + crypto.randomBytes(6).toString('hex');
		writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass: eng.password, domain, legacyMultisite: layout === 'legacy' });

		// Block external non-loopback HTTP with well-shaped mocks (avoid update check noise in debug.log).
		fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's267-offline.php'), `<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array('content-type'=>'application/json'),'body'=>wp_json_encode(array('plugins'=>array(),'themes'=>array(),'no_update'=>array(),'translations'=>array(),'offers'=>array())),'cookies'=>array());
}, 999, 3);
`);

		if (layout === 'legacy') {
			await buildLegacyDb(eng, dbName, domain);
		} else {
			// Install fresh Sagnis via real HTTP install.php using a short-lived php -S server.
			const router = path.join(envDir, 'router.php');
			fs.writeFileSync(router, `<?php
$p = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$f = realpath(${JSON.stringify(wpDir)} . $p);
if (false !== $f && str_starts_with($f, ${JSON.stringify(wpDir)}) && is_file($f)) return false;
chdir(${JSON.stringify(wpDir)}); require ${JSON.stringify(wpDir)} . '/index.php'; return true;
`);
			const srv = spawn('php', ['-S', `127.0.0.1:${port}`, '-t', wpDir, router], { cwd: wpDir, stdio: ['ignore', 'pipe', 'pipe'], detached: true });
			try {
				const deadline = Date.now() + 60000;
				while (Date.now() < deadline) {
					try { const r = await fetch(`${base}/wp-login.php`, { redirect: 'manual', signal: AbortSignal.timeout(5000) }); if (r.status === 200 || r.status === 302) break; } catch {}
					await new Promise((res) => setTimeout(res, 500));
				}
				const inst = await fetch(`${base}/wp-admin/install.php?step=2`, {
					method: 'POST',
					headers: { 'content-type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({ weblog_title: `WPM ${key}`, user_name: 'admin', admin_password: password, admin_password2: password, admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
					signal: AbortSignal.timeout(120000),
				});
				const body = await inst.text();
				if (inst.status !== 200 || (!body.includes('Success!') && !body.includes('Sagnis has been installed'))) {
					throw new Error(`Fresh install failed HTTP ${inst.status}: ${body.replace(/<[^>]+>/g, ' ').slice(0, 300)}`);
				}
			} finally {
				try { process.kill(-srv.pid, 'SIGKILL'); } catch {}
				try { srv.kill('SIGKILL'); } catch {}
			}
		}

		const env = { key, eng, engKey, layout, envDir, wpDir, base, domain, dbName };
		env.cliBase = 'http://localhost';
		normalizeForWpCli(env, eng);
		const actHelper = runHelper(env, 'activate');
		const act = { exit_code: actHelper.activate_error ? 1 : 0, stdout_tail: JSON.stringify(actHelper), stderr_tail: '' };
		if (actHelper.activate_error) throw new Error(`WP Migrate activate_plugin failed: ${actHelper.activate_error}`);
		const seed = runHelper(env, 'seed');
		if (seed.error) throw new Error(`Seed failed: ${seed.error}`);
		return { env, seed, act };
	}

	function restoreAndInspect(eng, sourceSqlPath, restDbName, expectedPrefix) {
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'drop_db', name: restDbName });
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: restDbName });
		const sqlContent = fs.readFileSync(sourceSqlPath);
		const r = spawnSync('docker', ['exec', '-i', '-e', `MYSQL_PWD=${eng.password}`, eng.container, eng.clientBin, '-u', 'root', '--default-character-set=utf8mb4', restDbName], { input: sqlContent, maxBuffer: 32 * 1024 * 1024 });
		if (r.status !== 0) {
			return { restore_exit_code: r.status, restore_stderr: (r.stderr || Buffer.from('')).toString().slice(0, 1500) };
		}
		const tables = dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'tables', schemas: [restDbName] })[restDbName];
		// Find site 1 and site 2 options/posts tables by blogname/post titles.
		const optsTables = tables.filter((t) => /^wp_(\d+_)?options$/.test(t));
		const optsSummary = {};
		for (const t of optsTables) {
			const rows = dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', db: restDbName, sql: `SELECT option_name, option_value FROM \`${t}\` WHERE option_name IN ('blogname','home','siteurl')` }).rows;
			const mapped = {};
			for (const row of rows) mapped[row.option_name] = row.option_value;
			optsSummary[t] = mapped;
		}
		const pluginTables = tables.filter((t) => t.includes('wpm_plugin_table'));
		const pluginRows = {};
		for (const t of pluginTables) {
			const rows = dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', db: restDbName, sql: `SELECT marker FROM \`${t}\`` }).rows;
			pluginRows[t] = rows.map((x) => x.marker);
		}
		const capRows = dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', db: restDbName, sql: "SELECT DISTINCT meta_key FROM wp_usermeta WHERE meta_key LIKE '%capabilities' ORDER BY meta_key" }).rows;
		const capabilityMetaKeys = capRows.map((r) => r.meta_key);
		const s1PostsTable = `${expectedPrefix}posts`;
		let postsTitles = [];
		if (tables.includes(s1PostsTable)) {
			const rows = dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'scalar', db: restDbName, sql: `SELECT post_title FROM \`${s1PostsTable}\`` }).rows;
			postsTitles = rows.map((x) => x.post_title);
		}
		return {
			restore_exit_code: 0,
			tables_count: tables.length,
			tables,
			options_summary: optsSummary,
			plugin_rows: pluginRows,
			capability_meta_keys: capabilityMetaKeys,
			site1_posts_in_restored_site1_table: postsTitles,
		};
	}

	const runTag = crypto.randomBytes(4).toString('hex');
	const harnessErrors = [];

	try {
		for (const [key, engKey, layout] of [['mysql-padded', 'mysql', 'fresh'], ['mariadb-padded', 'mariadb', 'fresh'], ['mysql-legacy', 'mysql', 'legacy']]) {
			log(`Running WP Migrate scenario environment: ${key}`);
			try {
				const { env, seed, act } = await makeSource(key, engKey, layout);
				const facts1 = seed.facts[0];
				const expectedS1Prefix = facts1.prefix; // wp_00001_ or wp_
				const baseUrl = env.cliBase; // portless http://localhost
				const changedUrl = `https://changed-wpm.example.test:8443/newbase`;

				// 1. Direct post-type discovery with per-method SQL error capture.
				const pt = runHelper(env, 'post_types');
				const ptSlugs = Array.isArray(pt.post_types) ? pt.post_types : [];
				const ptHasBothCpts = ptSlugs.includes('wpm_cpt_s1') && ptSlugs.includes('wpm_cpt_s2');
				let ptClass = 'verified_compatible';
				let ptReason = 'get_post_types() returned site 1 and site 2 CPT slugs with zero SQL errors.';
				if (!ptHasBothCpts || pt.post_types_error) {
					ptClass = 'confirmed_blocking_defect';
					ptReason = 'get_post_types() missed expected post types or threw error.';
				} else if (pt.sql_errors_in_get_post_types.length > 0) {
					ptClass = 'confirmed_non_blocking_defect';
					ptReason = `get_post_types() returned correct post types but logged ${pt.sql_errors_in_get_post_types.length} SQL error(s) on unpadded table(s).`;
				}

				report.environments[key] = { partial_stage: 'post_type_done', post_type_discovery: { classification: ptClass, reason: ptReason, post_types: ptSlugs, sql_errors: pt.sql_errors_in_get_post_types } };
				// 2. Full-network export via WP Migrate engine.
				const sql1 = path.join(env.envDir, `${key}-export.sql`);
				const m1 = runMigrate(env, 'export', sql1);
				const exp1 = { exit_code: m1.migrate_error ? 1 : 0, stdout_tail: JSON.stringify(m1.cli_messages || []).slice(-1200), stderr_tail: JSON.stringify(m1.migrate_error || null), sql_errors_count: m1._log_sql_errors.length, sql_errors_sample: m1._log_sql_errors.slice(0, 5), fatal_count: m1._log_fatal_count, migrate_error: m1.migrate_error || null, migrate_result: m1.migrate_result };
				const sql1Exists = fs.existsSync(sql1);
				const parsed1 = sql1Exists ? parseSqlDump(fs.readFileSync(sql1, 'utf8')) : null;
				const tables1 = parsed1 ? parsed1.create_tables : [];
				const expectedS1TableInDump = tables1.includes(`${expectedS1Prefix}posts`);
				const expectedS2TableInDump = tables1.includes(`${seed.facts[1].prefix}posts`);

				// Restore default export into a fresh empty MySQL-compatible DB and verify rows/tables.
				const restDb1 = `s267_${runTag}_${key}_rest1`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
				const rest1 = parsed1 ? restoreAndInspect(env.eng, sql1, restDb1, expectedS1Prefix) : { error: 'no sql dump file' };

				report.environments[key] = { partial_stage: 'export1_done', full_network_export: { cli_exit: exp1.exit_code, parsed: parsed1, rest1_exit: rest1.restore_exit_code }, post_type_discovery: { classification: ptClass, reason: ptReason } };
				// 3. Export with find/replace to changed domain/path + native SQL restore.
				const sql2 = path.join(env.envDir, `${key}-export-fr.sql`);
				const m2 = runMigrate(env, 'export', sql2, baseUrl, changedUrl);
				const exp2 = { exit_code: m2.migrate_error ? 1 : 0, stdout_tail: JSON.stringify(m2.cli_messages || []).slice(-1200), stderr_tail: JSON.stringify(m2.migrate_error || null), sql_errors_count: m2._log_sql_errors.length, migrate_error: m2.migrate_error || null };
				const sql2Text = fs.existsSync(sql2) ? fs.readFileSync(sql2, 'utf8') : '';
				const restDb2 = `s267_${runTag}_${key}_rest2`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
				const rest2 = sql2Text ? restoreAndInspect(env.eng, sql2, restDb2, expectedS1Prefix) : { error: 'no sql dump file' };
				// Check URLs in restored options after changed-domain restore:
				let changedUrlOptsCount = 0, oldBaseInOptsCount = 0;
				if (rest2.options_summary) {
					for (const v of Object.values(rest2.options_summary)) {
						for (const k of ['home', 'siteurl']) {
							if (v[k] && v[k].includes(changedUrl)) changedUrlOptsCount++;
							if (v[k] && v[k].startsWith(baseUrl)) oldBaseInOptsCount++;
						}
					}
				}

				// 4. Table exclusion filter test via temporary mu-plugin using wpmdb_tables.
				const exclSlug = `${expectedS1Prefix}wpm_plugin_table`;
				const exclMu = path.join(env.wpDir, 'wp-content', 'mu-plugins', 's267-exclude-table.php');
				fs.writeFileSync(exclMu, `<?php
add_filter('wpmdb_tables', static function ($tables, $scope) {
	return array_values(array_diff($tables, array('${exclSlug}')));
}, 10, 2);
`);
				const sql3 = path.join(env.envDir, `${key}-export-excluded.sql`);
				const m3 = runMigrate(env, 'export', sql3);
				const exp3 = { exit_code: m3.migrate_error ? 1 : 0, migrate_error: m3.migrate_error || null };
				fs.rmSync(exclMu, { force: true });
				const parsed3 = fs.existsSync(sql3) ? parseSqlDump(fs.readFileSync(sql3, 'utf8')) : null;
				const exclusionWorks = !!parsed3 && !parsed3.create_tables.includes(exclSlug) && parsed3.create_tables.includes(`${expectedS1Prefix}posts`);

				// 5. In-place find-replace (last step on disposable source DB).
				const inplaceTarget = 'https://inplace-wpm.example.test';
				const mIn = runMigrate(env, 'find_replace', path.join(env.envDir, 'unused-fr.sql'), baseUrl, inplaceTarget);
				const frIn = { exit_code: mIn.migrate_error ? 1 : 0, migrate_error: mIn.migrate_error || null, messages: mIn.cli_messages, sql_errors_count: mIn._log_sql_errors.length, sample_sql_errors: mIn._log_sql_errors.slice(0, 5) };
				// Inspect in-place find-replace result directly via mysqli (independent of changed domain options).
				const afterTables = dbAdmin({ host: env.eng.host, port: env.eng.port, user: env.eng.user, password: env.eng.password, action: 'tables', schemas: [env.dbName] })[env.dbName];
				const afterOpts = [];
				for (const t of afterTables.filter((x) => /^wp_(\d+_)?options$/.test(x))) {
					const rows = dbAdmin({ host: env.eng.host, port: env.eng.port, user: env.eng.user, password: env.eng.password, action: 'scalar', db: env.dbName, sql: `SELECT option_name, option_value FROM \`${t}\` WHERE option_name IN ('blogname','home','siteurl','wpm_serialized_urls')` }).rows;
					const m = {};
					for (const r of rows) m[r.option_name] = r.option_value;
					afterOpts.push({ table: t, ...m });
				}
				const afterIn = { options: afterOpts };
				const inplaceRewrittenOpts = afterOpts.filter((o) => typeof o.home === 'string' && o.home.startsWith(inplaceTarget)).length;
				const inplaceClass = (frIn.exit_code === 0 && inplaceRewrittenOpts >= 2) ? (frIn.sql_errors_count > 0 ? 'verified_compatible_with_nonblocking_sql_noise' : 'verified_compatible') : 'confirmed_blocking_defect';
				log(`${key} sub-steps done: pt=${ptClass}, exp1=${sql1Exists}, inplaceRewritten=${inplaceRewrittenOpts}`);
				// Build classifications per #267 taxonomy.
				const frRestoreClass = (rest2.restore_exit_code === 0 && rest2.plugin_rows && Object.keys(rest2.plugin_rows).length >= 2 && Array.isArray(rest2.capability_meta_keys) && rest2.capability_meta_keys.length >= 2) ? (oldBaseInOptsCount === 0 && changedUrlOptsCount >= 2 ? 'verified_compatible' : 'confirmed_blocking_defect') : 'confirmed_blocking_defect';
				report.environments[key] = {
					engine: engKey,
					engine_version: env.eng.version,
					layout: layout === 'fresh' ? 'fresh Sagnis padded (width 5)' : 'legacy Sagnis/WordPress unpadded (width 0, stock wp_ names)',
					prefixes: { site1: seed.site1_prefix, site2: seed.site2_prefix, base: seed.base_prefix },
					wp_version: seed.wp_version,
					php_version: seed.php_version,
					sagnis_version: seed.sagnis_version,
					site_facts: seed.facts,
					plugin_activation_cli: { exit_code: act.exit_code, stdout: act.stdout_tail, stderr: act.stderr_tail },
					post_type_discovery: {
						classification: ptClass,
						reason: ptReason,
						post_types: ptSlugs,
						sql_errors_in_get_post_types: pt.sql_errors_in_get_post_types,
						tables_prefix_count: Array.isArray(pt.tables_prefix) ? pt.tables_prefix.length : null,
					},
					full_network_export: {
						classification: exp1.exit_code === 0 && expectedS1TableInDump && expectedS2TableInDump && parsed1.has_site1_post && parsed1.has_site2_post && parsed1.has_plugin_row_one && parsed1.has_plugin_row_two
							? (exp1.sql_errors_count > 0 ? 'verified_compatible_with_nonblocking_sql_noise' : 'verified_compatible')
							: 'confirmed_blocking_defect',
						cli: exp1,
						parsed: parsed1,
						native_sql_restore_result: rest1,
					},
					export_find_replace_and_native_restore: {
						classification: frRestoreClass,
						cli: exp2,
						changedUrlOptsCount,
						oldBaseInOptsCount,
						sql_old_url_occurrences: sql2Text.split(baseUrl).length - 1,
						sql_new_url_occurrences: sql2Text.split(changedUrl).length - 1,
						native_sql_restore_options: rest2.options_summary || null,
						native_sql_restore_plugin_rows: rest2.plugin_rows || null,
						restore_exit_code: rest2.restore_exit_code,
						restore_stderr: rest2.restore_stderr || null,
					},
					table_filter_exclusion: {
						classification: exclusionWorks ? 'verified_compatible' : 'confirmed_blocking_defect',
						excluded_table: exclSlug,
						excluded_table_present_in_dump: parsed3 ? parsed3.create_tables.includes(exclSlug) : null,
						cli_exit_code: exp3.exit_code,
					},
					find_replace_in_place: {
						classification: inplaceClass,
						cli: frIn,
						post_find_replace_options: afterIn.options,
					},
					pro_paths: {
						site_1_export_standalone: { classification: 'unsupported_path', note: 'Single-subsite standalone export requires WP Migrate Pro (Multisite Tools); free Lite only exports whole network.' },
						site_2_export_standalone: { classification: 'unsupported_path', note: 'Same Pro-only boundary per official readme.' },
						migration_to_standalone_push_pull: { classification: 'unsupported_path', note: 'Push/pull migrations require WP Migrate Pro (not provided).' },
						pro_import_cli_and_multisite_restore: { classification: 'unsupported_path', note: 'WP Migrate Lite WP-CLI includes export and find-replace only; import/push/pull CLI requires WP Migrate Pro (not provided). Native MySQL client restore of exported SQL was tested above instead.' },
					},
				};
			} catch (err) {
				const msg = String(err && err.stack || err);
				harnessErrors.push(`${key}: ${msg}`);
				if (!report.environments[key]) report.environments[key] = { partial_failure_error: msg };
				else report.environments[key].partial_failure_error = msg;
			}
		}
	} finally {
		cleanup();
		report.finished_at = new Date().toISOString();
		fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
		fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
		log(`Report written: ${reportPath}`);
	}

	if (harnessErrors.length) {
		console.error(`Harness failures: ${harnessErrors.join(' | ')}`);
		process.exit(1);
	}
}

main().catch((err) => {
	console.error(err);
	process.exit(1);
});
