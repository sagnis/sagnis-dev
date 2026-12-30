#!/usr/bin/env node
/**
 * Native PostgreSQL verification of WordPress Databases Support (PostgreSQL backend) — Sagnis #273.
 * Tests fresh browser install, direct/programmatic install, site 2 creation, switching/restoration,
 * schema upgrade, site deletion, shared users/roles, legacy-layout DB, and wpdb prefix contract.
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
const reportPath = getOpt('report', '/tmp/issue273-native-report.json');
const WDS_SHA = '7ded50e8cb88e9be50f2b68cbba3b51db9fefb13';
const ADMIN_PASS = 'AdminPass-12345678';
const log = (m) => console.log(`[issue273] ${m}`);

function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => { const p = srv.address().port; srv.close(() => resolve(p)); });
	});
}

function pgAdmin(payload) {
	const script = path.join(__dirname, 'issue273-pg-admin.php');
	return JSON.parse(execFileSync('php', [script, JSON.stringify(payload)], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }));
}

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(32).toString('hex');
	const lines = [
		'<?php', "$table_prefix = 'wp_';",
		`define('DB_ENGINE', 'postgresql');`,
		`define('DB_NAME', ${JSON.stringify(cfg.dbName)});`, `define('DB_USER', 'postgres');`,
		`define('DB_PASSWORD', ${JSON.stringify(cfg.dbPass)});`, `define('DB_HOST', ${JSON.stringify(`127.0.0.1:${cfg.dbPort}`)});`,
		`define('DB_CHARSET', 'utf8');`, `define('DB_COLLATE', '');`,
		`define('WP_DEBUG', true);`, `define('WP_DEBUG_LOG', true);`, `define('WP_DEBUG_DISPLAY', false);`,
		`define('AUTOMATIC_UPDATER_DISABLED', true);`, `define('WP_AUTO_UPDATE_CORE', false);`, `define('DISABLE_WP_CRON', true);`,
	];
	if (cfg.legacyWidth0) {
		lines.push(`define('SAGNIS_SITE_TABLE_WIDTH', 0);`);
	}
	if (cfg.predefinedMultisite) {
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
	const wdsTgz = path.join(cacheDir, `wordpress-databases-support-${WDS_SHA}.tar.gz`);
	if (!fs.existsSync(wdsTgz)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', `https://codeload.github.com/adamziel/wordpress-databases-support/tar.gz/${WDS_SHA}`, '-o', wdsTgz]);
	}
	const wdsExtract = fs.mkdtempSync(path.join(os.tmpdir(), 's273-wds-'));
	execFileSync('tar', ['xzf', wdsTgz, '-C', wdsExtract]);
	const pluginSrc = path.join(wdsExtract, `wordpress-databases-support-${WDS_SHA}`);
	const pluginSha = crypto.createHash('sha256').update(fs.readFileSync(wdsTgz)).digest('hex');

	const startedContainers = [];
	const cleanup = () => {
		for (const c of startedContainers) { try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {} }
	};
	process.on('SIGINT', () => { cleanup(); process.exit(130); });
	process.on('SIGTERM', () => { cleanup(); process.exit(143); });

	// Start PostgreSQL 16 container.
	const pgPort = await findFreePort();
	const pgPass = crypto.randomBytes(10).toString('hex');
	const pgContainer = `s273-pg-${process.pid}`;
	const dr = spawnSync('docker', ['run', '-d', '--name', pgContainer, '-e', `POSTGRES_PASSWORD=${pgPass}`, '-p', `127.0.0.1:${pgPort}:5432`, 'postgres:16'], { encoding: 'utf8' });
	if (dr.status !== 0) throw new Error(`docker run postgres:16 failed: ${dr.stderr}`);
	startedContainers.push(pgContainer);
	let pgVersion = null;
	for (let i = 0; i < 90; i++) {
		try {
			const v = pgAdmin({ host: '127.0.0.1', port: pgPort, user: 'postgres', password: pgPass, action: 'version' });
			pgVersion = v.short || v.version;
			break;
		} catch {}
		await new Promise((r) => setTimeout(r, 2000));
	}
	if (!pgVersion) throw new Error('PostgreSQL never ready');
	log(`PostgreSQL ready: ${pgVersion}`);

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's273-native-'));
	const runTag = crypto.randomBytes(4).toString('hex');
	const report = {
		ticket: 273,
		started_at: new Date().toISOString(),
		product: {
			name: 'WordPress Databases Support (adamziel/wordpress-databases-support)',
			upstream_commit: WDS_SHA,
			branch: 'trunk',
			plugin_version_header: '0.1.0',
			commit_tarball_sha256: pluginSha,
			edition: 'PostgreSQL backend (local driver)',
		},
		postgresql_version: pgVersion,
		php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		pdo_pgsql_loaded: execFileSync('php', ['-r', 'echo extension_loaded("pdo_pgsql") ? "yes" : "no";'], { encoding: 'utf8' }).trim(),
		zip_sha256: crypto.createHash('sha256').update(fs.readFileSync(zipPath)).digest('hex'),
		scenarios: {},
	};

	function pgExec(env, payload) {
		return pgAdmin({ host: '127.0.0.1', port: pgPort, user: 'postgres', password: pgPass, ...payload });
	}

	function physicalSnapshot(env) {
		const tables = pgExec(env, { action: 'tables', db: env.dbName }) || [];
		const out = { tables, options: {}, blogs: {}, posts: {}, sitemeta: [], counts: {}, usermeta_cap_keys: [] };
		for (const t of tables) {
			if (!/^[a-zA-Z0-9_]+$/.test(t)) continue;
			if (/options$/.test(t)) {
				const r = pgExec(env, { action: 'query', db: env.dbName, sql: `SELECT option_name, option_value FROM "${t}" WHERE option_name IN ('home','siteurl','blogname')` });
				const m = {};
				for (const row of r.rows || []) m[row.option_name] = row.option_value;
				if (Object.keys(m).length) out.options[t] = m;
			} else if (/blogs$/.test(t)) {
				const r = pgExec(env, { action: 'query', db: env.dbName, sql: `SELECT blog_id, domain, path FROM "${t}" ORDER BY blog_id` });
				if (!r.error) out.blogs[t] = r.rows || [];
			} else if (/posts$/.test(t)) {
				const r = pgExec(env, { action: 'query', db: env.dbName, sql: `SELECT post_title FROM "${t}" WHERE post_title LIKE 'PG_%POST' OR post_title LIKE 'Site%' ORDER BY post_title LIMIT 10` });
				if (!r.error && (r.rows || []).length) out.posts[t] = (r.rows || []).map((x) => x.post_title);
			} else if (t === 'wp_sitemeta') {
				const r = pgExec(env, { action: 'query', db: env.dbName, sql: `SELECT meta_key, meta_value FROM "${t}" ORDER BY meta_id ASC LIMIT 30` });
				out.sitemeta = r.rows || [];
			}
			const c = pgExec(env, { action: 'query', db: env.dbName, sql: `SELECT COUNT(*) AS c FROM "${t}"` });
			if (c.rows && c.rows[0]) out.counts[t] = Number(c.rows[0].c);
		}
		const um = tables.filter((t) => /usermeta$/.test(t))[0];
		if (um) {
			const r = pgExec(env, { action: 'query', db: env.dbName, sql: `SELECT DISTINCT meta_key FROM "${um}" WHERE meta_key LIKE '%capabilities' ORDER BY meta_key` });
			out.usermeta_cap_keys = (r.rows || []).map((x) => x.meta_key);
		}
		return out;
	}

	function runProbe(env, payload, label, httpHost) {
		const pf = path.join(env.envDir, `payload-${label}-${Date.now()}.json`);
		const rf = path.join(env.envDir, `result-${label}-${Date.now()}.json`);
		fs.writeFileSync(pf, JSON.stringify({ ...payload, admin_pass: ADMIN_PASS }));
		const r = runPhpFile(path.join(__dirname, 'issue273-pg-probe.php'), env.wpDir, {
			S273_WPDIR: env.wpDir,
			S273_PAYLOAD: pf,
			S273_OUT: rf,
			S273_HTTP_HOST: httpHost || env.httpHost || 'localhost',
			S273_HOOK_LOG: path.join(env.envDir, `probe-hooks-${label}-${Date.now()}.log`),
			S273_CAPTURE_DIE: '1',
		}, 180000);
		let res = {};
		if (fs.existsSync(rf)) {
			try { res = JSON.parse(fs.readFileSync(rf, 'utf8')); } catch (e) { res = { result_parse_error: e.message }; }
		}
		res._child_exit = r.status;
		res._signal = r.signal;
		res._stdout_tail = (r.stdout || '').slice(-700);
		res._stderr_tail = (r.stderr || '').slice(-700);
		return res;
	}

	async function startEnv(key, opts = {}) {
		const dbName = `s273_${runTag}_${key}`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 60);
		pgExec({ dbName }, { action: 'drop_db', db: dbName });
		pgAdmin({ host: '127.0.0.1', port: pgPort, user: 'postgres', password: pgPass, action: 'create_db', db: dbName });

		const envDir = path.join(workRoot, key);
		fs.mkdirSync(envDir, { recursive: true });
		execFileSync('unzip', ['-q', '-o', zipPath, '-d', envDir], { stdio: ['ignore', 'pipe', 'pipe'] });
		const wpDir = path.join(envDir, 'wordpress');
		const pluginDir = path.join(wpDir, 'wp-content', 'plugins', 'wordpress-databases-support');
		fs.cpSync(pluginSrc, pluginDir, { recursive: true });

		// Install db.php drop-in from official db.copy replacing placeholder path.
		const dbCopy = fs.readFileSync(path.join(pluginSrc, 'db.copy'), 'utf8').replace('{WORDPRESS_DATABASES_SUPPORT_IMPLEMENTATION_FOLDER_PATH}', pluginDir);
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'db.php'), dbCopy);

		// Hook recorder mu-plugin + offline HTTP filter.
		fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's273-hook-recorder.php'), `<?php
$GLOBALS['S273_HOOKS_FIRED'] = isset($GLOBALS['S273_HOOKS_FIRED']) ? $GLOBALS['S273_HOOKS_FIRED'] : array();
foreach ( array( 'wp_before_install_schema', 'wp_install' ) as $hk ) {
	add_action( $hk, static function () use ( $hk ) {
		$GLOBALS['S273_HOOKS_FIRED'][] = $hk;
		$f = getenv( 'S273_HOOK_LOG' );
		if ( $f ) { @file_put_contents( $f, $hk . "\\n", FILE_APPEND ); }
	}, 1, 0 );
}
`);
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's273-die-capture.php'), `<?php
if ( getenv( 'S273_CAPTURE_DIE' ) !== '1' ) { return; }
add_filter( 'wp_die_handler', static function () {
	return static function ( $message, $title, $args ) {
		$cleanMsg = trim( preg_replace( '/\\s+/', ' ', preg_replace( '/<[^>]+>/', ' ', (string) $message ) ) );
		$cleanTitle = trim( preg_replace( '/<[^>]+>/', ' ', (string) $title ) );
		throw new RuntimeException( 'WP_DIE [' . $cleanTitle . ']: ' . $cleanMsg );
	};
}, 1 );
`);
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's273-offline.php'), `<?php
add_filter('pre_http_request', static function ($pre, $args, $url) {
	$host = wp_parse_url($url, PHP_URL_HOST);
	if (in_array($host, array('127.0.0.1', 'localhost'), true)) { return $pre; }
	return array('response'=>array('code'=>200,'message'=>'OK'),'headers'=>array('content-type'=>'application/json'),'body'=>wp_json_encode(array('plugins'=>array(),'themes'=>array(),'no_update'=>array(),'translations'=>array(),'offers'=>array())),'cookies'=>array());
}, 999, 3);
`);

		const env = { key, envDir, wpDir, dbName, opts };
		return env;
	}

	async function runBrowserInstall(env, cfgOpts) {
		const httpPort = await findFreePort();
		const host = `127.0.0.1:${httpPort}`;
		const domain = host;
		writeWpConfig(env.wpDir, { dbName: env.dbName, dbPort: pgPort, dbPass: pgPass, domain, ...cfgOpts });
		const hookLog = path.join(env.envDir, 'http-hooks.log');
		if (fs.existsSync(hookLog)) fs.unlinkSync(hookLog);
		const router = path.join(env.envDir, 'router.php');
		fs.writeFileSync(router, `<?php
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$full = realpath(${JSON.stringify(env.wpDir)} . $path);
if (false !== $full && str_starts_with($full, ${JSON.stringify(env.wpDir)}) && (is_file($full) || is_dir($full))) { return false; }
chdir(${JSON.stringify(env.wpDir)}); require ${JSON.stringify(env.wpDir)} . '/index.php'; return true;
`);
		const srv = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', env.wpDir, router], {
			cwd: env.wpDir, detached: true,
			stdio: ['ignore', 'pipe', 'pipe'],
			env: { ...process.env, S273_HOOK_LOG: hookLog },
		});
		const result = { base: `http://${host}`, host };
		try {
			let up = false;
			for (let i = 0; i < 80; i++) {
				if (srv.exitCode !== null) break;
				try { const r = await fetch(`${result.base}/wp-login.php`, { redirect: 'manual', signal: AbortSignal.timeout(4000) }); if (r.status > 0) { up = true; break; } } catch {}
				await new Promise((r) => setTimeout(r, 500));
			}
			if (!up) { result.error = 'php -S server did not become reachable'; return result; }
			const r0 = await fetch(`${result.base}/wp-admin/install.php`, { redirect: 'manual', signal: AbortSignal.timeout(60000) });
			const b0 = await r0.text();
			result.step0_status = r0.status;
			result.step0_excerpt = b0.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 600);
			if (r0.status === 200) {
				const inst = await fetch(`${result.base}/wp-admin/install.php?step=2`, {
					method: 'POST',
					headers: { 'content-type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({ weblog_title: `PG Browser ${env.key}`, user_name: 'admin', admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS, admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
					redirect: 'manual',
					signal: AbortSignal.timeout(180000),
				});
				const body = await inst.text();
				result.step2_status = inst.status;
				result.step2_location = inst.headers.get('location') || null;
				const dieMatch = body.match(/<div class="wp-die-message">([\s\S]*?)<\/div>/);
				result.step2_die_message = dieMatch ? dieMatch[1].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 700) : null;
				result.step2_success_markers = { has_success_exclamation: body.includes('Success!'), has_sagnis_installed: body.includes('Sagnis has been installed'), has_database_error: body.toLowerCase().includes('database error'), has_error_occurred: body.includes('Error occurred') };
				result.step2_text_excerpt = body.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 900);
			}
		} catch (e) {
			result.fetch_exception = String(e && e.message || e);
		} finally {
			try { process.kill(-srv.pid, 'SIGKILL'); } catch {}
			try { srv.kill('SIGKILL'); } catch {}
		}
		result.hooks_fired_during_http_install = fs.existsSync(hookLog) ? fs.readFileSync(hookLog, 'utf8').trim().split('\n').filter(Boolean) : [];
		return result;
	}

	function runLifecycleSteps(env, httpHost, scenarioEntry, prefixNote) {
		// Site 2 creation.
		const c2 = runProbe(env, { action: 'create_site2' }, 'create_site2', httpHost);
		const physAfterCreate = physicalSnapshot(env);
		scenarioEntry.site2_creation = {
			completed_normally: c2.completed_normally,
			create_blog_result: c2.create_blog_result || null,
			site2_info: c2.site2_info || null,
			top_exception: c2.top_exception || null,
			physical_new_post_tables: Object.keys(physAfterCreate.posts),
			blogs: physAfterCreate.blogs,
		};
		const newBlogId = (typeof c2.create_blog_result === 'number') ? c2.create_blog_result : (c2.site2_info ? c2.site2_info.blog_id : 2);

		// Roles and switching.
		const rs = runProbe(env, { action: 'roles_and_switch' }, 'roles_and_switch', httpHost);
		scenarioEntry.roles_and_switch = {
			completed_normally: rs.completed_normally,
			editor_uid: rs.editor_uid,
			shared_users_table: rs.shared_users_table_all_sites,
			roles_info: rs.roles_info || null,
			admin_auth_ok: rs.roles_table_after ? rs.roles_table_after.admin_auth_ok : null,
			top_exception: rs.top_exception || null,
			usermeta_cap_keys_physical: physicalSnapshot(env).usermeta_cap_keys,
		};

		// Schema upgrade (dbDelta + make_db_current_silent).
		const su = runProbe(env, { action: 'schema_upgrade' }, 'schema_upgrade', httpHost);
		const physAfterSchema = physicalSnapshot(env);
		scenarioEntry.schema_upgrade = {
			completed_normally: su.completed_normally,
			blog_id_at_shutdown: su.blog_id_at_shutdown,
			dbDelta_create: su.dbDelta_create || null,
			dbDelta_alter: su.dbDelta_alter || null,
			make_db_current_silent_returned: su.make_db_current_silent_returned || false,
			make_db_current_silent_exception: su.make_db_current_silent_exception || null,
			make_db_current_silent_last_error: su.make_db_current_silent_last_error || null,
			make_db_current_silent_html_tail: su.make_db_current_silent_html_tail || null,
			top_exception: su.top_exception || null,
			test_table_present_after: physAfterSchema.tables.includes(`${env.opts.predefinedMultisite || env.opts.legacyWidth0 ? 'wp_' : 'wp_'}s273_delta_test`) || physAfterSchema.tables.some((t) => t.endsWith('s273_delta_test')),
			pg_silent_rerun_succeeded_on_existing_schema: su.pg_silent_rerun_succeeded_on_existing_schema !== undefined ? su.pg_silent_rerun_succeeded_on_existing_schema : null,
			pg_silent_rerun_exception: su.pg_silent_rerun_exception || null,
			show_tables_like_site: su.show_tables_like_site || null,
		};

		// Site deletion.
		const del = runProbe(env, { action: 'delete_site', blog_id: newBlogId }, 'delete_site', httpHost);
		const physAfterDel = physicalSnapshot(env);
		const tablesBeforeDel = physicalSnapshotTablesCount(physAfterSchema);
		scenarioEntry.site_deletion = {
			completed_normally: del.completed_normally,
			delete_result: del.delete_result !== undefined ? del.delete_result : null,
			delete_exception: del.delete_exception || null,
			top_exception: del.top_exception || null,
			delete_last_error: del.delete_last_error || null,
			blogs_after: del.blogs_rows_after || null,
			physical_table_count_before: tablesBeforeDel,
			physical_table_count_after: physAfterDel.tables.length,
			blog_still_in_wp_blogs: JSON.stringify(physAfterDel.blogs).includes(`"blog_id":"${newBlogId}"`),
		};
		scenarioEntry.prefix_contract = runProbe(env, { action: 'prefix_contract' }, 'prefix_contract', httpHost);
	}

	function physicalSnapshotTablesCount(snap) { return snap.tables.length; }

	try {
		// Scenario 1: Fresh browser install on default Sagnis config with PostgreSQL backend.
		{
			const key = 'browser-pgsql-default';
			log(`Running ${key}`);
			const env = await startEnv(key, {});
			const browser = await runBrowserInstall(env, { legacyWidth0: false });
			env.httpHost = browser.host;
			const freshInspect = runProbe(env, { action: 'inspect' }, 'inspect-after-browser', browser.host);
			const phys = physicalSnapshot(env);
			const entry = {
				mode: 'Fresh browser installation via wp-admin/install.php (Sagnis default config)',
				browser_install: browser,
				fresh_request_inspect: freshInspect,
				physical_after_install: phys,
			};
			// Run lifecycle only if browser install created network tables.
			if (phys.tables.some((t) => t.endsWith('blogs')) && phys.tables.some((t) => t.endsWith('options'))) {
				runLifecycleSteps(env, browser.host, entry);
			}
			report.scenarios[key] = entry;
			log(`${key}: step2=${browser.step2_status}, tables=${phys.tables.length}, freshInspect completed=${freshInspect.completed_normally}`);
		}

		// Scenario 2: Direct/programmatic wp_install() on default Sagnis config with PostgreSQL backend.
		{
			const key = 'programmatic-pgsql-default';
			log(`Running ${key}`);
			const env = await startEnv(key, {});
			writeWpConfig(env.wpDir, { dbName: env.dbName, dbPort: pgPort, dbPass: pgPass, domain: 'localhost', legacyWidth0: false });
			env.httpHost = 'localhost';
			const installProbe = runProbe(env, { action: 'install_programmatic', define_installing: true, request_uri: '/wp-admin/install.php' }, 'programmatic-install', 'localhost');
			const physAfterInstall = physicalSnapshot(env);
			const freshInspect = runProbe(env, { action: 'inspect' }, 'inspect-after-programmatic', 'localhost');
			const physAfterFresh = physicalSnapshot(env);
			const entry = {
				mode: 'Direct/programmatic wp_install() call on Sagnis default config',
				install_probe: installProbe,
				physical_after_install: physAfterInstall,
				fresh_request_inspect: freshInspect,
				physical_after_fresh_request: physAfterFresh,
			};
			if (physAfterFresh.tables.some((t) => t.endsWith('options'))) {
				runLifecycleSteps(env, 'localhost', entry);
			}
			report.scenarios[key] = entry;
			log(`${key}: install completed=${installProbe.completed_normally}, hooks=${JSON.stringify(installProbe.hooks_fired_in_call)}, tables_after_install=${physAfterInstall.tables.length}, fresh_request_completed=${freshInspect.completed_normally}`);
		}

		// Scenario 3: Legacy-layout (unpadded width 0) programmatic install and site 2.
		{
			const key = 'programmatic-pgsql-legacy-width0';
			log(`Running ${key}`);
			const env = await startEnv(key, { legacyWidth0: true });
			writeWpConfig(env.wpDir, { dbName: env.dbName, dbPort: pgPort, dbPass: pgPass, domain: 'localhost', legacyWidth0: true });
			env.httpHost = 'localhost';
			const installProbe = runProbe(env, { action: 'install_programmatic', define_installing: true, request_uri: '/wp-admin/install.php' }, 'programmatic-install', 'localhost');
			const freshInspect = runProbe(env, { action: 'inspect' }, 'inspect-after-programmatic', 'localhost');
			const physAfterFresh = physicalSnapshot(env);
			const entry = {
				mode: 'Direct/programmatic install with SAGNIS_SITE_TABLE_WIDTH=0 (legacy unpadded layout)',
				install_probe: installProbe,
				fresh_request_inspect: freshInspect,
				physical_after_install: physAfterFresh,
			};
			if (physAfterFresh.tables.some((t) => t.endsWith('options'))) {
				runLifecycleSteps(env, 'localhost', entry);
			}
			report.scenarios[key] = entry;
			log(`${key}: install completed=${installProbe.completed_normally}, tables=${physAfterFresh.tables.length}`);
		}

		// Scenario 4: runtime site lifecycle on existing partial PostgreSQL tables (data-only network rows seeded)
		// — explicitly separated from fresh-install defect so wpdb site-prefix behavior can be measured.
		{
			const key = 'runtime-lifecycle-on-existing-partial-tables';
			log(`Running ${key}`);
			const env = await startEnv(key, {});
			writeWpConfig(env.wpDir, { dbName: env.dbName, dbPort: pgPort, dbPass: pgPass, domain: 'localhost', legacyWidth0: false });
			env.httpHost = 'localhost';
			const ip = runProbe(env, { action: 'install_programmatic', define_installing: true, request_uri: '/wp-admin/install.php' }, 'initial-attempt', 'localhost');
			const seed = runProbe(env, { action: 'seed_network_rows', domain: 'localhost' }, 'seed-network', 'localhost');
			const beforeC2 = physicalSnapshot(env);
			// Create wp-config MULTISITE constants for subsequent wp-load (simulating post-install multisite config presence)
			let cfgTxt = fs.readFileSync(path.join(env.wpDir, 'wp-config.php'), 'utf8');
			if (!cfgTxt.includes("define('MULTISITE'")) {
				const extraW = env.opts.legacyWidth0 ? '' : "define('SAGNIS_SITE_TABLE_WIDTH', 5);\n";
				cfgTxt = cfgTxt.replace("/* That's all, stop editing! Happy publishing. */", "define('WP_ALLOW_MULTISITE', true);\ndefine('MULTISITE', true);\ndefine('SUBDOMAIN_INSTALL', false);\ndefine('DOMAIN_CURRENT_SITE', 'localhost');\ndefine('PATH_CURRENT_SITE', '/');\ndefine('SITE_ID_CURRENT_SITE', 1);\ndefine('BLOG_ID_CURRENT_SITE', 1);\n" + extraW + "/* That's all, stop editing! Happy publishing. */");
				fs.writeFileSync(path.join(env.wpDir, 'wp-config.php'), cfgTxt);
			}
			const freshInspect = runProbe(env, { action: 'inspect' }, 'inspect-seeded', 'localhost');
			const entry = { mode: 'Runtime wpdb lifecycle on existing tables after install failure (data-only network rows seeded; no table renames)', initial_install_exception: (ip.install_exception || ip.top_exception || ip.wp_load_exception || null), seed_probe: seed, fresh_inspect_after_seed: freshInspect, physical_after_seed: beforeC2 };
			runLifecycleSteps(env, 'localhost', entry);
			report.scenarios[key] = entry;
			log(`${key}: site2 created=${entry.site2_creation && entry.site2_creation.create_blog_result}, roles_ok=${entry.roles_and_switch && entry.roles_and_switch.shared_users_table}`);
		}

		// Scenario 5: Runtime site lifecycle on synthetic legacy-layout (width 0) network tables.
		{
			const key = 'runtime-lifecycle-legacy-width0';
			log(`Running ${key}`);
			const env = await startEnv(key, { legacyWidth0: true });
			writeWpConfig(env.wpDir, { dbName: env.dbName, dbPort: pgPort, dbPass: pgPass, domain: 'localhost', legacyWidth0: true });
			env.httpHost = 'localhost';
			const ip = runProbe(env, { action: 'install_programmatic', define_installing: true, request_uri: '/wp-admin/install.php' }, 'initial-attempt', 'localhost');
			// Create only missing network tables via core dbDelta on the disposable fresh test DB (no table renames/migrations).
			const seedDbPhp = path.join(env.envDir, 'seed-legacy-ms-tables.php');
			fs.writeFileSync(seedDbPhp, `<?php
$_SERVER['HTTP_HOST']='localhost'; $_SERVER['REQUEST_URI']='/'; $_SERVER['PHP_SELF']='/index.php'; $_SERVER['SCRIPT_NAME']='/index.php';
require ${JSON.stringify(env.wpDir + '/wp-load.php')};
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
global $wpdb;
sagnis_bind_network_tables();
dbDelta( wp_get_db_schema( 'ms_global' ) );
file_put_contents(${JSON.stringify(path.join(env.envDir, 'seed-ddl.json'))}, json_encode(array('last_error'=>$wpdb->last_error, 'tables'=>$wpdb->get_col("SELECT tablename FROM pg_tables WHERE schemaname='public'"))));
`);
			const ddlRun = runPhpFile(seedDbPhp, env.wpDir, { S273_CAPTURE_DIE: '1' });
			const seedRows = runProbe(env, { action: 'seed_network_rows', domain: 'localhost' }, 'seed-rows', 'localhost');
			let cfgTxt = fs.readFileSync(path.join(env.wpDir, 'wp-config.php'), 'utf8');
			cfgTxt = cfgTxt.replace("/* That's all, stop editing! Happy publishing. */", "define('WP_ALLOW_MULTISITE', true);\ndefine('MULTISITE', true);\ndefine('SUBDOMAIN_INSTALL', false);\ndefine('DOMAIN_CURRENT_SITE', 'localhost');\ndefine('PATH_CURRENT_SITE', '/');\ndefine('SITE_ID_CURRENT_SITE', 1);\ndefine('BLOG_ID_CURRENT_SITE', 1);\n/* That's all, stop editing! Happy publishing. */");
			fs.writeFileSync(path.join(env.wpDir, 'wp-config.php'), cfgTxt);
			const freshInspect = runProbe(env, { action: 'inspect' }, 'inspect-legacy-synth', 'localhost');
			const entry = {
				mode: 'Runtime wpdb lifecycle on legacy unpadded layout (width 0) after install failure (only missing ms_global tables added via core dbDelta, data-only network rows seeded; no table renames)',
				initial_install_exception: (ip.install_exception || ip.top_exception || ip.wp_load_exception || null),
				ddl_seed_exit: ddlRun.status,
				ddl_seed_json: fs.existsSync(path.join(env.envDir, 'seed-ddl.json')) ? JSON.parse(fs.readFileSync(path.join(env.envDir, 'seed-ddl.json'), 'utf8')) : null,
				seed_rows_completed: seedRows.completed_normally,
				seed_rows_detail: seedRows,
				fresh_inspect: freshInspect,
			};
			runLifecycleSteps(env, 'localhost', entry);
			report.scenarios[key] = entry;
			log(`${key}: fresh completed=${freshInspect.completed_normally} ms=${freshInspect.state_after_bootstrap && freshInspect.state_after_bootstrap.is_multisite} site2=${entry.site2_creation && entry.site2_creation.create_blog_result}`);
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
