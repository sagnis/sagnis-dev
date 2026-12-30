<?php
/**
 * Direct SQLite PDO inspection helper for Sagnis #274 (bypasses $wpdb translation for ground-truth checks).
 * Usage: php issue274-sqlite-admin.php '<json payload: {file, sql} | {file, integrity:true}>'
 */

$in   = json_decode( isset( $argv[1] ) ? $argv[1] : '{}', true );
$file = isset( $in['file'] ) ? $in['file'] : '';
if ( ! $file || ! is_file( $file ) ) {
	echo json_encode( array( 'rows' => array(), 'missing_file' => true ) );
	exit( 0 );
}
try {
	$pdo = new PDO( 'sqlite:' . $file, null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
	$pdo->setAttribute( PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC );
	if ( ! empty( $in['integrity'] ) ) {
		echo json_encode( array( 'integrity_check' => $pdo->query( 'PRAGMA integrity_check' )->fetchAll( PDO::FETCH_COLUMN ) ) );
		exit( 0 );
	}
	$sql  = (string) ( $in['sql'] ?? '' );
	$stmt = $pdo->query( $sql );
	$rows = $stmt ? $stmt->fetchAll() : array();
	echo json_encode( array( 'rows' => $rows ) );
} catch ( Throwable $e ) {
	echo json_encode( array( 'rows' => array(), 'error' => $e->getMessage() ) );
}
