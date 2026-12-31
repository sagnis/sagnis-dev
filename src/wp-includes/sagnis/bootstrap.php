<?php
/**
 * Sagnis distribution runtime bootstrap.
 *
 * Loaded from wp-settings.php by patches/core/0001-load-sagnis-bootstrap.patch.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/brand.php';
sagnis_i18n_register_hooks();
require_once __DIR__ . '/identity.php';
require_once __DIR__ . '/avatar.php';
require_once __DIR__ . '/defaults.php';
require_once __DIR__ . '/core-updates.php';
require_once __DIR__ . '/site-health.php';
require_once __DIR__ . '/installer.php';
require_once __DIR__ . '/multisite-membership.php';
if ( is_admin() ) {
	// Add Site handler and form renderer are only called from wp-admin/network/site-new.php (#331).
	require_once __DIR__ . '/site-creation.php';
}
require_once __DIR__ . '/site-table-limits.php';
require_once __DIR__ . '/urls.php';
// Pure admin-screen modules and release-check notice/force-check hooks load only in wp-admin (#331).
// Update policy filters live in core-updates.php (eager above) and stay active on front-end and cron.
if ( is_admin() ) {
	require_once __DIR__ . '/settings.php';
	require_once __DIR__ . '/updates-ui.php';
	require_once __DIR__ . '/dashboard.php';
}
require_once __DIR__ . '/errors.php';
require_once __DIR__ . '/site-icon.php';
if ( is_admin() ) {
	require_once __DIR__ . '/admin-help.php';
}
require_once __DIR__ . '/color-scheme.php';
require_once __DIR__ . '/sample-data.php';
require_once __DIR__ . '/editor.php';
require_once __DIR__ . '/calls-home.php';
if ( is_admin() ) {
	require_once __DIR__ . '/release-check.php';
}
require_once __DIR__ . '/plugin-activation-policy.php';
require_once __DIR__ . '/legacy-ajax.php';
sagnis_register_legacy_ajax_hooks();
add_action( 'parse_request', 'sagnis_route_legacy_ajax_request', 0 );
add_action( 'template_redirect', 'sagnis_maybe_redirect_legacy_ajax', 0 );

if ( is_admin() && file_exists( ABSPATH . 'wp-admin/sagnis/bootstrap.php' ) ) {
	require_once ABSPATH . 'wp-admin/sagnis/bootstrap.php';
}
