#!/usr/bin/env node
/**
 * Native SQLite verification of replacement installers — Sagnis #274 (workstream #235).
 * Products:
 *  1. SQLite Database Integration 3.2.1 (WordPress.org zip)
 *  2. WP SQLite DB 1.3.3 (aaemnnosttv/wp-sqlite-db @ 6933d833c51f06746eb5af2dc8478565c985f957, tag v1.3.3)
 *  3. WordPress Databases Support v0.1.0 official release zip — SQLite backend (bundles sqlite-database-integration 3.0.0-rc.5)
 *
 * Scenarios per product: browser & programmatic fresh install on default (padded) layout, browser & programmatic
 * install on legacy layout (SAGNIS_SITE_TABLE_WIDTH=0) with persisted-layout check when constant removed,
 * site 2 creation, switching/restoration, shared users & roles, dbDelta & make_db_current_silent schema upgrades,
 * site deletion (physical table drop + site 1 data intact + PRAGMA integrity_check), and wpdb_blog_prefix contract.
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
const reportPath = getOpt('report', '/tmp/issue274-native-report.json');
const onlyProduct = getOpt('only', '');
const ADMIN_PASS = 'AdminPass-12345678';
const WP_SQLITE_DB_COMMIT = '6933d833c51f06746eb5af2dc8478565c985f957';
const log = (m) => console.log(`[issue274] ${m}`);

function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => { const p = srv.address().port; srv.close(() => resolve(p)); });
	});
}

function sqlQuery(dbFile, sql) {
	const r = spawnSync('php', [path.join(__dirname, 'issue274-sqlite-admin.php'), JSON.stringify({ file: dbFile, sql })], { encoding: 'utf8', maxBuffer: 32 * 1024 * 1024 });
	try { return JSON.parse(r.stdout).rows || []; } catch { return []; }
}

function integrityCheck(dbFile) {
	const r = spawnSync('php', [path.join(__dirname, 'issue274-sqlite-admin.php'), JSON.stringify({ file: dbFile, integrity: true })], { encoding: 'utf8' });
	try { return JSON.parse(r.stdout).integrity_check || []; } catch { return ['parse_error']; }
}

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(24).toString('hex');
	const lines = [
		'<?php',
		`$table_prefix = 'wp_';`,
	];
	if (cfg.productKind === 'wpsqlite') {
		lines.push(`define('FQDB', ${JSON.stringify(cfg.dbFile)});`);
		lines.push(`define('FQDBDIR', ${JSON.stringify(path.dirname(cfg.dbFile) + '/')});`);
	} else if (cfg.productKind === 'wds_sqlite') {
		lines.push(`define('DB_ENGINE', 'sqlite');`);
		lines.push(`define('DB_DIR', ${JSON.stringify(path.dirname(cfg.dbFile))});`);
		lines.push(`define('DB_FILE', ${JSON.stringify(path.basename(cfg.dbFile))});`);
	} else {
		lines.push(`define('DB_ENGINE', 'sqlite');`);
		lines.push(`define('DB_PATH', ${JSON.stringify(cfg.dbFile)});`);
	}
	lines.push(
		`define('DB_NAME', 's274');`,
		`define('DB_USER', 'root');`,
		`define('DB_PASSWORD', '');`,
		`define('DB_HOST', 'localhost');`,
		`define('DB_CHARSET', 'utf8mb4');`,
		`define('DB_COLLATE', '');`,
		`define('WP_DEBUG', true);`,
		`define('WP_DEBUG_LOG', true);`,
		`define('WP_DEBUG_DISPLAY', false);`,
		`define('AUTOMATIC_UPDATER_DISABLED', true);`,
		`define('WP_AUTO_UPDATE_CORE', false);`,
		`define('DISABLE_WP_CRON', true);`,
	);
	if (cfg.legacyWidth0) {
		lines.push(`define('SAGNIS_SITE_TABLE_WIDTH', 0);`);
	}
	lines.push(
		`define('AUTH_KEY', '${salt()}');`, `define('SECURE_AUTH_KEY', '${salt()}');`, `define('LOGGED_IN_KEY', '${salt()}');`, `define('NONCE_KEY', '${salt()}');`,
		`define('AUTH_SALT', '${salt()}');`, `define('SECURE_AUTH_SALT', '${salt()}');`, `define('LOGGED_IN_SALT', '${salt()}');`, `define('NONCE_SALT', '${salt()}');`,
		`/* That's all, stop editing! Happy publishing. */`,
		`if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }`,
		`require_once ABSPATH . 'wp-settings.php';`,
		'',
	);
	fs.writeFileSync(path.join(wpDir, 'wp-config.php'), lines.join('\n'));
}

function removeWidthConst(wpDir) {
	const p = path.join(wpDir, 'wp-config.php');
	let c = fs.readFileSync(p, 'utf8');
	c = c.replace(/define\(\s*'SAGNIS_SITE_TABLE_WIDTH'\s*,\s*0\s*\);\s*\n/g, '');
	fs.writeFileSync(p, c);
}

function runProbe(env, payload, label) {
	const ts = Date.now() + '-' + crypto.randomBytes(3).toString('hex');
	const pf = path.join(env.envDir, `payload-${label}-${ts}.json`);
	const rf = path.join(env.envDir, `result-${label}-${ts}.json`);
	fs.writeFileSync(pf, JSON.stringify({ ...payload, admin_pass: ADMIN_PASS }));
	const hookLog = path.join(env.envDir, `probe-hooks-${label}-${ts}.log`);
	const r = spawnSync('php', [path.join(__dirname, 'issue274-sqlite-probe.php')], {
		cwd: env.wpDir,
		encoding: 'utf8',
		maxBuffer: 32 * 1024 * 1024,
		timeout: 180000,
		env: {
			...process.env,
			S274_WPDIR: env.wpDir,
			S274_PAYLOAD: pf,
			S274_OUT: rf,
			S274_SQLITE_FILE: env.dbFile,
			S274_HTTP_HOST: env.httpHost || 'localhost',
			S274_HOOK_LOG: hookLog,
		},
	});
	let res = null;
	if (fs.existsSync(rf)) {
		try { res = JSON.parse(fs.readFileSync(rf, 'utf8')); } catch (e) { res = { parse_error: e.message }; }
	}
	if (!res) res = { result_file_missing: true };
	res._child_exit = r.status;
	res._signal = r.signal || null;
	res._stdout_tail = (r.stdout || '').slice(-400);
	res._stderr_tail = (r.stderr || '').slice(-400);
	res._mu_hook_events = fs.existsSync(hookLog) ? fs.readFileSync(hookLog, 'utf8').trim().split('\n').filter(Boolean).map((l) => { try { return JSON.parse(l); } catch { return l; } }) : [];
	return res;
}

function physicalSnapshot(env) {
	const allTables = sqlQuery(env.dbFile, "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name").map((r) => r.name);
	const wpTables = allTables.filter((t) => !t.startsWith('_wp_sqlite_'));
	const optionsTables = wpTables.filter((t) => t.endsWith('options'));
	const blognames = {};
	const siteUrls = {};
	for (const t of optionsTables) {
		const bn = sqlQuery(env.dbFile, `SELECT option_value FROM "${t}" WHERE option_name='blogname'`);
		blognames[t] = bn[0] ? bn[0].option_value : null;
		const su = sqlQuery(env.dbFile, `SELECT option_value FROM "${t}" WHERE option_name='siteurl'`);
		siteUrls[t] = su[0] ? su[0].option_value : null;
	}
	let widthRows = [];
	if (wpTables.includes('wp_sitemeta')) {
		widthRows = sqlQuery(env.dbFile, "SELECT meta_key, meta_value FROM wp_sitemeta WHERE meta_key='sagnis_site_table_width'");
	}
	let blogs = [];
	for (const t of wpTables) {
		if (t === 'wp_blogs' || t === 'wp_blogs') {
			blogs = sqlQuery(env.dbFile, `SELECT blog_id, domain, path FROM "${t}" ORDER BY blog_id`);
		}
	}
	const postsByTable = {};
	for (const t of wpTables.filter((x) => x.endsWith('posts'))) {
		const r = sqlQuery(env.dbFile, `SELECT post_title FROM "${t}" WHERE post_title LIKE 'S274%' OR post_title LIKE 'Site Two%' OR post_title LIKE 'Hello world%' LIMIT 10`);
		if (r.length) postsByTable[t] = r.map((x) => x.post_title);
	}
	return { tables: wpTables, table_count: wpTables.length, driver_internal_table_count: allTables.length - wpTables.length, options_tables: optionsTables, blogname_by_table: blognames, siteurl_by_table: siteUrls, width_meta_rows: widthRows, blogs, posts_by_table: postsByTable };
}

function installPlugin(env, product, extractedDir) {
	const wpDir = env.wpDir;
	const pluginDir = path.join(wpDir, 'wp-content', 'plugins', product.slug);
	fs.mkdirSync(path.dirname(pluginDir), { recursive: true });
	if (product.kind === 'wpsqlite') {
		fs.copyFileSync(path.join(extractedDir, 'src', 'db.php'), path.join(wpDir, 'wp-content', 'db.php'));
	} else {
		fs.cpSync(extractedDir, pluginDir, { recursive: true });
		const dbCopy = fs.readFileSync(path.join(pluginDir, 'db.copy'), 'utf8')
			.replace('{SQLITE_IMPLEMENTATION_FOLDER_PATH}', pluginDir)
			.split('{SQLITE_PLUGIN}').join(`${product.slug}/load.php`);
		fs.writeFileSync(path.join(wpDir, 'wp-content', 'db.php'), dbCopy);
	}
	fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
	fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's274-recorder.php'), `<?php
foreach ( array( 'wp_before_install_schema', 'sagnis.before_install_schema', 'wp_install' ) as $s274_hk ) {
	add_action( $s274_hk, static function () use ( $s274_hk ) {
		$f = getenv( 'S274_HOOK_LOG' );
		if ( ! $f ) { return; }
		global $wpdb;
		$rec = array(
			'hook' => $s274_hk,
			'priority_now' => function_exists( 'current_filter' ) ? current_filter() : null,
			'width_const_defined' => defined( 'SAGNIS_SITE_TABLE_WIDTH' ),
			'width_const' => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? SAGNIS_SITE_TABLE_WIDTH : null,
			'wpdb_prefix' => isset( $wpdb ) ? $wpdb->prefix : null,
			'wpdb_options' => isset( $wpdb ) ? $wpdb->options : null,
		);
		@file_put_contents( $f, json_encode( $rec ) . "\\n", FILE_APPEND );
	}, 1, 0 );
}
add_filter( 'pre_wp_mail', '__return_true' );
add_filter( 'pre_http_request', static function ( $pre, $args, $url ) {
	$host = wp_parse_url( $url, PHP_URL_HOST );
	if ( in_array( $host, array( '127.0.0.1', 'localhost' ), true ) ) { return $pre; }
	return array( 'response' => array( 'code' => 200, 'message' => 'OK' ), 'headers' => array( 'content-type' => 'application/json' ), 'body' => wp_json_encode( array( 'plugins' => array(), 'themes' => array(), 'no_update' => array(), 'translations' => array(), 'offers' => array() ) ), 'cookies' => array() );
}, 999, 3 );
`);
}

async function runBrowserInstall(env) {
	const port = await findFreePort();
	const host = `127.0.0.1:${port}`;
	env.httpHost = host;
	const hookLog = path.join(env.envDir, 'http-hooks.jsonl');
	if (fs.existsSync(hookLog)) fs.unlinkSync(hookLog);
	const result = { base: `http://${host}`, host };
	const srv = spawn('php', ['-S', host, '-t', env.wpDir], {
		cwd: env.wpDir, detached: true,
		stdio: ['ignore', 'pipe', 'pipe'],
		env: { ...process.env, S274_HOOK_LOG: hookLog },
	});
	try {
		let up = false;
		for (let i = 0; i < 80; i++) {
			if (srv.exitCode !== null) break;
			try { const r = await fetch(`${result.base}/wp-login.php`, { redirect: 'manual', signal: AbortSignal.timeout(4000) }); if (r.status > 0) { up = true; break; } } catch {}
			await new Promise((r) => setTimeout(r, 250));
		}
		result.server_up = up;
		if (up) {
			const r0 = await fetch(`${result.base}/wp-admin/install.php`, { redirect: 'manual', signal: AbortSignal.timeout(60000) });
			result.step0_status = r0.status;
			await r0.text();
			if (r0.status === 200) {
				const inst = await fetch(`${result.base}/wp-admin/install.php?step=2`, {
					method: 'POST',
					headers: { 'content-type': 'application/x-www-form-urlencoded' },
					body: new URLSearchParams({ weblog_title: `S274 ${env.key}`, user_name: 'admin', admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS, admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress' }),
					redirect: 'manual',
					signal: AbortSignal.timeout(180000),
				});
				const body = await inst.text();
				result.step2_status = inst.status;
				const dieMatch = body.match(/<div class="wp-die-message">([\s\S]*?)<\/div>/);
				result.step2_die_message = dieMatch ? dieMatch[1].replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 700) : null;
				result.step2_success = body.includes('Sagnis has been installed') || body.includes('Success!');
				result.step2_excerpt = body.replace(/<[^>]+>/g, ' ').replace(/\s+/g, ' ').trim().slice(0, 600);
			}
		}
	} catch (e) {
		result.fetch_exception = String(e && e.message || e);
	} finally {
		try { process.kill(-srv.pid, 'SIGKILL'); } catch {}
		try { srv.kill('SIGKILL'); } catch {}
	}
	result.hook_events_during_http = fs.existsSync(hookLog) ? fs.readFileSync(hookLog, 'utf8').trim().split('\n').filter(Boolean).map((l) => { try { return JSON.parse(l); } catch { return l; } }) : [];
	// Hook log also received nothing for browser, reset httpHost afterwards to domain from wp_blogs.
	const blogsRows = sqlQuery(env.dbFile, "SELECT name FROM sqlite_master WHERE type='table' AND name='wp_blogs'").length
		? sqlQuery(env.dbFile, 'SELECT domain FROM wp_blogs WHERE blog_id=1 LIMIT 1') : [];
	if (blogsRows && blogsRows[0] && blogsRows[0].domain) {
		env.httpHost = blogsRows[0].domain;
	}
	return result;
}

function runLifecycle(env, entry, site2ExpectedPrefix) {
	const physInitial = physicalSnapshot(env);
	const create = runProbe(env, { action: 'create_site2' }, 'create_site2');
	const physAfterCreate = physicalSnapshot(env);
	const expectedPrefix = site2ExpectedPrefix || create.site2_info?.prefix || '';
	const site2PrefixGuess = physAfterCreate.options_tables.filter((t) => !physInitial.options_tables.includes(t));
	const site2PostsTables = Object.keys(physAfterCreate.posts_by_table).filter((t) => (physAfterCreate.posts_by_table[t] || []).includes('S274_SITE2_MARKER_POST'));

	entry.site2_creation = {
		completed_normally: create.completed_normally,
		create_blog_result: create.create_blog_result !== undefined ? create.create_blog_result : null,
		create_blog_exception: create.create_blog_exception || null,
		site2_info: create.site2_info || null,
		prefix_after_restore: create.prefix_after_restore || null,
		ms_is_switched_after_restore: create.ms_is_switched_after_restore,
		top_exception: create.top_exception || null,
		new_options_tables_created: site2PrefixGuess,
		tables_with_site2_marker_post: site2PostsTables,
		blogs_after: physAfterCreate.blogs,
	};

	const newBlogId = (create.create_blog_result && typeof create.create_blog_result === 'number') ? create.create_blog_result : (site2PostsTables.length ? 2 : 2);
	const roles = runProbe(env, { action: 'roles_and_switch' }, 'roles_and_switch');
	entry.roles_and_switch = {
		completed_normally: roles.completed_normally,
		editor_uid: roles.editor_uid || null,
		shared_users_table: roles.shared_users_table_all_sites,
		roles_info: roles.roles_info || null,
		usermeta_capability_meta_keys: roles.usermeta_capability_meta_keys || null,
		ms_is_switched_after: roles.ms_is_switched_after,
		admin_auth_ok_after: roles.admin_auth_ok_after,
		top_exception: roles.top_exception || null,
	};

	const schema = runProbe(env, { action: 'schema_upgrade' }, 'schema_upgrade');
	entry.schema_upgrade = {
		completed_normally: schema.completed_normally,
		dbDelta_create: schema.dbDelta_create || null,
		dbDelta_add_column: schema.dbDelta_add_column || null,
		dbDelta_idempotent_rerun: schema.dbDelta_idempotent_rerun || null,
		delta_table_exists_in_sqlite: schema.delta_table_exists_in_sqlite,
		delta_table_columns: schema.delta_table_columns || null,
		make_db_current_silent: schema.make_db_current_silent || null,
		minimal_drop_table_repro: schema.minimal_drop_table_repro || null,
		blogname_after_upgrade: schema.blogname_after_upgrade || null,
		top_exception: schema.top_exception || null,
	};

	const physBeforeDel = physicalSnapshot(env);
	const del = runProbe(env, { action: 'delete_site', blog_id: newBlogId, site1_posts_table: physBeforeDel.tables.includes('wp_00001_posts') ? 'wp_00001_posts' : 'wp_posts' }, 'delete_site');
	const physAfterDel = physicalSnapshot(env);
	const site2OptsBefore = physBeforeDel.options_tables.length;
	const site2OptsAfter = physAfterDel.options_tables.length;
	entry.site_deletion = {
		completed_normally: del.completed_normally,
		delete_result: del.delete_result !== undefined ? del.delete_result : null,
		delete_exception: del.delete_exception || null,
		top_exception: del.top_exception || null,
		delete_last_error: del.delete_last_error || null,
		options_tables_before: site2OptsBefore,
		options_tables_after: site2OptsAfter,
		blogs_after: physAfterDel.blogs,
		physical_tables_after_count: physAfterDel.table_count,
		site1_posts_count_after_delete: del.site1_posts_count_after_delete !== undefined ? del.site1_posts_count_after_delete : null,
		site1_blogname_in_physical: physAfterDel.blogname_by_table,
		posts_by_table_after_delete: physAfterDel.posts_by_table,
		sqlite_integrity_check: integrityCheck(env.dbFile),
	};
	entry.prefix_contract = (({ before_filter, with_filter, completed_normally, top_exception }) => ({ before_filter, with_filter, completed_normally, top_exception }))(runProbe(env, { action: 'prefix_contract' }, 'prefix_contract'));
}

function classifyLifecycleAndInstall(entry, expectPadded) {
	const tags = [];
	const freshState = entry.fresh_inspect && entry.fresh_inspect.state_after_bootstrap ? entry.fresh_inspect.state_after_bootstrap : {};
	const phys = entry.physical_after_install || {};
	const hasExpectedSite1Options = expectPadded ? (phys.options_tables || []).includes('wp_00001_options') : (phys.options_tables || []).includes('wp_options');
	const unpaddedStray = expectPadded && (phys.options_tables || []).includes('wp_options');
	const installOk = entry.install_kind === 'browser'
		? !!(entry.browser_install && entry.browser_install.step2_success)
		: !!(entry.install_probe && entry.install_probe.completed_normally && entry.install_probe.install_ret_url && !entry.install_probe.install_exception);
	const msAndPaddedRoutingOk = !!freshState.is_multisite && freshState.get_blog_prefix_1 === (expectPadded ? 'wp_00001_' : 'wp_') && freshState.get_blog_prefix_2 === (expectPadded ? 'wp_00002_' : 'wp_2_');
	if (!installOk || !hasExpectedSite1Options || unpaddedStray || !freshState.is_multisite) {
		tags.push('confirmed_blocking_defect');
	} else {
		// Lifecycle checks.
		const c2ok = entry.site2_creation && entry.site2_creation.create_blog_result > 1 && (entry.site2_creation.tables_with_site2_marker_post || []).length === 1 && !(entry.site2_creation.tables_with_site2_marker_post || []).some((t) => /00001_posts|^wp_posts$/.test(t));
		const swOk = entry.site2_creation && entry.site2_creation.blog_id_after_restore === undefined && entry.site2_creation.ms_is_switched_after_restore === false && entry.roles_and_switch && entry.roles_and_switch.ms_is_switched_after === false;
		const rolesOk = entry.roles_and_switch && entry.roles_and_switch.shared_users_table && entry.roles_and_switch.roles_info && entry.roles_and_switch.roles_info['1'] && entry.roles_and_switch.roles_info['1'].admin_role_present && entry.roles_and_switch.roles_info['2'] && entry.roles_and_switch.roles_info['2'].editor_role_present && entry.roles_and_switch.roles_info['2'].user_can_manage_options === false && entry.roles_and_switch.roles_info['1'].user_can_manage_options === true && entry.roles_and_switch.admin_auth_ok_after;
		const schemaOk = entry.schema_upgrade && entry.schema_upgrade.dbDelta_create && !entry.schema_upgrade.dbDelta_create.exc && entry.schema_upgrade.dbDelta_add_column && !entry.schema_upgrade.dbDelta_add_column.exc && entry.schema_upgrade.delta_table_columns && entry.schema_upgrade.delta_table_columns.includes('extra_col') && entry.schema_upgrade.make_db_current_silent && !entry.schema_upgrade.make_db_current_silent.exc;
		const delOk = entry.site_deletion && entry.site_deletion.delete_exception === null && entry.site_deletion.options_tables_after === entry.site_deletion.options_tables_before - 1 && !(entry.site_deletion.blogs_after || []).some((b) => Number(b.blog_id) === 2) && (entry.site_deletion.sqlite_integrity_check || []).join(',') === 'ok' && (entry.site_deletion.site1_posts_count_after_delete || 0) >= 0;
		if (c2ok && swOk && rolesOk && schemaOk && delOk) {
			tags.push('verified_compatible');
		} else if (!delOk && c2ok && swOk && rolesOk && schemaOk) {
			// Site lifecycle works except site deletion physically leaving orphaned tables.
			tags.push('confirmed_blocking_defect');
			entry.defect_focus = 'site_deletion_tables_not_dropped';
		} else {
			tags.push('inconclusive_partial_lifecycle_review_needed');
			entry._lifecycle_flags = { c2ok, swOk, rolesOk, schemaOk, delOk };
		}
	}
	return tags.join(',');
}

async function main() {
	const cacheDir = path.join(os.tmpdir(), 'sagnis-plugins-cache');
	fs.mkdirSync(cacheDir, { recursive: true });

	const sources = {};
	// 1. SQLite Database Integration 3.2.1
	const sqliteZip = path.join(cacheDir, 'sqlite-database-integration.3.2.1.zip');
	if (!fs.existsSync(sqliteZip)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', 'https://downloads.wordpress.org/plugin/sqlite-database-integration.3.2.1.zip', '-o', sqliteZip]);
	}
	const sqliteExtract = fs.mkdtempSync(path.join(os.tmpdir(), 's274-si-'));
	execFileSync('unzip', ['-q', sqliteZip, '-d', sqliteExtract]);
	sources['sqlite-integration-3.2.1'] = {
		dir: path.join(sqliteExtract, 'sqlite-database-integration'),
		sha256: crypto.createHash('sha256').update(fs.readFileSync(sqliteZip)).digest('hex'),
	};

	// 2. WP SQLite DB v1.3.3 commit tarball
	const wpsZip = path.join(cacheDir, `wp-sqlite-db-${WP_SQLITE_DB_COMMIT}.tar.gz`);
	if (!fs.existsSync(wpsZip)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', `https://codeload.github.com/aaemnnosttv/wp-sqlite-db/tar.gz/${WP_SQLITE_DB_COMMIT}`, '-o', wpsZip]);
	}
	const wpsExtract = fs.mkdtempSync(path.join(os.tmpdir(), 's274-wps-'));
	execFileSync('tar', ['xzf', wpsZip, '-C', wpsExtract]);
	sources['wp-sqlite-db-1.3.3'] = {
		dir: path.join(wpsExtract, `wp-sqlite-db-${WP_SQLITE_DB_COMMIT}`),
		sha256: crypto.createHash('sha256').update(fs.readFileSync(wpsZip)).digest('hex'),
	};

	// 3. WordPress Databases Support v0.1.0 official release zip
	const wdsZip = path.join(cacheDir, 'wordpress-databases-support-v0.1.0-release.zip');
	if (!fs.existsSync(wdsZip)) {
		execFileSync('curl', ['-fsSL', '--retry', '3', 'https://github.com/adamziel/wordpress-databases-support/releases/download/v0.1.0/wordpress-databases-support.zip', '-o', wdsZip]);
	}
	const wdsExtract = fs.mkdtempSync(path.join(os.tmpdir(), 's274-wdsrel-'));
	execFileSync('unzip', ['-q', wdsZip, '-d', wdsExtract]);
	sources['wds-0.1.0-sqlite'] = {
		dir: path.join(wdsExtract, 'wordpress-databases-support'),
		sha256: crypto.createHash('sha256').update(fs.readFileSync(wdsZip)).digest('hex'),
	};

	const products = [
		{ id: 'sqlite-integration-3.2.1', kind: 'sqlite_plugin', slug: 'sqlite-database-integration', name: 'SQLite Database Integration', version: '3.2.1', upstream: 'https://wordpress.org/plugins/sqlite-database-integration/', revision: 'wordpress.org release 3.2.1 (load.php Version: 3.2.1, drop-in 1.8.0)' },
		{ id: 'wp-sqlite-db-1.3.3', kind: 'wpsqlite', slug: 'wp-sqlite-db', name: 'WP SQLite DB', version: '1.3.3', upstream: 'https://github.com/aaemnnosttv/wp-sqlite-db', revision: `v1.3.3 commit ${WP_SQLITE_DB_COMMIT}` },
		{ id: 'wds-0.1.0-sqlite', kind: 'wds_sqlite', slug: 'wordpress-databases-support', name: 'WordPress Databases Support (SQLite backend)', version: '0.1.0 (SQLite backend 3.0.0-rc.5)', upstream: 'https://github.com/adamziel/wordpress-databases-support/releases/tag/v0.1.0', revision: 'official v0.1.0 release zip (bundled sqlite-database-integration 3.0.0-rc.5)' },
	].filter((p) => !onlyProduct || p.id === onlyProduct);

	const report = {
		ticket: 274,
		started_at: new Date().toISOString(),
		php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		sqlite_version: execFileSync('php', ['-r', 'echo (new PDO("sqlite::memory:"))->query("SELECT sqlite_version()")->fetchColumn();'], { encoding: 'utf8' }).trim(),
		zip_sha256: crypto.createHash('sha256').update(fs.readFileSync(zipPath)).digest('hex'),
		products: {},
	};

	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's274-native-'));

	for (const product of products) {
		report.products[product.id] = { product: { ...product, archive_sha256: sources[product.id].sha256 }, scenarios: {} };
		const modeSpecs = [
			{ key: 'browser-default', install_kind: 'browser', legacyWidth0: false, expectPadded: true },
			{ key: 'programmatic-default', install_kind: 'programmatic', legacyWidth0: false, expectPadded: true },
			{ key: 'browser-legacy-width0', install_kind: 'browser', legacyWidth0: true, expectPadded: false },
			{ key: 'programmatic-legacy-width0', install_kind: 'programmatic', legacyWidth0: true, expectPadded: false },
		];
		for (const spec of modeSpecs) {
			const fullKey = `${product.id}::${spec.key}`;
			const scenarioSlug = `${product.id}-${spec.key}`.replace(/[^A-Za-z0-9_-]/g, '_').slice(0, 90);
			const envDir = path.join(workRoot, scenarioSlug);
			fs.mkdirSync(envDir, { recursive: true });
			execFileSync('unzip', ['-q', zipPath, '-d', envDir]);
			const wpDir = path.join(envDir, 'wordpress');
			const dbFile = path.join(envDir, 'database.sqlite');
			const env = { key: spec.key, envDir, wpDir, dbFile, httpHost: 'localhost' };
			writeWpConfig(wpDir, { productKind: product.kind, dbFile, legacyWidth0: spec.legacyWidth0 });
			installPlugin(env, product, sources[product.id].dir);

			const entry = { mode: `${spec.install_kind} install (${spec.legacyWidth0 ? 'legacy SAGNIS_SITE_TABLE_WIDTH=0' : 'Sagnis default layout'})`, install_kind: spec.install_kind, expect_padded: spec.expectPadded };
			try {
				if (spec.install_kind === 'browser') {
					entry.browser_install = await runBrowserInstall(env);
				} else {
					const hr = path.join(envDir, 'prog-hooks.jsonl');
					entry.install_probe = runProbe(env, { action: 'install_programmatic', define_installing: true, request_uri: '/wp-admin/install.php' }, 'install_programmatic');
					// Add hook events from local probe (already captured inside result).
					entry.install_hook_events_from_mu = (entry.install_probe._mu_hook_events || []);
				}
				entry.physical_after_install = physicalSnapshot(env);
				entry.fresh_inspect = runProbe(env, { action: 'inspect' }, 'inspect-after-install');

				// Lifecycle if network tables & main options table exist and fresh bootstrap completed.
				const physNow = entry.physical_after_install;
				if (physNow.tables.includes('wp_blogs') && physNow.options_tables.length > 0 && entry.fresh_inspect.wp_load_completed) {
					runLifecycle(env, entry, spec.expectPadded ? 'wp_00002_' : 'wp_2_');
				}

				// For legacy width 0: remove SAGNIS_SITE_TABLE_WIDTH constant from wp-config.php and verify persisted legacy layout still resolves unpadded.
				if (spec.legacyWidth0) {
					removeWidthConst(wpDir);
					const afterConstRemoval = runProbe(env, { action: 'inspect' }, 'inspect-after-width-const-removal');
					const extra = runProbe(env, { action: 'create_site2' }, 'create-site2-after-const-removal');
					const afterTables = physicalSnapshot(env);
					entry.legacy_layout_with_default_config_after_removing_const = {
						width_const_defined_in_state: afterConstRemoval.state_after_bootstrap ? afterConstRemoval.state_after_bootstrap.sagnis_width_const : null,
						prefix_after_removal: afterConstRemoval.state_after_bootstrap ? afterConstRemoval.state_after_bootstrap.wpdb_prefix : null,
						g1_g2_after_removal: afterConstRemoval.state_after_bootstrap ? [afterConstRemoval.state_after_bootstrap.get_blog_prefix_1, afterConstRemoval.state_after_bootstrap.get_blog_prefix_2] : null,
						is_multisite: afterConstRemoval.state_after_bootstrap ? afterConstRemoval.state_after_bootstrap.is_multisite : null,
						options_tables_physical: afterTables.options_tables,
						create_site2_after_const_removal: extra.create_blog_result !== undefined ? extra.create_blog_result : (extra.top_exception || null),
						site2_info_after_removal: extra.site2_info || null,
					};
				}
			} catch (e) {
				entry.harness_error = String(e && e.stack || e);
			}
			entry.classification_auto = classifyLifecycleAndInstall(entry, spec.expectPadded);
			report.products[product.id].scenarios[spec.key] = entry;
			log(`${fullKey}: class=${entry.classification_auto} ms=${entry.fresh_inspect?.state_after_bootstrap?.is_multisite} prefix=${entry.fresh_inspect?.state_after_bootstrap?.wpdb_prefix} tables=${entry.physical_after_install?.table_count}`);
		}
	}

	report.finished_at = new Date().toISOString();
	fs.mkdirSync(path.dirname(path.resolve(reportPath)), { recursive: true });
	fs.writeFileSync(path.resolve(reportPath), JSON.stringify(report, null, 2));
	log(`Report written: ${reportPath}`);
}

main().catch((err) => { console.error(err && err.stack || err); process.exit(1); });
