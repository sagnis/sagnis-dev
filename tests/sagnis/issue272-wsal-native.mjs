#!/usr/bin/env node
/**
 * Native MySQL/MariaDB verification of WP Security Audit Log free 5.7.0 — Sagnis #272.
 * Runs WSAL migration runner, legacy options-table transfer, notifications migration,
 * audit logging before/after migration, roles/switching, and non-1 network context checks.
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
const reportPath = getOpt('report', '/tmp/issue272-native-report.json');
const WSAL_VERSION = '5.7.0';
const ADMIN_PASS = 'AdminPass-12345678';
const log = (m) => console.log(`[issue272] ${m}`);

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

function runPhpFile(file, cwd, extraEnv = {}, timeout = 180000) {
	const r = spawnSync('php', [file], { cwd, encoding: 'utf8', env: { ...process.env, ...extraEnv }, maxBuffer: 32 * 1024 * 1024, timeout });
	return { status: r.status, signal: r.signal || null, stdout: r.stdout || '', stderr: r.stderr || '' };
}

async function main() {
	const cacheDir = path.join(os.tmpdir(), 'sagnis-plugins-cache');
	fs.mkdirSync(cacheDir, { recursive: true });
	const wsalZip = path.join(cacheDir, `wp-security-audit-log.${WSAL_VERSION}.zip`);
	if (!fs.existsSync(wsalZip)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', `https://downloads.wordpress.org/plugin/wp-security-audit-log.${WSAL_VERSION}.zip`, '-o', wsalZip]);
	}
	const wsalSha = crypto.createHash('sha256').update(fs.readFileSync(wsalZip)).digest('hex');

	const startedContainers = [];
	const cleanup = () => {
		for (const c of startedContainers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} }
	};
	process.on('SIGINT', () => { cleanup(); process.exit(130); });
	process.on('SIGTERM', () => { cleanup(); process.exit(143); });

	const engines = {};
	for (const spec of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
		const port = await findFreePort();
		const name = `s272-${spec.key}-${process.pid}`;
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

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's272-native-'));
	const runTag = crypto.randomBytes(4).toString('hex');
	const report = {
		ticket: 272,
		started_at: new Date().toISOString(),
		product: { name: 'WP Security Audit Log', version: WSAL_VERSION, edition: 'Free (WordPress.org zip)', zip_sha256: wsalSha },
		php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		engines: Object.fromEntries(Object.entries(engines).map(([k, v]) => [k, { version: v.version, image: v.image }])),
		environments: {},
		migrations: {},
		non1_network: {},
	};

	function runProbe(env, payload, label) {
		const pf = path.join(env.envDir, `payload-${label}.json`);
		const rf = path.join(env.envDir, `result-${label}-${Date.now()}.json`);
		fs.writeFileSync(pf, JSON.stringify(payload));
		const r = runPhpFile(path.join(__dirname, 'issue272-wsal-probe.php'), env.wpDir, {
			S272_WPDIR: env.wpDir,
			S272_PAYLOAD_FILE: pf,
			S272_RESULT_FILE: rf,
			S272_HTTP_HOST: 'localhost',
			...(payload.primary_network_id ? { S272_PRIMARY_NETWORK_ID: String(payload.primary_network_id) } : {}),
		}, 300000);
		let res = {};
		if (!fs.existsSync(rf)) {
			throw new Error(`Probe ${label} did not write result file (exit=${r.status}, signal=${r.signal}): stderr=${(r.stderr || '').slice(-500)} stdout=${(r.stdout || '').slice(-300)}`);
		}
		try { res = JSON.parse(fs.readFileSync(rf, 'utf8')); } catch (e) { res = { result_parse_error: e.message }; }
		res._child_exit = r.status;
		res._child_signal = r.signal || null;
		res._stdout_tail = (r.stdout || '').slice(-500);
		res._stderr_tail = (r.stderr || '').slice(-500);
		return res;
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

	async function startEnv(key, engineKey, layout) {
		const eng = engines[engineKey];
		const dbName = `s272_${runTag}_${key}`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 64);
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'drop_db', name: dbName });
		dbAdmin({ host: eng.host, port: eng.port, user: eng.user, password: eng.password, action: 'create_db', name: dbName });
		const envDir = path.join(workRoot, key);
		fs.mkdirSync(envDir, { recursive: true });
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', envDir], { stdio: ['ignore', 'pipe', 'pipe'] });
		const wpDir = path.join(envDir, 'wordpress');
		execFileSync('unzip', ['-q', '-o', wsalZip, '-d', path.join(wpDir, 'wp-content', 'plugins')], { stdio: ['ignore', 'pipe', 'pipe'] });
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
wp_install('Legacy WSAL', 'admin', 'admin@example.test', 1, '', '${ADMIN_PASS}', 'en_US');
update_option('home', 'http://localhost');
update_option('siteurl', 'http://localhost');
install_network();
populate_network(1, 'localhost', 'admin@example.test', 'Legacy WSAL', '/', false);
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
					body: new URLSearchParams({ weblog_title: `WSAL ${key}`, user_name: 'admin', admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS, admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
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
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's272-offline.php'), `<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array('content-type'=>'application/json'),'body'=>wp_json_encode(array('plugins'=>array(),'themes'=>array(),'no_update'=>array(),'translations'=>array(),'offers'=>array())),'cookies'=>array());
}, 999, 3);
`);

		const env = { key, eng, engineKey, layout, envDir, wpDir, mainUrl: 'http://localhost', dbName };
		// Activate WSAL plugin normally (site-level activation works on multisite or network activate — try normal first, fallback network).
		const cli = process.env.WP_CLI_BIN || 'wp';
		let act = spawnSync(cli, ['plugin', 'activate', 'wp-security-audit-log', `--path=${wpDir}`, '--no-color'], { cwd: wpDir, encoding: 'utf8', timeout: 120000, env: { ...process.env, HOME: envDir } });
		const check = spawnSync(cli, ['eval', 'echo class_exists("\\WSAL\\Utils\\Migration") ? "WSAL_OK" : "WSAL_NO_MIG";', `--path=${wpDir}`, '--no-color'], { cwd: wpDir, encoding: 'utf8', timeout: 120000, env: { ...process.env, HOME: envDir } });
		report.environments[key] = {
			layout, engine: eng.version,
			activate_code: act.status, activate_stdout: (act.stdout || '').slice(-300), activate_stderr: (act.stderr || '').slice(-400),
			plugin_check: (check.stdout || '').trim(), plugin_check_stderr: (check.stderr || '').slice(-300),
		};
		if (act.status !== 0 || !(check.stdout || '').includes('WSAL_OK')) {
			throw new Error(`WSAL activation failed on ${key}: ${JSON.stringify(report.environments[key])}`);
		}
		env.site2_id = await createSiteOn(env, '/sub2/');
		return env;
	}

	function classifyMigration(r, params) {
		const after = r.health_after_migration || {};
		const markerRows = r.migrated_rows_in_sitemeta || [];
		const markerMigrated = Array.isArray(markerRows) && markerRows.some((m) => String(m.meta_value || '').includes('MIGRATED_MARKER_VALUE_123'));
		const legacyTableDropped = params.legacy_table_mode !== 'none' && !(r.wsal_options_tables_left_after || []).includes(r.legacy_table_created);
		const legacyMigrated = params.legacy_table_mode === 'none' || (markerMigrated && legacyTableDropped);
		const runnerClean = !!(r.migration_returned_normally && r.completed_normally && r.plugin_version_after === WSAL_VERSION);
		const healthOk = !!((r.health_before_migration && r.health_before_migration.occurrences_delta >= 1) && after.occurrences_delta >= 1 && after.admin_login_ok && after.admin_role_exists && after.editor_role_exists && after.roles_admin_capability && after.blog_restored_after_switch && r.blog_after_unwind === r.caller_blog_at_start);

		const gns = r.get_notifications_setting_api || {};
		const unpaddedQueryCount = r.unpadded_wp_options_query_count || 0;
		const gnsHasMissingTableError = (gns.wpdb_last_error || '').length > 0 && !r.wp_options_table_exists;

		const failed = [];
		if (!legacyMigrated) failed.push('Legacy wsal_options table data not migrated/dropped by migration');
		if (!runnerClean) failed.push('Migration did not complete cleanly to current plugin version');
		if (!healthOk) failed.push('Audit logging / roles / admin login / site switching not intact');

		let classification = 'verified_compatible';
		let reason = '';
		if (params.seed_notification) {
			const notifMigrated = r.cn_count_after > r.cn_count_before;
			if (!runnerClean || r.migration_exception) {
				classification = 'confirmed_blocking_defect';
				reason = `Migration threw exception (including shared upstream missing Notification_Helper::normalize_query on legacy notifications with SQL filter queries): ${(r.migration_exception && r.migration_exception.message) || ''}`;
				if (failed.length) reason += ' Also: ' + failed.join('; ');
			} else if (!notifMigrated) {
				// Legacy notification seeded in main site options table was NOT migrated on this layout.
				classification = 'confirmed_blocking_defect';
				reason = `Migration completed to ${r.plugin_version_after} but legacy notification option in main site options was not migrated (cn_count ${r.cn_count_before} -> ${r.cn_count_after})${gnsHasMissingTableError ? ', and legacy notification lookup queried non-existent unpadded wp_options (' + gns.wpdb_last_error + ')' : ''}.${legacyMigrated ? '' : ' Legacy wsal_options also not migrated.'}`;
				if (!legacyMigrated) failed.push('Legacy notification and/or wsal_options data missed during migration');
			} else if (!healthOk) {
				classification = 'confirmed_blocking_defect';
				reason = 'Health checks after notification migration failed: ' + failed.join('; ');
			} else {
				classification = 'verified_compatible';
			}
		} else {
			// Clean legacy wsal_options migration without seeded legacy notifications.
			if (!runnerClean || !legacyMigrated || !healthOk) {
				classification = 'confirmed_blocking_defect';
				reason = 'Clean legacy wsal_options migration failed checks: ' + failed.join('; ');
			} else if (params.layout === 'fresh' && (unpaddedQueryCount > 0 || gnsHasMissingTableError)) {
				classification = 'confirmed_non_blocking_defect';
				reason = `Legacy wsal_options migrated and dropped cleanly, version advanced to ${r.plugin_version_after}, audit/roles/switching OK, but migration issued ${unpaddedQueryCount} SQL query/queries against non-existent unpadded wp_options and Settings_Helper::get_notifications_setting errors with "${gns.wpdb_last_error || ''}" on padded networks (legacy wp_options not resolved to main site options).`;
			} else {
				classification = 'verified_compatible';
				reason = 'Legacy wsal_options migration, version advance, audit logging, roles, login, and site switching all verified cleanly on this layout.';
			}
		}
		return { classification, reason, failed_checks: failed, unpadded_wp_options_queries_during_migration: unpaddedQueryCount, gns_last_error: gns.wpdb_last_error || null };
	}

	try {
		const plans = [
			{ key: 'mig441-legacy-clean', engine: 'mysql', layout: 'legacy', from_version: '4.4.1', legacy_table_mode: 'blog_prefix', seed_notification: false, subsite_context: false },
			{ key: 'mig441-padded-clean', engine: 'mysql', layout: 'fresh', from_version: '4.4.1', legacy_table_mode: 'blog_prefix', seed_notification: false, subsite_context: false },
			{ key: 'mig441-legacy-blogprefix', engine: 'mysql', layout: 'legacy', from_version: '4.4.1', legacy_table_mode: 'blog_prefix', seed_notification: true, subsite_context: false, expectNotificationsMigrated: true },
			{ key: 'mig441-padded-blogprefix', engine: 'mysql', layout: 'fresh', from_version: '4.4.1', legacy_table_mode: 'blog_prefix', seed_notification: true, subsite_context: false, expectNotificationsMigrated: true },
			{ key: 'mig441-padded-baseprefix-table', engine: 'mysql', layout: 'fresh', from_version: '4.4.1', legacy_table_mode: 'base_prefix', seed_notification: true, subsite_context: false, expectNotificationsMigrated: true },
			{ key: 'mig529-legacy-control', engine: 'mysql', layout: 'legacy', from_version: '5.2.9', legacy_table_mode: 'none', seed_notification: true, subsite_context: false, expectNotificationsMigrated: true },
			{ key: 'mig529-padded-control', engine: 'mysql', layout: 'fresh', from_version: '5.2.9', legacy_table_mode: 'none', seed_notification: true, subsite_context: false, expectNotificationsMigrated: true },
			{ key: 'mig441-padded-mariadb', engine: 'mariadb', layout: 'fresh', from_version: '4.4.1', legacy_table_mode: 'blog_prefix', seed_notification: true, subsite_context: false, expectNotificationsMigrated: true },
			{ key: 'mig441-padded-subsite-context', engine: 'mysql', layout: 'fresh', from_version: '4.4.1', legacy_table_mode: 'blog_prefix', seed_notification: true, subsite_context: true, expectNotificationsMigrated: true },
		];
		for (const p of plans) {
			log(`Running migration scenario ${p.key}`);
			const env = await startEnv(p.key, p.engine, p.layout);
			const r = runProbe(env, { action: 'run_migration', from_version: p.from_version, legacy_table_mode: p.legacy_table_mode, seed_notification: p.seed_notification, subsite_context: p.subsite_context }, p.key);
			const cls = classifyMigration(r, p);
			report.migrations[p.key] = { ...r, ...cls, scenario: p, engine_version: env.eng.version };
			log(`  ${p.key}: ${cls.classification} (failed=${cls.failed_checks.length}, unpadded wp_options q during mig=${cls.unpadded_wp_options_queries_during_migration}, cn ${r.cn_count_before}->${r.cn_count_after})`);
		}

		// Non-1 network context check (network ID 5 with PRIMARY_NETWORK_ID=5, main blog ID != 5).
		for (const [key, engKey, layout] of [['non1-padded', 'mysql', 'fresh'], ['non1-legacy', 'mysql', 'legacy']]) {
			log(`Running non-1 network check ${key}`);
			const env = await startEnv(key, engKey, layout);
			const r = runProbe(env, { action: 'non1_network_check', primary_network_id: 5 }, key);
			report.non1_network[key] = {
				...r,
				classification: r.matches_main_blog ? 'verified_compatible' : (r.top_exception || r._child_exit !== 0 || r.get_global_option_result === undefined ? 'inconclusive' : 'confirmed_non_blocking_defect'),
				analysis: 'Tests WP_Helper::get_global_option fallback which switches blog to get_main_network_id() (network ID) instead of get_main_site_id() (main blog ID).',
			};
			log(`  ${key}: matches_main_blog=${r.matches_main_blog}, queried=${JSON.stringify(r.options_tables_queried_during_get_global)}`);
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
