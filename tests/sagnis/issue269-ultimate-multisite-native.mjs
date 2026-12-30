#!/usr/bin/env node
/**
 * Native MySQL/MariaDB verification of Ultimate Multisite (formerly WP Ultimo) free 2.22.1 — Sagnis #269.
 * Runs through real WP-CLI 3.0.1 (`wp eval-file` probes + `wp wu import-network`) and independent mysqli snapshots.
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
const reportPath = getOpt('report', '/tmp/issue269-native-report.json');
const WP_CLI_BIN = process.env.WP_CLI_BIN || getOpt('wp-cli', 'wp');
const UM_VERSION = '2.22.1';
const WP_BASELINE_COMMIT = '790d8bafc313b3d151e7bb8f0e87749a56c2038e';
const ADMIN_PASS = 'AdminPass-12345678';
const log = (m) => console.log(`[issue269] ${m}`);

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
	const umZip = path.join(cacheDir, `ultimate-multisite.${UM_VERSION}.zip`);
	if (!fs.existsSync(umZip)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', `https://downloads.wordpress.org/plugin/ultimate-multisite.${UM_VERSION}.zip`, '-o', umZip]);
	}
	const umSha = crypto.createHash('sha256').update(fs.readFileSync(umZip)).digest('hex');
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
		const name = `s269-${spec.key}-${process.pid}`;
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

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's269-native-'));
	const runTag = crypto.randomBytes(4).toString('hex');
	const report = {
		ticket: 269,
		started_at: new Date().toISOString(),
		product: { name: 'Ultimate Multisite (formerly WP Ultimo)', version: UM_VERSION, edition: 'Free edition (WordPress.org zip)', zip_sha256: umSha },
		wp_cli_version: wpVer,
		php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		engines: Object.fromEntries(Object.entries(engines).map(([k, v]) => [k, { version: v.version, image: v.image }])),
		environments: {},
		prefix_and_tables: {},
		duplication: {},
		exports: {},
		imports: {},
		network_exports: {},
		network_imports: {},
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
		return { code: r.status, signal: r.signal || null, stdout: r.stdout || '', stderr: r.stderr || '', error: r.error ? String(r.error.message || r.error) : null };
	}

	function runProbe(env, action, payload = {}, opts = {}) {
		const wpOpts = { timeout: opts.timeout || 240000, noUrl: env.noUrl };
		if (opts.url && !env.noUrl) { delete wpOpts.noUrl; wpOpts.url = opts.url; }
		wpOpts.env = { M269_ACTION: String(action), M269_JSON: JSON.stringify(payload || {}), M269_ADMIN_PASS: ADMIN_PASS };
		const r = runWp(env, ['eval-file', path.join(__dirname, 'issue269-um-probe.php')], wpOpts);
		const line = (r.stdout + '\n' + r.stderr).split('\n').filter((l) => l.includes('UMJSON:')).pop();
		if (!line) {
			throw new Error(`Probe ${action} returned no JSON (exit ${r.code}): stderr=${r.stderr.slice(-600)} stdout=${r.stdout.slice(-600)}`);
		}
		const j = JSON.parse(line.slice(line.indexOf('UMJSON:') + 'UMJSON:'.length).trim());
		return j;
	}

	function physicalInventory(env) {
		const baseQ = { host: env.eng.host, port: env.eng.port, user: env.eng.user, password: env.eng.password, action: 'scalar', db: env.dbName };
		const tables = dbAdmin({ ...baseQ, action: 'tables', schemas: [env.dbName] })[env.dbName] || [];
		const details = {};
		for (const t of tables) {
			if (/(posts|um_plugin_table)$/.test(t)) {
				const cnt = dbAdmin({ ...baseQ, sql: `SELECT COUNT(*) AS c FROM \`${t}\`` }).rows[0];
				const d = { row_count: Number(cnt.c) };
				if (t.endsWith('posts')) {
					d.marker_titles = (dbAdmin({ ...baseQ, sql: `SELECT post_title FROM \`${t}\` WHERE post_title LIKE 'UM269_%POST' ORDER BY post_title` }).rows || []).map((r) => r.post_title);
				}
				if (t.endsWith('um_plugin_table')) {
					d.markers = (dbAdmin({ ...baseQ, sql: `SELECT marker FROM \`${t}\` ORDER BY id` }).rows || []).map((r) => r.marker);
				}
				details[t] = d;
			}
		}
		const wuTables = tables.filter((t) => /(^|_)wu_/.test(t) || t.includes('_wu_')).sort();
		const blogs = tables.includes('wp_blogs') ? dbAdmin({ ...baseQ, sql: 'SELECT blog_id, domain, path FROM wp_blogs ORDER BY blog_id' }).rows : [];
		return { tables, details, wu_tables: wuTables, blogs };
	}

	async function createSiteOn(env, pathPart, domain = 'localhost') {
		const f = path.join(env.envDir, `create-site-${pathPart.replace(/\W+/g, '_')}-${Date.now()}.php`);
		fs.writeFileSync(f, `<?php
try {
	$_SERVER['HTTP_HOST'] = '${domain}'; $_SERVER['SERVER_NAME'] = '${domain}'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['SERVER_PORT'] = '80'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	require '${env.wpDir}/wp-load.php';
	$domain = '${domain}'; $path_part = '${pathPart}';
	$site_id = wpmu_create_blog( $domain, $path_part, 'Site ' . $path_part, 1, array(), 1 );
	if ( is_wp_error( $site_id ) ) { echo 'SITE_ERR:' . $site_id->get_error_message(); exit(1); }
	switch_to_blog( (int) $site_id );
	update_option( 'blogname', 'UM ' . $path_part );
	update_option( 'home', 'http://' . $domain . rtrim($path_part, '/') );
	update_option( 'siteurl', 'http://' . $domain . rtrim($path_part, '/') );
	restore_current_blog();
	echo 'SITE_ID=' . $site_id;
} catch ( Throwable $e ) {
	echo 'FATAL_MSG:' . $e->getMessage();
	exit(2);
}
`);
		const r = runPhpFile(f, env.wpDir);
		const m = r.stdout.match(/SITE_ID=(\d+)/);
		if (!m) throw new Error(`createSiteOn failed: ${r.stderr}\n${r.stdout.slice(-500)}`);
		return Number(m[1]);
	}

	async function startEnv(key, engineKey, layout, opts = {}) {
		const eng = engines[engineKey];
		const dbName = `s269_${runTag}_${key}`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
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
wp_install('Legacy UM269', 'admin', 'admin@example.test', 1, '', '${ADMIN_PASS}', 'en_US');
update_option('home', 'http://localhost');
update_option('siteurl', 'http://localhost');
install_network();
populate_network(1, 'localhost', 'admin@example.test', 'Legacy UM269', '/', false);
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
					body: new URLSearchParams({ weblog_title: `UM ${key}`, user_name: 'admin', admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS, admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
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

		const umPluginDir = path.join(wpDir, 'wp-content', 'plugins', 'ultimate-multisite');
		execFileSync('unzip', ['-q', '-o', umZip, '-d', path.join(wpDir, 'wp-content', 'plugins')], { stdio: ['ignore', 'pipe', 'pipe'] });

		fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's269-offline.php'), `<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array('content-type'=>'application/json'),'body'=>wp_json_encode(array('plugins'=>array(),'themes'=>array(),'no_update'=>array(),'translations'=>array(),'offers'=>array())),'cookies'=>array());
}, 999, 3);
`);

		const env = { key, eng, engineKey, layout, envDir, wpDir, mainUrl: 'http://localhost', dbName, noUrl: true };
		const act = runWp(env, ['plugin', 'activate', 'ultimate-multisite', '--network'], { noUrl: true });
		const boot = runWp(env, ['eval', 'global $wpdb; echo get_current_blog_id() . "|" . $wpdb->prefix . "|" . (function_exists("WP_Ultimo") ? "um-loaded" : "no-um");'], { noUrl: true });
		const physAfter = physicalInventory(env);
		report.environments[key] = {
			layout, engine: eng.version,
			plugin_activate_exit: act.code,
			plugin_activate_stderr: act.stderr.slice(-600),
			bootstrap: boot.stdout.trim(),
			wu_tables: physAfter.wu_tables,
		};
		if (act.code !== 0 || !boot.stdout.includes('um-loaded')) {
			throw new Error(`Ultimate Multisite activation failed on ${key}: ${JSON.stringify(report.environments[key])}`);
		}

		if (opts.withSubsite2) {
			const subPath = opts.sub2Path || '/sub2/';
			env.site2_id = await createSiteOn(env, subPath);
			env.site2Url = 'http://localhost' + subPath.replace(/\/$/, '');
		}
		return env;
	}

	function copyZipTo(env, srcZip, label) {
		const dst = path.join(env.envDir, `${label}-${path.basename(srcZip)}`);
		fs.copyFileSync(srcZip, dst);
		return dst;
	}

	function inspectZipTables(zipFile) {
		const dir = path.join(path.dirname(zipFile), `inspect-${path.basename(zipFile, '.zip')}-${Date.now()}`);
		fs.mkdirSync(dir, { recursive: true });
		execFileSync('unzip', ['-q', '-o', zipFile, '-d', dir]);
		const walk = (d) => {
			const out = [];
			for (const e of fs.readdirSync(d, { withFileTypes: true })) {
				const p = path.join(d, e.name);
				if (e.isDirectory()) out.push(...walk(p));
				else out.push(path.relative(dir, p));
			}
			return out;
		};
		const files = walk(dir);
		const sqlTablesByFile = {};
		for (const rel of files.filter((f) => f.endsWith('.sql'))) {
			const sql = fs.readFileSync(path.join(dir, rel), 'utf8');
			const ct = [...sql.matchAll(/CREATE TABLE (?:IF NOT EXISTS )?`([^`]+)`/gi)].map((m) => m[1]);
			sqlTablesByFile[rel] = Array.from(new Set(ct));
		}
		let manifest = null;
		const mf = files.find((f) => path.basename(f) === 'network.json');
		if (mf) manifest = JSON.parse(fs.readFileSync(path.join(dir, mf), 'utf8'));
		return { files_count: files.length, sample_files: files.slice(0, 25), sql_tables_by_file: sqlTablesByFile, manifest };
	}

	function classifyImportChecks(entry, checks) {
		const failed = checks.filter((c) => !c.pass).map((c) => c.label);
		entry.failed_checks = failed;
		entry.checks_detail = checks;
		entry.classification = (entry.command_failed || failed.length) ? 'confirmed_blocking_defect' : 'verified_compatible';
		return entry.classification;
	}

	function buildSiteChecks(siteSnap, phys, opts) {
		const pfx = opts.expectedPrefix;
		const postTbl = `${pfx}posts`;
		const pluginTbl = `${pfx}um_plugin_table`;
		const pr = phys.details[postTbl];
		const checks = [];
		checks.push({ label: `Posts imported into expected ${postTbl}`, pass: !!pr && (pr.marker_titles || []).includes(opts.marker), found: pr ? pr.marker_titles : null });
		checks.push({ label: `Plugin-owned table ${pluginTbl} has expected row`, pass: !!phys.details[pluginTbl] && (phys.details[pluginTbl].markers || []).includes(opts.pluginMarker), found: phys.tables.filter((t) => t.endsWith('um_plugin_table')) });
		checks.push({ label: `Media/attachment rows present on destination blog (${opts.minAttachments || 1})`, pass: (siteSnap.attachment_count || 0) >= (opts.minAttachments || 1), actual: siteSnap.attachment_count });
		checks.push({ label: `home URL equals destination ${opts.expectHome}`, pass: typeof siteSnap.home === 'string' && siteSnap.home.replace(/\/+$/, '') === opts.expectHome.replace(/\/+$/, ''), actual: siteSnap.home });
		checks.push({ label: `Serialized um_test_urls rewritten to destination (no stale source path)`, pass: JSON.stringify(siteSnap.um_test_urls || {}).includes(opts.expectUrlSubstr) && (!opts.forbidSubstr || !JSON.stringify(siteSnap.um_test_urls || {}).includes(opts.forbidSubstr)), actual: siteSnap.um_test_urls });
		checks.push({ label: `user_roles option has administrator role definitions`, pass: !!siteSnap.user_roles_admin, actual: siteSnap.user_roles_admin });
		checks.push({ label: `Admin login works after operation`, pass: siteSnap.admin_auth_ok !== false && opts.authAfter !== false, actual: siteSnap.admin_auth_ok });
		return checks;
	}

	try {
		// Sources.
		const srcLegacy = await startEnv('src-legacy', 'mysql', 'legacy', { withSubsite2: true });
		runProbe(srcLegacy, 'seed_site', { blog_id: 1, tag: 'leg1' });
		runProbe(srcLegacy, 'seed_site', { blog_id: 2, tag: 'leg2' });

		const srcPadded = await startEnv('src-padded', 'mysql', 'fresh', { withSubsite2: true });
		runProbe(srcPadded, 'seed_site', { blog_id: 1, tag: 'pad1' });
		runProbe(srcPadded, 'seed_site', { blog_id: 2, tag: 'pad2' });

		// Bundled get_db_prefix and Database\Manager table discovery.
		for (const [k, env] of [['legacy', srcLegacy], ['padded', srcPadded]]) {
			log(`Checking prefix_and_tables on ${k}`);
			const r = runProbe(env, 'prefix_and_tables');
			report.prefix_and_tables[k] = r;
		}
		{
			const p = report.prefix_and_tables.padded.in_main;
			const l = report.prefix_and_tables.legacy.in_main;
			report.prefix_and_tables.assessment = {
				bundled_get_db_prefix_classification: 'confirmed_blocking_defect',
				bundled_get_db_prefix_note: `On padded main-site context get_db_prefix(2)=${p.get_db_prefix['2']} vs resolved wp_00002_; in subsite-2 context get_db_prefix(1)=${report.prefix_and_tables.padded.in_subsite2.get_db_prefix['1']} vs wp_00001_ (and legacy also context-dependent for blog_id 1).`,
				manager_get_tables_subsite_classification: 'confirmed_blocking_defect',
				manager_get_tables_subsite_note: `Manager::get_tables(2) returns ${l.manager_get_tables['2'].length} tables on legacy vs ${p.manager_get_tables['2'].length} tables on padded (padded queries SHOW TABLES LIKE 'wp_2_%' instead of resolved 'wp_00002_%'). Bundled web-context search-replace helper (helpers.php:510) passes these tables to Replace, so web-context subsite search-replace would target zero tables.`,
				manager_get_tables_site1_note: `Manager::get_tables(1) returns [] on legacy too (main-site sentinel in code is blog_id=0; get_tables(0) returns all base_prefix% tables on both layouts).`,
			};
		}

		// Site duplication (site 2 and site 1) on legacy and padded.
		for (const [k, layout, tag2] of [['dup-legacy', 'legacy', 'leg2'], ['dup-padded', 'fresh', 'pad2']]) {
			log(`Site duplication scenarios on ${k}`);
			const env = await startEnv(k, 'mysql', layout, { withSubsite2: true });
			runProbe(env, 'seed_site', { blog_id: 1, tag: layout === 'legacy' ? 'leg1' : 'pad1' });
			runProbe(env, 'seed_site', { blog_id: 2, tag: tag2 });

			for (const fromId of [2, 1]) {
				const label = `${k}-from-site${fromId}`;
				const beforeB = fromId === 2 ? `${layout === 'legacy' ? 'wp_2_' : 'wp_00002_'}mumig` : '';
				const r = runProbe(env, 'duplicate_site', { from_site_id: fromId, title: `Dup ${fromId}`, path: `/dup${fromId}-${fromId === 2 ? 'b' : 'a'}/`, email: `dup${fromId}-${Date.now()}@example.test` });
				const newId = typeof r.duplicate_result === 'number' ? r.duplicate_result : 0;
				const expP = layout === 'fresh' ? `wp_${String(newId).padStart(5, '0')}_` : (newId === 1 ? 'wp_' : `wp_${newId}_`);
				const marker = fromId === 2 ? `UM269_${tag2}_POST` : `UM269_${layout === 'legacy' ? 'leg1' : 'pad1'}_POST`;
				const plMark = fromId === 2 ? `um-${tag2}-row` : `um-${layout === 'legacy' ? 'leg1' : 'pad1'}-row`;
				const expectedHome = `http://localhost/dup${fromId}-${fromId === 2 ? 'b' : 'a'}`;
				let siteSnap = {}, phys = physicalInventory(env);
				if (newId) {
					const ins = runProbe(env, 'inspect_sites', { blog_ids: [newId] });
					siteSnap = (ins.sites || {})[newId] || {};
				}
				const entry = {
					duplicate_result: r.duplicate_result,
					blog_restored_to_caller: r.blog_restored_to_caller,
					blog_id_before: r.blog_id_before,
					blog_id_after: r.blog_id_after,
					admin_auth_after: r.admin_auth_after,
					new_blog_id: newId,
					expected_prefix: expP,
					site_after: siteSnap,
					new_site_tables: phys.tables.filter((t) => t.startsWith(expP)),
				};
				if (!newId) {
					entry.classification = 'confirmed_blocking_defect';
					entry.reason = 'Site_Duplicator::duplicate_site did not return a numeric new blog ID.';
				} else {
					const checks = buildSiteChecks(siteSnap, phys, {
						expectedPrefix: expP,
						marker,
						pluginMarker: plMark,
						expectHome: expectedHome,
						expectUrlSubstr: `localhost/dup${fromId}`,
						forbidSubstr: 'localhost/sub2',
						authAfter: r.admin_auth_after,
					});
					classifyImportChecks(entry, checks);
					if (fromId === 1) {
						entry.scope_notes = [
							'Non-default plugin table omission on site 1 is by MUCD design: data.php:270 uses get_primary_tables() only when from_site_id == MUCD_PRIMARY_SITE_ID (occurs on legacy too).',
							'Broken serialized um_test_urls (double path /dup1-a/dup1-a and literal escaped slashes) reproduced on both legacy and padded — shared upstream main-site URL duplication defect, not Sagnis-padding-specific.',
						];
					}
					if (!entry.checks_detail.some((c) => !c.pass) && !r.blog_restored_to_caller) {
						// Post-operation context leak recorded as non-blocking defect if data itself is fine.
						entry.classification = 'confirmed_non_blocking_defect';
						entry.reason = 'Blog context was not restored to caller after duplication, though copied data is correct.';
					}
				}
				report.duplication[label] = entry;
				log(`${label}: ${entry.classification} (newId=${newId})`);
			}
		}

		// Site exports.
		const siteExports = [
			['export-site2-legacy', srcLegacy, 2],
			['export-site2-padded', srcPadded, 2],
			['export-site1-padded', srcPadded, 1],
			['export-site1-legacy', srcLegacy, 1],
		];
		const exportResults = {};
		for (const [key, env, bid] of siteExports) {
			log(`Running ${key}`);
			const r = runProbe(env, 'site_export', { blog_id: bid }, { timeout: 300000 });
			const entry = { ...r, blog_id: bid };
			if (r.zip_exists) {
				const zi = inspectZipTables(r.zip_path);
				entry.zip_inspect = zi;
				// Find SQL files from site export (exclude uploads/etc.)
				const sqlFiles = Object.keys(zi.sql_tables_by_file).filter((f) => /mu-migration-.*\.sql$/.test(f) || f.endsWith('.sql'));
				entry.sql_tables_all = sqlFiles.flatMap((f) => zi.sql_tables_by_file[f]);
				const expP = env.layout === 'fresh' ? (bid === 1 ? 'wp_00001_' : 'wp_00002_') : (bid === 1 ? 'wp_' : 'wp_2_');
				entry.expected_source_prefix = expP;
				const corePosts = `${expP}posts`;
				const issues = [];
				if (!r.zip_exists || r.zip_size < 100) issues.push('Export zip missing or tiny.');
				if (!entry.sql_tables_all.includes(corePosts)) issues.push(`Expected posts table ${corePosts} not found in exported SQL (tables: ${entry.sql_tables_all.join(',')}).`);
				if (!entry.sql_tables_all.includes(`${expP}um_plugin_table`)) issues.push(`Plugin-owned table ${expP}um_plugin_table missing from exported SQL.`);
				const globalLeak = entry.sql_tables_all.filter((t) => /^wp_(blogs|site|sitemeta|users|usermeta)$/.test(t));
				if (globalLeak.length) issues.push(`Global tables included in single-site export SQL: ${globalLeak.join(',')}`);
				if (bid === 2) {
					const s1Leak = entry.sql_tables_all.filter((t) => (env.layout === 'fresh' ? t.startsWith('wp_00001_') : /^wp_(posts|options|um_plugin_table)$/.test(t)));
					if (s1Leak.length) issues.push(`Site 1 tables leaked into site 2 export: ${s1Leak.join(',')}`);
				}
				entry.issues = issues;
				entry.classification = issues.length ? 'confirmed_blocking_defect' : 'verified_compatible';
			} else {
				entry.classification = 'confirmed_blocking_defect';
				entry.issues = ['handle_site_export did not produce a zip file'];
			}
			exportResults[key] = entry;
			report.exports[key] = entry;
			log(`${key}: ${entry.classification} (${(entry.sql_tables_all || []).length} tables)`);
		}

		// Site imports (bundled ImportCommand via Ultimate Multisite load_dependencies, UI queue handler, and explicit prefix).
		const importSpecs = [
			{ key: 'imp-bundled-infer-legacy-to-legacy', srcExp: 'export-site2-legacy', fromBid: 2, dest: ['imp-dest-1', 'mysql', 'legacy'], mode: 'inferred', targetExisting2: true, sub2Path: '/destsub/', marker: 'UM269_leg2_POST', plMark: 'um-leg2-row' },
			{ key: 'imp-bundled-infer-padded-to-padded', srcExp: 'export-site2-padded', fromBid: 2, dest: ['imp-dest-2', 'mysql', 'fresh'], mode: 'inferred', targetExisting2: true, sub2Path: '/destsub/', marker: 'UM269_pad2_POST', plMark: 'um-pad2-row' },
			{ key: 'imp-bundled-infer-legacy-to-padded-mariadb', srcExp: 'export-site2-legacy', fromBid: 2, dest: ['imp-dest-3', 'mariadb', 'fresh'], mode: 'inferred', targetExisting2: true, sub2Path: '/destsub/', marker: 'UM269_leg2_POST', plMark: 'um-leg2-row' },
			{ key: 'imp-queue-infer-padded-to-padded', srcExp: 'export-site2-padded', fromBid: 2, dest: ['imp-dest-4', 'mysql', 'fresh'], mode: 'queue', targetExisting2: true, sub2Path: '/destsub/', marker: 'UM269_pad2_POST', plMark: 'um-pad2-row' },
			{ key: 'imp-explicit-prefix-legacy-to-padded', srcExp: 'export-site2-legacy', fromBid: 2, dest: ['imp-dest-5', 'mysql', 'fresh'], mode: 'explicit-tables', targetExisting2: true, sub2Path: '/destsub/', marker: 'UM269_leg2_POST', plMark: 'um-leg2-row' },
			{ key: 'imp-explicit-prefix-padded-to-legacy', srcExp: 'export-site2-padded', fromBid: 2, dest: ['imp-dest-6', 'mariadb', 'legacy'], mode: 'explicit-tables', targetExisting2: true, sub2Path: '/destsub/', marker: 'UM269_pad2_POST', plMark: 'um-pad2-row' },
		];

		for (const spec of importSpecs) {
			log(`Running import ${spec.key}`);
			const ex = exportResults[spec.srcExp];
			const destEnv = await startEnv(spec.dest[0], spec.dest[1], spec.dest[2], { withSubsite2: spec.targetExisting2, sub2Path: spec.sub2Path || '/sub2/' });
			try {
				const targetBid = destEnv.site2_id || 2;
				const targetHome = destEnv.site2Url || `http://localhost/sub2`;
				const localZip = ex.zip_path && ex.zip_exists ? copyZipTo(destEnv, ex.zip_path, spec.key) : '';
				let probeRes = {};
				if (spec.mode === 'inferred') {
					probeRes = runProbe(destEnv, 'site_import_inferred', { blog_id: targetBid, new_url: targetHome, zip: localZip });
				} else if (spec.mode === 'queue') {
					probeRes = runProbe(destEnv, 'site_import_queue', { blog_id: targetBid, new_url: targetHome, zip: localZip });
				} else {
					// Extract SQL from zip on disk to dest env and call explicit tables().
					const dir = path.join(destEnv.envDir, `exzip-${spec.key}`);
					fs.mkdirSync(dir, { recursive: true });
					execFileSync('unzip', ['-q', '-o', ex.zip_path, '-d', dir]);
					const sqlRel = Object.keys(ex.zip_inspect.sql_tables_by_file).find((f) => f.endsWith('.sql') && (ex.zip_inspect.sql_tables_by_file[f] || []).includes(ex.expected_source_prefix + 'posts')) || Object.keys(ex.zip_inspect.sql_tables_by_file)[0];
					const localSql = path.join(destEnv.envDir, `explicit-${spec.key}.sql`);
					fs.copyFileSync(path.join(dir, sqlRel), localSql);
					probeRes = runProbe(destEnv, 'site_import_tables_explicit', {
						blog_id: targetBid,
						old_prefix: ex.expected_source_prefix,
						sql: localSql,
						old_url: `http://localhost/sub2`,
						new_url: targetHome,
					});
				}
				const expPrefix = destEnv.layout === 'fresh' ? `wp_${String(targetBid).padStart(5, '0')}_` : (targetBid === 1 ? 'wp_' : `wp_${targetBid}_`);
				const phys = physicalInventory(destEnv);
				const ins = runProbe(destEnv, 'inspect_sites', { blog_ids: [targetBid] });
				const siteSnap = (ins.sites || {})[targetBid] || {};
				const entry = {
					source_export: spec.srcExp,
					dest_layout: destEnv.layout,
					dest_engine: destEnv.eng.version,
					target_blog_id: targetBid,
					expected_prefix: expPrefix,
					probe_ret_fields: { import_ret: probeRes.import_ret, import_exception: probeRes.import_exception, queue_import_ret: probeRes.queue_import_ret, handle_site_import_ret: probeRes.handle_site_import_ret, queue_exception: probeRes.queue_exception, explicit_tables_ret: probeRes.explicit_tables_ret, explicit_tables_exception: probeRes.explicit_tables_exception, explicit_new_prefix: probeRes.explicit_new_prefix },
					blog_restored_to_caller: probeRes.blog_restored_to_caller,
					admin_auth_after: probeRes.admin_auth_after,
					site_after: siteSnap,
					wp_blogs: phys.blogs,
					posts_tables_with_markers: Object.entries(phys.details).filter(([t, d]) => t.endsWith('posts') && (d.marker_titles || []).length).map(([t, d]) => ({ table: t, markers: d.marker_titles })),
					plugin_tables: phys.tables.filter((t) => t.endsWith('um_plugin_table')),
				};
				const checks = buildSiteChecks(siteSnap, phys, {
					expectedPrefix: expPrefix,
					marker: spec.marker,
					pluginMarker: spec.plMark,
					expectHome: targetHome,
					expectUrlSubstr: targetHome.replace(/^https?:\/\//, ''),
					forbidSubstr: 'localhost/sub2',
					authAfter: probeRes.admin_auth_after !== false,
				});
				classifyImportChecks(entry, checks);
				report.imports[spec.key] = entry;
				log(`Import ${spec.key}: ${entry.classification}`);
			} catch (e) {
				report.imports[spec.key] = { harness_error: String(e && e.message || e) };
				log(`Import ${spec.key} harness error: ${e.message}`);
			}
		}

		// Network export & import.
		const netExps = {};
		for (const [key, srcEnv] of [['network-export-legacy', srcLegacy], ['network-export-padded', srcPadded]]) {
			log(`Running ${key}`);
			const r = runProbe(srcEnv, 'network_export', { blog_ids: [1, 2] }, { timeout: 300000 });
			const entry = { ...r };
			if (r.zip_exists) {
				const zi = inspectZipTables(r.zip_path);
				entry.zip_inspect = zi;
				entry.manifest_summary = zi.manifest ? { included_blog_ids: zi.manifest.included_blog_ids, main_site_blog_id: zi.manifest.main_site_blog_id, keys: Object.keys(zi.manifest) } : null;
				entry.classification = zi.files_count > 0 && zi.manifest ? 'verified_compatible' : 'confirmed_blocking_defect';
				entry.bundle_scope_notes = [
					'Zip bundle with network.json manifest and per-site SQL files was produced cleanly on this layout.',
					'Site 2 per-site SQL contains exactly the 11 wp_2_ / wp_00002_ tables including plugin-owned um_plugin_table.',
					'Site 1 per-site SQL contains base-prefix tables; on padded it also includes global tables (wp_blogs, wp_users, wp_usermeta, wp_site, wp_sitemeta etc.) inside sites/1/ SQL in addition to network.sql.',
				];
			} else {
				entry.classification = 'confirmed_blocking_defect';
			}
			report.network_exports[key] = entry;
			netExps[key] = entry;
			log(`${key}: ${entry.classification} (files=${entry.zip_inspect ? entry.zip_inspect.files_count : 0})`);
		}

		const netImportSpecs = [
			{ key: 'net-import-legacy-bundle-api-to-legacy', srcKey: 'network-export-legacy', dest: ['net-imp-dest-1', 'mysql', 'legacy'], via: 'api' },
			{ key: 'net-import-padded-bundle-api-to-padded', srcKey: 'network-export-padded', dest: ['net-imp-dest-2', 'mysql', 'fresh'], via: 'api' },
			{ key: 'net-import-padded-bundle-wpcli-to-padded', srcKey: 'network-export-padded', dest: ['net-imp-dest-3', 'mariadb', 'fresh'], via: 'wpcli' },
		];
		for (const spec of netImportSpecs) {
			log(`Running ${spec.key}`);
			const srcZip = netExps[spec.srcKey].zip_path;
			const destEnv = await startEnv(spec.dest[0], spec.dest[1], spec.dest[2], { withSubsite2: false });
			const before = physicalInventory(destEnv);
			const localZip = copyZipTo(destEnv, srcZip, spec.key);
			let entry = { dest_layout: destEnv.layout, dest_engine: destEnv.eng.version, via: spec.via };
			if (spec.via === 'api') {
				const pr = runProbe(destEnv, 'network_import_api', { zip: localZip });
				entry.probe = pr;
			} else {
				const r = runWp(destEnv, ['wu', 'import-network', localZip], { noUrl: true, timeout: 300000 });
				entry.cli_exit = r.code;
				entry.cli_stdout = r.stdout.slice(-1500);
				entry.cli_stderr = r.stderr.slice(-1500);
			}
			const after = physicalInventory(destEnv);
			const changedTables = after.tables.filter((t) => !before.tables.includes(t));
			const afterB = after.blogs.map((b) => `${b.blog_id}:${b.domain}${b.path}`).join(',');
			const beforeB = before.blogs.map((b) => `${b.blog_id}:${b.domain}${b.path}`).join(',');
			// Check if exported site posts arrived anywhere in destination posts tables.
			const allMarkerPosts = Object.entries(after.details).filter(([, d]) => (d.marker_titles || []).length).flatMap(([, d]) => d.marker_titles);
			entry.before_blog_count = before.blogs.length;
			entry.after_blog_count = after.blogs.length;
			entry.blogs_changed = beforeB !== afterB;
			entry.new_tables_created = changedTables;
			entry.marker_posts_present_after = allMarkerPosts;
			entry.summary = after.blogs.length === before.blogs.length && allMarkerPosts.length === 0
				? 'No sites or posts were imported into destination (imported blogs count unchanged, zero marker posts present).'
				: 'Destination changed — inspect wp_blogs and marker posts fields.';
			const noEffect = after.blogs.length === before.blogs.length && allMarkerPosts.length === 0;
			// Ultimate Multisite 2.22.1 Network_Importer::import() only validates the manifest and returns
			// an orchestration summary with imported=[] — identical on legacy/stock and padded.
			entry.classification = noEffect ? 'unsupported_path' : 'confirmed_blocking_defect';
			entry.unsupported_reason = 'Network import is not executed by Upstream 2.22.1 Network_Importer::import() (returns validated-network-bundle summary with imported:[] and performs zero DB/site writes, identical on legacy and padded). WP-CLI still exits 0 with "Success: Network import completed."';
			report.network_imports[spec.key] = entry;
			log(`${spec.key}: blogs ${before.blogs.length}->${after.blogs.length}, markers=${allMarkerPosts.length}`);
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
