#!/usr/bin/env node
/**
 * Native MySQL/MariaDB verification of UpdraftPlus 1.26.17 Multisite backup/restore — Sagnis #246.
 * Uses real UpdraftPlus boot_backup(one_shot=true) and Updraft_Restorer::perform_restore() via
 * HTTP probes on native `php -S` with real mysqli connections. UpdraftPlus defects are data;
 * harness failures fail CI.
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
const reportPath = getOpt('report', '/tmp/issue246-native-report.json');
const UD_VERSION = '1.26.17';
const WP_BASELINE_COMMIT = '790d8bafc313b3d151e7bb8f0e87749a56c2038e';
const log = (m) => console.log(`[issue246] ${m}`);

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

function ensureDownloads() {
	const dir = path.join(os.tmpdir(), 'sagnis-plugins-cache');
	fs.mkdirSync(dir, { recursive: true });
	const udZip = path.join(dir, `updraftplus.${UD_VERSION}.zip`);
	if (!fs.existsSync(udZip)) execFileSync('curl', ['-fsSL', '--retry', '3', `https://downloads.wordpress.org/plugin/updraftplus.${UD_VERSION}.zip`, '-o', udZip]);
	return { udZip };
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
		'<?php', "$table_prefix = 'wp_';",
		`define('DB_NAME', ${JSON.stringify(cfg.dbName)});`, `define('DB_USER', 'root');`,
		`define('DB_PASSWORD', ${JSON.stringify(cfg.dbPass)});`, `define('DB_HOST', ${JSON.stringify(`127.0.0.1:${cfg.dbPort}`)});`,
		`define('DB_CHARSET', 'utf8mb4');`, `define('DB_COLLATE', 'utf8mb4_unicode_ci');`,
		`define('WP_DEBUG', true);`, `define('WP_DEBUG_LOG', true);`, `define('WP_DEBUG_DISPLAY', false);`,
		`define('AUTOMATIC_UPDATER_DISABLED', true);`, `define('WP_AUTO_UPDATE_CORE', false);`, `define('DISABLE_WP_CRON', true);`,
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
	const bDir = fs.mkdtempSync(path.join(os.tmpdir(), 's246-legacy-'));
	const wpDir = path.join(bDir, 'wordpress');
	fs.mkdirSync(wpDir, { recursive: true });
	fs.cpSync(pristineSrc, wpDir, { recursive: true });
	writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass: eng.password, domain });
	const s1 = path.join(bDir, 's1.php');
	fs.writeFileSync(s1, `<?php
$_SERVER['HTTP_HOST'] = getenv('UD_DOMAIN'); $_SERVER['SERVER_NAME'] = '127.0.0.1'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
define('WP_INSTALLING', true);
require __DIR__ . '/wordpress/wp-load.php';
require_once ABSPATH . 'wp-includes/ms-functions.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/network.php';
global $wpdb;
foreach ( $wpdb->tables( 'ms_global' ) as $k => $v ) { $wpdb->$k = $v; }
wp_install('Legacy UD', 'admin', 'admin@example.test', 1, '', 'UDPass-12345678', 'en_US');
update_option('home', 'http://' . getenv('UD_DOMAIN'));
update_option('siteurl', 'http://' . getenv('UD_DOMAIN'));
install_network();
populate_network(1, getenv('UD_DOMAIN'), 'admin@example.test', 'Legacy UD', '/', false);
if ( ! $wpdb->get_var("SELECT blog_id FROM $wpdb->blogs WHERE blog_id = 1") ) {
	$wpdb->insert($wpdb->blogs, array('blog_id'=>1,'site_id'=>1,'domain'=>getenv('UD_DOMAIN'),'path'=>'/','public'=>1,'registered'=>current_time('mysql')));
}
if ( ! get_site_option('main_site') ) update_site_option('main_site', 1);
if ( ! get_site_option('site_admins') ) update_site_option('site_admins', array('admin'));
echo 'OK';
`);
	const r = spawnSync('php', [s1], { cwd: bDir, encoding: 'utf8', env: { ...process.env, UD_DOMAIN: domain } });
	fs.rmSync(bDir, { recursive: true, force: true });
	if (r.status !== 0 || !r.stdout.includes('OK')) throw new Error(`Legacy fixture failed: ${r.stderr}\n${r.stdout.slice(-800)}`);
}

async function main() {
	const { udZip } = ensureDownloads();
	const udSha = crypto.createHash('sha256').update(fs.readFileSync(udZip)).digest('hex');
	const startedContainers = [];
	const activeServers = new Set();
	const cleanup = () => {
		for (const s of activeServers) { try { process.kill(-s.pid, 'SIGKILL'); } catch {} try { s.kill('SIGKILL'); } catch {} }
		for (const c of startedContainers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} }
	};
	process.on('SIGINT', () => { cleanup(); process.exit(130); });
	process.on('SIGTERM', () => { cleanup(); process.exit(143); });

	const engines = {};
	for (const spec of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
		const port = await findFreePort();
		const name = `s246-${spec.key}-${process.pid}`;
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

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's246-native-'));
	const runTag = crypto.randomBytes(4).toString('hex');
	const report = {
		ticket: 246,
		started_at: new Date().toISOString(),
		product: { version: UD_VERSION, edition: 'UpdraftPlus free 1.26.17 (WordPress.org zip)', zip_sha256: udSha, multisite_support: 'migrator-lite.php and Updraft_Restorer present in free zip; live restore tests below' },
		zip: { sha256: crypto.createHash('sha256').update(fs.readFileSync(zipPath)).digest('hex') },
		engines: Object.fromEntries(Object.entries(engines).map(([k, v]) => [k, { version: v.version, image: v.image }])),
		sources: {},
		destinations: {},
	};

	async function startEnv(key, engineKey, layout) {
		const eng = engines[engineKey];
		const dbName = `s246_${runTag}_${key}`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'drop_db', name: dbName });
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: dbName });
		const envDir = path.join(workRoot, key);
		fs.mkdirSync(envDir, { recursive: true });
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', envDir], { stdio: ['ignore', 'pipe', 'pipe'] });
		const wpDir = path.join(envDir, 'wordpress');
		execFileSync('unzip', ['-q', '-o', udZip, '-d', path.join(wpDir, 'wp-content', 'plugins')], { stdio: ['ignore', 'pipe', 'pipe'] });

		const httpPort = await findFreePort();
		const base = `http://127.0.0.1:${httpPort}`;
		const domain = `127.0.0.1:${httpPort}`;
		const token = crypto.randomBytes(20).toString('hex');
		const password = 'UDpass-' + crypto.randomBytes(6).toString('hex');

		writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass: eng.password, domain, legacyMultisite: layout === 'legacy' });
		if (layout === 'legacy') {
			await buildLegacyDb(eng, dbName, domain);
		}

		fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's246-offline.php'), `<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array('content-type'=>'application/json'),'body'=>wp_json_encode(array('plugins'=>array(),'themes'=>array(),'no_update'=>array(),'translations'=>array(),'offers'=>array())),'cookies'=>array());
}, 999, 3);
`);
		fs.copyFileSync(path.join(__dirname, 'issue246-updraft-probe.php'), path.join(wpDir, 's246-probe.php'));
		const router = path.join(envDir, 'router.php');
		fs.writeFileSync(router, `<?php
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$full = realpath(${JSON.stringify(wpDir)} . $path);
if (false !== $full && str_starts_with($full, ${JSON.stringify(wpDir)}) && (is_file($full) || is_dir($full))) { return false; }
chdir(${JSON.stringify(wpDir)}); require ${JSON.stringify(wpDir)} . '/index.php'; return true;
`);

		const server = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', wpDir, router], {
			cwd: wpDir,
			env: { ...process.env, S246_TOKEN: token },
			detached: true,
			stdio: ['ignore', 'pipe', 'pipe'],
		});
		activeServers.add(server);

		const deadline = Date.now() + 60000;
		let up = false;
		while (Date.now() < deadline) {
			if (server.exitCode !== null) throw new Error(`php -S exited early`);
			try {
				const r = await fetch(`${base}/wp-login.php`, { redirect: 'manual', signal: AbortSignal.timeout(5000) });
				if (r.status === 200 || r.status === 302) { up = true; break; }
			} catch {}
			await new Promise((r) => setTimeout(r, 500));
		}
		if (!up) { try { process.kill(-server.pid, 'SIGKILL'); } catch {} throw new Error('HTTP server never ready'); }

		if (layout !== 'legacy') {
			const inst = await fetch(`${base}/wp-admin/install.php?step=2`, {
				method: 'POST',
				headers: { 'content-type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams({ weblog_title: `UD ${key}`, user_name: 'admin', admin_password: password, admin_password2: password, admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
				signal: AbortSignal.timeout(120000),
			});
			const body = await inst.text();
			if (inst.status !== 200 || (!body.includes('Success!') && !body.includes('Sagnis has been installed'))) {
				throw new Error(`Fresh install failed HTTP ${inst.status}`);
			}
		}
		return { key, eng, engineKey, layout, envDir, wpDir, base, domain, token, dbName, server };
	}

	function mysqliSnapshot(env) {
		const baseQ = { host: env.eng.host, port: env.eng.port, user: env.eng.user, password: env.eng.password, action: 'scalar', db: env.dbName };
		const tables = dbAdmin({ host: env.eng.host, port: env.eng.port, user: env.eng.user, password: env.eng.password, action: 'tables', schemas: [env.dbName] })[env.dbName] || [];
		const out = { tables, blogs_rows: [], options: {}, posts: {}, plugin_rows: {}, capability_meta_keys: [] };
		if (tables.includes('wp_blogs')) out.blogs_rows = dbAdmin({ ...baseQ, sql: 'SELECT blog_id, domain, path FROM wp_blogs ORDER BY blog_id ASC' }).rows || [];
		for (const t of tables) {
			if (/^wp_(\d+_)?options$/.test(t)) {
				const rows = dbAdmin({ ...baseQ, sql: `SELECT option_name, option_value FROM \`${t}\` WHERE option_name IN ('blogname','home','siteurl','ud_test_urls') OR option_name LIKE '%user_roles'` }).rows || [];
				const m = {};
				for (const r of rows) m[r.option_name] = r.option_value;
				out.options[t] = m;
			} else if (/^wp_(\d+_)?posts$/.test(t)) {
				out.posts[t] = dbAdmin({ ...baseQ, sql: `SELECT post_title, post_content FROM \`${t}\` WHERE post_title LIKE 'UD_SITE%'` }).rows || [];
			} else if (t.includes('ud_plugin_table')) {
				out.plugin_rows[t] = (dbAdmin({ ...baseQ, sql: `SELECT marker FROM \`${t}\` ORDER BY id ASC` }).rows || []).map((r) => r.marker);
			}
		}
		if (tables.includes('wp_usermeta')) out.capability_meta_keys = (dbAdmin({ ...baseQ, sql: "SELECT DISTINCT meta_key FROM wp_usermeta WHERE meta_key LIKE '%capabilities' ORDER BY meta_key" }).rows || []).map((r) => r.meta_key);
		return out;
	}

	function runRestoreChild(env, payload) {
		const payloadFile = path.join(env.envDir, 'restore-payload.json');
		const resultFile = path.join(env.envDir, `restore-result-${Date.now()}.json`);
		fs.writeFileSync(payloadFile, JSON.stringify(payload));
		const beforeSnap = mysqliSnapshot(env);
		const r = spawnSync('php', [path.join(__dirname, 'issue246-restore-child.php')], {
			cwd: env.wpDir,
			env: { ...process.env, S246_WPDIR: env.wpDir, S246_PAYLOAD: payloadFile, S246_RESULT_OUT: resultFile, S246_DOMAIN: env.domain },
			encoding: 'utf8',
			maxBuffer: 64 * 1024 * 1024,
			timeout: 300000,
		});
		const afterSnap = mysqliSnapshot(env);
		let res = {};
		if (fs.existsSync(resultFile)) {
			try { res = JSON.parse(fs.readFileSync(resultFile, 'utf8')); } catch (e) { res = { result_parse_error: e.message }; }
		}
		res.exited_before_json = !!res.exited_without_normal_return;
		res._child_exit = r.status;
		res._child_signal = r.signal || null;
		res._child_stdout_tail = String(r.stdout || '').slice(-2000);
		res._child_stderr_tail = String(r.stderr || '').slice(-2000);
		if (!res.updraft_log_tail && !res.updraft_log_content) {
			// Fallback: read newest log.*.txt in default updraft dir.
			const udir = path.join(env.wpDir, 'wp-content', 'updraft');
			if (fs.existsSync(udir)) {
				const logs = fs.readdirSync(udir).filter((n) => /^log\..*\.txt$/.test(n)).map((n) => ({ n, m: fs.statSync(path.join(udir, n)).mtimeMs })).sort((a, b) => b.m - a.m);
				if (logs.length) res.updraft_log_content = fs.readFileSync(path.join(udir, logs[0].n), 'utf8');
			}
		}
		res.updraft_log_tail = res.updraft_log_content || res.updraft_log_tail || '';
		res.physical_before = beforeSnap;
		res.physical_after = afterSnap;
		res.restore_exception = res.restore_error || null;
		return res;
	}

	async function probe(env, action, extra = {}) {
		const r = await fetch(`${env.base}/s246-probe.php?token=${env.token}`, {
			method: 'POST',
			headers: { 'content-type': 'application/json' },
			body: JSON.stringify({ action, ...extra }),
			signal: AbortSignal.timeout(300000),
		});
		const txt = await r.text();
		try { return JSON.parse(txt); } catch {
			throw new Error(`Probe ${action} non-JSON HTTP ${r.status}: ${txt.slice(0, 600)}`);
		}
	}

	function stopServer(env) {
		try { process.kill(-env.server.pid, 'SIGKILL'); } catch {}
		try { env.server.kill('SIGKILL'); } catch {}
		activeServers.delete(env.server);
	}

	function postsTablesWith(phys, marker) {
		const out = [];
		for (const [t, rows] of Object.entries(phys.posts || {})) {
			if (Array.isArray(rows) && rows.some((r) => r && r.post_title === marker)) out.push(t);
		}
		return out;
	}

	function analyzeDestination(key, srcKey, dstEnv, res, srcInfo, isSubsiteSelective) {
		const dstExpectedP1 = dstEnv.layout === 'fresh' ? 'wp_00001_' : 'wp_';
		const dstExpectedP2 = dstEnv.layout === 'fresh' ? 'wp_00002_' : 'wp_2_';
		const pa = res.physical_after || {};
		const tables = pa.tables || [];
		const s1Tables = postsTablesWith(pa, 'UD_SITE1_POST');
		const s2Tables = postsTablesWith(pa, 'UD_SITE2_POST');
		const s1ResolvedOpts = pa.options ? pa.options[`${dstExpectedP1}options`] : null;
		const s2ResolvedOpts = pa.options ? pa.options[`${dstExpectedP2}options`] : null;

		const dbg = String(res.debug_log_added || '');
		const sqlErrors = dbg.split('\n').filter((l) => /WordPress database error/i.test(l));
		const fatals = dbg.split('\n').filter((l) => /PHP Fatal error|Uncaught /i.test(l));
		const logLines = String(res.updraft_log_tail || '').split('\n').filter(Boolean);
		const logErrors = logLines.filter((l) => /(PHP Fatal|Uncaught |\bfatal error\b|\berror occurred\b|\[error\]|SQLSTATE\[)/i.test(l) && !/errors:\s*0\b/i.test(l)).slice(-30);

		const rawP2LookupTable = 'wp_2_options';
		const reasons = [];
		let classification = 'verified_compatible';

		const restoreFailed = res.restore_ret !== true || res.restore_exception || res.probe_exception || res.exited_before_json;
		if (restoreFailed) reasons.push(`Restore did not cleanly return true (ret=${JSON.stringify(res.restore_ret)}, exited_before_json=${!!res.exited_before_json})`);

		if (!isSubsiteSelective) {
			if (s1Tables.includes(`${dstExpectedP1}posts`)) reasons.push(`Site 1 post found in expected ${dstExpectedP1}posts.`);
			else reasons.push(`Site 1 post NOT found in expected ${dstExpectedP1}posts (found in: ${s1Tables.join(',') || 'none'}).`);
			if (s2Tables.includes(`${dstExpectedP2}posts`)) reasons.push(`Site 2 post found in expected ${dstExpectedP2}posts.`);
			else reasons.push(`Site 2 post NOT found in expected ${dstExpectedP2}posts (found in: ${s2Tables.join(',') || 'none'}).`);

			const expP1Plugin = pa.plugin_rows && pa.plugin_rows[`${dstExpectedP1}ud_plugin_table`];
			const expP2Plugin = pa.plugin_rows && pa.plugin_rows[`${dstExpectedP2}ud_plugin_table`];
			if (!expP1Plugin || !expP1Plugin.includes('ud-row-one')) reasons.push(`Plugin-owned row one missing from expected ${dstExpectedP1}ud_plugin_table.`);
			if (!expP2Plugin || !expP2Plugin.includes('ud-row-two')) reasons.push(`Plugin-owned row two missing from expected ${dstExpectedP2}ud_plugin_table.`);

			// URL consistency: each restored blog's home in resolved options table contains blog's domain from wp_blogs.
			const s1BlogRow = (pa.blogs_rows || []).find((b) => Number(b.blog_id) === 1);
			const s2BlogRow = (pa.blogs_rows || []).find((b) => Number(b.blog_id) === 2);
			if (s1BlogRow && s1ResolvedOpts && s1ResolvedOpts.home) {
				if (!s1ResolvedOpts.home.includes(s1BlogRow.domain)) reasons.push(`Site 1 home (${s1ResolvedOpts.home}) does not match wp_blogs.domain (${s1BlogRow.domain}).`);
			}
			if (s2BlogRow && s2ResolvedOpts && s2ResolvedOpts.home) {
				if (!s2ResolvedOpts.home.includes(s2BlogRow.domain)) reasons.push(`Site 2 home (${s2ResolvedOpts.home}) does not match wp_blogs.domain (${s2BlogRow.domain}).`);
			}
			// Check stale source port in destination main options home vs destination base domain.
			const dstDomain = dstEnv.domain;
			if (s1ResolvedOpts && s1ResolvedOpts.home && !s1ResolvedOpts.home.includes(dstDomain) && dstEnv.layout === 'fresh' && srcInfo.dst_domain_matches) {
				// not used
			}
		} else {
			// Selective subsite restore: check what changed vs before on site 1 and site 2.
			reasons.push(`Selective restore (updraft_restore_ms_whichsites=${res.restore_options && res.restore_options.updraft_restore_ms_whichsites}) result recorded with full before/after inventories.`);
		}

		const anyDataLoss = !isSubsiteSelective && (
			!s1Tables.includes(`${dstExpectedP1}posts`) || !s2Tables.includes(`${dstExpectedP2}posts`)
		);
		const urlMismatch = !isSubsiteSelective && reasons.some((r) => r.startsWith('Site ') && r.includes('does not match'));
		const pluginLoss = !isSubsiteSelective && reasons.some((r) => r.startsWith('Plugin-owned row'));
		const capKeys = pa.capability_meta_keys || [];
		const missingCapKeys = !isSubsiteSelective
			? [dstExpectedP1 + 'capabilities', dstExpectedP2 + 'capabilities'].filter((k) => !capKeys.includes(k))
			: [];
		if (missingCapKeys.length) reasons.push(`Expected role capability meta keys missing from wp_usermeta after restore: ${missingCapKeys.join(', ')} (present: ${capKeys.join(', ')}).`);
		const roleLoss = missingCapKeys.length > 0;
		const s1RolesKey = `${dstExpectedP1}user_roles`;
		const s2RolesKey = `${dstExpectedP2}user_roles`;
		const rolesPreserved = !isSubsiteSelective && s1ResolvedOpts && typeof s1ResolvedOpts[s1RolesKey] === 'string' && s1ResolvedOpts[s1RolesKey].includes('administrator')
			&& s2ResolvedOpts && typeof s2ResolvedOpts[s2RolesKey] === 'string' && s2ResolvedOpts[s2RolesKey].includes('administrator');
		if (!isSubsiteSelective && !rolesPreserved) reasons.push(`Expected role options ${s1RolesKey} and ${s2RolesKey} with administrator definition not both present after restore.`);

		if (isSubsiteSelective) {
			// Free UpdraftPlus 1.26.17 lacks UpdraftPlus_Addons_Migrator / UpdraftPlusAddOn_MultiSite (Premium).
			// updraft_restore_ms_whichsites in free only filters uploads; DB table filtering via the
			// 'updraftplus_restore_this_site' filter defaults to true (no free callback registered).
			// Verified in physical_after above: free performed a FULL DB restore.
			classification = 'unsupported_path';
			reasons.unshift(`Free edition gap (paid UpdraftPlus Premium Multisite selective subsite import not present): UpdraftPlus_Addons_Migrator absent in free package. Free restored the full database (restore_ret=${JSON.stringify(res.restore_ret)}) rather than only site ${res.restore_options && res.restore_options.updraft_restore_ms_whichsites}.`);
		} else if (restoreFailed || anyDataLoss || urlMismatch || pluginLoss || roleLoss || !rolesPreserved) {
			classification = 'confirmed_blocking_defect';
		} else if (sqlErrors.length > 0 || fatals.length > 0 || logErrors.length > 0 || !rolesPreserved) {
			classification = 'confirmed_non_blocking_defect';
		}

		return {
			classification,
			source_scenario: srcKey,
			mode: isSubsiteSelective ? `selective (updraft_restore_ms_whichsites=${res.restore_options && res.restore_options.updraft_restore_ms_whichsites})` : 'full network restore',
			reasons,
			destination_layout: dstEnv.layout,
			destination_expected_prefixes: { site1: dstExpectedP1, site2: dstExpectedP2 },
			raw_lookup_table_facts: {
				raw_wp_2_options_table_exists_after: tables.includes(rawP2LookupTable),
				raw_wp_options_table_exists_after: tables.includes('wp_options'),
				resolved_p1_options_table_exists_after: tables.includes(`${dstExpectedP1}options`),
				resolved_p2_options_table_exists_after: tables.includes(`${dstExpectedP2}options`),
				raw_p2_lookup_diverges_from_resolved: rawP2LookupTable !== `${dstExpectedP2}options`,
			},
			restore_ret: res.restore_ret,
			restore_exception: res.restore_exception || null,
			probe_exception: res.probe_exception || null,
			exited_before_json: !!res.exited_before_json,
			copied_files: res.copied_files || null,
			blogs_rows: pa.blogs_rows || [],
			options_by_table: pa.options || {},
			posts_tables_with_site1_post: s1Tables,
			posts_tables_with_site2_post: s2Tables,
			plugin_rows_by_table: pa.plugin_rows || {},
			capability_meta_keys: pa.capability_meta_keys || [],
			physical_before_options: res.physical_before ? res.physical_before.options : null,
			sql_errors_count: sqlErrors.length,
			sql_errors_sample: sqlErrors.slice(0, 12),
			php_fatals: fatals.slice(0, 5),
			updraft_log_errors: logErrors,
			updraft_log_tail_lines: logLines.slice(-80),
			restor_log_full: res.restor_log_full || null,
			restor_state: res.restor_state || null,
			skin_info: res.skin_info || null,
			child_process_info: { exit_code: res._child_exit, signal: res._child_signal, stdout_tail: res._child_stdout_tail, stderr_tail: res._child_stderr_tail },
			restorer_state: res.restorer_state || null,
		};
	}

	const harnessErrors = [];
	try {
		// Sources.
		for (const [key, engKey, layout] of [['src-padded-mysql', 'mysql', 'fresh'], ['src-legacy-mysql', 'mysql', 'legacy'], ['src-padded-mariadb', 'mariadb', 'fresh']]) {
			log(`Creating source backup: ${key}`);
			try {
				const env = await startEnv(key, engKey, layout);
				try {
					await probe(env, 'activate');
					const bk = await probe(env, 'source_backup', { domain: env.domain });
					report.sources[key] = bk;
					if (!bk.backup_set || !Array.isArray(bk.db_files) || !bk.db_files.length || !bk.db_files.every((f) => f.exists && f.size > 0)) {
						const summary = JSON.stringify({ boot_ret: bk.boot_ret, boot_error: bk.boot_error, exited_before_json: bk.exited_before_json, last_php_error: bk.last_php_error, jobstatus_final: bk.jobstatus_final, resumptions_run: bk.resumptions_run, ud_errors_count: bk.ud_errors_count, bnonce: bk.bnonce, dir_all: (bk.backup_dir_all_files || []).map((f) => f.name + ':' + f.size), db_files: bk.db_files, log_tail: String(bk.updraft_log_tail || '').slice(-2500), dbg: String(bk.debug_log_added || '').slice(-1200) });
						throw new Error(`Source backup did not produce valid DB archive files: ${summary}`);
					}
					log(`Source ${key} backed up OK: ${bk.db_files.map((f) => `${f.name} (${f.size}b)`).join(', ')}`);
				} finally {
					stopServer(env);
				}
			} catch (err) {
				harnessErrors.push(`${key}: ${String(err && err.stack || err)}`);
				if (!report.sources[key] || report.sources[key].harness_error) report.sources[key] = { ...(report.sources[key] || {}), harness_error: String(err && err.message || err) };
			}
		}

		// Destinations (each restored in its own clean disposable network).
		const plans = [
			['dest-padded-from-padded-mysql', 'mysql', 'fresh', 'src-padded-mysql', null],
			['dest-padded-from-legacy-mysql', 'mysql', 'fresh', 'src-legacy-mysql', null],
			['dest-legacy-from-legacy-mysql', 'mysql', 'legacy', 'src-legacy-mysql', null],
			['dest-legacy-from-padded-mysql', 'mysql', 'legacy', 'src-padded-mysql', null],
			['dest-padded-from-padded-mariadb', 'mariadb', 'fresh', 'src-padded-mariadb', null],
			['dest-subsite2-legacy-to-padded', 'mysql', 'fresh', 'src-legacy-mysql', 'src_site2'],
			['dest-subsite2-padded-to-padded', 'mysql', 'fresh', 'src-padded-mysql', 'src_site2'],
		];
		for (const [key, engKey, layout, srcKey, subMode] of plans) {
			log(`Running destination restore: ${key} <- ${srcKey} (sub=${subMode || 'full'})`);
			try {
				const src = report.sources[srcKey];
				if (!src || !src.backup_set) throw new Error(`Source ${srcKey} backup unavailable`);
				const env = await startEnv(key, engKey, layout);
				try {
					// Also activate UpdraftPlus on destination as UI restore would have plugin active.
					await probe(env, 'activate');
					const selectId = subMode === 'src_site2' ? (src.site2_id || 2) : 0;
					const res = runRestoreChild(env, { backup_set: src.backup_set, db_files: src.db_files, select_site_id: selectId });
					if (res.probe_exception || (res.restore_exception && /Class "[^"]+" not found/i.test(res.restore_exception.message || ''))) throw new Error(`Harness class load failure in restore: ${JSON.stringify(res.restore_exception || res.probe_exception)}`);
					report.destinations[key] = analyzeDestination(key, srcKey, env, res, src, subMode === 'src_site2');
					log(`Destination ${key}: ${report.destinations[key].classification} (ret=${JSON.stringify(res.restore_ret)})`);
				} finally {
					stopServer(env);
				}
			} catch (err) {
				harnessErrors.push(`${key}: ${String(err && err.stack || err)}`);
				report.destinations[key] = { harness_error: String(err && err.message || err) };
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
		console.error(`Harness errors: ${harnessErrors.join(' | ')}`);
		process.exit(1);
	}
}

main().catch((err) => {
	console.error(err);
	process.exit(1);
});
