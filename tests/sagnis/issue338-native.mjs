#!/usr/bin/env node
/**
 * Native MySQL 8.4 / MariaDB 11.4 verification for #338 (REST fields, WXR round-trip, compatibility).
 *
 * Usage:
 *   node tests/sagnis/issue338-native.mjs --zip=dist/sagnis-test.zip --report=report.json
 *
 * Both engines run concurrently in disposable Docker containers (`mysql:8.4`, `mariadb:11.4`),
 * each installing a fresh packaged Sagnis ZIP on a Multisite network installed on `lang338.test`.
 * Uses official wordpress-importer 0.9.7 downloaded to temp outside src/ and SHA-256 verified
 * before extraction — never bundled in Sagnis packages.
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
const reportPath = getOpt('report', path.join(os.tmpdir(), 'issue338-native-report.json'));
const ADMIN_USER = 'admin';
const ADMIN_PASS = 'AdminPass-12345678';
const DOMAIN_HOST = 'lang338.test';
const FR_SUBDOMAIN_HOST = `fr.${DOMAIN_HOST}`;
const ES_DOMAIN_HOST = 'example-es.test';
const IMPORTER_VERSION = '0.9.7';
const IMPORTER_URL = `https://downloads.wordpress.org/plugin/wordpress-importer.${IMPORTER_VERSION}.zip`;
const IMPORTER_SHA256 = 'd1b4d5c516351a5433fd98a58e1ff965c7822048d63de38840b6c7c506f422a6';

const log = (m) => console.log(`[issue338-native] ${m}`);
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
function isPlainObject(v) { return typeof v === 'object' && v !== null && !Array.isArray(v); }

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

function makeMuPluginCode() {
	return `<?php
function s338_guard_no_mail( $pre ) {
	if ( function_exists( 'get_site_option' ) && is_multisite() ) {
		update_site_option( 's338_mail_counter', (int) get_site_option( 's338_mail_counter', 0 ) + 1 );
	}
	return true;
}
add_filter( 'pre_wp_mail', 's338_guard_no_mail', 10, 1 );

function s338_guard_external_http( $pre, $args, $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( in_array( $host, array( '127.0.0.1', 'localhost', '::1' ), true ) ) { return $pre; }
	return array( 'response' => array( 'code' => 503, 'message' => 'Service Unavailable' ), 'headers' => array( 'content-type' => 'text/plain' ), 'body' => 'S338 offline external HTTP guard', 'cookies' => array() );
}
add_filter( 'pre_http_request', 's338_guard_external_http', 9999, 3 );

function s338_register_test_cpt_tax() {
	register_post_type( 'book', array( 'label' => 'Books', 'public' => true, 'show_in_rest' => true, 'rewrite' => array( 'slug' => 'book' ) ) );
	register_taxonomy( 'genre', array( 'book' ), array( 'label' => 'Genres', 'public' => true, 'show_in_rest' => true ) );
}
add_action( 'init', 's338_register_test_cpt_tax', 0, 0 );

function s338_front_info_handler() {
	if ( ! isset( $_GET['s338_front'] ) || ! is_string( $_GET['s338_front'] ) || ! hash_equals( (string) S338_TOKEN, $_GET['s338_front'] ) ) { return; }
	header( 'Content-Type: application/json; charset=utf-8' );
	echo wp_json_encode( array(
		'blog_id'            => get_current_blog_id(),
		'locale'             => get_locale(),
		'wplang'             => get_option( 'WPLANG' ),
		'home'               => home_url( '/' ),
		'siteurl'            => get_option( 'siteurl' ),
		'template'           => get_option( 'template' ),
		'stylesheet'         => get_option( 'stylesheet' ),
		'permalink'          => get_option( 'permalink_structure' ),
		'book_exists'        => post_type_exists( 'book' ),
		'genre_exists'       => taxonomy_exists( 'genre' ),
		'local_thing_exists' => post_type_exists( 'local_thing' ),
	) );
	exit;
}
add_action( 'init', 's338_front_info_handler', 1, 0 );

function s338_probe_handler() {
	if ( ! isset( $_GET['s338_probe'] ) || ! is_string( $_GET['s338_probe'] ) || ! hash_equals( (string) S338_TOKEN, $_GET['s338_probe'] ) ) { return; }
	require_once S338_PROBE_FILE;
	exit;
}
add_action( 'init', 's338_probe_handler', 1, 0 );
`;
}

function httpRaw(port, { method = 'GET', path: reqPath = '/', hostHeader = '', headers = {}, body = '', timeoutMs = 180000 } = {}) {
	return new Promise((resolve) => {
		const host = hostHeader || `127.0.0.1:${port}`;
		const allHeaders = { ...headers, Host: host };
		if (body && !allHeaders['Content-Length'] && !allHeaders['content-length']) allHeaders['Content-Length'] = Buffer.byteLength(body);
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

async function makeEnv(eng, workRoot, runTag, slug, { tablePrefix = 'sagnis_', installHost = DOMAIN_HOST } = {}) {
	const dbName = `s338_${runTag}_${slug}`.replace(/[^a-z0-9_]/gi, '_').slice(0, 58);
	const conn = { host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass };
	mysqlAdmin({ ...conn, action: 'drop_db', name: dbName });
	mysqlAdmin({ ...conn, action: 'create_db', name: dbName });

	const envDir = path.join(workRoot, `${eng.key}-${slug}`);
	fs.rmSync(envDir, { recursive: true, force: true });
	fs.mkdirSync(envDir, { recursive: true });
	execFileSync('unzip', ['-q', zipPath, '-d', envDir]);
	const wpDir = path.join(envDir, 'wordpress');
	const httpPort = await findFreePort();
	const defaultHostHeader = installHost;
	writeWpConfig(wpDir, { dbName, dbPass: eng.pass, dbPort: eng.port, tablePrefix });

	fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
	const token = crypto.randomBytes(24).toString('hex');
	const probeDest = path.join(envDir, 'issue338-native-probe.php');
	fs.copyFileSync(path.join(__dirname, 'issue338-native-probe.php'), probeDest);
	fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's338-token.php'), `<?php
if ( ! defined( 'S338_TOKEN' ) ) { define( 'S338_TOKEN', ${JSON.stringify(token)} ); }
if ( ! defined( 'S338_PROBE_FILE' ) ) { define( 'S338_PROBE_FILE', ${JSON.stringify(probeDest)} ); }
`);
	fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's338-test-guard.php'), makeMuPluginCode());

	// Per-site test plugin fixture (in test wp-content only; never in packaged Sagnis ZIP).
	const siteOnlyDir = path.join(wpDir, 'wp-content', 'plugins', 's338-site-only');
	fs.mkdirSync(siteOnlyDir, { recursive: true });
	fs.writeFileSync(path.join(siteOnlyDir, 's338-site-only.php'), `<?php
/*
Plugin Name: S338 Site Only Fixture
*/
add_action( 'init', 's338_register_local_thing_cpt', 0, 0 );
function s338_register_local_thing_cpt() {
	register_post_type( 'local_thing', array( 'label' => 'Local Things', 'public' => true ) );
}
`);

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
		srv = spawn('php', ['-d', 'display_errors=0', '-S', `127.0.0.1:${httpPort}`, '-t', wpDir, routerPath], { cwd: wpDir, detached: true, stdio: ['ignore', fd, fd] });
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

	const runProbe = async (action, extra = {}, { hostHeader = null, reqPath = '/', cookies = '' } = {}) => {
		const pf = path.join(envDir, `payload-${++probeCounter}-${Date.now()}-${crypto.randomBytes(3).toString('hex')}.json`);
		fs.writeFileSync(pf, JSON.stringify({ action, ...extra }));
		const sep = reqPath.includes('?') ? '&' : '?';
		const headers = {
			'X-S338-Payload-File': pf,
			'Content-Type': 'application/json',
		};
		if (cookies) headers.Cookie = cookies;
		const r = await httpRaw(httpPort, {
			method: 'GET', path: `${reqPath}${sep}s338_probe=${token}`, hostHeader: hostHeader || defaultHostHeader,
			headers, timeoutMs: 300000,
		});
		const idx = r.body.lastIndexOf('===S338JSON===');
		let parsed = null;
		if (idx !== -1) {
			try { parsed = JSON.parse(r.body.slice(idx + '===S338JSON==='.length).trim()); } catch (e) { parsed = { __harness_error: `JSON parse error: ${e.message}` }; }
		} else {
			parsed = { __harness_error: `Missing JSON marker (HTTP ${r.status} ${r.error || ''})` };
		}
		parsed.__http_status = r.status;
		const hasProblem = parsed.__harness_error || parsed.fatal_caught || parsed.fatal_shutdown_error || parsed.error || parsed.import_exception || parsed.in_import_unfinished || parsed.ms_is_switched_final === true || (Array.isArray(parsed.php_warnings) && parsed.php_warnings.length > 0) || r.status !== 200;
		if (hasProblem) {
			probeIssues.push({
				probe: action,
				http_status: r.status,
				fatal_caught: parsed.fatal_caught || null,
				fatal_shutdown_error: parsed.fatal_shutdown_error || null,
				import_exception: parsed.import_exception || null,
				in_import_unfinished: parsed.in_import_unfinished || undefined,
				ms_is_switched_final: parsed.ms_is_switched_final,
				probe_error: parsed.error || null,
				pre_output_tail: parsed.pre_output_tail || undefined,
				php_warnings: Array.isArray(parsed.php_warnings) ? parsed.php_warnings.slice(0, 8) : undefined,
				tail: idx === -1 ? r.body.slice(-1000) : undefined,
			});
		}
		return parsed;
	};

	const frontInfo = async (urlPath = '/', hostHeader = null) => {
		const sep = urlPath.includes('?') ? '&' : '?';
		const r = await httpRaw(httpPort, { path: `${urlPath}${sep}s338_front=${token}`, hostHeader: hostHeader || defaultHostHeader, timeoutMs: 60000 });
		let json = null;
		try { json = JSON.parse(r.body); } catch {}
		return { status: r.status, json, body_tail: json ? undefined : r.body.slice(-600) };
	};

	const loginCookies = async (hostHeader) => {
		const r = await httpRaw(httpPort, {
			method: 'POST', path: '/wp-login.php', hostHeader,
			headers: { 'content-type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams({ log: ADMIN_USER, pwd: ADMIN_PASS, 'wp-submit': 'Log In', redirect_to: `http://${hostHeader}/wp-admin/` }).toString(),
			timeoutMs: 60000,
		});
		const setC = r.headers['set-cookie'] || [];
		const pairs = (Array.isArray(setC) ? setC : [setC]).map((line) => String(line).split(';')[0]).filter((p) => p.startsWith('wordpress'));
		return { status: r.status, cookies: pairs.join('; ') };
	};

	const allTables = () => mysqlAdmin({ ...conn, action: 'tables', schemas: [dbName] })[dbName] || [];
	const sqlRows = (sql) => mysqlAdmin({ ...conn, action: 'scalar', db: dbName, sql }).rows;
	const serverLogTail = () => { try { return fs.readFileSync(logPath, 'utf8').slice(-8000); } catch { return ''; } };
	const wpDebugTail = () => { try { return fs.readFileSync(path.join(wpDir, 'wp-content', 'debug.log'), 'utf8').slice(-20000); } catch { return ''; } };

	return {
		envDir, wpDir, dbName, httpPort, token, defaultHostHeader, probeIssues,
		startServer, stopServer, runProbe, frontInfo, allTables, sqlRows, loginCookies,
		http: (opts) => httpRaw(httpPort, opts),
		readServerLogSince, logSize, serverLogTail, wpDebugTail,
	};
}

function newScenario(engine, scenarioType) {
	return { engine, scenario_type: scenarioType, checks: {}, failures: {}, completed_at: null, overall_classification: null };
}
function check(entry, name, cond, detail = undefined) {
	entry.checks[name] = Boolean(cond);
	if (!cond) entry.failures[name] = detail === undefined ? 'condition false' : snippet(detail, 4000);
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

function expectedRemapUuid(networkId, group, raw) {
	const h = crypto.createHash('md5').update(`sagnis-wxr-remap:${networkId}|${group}|${raw}`, 'utf8').digest('hex').split('');
	h[12] = '4';
	h[16] = '8';
	const hex = h.join('');
	return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20, 32)}`;
}

// ---------------- Main comprehensive scenario per engine ----------------

async function scenarioMain(eng, workRoot, runTag, importerPluginPath, zipImporterEntries) {
	const slug = `${eng.key}-rest-wxr-plugins`;
	const started = Date.now();
	log(`START ${slug}`);
	const env = await makeEnv(eng, workRoot, runTag, 'main', { installHost: DOMAIN_HOST });
	let entry = newScenario(eng.key, 'rest_wxr_and_plugin_theme_compatibility');
	try {
		await env.startServer();
		entry.browser_install = await runBrowserInstall(env, 'S338 Main');
		if (!check(entry, 'installOkOnLang338Host', entry.browser_install.step2_success === true, entry.browser_install)) return entry;

		const base = (await env.runProbe('baseline')).state || {};
		const origin = `http://${DOMAIN_HOST}`;
		check(entry, 'networkInstalledDomainHostNoWpImportClassAndMailZero', base.is_multisite === true && base.siteurl_blog1 === origin && base.wp_import_predefined === false && Number(base.mail_count) === 0, { siteurl: base.siteurl_blog1, pre: base.wp_import_predefined, mail: base.mail_count });
		check(entry, 'packagedZipContainsZeroWordpressImporterEntries', Array.isArray(zipImporterEntries) && zipImporterEntries.length === 0, zipImporterEntries);

		// 1. Provision languages on all three topologies in `default`, plus groups `brand-b` and `wxr-target`.
		const de = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'de_DE', topology: 'path', custom_value: 'de' }, actor_user_id: 1 });
		const fr = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'fr_FR', topology: 'subdomain', custom_value: 'fr' }, actor_user_id: 1 });
		const es = await env.runProbe('provision', { spec: { site_group: 'default', locale: 'es_ES', topology: 'domain', custom_value: ES_DOMAIN_HOST }, actor_user_id: 1 });
		const deId = Number(de.result?.blog_id), frId = Number(fr.result?.blog_id), esId = Number(es.result?.blog_id);
		check(entry, 'threeTopologiesProvisionedCleanly', deId > 1 && frId > deId && esId > frId && !de.result?.wp_error && !fr.result?.wp_error && !es.result?.wp_error, { de: de.result, fr: fr.result, es: es.result });
		check(entry, 'deWpBlogsHomeAndWplangExact', de.blog_info?.wp_blogs_row?.path === '/de/' && de.blog_info?.wp_blogs_row?.domain === DOMAIN_HOST && de.blog_info?.home === `${origin}/de` && de.blog_info?.WPLANG === 'de_DE', de.blog_info);
		check(entry, 'frSubdomainHomeAndWplangExact', fr.blog_info?.wp_blogs_row?.domain === FR_SUBDOMAIN_HOST && fr.blog_info?.wp_blogs_row?.path === '/' && fr.blog_info?.home === `http://${FR_SUBDOMAIN_HOST}` && fr.blog_info?.WPLANG === 'fr_FR', fr.blog_info);
		check(entry, 'esCustomDomainHomeAndWplangExact', es.blog_info?.wp_blogs_row?.domain === ES_DOMAIN_HOST && es.blog_info?.wp_blogs_row?.path === '/' && es.blog_info?.home === `http://${ES_DOMAIN_HOST}` && es.blog_info?.WPLANG === 'es_ES', es.blog_info);
		check(entry, 'themesInheritedFromMainSiteAndAllowedTheme', de.blog_info?.template === base.template_blog1 && de.blog_info?.stylesheet === base.stylesheet_blog1 && Array.isArray(base.allowedthemes) && base.allowedthemes.includes(de.blog_info?.stylesheet), { baseT: base.template_blog1, deT: de.blog_info?.template, allowed: base.allowedthemes });

		const gB = await env.runProbe('create_group', { label: 'Brand B', slug: 'brand-b' });
		const bb = await env.runProbe('provision', { spec: { site_group: 'brand-b', locale: 'en_US', topology: 'path', custom_value: 'brandb' }, actor_user_id: 1 });
		const brandBId = Number(bb.result?.blog_id);
		const gW = await env.runProbe('create_group', { label: 'WXR Target', slug: 'wxr-target' });
		const tA = await env.runProbe('provision', { spec: { site_group: 'wxr-target', locale: 'en_US', topology: 'path', custom_value: 'wxr-en' }, actor_user_id: 1 });
		const tB = await env.runProbe('provision', { spec: { site_group: 'wxr-target', locale: 'de_DE', topology: 'path', custom_value: 'wxr-de' }, actor_user_id: 1 });
		const tAId = Number(tA.result?.blog_id), tBId = Number(tB.result?.blog_id);
		check(entry, 'ExtraGroupsAndTargetBlogsProvisionedCleanly', !gB.result?.wp_error && brandBId > esId && !gW.result?.wp_error && tAId > brandBId && tBId > tAId && tA.blog_info?.home === `${origin}/wxr-en` && tB.blog_info?.home === `${origin}/wxr-de`, { gW: gW.result, tA: tA.result, tB: tB.result });

		const expectedBlogsCount = tBId; // sequential blog IDs 1..tBId.
		const fRoot = await env.frontInfo('/', DOMAIN_HOST);
		const fDe = await env.frontInfo('/de/', DOMAIN_HOST);
		const fFr = await env.frontInfo('/', FR_SUBDOMAIN_HOST);
		const fEs = await env.frontInfo('/', ES_DOMAIN_HOST);
		check(entry, 'nativeRoutingAllTopologiesResolveExpectedBlogs', fRoot.json?.blog_id === 1 && fDe.json?.blog_id === deId && fFr.json?.blog_id === frId && fEs.json?.blog_id === esId, { fRoot: fRoot.json, fDe: fDe.json, fFr: fFr.json, fEs: fEs.json });
		check(entry, 'muPluginCptAndTaxPresentOnAllLanguageBlogs', [fRoot, fDe, fFr, fEs].every((f) => f.json?.book_exists === true && f.json?.genre_exists === true), { fRoot: fRoot.json, fDe: fDe.json, fEs: fEs.json });

		// 2. Seed linked posts, draft-only counterpart, unlinked post and `about` pages.
		const seedRes = await env.runProbe('seed_content', { de_blog_id: deId, fr_blog_id: frId });
		const sd = seedRes.seed || {};
		const P_EN = Number(sd.en_main?.post_id), P_DE = Number(sd.de_main?.post_id);
		const P_LINKED_DRAFT = Number(sd.en_draft_sibling?.post_id), P_FR_DRAFT = Number(sd.fr_draft?.post_id);
		const P_UNLINKED = Number(sd.en_unlinked?.post_id);
		const U = sd.U, U_D = sd.U_D;
		entry.source_posts = { P_EN, P_DE, P_LINKED_DRAFT, P_FR_DRAFT, P_UNLINKED, U, U_D, deId, frId, esId, brandBId, tAId, tBId };

		check(entry, 'seedPostsExactTitlesContentsPreserved', !sd.en_main?.error && !sd.de_main?.error && sd.en_main?.matches_input === true && sd.de_main?.matches_input === true && P_EN > 0 && P_DE > 0, { en: sd.en_main, de: sd.de_main });
		check(entry, 'clusterUHasTwoRowsWithMutualTranslations', !sd.link_main?.wp_error && typeof U === 'string' && U.length === 36 && sd.cluster_U_count === 2 && Object.keys(sd.get_translations_en_main || {}).length === 1 && Object.values(sd.get_translations_en_main || {})[0]?.post_id === P_DE, { clusterCount: sd.cluster_U_count, tr: sd.get_translations_en_main });
		check(entry, 'draftCounterpartLinkedInTableButHiddenFromPublishedLookup', sd.cluster_U_D_count === 2 && Object.keys(sd.get_translations_en_draft_sibling_published_only || {}).length === 0 && Object.keys(sd.get_translations_en_draft_sibling_all || {}).length === 1, { pubOnly: sd.get_translations_en_draft_sibling_published_only, all: sd.get_translations_en_draft_sibling_all });
		const aboutLinks = sd.about_permalinks || [];
		check(entry, 'sameSlugAboutPagesPermalinksDifferAndDePrefix', aboutLinks.length === 2 && aboutLinks[0].post_id !== aboutLinks[1].post_id && aboutLinks[0].permalink !== aboutLinks[1].permalink && aboutLinks[0].permalink.startsWith(`${origin}/`) && !aboutLinks[0].permalink.startsWith(`${origin}/de/`) && aboutLinks[1].permalink.startsWith(`${origin}/de/`), aboutLinks);

		const srcSnap1 = (await env.runProbe('collect_blog_snapshot', { blog_id: 1 })).snapshot || {};
		const srcSnap2 = (await env.runProbe('collect_blog_snapshot', { blog_id: deId })).snapshot || {};
		check(entry, 'sourceLinkMirrorInvariantBeforeRestChecks', (srcSnap1.invariant_errors || []).length === 0 && (srcSnap2.invariant_errors || []).length === 0 && srcSnap1.all_link_count === 4, { e1: srcSnap1.invariant_errors, e2: srcSnap2.invariant_errors, count: srcSnap1.all_link_count });

		// 3. Anonymous REST checks across all topologies.
		const rEnSingle = await env.http({ path: `/wp-json/wp/v2/posts/${P_EN}`, hostHeader: DOMAIN_HOST });
		let jEn = null; try { jEn = JSON.parse(rEnSingle.body); } catch {}
		check(entry, 'anonymousGetRootEnglishPost200CoreFieldsIntact', rEnSingle.status === 200 && jEn?.id === P_EN && isPlainObject(jEn?.title) && String(jEn?.title?.rendered || '').includes('S338 English') && String(jEn?.content?.rendered || '').includes('English body content'), { status: rEnSingle.status, sample: rEnSingle.body.slice(0, 400) });
		check(entry, 'rootEnglishSagnisLanguageExactObject', isPlainObject(jEn?.sagnis_language) && jEn.sagnis_language.locale === 'en_US' && jEn.sagnis_language.site_group === 'default' && Object.keys(jEn.sagnis_language).sort().join(',') === 'locale,site_group', jEn?.sagnis_language);
		const trEn = jEn?.sagnis_translations;
		check(entry, 'rootEnglishSagnisTranslationsOnlyPublishedGermanSibling', isPlainObject(trEn) && Object.keys(trEn).length === 1 && trEn.de_DE?.blog_id === deId && trEn.de_DE?.post_id === P_DE && trEn.de_DE?.status === 'publish' && typeof trEn.de_DE?.url === 'string' && trEn.de_DE.url.startsWith(`${origin}/de/`) && Object.keys(trEn.de_DE).sort().join(',') === 'blog_id,post_id,status,url', trEn);
		check(entry, 'anonymousResponseNeverExposesDraftTitleSlugOrDraftLocale', !rEnSingle.body.includes('SECRET-DRAFT-TITLE-UNTRANSLATED') && !rEnSingle.body.includes('secret-draft-untranslated') && !rEnSingle.body.includes('fr_FR'), '');
		check(entry, 'rootEnglishLinksSelfPointsToBlog1RestBase', String(jEn?._links?.self?.[0]?.href || '').startsWith(`${origin}/wp-json/wp/v2/posts/`), jEn?._links?.self);

		for (const [label, pid] of [['draftOnlySibling', P_LINKED_DRAFT], ['unlinked', P_UNLINKED]]) {
			const r = await env.http({ path: `/wp-json/wp/v2/posts/${pid}`, hostHeader: DOMAIN_HOST });
			let j = null; try { j = JSON.parse(r.body); } catch {}
			const idx = r.body.indexOf('"sagnis_translations"');
			check(entry, `emptyTranslationsSerializesAsObjectBraces_${label}`, r.status === 200 && isPlainObject(j?.sagnis_translations) && Object.keys(j.sagnis_translations).length === 0 && r.body.includes('"sagnis_translations":{}') && !r.body.includes('"sagnis_translations":[]'), { status: r.status, snippet: r.body.slice(idx, idx + 50) });
		}

		const rDeList = await env.http({ path: '/de/wp-json/wp/v2/posts?per_page=20', hostHeader: DOMAIN_HOST });
		let jDeList = null; try { jDeList = JSON.parse(rDeList.body); } catch {}
		const deIdsInList = Array.isArray(jDeList) ? jDeList.map((x) => x.id) : [];
		const deItemP = Array.isArray(jDeList) ? jDeList.find((x) => x.id === P_DE) : null;
		check(entry, 'subdirectoryGermanRestCollection200OnlyGermanBlogPosts', rDeList.status === 200 && Array.isArray(jDeList) && deIdsInList.includes(P_DE) && !jDeList.some((it) => String(it.title?.rendered || '').includes('S338 English')) && jDeList.every((it) => it.sagnis_language?.locale === 'de_DE' && it.sagnis_language?.site_group === 'default'), { status: rDeList.status, ids: deIdsInList });
		check(entry, 'subdirectoryGermanCollectionItemTranslationsBackToEnglish', isPlainObject(deItemP?.sagnis_translations) && deItemP.sagnis_translations.en_US?.blog_id === 1 && deItemP.sagnis_translations.en_US?.post_id === P_EN && deItemP.sagnis_translations.en_US?.status === 'publish' && !String(deItemP.sagnis_translations.en_US?.url || '').includes('/de/'), deItemP?.sagnis_translations);
		const selfHrefDe = deItemP?._links?.self?.[0]?.href || '';
		const linkHeaderDe = String(rDeList.headers?.link || '');
		check(entry, 'subdirectoryGermanRestLinksSelfAndLinkHeaderCarryDePrefix', selfHrefDe.startsWith(`${origin}/de/wp-json/wp/v2/posts/`) && linkHeaderDe.includes(`${origin}/de/wp-json/`) && !selfHrefDe.startsWith(`${origin}/wp-json/`), { selfHrefDe, linkHeaderDe });

		const rDeSingle = await env.http({ path: `/de/wp-json/wp/v2/posts/${P_DE}`, hostHeader: DOMAIN_HOST });
		let jDeSingle = null; try { jDeSingle = JSON.parse(rDeSingle.body); } catch {}
		check(entry, 'subdirectoryGermanSingleItem200TranslationsEnglish', rDeSingle.status === 200 && jDeSingle?.id === P_DE && jDeSingle?.sagnis_language?.locale === 'de_DE' && jDeSingle?.sagnis_translations?.en_US?.post_id === P_EN, { status: rDeSingle.status, id: jDeSingle?.id, tr: jDeSingle?.sagnis_translations });

		const rFrList = await env.http({ path: '/wp-json/wp/v2/posts?per_page=20', hostHeader: FR_SUBDOMAIN_HOST });
		let jFrList = null; try { jFrList = JSON.parse(rFrList.body); } catch {}
		const frListIds = Array.isArray(jFrList) ? jFrList.map((x) => x.id) : [];
		check(entry, 'subdomainFrenchRestBaseResolvesFrenchBlogOnly', rFrList.status === 200 && Array.isArray(jFrList) && jFrList.length > 0 && frListIds.includes(Number(sd.fr_published?.post_id)) && !jFrList.some((it) => String(it.title?.rendered || '').includes('S338 English')) && jFrList.every((it) => it.sagnis_language?.locale === 'fr_FR'), { status: rFrList.status, ids: frListIds });
		const frSingleInList = Array.isArray(jFrList) ? jFrList.find((x) => x.id === Number(sd.fr_published?.post_id)) : null;
		check(entry, 'subdomainFrenchRestLinksSelfCarrySubdomainHost', String(frSingleInList?._links?.self?.[0]?.href || '').startsWith(`http://${FR_SUBDOMAIN_HOST}/wp-json/wp/v2/posts/`), frSingleInList?._links?.self);

		const esPostSeed = await env.runProbe('seed_post_on_blog', { blog_id: esId, title: 'S338 Articulo Espanol', content: '<p>Contenido espanol.</p>' });
		const P_ES = Number(esPostSeed.post?.post_id);
		check(entry, 'spanishDomainPostSeededExact', P_ES > 0 && esPostSeed.post?.matches_input === true, esPostSeed.post);
		const rEsList = await env.http({ path: '/wp-json/wp/v2/posts?per_page=20', hostHeader: ES_DOMAIN_HOST });
		let jEsList = null; try { jEsList = JSON.parse(rEsList.body); } catch {}
		const esItem = Array.isArray(jEsList) ? jEsList.find((x) => x.id === P_ES) : null;
		check(entry, 'customDomainSpanishRestBase200WithEsEsLocaleAndEmptyTranslations', rEsList.status === 200 && isPlainObject(esItem?.sagnis_language) && esItem.sagnis_language.locale === 'es_ES' && isPlainObject(esItem?.sagnis_translations) && Object.keys(esItem.sagnis_translations).length === 0 && rEsList.body.includes('"sagnis_translations":{}'), { status: rEsList.status, item: esItem });
		const rEsSingle = await env.http({ path: `/wp-json/wp/v2/posts/${P_ES}`, hostHeader: ES_DOMAIN_HOST });
		let jEsSingle = null; try { jEsSingle = JSON.parse(rEsSingle.body); } catch {}
		check(entry, 'customDomainSpanishSingleItem200LinksSelfOnCustomHost', rEsSingle.status === 200 && jEsSingle?.id === P_ES && String(jEsSingle?._links?.self?.[0]?.href || '').startsWith(`http://${ES_DOMAIN_HOST}/wp-json/wp/v2/posts/`), { status: rEsSingle.status, links: jEsSingle?._links?.self });

		// 4. Anonymous POST spoof rejected; cookie+nonce auth intact; read-only fields ignored on real REST write.
		const linkCountBeforeAnon = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_translation_links`')[0]?.c || 0);
		const postsCountBeforeAnon = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_00001_posts`')[0]?.c || 0);
		const spoofBody = JSON.stringify({
			title: 'S338 Spoof Attempt',
			status: 'publish',
			sagnis_translations: { de_DE: { blog_id: deId, post_id: P_DE, url: 'https://evil.invalid/spoof', status: 'publish' } },
		});
		const rAnonPost = await env.http({
			method: 'POST', path: '/wp-json/wp/v2/posts', hostHeader: DOMAIN_HOST,
			headers: { 'Content-Type': 'application/json' }, body: spoofBody,
		});
		let jAnonPost = null; try { jAnonPost = JSON.parse(rAnonPost.body); } catch {}
		const linkCountAfterAnon = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_translation_links`')[0]?.c || 0);
		const postsCountAfterAnon = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_00001_posts`')[0]?.c || 0);
		check(entry, 'anonymousSpoofedPostRejected401or403WithZeroDbChanges', (rAnonPost.status === 401 || rAnonPost.status === 403) && linkCountBeforeAnon === linkCountAfterAnon && postsCountBeforeAnon === postsCountAfterAnon, { status: rAnonPost.status, code: jAnonPost?.code });

		const login = await env.loginCookies(DOMAIN_HOST);
		check(entry, 'superAdminLoginCookiesIssued', login.cookies.length > 50, { status: login.status });

		const rCookieNoNonce = await env.http({
			method: 'POST', path: '/de/wp-json/wp/v2/posts', hostHeader: DOMAIN_HOST,
			headers: { 'Content-Type': 'application/json', Cookie: login.cookies }, body: spoofBody,
		});
		let jNoNonce = null; try { jNoNonce = JSON.parse(rCookieNoNonce.body); } catch {}
		check(entry, 'cookieAuthWithoutNonceDowngradesToAnonymousAndRejectedByCore', (rCookieNoNonce.status === 401 || rCookieNoNonce.status === 403) && jNoNonce?.code === 'rest_cannot_create', { status: rCookieNoNonce.status, code: jNoNonce?.code });
		const rCookieBadNonce = await env.http({
			method: 'POST', path: '/de/wp-json/wp/v2/posts', hostHeader: DOMAIN_HOST,
			headers: { 'Content-Type': 'application/json', Cookie: login.cookies, 'X-WP-Nonce': 'invalidnonce1234' }, body: spoofBody,
		});
		let jBadNonce = null; try { jBadNonce = JSON.parse(rCookieBadNonce.body); } catch {}
		check(entry, 'cookieAuthWithInvalidNonceFailsWithRestCookieInvalidNonce', (rCookieBadNonce.status === 401 || rCookieBadNonce.status === 403) && jBadNonce?.code === 'rest_cookie_invalid_nonce', { status: rCookieBadNonce.status, code: jBadNonce?.code });

		const nonceRes = await env.runProbe('session_nonce', {}, { cookies: login.cookies, reqPath: '/de/' });
		check(entry, 'sessionNonceGeneratedForCookieAuthenticatedUser1', nonceRes.user_id === 1 && typeof nonceRes.nonce === 'string' && nonceRes.nonce.length > 5, { uid: nonceRes.user_id });

		const rAnonSettings = await env.http({ path: '/de/wp-json/wp/v2/settings', hostHeader: DOMAIN_HOST });
		check(entry, 'anonymousSettingsEndpointDenied401or403', rAnonSettings.status === 401 || rAnonSettings.status === 403, { status: rAnonSettings.status });

		const rDeSettings = await env.http({
			method: 'GET', path: '/de/wp-json/wp/v2/settings', hostHeader: DOMAIN_HOST,
			headers: { Cookie: login.cookies, 'X-WP-Nonce': nonceRes.nonce },
		});
		let jDeSettings = null; try { jDeSettings = JSON.parse(rDeSettings.body); } catch {}
		check(entry, 'authenticatedSettingsOnGermanBlogShowsLanguageDeDE', rDeSettings.status === 200 && jDeSettings?.language === 'de_DE', { status: rDeSettings.status, language: jDeSettings?.language });

		const rRootSettings = await env.http({
			method: 'GET', path: '/wp-json/wp/v2/settings', hostHeader: DOMAIN_HOST,
			headers: { Cookie: login.cookies, 'X-WP-Nonce': nonceRes.nonce },
		});
		let jRootSettings = null; try { jRootSettings = JSON.parse(rRootSettings.body); } catch {}
		check(entry, 'authenticatedSettingsOnEnglishBlogShowsCoreLanguageEnUSDefault', rRootSettings.status === 200 && jRootSettings?.language === 'en_US', { status: rRootSettings.status, language: jRootSettings?.language, rawWplangOption: base.wplang_blog1 });

		const linkCountBeforeAuthWrite = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_translation_links`')[0]?.c || 0);
		const authTitle = 'S338 German REST Auth Created';
		const rAuthPost = await env.http({
			method: 'POST', path: '/de/wp-json/wp/v2/posts', hostHeader: DOMAIN_HOST,
			headers: { 'Content-Type': 'application/json', Cookie: login.cookies, 'X-WP-Nonce': nonceRes.nonce },
			body: JSON.stringify({
				title: authTitle,
				status: 'publish',
				sagnis_translations: { en_US: { blog_id: 1, post_id: P_EN, url: `${origin}/spoof/`, status: 'publish' } },
				sagnis_language: { locale: 'xx_XX', site_group: 'spoof-group' },
			}),
		});
		let jAuthPost = null; try { jAuthPost = JSON.parse(rAuthPost.body); } catch {}
		const newAuthId = Number(jAuthPost?.id || 0);
		const linkCountAfterAuthWrite = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_translation_links`')[0]?.c || 0);
		const authTitleInBlog1 = Number(env.sqlRows(`SELECT COUNT(*) AS c FROM \`sagnis_00001_posts\` WHERE post_title = '${authTitle}'`)[0]?.c || 0);
		const authTitleInBlogDe = Number(env.sqlRows(`SELECT COUNT(*) AS c FROM \`sagnis_${String(deId).padStart(5, '0')}_posts\` WHERE ID = ${newAuthId} AND post_title = '${authTitle}'`)[0]?.c || 0);
		check(entry, 'authenticatedCookieNoncePostOnDeCreatesPostInBlog2Only', rAuthPost.status === 201 && newAuthId > 0 && authTitleInBlogDe === 1 && authTitleInBlog1 === 0, { status: rAuthPost.status, id: newAuthId, code: jAuthPost?.code, authTitleInBlogDe, authTitleInBlog1 });
		check(entry, 'readOnlyFieldsIgnoredOnRealHttpPostResponseAndLinkTableUnchanged', isPlainObject(jAuthPost?.sagnis_translations) && Object.keys(jAuthPost.sagnis_translations).length === 0 && jAuthPost?.sagnis_language?.locale === 'de_DE' && jAuthPost?.sagnis_language?.site_group === 'default' && linkCountAfterAuthWrite === linkCountBeforeAuthWrite, { tr: jAuthPost?.sagnis_translations, lang: jAuthPost?.sagnis_language, links: linkCountAfterAuthWrite });

		// Internal rest_do_request across switch_to_blog in one PHP process + core schema validation.
		const internalRes = await env.runProbe('validate_fields_and_rest_do_request', { en_post_id: P_EN, de_post_id: P_DE, de_blog_id: deId });
		const ic = internalRes.checks || {};
		check(entry, 'internalRestDoRequestBlog1ThenSwitchBlog2FieldsCorrectNoCrossBlogCacheBleed', ic.blog1_get_status_data_ok === true && ic.blog1_sagnis_language?.locale === 'en_US' && ic.blog1_sagnis_translations?.de_DE?.post_id === P_DE && ic.blog_de_get_status === 200 && ic.blog_de_id === P_DE && ic.blog_de_sagnis_language?.locale === 'de_DE' && ic.blog_de_sagnis_translations?.en_US?.post_id === P_EN, ic);
		check(entry, 'internalRestSelfLinkCarriesDePrefixAndRealSchemaValidationPasses', String(ic.blog_de_self_href || '').startsWith(`${origin}/de/wp-json/wp/v2/posts/`) && ic.blog_de_lang_schema_valid === true && ic.blog_de_tr_schema_valid === true, { self: ic.blog_de_self_href, lv: ic.blog_de_lang_schema_valid, tv: ic.blog_de_tr_schema_valid });
		check(entry, 'internalRestPostSpoofIgnoredLinkTableUnchangedAndBlogContextRestored', ic.internal_post_status === 201 && ic.internal_post_has_link_row === false && ic.internal_post_language?.locale === 'de_DE' && ic.link_count_before === ic.link_count_after && ic.current_blog_end === 1, { status: ic.internal_post_status, hasLink: ic.internal_post_has_link_row, before: ic.link_count_before, after: ic.link_count_after });

		// 5. Plugin/theme checks: per-site activation vs mu-plugin CPT, taxonomy/menu table isolation, permalinks.
		const actPlugin = await env.runProbe('activate_site_only_plugin', { de_blog_id: deId });
		check(entry, 'siteOnlyPluginActivatedOnBlog1OnlyInActivePluginsOption', !isPlainObject(actPlugin.activate_result) && (actPlugin.active_plugins_blog1 || []).includes('s338-site-only/s338-site-only.php') && !(actPlugin.active_plugins_blog_de || []).includes('s338-site-only/s338-site-only.php'), { act: actPlugin.activate_result, b1: actPlugin.active_plugins_blog1, bde: actPlugin.active_plugins_blog_de });
		const fRootPlugin = await env.frontInfo('/', DOMAIN_HOST);
		const fDePlugin = await env.frontInfo('/de/', DOMAIN_HOST);
		check(entry, 'nativePluginBootstrapLoadsPerSitePluginOnlyOnBlog1NotBlog2', fRootPlugin.json?.local_thing_exists === true && fDePlugin.json?.local_thing_exists === false && fRootPlugin.json?.book_exists === true && fDePlugin.json?.book_exists === true, { rootLocal: fRootPlugin.json?.local_thing_exists, deLocal: fDePlugin.json?.local_thing_exists });

		const ptc = (await env.runProbe('plugin_tax_menu_checks', { de_blog_id: deId })).report || {};
		check(entry, 'taxonomyTermsStoredOnlyInGermanPrefixedTermsTable', ptc.sql_term_count_de === 1 && ptc.sql_term_count_blog1 === 0 && ptc.blog1_term_lookup_found === false && ptc.p1 === 'sagnis_00001_' && ptc.p2 === `sagnis_${String(deId).padStart(5, '0')}_`, { c1: ptc.sql_term_count_blog1, cde: ptc.sql_term_count_de, p1: ptc.p1, p2: ptc.p2 });
		check(entry, 'bookCptPostsStoredOnlyInGermanPrefixedPostsTable', ptc.sql_book_count_de === 1 && ptc.sql_book_count_blog1 === 0 && Array.isArray(ptc.blog1_book_query_ids) && ptc.blog1_book_query_ids.length === 0, { c1: ptc.sql_book_count_blog1, cde: ptc.sql_book_count_de });
		check(entry, 'navMenuStoredOnlyInGermanBlogTermsAndMenuList', ptc.sql_menu_count_de === 1 && ptc.sql_menu_count_blog1 === 0 && (ptc.blog_de_menus || []).includes('S338 German Menu') && !(ptc.blog1_menu_names_after || []).includes('S338 German Menu') && JSON.stringify(ptc.blog1_menu_names_after) === JSON.stringify(ptc.blog1_menu_names_before), { mde: ptc.sql_menu_count_de, m1: ptc.sql_menu_count_blog1, before: ptc.blog1_menu_names_before, after: ptc.blog1_menu_names_after });
		check(entry, 'aboutPermalinksDifferWithDeOnGermanBlogAndNoSwitchLeaked', typeof ptc.about_permalink_blog1 === 'string' && typeof ptc.about_permalink_blog_de === 'string' && ptc.about_permalink_blog1 !== ptc.about_permalink_blog_de && ptc.about_permalink_blog_de.startsWith(`${origin}/de/`) && !ptc.about_permalink_blog1.startsWith(`${origin}/de/`) && ptc.ms_is_switched_end === false && ptc.current_blog_end === 1, { p1: ptc.about_permalink_blog1, pde: ptc.about_permalink_blog_de, switched: ptc.ms_is_switched_end });

		// Runner-side independent SQL verification against physical DB tables (no PHP involved).
		const p1 = ptc.p1, p2 = ptc.p2;
		check(entry, 'independentNodeMysqlQueryConfirmsCrossBlogTableIsolation', Number(env.sqlRows(`SELECT COUNT(*) AS c FROM \`${p2}terms\` WHERE slug = 's338-fiction-de'`)[0]?.c) === 1 && Number(env.sqlRows(`SELECT COUNT(*) AS c FROM \`${p1}terms\` WHERE slug = 's338-fiction-de'`)[0]?.c) === 0 && Number(env.sqlRows(`SELECT COUNT(*) AS c FROM \`sagnis_blogs\``)[0]?.c) === expectedBlogsCount, { blogsCount: env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_blogs`')[0]?.c, expectedBlogsCount });

		// 6. Real WXR exports from blog 1 and blog 2.
		const wxrDir = path.join(env.envDir, 'wxr-src');
		const wxrEnPath = path.join(wxrDir, 'source-en.xml');
		const wxrDePath = path.join(wxrDir, 'source-de.xml');
		const expEn = await env.runProbe('export_wxr', { blog_id: 1, path: wxrEnPath, out_dir: wxrDir });
		const expDe = await env.runProbe('export_wxr', { blog_id: deId, path: wxrDePath, out_dir: wxrDir });
		const xmlEnDisk = fs.existsSync(wxrEnPath) ? fs.readFileSync(wxrEnPath, 'utf8') : '';
		const xmlDeDisk = fs.existsSync(wxrDePath) ? fs.readFileSync(wxrDePath, 'utf8') : '';
		check(entry, 'wxrExportsWrittenCleanlyStandardWxrFormatAndMetaKey', expEn.export?.bytes > 500 && expDe.export?.bytes > 500 && expEn.export?.has_wxr_version === true && expDe.export?.has_wxr_version === true && expEn.export?.has_meta_key === true && expDe.export?.has_meta_key === true && Buffer.byteLength(xmlEnDisk, 'utf8') === expEn.export.bytes && Buffer.byteLength(xmlDeDisk, 'utf8') === expDe.export.bytes && xmlEnDisk.includes('<wp:meta_key><![CDATA[_sagnis_translation_group]]></wp:meta_key>') && xmlEnDisk.includes(`<wp:meta_value><![CDATA[${U}]]></wp:meta_value>`) && xmlDeDisk.includes(`<wp:meta_value><![CDATA[${U}]]></wp:meta_value>`) && xmlEnDisk.includes(`<title><![CDATA[${sd.en_main.title}]]></title>`) && xmlDeDisk.includes(`<title><![CDATA[${sd.de_main.title}]]></title>`), { expEn: expEn.export, expDe: expDe.export });

		// 7. WXR Import Scenario A: sequential uploads into fresh group `wxr-target` -> cross-group deterministic remap.
		const impCommon = { importer_path: importerPluginPath, admin_user_id: 1 };
		const impRun1 = await env.runProbe('run_wxr_import', { ...impCommon, blog_id: tAId, wxr_path: wxrEnPath });
		const s1 = impRun1.import_snapshot || {};
		entry.import_run1_summary = s1.summary_transient || null;
		const impEn = (s1.posts || []).find((p) => p.post_title === sd.en_main?.title && p.post_content === sd.en_main?.content);
		check(entry, 'importRun1NoPhpWarningsInvariantsHoldAndBlogRestored', s1.invariant_errors?.length === 0 && (s1.warnings_during_import || []).length === 0 && s1.ms_is_switched_after_restore === false && s1.current_blog_id === 1 && s1.pre_class_existed === false && s1.post_class_existed === true && impRun1.import_completed_call === true, { errs: s1.invariant_errors, warns: s1.warnings_during_import, htmlTail: s1.import_html_tail, msSw: s1.ms_is_switched_after_restore, curBlog: s1.current_blog_id, preCls: s1.pre_class_existed, postCls: s1.post_class_existed, impCall: impRun1.import_completed_call });
		check(entry, 'importRun1SourcePostImportedByteExactTitleAndContent', Boolean(impEn) && impEn.link_uuid !== null && impEn.mirror_values?.length === 1, impEn ? { titleMatch: impEn.post_title === sd.en_main?.title, contentMatch: impEn.post_content === sd.en_main?.content, lenExp: (sd.en_main?.content || '').length, lenGot: impEn.post_content?.length } : (s1.posts || []).map((p) => p.post_title));
		const mappedU = impEn?.link_uuid || '';
		const expectedMappedU = expectedRemapUuid(1, 'wxr-target', U);
		check(entry, 'importRun1CrossGroupCollisionRemappedToExpectedDeterministicV4', typeof mappedU === 'string' && mappedU.length === 36 && mappedU !== U && mappedU === expectedMappedU, { mappedU, expectedMappedU, U });
		const linkedOnA1 = (s1.posts || []).filter((p) => p.link_uuid !== null);
		check(entry, 'importRun1TargetPostsSingletonStagingZeroVisibleSiblingsAndMirrorsExact', linkedOnA1.length >= 2 && linkedOnA1.every((p) => Object.keys(p.translations || {}).length === 0 && Array.isArray(p.mirror_values) && p.mirror_values.length === 1 && p.mirror_values[0] === p.link_uuid), linkedOnA1.map((p) => ({ id: p.ID, tr: Object.keys(p.translations || {}), m: p.mirror_values })));
		check(entry, 'importRun1SummaryTransientIntegerCountsAndMatchesLinks', s1.summary_transient && Number.isInteger(s1.summary_transient.posts_linked) && Number.isInteger(s1.summary_transient.skipped_collisions) && Number.isInteger(s1.summary_transient.mirror_cleaned) && s1.summary_transient.posts_linked === linkedOnA1.length && s1.summary_transient.posts_linked >= 2 && s1.summary_transient.skipped_collisions === 0, s1.summary_transient);
		const uRowsAfterRun1 = (s1.all_links || []).filter((r) => r.group_uuid === U);
		check(entry, 'originalClusterUNotTouchedByCrossGroupRemapRun1', uRowsAfterRun1.length === 2 && uRowsAfterRun1.every((r) => r.site_group === 'default' && (Number(r.blog_id) === 1 || Number(r.blog_id) === deId)), uRowsAfterRun1);

		// One-time summary notice renders once with counts and consumes transient.
		const noticeRes = await env.runProbe('render_import_notice_once', { admin_user_id: 1, blog_id: tAId });
		check(entry, 'oneTimeImportSummaryNoticeRendersEscapedOnceAndDeletesTransient', noticeRes.notice_first?.includes('<div class="notice notice-info is-dismissible"><p>') && noticeRes.notice_first?.includes(`${s1.summary_transient?.posts_linked} posts linked`) && noticeRes.notice_second === '' && (noticeRes.transient_after === false || noticeRes.transient_after === null), { first: noticeRes.notice_first, second: noticeRes.notice_second });

		// Import Run 2 on target blog B in a separate HTTP request.
		const impRun2 = await env.runProbe('run_wxr_import', { ...impCommon, blog_id: tBId, wxr_path: wxrDePath });
		const s2 = impRun2.import_snapshot || {};
		const impDe = (s2.posts || []).find((p) => p.post_title === sd.de_main?.title && p.post_content === sd.de_main?.content);
		const impDeId = Number(impDe?.ID || 0), impEnId = Number(impEn?.ID || 0);
		check(entry, 'importRun2GermanPostImportedByteExactAndSameRemappedCluster', Boolean(impDe) && impDeId > 0 && impDe.link_uuid === mappedU && s2.invariant_errors?.length === 0 && s2.warnings_during_import?.length === 0, impDe ? { linkUuid: impDe.link_uuid, mappedU, contentMatch: impDe.post_content === sd.de_main?.content } : s2.posts?.map((p) => p.post_title));
		const mappedRows = (s2.all_links || []).filter((r) => r.group_uuid === mappedU);
		check(entry, 'remappedClusterHasExactlyTwoRowsOnTargetBlogsInTargetGroup', mappedRows.length === 2 && mappedRows.map((r) => Number(r.blog_id)).sort((a, b) => a - b).join(',') === `${tAId},${tBId}` && mappedRows.every((r) => r.site_group === 'wxr-target'), mappedRows);
		const linkedOnB2 = (s2.posts || []).filter((p) => p.link_uuid !== null);
		check(entry, 'importRun2SummaryMatchesLinkedPostsAndOriginalUClusterStillTwoRows', s2.summary_transient?.posts_linked === linkedOnB2.length && s2.summary_transient?.skipped_collisions === 0 && (s2.all_links || []).filter((r) => r.group_uuid === U).length === 2, { sum2: s2.summary_transient, linkedB2: linkedOnB2.length });

		const tASnapAfter2 = (await env.runProbe('collect_blog_snapshot', { blog_id: tAId })).snapshot || {};
		const tBSnapAfter2 = (await env.runProbe('collect_blog_snapshot', { blog_id: tBId })).snapshot || {};
		const impEnOnA = (tASnapAfter2.posts || []).find((p) => p.ID === impEnId) || {};
		const impDeOnB = (tBSnapAfter2.posts || []).find((p) => p.ID === impDeId) || {};
		const enTrAfter2 = impEnOnA.translations || {};
		const deTrAfter2 = impDeOnB.translations || {};
		const enTrVals = Object.values(enTrAfter2), deTrVals = Object.values(deTrAfter2);
		check(entry, 'afterImportRun2BothBlogsSeeEachOtherAndNeverOriginalSourcePosts', enTrVals.length === 1 && enTrVals[0]?.blog_id === tBId && enTrVals[0]?.post_id === impDeId && enTrVals[0]?.locale === 'de_DE' && deTrVals.length === 1 && deTrVals[0]?.blog_id === tAId && deTrVals[0]?.post_id === impEnId && deTrVals[0]?.locale === 'en_US', { enTr: enTrVals, deTr: deTrVals });
		check(entry, 'mirrorInvariantsHoldOnBothTargetBlogsAfterRun2', (tASnapAfter2.invariant_errors || []).length === 0 && (tBSnapAfter2.invariant_errors || []).length === 0, { a: tASnapAfter2.invariant_errors, b: tBSnapAfter2.invariant_errors });

		// Anonymous HTTP GET of imported posts on /wxr-en/ and /wxr-de/ REST bases shows linked translations.
		const rHttpImpEn = await env.http({ path: `/wxr-en/wp-json/wp/v2/posts/${impEnId}`, hostHeader: DOMAIN_HOST });
		let jHttpImpEn = null; try { jHttpImpEn = JSON.parse(rHttpImpEn.body); } catch {}
		const trHttpDe = jHttpImpEn?.sagnis_translations?.de_DE;
		check(entry, 'anonymousHttpGetImportedEnglishOnWxrEnShowsImportedGermanUrlNotSource', rHttpImpEn.status === 200 && trHttpDe?.blog_id === tBId && trHttpDe?.post_id === impDeId && trHttpDe?.status === 'publish' && trHttpDe?.url === enTrVals[0]?.url && new URL(trHttpDe.url).pathname.startsWith('/wxr-de/') && Object.keys(jHttpImpEn.sagnis_translations).length === 1, { status: rHttpImpEn.status, tr: jHttpImpEn?.sagnis_translations });
		const rHttpImpDe = await env.http({ path: `/wxr-de/wp-json/wp/v2/posts/${impDeId}`, hostHeader: DOMAIN_HOST });
		let jHttpImpDe = null; try { jHttpImpDe = JSON.parse(rHttpImpDe.body); } catch {}
		const trHttpEn = jHttpImpDe?.sagnis_translations?.en_US;
		check(entry, 'anonymousHttpGetImportedGermanOnWxrDeShowsImportedEnglishUrl', rHttpImpDe.status === 200 && trHttpEn?.blog_id === tAId && trHttpEn?.post_id === impEnId && trHttpEn?.status === 'publish' && new URL(trHttpEn.url).pathname.startsWith('/wxr-en/'), { status: rHttpImpDe.status, tr: jHttpImpDe?.sagnis_translations });

		// Source original post on blog 1 still links only to original P_DE.
		const rSrcAfter = await env.http({ path: `/wp-json/wp/v2/posts/${P_EN}`, hostHeader: DOMAIN_HOST });
		let jSrcAfter = null; try { jSrcAfter = JSON.parse(rSrcAfter.body); } catch {}
		check(entry, 'originalSourceBlog1PostStillLinkedOnlyToOriginalGermanAfterImports', rSrcAfter.status === 200 && jSrcAfter?.sagnis_translations?.de_DE?.post_id === P_DE && jSrcAfter?.sagnis_translations?.de_DE?.blog_id === deId && Object.keys(jSrcAfter?.sagnis_translations || {}).length === 1, jSrcAfter?.sagnis_translations);

		// 8. Duplicate Import Run 3 on target blog A: slot occupancy skips all linked imports without touching existing links.
		const snapBeforeRun3 = (await env.runProbe('collect_blog_snapshot', { blog_id: tAId })).snapshot || {};
		const targetLinksBeforeRun3 = (snapBeforeRun3.links_for_blog || []).length;
		const impRun3 = await env.runProbe('run_wxr_import', { ...impCommon, blog_id: tAId, wxr_path: wxrEnPath });
		const s3 = impRun3.import_snapshot || {};
		entry.import_run3_summary = s3.summary_transient || null;
		const mappedRowsAfter3 = (s3.all_links || []).filter((r) => r.group_uuid === mappedU);
		check(entry, 'duplicateRun3LinkTableRowCountsUnchanged', s3.links_after_target === targetLinksBeforeRun3 && mappedRowsAfter3.length === 2 && s3.invariant_errors?.length === 0, { before: targetLinksBeforeRun3, after: s3.links_after_target, mappedCount: mappedRowsAfter3.length, errs: s3.invariant_errors });
		// Note: WP Importer's post_exists() may map some source posts back onto existing linked posts
		// (counted idempotently in posts_linked with mirror repaired) or create new posts (slot-skipped).
		// Link row counts never grow and summary accounts for every imported group meta exactly once.
		const oldLinked3MirrorsOk = (s3.posts || []).filter((p) => !(s3.new_post_ids || []).includes(p.ID) && p.link_uuid !== null).every((p) => p.mirror_values?.length === 1 && p.mirror_values[0] === p.link_uuid);
		const expMetaCount = Number(expEn.export?.meta_key_count || 0);
		check(entry, 'duplicateRun3SummaryAccountsForEveryInputAndZeroNewLinks', s3.summary_transient && s3.summary_transient.posts_linked + s3.summary_transient.skipped_collisions === expMetaCount && s3.summary_transient.skipped_collisions >= 1 && oldLinked3MirrorsOk && s3.links_after_target === targetLinksBeforeRun3, { sum3: s3.summary_transient, expMetaCount, oldLinked3MirrorsOk, before: targetLinksBeforeRun3, after: s3.links_after_target });
		const newPosts3 = (s3.posts || []).filter((p) => (s3.new_post_ids || []).includes(p.ID));
		const newEnMainPosts3 = newPosts3.filter((p) => p.post_title === sd.en_main?.title);
		check(entry, 'duplicateRun3CreatedNewPostCopyAndSkippedAllItsMirrorsClean', Array.isArray(s3.new_post_ids) && s3.new_post_ids.length > 0 && newEnMainPosts3.length >= 1 && newPosts3.every((p) => p.link_uuid === null && Array.isArray(p.mirror_values) && p.mirror_values.length === 0), { newCount: newPosts3.length, newEnMainCount: newEnMainPosts3.length, sample: newPosts3.slice(0, 3).map((p) => ({ id: p.ID, link: p.link_uuid, m: p.mirror_values })) });
		check(entry, 'originalRun1LinkedEnglishPostStillLinkedAfterDuplicateRun3', (s3.posts || []).some((p) => p.ID === impEnId && p.link_uuid === mappedU && p.mirror_values?.length === 1 && p.mirror_values[0] === mappedU), (s3.posts || []).find((p) => p.ID === impEnId));

		// Direct SQL cross-check on postmeta mirror table of blog A: no meta rows for skipped new post IDs.
		const newIdsCsv = (s3.new_post_ids || []).map((n) => Number(n)).filter((n) => n > 0).join(',') || '0';
		const skippedMetaRowsSql = Number(env.sqlRows(`SELECT COUNT(*) AS c FROM \`sagnis_${String(tAId).padStart(5, '0')}_postmeta\` WHERE post_id IN (${newIdsCsv}) AND meta_key = '_sagnis_translation_group'`)[0]?.c || 0);
		check(entry, 'directSqlConfirmsZeroGroupMetaRowsOnSkippedDuplicatePosts', skippedMetaRowsSql === 0, { skippedMetaRowsSql });

		// Cross-group link unit guard on native DB (two unlinked posts in different groups).
		const brandBPost = await env.runProbe('seed_post_on_blog', { blog_id: brandBId, title: 'S338 BrandB Post', content: '<p>Brand B content.</p>' });
		const brandBPostId = Number(brandBPost.post?.post_id || 0);
		const guard = (await env.runProbe('cross_group_guard', { blog_a: tAId, post_a: (s3.posts || []).find((p) => p.link_uuid === null && p.post_type === 'post' && !s3.new_post_ids.includes(p.ID))?.ID, blog_b: brandBId, post_b: brandBPostId })).guard || {};
		check(entry, 'crossGroupLinkGuardReturnsWpErrorAndZeroRowChanges', guard.result?.wp_error === 'sagnis_multilingual_cross_group_forbidden' && guard.links_before === guard.links_after, guard);

		const guard2 = (await env.runProbe('cross_group_guard', { blog_a: brandBId, post_a: brandBPostId, blog_b: 1, post_b: P_UNLINKED })).guard || {};
		check(entry, 'brandBVsDefaultGroupCrossLinkForbiddenWithNoRowsAdded', guard2.result?.wp_error === 'sagnis_multilingual_cross_group_forbidden' && guard2.links_before === guard2.links_after, guard2);

		// Final hygiene: zero outbound mail attempts across all operations and clean switch state.
		const finalBase = (await env.runProbe('baseline')).state || {};
		check(entry, 'zeroUnexpectedOutboundMailAcrossEntireScenarioAndSwitchedStackClean', Number(finalBase.mail_count) === 0 && finalBase.current_blog_id === 1, { mail: finalBase.mail_count, blog: finalBase.current_blog_id });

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

async function main() {
	if (!fs.existsSync(zipPath)) throw new Error(`Package ZIP not found: ${zipPath}`);
	const zipListing = execFileSync('unzip', ['-Z1', zipPath], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }).split('\n').map((s) => s.trim()).filter(Boolean);
	const importerEntries = zipListing.filter((n) => n.toLowerCase().includes('wordpress-importer'));
	const hasModule = zipListing.some((n) => n.endsWith('wp-includes/sagnis/multilingual-integrations.php'));
	if (!hasModule) throw new Error('Packaged ZIP does not contain multilingual-integrations.php');
	if (importerEntries.length > 0) throw new Error(`Packaged ZIP contains bundled wordpress-importer files: ${importerEntries.slice(0, 5).join(', ')}`);
	log(`ZIP preflight OK: contains multilingual-integrations.php, 0 wordpress-importer entries (${zipListing.length} files total)`);

	const runTag = crypto.randomBytes(4).toString('hex');
	const containers = [];
	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's338-native-'));
	let report = {
		ticket: 338,
		started_at: new Date().toISOString(),
		zip_sha256: sha256File(zipPath),
		zip_wordpress_importer_entries: importerEntries,
		importer_pin: { version: IMPORTER_VERSION, url: IMPORTER_URL, sha256: IMPORTER_SHA256 },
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
		// Download and SHA-256 verify pinned official wordpress-importer outside src/ before unzip.
		const impDir = path.join(workRoot, 'external-importer');
		fs.mkdirSync(impDir, { recursive: true });
		const impZip = path.join(impDir, `wordpress-importer.${IMPORTER_VERSION}.zip`);
		try {
			execFileSync('curl', ['-fsSL', '--retry', '3', '--max-time', '120', '-o', impZip, IMPORTER_URL], { stdio: ['ignore', 'pipe', 'pipe'] });
		} catch (curlErr) {
			log(`curl failed (${curlErr.message}); trying Node fetch`);
			const res = await fetch(IMPORTER_URL);
			if (!res.ok) throw new Error(`Failed downloading importer: HTTP ${res.status}`);
			fs.writeFileSync(impZip, Buffer.from(await res.arrayBuffer()));
		}
		const actualSha = sha256File(impZip);
		const a = Buffer.from(actualSha, 'hex'), b = Buffer.from(IMPORTER_SHA256, 'hex');
		if (a.length !== b.length || !crypto.timingSafeEqual(a, b)) {
			throw new Error(`SHA-256 mismatch for wordpress-importer ${IMPORTER_VERSION}: expected ${IMPORTER_SHA256}, got ${actualSha}`);
		}
		const impExtract = path.join(impDir, 'extract');
		fs.mkdirSync(impExtract, { recursive: true });
		execFileSync('unzip', ['-q', impZip, '-d', impExtract]);
		const importerPluginPath = path.join(impExtract, 'wordpress-importer', 'wordpress-importer.php');
		if (!fs.existsSync(importerPluginPath)) throw new Error(`Extracted wordpress-importer.php not found at ${importerPluginPath}`);
		report.importer_pin.verified_sha256 = actualSha;
		log(`Pinned wordpress-importer ${IMPORTER_VERSION} downloaded and SHA-256 verified outside src/`);

		// Spin MySQL 8.4 and MariaDB 11.4 containers.
		const engines = {};
		for (const spec of [{ key: 'mysql', image: 'mysql:8.4' }, { key: 'mariadb', image: 'mariadb:11.4' }]) {
			const port = await findFreePort();
			const pass = crypto.randomBytes(10).toString('hex');
			const cname = `s338-${spec.key}-${process.pid}-${crypto.randomBytes(3).toString('hex')}`;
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

		// Run MySQL and MariaDB branches concurrently (separate containers, isolated work dirs).
		await Promise.all([
			scenarioMain(engines.mysql, workRoot, runTag, importerPluginPath, importerEntries).then((entry) => {
				report.scenarios[`mysql-${entry.scenario_type}`] = entry;
				log(`mysql-${entry.scenario_type}: class=${entry.overall_classification} (${entry.duration_ms}ms) failed=${Object.keys(entry.failures).length} probeIssues=${entry.probe_issues?.length || 0}`);
			}),
			scenarioMain(engines.mariadb, workRoot, runTag, importerPluginPath, importerEntries).then((entry) => {
				report.scenarios[`mariadb-${entry.scenario_type}`] = entry;
				log(`mariadb-${entry.scenario_type}: class=${entry.overall_classification} (${entry.duration_ms}ms) failed=${Object.keys(entry.failures).length} probeIssues=${entry.probe_issues?.length || 0}`);
			}),
		]);
	} catch (e) {
		report.fatal_harness_error = String(e && e.stack || e);
		log(`FATAL HARNESS ERROR: ${report.fatal_harness_error}`);
	} finally {
		report.finished_at = new Date().toISOString();
		cleanupSync();
	}

	const failed = Object.values(report.scenarios).filter((s) => s.overall_classification !== 'verified_compatible');
	const totalScenarios = Object.keys(report.scenarios).length;
	report.summary = { total_scenarios: totalScenarios, passed_scenarios: totalScenarios - failed.length, failed_scenarios: failed.length };
	try {
		fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
		fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
		log(`Report written: ${reportPath}`);
	} catch (e) {
		console.error(`Failed to write report: ${e.message}`);
	}

	if (report.fatal_harness_error || totalScenarios === 0 || failed.length > 0) {
		for (const s of failed) {
			log(`FAILED scenario ${s.engine}-${s.scenario_type}: failed checks = ${Object.keys(s.failures).join(', ')}`);
			if (s.harness_error) log(`harness_error: ${s.harness_error}`);
			if (s.probe_issues?.length) log(`probe issues sample: ${snippet(s.probe_issues.slice(0, 3), 3000)}`);
			for (const [k, v] of Object.entries(s.failures).slice(0, 12)) log(`  [${k}] ${snippet(v, 500)}`);
		}
		log(`FAIL: ${failed.length} scenario(s) failed of ${totalScenarios}`);
		process.exit(2);
	}
	log(`PASS: all ${totalScenarios} native scenarios verified on MySQL 8.4 and MariaDB 11.4`);
	process.exit(0);
}

main().catch((err) => { console.error(err && err.stack || err); process.exit(1); });
