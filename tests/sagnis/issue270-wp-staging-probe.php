<?php
/**
 * WP-CLI eval-file probe for WP Staging free 4.25.0 Multisite validation (Sagnis #270).
 * Invokes real WP Staging task execute() methods and table/prefix helpers via WPStaging::make().
 */

@set_time_limit( 0 );
@ini_set( 'max_execution_time', '0' );

$action = (string) getenv( 'WPS_ACTION' );
$params = json_decode( (string) getenv( 'WPS_JSON' ), true );
if ( ! is_array( $params ) ) {
	$params = array();
}

if ( ! function_exists( 'wps_set_task_dto' ) ) {
	function wps_set_task_dto( $task, $dto ) {
		$cls = new ReflectionClass( $task );
		while ( $cls ) {
			if ( $cls->hasProperty( 'jobDataDto' ) ) {
				$p = $cls->getProperty( 'jobDataDto' );
				$p->setAccessible( true );
				$p->setValue( $task, $dto );
				return true;
			}
			$cls = $cls->getParentClass();
		}
		return false;
	}
}

$out     = array( 'action' => $action );
if ( ! empty( $params['switch_to'] ) && is_multisite() ) {
	switch_to_blog( (int) $params['switch_to'] );
}
$blog_in = get_current_blog_id();

try {
	global $wpdb;

	if ( 'seed_site' === $action ) {
		$bid = (int) $params['blog_id'];
		$tag = (string) $params['tag'];
		if ( 1 !== $bid ) {
			switch_to_blog( $bid );
		}
		$existing = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM $wpdb->posts WHERE post_title = %s AND post_type = 'post'", 'WPS270_' . $tag . '_POST' ) );
		if ( ! $existing ) {
			wp_insert_post(
				array(
					'post_title'   => 'WPS270_' . $tag . '_POST',
					'post_content' => 'WP Staging fixture ' . $tag . ' ' . home_url(),
					'post_status'  => 'publish',
					'post_author'  => 1,
					'post_type'    => 'post',
				)
			);
		}
		update_option( 'wps_urls', array( 'home' => home_url(), 'media' => site_url( '/wp-content/uploads/2026/12/wps.jpg' ) ), false );
		$tbl = $wpdb->prefix . 'wps_plugin_table';
		$wpdb->query( "CREATE TABLE IF NOT EXISTS `{$tbl}` (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, marker VARCHAR(100) NOT NULL)" );
		$wpdb->query( $wpdb->prepare( "DELETE FROM `{$tbl}` WHERE marker = %s", 'wps-' . $tag . '-row' ) );
		$wpdb->insert( $tbl, array( 'marker' => 'wps-' . $tag . '-row' ) );
		if ( 1 !== $bid ) {
			restore_current_blog();
		}
		$out['ok'] = true;
	} elseif ( 'run_tasks' === $action ) {
		$ver = defined( 'WPSTG_VERSION' ) ? WPSTG_VERSION : ( defined( 'WPSTG_FREE_VERSION' ) ? WPSTG_FREE_VERSION : 'unknown' );
		$out['plugin_version'] = $ver;
		$out['is_pro'] = WPStaging\Core\WPStaging::isPro();
		$tasks = array(
			array( 'key' => 'staging_create', 'guard' => 'cannotCreateStagingSiteOnMultisite', 'task' => 'WPStaging\\Staging\\Tasks\\StagingSiteCreate\\CreateRequirementsCheckTask', 'dto' => 'WPStaging\\Staging\\Dto\\Job\\StagingSiteJobsDataDto' ),
			array( 'key' => 'staging_update_push', 'guard' => 'cannotUpdateStagingSiteOnMultisite', 'task' => 'WPStaging\\Staging\\Tasks\\StagingSiteUpdate\\UpdateRequirementsCheckTask', 'dto' => 'WPStaging\\Staging\\Dto\\Job\\StagingSiteJobsDataDto' ),
			array( 'key' => 'multisite_backup', 'guard' => 'cannotBackupMultisite', 'task' => 'WPStaging\\Backup\\Task\\Tasks\\JobBackup\\BackupRequirementsCheckTask', 'dto' => 'WPStaging\\Backup\\Dto\\Job\\JobBackupDataDto' ),
			array( 'key' => 'multisite_restore', 'guard' => 'cannotRestoreOnMultisite', 'task' => 'WPStaging\\Backup\\Task\\Tasks\\JobRestore\\RestoreRequirementsCheckTask', 'dto' => 'WPStaging\\Backup\\Dto\\Job\\JobRestoreDataDto' ),
		);
		$results = array();
		foreach ( $tasks as $t ) {
			$entry = array( 'task_class' => $t['task'] );
			$start = microtime( true );
			try {
				$task = WPStaging\Core\WPStaging::make( $t['task'] );
				$dto  = WPStaging\Core\WPStaging::make( $t['dto'] );
				$hydrate = array(
					'id'                => 'wsp-test-' . $t['key'],
					'name'              => 'WPS Test Staging',
					'cloneId'           => 'wstest01',
					'databasePrefix'    => $wpdb->prefix . 'wstest_',
					'stagingSitePath'   => trailingslashit( ABSPATH ) . 'wstest01',
					'stagingSiteUrl'    => site_url( '/wstest01' ),
					'isExternalDatabase'=> false,
					'isSyncRequest'     => false,
					'isNetworkClone'    => true,
				);
				if ( method_exists( $dto, 'hydrate' ) ) {
					$dto->hydrate( $hydrate );
				}
				$entry['dto_set'] = wps_set_task_dto( $task, $dto );
				// 1) Directly invoke the exact Multisite guard method that execute() calls inside its try block.
				try {
					$gm = new ReflectionMethod( $task, $t['guard'] );
					$gm->setAccessible( true );
					$gm->invoke( $task );
					$entry['guard_threw'] = false;
				} catch ( Throwable $ge ) {
					$entry['guard_threw'] = true;
					$entry['guard_class'] = get_class( $ge );
					$entry['guard_message'] = $ge->getMessage();
				}
				// 2) Also attempt full public execute() (logged separately: job logger's file cache outside a real job runner can fail on SplFileObject).
				try {
					$resp = $task->execute();
					$entry['execute_returned'] = true;
					$entry['response_to_array'] = is_object( $resp ) && method_exists( $resp, 'toArray' ) ? $resp->toArray() : $resp;
					if ( method_exists( $dto, 'getRequirementFailReason' ) ) {
						$entry['requirement_fail_reason'] = $dto->getRequirementFailReason();
					}
				} catch ( Throwable $ee ) {
					$entry['execute_returned'] = false;
					$entry['execute_thrown'] = array( 'class' => get_class( $ee ), 'message' => $ee->getMessage(), 'line' => $ee->getLine() );
				}
			} catch ( Throwable $e ) {
				$entry['returned'] = false;
				$entry['thrown'] = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
			}
			$entry['elapsed_ms'] = round( ( microtime( true ) - $start ) * 1000, 1 );
			$results[ $t['key'] ] = $entry;
		}
		$out['tasks'] = $results;
		$out['blog_restored_to_caller'] = ( get_current_blog_id() === $blog_in );
	} elseif ( 'prefix_and_tables' === $action ) {
		$db = WPStaging\Core\WPStaging::make( 'WPStaging\\Framework\\Adapter\\Database' );
		$ts = WPStaging\Core\WPStaging::make( 'WPStaging\\Staging\\Service\\TableScanner' );
		$stubSetup = new class() {
			public function getStagingSiteDto() {
				return new class() {
					public function getNetworkClone() { return false; }
				};
			}
		};
		$pSetup = new ReflectionProperty( $ts, 'stagingSetup' );
		$pSetup->setAccessible( true );
		$pSetup->setValue( $ts, $stubSetup );
		$rExcl = new ReflectionMethod( $ts, 'isTableExcluded' );
		$rExcl->setAccessible( true );
		$out['context_blog_id'] = get_current_blog_id();
		$out['is_main_site'] = is_main_site();
		$out['adapter_getPrefix'] = $db->getPrefix();
		$out['adapter_getBasePrefix'] = $db->getBasePrefix();
		$out['getPrefixBySubsiteId'] = array(
			'1' => $db->getPrefixBySubsiteId( 1 ),
			'2' => $db->getPrefixBySubsiteId( 2 ),
			'3' => $db->getPrefixBySubsiteId( 3 ),
		);
		$out['resolved_get_blog_prefix'] = array(
			'1' => $wpdb->get_blog_prefix( 1 ),
			'2' => $wpdb->get_blog_prefix( 2 ),
			'3' => $wpdb->get_blog_prefix( 3 ),
		);
		$p1 = is_multisite() ? $wpdb->get_blog_prefix( 1 ) : 'wp_';
		$p2 = is_multisite() ? $wpdb->get_blog_prefix( 2 ) : 'wp_2_';
		$sample = array( $p1 . 'posts', $p1 . 'options', $p2 . 'posts', $p2 . 'options', $p1 . 'wps_plugin_table', $wpdb->base_prefix . 'users', $wpdb->base_prefix . 'blogs' );
		$eval_tables = array();
		foreach ( $sample as $tn ) {
			$eval_tables[ $tn ] = array( 'isTableExcluded' => $rExcl->invoke( $ts, $wpdb->prefix, $tn ) );
		}
		$out['table_scanner_exclusion_for_current_prefix_' . $wpdb->prefix] = $eval_tables;
	} elseif ( 'inspect_tables' === $action ) {
		$out['blog_prefix'] = $wpdb->prefix;
		$out['blog_id'] = get_current_blog_id();
		$out['marker_post_count'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_title LIKE 'WPS270_%POST'" );
	} else {
		throw new RuntimeException( 'Unknown action ' . $action );
	}
} catch ( Throwable $e ) {
	$out['probe_exception'] = array( 'class' => get_class( $e ), 'message' => $e->getMessage(), 'file' => basename( $e->getFile() ), 'line' => $e->getLine() );
}

while ( ob_get_level() > 0 ) {
	ob_end_clean();
}
echo 'WPSJSON:' . json_encode( $out, JSON_UNESCAPED_SLASHES ) . "\n";
