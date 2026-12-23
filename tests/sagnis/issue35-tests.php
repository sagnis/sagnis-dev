<?php
/**
 * Standalone unit tests for issue #35 associative wp_mail() $headers normalization.
 *
 * Uses real WP_Hook (src/wp-includes/plugin.php), real core wp_mail() from
 * src/wp-includes/pluggable.php, and real PHPMailer with send() intercepted so no
 * network/mail() calls occur. Any PHP warning, notice, or deprecation (E_ALL) is
 * converted into an exception and fails the suite immediately.
 *
 * Run with: php tests/sagnis/issue35-tests.php
 */

error_reporting( E_ALL );
ini_set( 'display_errors', '1' );

set_error_handler(
	static function ( $severity, $message, $file, $line ) {
		if ( ! ( error_reporting() & $severity ) ) {
			return false;
		}
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );
define( 'WPINC', 'wp-includes' );
define( 'WP_CONTENT_DIR', ABSPATH . 'wp-content' );

$GLOBALS['wp_version'] = '7.2';
$GLOBALS['t35_count']  = 0;

function t35_assert( $cond, $msg ) {
	if ( ! $cond ) {
		fwrite( STDERR, "issue35 assertion failed: {$msg}\n" );
		exit( 1 );
	}
	++$GLOBALS['t35_count'];
}

function t35_assert_same( $expected, $actual, $msg ) {
	t35_assert( $expected === $actual, $msg . ' (expected ' . var_export( $expected, true ) . ', got ' . var_export( $actual, true ) . ')' );
}

// Minimal WordPress stubs used by Sagnis modules / core wp_mail() at call time.
function __( $text, $domain = 'default' ) {
	unset( $domain );
	return $text;
}
function esc_html( $text ) { return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $text, $domain = 'default' ) { return esc_html( __( $text, $domain ) ); }
function esc_attr( $text ) { return esc_html( $text ); }
function esc_url( $url ) { return esc_html( $url ); }
function home_url( $path = '/' ) { return 'https://example.test' . $path; }
function admin_url( $path = '' ) { return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' ); }
function includes_url( $path = '' ) { return 'https://example.test/wp-includes/' . ltrim( (string) $path, '/' ); }
function network_home_url( $path = '' ) { return 'https://example.test/' . ltrim( (string) $path, '/' ); }
function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( $url ) : parse_url( $url, $component ); }
function get_option( $key, $default_value = false ) { return 'blogname' === $key ? 'Test Site' : $default_value; }
function get_bloginfo( $show = '' ) { return 'charset' === $show ? 'UTF-8' : ( 'name' === $show ? 'Test Site' : '' ); }
function is_admin() { return false; }
function wp_login_url() { return 'https://example.test/wp-login.php'; }
function trailingslashit( $string ) { return rtrim( $string, '/\\' ) . '/'; }
function is_email( $email ) { return (bool) filter_var( $email, FILTER_VALIDATE_EMAIL ); }
class WP_Error {
	public function __construct( $code = '', $message = '', $data = null ) {
		unset( $code, $message, $data );
	}
}

// Real WordPress hook engine, Sagnis branding/mail modules, PHPMailer, and core wp_mail().
require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/sagnis/brand.php';
require ABSPATH . 'wp-includes/sagnis/identity.php';
require ABSPATH . 'wp-includes/sagnis/sample-data.php';
require ABSPATH . 'wp-includes/PHPMailer/Exception.php';
require ABSPATH . 'wp-includes/PHPMailer/SMTP.php';
require ABSPATH . 'wp-includes/PHPMailer/PHPMailer.php';
require ABSPATH . 'wp-includes/pluggable.php';

/**
 * Real PHPMailer subclass that records send() instead of invoking PHP mail().
 */
class Sagnis_Issue35_Test_PHPMailer extends \PHPMailer\PHPMailer\PHPMailer {
	public $send_called = 0;

	public function send() {
		++$this->send_called;
		return true;
	}
}

function t35_run_wp_mail( $headers, &$captured_pre = null, $extra_wp_mail_atts = array() ) {
	$captured_pre = null;
	$phpmailer    = new Sagnis_Issue35_Test_PHPMailer( true );
	$GLOBALS['phpmailer'] = $phpmailer;

	$pre_cb = static function ( $return, $atts ) use ( &$captured_pre ) {
		$captured_pre = $atts;
		return $return; // null: continue normal wp_mail() execution.
	};
	add_filter( 'pre_wp_mail', $pre_cb, 10, 2 );

	try {
		$args = array_merge(
			array(
				'to'          => 'recipient@example.test',
				'subject'     => 'Issue 35 test',
				'message'     => 'Body text',
				'headers'     => $headers,
				'attachments' => array(),
			),
			$extra_wp_mail_atts
		);
		$result = call_user_func_array( 'wp_mail', array( $args['to'], $args['subject'], $args['message'], $args['headers'], $args['attachments'] ) );
	} finally {
		remove_filter( 'pre_wp_mail', $pre_cb, 10 );
	}

	return array( $result, $phpmailer );
}

// ---------------------------------------------------------------------------
// 1. Hook registration and priority contract (real WP_Hook engine).
// ---------------------------------------------------------------------------
t35_assert( 5 === has_filter( 'wp_mail', 'sagnis_normalize_wp_mail_headers' ), 'Associative header normalizer is hooked to wp_mail at priority 5.' );
t35_assert( 10 === has_filter( 'wp_mail', 'sagnis_filter_wp_mail_args' ), 'sagnis_filter_wp_mail_args remains at priority 10.' );
t35_assert( false !== has_filter( 'wp_mail_from_name', 'sagnis_filter_mail_from_name' ), 'Sagnis wp_mail_from_name baseline filter is active.' );

$mail_hooks = array();
foreach ( $GLOBALS['wp_filter']['wp_mail']->callbacks as $priority => $callbacks ) {
	foreach ( $callbacks as $cb ) {
		if ( is_string( $cb['function'] ) ) {
			$mail_hooks[ $cb['function'] ] = $priority;
		}
	}
}
t35_assert( $mail_hooks['sagnis_normalize_wp_mail_headers'] < $mail_hooks['sagnis_filter_wp_mail_args'], 'Priority-5 normalizer runs strictly before priority-10 From filter.' );

// ---------------------------------------------------------------------------
// 2. Pass-through: non-array $atts, non-array headers, string[], newline strings.
// ---------------------------------------------------------------------------
t35_assert_same( null, sagnis_normalize_wp_mail_headers( null ), 'Null $atts passes through unchanged.' );
t35_assert_same( 'plain string', sagnis_normalize_wp_mail_headers( 'plain string' ), 'Non-array $atts string passes through unchanged.' );
t35_assert_same( 42, sagnis_normalize_wp_mail_headers( 42 ), 'Scalar non-array $atts passes through unchanged.' );
t35_assert_same( false, sagnis_normalize_wp_mail_headers( false ), 'Boolean false $atts passes through unchanged.' );

$missing = array( 'to' => 'a@b.test', 'subject' => 'Hi' );
t35_assert_same( $missing, sagnis_normalize_wp_mail_headers( $missing ), 'Missing headers key passes through unchanged.' );

$null_headers = array( 'to' => 'a@b.test', 'headers' => null );
t35_assert_same( $null_headers, sagnis_normalize_wp_mail_headers( $null_headers ), 'Null headers pass through unchanged.' );
t35_assert_same( $null_headers, apply_filters( 'wp_mail', $null_headers ), 'Null headers unchanged through full wp_mail filter chain.' );

$string_headers = "Content-Type: text/plain; charset=UTF-8\r\nX-Custom: one\nReply-To: a@b.test";
t35_assert_same( array( 'headers' => $string_headers ), sagnis_normalize_wp_mail_headers( array( 'headers' => $string_headers ) ), 'Newline-delimited string headers unchanged by priority-5 normalizer.' );
t35_assert_same( array( 'headers' => $string_headers ), apply_filters( 'wp_mail', array( 'headers' => $string_headers ) ), 'Newline-delimited string headers unchanged by full wp_mail filter chain.' );

$ms_string = "From: \"WordPress\" <x@y.test>\r\nContent-Type: text/plain; charset=UTF-8";
$ms_after  = apply_filters( 'wp_mail', array( 'headers' => $ms_string ) );
t35_assert_same( "From: Sagnis <x@y.test>\r\nContent-Type: text/plain; charset=UTF-8", $ms_after['headers'], 'Existing priority-10 string From WordPress -> Sagnis behavior still works unchanged.' );

$list_headers = array( 'X-Custom: 1', 'Reply-To: a@b.test', 'Content-Type: text/html' );
t35_assert_same( array( 'headers' => $list_headers ), apply_filters( 'wp_mail', array( 'headers' => $list_headers ) ), 'Plain string[] headers array is strictly identical after wp_mail filters.' );

$list_from = array( 'From: WordPress <a@b.test>', 'X-Custom: 1' );
t35_assert_same( array( 'headers' => array( 'From: Sagnis <a@b.test>', 'X-Custom: 1' ) ), apply_filters( 'wp_mail', array( 'headers' => $list_from ) ), 'Existing string[] From WordPress header still rewritten to Sagnis at priority 10.' );

// ---------------------------------------------------------------------------
// 3. Associative key/value conversion rules.
// ---------------------------------------------------------------------------
$norm = static function ( array $headers ) {
	$out = sagnis_normalize_wp_mail_headers( array( 'headers' => $headers ) );
	return $out['headers'];
};

t35_assert_same( array( 'X-Url: https://example.com' ), $norm( array( 'X-Url' => 'https://example.com' ) ), 'X-Url https URL becomes clean single header string.' );
t35_assert_same( array( 'X-Url: https://example.com:8443/a?b=1:2' ), $norm( array( 'X-Url' => 'https://example.com:8443/a?b=1:2' ) ), 'URL port and extra colons preserved inside value.' );
t35_assert_same( array( 'Cc: a@b.test' ), $norm( array( 'Cc' => 'a@b.test' ) ), 'Scalar Cc expands to one Cc line.' );
t35_assert_same( array( 'Cc: a@b.test', 'Cc: Name <b@b.test>' ), $norm( array( 'Cc' => array( 'a@b.test', 'Name <b@b.test>' ) ) ), 'Array Cc expands per item in order.' );
t35_assert_same( array( 'Bcc: hidden@b.test' ), $norm( array( 'Bcc' => 'hidden@b.test' ) ), 'Scalar Bcc expands.' );
t35_assert_same( array( 'Bcc: b1@b.test', 'Bcc: b2@b.test' ), $norm( array( 'Bcc' => array( 'b1@b.test', 'b2@b.test' ) ) ), 'Array Bcc expands per item.' );
t35_assert_same( array( 'Reply-To: r1@b.test' ), $norm( array( 'Reply-To' => 'r1@b.test' ) ), 'Scalar Reply-To expands.' );
t35_assert_same( array( 'Reply-To: r1@b.test', 'Reply-To: r2@b.test' ), $norm( array( 'Reply-To' => array( 'r1@b.test', 'r2@b.test' ) ) ), 'Array Reply-To expands per item.' );

$mixed = array(
	'X-First: 1',
	'X-Url' => 'https://example.com',
	5       => 'X-Fifth: kept',
	'Cc'    => array( 'c1@b.test', 'c2@b.test' ),
	2       => 'X-Key2: kept',
	'X-Last' => 'end',
);
t35_assert_same(
	array( 'X-First: 1', 'X-Url: https://example.com', 'X-Fifth: kept', 'Cc: c1@b.test', 'Cc: c2@b.test', 'X-Key2: kept', 'X-Last: end' ),
	$norm( $mixed ),
	'Mixed numeric + associative headers preserve order and numeric-keyed strings with sequential numeric output keys.'
);

t35_assert_same( array( 'content-type: text/html' ), $norm( array( 'content-type' => 'text/html' ) ), 'Header key case is preserved.' );
t35_assert_same( array( 'X-API-2: v1' ), $norm( array( 'X-API-2' => 'v1' ) ), 'Hyphenated alphanumeric keys allowed.' );
t35_assert_same( array( 'X-Num: 42', 'X-Float: 1.5', 'X-Zero: 0' ), $norm( array( 'X-Num' => 42, 'X-Float' => 1.5, 'X-Zero' => 0 ) ), 'Int/float scalar values including zero convert cleanly.' );
t35_assert_same( array(), $norm( array() ), 'Empty headers array normalizes to empty array.' );

// ---------------------------------------------------------------------------
// 4. Security and validation — malformed keys/values skipped with ZERO warnings.
// ---------------------------------------------------------------------------
$bad_keys = array(
	''            => 'empty',
	'Bad Key'     => 'space',
	'Bad:Key'     => 'colon',
	'Foo: Bar'    => 'colon space',
	'Bad_Key'     => 'underscore not in /^[A-Za-z0-9-]+$/',
	"Bad\n"       => 'trailing newline bypass attempt',
	"Bad\r"       => 'trailing CR',
	"X-Ok\r\nInjected: yes" => 'embedded CRLF in key',
);
t35_assert_same( array( 'X-Good: safe' ), $norm( array_merge( $bad_keys, array( 'X-Good' => 'safe' ) ) ), 'All malformed header keys (spaces, colons, CR/LF including trailing newline) rejected cleanly.' );

$bad_values = array(
	'X-Empty'     => '',
	'X-Spaces'    => " \t ",
	'X-Null'      => null,
	'X-True'      => true,
	'X-False'     => false,
	'X-Obj'       => new stdClass(),
	'X-Nested'    => array( array( 'deep' => 'x' ) ),
	'X-CR'        => "hello\rgoodbye",
	'X-LF'        => "hello\nBcc: evil@b.test",
	'X-CRLF'      => "a@b.test\r\nBcc: evil@b.test",
);
t35_assert_same( array(), $norm( $bad_values ), 'Empty, whitespace, null, bool, object, nested array, and CR/LF injection values all rejected without warnings.' );

t35_assert_same(
	array( 'Cc: valid@b.test', 'Cc: second@b.test' ),
	$norm( array( 'Cc' => array( 'valid@b.test', array( 'bad' ), new stdClass(), '', null, true, false, "bad\r\nBcc: x@y.test", '  ', 'second@b.test' ) ) ),
	'Array header values skip invalid items individually and keep valid scalar items in order.'
);

t35_assert_same(
	array( 'X-Good: ok' ),
	$norm( array( 0 => array( 'bad numeric array' ), 1 => 'X-Good: ok', 2 => null, 3 => 99 ) ),
	'Numeric-keyed non-string values are skipped cleanly while numeric-keyed strings pass unchanged.'
);

// ---------------------------------------------------------------------------
// 5. Full wp_mail filter chain: priority-5 + priority-10 From + pre_wp_mail.
// ---------------------------------------------------------------------------
$from_assoc = apply_filters( 'wp_mail', array( 'headers' => array( 'From' => 'WordPress <a@b.test>' ) ) );
t35_assert_same( array( 'From: Sagnis <a@b.test>' ), $from_assoc['headers'], "['From' => 'WordPress <a@b.test>'] normalizes at priority 5 then becomes single 'From: Sagnis <a@b.test>' at priority 10." );

$from_quoted = apply_filters( 'wp_mail', array( 'headers' => array( 'From' => '"WordPress" <a@b.test>' ) ) );
t35_assert_same( array( 'From: Sagnis <a@b.test>' ), $from_quoted['headers'], 'Quoted WordPress From display name in associative headers becomes Sagnis once.' );

$custom_from_assoc = apply_filters( 'wp_mail', array( 'headers' => array( 'From' => 'Custom Network <net@b.test>' ) ) );
t35_assert_same( array( 'From: Custom Network <net@b.test>' ), $custom_from_assoc['headers'], 'Custom non-WordPress From display name in associative header is left intact in raw headers.' );

$pre_seen = null;
$pre_cb   = static function ( $return, $atts ) use ( &$pre_seen ) {
	$pre_seen = $atts['headers'];
	return true; // Short-circuit wp_mail() so PHPMailer is never touched.
};
add_filter( 'pre_wp_mail', $pre_cb, 10, 2 );
$pre_result = wp_mail( 'to@example.test', 'Sub', 'Msg', array( 'From' => 'WordPress <a@b.test>', 'X-Url' => 'https://example.com', 'Cc' => array( '1@b.test', '2@b.test' ) ) );
remove_filter( 'pre_wp_mail', $pre_cb, 10 );

t35_assert( true === $pre_result, 'pre_wp_mail short-circuit returns true without sending mail.' );
t35_assert_same( array( 'From: Sagnis <a@b.test>', 'X-Url: https://example.com', 'Cc: 1@b.test', 'Cc: 2@b.test' ), $pre_seen, "pre_wp_mail handler sees only clean 'Header: value' strings in original order." );
foreach ( $pre_seen as $line ) {
	t35_assert( is_string( $line ) && 1 === preg_match( '/^[A-Za-z0-9-]+: [^\r\n]+$/D', $line ), 'pre_wp_mail header entry is a clean single-line Header: value string.' );
}

// ---------------------------------------------------------------------------
// 6. End-to-end real wp_mail() execution feeding real PHPMailer (send intercepted).
// ---------------------------------------------------------------------------
list( $sent, $mailer ) = t35_run_wp_mail( array( 'From' => 'WordPress <a@b.test>', 'X-Url' => 'https://example.com' ), $pre_headers );
t35_assert( true === $sent && 1 === $mailer->send_called, 'Real wp_mail() completes through PHPMailer send() stub.' );
t35_assert( is_array( $pre_headers ) && array( 'From: Sagnis <a@b.test>', 'X-Url: https://example.com' ) === $pre_headers['headers'], 'End-to-end pre_wp_mail sees normalized From and X-Url strings.' );
t35_assert_same( 'a@b.test', $mailer->From, 'PHPMailer From address preserved from associative From header.' );
t35_assert_same( 'Sagnis', $mailer->FromName, 'PHPMailer FromName is Sagnis via wp_mail_from_name.' );

$headers_text = $mailer->createHeader();
$from_lines   = preg_grep( '/^From:/i', explode( "\n", str_replace( "\r\n", "\n", $headers_text ) ) );
t35_assert_same( array( 'From: Sagnis <a@b.test>' ), array_values( array_map( 'trim', $from_lines ) ), 'PHPMailer emits exactly one From: Sagnis <a@b.test> header line.' );
t35_assert( ! str_contains( $headers_text, 'WordPress' ), 'PHPMailer MIME header string contains no WordPress From branding.' );
t35_assert( false === strpos( $headers_text, 'https:' . "\n" ) && ! str_contains( $headers_text, "\r\nhttps:" ), 'No bogus https: header line emitted.' );
$custom = $mailer->getCustomHeaders();
t35_assert( in_array( array( 'X-Url', 'https://example.com' ), $custom, true ), 'PHPMailer CustomHeader contains [X-Url, https://example.com] with full URL intact.' );
t35_assert( ! in_array( 'https', array_column( $custom, 0 ), true ), "PHPMailer custom headers never contain bogus 'https' header name." );
$from_custom = array_values( array_filter( array_column( $custom, 0 ), static fn( $n ) => 0 === strcasecmp( $n, 'From' ) ) );
t35_assert_same( array(), $from_custom, 'No duplicate From custom header alongside PHPMailer From.' );

list( , $addr_mailer ) = t35_run_wp_mail(
	array(
		'Cc'       => array( 'cc1@b.test', 'Name Two <cc2@b.test>' ),
		'Bcc'      => 'bcc1@b.test',
		'Reply-To' => array( 'r1@b.test', 'r2@b.test' ),
	)
);
t35_assert_same( array( 'cc1@b.test', 'cc2@b.test' ), array_map( 'strval', array_column( $addr_mailer->getCcAddresses(), 0 ) ), 'Associative Cc scalar/array items reach PHPMailer CC list.' );
t35_assert_same( array( 'bcc1@b.test' ), array_column( $addr_mailer->getBccAddresses(), 0 ), 'Associative scalar Bcc reaches PHPMailer BCC list.' );
t35_assert_same( array( 'r1@b.test', 'r2@b.test' ), array_column( $addr_mailer->getReplyToAddresses(), 0 ), 'Associative Reply-To array reaches PHPMailer Reply-To list.' );
t35_assert_same( 'Sagnis', $addr_mailer->FromName, 'Default From name also filtered to Sagnis when no From header given.' );

list( , $mixed_mailer ) = t35_run_wp_mail( $mixed );
$mixed_custom = $mixed_mailer->getCustomHeaders();
t35_assert( in_array( array( 'X-First', '1' ), $mixed_custom, true ) && in_array( array( 'X-Fifth', 'kept' ), $mixed_custom, true ) && in_array( array( 'X-Last', 'end' ), $mixed_custom, true ), 'Mixed numeric-keyed headers reach PHPMailer custom headers.' );
t35_assert( in_array( array( 'X-Url', 'https://example.com' ), $mixed_custom, true ), 'Mixed associative X-Url header reaches PHPMailer custom headers.' );
t35_assert_same( array( 'c1@b.test', 'c2@b.test' ), array_column( $mixed_mailer->getCcAddresses(), 0 ), 'Mixed associative Cc entries reach PHPMailer.' );

list( $evil_sent, $evil_mailer ) = t35_run_wp_mail(
	array_merge(
		$bad_keys,
		$bad_values,
		array( 'X-Safe' => 'yes', 'Bcc' => 'ok-bcc@b.test' )
	)
);
t35_assert( true === $evil_sent, 'wp_mail() succeeds cleanly with hostile associative headers present.' );
t35_assert_same( array( 'ok-bcc@b.test' ), array_column( $evil_mailer->getBccAddresses(), 0 ), 'CR/LF injection attempts never inject extra Bcc recipients.' );
$evil_custom = $evil_mailer->getCustomHeaders();
t35_assert( in_array( array( 'X-Safe', 'yes' ), $evil_custom, true ), 'Valid custom header survives alongside hostile keys.' );
foreach ( $evil_custom as $entry ) {
	t35_assert( ! strpbrk( $entry[0] . ':' . $entry[1], "\r\n" ), 'No custom header reaching PHPMailer contains CR or LF.' );
	t35_assert( ! in_array( $entry[0], array( 'X-Empty', 'X-Spaces', 'Bad Key', 'Bad:Key', 'X-LF', 'Bad' ), true ), 'Rejected malformed header absent from PHPMailer.' );
}

list( , $str_mailer ) = t35_run_wp_mail( "Content-Type: text/html\nX-Plain: string-ok" );
t35_assert_same( 'text/html', $str_mailer->ContentType, 'Newline-delimited Content-Type string still parsed by core into PHPMailer.' );
t35_assert( in_array( array( 'X-Plain', 'string-ok' ), $str_mailer->getCustomHeaders(), true ), 'Newline-delimited custom header still parsed into PHPMailer.' );

list( , $arr_mailer ) = t35_run_wp_mail( array( 'X-Plain: arr-ok', 'Reply-To: plain@b.test' ) );
t35_assert( in_array( array( 'X-Plain', 'arr-ok' ), $arr_mailer->getCustomHeaders(), true ), 'string[] custom header still parsed into PHPMailer.' );
t35_assert_same( array( 'plain@b.test' ), array_column( $arr_mailer->getReplyToAddresses(), 0 ), 'string[] Reply-To still parsed into PHPMailer.' );

// Known limitation verification: repeated non-special custom keys overwrite in core loop (documented).
list( , $repeat_mailer ) = t35_run_wp_mail( "X-Repeat: first\nX-Repeat: second" );
$repeat_vals = array_values( array_filter( $repeat_mailer->getCustomHeaders(), static fn( $h ) => 'X-Repeat' === $h[0] ) );
t35_assert_same( array( array( 'X-Repeat', 'second' ) ), $repeat_vals, 'Documented limitation holds: core $headers[$name] loop still overwrites repeated non-special custom keys.' );

// Custom namespace guard: module must not register any sagnis_ underscore hook tags.
foreach ( $GLOBALS['wp_filter'] as $tag => $hook ) {
	t35_assert( ! str_starts_with( (string) $tag, 'sagnis_' ), "No custom hook tag uses forbidden sagnis_ prefix (found {$tag})." );
}

echo 'Sagnis issue #35 tests passed (' . $GLOBALS['t35_count'] . " assertions).\n";
