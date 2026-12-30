<?php
/**
 * Issue #252 unit tests: minimum leading-zero width policy, pre-write identifier-limit
 * preflight, third-party policy signals, and filterable Site Health headroom warning.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wp-error.php';

$GLOBALS['s252_assert_failures'] = array();

function s252_ok( $cond, $message ) {
	if ( ! $cond ) {
		$GLOBALS['s252_assert_failures'][] = $message;
		fwrite( STDERR, "FAIL: $message\n" );
	}
}

function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
function __( $text, $domain = null ) { unset( $domain ); return $text; }
function esc_html__( $text, $domain = null ) { unset( $domain ); return $text; }
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function current_user_can( $cap ) { return true; }

class S252_Test_WPDB {
	public $base_prefix = 'wp_';
	public $prefix      = 'wp_00001_';
	public $blogid      = 1;
	public $blogs       = 'wp_blogs';
	public $sitemeta    = 'wp_sitemeta';
	public $last_error  = '';
	public $insert_calls = 0;
	public $next_auto_inc = 2;

	public function get_blog_prefix( $blog_id = null ) {
		$blog_id = (int) ( $blog_id ?? $this->blogid );
		$prefix  = $this->base_prefix;
		if ( $blog_id !== 0 && $blog_id !== 1 ) {
			$prefix .= $blog_id . '_';
		}
		return apply_filters( 'wpdb_blog_prefix', $prefix, $blog_id, $this->base_prefix );
	}
	public function tables( $scope = 'all', $prefix = true, $blog_id = 0 ) {
		unset( $blog_id );
		$suffixes = array( 'posts', 'comments', 'links', 'options', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'commentmeta' );
		if ( $prefix ) {
			$out = array();
			foreach ( $suffixes as $s ) {
				$out[ $s ] = $this->get_blog_prefix( $this->blogid ) . $s;
			}
			return $out;
		}
		return $suffixes;
	}
	public function suppress_errors( $suppress = true ) { unset( $suppress ); return false; }
	public function prepare( $q, ...$args ) { return $q . ' ' . json_encode( $args ); }
	public function get_var( $q ) {
		if ( false !== strpos( $q, 'AUTO_INCREMENT' ) ) {
			return (string) $this->next_auto_inc;
		}
		if ( false !== strpos( $q, 'MAX(blog_id)' ) ) {
			return (string) max( 0, $this->next_auto_inc - 1 );
		}
		if ( false !== strpos( $q, 'sagnis_site_table_width' ) ) {
			return '5';
		}
		return null;
	}
	public function insert( $table, $data ) {
		$this->insert_calls++;
		return 1;
	}
}

$wpdb = new S252_Test_WPDB();

define( 'SAGNIS_SITE_TABLE_WIDTH', 5 );
require ABSPATH . 'wp-includes/sagnis/site-table-limits.php';

// Register the same minimum-width filter policy Sagnis uses (width 5) without bootstrapping ms-layout file scope.
add_filter(
	'wpdb_blog_prefix',
	static function ( $prefix, $site_id, $base_prefix ) {
		if ( $site_id < 1 ) {
			return $prefix;
		}
		return $base_prefix . str_pad( (string) $site_id, 5, '0', STR_PAD_LEFT ) . '_';
	},
	10,
	3
);

// --- 1. Minimum width is not maximum; exact boundary and first ID beyond it. ---
$wpdb->base_prefix = 'wp_';
s252_ok( $wpdb->get_blog_prefix( 1 ) === 'wp_00001_', 'Site 1 uses 5-digit padded prefix on padded layout' );
s252_ok( $wpdb->get_blog_prefix( 99999 ) === 'wp_99999_', 'Site ID 99999 (exact 5-digit width boundary) pads to wp_99999_' );
s252_ok( $wpdb->get_blog_prefix( 100000 ) === 'wp_100000_', 'Site ID 100000 (first ID beyond width 5) uses full decimal wp_100000_ without truncation' );
s252_ok( $wpdb->get_blog_prefix( 100001 ) === 'wp_100001_', 'Site ID 100001 uses wp_100001_' );

// Determinism and collision-freedom across boundaries.
$all_tables = array();
foreach ( array( 1, 2, 9, 10, 99, 100, 9999, 10000, 99999, 100000, 100001 ) as $sid ) {
	$names = sagnis_get_expected_site_table_names( $sid );
	s252_ok( count( $names ) === 10, "Expected 10 blog tables for site $sid" );
	foreach ( $names as $n ) {
		$all_tables[] = $n;
	}
}
s252_ok( count( $all_tables ) === count( array_unique( $all_tables ) ), 'Generated table names are collision-free across width boundary and beyond' );

// Validate a site ID beyond minimum width but within 64-char limit is ALLOWED (not blocked).
$res_beyond_min = sagnis_validate_site_table_identifiers_for_id( 100000 );
s252_ok( $res_beyond_min['exceeds_min_width'] === true && $res_beyond_min['valid'] === true, 'Site ID 100000 exceeds min width 5 but is allowed because table names fit limit' );
s252_ok( $wpdb->get_blog_prefix( 2 ) === 'wp_00002_' && $wpdb->get_blog_prefix( 2 ) !== $wpdb->get_blog_prefix( 100000 ), 'No prefix collision between site 2 and site 100000' );

// --- 2. Exact 64-character identifier boundary vs 65-char pre-write block with zero inserts. ---
$wpdb->base_prefix = 'wp_' . str_repeat( 'b', 27 ); // 30 chars.
$wpdb->prefix      = $wpdb->base_prefix . '00001_';
// Fixed part = 30 + 1 + 18 (term_relationships) = 49 -> max digits = 64 - 49 = 15.
$fit_id  = 999999999999999;  // 15 digits -> longest table 30 + 15 + 1 + 18 = 64 chars.
$fail_id = 1000000000000000; // 16 digits -> longest table 65 chars.

$res_fit = sagnis_validate_site_table_identifiers_for_id( $fit_id );
s252_ok( $res_fit['longest_length'] === 64 && $res_fit['valid'] === true, 'Exact 64-character longest identifier passes preflight' );
s252_ok( $res_fit['exceeds_min_width'] === true, '15-digit ID on min-width-5 network correctly reports exceeds_min_width while allowed' );

$res_fail = sagnis_validate_site_table_identifiers_for_id( $fail_id );
s252_ok( $res_fail['longest_length'] === 65 && $res_fail['valid'] === false, '65-character longest identifier fails preflight' );
$named_limit_table = array_filter( $res_fail['errors'], static function ( $e ) { return false !== strpos( $e, 'term_relationships' ); } );
s252_ok( count( $named_limit_table ) >= 1, 'Preflight error names the specific over-limit term_relationships table' );

// Filter pre_wp_insert_site handler before any insert calls (preflight result respects pre WP_Error).
$wpdb->next_auto_inc = $fit_id;
$pre_ok = sagnis_preflight_site_table_identifiers_on_insert( null, array() );
s252_ok( null === $pre_ok, 'Pre-insert filter allows exact boundary site ID' );

$wpdb->next_auto_inc = $fail_id;
$pre_err = sagnis_preflight_site_table_identifiers_on_insert( null, array() );
s252_ok( is_wp_error( $pre_err ) && 'sagnis_site_table_identifier_too_long' === $pre_err->get_error_code(), 'Pre-insert filter returns WP_Error for 65-char identifier before writes' );
$err_data = $pre_err->get_error_data();
s252_ok( is_array( $err_data ) && ( $err_data['preflight'] ?? '' ) === 'no_writes' && $wpdb->insert_calls === 0, 'Preflight block carries no_writes marker and zero insert() calls occurred' );
s252_ok( false !== strpos( $pre_err->get_error_message(), 'minimum' ) && false !== strpos( $pre_err->get_error_message(), 'before any database writes' ), 'WP_Error message explains minimum-width policy, no partial writes, and remediation' );

$earlier_wp_error = new WP_Error( 'other_check', 'Other preflight error' );
s252_ok( sagnis_preflight_site_table_identifiers_on_insert( $earlier_wp_error, array() ) === $earlier_wp_error, 'Earlier WP_Error passed through pre_wp_insert_site preflight unchanged' );

// --- 3. Third-party plugin table inventory & policy signal filters. ---
$long_plugin_table = 'wp_plugin_' . str_repeat( 'x', 60 ); // >64 chars.
$cb_extra = static function ( $tables, $site_id, $prefix ) use ( $long_plugin_table ) {
	$tables[] = $long_plugin_table;
	return $tables;
};
add_filter( 'sagnis.site_table_preflight_additional_tables', $cb_extra, 10, 3 );
$res_plugin = sagnis_validate_site_table_identifiers_for_id( 42 );
s252_ok( ! $res_plugin['valid'] && isset( $res_plugin['tables'][ $long_plugin_table ] ), 'Plugin-supplied additional table over 64 chars is validated and rejected in preflight' );
remove_filter( 'sagnis.site_table_preflight_additional_tables', $cb_extra, 10 );

$seen_signal = null;
$cb_signal = static function ( $result, $site_id, $prefix ) use ( &$seen_signal ) {
	$seen_signal = array( 'min_width' => $result['min_width'], 'exceeds' => $result['exceeds_min_width'], 'prefix' => $prefix );
	return $result;
};
add_filter( 'sagnis.site_table_identifier_preflight_result', $cb_signal, 10, 3 );
sagnis_validate_site_table_identifiers_for_id( 100000 );
remove_filter( 'sagnis.site_table_identifier_preflight_result', $cb_signal, 10 );
s252_ok( is_array( $seen_signal ) && $seen_signal['exceeds'] === true && $seen_signal['prefix'] === $wpdb->base_prefix . '100000_', 'Third-party consumers receive policy signal with prefix and exceeds_min_width flag' );

// --- 4. Site Health headroom ratio and 5% default / filterable threshold. ---
$wpdb->base_prefix = 'wp_';
// max_digits = max_length - (3 + 1 + 18) = max_length - 22. Choose max_length 42 -> max_digits 20.
add_filter( 'sagnis.site_table_identifier_max_length', static function () { return 42; } );

// used_digits 19 -> remaining 1/20 = 5% -> default threshold 0.05 warns ('recommended').
$wpdb->next_auto_inc = 1000000000000000001;
$sh_warn = sagnis_site_health_site_table_headroom_test();
s252_ok( $sh_warn['status'] === 'recommended' && $sh_warn['badge']['color'] === 'orange', 'Site Health warns (recommended) when exactly 5% of identifier digit headroom remains' );

// 1% custom filter threshold -> 5% remaining is above 1% -> status good.
$cb_thresh = static function () { return 0.01; };
add_filter( 'sagnis.site_table_headroom_warning_ratio', $cb_thresh );
$sh_custom = sagnis_site_health_site_table_headroom_test();
remove_filter( 'sagnis.site_table_headroom_warning_ratio', $cb_thresh );
s252_ok( $sh_custom['status'] === 'good', 'Site Health warning threshold is filterable via sagnis.site_table_headroom_warning_ratio' );

// Comfortable headroom (e.g. used digits 10 of 20 -> 50% remaining) -> good by default.
$wpdb->next_auto_inc = 1000000000; // max current = 999999999 (9 digits -> 11/20 remaining)
$sh_good = sagnis_site_health_site_table_headroom_test();
s252_ok( $sh_good['status'] === 'good' && $sh_good['badge']['color'] === 'green', 'Site Health status is good with ample headroom' );

remove_all_filters( 'sagnis.site_table_identifier_max_length' );

if ( ! empty( $GLOBALS['s252_assert_failures'] ) ) {
	fwrite( STDERR, count( $GLOBALS['s252_assert_failures'] ) . " assertion(s) failed.\n" );
	exit( 1 );
}

echo "Issue #252 site-table width and identifier preflight unit tests passed (" . __FILE__ . ").\n";
