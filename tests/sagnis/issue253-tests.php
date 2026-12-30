<?php
/**
 * Issue #253 tests: verifies the approved site-table width migration design plan
 * document and cross-links, and asserts implementation remains deferred (no
 * width-changing migration code shipped in Alpha 9).
 */

$root = dirname( __DIR__, 2 );
$plan_path = $root . '/docs/site-table-width-migration-plan.md';
$layout_path = $root . '/docs/multisite-table-layout.md';

$failures = array();
function s253_ok( $cond, $msg ) {
	global $failures;
	if ( ! $cond ) {
		$failures[] = $msg;
		fwrite( STDERR, "FAIL: $msg\n" );
	}
}

s253_ok( is_file( $plan_path ), 'Design plan doc docs/site-table-width-migration-plan.md exists' );
$plan = is_file( $plan_path ) ? (string) file_get_contents( $plan_path ) : '';
$layout = is_file( $layout_path ) ? (string) file_get_contents( $layout_path ) : '';

$required_snippets = array(
	'implementation deferred' => 'explicit deferral status',
	'Width changes are explicit, authenticated migrations only' => 'authenticated migration principle',
	'WP-CLI' => 'WP-CLI first surface',
	'wp sagnis table-width status' => 'status command',
	'wp sagnis table-width plan' => 'dry-run plan command',
	'wp sagnis table-width run' => 'run command',
	'wp sagnis table-width resume' => 'resume command',
	'wp sagnis table-width rollback' => 'rollback command',
	'--backup-manifest' => 'verified backup manifest requirement',
	'Rollback restores table names and layout metadata only' => 'structural-only rollback boundary',
	'backup-based' => 'backup-based data recovery',
	'excluded' => 'unknown/plugin tables excluded from silent renaming',
	'--table-map' => 'explicit reviewed table map for plugin tables',
	'64-character identifier limit' => '64-char identifier validation',
	'GET_LOCK' => 'exclusive advisory lock design',
	'maintenance' => 'maintenance mode design',
	'in_progress' => 'resumable step states',
	'usermeta' => 'usermeta capability key handling',
	'capabilities' => 'capability meta_key rewrite',
	'user_level' => 'user_level meta_key rewrite',
	'sitemeta' => 'sitemeta metadata update step',
	'wp-config.php' => 'wp-config.php atomic update step',
	'only after verification' => 'metadata updated after verification',
	'MySQL 8.4' => 'MySQL validation matrix',
	'MariaDB 11.4' => 'MariaDB validation matrix',
	'information_schema_stats_expiry' => 'live auto-increment counter read without stats cache',
	'views' => 'view inventory handling',
	'foreign key' => 'foreign key preflight check',
);

foreach ( $required_snippets as $needle => $label ) {
	s253_ok( false !== strpos( $plan, $needle ), "Plan contains required element ($label): '$needle'" );
}

// Ensure no silent automatic renaming claim and rollback data boundary are clearly stated.
s253_ok( false !== strpos( $plan, 'never silently renamed' ) || false !== strpos( $plan, 'excluded from silent renaming' ), 'Plan explicitly forbids silent renaming of unmapped plugin tables' );
s253_ok( false !== strpos( $layout, 'docs/site-table-width-migration-plan.md' ), 'Layout doc links to #253 migration plan' );
s253_ok( false !== strpos( $layout, 'minimum' ) && false !== strpos( $layout, 'never a maximum' ), 'Layout doc documents #252 minimum-width policy' );

// Approved deferral check: no executable width-migration module/command shipped yet in src/.
s253_ok( ! is_file( $root . '/src/wp-includes/sagnis/site-table-width-migration.php' ), 'Alpha 9 keeps width migration implementation deferred (no migration engine file present)' );
$bootstrap = (string) file_get_contents( $root . '/src/wp-includes/sagnis/bootstrap.php' );
s253_ok( false === strpos( $bootstrap, "table-width plan" ) && false === strpos( $bootstrap, 'width_migration' ), 'Runtime bootstrap does not register deferred width migration engine hooks' );

if ( ! empty( $failures ) ) {
	fwrite( STDERR, count( $failures ) . " assertion(s) failed.\n" );
	exit( 1 );
}

echo "Issue #253 width-migration design plan tests passed (" . count( $required_snippets ) . " content checks plus cross-link and deferral checks).\n";
