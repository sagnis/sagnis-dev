<?php
/**
 * Minimal WP-CLI output/progress stubs so WP Migrate's synchronous CLI engine
 * (`wpmdb_cli()->cli_migration()`) runs in-process inside native PHP wp-load.php.
 */

namespace WP_CLI\Utils {
	if ( ! function_exists( 'WP_CLI\\Utils\\make_progress_bar' ) ) {
		function make_progress_bar( $label, $count ) {
			return new \S267_ProgressBarStub();
		}
	}
	if ( ! function_exists( 'WP_CLI\\Utils\\report_batch_operation_results' ) ) {
		function report_batch_operation_results( $label, $total, $success, $error ) {
			return true;
		}
	}
}

namespace {
	if ( ! class_exists( 'S267_ProgressBarStub' ) ) {
		class S267_ProgressBarStub {
			public function tick( $n = 1 ) {}
			public function finish() {}
			public function advance( $n = 1 ) {}
			public function display() {}
			public function clear() {}
		}
	}
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static $messages = array();
			public static function log( $m = '' ) { self::$messages[] = (string) $m; }
			public static function success( $m = '' ) { self::$messages[] = 'SUCCESS: ' . (string) $m; }
			public static function warning( $m = '' ) { self::$messages[] = 'WARNING: ' . (string) $m; }
			public static function debug( $m = '', $group = false ) {}
			public static function error( $m = '', $exit = 1 ) {
				throw new RuntimeException( is_object( $m ) && method_exists( $m, 'getMessage' ) ? $m->getMessage() : (string) $m );
			}
			public static function __callStatic( $name, $args ) {
				self::$messages[] = 'STUB_' . $name . ': ' . ( isset( $args[0] ) ? (string) $args[0] : '' );
				return null;
			}
		}
	}
	if ( ! defined( 'WP_CLI' ) ) {
		define( 'WP_CLI', true );
	}
}
