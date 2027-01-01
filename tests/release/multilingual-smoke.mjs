#!/usr/bin/env node
/**
 * Packaged end-to-end Playwright + HTTP verification for Sagnis Alpha 11 native multilingual (#339).
 *
 * Usage:
 *   node tests/release/multilingual-smoke.mjs --zip=dist/sagnis-test.zip --report=/tmp/mt-report.json
 *   node tests/release/multilingual-smoke.mjs --zip=dist/sagnis-test.zip --only=native   # or playground,upgrade
 *   (optional --only=native,mysql or --only=upgrade,mariadb supported via comma-separated tokens)
 *
 * Legs (all run by default on packaged ZIP only):
 *  - native (MySQL 8.4 and MariaDB 11.4 Docker engines): real Chromium UI provisioning across
 *    all 3 topologies, site groups `default` and `brand-b` sharing `en_US`+`de_DE` with zero
 *    cross-group leaks, non-super-admin editor block-editor Duplicate -> translate -> Publish
 *    and Create/Unlink on subdomain, classic-editor CPT `book` Duplicate + Link existing via
 *    HTML5 external forms to `admin-post.php`, hreflang/x-default/canonical/lang/month checks,
 *    fallback modes & placement `'none'` + shortcode/block, sitemaps, REST fields, real WXR
 *    export/import round-trip (pinned wordpress-importer 0.9.7 SHA-256 verified), and
 *    non-destructive deactivation -> 301 -> reactivation. Subdomain cookie SSO also verified.
 *  - playground: WordPress Playground CLI boot from the same packaged ZIP on SQLite (project
 *    `tests/release/smoke.mjs` boot pattern, untouched) with core multilingual lifecycle E2E.
 *  - upgrade: real published Alpha 10 `1.0.0-build.20261231084507` (SHA-256 verified from release
 *    checksum asset + pinned digest) installed fresh on MySQL and MariaDB, upgraded in place to
 *    the packaged Alpha 11 ZIP preserving `wp-config.php` (`wp-config.php` hash unchanged), then
 *    rollback of Alpha 10 code onto a separate DB snapshot clone taken AFTER Alpha 11 language
 *    links were created — verifying non-destructive backward compatibility and zero fatals.
 *
 * Never edits `tests/release/smoke.mjs`. All containers, `php -S` processes, Playground process
 * groups, and Chromium instances are cleaned up on success, failure, SIGINT, SIGTERM, and `exit`.
 */

import fs from 'node:fs';
import os from 'node:os';
import path from 'node:path';
import net from 'node:net';
import http from 'node:http';
import crypto from 'node:crypto';
import { createRequire } from 'node:module';
import { execFileSync, spawn, spawnSync } from 'node:child_process';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const __dirname = path.dirname(fileURLToPath(import.meta.url));
const repoRoot = path.resolve(__dirname, '..', '..');

const args = process.argv.slice(2);
const getOpt = (name, fallback = '') => {
	const hit = args.find((a) => a.startsWith(`--${name}=`));
	if (hit) return hit.slice(name.length + 3);
	const idx = args.indexOf(`--${name}`);
	return idx !== -1 && args[idx + 1] && !args[idx + 1].startsWith('--') ? args[idx + 1] : fallback;
};
if (args.includes('--help') || args.includes('-h')) {
	console.log('Usage: node tests/release/multilingual-smoke.mjs [--zip=dist/sagnis-test.zip] [--report=report.json] [--only=native,playground,upgrade]');
	process.exit(0);
}

const zipPath = path.resolve(getOpt('zip', path.join(repoRoot, 'dist', 'sagnis-test.zip')));
const reportPath = path.resolve(getOpt('report', path.join(os.tmpdir(), `multilingual-smoke-report-${process.pid}.json`)));
const artifactDir = path.resolve(getOpt('artifacts', path.join(path.dirname(reportPath), `multilingual-smoke-artifacts-${process.pid}`)));
const onlyRaw = getOpt('only', '').toLowerCase().split(',').map((s) => s.trim()).filter(Boolean);
const shouldRunGroup = (group) => onlyRaw.length === 0 || onlyRaw.includes(group);
const engineFilter = (key) => {
	if (onlyRaw.length === 0) return true;
	const specific = onlyRaw.filter((t) => t === 'mysql' || t === 'mariadb');
	if (specific.length > 0) return specific.includes(key);
	return onlyRaw.includes('native') || onlyRaw.includes('upgrade');
};

const ADMIN_USER = 'admin';
const ADMIN_PASS = 'AdminPass-12345678';
const NETWORK_HOSTNAME = 'langtest.test';
const ALPHA10_BUILD = '1.0.0-build.20261231084507';
const ALPHA10_RELEASE_BASE = `https://github.com/sagnis/sagnis-dev/releases/download/v${ALPHA10_BUILD}/sagnis-${ALPHA10_BUILD}`;
const ALPHA10_PINNED_SHA256 = '7d8d608da956633f5a43acb91652c2d626a61ba1a907508a0f0e5d6491afbf5e';
const IMPORTER_VERSION = '0.9.7';
const IMPORTER_URL = `https://downloads.wordpress.org/plugin/wordpress-importer.${IMPORTER_VERSION}.zip`;
const IMPORTER_SHA256 = 'd1b4d5c516351a5433fd98a58e1ff965c7822048d63de38840b6c7c506f422a6';
const PLAYGROUND_CLI_VERSION = process.env.PLAYGROUND_CLI_VERSION || '3.1.73';

const log = (m) => console.log(`[multilingual-smoke] ${m}`);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
const activePhpServers = new Set();
const activeContainers = new Set();
const activePlaygroundChildren = new Set();

function findFreePort() {
	return new Promise((resolve, reject) => {
		const srv = net.createServer();
		srv.once('error', reject);
		srv.listen(0, '127.0.0.1', () => {
			const p = srv.address().port;
			srv.close(() => resolve(p));
		});
	});
}

function sha256File(p) {
	return crypto.createHash('sha256').update(fs.readFileSync(p)).digest('hex');
}
function sha256Buf(buf) {
	return crypto.createHash('sha256').update(buf).digest('hex');
}
function snippet(v, max = 2000) {
	try {
		const s = typeof v === 'string' ? v : JSON.stringify(v);
		return s && s.length > max ? s.slice(0, max) + '…' : (s || '');
	} catch {
		return String(v).slice(0, max);
	}
}
function isPlainObject(v) { return typeof v === 'object' && v !== null && !Array.isArray(v); }

function downloadFile(url, dest) {
	fs.mkdirSync(path.dirname(dest), { recursive: true });
	const r = spawnSync('curl', ['-fsSL', '--retry', '3', '--max-time', '240', '-o', dest, url], { encoding: 'utf8' });
	if (r.status === 0 && fs.existsSync(dest) && fs.statSync(dest).size > 0) return;
	throw new Error(`Download failed (${url}): ${r.stderr || r.stdout || 'curl error'}`);
}

function mysqlAdmin(payload) {
	const r = spawnSync('php', [path.join(repoRoot, 'tests', 'sagnis', 'issue228-db-admin.php'), JSON.stringify(payload)], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 });
	if (r.status !== 0) throw new Error(`mysqlAdmin failed (${payload.action}): ${r.stderr}`);
	return JSON.parse(r.stdout);
}

function httpRaw(port, { method = 'GET', path: reqPath = '/', hostHeader = '', headers = {}, body = '', timeoutMs = 180000 } = {}) {
	return new Promise((resolve) => {
		const allHeaders = { Connection: 'close', ...headers };
		if (hostHeader) allHeaders.Host = hostHeader;
		if (!allHeaders.Host) allHeaders.Host = `127.0.0.1:${port}`;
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

function writeWpConfig(wpDir, cfg) {
	const salt = () => crypto.randomBytes(24).toString('hex');
	const envTmpDir = path.join(wpDir, 'wp-content', 'uploads', 'sagnis-test-tmp');
	fs.mkdirSync(envTmpDir, { recursive: true });
	const lines = [
		'<?php',
		`$table_prefix = ${JSON.stringify(cfg.tablePrefix || 'sagnis_')};`,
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
		`define('WP_TEMP_DIR', ${JSON.stringify(envTmpDir)});`,
		`define('AUTH_KEY', '${salt()}');`,
		`define('SECURE_AUTH_KEY', '${salt()}');`,
		`define('LOGGED_IN_KEY', '${salt()}');`,
		`define('NONCE_KEY', '${salt()}');`,
		`define('AUTH_SALT', '${salt()}');`,
		`define('SECURE_AUTH_SALT', '${salt()}');`,
		`define('LOGGED_IN_SALT', '${salt()}');`,
		`define('NONCE_SALT', '${salt()}');`,
		`/* That's all, stop editing! Happy publishing. */`,
		`if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ . '/' ); }`,
		`require_once ABSPATH . 'wp-settings.php';`,
		'',
	];
	fs.writeFileSync(path.join(wpDir, 'wp-config.php'), lines.join('\n'));
	return envTmpDir;
}

// ---------------------------------------------------------------------------
// Test-only mu-plugin + HTTP probe (never placed in src/ or packaged ZIP).
// ---------------------------------------------------------------------------

function makeMuPluginCode() {
	return `<?php
function s339_no_mail( $pre ) {
	if ( function_exists( 'get_site_option' ) && function_exists( 'is_multisite' ) && is_multisite() ) {
		update_site_option( 's339_mail_counter', (int) get_site_option( 's339_mail_counter', 0 ) + 1 );
	}
	return true;
}
add_filter( 'pre_wp_mail', 's339_no_mail', 10, 1 );

function s339_linkable_types( $types ) {
	$types = is_array( $types ) ? $types : array( 'post', 'page' );
	$types[] = 'post';
	$types[] = 'page';
	$types[] = 'book';
	return array_values( array_unique( $types ) );
}
add_filter( 'sagnis.multilingual_linkable_post_types', 's339_linkable_types', 10, 1 );

function s339_register_book_cpt() {
	register_post_type( 'book', array( 'label' => 'Books', 'public' => true, 'show_in_rest' => false, 'rewrite' => array( 'slug' => 'book' ) ) );
}
add_action( 'init', 's339_register_book_cpt', 0, 0 );

function s339_front_info() {
	if ( ! isset( $_GET['s339_front'] ) || ! is_string( $_GET['s339_front'] ) || ! hash_equals( (string) S339_TOKEN, $_GET['s339_front'] ) ) { return; }
	global $wp_locale, $wpdb;
	$month = '';
	$the_date_f = '';
	$post_id = 0;
	if ( function_exists( 'is_singular' ) && is_singular() ) {
		$p = get_post();
		if ( $p ) {
			$post_id = (int) $p->ID;
			$the_date_f = (string) get_the_date( 'F', $p );
			$mnum = (int) get_the_date( 'n', $p );
			if ( is_object( $wp_locale ) && method_exists( $wp_locale, 'get_month' ) ) { $month = (string) $wp_locale->get_month( $mnum ); }
		}
	}
	header( 'Content-Type: application/json; charset=utf-8' );
	echo wp_json_encode( array(
		'blog_id'              => get_current_blog_id(),
		'locale'               => get_locale(),
		'wplang'               => get_option( 'WPLANG' ),
		'home'                 => home_url( '/' ),
		'siteurl'              => get_option( 'siteurl' ),
		'permalink_structure'  => get_option( 'permalink_structure' ),
		'is_multisite'         => is_multisite(),
		'subdomain_install'    => defined( 'SUBDOMAIN_INSTALL' ) ? (bool) SUBDOMAIN_INSTALL : null,
		'domain_current_site'  => defined( 'DOMAIN_CURRENT_SITE' ) ? DOMAIN_CURRENT_SITE : null,
		'month'                => $month,
		'month_num'            => ( function_exists( 'is_singular' ) && is_singular() && get_post() ) ? (int) get_the_date( 'n', get_post() ) : 0,
		'the_date_f'           => $the_date_f,
		'post_id'              => $post_id,
		'multilingual_present' => file_exists( ABSPATH . 'wp-includes/sagnis/multilingual.php' ),
		'mail_count'           => function_exists( 'get_site_option' ) ? (int) get_site_option( 's339_mail_counter', 0 ) : 0,
		'wpdb_num_queries_at_template_redirect' => isset( $wpdb->num_queries ) ? (int) $wpdb->num_queries : 0,
	) );
	exit;
}
add_action( 'template_redirect', 's339_front_info', 0, 0 );

function s339_qcount_shutdown() {
	if ( ! isset( $_GET['s339_qmeasure'] ) || ! is_string( $_GET['s339_qmeasure'] ) || ! hash_equals( (string) S339_TOKEN, $_GET['s339_qmeasure'] ) ) { return; }
	global $wpdb;
	$dir = defined( 'WP_TEMP_DIR' ) ? WP_TEMP_DIR : sys_get_temp_dir();
	@file_put_contents( trailingslashit( $dir ) . 's339-qcount-' . (int) get_current_blog_id() . '.txt', (string) ( isset( $wpdb->num_queries ) ? $wpdb->num_queries : 0 ), LOCK_EX );
}
add_action( 'shutdown', 's339_qcount_shutdown', 999, 0 );

function s339_probe_dispatch() {
	if ( ! isset( $_GET['s339_probe'] ) || ! is_string( $_GET['s339_probe'] ) || ! hash_equals( (string) S339_TOKEN, $_GET['s339_probe'] ) ) { return; }
	require S339_PROBE_FILE;
	exit;
}
add_action( 'init', 's339_probe_dispatch', 1, 0 );
`;
}

function makeProbePhpCode() {
	return `<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }
@set_time_limit( 600 );
@ini_set( 'memory_limit', '768M' );

$P = array();
$raw_body = file_get_contents( 'php://input' );
if ( is_string( $raw_body ) && '' !== trim( $raw_body ) ) {
	$decoded = json_decode( $raw_body, true );
	if ( is_array( $decoded ) ) { $P = $decoded; }
}
$action = isset( $P['action'] ) ? (string) $P['action'] : 'state';

$GLOBALS['S339_OUT'] = array( 'action' => $action, 'completed' => false, 'php_warnings' => array(), 'flushed' => false );
$GLOBALS['S339_IN_IMPORT'] = false;

function s339_clean_value( $value ) {
	if ( is_object( $value ) && is_a( $value, 'WP_Error' ) ) {
		return array( 'wp_error' => (string) $value->get_error_code(), 'code' => (string) $value->get_error_code(), 'message' => (string) $value->get_error_message() );
	}
	if ( is_array( $value ) ) {
		$out = array();
		foreach ( $value as $k => $v ) { $out[ $k ] = s339_clean_value( $v ); }
		return $out;
	}
	if ( is_object( $value ) ) {
		$out = array();
		foreach ( get_object_vars( $value ) as $k => $v ) { $out[ $k ] = s339_clean_value( $v ); }
		return $out;
	}
	return $value;
}

function s339_native_flush() {
	if ( ! empty( $GLOBALS['S339_OUT']['flushed'] ) ) { return; }
	$GLOBALS['S339_OUT']['flushed'] = true;
	$capture = '';
	while ( function_exists( 'ob_get_level' ) && ob_get_level() > 0 ) { $capture = (string) ob_get_clean() . $capture; }
	$last = error_get_last();
	if ( is_array( $last ) && isset( $last['type'] ) && E_ERROR === (int) $last['type'] ) { $GLOBALS['S339_OUT']['fatal_shutdown_error'] = $last; }
	if ( '' !== $capture ) { $GLOBALS['S339_OUT']['pre_output_tail'] = substr( $capture, -2000 ); }
	$GLOBALS['S339_OUT']['ms_is_switched_final'] = function_exists( 'ms_is_switched' ) ? (bool) ms_is_switched() : false;
	if ( ! headers_sent() ) { http_response_code( 200 ); header( 'Content-Type: application/json; charset=utf-8', true ); }
	echo "\\n===S339JSON===\\n" . wp_json_encode( s339_clean_value( $GLOBALS['S339_OUT'] ), JSON_UNESCAPED_SLASHES );
}

set_error_handler(
	static function ( $severity, $message, $file = '', $line = 0 ) {
		if ( ! ( error_reporting() & $severity ) ) { return true; }
		$GLOBALS['S339_OUT']['php_warnings'][] = array( 'severity' => (int) $severity, 'message' => (string) $message, 'file' => (string) $file, 'line' => (int) $line );
		return true;
	},
	E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE
);
add_filter( 'wp_die_handler', static function () {
	return static function ( $message, $title = '', $args = array() ) {
		$code = is_array( $args ) && isset( $args['response'] ) ? (int) $args['response'] : 500;
		throw new RuntimeException( 'WP_DIE(' . $code . '): ' . ( is_scalar( $message ) ? (string) $message : wp_json_encode( $message ) ) );
	};
}, 999 );

register_shutdown_function( 's339_native_flush' );

function s339_table_posts_count( $blog_id ) {
	global $wpdb;
	$t = $wpdb->get_blog_prefix( (int) $blog_id ) . 'posts';
	return (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$t}" );
}

function s339_collect_blog_snapshot( $blog_id ) {
	global $wpdb;
	$blog_id = (int) $blog_id;
	$p       = $wpdb->get_blog_prefix( $blog_id );
	$pt      = $p . 'posts';
	$pmt     = $p . 'postmeta';
	$has_mt  = function_exists( 'sagnis_multilingual_links_table' ) && function_exists( 'sagnis_multilingual_get_translations' );
	$lt      = $has_mt ? sagnis_multilingual_links_table() : '';

	$posts = $wpdb->get_results( "SELECT ID, post_author, post_title, post_content, post_type, post_status, post_name, post_date FROM {$pt} ORDER BY ID ASC" );
	$list  = array();
	foreach ( is_array( $posts ) ? $posts : array() as $row ) {
		$pid = (int) $row->ID;
		$meta_rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM {$pmt} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", $pid, '_sagnis_translation_group' ) );
		$meta_vals = array_map( static function ( $m ) { return (string) $m->meta_value; }, is_array( $meta_rows ) ? $meta_rows : array() );
		$lr = null;
		if ( $has_mt ) {
			$ltable = sagnis_multilingual_links_table();
			$lrow = $wpdb->get_row( $wpdb->prepare( "SELECT group_uuid, site_group, post_type, link_mode, source_blog_id, source_post_id FROM {$ltable} WHERE blog_id = %d AND post_id = %d LIMIT 1", $blog_id, $pid ) );
			if ( is_object( $lrow ) ) { $lr = (array) $lrow; }
		}
		$list[] = array(
			'ID'            => $pid,
			'post_author'   => (int) $row->post_author,
			'post_title'    => (string) $row->post_title,
			'post_content'  => (string) $row->post_content,
			'post_type'     => (string) $row->post_type,
			'post_status'   => (string) $row->post_status,
			'post_name'     => (string) $row->post_name,
			'post_date'     => (string) $row->post_date,
			'link_row'      => $lr,
			'link_uuid'     => is_array( $lr ) ? (string) $lr['group_uuid'] : null,
			'mirror_values' => $meta_vals,
			'translations'  => $has_mt ? sagnis_multilingual_get_translations( $blog_id, $pid, array( 'include_self' => false, 'published_only' => true, 'with_urls' => true ) ) : array(),
			'translations_all' => $has_mt ? sagnis_multilingual_get_translations( $blog_id, $pid, array( 'include_self' => false, 'published_only' => false, 'with_urls' => false ) ) : array(),
		);
	}

	$links_for_blog = $has_mt ? $wpdb->get_results( "SELECT * FROM {$lt} WHERE blog_id = " . (int) $blog_id ) : array();
	$all_links      = $has_mt ? $wpdb->get_results( "SELECT group_uuid, site_group, blog_id, post_id, post_type, link_mode FROM {$lt} ORDER BY id ASC" ) : array();
	$invariant_errors = array();
	if ( $has_mt ) {
		foreach ( (array) $links_for_blog as $lr ) {
			$pid  = (int) $lr->post_id;
			$vals = array();
			foreach ( $list as $item ) { if ( $item['ID'] === $pid ) { $vals = $item['mirror_values']; break; } }
			if ( count( $vals ) !== 1 || $vals[0] !== (string) $lr->group_uuid ) {
				$invariant_errors[] = "Link ({$blog_id},{$pid},{$lr->group_uuid}) mirror mismatch: " . wp_json_encode( $vals );
			}
		}
		$all_meta = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$pmt} WHERE meta_key = %s", '_sagnis_translation_group' ) );
		foreach ( is_array( $all_meta ) ? $all_meta : array() as $mr ) {
			$pid = (int) $mr->post_id;
			$cnt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$lt} WHERE blog_id = %d AND post_id = %d AND group_uuid = %s", $blog_id, $pid, (string) $mr->meta_value ) );
			if ( 1 !== $cnt ) { $invariant_errors[] = "Orphan/duplicate group meta on ({$blog_id},{$pid}) count={$cnt}"; }
		}
	}
	return array(
		'blog_id'         => $blog_id,
		'posts'           => $list,
		'links_for_blog'  => array_map( static function ( $r ) { return (array) $r; }, is_array( $links_for_blog ) ? $links_for_blog : array() ),
		'link_count'      => count( is_array( $links_for_blog ) ? $links_for_blog : array() ),
		'all_link_count'  => is_array( $all_links ) ? count( $all_links ) : 0,
		'all_links'       => array_map( static function ( $r ) { return (array) $r; }, is_array( $all_links ) ? $all_links : array() ),
		'invariant_errors' => $invariant_errors,
	);
}

function s339_global_mirror_invariant() {
	global $wpdb;
	$errors = array();
	if ( ! function_exists( 'sagnis_multilingual_links_table' ) ) { return $errors; }
	$lt = sagnis_multilingual_links_table();
	$rows = $wpdb->get_results( "SELECT group_uuid, blog_id, post_id FROM {$lt}" );
	$rows = is_array( $rows ) ? $rows : array();
	foreach ( $rows as $r ) {
		$pm = $wpdb->get_blog_prefix( (int) $r->blog_id ) . 'postmeta';
		$vals = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM {$pm} WHERE post_id = %d AND meta_key = %s", (int) $r->post_id, '_sagnis_translation_group' ) );
		$mv = array_map( static function ( $m ) { return (string) $m->meta_value; }, is_array( $vals ) ? $vals : array() );
		if ( 1 !== count( $mv ) || $mv[0] !== (string) $r->group_uuid ) { $errors[] = 'mirror mismatch (' . $r->blog_id . ',' . $r->post_id . ')'; }
	}
	$blogs = $wpdb->get_results( "SELECT blog_id FROM {$wpdb->blogs}" );
	foreach ( is_array( $blogs ) ? $blogs : array() as $b ) {
		$bid = (int) $b->blog_id;
		$pm = $wpdb->get_blog_prefix( $bid ) . 'postmeta';
		$ms = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$pm} WHERE meta_key = %s", '_sagnis_translation_group' ) );
		foreach ( is_array( $ms ) ? $ms : array() as $m ) {
			$cnt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$lt} WHERE blog_id = %d AND post_id = %d AND group_uuid = %s", $bid, (int) $m->post_id, (string) $m->meta_value ) );
			if ( 1 !== $cnt ) { $errors[] = 'orphan mirror meta (' . $bid . ',' . $m->post_id . ')'; }
		}
	}
	return $errors;
}

try {
	global $wpdb;
	if ( 'state' === $action || 'baseline' === $action ) {
		$registry_raw = get_site_option( 'sagnis_multilingual_registry', null );
		$sitemeta_table = $wpdb->base_prefix . 'sitemeta';
		$registry_row_count = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$sitemeta_table} WHERE meta_key = %s", 'sagnis_multilingual_registry' ) );
		$blog_rows = $wpdb->get_results( "SELECT blog_id, domain, path, public, deleted, archived, spam FROM {$wpdb->blogs} ORDER BY blog_id ASC" );
		$lt_name = $wpdb->base_prefix . 'translation_links';
		$links_table = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $lt_name ) );
		$links_count = $links_table ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt_name}" ) : 0;
		$wplang_vals = array();
		foreach ( (array) $blog_rows as $br ) {
			$wplang_vals[ (string) $br->blog_id ] = get_blog_option( (int) $br->blog_id, 'WPLANG', '' );
		}
		$GLOBALS['S339_OUT']['state'] = array(
			'is_multisite'            => is_multisite(),
			'subdomain_install_const' => defined( 'SUBDOMAIN_INSTALL' ) ? (bool) SUBDOMAIN_INSTALL : null,
			'is_subdomain_install'    => function_exists( 'is_subdomain_install' ) ? is_subdomain_install() : null,
			'domain_current_site'     => defined( 'DOMAIN_CURRENT_SITE' ) ? DOMAIN_CURRENT_SITE : null,
			'cookie_domain'           => defined( 'COOKIE_DOMAIN' ) ? COOKIE_DOMAIN : null,
			'base_prefix'             => $wpdb->base_prefix,
			'blog1_prefix'            => $wpdb->get_blog_prefix( 1 ),
			'blog1_posts_table'       => $wpdb->get_blog_prefix( 1 ) . 'posts',
			'site_table_width'        => defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ? SAGNIS_SITE_TABLE_WIDTH : get_site_option( 'sagnis_site_table_width', null ),
			'siteurl_blog1'           => get_blog_option( 1, 'siteurl' ),
			'home_blog1'              => get_blog_option( 1, 'home' ),
			'wplang_blog1'            => get_blog_option( 1, 'WPLANG' ),
			'wplang_by_blog'          => $wplang_vals,
			'permalink_structure_blog1' => get_blog_option( 1, 'permalink_structure' ),
			'template_blog1'          => get_blog_option( 1, 'template' ),
			'stylesheet_blog1'        => get_blog_option( 1, 'stylesheet' ),
			'blogs_count'             => count( is_array( $blog_rows ) ? $blog_rows : array() ),
			'blogs_rows'              => array_map( static function ( $r ) { return (array) $r; }, is_array( $blog_rows ) ? $blog_rows : array() ),
			'blogs_table_count'       => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->site}" ),
			'registry_option'         => $registry_raw,
			'registry_db_row_count'   => $registry_row_count,
			'links_table_exists'      => ! empty( $links_table ),
			'links_count'             => $links_count,
			'multilingual_present'    => file_exists( ABSPATH . 'wp-includes/sagnis/multilingual.php' ),
			'multilingual_admin_present' => file_exists( ABSPATH . 'wp-admin/sagnis/multilingual-admin.php' ),
			'db_version'              => get_blog_option( 1, 'db_version', null ),
			'site_count_network'      => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$wpdb->blogs}" ),
			'mail_count'              => (int) get_site_option( 's339_mail_counter', 0 ),
			'available_languages'     => get_available_languages(),
			'sitemaps_enabled'        => function_exists( 'wp_sitemaps_enabled' ) ? (bool) wp_sitemaps_enabled() : null,
			'current_blog_id'         => get_current_blog_id(),
			'ms_is_switched'          => ms_is_switched(),
			'locale_current'          => get_locale(),
		);
	} elseif ( 'inspect_blog' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 1 );
		$p = $wpdb->get_blog_prefix( $bid );
		$pt = $p . 'posts';
		$prow = $wpdb->get_row( $wpdb->prepare( "SELECT blog_id, domain, path, public, deleted, archived, spam FROM {$wpdb->blogs} WHERE blog_id = %d LIMIT 1", $bid ) );
		$posts = $wpdb->get_results( "SELECT ID, post_author, post_title, post_content, post_status, post_type, post_name, post_date FROM {$pt} ORDER BY ID ASC" );
		$loc = '';
		switch_to_blog( $bid );
		try {
			$loc = get_locale();
		} finally {
			restore_current_blog();
		}
		$GLOBALS['S339_OUT']['blog_info'] = array(
			'wp_blogs_row'        => $prow ? (array) $prow : null,
			'get_blog_prefix'     => $p,
			'WPLANG'              => get_blog_option( $bid, 'WPLANG', '' ),
			'home'                => get_blog_option( $bid, 'home' ),
			'siteurl'             => get_blog_option( $bid, 'siteurl' ),
			'blog_public'         => get_blog_option( $bid, 'blog_public', null ),
			'permalink_structure' => get_blog_option( $bid, 'permalink_structure', '' ),
			'template'            => get_blog_option( $bid, 'template' ),
			'stylesheet'          => get_blog_option( $bid, 'stylesheet' ),
			'locale'              => $loc,
			'posts'               => array_map( static function ( $r ) { return (array) $r; }, is_array( $posts ) ? $posts : array() ),
			'posts_count'         => count( is_array( $posts ) ? $posts : array() ),
		);
	} elseif ( 'inspect_post' === $action ) {
		$bid = (int) $P['blog_id'];
		$pid = (int) $P['post_id'];
		$p = $wpdb->get_blog_prefix( $bid );
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$p}posts WHERE ID = %d LIMIT 1", $pid ) );
		$snap = s339_collect_blog_snapshot( $bid );
		$found = null;
		foreach ( $snap['posts'] as $it ) { if ( (int) $it['ID'] === $pid ) { $found = $it; break; } }
		$permalink = '';
		if ( is_object( $row ) ) {
			switch_to_blog( $bid );
			try { $permalink = get_permalink( $pid ); } finally { restore_current_blog(); }
		}
		$GLOBALS['S339_OUT']['post'] = is_object( $row ) ? array(
			'ID' => (int) $row->ID, 'post_author' => (int) $row->post_author, 'post_title' => (string) $row->post_title,
			'post_content' => (string) $row->post_content, 'post_status' => (string) $row->post_status, 'post_type' => (string) $row->post_type,
			'permalink' => $permalink, 'link_row' => $found['link_row'] ?? null, 'link_uuid' => $found['link_uuid'] ?? null,
			'mirror_values' => $found['mirror_values'] ?? array(), 'translations' => $found['translations'] ?? array(), 'translations_all' => $found['translations_all'] ?? array(),
		) : null;
	} elseif ( 'seed_post' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 1 );
		$author = isset( $P['post_author'] ) ? (int) $P['post_author'] : 1;
		switch_to_blog( $bid );
		try {
			$postarr = array(
				'post_title'   => wp_slash( (string) ( $P['title'] ?? 'Test post' ) ),
				'post_content' => wp_slash( (string) ( $P['content'] ?? 'Test content' ) ),
				'post_status'  => (string) ( $P['status'] ?? 'publish' ),
				'post_type'    => (string) ( $P['post_type'] ?? 'post' ),
				'post_author'  => $author,
			);
			if ( ! empty( $P['date'] ) ) { $postarr['post_date'] = (string) $P['date']; }
			$res = wp_insert_post( $postarr, true );
			if ( is_wp_error( $res ) ) { throw new RuntimeException( 'wp_insert_post failed: ' . $res->get_error_message() ); }
			$pid = (int) $res;
			clean_post_cache( $pid );
			$permalink = get_permalink( $pid );
			$stored = get_post( $pid );
			$GLOBALS['S339_OUT']['seeded'] = array(
				'post_id' => $pid, 'permalink' => (string) $permalink, 'post_status' => (string) $stored->post_status,
				'post_title' => (string) $stored->post_title, 'post_content' => (string) $stored->post_content, 'post_author' => (int) $stored->post_author,
			);
		} finally {
			restore_current_blog();
		}
	} elseif ( 'update_post' === $action ) {
		$bid = (int) $P['blog_id'];
		$pid = (int) $P['post_id'];
		switch_to_blog( $bid );
		try {
			$upd = array( 'ID' => $pid );
			foreach ( array( 'post_title', 'post_content', 'post_status', 'post_name' ) as $k ) { if ( array_key_exists( $k, $P ) ) { $upd[ $k ] = wp_slash( $P[ $k ] ); } }
			$res = wp_update_post( $upd, true );
			if ( is_wp_error( $res ) ) { throw new RuntimeException( 'wp_update_post failed: ' . $res->get_error_message() ); }
			clean_post_cache( $pid );
			$GLOBALS['S339_OUT']['updated'] = true;
		} finally {
			restore_current_blog();
		}
	} elseif ( 'create_user' === $action ) {
		wp_set_current_user( 1 );
		$uid = wp_create_user( (string) $P['login'], (string) $P['password'], (string) $P['email'] );
		if ( is_wp_error( $uid ) ) { throw new RuntimeException( 'wp_create_user failed: ' . $uid->get_error_message() ); }
		$bid = isset( $P['blog_id'] ) ? (int) $P['blog_id'] : 1;
		$role = (string) ( $P['role'] ?? 'editor' );
		$add = add_user_to_blog( $bid, (int) $uid, $role );
		if ( is_wp_error( $add ) ) { throw new RuntimeException( 'add_user_to_blog failed: ' . $add->get_error_message() ); }
		$GLOBALS['S339_OUT']['user_id'] = (int) $uid;
	} elseif ( 'user_membership' === $action ) {
		$uid = (int) $P['user_id'];
		$u = get_userdata( $uid );
		$blogs = $wpdb->get_results( "SELECT blog_id FROM {$wpdb->blogs} ORDER BY blog_id ASC" );
		$member = array();
		foreach ( (array) $blogs as $b ) {
			$bid = (int) $b->blog_id;
			if ( is_user_member_of_blog( $uid, $bid ) ) {
				switch_to_blog( $bid );
				try {
					$u2 = get_userdata( $uid );
					$member[ (string) $bid ] = is_object( $u2 ) && ! empty( $u2->roles ) ? (string) reset( $u2->roles ) : '';
				} finally { restore_current_blog(); }
			}
		}
		$GLOBALS['S339_OUT']['membership'] = array(
			'user_id' => $uid, 'exists' => is_object( $u ), 'is_super_admin' => is_super_admin( $uid ), 'blogs' => $member,
		);
	} elseif ( 'link_into_cluster' === $action ) {
		$lt = function_exists( 'sagnis_multilingual_links_table' ) ? sagnis_multilingual_links_table() : null;
		$before = $lt ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt}" ) : 0;
		$res = sagnis_multilingual_link_into_cluster( (int) $P['blog_a'], (int) $P['post_a'], (int) $P['blog_b'], (int) $P['post_b'], array(), 'manual' );
		$after = $lt ? (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt}" ) : 0;
		$GLOBALS['S339_OUT']['link_result'] = array( 'result' => $res, 'before' => $before, 'after' => $after );
	} elseif ( 'create_group' === $action ) {
		wp_set_current_user( (int) ( $P['actor_user_id'] ?? 1 ) );
		$GLOBALS['S339_OUT']['group_result'] = sagnis_multilingual_create_group( (string) ( $P['label'] ?? 'Group' ), (string) ( $P['slug'] ?? '' ), (int) ( $P['actor_user_id'] ?? 1 ) );
	} elseif ( 'provision' === $action ) {
		$actor = (int) ( $P['actor_user_id'] ?? 1 );
		wp_set_current_user( $actor );
		$GLOBALS['S339_OUT']['prov_result'] = sagnis_multilingual_provision_language( is_array( $P['spec'] ?? null ) ? $P['spec'] : array(), $actor );
	} elseif ( 'blog_snapshot' === $action ) {
		$GLOBALS['S339_OUT']['snapshot'] = s339_collect_blog_snapshot( (int) $P['blog_id'] );
	} elseif ( 'global_mirror_invariant' === $action ) {
		$GLOBALS['S339_OUT']['invariant_errors'] = s339_global_mirror_invariant();
	} elseif ( 'run_wp_upgrade' === $action ) {
		wp_set_current_user( 1 );
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$db_before = get_blog_option( 1, 'db_version', null );
		wp_upgrade();
		$GLOBALS['S339_OUT']['upgrade_result'] = array( 'db_version_before' => $db_before, 'db_version_after' => get_blog_option( 1, 'db_version', null ) );
	} elseif ( 'export_wxr' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 1 );
		$path = (string) ( $P['path'] ?? '' );
		$out_dir = (string) ( $P['out_dir'] ?? '' );
		if ( '' === $path || '' === $out_dir || 0 !== strpos( $path, rtrim( $out_dir, '/' ) . '/' ) ) { throw new RuntimeException( 'Invalid WXR export path outside out_dir' ); }
		if ( ! is_dir( $out_dir ) ) { mkdir( $out_dir, 0775, true ); }
		require_once ABSPATH . 'wp-admin/includes/export.php';
		switch_to_blog( $bid );
		try {
			$bl = ob_get_level();
			ob_start();
			try { export_wp( array( 'content' => 'all' ) ); $xml = (string) ob_get_clean(); }
			catch ( Throwable $ex ) { while ( ob_get_level() > $bl ) { ob_end_clean(); } throw $ex; }
		} finally { restore_current_blog(); }
		$written = file_put_contents( $path, $xml, LOCK_EX );
		$GLOBALS['S339_OUT']['export'] = array(
			'bytes' => strlen( $xml ), 'written' => $written, 'has_wxr_version' => false !== strpos( $xml, '<wp:wxr_version>' ),
			'has_meta_key' => false !== strpos( $xml, '<wp:meta_key><![CDATA[_sagnis_translation_group]]></wp:meta_key>' ),
			'meta_key_count' => substr_count( $xml, '<![CDATA[_sagnis_translation_group]]>' ),
		);
	} elseif ( 'run_wxr_import' === $action ) {
		$blog_id = (int) $P['blog_id'];
		$importer_file = (string) $P['importer_path'];
		$wxr_file = (string) $P['wxr_path'];
		$admin_id = (int) ( $P['admin_user_id'] ?? 1 );
		if ( $blog_id < 1 || ! is_file( $importer_file ) || ! is_file( $wxr_file ) ) { throw new RuntimeException( 'Missing importer or WXR file' ); }
		wp_set_current_user( $admin_id );
		require_once ABSPATH . 'wp-admin/includes/post.php';
		require_once ABSPATH . 'wp-admin/includes/comment.php';
		if ( ! defined( 'WP_LOAD_IMPORTERS' ) ) { define( 'WP_LOAD_IMPORTERS', true ); }
		require_once $importer_file;
		if ( ! class_exists( 'WP_Import', false ) ) { throw new RuntimeException( 'WP_Import class missing after require' ); }
		$snap_before = s339_collect_blog_snapshot( $blog_id );
		$before_ids = array();
		foreach ( $snap_before['posts'] as $p0 ) { $before_ids[] = (int) $p0['ID']; }
		$_POST = array();
		$importer = new WP_Import();
		$importer->fetch_attachments = false;
		$warn_before = count( $GLOBALS['S339_OUT']['php_warnings'] );
		$GLOBALS['S339_IN_IMPORT'] = true;
		switch_to_blog( $blog_id );
		$import_html = '';
		$summary_transient = false;
		try {
			delete_transient( 'sagnis_multilingual_wxr_summary_' . $admin_id );
			$bl = ob_get_level();
			ob_start();
			try { $importer->import( $wxr_file, array( 'rewrite_urls' => false ) ); }
			catch ( Throwable $ie ) { $import_html = (string) ob_get_clean(); throw $ie; }
			$import_html = (string) ob_get_clean();
			// Read summary on the target blog before restoring blog context (transient is per-blog option).
			$summary_transient = get_transient( 'sagnis_multilingual_wxr_summary_' . $admin_id );
		} finally {
			restore_current_blog();
			$GLOBALS['S339_IN_IMPORT'] = false;
		}
		$snap = s339_collect_blog_snapshot( $blog_id );
		$after_ids = array();
		$new_ids = array();
		foreach ( $snap['posts'] as $sp ) {
			$after_ids[] = (int) $sp['ID'];
			if ( ! in_array( (int) $sp['ID'], $before_ids, true ) ) { $new_ids[] = (int) $sp['ID']; }
		}
		$snap['new_post_ids'] = $new_ids;
		$snap['links_before_target'] = count( $snap_before['links_for_blog'] );
		$snap['summary_transient'] = $summary_transient;
		$snap['warnings_during_import'] = array_slice( $GLOBALS['S339_OUT']['php_warnings'], $warn_before );
		$snap['import_html_tail'] = substr( $import_html, -600 );
		$snap['ms_is_switched_after_restore'] = function_exists( 'ms_is_switched' ) ? ms_is_switched() : null;
		$GLOBALS['S339_OUT']['import_snapshot'] = $snap;
	} elseif ( 'call_api' === $action ) {
		$m = (string) $P['method'];
		$allowed = array( 'sagnis_multilingual_get_translations', 'sagnis_multilingual_get_default_member_role', 'sagnis_multilingual_get_language_by_blog' );
		if ( ! in_array( $m, $allowed, true ) ) { throw new RuntimeException( 'Method not allowed by call_api whitelist' ); }
		$args = isset( $P['args'] ) && is_array( $P['args'] ) ? $P['args'] : array();
		$GLOBALS['S339_OUT']['api_result'] = call_user_func_array( $m, $args );
	} else {
		throw new RuntimeException( 'Unknown probe action: ' . $action );
	}
	$GLOBALS['S339_OUT']['completed'] = true;
} catch ( Throwable $e ) {
	$GLOBALS['S339_OUT']['fatal_caught'] = get_class( $e ) . ': ' . $e->getMessage();
	$GLOBALS['S339_OUT']['fatal_trace'] = substr( $e->getTraceAsString(), 0, 2500 );
}

s339_native_flush();
exit( 0 );
`;
}

function makeRouterPhpCode(wpDir) {
	// Important: PHP includes below run at ROUTER TOP-LEVEL scope (global scope), never inside a
	// closure — core files like wp-login.php and wp-admin templates expect global variable scope.
	// Also serve every response with `Connection: close` so single-worker `php -S` never stalls
	// on held-open HTTP keep-alive sockets.
	return `<?php
header('Connection: close', true);
header('Cache-Control: no-store, no-cache, must-revalidate');

$uri_path_s339 = rawurldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));
$root_s339 = ${JSON.stringify(wpDir)};
$real_root_s339 = realpath($root_s339);
$target_s339 = null;
$script_name_s339 = null;
$is_static_s339 = false;

$full_s339 = realpath($root_s339 . $uri_path_s339);
if (false !== $full_s339 && str_starts_with($full_s339, $real_root_s339) && is_file($full_s339)) {
	$target_s339 = $full_s339;
	$script_name_s339 = $uri_path_s339;
} elseif (false !== $full_s339 && str_starts_with($full_s339, $real_root_s339) && is_dir($full_s339) && is_file(rtrim($full_s339, '/') . '/index.php')) {
	$target_s339 = rtrim($full_s339, '/') . '/index.php';
	$script_name_s339 = rtrim($uri_path_s339, '/') . '/index.php';
} elseif (preg_match('#^/([^/]+)/(wp-(?:admin|includes|content)(?:/.*)?)$#', $uri_path_s339, $m_s339)) {
	$t_s339 = realpath($root_s339 . '/' . $m_s339[2]);
	if (false !== $t_s339 && str_starts_with($t_s339, $real_root_s339) && is_file($t_s339)) {
		$target_s339 = $t_s339;
		$script_name_s339 = '/' . $m_s339[1] . '/' . $m_s339[2];
	} elseif (false !== $t_s339 && str_starts_with($t_s339, $real_root_s339) && is_dir($t_s339) && is_file(rtrim($t_s339, '/') . '/index.php')) {
		$target_s339 = rtrim($t_s339, '/') . '/index.php';
		$script_name_s339 = '/' . $m_s339[1] . '/' . $m_s339[2] . '/index.php';
	}
} elseif (preg_match('#^/([^/]+)/(.+\\.php)$#', $uri_path_s339, $m2_s339)) {
	$t2_s339 = realpath($root_s339 . '/' . $m2_s339[2]);
	if (false !== $t2_s339 && str_starts_with($t2_s339, $real_root_s339) && is_file($t2_s339)) {
		$target_s339 = $t2_s339;
		$script_name_s339 = '/' . $m2_s339[1] . '/' . $m2_s339[2];
	}
}

if (null === $target_s339) {
	$target_s339 = $root_s339 . '/index.php';
	$script_name_s339 = '/index.php';
}

if (substr($target_s339, -4) !== '.php') {
	$ext_s339 = strtolower(pathinfo($target_s339, PATHINFO_EXTENSION));
	$mimes_s339 = array(
		'js' => 'application/javascript', 'mjs' => 'application/javascript', 'css' => 'text/css',
		'svg' => 'image/svg+xml', 'png' => 'image/png', 'jpg' => 'image/jpeg', 'jpeg' => 'image/jpeg',
		'gif' => 'image/gif', 'webp' => 'image/webp', 'ico' => 'image/x-icon',
		'woff' => 'font/woff', 'woff2' => 'font/woff2', 'ttf' => 'font/ttf',
		'json' => 'application/json', 'map' => 'application/json', 'html' => 'text/html', 'txt' => 'text/plain', 'xml' => 'application/xml',
	);
	header('Content-Type: ' . (isset($mimes_s339[$ext_s339]) ? $mimes_s339[$ext_s339] : 'application/octet-stream'), true);
	header('Content-Length: ' . (string) filesize($target_s339), true);
	readfile($target_s339);
	return true;
}

chdir($root_s339);
$_SERVER['SCRIPT_FILENAME'] = $target_s339;
$_SERVER['SCRIPT_NAME'] = $script_name_s339;
$_SERVER['PHP_SELF'] = $script_name_s339;
// Unset temporary router locals so included core templates see clean global variable names.
unset($m_s339, $m2_s339, $t_s339, $t2_s339, $full_s339, $ext_s339, $mimes_s339);
require $target_s339;
return true;
`;
}

// ---------------------------------------------------------------------------
// Engine & environment helpers (native Docker + php -S).
// ---------------------------------------------------------------------------

function dockerDbDump(eng, dbName, destFile) {
	const fd = fs.openSync(destFile, 'w');
	try {
		const r = spawnSync('docker', ['exec', '-e', `MYSQL_PWD=${eng.pass}`, eng.cname, eng.dumpBin, '-uroot', '--single-transaction', '--skip-lock-tables', '--no-tablespaces', '--default-character-set=utf8mb4', dbName], { stdio: ['ignore', fd, 'pipe'] });
		if (r.status !== 0) throw new Error(`DB dump failed for ${dbName}: ${(r.stderr && r.stderr.toString()) || r.status}`);
	} finally {
		fs.closeSync(fd);
	}
}

function dockerDbImport(eng, dbName, sqlFile) {
	mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'drop_db', name: dbName });
	mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'create_db', name: dbName });
	const r = spawnSync('docker', ['exec', '-i', '-e', `MYSQL_PWD=${eng.pass}`, eng.cname, eng.clientBin, '-uroot', '--default-character-set=utf8mb4', dbName], { input: fs.readFileSync(sqlFile), maxBuffer: 512 * 1024 * 1024 });
	if (r.status !== 0) throw new Error(`DB import failed for ${dbName}: ${(r.stderr && r.stderr.toString()).slice(-1500)}`);
}

async function createNativeEnv(eng, workRoot, runTag, slug, { zipFile, installHostDomain = NETWORK_HOSTNAME, tablePrefix = 'sagnis_' } = {}) {
	const dbName = `s339_${runTag}_${slug}`.replace(/[^a-z0-9_]/gi, '_').slice(0, 60);
	const conn = { host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass };
	mysqlAdmin({ ...conn, action: 'drop_db', name: dbName });
	mysqlAdmin({ ...conn, action: 'create_db', name: dbName });

	const envDir = path.join(workRoot, `${eng.key}-${slug}`);
	fs.rmSync(envDir, { recursive: true, force: true });
	fs.mkdirSync(envDir, { recursive: true });
	execFileSync('unzip', ['-q', zipFile, '-d', envDir]);
	const wpDir = path.join(envDir, 'wordpress');
	const httpPort = await findFreePort();
	const envTmpDir = writeWpConfig(wpDir, { dbName, dbPass: eng.pass, dbPort: eng.port, tablePrefix });
	const defaultHostHeader = installHostDomain ? `${installHostDomain}:${httpPort}` : `127.0.0.1:${httpPort}`;

	fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
	const token = crypto.randomBytes(24).toString('hex');
	fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's339-token.php'), `<?php
if ( ! defined( 'S339_TOKEN' ) ) { define( 'S339_TOKEN', ${JSON.stringify(token)} ); }
if ( ! defined( 'S339_PROBE_FILE' ) ) { define( 'S339_PROBE_FILE', ABSPATH . 's339-internal-probe.php' ); }
`);
	fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's339-test-guard.php'), makeMuPluginCode());
	fs.writeFileSync(path.join(wpDir, 's339-internal-probe.php'), makeProbePhpCode());

	const routerPath = path.join(envDir, 'router.php');
	fs.writeFileSync(routerPath, makeRouterPhpCode(wpDir));
	const logPath = path.join(envDir, 'php-server.log');
	const debugLogPath = path.join(wpDir, 'wp-content', 'debug.log');

	const probeIssues = [];
	const phpServerErrors = [];
	let srv = null;
	let probeCounter = 0;

	const startServer = async () => {
		const fd = fs.openSync(logPath, 'a');
		srv = spawn('php', ['-d', 'display_errors=0', '-d', 'opcache.enable_cli=0', '-S', `127.0.0.1:${httpPort}`, '-t', wpDir, routerPath], { cwd: wpDir, detached: true, stdio: ['ignore', fd, fd] });
		activePhpServers.add(srv);
		fs.closeSync(fd);
		for (let i = 0; i < 120; i++) {
			const r = await httpRaw(httpPort, { path: '/wp-login.php', hostHeader: defaultHostHeader, timeoutMs: 10000 });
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
	const restartServer = async () => { stopServer(); await startServer(); };

	const runProbe = async (action, extra = {}, opts = {}) => {
		const sep = (opts.reqPath || '/').includes('?') ? '&' : '?';
		const reqPath = `${opts.reqPath || '/'}${sep}s339_probe=${token}`;
		const r = await httpRaw(httpPort, {
			method: 'POST', path: reqPath, hostHeader: opts.hostHeader || defaultHostHeader,
			headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action, ...extra }), timeoutMs: opts.timeoutMs || 600000,
		});
		const idx = r.body.lastIndexOf('===S339JSON===');
		let parsed = null;
		if (idx !== -1) {
			try { parsed = JSON.parse(r.body.slice(idx + '===S339JSON==='.length).trim()); } catch (e) { parsed = { __harness_error: `JSON parse: ${e.message}` }; }
		} else {
			parsed = { __harness_error: `Missing S339 JSON marker (HTTP ${r.status} ${r.error || ''})` };
		}
		parsed.__http_status = r.status;
		const hasProblem = parsed.__harness_error || parsed.fatal_caught || parsed.fatal_shutdown_error || (Array.isArray(parsed.php_warnings) && parsed.php_warnings.length > 0) || r.status !== 200;
		if (hasProblem) {
			probeIssues.push({
				probe: action,
				http_status: r.status,
				fatal_caught: parsed.fatal_caught || null,
				fatal_shutdown_error: parsed.fatal_shutdown_error || null,
				pre_output_tail: parsed.pre_output_tail || undefined,
				php_warnings: Array.isArray(parsed.php_warnings) ? parsed.php_warnings.slice(0, 5) : undefined,
				tail: idx === -1 ? r.body.slice(-1000) : undefined,
			});
		}
		return parsed;
	};

	const frontInfo = async (urlPath = '/', hostHeader = null) => {
		const sep = urlPath.includes('?') ? '&' : '?';
		const r = await httpRaw(httpPort, { path: `${urlPath}${sep}s339_front=${token}`, hostHeader: hostHeader || defaultHostHeader, timeoutMs: 60000 });
		let json = null;
		try { json = JSON.parse(r.body); } catch {}
		return { status: r.status, json, body_tail: json ? undefined : r.body.slice(-500) };
	};

	const sqlRows = (sql) => mysqlAdmin({ ...conn, action: 'scalar', db: dbName, sql }).rows;
	const allTables = () => mysqlAdmin({ ...conn, action: 'tables', schemas: [dbName] })[dbName] || [];
	const readDebugLog = () => { try { return fs.readFileSync(debugLogPath, 'utf8'); } catch { return ''; } };
	const readServerLogTail = (n = 6000) => { try { return fs.readFileSync(logPath, 'utf8').slice(-n); } catch { return ''; } };

	return {
		eng, envDir, wpDir, dbName, httpPort, token, defaultHostHeader, envTmpDir, routerPath,
		probeIssues, phpServerErrors,
		startServer, stopServer, restartServer, runProbe, frontInfo, sqlRows, allTables, readDebugLog, readServerLogTail,
		http: (opts = {}) => httpRaw(httpPort, { hostHeader: defaultHostHeader, ...opts }),
		installViaHttp: async (title = 'S339 Multilingual') => {
			const r0 = await httpRaw(httpPort, { path: '/wp-admin/install.php', hostHeader: defaultHostHeader, timeoutMs: 90000 });
			const out = { step0_status: r0.status };
			if (r0.status !== 200) { out.step0_tail = r0.body.slice(-1500); return out; }
			const params = new URLSearchParams({
				weblog_title: title, user_name: ADMIN_USER, admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS,
				admin_email: 'admin@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress',
			});
			const r2 = await httpRaw(httpPort, {
				method: 'POST', path: '/wp-admin/install.php?step=2', hostHeader: defaultHostHeader,
				headers: { 'content-type': 'application/x-www-form-urlencoded' }, body: params.toString(), timeoutMs: 180000,
			});
			out.step2_status = r2.status;
			out.step2_success = r2.body.includes('Sagnis has been installed') || r2.body.includes('Success!');
			if (!out.step2_success) out.step2_tail = r2.body.slice(-2000);
			return out;
		},
		loginCookieHeader: async (hostHeader = defaultHostHeader) => {
			const r = await httpRaw(httpPort, {
				method: 'POST', path: '/wp-login.php', hostHeader,
				headers: { 'content-type': 'application/x-www-form-urlencoded' },
				body: new URLSearchParams({ log: ADMIN_USER, pwd: ADMIN_PASS, 'wp-submit': 'Log In', redirect_to: `http://${hostHeader}/wp-admin/` }).toString(),
				timeoutMs: 60000,
			});
			const setC = r.headers['set-cookie'] || [];
			const pairs = (Array.isArray(setC) ? setC : [setC]).map((line) => String(line).split(';')[0]).filter((p) => p.startsWith('wordpress'));
			return { status: r.status, cookies: pairs.join('; '), rawSetCookie: Array.isArray(setC) ? setC.join('\n') : String(setC) };
		},
		dumpDb: (dest) => dockerDbDump(eng, dbName, dest),
	};
}

// Debug log patterns indicating real PHP problems (warnings, notices, fatals, DB errors).
const PHP_PROBLEM_RE = /(PHP Warning|PHP Notice|PHP Fatal error|PHP Parse error|PHP Deprecated|WordPress database error|Uncaught\s+(?:Error|TypeError|ValueError|RuntimeException|Exception))/i;

function extractDebugProblems(text) {
	if (!text) return [];
	return text.split('\n').filter((line) => PHP_PROBLEM_RE.test(line)).slice(0, 30);
}

async function installPinnedAssets(workRoot) {
	const impDir = path.join(workRoot, 'external-importer');
	const impZip = path.join(impDir, `wordpress-importer.${IMPORTER_VERSION}.zip`);
	downloadFile(IMPORTER_URL, impZip);
	const actualImpSha = sha256File(impZip);
	if (actualImpSha !== IMPORTER_SHA256) throw new Error(`wordpress-importer SHA-256 mismatch: expected ${IMPORTER_SHA256}, got ${actualImpSha}`);
	const impExtract = path.join(impDir, 'extract');
	fs.mkdirSync(impExtract, { recursive: true });
	execFileSync('unzip', ['-q', impZip, '-d', impExtract]);
	const importerPluginPath = path.join(impExtract, 'wordpress-importer', 'wordpress-importer.php');
	if (!fs.existsSync(importerPluginPath)) throw new Error(`Missing extracted ${importerPluginPath}`);

	const a10Dir = path.join(workRoot, 'alpha10');
	const a10Zip = path.join(a10Dir, `sagnis-${ALPHA10_BUILD}.zip`);
	const a10ShaFile = path.join(a10Dir, `sagnis-${ALPHA10_BUILD}.zip.sha256`);
	downloadFile(`${ALPHA10_RELEASE_BASE}.zip.sha256`, a10ShaFile);
	downloadFile(`${ALPHA10_RELEASE_BASE}.zip`, a10Zip);
	const assetShaLine = fs.readFileSync(a10ShaFile, 'utf8').trim().split(/\s+/)[0].toLowerCase();
	const actualA10Sha = sha256File(a10Zip);
	if (assetShaLine !== actualA10Sha || actualA10Sha !== ALPHA10_PINNED_SHA256) {
		throw new Error(`Alpha 10 SHA-256 verification failed: asset=${assetShaLine}, computed=${actualA10Sha}, pinned=${ALPHA10_PINNED_SHA256}`);
	}
	const a10Extract = path.join(a10Dir, 'extracted');
	fs.mkdirSync(a10Extract, { recursive: true });
	execFileSync('unzip', ['-q', a10Zip, '-d', a10Extract]);
	if (fs.existsSync(path.join(a10Extract, 'wordpress', 'wp-includes', 'sagnis', 'multilingual.php'))) {
		throw new Error('Alpha 10 published ZIP unexpectedly contains multilingual.php — sanity check failed');
	}
	log(`Pinned wordpress-importer ${IMPORTER_VERSION} and Alpha 10 ${ALPHA10_BUILD} downloaded and SHA-256 verified`);
	return { importerPluginPath, a10Zip, a10Extract, a10Sha: actualA10Sha };
}

// Playwright helpers.

async function launchChromium() {
	const chromium = (() => {
		try { return require('playwright').chromium; } catch { return require('@playwright/test').chromium; }
	})();
	const launchArgs = ['--host-resolver-rules=MAP *.test 127.0.0.1'];
	try {
		return await chromium.launch({ headless: true, args: launchArgs });
	} catch (err) {
		const chromeMac = '/Applications/Google Chrome.app/Contents/MacOS/Google Chrome';
		if (fs.existsSync(chromeMac)) return await chromium.launch({ headless: true, executablePath: chromeMac, args: launchArgs });
		throw err;
	}
}

function createLegTracker(key) {
	return {
		key,
		checks: {},
		failures: {},
		browserErrors: [],
		probeIssues: [],
		debugIssues: [],
		pages: new Set(),
		lastPage: null,
		notes: {},
		artifacts: [],
		startedMs: Date.now(),
	};
}

function trackPage(leg, page) {
	leg.pages.add(page);
	leg.lastPage = page;
	page.setDefaultNavigationTimeout(60000);
	page.setDefaultTimeout(45000);
	page.on('dialog', (d) => { d.accept().catch(() => {}); });
	page.on('pageerror', (e) => { leg.browserErrors.push(`pageerror: ${e && e.message ? e.message : String(e)}`); });
	page.on('console', (m) => {
		if (m.type() === 'error' && /Fatal error|Uncaught (Error|TypeError|ReferenceError|SyntaxError)/i.test(m.text())) {
			leg.browserErrors.push(`console error: ${m.text().slice(0, 300)}`);
		}
	});
	return page;
}

async function captureFailureArtifacts(leg) {
	const dir = path.join(artifactDir, leg.key);
	try { fs.mkdirSync(dir, { recursive: true }); } catch {}
	const pages = Array.from(leg.pages).filter((p) => { try { return !p.isClosed(); } catch { return false; } });
	let idx = 0;
	for (const p of pages) {
		++idx;
		const base = path.join(dir, `page-${idx}`);
		try {
			const png = `${base}.png`;
			await p.screenshot({ path: png, fullPage: true, timeout: 15000 });
			leg.artifacts.push(png);
		} catch (e) {
			leg.notes[`screenshot_error_${idx}`] = String(e.message || e).slice(0, 200);
		}
		try {
			const htmlPath = `${base}.html`;
			const html = await p.content();
			fs.writeFileSync(htmlPath, html);
			leg.artifacts.push(htmlPath);
			leg.notes[`last_url_${idx}`] = p.url();
		} catch {}
	}
}

async function closeLegPages(leg) {
	for (const p of Array.from(leg.pages)) {
		try { if (!p.isClosed()) await p.close({ runBeforeUnload: false }); } catch {}
	}
	leg.pages.clear();
}

function check(leg, name, cond, detail = undefined) {
	const ok = Boolean(cond);
	leg.checks[name] = ok;
	if (!ok) leg.failures[name] = detail === undefined ? 'condition false' : snippet(detail, 3000);
	if (!ok) log(`  FAIL [${leg.key}] ${name}: ${snippet(detail, 400)}`);
	return ok;
}

async function loginViaForm(page, loginUrl, username = ADMIN_USER, password = ADMIN_PASS) {
	await page.goto(loginUrl, { waitUntil: 'domcontentloaded' });
	if (await page.locator('#user_login').isVisible().catch(() => false)) {
		await page.fill('#user_login', username);
		await page.fill('#user_pass', password);
		await Promise.all([
			page.waitForNavigation({ timeout: 60000 }).catch(() => {}),
			page.click('#wp-submit'),
		]);
		await sleep(400);
	}
}

function addLocalWpFormFormCheckResult() { return null; }

async function assertDebugLogClean(leg, readDebugLog, label) {
	const probs = extractDebugProblems(readDebugLog());
	for (const p of probs) if (!leg.debugIssues.includes(p)) leg.debugIssues.push(p);
	check(leg, `phpDebugLogZeroWarningsFatalsNotices_${label}`, probs.length === 0, probs.slice(0, 8));
}

async function dismissEditorModals(page) {
	try {
		await page.evaluate(() => {
			try {
				if (window.wp && wp.data && wp.data.dispatch && wp.data.dispatch('core/preferences')) {
					wp.data.dispatch('core/preferences').set('core/edit-post', 'welcomeGuide', false);
					wp.data.dispatch('core/preferences').set('core/edit-post', 'showBlockBreadcrumbs', true);
				}
			} catch (e) {}
		});
	} catch {}
	for (const sel of ['.components-modal__frame button[aria-label="Close"]', '.edit-post-welcome-guide button[aria-label="Close"]']) {
		try {
			const b = page.locator(sel).first();
			if (await b.isVisible({ timeout: 500 }).catch(() => false)) await b.click({ timeout: 2000 }).catch(() => {});
		} catch {}
	}
}

async function openPostEditor(page, editUrl) {
	await page.goto(editUrl, { waitUntil: 'domcontentloaded' });
	await page.locator('#wpbody-content').waitFor({ state: 'attached', timeout: 45000 });
	await sleep(800);
	await dismissEditorModals(page);
}

// Clicks a button wired via HTML5 `form="<id>"` to an external form posting to admin-post.php.
// Uses a real Playwright click when visible, falling back to DOM click only if the block editor
// keeps the classic metabox collapsed/hidden. Records the actual POST request URL/body.
async function clickExternalMetaboxFormButton(page, formId) {
	await page.locator('#sagnis-multilingual-translations').waitFor({ state: 'attached', timeout: 60000 });
	const mb = page.locator('#sagnis-multilingual-translations');
	const btn = page.locator(`button[form="${formId}"]`).first();
	await btn.waitFor({ state: 'attached', timeout: 45000 });

	// If classic metabox container is closed, open via its header toggle.
	const isMbVisible = await mb.isVisible().catch(() => false);
	if (!isMbVisible) {
		const headerBtn = mb.locator('.postbox-header .handlediv, .postbox-header button, .handlediv').first();
		if (await headerBtn.count() && await headerBtn.isVisible().catch(() => false)) {
			await headerBtn.click({ timeout: 3000 }).catch(() => {});
		}
	}
	try { await btn.scrollIntoViewIfNeeded({ timeout: 5000 }); } catch {}

	let adminPostReq = null;
	const onReq = (r) => {
		try {
			if (!adminPostReq && r.method() === 'POST' && new URL(r.url()).pathname.endsWith('/admin-post.php')) adminPostReq = r;
		} catch {}
	};
	page.on('request', onReq);
	let clickMode = 'playwright';
	try {
		try {
			await btn.click({ timeout: 10000 });
		} catch (e) {
			for (let i = 0; i < 25 && !adminPostReq; i++) await sleep(200);
			if (!adminPostReq) {
				clickMode = 'dom-fallback';
				await page.evaluate((fid) => {
					const b = document.querySelector(`button[form="${fid}"]`);
					if (b) b.click();
				}, formId);
			}
		}
		const reqDeadline = Date.now() + 60000;
		while (!adminPostReq && Date.now() < reqDeadline) await sleep(150);
		if (!adminPostReq) throw new Error(`No POST request to admin-post.php observed after clicking form=${formId} (mode=${clickMode})`);
		// Waiting for the admin-post.php response guarantees server DB writes committed before assertions.
		await Promise.race([
			adminPostReq.response().catch(() => null),
			sleep(30000),
		]);
		await page.waitForLoadState('domcontentloaded', { timeout: 60000 }).catch(() => {});
		await sleep(600);
	} finally {
		page.off('request', onReq);
	}
	return {
		clickedForm: formId,
		clickMode,
		adminPostUrl: adminPostReq ? adminPostReq.url() : '',
		adminPostBody: adminPostReq ? (adminPostReq.postData() || '') : '',
		landedUrl: page.url(),
	};
}

async function pollPostOnBlog(env, blogId, postId, predicate, timeoutMs = 60000, label = 'pollPost') {
	const deadline = Date.now() + timeoutMs;
	let last = null;
	while (Date.now() < deadline) {
		const res = await env.runProbe('inspect_post', { blog_id: blogId, post_id: postId });
		last = res.post || null;
		if (last && predicate(last)) return last;
		await sleep(1200);
	}
	throw new Error(`${label} timed out on blog ${blogId} post ${postId}: ${snippet(last, 1200)}`);
}

async function publishBlockPostViaUi(page, titleText, contentText) {
	// Block themes (Twenty Twenty-Five) use the iframed block editor canvas.
	await page.locator('iframe[name="editor-canvas"]').waitFor({ state: 'attached', timeout: 30000 }).catch(() => {});
	const inIframe = (await page.locator('iframe[name="editor-canvas"]').count()) > 0;
	const scope = inIframe ? page.frameLocator('iframe[name="editor-canvas"]') : page;

	const titleLoc = scope.locator('h1.wp-block-post-title[contenteditable="true"], h1[contenteditable="true"][aria-label], #post-title-0, #title').first();
	await titleLoc.waitFor({ state: 'visible', timeout: 45000 });
	await titleLoc.click({ timeout: 15000 });
	try { await titleLoc.fill(titleText, { timeout: 15000 }); }
	catch {
		await page.keyboard.press(process.platform === 'darwin' ? 'Meta+A' : 'Control+A');
		await page.keyboard.type(titleText);
	}

	if (contentText) {
		const paraLoc = scope.locator('[data-type="core/paragraph"] [contenteditable="true"], .wp-block-paragraph[contenteditable="true"], p.block-editor-rich-text__editable').first();
		if (await paraLoc.isVisible({ timeout: 10000 }).catch(() => false)) {
			await paraLoc.click({ timeout: 15000 });
			try { await paraLoc.fill(contentText, { timeout: 15000 }); }
			catch {
				await page.keyboard.press(process.platform === 'darwin' ? 'Meta+A' : 'Control+A');
				await page.keyboard.type(contentText);
			}
		} else {
			// Press End/Enter from title to create a paragraph block if none exists yet.
			await titleLoc.click({ timeout: 10000 });
			await page.keyboard.press('End');
			await page.keyboard.press('Enter');
			await page.keyboard.type(contentText);
		}
	}
	await sleep(800);

	// Click header Publish toggle, then confirm Publish in pre-publish panel if shown.
	const headerToggle = page.locator('.editor-post-publish-panel__toggle').first();
	if (await headerToggle.isVisible({ timeout: 3000 }).catch(() => false)) {
		await headerToggle.click({ timeout: 15000 });
	} else {
		const pubBtn = page.getByRole('button', { name: 'Publish', exact: true }).first();
		await pubBtn.click({ timeout: 15000 });
	}
	await sleep(800);
	const confirmBtn = page.locator('.editor-post-publish-panel button.editor-post-publish-button, .editor-post-publish-panel .editor-post-publish-button').first();
	if (await confirmBtn.isVisible({ timeout: 4000 }).catch(() => false)) {
		await confirmBtn.click({ timeout: 15000 });
	}
}

function expectedRemapUuid(networkId, group, raw) {
	const h = crypto.createHash('md5').update(`sagnis-wxr-remap:${networkId}|${group}|${raw}`, 'utf8').digest('hex').split('');
	h[12] = '4';
	h[16] = '8';
	const hex = h.join('');
	return `${hex.slice(0, 8)}-${hex.slice(8, 12)}-${hex.slice(12, 16)}-${hex.slice(16, 20)}-${hex.slice(20, 32)}`;
}

async function hreflangMapOnPage(page) {
	const entries = await page.locator('link[rel="alternate"][hreflang]').evaluateAll((els) =>
		els.map((e) => ({ key: e.getAttribute('hreflang'), href: e.getAttribute('href') || e.href }))
	);
	const map = {};
	for (const e of entries) map[e.key] = new URL(e.href).href;
	return map;
}

async function canonicalInfoOnPage(page) {
	const can = await page.locator('link[rel="canonical"]').evaluateAll((els) => els.map((e) => e.getAttribute('href')));
	return { count: can.length, hrefs: can.map((h) => new URL(h).href) };
}

async function switcherInfoOnPage(page) {
	const navs = page.locator('nav.sagnis-language-switcher');
	const navCount = await navs.count();
	const firstVisible = navCount > 0 ? await navs.first().isVisible().catch(() => false) : false;
	const links = await page.locator('nav.sagnis-language-switcher a').evaluateAll((els) =>
		els.map((e) => ({ href: e.getAttribute('href'), hreflang: e.getAttribute('hreflang'), text: (e.textContent || '').trim(), ariaLabel: e.getAttribute('aria-label') }))
	);
	return { navCount, firstVisible, links };
}

async function saveSwitcherRoutingSettings(page, settingsUrl, { switcherAuto = null, fallbackMode = null } = {}) {
	const resp = await page.goto(settingsUrl, { waitUntil: 'domcontentloaded' });
	if (!resp || resp.status() !== 200) throw new Error(`Settings page returned HTTP ${resp ? resp.status() : 0}`);
	if (switcherAuto !== null) await page.selectOption('#sagnis_multilingual_switcher_auto', switcherAuto);
	if (fallbackMode !== null) await page.selectOption('#sagnis_multilingual_fallback_mode', fallbackMode);
	const form = page.locator('form', { has: page.locator('input[name="action"][value="sagnis_multilingual_switcher_settings"]') }).first();
	const [nav] = await Promise.all([
		page.waitForNavigation({ timeout: 60000, waitUntil: 'domcontentloaded' }),
		form.locator('button[type="submit"]').first().click(),
	]);
	return { status: nav ? nav.status() : 0, body: await page.locator('body').innerText() };
}

async function addLanguageViaSettingsUi(page, settingsUrl, { group = 'default', locale, topology = 'path', customValue = '', title = '' }) {
	await page.goto(settingsUrl, { waitUntil: 'domcontentloaded' });
	await page.selectOption('#sagnis-mt-add-group', group);
	await page.selectOption('#sagnis-mt-add-locale', locale);
	await page.fill('#sagnis-mt-add-locale-custom', '');
	await page.selectOption('#sagnis-mt-add-topology', topology);
	await page.fill('#sagnis-mt-add-custom-value', customValue);
	await page.fill('#sagnis-mt-add-title', title);
	const form = page.locator('form', { has: page.locator('input[name="action"][value="sagnis_multilingual_add_language"]') }).first();
	const [nav] = await Promise.all([
		page.waitForNavigation({ timeout: 300000, waitUntil: 'domcontentloaded' }),
		form.locator('button[type="submit"]').first().click({ timeout: 60000 }),
	]);
	return {
		status: nav ? nav.status() : 0,
		bodyText: await page.locator('body').innerText(),
		notices: await page.locator('.notice').allInnerTexts().catch(() => []),
		finalUrl: page.url(),
	};
}

async function toggleLanguageViaSettingsUi(page, settingsUrl, blogId, active) {
	await page.goto(settingsUrl, { waitUntil: 'domcontentloaded' });
	const form = page.locator('form', {
		has: page.locator(`input[name="action"][value="sagnis_multilingual_toggle_language"]`),
	}).filter({ has: page.locator(`input[name="blog_id"][value="${blogId}"]`) }).first();
	const submitVal = active ? '1' : '0';
	const realForm = page.locator(`form:has(input[name="action"][value="sagnis_multilingual_toggle_language"]):has(input[name="blog_id"][value="${blogId}"]):has(input[name="active"][value="${submitVal}"])`).first();
	const target = (await realForm.count()) ? realForm : form;
	const [nav] = await Promise.all([
		page.waitForNavigation({ timeout: 90000, waitUntil: 'domcontentloaded' }),
		target.locator('button[type="submit"]').first().click({ timeout: 30000 }),
	]);
	return { status: nav ? nav.status() : 0, bodyText: await page.locator('body').innerText() };
}

async function runNativeMain(eng, workRoot, runTag, browser, shared) {
	const leg = createLegTracker(`native_${eng.key}`);
	const slug = `main-${eng.key}`;
	const env = await createNativeEnv(eng, workRoot, runTag, slug, { zipFile: zipPath, installHostDomain: NETWORK_HOSTNAME });
	const port = env.httpPort;
	const origin = `http://${NETWORK_HOSTNAME}:${port}`;
	const settingsUrl = `${origin}/wp-admin/network/settings.php?page=sagnis-multilingual`;
	const hostMain = `${NETWORK_HOSTNAME}:${port}`;
	const hostFr = `fr.langtest.test:${port}`;
	const hostBrandB = `brandb.test:${port}`;
	const hostBrandBDe = `de-b.langtest.test:${port}`;

	log(`START ${leg.key} on ${origin} (${eng.image})`);
	try {
		await env.startServer();
		const inst = await env.installViaHttp(`S339 ${eng.key} Main`);
		leg.notes.install = inst;
		if (!check(leg, 'freshPackagedInstallSuccess', inst.step2_success === true, inst)) return finalizeLeg(leg, env);

		// 1. Fresh baseline checks.
		const base = (await env.runProbe('state')).state || {};
		leg.notes.baseline = base;
		check(leg, 'multisiteActiveSubdirectoryInstallFalseOnDomainWithPort', base.is_multisite === true && base.subdomain_install_const === false && base.is_subdomain_install === false && base.domain_current_site === hostMain, { domain: base.domain_current_site, expected: hostMain, sub: base.subdomain_install_const });
		check(leg, 'mainDomainAndWpBlogsDomainIncludePort', base.blogs_rows?.[0]?.domain === hostMain && base.siteurl_blog1 === origin && base.home_blog1 === origin, { rows: base.blogs_rows, home: base.home_blog1, siteurl: base.siteurl_blog1 });
		check(leg, 'width5TablePrefixesExact', base.base_prefix === 'sagnis_' && base.blog1_prefix === 'sagnis_00001_' && base.blog1_posts_table === 'sagnis_00001_posts' && env.allTables().includes('sagnis_00001_posts') && base.site_table_width === 5, { bp: base.base_prefix, p1: base.blog1_prefix, width: base.site_table_width });
		check(leg, 'baselineOneSiteAndRegistryNotPersistedAndNoLinksDdl', base.blogs_count === 1 && Number(base.blogs_table_count) === 1 && base.registry_db_row_count === 0 && base.registry_option === null && !base.links_table_exists, { count: base.blogs_count, regRows: base.registry_db_row_count, links: base.links_table_exists });
		check(leg, 'alpha10MainWplangEmptyEnglishBaseline', base.wplang_blog1 === '' || base.wplang_blog1 === false, base.wplang_blog1);
		check(leg, 'multilingualFilesPresentInPackagedZip', base.multilingual_present === true && base.multilingual_admin_present === true, { m: base.multilingual_present, a: base.multilingual_admin_present });

		// Anonymous root visit before languages provisioned + debug.log clean.
		const anonCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
		const anonPage = trackPage(leg, await anonCtx.newPage());
		const rootResp = await anonPage.goto(`${origin}/`, { waitUntil: 'domcontentloaded' });
		check(leg, 'baselineFrontEndRootBrowser200', rootResp && rootResp.status() === 200, rootResp ? rootResp.status() : 0);

		// Super-admin context via real login form.
		const adminCtx = await browser.newContext({ viewport: { width: 1360, height: 960 } });
		const adminPage = trackPage(leg, await adminCtx.newPage());
		await loginViaForm(adminPage, `${origin}/wp-login.php`);
		const netDash = await adminPage.goto(`${origin}/wp-admin/network/`, { waitUntil: 'domcontentloaded' });
		check(leg, 'superAdminLoginAndNetworkDashboard200', netDash && netDash.status() === 200 && !new URL(adminPage.url()).pathname.endsWith('/wp-login.php'), { status: netDash && netDash.status(), url: adminPage.url() });

		// Subdomain SSO cookie Domain=.langtest.test on main login.
		const adminCookies = await adminCtx.cookies(`${origin}/`);
		const authCookie = adminCookies.find((c) => c.name.startsWith('wordpress_logged_in_')) || adminCookies.find((c) => c.name.startsWith('wordpress_'));
		check(leg, 'mainHostAuthCookieDomainScopedDotLangtestTest', authCookie && authCookie.domain === '.langtest.test', authCookie ? { name: authCookie.name, domain: authCookie.domain } : adminCookies.map((c) => ({ n: c.name, d: c.domain })));

		// Network Sites count is 1 and settings page baseline renders.
		const sitesPage = await adminPage.goto(`${origin}/wp-admin/network/sites.php`, { waitUntil: 'domcontentloaded' });
		const siteRowsCount = await adminPage.locator('table.sites tbody tr, #the-list tr').count().catch(() => 0);
		check(leg, 'networkSitesTableHasOneSiteBeforeLanguages', sitesPage && sitesPage.status() === 200 && siteRowsCount === 1, { status: sitesPage && sitesPage.status(), rows: siteRowsCount });
		const mlResp = await adminPage.goto(settingsUrl, { waitUntil: 'domcontentloaded' });
		const mlText = await adminPage.locator('body').innerText();
		const nestedForms = await adminPage.evaluate(() => document.querySelectorAll('form form').length);
		check(leg, 'multilingualSettings200WithBoth336And337CardsAndZeroNestedForms', mlResp && mlResp.status() === 200 && mlText.includes('Multilingual') && mlText.includes('Add language') && mlText.includes('Front-end language switcher and fallback') && (await adminPage.locator('.sagnis-multilingual-routing-card').count()) === 1 && nestedForms === 0, { status: mlResp && mlResp.status(), nestedForms, has337: mlText.includes('Front-end language switcher and fallback') });
		await assertDebugLogClean(leg, env.readDebugLog, 'baseline');

		// 2. Language & site-group provisioning via real UI.
		const deAdd = await addLanguageViaSettingsUi(adminPage, settingsUrl, { group: 'default', locale: 'de_DE', topology: 'path' });
		const deBlogInfo = (await env.runProbe('inspect_blog', { blog_id: 2 })).blog_info || {};
		const deWpRow = deBlogInfo.wp_blogs_row || {};
		leg.notes.de_provision = { resultTextSnippet: deAdd.bodyText.slice(0, 0), wplang: deBlogInfo.WPLANG, domain: deWpRow.domain, path: deWpRow.path };
		const availAfterDe = (await env.runProbe('state')).state.available_languages || [];
		const dePackDownloaded = availAfterDe.includes('de_DE');
		leg.notes.de_pack_downloaded = dePackDownloaded;
		check(leg, 'uiProvisionGermanDeDEPathBlog2Exact', deAdd.status === 200 && deBlogInfo.WPLANG === 'de_DE' && deWpRow.path === '/de/' && deWpRow.domain === hostMain && Number(deWpRow.public) === 1 && deBlogInfo.home === `${origin}/de` && deBlogInfo.posts_count === 0, { wplang: deBlogInfo.WPLANG, row: deWpRow, home: deBlogInfo.home, posts: deBlogInfo.posts_count });
		leg.notes.de_add_notices = deAdd.notices;
		check(leg, 'uiGermanRowShowsActiveAndPackInfoAndSuccessNotice', deAdd.bodyText.includes('Language de_DE added') && deAdd.bodyText.includes('Active') && (dePackDownloaded ? deAdd.bodyText.includes('Core language pack installed') : deAdd.bodyText.includes('Core language pack')), { pack: dePackDownloaded, noticeOk: deAdd.bodyText.includes('Language de_DE added'), notices: deAdd.notices, finalUrl: deAdd.finalUrl });
		check(leg, 'languageThemeInheritedAndStylesheetAllowed', deBlogInfo.template === base.template_blog1 && deBlogInfo.stylesheet === base.stylesheet_blog1, { t: deBlogInfo.template, bt: base.template_blog1 });

		const frAdd = await addLanguageViaSettingsUi(adminPage, settingsUrl, { group: 'default', locale: 'fr_FR', topology: 'subdomain', customValue: 'fr' });
		const frBlogInfo = (await env.runProbe('inspect_blog', { blog_id: 3 })).blog_info || {};
		const frWpRow = frBlogInfo.wp_blogs_row || {};
		leg.notes.fr_wp_row = frWpRow;
		check(leg, 'uiProvisionFrenchSubdomainBlog3WithPortDomainAndFrWplang', frAdd.status === 200 && !frAdd.bodyText.includes('That language already exists') && frBlogInfo.WPLANG === 'fr_FR' && frWpRow.domain === hostFr && frWpRow.path === '/' && frBlogInfo.home === `http://${hostFr}`, { wplang: frBlogInfo.WPLANG, row: frWpRow, home: frBlogInfo.home });

		const frFrontResolve = await env.frontInfo('/', hostFr);
		check(leg, 'subdomainFrenchHostResolvesBlog3FrFrLocaleInBrowserServerProbe', frFrontResolve.status === 200 && frFrontResolve.json?.blog_id === 3 && frFrontResolve.json?.locale === 'fr_FR', frFrontResolve.json || frFrontResolve);

		// Duplicate locale within group blocked cleanly with clear message and no new blog.
		const dupAdd = await addLanguageViaSettingsUi(adminPage, settingsUrl, { group: 'default', locale: 'de_DE', topology: 'path' });
		const afterDupState = (await env.runProbe('state')).state;
		check(leg, 'duplicateLocaleInSameGroupBlockedWithNoticeAndNoNewBlog', dupAdd.bodyText.includes('already exists in the selected site group') && afterDupState.blogs_count === 3, { blogs: afterDupState.blogs_count, snippet: dupAdd.bodyText.slice(0, 500) });

		// Add site group Brand B and two languages sharing en_US and de_DE with group A.
		await adminPage.goto(settingsUrl, { waitUntil: 'domcontentloaded' });
		await adminPage.fill('#sagnis-mt-new-group-label', 'Brand B');
		await adminPage.fill('#sagnis-mt-new-group-slug', 'brand-b');
		const groupForm = adminPage.locator('form', { has: adminPage.locator('input[name="action"][value="sagnis_multilingual_create_group"]') }).first();
		await Promise.all([
			adminPage.waitForNavigation({ timeout: 60000, waitUntil: 'domcontentloaded' }),
			groupForm.locator('button[type="submit"]').first().click(),
		]);
		const groupOptions = await adminPage.locator('#sagnis-mt-add-group option').evaluateAll((els) => els.map((e) => e.value));
		check(leg, 'uiCreateSiteGroupBrandBAddedToGroupSelect', groupOptions.includes('brand-b'), groupOptions);

		const bEnAdd = await addLanguageViaSettingsUi(adminPage, settingsUrl, { group: 'brand-b', locale: 'en_US', topology: 'domain', customValue: hostBrandB });
		const bDeAdd = await addLanguageViaSettingsUi(adminPage, settingsUrl, { group: 'brand-b', locale: 'de_DE', topology: 'subdomain', customValue: 'de-b' });
		const brandBState = (await env.runProbe('state')).state;
		const bEnRow = brandBState.blogs_rows.find((r) => r.domain === hostBrandB);
		const bDeRow = brandBState.blogs_rows.find((r) => r.domain === hostBrandBDe);
		const bEnId = bEnRow ? Number(bEnRow.blog_id) : 0;
		const bDeId = bDeRow ? Number(bDeRow.blog_id) : 0;
		const deId = Number(deWpRow.blog_id), frId = Number(frWpRow.blog_id);
		leg.notes.blog_ids = { en: 1, de: deId, fr: frId, brandBEn: bEnId, brandBDe: bDeId };

		check(leg, 'brandBGroupHasEnUsAndDeDeOnCustomAndSubdomainTopologies', bEnAdd.status === 200 && bDeAdd.status === 200 && bEnId > frId && bDeId > bEnId && Boolean(bDeRow) && brandBState.blogs_count === 5, { bEnId, bDeId, count: brandBState.blogs_count, enRow: bEnRow, deRow: bDeRow, enNotices: bEnAdd.notices, deNotices: bDeAdd.notices });
		const bEnInfo = (await env.runProbe('inspect_blog', { blog_id: bEnId })).blog_info || {};
		const bDeInfo = (await env.runProbe('inspect_blog', { blog_id: bDeId })).blog_info || {};
		check(leg, 'brandBEnglishCustomDomainRowAndHomeAndWplangExact', bEnInfo.home === `http://${hostBrandB}` && (bEnInfo.WPLANG === '' || bEnInfo.WPLANG === false) && bEnRow.path === '/', { home: bEnInfo.home, wplang: bEnInfo.WPLANG, row: bEnRow });
		check(leg, 'brandBGermanSubdomainRowAndHomeAndWplangExact', bDeInfo.home === `http://${hostBrandBDe}` && bDeInfo.WPLANG === 'de_DE' && bDeRow.path === '/', { home: bDeInfo.home, wplang: bDeInfo.WPLANG, row: bDeRow });

		// Verify brandB.test domain custom host resolves Brand B English blog (never main blog!) via browser and probe.
		const bEnResolve = await env.frontInfo('/', hostBrandB);
		check(leg, 'brandBCustomDomainHostWithPortResolvesBrandBBlogNotMainBlog', bEnResolve.status === 200 && bEnResolve.json?.blog_id === bEnId && bEnResolve.json?.blog_id !== 1 && bEnResolve.json?.locale === 'en_US', bEnResolve.json || bEnResolve);
		const bDeResolve = await env.frontInfo('/', hostBrandBDe);
		check(leg, 'brandBSubdomainHostWithPortResolvesBrandBGermanBlog', bDeResolve.status === 200 && bDeResolve.json?.blog_id === bDeId && bDeResolve.json?.locale === 'de_DE', bDeResolve.json || bDeResolve);

		// Subdomain SSO cross-host admin dashboard access on fr.langtest.test WITHOUT re-login + Brand B host-only cookie.
		const frAdminResp = await adminPage.goto(`http://${hostFr}/wp-admin/`, { waitUntil: 'domcontentloaded' });
		check(leg, 'subdomainCookieSsoAdminDashboardOnFrenchHost200WithoutLoginForm', frAdminResp && frAdminResp.status() === 200 && !adminPage.url().includes('wp-login.php') && (await adminPage.locator('#wpbody').isVisible().catch(() => false)), { url: adminPage.url(), status: frAdminResp && frAdminResp.status() });

		const customCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
		const customPage = trackPage(leg, await customCtx.newPage());
		await loginViaForm(customPage, `http://${hostBrandB}/wp-login.php`);
		const customCookies = await customCtx.cookies(`http://${hostBrandB}/`);
		const customAuth = customCookies.find((c) => c.name.startsWith('wordpress_logged_in_')) || customCookies.find((c) => c.name.startsWith('wordpress_'));
		check(leg, 'customDomainLoginCookieIsHostOnlyWithoutLeadingDotDomain', customAuth && customAuth.domain === 'brandb.test', customAuth ? { domain: customAuth.domain } : customCookies.map((c) => c.domain));
		await customCtx.close();
		await assertDebugLogClean(leg, env.readDebugLog, 'provisioning');

		// Seed Brand B linked published pair so Brand B cross-group SEO checks run on linked posts.
		const bEnSeed = (await env.runProbe('seed_post', { blog_id: bEnId, title: 'Brand B Enterprise Guide', content: '<p>Brand B English exclusive content marker.</p>', status: 'publish', post_author: 1 })).seeded;
		const bDeSeed = (await env.runProbe('seed_post', { blog_id: bDeId, title: 'Brand B Deutsche Ausgabe', content: '<p>Brand B deutscher Inhalt Markierung.</p>', status: 'publish', post_author: 1, date: '2026-03-16 11:00:00' })).seeded;
		const bLink = (await env.runProbe('link_into_cluster', { blog_a: bEnId, post_a: bEnSeed.post_id, blog_b: bDeId, post_b: bDeSeed.post_id })).link_result;
		check(leg, 'brandBPairLinkedInBrandBGroupOnly', !bLink.result?.wp_error && bLink.result?.group_uuid, bLink);

		// Cross-group programmatic link rejection on real native DB.
		const enOnlyTitle = 'English-only field notes (untranslated)';
		const enOnlySeed = (await env.runProbe('seed_post', { blog_id: 1, title: enOnlyTitle, content: '<p>English-only body must never appear in German listings.</p>', status: 'publish', post_author: 1 })).seeded;
		const crossGuard = (await env.runProbe('link_into_cluster', { blog_a: 1, post_a: enOnlySeed.post_id, blog_b: bEnId, post_b: bEnSeed.post_id })).link_result;
		const linkCountSql = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_translation_links`')[0].c);
		check(leg, 'crossGroupLinkIntoClusterRejectedOnNativeDbWithExactCodeAndZeroRowsAdded', crossGuard.result?.wp_error === 'sagnis_multilingual_cross_group_forbidden' && crossGuard.before === crossGuard.after && linkCountSql === 2, crossGuard);

		// 3. Non-super-admin editor1 flow on block editor.
		const editorPass = 'EditorPass-12345678';
		const createEd = await env.runProbe('create_user', { login: 'editor1', password: editorPass, email: 'editor1@example.test', role: 'editor', blog_id: 1 });
		const editorUid = Number(createEd.user_id);
		const memBefore = (await env.runProbe('user_membership', { user_id: editorUid })).membership || {};
		check(leg, 'editor1CreatedWithRoleEditorOnlyOnBlog1BeforeDuplicate', editorUid > 1 && memBefore.is_super_admin === false && memBefore.blogs && Object.keys(memBefore.blogs).join(',') === '1' && memBefore.blogs['1'] === 'editor', memBefore);

		const enSourceTitle = 'Hello Alpha 11 — "quotes" \\ ąžuolė';
		const enSourceContent = '<p>Original English body with "quotes", \\ backslash and ąžuolė markers.</p>';
		const enSeed = (await env.runProbe('seed_post', { blog_id: 1, title: enSourceTitle, content: enSourceContent, status: 'publish', post_author: editorUid, date: '2026-03-14 10:00:00' })).seeded;
		const enPostId = Number(enSeed.post_id);
		const enPermalink = enSeed.permalink;
		check(leg, 'englishSourcePostSeededExactWithAuthorEditor1', enPostId > 0 && enSeed.post_title === enSourceTitle && enSeed.post_author === editorUid && enPermalink.startsWith(`${origin}/`), enSeed);

		const edCtx = await browser.newContext({ viewport: { width: 1360, height: 960 } });
		const edPage = trackPage(leg, await edCtx.newPage());
		await loginViaForm(edPage, `${origin}/wp-login.php`, 'editor1', editorPass);
		const enEditorUrl = `${origin}/wp-admin/post.php?post=${enPostId}&action=edit`;
		await openPostEditor(edPage, enEditorUrl);
		const enMbCount = await edPage.locator('#sagnis-multilingual-translations').count();
		const nestedPostForms = await edPage.evaluate(() => document.querySelectorAll('form form').length).catch(() => -1);
		check(leg, 'blockEditorRendersTranslationsMetaboxWithoutNestedForms', enMbCount === 1 && nestedPostForms === 0, { count: enMbCount, nested: nestedPostForms });

		const dupRes = await clickExternalMetaboxFormButton(edPage, `sagnis-mt-duplicate-${enPostId}-${deId}`);
		leg.notes.editor_duplicate = dupRes;
		const dupUrlObj = new URL(dupRes.landedUrl);
		const deNewPostId = Number(dupUrlObj.searchParams.get('post') || 0);
		check(leg, 'blockEditorDuplicatePostsToAdminPostPhpNotPostPhp', new URL(dupRes.adminPostUrl || 'http://invalid/').pathname.endsWith('/admin-post.php') && !new URL(dupRes.adminPostUrl || 'http://invalid/').pathname.endsWith('/post.php') && dupRes.adminPostBody.includes('action=sagnis_multilingual_create_translation') && dupRes.adminPostBody.includes('mode=duplicate'), dupRes);
		check(leg, 'duplicateLandsOnGermanBlogEditorUrlWithNewDraftId', dupUrlObj.host === hostMain && dupUrlObj.pathname === '/de/wp-admin/post.php' && deNewPostId > 0 && dupUrlObj.searchParams.get('action') === 'edit', dupRes.landedUrl);

		const deDraft = (await env.runProbe('inspect_post', { blog_id: deId, post_id: deNewPostId })).post;
		const memAfterDup = (await env.runProbe('user_membership', { user_id: editorUid })).membership || {};
		check(leg, 'duplicateTargetDraftStatusAuthorPreservedAndContentCopied', deDraft && deDraft.post_status === 'draft' && deDraft.post_author === editorUid && deDraft.post_content === enSourceContent, deDraft && { status: deDraft.post_status, author: deDraft.post_author, content: deDraft.post_content });
		check(leg, 'editor1AutoMemberOfBlog2AsEditorNeverAdminNorSuperAdmin', memAfterDup.blogs && memAfterDup.blogs[String(deId)] === 'editor' && memAfterDup.blogs['1'] === 'editor' && memAfterDup.is_super_admin === false, memAfterDup);

		// Edit title/content via real German editor UI and click Publish.
		await edPage.waitForLoadState('load', { timeout: 60000 }).catch(() => {});
		await dismissEditorModals(edPage);
		const deTitleText = 'Hallo Alpha 11 — Deutsche Ausgabe März';
		const deContentText = 'Deutscher übersetzter Text mit Umlauten äöü und März-Monatsname.';
		try {
			await publishBlockPostViaUi(edPage, deTitleText, deContentText);
			const publishedDe = await pollPostOnBlog(env, deId, deNewPostId, (p) => p.post_status === 'publish', 45000, 'German block UI publish');
			const contentOk = publishedDe.post_content.includes('Deutscher') || publishedDe.post_content.includes('März') || publishedDe.post_content.includes(deContentText.slice(0, 20));
			check(leg, 'germanPostPublishedViaRealBlockEditorPublishButtonWithGermanContent', publishedDe.post_status === 'publish' && contentOk, { status: publishedDe.post_status, title: publishedDe.post_title, content: publishedDe.post_content.slice(0, 300) });
			leg.notes.de_translated_title = publishedDe.post_title;
		} catch (e) {
			const cur = (await env.runProbe('inspect_post', { blog_id: deId, post_id: deNewPostId })).post;
			// One retry on pre-publish panel button if still draft.
			try {
				const b = edPage.locator('button.editor-post-publish-button').last();
				if (await b.isVisible({ timeout: 2000 }).catch(() => false)) await b.click({ timeout: 10000 });
				const p2 = await pollPostOnBlog(env, deId, deNewPostId, (x) => x.post_status === 'publish', 20000, 'German block UI publish retry');
				check(leg, 'germanPostPublishedViaRealBlockEditorPublishButtonWithGermanContent', p2.post_status === 'publish' && (p2.post_content.includes('Deutscher') || p2.post_title.includes('Deutsche')), { retry: true, title: p2.post_title, content: p2.post_content.slice(0, 300) });
				leg.notes.de_translated_title = p2.post_title;
			} catch (e2) {
				check(leg, 'germanPostPublishedViaRealBlockEditorPublishButtonWithGermanContent', false, { firstErr: String(e.message || e), secondErr: String(e2.message || e2), dbStatus: cur && cur.post_status });
				// Ensure German post is published for downstream SEO assertions.
				await env.runProbe('update_post', { blog_id: deId, post_id: deNewPostId, post_title: deTitleText, post_content: `<p>${deContentText}</p>`, post_status: 'publish' });
			}
		}
		const dePostNow = (await env.runProbe('inspect_post', { blog_id: deId, post_id: deNewPostId })).post;
		leg.notes.de_post = dePostNow;
		const dePermalink = dePostNow.permalink;

		// Return to English editor to verify metabox shows German Published and perform Create + Unlink on French.
		await openPostEditor(edPage, enEditorUrl);
		const mbTextAfterPub = await edPage.locator('#sagnis-multilingual-translations').innerText().catch(() => '');
		check(leg, 'englishEditorMetaboxShowsGermanPublishedStatusAfterPublish', mbTextAfterPub.includes('de_DE') && mbTextAfterPub.includes('Publish'), mbTextAfterPub.slice(0, 600));

		const createFrRes = await clickExternalMetaboxFormButton(edPage, `sagnis-mt-create-${enPostId}-${frId}`);
		const frUrlObj = new URL(createFrRes.landedUrl);
		const frCreatedId = Number(frUrlObj.searchParams.get('post') || 0);
		check(leg, 'createTranslationPostsAdminPostAndLandsOnFrenchSubdomainEditorViaSsoCookie', new URL(createFrRes.adminPostUrl || 'http://invalid/').pathname.endsWith('/admin-post.php') && createFrRes.adminPostBody.includes('mode=create') && frUrlObj.host === hostFr && frUrlObj.pathname === '/wp-admin/post.php' && frCreatedId > 0, createFrRes);
		const frDraftPost = (await env.runProbe('inspect_post', { blog_id: frId, post_id: frCreatedId })).post;
		check(leg, 'frenchCreateDraftEmptyContentLinkedManualProvenanceNull', frDraftPost && frDraftPost.post_status === 'draft' && frDraftPost.post_content === '' && frDraftPost.link_row && frDraftPost.link_row.link_mode === 'manual' && (frDraftPost.link_row.source_blog_id === null || frDraftPost.link_row.source_blog_id === '') && (frDraftPost.link_row.source_post_id === null || frDraftPost.link_row.source_post_id === ''), frDraftPost);

		// Unlink the French draft via real UI on source post (leaves 2-member cluster EN+DE; then check singleton separately via a fresh pair).
		await openPostEditor(edPage, enEditorUrl);
		const unlinkFrRes = await clickExternalMetaboxFormButton(edPage, `sagnis-mt-unlink-${enPostId}-${frId}`);
		const afterUnlinkFr = (await env.runProbe('inspect_post', { blog_id: frId, post_id: frCreatedId })).post;
		const enSnapAfterUnlink = (await env.runProbe('blog_snapshot', { blog_id: 1 })).snapshot;
		const enItemSnap = enSnapAfterUnlink.posts.find((x) => x.ID === enPostId) || {};
		check(leg, 'editorUnlinkViaBrowserRemovesTargetLinkAndMirrorKeepsPostsAndExact1to1Invariant', unlinkFrRes.adminPostBody.includes('action=sagnis_multilingual_unlink_translation') && new URL(unlinkFrRes.landedUrl).pathname === '/wp-admin/post.php' && afterUnlinkFr && afterUnlinkFr.post_status === 'draft' && afterUnlinkFr.link_row === null && afterUnlinkFr.mirror_values.length === 0 && enItemSnap.link_uuid && JSON.stringify(enItemSnap.mirror_values) === JSON.stringify([enItemSnap.link_uuid]), { unlinkUrl: unlinkFrRes.landedUrl, frRow: afterUnlinkFr && afterUnlinkFr.link_row, enMirror: enItemSnap.mirror_values });

		// Prepare published French translation linked to cluster via Duplicate from source on English post (clean linked trio for SEO).
		// Use a fresh French post via UI Duplicate now that French blog is active and unlinked.
		const dupFrRes = await clickExternalMetaboxFormButton(edPage, `sagnis-mt-duplicate-${enPostId}-${frId}`);
		const frDupId = Number(new URL(dupFrRes.landedUrl).searchParams.get('post') || 0);
		if (frDupId > 0) {
			await env.runProbe('update_post', { blog_id: frId, post_id: frDupId, post_title: 'Bonjour Alpha 11 — Édition française', post_content: '<p>Contenu français original avec accents àéè.</p>', post_status: 'publish' });
		}
		const frPublished = frDupId > 0 ? (await env.runProbe('inspect_post', { blog_id: frId, post_id: frDupId })).post : null;
		const frPermalink = frPublished ? frPublished.permalink : '';
		check(leg, 'frenchLinkedPublishedCounterpartReady', Boolean(frPublished) && frPublished.post_status === 'publish' && Boolean(frPermalink) && frPermalink.startsWith(`http://${hostFr}/`), frPublished && { id: frPublished.ID, url: frPermalink, status: frPublished.status });

		// Also test inert 2-member singleton unlink invariant via admin service-linked fresh pair (real Unlink UI on a pair, after pair-specific SEO checks).
		// Use `book` CPT below for classic Unlink/singleton or keep explicit check after Brand B SEO checks. Let's verify singleton on French unlinked draft via probe link/unlink service? Already tested Unlink on pair above left 2 linked (not singleton) — test singleton explicitly on two fresh unlinked posts via UI classic `book` below.

		await closeLegPages({ pages: new Set([edPage]) });
		await edCtx.close().catch(() => {});

		// 4. Classic editor `book` CPT coverage via real UI (Duplicate + Link existing + Unlink singleton).
		const bookEnSeed = (await env.runProbe('seed_post', { blog_id: 1, title: 'Alpha 11 Classic Book', content: '<p>Classic book body content.</p>', status: 'publish', post_type: 'book', post_author: 1 })).seeded;
		const bookEnId = Number(bookEnSeed.post_id);
		const bookExistingDeSeed = (await env.runProbe('seed_post', { blog_id: deId, title: 'Vorhandenes Deutsches Buch', content: '<p>Vorhandener deutscher Buchinhalt.</p>', status: 'publish', post_type: 'book', post_author: 1 })).seeded;
		const bookExistingDeId = Number(bookExistingDeSeed.post_id);

		await openPostEditor(adminPage, `${origin}/wp-admin/post.php?post=${bookEnId}&action=edit`);
		const classicTitleVisible = await adminPage.locator('#title').isVisible({ timeout: 20000 }).catch(() => false);
		const classicContentAttached = (await adminPage.locator('#content').count()) === 1;
		const classicCanvasVisible = (await adminPage.locator('#postdivrich').isVisible().catch(() => false)) || (await adminPage.locator('#postdiv').isVisible().catch(() => false));
		const bookNestedForms = await adminPage.evaluate(() => ({ total: document.querySelectorAll('form form').length, insideMb: document.querySelectorAll('#sagnis-multilingual-translations form').length })).catch(() => ({ total: -1, insideMb: -1 }));
		check(leg, 'bookCptOpensClassicEditorWithVisibleTitleContentAndZeroNestedForms', classicTitleVisible && classicContentAttached && classicCanvasVisible && bookNestedForms.total === 0 && bookNestedForms.insideMb === 0, { classicTitleVisible, classicContentAttached, classicCanvasVisible, bookNestedForms });

		// First link existing via <select> candidate dropdown on classic metabox -> covers Link existing UI.
		const selSel = `#sagnis-mt-sel-${deId}[form="sagnis-mt-link_existing-${bookEnId}-${deId}"]`;
		await adminPage.selectOption(selSel, String(bookExistingDeId));
		const linkBookRes = await clickExternalMetaboxFormButton(adminPage, `sagnis-mt-link_existing-${bookEnId}-${deId}`);
		const bookLinkedInfo = (await env.runProbe('inspect_post', { blog_id: 1, post_id: bookEnId })).post;
		check(leg, 'classicBookLinkExistingSelectSubmitsAdminPostAndLinksExistingPostsUnmodified', linkBookRes.adminPostBody.includes('action=sagnis_multilingual_link_existing') && bookLinkedInfo && bookLinkedInfo.link_uuid && bookLinkedInfo.translations_all[String(deId)]?.post_id === bookExistingDeId && bookLinkedInfo.post_status === 'publish' && bookLinkedInfo.post_title === 'Alpha 11 Classic Book', { link: linkBookRes, info: bookLinkedInfo });

		// Now Unlink from classic metabox on 2-member cluster -> remaining singleton row with exact 1:1 mirror!
		const unlinkBookRes = await clickExternalMetaboxFormButton(adminPage, `sagnis-mt-unlink-${bookEnId}-${deId}`);
		const bookEnAfterUnlink = (await env.runProbe('inspect_post', { blog_id: 1, post_id: bookEnId })).post;
		const bookDeAfterUnlink = (await env.runProbe('inspect_post', { blog_id: deId, post_id: bookExistingDeId })).post;
		check(leg, 'classicUnlinkTwoMemberLeavesInertSingletonWithExact1to1MirrorAndBothPostsIntact', unlinkBookRes.adminPostBody.includes('action=sagnis_multilingual_unlink_translation') && bookEnAfterUnlink && bookEnAfterUnlink.link_row && JSON.stringify(bookEnAfterUnlink.mirror_values) === JSON.stringify([bookEnAfterUnlink.link_row.group_uuid]) && bookEnAfterUnlink.translations_all && Object.keys(bookEnAfterUnlink.translations_all).length === 0 && bookDeAfterUnlink && bookDeAfterUnlink.link_row === null && bookDeAfterUnlink.mirror_values.length === 0 && bookDeAfterUnlink.post_status === 'publish', { en: bookEnAfterUnlink && { lr: bookEnAfterUnlink.link_row, m: bookEnAfterUnlink.mirror_values }, de: bookDeAfterUnlink && { lr: bookDeAfterUnlink.link_row, m: bookDeAfterUnlink.mirror_values } });

		// Duplicate from source in classic metabox -> POST admin-post.php, lands on /de/wp-admin/post.php classic target editor.
		const dupBookRes = await clickExternalMetaboxFormButton(adminPage, `sagnis-mt-duplicate-${bookEnId}-${deId}`);
		const dupBookUrl = new URL(dupBookRes.landedUrl);
		const dupBookId = Number(dupBookUrl.searchParams.get('post') || 0);
		await adminPage.waitForSelector('#title', { state: 'visible', timeout: 30000 }).catch(() => {});
		const dupBookTitleVal = await adminPage.locator('#title').inputValue().catch(() => '');
		const dupBookInfo = (await env.runProbe('inspect_post', { blog_id: deId, post_id: dupBookId })).post;
		check(leg, 'classicBookDuplicateSubmitsAdminPostBypassingPostFormLandsTargetClassicEditor', dupBookRes.adminPostUrl.includes('/admin-post.php') && dupBookRes.adminPostBody.includes('mode=duplicate') && dupBookUrl.pathname === '/de/wp-admin/post.php' && dupBookId > 0 && dupBookTitleVal === 'Alpha 11 Classic Book' && dupBookInfo && dupBookInfo.post_type === 'book' && dupBookInfo.post_status === 'draft', { res: dupBookRes, titleVal: dupBookTitleVal, info: dupBookInfo });

		// Global postmeta <-> link table invariant after all browser editor operations.
		const invRes = await env.runProbe('global_mirror_invariant');
		check(leg, 'globalPostmetaMirrorAndLinkTableExact1to1InvariantAfterAllEditorActions', Array.isArray(invRes.invariant_errors) && invRes.invariant_errors.length === 0, invRes.invariant_errors);
		await assertDebugLogClean(leg, env.readDebugLog, 'editorFlows');

		// 5. Front-end SEO, locale, canonical, switcher, group isolation in anonymous Chromium.
		const enHref = new URL(enPermalink).href;
		const deHref = new URL(dePermalink).href;
		const frHref = new URL(frPermalink).href;
		const expectedGroupAMap = { 'en-US': enHref, 'de-DE': deHref, 'fr-FR': frHref, 'x-default': enHref };

		const trioUrls = [enHref, deHref, frHref];
		const expectedLangPrefixes = ['en', 'de', 'fr'];
		const expectedBodies = [enSourceContent.replace(/<[^>]+>/g, '').slice(0, 25), 'Deutscher', 'Contenu français'];
		for (let i = 0; i < trioUrls.length; i++) {
			const resp = await anonPage.goto(trioUrls[i], { waitUntil: 'domcontentloaded' });
			const htmlLang = (await anonPage.locator('html').getAttribute('lang')) || '';
			const bodyText = await anonPage.locator('body').innerText();
			const hl = await hreflangMapOnPage(anonPage);
			const can = await canonicalInfoOnPage(anonPage);
			const sw = await switcherInfoOnPage(anonPage);
			const robots = await anonPage.locator('meta[name="robots"]').getAttribute('content').catch(() => '');
			const expectedOwnHref = new URL(trioUrls[i]).href;
			check(leg, `linkedPage${i}Http200OwnCanonicalNoNoindexAndHtmlLang`, resp && resp.status() === 200 && htmlLang.startsWith(expectedLangPrefixes[i]) && can.count === 1 && can.hrefs[0] === expectedOwnHref && !String(robots || '').toLowerCase().includes('noindex'), { status: resp && resp.status(), lang: htmlLang, canonical: can, robots });
			check(leg, `linkedPage${i}ExpectedLanguageBodyContent`, bodyText.includes(expectedBodies[i]) || (await anonPage.content()).includes(expectedBodies[i]), { bodySnippet: bodyText.slice(0, 300) });
			const hlKeysSorted = Object.keys(hl).sort();
			check(leg, `linkedPage${i}ReciprocalHreflangExactGroupSetAndXDefault`, JSON.stringify(hlKeysSorted) === JSON.stringify(['de-DE', 'en-US', 'fr-FR', 'x-default']) && hl['en-US'] === expectedGroupAMap['en-US'] && hl['de-DE'] === expectedGroupAMap['de-DE'] && hl['fr-FR'] === expectedGroupAMap['fr-FR'] && hl['x-default'] === enHref, hl);
			const swHrefs = sw.links.map((l) => ({ ...l, url: new URL(l.href).href, host: new URL(l.href).host }));
			check(leg, `linkedPage${i}SwitcherFooterAbsoluteUrlsExactGroupHostsNoCrossGroup`, sw.navCount === 1 && sw.firstVisible && sw.links.length === 3 && sw.links.every((l) => l.text.length > 0 && l.href.startsWith('http://')) && swHrefs.every((l) => [hostMain, hostFr].includes(l.host)), { navCount: sw.navCount, links: sw.links });
		}

		// Keyboard accessibility: Tab reaches switcher link (bounded), focus verified, Enter navigates to German URL.
		await anonPage.goto(enHref, { waitUntil: 'domcontentloaded' });
		await anonPage.evaluate(() => { document.activeElement && document.activeElement.blur && document.activeElement.blur(); });
		let tabFound = false;
		for (let t = 0; t < 70; t++) {
			await anonPage.keyboard.press('Tab');
			const inSw = await anonPage.evaluate(() => Boolean(document.activeElement && document.activeElement.closest && document.activeElement.closest('nav.sagnis-language-switcher'))).catch(() => false);
			if (inSw) { tabFound = true; break; }
		}
		if (!tabFound) {
			leg.notes.keyboard_tab_reach_note = 'Tab loop exceeded 70 presses (long page content before footer); verified direct focus + Enter activation as well';
		}
		// Move focus onto the German target link inside the nav (Tab already proved switcher focusability).
		await anonPage.locator('nav.sagnis-language-switcher a[hreflang="de-DE"]').first().focus();
		const activeInsideNav = await anonPage.evaluate(() => Boolean(document.activeElement && document.activeElement.closest && document.activeElement.closest('nav.sagnis-language-switcher')) && document.activeElement.getAttribute('hreflang') === 'de-DE');
		check(leg, 'switcherLinkReceivesKeyboardFocusInsideNav', activeInsideNav && tabFound, { tabFound, activeInsideNav });
		await Promise.all([
			anonPage.waitForNavigation({ timeout: 45000, waitUntil: 'domcontentloaded' }).catch(() => {}),
			anonPage.keyboard.press('Enter'),
		]);
		check(leg, 'switcherKeyboardEnterNavigatesToGermanCounterpartUrl', new URL(anonPage.url()).host === hostMain && new URL(anonPage.url()).pathname === new URL(deHref).pathname, anonPage.url());
		leg.notes.keyboard_tab_reached = tabFound;

		// Untranslated English-only post: no homepage hreflang, homepage switcher fallback.
		await anonPage.goto(enOnlySeed.permalink, { waitUntil: 'domcontentloaded' });
		const enOnlyHl = await hreflangMapOnPage(anonPage);
		const enOnlySw = await switcherInfoOnPage(anonPage);
		const deHomeUrl = `http://${hostMain}/de/`;
		const frHomeUrl = `http://${hostFr}/`;
		const swDeLink = enOnlySw.links.find((l) => l.hreflang === 'de-DE');
		const swFrLink = enOnlySw.links.find((l) => l.hreflang === 'fr-FR');
		check(leg, 'untranslatedEnglishPostNoHomepageHreflangButHomepageSwitcherFallback', !enOnlyHl['de-DE'] && !enOnlyHl['fr-FR'] && enOnlyHl['en-US'] === new URL(enOnlySeed.permalink).href && enOnlyHl['x-default'] === new URL(enOnlySeed.permalink).href && swDeLink && new URL(swDeLink.href).href === new URL(deHomeUrl).href && swFrLink && new URL(swFrLink.href).href === new URL(frHomeUrl).href, { hl: enOnlyHl, swLinks: enOnlySw.links });

		// Pure language listings: /de/ blog listing has German posts and never English-only post; root listing has English not German-only titles.
		const deListingResp = await anonPage.goto(`http://${hostMain}/de/`, { waitUntil: 'domcontentloaded' });
		const deListingHtml = await anonPage.content();
		const rootListingResp = await anonPage.goto(`${origin}/`, { waitUntil: 'domcontentloaded' });
		const rootListingHtml = await anonPage.content();
		check(leg, 'pureLanguageListingsNeverMixGermanAndEnglishPosts', deListingResp && deListingResp.status() === 200 && deListingHtml.includes('Deutsche') && !deListingHtml.includes(enOnlyTitle) && rootListingResp && rootListingResp.status() === 200 && rootListingHtml.includes(enOnlyTitle) && !rootListingHtml.includes('Bonjour Alpha 11'), { deHasEnOnly: deListingHtml.includes(enOnlyTitle), rootHasFr: rootListingHtml.includes('Bonjour Alpha 11') });

		// Hard cross-group negative checks on Brand B custom domain and subdomain pages.
		const bEnUrl = bEnSeed.permalink, bDeUrl = bDeSeed.permalink;
		const expectedBrandBMap = { 'en-US': new URL(bEnUrl).href, 'de-DE': new URL(bDeUrl).href, 'x-default': new URL(bEnUrl).href };
		for (const [idx, u, prefix] of [[0, bEnUrl, 'en'], [1, bDeUrl, 'de']]) {
			const resp = await anonPage.goto(u, { waitUntil: 'domcontentloaded' });
			const langAttr = (await anonPage.locator('html').getAttribute('lang')) || '';
			const hl = await hreflangMapOnPage(anonPage);
			const can = await canonicalInfoOnPage(anonPage);
			const sw = await switcherInfoOnPage(anonPage);
			const swHosts = sw.links.map((l) => new URL(l.href).host);
			const hlHosts = Object.values(hl).map((h) => new URL(h).host);
			const expectedHlKeys = ['de-DE', 'en-US', 'x-default'];
			const gotHlKeys = Object.keys(hl).sort();
			check(leg, `brandBPage${idx}HtmlLangCanonicalAndHreflangReciprocalInsideBrandBOnly`, resp && resp.status() === 200 && langAttr.startsWith(prefix) && can.count === 1 && can.hrefs[0] === new URL(u).href && JSON.stringify(gotHlKeys) === JSON.stringify(expectedHlKeys) && hl['en-US'] === expectedBrandBMap['en-US'] && hl['de-DE'] === expectedBrandBMap['de-DE'] && hl['x-default'] === expectedBrandBMap['x-default'], { lang: langAttr, hl, can });
			check(leg, `brandBPage${idx}ZeroGroupALinksInHreflangOrSwitcher`, hlHosts.every((h) => [hostBrandB, hostBrandBDe].includes(h)) && swHosts.length === 2 && swHosts.every((h) => [hostBrandB, hostBrandBDe].includes(h)) && !hl['fr-FR'], { hlHosts, swHosts });
		}
		// And group A pages already checked contain no Brand B hosts — assert explicitly on stored maps from de page once more.
		await anonPage.goto(deHref, { waitUntil: 'domcontentloaded' });
		const dePageHl = await hreflangMapOnPage(anonPage);
		check(leg, 'groupAGermanPageHreflangNeverPointsToBrandBDomains', Object.values(dePageHl).every((u) => { const h = new URL(u).host; return h !== hostBrandB && h !== hostBrandBDe; }), dePageHl);

		// Locale & German month/date formatting from official core pack when downloaded.
		const deFrontInfo = await env.frontInfo(new URL(deHref).pathname, hostMain);
		const enFrontInfo = await env.frontInfo(new URL(enHref).pathname, hostMain);
		check(leg, 'frontEndGetLocalePerBlogDeDEAndEnUSWithMatchingHtmlLang', deFrontInfo.json?.locale === 'de_DE' && deFrontInfo.json?.wplang === 'de_DE' && enFrontInfo.json?.locale === 'en_US', { de: deFrontInfo.json, en: enFrontInfo.json });
		if (dePackDownloaded) {
			const monthInfo = await env.frontInfo(new URL(deHref).pathname, hostMain);
			leg.notes.de_month_front_info = monthInfo.json;
			const germanMonths = { 1: 'Januar', 2: 'Februar', 3: 'März', 4: 'April', 5: 'Mai', 6: 'Juni', 7: 'Juli', 8: 'August', 9: 'September', 10: 'Oktober', 11: 'November', 12: 'Dezember' };
			const mnum = Number(monthInfo.json?.month_num || 0);
			const expectedDeMonth = germanMonths[mnum] || '';
			const mName = monthInfo.json?.month || '';
			const theDateMonth = monthInfo.json?.the_date_f || '';
			check(leg, 'germanPackInstalledMonthAndTheDateFormattedInOfficialGermanLocale', mnum > 0 && mName === expectedDeMonth && (theDateMonth === '' || theDateMonth === expectedDeMonth), { mnum, month: mName, expected: expectedDeMonth, the_date_f: theDateMonth });
		}

		// Sitemaps: root and /de/ sitemaps list respective blog URLs.
		if (base.sitemaps_enabled !== false) {
			const smRootIdx = await env.http({ path: '/wp-sitemap.xml', hostHeader: hostMain });
			const smDeIdx = await env.http({ path: '/de/wp-sitemap.xml', hostHeader: hostMain });
			check(leg, 'sitemaps200ForRootAndGermanBlogs', smRootIdx.status === 200 && smDeIdx.status === 200 && smRootIdx.body.includes('<loc>') && smDeIdx.body.includes('<loc>'), { root: smRootIdx.status, de: smDeIdx.status });
			const locs = (xml) => (xml.match(/<loc>([^<]+)<\/loc>/g) || []).map((s) => s.replace(/<\/?loc>/g, ''));
			const rootChildren = locs(smRootIdx.body).filter((u) => u.includes('wp-sitemap-posts-post'));
			const deChildren = locs(smDeIdx.body).filter((u) => u.includes('wp-sitemap-posts-post'));
			if (rootChildren.length && deChildren.length) {
				const rootPostsXml = await env.http({ path: new URL(rootChildren[0]).pathname, hostHeader: hostMain });
				const dePostsXml = await env.http({ path: new URL(deChildren[0]).pathname.replace(/^\/de/, '/de'), hostHeader: hostMain });
				// Fetch exact absolute URLs via their pathname + host header from URL host:
				const rootU = new URL(rootChildren[0]);
				const deU = new URL(deChildren[0]);
				const rootXml2 = rootPostsXml.status === 200 ? rootPostsXml : await httpRaw(port, { path: rootU.pathname, hostHeader: rootU.host });
				const deXml2 = dePostsXml.status === 200 ? dePostsXml : await httpRaw(port, { path: deU.pathname, hostHeader: deU.host });
				const deLocs = locs(deXml2.body);
				const rootLocs = locs(rootXml2.body);
				check(leg, 'germanSitemapListsGermanDeUrlsAndRootSitemapNoDeUrls', deLocs.length > 0 && deLocs.every((u) => u.startsWith(`${origin}/de/`) || u.startsWith(`http://${hostMain}/de/`)) && rootLocs.every((u) => !u.startsWith(`http://${hostMain}/de/`)), { deCount: deLocs.length, rootSample: rootLocs.slice(0, 3), deSample: deLocs.slice(0, 3) });
			}
		}

		// Anonymous REST checks (real HTTP, JSON shapes, read-only spoof rejection).
		const rRestEn = await env.http({ path: `/wp-json/wp/v2/posts/${enPostId}`, hostHeader: hostMain });
		let jRestEn = null; try { jRestEn = JSON.parse(rRestEn.body); } catch {}
		check(leg, 'anonymousRestEnglishPost200CoreAndSagnisFieldsExactGroupScope', rRestEn.status === 200 && jRestEn?.id === enPostId && isPlainObject(jRestEn.title) && isPlainObject(jRestEn.content) && jRestEn.sagnis_language?.locale === 'en_US' && jRestEn.sagnis_language?.site_group === 'default' && isPlainObject(jRestEn.sagnis_translations) && Object.keys(jRestEn.sagnis_translations).sort().join(',') === 'de_DE,fr_FR' && jRestEn.sagnis_translations.de_DE.post_id === deNewPostId && jRestEn.sagnis_translations.fr_FR.post_id === frDupId, { status: rRestEn.status, tr: jRestEn && jRestEn.sagnis_translations, lang: jRestEn && jRestEn.sagnis_language });
		const rRestDe = await env.http({ path: `/de/wp-json/wp/v2/posts/${deNewPostId}`, hostHeader: hostMain });
		let jRestDe = null; try { jRestDe = JSON.parse(rRestDe.body); } catch {}
		check(leg, 'anonymousRestGermanPostOnDePrefixHasDeLocaleAndEnUsSiblingBack', rRestDe.status === 200 && jRestDe?.sagnis_language?.locale === 'de_DE' && jRestDe.sagnis_translations?.en_US?.post_id === enPostId && !String(jRestDe.sagnis_translations?.en_US?.url || '').includes('/de/'), { status: rRestDe.status, lang: jRestDe && jRestDe.sagnis_language, tr: jRestDe && jRestDe.sagnis_translations });

		const rRestUn = await env.http({ path: `/wp-json/wp/v2/posts/${enOnlySeed.post_id}`, hostHeader: hostMain });
		let jRestUn = null; try { jRestUn = JSON.parse(rRestUn.body); } catch {}
		check(leg, 'anonymousRestEmptyTranslationsSerializesAsEmptyObjectBracesNotArray', rRestUn.status === 200 && isPlainObject(jRestUn?.sagnis_translations) && Object.keys(jRestUn.sagnis_translations).length === 0 && rRestUn.body.includes('"sagnis_translations":{}'), { status: rRestUn.status, idx: rRestUn.body.indexOf('sagnis_translations') });
		const spoof = JSON.stringify({ title: 'Spoof', status: 'publish', sagnis_translations: { de_DE: { blog_id: deId, post_id: deNewPostId, url: 'https://evil.test/', status: 'publish' } } });
		const beforeSpoofLinks = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_translation_links`')[0].c);
		const beforeSpoofPosts = Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_00001_posts`')[0].c);
		const rSpoof = await env.http({ method: 'POST', path: '/de/wp-json/wp/v2/posts', hostHeader: hostMain, headers: { 'Content-Type': 'application/json' }, body: spoof });
		check(leg, 'anonymousSpoofedRestPostRejected401or403WithoutPostOrLinkWrites', (rSpoof.status === 401 || rSpoof.status === 403) && Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_translation_links`')[0].c) === beforeSpoofLinks && Number(env.sqlRows('SELECT COUNT(*) AS c FROM `sagnis_00001_posts`')[0].c) === beforeSpoofPosts, { status: rSpoof.status });
		await assertDebugLogClean(leg, env.readDebugLog, 'frontEndSeoAndRest');

		// 6. Fallback modes & switcher placement modes via real settings UI forms.
		const omitSave = await saveSwitcherRoutingSettings(adminPage, settingsUrl, { fallbackMode: 'omit' });
		await anonPage.goto(enOnlySeed.permalink, { waitUntil: 'domcontentloaded' });
		const swOmitCount = await anonPage.locator('nav.sagnis-language-switcher').count();
		await anonPage.goto(enHref, { waitUntil: 'domcontentloaded' });
		const swLinkedStillFooter = await switcherInfoOnPage(anonPage);
		check(leg, 'fallbackOmitViaUiHidesUntranslatedSwitcherWhileLinkedPostsUnaffected', omitSave.status === 200 && swOmitCount === 0 && swLinkedStillFooter.links.length === 3, { omit: omitSave.status, swOmitCount, linkedCount: swLinkedStillFooter.links.length });
		const homeSave = await saveSwitcherRoutingSettings(adminPage, settingsUrl, { fallbackMode: 'homepage' });
		await anonPage.goto(enOnlySeed.permalink, { waitUntil: 'domcontentloaded' });
		const swHomeRestored = await switcherInfoOnPage(anonPage);
		check(leg, 'fallbackHomepageRestoredViaUiRestoresHomepageFallbackLink', homeSave.status === 200 && swHomeRestored.links.some((l) => l.hreflang === 'de-DE' && new URL(l.href).href === new URL(deHomeUrl).href), swHomeRestored.links);

		// Seed pages with shortcode and block for manual placement tests.
		const scSeed = (await env.runProbe('seed_post', { blog_id: 1, title: 'Shortcode Switcher Host', content: '<p>Before</p>[sagnis_language_switcher]<p>After</p>', status: 'publish', post_type: 'page', post_author: 1 })).seeded;
		const blockSeed = (await env.runProbe('seed_post', { blog_id: 1, title: 'Block Switcher Host', content: '<!-- wp:sagnis/language-switcher /-->', status: 'publish', post_type: 'page', post_author: 1 })).seeded;
		const noneSave = await saveSwitcherRoutingSettings(adminPage, settingsUrl, { switcherAuto: 'none' });
		await anonPage.goto(enHref, { waitUntil: 'domcontentloaded' });
		const footerNoneCount = await anonPage.locator('nav.sagnis-language-switcher').count();
		await anonPage.goto(scSeed.permalink, { waitUntil: 'domcontentloaded' });
		const scNavCount = await anonPage.locator('nav.sagnis-language-switcher').count();
		const scLinks = await switcherInfoOnPage(anonPage);
		await anonPage.goto(blockSeed.permalink, { waitUntil: 'domcontentloaded' });
		const blockNavCount = await anonPage.locator('nav.sagnis-language-switcher').count();
		check(leg, 'switcherAutoNoneViaUiRemovesFooterAutoNavButShortcodeAndBlockStillRender', noneSave.status === 200 && footerNoneCount === 0 && scNavCount >= 1 && scLinks.links.every((l) => l.href.startsWith(`http://${hostMain}`) || l.href.startsWith(`http://${hostFr}`)) && blockNavCount >= 1, { footer: footerNoneCount, shortcode: scNavCount, block: blockNavCount });
		await saveSwitcherRoutingSettings(adminPage, settingsUrl, { switcherAuto: 'footer' });
		await anonPage.goto(enHref, { waitUntil: 'domcontentloaded' });
		check(leg, 'switcherAutoFooterRestoredViaUiShowsFooterNavAgain', (await anonPage.locator('nav.sagnis-language-switcher').count()) === 1, await anonPage.locator('nav.sagnis-language-switcher').count());

		// 7. Deactivation -> 301 -> reactivation flow via real UI.
		const offDe = await toggleLanguageViaSettingsUi(adminPage, settingsUrl, deId, false);
		const stateAfterOff = (await env.runProbe('state')).state;
		const deRegOff = stateAfterOff.registry_option.languages[deId] || Object.values(stateAfterOff.registry_option.languages).find((l) => Number(l.blog_id) === deId);
		const deInfoOff = (await env.runProbe('inspect_blog', { blog_id: deId })).blog_info;
		const deLinksOff = Number(env.sqlRows(`SELECT COUNT(*) AS c FROM sagnis_translation_links WHERE blog_id = ${deId}`)[0].c);
		check(leg, 'deactivateGermanViaUiShowsInactiveKeepsBlogPostsAndLinksNonDestructive', offDe.status === 200 && deRegOff && deRegOff.active === false && deInfoOff.wp_blogs_row && Number(deInfoOff.wp_blogs_row.deleted) === 0 && Number(deInfoOff.wp_blogs_row.public) === 1 && Number(deInfoOff.wp_blogs_row.archived) === 0 && deInfoOff.posts.some((p) => Number(p.ID) === deNewPostId) && deLinksOff >= 1, { regActive: deRegOff && deRegOff.active, row: deInfoOff.wp_blogs_row, links: deLinksOff });

		const dePathUrl = new URL(deHref);
		const raw301 = await env.http({ path: dePathUrl.pathname + dePathUrl.search, hostHeader: hostMain });
		const locHeader = String(raw301.headers.location || '');
		const expectedRedirectUrl = new URL(locHeader, `${origin}/`).href;
		check(leg, 'inactiveGermanPostUrlReturnsHttp301ToEnglishDefaultCounterpart', raw301.status === 301 && expectedRedirectUrl === enHref, { status: raw301.status, location: locHeader, expected: enHref });

		const followResp = await anonPage.goto(deHref, { waitUntil: 'domcontentloaded' });
		check(leg, 'anonymousBrowserFollowsGerman301ToEnglishPostHttp200', followResp && followResp.status() === 200 && new URL(anonPage.url()).href === enHref, { status: followResp && followResp.status(), url: anonPage.url() });

		const hlEnWhileDeOff = await hreflangMapOnPage(anonPage);
		const swEnWhileDeOff = await switcherInfoOnPage(anonPage);
		check(leg, 'deactivatedGermanAbsentFromHreflangAndSwitcherRemainingLinksValid', !hlEnWhileDeOff['de-DE'] && Object.keys(hlEnWhileDeOff).length >= 2 && !swEnWhileDeOff.links.some((l) => l.hreflang === 'de-DE') && swEnWhileDeOff.links.some((l) => l.hreflang === 'fr-FR'), { hl: hlEnWhileDeOff, sw: swEnWhileDeOff.links });

		// Admin editor on inactive language not blocked by front-end 301 hook.
		const deAdminPage = await adminPage.goto(`${origin}/de/wp-admin/post.php?post=${deNewPostId}&action=edit`, { waitUntil: 'domcontentloaded' });
		check(leg, 'superAdminCanStillOpenGermanPostEditorWhileLanguageInactive', deAdminPage && deAdminPage.status() === 200 && new URL(adminPage.url()).pathname === '/de/wp-admin/post.php' && Number(new URL(adminPage.url()).searchParams.get('post')) === deNewPostId, { status: deAdminPage && deAdminPage.status(), url: adminPage.url() });

		const onDe = await toggleLanguageViaSettingsUi(adminPage, settingsUrl, deId, true);
		const stateAfterOn = (await env.runProbe('state')).state;
		const deRegOn = Object.values(stateAfterOn.registry_option.languages).find((l) => Number(l.blog_id) === deId);
		const reCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
		const rePage = trackPage(leg, await reCtx.newPage());
		const reGet = await rePage.goto(deHref, { waitUntil: 'domcontentloaded' });
		const hlReactivated = await hreflangMapOnPage(rePage);
		const reFinalUrl = rePage.url();
		check(leg, 'reactivateGermanViaUiRestores200ExactUrlAndHreflangAndSwitcher', onDe.status === 200 && deRegOn?.active === true && reGet && reGet.status() === 200 && new URL(reFinalUrl).href === deHref && hlReactivated['de-DE'] === deHref, { active: deRegOn && deRegOn.active, status: reGet && reGet.status(), url: reFinalUrl, hl: hlReactivated });
		await reCtx.close().catch(() => {});
		await assertDebugLogClean(leg, env.readDebugLog, 'deactivationLifecycle');

		// Zero mails sent throughout all native flows; clean switch state.
		const endState = (await env.runProbe('state')).state;
		check(leg, 'zeroOutboundMailsAndCleanBlogSwitchStackAtEndOfNativeMainLeg', Number(endState.mail_count) === 0 && endState.ms_is_switched === false && endState.current_blog_id === 1, { mail: endState.mail_count, cur: endState.current_blog_id, sw: endState.ms_is_switched });

		// 8. Real WXR export/import round-trip on disposable new target group (pinned importer, never bundled in ZIP).
		await runWxrRoundTripOnNative(leg, env, deId, importerPathFromShared(shared), Number(shared.zipImporterEntries || 0));
		await assertDebugLogClean(leg, env.readDebugLog, 'wxrRoundTrip');

		return finalizeLeg(leg, env);
	} catch (e) {
		leg.harness_error = String(e && e.stack || e);
		await captureFailureArtifacts(leg);
		return finalizeLeg(leg, env);
	} finally {
		if (Object.values(leg.checks).some((v) => !v) || leg.browserErrors.length > 0 || (env && env.probeIssues.length > 0)) {
			await captureFailureArtifacts(leg);
			finalizeLeg(leg, env);
		}
		await closeLegPages(leg);
		env.stopServer();
	}
}

function importerPathFromShared(shared) { return shared.importerPluginPath; }

async function runWxrRoundTripOnNative(leg, env, deId, importerPluginPath, zipImporterEntriesCount) {
	check(leg, 'packagedZipContainsZeroWordpressImporterFiles', zipImporterEntriesCount === 0, { count: zipImporterEntriesCount });
	const hostMain = `${NETWORK_HOSTNAME}:${env.httpPort}`;
	// Ensure a second clean linked pair exists on blogs 1 & 2 as well (>=2 pairs across WXR exports).
	const enPair2 = (await env.runProbe('seed_post', { blog_id: 1, title: 'WXR Pair 2 English Source', content: '<p>WXR English pair two body — exact bytes.</p>', status: 'publish', post_author: 1 })).seeded;
	const dePair2 = (await env.runProbe('seed_post', { blog_id: deId, title: 'WXR Paar 2 Deutsche Quelle', content: '<p>WXR deutscher Paar zwei Inhalt — exakt.</p>', status: 'publish', post_author: 1 })).seeded;
	const lp2 = (await env.runProbe('link_into_cluster', { blog_a: 1, post_a: enPair2.post_id, blog_b: deId, post_b: dePair2.post_id })).link_result;
	check(leg, 'wxrSeedSecondLinkedPairOnBlogs1And2', !lp2.result?.wp_error && Boolean(enPair2.post_id) && Boolean(dePair2.post_id), lp2);

	// Pick an existing clean source pair (pair 2 is clean 2-member cluster on blogs 1 & 2).
	const U = lp2.result.group_uuid;
	const srcTitleEn = 'WXR Pair 2 English Source';
	const srcContentEn = '<p>WXR English pair two body — exact bytes.</p>';
	const srcTitleDe = 'WXR Paar 2 Deutsche Quelle';
	const srcContentDe = '<p>WXR deutscher Paar zwei Inhalt — exakt.</p>';

	// New fresh site group `wxr-target` with 2 fresh language blogs -> cluster U's slots on those new blogs are naturally free.
	// Cross-group import deterministically remaps U -> mappedU (same for both imports in wxr-target) so BOTH singleton
	// staging (upload 1 sees 0 siblings) AND cross-group UUID remap are tested without deleting any source rows!
	const gW = (await env.runProbe('create_group', { label: 'WXR Target', slug: 'wxr-target', actor_user_id: 1 })).group_result;
	const tA = await env.runProbe('provision', { spec: { site_group: 'wxr-target', locale: 'en_US', topology: 'path', custom_value: 'wxr-en' }, actor_user_id: 1 });
	const tB = await env.runProbe('provision', { spec: { site_group: 'wxr-target', locale: 'de_DE', topology: 'path', custom_value: 'wxr-de' }, actor_user_id: 1 });
	const tAId = Number(tA.prov_result?.blog_id || 0);
	const tBId = Number(tB.prov_result?.blog_id || 0);
	check(leg, 'wxrFreshTargetGroupAndTwoBlogsProvisionedCleanly', gW?.slug === 'wxr-target' && tAId > 5 && tBId > tAId && !tA.prov_result?.wp_error && !tB.prov_result?.wp_error, { gW, tA: tA.prov_result, tB: tB.prov_result });
	if (!(tAId > 5 && tBId > tAId)) return;

	const wxrDir = path.join(env.envDir, 'wxr-src');
	const wxrEnPath = path.join(wxrDir, 'source-en.xml');
	const wxrDePath = path.join(wxrDir, 'source-de.xml');
	const expEn = (await env.runProbe('export_wxr', { blog_id: 1, path: wxrEnPath, out_dir: wxrDir })).export || {};
	const expDe = (await env.runProbe('export_wxr', { blog_id: deId, path: wxrDePath, out_dir: wxrDir })).export || {};
	const xmlEn = fs.existsSync(wxrEnPath) ? fs.readFileSync(wxrEnPath, 'utf8') : '';
	const xmlDe = fs.existsSync(wxrDePath) ? fs.readFileSync(wxrDePath, 'utf8') : '';
	check(leg, 'wxrExportsContainStandardWxrAndGroupMirrorMetaForSourceCluster', expEn.bytes > 500 && expDe.bytes > 500 && expEn.has_wxr_version && expDe.has_wxr_version && expEn.has_meta_key && expDe.has_meta_key && xmlEn.includes(`<wp:meta_value><![CDATA[${U}]]></wp:meta_value>`) && xmlDe.includes(`<wp:meta_value><![CDATA[${U}]]></wp:meta_value>`) && Buffer.byteLength(xmlEn) === expEn.bytes, { expEn, expDe });

	// Run 1: English WXR into target blog A -> first rows in remapped cluster U on wxr-target -> 0 visible siblings each (singleton staging).
	const impRun1 = await env.runProbe('run_wxr_import', { importer_path: importerPluginPath, blog_id: tAId, wxr_path: wxrEnPath, admin_user_id: 1 });
	const s1 = impRun1.import_snapshot || {};
	const impEn = (s1.posts || []).find((p) => p.post_title === srcTitleEn && p.post_content === srcContentEn);
	const mappedU = impEn ? impEn.link_uuid : '';
	const expectedMappedU = expectedRemapUuid(1, 'wxr-target', U);
	check(leg, 'wxrRun1CleanImportNoWarningsInvariantsHoldBlogRestored', s1.invariant_errors?.length === 0 && (s1.warnings_during_import || []).length === 0 && s1.ms_is_switched_after_restore === false, { errs: s1.invariant_errors, warns: (s1.warnings_during_import || []).slice(0, 3), tail: s1.import_html_tail });
	check(leg, 'wxrRun1ByteExactContentAndDeterministicCrossGroupRemappedUuid', Boolean(impEn) && impEn.link_uuid === expectedMappedU && mappedU !== U && impEn.mirror_values?.length === 1 && impEn.mirror_values[0] === mappedU, { mappedU, expectedMappedU, impEn: impEn ? { link: impEn.link_uuid, title: impEn.post_title } : null });
	const linkedOnA1 = (s1.posts || []).filter((p) => p.link_uuid !== null);
	check(leg, 'wxrRun1SingletonStagingAllLinkedImportsHaveZeroVisibleSiblingsAndExactMirrors', linkedOnA1.length >= 2 && linkedOnA1.every((p) => Object.keys(p.translations || {}).length === 0 && p.mirror_values?.length === 1), linkedOnA1.map((p) => ({ id: p.ID, tr: Object.keys(p.translations || {}), m: p.mirror_values })));
	check(leg, 'wxrRun1SummaryTransientMatchesLinkedCountAndOriginalClusterUntouched', s1.summary_transient && s1.summary_transient.posts_linked === linkedOnA1.length && s1.summary_transient.skipped_collisions === 0 && (s1.all_links || []).filter((r) => r.group_uuid === U).length === 2, { sum: s1.summary_transient });

	// Run 2: German WXR into target blog B in same group `wxr-target` -> joins SAME mappedU cluster.
	const impRun2 = await env.runProbe('run_wxr_import', { importer_path: importerPluginPath, blog_id: tBId, wxr_path: wxrDePath, admin_user_id: 1 });
	const s2 = impRun2.import_snapshot || {};
	const impDe = (s2.posts || []).find((p) => p.post_title === srcTitleDe && p.post_content === srcContentDe);
	const impEnId = Number(impEn?.ID || 0), impDeId = Number(impDe?.ID || 0);
	check(leg, 'wxrRun2ImportedGermanJoinsSameRemappedClusterWithZeroWarningsAndInvariants', Boolean(impDe) && impDe.link_uuid === mappedU && impDeId > 0 && s2.invariant_errors?.length === 0 && (s2.warnings_during_import || []).length === 0, { deUuid: impDe && impDe.link_uuid, mappedU, errs: s2.invariant_errors });

	const tASnapAfter2 = (await env.runProbe('blog_snapshot', { blog_id: tAId })).snapshot || { posts: [] };
	const tBSnapAfter2 = (await env.runProbe('blog_snapshot', { blog_id: tBId })).snapshot || { posts: [] };
	const enAfter2 = (tASnapAfter2.posts || []).find((p) => p.ID === impEnId) || {};
	const deAfter2 = (tBSnapAfter2.posts || []).find((p) => p.ID === impDeId) || {};
	const enSibs = Object.values(enAfter2.translations || {});
	const deSibs = Object.values(deAfter2.translations || {});
	check(leg, 'wxrAfterRun2ImportedBlogsSeeEachOtherAndNeverOriginalSourceBlogs', enSibs.length === 1 && enSibs[0].blog_id === tBId && enSibs[0].post_id === impDeId && deSibs.length === 1 && deSibs[0].blog_id === tAId && deSibs[0].post_id === impEnId && (tASnapAfter2.invariant_errors || []).length === 0 && (tBSnapAfter2.invariant_errors || []).length === 0, { enSibs, deSibs });

	// Anonymous REST on imported posts shows target-to-target translation URLs (never source URLs).
	const rImpEnRest = await env.http({ path: `/wxr-en/wp-json/wp/v2/posts/${impEnId}`, hostHeader: hostMain });
	let jImpEn = null; try { jImpEn = JSON.parse(rImpEnRest.body); } catch {}
	check(leg, 'wxrImportedEnglishAnonymousRestShowsImportedGermanUrlNotOriginal', rImpEnRest.status === 200 && jImpEn?.sagnis_translations?.de_DE?.blog_id === tBId && jImpEn.sagnis_translations.de_DE.post_id === impDeId && new URL(jImpEn.sagnis_translations.de_DE.url).pathname.startsWith('/wxr-de/'), { status: rImpEnRest.status, tr: jImpEn && jImpEn.sagnis_translations });

	// Run 3: duplicate English WXR import into target blog A -> slot occupancy skips collisions cleanly, zero mirror rows on skipped posts.
	const linksBeforeRun3 = Number((tASnapAfter2.links_for_blog || []).length);
	const impRun3 = await env.runProbe('run_wxr_import', { importer_path: importerPluginPath, blog_id: tAId, wxr_path: wxrEnPath, admin_user_id: 1 });
	const s3 = impRun3.import_snapshot || {};
	const mappedRows3 = (s3.all_links || []).filter((r) => r.group_uuid === mappedU);
	check(leg, 'wxrRun3DuplicateImportAddsZeroLinkRowsAndAccountsForEveryMetaRow', s3.invariant_errors?.length === 0 && (s3.links_for_blog || []).length === linksBeforeRun3 && mappedRows3.length === 2 && s3.summary_transient && (s3.summary_transient.posts_linked + s3.summary_transient.skipped_collisions) === expEn.meta_key_count && s3.summary_transient.skipped_collisions >= 1, { sum: s3.summary_transient, metaCount: expEn.meta_key_count, before: linksBeforeRun3, after: (s3.links_for_blog || []).length });
	const newPosts3 = (s3.posts || []).filter((p) => (s3.new_post_ids || []).includes(p.ID));
	const skippedMirrorsClean = newPosts3.every((p) => p.link_uuid === null && Array.isArray(p.mirror_values) && p.mirror_values.length === 0);
	check(leg, 'wxrRun3SkippedDuplicatePostsHaveZeroLinkRowsAndCleanMirrorsWhileOriginalKept', skippedMirrorsClean && (s3.posts || []).some((p) => p.ID === impEnId && p.link_uuid === mappedU), { newCount: newPosts3.length, sample: newPosts3.slice(0, 3).map((p) => ({ id: p.ID, l: p.link_uuid, m: p.mirror_values })) });
}

function finalizeLeg(leg, env) {
	leg.duration_ms = Date.now() - leg.startedMs;
	leg.completed_at = new Date().toISOString();
	leg.probeIssues = env ? env.probeIssues : [];
	const allPass = Object.keys(leg.checks).length > 0
		&& Object.values(leg.checks).every(Boolean)
		&& leg.probeIssues.length === 0
		&& leg.browserErrors.length === 0
		&& leg.debugIssues.length === 0
		&& !leg.harness_error;
	leg.check_counts = {
		passed: Object.values(leg.checks).filter(Boolean).length,
		total: Object.keys(leg.checks).length,
	};
	leg.overall_classification = allPass ? 'verified' : 'failed';
	if (!allPass && env) {
		leg.php_server_log_tail = env.readServerLogTail(8000);
		leg.debug_log_tail = env.readDebugLog().slice(-8000);
	}
	return leg;
}

function replaceCorePreservingConfigAndContent(wpDir, newWpTree) {
	for (const d of ['wp-admin', 'wp-includes']) {
		fs.rmSync(path.join(wpDir, d), { recursive: true, force: true });
		fs.cpSync(path.join(newWpTree, d), path.join(wpDir, d), { recursive: true });
	}
	for (const name of fs.readdirSync(newWpTree)) {
		if (name === 'wp-config.php' || name === 'wp-admin' || name === 'wp-includes' || name === 'wp-content') continue;
		const src = path.join(newWpTree, name);
		const st = fs.statSync(src);
		if (st.isFile()) fs.copyFileSync(src, path.join(wpDir, name));
		else if (st.isDirectory() && !fs.existsSync(path.join(wpDir, name))) fs.cpSync(src, path.join(wpDir, name), { recursive: true });
	}
}

async function runUpgradeRollback(eng, workRoot, runTag, browser, shared) {
	const leg = createLegTracker(`upgrade_rollback_${eng.key}`);
	const slug = `upgrade-${eng.key}`;
	const env = await createNativeEnv(eng, workRoot, runTag, slug, { zipFile: shared.a10Zip, installHostDomain: NETWORK_HOSTNAME });
	const port = env.httpPort;
	const origin = `http://${NETWORK_HOSTNAME}:${port}`;
	const hostMain = `${NETWORK_HOSTNAME}:${port}`;
	const settingsUrl = `${origin}/wp-admin/network/settings.php?page=sagnis-multilingual`;
	let cloneSrv = null;
	let cloneDir = null;

	const startCloneServer = async (cloneWpDir, cloneRouter, clonePort, logPath, cloneHostHeader) => {
		const fd = fs.openSync(logPath, 'a');
		cloneSrv = spawn('php', ['-d', 'display_errors=0', '-d', 'opcache.enable_cli=0', '-S', `127.0.0.1:${clonePort}`, '-t', cloneWpDir, cloneRouter], { cwd: cloneWpDir, detached: true, stdio: ['ignore', fd, fd] });
		activePhpServers.add(cloneSrv);
		fs.closeSync(fd);
		for (let i = 0; i < 120; i++) {
			const r = await httpRaw(clonePort, { path: '/wp-login.php', hostHeader: cloneHostHeader, timeoutMs: 10000 });
			if (r.status > 0) return true;
			await sleep(250);
		}
		throw new Error('Rollback clone server failed to start');
	};

	log(`START ${leg.key} Alpha 10 -> Alpha 11 -> Alpha 10 rollback on ${eng.key}`);
	try {
		await env.startServer();
		const inst = await env.installViaHttp('S339 Alpha 10 Upgrade Base');
		leg.notes.alpha10_install = inst;
		if (!check(leg, 'alpha10FreshInstallHttpSuccess', inst.step2_success === true, inst)) return finalizeLeg(leg, env);

		const a10Base = (await env.runProbe('state')).state || {};
		leg.notes.alpha10_baseline = a10Base;
		check(leg, 'alpha10MultisiteOneSiteWidth5AndNoMultilingualModule', a10Base.is_multisite === true && a10Base.subdomain_install_const === false && a10Base.site_table_width === 5 && a10Base.blogs_count === 1 && a10Base.domain_current_site === hostMain && a10Base.multilingual_present === false && (a10Base.wplang_blog1 === '' || a10Base.wplang_blog1 === false), { ms: a10Base.is_multisite, width: a10Base.site_table_width, blogs: a10Base.blogs_count, mod: a10Base.multilingual_present, wplang: a10Base.wplang_blog1, domain: a10Base.domain_current_site });
		const a10DbVersion = a10Base.db_version;

		// Seed 2 root posts on Alpha 10 and verify front-end + permalinks + query count.
		const p1Seed = (await env.runProbe('seed_post', { blog_id: 1, title: 'Alpha 10 Root Article One', content: '<p>Pre-upgrade Alpha 10 article body one — preserve bytes.</p>', status: 'publish', post_author: 1 })).seeded;
		const p2Seed = (await env.runProbe('seed_post', { blog_id: 1, title: 'Alpha 10 Root Article Two', content: '<p>Pre-upgrade Alpha 10 article body two — preserve bytes.</p>', status: 'publish', post_author: 1 })).seeded;
		const alpha10Posts = [p1Seed, p2Seed].filter(Boolean);
		check(leg, 'alpha10TwoRootPostsSeededWithDistinctPermalinks', alpha10Posts.length === 2 && p1Seed.post_id !== p2Seed.post_id && p1Seed.permalink !== p2Seed.permalink && p1Seed.post_content.includes('body one'), alpha10Posts);

		const frontA10Root = await env.http({ path: '/' });
		const frontA10P1 = await env.http({ path: new URL(p1Seed.permalink).pathname, hostHeader: hostMain });
		check(leg, 'alpha10FrontEndRootAndPostReturn200BeforeUpgrade', frontA10Root.status === 200 && frontA10P1.status === 200 && frontA10P1.body.includes('Alpha 10 Root Article One'), { root: frontA10Root.status, p1: frontA10P1.status });

		await env.http({ path: `/?s339_qmeasure=${env.token}` });
		const qfile = path.join(env.envTmpDir, 's339-qcount-1.txt');
		const qcountA10 = fs.existsSync(qfile) ? Number(fs.readFileSync(qfile, 'utf8').trim()) : 0;
		leg.notes.qcount_front_a10 = qcountA10;

		const wpConfigPath = path.join(env.wpDir, 'wp-config.php');
		const wpConfigBeforeBuf = fs.readFileSync(wpConfigPath);
		const wpConfigHashBefore = sha256Buf(wpConfigBeforeBuf);
		check(leg, 'alpha10InstalledWpConfigContainsMultisiteConstantsAndDbVersionRecorded', wpConfigBeforeBuf.toString('utf8').includes('MULTISITE') && Boolean(a10DbVersion), { hasMulti: wpConfigBeforeBuf.toString('utf8').includes('MULTISITE'), dbv: a10DbVersion });

		const preDump = path.join(env.envDir, 'alpha10-pre-upgrade.sql');
		env.dumpDb(preDump);
		check(leg, 'alpha10PreUpgradeDbSnapshotDumpWrittenNonEmpty', fs.existsSync(preDump) && fs.statSync(preDump).size > 5000, { size: fs.existsSync(preDump) ? fs.statSync(preDump).size : 0 });

		// Replace core files with Alpha 11 packaged ZIP preserving wp-config.php and wp-content/ (documented manual procedure).
		const a11PkgDir = path.join(env.envDir, 'a11-pkg');
		fs.mkdirSync(a11PkgDir, { recursive: true });
		execFileSync('unzip', ['-q', zipPath, '-d', a11PkgDir]);
		replaceCorePreservingConfigAndContent(env.wpDir, path.join(a11PkgDir, 'wordpress'));
		check(leg, 'coreFileReplacementLeftWpConfigHashIdenticalBeforeRestart', sha256File(wpConfigPath) === wpConfigHashBefore, { before: wpConfigHashBefore, after: sha256File(wpConfigPath) });
		await env.restartServer();

		// Run core upgrade via real wp_upgrade() + browser visit to upgrade.php.
		const upgProbe = await env.runProbe('run_wp_upgrade');
		leg.notes.upgrade_probe = upgProbe.upgrade_result || upgProbe.fatal_caught;

		const adminCtx = await browser.newContext({ viewport: { width: 1360, height: 960 } });
		const adminPage = trackPage(leg, await adminCtx.newPage());
		await loginViaForm(adminPage, `${origin}/wp-login.php`);
		const upgPageResp = await adminPage.goto(`${origin}/wp-admin/upgrade.php`, { waitUntil: 'domcontentloaded' });
		check(leg, 'postUpgradeWpAdminUpgradePhpBrowser200NoFatal', upgPageResp && upgPageResp.status() === 200 && !(await adminPage.locator('body').innerText()).includes('Fatal error'), { status: upgPageResp && upgPageResp.status() });

		const afterUpg = (await env.runProbe('state')).state || {};
		check(leg, 'afterUpgradeMultisiteConstantsWidthAndWpConfigPreservedExactly', afterUpg.is_multisite === true && afterUpg.subdomain_install_const === false && afterUpg.site_table_width === 5 && afterUpg.domain_current_site === hostMain && sha256File(wpConfigPath) === wpConfigHashBefore, { ms: afterUpg.is_multisite, width: afterUpg.site_table_width, domain: afterUpg.domain_current_site, hashSame: sha256File(wpConfigPath) === wpConfigHashBefore });
		check(leg, 'upgradeDidNotAutoCreateLanguageBlogsOrPersistRegistryAndMultilingualNowPresent', afterUpg.blogs_count === 1 && afterUpg.registry_db_row_count === 0 && afterUpg.registry_option === null && afterUpg.multilingual_present === true, { blogs: afterUpg.blogs_count, regRows: afterUpg.registry_db_row_count, mod: afterUpg.multilingual_present });
		check(leg, 'dbVersionUnchangedBetweenAlpha10AndAlpha11ForCleanRollbackGuard', afterUpg.db_version === a10DbVersion && upgProbe.upgrade_result?.db_version_after === a10DbVersion, { a10DbVersion, afterUpgDbv: afterUpg.db_version, probeUpg: upgProbe.upgrade_result });

		let preservedOk = true;
		for (const orig of alpha10Posts) {
			const cur = (await env.runProbe('inspect_post', { blog_id: 1, post_id: orig.post_id })).post;
			if (!cur || cur.post_title !== orig.post_title || cur.post_content !== orig.post_content || cur.permalink !== orig.permalink || cur.post_status !== 'publish') preservedOk = false;
			const r = await env.http({ path: new URL(orig.permalink).pathname, hostHeader: hostMain });
			if (r.status !== 200) preservedOk = false;
		}
		check(leg, 'alpha10PreExistingPostIdsTitlesContentsAndPermalinksByteIdenticalAfterUpgrade', preservedOk, alpha10Posts.map((p) => ({ id: p.post_id, url: p.permalink })));

		await env.http({ path: `/?s339_qmeasure=${env.token}` });
		const qcountA11 = fs.existsSync(qfile) ? Number(fs.readFileSync(qfile, 'utf8').trim()) : 0;
		leg.notes.qcount_front_a11 = qcountA11;
		check(leg, 'frontEndSqlQueryCountOnRootNoRegressionVsAlpha10Baseline', qcountA10 > 0 && qcountA11 > 0 && qcountA11 <= qcountA10 + 3, { qcountA10, qcountA11, allowance: 3 });
		await assertDebugLogClean(leg, env.readDebugLog, 'postUpgradeBaseline');

		// Admin settings page and enabling German via real UI on upgraded Alpha 11.
		const mlSettingsResp = await adminPage.goto(settingsUrl, { waitUntil: 'domcontentloaded' });
		const mlSettingsText = await adminPage.locator('body').innerText();
		check(leg, 'postUpgradeNetworkMultilingualSettingsBrowser200And337CardPresent', mlSettingsResp && mlSettingsResp.status() === 200 && mlSettingsText.includes('Multilingual & Site Groups') && mlSettingsText.includes('Front-end language switcher and fallback'), { status: mlSettingsResp && mlSettingsResp.status(), hasH1: mlSettingsText.includes('Multilingual & Site Groups') });

		const deAdd = await addLanguageViaSettingsUi(adminPage, settingsUrl, { group: 'default', locale: 'de_DE', topology: 'path' });
		const deState = (await env.runProbe('state')).state;
		const deRow = deState.blogs_rows.find((r) => r.path === '/de/');
		const deBlogId = deRow ? Number(deRow.blog_id) : 0;
		const deInfo = deBlogId ? (await env.runProbe('inspect_blog', { blog_id: deBlogId })).blog_info : null;
		check(leg, 'postUpgradeGermanDeDEProvisionedViaRealUiOnDePath', deAdd.status === 200 && deBlogId > 1 && deInfo?.WPLANG === 'de_DE' && deInfo?.home === `${origin}/de`, { deBlogId, wplang: deInfo?.WPLANG, home: deInfo?.home });

		// Link pre-existing Alpha 10 English post to a published German translation via real UI Link existing form.
		const preEn = alpha10Posts[0];
		const deTransSeed = (await env.runProbe('seed_post', { blog_id: deBlogId, title: 'Deutsche Ausgabe des Alpha 10 Beitrags', content: '<p>Deutscher Inhalt verknüpft mit Alpha 10 Beitrag.</p>', status: 'publish', post_author: 1 })).seeded;
		const deTransId = Number(deTransSeed.post_id);
		await openPostEditor(adminPage, `${origin}/wp-admin/post.php?post=${preEn.post_id}&action=edit`);
		await adminPage.selectOption(`#sagnis-mt-sel-${deBlogId}`, String(deTransId));
		const linkRes = await clickExternalMetaboxFormButton(adminPage, `sagnis-mt-link_existing-${preEn.post_id}-${deBlogId}`);
		leg.notes.upgrade_link_res = linkRes;
		const enLinked = (await env.runProbe('inspect_post', { blog_id: 1, post_id: preEn.post_id })).post;
		check(leg, 'postUpgradePreExistingAlpha10EnglishPostLinkedToGermanViaRealEditorUi', linkRes.adminPostBody.includes('action=sagnis_multilingual_link_existing') && Boolean(enLinked && enLinked.link_row && enLinked.translations[String(deBlogId)]?.post_id === deTransId), enLinked && { lr: enLinked.link_row, tr: enLinked.translations });

		const anonCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
		const anonPage = trackPage(leg, await anonCtx.newPage());
		const enOrigHref = new URL(preEn.permalink).href;
		const deTransHref = new URL(deTransSeed.permalink).href;
		const rEnFront = await anonPage.goto(enOrigHref, { waitUntil: 'domcontentloaded' });
		const hlEnUpg = await hreflangMapOnPage(anonPage);
		const canEnUpg = await canonicalInfoOnPage(anonPage);
		const rDeFront = await anonPage.goto(deTransHref, { waitUntil: 'domcontentloaded' });
		const hlDeUpg = await hreflangMapOnPage(anonPage);
		const canDeUpg = await canonicalInfoOnPage(anonPage);
		check(leg, 'postUpgradeLinkedAlpha10EnglishAndGermanFrontEnd200ReciprocalHreflangAndCanonical', rEnFront && rEnFront.status() === 200 && rDeFront && rDeFront.status() === 200 && hlEnUpg['en-US'] === enOrigHref && hlEnUpg['de-DE'] === deTransHref && hlDeUpg['en-US'] === enOrigHref && hlDeUpg['de-DE'] === deTransHref && hlEnUpg['x-default'] === enOrigHref && hlDeUpg['x-default'] === enOrigHref && canEnUpg.count === 1 && canEnUpg.hrefs[0] === enOrigHref && canDeUpg.count === 1 && canDeUpg.hrefs[0] === deTransHref, { enHl: hlEnUpg, deHl: hlDeUpg });
		await assertDebugLogClean(leg, env.readDebugLog, 'upgradeGermanLinkFlow');

		const stateBeforeRollbackDump = (await env.runProbe('state')).state;
		const linksBeforeRollback = stateBeforeRollbackDump.links_count;
		const blogsBeforeRollback = stateBeforeRollbackDump.blogs_count;

		// ---------------- ROLLBACK on separate DB snapshot clone ----------------
		const postDump = path.join(env.envDir, 'post-alpha11-multilingual-state.sql');
		env.dumpDb(postDump);
		const cloneDbName = `${env.dbName}_rb`.replace(/[^A-Za-z0-9_]/g, '_').slice(0, 60);
		dockerDbImport(eng, cloneDbName, postDump);
		check(leg, 'rollbackSnapshotCloneDbCreatedWithAlpha11LanguageDataImported', mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', db: cloneDbName, sql: `SELECT COUNT(*) AS c FROM sagnis_translation_links` }).rows[0].c == linksBeforeRollback, { linksBeforeRollback });

		cloneDir = path.join(workRoot, `${eng.key}-rollback-webroot-${runTag}`);
		fs.rmSync(cloneDir, { recursive: true, force: true });
		fs.mkdirSync(cloneDir, { recursive: true });
		const cloneWpDir = path.join(cloneDir, 'wordpress');
		fs.cpSync(path.join(shared.a10Extract, 'wordpress'), cloneWpDir, { recursive: true });
		const cloneTmpDir = path.join(cloneWpDir, 'wp-content', 'uploads', 'sagnis-test-tmp');
		fs.mkdirSync(cloneTmpDir, { recursive: true });
		let cloneConfig = wpConfigBeforeBuf.toString('utf8');
		cloneConfig = cloneConfig.replace(/define\('DB_NAME',\s*(["']).*?\1\);/, `define('DB_NAME', ${JSON.stringify(cloneDbName)});`);
		cloneConfig = cloneConfig.replace(/define\('WP_TEMP_DIR',\s*(["']).*?\1\);/, `define('WP_TEMP_DIR', ${JSON.stringify(cloneTmpDir)});`);
		fs.writeFileSync(path.join(cloneWpDir, 'wp-config.php'), cloneConfig);

		// Copy test-only mu-plugins and probe into clone webroot (Alpha 10 core never includes them in package).
		fs.mkdirSync(path.join(cloneWpDir, 'wp-content', 'mu-plugins'), { recursive: true });
		fs.copyFileSync(path.join(env.wpDir, 'wp-content', 'mu-plugins', 's339-token.php'), path.join(cloneWpDir, 'wp-content', 'mu-plugins', 's339-token.php'));
		fs.copyFileSync(path.join(env.wpDir, 'wp-content', 'mu-plugins', 's339-test-guard.php'), path.join(cloneWpDir, 'wp-content', 'mu-plugins', 's339-test-guard.php'));
		fs.copyFileSync(path.join(env.wpDir, 's339-internal-probe.php'), path.join(cloneWpDir, 's339-internal-probe.php'));

		const cloneRouter = path.join(cloneDir, 'router.php');
		fs.writeFileSync(cloneRouter, makeRouterPhpCode(cloneWpDir));
		const clonePort = await findFreePort();
		const cloneLogPath = path.join(cloneDir, 'php-server.log');
		await startCloneServer(cloneWpDir, cloneRouter, clonePort, cloneLogPath, hostMain);

		const cloneProbeIssues = [];
		const cloneProbe = async (action, extra = {}) => {
			const r = await httpRaw(clonePort, {
				method: 'POST', path: `/?s339_probe=${env.token}`, hostHeader: hostMain,
				headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action, ...extra }), timeoutMs: 120000,
			});
			const idx = r.body.lastIndexOf('===S339JSON===');
			let parsed = null;
			try { parsed = idx !== -1 ? JSON.parse(r.body.slice(idx + '===S339JSON==='.length).trim()) : { error: 'missing marker' }; }
			catch (e) { parsed = { error: String(e.message || e) }; }
			parsed.__http_status = r.status;
			if (parsed.error || parsed.fatal_caught || parsed.fatal_shutdown_error || r.status !== 200 || (parsed.php_warnings || []).length > 0) {
				cloneProbeIssues.push({ action, status: r.status, err: parsed.error || parsed.fatal_caught || parsed.fatal_shutdown_error, warnings: (parsed.php_warnings || []).slice(0, 3), tail: idx === -1 ? r.body.slice(-800) : undefined });
			}
			return parsed;
		};

		const rbState = (await cloneProbe('state')).state || {};
		check(leg, 'rollbackAlpha10CodeBootsOnCloneDbWithAlpha10DbVersionAndMultisiteConstants', rbState.is_multisite === true && rbState.subdomain_install_const === false && rbState.site_table_width === 5 && rbState.db_version === a10DbVersion && rbState.multilingual_present === false, { dbv: rbState.db_version, a10DbVersion, blogs: rbState.blogs_count });
		check(leg, 'rollbackAlpha10LeavesRegistryLinkTableAndMultipleBlogsNonDestructivelyIntact', rbState.blogs_count === blogsBeforeRollback && rbState.registry_option && rbState.registry_option.version === 1 && rbState.links_table_exists === true && rbState.links_count === linksBeforeRollback && rbState.ms_is_switched === false, { blogs: rbState.blogs_count, expectedBlogs: blogsBeforeRollback, links: rbState.links_count, expectedLinks: linksBeforeRollback });

		// Source code sanity: Alpha 10 bootstrap files never reference multilingual module and pass php -l.
		const a10BootPath = path.join(cloneWpDir, 'wp-includes', 'sagnis', 'bootstrap.php');
		const a10AdminBootPath = path.join(cloneWpDir, 'wp-admin', 'sagnis', 'admin-bootstrap.php');
		const a10BootSrc = fs.readFileSync(a10BootPath, 'utf8');
		const a10AdminBootSrc = fs.readFileSync(a10AdminBootPath, 'utf8');
		const lint1 = spawnSync('php', ['-l', a10BootPath], { encoding: 'utf8' });
		const lint2 = spawnSync('php', ['-l', a10AdminBootPath], { encoding: 'utf8' });
		check(leg, 'alpha10BootstrapFilesHaveZeroMultilingualRequiresAndPhpLintPasses', !a10BootSrc.includes('multilingual') && !a10AdminBootSrc.includes('multilingual') && lint1.status === 0 && lint2.status === 0, { m1: a10BootSrc.includes('multilingual'), m2: a10AdminBootSrc.includes('multilingual'), l1: lint1.status, l2: lint2.status });

		// Front-end root `/` and German `/de/` post URLs serve HTTP 200 on Alpha 10 stock Multisite.
		const rbRootHttp = await httpRaw(clonePort, { path: '/', hostHeader: hostMain, timeoutMs: 60000 });
		const rbDePostInfo = (await cloneProbe('inspect_post', { blog_id: deBlogId, post_id: deTransId })).post;
		const rbDeUrlObj = rbDePostInfo ? new URL(rbDePostInfo.permalink) : null;
		const rbDeHttp = rbDeUrlObj ? await httpRaw(clonePort, { path: rbDeUrlObj.pathname, hostHeader: hostMain, timeoutMs: 60000 }) : { status: 0, body: '' };
		const rbDeHomeHttp = await httpRaw(clonePort, { path: '/de/', hostHeader: hostMain, timeoutMs: 60000 });
		check(leg, 'rollbackAlpha10FrontEndRootReturns200WithOriginalAlpha10Content', rbRootHttp.status === 200 && rbRootHttp.body.includes('Alpha 10 Root Article One') && !rbRootHttp.body.includes('Fatal error'), { status: rbRootHttp.status });
		check(leg, 'rollbackAlpha10LanguageSubdirectoryBlogAndGermanPostServe200StockMultisite', rbDeHttp.status === 200 && rbDeHttp.body.includes('Deutsche Ausgabe des Alpha 10 Beitrags') && rbDeHomeHttp.status === 200 && rbDePostInfo && rbDePostInfo.mirror_values.length === 1, { dePostStatus: rbDeHttp.status, deHome: rbDeHomeHttp.status, mirrors: rbDePostInfo && rbDePostInfo.mirror_values });

		// wp-login page + admin login + Network Admin sites list + post editor on Alpha 10 over clone DB.
		const rbLoginGet = await httpRaw(clonePort, { path: '/wp-login.php', hostHeader: hostMain, timeoutMs: 60000 });
		const rbLoginPost = await httpRaw(clonePort, {
			method: 'POST', path: '/wp-login.php', hostHeader: hostMain,
			headers: { 'content-type': 'application/x-www-form-urlencoded' },
			body: new URLSearchParams({ log: ADMIN_USER, pwd: ADMIN_PASS, 'wp-submit': 'Log In', redirect_to: `${origin}/wp-admin/` }).toString(),
			timeoutMs: 60000,
		});
		const setC = rbLoginPost.headers['set-cookie'] || [];
		const cookies = (Array.isArray(setC) ? setC : [setC]).map((s) => String(s).split(';')[0]).filter((s) => s.startsWith('wordpress')).join('; ');
		const rbSitesList = await httpRaw(clonePort, { path: '/wp-admin/network/sites.php', hostHeader: hostMain, headers: { Cookie: cookies }, timeoutMs: 60000 });
		const rbPostEdit = await httpRaw(clonePort, { path: `/wp-admin/post.php?post=${preEn.post_id}&action=edit`, hostHeader: hostMain, headers: { Cookie: cookies }, timeoutMs: 60000 });
		check(leg, 'rollbackAlpha10LoginPageAndAuthCookieIssuedCleanly', rbLoginGet.status === 200 && rbLoginGet.body.includes('user_login') && cookies.length > 50, { loginGet: rbLoginGet.status, loginPost: rbLoginPost.status, cookieLen: cookies.length });
		check(leg, 'rollbackAlpha10NetworkSitesListAndPostEditorLoadWithZeroFatals', rbSitesList.status === 200 && rbSitesList.body.includes(hostMain.split(':')[0]) && !rbSitesList.body.includes('Fatal error') && !rbSitesList.body.includes('Uncaught ') && rbPostEdit.status === 200 && !rbPostEdit.body.includes('Fatal error') && !rbPostEdit.body.includes('Uncaught '), { sites: rbSitesList.status, edit: rbPostEdit.status, sitesTail: rbSitesList.status !== 200 ? rbSitesList.body.slice(-600) : undefined });

		const rbDebug = fs.existsSync(path.join(cloneWpDir, 'wp-content', 'debug.log')) ? fs.readFileSync(path.join(cloneWpDir, 'wp-content', 'debug.log'), 'utf8') : '';
		const rbDebugProblems = extractDebugProblems(rbDebug);
		check(leg, 'rollbackCloneDebugLogAndProbesHaveZeroWarningsFatalsNotices', rbDebugProblems.length === 0 && cloneProbeIssues.length === 0, { rbDebugProblems, cloneProbeIssues });
		check(leg, 'rollbackAllCloneProbesCleanSwitchStackAndLinksMirrorsIntact', (await cloneProbe('global_mirror_invariant')).invariant_errors?.length === 0, cloneProbeIssues);
		leg.notes.rollback_user_note = 'Rolling back to Alpha 10 removes the language-linking UI, but language blogs continue serving as ordinary Multisite sites with content preserved and translation link rows/mirrors left intact non-destructively.';

		return finalizeLeg(leg, env);
	} catch (e) {
		leg.harness_error = String(e && e.stack || e);
		await captureFailureArtifacts(leg);
		return finalizeLeg(leg, env);
	} finally {
		if (Object.values(leg.checks).some((v) => !v) || leg.browserErrors.length > 0 || (env && env.probeIssues.length > 0)) {
			await captureFailureArtifacts(leg);
			finalizeLeg(leg, env);
		}
		await closeLegPages(leg);
		if (cloneSrv) {
			try { process.kill(-cloneSrv.pid, 'SIGKILL'); } catch {}
			try { cloneSrv.kill('SIGKILL'); } catch {}
			activePhpServers.delete(cloneSrv);
		}
		env.stopServer();
	}
}

// ---------------------------------------------------------------------------
// B.2 Playground/SQLite leg (project smoke.mjs CLI pattern — smoke.mjs untouched).
// ---------------------------------------------------------------------------

async function runPlaygroundLeg(workRoot, browser) {
	const leg = createLegTracker('playground_sqlite');
	const pgRoot = path.join(workRoot, 'playground-leg');
	fs.mkdirSync(pgRoot, { recursive: true });
	const siteDir = path.join(pgRoot, 'site');
	fs.mkdirSync(siteDir, { recursive: true });
	execFileSync('unzip', ['-q', zipPath, '-d', siteDir]);
	const wpDir = path.join(siteDir, 'wordpress');
	const port = await findFreePort();
	const base = `http://127.0.0.1:${port}`;
	const settingsUrl = `${base}/wp-admin/network/settings.php?page=sagnis-multilingual`;

	const token = crypto.randomBytes(24).toString('hex');
	fs.mkdirSync(path.join(wpDir, 'wp-content', 'mu-plugins'), { recursive: true });
	fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's339-token.php'), `<?php
if ( ! defined( 'S339_TOKEN' ) ) { define( 'S339_TOKEN', ${JSON.stringify(token)} ); }
if ( ! defined( 'S339_PROBE_FILE' ) ) { define( 'S339_PROBE_FILE', ABSPATH . 's339-internal-probe.php' ); }
`);
	fs.writeFileSync(path.join(wpDir, 'wp-content', 'mu-plugins', 's339-test-guard.php'), makeMuPluginCode());
	fs.writeFileSync(path.join(wpDir, 's339-internal-probe.php'), makeProbePhpCode());

	const versionPhp = execFileSync('unzip', ['-p', zipPath, 'wordpress/wp-includes/version.php'], { encoding: 'utf8' });
	const wpFullVersion = versionPhp.match(/^\$wp_version\s*=\s*'([^']+)'/m)?.[1] || '7.2';
	const expectedWpShort = wpFullVersion.split('.').slice(0, 2).join('.');

	let child = null;
	let childExited = false;
	const pgLogTail = [];
	const recordLog = (chunk) => {
		for (const line of String(chunk).split('\n')) {
			if (!line.trim()) continue;
			pgLogTail.push(line);
			if (pgLogTail.length > 120) pgLogTail.shift();
		}
	};
	const killTree = () => {
		if (!child || child.exitCode !== null || child.signalCode) return;
		try { process.kill(-child.pid, 'SIGKILL'); } catch {}
		try { child.kill('SIGKILL'); } catch {}
	};
	const startServer = () => {
		childExited = false;
		const cliBin = process.env.PLAYGROUND_CLI_BIN || '';
		const cmd = cliBin || 'npx';
		const cargs = cliBin ? ['server'] : ['--yes', `@wp-playground/cli@${PLAYGROUND_CLI_VERSION}`, 'server'];
		cargs.push(
			'--mount-dir-before-install', wpDir, '/wordpress',
			`--wp=${expectedWpShort}`,
			'--php=8.3',
			`--port=${port}`,
			`--site-url=${base}`,
			'--workers=6',
			'--wordpress-install-mode=do-not-attempt-installing',
			'--define-bool', 'WP_DEBUG', 'true',
			'--define-bool', 'WP_DEBUG_LOG', 'true',
			'--define-bool', 'WP_DEBUG_DISPLAY', 'false',
		);
		child = spawn(cmd, cargs, { cwd: pgRoot, env: { ...process.env, NO_COLOR: '1' }, detached: true, stdio: ['ignore', 'pipe', 'pipe'] });
		activePlaygroundChildren.add(child);
		child.stdout.on('data', recordLog);
		child.stderr.on('data', recordLog);
		child.on('exit', () => { childExited = true; });
	};
	const stopServer = async () => {
		const c = child;
		if (!c) return;
		activePlaygroundChildren.delete(c);
		killTree();
		await Promise.race([
			new Promise((resolve) => c.once('exit', resolve)),
			sleep(10000),
		]);
		if (child === c) child = null;
	};

	const pgProbeIssues = [];
	const pgFetch = async (urlPath, opts = {}) => {
		const res = await fetch(base + urlPath, { signal: AbortSignal.timeout(opts.timeoutMs || 120000), redirect: opts.redirect || 'follow', method: opts.method || 'GET', headers: opts.headers || {}, body: opts.body });
		const text = await res.text();
		return { status: res.status, headers: res.headers, text, url: res.url };
	};
	const pgProbe = async (action, extra = {}) => {
		const r = await pgFetch(`/?s339_probe=${token}`, { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify({ action, ...extra }), timeoutMs: 240000 });
		const idx = r.text.lastIndexOf('===S339JSON===');
		let parsed = null;
		if (idx !== -1) { try { parsed = JSON.parse(r.text.slice(idx + '===S339JSON==='.length).trim()); } catch (e) { parsed = { __err: e.message }; } }
		else parsed = { __err: 'missing marker' };
		parsed.__http_status = r.status;
		if (parsed.__err || parsed.fatal_caught || parsed.fatal_shutdown_error || r.status !== 200 || (parsed.php_warnings || []).length > 0) {
			pgProbeIssues.push({ action, status: r.status, err: parsed.__err || parsed.fatal_caught || parsed.fatal_shutdown_error, warnings: (parsed.php_warnings || []).slice(0, 3), tail: idx === -1 ? r.text.slice(-800) : undefined });
		}
		return parsed;
	};
	const pgFront = async (urlPath) => {
		const sep = urlPath.includes('?') ? '&' : '?';
		const r = await pgFetch(`${urlPath}${sep}s339_front=${token}`);
		let json = null; try { json = JSON.parse(r.text); } catch {}
		return { status: r.status, json };
	};
	const readPgDebug = () => { try { return fs.readFileSync(path.join(wpDir, 'wp-content', 'debug.log'), 'utf8'); } catch { return ''; } };

	log(`START playground_sqlite on ${base}`);
	try {
		startServer();
		// Phase 1: install from packaged ZIP via HTTP install.php (exact smoke.mjs pattern).
		const deadline = Date.now() + 240000;
		let installBody = '';
		while (Date.now() < deadline) {
			if (childExited) throw new Error(`Playground CLI exited early:\n${pgLogTail.slice(-30).join('\n')}`);
			try {
				const r = await pgFetch('/wp-admin/install.php', { timeoutMs: 10000 });
				if (r.status === 200 && (r.text.includes('weblog_title') || r.text.includes('Already Installed'))) { installBody = r.text; break; }
			} catch (e) {
				if (e && /Server returned/.test(e.message)) throw e;
			}
			await sleep(2000);
		}
		if (!installBody) throw new Error(`Timed out waiting for Playground install.php:\n${pgLogTail.slice(-30).join('\n')}`);
		if (installBody.includes('weblog_title')) {
			const inst = await pgFetch('/wp-admin/install.php?step=2', {
				method: 'POST',
				headers: { 'content-type': 'application/x-www-form-urlencoded' },
				timeoutMs: 180000,
				body: new URLSearchParams({
					weblog_title: 'S339 Playground Multilingual', user_name: ADMIN_USER, admin_password: ADMIN_PASS, admin_password2: ADMIN_PASS,
					admin_email: 'playground@example.test', blog_public: '1', pw_weak: '1', language: 'en_US', Submit: 'Install WordPress',
				}).toString(),
			});
			check(leg, 'playgroundFreshPackagedZipInstallSuccess', inst.status >= 200 && inst.status < 400 && (inst.text.includes('Success!') || inst.text.includes('Sagnis has been installed')), { status: inst.status, tail: inst.text.slice(-600) });
		}
		await stopServer();
		fs.rmSync(path.join(wpDir, 'wp-content', 'debug.log'), { force: true });

		// Phase 2: restart with zero Multisite define flags to prove persistence (exact smoke.mjs pattern).
		startServer();
		const pgReadyDeadline = Date.now() + 240000;
		let pgReady = false;
		while (Date.now() < pgReadyDeadline) {
			if (childExited) throw new Error(`Playground CLI exited early after restart:\n${pgLogTail.slice(-30).join('\n')}`);
			try {
				const r = await pgFetch('/wp-login.php', { timeoutMs: 10000 });
				if (r.status === 200) { pgReady = true; break; }
			} catch {}
			await sleep(2000);
		}
		if (!pgReady) throw new Error(`Playground server did not become ready after restart:\n${pgLogTail.slice(-30).join('\n')}`);
		const pgBase = (await pgProbe('state')).state || {};
		leg.notes.playground_baseline = pgBase;
		check(leg, 'playgroundBootsPersistedMultisiteOneSiteFromPackagedZipAfterRestart', pgBase.is_multisite === true && pgBase.subdomain_install_const === false && pgBase.blogs_count === 1 && Number(pgBase.blogs_table_count) === 1, { ms: pgBase.is_multisite, blogs: pgBase.blogs_count, sub: pgBase.subdomain_install_const });

		const adminCtx = await browser.newContext({ viewport: { width: 1360, height: 960 } });
		const adminPage = trackPage(leg, await adminCtx.newPage());
		await loginViaForm(adminPage, `${base}/wp-login.php`);
		const mlSettings = await adminPage.goto(settingsUrl, { waitUntil: 'domcontentloaded' });
		check(leg, 'playgroundMultilingualSettingsPage200WithBothCards', mlSettings && mlSettings.status() === 200 && (await adminPage.locator('.sagnis-multilingual-routing-card').count()) === 1 && (await adminPage.evaluate(() => document.querySelectorAll('form form').length)) === 0, mlSettings && mlSettings.status());

		const deAdd = await addLanguageViaSettingsUi(adminPage, settingsUrl, { group: 'default', locale: 'de_DE', topology: 'path' });
		const b2Info = (await pgProbe('inspect_blog', { blog_id: 2 })).blog_info || {};
		check(leg, 'playgroundGermanProvisionedViaRealUiOnDeSubdirectory', deAdd.status === 200 && b2Info.WPLANG === 'de_DE' && b2Info.wp_blogs_row?.path === '/de/' && b2Info.home === `${base}/de` && b2Info.get_blog_prefix !== pgBase.base_prefix, { wplang: b2Info.WPLANG, home: b2Info.home, prefix: b2Info.get_blog_prefix, base: pgBase.base_prefix });

		const enSeed = (await pgProbe('seed_post', { blog_id: 1, title: 'Playground English Article', content: '<p>Playground English body content marker.</p>', status: 'publish', post_author: 1 })).seeded;
		// Link German counterpart via real UI Create translation from English editor, then fill/publish via UI (fallback probe publish on slow wasm UI).
		await openPostEditor(adminPage, `${base}/wp-admin/post.php?post=${enSeed.post_id}&action=edit`);
		const dupPg = await clickExternalMetaboxFormButton(adminPage, `sagnis-mt-duplicate-${enSeed.post_id}-2`);
		const pgDePostId = Number(new URL(dupPg.landedUrl).searchParams.get('post') || 0);
		leg.notes.playground_dup = dupPg;
		let pgDePost = pgDePostId > 0 ? (await pgProbe('inspect_post', { blog_id: 2, post_id: pgDePostId })).post : null;
		if (pgDePost && pgDePost.post_status === 'draft') {
			// Try real UI publish first; fallback deterministic update_post to avoid wasm Gutenberg pre-publish slowness.
			let uiPublished = false;
			try {
				await dismissEditorModals(adminPage);
				await publishBlockPostViaUi(adminPage, 'Playground Deutsche Ausgabe', 'Deutscher Playground Inhalt.');
				const deadline = Date.now() + 20000;
				while (Date.now() < deadline) {
					const p = (await pgProbe('inspect_post', { blog_id: 2, post_id: pgDePostId })).post;
					if (p && p.post_status === 'publish') { uiPublished = true; pgDePost = p; break; }
					await sleep(1200);
				}
			} catch {}
			leg.notes.playground_publish_via = uiPublished ? 'ui' : 'probe_after_ui_link';
			if (!uiPublished) {
				await pgProbe('update_post', { blog_id: 2, post_id: pgDePostId, post_title: 'Playground Deutsche Ausgabe', post_content: '<p>Deutscher Playground Inhalt.</p>', post_status: 'publish' });
				pgDePost = (await pgProbe('inspect_post', { blog_id: 2, post_id: pgDePostId })).post;
			}
		}
		check(leg, 'playgroundGermanPostLinkedAndPublishedReady', Boolean(pgDePost) && pgDePost.post_status === 'publish' && Boolean(pgDePost.link_row), pgDePost && { id: pgDePost.ID, status: pgDePost.post_status, link: pgDePost.link_row });

		const enUrl = enSeed.permalink;
		const deUrl = pgDePost.permalink;
		const enHref = new URL(enUrl).href;
		const deHref = new URL(deUrl).href;

		const anonCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
		const anonPage = trackPage(leg, await anonCtx.newPage());
		const rEn = await anonPage.goto(enHref, { waitUntil: 'domcontentloaded' });
		const hlEn = await hreflangMapOnPage(anonPage);
		const canEn = await canonicalInfoOnPage(anonPage);
		const swEn = await switcherInfoOnPage(anonPage);
		const rDe = await anonPage.goto(deHref, { waitUntil: 'domcontentloaded' });
		const hlDe = await hreflangMapOnPage(anonPage);
		const canDe = await canonicalInfoOnPage(anonPage);
		const htmlLangDe = (await anonPage.locator('html').getAttribute('lang')) || '';
		const expectedPgHl = { 'en-US': enHref, 'de-DE': deHref, 'x-default': enHref };
		check(leg, 'playgroundFrontEndEnglishAndGerman200WithPerLanguageCanonicalAndHtmlLang', rEn && rEn.status() === 200 && rDe && rDe.status() === 200 && htmlLangDe.startsWith('de') && canEn.count === 1 && canEn.hrefs[0] === enHref && canDe.count === 1 && canDe.hrefs[0] === deHref, { en: rEn && rEn.status(), de: rDe && rDe.status(), lang: htmlLangDe, canEn, canDe });
		check(leg, 'playgroundHreflangPairReciprocalBetweenRootAndDe', JSON.stringify(Object.keys(hlEn).sort()) === JSON.stringify(['de-DE', 'en-US', 'x-default']) && hlEn['en-US'] === expectedPgHl['en-US'] && hlEn['de-DE'] === expectedPgHl['de-DE'] && hlDe['en-US'] === enHref && hlDe['de-DE'] === deHref && hlDe['x-default'] === enHref, { hlEn, hlDe });

		const swHostsOk = swEn.links.length === 2 && swEn.links.every((l) => new URL(l.href).host === `127.0.0.1:${port}` && l.href.startsWith('http://'));
		check(leg, 'playgroundSwitcherFooterLinksAbsoluteLoopbackWithPortAndGermanUrl', swEn.navCount === 1 && swEn.firstVisible && swHostsOk && swEn.links.some((l) => new URL(l.href).href === deHref), swEn);

		// Click switcher German link via real browser and verify navigation to /de/ page 200.
		await anonPage.goto(enHref, { waitUntil: 'domcontentloaded' });
		await Promise.all([
			anonPage.waitForNavigation({ timeout: 45000, waitUntil: 'domcontentloaded' }).catch(() => {}),
			anonPage.locator('nav.sagnis-language-switcher a[hreflang="de-DE"]').first().click(),
		]);
		check(leg, 'playgroundSwitcherLinkClickNavigatesToGermanUrl200', new URL(anonPage.url()).href === deHref && (await anonPage.locator('body').innerText()).includes('Deutscher Playground'), { url: anonPage.url() });

		const fEn = await pgFront(new URL(enHref).pathname);
		const fDe = await pgFront(new URL(deHref).pathname);
		check(leg, 'playgroundPerLanguageGetLocaleDeDEAndEnUSViaFrontProbe', fEn.json?.locale === 'en_US' && fEn.json?.blog_id === 1 && fDe.json?.locale === 'de_DE' && fDe.json?.blog_id === 2, { fEn: fEn.json, fDe: fDe.json });

		// Deactivation -> 301 -> reactivation on Playground.
		const offPg = await toggleLanguageViaSettingsUi(adminPage, settingsUrl, 2, false);
		const r301 = await pgFetch(new URL(deHref).pathname, { redirect: 'manual' });
		const loc301 = r301.headers.get('location') || '';
		check(leg, 'playgroundDeactivateGermanReturns301LocationToEnglishPermalink', offPg.status === 200 && r301.status === 301 && new URL(loc301, base).href === enHref, { off: offPg.status, status: r301.status, loc: loc301, expected: enHref });
		const rFollow = await anonPage.goto(deHref, { waitUntil: 'domcontentloaded' });
		check(leg, 'playgroundAnonymousBrowserFollows301ToEnglish200', rFollow && rFollow.status() === 200 && new URL(anonPage.url()).href === enHref, { status: rFollow && rFollow.status(), url: anonPage.url() });
		const onPg = await toggleLanguageViaSettingsUi(adminPage, settingsUrl, 2, true);
		const rRe = await pgFetch(new URL(deHref).pathname, { redirect: 'manual' });
		// Use a fresh anonymous context so Chromium's in-memory 301 cache from deactivation cannot mask reactivation 200.
		const reCtx = await browser.newContext({ viewport: { width: 1280, height: 900 } });
		const rePage = trackPage(leg, await reCtx.newPage());
		const reBrowser = await rePage.goto(deHref, { waitUntil: 'domcontentloaded' });
		const reHl = await hreflangMapOnPage(rePage);
		const reFinalUrl = rePage.url();
		check(leg, 'playgroundReactivateGermanRestores200OriginalUrlAndHreflang', onPg.status === 200 && rRe.status === 200 && reBrowser && reBrowser.status() === 200 && new URL(reFinalUrl).href === deHref && reHl['de-DE'] === deHref, { onStatus: onPg.status, rRe: rRe.status, browser: reBrowser && reBrowser.status(), finalUrl: reFinalUrl, expected: deHref, hl: reHl });
		await reCtx.close().catch(() => {});

		const debugProblems = extractDebugProblems(readPgDebug());
		leg.debugIssues = debugProblems;
		check(leg, 'playgroundDebugLogZeroPhpWarningsFatalsNotices', debugProblems.length === 0, debugProblems.slice(0, 5));
		const endState = (await pgProbe('state')).state || {};
		check(leg, 'playgroundZeroMailsAndCleanFinalSwitchState', Number(endState.mail_count) === 0 && endState.ms_is_switched === false, endState.mail_count);

		if (Object.values(leg.checks).some((v) => !v) || leg.browserErrors.length > 0 || pgProbeIssues.length > 0) {
			await captureFailureArtifacts(leg);
		}
		await closeLegPages(leg);
		await stopServer();
		leg.probeIssues = pgProbeIssues;
		return finalizeLeg(leg, null);
	} catch (e) {
		leg.harness_error = String(e && e.stack || e);
		leg.notes.playground_log_tail = pgLogTail.slice(-40).join('\n');
		leg.probeIssues = pgProbeIssues;
		await captureFailureArtifacts(leg);
		await stopServer().catch(() => {});
		return finalizeLeg(leg, null);
	}
}

// ---------------------------------------------------------------------------
// Orchestration & process/container lifecycle hygiene.
// ---------------------------------------------------------------------------

let cleanedUp = false;
const workRootsToClean = [];
function cleanupSync() {
	if (cleanedUp) return;
	cleanedUp = true;
	for (const s of activePhpServers) {
		try { process.kill(-s.pid, 'SIGKILL'); } catch {}
		try { s.kill('SIGKILL'); } catch {}
	}
	activePhpServers.clear();
	for (const c of activePlaygroundChildren) {
		try { process.kill(-c.pid, 'SIGKILL'); } catch {}
		try { c.kill('SIGKILL'); } catch {}
	}
	activePlaygroundChildren.clear();
	for (const c of activeContainers) {
		try { spawnSync('docker', ['rm', '-f', '-v', c], { stdio: 'ignore' }); } catch {}
	}
	activeContainers.clear();
	for (const wr of workRootsToClean) {
		try { fs.rmSync(wr, { recursive: true, force: true }); } catch {}
	}
}

process.on('exit', cleanupSync);
for (const sig of ['SIGINT', 'SIGTERM']) {
	process.on(sig, () => {
		cleanupSync();
		process.exit(sig === 'SIGINT' ? 130 : 143);
	});
}

async function startEngines(workRoot, needMysql, needMariadb) {
	const engines = {};
	for (const spec of [{ key: 'mysql', image: 'mysql:8.4', needed: needMysql }, { key: 'mariadb', image: 'mariadb:11.4', needed: needMariadb }]) {
		if (!spec.needed) continue;
		const port = await findFreePort();
		const pass = crypto.randomBytes(10).toString('hex');
		const cname = `s339-${spec.key}-${process.pid}-${crypto.randomBytes(3).toString('hex')}`;
		const dr = spawnSync('docker', ['run', '-d', '--name', cname, '-e', `MYSQL_ROOT_PASSWORD=${pass}`, '-e', `MARIADB_ROOT_PASSWORD=${pass}`, '-p', `127.0.0.1:${port}:3306`, spec.image], { encoding: 'utf8' });
		if (dr.status !== 0) throw new Error(`docker run failed for ${spec.image}: ${dr.stderr}`);
		activeContainers.add(cname);
		engines[spec.key] = { key: spec.key, image: spec.image, port, pass, cname };
	}
	for (const eng of Object.values(engines)) {
		let ok = false;
		for (let i = 0; i < 120; i++) {
			try {
				eng.version = mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'version' }).version;
				ok = true; break;
			} catch {}
			await sleep(2000);
		}
		if (!ok) throw new Error(`Engine ${eng.key} did not become ready in time`);
		const incompatible = new Set(['NO_ZERO_DATE', 'ONLY_FULL_GROUP_BY', 'STRICT_TRANS_TABLES', 'STRICT_ALL_TABLES', 'TRADITIONAL', 'ANSI', 'NO_BACKSLASH_ESCAPES']);
		const cur = mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', sql: 'SELECT @@GLOBAL.sql_mode AS mode' }).rows[0].mode;
		const kept = (cur ? cur.split(',') : []).map((m) => m.trim()).filter((m) => m && !incompatible.has(m.toUpperCase()));
		mysqlAdmin({ host: '127.0.0.1', port: eng.port, user: 'root', password: eng.pass, action: 'scalar', sql: `SET GLOBAL sql_mode='${kept.join(',')}'` });
		const dumpBin = execFileSync('docker', ['exec', eng.cname, 'sh', '-c', 'command -v mariadb-dump || command -v mysqldump'], { encoding: 'utf8' }).trim().split('\n').filter(Boolean).pop().trim();
		const clientBin = execFileSync('docker', ['exec', eng.cname, 'sh', '-c', 'command -v mariadb || command -v mysql'], { encoding: 'utf8' }).trim().split('\n').filter(Boolean).pop().trim();
		eng.dumpBin = dumpBin;
		eng.clientBin = clientBin;
		eng.sql_mode_configured = kept.join(',');
		log(`Engine ${eng.key} (${eng.image}) ready: ${eng.version}, dump=${dumpBin}, client=${clientBin}`);
	}
	return engines;
}

async function main() {
	const startedMs = Date.now();
	if (!fs.existsSync(zipPath)) throw new Error(`Package ZIP not found: ${zipPath}`);
	const zipListing = execFileSync('unzip', ['-Z1', zipPath], { encoding: 'utf8', maxBuffer: 64 * 1024 * 1024 }).split('\n').map((s) => s.trim()).filter(Boolean);
	const importerEntries = zipListing.filter((n) => n.toLowerCase().includes('wordpress-importer'));
	if (importerEntries.length > 0) throw new Error(`Packaged ZIP contains wordpress-importer files: ${importerEntries.slice(0, 5).join(', ')}`);
	for (const required of ['wordpress/wp-includes/sagnis/multilingual.php', 'wordpress/wp-includes/sagnis/multilingual-links.php', 'wordpress/wp-includes/sagnis/multilingual-routing.php', 'wordpress/wp-includes/sagnis/multilingual-integrations.php', 'wordpress/wp-admin/sagnis/multilingual-admin.php']) {
		if (!zipListing.includes(required)) throw new Error(`Packaged ZIP missing module file ${required}`);
	}
	fs.mkdirSync(artifactDir, { recursive: true });

	const runTag = crypto.randomBytes(4).toString('hex');
	const workRoot = fs.mkdtempSync(path.join(os.tmpdir(), 's339-e2e-'));
	workRootsToClean.push(workRoot);

	const report = {
		ticket: 339,
		started_at: new Date().toISOString(),
		zip_path: zipPath,
		zip_sha256: sha256File(zipPath),
		zip_importer_entries: importerEntries,
		pinned_assets: {
			importer: { version: IMPORTER_VERSION, url: IMPORTER_URL, sha256: IMPORTER_SHA256 },
			alpha10: { build: ALPHA10_BUILD, url: `${ALPHA10_RELEASE_BASE}.zip`, sha256: ALPHA10_PINNED_SHA256 },
		},
		host_php_version: execFileSync('php', ['-r', 'echo PHP_VERSION;'], { encoding: 'utf8' }).trim(),
		engines: {},
		legs: {},
		summary: {},
	};

	let browser = null;
	let fatalError = null;
	let expectedTotalLegs = 0;
	try {
		// Download pinned external assets (only needed for legs that use them).
		const needNative = shouldRunGroup('native');
		const needPlayground = shouldRunGroup('playground');
		const needUpgrade = shouldRunGroup('upgrade');
		const needMysql = (needNative || needUpgrade) && engineFilter('mysql');
		const needMariadb = (needNative || needUpgrade) && engineFilter('mariadb');

		let shared = { importerPluginPath: null, a10Extract: null, a10Zip: null, zipImporterEntries: importerEntries.length };
		if (needNative || needUpgrade) {
			shared = { ...shared, ...(await installPinnedAssets(workRoot)), zipImporterEntries: importerEntries.length };
		}
		const engines = await startEngines(workRoot, needMysql, needMariadb);
		report.engines = Object.fromEntries(Object.entries(engines).map(([k, e]) => [k, { image: e.image, version: e.version, sql_mode_configured: e.sql_mode_configured }]));

		expectedTotalLegs = (engines.mysql ? (needNative ? 1 : 0) + (needUpgrade ? 1 : 0) : 0)
			+ (engines.mariadb ? (needNative ? 1 : 0) + (needUpgrade ? 1 : 0) : 0)
			+ (needPlayground ? 1 : 0);

		browser = await launchChromium();
		const branches = [];
		if (engines.mysql) {
			const eng = engines.mysql;
			branches.push((async () => {
				if (needNative) {
					const r = await runNativeMain(eng, workRoot, runTag, browser, shared);
					report.legs[r.key] = r;
					log(`LEG DONE ${r.key}: ${r.overall_classification} checks=${r.check_counts.passed}/${r.check_counts.total} duration=${r.duration_ms}ms`);
				}
				if (needUpgrade) {
					const r = await runUpgradeRollback(eng, workRoot, runTag, browser, shared);
					report.legs[r.key] = r;
					log(`LEG DONE ${r.key}: ${r.overall_classification} checks=${r.check_counts.passed}/${r.check_counts.total} duration=${r.duration_ms}ms`);
				}
			})());
		}
		if (engines.mariadb) {
			const eng = engines.mariadb;
			branches.push((async () => {
				if (needNative) {
					const r = await runNativeMain(eng, workRoot, runTag, browser, shared);
					report.legs[r.key] = r;
					log(`LEG DONE ${r.key}: ${r.overall_classification} checks=${r.check_counts.passed}/${r.check_counts.total} duration=${r.duration_ms}ms`);
				}
				if (needUpgrade) {
					const r = await runUpgradeRollback(eng, workRoot, runTag, browser, shared);
					report.legs[r.key] = r;
					log(`LEG DONE ${r.key}: ${r.overall_classification} checks=${r.check_counts.passed}/${r.check_counts.total} duration=${r.duration_ms}ms`);
				}
			})());
		}
		if (needPlayground) {
			branches.push((async () => {
				const r = await runPlaygroundLeg(workRoot, browser);
				report.legs[r.key] = r;
				log(`LEG DONE ${r.key}: ${r.overall_classification} checks=${r.check_counts.passed}/${r.check_counts.total} duration=${r.duration_ms}ms`);
			})());
		}
		const settled = await Promise.allSettled(branches);
		const rejected = settled.filter((s) => s.status === 'rejected');
		if (rejected.length) fatalError = rejected.map((r) => String(r.reason && r.reason.stack || r.reason)).join('\n---\n');
	} catch (e) {
		fatalError = String(e && e.stack || e);
		log(`FATAL ORCHESTRATOR ERROR: ${fatalError}`);
	} finally {
		if (browser) { try { await browser.close(); } catch {} }
		report.finished_at = new Date().toISOString();
		report.duration_ms = Date.now() - startedMs;
		const legList = Object.values(report.legs);
		const failedLegs = legList.filter((l) => l.overall_classification !== 'verified');
		if (fatalError) report.fatal_harness_error = fatalError;
		report.summary = {
			expected_legs: expectedTotalLegs,
			total_legs_recorded: legList.length,
			passed_legs: legList.length - failedLegs.length,
			failed_legs: failedLegs.length,
			failed_leg_keys: failedLegs.map((l) => l.key),
			checks_passed: legList.reduce((a, l) => a + (l.check_counts ? l.check_counts.passed : 0), 0),
			checks_total: legList.reduce((a, l) => a + (l.check_counts ? l.check_counts.total : 0), 0),
			browser_errors_total: legList.reduce((a, l) => a + l.browserErrors.length, 0),
			probe_issues_total: legList.reduce((a, l) => a + l.probeIssues.length, 0),
			php_debug_issues_total: legList.reduce((a, l) => a + l.debugIssues.length, 0),
			passed: !fatalError && legList.length > 0 && legList.length === expectedTotalLegs && failedLegs.length === 0,
			wall_time_seconds: Math.round(report.duration_ms / 100) / 10,
		};
		fs.mkdirSync(path.dirname(reportPath), { recursive: true });
		fs.writeFileSync(reportPath, JSON.stringify(report, null, 2));
		cleanupSync();
	}

	const s = report.summary;
	log(`SUMMARY passed=${s.passed} legs=${s.passed_legs}/${s.total_legs_recorded} checks=${s.checks_passed}/${s.checks_total} browserErrors=${s.browser_errors_total} probeIssues=${s.probe_issues_total} phpDebugIssues=${s.php_debug_issues_total} wall=${s.wall_time_seconds}s report=${reportPath}`);
	process.exit(s.passed ? 0 : 1);
}

main().catch((e) => {
	console.error('Unhandled fatal:', e && e.stack || e);
	cleanupSync();
	process.exit(1);
});

