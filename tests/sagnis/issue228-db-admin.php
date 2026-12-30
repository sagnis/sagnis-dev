<?php
/**
 * Direct mysqli helper for #228 native MySQL/MariaDB matrix.
 *
 * Usage: php tests/sagnis/issue228-db-admin.php '<json>'
 * JSON fields: host, user, password, action, and action-specific fields.
 * Never loads WordPress or wp-content/db.php, so inventories reflect real engine state.
 */

if ( PHP_SAPI !== 'cli' ) {
	exit( 1 );
}

$args = json_decode( isset( $argv[1] ) ? $argv[1] : '', true );
if ( ! is_array( $args ) ) {
	fwrite( STDERR, "Invalid JSON arguments.\n" );
	exit( 2 );
}

mysqli_report( MYSQLI_REPORT_OFF );

$action = (string) ( $args['action'] ?? '' );
$conn   = mysqli_init();
// Only pass explicit port when host has none (IPv6 bracket handling included).
$host     = (string) $args['host'];
$port     = (int) ( $args['port'] ?? 3306 );
$password = (string) $args['password'];
$user     = (string) ( $args['user'] ?? 'root' );

if ( ! @mysqli_real_connect( $conn, $host, $user, $password, null, $port ) ) {
	fwrite( STDERR, 'Connect failed: ' . mysqli_connect_error() . "\n" );
	exit( 1 );
}
mysqli_set_charset( $conn, 'utf8mb4' );

$run_query = static function ( $sql ) use ( $conn ) {
	$res = mysqli_query( $conn, $sql );
	if ( false === $res ) {
		throw new RuntimeException( mysqli_errno( $conn ) . ': ' . mysqli_error( $conn ) . ' SQL: ' . $sql );
	}
	return $res;
};

try {
	switch ( $action ) {
		case 'version':
			$row = mysqli_fetch_row( $run_query( 'SELECT VERSION()' ) );
			echo wp_json_encode_simple( array( 'version' => $row[0] ) );
			break;

		case 'create_db':
			$name = (string) $args['name'];
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $name ) ) {
				throw new RuntimeException( 'Unsafe database name' );
			}
			$run_query( "CREATE DATABASE IF NOT EXISTS `{$name}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci" );
			echo wp_json_encode_simple( array( 'created' => $name ) );
			break;

		case 'drop_db':
			$name = (string) $args['name'];
			if ( ! preg_match( '/^[A-Za-z0-9_]+$/', $name ) ) {
				throw new RuntimeException( 'Unsafe database name' );
			}
			$run_query( "DROP DATABASE IF EXISTS `{$name}`" );
			echo wp_json_encode_simple( array( 'dropped' => $name ) );
			break;

		case 'tables':
			// schemas: list of database names. Returns {schema: sorted table list}.
			$schemas = array_values( array_unique( array_map( 'strval', (array) ( $args['schemas'] ?? array() ) ) ) );
			$quoted  = array();
			foreach ( $schemas as $s ) {
				$s = mysqli_real_escape_string( $conn, $s );
				if ( '' !== $s ) {
					$quoted[] = "'" . $s . "'";
				}
			}
			$out = array_fill_keys( $schemas, array() );
			if ( $quoted ) {
				$res = $run_query( 'SELECT TABLE_SCHEMA, TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA IN (' . implode( ',', $quoted ) . ') ORDER BY TABLE_SCHEMA, TABLE_NAME' );
				while ( $row = mysqli_fetch_row( $res ) ) {
					if ( isset( $out[ $row[0] ] ) ) {
						$out[ $row[0] ][] = $row[1];
					}
				}
			}
			echo wp_json_encode_simple( $out );
			break;

		case 'scalar':
			$db  = (string) ( $args['db'] ?? '' );
			$sql = (string) $args['sql'];
			if ( '' !== $db ) {
				$run_query( 'USE `' . preg_replace( '/[^A-Za-z0-9_]/', '', $db ) . '`' );
			}
			$res = $run_query( $sql );
			if ( $res instanceof mysqli_result ) {
				$rows = array();
				while ( $row = mysqli_fetch_assoc( $res ) ) {
					$rows[] = $row;
				}
				echo wp_json_encode_simple( array( 'rows' => $rows ) );
			} else {
				echo wp_json_encode_simple( array( 'affected' => mysqli_affected_rows( $conn ) ) );
			}
			break;

		default:
			throw new RuntimeException( 'Unknown action: ' . $action );
	}
} catch ( Throwable $e ) {
	fwrite( STDERR, 'Helper error: ' . $e->getMessage() . "\n" );
	exit( 1 );
}

/**
 * Local JSON encoder avoiding WordPress dependency.
 *
 * @param mixed $value Value.
 * @return string
 */
function wp_json_encode_simple( $value ) {
	return json_encode( $value, JSON_UNESCAPED_SLASHES );
}
