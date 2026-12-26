<?php
/**
 * Post via Email removal contract tests (#179).
 */

$root = dirname( __DIR__, 2 );
$tests = 0;
$fail = static function ( $message ) {
	fwrite( STDERR, "FAIL: {$message}\n" );
	exit( 1 );
};
$check = static function ( $condition, $message ) use ( &$tests, $fail ) {
	$tests++;
	if ( ! $condition ) {
		$fail( $message );
	}
};

foreach ( array( 'src/wp-mail.php', 'src/wp-includes/class-pop3.php', 'src/wp-includes/PHPMailer/POP3.php' ) as $removed ) {
	$check( ! is_file( $root . '/' . $removed ), "{$removed} is removed" );
}

$source = '';
foreach ( array(
	'src/wp-admin/options-writing.php',
	'src/wp-admin/options.php',
	'src/wp-admin/includes/schema.php',
	'src/wp-admin/network/site-settings.php',
	'src/wp-includes/formatting.php',
	'src/wp-includes/taxonomy.php',
	'src/wp-includes/sagnis/defaults.php',
	'src/wp-includes/ms-default-filters.php',
) as $file ) {
	$source .= (string) file_get_contents( $root . '/' . $file );
}
$check( false === stripos( $source, 'enable_post_by_email_configuration' ), 'Post via Email configuration hook is absent' );
$check( false === stripos( $source, 'mailserver_url' ), 'mailserver options are absent from shipped source' );
$check( false === stripos( $source, 'default_email_category' ), 'default email category is absent from shipped source' );
$check( false !== strpos( (string) file_get_contents( $root . '/src/wp-includes/pluggable.php' ), 'wp_mail' ), 'ordinary wp_mail remains available' );

echo "Sagnis issue #179 tests passed ({$tests} assertions).\n";
