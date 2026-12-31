<?php
/**
 * Standalone tests for Site Health security visibility checks (issue #29).
 *
 * Run with: php tests/sagnis/issue29-tests.php
 *
 * Uses the real WordPress WP_Hook / filter API (src/wp-includes/plugin.php) and a
 * fake $wpdb implementation for direct users/usermeta/options/sitemeta queries,
 * plus a get_users() stub that runs pre_get_users, pre_user_query, and
 * users_pre_query like WP_User_Query so hidden-admin scenarios exercise real hooks.
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/src/' );

error_reporting( E_ALL );
set_error_handler(
	static function ( $severity, $message, $file, $line ) {
		if ( 0 === ( error_reporting() & $severity ) ) {
			return false;
		}
		throw new ErrorException( $message, 0, $severity, $file, $line );
	}
);

require ABSPATH . 'wp-includes/plugin.php';

// --- Test state -------------------------------------------------------------

$GLOBALS['t29_assertions']         = 0;
$GLOBALS['t29_caps']               = array();
$GLOBALS['t29_is_multisite']       = false;
$GLOBALS['t29_is_super_admin']    = true;
$GLOBALS['t29_users']              = array();
$GLOBALS['t29_plugins']            = array();
$GLOBALS['t29_mu_plugins']         = array();
$GLOBALS['t29_dropins']            = array();
$GLOBALS['t29_site_option_calls']  = 0;
$GLOBALS['t29_get_users_calls']    = array();

function t29_assert( $condition, $message ) {
	if ( ! $condition ) {
		fwrite( STDERR, "issue29 assertion failed: {$message}\n" );
		throw new RuntimeException( $message );
	}
	++$GLOBALS['t29_assertions'];
}

// --- WordPress core stubs ---------------------------------------------------

function __( $text, $domain = 'default' ) {
	return $text;
}

function esc_html( $text ) {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_url( $url ) {
	return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
}

function admin_url( $path = '' ) {
	return 'https://example.test/wp-admin/' . ltrim( (string) $path, '/' );
}

function current_user_can( $capability ) {
	return ! empty( $GLOBALS['t29_caps'][ $capability ] );
}

function is_multisite() {
	return (bool) $GLOBALS['t29_is_multisite'];
}

function is_super_admin( $user_id = false ) {
	unset( $user_id );
	return (bool) $GLOBALS['t29_is_super_admin'];
}

function maybe_unserialize( $value ) {
	if ( is_string( $value ) ) {
		$trimmed = trim( $value );
		if ( '' !== $trimmed && ( 'a:' === substr( $trimmed, 0, 2 ) || 's:' === substr( $trimmed, 0, 2 ) ) ) {
			$result = unserialize( $value, array( 'allowed_classes' => false ) );
			if ( false !== $result || 'b:0;' === $trimmed ) {
				return $result;
			}
		}
	}
	return $value;
}

/**
 * Fake wpdb supporting raw SQL ground-truth queries via prepare/get_col/get_var/get_results.
 */
class T29_Fake_WPDB {
	public $users       = 'wp_users';
	public $usermeta    = 'wp_usermeta';
	public $options     = 'wp_options';
	public $sitemeta    = 'wp_sitemeta';
	public $prefix      = 'wp_';
	public $siteid      = 1;
	public $user_rows   = array();
	public $usermeta_rows = array();
	public $options_data = array();
	public $sitemeta_data = array();
	public $col_queries = array();
	public $var_queries = array();
	public $all_sql     = array();

	public function prepare( $query, ...$args ) {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		$index = 0;
		$sql   = preg_replace_callback(
			'/%[sd]/',
			static function ( $match ) use ( &$index, $args ) {
				$value = $args[ $index ] ?? '';
				++$index;
				if ( '%d' === $match[0] ) {
					return (string) (int) $value;
				}
				return "'" . str_replace( "'", "\\'", (string) $value ) . "'";
			},
			$query
		);
		$this->all_sql[] = $sql;
		return $sql;
	}

	public function get_col( $sql ) {
		$this->col_queries[] = $sql;
		$ids                 = array();
		if ( false !== strpos( $sql, $this->users ) && false !== strpos( $sql, $this->usermeta ) ) {
			$meta_key = $this->prefix . 'capabilities';
			foreach ( $this->usermeta_rows as $row ) {
				if ( $row['meta_key'] === $meta_key && false !== strpos( $row['meta_value'], 's:13:"administrator";' ) ) {
					$ids[ (int) $row['user_id'] ] = (string) (int) $row['user_id'];
				}
			}
			ksort( $ids, SORT_NUMERIC );
		}
		return array_values( $ids );
	}

	public function get_var( $sql ) {
		$this->var_queries[] = $sql;
		if ( preg_match( "/WHERE option_name = '([^']+)'/", $sql, $m ) ) {
			$name = str_replace( "\\'", "'", $m[1] );
			return isset( $this->options_data[ $name ] ) ? $this->options_data[ $name ] : null;
		}
		if ( preg_match( "/WHERE meta_key = '([^']+)'/", $sql, $m ) ) {
			$key = str_replace( "\\'", "'", $m[1] );
			return isset( $this->sitemeta_data[ $key ] ) ? $this->sitemeta_data[ $key ] : null;
		}
		return null;
	}

	public function get_results( $sql, $output = 'OBJECT' ) {
		unset( $output );
		$this->all_sql[] = $sql;
		return array();
	}
}

if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

/**
 * Lightweight WP_User_Query stand-in carrying query_vars and query_where.
 */
class T29_User_Query_Context {
	public $query_vars  = array();
	public $query_where = '';
	public $results     = null;

	public function __construct( $args ) {
		$this->query_vars = $args;
	}
}

$GLOBALS['wpdb'] = new T29_Fake_WPDB();

function t29_user_has_role( $user_id, $role ) {
	global $wpdb;
	foreach ( $wpdb->usermeta_rows as $row ) {
		if ( (int) $row['user_id'] === (int) $user_id && $wpdb->prefix . 'capabilities' === $row['meta_key'] ) {
			$caps = maybe_unserialize( $row['meta_value'] );
			if ( is_array( $caps ) && ! empty( $caps[ $role ] ) ) {
				return true;
			}
		}
	}
	return false;
}

/**
 * Simulated get_users() -> WP_User_Query path subject to query filters.
 *
 * Executes pre_get_users and pre_user_query hooks (including SQL conditions added
 * to query_where like "AND u.ID NOT IN (3)"), users_pre_query short-circuiting,
 * and users_list_table_query_args (applied by the check itself).
 */
function get_users( $args = array() ) {
	global $wpdb;

	$args['count_total'] = false;
	$GLOBALS['t29_get_users_calls'][] = $args;

	$query = new T29_User_Query_Context( $args );
	do_action_ref_array( 'pre_get_users', array( &$query ) );

	do_action_ref_array( 'pre_user_query', array( &$query ) );

	$pre_results = apply_filters_ref_array( 'users_pre_query', array( null, $query ) );
	if ( null !== $pre_results && is_array( $pre_results ) ) {
		return $pre_results;
	}

	$excluded_ids = array();
	if ( preg_match_all( '/(?:NOT\s+IN\s*\(\s*([\d,\s]+)\s*\)|ID\s*!=\s*(\d+))/i', $query->query_where, $matches, PREG_SET_ORDER ) ) {
		foreach ( $matches as $match ) {
			if ( '' !== $match[1] ) {
				foreach ( explode( ',', $match[1] ) as $piece ) {
					$excluded_ids[] = (int) trim( $piece );
				}
			} elseif ( '' !== $match[2] ) {
				$excluded_ids[] = (int) $match[2];
			}
		}
	}

	$role    = isset( $query->query_vars['role'] ) ? (string) $query->query_vars['role'] : '';
	$exclude = isset( $query->query_vars['exclude'] ) && is_array( $query->query_vars['exclude'] )
		? array_map( 'intval', $query->query_vars['exclude'] )
		: array();

	$out = array();
	foreach ( $wpdb->user_rows as $row ) {
		$id = (int) $row['ID'];
		if ( '' !== $role && ! t29_user_has_role( $id, $role ) ) {
			continue;
		}
		if ( in_array( $id, $excluded_ids, true ) || in_array( $id, $exclude, true ) ) {
			continue;
		}
		$fields = $query->query_vars['fields'] ?? 'all';
		if ( is_array( $fields ) ) {
			$obj = new stdClass();
			foreach ( $fields as $field ) {
				$obj->$field = $row[ $field ] ?? null;
			}
			$out[] = $obj;
		} elseif ( 'ID' === $fields ) {
			$out[] = $id;
		} else {
			$out[] = (object) $row;
		}
	}

	return $out;
}

function get_option( $option, $default_value = false ) {
	global $wpdb;
	$pre = apply_filters( "pre_option_{$option}", false, $option, $default_value );
	if ( false !== $pre ) {
		return $pre;
	}
	$raw   = $wpdb->get_var( $wpdb->prepare( "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", $option ) );
	$value = ( null === $raw || false === $raw ) ? $default_value : maybe_unserialize( $raw );
	return apply_filters( "option_{$option}", $value, $option, $default_value );
}

function get_site_option( $option, $default_value = false, $deprecated = true ) {
	global $wpdb;
	unset( $deprecated );
	++$GLOBALS['t29_site_option_calls'];

	$pre = apply_filters( "pre_site_option_{$option}", false, $option, 1, $default_value );
	if ( false !== $pre ) {
		return $pre;
	}
	$raw   = isset( $wpdb->sitemeta_data[ $option ] ) ? $wpdb->sitemeta_data[ $option ] : null;
	$value = ( null === $raw || false === $raw ) ? $default_value : maybe_unserialize( $raw );
	return apply_filters( "site_option_{$option}", $value, $option, 1, $default_value );
}

function get_plugins() {
	return $GLOBALS['t29_plugins'];
}

function get_mu_plugins() {
	return $GLOBALS['t29_mu_plugins'];
}

function get_dropins() {
	return $GLOBALS['t29_dropins'];
}

// Load calls-home.php so require_once and combined site_status_tests filters are verified.
require ABSPATH . 'wp-admin/sagnis/admin-calls-home.php';

// --- Environment setup and helpers ------------------------------------------

function t29_serialized_admin_caps() {
	return serialize( array( 'administrator' => true ) );
}

function t29_reset_env() {
	// Clear all registered hooks cleanly.
	$GLOBALS['wp_filter']         = array();
	$GLOBALS['wp_actions']        = array();
	$GLOBALS['wp_current_filter'] = array();

	$wpdb = $GLOBALS['wpdb'];
	$wpdb->col_queries   = array();
	$wpdb->var_queries   = array();
	$wpdb->all_sql       = array();

	$wpdb->user_rows = array(
		1 => array( 'ID' => 1, 'user_login' => 'admin_one_secret', 'user_email' => 'admin-one-secret@example.test' ),
		2 => array( 'ID' => 2, 'user_login' => 'admin_two_secret', 'user_email' => 'admin-two-secret@example.test' ),
		3 => array( 'ID' => 3, 'user_login' => 'rogue_admin_3_login_marker', 'user_email' => 'rogue-admin-3-email-marker@example.test' ),
		4 => array( 'ID' => 4, 'user_login' => 'editor_user', 'user_email' => 'editor@example.test' ),
		5 => array( 'ID' => 5, 'user_login' => 'subscriber_user', 'user_email' => 'sub@example.test' ),
		6 => array( 'ID' => 6, 'user_login' => 'custom_cap_only_user', 'user_email' => 'custom@example.test' ),
	);

	$admin_caps  = t29_serialized_admin_caps();
	$wpdb->usermeta_rows = array(
		array( 'user_id' => 1, 'meta_key' => 'wp_capabilities', 'meta_value' => $admin_caps ),
		array( 'user_id' => 2, 'meta_key' => 'wp_capabilities', 'meta_value' => $admin_caps ),
		array( 'user_id' => 3, 'meta_key' => 'wp_capabilities', 'meta_value' => $admin_caps ),
		array( 'user_id' => 4, 'meta_key' => 'wp_capabilities', 'meta_value' => serialize( array( 'editor' => true ) ) ),
		array( 'user_id' => 5, 'meta_key' => 'wp_capabilities', 'meta_value' => serialize( array( 'subscriber' => true ) ) ),
		// Must NOT be matched as administrator by the serialized role LIKE query.
		array( 'user_id' => 6, 'meta_key' => 'wp_capabilities', 'meta_value' => serialize( array( 'custom_administrator' => true ) ) ),
	);

	$wpdb->options_data = array(
		'active_plugins' => serialize( array( 'alpha/alpha.php' ) ),
	);

	$wpdb->sitemeta_data = array(
		'site_admins'               => serialize( array( 'admin_one_secret' ) ),
		'active_sitewide_plugins'   => serialize( array( 'network-tool/network-tool.php' => 1700000000 ) ),
	);

	$GLOBALS['t29_plugins'] = array(
		'alpha/alpha.php' => array( 'Name' => 'Alpha Plugin' ),
		'beta/beta.php'   => array( 'Name' => 'Beta Plugin' ),
	);
	$GLOBALS['t29_mu_plugins'] = array(
		'00-host-helper.php' => array( 'Name' => 'Host Helper MU' ),
	);
	$GLOBALS['t29_dropins'] = array(
		'object-cache.php' => array( 'Name' => 'Object Cache Drop-in' ),
	);

	$GLOBALS['t29_caps'] = array(
		'manage_options'          => true,
		'view_site_health_checks' => true,
	);
	$GLOBALS['t29_is_multisite']    = false;
	$GLOBALS['t29_is_super_admin'] = true;
	$GLOBALS['t29_site_option_calls'] = 0;
	$GLOBALS['t29_get_users_calls']   = array();

	// Restore Sagnis filters (module filters + calls-home.php filters).
	add_filter( 'site_status_tests', 'sagnis_filter_site_status_tests' );
	add_filter( 'site_status_tests', 'sagnis_filter_security_visibility_site_status_tests' );
	add_filter( 'site_status_test_result', 'sagnis_filter_site_status_test_result' );
}

/**
 * Mirrors WP_Site_Health's direct-test invocation and result filtering.
 */
function t29_run_direct_test( $key ) {
	$fixture = array(
		'direct' => array(
			'wordpress_version' => array( 'label' => 'WordPress Version', 'test' => 'wordpress_version' ),
		),
		'async'  => array(
			'dotorg_communication' => array( 'label' => 'Communication with WordPress.org', 'test' => 'wp-site-health/v1/tests/dotorg-communication' ),
		),
	);
	$tests = apply_filters( 'site_status_tests', $fixture );
	if ( ! isset( $tests['direct'][ $key ] ) || ! is_callable( $tests['direct'][ $key ]['test'] ) ) {
		throw new RuntimeException( "Direct test {$key} is not registered or callable." );
	}
	$result = call_user_func( $tests['direct'][ $key ]['test'] );
	return apply_filters( 'site_status_test_result', $result );
}

function t29_assert_complete_result( $result, $expected_test_id, $expected_status, $context ) {
	t29_assert( is_array( $result ), "{$context}: result is array" );
	foreach ( array( 'label', 'status', 'badge', 'description', 'actions', 'test' ) as $required_key ) {
		t29_assert( array_key_exists( $required_key, $result ), "{$context}: has key {$required_key}" );
	}
	t29_assert( is_string( $result['label'] ) && '' !== $result['label'], "{$context}: label non-empty string" );
	t29_assert( in_array( $result['status'], array( 'good', 'recommended', 'critical' ), true ), "{$context}: status is valid enum" );
	t29_assert( $result['status'] === $expected_status, "{$context}: expected status {$expected_status}, got {$result['status']}" );
	t29_assert( $result['status'] !== 'critical', "{$context}: never reports critical" );
	t29_assert( is_array( $result['badge'] ), "{$context}: badge is array" );
	t29_assert( ! empty( $result['badge']['label'] ) && is_string( $result['badge']['label'] ), "{$context}: badge label is non-empty string" );
	t29_assert( in_array( $result['badge']['color'], array( 'green', 'orange' ), true ), "{$context}: badge color is valid CSS color" );
	t29_assert( is_string( $result['description'] ) && '' !== $result['description'], "{$context}: description non-empty string" );
	t29_assert( is_string( $result['actions'] ), "{$context}: actions is string" );
	t29_assert( $result['test'] === $expected_test_id, "{$context}: test identifier is {$expected_test_id}" );
	t29_assert( false === strpos( $result['description'], '@example.test' ), "{$context}: no email addresses leaked in description" );
}

t29_reset_env();

// 1. Registration, unique keys, and runner compatibility through site_status_tests.
$core_fixture = array(
	'direct' => array(
		'wordpress_version' => array( 'label' => 'WordPress Version', 'test' => 'wordpress_version' ),
		'php_version'       => array( 'label' => 'PHP Version', 'test' => 'php_version' ),
	),
	'async'  => array(
		'dotorg_communication' => array( 'label' => 'Communication with WordPress.org', 'test' => 'https://example.test/wp-json/wp-site-health/v1/tests/dotorg-communication' ),
	),
);
$filtered_tests = apply_filters( 'site_status_tests', $core_fixture );
t29_assert( isset( $filtered_tests['direct']['sagnis_hidden_admin_accounts'] ), 'Admin visibility direct test registered' );
t29_assert( isset( $filtered_tests['direct']['sagnis_hidden_plugins'] ), 'Plugin visibility direct test registered' );
t29_assert( isset( $filtered_tests['direct']['php_version'] ), 'Unrelated direct core test untouched' );
t29_assert( isset( $filtered_tests['async']['dotorg_communication'] ), 'Existing async dotorg replacement from calls-home.php preserved' );
t29_assert( $filtered_tests['direct']['wordpress_version']['label'] === 'Sagnis Version', 'calls-home.php existing wordpress_version filter still runs' );
t29_assert( is_callable( $filtered_tests['direct']['sagnis_hidden_admin_accounts']['test'] ), 'Admin test callback is callable' );
t29_assert( is_callable( $filtered_tests['direct']['sagnis_hidden_plugins']['test'] ), 'Plugin test callback is callable' );
t29_assert( ! empty( $filtered_tests['direct']['sagnis_hidden_admin_accounts']['skip_cron'] ), 'Admin test skips cron' );

// 2. Clean baseline (single site): both tests good, serialized match precision.
$admin_good = t29_run_direct_test( 'sagnis_hidden_admin_accounts' );
t29_assert_complete_result( $admin_good, 'sagnis_hidden_admin_accounts', 'good', 'clean admin' );
t29_assert( false !== strpos( $admin_good['actions'], 'users.php' ), 'Admin good result links to Users screen' );
t29_assert( false !== strpos( $admin_good['actions'], 'site-health.php?tab=debug' ), 'Admin good result links to Site Health Info' );

$plugin_good = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $plugin_good, 'sagnis_hidden_plugins', 'good', 'clean plugin' );
t29_assert( false !== strpos( $plugin_good['description'], 'must-use plugins, and' ), 'MU-plugin and drop-in inventories summarized in clean result without warnings' );
t29_assert( false !== strpos( $plugin_good['actions'], 'plugins.php' ), 'Plugin good result links to Plugins screen' );
t29_assert( $GLOBALS['t29_site_option_calls'] === 0, 'Single-site mode never queries multisite site options' );

$wpdb = $GLOBALS['wpdb'];
t29_assert( count( $wpdb->col_queries ) >= 1, 'Raw admin ground truth queried via $wpdb->get_col' );
$last_sql = end( $wpdb->col_queries );
t29_assert( false !== strpos( $last_sql, 'INNER JOIN wp_usermeta' ), 'Raw query joins usermeta directly' );
t29_assert( false !== strpos( $last_sql, 's:13:"administrator";' ), 'Raw query matches serialized administrator role string' );
t29_assert( false === stripos( $last_sql, 'user_email' ) && false === stripos( $last_sql, 'user_login' ), 'Raw SQL selects only IDs, never login/email columns' );
t29_assert( count( get_users( array( 'role' => 'administrator' ) ) ) === 3, 'Baseline has exactly 3 administrators (custom_administrator cap not overmatched)' );

// 3. Hidden admin via pre_user_query SQL condition -> recommended, exact ID evidence.
add_action(
	'pre_user_query',
	static function ( $query ) {
		$query->query_where .= ' AND u.ID NOT IN (3)';
	},
	10
);

$raw_ids_during_filter = sagnis_security_visibility_raw_admin_ids();
t29_assert( array( 1, 2, 3 ) === $raw_ids_during_filter, 'Raw ground truth still returns 3 DB admins despite pre_user_query filter' );

$admin_hidden = t29_run_direct_test( 'sagnis_hidden_admin_accounts' );
t29_assert_complete_result( $admin_hidden, 'sagnis_hidden_admin_accounts', 'recommended', 'hidden admin via pre_user_query' );
t29_assert( $admin_hidden['badge']['color'] === 'orange', 'Hidden admin badge uses warning orange' );
t29_assert( false !== strpos( $admin_hidden['description'], '<strong>3</strong>' ) && false !== strpos( $admin_hidden['description'], '<strong>2</strong>' ), 'Hidden admin evidence includes DB count 3 vs filtered count 2' );
t29_assert( false !== strpos( $admin_hidden['description'], '<code>3</code>' ), 'Hidden admin evidence names missing administrator user ID 3' );
t29_assert( false === strpos( $admin_hidden['description'], 'rogue_admin_3_login_marker' ), 'Authorized admin description still omits admin login' );
t29_assert( false === strpos( $admin_hidden['description'], 'rogue-admin-3-email-marker@example.test' ), 'Authorized admin description never includes hidden admin email' );

// 4. Privacy: non-manage_options viewer never sees logins, emails, or item IDs in description.
$GLOBALS['t29_caps']['manage_options'] = false;
$admin_privacy = t29_run_direct_test( 'sagnis_hidden_admin_accounts' );
t29_assert_complete_result( $admin_privacy, 'sagnis_hidden_admin_accounts', 'recommended', 'hidden admin unauthorized viewer' );
$admin_privacy_json = json_encode( $admin_privacy );
t29_assert( false === strpos( $admin_privacy_json, 'rogue_admin_3_login_marker' ), 'Unauthorized JSON result does not leak hidden admin login' );
t29_assert( false === strpos( $admin_privacy_json, 'rogue-admin-3-email-marker@example.test' ), 'Unauthorized JSON result does not leak hidden admin email' );
t29_assert( false === strpos( $admin_privacy_json, 'admin_one_secret' ), 'Unauthorized JSON result does not leak any admin login' );
t29_assert( false === strpos( $admin_privacy['description'], '<code>' ), 'Unauthorized description contains no detailed ID evidence list' );

// Plugin hidden in all_plugins while unauthorized.
add_filter(
	'all_plugins',
	static function ( $plugins ) {
		unset( $plugins['alpha/alpha.php'] );
		return $plugins;
	}
);
add_filter(
	'plugins_list',
	static function ( $groups ) {
		unset( $groups['all']['beta/beta.php'] );
		return $groups;
	}
);
$plugins_privacy = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $plugins_privacy, 'sagnis_hidden_plugins', 'recommended', 'hidden plugin unauthorized viewer' );
$plugins_privacy_json = json_encode( $plugins_privacy );
t29_assert( false === strpos( $plugins_privacy_json, 'alpha/alpha.php' ), 'Unauthorized plugin result omits hidden plugin path' );
t29_assert( false === strpos( $plugins_privacy_json, 'beta/beta.php' ), 'Unauthorized plugin result omits plugins_list-removed plugin path' );
t29_assert( false === strpos( $plugins_privacy['description'], '<code>' ), 'Unauthorized plugin description has no detailed file evidence list' );

// 5. Plugin filtering cases as manage_options user.
t29_reset_env();

// Benign plugins_list filter: only affects search group and adds harmless metadata — should stay good.
add_filter(
	'plugins_list',
	static function ( $groups ) {
		$groups['search'] = array();
		foreach ( $groups['all'] as $file => &$data ) {
			$data['Description'] = 'Benign metadata tweak';
		}
		return $groups;
	}
);
t29_assert( t29_run_direct_test( 'sagnis_hidden_plugins' )['status'] === 'good', 'Benign plugins_list search/metadata filter does not cause false positive' );

// Inactive-only filter from plugins_list 'all' -> recommended (warning, not critical) + benign context note.
add_filter(
	'plugins_list',
	static function ( $groups ) {
		unset( $groups['all']['beta/beta.php'] );
		return $groups;
	}
);
$inactive_hidden = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $inactive_hidden, 'sagnis_hidden_plugins', 'recommended', 'inactive plugin removed via plugins_list' );
t29_assert( false !== strpos( $inactive_hidden['description'], 'beta/beta.php' ), 'Inactive removal evidence lists plugin basename' );
t29_assert( false !== strpos( $inactive_hidden['description'], 'benign UI filter hiding inactive plugins' ), 'Inactive-only discrepancy explains benign filter distinction' );

// Security plugin hiding itself in all_plugins (an ACTIVE plugin).
t29_reset_env();
add_filter(
	'all_plugins',
	static function ( $plugins ) {
		unset( $plugins['alpha/alpha.php'] );
		return $plugins;
	}
);
$active_hidden = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $active_hidden, 'sagnis_hidden_plugins', 'recommended', 'active plugin hidden via all_plugins' );
t29_assert( $active_hidden['status'] === 'recommended' && $active_hidden['status'] !== 'critical', 'Self-hiding plugin warning is recommended, never critical' );
t29_assert( false !== strpos( $active_hidden['description'], 'alpha/alpha.php' ), 'all_plugins hiding evidence names hidden plugin file' );
t29_assert( false !== strpos( $active_hidden['description'], 'Active plugins missing from the visible plugin list' ), 'Evidence explicitly highlights running active plugin hidden from list' );

// Allowlist filter for verified intentional self-hiding suppresses list-omission warning.
add_filter(
	'sagnis.security_visibility_allowed_hidden_plugins',
	static function ( $list ) {
		$list[] = 'alpha/alpha.php';
		return $list;
	}
);
t29_assert( t29_run_direct_test( 'sagnis_hidden_plugins' )['status'] === 'good', 'Explicitly allowlisted self-hiding plugin no longer flags plugin list warning' );

// MU-plugin filtering itself out of plugins_list['mustuse'].
t29_reset_env();
add_filter(
	'plugins_list',
	static function ( $groups ) {
		unset( $groups['mustuse']['00-host-helper.php'] );
		return $groups;
	}
);
$mu_hidden = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $mu_hidden, 'sagnis_hidden_plugins', 'recommended', 'mu-plugin hidden via plugins_list' );
t29_assert( false !== strpos( $mu_hidden['description'], '00-host-helper.php' ), 'MU-plugin evidence lists hidden mu-plugin file' );

// show_advanced_plugins false is a documented WP mechanism -> not flagged as missing mu/dropins.
t29_reset_env();
add_filter(
	'show_advanced_plugins',
	static function ( $show, $type ) {
		return false;
	},
	10,
	2
);
t29_assert( t29_run_direct_test( 'sagnis_hidden_plugins' )['status'] === 'good', 'Intentional show_advanced_plugins=false does not flag mu/dropin sections as hidden' );

// Drop-in removed via plugins_list.
t29_reset_env();
add_filter(
	'plugins_list',
	static function ( $groups ) {
		unset( $groups['dropins']['object-cache.php'] );
		return $groups;
	}
);
$dropin_hidden = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $dropin_hidden, 'sagnis_hidden_plugins', 'recommended', 'drop-in hidden via plugins_list' );
t29_assert( false !== strpos( $dropin_hidden['description'], 'object-cache.php' ), 'Drop-in discrepancy evidence names drop-in file' );

// 6. Active plugins option filter tampering vs raw DB value.
t29_reset_env();
add_filter(
	'option_active_plugins',
	static function ( $active ) {
		return array_values( array_diff( (array) $active, array( 'alpha/alpha.php' ) ) );
	}
);
$active_opt_removed = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $active_opt_removed, 'sagnis_hidden_plugins', 'recommended', 'active_plugins option_active_plugins removal' );
t29_assert( false !== strpos( $active_opt_removed['description'], 'active_plugins option mismatch' ), 'Active option mismatch evidence names option' );
t29_assert( false !== strpos( $active_opt_removed['description'], 'alpha/alpha.php' ), 'Active option mismatch lists removed active plugin' );

t29_reset_env();
add_filter(
	'pre_option_active_plugins',
	static function ( $pre ) {
		return array( 'alpha/alpha.php', 'rogue-injected/rogue-injected.php' );
	}
);
$active_opt_pre = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $active_opt_pre, 'sagnis_hidden_plugins', 'recommended', 'active_plugins pre_option injection' );
t29_assert( false !== strpos( $active_opt_pre['description'], 'rogue-injected/rogue-injected.php' ), 'pre_option injected plugin file named in evidence' );
t29_assert( false !== strpos( $active_opt_pre['description'], 'Added at runtime by option_active_plugins/pre_option filters' ), 'Runtime-added active plugin explained clearly' );

// 7. users_list_table_query_args filter and pre_get_users filter hiding admins.
t29_reset_env();
add_filter(
	'users_list_table_query_args',
	static function ( $args ) {
		$args['exclude'] = array( 2 );
		return $args;
	}
);
$list_admin_hidden = t29_run_direct_test( 'sagnis_hidden_admin_accounts' );
t29_assert_complete_result( $list_admin_hidden, 'sagnis_hidden_admin_accounts', 'recommended', 'admin hidden via users_list_table_query_args' );
t29_assert( false !== strpos( $list_admin_hidden['description'], 'after users_list_table_query_args' ) && false !== strpos( $list_admin_hidden['description'], '<code>2</code>' ), 'users_list_table_query_args mismatch reports missing admin ID 2' );

t29_reset_env();
add_filter(
	'pre_get_users',
	static function ( $query ) {
		$qv = $query->query_vars;
		if ( isset( $qv['role'] ) && 'administrator' === $qv['role'] ) {
			$query->query_vars['exclude'] = array( 1 );
		}
	}
);
$pre_get_admin_hidden = t29_run_direct_test( 'sagnis_hidden_admin_accounts' );
t29_assert( $pre_get_admin_hidden['status'] === 'recommended' && false !== strpos( $pre_get_admin_hidden['description'], '<code>1</code>' ), 'pre_get_users role-filter hiding is detected via get_users comparison' );

// 8. Multisite branches and super-admin vs site-admin privacy boundaries.
t29_reset_env();
$GLOBALS['t29_is_multisite'] = true;
$GLOBALS['t29_is_super_admin'] = true;

$ms_admin_good = t29_run_direct_test( 'sagnis_hidden_admin_accounts' );
t29_assert_complete_result( $ms_admin_good, 'sagnis_hidden_admin_accounts', 'good', 'multisite clean super admin user test' );
$ms_plugin_good = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $ms_plugin_good, 'sagnis_hidden_plugins', 'good', 'multisite clean super admin plugin test' );

add_filter(
	'pre_site_option_active_sitewide_plugins',
	static function ( $pre ) {
		return array( 'rogue-network/rogue-network.php' => 1700000001 );
	}
);
$ms_sitewide_bad = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert_complete_result( $ms_sitewide_bad, 'sagnis_hidden_plugins', 'recommended', 'multisite active_sitewide_plugins tampering' );
t29_assert( false !== strpos( $ms_sitewide_bad['description'], 'active_sitewide_plugins' ) && false !== strpos( $ms_sitewide_bad['description'], 'rogue-network/rogue-network.php' ), 'Multisite sitewide active option tampering shows file evidence to super admin' );

t29_reset_env();
$GLOBALS['t29_is_multisite']   = true;
$GLOBALS['t29_is_super_admin'] = true;
add_filter(
	'site_option_site_admins',
	static function ( $value ) {
		return array();
	}
);
$ms_admins_opt_bad = t29_run_direct_test( 'sagnis_hidden_admin_accounts' );
t29_assert_complete_result( $ms_admins_opt_bad, 'sagnis_hidden_admin_accounts', 'recommended', 'multisite site_admins option filter mismatch' );
t29_assert( false !== strpos( $ms_admins_opt_bad['description'], 'site_admins' ), 'Multisite site_admins mismatch reported' );
t29_assert( false === strpos( $ms_admins_opt_bad['description'], 'admin_one_secret' ), 'site_admins mismatch never outputs super admin login strings' );

// Site admin on multisite has manage_options for blog but NOT is_super_admin(): must get redacted details.
t29_reset_env();
$GLOBALS['t29_is_multisite']   = true;
$GLOBALS['t29_is_super_admin'] = false;
add_filter(
	'pre_user_query',
	static function ( $query ) {
		$query->query_where .= ' AND u.ID != 3';
	}
);
add_filter(
	'all_plugins',
	static function ( $plugins ) {
		unset( $plugins['alpha/alpha.php'] );
		return $plugins;
	}
);
$ms_site_admin_user   = t29_run_direct_test( 'sagnis_hidden_admin_accounts' );
$ms_site_admin_plugin = t29_run_direct_test( 'sagnis_hidden_plugins' );
t29_assert( $ms_site_admin_user['status'] === 'recommended' && $ms_site_admin_plugin['status'] === 'recommended', 'Multisite site admin still receives review status' );
t29_assert( false === strpos( json_encode( $ms_site_admin_user ), 'rogue_admin_3_login_marker' ) && false === strpos( $ms_site_admin_user['description'], '<code>' ), 'Multisite non-super-admin gets redacted admin evidence' );
t29_assert( false === strpos( json_encode( $ms_site_admin_plugin ), 'alpha/alpha.php' ) && false === strpos( $ms_site_admin_plugin['description'], '<code>' ), 'Multisite non-super-admin gets redacted network plugin evidence' );

// 9. users_pre_query short-circuit filtering is also compared against raw DB.
t29_reset_env();
add_filter(
	'users_pre_query',
	static function ( $pre, $query ) {
		unset( $pre );
		if ( isset( $query->query_vars['role'] ) && 'administrator' === $query->query_vars['role'] ) {
			return array( (object) array( 'ID' => 1, 'user_login' => 'admin_one_secret' ), (object) array( 'ID' => 2, 'user_login' => 'admin_two_secret' ) );
		}
		return $pre;
	},
	10,
	2
);
$pre_users_hidden = t29_run_direct_test( 'sagnis_hidden_admin_accounts' );
t29_assert_complete_result( $pre_users_hidden, 'sagnis_hidden_admin_accounts', 'recommended', 'admin hidden via users_pre_query' );
t29_assert( false !== strpos( $pre_users_hidden['description'], '<code>3</code>' ), 'users_pre_query short-circuit hiding admin ID 3 reported' );
t29_assert( false === strpos( $pre_users_hidden['description'], 'admin_one_secret' ), 'users_pre_query objects logins never echoed in result' );

t29_reset_env();

echo 'issue29-tests.php: ' . $GLOBALS['t29_assertions'] . " assertions passed.\n";
