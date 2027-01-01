#!/usr/bin/env node
/**
 * Native MySQL 8.4 / MariaDB 11.4 verification for #335-C multilingual provisioning & lifecycle.
 *
 * Usage:
 *   node tests/sagnis/issue335-native.mjs --zip=dist/sagnis-test.zip --report=report.json
 *
 * Covers on fresh DB/networks per scenario (both engines unless noted):
 *  1. Fresh install baseline: in-memory default registry with zero DB option writes on
 *     front-end GET, no link table DDL before admin/provisioning, SUBDOMAIN_INSTALL=false.
 *  2. Provision path `/de/` with real wpmu_create_blog: width-5 `sagnis_00002_` tables,
 *     public=1, WPLANG=`de_DE` + front-end `get_locale()`=`de_DE`, scheme-consistent
 *     `home`/`siteurl`, inherited theme, starter sample cleanup, pack download warning
 *     path (offline non-fatal failure keeping `WPLANG`), subdomain-on-IP clean rejection,
 *     role allowlist and admin-only SSRF reachability prechecks, zero mails.
 *  3. Links & site-group boundaries on real DB: single global unpadded `translation_links`
 *     table with unique keys, postmeta mirror 1:1, `get_translations` URL with `/de/`,
 *     cross-group link rejection, same locale `en_US` in two groups on different blogs,
 *     move guards (linked/occupied/group default), delete-group guards, group reorder.
 *  4. Preflight WP_Error failure with zero partial sites/registry state and lock release,
 *     non-destructive active toggle guards (`blog_id=1`, group default), link preservation
 *     on deactivation, WPLANG drift detection and one-blog-only resync.
 *  5. Domain network (`Host: langtest.test` HTTP install): path + subdomain + custom domain
 *     coexist and resolve natively via ms-settings with explicit Host headers, scoped
 *     `COOKIE_DOMAIN=.langtest.test` on main/subdomain login cookies vs host-only custom
 *     domain cookies, zero `sagnis_domain_mapping` blogmeta rows, SUBDOMAIN_INSTALL untouched.
 *  6. Custom site-table width 3 via `sagnis.site_table_width` filter (MySQL): `sagnis_001_`,
 *     `sagnis_002_`, `sagnis_003_` prefixes, unpadded global link table and domain edit.
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import http from 'node:http';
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
const reportPath = getOpt('report', path.join(os.tmpdir(), 'issue335-native-report.json'));
const ADMIN_USER = 'admin';
const ADMIN_PASS = 'AdminPass-12345678';
const DOMAIN_HOST = 'langtest.test';
const log = (m) => console.log(`[issue335-native] ${m}`);
const activePhpServers = new Set();

function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => { const p = srv.address().port; srv.close(() => resolve(p)); });
	});
}
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));

function mysqlAdmin(payload) {
	const r = spawnSync('php', [path.join(__dirname, 'issue228-db-admin.php'), JSON.stringify(payload)], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
	if (r.status !== 0) throw new Error(`mysqlAdmin failed: ${r.stderr}`);
	return JSON.parse(r.stdout);
}
function sha256File(p) { return crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex'); }
function snippet(v, max = 1200) {
	try {
		const s = typeof v === 'string' ? v : JSON.stringify(v);
		return s.length > max ? s.slice(0, max) + '…' : s;
	} catch { return String(v).slice(0, max); }
}

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(24).toString('hex');
	const lines = [
		'<?php',
		`$table_prefix = ${JSON.stringify(cfg.tablePrefix)};`,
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
		`define('DISABLE_WP_CRON', true);`,
	];
	lines.push(
		`define('AUTH_KEY', '${salt()}');`, `define('SECURE_AUTH_KEY', '${salt()}');`, `define('LOGGED_IN_KEY', '${salt()}');`, `define('NONCE_KEY', '${salt()}');`,
		`define('AUTH_SALT', '${salt()}');`, `define('SECURE_AUTH_SALT', '${salt()}');`, `define('LOGGED_IN_SALT', '${salt()}');`, `define('NONCE_SALT', '${salt()}');`,
		`/* That's all, stop editing! Happy publishing. */`,
		`if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }`,
		`require_once ABSPATH . 'wp-settings.php';`,
		'',
	);
	const envTmpDir = path.join(wpDir, 'wp-content', 'uploads', 'sagnis-test-tmp');
	fs.mkdirSync(envTmpDir, { recursive: true });
	lines.splice(lines.indexOf(`/* That's all, stop editing! Happy publishing. */`), 0, `define('WP_TEMP_DIR', ${JSON.stringify(envTmpDir)});`);
	fs.writeFileSync(path.join(wpDir, 'wp-config.php'), lines.join('\n'));
}

function makeMuPluginCode(token, widthFilter = null) {
	const widthPhp = Number.isInteger(widthFilter)
		? `function s335_guard_width_filter( $width ) { return ${widthFilter}; }\nadd_filter( 'sagnis.site_table_width', 's335_guard_width_filter', 1, 1 );\n`
		: '';
	return `<?php

function s335_guard_no_mail( $pre ) {
	if ( function_exists( 'get_site_option' ) && is_multisite() ) {
		update_site_option( 's335_mail_counter', (int) get_site_option( 's335_mail_counter', 0 ) + 1 );
	}
	return true;
}
add_filter( 'pre_wp_mail', 's335_guard_no_mail', 10, 1 );

function s335_guard_http_block( $pre, $args, $url ) {
	if ( ! is_multisite() || ! get_site_option( 's335_block_http', false ) ) { return $pre; }
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( in_array( $host, array( '127.0.0.1', 'localhost', '::1' ), true ) ) { return $pre; }
	return array( 'response' => array( 'code' => 503, 'message' => 'Service Unavailable' ), 'headers' => array( 'content-type' => 'text/plain' ), 'body' => 'S335 simulated offline block', 'cookies' => array() );
}
add_filter( 'pre_http_request', 's335_guard_http_block', 9999, 3 );

function s335_guard_site_block( $pre, $data ) {
	if ( ! is_multisite() || ! get_site_option( 's335_block_site_insert', false ) ) { return $pre; }
	return new WP_Error( 'sagnis_site_table_identifier_too_long', 'S335 simulated site table identifier preflight block' );
}
add_filter( 'pre_wp_insert_site', 's335_guard_site_block', 9999, 2 );

function s335_guard_front_json() {
	if ( ! isset( $_GET['s335_probe'] ) || ! is_string( $_GET['s335_probe'] ) || ! hash_equals( (string) S335_TOKEN, $_GET['s335_probe'] ) ) { return; }
	header( 'Content-Type: application/json; charset=utf-8' );
	echo wp_json_encode( array(
		'blog_id'          => get_current_blog_id(),
		'locale'           => get_locale(),
		'home'             => home_url( '/' ),
		'lang_attr'        => get_bloginfo( 'language' ),
		'wplang'           => get_option( 'WPLANG' ),
		'template'         => get_option( 'template' ),
		'stylesheet'       => get_option( 'stylesheet' ),
		'subdomain_install'=> defined( 'SUBDOMAIN_INSTALL' ) ? (bool) SUBDOMAIN_INSTALL : null,
		'cookie_domain'    => defined( 'COOKIE_DOMAIN' ) ? (string) COOKIE_DOMAIN : null,
	) );
	exit;
}
add_action( 'init', 's335_guard_front_json', 1, 0 );
${widthPhp}`;
}

function httpRaw(port, { method = 'GET', path: reqPath = '/', hostHeader = '', headers = {}, body = '', timeoutMs = 180000 } = {}) {
	return new Promise((resolve) => {
		const host = hostHeader || `127.0.0.1:${port}`;
		const allHeaders = { ...headers, Host: host };
		if (body && !allHeaders['Content-Length']) allHeaders['Content-Length'] = Buffer.byteLength(body);
		const req = http.request({ host: '127.0.0.1', port, method, path: reqPath, headers: allHeaders, timeout: timeoutMs }, (res) => {
			const chunks = [];
			res.on('data', (c) => chunks.push(c));
			res.on('end', () => resolve({ status: res.statusCode || 0, headers: res.headers, body: Buffer.concat(chunks).toString('utf8') }));
			res.on('error', (e) => resolve({ status: 0, headers: {}, body: '', error: String(e && e.message || e) }));
		});
		req.on('timeout', () => req.destroy(new Error('HTTP socket timed out')));
		req.on('error', (e) => resolve({ status: 0, headers: {}, body: '', error: String(e && e.message || e) }));
		if (body) req.write(body);
		req.end();
	});
}

function redactCookies(cookies) {
	return (Array.isArray(cookies) ? cookies : cookies ? [cookies] : []).map((line) => String(line).replace(/^[^=]+=[^;]*/, (m) => m.split('=')[0] + '=<redacted>'));
}

async function runBrowserInstall(env, title) {
	const r0 = await httpRaw(env.httpPort, { path: '/wp-admin/install.php', hostHeader: env.defaultHostHeader, timeoutMs: 90000 });
	const out = { step0_status: r0.status };
	if (r0.status === 200) {
		const params = new URLSearchParams({
			weblog_title: title, user_name: ADMIN_USER, admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS,
			admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress',
		});
		const r2 = await httpRaw(env.httpPort, {
			method: 'POST', path: '/wp-admin/install.php?step=2', hostHeader: env.defaultHostHeader,
			headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: params.toString(), timeoutMs: 180000,
		});
		out.step2_status = r2.status;
		out.step2_success = r2.body.includes('Sagnis has been installed') || r2.body.includes('Success!');
		if (!out.step2_success) out.step2_tail = r2.body.slice(-1500);
	} else {
		out.step0_tail = r0.body.slice(-1000);
	}
	return out;
}

async function makeEnv(eng, workRoot, runTag, slug, { tablePrefix = 'sagnis_', widthFilter = null, installHost = '' } = {}) {
	const dbName = `s335_${runTag}_${slug}`.replace(/[^a-z0-9_]/gi, '_').slice(0, 58);
	const conn = { host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass };
	mysqlAdmin({ ...conn, action: 'drop_db', name: dbName });
	mysqlAdmin({ ...conn, action: 'create_db', name: dbName });

	const envDir = path.join(workRoot, slug);
	fs.rmSync(envDir, { recursive: true, force: true });
	fs.mkdirSync(envDir, { recursive: true });
	execFileSync('unzip', ['-q', zipPath, '-d', envDir]);
	const wpDir = path.join(envDir, 'wordpress');
	const httpPort = await findFreePort();
	const defaultHostHeader = installHost || `127.0.0.1:${httpPort}`;
	writeWpConfig(wpDir, { dbName, dbPass: eng.pass, dbPort: eng.port, tablePrefix });

	fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
	const token = crypto.randomBytes(24).toString('hex');
	fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's335-token.php'), `<?php
if ( ! defined( 'S335_TOKEN' ) ) { define( 'S335_TOKEN', ${JSON.stringify(token)} ); }
`);
	fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's335-test-guard.php'), makeMuPluginCode(token, widthFilter));
	fs.copyFileSync(path.join(__dirname, 'issue335-native-probe.php'), path.join(wpDir, 'issue335-native-probe.php'));

	const routerPath = path.join(envDir, 'router.php');
	fs.writeFileSync(routerPath, `<?php
$path = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$root = ${JSON.stringify(wpDir)};
$realRoot = realpath($root);
$full = realpath($root . $path);
if (false !== $full && str_starts_with($full, $realRoot) && (is_file($full) || is_dir($full))) { return false; }
chdir($root);
require $root . '/index.php';
return true;
`);

	const logPath = path.join(envDir, 'php-server.log');
	const probeIssues = [];
	let srv = null;
	let probeCounter = 0;

	const readServerLogSince = (offset) => {
		try {
			const size = fs.statSync(logPath).size;
			if (size <= offset) return '';
			const fd = fs.openSync(logPath, 'r');
			const buf = Buffer.alloc(size - offset);
			fs.readSync(fd, buf, 0, buf.length, offset);
			fs.closeSync(fd);
			return buf.toString('utf8');
		} catch { return ''; }
	};
	const logSize = () => { try { return fs.statSync(logPath).size; } catch { return 0; } };

	const startServer = async () => {
		const fd = fs.openSync(logPath, 'a');
		srv = spawn('php', ['-S', `127.0.0.1:${httpPort}`, '-t', wpDir, routerPath], { cwd: wpDir, detached: true, stdio: ['ignore', fd, fd] });
		activePhpServers.add(srv);
		fs.closeSync(fd);
		for (let i = 0; i < 100; i++) {
			const r = await httpRaw(httpPort, { path: '/wp-login.php', hostHeader: defaultHostHeader, timeoutMs: 5000 });
			if (r.status > 0) return true;
			await sleep(250);
		}
		throw new Error(`HTTP server did not come up for ${slug}`);
	};

	const stopServer = () => {
		if (!srv) return;
		const s = srv; srv = null;
		activePhpServers.delete(s);
		try { process.kill(-s.pid, 'SIGKILL'); } catch {}
		try { s.kill('SIGKILL'); } catch {}
	};

	const runProbe = async (action, extra = {}, hostHeader = null) => {
		const pf = path.join(envDir, `payload-${++probeCounter}-${Date.now()}.json`);
		fs.writeFileSync(pf, JSON.stringify({ action, ...extra }));
		const timeoutMs = action === 'provision' ? 300000 : 120000;
		const r = await httpRaw(httpPort, {
			method: 'POST', path: '/issue335-native-probe.php', hostHeader: hostHeader || defaultHostHeader,
			headers: { 'X-S335-Token': token, 'X-S335-Payload-File': pf, 'Content-Type': 'application/json' },
			body: '{}', timeoutMs,
		});
		const idx = r.body.indexOf('===S335JSON===');
		let parsed = null;
		if (idx !== -1) {
			try { parsed = JSON.parse(r.body.slice(idx + '===S335JSON==='.length).trim()); } catch (e) { parsed = { __harness_error: `JSON parse error: ${e.message}` }; }
		} else {
			parsed = { __harness_error: `Missing JSON marker (HTTP ${r.status} ${r.error || ''})` };
		}
		parsed.__http_status = r.status;
		const hasProblem = parsed.__harness_error || parsed.fatal_caught || parsed.fatal_shutdown_error || (Array.isArray(parsed.php_warnings) && parsed.php_warnings.length > 0) || r.status !== 200;
		if (hasProblem) {
			probeIssues.push({
				probe: action,
				http_status: r.status,
				fatal_caught: parsed.fatal_caught || null,
				fatal_shutdown_error: parsed.fatal_shutdown_error || null,
				php_warnings: Array.isArray(parsed.php_warnings) ? parsed.php_warnings.slice(0, 5) : undefined,
				tail: idx === -1 ? r.body.slice(-1000) : undefined,
			});
		}
		return parsed;
	};

	const frontProbe = async (urlPath, hostHeader = null) => {
		const sep = urlPath.includes('?') ? '&' : '?';
		const r = await httpRaw(httpPort, { path: `${urlPath}${sep}s335_probe=${token}`, hostHeader: hostHeader || defaultHostHeader, timeoutMs: 60000 });
		let json = null;
		try { json = JSON.parse(r.body); } catch {}
		return { status: r.status, json, body_tail: json ? undefined : r.body.slice(-600) };
	};

	const callApi = (method, apiArgs, hostHeader = null) => runProbe('call_api', { method, args: apiArgs }, hostHeader);
	const setFlag = async (key, value) => (await runProbe('set_flag', { key, value })).result;
	const allTables = () => mysqlAdmin({ ...conn, action: 'tables', schemas: [dbName] })[dbName] || [];
	const sqlRows = (sql) => mysqlAdmin({ ...conn, action: 'scalar', db: dbName, sql }).rows;
	const serverLogTail = () => { try { return fs.readFileSync(logPath, 'utf8').slice(-8000); } catch { return ''; } };
	const wpDebugTail = () => { try { return fs.readFileSync(path.join(wpDir, 'wp-content', 'debug.log'), 'utf8').slice(-8000); } catch { return ''; } };

	return {
		envDir, wpDir, dbName, httpPort, token, defaultHostHeader, probeIssues,
		startServer, stopServer, runProbe, frontProbe, callApi, setFlag, allTables, sqlRows,
		readServerLogSince, logSize, serverLogTail, wpDebugTail,
		loginCookies: (hostHeader) => httpRaw(httpPort, {
			method: 'POST', path: '/wp-login.php', hostHeader,
			headers: { 'content-type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams({ log: ADMIN_USER, pwd: ADMIN_PASS, 'wp-submit': 'Log In', redirect_to: `http://${hostHeader}/wp-admin/` }).toString(),
			timeoutMs: 60000,
		}),
	};
}

function newScenario(engine, scenarioType) {
	return { engine, scenario_type: scenarioType, checks: {}, failures: {}, completed_at: null, overall_classification: null };
}
function check(entry, name, cond, detail = undefined) {
	entry.checks[name] = Boolean(cond);
	if (!cond) entry.failures[name] = detail === undefined ? 'condition false' : snippet(detail, 2000);
	return Boolean(cond);
}
function finalizeScenario(entry, env, startedMs) {
	entry.duration_ms = Date.now() - startedMs;
	entry.completed_at = new Date().toISOString();
	entry.probe_issues = env ? env.probeIssues : [];
	const checksPass = Object.keys(entry.checks).length > 0 && Object.values(entry.checks).every(Boolean);
	entry.overall_classification = (checksPass && entry.probe_issues.length === 0 && !entry.harness_error) ? 'verified_compatible' : 'needs_review';
	if (entry.overall_classification !== 'verified_compatible' && env) {
		entry.php_server_log_tail = env.serverLogTail();
		entry.wp_debug_log_tail = env.wpDebugTail();
	}
	return entry;
}

// ---------------- Scenario implementations ----------------

async function scenarioFreshBaseline(eng, workRoot, runTag) {
	const slug = `${eng.key}-fresh-baseline`;
	const started = Date.now();
	log(`START ${slug}`);
	const env = await makeEnv(eng, workRoot, runTag, slug, {});
	let entry = newScenario(eng.key, 'fresh_install_baseline');
	try {
		await env.startServer();
		entry.browser_install = await runBrowserInstall(env, 'S335 Baseline');
		if (!check(entry, 'installOk', entry.browser_install.step2_success === true, entry.browser_install)) return entry;

		const base = await env.runProbe('baseline');
		const st = base.state || {};
		entry.baseline_state = st;
		check(entry, 'multisiteEnabledPathMode', st.is_multisite === true && st.subdomain_install_const === false && st.is_subdomain_install === false, st);
		const langs = st.registry?.languages ? Object.values(st.registry.languages) : [];
		check(entry, 'defaultRegistryOneLanguageEnUSAtRoot', st.registry?.version === 1 && langs.length === 1 && Number(langs[0].blog_id) === 1 && langs[0].locale === 'en_US' && langs[0].path === '/' && langs[0].site_group === 'default' && st.registry.groups.default.default_locale === 'en_US', st.registry);
		check(entry, 'registryNotPersistedOnFreshInstall', st.registry_db_row_count === 0 && st.registry_stored_option === null, { rows: st.registry_db_row_count, stored: st.registry_stored_option });
		check(entry, 'noLinkTableBeforeProvisioning', st.link_schema_version === 0 && !env.allTables().includes('sagnis_translation_links'), { version: st.link_schema_version, tables: env.allTables().filter((t) => t.includes('links')) });
		const blogRowsCount = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_blogs`')[0]?.c);
		check(entry, 'wpBlogsHasOnlyMainSite', blogRowsCount === 1 && st.blogs_count === 1, blogRowsCount);
		const blog1 = await env.runProbe('inspect_blog', { blog_id: 1 });
		check(entry, 'mainSiteWidth5Prefix', blog1.blog_info?.get_blog_prefix === 'sagnis_00001_' && blog1.blog_info?.posts_table === 'sagnis_00001_posts', blog1.blog_info);
		check(entry, 'mainHomeHttpIpAndDefaultMemberRole', st.blog1_home?.startsWith(`http://127.0.0.1:${env.httpPort}`) && st.default_member_role === 'editor', { home: st.blog1_home, role: st.default_member_role });

		// Real front-end GET `/` must render 200 with zero PHP/DB errors in appended server log.
		const offset = env.logSize();
		const plain = await httpRaw(env.httpPort, { path: '/', hostHeader: `127.0.0.1:${env.httpPort}` });
		const logDelta = env.readServerLogSince(offset);
		check(entry, 'frontEndRootReturns200NoLogErrors', plain.status === 200 && plain.body.length > 100 && !/PHP (Fatal error|Warning|Parse error)|WordPress database error/i.test(logDelta), { status: plain.status, logDelta: logDelta.slice(-800) });
		const fp = await env.frontProbe('/');
		check(entry, 'frontEndProbeResolvesBlog1English', fp.status === 200 && fp.json?.blog_id === 1 && fp.json?.locale === 'en_US' && (fp.json?.wplang === '' || fp.json?.wplang === false) && fp.json?.subdomain_install === false, fp);

		// After front-end GETs: still zero persisted registry, zero DDL link table, zero wp_blogs changes.
		const after = await env.runProbe('inspect');
		check(entry, 'frontEndReadPerformedZeroRegistryOrDdlWrites', after.state?.registry_db_row_count === 0 && after.state?.link_schema_version === 0 && !env.allTables().includes('sagnis_translation_links') && after.state?.blogs_count === 1 && after.state?.lock === false, { rows: after.state?.registry_db_row_count, links: after.state?.link_schema_version });
		return entry;
	} catch (e) {
		entry.harness_error = String(e && e.stack || e);
		return entry;
	} finally {
		env.stopServer();
		entry = finalizeScenario(entry, env, started);
		return entry;
	}
}

async function scenarioProvisionPack(eng, workRoot, runTag) {
	const slug = `${eng.key}-provision-pack-topology`;
	const started = Date.now();
	log(`START ${slug}`);
	const env = await makeEnv(eng, workRoot, runTag, slug, {});
	let entry = newScenario(eng.key, 'provision_pack_topology_role_reachability');
	try {
		await env.startServer();
		entry.browser_install = await runBrowserInstall(env, 'S335 Provisioning');
		if (!check(entry, 'installOk', entry.browser_install.step2_success === true, entry.browser_install)) return entry;
		const base = (await env.runProbe('baseline')).state;
		const origin = new URL(base.blog1_home).origin;

		// Subdomain topology on IP network host rejected cleanly BEFORE site creation.
		const subOnIp = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'es_ES', topology: 'subdomain', custom_value: 'es' }, actor_user_id: 1 });
		check(entry, 'subdomainOnIpRejectedCleanlyWithNoWrites', Boolean(subOnIp.result?.wp_error) && subOnIp.blogs_count_after === subOnIp.blogs_count_before && subOnIp.lock_after === false, subOnIp.result);

		// Provision German `de_DE` path `/de/` with real online pack download attempt (tolerant of offline CI network).
		const de = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'de_DE', topology: 'path' }, actor_user_id: 1 });
		entry.de_result = de.result;
		const deId = Number(de.result?.blog_id);
		check(entry, 'deProvisionedBlog2NoError', !de.result?.wp_error && deId === 2 && de.blogs_count_after === de.blogs_count_before + 1, de.result);
		if (!check(entry, 'deBlogIdValid', deId > 1, de)) return entry;
		const dbi = de.blog_info || {};
		const row = dbi.wp_blogs_row || {};
		check(entry, 'dePhysicalPaddedTablesExist', dbi.get_blog_prefix === 'sagnis_00002_' && dbi.current_prefix === 'sagnis_00002_' && dbi.posts_table === 'sagnis_00002_posts' && env.allTables().includes('sagnis_00002_posts'), { prefix: dbi.get_blog_prefix, current: dbi.current_prefix, postsTable: dbi.posts_table });
		check(entry, 'deWpBlogsRowExactPublicPath', row.domain === base.network.domain && row.path === '/de/' && Number(row.public) === 1 && Number(row.deleted) === 0 && Number(row.archived) === 0, row);
		check(entry, 'deOptionsWplangHomeSiteurlSchemeAndPath', dbi.WPLANG === 'de_DE' && dbi.home === `${origin}/de` && dbi.siteurl === `${origin}/de` && Number(dbi.blog_public) === 1, { WPLANG: dbi.WPLANG, home: dbi.home, siteurl: dbi.siteurl, origin });
		check(entry, 'dePermalinkThemeAndTitleInherited', dbi.permalink_structure === '/%year%/%monthnum%/%day%/%postname%/' && dbi.template === base.blog1_template && dbi.stylesheet === base.blog1_stylesheet && typeof dbi.blogname === 'string' && dbi.blogname.length > 0, dbi);
		check(entry, 'deStarterPostsAndCommentsDeleted', dbi.posts_count === 0 && dbi.comments_count === 0, { posts: dbi.posts_count, comments: dbi.comments_count });
		check(entry, 'dePackResultContract', (de.result.pack_downloaded === true && de.result.warning === '') || (de.result.pack_downloaded === false && typeof de.result.warning === 'string' && de.result.warning.length > 0), de.result);
		if (de.result.pack_downloaded === true) {
			const ins = await env.runProbe('inspect');
			check(entry, 'dePackAvailableAfterReportedDownload', ins.state.available_languages.includes('de_DE'), ins.state.available_languages);
		}
		const allowedThemes = (await env.runProbe('inspect')).state.allowedthemes || {};
		check(entry, 'inheritedStylesheetNetworkEnabledInAllowedThemes', Boolean(allowedThemes[base.blog1_stylesheet]), { stylesheet: base.blog1_stylesheet, allowedKeys: Object.keys(allowedThemes) });

		// Front-end `/de/` resolution and `get_locale()` driven by target blog WPLANG.
		const fpDe = await env.frontProbe('/de/');
		check(entry, 'frontEndSlashDeResolvesBlog2LocaleDeDE', fpDe.status === 200 && fpDe.json?.blog_id === deId && fpDe.json?.locale === 'de_DE' && fpDe.json?.wplang === 'de_DE' && fpDe.json?.subdomain_install === false, fpDe);
		const plainDe = await httpRaw(env.httpPort, { path: '/de/', hostHeader: `127.0.0.1:${env.httpPort}` });
		entry.de_html_tag = (plainDe.body.match(/<html[^>]*>/i) || [])[0] || '';
		check(entry, 'plainFrontEndDeReturns200WithGermanLangAttr', plainDe.status === 200 && ( fpDe.json?.lang_attr === 'de-DE' || fpDe.json?.lang_attr === 'de' ) && /lang=["']de(-DE)?["']/i.test(plainDe.body), { status: plainDe.status, htmlTag: entry.de_html_tag, langAttr: fpDe.json?.lang_attr });

		// Deterministic offline language-pack failure: provisioning still succeeds, WPLANG never reset to network default.
		check(entry, 'offlineFlagEnabled', (await env.setFlag('s335_block_http', true)) === true);
		const fr = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'fr_FR', topology: 'path', custom_value: 'fr' }, actor_user_id: 1 });
		await env.setFlag('s335_block_http', false);
		const frId = Number(fr.result?.blog_id);
		check(entry, 'offlinePackFailureNonFatalWarningReturned', !fr.result?.wp_error && fr.result?.pack_downloaded === false && typeof fr.result?.warning === 'string' && fr.result.warning.length > 0, fr.result);
		check(entry, 'offlinePackFailureWplangStaysFrFrNotNetworkDefault', frId > deId && fr.blog_info?.WPLANG === 'fr_FR' && fr.blog_info?.home === `${origin}/fr`, fr.blog_info);
		const fpFr = await env.frontProbe('/fr/');
		check(entry, 'offlineLanguageFrontEndLocaleFrFRWithoutPack', fpFr.status === 200 && fpFr.json?.blog_id === frId && fpFr.json?.locale === 'fr_FR' && fpFr.json?.wplang === 'fr_FR', fpFr);

		// State and email hygiene after provisioning.
		const ins2 = await env.runProbe('inspect');
		check(entry, 'zeroMailsAndZeroWelcomeNotificationsSent', ins2.state.mail_count === 0, { mail_count: ins2.state.mail_count });
		check(entry, 'registryDomainPathMirrorsWpBlogsAfterProvisions', ins2.state.languages.every((l) => {
			const r = ins2.state.blogs_rows.find((b) => Number(b.blog_id) === Number(l.blog_id));
			return r && r.domain === l.domain && r.path === l.path;
		}), ins2.state.languages);
		check(entry, 'contextAndLockCleanAfterProvisions', ins2.state.lock === false && ins2.state.current_blog_id === 1 && ins2.state.ms_is_switched === false, { lock: ins2.state.lock, blog: ins2.state.current_blog_id });

		// Default member role contract natively.
		const roleBad = await env.callApi('save_default_member_role', ['administrator']);
		const roleAfterBad = await env.callApi('get_default_member_role', []);
		check(entry, 'defaultMemberRoleHardRejectsAdministratorNatively', Boolean(roleBad.result?.wp_error) && roleAfterBad.result === 'editor', { bad: roleBad.result, after: roleAfterBad.result });
		const roleOk = await env.callApi('save_default_member_role', ['author']);
		const roleAfterOk = await env.callApi('get_default_member_role', []);
		check(entry, 'defaultMemberRoleAcceptsAuthorNatively', roleOk.result === true && roleAfterOk.result === 'author', roleOk.result);

		// Admin-only SSRF reachability prechecks on real WP (IP-literal language URL host and unauthorized actor).
		const reachIp = await env.callApi('check_language_reachability', [deId, 1]);
		const editorId = (await env.runProbe('create_editor_user')).user_id;
		const reachUnauth = await env.callApi('check_language_reachability', [deId, editorId || 99999]);
		const reachGhost = await env.callApi('check_language_reachability', [deId, 99999]);
		check(entry, 'reachabilityBlocksIpHostAndNonAdminNatively', Boolean(reachIp.result?.wp_error) && reachUnauth.result?.wp_error === 'sagnis_multilingual_forbidden' && reachGhost.result?.wp_error === 'sagnis_multilingual_forbidden', { ip: reachIp.result, unauth: reachUnauth.result, editorId, ghost: reachGhost.result });
		return entry;
	} catch (e) {
		entry.harness_error = String(e && e.stack || e);
		return entry;
	} finally {
		env.stopServer();
		entry = finalizeScenario(entry, env, started);
		return entry;
	}
}

async function scenarioLinksGroups(eng, workRoot, runTag) {
	const slug = `${eng.key}-links-groups`;
	const started = Date.now();
	log(`START ${slug}`);
	const env = await makeEnv(eng, workRoot, runTag, slug, {});
	let entry = newScenario(eng.key, 'links_and_site_group_boundaries');
	try {
		await env.startServer();
		entry.browser_install = await runBrowserInstall(env, 'S335 Links Groups');
		if (!check(entry, 'installOk', entry.browser_install.step2_success === true, entry.browser_install)) return entry;

		// Provision German path `/de/` (pack blocked offline -> deterministic, fast, still WPLANG de_DE).
		await env.setFlag('s335_block_http', true);
		const de = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'de_DE', topology: 'path' }, actor_user_id: 1 });
		const fr = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'fr_FR', topology: 'path', custom_value: 'fr' }, actor_user_id: 1 });
		await env.setFlag('s335_block_http', false);
		const deId = Number(de.result?.blog_id), frId = Number(fr.result?.blog_id);
		check(entry, 'germanAndFrenchProvisioned', deId === 2 && frId === 3 && !de.result?.wp_error && !fr.result?.wp_error, { de: de.result, fr: fr.result });

		const enPost = (await env.runProbe('seed_post', { blog_id: 1, title: 'EN Article S335' })).post_id;
		const dePost = (await env.runProbe('seed_post', { blog_id: deId, title: 'DE Artikel S335' })).post_id;
		check(entry, 'seedPostsCreatedOnBothBlogs', enPost > 0 && dePost > 0, { enPost, dePost });
		const lp = await env.runProbe('link_pair', { blog_a: 1, post_a: enPost, blog_b: deId, post_b: dePost });
		check(entry, 'linkPairCreatedCluster', !lp.result?.wp_error && typeof lp.result?.group_uuid === 'string' && lp.link_count === 2, lp);

		const linkTables = env.allTables().filter((t) => t.toLowerCase().endsWith('translation_links'));
		check(entry, 'exactlyOneGlobalUnpaddedLinkTableExists', linkTables.length === 1 && linkTables[0] === 'sagnis_translation_links' && !linkTables.includes('sagnis_00001_translation_links'), linkTables);
		const idxRows = env.sqlRows(`SELECT INDEX_NAME AS name, NON_UNIQUE AS non_unique, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) AS cols FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = '${env.dbName}' AND TABLE_NAME = 'sagnis_translation_links' GROUP BY INDEX_NAME, NON_UNIQUE`);
		const idx = Object.fromEntries(idxRows.map((r) => [r.name, r]));
		check(entry, 'linkTableUniqueKeysExactOnRealDb', idx.blog_post && Number(idx.blog_post.non_unique) === 0 && idx.blog_post.cols === 'blog_id,post_id' && idx.cluster_blog && Number(idx.cluster_blog.non_unique) === 0 && idx.cluster_blog.cols === 'group_uuid,blog_id' && idx.group_site, idxRows);
		const linkUuid = lp.result?.group_uuid;
		const pm1 = enPost > 0 ? env.sqlRows(`SELECT meta_value FROM sagnis_00001_postmeta WHERE post_id = ${enPost} AND meta_key = '_sagnis_translation_group'`) : [];
		const pm2 = dePost > 0 ? env.sqlRows(`SELECT meta_value FROM sagnis_00002_postmeta WHERE post_id = ${dePost} AND meta_key = '_sagnis_translation_group'`) : [];
		check(entry, 'postmetaMirrorExactlyOneRowMatchingUuid', pm1.length === 1 && pm1[0].meta_value === linkUuid && pm2.length === 1 && pm2[0].meta_value === linkUuid, { pm1, pm2 });

		const lt = await env.runProbe('lookup_translations', { blog_id: 1, post_id: enPost, args: { published_only: true } });
		const trDe = lt.translations?.[String(deId)] || lt.translations?.[deId];
		check(entry, 'getTranslationsReturnsGermanEntryWithDePermalinkUrl', trDe && trDe.locale === 'de_DE' && trDe.post_id === dePost && trDe.url.includes('/de/'), lt.translations);

		// Group boundaries and two groups sharing `en_US` on different blog IDs.
		const cg = await env.callApi('create_group', ['Brand B', 'brand-b', 1]);
		check(entry, 'brandBGroupCreated', cg.result?.slug === 'brand-b' && cg.result?.default_locale === '', cg.result);
		const brandEn = await env.runProbe('provision', { spec: { site_group: 'brand-b', locale: 'en_US', topology: 'path', custom_value: 'brand-en' }, actor_user_id: 1 });
		await env.setFlag('s335_block_http', false);
		const brandBlogId = Number(brandEn.result?.blog_id);
		const afterBrand = (await env.runProbe('inspect')).state;
		const enEntries = afterBrand.languages.filter((l) => l.locale === 'en_US');
		check(entry, 'sameLocaleEnUsInTwoGroupsOnDistinctBlogs', !brandEn.result?.wp_error && enEntries.length === 2 && enEntries.some((l) => Number(l.blog_id) === 1 && l.site_group === 'default') && enEntries.some((l) => Number(l.blog_id) === brandBlogId && l.site_group === 'brand-b'), afterBrand.languages);
		check(entry, 'brandEnGroupDefaultSetAndWplangEmpty', brandEn.blog_info?.WPLANG === '' && afterBrand.registry.groups['brand-b']?.default_locale === 'en_US' && brandEn.blog_info?.home?.endsWith('/brand-en'), { wplang: brandEn.blog_info?.WPLANG, home: brandEn.blog_info?.home });

		const brandPost = (await env.runProbe('seed_post', { blog_id: brandBlogId, title: 'Brand B Post' })).post_id;
		const crossLink = await env.runProbe('link_pair', { blog_a: 1, post_a: enPost, blog_b: brandBlogId, post_b: brandPost });
		const linkCountAfterCross = Number(env.sqlRows("SELECT COUNT(*) AS c FROM sagnis_translation_links")[0]?.c);
		check(entry, 'crossGroupLinkRejectedWithZeroRowsAdded', crossLink.result?.wp_error === 'sagnis_multilingual_cross_group_forbidden' && linkCountAfterCross === 2, { res: crossLink.result, count: linkCountAfterCross });

		const mvLinked = await env.callApi('move_language_to_group', [deId, 'brand-b', '', 1]);
		check(entry, 'linkedLanguageCannotMoveNatively', mvLinked.result?.wp_error === 'sagnis_multilingual_linked_language_cannot_move', mvLinked.result);
		const delBrand = await env.callApi('delete_group', ['brand-b', 1]);
		const delDefault = await env.callApi('delete_group', ['default', 1]);
		check(entry, 'deleteNonEmptyAndDefaultGroupRefusedNatively', delBrand.result?.wp_error === 'sagnis_multilingual_group_not_empty' && delDefault.result?.wp_error === 'sagnis_multilingual_default_group_protected', { brand: delBrand.result, def: delDefault.result });

		const tmpC = await env.callApi('create_group', ['Tmp Group', 'tmp-group', 1]);
		const tmpD = await env.callApi('delete_group', ['tmp-group', 1]);
		const afterTmp = (await env.runProbe('inspect')).state;
		check(entry, 'emptyTempGroupCreatedAndDeletedCleanly', tmpC.result?.slug === 'tmp-group' && tmpD.result === true && !afterTmp.registry.groups['tmp-group'] && !afterTmp.registry.group_order.includes('tmp-group'), { create: tmpC.result, del: tmpD.result });

		const orderBefore = afterTmp.registry.group_order;
		const badRe = await env.callApi('reorder_groups', [['brand-b'], 1]);
		const midOrder = (await env.runProbe('inspect')).state.registry.group_order;
		const goodRe = await env.callApi('reorder_groups', [['brand-b', 'default'], 1]);
		const afterGoodOrder = (await env.runProbe('inspect')).state.registry.group_order;
		check(entry, 'reorderGroupsPermutationValidationNatively', badRe.result?.wp_error === 'sagnis_multilingual_invalid_group_order' && JSON.stringify(midOrder) === JSON.stringify(orderBefore) && goodRe.result === true && JSON.stringify(afterGoodOrder) === JSON.stringify(['brand-b', 'default']), { bad: badRe.result, before: orderBefore, mid: midOrder, after: afterGoodOrder });
		await env.callApi('reorder_groups', [['default', 'brand-b'], 1]);

		// Move guards on unlinked French blog: occupied target locale refused, free target locale allowed (group default on target updated only when empty — brand-b already has default so stays en_US).
		const mvOccupied = await env.callApi('move_language_to_group', [frId, 'brand-b', 'en_US', 1]);
		const mvFree = await env.callApi('move_language_to_group', [frId, 'brand-b', 'fr_FR', 1]);
		const afterMoveState = (await env.runProbe('inspect')).state;
		check(entry, 'moveOccupiedTargetLocaleRefusedAndFreeMoveAllowed', Boolean(mvOccupied.result?.wp_error) && mvFree.result?.site_group === 'brand-b' && mvFree.result?.locale === 'fr_FR' && afterMoveState.registry.groups['brand-b'].default_locale === 'en_US', { occupied: mvOccupied.result, moved: mvFree.result });
		const mvDefaultRefused = await env.callApi('move_language_to_group', [1, 'brand-b', '', 1]);
		check(entry, 'mainSiteCannotBeMovedOutOfDefaultGroup', Boolean(mvDefaultRefused.result?.wp_error), mvDefaultRefused.result);
		return entry;
	} catch (e) {
		entry.harness_error = String(e && e.stack || e);
		return entry;
	} finally {
		env.stopServer();
		entry = finalizeScenario(entry, env, started);
		return entry;
	}
}

async function scenarioPreflightLifecycle(eng, workRoot, runTag) {
	const slug = `${eng.key}-preflight-lifecycle`;
	const started = Date.now();
	log(`START ${slug}`);
	const env = await makeEnv(eng, workRoot, runTag, slug, {});
	let entry = newScenario(eng.key, 'preflight_failure_and_deactivation_lifecycle');
	try {
		await env.startServer();
		entry.browser_install = await runBrowserInstall(env, 'S335 Lifecycle');
		if (!check(entry, 'installOk', entry.browser_install.step2_success === true, entry.browser_install)) return entry;

		await env.setFlag('s335_block_http', true);
		const de = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'de_DE', topology: 'path' }, actor_user_id: 1 });
		await env.setFlag('s335_block_http', false);
		const deId = Number(de.result?.blog_id);
		if (!check(entry, 'germanBlogProvisioned', deId === 2 && !de.result?.wp_error, de.result)) return entry;

		// Preflight WP_Error failure via pre_wp_insert_site filter.
		const tablesBefore = env.allTables().slice().sort();
		const blogsBefore = Number(env.sqlRows('SELECT COUNT(*) AS c FROM sagnis_blogs')[0]?.c);
		await env.setFlag('s335_block_site_insert', true);
		const pf = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'it_IT', topology: 'path', custom_value: 'it-block' }, actor_user_id: 1 });
		const flagAfterStillSet = (await env.runProbe('inspect')).state; // flag still true before disabling
		const tablesAfter = env.allTables().slice().sort();
		await env.setFlag('s335_block_site_insert', false);
		const stateAfterFlagOff = (await env.runProbe('inspect')).state;
		entry.preflight = pf.result;
		check(entry, 'preflightErrorCodeSurfacedUnchanged', pf.result?.wp_error === 'sagnis_site_table_identifier_too_long', pf.result);
		check(entry, 'preflightZeroPartialSitesRowsOrTables', pf.blogs_count_after === pf.blogs_count_before && blogsBefore === Number(stateAfterFlagOff.blogs_count) && pf.langs_count_after === pf.langs_count_before && JSON.stringify(tablesBefore) === JSON.stringify(tablesAfter), { before: blogsBefore, after: pf.blogs_count_after, tablesBefore: tablesBefore.length, tablesAfter: tablesAfter.length });
		check(entry, 'lockReleasedAndContextsRestoredAfterPreflightError', pf.lock_after === false && stateAfterFlagOff.lock === false && pf.current_blog_after === 1 && pf.ms_is_switched_after === false && pf.current_user_after === 1 && flagAfterStillSet.lock === false, { lock: pf.lock_after, blog: pf.current_blog_after, switched: pf.ms_is_switched_after });

		// Link a published pair before deactivation to verify links survive deactivation.
		const enPost = (await env.runProbe('seed_post', { blog_id: 1, title: 'Lifecycle EN' })).post_id;
		const dePost = (await env.runProbe('seed_post', { blog_id: deId, title: 'Lifecycle DE' })).post_id;
		await env.runProbe('link_pair', { blog_a: 1, post_a: enPost, blog_b: deId, post_b: dePost });

		// Deactivation guards & non-destructive behavior.
		const mainOff = await env.callApi('set_language_active', [1, false, 1]);
		const setDefDe = await env.callApi('set_group_default', ['default', 'de_DE', 1]);
		const defOffRefused = await env.callApi('set_language_active', [deId, false, 1]);
		const setDefEn = await env.callApi('set_group_default', ['default', 'en_US', 1]);
		const deOff = await env.callApi('set_language_active', [deId, false, 1]);
		check(entry, 'deactivationGuardErrorsExact', mainOff.result?.wp_error === 'sagnis_multilingual_main_site_protected' && setDefDe.result === true && defOffRefused.result?.wp_error === 'sagnis_multilingual_group_default_cannot_deactivate' && setDefEn.result === true && deOff.result?.active === false, { mainOff: mainOff.result, defOff: defOffRefused.result, deOff: deOff.result });

		const deBlogAfterOff = await env.runProbe('inspect_blog', { blog_id: deId });
		const bi = deBlogAfterOff.blog_info || {};
		const deLinkCount = Number(env.sqlRows(`SELECT COUNT(*) AS c FROM sagnis_translation_links WHERE blog_id = ${deId}`)[0]?.c);
		const activeInDb = (await env.runProbe('inspect')).state.languages.find((l) => Number(l.blog_id) === deId)?.active;
		check(entry, 'deactivationNonDestructiveBlogFlagsPostsAndLinksKept', activeInDb === false && Number(bi.wp_blogs_row?.deleted) === 0 && Number(bi.wp_blogs_row?.public) === 1 && Number(bi.wp_blogs_row?.archived) === 0 && bi.posts.some((p) => Number(p.ID) === dePost) && deLinkCount === 1, { deleted: bi.wp_blogs_row?.deleted, posts: bi.posts_count, links: deLinkCount });
		// Re-run group default guard when de_DE is default (already covered above); also non-admin set_language_active denied.
		const editorId2 = (await env.runProbe('create_editor_user')).user_id;
		const nonAdminToggle = await env.callApi('set_language_active', [deId, false, editorId2 || 99999]);
		const ghostToggle = await env.callApi('set_language_active', [deId, false, 99999]);
		check(entry, 'setLanguageActiveRequiresManageNetwork', nonAdminToggle.result?.wp_error === 'sagnis_multilingual_forbidden' && ghostToggle.result?.wp_error === 'sagnis_multilingual_forbidden' && (await env.runProbe('inspect')).state.languages.find((l) => Number(l.blog_id) === deId)?.active === false, { nonAdmin: nonAdminToggle.result, ghost: ghostToggle.result });
		const reOn = await env.callApi('set_language_active', [deId, true, 1]);
		check(entry, 'languageReactivatedInRegistryOnly', reOn.result?.active === true && (await env.runProbe('inspect')).state.languages.find((l) => Number(l.blog_id) === deId)?.active === true, reOn.result);

		// WPLANG drift & one-blog-only resync; never touches main WPLANG or user profile locale meta.
		const beforeDrift = (await env.runProbe('inspect')).state;
		const drift = await env.runProbe('drift_wplang', { blog_id: deId, wplang: '' });
		const wc = drift.wplang_consistency || {};
		check(entry, 'wplangDriftDetectedAgainstRegistryDeDE', wc.consistent === false && wc.registry_locale === 'de_DE' && drift.blog1_wplang_after === beforeDrift.blog1_wplang, drift);
		const resync = await env.callApi('resync_language_wplang', [deId, 1]);
		const afterResync = await env.runProbe('inspect_blog', { blog_id: deId });
		const stateAfterResync = (await env.runProbe('inspect')).state;
		check(entry, 'wplangResyncRestoresDeDEOnlyOnTargetBlog', resync.result === true && afterResync.blog_info?.WPLANG === 'de_DE' && afterResync.wplang_consistency?.consistent === true && stateAfterResync.blog1_wplang === beforeDrift.blog1_wplang, { targetWplang: afterResync.blog_info?.WPLANG, blog1: stateAfterResync.blog1_wplang });
		check(entry, 'userLocaleMetaAndSagnisNetworkOptionNeverTouched', stateAfterResync.user1_locale_meta === beforeDrift.user1_locale_meta && JSON.stringify(stateAfterResync.blog1_sagnis_network_opt) === JSON.stringify(beforeDrift.blog1_sagnis_network_opt) && stateAfterResync.subdomain_install_const === false, { beforeLocale: beforeDrift.user1_locale_meta, afterLocale: stateAfterResync.user1_locale_meta });
		return entry;
	} catch (e) {
		entry.harness_error = String(e && e.stack || e);
		return entry;
	} finally {
		env.stopServer();
		entry = finalizeScenario(entry, env, started);
		return entry;
	}
}

async function scenarioMixedTopologyDomain(eng, workRoot, runTag) {
	const slug = `${eng.key}-mixed-domain-topology`;
	const started = Date.now();
	log(`START ${slug}`);
	const env = await makeEnv(eng, workRoot, runTag, slug, { installHost: DOMAIN_HOST });
	let entry = newScenario(eng.key, 'mixed_subdomain_custom_domain_topology_and_sso_cookies');
	try {
		await env.startServer();
		entry.browser_install = await runBrowserInstall(env, 'S335 Mixed Topology');
		if (!check(entry, 'installOkWithDomainHostHeader', entry.browser_install.step2_success === true, entry.browser_install)) return entry;

		const base = (await env.runProbe('baseline')).state;
		check(entry, 'networkInstalledWithLangtestDomainAndSubdomainInstallFalse', base.domain_current_site === DOMAIN_HOST && base.blogs_rows[0]?.domain === DOMAIN_HOST && base.subdomain_install_const === false && base.is_subdomain_install === false && base.registry.languages['1']?.locale === 'en_US', { domain: base.domain_current_site, blogs: base.blogs_rows });

		// Scoped cookie SSO on main host login response: COOKIE_DOMAIN=.langtest.test and Domain attribute on auth cookies.
		const mainLogin = await env.loginCookies(DOMAIN_HOST);
		const mainSetCookie = redactCookies(mainLogin.headers['set-cookie']);
		const mainRawCookie = (Array.isArray(mainLogin.headers['set-cookie']) ? mainLogin.headers['set-cookie'] : []).join('\n');
		check(entry, 'mainLoginSetsDomainDotLangtestCookiesAndCookieDomainConst', base.cookie_domain_const === `.${DOMAIN_HOST}` && /Domain=\.langtest\.test/i.test(mainRawCookie) && /Path=\//i.test(mainRawCookie), { code: mainLogin.status, cookieDomain: base.cookie_domain_const, cookies: mainSetCookie });

		// Block external pack downloads during topology setup so all 3 topologies test deterministically offline (WPLANG/get_locale still work).
		await env.setFlag('s335_block_http', true);
		const de = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'de_DE', topology: 'path' }, actor_user_id: 1 });
		const fr = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'fr_FR', topology: 'subdomain', custom_value: 'fr' }, actor_user_id: 1 });
		const es = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'es_ES', topology: 'domain', custom_value: 'example-es.test' }, actor_user_id: 1 });
		await env.setFlag('s335_block_http', false);

		const deId = Number(de.result?.blog_id), frId = Number(fr.result?.blog_id), esId = Number(es.result?.blog_id);
		check(entry, 'allThreeTopologiesProvisionedWithoutWpError', deId > 1 && frId > deId && esId > frId && !de.result?.wp_error && !fr.result?.wp_error && !es.result?.wp_error, { de: de.result, fr: fr.result, es: es.result });

		// `wp_blogs` rows and per-site home/siteurl/WPLANG exact for mixed topologies.
		const frRow = (fr.blog_info?.wp_blogs_row) || {};
		const esRow = (es.blog_info?.wp_blogs_row) || {};
		const deRow = (de.blog_info?.wp_blogs_row) || {};
		check(entry, 'pathLanguageWpBlogsAndHome', deRow.domain === DOMAIN_HOST && deRow.path === '/de/' && Number(deRow.public) === 1 && de.blog_info?.home === `http://${DOMAIN_HOST}/de` && de.blog_info?.WPLANG === 'de_DE', { row: deRow, home: de.blog_info?.home });
		check(entry, 'subdomainLanguageWpBlogsRootPathAndHttpHome', frRow.domain === `fr.${DOMAIN_HOST}` && frRow.path === '/' && Number(frRow.public) === 1 && fr.blog_info?.home === `http://fr.${DOMAIN_HOST}` && fr.blog_info?.siteurl === `http://fr.${DOMAIN_HOST}` && fr.blog_info?.WPLANG === 'fr_FR', { row: frRow, home: fr.blog_info?.home });
		check(entry, 'customDomainLanguageWpBlogsRootPathAndHttpHome', esRow.domain === 'example-es.test' && esRow.path === '/' && Number(esRow.public) === 1 && es.blog_info?.home === 'http://example-es.test' && es.blog_info?.siteurl === 'http://example-es.test' && es.blog_info?.WPLANG === 'es_ES', { row: esRow, home: es.blog_info?.home });
		check(entry, 'allLanguageThemesInheritedAndStarterCleaned', [de, fr, es].every((x) => x.blog_info?.template === base.blog1_template && x.blog_info?.stylesheet === base.blog1_stylesheet && x.blog_info?.posts_count === 0 && x.blog_info?.comments_count === 0), { de: de.blog_info?.template, fr: fr.blog_info?.template, es: es.blog_info?.template });

		// Real front-end ms-settings / get_site_by_path resolution via explicit Host headers over 127.0.0.1 socket.
		const rootMain = await env.frontProbe('/', DOMAIN_HOST);
		const pathDe = await env.frontProbe('/de/', DOMAIN_HOST);
		const subFr = await env.frontProbe('/', `fr.${DOMAIN_HOST}`);
		const customEs = await env.frontProbe('/', 'example-es.test');
		check(entry, 'nativeRoutingMainRootResolvesBlog1EnUS', rootMain.status === 200 && rootMain.json?.blog_id === 1 && rootMain.json?.locale === 'en_US' && rootMain.json?.subdomain_install === false, rootMain);
		check(entry, 'nativeRoutingSlashDeResolvesGermanBlog', pathDe.status === 200 && pathDe.json?.blog_id === deId && pathDe.json?.locale === 'de_DE', pathDe);
		check(entry, 'nativeRoutingSubdomainHostResolvesFrenchBlogFrFR', subFr.status === 200 && subFr.json?.blog_id === frId && subFr.json?.locale === 'fr_FR' && subFr.json?.wplang === 'fr_FR', subFr);
		check(entry, 'nativeRoutingCustomDomainHostResolvesSpanishBlogEsES', customEs.status === 200 && customEs.json?.blog_id === esId && customEs.json?.locale === 'es_ES' && customEs.json?.wplang === 'es_ES', customEs);

		// Full front-end HTML renders 200 on all three host URLs without query params.
		const htmlRoot = await httpRaw(env.httpPort, { path: '/', hostHeader: DOMAIN_HOST, timeoutMs: 60000 });
		const htmlSub = await httpRaw(env.httpPort, { path: '/', hostHeader: `fr.${DOMAIN_HOST}`, timeoutMs: 60000 });
		const htmlCustom = await httpRaw(env.httpPort, { path: '/', hostHeader: 'example-es.test', timeoutMs: 60000 });
		check(entry, 'fullFrontEndHtml200OnMainSubdomainAndCustomDomain', htmlRoot.status === 200 && htmlSub.status === 200 && htmlCustom.status === 200, { root: htmlRoot.status, sub: htmlSub.status, custom: htmlCustom.status, subTail: htmlSub.body.slice(-300) });
		check(entry, 'fullHtmlLangAttributesFollowPerBlogWplang', /lang=["']fr(-FR)?["']/i.test(htmlSub.body) && /lang=["']es(-ES)?["']/i.test(htmlCustom.body), { subMatch: (htmlSub.body.match(/<html[^>]*lang="[^"]*"/i) || [])[0], customMatch: (htmlCustom.body.match(/<html[^>]*lang="[^"]*"/i) || [])[0] });

		// Cookie SSO behavior on real login responses across subdomain and custom domain.
		const subLogin = await env.loginCookies(`fr.${DOMAIN_HOST}`);
		const subCookiesRaw = (Array.isArray(subLogin.headers['set-cookie']) ? subLogin.headers['set-cookie'] : []).join('\n');
		check(entry, 'subdomainLoginAlsoSetsSharedDomainDotLangtestCookie', /Domain=\.langtest\.test/i.test(subCookiesRaw), { status: subLogin.status, cookies: redactCookies(subLogin.headers['set-cookie']) });
		const customLogin = await env.loginCookies('example-es.test');
		const customCookies = Array.isArray(customLogin.headers['set-cookie']) ? customLogin.headers['set-cookie'] : [];
		const customProbe = await env.runProbe('inspect', {}, 'example-es.test');
		const customCookieHasDomain = customCookies.some((c) => /domain=/i.test(c));
		check(entry, 'customDomainCookiesAreHostOnlyAndCookieDomainEmpty', customProbe.state?.cookie_domain_const === '' && customCookies.length > 0 && !customCookieHasDomain && !/Domain=\.langtest\.test/i.test(customCookies.join('\n')), { status: customLogin.status, cookieDomain: customProbe.state?.cookie_domain_const, cookies: redactCookies(customCookies) });

		// Hard invariants on real DB.
		const after = (await env.runProbe('inspect')).state;
		check(entry, 'zeroDomainMappingBlogmetaRowsWritten', after.domain_mapping_row_count === 0, { count: after.domain_mapping_row_count });
		check(entry, 'sagnisMultisiteNetworkOptionAndSubdomainInstallUnchanged', JSON.stringify(after.blog1_sagnis_network_opt) === JSON.stringify(base.blog1_sagnis_network_opt) && after.subdomain_install_const === false && after.blogs_rows.length === 4, { netOpt: after.blog1_sagnis_network_opt });
		check(entry, 'userLocaleAndMainWplangUntouchedAndZeroMails', String(after.user1_locale_meta || '') === String(base.user1_locale_meta || '') && after.blog1_wplang == base.blog1_wplang && after.mail_count === 0, { userLocale: after.user1_locale_meta, mail: after.mail_count });
		const wpConfigText = fs.readFileSync(path.join(env.wpDir, 'wp-config.php'), 'utf8');
		check(entry, 'wpConfigSubdomainInstallStillFalse', !/SUBDOMAIN_INSTALL['"]\s*,\s*true/.test(wpConfigText) && /SUBDOMAIN_INSTALL['"]\s*,\s*false/.test(wpConfigText), wpConfigText.match(/SUBDOMAIN_INSTALL[^\n]*/g));
		return entry;
	} catch (e) {
		entry.harness_error = String(e && e.stack || e);
		return entry;
	} finally {
		env.stopServer();
		entry = finalizeScenario(entry, env, started);
		return entry;
	}
}

async function scenarioCustomWidth(eng, workRoot, runTag) {
	const slug = `${eng.key}-custom-width3-prefix`;
	const started = Date.now();
	log(`START ${slug}`);
	const env = await makeEnv(eng, workRoot, runTag, slug, { widthFilter: 3 });
	let entry = newScenario(eng.key, 'custom_site_table_width_3_prefix_agnosticism');
	try {
		await env.startServer();
		entry.browser_install = await runBrowserInstall(env, 'S335 Width Three');
		if (!check(entry, 'installOk', entry.browser_install.step2_success === true, entry.browser_install)) return entry;

		const base = (await env.runProbe('baseline')).state;
		const b1 = await env.runProbe('inspect_blog', { blog_id: 1 });
		check(entry, 'width3PersistedAndMainPrefixIs001', Number(base.width_const) === 3 && String(base.width_sitemeta) === '3' && b1.blog_info?.get_blog_prefix === 'sagnis_001_' && env.allTables().includes('sagnis_001_posts') && env.allTables().includes('sagnis_001_options'), { widthConst: base.width_const, widthMeta: base.width_sitemeta, prefix: b1.blog_info?.get_blog_prefix });

		await env.setFlag('s335_block_http', true);
		const de = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'de_DE', topology: 'path' }, actor_user_id: 1 });
		const fr = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'fr_FR', topology: 'path', custom_value: 'fr' }, actor_user_id: 1 });
		await env.setFlag('s335_block_http', false);
		const deId = Number(de.result?.blog_id), frId = Number(fr.result?.blog_id);
		const tables = env.allTables();
		check(entry, 'width3Blog2AndBlog3PaddedTablesExactNotWidth5', deId === 2 && frId === 3 && de.blog_info?.get_blog_prefix === 'sagnis_002_' && fr.blog_info?.get_blog_prefix === 'sagnis_003_' && tables.includes('sagnis_002_posts') && tables.includes('sagnis_002_options') && tables.includes('sagnis_003_posts') && !tables.includes('sagnis_00002_posts') && !tables.includes('sagnis_00003_posts'), { dePrefix: de.blog_info?.get_blog_prefix, frPrefix: fr.blog_info?.get_blog_prefix, sampleTables: tables.filter((t) => t.endsWith('posts')) });
		check(entry, 'width3BlogsWplangAndStarterClean', de.blog_info?.WPLANG === 'de_DE' && fr.blog_info?.WPLANG === 'fr_FR' && de.blog_info?.posts_count === 0 && fr.blog_info?.posts_count === 0, { deWplang: de.blog_info?.WPLANG, frWplang: fr.blog_info?.WPLANG });

		// Link pair on width-3 network: global unpadded link table only.
		const p1 = (await env.runProbe('seed_post', { blog_id: 1, title: 'W3 Main' })).post_id;
		const p2 = (await env.runProbe('seed_post', { blog_id: deId, title: 'W3 German' })).post_id;
		const lk = await env.runProbe('link_pair', { blog_a: 1, post_a: p1, blog_b: deId, post_b: p2 });
		const linkTables = tablesNow(env).filter((t) => t.toLowerCase().endsWith('translation_links'));
		check(entry, 'globalLinkTableUnpaddedUnderWidth3', !lk.result?.wp_error && linkTables.length === 1 && linkTables[0] === 'sagnis_translation_links', linkTables);

		// Domain edit via update_language_domain on width-3 blog 3 keeps prefix and updates home/siteurl + registry.
		const domRes = await env.callApi('update_language_domain', [frId, 'de-fr.example.test', 1]);
		const b3After = await env.runProbe('inspect_blog', { blog_id: frId });
		const afterState = (await env.runProbe('inspect')).state;
		const origin = new URL(base.blog1_home).origin;
		check(entry, 'updateLanguageDomainUpdatesWpBlogsHomeRegistryConsistently', domRes.result?.domain === 'de-fr.example.test' && b3After.blog_info?.wp_blogs_row?.domain === 'de-fr.example.test' && b3After.blog_info?.wp_blogs_row?.path === '/fr/' && b3After.blog_info?.home === `http://de-fr.example.test/fr` && b3After.blog_info?.siteurl === `http://de-fr.example.test/fr` && afterState.languages.find((l) => Number(l.blog_id) === frId)?.domain === 'de-fr.example.test', { res: domRes.result, home: b3After.blog_info?.home, row: b3After.blog_info?.wp_blogs_row });
		check(entry, 'domainEditKeepsWidth3TablePrefixAndPhysicalTables', b3After.blog_info?.get_blog_prefix === 'sagnis_003_' && b3After.blog_info?.posts_table === 'sagnis_003_posts' && afterState.width_sitemeta == base.width_sitemeta && afterState.lock === false, { prefix: b3After.blog_info?.get_blog_prefix, origin });
		return entry;
	} catch (e) {
		entry.harness_error = String(e && e.stack || e);
		return entry;
	} finally {
		env.stopServer();
		entry = finalizeScenario(entry, env, started);
		return entry;
	}
}
function tablesNow(env) { return env.allTables(); }

async function main() {
	if (!fs.existsSync(zipPath)) throw new Error(`Package ZIP not found: ${zipPath}`);
	const runTag = crypto.randomBytes(4).toString('hex');
	const containers = [];
	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's335-native-'));
	let report = {
		ticket: 335,
		slice: 'PR-C',
		started_at: new Date().toISOString(),
		zip_sha256: sha256File(zipPath),
		host_php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		engines: {},
		scenarios: {},
	};
	let cleaned = false;

	const cleanupSync = () => {
		if (cleaned) return;
		cleaned = true;
		for (const s of activePhpServers) {
			try { process.kill(-s.pid, 'SIGKILL'); } catch {}
			try { s.kill('SIGKILL'); } catch {}
		}
		activePhpServers.clear();
		for (const c of containers) {
			try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {}
		}
		try { fs.rmSync(workRoot, { recursive: true, force: true }); } catch {}
	};
	process.on('SIGINT', () => { cleanupSync(); process.exit(130); });
	process.on('SIGTERM', () => { cleanupSync(); process.exit(143); });

	try {
		const engines = {};
		for (const spec of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
			const port = await findFreePort();
			const pass = crypto.randomBytes(10).toString('hex');
			const cname = `s335-${spec.key}-${process.pid}-${crypto.randomBytes(3).toString('hex')}`;
			const dr = spawnSync('docker', ['run', '-d', '--name', cname, '-e', `MYSQL_ROOT_PASSWORD=${pass}`, '-e', `MARIADB_ROOT_PASSWORD=${pass}`, '-p', `127.0.0.1:${port}:3306`, spec.image], { encoding: 'utf8' });
			if (dr.status !== 0) throw new Error(`docker run failed: ${dr.stderr}`);
			containers.push(cname);
			engines[spec.key] = { key: spec.key, image: spec.image, port, pass };
		}
		for (const eng of Object.values(engines)) {
			let ok = false;
			for (let i = 0; i < 90; i++) {
				try { eng.version = mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'version' }).version; ok = true; break; } catch {}
				await sleep(2000);
			}
			if (!ok) throw new Error(`Engine ${eng.key} not ready`);
			const incompatible = new Set(['NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI', 'NO_BACKSLASH_ESCAPES']);
			const cur = mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', sql: 'SELECT @@GLOBAL.sql_mode AS mode' }).rows[0].mode;
			const kept = (cur ? cur.split(',') : []).map((m) => m.trim()).filter((m) => m && !incompatible.has(m.toUpperCase()));
			mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', sql: `SET GLOBAL sql_mode='${kept.join(',')}'` });
			eng.sql_mode_before = cur;
			eng.sql_mode_configured = kept.join(',');
			report.engines[eng.key] = { image: eng.image, version: eng.version, sql_mode_before: cur, sql_mode_configured: eng.sql_mode_configured };
			log(`Engine ${eng.key} ${eng.version} ready`);
		}

		const runBranch = async (engKey, includeWidth) => {
			const eng = engines[engKey];
			const tasks = [
				() => scenarioFreshBaseline(eng, workRoot, runTag),
				() => scenarioProvisionPack(eng, workRoot, runTag),
				() => scenarioLinksGroups(eng, workRoot, runTag),
				() => scenarioPreflightLifecycle(eng, workRoot, runTag),
				() => scenarioMixedTopologyDomain(eng, workRoot, runTag),
			];
			if (includeWidth) tasks.push(() => scenarioCustomWidth(eng, workRoot, runTag));
			for (const task of tasks) {
				const entry = await task();
				const slug = `${engKey}-${entry.scenario_type}`;
				report.scenarios[slug] = entry;
				const failedNames = Object.entries(entry.checks).filter(([, ok]) => !ok).map(([n]) => n);
				log(`${slug}: class=${entry.overall_classification} (${entry.duration_ms}ms)${failedNames.length ? ' FAILED CHECKS: ' + failedNames.join(',') : ''}${entry.harness_error ? ' HARNESS_ERR: ' + entry.harness_error : ''}`);
			}
		};

		// Run MySQL and MariaDB branches concurrently (independent DB containers, fresh DB per scenario within each branch).
		await Promise.all([
			runBranch('mysql', true),
			runBranch('mariadb', false),
		]);
	} catch (e) {
		report.fatal_harness_error = String(e && e.stack || e);
		log(`FATAL HARNESS ERROR: ${report.fatal_harness_error}`);
	} finally {
		report.finished_at = new Date().toISOString();
		cleanupSync();
		try {
			fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
			fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
			log(`Report written: ${reportPath}`);
		} catch (e) {
			console.error(`Failed to write report: ${e.message}`);
		}
	}

	const failed = Object.values(report.scenarios).filter((s) => s.overall_classification !== 'verified_compatible');
	const totalScenarios = Object.keys(report.scenarios).length;
	report.summary = { total_scenarios: totalScenarios, passed_scenarios: totalScenarios - failed.length, failed_scenarios: failed.length };
	fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
	if (report.fatal_harness_error || totalScenarios === 0 || failed.length > 0) {
		log(`FAIL: ${failed.length} scenario(s) failed of ${totalScenarios}`);
		process.exit(2);
	}
	log(`PASS: all ${totalScenarios} native scenarios verified on MySQL 8.4 and MariaDB 11.4`);
	process.exit(0);
}

main().catch((err) => { console.error(err && err.stack || err); process.exit(1); });
