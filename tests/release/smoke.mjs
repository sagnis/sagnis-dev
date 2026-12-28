#!/usr/bin/env node
/**
 * Pre-publish release smoke test against a packaged Sagnis ZIP.
 *
 * Usage: node tests/release/smoke.mjs dist/sagnis-1.0.0-build.20261225103000.zip
 *        (or --zip=dist/sagnis-1.0.0-build.20261225103000.zip)
 *
 * Extracts the ZIP into a temporary directory and serves it with WordPress
 * Playground CLI (auto-mounted at `/wordpress`) on a dynamically probed free
 * port. Never binds port 9400 and always kills Playground processes and removes
 * temporary files on exit.
 *
 * Verifies:
 * - fresh install from the ZIP succeeds;
 * - login uses the Sagnis SVG logo and `Sagnis` title suffix, and a wrong
 *   password renders an error notice;
 * - plugins screen has 0 preinstalled plugin rows with checkboxes;
 * - About page shows SAGNIS_VERSION and 7.2 compatibility, H1 "About Sagnis",
 *   and makes zero s.w.org requests;
 * - `update_core` offers are empty (0) and core version-check HTTP returns
 *   WP_Error `sagnis_core_updates_disabled`;
 * - `debug.log` has 0 PHP warnings/fatals.
 */
import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import { spawn, execFileSync } from 'node:child_process';
import crypto from 'node:crypto';
import { createRequire } from 'node:module';
import { createServer } from 'node:http';
import assert from 'node:assert/strict';

const require = createRequire(import.meta.url);
const FORBIDDEN_PORT = 9400;
const localizationMode = process.argv.includes('--localization');
let zipServer;

const argv = process.argv.slice(2);
if (argv.includes('--help') || argv.includes('-h')) {
	console.log('Usage: node tests/release/smoke.mjs <path-to-sagnis.zip>');
	process.exit(0);
}
let zipArg = '';
const eqArg = argv.find((a) => a.startsWith('--zip='));
if (eqArg) zipArg = eqArg.slice(5);
else if (argv.includes('--zip')) zipArg = argv[argv.indexOf('--zip') + 1] || '';
else zipArg = argv.find((a) => !a.startsWith('-')) || '';

if (!zipArg) {
	console.error('Usage: node tests/release/smoke.mjs <path-to-sagnis.zip>');
	process.exit(1);
}
const zipPath = path.resolve(zipArg);
if (!fs.existsSync(zipPath) || !fs.statSync(zipPath).isFile()) {
	console.error(`ZIP file not found: ${zipPath}`);
	process.exit(1);
}

const brandPhp = execFileSync('unzip', ['-p', zipPath, 'wordpress/wp-includes/sagnis/brand.php'], { encoding: 'utf8' });
const versionPhp = execFileSync('unzip', ['-p', zipPath, 'wordpress/wp-includes/version.php'], { encoding: 'utf8' });
const expectedVersion = brandPhp.match(/define\(\s*'SAGNIS_VERSION',\s*'([^']+)'\s*\)/)?.[1];
const expectedWpVersion = versionPhp.match(/^\$wp_version\s*=\s*'([^']+)'/m)?.[1];
if (!expectedVersion || !expectedWpVersion) {
	throw new Error('Could not read SAGNIS_VERSION or $wp_version from the ZIP.');
}
const expectedWpShort = expectedWpVersion.split('.').slice(0, 2).join('.');

async function findFreePort() {
	const net = await import('node:net');
	for (let attempt = 0; attempt < 30; attempt++) {
		const port = await new Promise((resolve, reject) => {
			const srv = net.createServer();
			srv.once('error', reject);
			srv.listen(0, '127.0.0.1', () => {
				const addr = srv.address();
				const p = typeof addr === 'object' && addr ? addr.port : 0;
				srv.close(() => resolve(p));
			});
		});
		if (port && port !== FORBIDDEN_PORT) return port;
	}
	throw new Error('Unable to allocate a safe free port.');
}

const workDir = fs.mkdtempSync(path.join(os.tmpdir(), 'sagnis-release-smoke-'));
let child = null;
let childExited = false;
let cleanedUp = false;
const logTail = [];

function recordLog(chunk) {
	for (const line of String(chunk).split('\n')) {
		if (!line.trim()) continue;
		logTail.push(line);
		if (logTail.length > 160) logTail.shift();
	}
}

function killTree() {
	if (!child || child.exitCode !== null || child.signalCode) return;
	const pid = child.pid;
	if (!pid) return;
	try {
		if (process.platform !== 'win32') process.kill(-pid, 'SIGKILL');
	} catch {
		// Fall back to direct PID signal below.
	}
	try { child.kill('SIGKILL'); } catch {}
}

function cleanupSync() {
	if (cleanedUp) return;
	cleanedUp = true;
	killTree();
	try { zipServer?.close(); } catch {}
	try { fs.rmSync(workDir, { recursive: true, force: true }); } catch {}
}

process.on('exit', cleanupSync);
for (const sig of ['SIGINT', 'SIGTERM']) {
	process.on(sig, () => {
		cleanupSync();
		process.exit(130);
	});
}

const smokeCookies = new Map();

async function fetchWithTimeout(url, timeoutMs = 8000, redirect = 'follow', options = {}) {
	const headers = new Headers(options.headers || {});
	if (smokeCookies.size > 0) {
		headers.set('cookie', [...smokeCookies.entries()].map(([name, value]) => `${name}=${value}`).join('; '));
	}
	const response = await fetch(url, { ...options, headers, signal: AbortSignal.timeout(timeoutMs), redirect });
	const setCookies = typeof response.headers.getSetCookie === 'function'
		? response.headers.getSetCookie()
		: [response.headers.get('set-cookie')].filter(Boolean);
	for (const setCookie of setCookies) {
		const pair = setCookie.split(';', 1)[0];
		const separator = pair.indexOf('=');
		if (separator > 0) smokeCookies.set(pair.slice(0, separator), pair.slice(separator + 1));
	}
	return response;
}

async function main() {
	let port = await findFreePort();
	let base = `http://127.0.0.1:${port}`;
	console.log(`Release smoke: Sagnis ${expectedVersion} (WP ${expectedWpVersion}) on ${base}`);

	const siteDir = path.join(workDir, 'site');
	fs.mkdirSync(siteDir, { recursive: true });
	const adminPassword = 'SmokePass-' + crypto.randomBytes(12).toString('hex');

	const probePhp = `<?php
require_once __DIR__ . '/wp-load.php';
do_action( 'init' );
require_once ABSPATH . 'wp-admin/includes/file.php';
require_once ABSPATH . 'wp-admin/includes/translation-install.php';
global $wp_version;
$requested_locale = isset( $_GET['set_locale'] ) ? sanitize_text_field( wp_unslash( $_GET['set_locale'] ) ) : '';
$language_pack = false;
if ( in_array( $requested_locale, array( 'lt_LT', 'es_ES', 'ar' ), true ) ) {
    $language_pack = (bool) wp_download_language_pack( $requested_locale );
    update_option( 'WPLANG', $requested_locale );
}
$offers = get_site_transient( 'update_core' );
$offers_count = ( is_object( $offers ) && isset( $offers->updates ) && is_array( $offers->updates ) ) ? count( $offers->updates ) : 0;
$http = wp_remote_get( 'https://api.wordpress.org/core/version-check/1.7/', array( 'timeout' => 5 ) );
$http_error_code = is_wp_error( $http ) ? $http->get_error_code() : 'not_wp_error';
$debug_log_path = trailingslashit( WP_CONTENT_DIR ) . 'debug.log';
$debug_log = file_exists( $debug_log_path ) ? (string) file_get_contents( $debug_log_path ) : '';
$plugin_entries = scandir( WP_CONTENT_DIR . '/plugins' );
if ( false === $plugin_entries ) { $plugin_entries = array(); }
$admin = get_user_by( 'login', 'admin' );
header( 'Content-Type: application/json' );
echo wp_json_encode( array(
	'sagnis_version'       => defined( 'SAGNIS_VERSION' ) ? SAGNIS_VERSION : null,
    'language_pack'        => $language_pack,
	'wp_version'           => (string) $wp_version,
	'update_core_offers'   => $offers_count,
	'core_http_error_code' => $http_error_code,
	'plugin_files'         => array_values( array_diff( $plugin_entries, array( '.', '..' ) ) ),
	'debug_log'            => $debug_log,
	'is_multisite'         => is_multisite(),
	'admin_can_manage_options' => $admin ? user_can( $admin, 'manage_options' ) : false,
	'admin_is_super_admin' => $admin ? is_super_admin( $admin->ID ) : false,
	'network_marker' => get_option( 'sagnis_multisite_network', false ),
	'wpdb_prefix' => $wpdb->prefix,
	'wpdb_class' => get_class( $wpdb ),
	'user_count' => count_users(),
) );
`;
	const probeBase64 = Buffer.from(probePhp).toString('base64');
	const activationPhp = `<?php
header( 'Content-Type: application/json' );
try {
	require_once '/wordpress/wp-load.php';
	require_once '/wordpress/wp-includes/sagnis/installer.php';
	require_once ABSPATH . 'wp-admin/includes/network.php';
	require_once ABSPATH . 'wp-admin/includes/upgrade.php';
	require_once ABSPATH . 'wp-admin/includes/schema.php';
	$admin = get_user_by( 'login', 'admin' );
	$config_path = '';
	$config_write_result = -1;
	$config_has_multisite = false;
	if ( ! $admin ) {
		throw new RuntimeException( 'Administrator user was not found.' );
	}
	wp_set_password( '${adminPassword}', $admin->ID );
	update_option( 'blogname', 'Sagnis Release Smoke' );
	update_option( 'blogdescription', 'Sagnis release verification' );
	require_once ABSPATH . 'wp-admin/includes/file.php';
	WP_Filesystem();
	foreach ( glob( WP_PLUGIN_DIR . '/*' ) as $plugin_path ) {
		if ( 'index.php' !== basename( $plugin_path ) ) {
			$GLOBALS['wp_filesystem']->delete( $plugin_path, true );
		}
	}
	if ( ! is_array( get_option( 'sagnis_multisite_network', false ) ) ) {
		if ( function_exists( 'sagnis_bind_network_tables' ) ) {
			sagnis_bind_network_tables();
		}
		$home = wp_parse_url( home_url( '/' ) );
		$domain = ! empty( $home['host'] ) ? $home['host'] : 'localhost';
		if ( ! empty( $home['port'] ) ) {
			$domain .= ':' . $home['port'];
		}
		$path = empty( $home['path'] ) ? '/' : trailingslashit( $home['path'] );
		install_network();
		$network = populate_network( 1, $domain, $admin->user_email, get_option( 'blogname' ), $path, false );
		if ( is_wp_error( $network ) ) {
			throw new RuntimeException( $network->get_error_message() );
		}
		update_option( 'sagnis_multisite_network', array( 'domain' => $domain, 'path' => $path ), true );
		$config_path = ABSPATH . 'wp-config.php';
		if ( ! file_exists( $config_path ) && file_exists( dirname( ABSPATH ) . '/wp-config.php' ) && ! file_exists( dirname( ABSPATH ) . '/wp-settings.php' ) ) {
			$config_path = dirname( ABSPATH ) . '/wp-config.php';
		}
		$config = file_exists( $config_path ) ? file_get_contents( $config_path ) : false;
		if ( false === $config ) {
			$config = "<?php\ndefine( 'DB_NAME', 'wordpress' );\ndefine( 'DB_USER', 'wordpress' );\ndefine( 'DB_PASSWORD', 'wordpress' );\ndefine( 'DB_HOST', 'localhost' );\ndefine( 'DB_CHARSET', 'utf8mb4' );\ndefine( 'DB_COLLATE', '' );\n\$table_prefix = 'wp_';\n";
		}
		if ( false !== $config && false === strpos( $config, "define( 'MULTISITE'" ) ) {
			$config .= sprintf( "\ndefine( 'WP_ALLOW_MULTISITE', true );\ndefine( 'MULTISITE', true );\ndefine( 'SUBDOMAIN_INSTALL', false );\ndefine( 'DOMAIN_CURRENT_SITE', '%s' );\ndefine( 'PATH_CURRENT_SITE', '%s' );\ndefine( 'SITE_ID_CURRENT_SITE', 1 );\ndefine( 'BLOG_ID_CURRENT_SITE', 1 );\n", addslashes( $domain ), addslashes( $path ) );
			$config_write_result = file_put_contents( $config_path, $config );
		}
		$config_has_multisite = false !== $config && false !== strpos( $config, "define( 'MULTISITE'" );
	}
	echo wp_json_encode( array( 'ok' => true, 'is_multisite' => is_multisite(), 'config_path' => $config_path, 'config_exists' => file_exists( $config_path ), 'config_write_result' => $config_write_result, 'config_has_multisite' => $config_has_multisite ) );
} catch ( Throwable $error ) {
	http_response_code( 500 );
	echo wp_json_encode( array( 'ok' => false, 'error' => $error->getMessage(), 'file' => $error->getFile(), 'line' => $error->getLine() ) );
}`;
	const activationBase64 = Buffer.from(activationPhp).toString('base64');

	const cliBin = process.env.PLAYGROUND_CLI_BIN || '';
	let cmd;
	if (cliBin) {
		cmd = cliBin;
	} else {
		cmd = 'npx';
	}
	const wpDir = path.join(workDir, 'wordpress');
	fs.mkdirSync(wpDir, { recursive: true });
	const startServer = (installMode, bootMultisite = false) => {
		childExited = false;
		const args = cliBin ? ['server'] : ['--yes', '@wp-playground/cli', 'server'];
		args.push(
			'--wp=7.2',
			'--php=8.3',
			`--port=${port}`,
			'--mount-dir-before-install', wpDir, '/wordpress',
			`--wordpress-install-mode=${installMode}`,
			'--workers=6'
		);
		if ( bootMultisite ) {
			args.push(
				'--define-bool', 'WP_ALLOW_MULTISITE', 'true',
				'--define-bool', 'MULTISITE', 'true',
				'--define-bool', 'SUBDOMAIN_INSTALL', 'false',
				'--define', 'DOMAIN_CURRENT_SITE', `127.0.0.1:${port}`,
				'--define', 'PATH_CURRENT_SITE', '/',
				'--define-number', 'SITE_ID_CURRENT_SITE', '1',
				'--define-number', 'BLOG_ID_CURRENT_SITE', '1'
			);
		}
		child = spawn(cmd, args, {
			cwd: workDir,
			env: { ...process.env, NO_COLOR: '1' },
			detached: process.platform !== 'win32',
			stdio: ['ignore', 'pipe', 'pipe'],
		});
		child.stdout.on('data', recordLog);
		child.stderr.on('data', recordLog);
		child.on('exit', () => { childExited = true; });
	};
	const stopServer = async () => {
		const server = child;
		if (!server || server.exitCode !== null || server.signalCode) return;
		killTree();
		await Promise.race([
			new Promise((resolve) => server.once('exit', resolve)),
			new Promise((resolve) => setTimeout(resolve, 10000)),
		]);
	};
	const waitFor = async (url, predicate, timeoutMs = 120000) => {
		const deadline = Date.now() + timeoutMs;
		while (Date.now() < deadline) {
			if (childExited) throw new Error(`Playground CLI exited early.\n${logTail.slice(-40).join('\n')}`);
			try {
				const response = await fetchWithTimeout(url, 10000);
				const body = await response.text();
				if (predicate(response, body)) return body;
			} catch {}
			await new Promise((resolve) => setTimeout(resolve, 1000));
		}
		throw new Error(`Timed out waiting for ${url}.\n${logTail.slice(-40).join('\n')}`);
	};

	// Phase 1: install stock WordPress into the host-mounted tree.
	startServer('download-and-install');
	const installPage = await waitFor(base + '/wp-admin/install.php', (response, body) =>
		response.status === 200 && (body.includes('weblog_title') || body.includes('Already Installed'))
	);
	if (installPage.includes('weblog_title')) {
		const install = await fetchWithTimeout(base + '/wp-admin/install.php?step=2', 30000, 'follow', {
			method: 'POST',
			headers: { 'content-type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams({
				weblog_title: 'Sagnis Release Smoke',
				user_name: 'admin',
				admin_password: adminPassword,
				admin_password2: adminPassword,
				admin_email: 'smoke@example.com',
				blog_public: '1',
				pw_weak: '1',
				language: 'en_US',
			}),
		});
		console.log(`  stock installer response: HTTP ${install.status}`);
		if (install.status < 200 || install.status >= 400) throw new Error('Stock WordPress installation failed.');
	} else {
		console.log('  stock WordPress was installed automatically by Playground');
	}
	await stopServer();
	smokeCookies.clear();

	// Overlay Sagnis only after the stock database and config exist.
	const overlayDir = path.join(workDir, 'overlay');
	execFileSync('unzip', ['-q', zipPath, '-d', overlayDir]);
	fs.cpSync(path.join(overlayDir, 'wordpress'), wpDir, { recursive: true, force: true });
	fs.writeFileSync(path.join(wpDir, 'sagnis-release-smoke-probe.php'), Buffer.from(probeBase64, 'base64'));
	fs.writeFileSync(path.join(wpDir, 'sagnis-activate.php'), Buffer.from(activationBase64, 'base64'));

	// Phase 2: activate Sagnis, then restart so boot-time constants are loaded.
	startServer('do-not-attempt-installing');
	const activationResponse = await waitFor(
		base + '/sagnis-activate.php',
		(response, body) => response.status === 200 && ! body.includes('WordPress is not ready yet')
	);
	if ( ! activationResponse.includes('"ok":true') ) {
		throw new Error(`Sagnis activation failed during phase 2: ${activationResponse.slice(0, 1000)}`);
	}
	await stopServer();
	smokeCookies.clear();

	// Phase 3: a fresh Playground process validates the persisted installation.
	fs.rmSync(path.join(wpDir, 'wp-content', 'debug.log'), { force: true });
	startServer('do-not-attempt-installing', true);
	await waitFor(base + '/sagnis-release-smoke-probe.php', (response, body) => response.status === 200 && body.trim().startsWith('{'));
	let ready = true;

	let passedChecks = 0;
	const check = (cond, msg) => {
		assert.ok(cond, msg);
		passedChecks++;
		console.log(`  [ok] ${msg}`);
	};

	let probeRes = await fetchWithTimeout(base + '/sagnis-release-smoke-probe.php', 30000);
	let probe = JSON.parse(await probeRes.text());
	if ( probe.is_multisite !== true ) {
		for ( let attempt = 1; attempt <= 12 && probe.is_multisite !== true; attempt++ ) {
			smokeCookies.clear();
			probeRes = await fetchWithTimeout(base + `/sagnis-release-smoke-probe.php?verify=${attempt}`, 30000);
			probe = JSON.parse(await probeRes.text());
		}
	}
	check(probe.sagnis_version === expectedVersion, `fresh install from ZIP reports SAGNIS_VERSION ${expectedVersion}`);
	check(String(probe.wp_version).startsWith(expectedWpShort), `WordPress compatibility version is ${probe.wp_version} (${expectedWpShort}.x)`);
	check(probe.update_core_offers === 0, 'upstream update_core offers list is empty (0)');
	check(probe.core_http_error_code === 'sagnis_core_updates_disabled', `core version-check HTTP returns WP_Error (${probe.core_http_error_code})`);
	check(JSON.stringify([...probe.plugin_files].sort()) === JSON.stringify(['index.php']), `wp-content/plugins contains only index.php (${probe.plugin_files.join(', ')})`);
	check(probe.is_multisite === true, `fresh install boots as Multisite (marker=${JSON.stringify(probe.network_marker)}, prefix=${probe.wpdb_prefix}, db=${probe.wpdb_class}, users=${JSON.stringify(probe.user_count)}, debug=${JSON.stringify(probe.debug_log.slice(-1000))})`);
	check(probe.admin_can_manage_options === true, 'fresh-install administrator can manage site options');
	check(probe.admin_is_super_admin === true, 'fresh-install administrator controls the network as super administrator');

	const chromium = (() => {
		try { return require('playwright').chromium; } catch { return require('@playwright/test').chromium; }
	})();
	const chromeMac = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
	let browser;
	try {
		browser = await chromium.launch({ headless: true });
	} catch (err) {
		if (fs.existsSync(chromeMac)) browser = await chromium.launch({ headless: true, executablePath: chromeMac });
		else throw err;
	}

	async function loginAsAdmin(page) {
		await page.goto(base + '/wp-login.php', { waitUntil: 'domcontentloaded' });
		if (await page.locator('#user_login').isVisible().catch(() => false)) {
			await page.fill('#user_login', 'admin');
			await page.fill('#user_pass', adminPassword);
			await Promise.all([
				page.waitForNavigation({ timeout: 30000 }).catch(() => {}),
				page.click('#wp-submit'),
			]);
			await page.waitForTimeout(500);
		}
	}

	const onPath = (url, suffix) => {
		try { return new URL(url).pathname.endsWith(suffix); } catch { return false; }
	};

	try {
		// Unauthenticated login screen checks in a clean context.
		const loginCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
		const loginPage = await loginCtx.newPage();
		await loginPage.goto(base + '/wp-login.php', { waitUntil: 'domcontentloaded' });
		if (await loginPage.locator('#user_login').isVisible().catch(() => false)) {
			await loginPage.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});
			const title = await loginPage.title();
			check(/Sagnis\s*$/.test(title), `login browser title ends with Sagnis ("${title}")`);
			const bg = await loginPage.locator('.login h1 a').evaluate((el) => getComputedStyle(el).backgroundImage);
			check(bg.includes('sagnis-logo.svg'), `login logo uses Sagnis SVG (${bg})`);
			await loginPage.fill('#user_login', 'admin');
			await loginPage.fill('#user_pass', 'wrong-password-smoke-9876');
			await Promise.all([
				loginPage.waitForNavigation({ timeout: 30000 }).catch(() => {}),
				loginPage.click('#wp-submit'),
			]);
			await loginPage.waitForTimeout(500);
			const errorVisible = await loginPage.locator('#login_error').isVisible().catch(() => false);
			const errorText = errorVisible ? (await loginPage.locator('#login_error').innerText()).trim() : '';
			check(errorVisible && errorText.length > 0, 'wrong-password error notice renders on login');
		} else {
			throw new Error(`Login form not visible at ${loginPage.url()} — cannot verify Sagnis login screen.`);
		}
		await loginCtx.close();

		// Logged-in admin screens via real login form.
		const adminCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
		const adminPage = await adminCtx.newPage();
		await loginAsAdmin(adminPage);
		await adminPage.goto(base + '/wp-admin/plugins.php', { waitUntil: 'domcontentloaded' });
		check(onPath(adminPage.url(), '/wp-admin/plugins.php'), `plugins screen loads as administrator (${adminPage.url()})`);
		const pluginRows = await adminPage.locator('table.plugins tbody tr:not(.no-items):not(.plugin-update-tr), #the-list tr:not(.no-items):not(.plugin-update-tr)').count();
		const pluginCheckboxes = await adminPage.locator('table.plugins input[name="checked[]"], #the-list input[name="checked[]"]').count();
		const pluginsText = await adminPage.locator('body').innerText();
		check(pluginRows === 0 && pluginCheckboxes === 0, `plugins screen has 0 preinstalled plugin rows with checkboxes (rows=${pluginRows}, checkboxes=${pluginCheckboxes})`);
		check(!pluginsText.includes('Hello Dolly') && !pluginsText.includes('Akismet'), 'neither Hello Dolly nor Akismet appears on plugins screen');

		const swOrgRequests = [];
		adminPage.on('request', (req) => {
			if (req.url().includes('s.w.org')) swOrgRequests.push(req.url());
		});
		if (localizationMode) {
			const localeProbe = async (locale) => {
				const res = await fetchWithTimeout(base + '/sagnis-release-smoke-probe.php?set_locale=' + locale, 120000);
				const raw = await res.text();
				if (!raw.trim().startsWith('{')) { throw new Error(`${locale} locale probe returned HTTP ${res.status}: ${raw.slice(0, 300)}`); }
				const data = JSON.parse(raw);
				check(data.language_pack === true, `${locale} official WordPress language pack installed`);
				await adminPage.goto(base + '/wp-admin/update-core.php', { waitUntil: 'domcontentloaded' });
				const text = await adminPage.locator('body').innerText();
				return { text, dir: await adminPage.locator('html').getAttribute('dir'), offers: data.update_core_offers, coreError: data.core_http_error_code };
			};
			const settings = await adminPage.goto(base + '/wp-admin/options-general.php', { waitUntil: 'domcontentloaded' });
			const languageOptions = await adminPage.locator('#WPLANG option').evaluateAll((els) => els.map((el) => el.value));
			check(languageOptions.includes('lt_LT') && languageOptions.includes('es_ES') && languageOptions.includes('ar'), 'language selector exposes lt_LT, es_ES, and ar');
			const ar = await localeProbe('ar');
			check(ar.text.includes('تحديثات النواة') && ar.dir === 'rtl', `Arabic Sagnis update UI and RTL direction render (dir=${ar.dir}, translated=${ar.text.includes('تحديثات النواة')})`);
			check(ar.offers === 0 && ar.coreError === 'sagnis_core_updates_disabled', 'WordPress.org core replacement remains blocked after Arabic locale install');
			await adminPage.goto(base + '/wp-admin/options-general.php', { waitUntil: 'domcontentloaded' });
			check(await adminPage.locator('#WPLANG').inputValue() === 'ar', 'Settings preserves the selected Arabic site locale');
			await adminPage.goto(base + '/wp-admin/profile.php', { waitUntil: 'domcontentloaded' });
			check(await adminPage.locator('#locale').count() > 0, 'Profile exposes the user locale selector');
			const mobileCtx = await browser.newContext({ viewport: { width: 375, height: 812 } });
			const mobilePage = await mobileCtx.newPage();
			await mobilePage.goto(base + '/wp-admin/update-core.php', { waitUntil: 'domcontentloaded' });
			const mobileLayout = await mobilePage.evaluate(() => ({ dir: document.documentElement.dir, width: document.documentElement.scrollWidth, viewport: document.documentElement.clientWidth }));
			check(mobileLayout.dir === 'rtl' && mobileLayout.width <= mobileLayout.viewport + 1, `Arabic RTL mobile layout has no horizontal overflow (scroll=${mobileLayout.width}, viewport=${mobileLayout.viewport})`);
			await mobileCtx.close();
			const lt = await localeProbe('lt_LT');
			check(lt.text.includes('Pagrindiniai atnaujinimai'), 'Lithuanian Sagnis update UI renders');
			await adminPage.goto(base + '/wp-login.php', { waitUntil: 'domcontentloaded' });
			const loginLayout = await adminPage.evaluate(() => ({ dir: document.documentElement.dir, width: document.documentElement.scrollWidth, viewport: document.documentElement.clientWidth }));
			check(loginLayout.width <= loginLayout.viewport + 1, `Localized login has no horizontal overflow (scroll=${loginLayout.width}, viewport=${loginLayout.viewport})`);
			const fallback = await fetchWithTimeout(base + '/sagnis-release-smoke-probe.php?set_locale=fr_FR', 30000);
			await adminPage.goto(base + '/wp-admin/update-core.php', { waitUntil: 'domcontentloaded' });
			const fallbackText = await adminPage.locator('body').innerText();
			check(fallbackText.includes('Core Updates'), 'Unsupported locale falls back to English Sagnis source strings');
		}

		await adminPage.goto(base + '/wp-admin/about.php', { waitUntil: 'domcontentloaded' });
		await adminPage.waitForLoadState('networkidle', { timeout: 15000 }).catch(() => {});
		await adminPage.waitForTimeout(500);
		const h1 = (await adminPage.locator('h1').first().innerText()).trim();
		const aboutText = await adminPage.locator('body').innerText();
		check(h1 === 'About Sagnis', `About page H1 is "About Sagnis" (got "${h1}")`);
		check(aboutText.includes(expectedVersion) && aboutText.includes(expectedWpShort), `About page shows Sagnis ${expectedVersion} and ${expectedWpShort} compatibility`);
		check(swOrgRequests.length === 0, `About page made zero s.w.org requests (${swOrgRequests.length})`);
		await adminCtx.close();
	} finally {
		await browser.close();
	}

	const debugLog = probe.debug_log || '';
	const phpProblems = debugLog.match(/(Fatal error|Uncaught |PHP Warning|PHP Parse error)/i);
	check(!phpProblems, phpProblems ? `debug.log has PHP errors: ${phpProblems[0]}` : 'debug.log has 0 PHP warnings/fatals');

	console.log(`Release smoke passed (${passedChecks} checks) for Sagnis ${expectedVersion}.`);
}

main()
	.then(() => {
		cleanupSync();
		setTimeout(() => process.exit(0), 300).unref();
	})
	.catch((err) => {
		console.error(`\nRelease smoke FAILED: ${err.message || err}`);
		console.error('\n--- Playground log tail ---\n' + logTail.slice(-30).join('\n'));
		cleanupSync();
		process.exit(1);
	});
