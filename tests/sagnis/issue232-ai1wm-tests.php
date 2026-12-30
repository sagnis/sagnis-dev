<?php
/**
 * All-in-One WP Migration Site Health and documentation checks (#266, relates to #232).
 *
 * Uses isolated child processes so function_exists() branches are tested without
 * redeclaring ai1wm_table_prefix() in one PHP process.
 */

$mode = '';
foreach ( $argv as $arg ) {
	if ( 0 === strpos( $arg, '--child=' ) ) {
		$mode = substr( $arg, 8 );
	}
}

if ( '' !== $mode ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
	define( 'MULTISITE', true );
	if ( 'no_width' !== $mode ) {
		define( 'SAGNIS_SITE_TABLE_WIDTH', 5 );
	}

	require ABSPATH . 'wp-includes/plugin.php';

	function __( $text, $domain = null ) {
		unset( $domain );
		return $text;
	}
	function esc_html__( $text, $domain = null ) {
		unset( $domain );
		return $text;
	}
	function esc_html( $text ) {
		return $text;
	}
	function is_multisite() {
		return true;
	}

	if ( 'match' === $mode ) {
		function ai1wm_table_prefix( $blog_id = null ) {
			$blog_id = (int) ( $blog_id ?? 1 );
			return 1 === $blog_id ? 'sagnis_' : 'sagnis_' . str_pad( (string) $blog_id, 5, '0', STR_PAD_LEFT ) . '_';
		}
	} elseif ( 'unrelated' !== $mode ) {
		function ai1wm_table_prefix( $blog_id = null ) {
			$blog_id = (int) ( $blog_id ?? 1 );
			return 1 === $blog_id ? 'sagnis_' : 'sagnis_' . $blog_id . '_';
		}
	}

	require ABSPATH . 'wp-includes/sagnis/site-health.php';

	$GLOBALS['wpdb'] = new class() {
		public function get_blog_prefix( $blog_id ) {
			$blog_id = (int) $blog_id;
			return 1 === $blog_id ? 'sagnis_' : 'sagnis_' . str_pad( (string) $blog_id, 5, '0', STR_PAD_LEFT ) . '_';
		}
	};

	echo wp_json_encode_compat( sagnis_site_health_ai1wm_prefix_test() );
	exit( 0 );
}

function wp_json_encode_compat( $data ) {
	return json_encode( $data );
}

$assertions = 0;
$check      = static function ( $condition, $message ) use ( &$assertions ) {
	++$assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
};

$run_mode = static function ( $mode ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --child=' . escapeshellarg( $mode ) . ' 2>&1';
	exec( $cmd, $out, $rc );
	if ( 0 !== $rc ) {
		fwrite( STDERR, "Child mode {$mode} failed: " . implode( "\n", $out ) . "\n" );
		exit( 1 );
	}
	$decoded = json_decode( implode( "\n", $out ), true );
	if ( ! is_array( $decoded ) ) {
		fwrite( STDERR, "Invalid JSON from child mode {$mode}: " . implode( "\n", $out ) . "\n" );
		exit( 1 );
	}
	return $decoded;
};

$not_applicable = $run_mode( 'unrelated' );
$check( 'good' === $not_applicable['status'], 'Not applicable status is good when AI1WM absent' );
$check( 'sagnis_ai1wm_prefix' === $not_applicable['test'], 'Test slug is sagnis_ai1wm_prefix' );

$no_width = $run_mode( 'no_width' );
$check( 'good' === $no_width['status'], 'Not applicable status is good without padded width constant' );

$match = $run_mode( 'match' );
$check( 'good' === $match['status'] && 'green' === $match['badge']['color'], 'Matching padded secondary-site prefix reports green/good' );

$mismatch = $run_mode( 'mismatch' );
$check( 'critical' === $mismatch['status'] && 'red' === $mismatch['badge']['color'], 'Unpadded secondary-site prefix reports critical/red' );
$check( false !== strpos( $mismatch['description'], 'Do not export or restore' ), 'Mismatch description warns against export/restore before verification' );

$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/docs/plugin-compatibility.md' );
$check( false !== strpos( $source, 'All-in-One WP Migration' ), 'Compatibility matrix lists All-in-One WP Migration' );
$check( false !== strpos( $source, 'ai1wm_table_prefix()' ), 'Compatibility matrix names ai1wm_table_prefix()' );
$check( false !== strpos( $source, 'Sagnis Site Health now warns' ), 'Compatibility matrix documents the Site Health warning' );

printf( "Sagnis All-in-One WP Migration compatibility tests passed (%d assertions).\n", $assertions );
