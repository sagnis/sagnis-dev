<?php
/**
 * Issue #278 unit tests: editable domain/path validation and Add Site handler.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

$GLOBALS['t278_duplicates']      = array(); // domain => id
$GLOBALS['t278_wpmu_calls']      = array( 'user' => 0, 'blog' => 0 );
$GLOBALS['t278_last_blog_args']  = null;
$GLOBALS['t278_wp_die_messages'] = array();

require ABSPATH . 'wp-includes/plugin.php';
require ABSPATH . 'wp-includes/class-wp-error.php';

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
function _e( $text, $domain = null ) {
	unset( $domain );
	echo $text;
}
function esc_attr( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function wp_required_field_indicator() {
	return '<span class="required" aria-hidden="true">*</span>';
}
function is_wp_error( $thing ) {
	return $thing instanceof WP_Error;
}
function trailingslashit( $s ) {
	return rtrim( $s, '/' ) . '/';
}
function wp_unslash( $v ) {
	return is_string( $v ) ? stripslashes( $v ) : $v;
}
function get_subdirectory_reserved_names() {
	return array( 'page', 'comments', 'blog', 'files', 'feed', 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'embed' );
}
function domain_exists( $domain, $path, $network_id = 1 ) {
	$path = trailingslashit( $path );
	$key  = $domain . '|' . $path;
	return isset( $GLOBALS['t278_duplicates'][ $key ] ) ? $GLOBALS['t278_duplicates'][ $key ] : 0;
}
function current_user_can( $cap ) {
	return 'create_sites' === $cap;
}
function wp_die( $msg = '' ) {
	$GLOBALS['t278_wp_die_messages'][] = $msg;
	throw new RuntimeException( 'wp_die: ' . $msg );
}
function get_network() {
	return (object) array( 'domain' => 'net.example.test:8080', 'path' => '/' );
}
function get_current_network_id() {
	return 1;
}
function sanitize_email( $e ) {
	return trim( $e );
}
function is_email( $e ) {
	return (bool) filter_var( $e, FILTER_VALIDATE_EMAIL );
}
function email_exists( $e ) {
	return 'existing@example.test' === $e ? 42 : false;
}
function username_exists( $u ) {
	return 'taken-user' === $u ? 99 : false;
}
function sanitize_user( $u, $strict = false ) {
	$s = preg_replace( '/[^a-z0-9_\-\.@]/i', '', $u );
	return '' === $s ? '' : $s;
}
function wpmu_create_user( $username, $password, $email ) {
	++$GLOBALS['t278_wpmu_calls']['user'];
	return 55;
}
function wpmu_delete_user( $id ) {
	return true;
}
function wpmu_create_blog( $domain, $path, $title, $user_id, $meta = array(), $network_id = 1 ) {
	++$GLOBALS['t278_wpmu_calls']['blog'];
	$GLOBALS['t278_last_blog_args'] = array( $domain, $path, $title, $user_id, $network_id );
	if ( 'fail.example.test' === $domain ) {
		$GLOBALS['t278_duplicates'][ $domain . '|' . $path ] = 777; // partial site row left by failed installer
		return new WP_Error( 'site_create_failed', 'Site initialization failed.' );
	}
	return 88;
}
function wpmu_delete_blog( $id, $drop = false ) {
	$GLOBALS['t278_deleted_sites'][] = $id;
	return true;
}
function wp_generate_password( $len, $special = false ) {
	return 'GeneratedPass123';
}
function is_super_admin( $id = false ) {
	return false;
}
function get_user_option( $opt, $user_id = 0 ) {
	return 88;
}
function update_user_option( $user_id, $option, $value, $global = false ) {
	return true;
}
function wpmu_new_site_admin_notification( $id, $user_id ) {}
function wpmu_welcome_notification( $id, $user_id, $password, $title, $meta = array() ) {
	return true;
}
function get_available_languages() {
	return array();
}
function add_query_arg( $args, $url ) {
	return $url . '?' . http_build_query( $args );
}
function wp_unslash_compat( $v ) {
	return $v;
}

$GLOBALS['wpdb'] = new class() {
	public function hide_errors() {}
	public function show_errors() {}
};

require ABSPATH . 'wp-admin/sagnis/site-creation.php';

$assertions = 0;
$check      = static function ( $cond, $msg ) use ( &$assertions ) {
	++$assertions;
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL: {$msg}\n" );
		exit( 1 );
	}
};

$defs = sagnis_new_site_form_defaults();
$check( 'net.example.test:8080' === $defs['domain'] && '/site/' === $defs['path'], 'Form defaults prefill network domain and a non-conflicting suggested path' );

// Domain syntax valid cases.
$check( 'blog.example.com' === sagnis_site_creation_validate_domain_input( 'Blog.Example.COM' ), 'Domain lowercases and trims valid FQDN' );
$check( '127.0.0.1:8080' === sagnis_site_creation_validate_domain_input( '127.0.0.1:8080' ), 'IPv4 with port accepted' );
$check( 'localhost' === sagnis_site_creation_validate_domain_input( 'localhost' ), 'localhost accepted' );
$check( '[::1]:9090' === sagnis_site_creation_validate_domain_input( '[::1]:9090' ), 'Bracketed IPv6 with port accepted' );

// Domain syntax invalid cases.
$bad_domains = array(
	'https://blog.example.com'      => 'scheme rejected',
	'http://blog.example.com/'      => 'scheme and slash rejected',
	'user@blog.example.com'         => 'credentials rejected',
	'blog.example.com/path'         => 'slash in domain rejected',
	'blog.example.com?x=1'          => 'query string rejected',
	'blog.example.com#frag'         => 'fragment rejected',
	'blog..example.com'             => 'empty label rejected',
	'-blog.example.com'             => 'leading hyphen rejected',
	'blog-.example.com'             => 'trailing hyphen label rejected',
	'blog.example.com:0'            => 'port 0 rejected',
	'blog.example.com:70000'        => 'port out of range rejected',
	''                              => 'empty domain rejected',
);
foreach ( $bad_domains as $in => $label ) {
	$check( is_wp_error( sagnis_site_creation_validate_domain_input( $in ) ), "Domain {$label} ({$in})" );
}

// Path valid and canonical normalization.
$check( '/' === sagnis_site_creation_validate_path_input( '' ), 'Empty path normalizes to root /' );
$check( '/site/' === sagnis_site_creation_validate_path_input( 'site' ), 'Path site normalizes to /site/' );
$check( '/foo/bar/' === sagnis_site_creation_validate_path_input( '//foo//bar//' ), 'Multiple slashes collapse and trailing slash added' );

// Path invalid cases.
$bad_paths = array( 'wp-admin', '/wp-admin/', 'blog', '/feed/', 'wp-content', 'foo/../bar/', 'foo/./bar', 'foo?x=1', 'foo#bar', 'foo%2Fbar', 'foo\\bar' );
foreach ( $bad_paths as $in ) {
	$check( is_wp_error( sagnis_site_creation_validate_path_input( $in ) ), "Invalid path rejected: {$in}" );
}

// Duplicate detection in the live Add Site handler.
$GLOBALS['t278_duplicates']['taken.example.com|/dup/'] = 10;
$dup_res = sagnis_handle_network_add_site( array( 'domain' => 'taken.example.com', 'path' => '/dup/', 'title' => 'T', 'email' => 'a@b.test' ), '' );
$check( ! empty( $dup_res['errors'] ) && false !== strpos( implode( ' ', $dup_res['errors'] ), 'already exists in this network' ), 'Duplicate domain/path rejected by Add Site handler' );

// Handler must reject invalid values before ANY user/blog writes.
$before_calls = $GLOBALS['t278_wpmu_calls'];
$invalid_posts = array(
	array( 'domain' => 'https://bad.test', 'path' => '/ok/', 'title' => 'T', 'email' => 'a@b.test' ),
	array( 'domain' => 'good.example.test', 'path' => 'wp-admin', 'title' => 'T', 'email' => 'a@b.test' ),
	array( 'domain' => 'taken.example.com', 'path' => '/dup/', 'title' => 'T', 'email' => 'a@b.test' ),
	array( 'domain' => 'good.example.test', 'path' => '/ok/', 'title' => '', 'email' => 'a@b.test' ),
	array( 'domain' => 'good.example.test', 'path' => '/ok/', 'title' => 'T', 'email' => 'not-an-email' ),
);
foreach ( $invalid_posts as $i => $post ) {
	$res = sagnis_handle_network_add_site( $post, '' );
	$check( ! empty( $res['errors'] ) && empty( $res['redirect'] ), "Invalid POST #{$i} returns field error messages" );
}
$check( $GLOBALS['t278_wpmu_calls'] === $before_calls, 'No user or site created for any invalid submission (zero partial state)' );

// Successful custom domain + custom path creates site with exact structured values.
$res = sagnis_handle_network_add_site( array( 'domain' => 'custom.example.test', 'path' => 'my-section/sub', 'title' => 'Custom Site', 'email' => 'owner@example.test' ), '' );
$check( empty( $res['errors'] ) && ! empty( $res['redirect'] ), 'Valid custom domain/path succeeds and returns redirect' );
$last = $GLOBALS['t278_last_blog_args'];
$check( 'custom.example.test' === $last[0] && '/my-section/sub/' === $last[1], 'wpmu_create_blog receives exact entered domain and normalized slash-safe path' );

// Creation failure never deletes a blog found by domain (it may belong to a concurrent request); cleans up only the new user.
$before_deleted_count = count( $GLOBALS['t278_deleted_sites'] ?? array() );
$res_fail = sagnis_handle_network_add_site( array( 'domain' => 'fail.example.test', 'path' => '/oops/', 'title' => 'Fail Site', 'email' => 'fail@example.test' ), '' );
$check( ! empty( $res_fail['errors'] ) && empty( $res_fail['redirect'] ), 'wpmu_create_blog failure returns form error instead of success redirect' );
$check( count( $GLOBALS['t278_deleted_sites'] ?? array() ) === $before_deleted_count, 'wpmu_delete_blog is never called on wpmu_create_blog WP_Error even when domain_exists now returns an ID' );

// Reserved first path segments are rejected case-insensitively.
$check( is_wp_error( sagnis_site_creation_validate_path_input( '/WP-ADMIN/' ) ) && 'path_reserved' === sagnis_site_creation_validate_path_input( '/WP-ADMIN/' )->get_error_code(), '/WP-ADMIN/ rejected as reserved path case-insensitively' );
$check( is_wp_error( sagnis_site_creation_validate_path_input( '/Blog/' ) ), '/Blog/ rejected as reserved path case-insensitively' );
$check( '/Blog-Archive/' === sagnis_site_creation_validate_path_input( '/Blog-Archive/' ), 'Non-reserved case variation path still accepted' );

// Address fields renderer extracted from site-new.php into Sagnis render callback.
ob_start();
sagnis_render_new_site_address_fields( array( 'domain' => 'blog.example.test', 'path' => '/sub/' ) );
$html = ob_get_clean();
$check( false !== strpos( $html, 'name="blog[domain]"' ), 'Rendered HTML contains blog[domain] input name' );
$check( false !== strpos( $html, 'id="site-address"' ), 'Rendered HTML contains #site-address ID' );
$check( false !== strpos( $html, 'value="blog.example.test"' ), 'Rendered HTML prefills domain value' );
$check( false !== strpos( $html, 'name="blog[path]"' ), 'Rendered HTML contains blog[path] input name' );
$check( false !== strpos( $html, 'id="site-path"' ), 'Rendered HTML contains #site-path ID' );
$check( false !== strpos( $html, 'value="/sub/"' ), 'Rendered HTML prefills path value' );
$check( false !== strpos( $html, '<label for="site-address">' ) && false !== strpos( $html, '<label for="site-path">' ), 'Rendered HTML contains Domain and Path labels' );
$check( false !== strpos( $html, 'Domain' ) && false !== strpos( $html, 'Path' ), 'Rendered HTML contains Domain and Path label text' );
$check( false !== strpos( $html, 'id="site-address-desc"' ) && false !== strpos( $html, 'id="site-path-desc"' ), 'Rendered HTML contains field description IDs' );
$check( false !== strpos( $html, 'Enter the full domain (e.g. blog.example.com or 127.0.0.1:8080) without http:// or https://. Defaults to the network domain and can be customized.' ), 'Rendered HTML contains exact domain description' );
$check( false !== strpos( $html, 'Enter a site path such as / or /site/. Paths are normalized with leading and trailing slashes. Reserved network and admin paths cannot be used.' ), 'Rendered HTML contains exact path description' );
$check( false !== strpos( $html, wp_required_field_indicator() ), 'Rendered HTML contains required field indicator' );

ob_start();
sagnis_render_new_site_address_fields( array() );
$empty_html = ob_get_clean();
$check( substr_count( $empty_html, 'value=""' ) === 2, 'Missing form value keys safely fall back to empty string' );

ob_start();
sagnis_render_new_site_address_fields( array( 'domain' => 'x" onfocus="x', 'path' => '/a"b/' ) );
$escaped_html = ob_get_clean();
$check( false !== strpos( $escaped_html, 'value="x&quot; onfocus=&quot;x"' ) && false === strpos( $escaped_html, 'value="x" onfocus="x"' ), 'Domain value is attribute-escaped via esc_attr' );
$check( false !== strpos( $escaped_html, 'value="/a&quot;b/"' ) && false === strpos( $escaped_html, 'value="/a"b/"' ), 'Path value is attribute-escaped via esc_attr' );

$site_new_src = file_get_contents( ABSPATH . 'wp-admin/network/site-new.php' );
$check( false !== strpos( $site_new_src, 'sagnis_render_new_site_address_fields( $sagnis_site_form_values )' ), 'site-new.php delegates address fields to Sagnis render callback' );
$check( false === strpos( $site_new_src, '<label for="site-path">' ) && false === strpos( $site_new_src, '<label for="site-address">' ), 'site-new.php no longer contains hardcoded Domain/Path label markup' );

printf( "Sagnis issue #278 editable site address tests passed (%d assertions).\n", $assertions );
