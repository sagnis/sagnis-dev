<?php
/**
 * Structure and shared gettext helper tests for #333 (Wave 1 and onward).
 *
 * Wave 1 checks mechanical invariants that hold both before and after Wave 2/3:
 * - docs/architecture.md module-map current-path parity with tracked module files.
 * - ABSPATH guard on every Sagnis module file.
 * - Zero sagnis_ underscore hook tags in Sagnis runtime modules.
 * - Zero undocumented anonymous closures on hooks (only ms-layout.php width binding).
 * - Shared gettext helpers sagnis_i18n_translate_map and sagnis_apply_token_rules_or_map
 *   preserve token-first precedence, non-recursive domain lookup, and map fallback.
 */

$root = dirname( __DIR__, 2 );
$tests = 0;
$check = static function ( $cond, $msg ) use ( &$tests ) {
	++$tests;
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$msg}\n" );
		exit( 1 );
	}
};

// 1. docs/architecture.md current-path module map parity.
$doc = (string) file_get_contents( $root . '/docs/architecture.md' );
$check( '' !== $doc, 'docs/architecture.md exists and is non-empty' );
preg_match_all( '/^\|\s*`(src\/wp-(?:includes|admin)\/sagnis\/[^`]+\.php)`\s*\|/m', $doc, $m );
$listed_paths = array_unique( $m[1] );
$actual_files = array_merge(
	glob( $root . '/src/wp-includes/sagnis/*.php' ) ?: array(),
	glob( $root . '/src/wp-admin/sagnis/*.php' ) ?: array()
);
$actual_rel = array();
foreach ( $actual_files as $f ) {
	$actual_rel[] = ltrim( substr( $f, strlen( $root ) ), '/' );
}
sort( $listed_paths );
sort( $actual_rel );
$check( $listed_paths === $actual_rel, 'docs/architecture.md current-path module map matches all Sagnis module PHP files (' . count( $actual_rel ) . ')' );
$check( count( $m[1] ) === count( $listed_paths ), 'docs/architecture.md module map has no duplicate module rows' );

// 1b. Zero duplicate basenames across Sagnis module directories (Wave 3 invariant).
$basenames = array_map( 'basename', $actual_files );
$check( count( $basenames ) === count( array_unique( $basenames ) ), 'Zero duplicate Sagnis module basenames across wp-includes and wp-admin directories' );

// 2. Per-module mechanical invariants (ABSPATH guard, sagnis.* hooks, no closures on hooks).
foreach ( $actual_files as $file ) {
	$code  = (string) file_get_contents( $file );
	$short = ltrim( substr( $file, strlen( $root ) ), '/' );
	$check( false !== strpos( $code, "if ( ! defined( 'ABSPATH' ) )" ), $short . ' contains ABSPATH guard' );
	$check( ! preg_match( '/\b(?:apply_filters|do_action|add_filter|add_action)\s*\(\s*[\'"]sagnis_/', $code ), $short . ' has no sagnis_ underscore hook tags' );

	// Token scan for add_action/add_filter calls receiving an anonymous closure in first two args.
	$tokens = token_get_all( $code );
	$count  = count( $tokens );
	for ( $i = 0; $i < $count; ++$i ) {
		if ( is_array( $tokens[ $i ] ) && T_STRING === $tokens[ $i ][0] && in_array( $tokens[ $i ][1], array( 'add_action', 'add_filter' ), true ) ) {
			$j = $i + 1;
			while ( $j < $count && is_array( $tokens[ $j ] ) && T_WHITESPACE === $tokens[ $j ][0] ) { ++$j; }
			if ( $j >= $count || '(' !== $tokens[ $j ] ) { continue; }
			$depth   = 0;
			$commas  = 0;
			$has_fn  = false;
			for ( $k = $j; $k < $count; ++$k ) {
				$t = $tokens[ $k ];
				if ( '(' === $t || '[' === $t || '{' === $t ) { ++$depth; }
				if ( ')' === $t || ']' === $t || '}' === $t ) {
					--$depth;
					if ( 0 === $depth ) { break; }
				}
				if ( ',' === $t && 1 === $depth ) { ++$commas; }
				if ( $commas < 2 && is_array( $t ) && T_FUNCTION === $t[0] ) { $has_fn = true; break; }
			}
			$allowed_closure = ( 'src/wp-includes/sagnis/ms-layout.php' === $short && 'add_filter' === $tokens[ $i ][1] );
			$check( ! $has_fn || $allowed_closure, $short . ' passes no undocumented anonymous closure to ' . $tokens[ $i ][1] );
		}
	}
}

// 3. Shared gettext helper behavioral tests (isolated subprocess via namespace-free stubs).
$runner = tempnam( sys_get_temp_dir(), 'sagnis-333-helper-' ) . '.php';
$inc    = $root . '/src/wp-includes/sagnis';
$child  = <<<PHP
<?php
\$GLOBALS['i18n_calls'] = array();
function sagnis_i18n_t( \$msgid, \$domain = 'sagnis' ) {
	\$GLOBALS['i18n_calls'][] = array( \$msgid, \$domain );
	return '[MO:' . \$domain . ']' . \$msgid;
}
function sagnis_apply_brand_token_rules( \$translation, \$text, \$rules ) {
	if ( ! isset( \$rules[ \$text ] ) ) { return null; }
	return 'BRAND:' . \$translation;
}
\$i18n_src = file_get_contents( '$inc/i18n.php' );
preg_match( '/function sagnis_i18n_translate_map\(.*?\n\}/s', \$i18n_src, \$mi );
eval( \$mi[0] );
\$src = file_get_contents( '$inc/brand-tokens.php' );
preg_match( '/function sagnis_apply_token_rules_or_map\\(.*?\\n\\}/s', \$src, \$m );
eval( \$m[0] );

\$out = array();
\$map = array( 'msg-a' => 'map-a', 'msg-b' => 'map-b' );
\$rules = array( 'msg-b' => 'brand', 'msg-c' => 'brand' );

// Token rule wins over map.
\$out['token_wins'] = sagnis_apply_token_rules_or_map( 'TRB', 'msg-b', \$rules, \$map, 'sagnis-admin' );
// Miss on rules falls back to map translated via non-recursive sagnis_i18n_t with passed domain.
\$out['map_fallback'] = sagnis_apply_token_rules_or_map( 'TRA', 'msg-a', \$rules, \$map, 'sagnis' );
// Miss on both returns original translation unchanged.
\$out['plain_fallback'] = sagnis_apply_token_rules_or_map( 'ORIG', 'other', \$rules, \$map, 'sagnis-admin' );
// Direct translate map helper branches.
\$out['direct_hit'] = sagnis_i18n_translate_map( 'DEF', 'msg-a', \$map, 'sagnis' );
\$out['direct_miss'] = sagnis_i18n_translate_map( 'DEF', 'none', \$map );
\$out['i18n_calls'] = \$GLOBALS['i18n_calls'];
echo json_encode( \$out );
PHP;
file_put_contents( $runner, $child );
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $runner ) . ' 2>&1', $out_lines, $rc );
unlink( $runner );
$res = json_decode( implode( "\n", $out_lines ), true );
$check( 0 === $rc && is_array( $res ), 'Shared gettext helper subprocess ran cleanly: ' . implode( ' ', $out_lines ) );
$check( 'BRAND:TRB' === ( $res['token_wins'] ?? '' ), 'sagnis_apply_token_rules_or_map gives token rules precedence over map' );
$check( '[MO:sagnis]map-a' === ( $res['map_fallback'] ?? '' ), 'sagnis_apply_token_rules_or_map falls back to non-recursive translated map in given domain' );
$check( 'ORIG' === ( $res['plain_fallback'] ?? '' ), 'sagnis_apply_token_rules_or_map returns original translation on total miss' );
$check( '[MO:sagnis]map-a' === ( $res['direct_hit'] ?? '' ) && 'DEF' === ( $res['direct_miss'] ?? '' ), 'sagnis_i18n_translate_map hit and default-domain miss behavior' );

// 4. Verify the 5 standard screen-gated callbacks use the shared tail helper and keep hook names.
foreach ( array(
	'settings.php'   => 'sagnis_filter_settings_gettext',
	'updates-ui.php' => 'sagnis_filter_updates_screen_gettext',
	'dashboard.php'  => 'sagnis_filter_dashboard_gettext',
	'admin-help.php' => 'sagnis_filter_admin_help_gettext',
	'installer.php'  => 'sagnis_filter_installer_gettext',
) as $file => $fn ) {
	// Search in current dir or Wave 3 admin dir so test works in both states.
	$p = is_file( "$inc/$file" ) ? "$inc/$file" : dirname( $inc, 2 ) . "/wp-admin/sagnis/$file";
	$s = (string) file_get_contents( $p );
	$check( false !== strpos( $s, "function $fn(" ) && false !== strpos( $s, 'return sagnis_apply_token_rules_or_map(' ), "$fn uses shared sagnis_apply_token_rules_or_map helper (Wave 3 path-tolerant)" );
}

echo "Sagnis issue #333 structure tests passed ({$tests} assertions).\n";
