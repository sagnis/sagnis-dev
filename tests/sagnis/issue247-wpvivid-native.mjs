#!/usr/bin/env node
/**
 * Native MySQL/MariaDB verification of WPvivid 0.9.141 free — Sagnis #247.
 * Drives real WPvivid backup, restore, and staging classes in isolated child PHP
 * processes (survives plugin die()/exit) and verifies via direct mysqli snapshots
 * plus a post-operation WP bootstrap switch/login probe.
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
const reportPath = getOpt('report', '/tmp/issue247-native-report.json');
const WPV_VERSION = '0.9.141';
const ADMIN_PASS = 'AdminPass-12345678';
const log = (m) => console.log(`[issue247] ${m}`);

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

function runPhpFile(file, cwd, extraEnv = {}, timeout = 120000) {
	const r = spawnSync('php', [file], { cwd, encoding: 'utf8', env: { ...process.env, ...extraEnv }, maxBuffer: 32 * 1024 * 1024, timeout });
	return { status: r.status, signal: r.signal || null, stdout: r.stdout || '', stderr: r.stderr || '' };
}

function runChild(env, payload, label, tokenSuffix = '') {
	const pf = path.join(env.envDir, `payload-${label}.json`);
	const rf = path.join(env.envDir, `result-${label}-${Date.now()}-${crypto.randomBytes(3).toString('hex')}.json`);
	fs.writeFileSync(pf, JSON.stringify(payload));
	const r = runPhpFile(path.join(__dirname, 'issue247-child.php'), env.wpDir, {
		S247_WPDIR: env.wpDir,
		S247_PAYLOAD_FILE: pf,
		S247_RESULT_FILE: rf,
		S247_TOKEN_FILE: path.join(env.envDir, `restore-token${tokenSuffix}.txt`),
		S247_HTTP_HOST: 'localhost',
	}, 420000);
	let res = {};
	if (fs.existsSync(rf)) {
		try { res = JSON.parse(fs.readFileSync(rf, 'utf8')); } catch (e) { res = { result_parse_error: e.message }; }
	}
	res.stage = res.stage || (res.state && res.state.stage) || null;
	res._stdout_tail = String(r.stdout || '').slice(-800);
	res._child_exit = r.status;
	res._child_signal = r.signal;
	res._stderr_tail = (r.stderr || '').slice(-1500);
	return res;
}

async function main() {
	const cacheDir = path.join(os.tmpdir(), 'sagnis-plugins-cache');
	fs.mkdirSync(cacheDir, { recursive: true });
	const wpvZip = path.join(cacheDir, `wpvivid-backuprestore.${WPV_VERSION}.zip`);
	if (!fs.existsSync(wpvZip)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', `https://downloads.wordpress.org/plugin/wpvivid-backuprestore.${WPV_VERSION}.zip`, '-o', wpvZip]);
	}
	const wpvSha = crypto.createHash('sha256').update(fs.readFileSync(wpvZip)).digest('hex');

	const startedContainers = [];
	const cleanup = () => {
		for (const c of startedContainers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} }
	};
	process.on('SIGINT', () => { cleanup(); process.exit(130); });
	process.on('SIGTERM', () => { cleanup(); process.exit(143); });

	const engines = {};
	for (const spec of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
		const port = await findFreePort();
		const name = `s247-${spec.key}-${process.pid}`;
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

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's247-native-'));
	const runTag = crypto.randomBytes(4).toString('hex');
	const report = {
		ticket: 247,
		started_at: new Date().toISOString(),
		product: { name: 'WPvivid Backup & Migration', version: WPV_VERSION, edition: 'Free (WordPress.org zip)', zip_sha256: wpvSha },
		php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		engines: Object.fromEntries(Object.entries(engines).map(([k, v]) => [k, { version: v.version, image: v.image }])),
		environments: {},
		backups: {},
		restores: {},
		staging: {},
	};

	function mysqliSnapshot(env) {
		const baseQ = { host: env.eng.host, port: env.eng.port, user: env.eng.user, password: env.eng.password, action: 'scalar', db: env.dbName };
		const tables = dbAdmin({ ...baseQ, action: 'tables', schemas: [env.dbName] })[env.dbName] || [];
		const out = { tables, options: {}, posts: {}, plugin_tables: {}, cap_keys: [], blogs: [] };
		if (tables.includes('wp_blogs')) out.blogs = dbAdmin({ ...baseQ, sql: 'SELECT blog_id, domain, path FROM wp_blogs ORDER BY blog_id' }).rows || [];
		for (const t of tables) {
			if (/(^|_)posts$/.test(t)) {
				const titles = (dbAdmin({ ...baseQ, sql: `SELECT post_title FROM \`${t}\` WHERE post_title LIKE 'WPV_%POST' ORDER BY post_title` }).rows || []).map((r) => r.post_title);
				const att = dbAdmin({ ...baseQ, sql: `SELECT COUNT(*) AS c FROM \`${t}\` WHERE post_type='attachment' AND post_status='inherit'` }).rows[0];
				if (titles.length || Number(att.c) > 0) out.posts[t] = { titles, attachments: Number(att.c) };
			} else if (/(^|_)options$/.test(t)) {
				const rows = dbAdmin({ ...baseQ, sql: `SELECT option_name, option_value FROM \`${t}\` WHERE option_name IN ('home','siteurl','wpv_urls','blogname')` }).rows || [];
				if (rows.length) {
					const m = {};
					for (const r of rows) m[r.option_name] = r.option_value;
					out.options[t] = m;
				}
			} else if (t.includes('wpv_plugin_table')) {
				out.plugin_tables[t] = (dbAdmin({ ...baseQ, sql: `SELECT marker FROM \`${t}\` ORDER BY id` }).rows || []).map((r) => r.marker);
			}
		}
		const um = tables.filter((t) => /(^|_)usermeta$/.test(t))[0];
		if (um) out.cap_keys = (dbAdmin({ ...baseQ, sql: `SELECT DISTINCT meta_key FROM \`${um}\` WHERE meta_key LIKE '%capabilities' ORDER BY meta_key` }).rows || []).map((r) => r.meta_key);
		return out;
	}

	function verifyWpBehavior(env, label) {
		const maint = path.join(env.wpDir, '.maintenance');
		const maintBefore = fs.existsSync(maint);
		if (maintBefore) fs.unlinkSync(maint);
		const vf = path.join(env.envDir, `verify-${label}.php`);
		fs.writeFileSync(vf, `<?php
try {
	$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['SERVER_NAME'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['SERVER_PORT'] = '80'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	require '${env.wpDir}/wp-load.php';
	require_once ABSPATH . 'wp-admin/includes/plugin.php';
	$caller_blog = get_current_blog_id();
	$out = array('caller_blog_at_start' => $caller_blog, 'sites' => array(), 'plugins_active' => (array) get_option('active_plugins', array()));
	$auth = wp_authenticate('admin', '${ADMIN_PASS}');
	$out['admin_auth_ok'] = !is_wp_error($auth);
	$site_ids = is_multisite() ? array_map('intval', get_sites(array('fields' => 'ids', 'number' => 0))) : array(1);
	foreach ($site_ids as $sid) {
		if (is_multisite()) switch_to_blog($sid);
		$out['sites'][$sid] = array('blog_id' => get_current_blog_id(), 'prefix' => $GLOBALS['wpdb']->prefix, 'home' => home_url(), 'siteurl' => site_url(), 'posts_marker_count' => (int) $GLOBALS['wpdb']->get_var("SELECT COUNT(*) FROM {$GLOBALS['wpdb']->posts} WHERE post_title LIKE 'WPV_%POST'"));
		if (is_multisite()) restore_current_blog();
	}
	$out['blog_id_at_end'] = get_current_blog_id();
	$out['blog_restored'] = (get_current_blog_id() === $caller_blog) && (!is_multisite() || !ms_is_switched());
	echo 'WPVERIFY:' . json_encode($out);
} catch (Throwable $e) {
	echo 'WPVERIFY:' . json_encode(array('error' => $e->getMessage(), 'line' => $e->getLine()));
}
`);
		const r = runPhpFile(vf, env.wpDir, {}, 120000);
		const line = (r.stdout || '').split('\n').filter((l) => l.includes('WPVERIFY:')).pop();
		let parsed = null;
		if (line) {
			try { parsed = JSON.parse(line.slice(line.indexOf('WPVERIFY:') + 9).trim()); } catch {}
		}
		return { maintenance_file_existed_before_verify: maintBefore, exit_code: r.status, result: parsed, stderr_tail: r.stderr.slice(-300), stdout_tail: r.stdout.slice(-300) };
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
} catch ( Throwable $e ) { echo 'FATAL_MSG:' . $e->getMessage(); exit(2); }
`);
		const r = runPhpFile(f, env.wpDir);
		const m = r.stdout.match(/SITE_ID=(\d+)/);
		if (!m) throw new Error(`createSiteOn failed: ${r.stderr}\n${r.stdout.slice(-500)}`);
		return Number(m[1]);
	}

	async function seedSite(env, blogId, tag) {
		const f = path.join(env.envDir, `seed-${tag}.php`);
		fs.writeFileSync(f, `<?php
try {
	$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['SERVER_NAME'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['SERVER_PORT'] = '80'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	require '${env.wpDir}/wp-load.php';
	global $wpdb;
	$bid = ${blogId}; $tag = '${tag}';
	if ($bid !== 1) switch_to_blog($bid);
	$url = untrailingslashit(home_url());
	$up = wp_upload_dir();
	$rel = '2026/12/wpv-' . $tag . '.jpg';
	$fp = trailingslashit($up['basedir']) . $rel;
	wp_mkdir_p(dirname($fp));
	file_put_contents($fp, 'WPV-IMG-' . $tag);
	$pid = wp_insert_post(array('post_title' => 'WPV_' . $tag . '_POST', 'post_content' => 'Body ' . $url . ' media ' . trailingslashit($up['baseurl']) . $rel, 'post_status' => 'publish', 'post_author' => 1, 'post_type' => 'post'));
	$aid = wp_insert_post(array('post_title' => 'WPV_MEDIA_' . $tag, 'post_status' => 'inherit', 'post_type' => 'attachment', 'guid' => trailingslashit($up['baseurl']) . $rel, 'post_parent' => $pid, 'post_mime_type' => 'image/jpeg'));
	update_post_meta($aid, '_wp_attached_file', $rel);
	update_option('wpv_urls', array('url' => home_url(), 'media' => site_url('/wp-content/uploads/2026/12/wpv.jpg'), 'nested' => array('s' => site_url('/'))), false);
	$tbl = $wpdb->prefix . 'wpv_plugin_table';
	$wpdb->query("CREATE TABLE IF NOT EXISTS \`{$tbl}\` (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, marker VARCHAR(100) NOT NULL)");
	$wpdb->insert($tbl, array('marker' => 'wpv-' . $tag . '-row'));
	$login = 'wpveditor' . $bid;
	$uid = username_exists($login);
	if (!$uid) $uid = wpmu_create_user($login, wp_generate_password(12, false), $login . '@example.test');
	if ($uid && !is_wp_error($uid)) {
		add_user_to_blog($bid, (int) $uid, 'editor');
		$u = new WP_User((int) $uid);
		$u->set_role('editor');
	}
	if ($bid !== 1) restore_current_blog();
	echo 'SEED_OK';
} catch (Throwable $e) { echo 'SEED_ERR:' . $e->getMessage(); exit(2); }
`);
		const r = runPhpFile(f, env.wpDir);
		if (!r.stdout.includes('SEED_OK')) throw new Error(`seedSite failed: ${r.stdout.slice(-400)} ${r.stderr.slice(-300)}`);
	}

	async function startEnv(key, engineKey, layout, opts = {}) {
		const eng = engines[engineKey];
		const dbName = `s247_${runTag}_${key}`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'drop_db', name: dbName });
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: dbName });
		const envDir = path.join(workRoot, key);
		fs.mkdirSync(envDir, { recursive: true });
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', envDir], { stdio: ['ignore', 'pipe', 'pipe'] });
		const wpDir = path.join(envDir, 'wordpress');
		execFileSync('unzip', ['-q', '-o', wpvZip, '-d', path.join(wpDir, 'wp-content', 'plugins')], { stdio: ['ignore', 'pipe', 'pipe'] });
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
wp_install('Legacy WPV247', 'admin', 'admin@example.test', 1, '', '${ADMIN_PASS}', 'en_US');
update_option('home', 'http://localhost');
update_option('siteurl', 'http://localhost');
install_network();
populate_network(1, 'localhost', 'admin@example.test', 'Legacy WPV247', '/', false);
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
					body: new URLSearchParams({ weblog_title: `WPV ${key}`, user_name: 'admin', admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS, admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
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

		fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's247-offline.php'), `<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array('content-type'=>'application/json'),'body'=>wp_json_encode(array('plugins'=>array(),'themes'=>array(),'no_update'=>array(),'translations'=>array(),'offers'=>array())),'cookies'=>array());
}, 999, 3);
`);

		const env = { key, eng, engineKey, layout, envDir, wpDir, mainUrl: 'http://localhost', dbName, noUrl: true };
		const act = activatePlugin(env, 'wpvivid-backuprestore', false);
		const chk = spawnSync(process.env.WP_CLI_BIN || 'wp', ['eval', 'echo defined("WPVIVID_PLUGIN_DIR") ? "WPV_OK" : "WPV_MISSING";', `--path=${wpDir}`, '--no-color'], { cwd: wpDir, encoding: 'utf8', timeout: 60000, env: { ...process.env, HOME: envDir } });
		report.environments[key] = { layout, engine: eng.version, plugin_activate: act, plugin_constant_check: (chk.stdout || '').trim(), plugin_constant_stderr: (chk.stderr || '').slice(-300) };
		if (act.code !== 0 || !(chk.stdout || '').includes('WPV_OK')) {
			throw new Error(`WPvivid plugin not active/loaded on ${key}: ${JSON.stringify(report.environments[key])}`);
		}
		return env;
	}

	// Use env WP_CLI_BIN wrapper for plugin activation (wp may not be on PATH).
	function activatePlugin(env, slug, network = false) {
		const cli = process.env.WP_CLI_BIN || 'wp';
		const args = ['plugin', 'activate', slug, `--path=${env.wpDir}`, '--no-color'];
		if (network) args.push('--network');
		const r = spawnSync(cli, args, { cwd: env.wpDir, encoding: 'utf8', timeout: 120000, env: { ...process.env, HOME: env.envDir, WP_CLI_PACKAGES_DIR: path.join(env.envDir, 'no-pkgs') } });
		return { code: r.status, stderr: (r.stderr || '').slice(-400), stdout: (r.stdout || '').slice(-300) };
	}

	function inspectBackupSqlTables(backupDirAbs) {
		if (!backupDirAbs || !fs.existsSync(backupDirAbs)) return { zips: [], sql_tables_by_zip: {} };
		const found = [];
		const walk = (d) => {
			for (const e of fs.readdirSync(d, { withFileTypes: true })) {
				const p = path.join(d, e.name);
				if (e.isDirectory()) walk(p);
				else if (e.name.endsWith('.zip')) found.push(p);
			}
		};
		walk(backupDirAbs);
		const sqlTables = {};
		let zi = 0;
		for (const z of found) {
			const tmp = path.join(path.dirname(backupDirAbs), `zsql-${zi++}-${crypto.randomBytes(2).toString('hex')}`);
			fs.mkdirSync(tmp, { recursive: true });
			try { execFileSync('unzip', ['-q', '-o', z, '-d', tmp], { stdio: ['ignore', 'pipe', 'pipe'] }); } catch {}
			// Also unpack any nested zip archives (merged _backup_all.zip contains child zips).
			const innerZips = [];
			const walkInZip = (d) => {
				for (const e of fs.readdirSync(d, { withFileTypes: true })) {
					const p = path.join(d, e.name);
					if (e.isDirectory()) walkInZip(p);
					else if (e.name.endsWith('.zip')) innerZips.push(p);
				}
			};
			walkInZip(tmp);
			let k = 0;
			for (const iz of innerZips) {
				const itmp = path.join(tmp, `inner-${k++}`);
				fs.mkdirSync(itmp, { recursive: true });
				try { execFileSync('unzip', ['-q', '-o', iz, '-d', itmp], { stdio: ['ignore', 'pipe', 'pipe'] }); } catch {}
			}
			const sqlFiles = [];
			const walkSql = (d) => {
				for (const e of fs.readdirSync(d, { withFileTypes: true })) {
					const p = path.join(d, e.name);
					if (e.isDirectory()) walkSql(p);
					else if (e.name.endsWith('.sql')) sqlFiles.push(p);
				}
			};
			walkSql(tmp);
			const tables = new Set();
			for (const sf of sqlFiles) {
				const txt = fs.readFileSync(sf, 'utf8');
				for (const m of txt.matchAll(/CREATE TABLE (?:IF NOT EXISTS )?`([^`]+)`/gi)) tables.add(m[1]);
			}
			sqlTables[path.relative(backupDirAbs, z)] = { size: fs.statSync(z).size, table_count: tables.size, tables: Array.from(tables) };
		}
		return { zips: found.map((f) => path.basename(f)), sql_tables_by_zip: sqlTables };
	}

	try {
		// Sources.
		const srcLegacy = await startEnv('src-legacy', 'mysql', 'legacy');
		srcLegacy.site2_id = await createSiteOn(srcLegacy, '/sub2/');
		await seedSite(srcLegacy, 1, 'leg1');
		await seedSite(srcLegacy, 2, 'leg2');

		const srcPadded = await startEnv('src-padded', 'mysql', 'fresh');
		srcPadded.site2_id = await createSiteOn(srcPadded, '/sub2/');
		await seedSite(srcPadded, 1, 'pad1');
		await seedSite(srcPadded, 2, 'pad2');

		// Change source domain/paths before backup so restores exercise changed domain/path rewriting.
		for (const [env, s2path] of [[srcLegacy, '/sub2'], [srcPadded, '/sub2']]) {
			const mf = path.join(env.envDir, 'set-source-domain.php');
			fs.writeFileSync(mf, `<?php
$_SERVER['HTTP_HOST'] = 'localhost'; $_SERVER['SERVER_NAME'] = 'localhost'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['SERVER_PORT'] = '80';
require '${env.wpDir}/wp-load.php';
global $wpdb;
switch_to_blog(1);
update_option('home', 'http://old-src.test');
update_option('siteurl', 'http://old-src.test');
update_option('wpv_urls', array('url' => 'http://old-src.test', 'media' => 'http://old-src.test/wp-content/uploads/2026/12/wpv.jpg', 'nested' => array('s' => 'http://old-src.test/')), false);
restore_current_blog();
switch_to_blog(2);
update_option('home', 'http://old-src.test${s2path}');
update_option('siteurl', 'http://old-src.test${s2path}');
update_option('wpv_urls', array('url' => 'http://old-src.test${s2path}', 'media' => 'http://old-src.test${s2path}/wp-content/uploads/2026/12/wpv.jpg', 'nested' => array('s' => 'http://old-src.test${s2path}/')), false);
restore_current_blog();
wp_cache_flush();
echo 'DOMAIN_SET_OK';
`);
			const r = runPhpFile(mf, env.wpDir);
			if (!r.stdout.includes('DOMAIN_SET_OK')) throw new Error(`Source domain change failed: ${r.stdout} ${r.stderr}`);
		}

		// Backups.
		const backupSpecs = [
			['bkp-legacy-full', srcLegacy, 'files+db'],
			['bkp-legacy-db', srcLegacy, 'db'],
			['bkp-padded-full', srcPadded, 'files+db'],
			['bkp-padded-db', srcPadded, 'db'],
		];
		const bkps = {};
		for (const [key, env, mode] of backupSpecs) {
			log(`Running backup ${key} (${mode})`);
			const res = runChild(env, { action: 'backup', backup_files: mode }, key);
			const dirAbs = res.task_options_dir || '';
			const zinfo = inspectBackupSqlTables(dirAbs);
			const entry = {
				source_layout: env.layout,
				engine: env.eng.version,
				mode,
				child_exit: res._child_exit,
				stage: res.stage,
				stdout_tail: res._stdout_tail,
				completed_without_exit: res.completed_without_exit || false,
				backup_ret: res.backup_ret || null,
				pre_result: res.pre_result || null,
				caught_exception: res.caught_exception || null,
				last_php_error: res.last_php_error || null,
				task_id: res.task_id || null,
				backup_item_present: !!res.backup_item,
				backup_dir_rel: res.task_options_backup_dir || null,
				backup_dir_abs: dirAbs,
				sql_tables_summary: Object.fromEntries(Object.entries(zinfo.sql_tables_by_zip).map(([k, v]) => [k, { size: v.size, table_count: v.table_count }])),
				_zinfo_full: zinfo,
			};
			const allSqlTables = [...new Set(Object.values(zinfo.sql_tables_by_zip).flatMap((v) => v.tables))];
			entry.sql_tables_total_unique = allSqlTables.length;
			const expP1 = env.layout === 'fresh' ? 'wp_00001_' : 'wp_';
			const expP2 = env.layout === 'fresh' ? 'wp_00002_' : 'wp_2_';
			entry.has_site1_posts = allSqlTables.includes(`${expP1}posts`);
			entry.has_site2_posts = allSqlTables.includes(`${expP2}posts`);
			entry.has_global_blogs = allSqlTables.includes('wp_blogs');
			entry.has_plugin_tables = allSqlTables.some((t) => t.includes('wpv_plugin_table'));
			const okBackup = entry.completed_without_exit && entry.backup_item_present && entry.has_site1_posts && entry.has_site2_posts;
			entry.classification = okBackup ? 'verified_compatible' : 'confirmed_blocking_defect';
			bkps[key] = { entry, task_id: res.task_id || null, item: res.backup_item || null, dir_abs: dirAbs, rel_dir: res.task_options_backup_dir || 'wpvividbackups', env, all_sql_tables: allSqlTables };
			report.backups[key] = entry;
			log(`${key}: ${entry.classification} (task=${entry.task_id}, uniqueTables=${allSqlTables.length})`);
		}

		function transferBackupToDest(bkpKey, destEnv, label) {
			const src = bkps[bkpKey];
			if (!src || !src.item || !src.dir_abs || !fs.existsSync(src.dir_abs)) {
				return { transfer_ok: false, reason: `Source backup ${bkpKey} unavailable (item=${!!(src && src.item)}, dir=${src && src.dir_abs})` };
			}
			const destAbs = path.join(destEnv.wpDir, 'wp-content', src.rel_dir);
			fs.mkdirSync(destAbs, { recursive: true });
			for (const name of fs.readdirSync(src.dir_abs)) {
				fs.cpSync(path.join(src.dir_abs, name), path.join(destAbs, name), { recursive: true });
			}
			const reg = runChild(destEnv, { action: 'register_backup', backup_id: src.task_id, backup_item: src.item, backup_rel_dir: src.rel_dir }, `${label}-reg`);
			reg.transfer_ok = reg.registered_lookup_ok === true;
			return reg;
		}

		function srcBackupId(k) { return bkps[k].task_id; }

		// Full network restores.
		const fullRestores = [
			['full-restore-legacy-to-legacy', 'bkp-legacy-full', 'full-leg-to-leg', 'legacy', 'mysql'],
			['full-restore-padded-to-padded', 'bkp-padded-full', 'full-pad-to-pad', 'fresh', 'mysql'],
			['full-restore-padded-to-padded-mariadb', 'bkp-padded-full', 'full-pad-to-pad-mdb', 'fresh', 'mariadb'],
		];
		for (const [key, bkpKey, label, layout, engKey] of fullRestores) {
			log(`Running restore ${key}`);
			const destEnv = await startEnv(label, engKey, layout);
			// Fresh destination has blog 1 only initially; full network restore brings source wp_blogs/posts tables.
			const tr = transferBackupToDest(bkpKey, destEnv, key);
			if (!tr.transfer_ok) { report.restores[key] = { classification: 'inconclusive', harness_note: 'Backup unavailable for transfer', transfer: tr }; continue; }
			const before = mysqliSnapshot(destEnv);
			const res = runChild(destEnv, { action: 'restore', backup_id: srcBackupId(bkpKey), restore_options: { databases: {} }, finish: true }, key);
			const after = mysqliSnapshot(destEnv);
			const wpVer = verifyWpBehavior(destEnv, key);

			// Expected prefixes on destination layout.
			const p1 = layout === 'fresh' ? 'wp_00001_' : 'wp_';
			const p2 = layout === 'fresh' ? 'wp_00002_' : 'wp_2_';
			const isLegacyBkp = bkpKey.startsWith('bkp-legacy');
			const marker1 = isLegacyBkp ? 'WPV_leg1_POST' : 'WPV_pad1_POST';
			const marker2 = isLegacyBkp ? 'WPV_leg2_POST' : 'WPV_pad2_POST';
			const p1Titles = after.posts[`${p1}posts`] ? after.posts[`${p1}posts`].titles : [];
			const p2Titles = after.posts[`${p2}posts`] ? after.posts[`${p2}posts`].titles : [];
			const p1Home = after.options[`${p1}options`] ? after.options[`${p1}options`].home : null;
			const p2Home = after.options[`${p2}options`] ? after.options[`${p2}options`].home : null;
			const p1Pl = after.plugin_tables[`${p1}wpv_plugin_table`] || [];
			const p2Pl = after.plugin_tables[`${p2}wpv_plugin_table`] || [];

			const checks = [
				{ label: `Site 1 marker post in ${p1}posts`, pass: p1Titles.includes(marker1), actual: p1Titles },
				{ label: `Site 2 marker post in ${p2}posts`, pass: p2Titles.includes(marker2), actual: p2Titles },
				{ label: `Plugin table rows restored (${p1} and ${p2} plugin tables)`, pass: p1Pl.length > 0 && p2Pl.length > 0, p1Pl, p2Pl },
				{ label: `Site 1 home rewritten to destination (no old-src.test)`, pass: typeof p1Home === 'string' && p1Home.includes('localhost') && !p1Home.includes('old-src.test'), actual: p1Home },
				{ label: `Site 2 home rewritten to destination path /sub2 (no old-src.test)`, pass: typeof p2Home === 'string' && p2Home.includes('localhost/sub2') && !p2Home.includes('old-src.test'), actual: p2Home },
				{ label: `Capability meta keys match layout`, pass: after.cap_keys.includes(`${p1}capabilities`) || (after.cap_keys.includes('wp_capabilities') && layout === 'legacy'), cap_keys: after.cap_keys },
				{ label: `WP post-restore bootstrap works & admin login OK`, pass: !!(wpVer.result && wpVer.result.admin_auth_ok), wpVer: wpVer.result },
			];
			report.restores[key] = {
				mode: 'full network restore (files+db)',
				source_backup: bkpKey,
				source_layout: isLegacyBkp ? 'legacy' : 'fresh',
				dest_layout: layout,
				dest_engine: destEnv.eng.version,
				child_exit: res._child_exit,
				stage: res.stage,
				stdout_tail: res._stdout_tail,
				caught_exception: res.caught_exception || null,
				last_php_error: res.last_php_error || null,
				restore_task_snapshot: res.restore_task_snapshot || null,
				restore_stalled: res.restore_stalled || null,
				all_subtasks_finished: res.all_subtasks_finished_before_finish || false,
				last_do_restore_ret: res.last_do_restore_ret || null,
				blogs_before: before.blogs,
				blogs_after: after.blogs,
				options_after: after.options,
				cap_keys_after: after.cap_keys,
				posts_after: after.posts,
				wp_behavior_verify: wpVer,
				checks,
				failed_checks: checks.filter((c) => !c.pass).map((c) => c.label),
				classification: checks.every((c) => c.pass) ? 'verified_compatible' : 'confirmed_blocking_defect',
			};
			log(`Restore ${key}: ${report.restores[key].classification}`);
		}


		// Subsite restores (DB-only backups into existing site 2 with overwrite_site target resolution).
		const subRestores = [
			['subsite-restore-legacy-to-legacy', 'bkp-legacy-db', 'sub-leg-to-leg', 'legacy', 'mysql'],
			['subsite-restore-legacy-to-padded-mariadb', 'bkp-legacy-db', 'sub-leg-to-pad-mdb', 'fresh', 'mariadb'],
			['subsite-restore-padded-to-padded', 'bkp-padded-db', 'sub-pad-to-pad', 'fresh', 'mysql'],
			['subsite-restore-padded-to-legacy', 'bkp-padded-db', 'sub-pad-to-leg', 'legacy', 'mysql'],
		];
		for (const [key, bkpKey, label, layout, engKey] of subRestores) {
			log(`Running subsite restore ${key}`);
			const destEnv = await startEnv(label, engKey, layout);
			destEnv.site2_id = await createSiteOn(destEnv, '/sub2/');
			const tr = transferBackupToDest(bkpKey, destEnv, key);
			if (!tr.transfer_ok) { report.restores[key] = { classification: 'inconclusive', harness_note: 'Backup unavailable for transfer', transfer: tr }; continue; }
			const isLegacyBkp = bkpKey.startsWith('bkp-legacy');
			const srcPrefix = isLegacyBkp ? 'wp_2_' : 'wp_00002_';
			const expDstPrefix = layout === 'fresh' ? 'wp_00002_' : 'wp_2_';
			const marker2 = isLegacyBkp ? 'WPV_leg2_POST' : 'WPV_pad2_POST';

			// Pass full DB restore options for subsite restore: is_mu + site_id + overwrite to site 2.
			// Note Restore_DB_2 reads option['site_id'] from sub_task options — put options directly on restore_options['databases'].
			const ro = {
				databases: {
					is_mu: 1,
					site_id: 2,
					base_prefix: isLegacyBkp ? 'wp_' : 'wp_',
					blog_prefix: srcPrefix,
					site_url: 'http://old-src.test/sub2',
					home_url: 'http://old-src.test/sub2',
					overwrite: 1,
					overwrite_site: destEnv.site2_id,
				},
			};
			const before = mysqliSnapshot(destEnv);
			const res = runChild(destEnv, { action: 'restore', backup_id: srcBackupId(bkpKey), restore_options: ro, finish: true }, key, `-${key}`);
			const after = mysqliSnapshot(destEnv);
			const wpVer = verifyWpBehavior(destEnv, key);

			const p2Titles = after.posts[`${expDstPrefix}posts`] ? after.posts[`${expDstPrefix}posts`].titles : [];
			const p1Titles = after.posts[`${layout === 'fresh' ? 'wp_00001_' : 'wp_'}posts`] ? after.posts[`${layout === 'fresh' ? 'wp_00001_' : 'wp_'}posts`].titles : [];
			const p2Home = after.options[`${expDstPrefix}options`] ? after.options[`${expDstPrefix}options`].home : null;
			const p2Pl = after.plugin_tables[`${expDstPrefix}wpv_plugin_table`] || [];
			const capKeyOk = after.cap_keys.includes(`${expDstPrefix}capabilities`);
			const strayPostsTables = Object.keys(after.posts).filter((t) => t !== `${expDstPrefix}posts` && !(before.posts[t]));

			const checks = [
				{ label: `Site 2 marker post in expected ${expDstPrefix}posts`, pass: p2Titles.includes(marker2), actual: p2Titles },
				{ label: `Site 1 posts table unaffected by subsite restore`, pass: p1Titles.length === 0, actual: p1Titles },
				{ label: `Plugin-owned row in ${expDstPrefix}wpv_plugin_table`, pass: p2Pl.length > 0, actual: p2Pl },
				{ label: `Site 2 home rewritten to http://localhost/sub2`, pass: typeof p2Home === 'string' && p2Home.replace(/\/+$/, '') === 'http://localhost/sub2', actual: p2Home },
				{ label: `Role capability meta key ${expDstPrefix}capabilities present in usermeta`, pass: capKeyOk, cap_keys: after.cap_keys },
				{ label: `WP post-restore bootstrap works & admin login OK`, pass: !!(wpVer.result && wpVer.result.admin_auth_ok), wpVer: wpVer.result },
			];
			report.restores[key] = {
				mode: 'subsite restore (database-only backup into existing site 2)',
				source_backup: bkpKey,
				source_layout: isLegacyBkp ? 'legacy' : 'fresh',
				source_blog_prefix: srcPrefix,
				dest_layout: layout,
				dest_engine: destEnv.eng.version,
				target_blog_id: destEnv.site2_id,
				expected_dest_prefix: expDstPrefix,
				child_exit: res._child_exit,
				stage: res.stage,
				stdout_tail: res._stdout_tail,
				caught_exception: res.caught_exception || null,
				restore_task_snapshot: res.restore_task_snapshot || null,
				restore_stalled: res.restore_stalled || null,
				blogs_after: after.blogs,
				posts_after: after.posts,
				stray_new_posts_tables_with_data: strayPostsTables,
				options_after: after.options,
				cap_keys_after: after.cap_keys,
				plugin_tables_after: after.plugin_tables,
				wp_behavior_verify: wpVer,
				checks,
				failed_checks: checks.filter((c) => !c.pass).map((c) => c.label),
				classification: checks.every((c) => c.pass) ? 'verified_compatible' : 'confirmed_blocking_defect',
			};
			log(`Subsite restore ${key}: ${report.restores[key].classification}`);
		}

		// Staging creation on legacy and padded.
		for (const [key, engKey, layout, tprefix] of [
			['staging-create-legacy', 'mysql', 'legacy', 'wpvstgleg_'],
			['staging-create-padded', 'mysql', 'fresh', 'wpvstgpad_'],
			['staging-create-padded-mariadb', 'mariadb', 'fresh', 'wpvstgpm_'],
		]) {
			log(`Running ${key}`);
			const env = await startEnv(key, engKey, layout);
			env.site2_id = await createSiteOn(env, '/sub2/');
			await seedSite(env, 1, layout === 'legacy' ? 'leg1' : 'pad1');
			await seedSite(env, 2, layout === 'legacy' ? 'leg2' : 'pad2');

			const beforeLive = mysqliSnapshot(env);
			let res = runChild(env, { action: 'staging', path: 'wpv-stg-dir', table_prefix: tprefix }, `${key}-1`);
			let attempts = 1;
			while (res.staging_task_status_end && !['completed', 'error'].includes(res.staging_task_status_end.str) && !res.caught_exception && attempts < 5) {
				attempts++;
				res = runChild(env, { action: 'staging', resume: true, path: 'wpv-stg-dir', table_prefix: tprefix }, `${key}-${attempts}`);
			}
			// Inspect staging tables (mysqli direct).
			const baseQ = { host: env.eng.host, port: env.eng.port, user: env.eng.user, password: env.eng.password, action: 'scalar', db: env.dbName };
			const allTables = dbAdmin({ ...baseQ, action: 'tables', schemas: [env.dbName] })[env.dbName] || [];
			const stgTables = allTables.filter((t) => t.startsWith(tprefix));
			const stgOptionsRows = stgTables.filter((t) => t.endsWith('_options') || t.endsWith('options')).map((t) => {
				const rows = dbAdmin({ ...baseQ, sql: `SELECT option_name, option_value FROM \`${t}\` WHERE option_name IN ('home','siteurl')` }).rows || [];
				return { table: t, opts: Object.fromEntries(rows.map((r) => [r.option_name, r.option_value])) };
			});
			const stgPosts = stgTables.filter((t) => t.endsWith('posts')).map((t) => {
				const rows = dbAdmin({ ...baseQ, sql: `SELECT post_title FROM \`${t}\` WHERE post_title LIKE 'WPV_%POST'` }).rows || [];
				return { table: t, titles: rows.map((r) => r.post_title) };
			});
			const afterLive = mysqliSnapshot(env);
			const stgConfigFile = path.join(env.wpDir, 'wpv-stg-dir', 'wp-config.php');
			const stgDirCreated = fs.existsSync(stgConfigFile);
			let stgConfigPrefix = null;
			if (stgDirCreated) {
				const m = fs.readFileSync(stgConfigFile, 'utf8').match(/\$table_prefix\s*=\s*['"]([^'"]+)['"]/);
				stgConfigPrefix = m ? m[1] : null;
			}
			const stripStg = (snapObj) => Object.fromEntries(Object.entries(snapObj || {}).filter(([t]) => !t.startsWith(tprefix)));
			const livePostsUnchanged = JSON.stringify(stripStg(afterLive.posts)) === JSON.stringify(stripStg(beforeLive.posts));
			const livePlUnchanged = JSON.stringify(stripStg(afterLive.plugin_tables)) === JSON.stringify(stripStg(beforeLive.plugin_tables));

			// Check push methods presence in free class.
			const pushProbeFile = path.join(env.envDir, 'check-push-methods.php');
			fs.writeFileSync(pushProbeFile, `<?php
$_SERVER['HTTP_HOST']='localhost'; $_SERVER['REQUEST_URI']='/'; $_SERVER['SERVER_PORT']='80';
require '${env.wpDir}/wp-load.php';
if (!class_exists('WPvivid_Staging_Free')) require_once WPVIVID_PLUGIN_DIR . '/includes/staging/class-wpvivid-staging.php';
$all = get_class_methods('WPvivid_Staging_Free');
$pushLike = array_values(array_filter($all, function($m){ return stripos($m, 'push') !== false || stripos($m, 'copy_staging') !== false || stripos($m, 'restore_staging') !== false; }));
echo 'PUSHJSON:' . json_encode(array('push_like_methods' => $pushLike, 'has_run_staging_task' => in_array('run_staging_task', $all, true)));
`);
			const pr = runPhpFile(pushProbeFile, env.wpDir);
			const pl = (pr.stdout || '').split('\n').filter((l) => l.includes('PUSHJSON:')).pop();
			const pushInfo = pl ? JSON.parse(pl.slice(pl.indexOf('PUSHJSON:') + 'PUSHJSON:'.length).trim()) : {};

			const hasStgPosts = stgPosts.some((p) => p.titles.some((t) => t.includes('WPV_')));
			const checks = [
				{ label: 'Staging task completed without error', pass: res.staging_task_status_end && res.staging_task_status_end.str === 'completed', status: res.staging_task_status_end, caught_exception: res.caught_exception, create_result: res.create_result },
				{ label: 'Staging directory and wp-config.php created with staging table_prefix', pass: stgDirCreated && stgConfigPrefix === tprefix, dir_exists: stgDirCreated, config_prefix: stgConfigPrefix },
				{ label: 'Staging tables created with requested prefix', pass: stgTables.length > 0, stg_table_count: stgTables.length },
				{ label: 'Staging contains copied marker posts and rewritten URLs', pass: hasStgPosts && stgOptionsRows.some((o) => o.opts.home && o.opts.home.includes('localhost/wpv-stg-dir')), stg_posts: stgPosts },
				{ label: 'Live site posts and plugin tables unchanged by staging creation', pass: livePostsUnchanged && livePlUnchanged, live_posts_unchanged: livePostsUnchanged, live_plugin_unchanged: livePlUnchanged },
			];
			report.staging[key] = {
				engine: env.eng.version, layout, requested_staging_prefix: tprefix,
				attempts, slices_last_run: res.staging_slices_run, staging_task_status_end: res.staging_task_status_end || null,
				caught_exception: res.caught_exception || null, last_php_error: res.last_php_error || null,
				last_staging_slice_ret: res.last_staging_slice_ret || null,
				stg_tables_count: stgTables.length, stg_tables_sample: stgTables.slice(0, 30),
				stg_options_rows: stgOptionsRows, stg_posts_rows: stgPosts,
				stg_dir_wp_config_exists: stgDirCreated,
				stg_config_table_prefix: stgConfigPrefix,
				push_methods_in_free: pushInfo,
				push_to_live_classification: Array.isArray(pushInfo.push_like_methods) && pushInfo.push_like_methods.filter((m) => m !== 'wpvivid_get_push_staging_history').length > 0 ? 'inconclusive' : 'unsupported_path',
				checks,
				failed_checks: checks.filter((c) => !c.pass).map((c) => c.label),
				classification: checks.every((c) => c.pass) ? 'verified_compatible' : 'confirmed_blocking_defect',
			};
			log(`${key}: ${report.staging[key].classification} (stgTables=${stgTables.length})`);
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
