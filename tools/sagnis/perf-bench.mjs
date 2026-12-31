#!/usr/bin/env node
/**
 * Sagnis #331 performance benchmark harness (manual/release validation tool — never a PR CI gate).
 *
 * Playground mode (default):
 *   node tools/sagnis/perf-bench.mjs --zip=dist/sagnis-test.zip
 *   node tools/sagnis/perf-bench.mjs --build --runs=30 --warmup=5
 *
 * Compares three arms sequentially on identical stack (one Playground server at a time):
 *   - single: pristine WordPress 7.2 single-site
 *   - ms:     pristine WordPress 7.2 one-site Multisite (core install_network/populate_network)
 *   - sagnis: Sagnis release/test ZIP
 *
 * Budget gate (#331 locked policy): Sagnis vs stock one-site Multisite must be within
 * <=5% client median wall-time overhead and <=2 extra front-end SQL queries on `/`.
 * Deterministic assertions for test:sagnis live in tests/sagnis/issue331-perf-tests.php.
 *
 * Native MySQL/MariaDB HTTP mode (point at already-running web roots, e.g. PHP-FPM on native MySQL):
 *   node tools/sagnis/perf-bench.mjs --mode=native --stock-ms-url=https://ms.example.test --sagnis-url=https://sagnis.example.test --runs=30
 * Add --stock-single-url=https://single.example.test to include stock single-site in the report.
 */

import { spawn, execFileSync } from 'node:child_process';
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';

const args = Object.fromEntries(
	process.argv.slice(2).map((arg) => {
		const [k, ...v] = arg.replace(/^--/, '').split('=');
		return [k, v.length ? v.join('=') : true];
	})
);
const mode = args.mode || 'playground';
const runs = Number(args.runs || 30);
const warmup = Number(args.warmup || 5);
const REPO_ROOT = path.resolve(import.meta.dirname, '..', '..');

function median(arr) {
	const s = [...arr].sort((a, b) => a - b);
	const m = Math.floor(s.length / 2);
	return s.length % 2 ? s[m] : (s[m - 1] + s[m]) / 2;
}
function p90(arr) {
	const s = [...arr].sort((a, b) => a - b);
	return s[Math.min(s.length - 1, Math.ceil(0.9 * s.length) - 1)];
}
function pct(delta, base) {
	return base > 0 ? +((delta / base) * 100).toFixed(2) : 0;
}

async function freePort() {
	return new Promise((resolve) => {
		const s = net.createServer();
		s.listen(0, '127.0.0.1', () => { const p = s.address().port; s.close(() => resolve(p)); });
	});
}
async function fetchT(url, opts = {}) {
	const ac = new AbortController();
	const t = setTimeout(() => ac.abort(), 30000);
	try { return await fetch(url, { ...opts, signal: ac.signal, redirect: opts.redirect || 'follow' }); }
	finally { clearTimeout(t); }
}
async function waitProbe(url, pred, timeoutMs = 120000, logFn = () => '') {
	const deadline = Date.now() + timeoutMs;
	let last = '';
	while (Date.now() < deadline) {
		try {
			const r = await fetchT(url);
			const b = await r.text();
			if (pred(r, b)) return b;
			last = `HTTP ${r.status} ${b.slice(0, 200)}`;
		} catch (e) { last = e.message; }
		await new Promise((r) => setTimeout(r, 1000));
	}
	throw new Error(`Timed out waiting for ${url} (last: ${last})\n${logFn()}`);
}

async function measureHttpUrl(label, url, headers = {}) {
	for (let i = 0; i < warmup; i++) { const r = await fetchT(url, { headers }); await r.text(); }
	const times = [];
	for (let i = 0; i < runs; i++) {
		const t0 = performance.now();
		const r = await fetchT(url, { headers });
		await r.text();
		if (r.status !== 200) throw new Error(`${label} returned HTTP ${r.status}`);
		times.push(performance.now() - t0);
	}
	return {
		client_median_ms: +median(times).toFixed(2),
		client_mean_ms: +(times.reduce((a, b) => a + b, 0) / times.length).toFixed(2),
		client_p90_ms: +p90(times).toFixed(2),
		client_min_ms: +Math.min(...times).toFixed(2),
	};
}

async function runNativeMode() {
	const targets = [];
	if (args['stock-single-url']) targets.push({ label: 'stock single-site', url: String(args['stock-single-url']).replace(/\/$/, '') + '/' });
	if (args['stock-ms-url']) targets.push({ label: 'stock 1-site MS', url: String(args['stock-ms-url']).replace(/\/$/, '') + '/' });
	if (!args['sagnis-url']) throw new Error('--mode=native requires --sagnis-url and --stock-ms-url (and optional --stock-single-url).');
	targets.push({ label: 'Sagnis', url: String(args['sagnis-url']).replace(/\/$/, '') + '/' });
	const report = {};
	for (const t of targets) {
		report[t.label] = await measureHttpUrl(t.label, t.url);
	}
	console.log('Native HTTP benchmark (wall time over identical external servers; ensure SQL caches warmed equally):');
	console.table(report);
	const msKey = report['stock 1-site MS'];
	const sgKey = report.Sagnis;
	if (msKey) {
		const wallDelta = pct(sgKey.client_median_ms - msKey.client_median_ms, msKey.client_median_ms);
		console.log(`Sagnis vs stock 1-site MS client median wall delta: ${wallDelta}% (budget <=5%; run on an idle machine to avoid runner noise).`);
	}
}

async function runPlaygroundMode() {
	let zipPath = args.zip ? path.resolve(String(args.zip)) : path.join(REPO_ROOT, 'dist/sagnis-test.zip');
	if (args.build || !fs.existsSync(zipPath)) {
		console.log('Building Sagnis test ZIP (npm run build && npm run package:test)...');
		execFileSync('npm', ['run', 'build'], { cwd: REPO_ROOT, stdio: 'inherit' });
		execFileSync('npm', ['run', 'package:test'], { cwd: REPO_ROOT, stdio: 'inherit' });
		zipPath = path.join(REPO_ROOT, 'dist/sagnis-test.zip');
	}
	if (!fs.existsSync(zipPath)) throw new Error(`Sagnis ZIP not found: ${zipPath} (pass --zip=<path> or --build)`);

	const cacheDir = path.join(os.tmpdir(), 'sagnis-perf-wp-cache');
	fs.mkdirSync(cacheDir, { recursive: true });
	const wpZip = args['wp-zip'] ? path.resolve(String(args['wp-zip'])) : path.join(cacheDir, 'wordpress-7.2.zip');
	if (!fs.existsSync(wpZip)) {
		console.log('Downloading pristine WordPress 7.2 ZIP...');
		execFileSync('curl', ['-fsSL', '--retry', '3', '-o', wpZip, 'https://wordpress.org/wordpress-7.2.zip'], { stdio: 'inherit' });
	}

	const results = {};

	async function runArm(arm) {
		const runDir = fs.mkdtempSync(path.join(os.tmpdir(), `sagnis-bench-${arm}-`));
		const wpDir = path.join(runDir, 'site', 'wordpress');
		fs.mkdirSync(path.join(runDir, 'site'), { recursive: true });
		let child = null, base = '', logTail = '';
		let startServer = async () => {}, stopServer = async () => {};

		try {
			if (arm === 'sagnis') {
				execFileSync('unzip', ['-q', zipPath, '-d', path.join(runDir, 'site')]);
			} else {
				execFileSync('unzip', ['-q', wpZip, '-d', path.join(runDir, 'site')]);
			}

			fs.mkdirSync(path.join(wpDir, 'wp-content/mu-plugins'), { recursive: true });
			fs.writeFileSync(path.join(wpDir, 'wp-content/mu-plugins/00-bench.php'), `<?php
$GLOBALS['__b_t0'] = microtime( true );
register_shutdown_function( static function () {
	global $wpdb;
	$p = (string) parse_url( (string) ( $_SERVER['REQUEST_URI'] ?? '' ), PHP_URL_PATH );
	if ( ! in_array( $p, array( '/', '/wp-admin/index.php', '/wp-admin/edit.php' ), true ) ) { return; }
	$ms = ( microtime( true ) - ( $GLOBALS['__b_t0'] ?? microtime( true ) ) ) * 1000;
	$q  = isset( $wpdb ) ? (int) $wpdb->num_queries : 0;
	$dir = dirname( __DIR__, 2 );
	@file_put_contents( $dir . '/.bench-stats.jsonl', json_encode( array( 'path' => $p, 'ms' => round( $ms, 3 ), 'queries' => $q ) ) . "\\n", FILE_APPEND | LOCK_EX );
	if ( defined( 'SAVEQUERIES' ) && SAVEQUERIES && file_exists( $dir . '/.capture-queries' ) && is_array( $wpdb->queries ?? null ) ) {
		$rows = array();
		foreach ( $wpdb->queries as $qr ) { $rows[] = is_array( $qr ) ? (string) $qr[0] : (string) $qr; }
		@file_put_contents( $dir . '/.bench-queries.jsonl', json_encode( array( 'path' => $p, 'queries' => $rows ) ) . "\\n", FILE_APPEND | LOCK_EX );
	}
} );
`);

			startServer = async (port, extra = []) => {
				base = `http://127.0.0.1:${port}`;
				logTail = '';
				child = spawn('npx', ['--yes', '@wp-playground/cli@3.1.73', 'server',
					'--mount-dir-before-install', wpDir, '/wordpress', '--wp=7.2', '--php=8.3',
					`--port=${port}`, `--site-url=${base}`, '--workers=6',
					'--wordpress-install-mode=do-not-attempt-installing',
					'--define-bool', 'WP_DEBUG', 'true', '--define-bool', 'WP_DEBUG_LOG', 'true',
					'--define-bool', 'WP_DEBUG_DISPLAY', 'false',
					'--define-bool', 'DISABLE_WP_CRON', 'true',
					...extra,
				], { cwd: runDir, env: { ...process.env, NO_COLOR: '1' }, detached: true, stdio: ['ignore', 'pipe', 'pipe'] });
				child.stdout.on('data', (d) => { logTail = (logTail + d.toString()).slice(-4000); });
				child.stderr.on('data', (d) => { logTail = (logTail + d.toString()).slice(-4000); });
			};
			stopServer = async () => {
				if (!child) return;
				const c = child; child = null;
				try { process.kill(-c.pid, 'SIGTERM'); } catch {}
				await new Promise((resolve) => {
					const t = setTimeout(() => { try { process.kill(-c.pid, 'SIGKILL'); } catch {} resolve(); }, 10000);
					c.once('exit', () => { clearTimeout(t); resolve(); });
				});
			};
			process.on('SIGINT', () => { try { if (child) process.kill(-child.pid, 'SIGKILL'); } catch {} process.exit(130); });

			const statsCount = () => {
				const f = path.join(wpDir, '.bench-stats.jsonl');
				return fs.existsSync(f) ? fs.readFileSync(f, 'utf8').split('\n').filter(Boolean).length : 0;
			};
			const statsFrom = (offset) => {
				const f = path.join(wpDir, '.bench-stats.jsonl');
				if (!fs.existsSync(f)) return [];
				return fs.readFileSync(f, 'utf8').split('\n').filter(Boolean).slice(offset).map((l) => JSON.parse(l));
			};
			const loginCookie = async () => {
				const jar = new Map();
				const store = (res) => {
					for (const c of (res.headers.getSetCookie ? res.headers.getSetCookie() : [])) {
						const pair = c.split(';')[0];
						const eq = pair.indexOf('=');
						if (eq > 0) jar.set(pair.slice(0, eq), pair.slice(eq + 1));
					}
				};
				const hdrs = () => ({ cookie: [...jar.entries()].map(([k, v]) => `${k}=${v}`).join('; ') });
				let r = await fetchT(base + '/wp-login.php', { headers: hdrs() });
				await r.text(); store(r);
				r = await fetchT(base + '/wp-login.php', {
					method: 'POST', redirect: 'manual',
					headers: { ...hdrs(), 'content-type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({ log: 'admin', pwd: 'BenchPass-98765!', 'wp-submit': 'Log In', redirect_to: base + '/wp-admin/', testcookie: '1' }),
				});
				await r.text().catch(() => ''); store(r);
				if (![...jar.keys()].some((k) => k.startsWith('wordpress_logged_in'))) throw new Error('Admin login failed for benchmark');
				return hdrs;
			};

			const port = await freePort();
			await startServer(port);
			await waitProbe(base + '/wp-admin/install.php', (r, b) => r.status === 200 && (b.includes('weblog_title') || b.includes('Already Installed')), 120000, () => logTail);
			const inst = await fetchT(base + '/wp-admin/install.php?step=2', {
				method: 'POST',
				headers: { 'content-type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams({ weblog_title: 'Bench Site', user_name: 'admin', admin_password: 'BenchPass-98765!', admin_password2: 'BenchPass-98765!', admin_email: 'bench@example.com', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install' }),
			});
			const ib = await inst.text();
			if (!ib.includes('Success!') && !ib.includes('installed')) throw new Error(`Install failed for ${arm}: ${ib.slice(0, 300)}`);

			if (arm === 'ms') {
				fs.writeFileSync(path.join(wpDir, 'ms-step1.php'), `<?php
$c = file_get_contents( __DIR__ . '/wp-config.php' );
if ( strpos( $c, 'MULTISITE' ) === false ) {
	$defs = "\\n/* MS bench */\\ndefine('WP_ALLOW_MULTISITE', true);\\ndefine('MULTISITE', true);\\ndefine('SUBDOMAIN_INSTALL', false);\\ndefine('DOMAIN_CURRENT_SITE', '127.0.0.1:${port}');\\ndefine('PATH_CURRENT_SITE', '/');\\ndefine('SITE_ID_CURRENT_SITE', 1);\\ndefine('BLOG_ID_CURRENT_SITE', 1);\\n";
	$pos = strpos( $c, "require_once ABSPATH . 'wp-settings.php'" );
	if ( $pos === false ) { $pos = strpos( $c, 'require_once' ); }
	$c = substr_replace( $c, $defs . "\\n", $pos, 0 );
	file_put_contents( __DIR__ . '/wp-config.php', $c, LOCK_EX );
}
echo 'config-updated';
`);
				fs.writeFileSync(path.join(wpDir, 'ms-step2.php'), `<?php
$host = '127.0.0.1:${port}';
$GLOBALS['current_site'] = (object) array( 'id' => 1, 'site_id' => 1, 'domain' => $host, 'path' => '/', 'blog_id' => 1 );
$GLOBALS['current_blog'] = (object) array( 'ID' => 1, 'id' => 1, 'blog_id' => 1, 'site_id' => 1, 'domain' => $host, 'path' => '/', 'public' => 1 );
require_once __DIR__ . '/wp-load.php';
require_once ABSPATH . 'wp-admin/includes/schema.php';
require_once ABSPATH . 'wp-admin/includes/upgrade.php';
require_once ABSPATH . 'wp-admin/includes/network.php';
install_network();
$net = populate_network( 1, $host, get_option( 'admin_email' ), get_option( 'blogname' ), '/', false );
$suppress = $wpdb->suppress_errors( true );
$has = $wpdb->get_var( "SELECT blog_id FROM $wpdb->blogs WHERE blog_id = 1 LIMIT 1" );
$wpdb->suppress_errors( $suppress );
if ( ! $has ) { $wpdb->insert( $wpdb->blogs, array( 'blog_id' => 1, 'site_id' => 1, 'domain' => $host, 'path' => '/', 'public' => 1, 'registered' => current_time( 'mysql' ) ) ); }
update_site_option( 'main_site', 1 );
echo is_wp_error( $net ) ? 'populate-error:' . $net->get_error_message() : 'network-populated';
`);
				await fetchT(base + '/ms-step1.php');
				await stopServer();
				await new Promise((r) => setTimeout(r, 2500));
				await startServer(port);
				await waitProbe(base + '/ms-step1.php', (r) => r.status === 200, 120000, () => logTail);
				const s2 = await (await fetchT(base + '/ms-step2.php')).text();
				if (!s2.includes('network-populated')) throw new Error('Stock Multisite population failed: ' + s2.slice(0, 300));
				fs.rmSync(path.join(wpDir, 'ms-step1.php'), { force: true });
				fs.rmSync(path.join(wpDir, 'ms-step2.php'), { force: true });
			}

			await stopServer();
			await new Promise((r) => setTimeout(r, 2500));
			await startServer(port);
			await waitProbe(base + '/wp-login.php', (r) => r.status === 200, 120000, () => logTail);
			for (let i = 0; i < 8; i++) { await (await fetchT(base + '/')).text(); }

			const auth = await loginCookie();
			fs.writeFileSync(path.join(wpDir, 'mode-probe.php'), `<?php require_once __DIR__ . '/wp-load.php'; header('Content-Type: application/json'); echo json_encode(array('ms' => is_multisite(), 'prefix' => $wpdb->prefix, 'theme' => get_stylesheet()));`);
			const modeInfo = JSON.parse(await (await fetchT(base + '/mode-probe.php')).text());
			fs.rmSync(path.join(wpDir, 'mode-probe.php'), { force: true });
			if ((arm !== 'single') !== modeInfo.ms) throw new Error(`Unexpected is_multisite=${modeInfo.ms} for ${arm}`);

			const scenarios = {};
			const pages = [
				{ key: 'front', url: base + '/', headers: {} },
				{ key: 'admin_dashboard', url: base + '/wp-admin/index.php', headers: { ...auth() } },
				{ key: 'admin_posts', url: base + '/wp-admin/edit.php', headers: { ...auth() } },
			];
			for (const pg of pages) {
				const metric = await (async () => {
					for (let w = 0; w < warmup; w++) { await (await fetchT(pg.url, { headers: pg.headers })).text(); }
					const off = statsCount();
					const times = [];
					for (let i = 0; i < runs; i++) {
						const t0 = performance.now();
						const r = await fetchT(pg.url, { headers: pg.headers });
						await r.text();
						if (r.status !== 200) throw new Error(`${arm} ${pg.key} HTTP ${r.status}`);
						times.push(performance.now() - t0);
					}
					const rows = statsFrom(off).filter((x) => x.path === new URL(pg.url).pathname);
					return {
						client_median_ms: +median(times).toFixed(2),
						client_p90_ms: +p90(times).toFixed(2),
						php_median_ms: rows.length ? +median(rows.map((x) => x.ms)).toFixed(2) : null,
						queries_median: rows.length ? +median(rows.map((x) => x.queries)).toFixed(1) : null,
					};
				})();
				scenarios[pg.key] = metric;
			}

			await stopServer();
			await new Promise((r) => setTimeout(r, 2500));
			fs.writeFileSync(path.join(wpDir, '.capture-queries'), '1');
			await startServer(port, ['--define-bool', 'SAVEQUERIES', 'true']);
			await waitProbe(base + '/wp-login.php', (r) => r.status === 200, 120000, () => logTail);
			for (let i = 0; i < 5; i++) { await (await fetchT(base + '/')).text(); }
			await new Promise((r) => setTimeout(r, 500));
			fs.rmSync(path.join(wpDir, '.capture-queries'), { force: true });
			let queriesSample = [];
			const qFile = path.join(wpDir, '.bench-queries.jsonl');
			if (fs.existsSync(qFile)) {
				const ql = fs.readFileSync(qFile, 'utf8').trim().split('\n').filter(Boolean).map((l) => JSON.parse(l)).filter((x) => x.path === '/');
				if (ql.length) queriesSample = ql[ql.length - 1].queries;
			}
			await stopServer();

			return { mode: modeInfo, scenarios, front_queries_sample: queriesSample };
		} finally {
			await stopServer();
			try { fs.rmSync(runDir, { recursive: true, force: true }); } catch {}
		}
	}

	try {
		for (const arm of ['single', 'ms', 'sagnis']) {
			console.log(`\n=== Benchmarking arm: ${arm} ===`);
			results[arm] = await runArm(arm);
		}
	} finally {
		// Safety: ensure no lingering benchmark Playground processes from this script.
	}

	const summary = [];
	for (const key of ['front', 'admin_dashboard', 'admin_posts']) {
		const a = results.single.scenarios[key], b = results.ms.scenarios[key], c = results.sagnis.scenarios[key];
		summary.push({
			scenario: key,
			'single (q / php ms / http ms)': `${a.queries_median} / ${a.php_median_ms} / ${a.client_median_ms}`,
			'stock MS (q / php ms / http ms)': `${b.queries_median} / ${b.php_median_ms} / ${b.client_median_ms}`,
			'Sagnis (q / php ms / http ms)': `${c.queries_median} / ${c.php_median_ms} / ${c.client_median_ms}`,
			'Sagnis vs stock MS wall %': pct(c.client_median_ms - b.client_median_ms, b.client_median_ms),
			'Sagnis vs stock MS extra q': c.queries_median - b.queries_median,
		});
	}
	console.log('\nBenchmark summary (one server at a time; identical stack per run):');
	console.table(summary);

	const fMs = results.ms.scenarios.front, fSg = results.sagnis.scenarios.front;
	const wallOverheadPct = pct(fSg.client_median_ms - fMs.client_median_ms, fMs.client_median_ms);
	const extraQ = fSg.queries_median - fMs.queries_median;
	const phpDeltaPct = pct(fSg.php_median_ms - fMs.php_median_ms, fMs.php_median_ms);
	console.log(`\nFront-end budget check (#331, vs stock 1-site Multisite): client wall median delta = ${wallOverheadPct}% (<=5%), PHP median delta = ${phpDeltaPct}%, extra front queries = ${extraQ} (<=2).`);
	const pass = wallOverheadPct <= 5 && extraQ <= 2;
	if (pass) {
		console.log('Budget check PASSED.');
	} else {
		console.log('Budget check NOT met on this run (wall time can vary with host load — re-run on an idle machine; deterministic SQL/module assertions run in test:sagnis).');
		process.exitCode = 2;
	}
}

if (mode === 'native') {
	await runNativeMode();
} else {
	await runPlaygroundMode();
}
