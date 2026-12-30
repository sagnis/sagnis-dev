<?php
/**
 * Issue #301 unit tests: is_user_member_of_blog on padded/legacy prefixes.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wp-error.php';

$GLOBALS['t301_meta']        = array(); // "uid:key" => value
$GLOBALS['t301_meta_reads']  = 0;
$GLOBALS['t301_width']       = 5;

function get_user_meta( $user_id, $key = '', $single = false ) {
	++$GLOBALS['t301_meta_reads'];
	$k = $user_id . ':' . $key;
	return $GLOBALS['t301_meta'][ $k ] ?? '';
}

class T301_WPDB {
	public $base_prefix = 'wp_';
	public function get_blog_prefix( $blog_id ) {
		if ( ! defined( 'T301_LEGACY' ) ) {
			return 'wp_' . str_pad( (string) $blog_id, 5, '0', STR_PAD_LEFT ) . '_';
		}
		return 1 === (int) $blog_id ? 'wp_' : 'wp_' . (int) $blog_id . '_';
	}
}

require ABSPATH . 'wp-includes/sagnis/multisite-membership.php';

$assertions = 0;
$check      = static function ( $cond, $msg ) use ( &$assertions ) {
	++$assertions;
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$msg}\n" );
		exit( 1 );
	}
};

$GLOBALS['wpdb'] = new T301_WPDB();
$GLOBALS['t301_meta'] = array(
	'7:wp_00001_capabilities' => array( 'administrator' => true ),
	'8:wp_00002_capabilities' => array( 'editor' => true ),
	'9:wp_2_capabilities'     => array( 'author' => true ),
);

// Padded site 1 and site 2: filter corrects core's unpadded-key false negative.
$check( true === sagnis_filter_is_user_member_of_blog( false, 7, 1 ), 'Padded site 1 admin recognized despite core unpadded-key lookup' );
$check( true === sagnis_filter_is_user_member_of_blog( false, 8, 2 ), 'Padded site 2 editor recognized despite core unpadded-key lookup' );
$check( false === sagnis_filter_is_user_member_of_blog( true, 99, 2 ), 'Non-member without padded capability meta returns false' );

// Guard invalid IDs / missing wpdb.
$reads_before = $GLOBALS['t301_meta_reads'];
$check( false === sagnis_filter_is_user_member_of_blog( false, 0, 2 ), 'Invalid user_id guard returns input unchanged' );
$check( false === sagnis_filter_is_user_member_of_blog( false, 8, 0 ), 'Invalid blog_id guard returns input unchanged' );
$check( $GLOBALS['t301_meta_reads'] === $reads_before, 'Guard paths perform no extra meta queries' );

// Hook registered on is_user_member_of_blog with 3 accepted args.
$check( false !== has_filter( 'is_user_member_of_blog', 'sagnis_filter_is_user_member_of_blog' ), 'Filter hooked on is_user_member_of_blog' );

// Legacy layout path in a clean child process (constant-free via subprocess).
$code = 'define("ABSPATH", "' . ABSPATH . '"); $GLOBALS["meta"] = 0; function add_filter() {} function get_user_meta($u,$k="",$s=false){ $GLOBALS["meta"]++; return array("editor"=>true); } '
	. '$GLOBALS["wpdb"] = new class { public $base_prefix = "wp_"; function get_blog_prefix($id){ return $id==1 ? "wp_" : "wp_".$id."_"; } }; '
	. 'require ABSPATH . "wp-includes/sagnis/multisite-membership.php"; '
	. ''
	. '$a = sagnis_filter_is_user_member_of_blog(true, 8, 2); $b = sagnis_filter_is_user_member_of_blog(false, 9, 2); '
	. 'echo ($a === true && $b === false && $GLOBALS["meta"] === 0) ? "OK" : "BAD";';
exec( PHP_BINARY . ' -r ' . escapeshellarg( $code ) . ' 2>&1', $out, $rc );
$check( 0 === $rc && 'OK' === trim( implode( '', $out ) ), 'Legacy unpadded layout delegates to core result with zero extra meta reads' );

$bootstrap_src = (string) file_get_contents( ABSPATH . 'wp-includes/sagnis/bootstrap.php' );
$check( false !== strpos( $bootstrap_src, "require_once __DIR__ . '/multisite-membership.php';" ), 'bootstrap.php requires multisite-membership.php so the filter is loaded on requests' );

printf( "Sagnis issue #301 membership prefix tests passed (%d assertions).\n", $assertions );
