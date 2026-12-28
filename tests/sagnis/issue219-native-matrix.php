<?php
/**
 * Native MySQL/MariaDB matrix for Sagnis issue #219.
 * Run with: wp eval-file /var/www/tests/sagnis/issue219-native-matrix.php
 */

$GLOBALS['issue219_native_tests'] = 0;
function issue219_native_ok( $condition, $message ) {
	++$GLOBALS['issue219_native_tests'];
	if ( ! $condition ) {
		throw new RuntimeException( 'FAIL: ' . $message );
	}
}
function issue219_native_sites() {
	return get_sites( array( 'fields' => 'ids', 'orderby' => 'id', 'order' => 'ASC' ) );
}
function issue219_native_raw_active( $id ) {
	switch_to_blog( $id );
	$value = get_option( 'active_plugins', array() );
	restore_current_blog();
	return $value;
}
function issue219_native_seed_active( $ids, $plugin ) {
	foreach ( $ids as $id ) {
		switch_to_blog( $id );
		$GLOBALS['sagnis_plugin_activation_policy_cleanup_active'] = true;
		update_option( 'active_plugins', array( $plugin ) );
		$GLOBALS['sagnis_plugin_activation_policy_cleanup_active'] = false;
		restore_current_blog();
	}
}
function issue219_native_hidden( $ids, $plugin, $message ) {
	foreach ( $ids as $id ) {
		switch_to_blog( $id );
		issue219_native_ok( ! in_array( $plugin, get_option( 'active_plugins', array() ), true ), $message . ' site ' . $id );
		restore_current_blog();
	}
}
function issue219_native_create_site( $name ) {
	$id = wpmu_create_blog( 'localhost', '/issue219-' . sanitize_title( $name ) . '/', 'Issue 219 ' . $name, 1, array() );
	if ( is_wp_error( $id ) ) {
		throw new RuntimeException( $id->get_error_message() );
	}
	return (int) $id;
}
function issue219_native_activate_network( $plugin ) {
	$result = activate_plugin( $plugin, '', true );
	if ( is_wp_error( $result ) ) {
		throw new RuntimeException( $result->get_error_message() );
	}
}
function issue219_native_state( $plugin ) {
	$state = get_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_OPTION, array() );
	return $state[ $plugin ] ?? null;
}
function issue219_native_drain( $plugin, $limit = 20 ) {
	for ( $i = 0; $i < $limit; ++$i ) {
		$entry = issue219_native_state( $plugin );
		if ( ! $entry ) {
			return $i;
		}
		sagnis_plugin_activation_policy_cleanup( $plugin, $entry['token'] );
	}
	throw new RuntimeException( 'FAIL: cleanup did not drain ' . $plugin );
}

$small_plugin = 'issue219-probe/issue219-probe.php';
$small        = issue219_native_sites();
issue219_native_ok( 1 === count( $small ), 'fresh network starts with one site' );
$site2 = issue219_native_create_site( 'small-2' );
$small = issue219_native_sites();
issue219_native_seed_active( $small, $small_plugin );
issue219_native_activate_network( $small_plugin );
$entry = issue219_native_state( $small_plugin );
issue219_native_ok( is_array( $entry ) && 'pending' === $entry['status'], 'network activation creates pending marker' );
issue219_native_hidden( $small, $small_plugin, 'delayed cleanup hides stale activation' );
deactivate_plugins( $small_plugin, false, true );
issue219_native_hidden( $small, $small_plugin, 'network deactivation keeps stale activation hidden' );
issue219_native_drain( $small_plugin );
foreach ( $small as $id ) {
	issue219_native_ok( ! in_array( $small_plugin, issue219_native_raw_active( $id ), true ), 'cleanup removes stale record on site ' . $id );
}
switch_to_blog( $site2 );
activate_plugin( $small_plugin );
issue219_native_ok( in_array( $small_plugin, get_option( 'active_plugins' ), true ), 'explicit site activation works after cleanup' );
restore_current_blog();

$retry_plugin = 'issue219-retry/issue219-retry.php';
issue219_native_seed_active( $small, $retry_plugin );
issue219_native_activate_network( $retry_plugin );
$retry = issue219_native_state( $retry_plugin );
update_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK, array( 'expires' => time() + 300 ), false );
sagnis_plugin_activation_policy_cleanup( $retry_plugin, $retry['token'] );
issue219_native_ok( is_array( issue219_native_state( $retry_plugin ) ), 'lock contention preserves marker' );
delete_site_option( SAGNIS_PLUGIN_ACTIVATION_POLICY_LOCK );
issue219_native_drain( $retry_plugin );
issue219_native_ok( ! issue219_native_state( $retry_plugin ), 'retry cleanup eventually completes' );

$new_plugin = 'issue219-new/issue219-new.php';
$batch_sites = issue219_native_sites();
issue219_native_seed_active( $batch_sites, $new_plugin );
issue219_native_activate_network( $new_plugin );
$new_entry = issue219_native_state( $new_plugin );
sagnis_plugin_activation_policy_cleanup( $new_plugin, $new_entry['token'] );
$new_id = issue219_native_create_site( 'after-first-batch' );
switch_to_blog( $new_id );
$GLOBALS['sagnis_plugin_activation_policy_cleanup_active'] = true;
update_option( 'active_plugins', array( $new_plugin ) );
$GLOBALS['sagnis_plugin_activation_policy_cleanup_active'] = false;
restore_current_blog();
issue219_native_drain( $new_plugin );
issue219_native_ok( ! in_array( $new_plugin, issue219_native_raw_active( $new_id ), true ), 'new site is cleaned after activation batch' );

$large_plugin = 'issue219-large/issue219-large.php';
$current      = issue219_native_sites();
for ( $i = count( $current ); $i < 55; ++$i ) {
	issue219_native_create_site( 'large-' . $i );
}
$large = issue219_native_sites();
issue219_native_seed_active( $large, $large_plugin );
issue219_native_activate_network( $large_plugin );
issue219_native_ok( count( $large ) >= 55, 'large fixture crosses batch boundary' );
$passes = issue219_native_drain( $large_plugin );
issue219_native_ok( $passes >= 2, 'large fixture requires multiple cleanup passes' );
foreach ( $large as $id ) {
	issue219_native_ok( ! in_array( $large_plugin, issue219_native_raw_active( $id ), true ), 'large cleanup removes record on site ' . $id );
}

$repeat_plugin = 'issue219-repeat/issue219-repeat.php';
issue219_native_seed_active( $small, $repeat_plugin );
issue219_native_activate_network( $repeat_plugin );
$first = issue219_native_state( $repeat_plugin );
issue219_native_drain( $repeat_plugin );
deactivate_plugins( $repeat_plugin, false, true );
$second_id = issue219_native_create_site( 'repeat-new' );
switch_to_blog( $second_id );
$GLOBALS['sagnis_plugin_activation_policy_cleanup_active'] = true;
update_option( 'active_plugins', array( $repeat_plugin ) );
$GLOBALS['sagnis_plugin_activation_policy_cleanup_active'] = false;
restore_current_blog();
issue219_native_activate_network( $repeat_plugin );
$second = issue219_native_state( $repeat_plugin );
issue219_native_ok( $first['token'] !== $second['token'], 'repeated activation creates a new generation' );
issue219_native_ok( 0 === $second['offset'], 'repeated activation resets cleanup offset' );
issue219_native_drain( $repeat_plugin );
issue219_native_ok( ! in_array( $repeat_plugin, issue219_native_raw_active( $second_id ), true ), 'repeated activation cleans new site' );

echo 'ISSUE219_NATIVE_MATRIX_PASS tests=' . $GLOBALS['issue219_native_tests'] . ' sites=' . count( issue219_native_sites() ) . PHP_EOL;
