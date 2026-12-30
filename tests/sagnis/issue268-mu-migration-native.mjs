#!/usr/bin/env node
/**
 * Native MySQL/MariaDB verification of 10up MU Migration at upstream commit c6ab6db — Sagnis #268.
 * Runs real `wp mu-migration` commands via WP-CLI and checks physical MySQL tables via mysqli
 * plus site-level behavior via WP-CLI probes. Plugin defects are data; harness failures fail CI.
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import crypto from 'node:crypto';
import { execFileSync, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..', '..');
const args = process.argv.slice(2);
const getOpt = (n, d = '') => {
	const eq = args.find((a) => a.startsWith(`--${n}=`));
	return eq ? eq.slice(n.length + 3) : d;
};

const zipPath = path.resolve(getOpt('zip', path.join(repoRoot, 'dist', 'sagnis-test.zip')));
const reportPath = getOpt('report', '/tmp/issue268-native-report.json');
const WP_CLI_BIN = process.env.WP_CLI_BIN || getOpt('wp-cli', 'wp');
const MU_COMMIT = 'c6ab6dbd1c1eb7c472a6d8e114f4ccfe5632c664';
const WP_BASELINE_COMMIT = '790d8bafc313b3d151e7bb8f0e87749a56c2038e';
const log = (m) => console.log(`[issue268] ${m}`);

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

function ensurePristineWpSrc() {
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

function ensureMuMigrationStaging() {
	const cacheDir = path.join(os.tmpdir(), 'sagnis-plugins-cache');
	fs.mkdirSync(cacheDir, { recursive: true });
	const tgz = path.join(cacheDir, `MU-Migration-${MU_COMMIT.slice(0, 7)}.tar.gz`);
	if (!fs.existsSync(tgz)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', `https://codeload.github.com/10up/MU-Migration/tar.gz/${MU_COMMIT}`, '-o', tgz]);
	}
	const stageRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's268-mumig-src-'));
	execFileSync('tar', ['xzf', tgz, '-C', stageRoot]);
	const srcDir = path.join(stageRoot, `MU-Migration-${MU_COMMIT}`);
	// Lock pins doctrine/collections v1.5.0 (php ^7.1) which composer install rejects on PHP 8,
	// and newer Composer blocks advisories on locked symfony/process 3.4 / behat 2.5. In this temp
	// staging copy only, drop dev-only behat, disable advisory blocking, keep exact zippy 0.4.8 pin,
	// and resolve fresh dependency versions compatible with PHP 8.3.
	const composerJsonPath = path.join(srcDir, 'composer.json');
	const composerJson = JSON.parse(fs.readFileSync(composerJsonPath, 'utf8'));
	delete composerJson['require-dev'];
	composerJson.config = { ...(composerJson.config || {}), policy: { advisories: { block: false } } };
	fs.writeFileSync(composerJsonPath, JSON.stringify(composerJson, null, 2));
	if (fs.existsSync(path.join(srcDir, 'composer.lock'))) fs.unlinkSync(path.join(srcDir, 'composer.lock'));
	const comp = spawnSync('composer', ['update', '--no-dev', '-W', '--no-interaction', '--no-progress'], { cwd: srcDir, encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
	if (comp.status !== 0 || !fs.existsSync(path.join(srcDir, 'vendor', 'composer', 'installed.php'))) {
		throw new Error(`MU Migration composer update failed (status=${comp.status}): stdout=${String(comp.stdout || '').slice(-2000)} stderr=${String(comp.stderr || '').slice(-2000)}`);
	}
	const lockInfo = JSON.parse(execFileSync('php', ['-r', 'echo json_encode(require $argv[1]);', path.join(srcDir, 'vendor', 'composer', 'installed.php')], { encoding: 'utf8' }));
	const versions = {};
	for (const [k, v] of Object.entries(lockInfo.versions || {})) versions[k] = v.pretty_version || v.version;
	return { srcDir, composerExit: comp.status, composerTail: String(comp.stdout || '').slice(-2500) + '\n' + String(comp.stderr || '').slice(-1500), versions };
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
	const muStage = ensureMuMigrationStaging();
	if (muStage.composerExit !== 0) throw new Error(`Composer install for MU Migration failed: ${muStage.composerTail}`);
	log(`WP-CLI: ${execFileSync(WP_CLI_BIN, ['--version']).toString().trim()}`);
	log(`MU Migration staged (commit ${MU_COMMIT.slice(0, 7)}); zippy=${muStage.versions['alchemy/zippy']} doctrine/collections=${muStage.versions['doctrine/collections']}`);

	const pristineSrc = ensurePristineWpSrc();
	const startedContainers = [];
	const cleanup = () => {
		for (const c of startedContainers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} }
	};
	process.on('SIGINT', () => { cleanup(); process.exit(130); });
	process.on('SIGTERM', () => { cleanup(); process.exit(143); });

	const engines = {};
	for (const spec of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
		const port = await findFreePort();
		const name = `s268-${spec.key}-${process.pid}`;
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

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's268-native-'));
	const runTag = crypto.randomBytes(4).toString('hex');
	const report = {
		ticket: 268,
		started_at: new Date().toISOString(),
		product: {
			name: '10up MU Migration',
			upstream_commit: MU_COMMIT,
			version_header: '0.3.1',
			version_constant: '0.3.2',
			repository_archived: true,
			repository_archived_date: '2026-03-02',
			install_note: 'README documents `composer install`, which fails on PHP 8 because composer.lock pins doctrine/collections v1.5.0 (requires php ^7.1). Used `composer update --no-dev -W` in staging with require-dev (behat ~2.5) removed and `policy.advisories.block=false`, keeping exact alchemy/zippy 0.4.8 pin (selects doctrine/collections 1.8.0 on PHP 8).',
			zippy_version_installed: muStage.versions['alchemy/zippy'],
			doctrine_collections_installed: muStage.versions['doctrine/collections'],
		},
		engines: Object.fromEntries(Object.entries(engines).map(([k, v]) => [k, { version: v.version, image: v.image }])),
		php_version: runPhpFile('-r', workRoot, {}).status === 0 ? execFileSync('php', ['-r', 'echo PHP_VERSION;']).toString() : 'unknown',
		environments: {},
		prefix_inference: {},
		exports: {},
		imports: {},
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
		const wpOpts = { timeout: 120000 };
		if (opts.url && !env.noUrl) wpOpts.url = opts.url;
		else if (opts.url && env.noUrl && opts.forceUrl) wpOpts.url = opts.url;
		else wpOpts.noUrl = env.noUrl;
		wpOpts.env = { M268_ACTION: String(action), M268_JSON: JSON.stringify(payload || {}) };
		const r = runWp(env, ['eval-file', path.join(__dirname, 'issue268-mu-probe.php')], wpOpts);
		const line = (r.stdout + '\n' + r.stderr).split('\n').filter((l) => l.includes('M268JSON:')).pop();
		if (!line) {
			throw new Error(`Probe ${action} failed (exit ${r.code}): stderr=${r.stderr.slice(-500)} stdout=${r.stdout.slice(-500)}`);
		}
		const jsonPart = line.slice(line.indexOf('M268JSON:') + 'M268JSON:'.length).trim();
		const parsed = JSON.parse(jsonPart);
		if (parsed && parsed.exception) throw new Error(`Probe ${action} PHP exception: ${parsed.exception.message}`);
		return parsed;
	}

	function physicalInventory(env) {
		const baseQ = { host: env.eng.host, port: env.eng.port, user: env.eng.user, password: env.eng.password, action: 'scalar', db: env.dbName };
		const tables = dbAdmin({ ...baseQ, action: 'tables', schemas: [env.dbName] })[env.dbName] || [];
		const details = {};
		for (const t of tables) {
			if (/^(wp_(\d+_)?)?(posts|options|mumig_plugin_table)$/.test(t)) {
				const cnt = dbAdmin({ ...baseQ, sql: `SELECT COUNT(*) AS c FROM \`${t}\`` }).rows[0];
				const d = { row_count: Number(cnt.c) };
				if (t.endsWith('posts')) {
					const m = dbAdmin({ ...baseQ, sql: `SELECT post_title FROM \`${t}\` WHERE post_title LIKE 'M268_%POST' ORDER BY post_title` }).rows || [];
					d.marker_titles = m.map((r) => r.post_title);
				}
				if (t.includes('mumig_plugin_table')) {
					d.markers = (dbAdmin({ ...baseQ, sql: `SELECT marker FROM \`${t}\` ORDER BY id` }).rows || []).map((r) => r.marker);
				}
				details[t] = d;
			}
		}
		const blogs = tables.includes('wp_blogs') ? dbAdmin({ ...baseQ, sql: 'SELECT blog_id, domain, path FROM wp_blogs ORDER BY blog_id' }).rows : [];
		return { tables, details, blogs };
	}

	async function createSiteOn(env, pathPart, domain = 'localhost') {
		const f = path.join(env.envDir, `create-site-${pathPart.replace(/\W+/g, '_')}.php`);
		fs.writeFileSync(f, `<?php
try {
	$_SERVER['HTTP_HOST'] = '${domain}'; $_SERVER['SERVER_NAME'] = '${domain}'; $_SERVER['REQUEST_URI'] = '/'; $_SERVER['SERVER_PORT'] = '80'; $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
	require '${env.wpDir}/wp-load.php';
	$domain = '${domain}'; $path_part = '${pathPart}';
	$site_id = wpmu_create_blog( $domain, $path_part, 'Site ' . $path_part, 1, array(), 1 );
	if ( is_wp_error( $site_id ) ) { echo 'SITE_ERR:' . $site_id->get_error_message(); exit(1); }
	switch_to_blog( (int) $site_id );
	update_option( 'blogname', 'MU ' . $path_part );
	update_option( 'home', 'http://' . $domain . rtrim($path_part, '/') );
	update_option( 'siteurl', 'http://' . $domain . rtrim($path_part, '/') );
	restore_current_blog();
	echo 'SITE_ID=' . $site_id;
} catch ( Throwable $e ) {
	echo 'FATAL_MSG:' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine();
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
		const dbName = `s268_${runTag}_${key}`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'drop_db', name: dbName });
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: dbName });
		const envDir = path.join(workRoot, key);
		fs.mkdirSync(envDir, { recursive: true });

		let wpDir;
		const domain = layout === 'stock_single' ? `127.0.0.1` : 'localhost';
		const httpPort = await findFreePort();
		const installHost = `127.0.0.1:${httpPort}`;
		const mainUrl = layout === 'stock_single' ? `http://${installHost}` : 'http://localhost';

		if (layout === 'stock_single') {
			wpDir = path.join(envDir, 'wordpress');
			fs.cpSync(pristineSrc, wpDir, { recursive: true });
			writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass: eng.password, domain: installHost, multisite: false });
			const instFile = path.join(envDir, 'install-single.php');
			fs.writeFileSync(instFile, `<?php
$_SERVER['HTTP_HOST'] = '${installHost}'; $_SERVER['SERVER_NAME'] = '127.0.0.1'; $_SERVER['REQUEST_URI'] = '/wp-admin/install.php'; $_SERVER['SERVER_PORT'] = '${httpPort}';
define('WP_INSTALLING', true);
require '${wpDir}/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
wp_install('Stock Single M268', 'admin', 'admin@example.test', 1, '', 'AdminPass-12345678', 'en_US');
require_once ABSPATH . 'wp-admin/includes/plugin.php';
update_option('siteurl', '${mainUrl}');
update_option('home', '${mainUrl}');
echo 'INSTALLED';
`);
			const ri = runPhpFile(instFile, wpDir);
			if (!ri.stdout.includes('INSTALLED')) throw new Error(`Stock single install failed: ${ri.stderr}\n${ri.stdout.slice(-500)}`);
			// Normalize domain to 'localhost' so WP-CLI HTTP_HOST has zero port mismatch.
			writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass: eng.password, domain: 'localhost', multisite: false });
			dbAdmin({ ...eng, action: 'scalar', db: dbName, sql: "UPDATE wp_options SET option_value='http://localhost' WHERE option_name IN ('siteurl','home')" });
		} else {
			execFileSync('unzip', ['-q', '-o', zipPath, '-d', envDir], { stdio: ['ignore', 'pipe', 'pipe'] });
			wpDir = path.join(envDir, 'wordpress');
			const isLegacy = layout === 'legacy';
			writeWpConfig(wpDir, { dbName, dbPort: eng.port, dbPass: eng.password, domain: 'localhost', multisite: isLegacy });

			const { spawn } = await import('node:child_process');
			const router = path.join(envDir, 'router.php');
			fs.writeFileSync(router, `<?php
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$full = realpath(${JSON.stringify(wpDir)} . $path);
if (false !== $full && str_starts_with($full, ${JSON.stringify(wpDir)}) && (is_file($full) || is_dir($full))) { return false; }
chdir(${JSON.stringify(wpDir)}); require ${JSON.stringify(wpDir)} . '/index.php'; return true;
`);
			const srv = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', wpDir, router], { cwd: wpDir, detached: true, stdio: ['ignore', 'pipe', 'pipe'] });
			try {
				const base = `http://127.0.0.1:${httpPort}`;
				let up = false;
				for (let i = 0; i < 100; i++) {
					try { const r = await fetch(`${base}/wp-login.php`, { redirect: 'manual', signal: AbortSignal.timeout(3000) }); if (r.status === 200 || r.status === 302) { up = true; break; } } catch {}
					await new Promise((r) => setTimeout(r, 500));
				}
				if (!up) throw new Error(`php -S for ${key} never ready`);
				if (isLegacy) {
					// Build legacy-layout multisite schema via Sagnis installer with legacy table width.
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
wp_install('Legacy M268', 'admin', 'admin@example.test', 1, '', 'AdminPass-12345678', 'en_US');
update_option('home', 'http://localhost');
update_option('siteurl', 'http://localhost');
install_network();
populate_network(1, 'localhost', 'admin@example.test', 'Legacy M268', '/', false);
if ( ! $wpdb->get_var("SELECT blog_id FROM $wpdb->blogs WHERE blog_id = 1") ) {
	$wpdb->insert($wpdb->blogs, array('blog_id'=>1,'site_id'=>1,'domain'=>'localhost','path'=>'/','public'=>1,'registered'=>current_time('mysql')));
}
if ( ! get_site_option('main_site') ) update_site_option('main_site', 1);
if ( ! get_site_option('site_admins') ) update_site_option('site_admins', array('admin'));
echo 'LEGACY_OK';
`);
					const rl = runPhpFile(legFile, wpDir);
					if (!rl.stdout.includes('LEGACY_OK')) throw new Error(`Legacy network install failed: ${rl.stderr}\n${rl.stdout.slice(-600)}`);
				} else {
					const inst = await fetch(`${base}/wp-admin/install.php?step=2`, {
						method: 'POST',
						headers: { 'content-type': 'application/x-www-form-urlencoded' },
						body: new URLSearchParams({ weblog_title: `MU ${key}`, user_name: 'admin', admin_password: 'AdminPass-12345678', admin_password2: 'AdminPass-12345678', admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
						signal: AbortSignal.timeout(120000),
					});
					const body = await inst.text();
					if (inst.status !== 200 || (!body.includes('Success!') && !body.includes('Sagnis has been installed'))) {
						throw new Error(`Fresh Sagnis install failed HTTP ${inst.status}`);
					}
					// Normalize network domain/URLs to portless localhost for clean WP-CLI HTTP_HOST matching.
					// Sagnis installer writes DOMAIN_CURRENT_SITE with the install HTTP host into wp-config.php — replace all occurrences.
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
		}

		// Install MU Migration plugin with pre-built vendor dir.
		const muPluginDir = path.join(wpDir, 'wp-content', 'plugins', 'mu-migration');
		fs.cpSync(muStage.srcDir, muPluginDir, { recursive: true });

		fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's268-offline.php'), `<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array('content-type'=>'application/json'),'body'=>wp_json_encode(array('plugins'=>array(),'themes'=>array(),'no_update'=>array(),'translations'=>array(),'offers'=>array())),'cookies'=>array());
}, 999, 3);
`);

		const env = { key, eng, engineKey, layout, envDir, wpDir, domain: 'localhost', mainUrl: 'http://localhost', dbName, noUrl: false };
		const probeCode = 'global $wpdb; echo get_current_blog_id() . "|" . $wpdb->prefix . "|" . ($_SERVER["HTTP_HOST"] ?? "");';
		// Determine whether --url flag or WP-CLI constant-inferred url gives clean bootstrap.
		let bootUrl = runWp(env, ['eval', probeCode], { noUrl: layout !== 'stock_single' });
		let bootFlag = runWp(env, ['eval', probeCode]);
		env.boot_diag = {
			no_url: { code: bootUrl.code, stdout: bootUrl.stdout.slice(-200), stderr: bootUrl.stderr.slice(-400) },
			url_flag: { code: bootFlag.code, stdout: bootFlag.stdout.slice(-200), stderr: bootFlag.stderr.slice(-400) },
		};
		if (!bootUrl.stdout.trim() || bootUrl.code !== 0) {
			const dbg = spawnSync(WP_CLI_BIN, ['eval', probeCode, `--path=${env.wpDir}`, `--url=${env.mainUrl}`, '--debug'], { cwd: env.wpDir, encoding: 'utf8', env: { ...process.env, HOME: env.envDir } });
			env.boot_diag.debug_trace = String(dbg.stderr || dbg.stdout || '').slice(-2000);
		}
		env.noUrl = layout !== 'stock_single';
		const effUrl = (u) => u && u !== env.mainUrl ? u : (env.noUrl ? undefined : env.mainUrl);
		const baseOpts = { noUrl: env.noUrl };
		const origRunWp = runWp;
		const runWpE = (e, a, o = {}) => runWp(e, a, o.url ? { url: o.url } : baseOpts);

		const actArgs = ['plugin', 'activate', 'mu-migration'];
		if (layout !== 'stock_single') actArgs.push('--network');
		const act = runWpE(env, actArgs);
		const cmdCheck = runWpE(env, ['help', 'mu-migration']);
		const bootMain = env.noUrl ? bootUrl : runWpE(env, ['eval', probeCode]);
		const envInfo = {
			engine: eng.version, layout, blog_domain: 'localhost',
			plugin_activate_exit: act.code, plugin_activate_stderr: act.stderr.slice(-400),
			help_exit: cmdCheck.code, help_stdout_head: cmdCheck.stdout.slice(0, 200), help_stderr_tail: cmdCheck.stderr.slice(-300),
			bootstrap_main: bootMain.stdout.trim(), bootstrap_main_exit: bootMain.code,
		};
		if (act.code !== 0 || cmdCheck.code !== 0 || !cmdCheck.stdout.includes('mu-migration') || bootMain.code !== 0) {
			throw new Error(`Plugin setup failed on ${key}: ${JSON.stringify(envInfo)}`);
		}

		if (layout !== 'stock_single' && opts.withSubsite2) {
			env.site2_id = await createSiteOn(env, '/sub2/');
			env.site2Url = `http://localhost/sub2`;
		}
		if (layout !== 'stock_single' && opts.withSubsite3) {
			env.extraSiteId = await createSiteOn(env, '/target3/');
			env.extraSiteUrl = `http://localhost/target3`;
		}

		// Verify WP-CLI --url resolution for subsite 2 (harness check).
		if (env.site2_id) {
			const b2 = runWpE(env, ['eval', probeCode], { url: env.site2Url, noUrl: !env.noUrl });
			envInfo.bootstrap_sub2 = b2.stdout.trim();
			const b2id = parseInt(b2.stdout.trim().split('|')[0], 10);
			if (b2.code !== 0 || b2id !== env.site2_id) {
				throw new Error(`WP-CLI --url subsite resolution failed on ${key}: expected blog ${env.site2_id}, got "${b2.stdout.trim()}" stderr=${b2.stderr.slice(-300)}`);
			}
		}

		report.environments[key] = envInfo;
		return env;
	}

	function classifyImport(entry, checks) {
		entry.checks = checks;
		const failed = checks.filter((c) => !c.pass).map((c) => c.label);
		entry.problems = failed;
		if (entry.command_exit !== 0 || entry.exited_early) return 'confirmed_blocking_defect';
		return failed.length ? 'confirmed_blocking_defect' : 'verified_compatible';
	}

	function assessImportedSite(snap, phys, opts) {
		// opts: { expectedPrefix, expectPostMarker, expectPluginMarker, expectHome, checkEditorRole }
		const checks = [];
		const s1Prefix = opts.expectedPrefix;
		const postTbl = `${s1Prefix}posts`;
		const optTbl = `${s1Prefix}options`;
		const pluginTbl = `${s1Prefix}mumig_plugin_table`;
		const postsRow = phys.details[postTbl];
		const tbls = phys.tables;
		const s = snap;
		checks.push({ label: `Site posts table ${postTbl} exists with imported posts`, pass: !!postsRow && (postsRow.marker_titles || []).length > 0, found: postsRow ? postsRow.marker_titles : null });
		if (opts.expectPostMarker) {
			checks.push({ label: `Post marker ${opts.expectPostMarker} present in ${postTbl}`, pass: !!postsRow && (postsRow.marker_titles || []).includes(opts.expectPostMarker), actual: postsRow ? postsRow.marker_titles : null });
		}
		checks.push({ label: `Plugin table ${pluginTbl} present with expected row`, pass: !!opts.expectPluginMarker && tbls.includes(pluginTbl) && (phys.details[pluginTbl].markers || []).includes(opts.expectPluginMarker), tablesFound: tbls.filter((t) => t.includes('mumig_plugin_table')) });
		checks.push({ label: `Site home URL rewritten to ${opts.expectHome}`, pass: typeof s.home === 'string' && s.home.replace(/\/+$/, '') === opts.expectHome.replace(/\/+$/, ''), actual: s.home });
		checks.push({ label: `user_roles option present with administrator role`, pass: !!s.user_roles_has_admin, roles_count: s.user_roles_count, user_roles_rows: s.user_roles_option_rows || [] });
		checks.push({ label: `Site-level WP bootstrap reads imported marker posts`, pass: Array.isArray(s.marker_titles) && s.marker_titles.includes(opts.expectPostMarker), siteMarkerTitles: s.marker_titles });
		if (opts.checkEditorRole) {
			checks.push({ label: `Editor user with editor role present on site`, pass: Array.isArray(s.editor_logins) && s.editor_logins.length > 0, editorLogins: s.editor_logins });
		}
		if (opts.expectSerializedUrlContains) {
			const raw = s.mumig_urls ? JSON.stringify(s.mumig_urls) : '';
			checks.push({ label: `Serialized mumig_test_urls rewritten to destination (no stale source host)`, pass: raw.includes(opts.expectSerializedUrlContains) && !raw.includes(opts.forbidSerializedHost || '___never___'), actual: raw.slice(0, 300) });
		}
		return checks;
	}

	try {
		// 1. Build source environments.
		const sources = [
			['src-stock-single', 'mysql', 'stock_single', {}],
			['src-legacy-ms', 'mysql', 'legacy', { withSubsite2: true }],
			['src-padded-ms', 'mysql', 'fresh', { withSubsite2: true }],
		];
		const envs = {};
		for (const [key, engKey, layout, o] of sources) {
			log(`Creating source env ${key} (${layout})`);
			const env = await startEnv(key, engKey, layout, o);
			envs[key] = env;
			if (layout === 'stock_single') runProbe(env, 'seed_site', { blog_id: 1, tag: 'stock' });
			else {
				runProbe(env, 'seed_site', { blog_id: 1, tag: layout === 'legacy' ? 'leg1' : 'pad1' });
				runProbe(env, 'seed_site', { blog_id: 2, tag: layout === 'legacy' ? 'leg2' : 'pad2' }, { url: env.site2Url });
			}
			// Prefix inference checks on main site and subsite 2 context.
			const pMain = runProbe(env, 'get_db_prefix', {}, { url: env.mainUrl });
			const pSub2 = env.site2_id ? runProbe(env, 'get_db_prefix_sub2', { blog_id: 2 }, {}) : null;
			report.prefix_inference[key] = { on_main_site: pMain.prefix_check, on_subsite2_context: pSub2 ? pSub2.prefix_check : null };
		}

		// 2. Exports.
		const exportJobs = [
			{ key: 'export-tables-legacy-sub2', src: 'src-legacy-ms', kind: 'tables', blog_id: 2 },
			{ key: 'export-tables-padded-sub2', src: 'src-padded-ms', kind: 'tables', blog_id: 2 },
			{ key: 'export-all-legacy-sub2', src: 'src-legacy-ms', kind: 'all', blog_id: 2 },
			{ key: 'export-all-padded-sub2', src: 'src-padded-ms', kind: 'all', blog_id: 2 },
			{ key: 'export-all-stock-single', src: 'src-stock-single', kind: 'all', blog_id: null },
			{ key: 'export-tables-padded-explicit-list', src: 'src-padded-ms', kind: 'tables', blog_id: 2, explicitTables: 'wp_00002_options,wp_00002_posts,wp_00002_mumig_plugin_table' },
		];
		for (const job of exportJobs) {
			log(`Running ${job.key}`);
			const env = envs[job.src];
			const outFile = path.join(env.envDir, `${job.key}.${job.kind === 'tables' ? 'sql' : 'zip'}`);
			const wpArgs = ['mu-migration', 'export', job.kind, outFile];
			if (job.blog_id) wpArgs.push(`--blog_id=${job.blog_id}`);
			if (job.explicitTables) wpArgs.push(`--tables=${job.explicitTables}`);
			const r = runWp(env, wpArgs, env.noUrl ? { noUrl: true } : { url: env.mainUrl });
			const entry = { command: `wp ${wpArgs.join(' ')}`, command_exit: r.code, signal: r.signal, stdout_tail: r.stdout.slice(-1500), stderr_tail: r.stderr.slice(-2000), file_exists: fs.existsSync(outFile), file_size: fs.existsSync(outFile) ? fs.statSync(outFile).size : 0 };
			if (fs.existsSync(outFile) && job.kind === 'tables') {
				const sql = fs.readFileSync(outFile, 'utf8');
				const createTables = [...sql.matchAll(/CREATE TABLE (?:IF NOT EXISTS )?`([^`]+)`/gi)].map((m) => m[1]);
				const insertTables = [...sql.matchAll(/INSERT INTO `([^`]+)`/gi)].map((m) => m[1]);
				entry.sql_tables_created = Array.from(new Set(createTables));
				entry.sql_tables_inserted = Array.from(new Set(insertTables));
				entry.table_count_in_sql = entry.sql_tables_created.length;
				entry.sql_has_marker_posts = sql.includes('M268_');
			}
			if (fs.existsSync(outFile) && job.kind === 'all') {
				const zipDir = path.join(env.envDir, `unzip-${job.key}`);
				fs.mkdirSync(zipDir, { recursive: true });
				execFileSync('unzip', ['-q', '-o', outFile, '-d', zipDir]);
				const files = fs.readdirSync(zipDir);
				entry.zip_entries = files;
				const jsonFile = files.find((f) => f.endsWith('.json'));
				const sqlFile = files.find((f) => f.endsWith('.sql'));
				const csvFile = files.find((f) => f.endsWith('.csv'));
				if (jsonFile) {
					const meta = JSON.parse(fs.readFileSync(path.join(zipDir, jsonFile), 'utf8'));
					entry.meta_json = { url: meta.url, name: meta.name, db_prefix: meta.db_prefix, blog_id: meta.blog_id };
					entry.meta_json_path = path.join(zipDir, jsonFile);
				}
				if (sqlFile) {
					const sql = fs.readFileSync(path.join(zipDir, sqlFile), 'utf8');
					const ct = [...sql.matchAll(/CREATE TABLE (?:IF NOT EXISTS )?`([^`]+)`/gi)].map((m) => m[1]);
					entry.zip_sql_tables = Array.from(new Set(ct));
					entry.zip_sql_has_marker = sql.includes('M268_');
					entry.extracted_sql_path = path.join(zipDir, sqlFile);
					entry.zip_file_path = outFile;
				}
				if (csvFile) {
					entry.users_csv_lines = fs.readFileSync(path.join(zipDir, csvFile), 'utf8').trim().split('\n').length;
				}
			}
			const issues = [];
			if (job.kind === 'all' && entry.file_exists) entry.zip_file_path = outFile;
			if (job.kind === 'tables') {
				const expPrefix = job.explicitTables ? 'wp_00002_' : (env.layout === 'fresh' ? 'wp_00002_' : 'wp_2_');
				entry.expected_subsite_prefix = expPrefix;
				entry.has_subsite_posts = entry.sql_tables_created.includes(`${expPrefix}posts`);
				entry.has_plugin_table = entry.sql_tables_created.includes(`${expPrefix}mumig_plugin_table`);
				if (!entry.has_subsite_posts) issues.push(`Export SQL missing ${expPrefix}posts (exported: ${entry.sql_tables_created.join(',')}).`);
				const site1Leak = job.blog_id === 2
					? entry.sql_tables_created.filter((t) => (env.layout === 'fresh' ? t.startsWith('wp_00001_') : ['wp_options', 'wp_posts', 'wp_postmeta', 'wp_commentmeta', 'wp_comments', 'wp_links', 'wp_terms', 'wp_termmeta', 'wp_term_taxonomy', 'wp_term_relationships', 'wp_mumig_plugin_table'].includes(t)) && !t.startsWith(expPrefix))
					: [];
				if (site1Leak.length) issues.push(`Site 1 tables leaked into site 2 export (mixed-site archive): ${site1Leak.slice(0, 12).join(',')}`);
				if (job.explicitTables && !entry.has_plugin_table) issues.push(`Explicit --tables list omitted ${expPrefix}mumig_plugin_table.`);
				if (entry.sql_tables_created.some((t) => t === 'wp_users' || t === 'wp_usermeta' || t === 'wp_blogs')) {
					issues.push('Global wp_users/wp_usermeta/wp_blogs tables leaked into tables SQL export.');
				}
			} else {
				const expDbPrefix = job.src === 'src-stock-single' ? 'wp_' : (env.layout === 'fresh' ? 'wp_00002_' : 'wp_2_');
				if (!entry.meta_json || entry.meta_json.db_prefix !== expDbPrefix) issues.push(`Metadata db_prefix mismatch: expected ${expDbPrefix}, got ${entry.meta_json && entry.meta_json.db_prefix}.`);
				if (!entry.zip_sql_tables || !entry.zip_sql_tables.some((t) => t.includes('mumig_plugin_table'))) issues.push(`Plugin-owned table missing from zip SQL.`);
				if (job.blog_id === 2) {
					const expSiteP = env.layout === 'fresh' ? 'wp_00002_' : 'wp_2_';
					const nonSub2 = (entry.zip_sql_tables || []).filter((t) => t !== expSiteP + 'posts' && /^wp_(00001_|2_)/.test(t) && !t.startsWith(expSiteP));
					const globalTables = (entry.zip_sql_tables || []).filter((t) => /^wp_(blogs|site|sitemeta|users|usermeta|blogmeta|signups|registration_log)$/.test(t));
					entry.global_tables_in_zip_sql = globalTables;
					if (globalTables.length) issues.push(`Global tables present in subsite zip SQL (would overwrite destination globals on import): ${globalTables.join(',')}`);
					if (nonSub2.length) issues.push(`Site 1 tables present in subsite zip SQL: ${nonSub2.join(',')}`);
				}
				entry.classification = issues.length ? (r.code !== 0 ? 'confirmed_blocking_defect' : 'confirmed_blocking_defect') : 'verified_compatible';
				report.exports[job.key] = entry;
				log(`${job.key}: ${entry.classification} (exit=${r.code}, tables=${(entry.sql_tables_created || entry.zip_sql_tables || []).length})`);
				continue;
			}
			entry.classification = issues.length ? (r.code !== 0 ? 'confirmed_blocking_defect' : 'confirmed_blocking_defect') : 'verified_compatible';
			report.exports[job.key] = entry;
			log(`${job.key}: ${entry.classification} (exit=${r.code}, tables=${(entry.sql_tables_created || entry.zip_sql_tables || []).length})`);
		}

		// 3. Imports — each into a clean destination environment.
		const importPlans = [
			{
				key: 'imp-stock-to-legacy-infer', srcExport: 'export-all-stock-single', srcKey: 'src-stock-single',
				dest: ['dest-stock-to-legacy', 'mysql', 'legacy', {}],
				mode: 'infer-new-site', marker: 'M268_stock_POST', pluginMarker: 'm268-stock-plugin-row', expectEditor: true,
			},
			{
				key: 'imp-legacy-sub2-to-legacy-infer', srcExport: 'export-all-legacy-sub2', srcKey: 'src-legacy-ms',
				dest: ['dest-legacy-to-legacy-mariadb', 'mariadb', 'legacy', {}],
				mode: 'infer-new-site', marker: 'M268_leg2_POST', pluginMarker: 'm268-leg2-plugin-row', expectEditor: true,
			},
			{
				key: 'imp-stock-to-padded-infer', srcExport: 'export-all-stock-single', srcKey: 'src-stock-single',
				dest: ['dest-stock-to-padded', 'mysql', 'fresh', {}],
				mode: 'infer-new-site', marker: 'M268_stock_POST', pluginMarker: 'm268-stock-plugin-row', expectEditor: true,
			},
			{
				key: 'imp-padded-sub2-to-padded-infer-site2', srcExport: 'export-all-padded-sub2', srcKey: 'src-padded-ms',
				dest: ['dest-padded-to-padded-site2', 'mysql', 'fresh', { withSubsite2: true }],
				mode: 'infer-blog_id', blog_id: 2, marker: 'M268_pad2_POST', pluginMarker: 'm268-pad2-plugin-row', expectEditor: true,
			},
			{
				key: 'imp-legacy-sub2-to-padded-infer-mariadb', srcExport: 'export-all-legacy-sub2', srcKey: 'src-legacy-ms',
				dest: ['dest-legacy-to-padded-mariadb', 'mariadb', 'fresh', { withSubsite2: true }],
				mode: 'infer-blog_id', blog_id: 2, marker: 'M268_leg2_POST', pluginMarker: 'm268-leg2-plugin-row', expectEditor: true,
			},
			{
				key: 'imp-explicit-prefix-padded-from-legacy-sql', srcExport: 'export-all-legacy-sub2', srcKey: 'src-legacy-ms',
				dest: ['dest-explicit-padded', 'mysql', 'fresh', { withSubsite3: true }],
				mode: 'explicit-tables', oldPrefix: 'wp_2_', marker: 'M268_leg2_POST', pluginMarker: 'm268-leg2-plugin-row',
			},
			{
				key: 'imp-explicit-prefix-padded-from-padded-sql', srcExport: 'export-all-padded-sub2', srcKey: 'src-padded-ms',
				dest: ['dest-explicit-padded-from-pad', 'mysql', 'fresh', { withSubsite3: true }],
				mode: 'explicit-tables', oldPrefix: 'wp_00002_', marker: 'M268_pad2_POST', pluginMarker: 'm268-pad2-plugin-row',
			},
			{
				key: 'imp-explicit-prefix-legacy', srcExport: 'export-all-legacy-sub2', srcKey: 'src-legacy-ms',
				dest: ['dest-explicit-legacy', 'mariadb', 'legacy', { withSubsite3: true }],
				mode: 'explicit-tables', oldPrefix: 'wp_2_', marker: 'M268_leg2_POST', pluginMarker: 'm268-leg2-plugin-row',
			},
		];

		for (const plan of importPlans) {
			log(`Running import ${plan.key}`);
			const srcEnv = envs[plan.srcKey];
			const ex = report.exports[plan.srcExport];
			const destSpec = plan.dest;
			const env = await startEnv(destSpec[0], destSpec[1], destSpec[2], destSpec[3]);
			try {
				const beforePhys = physicalInventory(env);
				let targetBlogId;
				let oldPrefix, newPrefix, newUrl, oldUrl;
				let filePath;
				const wpArgs = ['mu-migration', 'import'];

				if (plan.mode.startsWith('infer')) {
					const zipMatches = fs.readdirSync(srcEnv.envDir).filter((n) => n.endsWith('.zip') && n.includes(plan.srcExport));
					filePath = path.join(srcEnv.envDir, zipMatches[0]);
					targetBlogId = plan.mode === 'infer-blog_id' ? plan.blog_id : null;
					oldPrefix = ex.meta_json.db_prefix;
					newUrl = targetBlogId ? `http://localhost/sub2` : `http://localhost/imported${Math.floor(Math.random() * 10000)}`;
					// Keep deterministic clean path for new site URL:
					if (!targetBlogId) newUrl = 'http://localhost/imported';
					wpArgs.push('all', filePath);
					if (targetBlogId) wpArgs.push(`--blog_id=${targetBlogId}`);
					wpArgs.push(`--new_url=${newUrl}`);
				} else {
					// explicit-tables: use verified clean subsite SQL extracted from default export-all zip.
					const zipDirEx = path.join(env.envDir, `src-zip-${plan.key}`);
					fs.mkdirSync(zipDirEx, { recursive: true });
					execFileSync('unzip', ['-q', '-o', ex.zip_file_path, '-d', zipDirEx]);
					const sqlInZip = fs.readdirSync(zipDirEx).find((n) => n.endsWith('.sql'));
					const localSql = path.join(env.envDir, `import-${plan.key}.sql`);
					fs.copyFileSync(path.join(zipDirEx, sqlInZip), localSql);
					filePath = localSql;
					targetBlogId = env.extraSiteId;
					oldPrefix = plan.oldPrefix;
					newPrefix = env.layout === 'fresh' ? `wp_${String(targetBlogId).padStart(5, '0')}_` : `wp_${targetBlogId}_`;
					newUrl = `http://localhost/target3`;
					oldUrl = 'http://localhost/sub2';
					wpArgs.push('tables', filePath, `--blog_id=${targetBlogId}`, `--old_prefix=${oldPrefix}`, `--new_prefix=${newPrefix}`, `--old_url=${oldUrl}`, `--new_url=${newUrl}`);
				}

				// Find the URL WP-CLI should run on (main site bootstrap is fine since command switches blogs internally; for import into existing blog use main or target).
				const runUrl = env.mainUrl;
				const r = runWp(env, wpArgs, env.noUrl ? { noUrl: true, timeout: 300000 } : { url: runUrl, timeout: 300000 });
				const afterPhys = physicalInventory(env);

				// Determine actual created blog_id for new-site imports from wp_blogs rows.
				let resolvedBlogId = targetBlogId;
				if (!resolvedBlogId) {
					const newBlogs = afterPhys.blogs.map((b) => Number(b.blog_id)).filter((id) => !beforePhys.blogs.map((b) => Number(b.blog_id)).includes(id));
					resolvedBlogId = newBlogs[0] || 0;
				}
				const expPrefix = plan.mode === 'explicit-tables'
					? newPrefix
					: env.layout === 'fresh'
						? `wp_${String(resolvedBlogId).padStart(5, '0')}_`
						: (resolvedBlogId === 1 ? 'wp_' : `wp_${resolvedBlogId}_`);

				let snapRes = { sites: {} };
				let siteInspectError = null;
				try {
					snapRes = resolvedBlogId > 0 ? runProbe(env, 'inspect_sites', { blog_ids: [resolvedBlogId] }, { url: env.mainUrl }) : { sites: {} };
				} catch (e) {
					siteInspectError = String(e && e.message || e);
				}
				const siteSnap = (snapRes.sites || {})[resolvedBlogId] || {};
				// Old prefix search-replace check: forbid source's distinct URL path if old_url had /sub2 and new_url has /imported or /explicit3.
				if (siteInspectError) {
					report.imports[plan.key] = {
						classification: 'confirmed_blocking_defect',
						command: `wp ${wpArgs.join(' ')}`,
						command_exit: r.code,
						signal: r.signal,
						stdout_tail: r.stdout.slice(-1800),
						stderr_tail: r.stderr.slice(-2200),
						target_blog_id: resolvedBlogId,
						post_import_site_bootstrap_error: siteInspectError,
						wp_blogs_after: afterPhys.blogs,
						phys_posts_tables_with_rows: Object.entries(afterPhys.details).filter(([t, d]) => t.endsWith('posts') && d.row_count > 0).map(([t, d]) => ({ table: t, markers: d.marker_titles })),
						tables_after: afterPhys.tables,
						reasons: [`WordPress could not load target site after import: ${siteInspectError}`],
					};
					log(`Import ${plan.key}: confirmed_blocking_defect (site bootstrap broken after import)`);
					continue;
				}
				const checks = assessImportedSite(siteSnap, afterPhys, {
					expectedPrefix: expPrefix,
					expectPostMarker: plan.marker,
					expectPluginMarker: plan.pluginMarker,
					expectHome: newUrl,
					checkEditorRole: plan.expectEditor,
					expectSerializedUrlContains: newUrl.replace(/^https?:\/\//, ''),
					forbidSerializedHost: ex.meta_json && ex.meta_json.url && ex.meta_json.url.replace(/^https?:\/\//, '').length > 'localhost'.length ? ex.meta_json.url.replace(/^https?:\/\//, '') : '___never___',
				});

				// Also record which tables got populated outside expected prefix (wrong-table imports).
				const strayTables = Object.entries(afterPhys.details).filter(([t, d]) => (t.endsWith('posts') || t.includes('mumig_plugin_table')) && d.row_count > 0 && t !== `${expPrefix}posts` && t !== `${expPrefix}mumig_plugin_table` && !beforePhys.details[t]).map(([t]) => t);

				report.imports[plan.key] = {
					classification: null,
					command: `wp ${wpArgs.join(' ')}`,
					command_exit: r.code,
					signal: r.signal,
					stdout_tail: r.stdout.slice(-1800),
					stderr_tail: r.stderr.slice(-2200),
					target_blog_id: resolvedBlogId,
					expected_destination_prefix: expPrefix,
					inferred_new_prefix: plan.mode.startsWith('infer') ? (env.layout === 'fresh' ? `wp_${resolvedBlogId}_ (MU get_db_prefix)` : expPrefix) : newPrefix,
					phys_posts_tables_with_rows: Object.entries(afterPhys.details).filter(([t, d]) => t.endsWith('posts') && d.row_count > 0).map(([t, d]) => ({ table: t, markers: d.marker_titles })),
					stray_new_tables_with_rows: strayTables,
					site_after: siteSnap,
					wp_blogs_after: afterPhys.blogs,
					before_table_count: beforePhys.tables.length,
					after_table_count: afterPhys.tables.length,
					problems: [],
				};
				const entry = report.imports[plan.key];
				entry.classification = classifyImport(entry, checks);
				log(`Import ${plan.key}: ${entry.classification} (exit=${r.code}, blog=${resolvedBlogId}, expPrefix=${expPrefix}, strays=${strayTables.length})`);
			} finally {
				// keep env files for debugging during run; removed with workRoot at end if desired.
			}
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
