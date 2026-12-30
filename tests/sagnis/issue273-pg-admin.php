<?php
/**
 * PostgreSQL PDO CLI helper for Sagnis #273 native tests.
 * Usage: php issue273-pg-admin.php '<json payload>'
 * Actions: version, create_db, drop_db, query (runs SQL on target db, returns rows or error string).
 */

$in = json_decode( isset( $argv[1] ) ? $argv[1] : '{}', true );
if ( ! is_array( $in ) ) {
	fwrite( STDERR, "Invalid JSON\n" );
	exit( 2 );
}
$host = isset( $in['host'] ) ? $in['host'] : '127.0.0.1';
$port = isset( $in['port'] ) ? (int) $in['port'] : 5432;
$user = isset( $in['user'] ) ? $in['user'] : 'postgres';
$pass = isset( $in['password'] ) ? $in['password'] : '';
$action = isset( $in['action'] ) ? $in['action'] : 'version';
$db = ( isset( $in['db'] ) && preg_match( '/^[A-Za-z0-9_]+$/', $in['db'] ) ) ? $in['db'] : 'postgres';
$conn_db = ( $action === 'version' || $action === 'create_db' || $action === 'drop_db' ) ? 'postgres' : $db;

try {
	$pdo = new PDO( "pgsql:host={$host};port={$port};dbname={$conn_db}", $user, $pass, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
	if ( $action === 'version' ) {
		$v = $pdo->query( 'SELECT version()' )->fetchColumn();
		echo json_encode( array( 'version' => $v, 'short' => $pdo->query( 'SHOW server_version' )->fetchColumn() ) );
		exit( 0 );
	}
	if ( $action === 'create_db' ) {
		if ( $db !== 'postgres' ) {
			$pdo->exec( "CREATE DATABASE \"{$db}\"" );
		}
		echo json_encode( array( 'ok' => true ) );
		exit( 0 );
	}
	if ( $action === 'drop_db' ) {
		if ( $db !== 'postgres' ) {
			$pdo->exec( "DROP DATABASE IF EXISTS \"{$db}\" WITH (FORCE)" );
		}
		echo json_encode( array( 'ok' => true ) );
		exit( 0 );
	}
	if ( $action === 'tables' ) {
		$rows = $pdo->query( "SELECT tablename AS t FROM pg_tables WHERE schemaname = 'public' ORDER BY tablename" )->fetchAll( PDO::FETCH_COLUMN );
		echo json_encode( $rows );
		exit( 0 );
	}
	if ( $action === 'query' ) {
		$sql = (string) ( $in['sql'] ?? '' );
		$stmt = $pdo->query( $sql );
		$rows = $stmt ? $stmt->fetchAll( PDO::FETCH_ASSOC ) : array();
		echo json_encode( array( 'rows' => $rows ) );
		exit( 0 );
	}
	throw new RuntimeException( 'Unknown action ' . $action );
} catch ( Throwable $e ) {
	if ( $action === 'query' ) {
		echo json_encode( array( 'rows' => array(), 'error' => $e->getMessage() ) );
		exit( 0 );
	}
	fwrite( STDERR, $e->getMessage() . "\n" );
	exit( 1 );
}
