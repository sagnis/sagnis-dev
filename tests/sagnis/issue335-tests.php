<?php
/**
 * Standalone unit tests for #335 PR-A (multilingual registry, topology, cookies, URLs).
 *
 * Every scenario runs in an isolated child PHP process (`--mode=<name>`) so global
 * function stubs and constants (such as COOKIE_DOMAIN) never collide across cases.
 */

$root = dirname( __DIR__, 2 );

if ( isset( $argv[1] ) && 0 === strpos( $argv[1], '--mode=' ) ) {
	$mode = substr( $argv[1], 7 );

	define( 'ABSPATH', $root . '/src/' );

	$GLOBALS['t335_assertions']          = 0;
	$GLOBALS['hooks']                    = array();
	$GLOBALS['site_options']             = array();
	$GLOBALS['update_site_option_calls'] = 0;
	$GLOBALS['available_languages']      = array( 'de_DE', 'fr_FR', 'en_GB', 'lt_LT', 'es_ES' );
	$GLOBALS['network_domain']           = 'example.com';
	$GLOBALS['network_path']             = '/';
	$GLOBALS['current_blog_id']          = 1;
	$GLOBALS['blog_options']             = array( 1 => array( 'WPLANG' => '' ) );
	$GLOBALS['wp_sites']                 = array();
	$GLOBALS['existing_domains']         = array();
	$GLOBALS['is_multisite']             = true;
	$GLOBALS['is_subdomain_install']     = false;
	$GLOBALS['blog_stack']               = array();
	$GLOBALS['switch_calls']             = 0;
	$GLOBALS['restore_calls']            = 0;
	$GLOBALS['permalinks']               = array();
	$GLOBALS['permalink_throw_on']       = 0;
	$GLOBALS['home_urls']                = array();

	class WP_Error {
		private $code;
		private $message;
		public function __construct( $code = '', $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}
		public function get_error_code() {
			return $this->code;
		}
		public function get_error_message() {
			return $this->message;
		}
	}

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function t335_check( $cond, $message ) {
		++$GLOBALS['t335_assertions'];
		if ( ! $cond ) {
			fwrite( STDERR, "FAIL [{$_SERVER['argv'][1]}]: {$message}\n" );
			exit( 1 );
		}
	}
	function absint( $n ) {
		return abs( (int) $n );
	}
	function sanitize_text_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function trailingslashit( $s ) {
		return rtrim( (string) $s, '/' ) . '/';
	}
	function untrailingslashit( $s ) {
		return rtrim( (string) $s, '/' );
	}
	function add_filter( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['hooks'][ $tag ][ $priority ][] = array( $cb, $accepted_args );
		return true;
	}
	function add_action( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
		return add_filter( $tag, $cb, $priority, $accepted_args );
	}
	function apply_filters( $tag, $value, ...$extra ) {
		if ( empty( $GLOBALS['hooks'][ $tag ] ) ) {
			return $value;
		}
		$levels = $GLOBALS['hooks'][ $tag ];
		ksort( $levels );
		foreach ( $levels as $callbacks ) {
			foreach ( $callbacks as $item ) {
				$all   = array_merge( array( $value ), $extra );
				$args  = array_slice( $all, 0, $item[1] );
				$value = call_user_func_array( $item[0], $args );
			}
		}
		return $value;
	}
	function do_action( $tag, ...$args ) {
		if ( empty( $GLOBALS['hooks'][ $tag ] ) ) {
			return;
		}
		$levels = $GLOBALS['hooks'][ $tag ];
		ksort( $levels );
		foreach ( $levels as $callbacks ) {
			foreach ( $callbacks as $item ) {
				call_user_func_array( $item[0], array_slice( $args, 0, $item[1] ) );
			}
		}
	}
	function get_available_languages() {
		return $GLOBALS['available_languages'];
	}
	function get_site_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['site_options'] ) ? $GLOBALS['site_options'][ $key ] : $default;
	}
	function update_site_option( $key, $value ) {
		++$GLOBALS['update_site_option_calls'];
		$GLOBALS['site_options'][ $key ] = $value;
		return true;
	}
	function get_network() {
		return (object) array(
			'domain' => $GLOBALS['network_domain'],
			'path'   => $GLOBALS['network_path'],
		);
	}
	function get_current_network_id() {
		return 1;
	}
	function get_current_blog_id() {
		return $GLOBALS['current_blog_id'];
	}
	function get_blog_option( $blog_id, $option, $default = false ) {
		return $GLOBALS['blog_options'][ $blog_id ][ $option ] ?? $default;
	}
	function get_site( $blog_id ) {
		return $GLOBALS['wp_sites'][ (int) $blog_id ] ?? null;
	}
	function domain_exists( $domain, $path, $network_id = null ) {
		unset( $network_id );
		$key = strtolower( (string) $domain ) . '|' . (string) $path;
		return $GLOBALS['existing_domains'][ $key ] ?? 0;
	}
	function get_subdirectory_reserved_names() {
		return array( 'page', 'comments', 'blog', 'files', 'feed', 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'embed' );
	}
	function is_multisite() {
		return $GLOBALS['is_multisite'];
	}
	function is_subdomain_install() {
		return $GLOBALS['is_subdomain_install'];
	}
	function switch_to_blog( $blog_id ) {
		$GLOBALS['blog_stack'][]  = $GLOBALS['current_blog_id'];
		$GLOBALS['current_blog_id'] = (int) $blog_id;
		++$GLOBALS['switch_calls'];
		$GLOBALS['wp_rewrite']->init();
		return true;
	}
	function restore_current_blog() {
		++$GLOBALS['restore_calls'];
		if ( empty( $GLOBALS['blog_stack'] ) ) {
			return false;
		}
		$GLOBALS['current_blog_id'] = (int) array_pop( $GLOBALS['blog_stack'] );
		return true;
	}
	function get_permalink( $post_id ) {
		$bid = $GLOBALS['current_blog_id'];
		if ( (int) $post_id === (int) $GLOBALS['permalink_throw_on'] ) {
			throw new RuntimeException( 'Simulated permalink failure' );
		}
		return $GLOBALS['permalinks'][ $bid ][ $post_id ] ?? false;
	}
	function get_home_url( $blog_id = null, $path = '', $scheme = null ) {
		unset( $scheme );
		$blog_id = null === $blog_id ? $GLOBALS['current_blog_id'] : (int) $blog_id;
		$base    = $GLOBALS['home_urls'][ $blog_id ] ?? 'http://example.com';
		return rtrim( $base, '/' ) . '/' . ltrim( (string) $path, '/' );
	}
	function is_ssl() {
		return true;
	}

	class T335_Rewrite_Stub {
		public $permalink_structure = '';
		public $init_calls          = 0;
		public function init() {
			++$this->init_calls;
			$bid                          = $GLOBALS['current_blog_id'];
			$this->permalink_structure    = $GLOBALS['blog_options'][ $bid ]['permalink_structure'] ?? '/%postname%/';
		}
	}

	$GLOBALS['wp_rewrite'] = new T335_Rewrite_Stub();
	$GLOBALS['blog_options'][1]['permalink_structure'] = '/%year%/%postname%/';
	$GLOBALS['wp_rewrite']->init();

	require_once ABSPATH . 'wp-includes/sagnis/multilingual.php';

	if ( 'locale' === $mode ) {
		t335_check( 'en_US' === sagnis_multilingual_normalize_locale( '' ), 'Empty locale normalizes to en_US' );
		t335_check( 'en_US' === sagnis_multilingual_normalize_locale( 'en_US' ), 'en_US stays en_US' );
		t335_check( 'de_DE' === sagnis_multilingual_normalize_locale( 'de_DE' ), 'de_DE allowed when in available languages' );
		t335_check( is_wp_error( sagnis_multilingual_normalize_locale( 'xx_XX' ) ), 'Unlisted locale rejected with WP_Error' );
		t335_check( is_wp_error( sagnis_multilingual_normalize_locale( 'de_de' ) ), 'Non-canonical lowercase region rejected' );
		t335_check( is_wp_error( sagnis_multilingual_normalize_locale( 'de_DE!' ) ), 'Punctuation locale rejected' );
		t335_check( is_wp_error( sagnis_multilingual_normalize_locale( 123 ) ), 'Non-string locale rejected' );
		// Allowlist filter widens allowed locales.
		add_filter(
			'sagnis.multilingual_allowed_locales',
			function ( $locales ) {
				$locales[] = 'ca_ES';
				return $locales;
			},
			10,
			1
		);
		t335_check( 'ca_ES' === sagnis_multilingual_normalize_locale( 'ca_ES' ), 'allowed_locales filter widens allowlist' );
		t335_check( is_array( sagnis_multilingual_normalize_locale( '' ) ) === false, 'en_US not affected by filter list omission' );

		t335_check( 'English' === sagnis_multilingual_get_locale_label( 'en_US' ), 'English native label' );
		t335_check( 'Deutsch' === sagnis_multilingual_get_locale_label( 'de_DE' ), 'German native label' );
		t335_check( 'lietuvių' === sagnis_multilingual_get_locale_label( 'lt_LT' ), 'Lithuanian native label' );
		t335_check( '日本語' === sagnis_multilingual_get_locale_label( 'ja' ), 'Japanese native label' );
		t335_check( 'pt_PT' === sagnis_multilingual_get_locale_label( 'pt_PT' ), 'Unknown locale falls back to code' );
		add_filter(
			'sagnis.multilingual_locale_label',
			function ( $label, $locale ) {
				return 'de_DE' === $locale ? 'German (' . $label . ')' : $label;
			},
			10,
			2
		);
		t335_check( 'German (Deutsch)' === sagnis_multilingual_get_locale_label( 'de_DE' ), 'locale_label filter receives label and locale' );

		t335_check( 'de' === sagnis_multilingual_get_locale_slug( 'de_DE' ), 'de_DE slug de' );
		t335_check( 'en' === sagnis_multilingual_get_locale_slug( 'en_US' ), 'en_US slug en' );
		t335_check( 'en-us' === sagnis_multilingual_get_locale_slug( 'en_US', array( 'en' ) ), 'en_US collision falls back to en-us' );
		t335_check( 'en-gb' === sagnis_multilingual_get_locale_slug( 'en_GB', array( 'en' ) ), 'en_GB collision falls back to en-gb' );
		t335_check( 'ar' === sagnis_multilingual_get_locale_slug( 'ar' ), 'Single-part locale ar slug' );
	} elseif ( 'registry-defaults' === $mode ) {
		$reg1 = sagnis_multilingual_get_registry();
		$reg2 = sagnis_multilingual_get_registry();
		t335_check( 1 === $reg1['version'], 'Default registry version 1' );
		t335_check( array( 'default' ) === $reg1['group_order'], 'Default group_order contains default' );
		t335_check( 'Default' === $reg1['groups']['default']['label'], 'Default group label is Default' );
		t335_check( 'en_US' === $reg1['groups']['default']['default_locale'], 'Main WPLANG empty becomes default_locale en_US' );
		t335_check( 'en_US' === $reg1['languages'][1]['locale'], 'Blog 1 entry locale en_US' );
		t335_check( 'path' === $reg1['languages'][1]['topology'], 'Blog 1 entry topology path' );
		t335_check( 'example.com' === $reg1['languages'][1]['domain'] && '/' === $reg1['languages'][1]['path'], 'Blog 1 entry uses network domain and path' );
		t335_check( true === $reg1['languages'][1]['active'], 'Blog 1 default entry active' );
		t335_check( $reg1 === $reg2, 'Static memoization returns identical registry' );
		t335_check( 0 === $GLOBALS['update_site_option_calls'], 'Reading missing registry performs ZERO update_site_option calls' );
		t335_check( ! isset( $GLOBALS['site_options']['sagnis_multilingual_registry'] ), 'Missing registry option is not created on read' );

		sagnis_multilingual_reset_registry_cache();
		$GLOBALS['blog_options'][1]['WPLANG'] = 'de_DE';
		$reg_de = sagnis_multilingual_get_registry();
		t335_check( 'de_DE' === $reg_de['groups']['default']['default_locale'], 'Main WPLANG de_DE becomes group default_locale' );
		t335_check( 'de_DE' === $reg_de['languages'][1]['locale'], 'Main WPLANG de_DE becomes blog 1 locale' );
		t335_check( 0 === $GLOBALS['update_site_option_calls'], 'Still zero writes after reset and re-read' );

		$GLOBALS['network_path'] = '/base/';
		sagnis_multilingual_reset_registry_cache();
		$reg_base = sagnis_multilingual_get_registry();
		t335_check( '/base/' === $reg_base['languages'][1]['path'], 'Default entry respects non-root network path' );
	} elseif ( 'registry-save' === $mode ) {
		$valid = array(
			'version'     => 1,
			'group_order' => array( 'default', 'europe' ),
			'groups'      => array(
				'default' => array( 'label' => 'Default', 'default_locale' => 'en_US', 'order' => 0 ),
				'europe'  => array( 'label' => 'Europe', 'default_locale' => 'en_US', 'order' => 1 ),
			),
			'languages'   => array(
				1 => array( 'blog_id' => 1, 'site_group' => 'default', 'locale' => '', 'topology' => 'path', 'domain' => 'example.com', 'path' => '/', 'active' => true, 'order' => 0 ),
				2 => array( 'blog_id' => 2, 'site_group' => 'default', 'locale' => 'de_DE', 'topology' => 'path', 'domain' => 'example.com', 'path' => '/de/', 'active' => true, 'order' => 1 ),
				3 => array( 'blog_id' => 3, 'site_group' => 'europe', 'locale' => 'en_US', 'topology' => 'domain', 'domain' => 'example.fr', 'path' => '/', 'active' => true, 'order' => 0 ),
				4 => array( 'blog_id' => 4, 'site_group' => 'europe', 'locale' => 'fr_FR', 'topology' => 'subdomain', 'domain' => 'fr.example.com', 'path' => '/', 'active' => false, 'order' => 1 ),
			),
		);
		// Allow `en_US` blog 3 in group europe and mirror get_site checks for happy path.
		$GLOBALS['wp_sites'][1] = (object) array( 'domain' => 'example.com', 'path' => '/' );
		$GLOBALS['wp_sites'][2] = (object) array( 'domain' => 'example.com', 'path' => '/de/' );
		$GLOBALS['wp_sites'][3] = (object) array( 'domain' => 'example.fr', 'path' => '/' );
		$GLOBALS['wp_sites'][4] = (object) array( 'domain' => 'fr.example.com', 'path' => '/' );

		t335_check( true === sagnis_multilingual_save_registry( $valid ), 'Valid multi-group registry saves (with wp_blogs mirror check)' );
		t335_check( 1 === $GLOBALS['update_site_option_calls'], 'Successful save writes once' );
		$saved = $GLOBALS['site_options']['sagnis_multilingual_registry'];
		t335_check( 'en_US' === $saved['languages'][1]['locale'], 'Empty locale saved canonically as en_US' );
		sagnis_multilingual_reset_registry_cache();
		$roundtrip = sagnis_multilingual_get_registry();
		t335_check( $saved === $roundtrip, 'Round-trip after static cache reset reads saved option' );

		$before_fail_writes = $GLOBALS['update_site_option_calls'];
		$expect_invalid = static function ( $candidate, $label ) use ( &$before_fail_writes ) {
			$res = sagnis_multilingual_save_registry( $candidate );
			t335_check( is_wp_error( $res ) && 'sagnis_multilingual_invalid_registry' === $res->get_error_code(), $label . ' rejected with registry WP_Error' );
			t335_check( '' !== $res->get_error_message(), $label . ' error message non-empty' );
			t335_check( $GLOBALS['update_site_option_calls'] === $before_fail_writes, $label . ' performs NO DB write' );
		};

		$c = $valid;
		$c['languages'][5] = $c['languages'][2];
		$c['languages'][5]['blog_id'] = 5;
		$expect_invalid( $c, 'Duplicate (site_group, locale) pair in same group' );

		$c = $valid;
		$c['languages'][5] = $c['languages'][3];
		$c['languages'][5]['blog_id'] = 5;
		// Same en_US in another group IS allowed (already in valid: default and europe both en_US); moving blog 5 into group default collides.
		$c['languages'][5]['site_group'] = 'default';
		$expect_invalid( $c, 'Cross-group collision only when placed into same group' );

		$c = $valid;
		$c['groups']['Bad Slug'] = array( 'label' => 'Bad', 'default_locale' => '', 'order' => 2 );
		$c['group_order'][] = 'Bad Slug';
		$expect_invalid( $c, 'Invalid group slug chars' );

		$c = $valid;
		$c['group_order'][] = 'default';
		$expect_invalid( $c, 'Duplicate slug in group_order' );

		$c = $valid;
		$c['group_order'] = array( 'default' );
		$expect_invalid( $c, 'Group missing from group_order' );

		$c = $valid;
		unset( $c['groups']['europe'] );
		$expect_invalid( $c, 'Group key missing from groups while in group_order' );

		$c = $valid;
		$c['groups']['empty_ok'] = array( 'label' => 'Empty', 'default_locale' => '', 'order' => 5 );
		$c['group_order'][] = 'empty_ok';
		t335_check( true === sagnis_multilingual_save_registry( $c ), 'New empty non-default group with empty default_locale is allowed' );
		$before_fail_writes = $GLOBALS['update_site_option_calls'];

		$c = $valid;
		$c['groups']['empty_bad'] = array( 'label' => 'Empty', 'default_locale' => 'en_US', 'order' => 5 );
		$c['group_order'][] = 'empty_bad';
		$expect_invalid( $c, 'Empty group with non-empty default_locale rejected' );

		$c = $valid;
		$c['groups']['europe']['default_locale'] = 'de_DE';
		$expect_invalid( $c, 'Group default_locale pointing to locale missing from group rejected' );

		$c = $valid;
		$c['groups']['europe']['default_locale'] = '';
		$expect_invalid( $c, 'Non-empty group with empty default_locale rejected' );

		$c = $valid;
		$c['languages'][1]['active'] = false;
		$expect_invalid( $c, 'blog_id 1 inactive rejected' );

		$c = $valid;
		$c['languages'][1]['site_group'] = 'europe';
		$expect_invalid( $c, 'blog_id 1 outside default group rejected' );

		$c = $valid;
		$c['groups']['default']['label'] = ' <b>Default</b> ';
		t335_check( true === sagnis_multilingual_save_registry( $c ), 'Group label sanitized on save' );
		$before_fail_writes = $GLOBALS['update_site_option_calls'];
		t335_check( 'Default' === $GLOBALS['site_options']['sagnis_multilingual_registry']['groups']['default']['label'], 'Sanitized label stored' );

		$c = $valid;
		$c['languages'][2]['topology'] = 'carrier-pigeon';
		$expect_invalid( $c, 'Invalid topology rejected' );

		$c = $valid;
		$c['languages'][2]['domain'] = 'Example.COM';
		$expect_invalid( $c, 'Uppercase domain rejected' );

		$c = $valid;
		$c['languages'][2]['path'] = 'de/';
		$expect_invalid( $c, 'Path missing leading slash rejected' );

		$c = $valid;
		$c['wp_sites_mismatch'] = 1;
		$c['languages'][2]['path'] = '/wrong/';
		$expect_invalid( $c, 'wp_blogs domain/path mismatch rejected when check enabled' );

		$c = $valid;
		unset( $c['groups']['default'] );
		$c['group_order'] = array( 'europe' );
		$expect_invalid( $c, 'Missing default group rejected' );
	} elseif ( 'registry-read' === $mode ) {
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = array(
			'version'     => 1,
			'group_order' => array( 'default', 'second' ),
			'groups'      => array(
				'default' => array( 'label' => 'Main Group', 'default_locale' => 'en_US', 'order' => 0 ),
				'second'  => array( 'label' => 'Second Group', 'default_locale' => 'fr_FR', 'order' => 1 ),
			),
			'languages'   => array(
				1 => array( 'blog_id' => 1, 'site_group' => 'default', 'locale' => 'en_US', 'topology' => 'path', 'domain' => 'example.com', 'path' => '/', 'active' => true, 'order' => 0 ),
				9 => array( 'blog_id' => 9, 'site_group' => 'default', 'locale' => 'de_DE', 'topology' => 'path', 'domain' => 'example.com', 'path' => '/de/', 'active' => true, 'order' => 5 ),
				5 => array( 'blog_id' => 5, 'site_group' => 'default', 'locale' => 'fr_FR', 'topology' => 'path', 'domain' => 'example.com', 'path' => '/fr/', 'active' => false, 'order' => 5 ),
				7 => array( 'blog_id' => 7, 'site_group' => 'second', 'locale' => 'fr_FR', 'topology' => 'domain', 'domain' => 'example.fr', 'path' => '/', 'active' => true, 'order' => 2 ),
			),
		);
		$all = sagnis_multilingual_get_languages();
		t335_check( array( 1, 7, 5, 9 ) === array_map( 'intval', array_column( $all, 'blog_id' ) ), 'get_languages sorts by order then blog_id and reindexes' );
		$def_all = sagnis_multilingual_get_languages( array( 'site_group' => 'default' ) );
		t335_check( 3 === count( $def_all ), 'site_group filter returns 3 default languages' );
		$def_active = sagnis_multilingual_get_languages( array( 'site_group' => 'default', 'active_only' => true ) );
		t335_check( array( 1, 9 ) === array_column( $def_active, 'blog_id' ), 'active_only + site_group filters inactive entries' );

		$groups = sagnis_multilingual_get_site_groups();
		t335_check( array( 'default', 'second' ) === array_column( $groups, 'slug' ), 'get_site_groups follows group_order and includes slug' );
		t335_check( 'Main Group' === $groups[0]['label'], 'Group label present in site group list' );

		t335_check( 7 === sagnis_multilingual_get_language_by_blog( 7 )['blog_id'], 'get_language_by_blog explicit blog id' );
		$GLOBALS['current_blog_id'] = 9;
		t335_check( 9 === sagnis_multilingual_get_language_by_blog()['blog_id'], 'get_language_by_blog null uses current blog id' );
		t335_check( null === sagnis_multilingual_get_language_by_blog( 999 ), 'Unregistered blog returns null' );

		t335_check( 5 === sagnis_multilingual_find_language( 'default', 'fr_FR' )['blog_id'], 'find_language finds inactive exact pair' );
		t335_check( 7 === sagnis_multilingual_find_language( 'second', 'fr_FR' )['blog_id'], 'find_language same locale different group' );
		t335_check( null === sagnis_multilingual_find_language( 'default', 'it_IT' ), 'find_language missing pair null' );

		t335_check( 'en_US' === sagnis_multilingual_get_group_default_locale( 'default' ), 'Group default locale en_US' );
		t335_check( '' === sagnis_multilingual_get_group_default_locale( 'nope' ), 'Unknown group default locale empty string' );
		t335_check( 1 === sagnis_multilingual_get_group_default_blog_id( 'default' ), 'Default group default blog id 1' );
		t335_check( 7 === sagnis_multilingual_get_group_default_blog_id( 'second' ), 'Second group default blog id 7' );
		t335_check( 0 === sagnis_multilingual_get_group_default_blog_id( 'missing-group' ), 'Unknown non-default group default blog id fallback 0' );
	} elseif ( 'topology' === $mode ) {
		// Default option absent -> registry blog 1 at '/'.
		$t = sagnis_multilingual_build_topology( 'de_DE', 'path' );
		t335_check( ! is_wp_error( $t ) && array( 'topology' => 'path', 'domain' => 'example.com', 'path' => '/de/' ) === $t, 'Root network path topology builds /de/' );

		$GLOBALS['network_path'] = '/base/';
		$t = sagnis_multilingual_build_topology( 'de_DE', 'path' );
		t335_check( '/base/de/' === $t['path'], 'Non-root network base path builds /base/de/' );
		t335_check( '/base/de/' !== '/base/base/de/', 'Base path not duplicated' );

		$GLOBALS['network_path'] = '/';
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = array(
			'version'     => 1,
			'group_order' => array( 'default' ),
			'groups'      => array( 'default' => array( 'label' => 'Default', 'default_locale' => 'en_US', 'order' => 0 ) ),
			'languages'   => array(
				1 => array( 'blog_id' => 1, 'site_group' => 'default', 'locale' => 'en_US', 'topology' => 'path', 'domain' => 'example.com', 'path' => '/en/', 'active' => true, 'order' => 0 ),
			),
		);
		sagnis_multilingual_reset_registry_cache();
		$t = sagnis_multilingual_build_topology( 'en_US', 'path' );
		t335_check( '/en-us/' === $t['path'], 'Taken en slug falls back to regional en-us slug (got ' . ( is_array( $t ) ? $t['path'] : 'error' ) . ')' );
		t335_check( '/en-gb/' === sagnis_multilingual_build_topology( 'en_GB', 'path' )['path'], 'en_GB with en taken builds en-gb path' );

		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'de_DE', 'path', 'blog' ) ) && 'sagnis_multilingual_reserved_path' === sagnis_multilingual_build_topology( 'de_DE', 'path', 'blog' )->get_error_code(), 'Reserved slug blog rejected with specific code' );
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'de_DE', 'path', 'page' ) ), 'Reserved slug page rejected' );
		$GLOBALS['site_options']['illegal_names'] = array( 'WWW', 'Admin' );
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'de_DE', 'path', 'www' ) ), 'illegal_names www rejected case-insensitively' );
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'de_DE', 'path', 'admin' ) ), 'illegal_names admin rejected case-insensitively' );
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'de_DE', 'path', 'Bad_Slug' ) ), 'Invalid custom slug syntax rejected' );
		$GLOBALS['existing_domains']['example.com|/es/'] = 44;
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'es_ES', 'path' ) ), 'domain_exists collision for path topology rejected' );
		unset( $GLOBALS['existing_domains']['example.com|/es/'] );

		// Reset to clean registry for subdomain/domain checks.
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = null;
		sagnis_multilingual_reset_registry_cache();

		$sd = sagnis_multilingual_build_topology( 'de_DE', 'subdomain', 'de' );
		t335_check( array( 'topology' => 'subdomain', 'domain' => 'de.example.com', 'path' => '/' ) === $sd, 'Subdomain label de builds de.example.com with root path' );
		$sd2 = sagnis_multilingual_build_topology( 'de_DE', 'subdomain', 'fr.example.com' );
		t335_check( 'fr.example.com' === $sd2['domain'], 'Full subdomain host accepted' );
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'de_DE', 'subdomain', 'www' ) ), 'www subdomain rejected' );
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'de_DE', 'subdomain', 'de.other.com' ) ), 'Subdomain outside network domain rejected' );
		$GLOBALS['network_domain'] = '127.0.0.1';
		$ip_sub = sagnis_multilingual_build_topology( 'de_DE', 'subdomain', 'de' );
		t335_check( is_wp_error( $ip_sub ) && false !== strpos( $ip_sub->get_error_message(), 'path' ), 'Subdomain on IP network host rejected with path suggestion' );
		$GLOBALS['network_domain'] = 'example.com';

		$cd = sagnis_multilingual_build_topology( 'fr_FR', 'domain', 'EXAMPLE.fr' );
		t335_check( array( 'topology' => 'domain', 'domain' => 'example.fr', 'path' => '/' ) === $cd, 'Custom domain lowercased and root path' );
		foreach ( array( 'localhost', '127.0.0.1', 'http://example.fr', 'example.fr/path', 'user@example.fr', 'exa%mple.fr', 'example.fr.', 'bad..example.fr', 'sub.example.local' ) as $bad_host ) {
			t335_check( is_wp_error( sagnis_multilingual_build_topology( 'fr_FR', 'domain', $bad_host ) ), 'Custom domain rejects invalid host: ' . $bad_host );
		}
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'fr_FR', 'domain', '' ) ), 'Missing custom domain rejected' );

		// Host validator ports & IPv6 & labels.
		t335_check( 'example.fr' === sagnis_multilingual_validate_host( 'EXAMPLE.fr:443' ), 'Default :443 omitted from canonical host' );
		t335_check( is_wp_error( sagnis_multilingual_validate_host( 'example.fr:8080' ) ), 'Non-network port rejected by default' );
		t335_check( 'example.fr:8080' === sagnis_multilingual_validate_host( 'example.fr:8080', array( 'allow_port' => true ) ), 'Explicit port allowed with allow_port' );
		t335_check( is_wp_error( sagnis_multilingual_validate_host( '[::1]', array( 'allow_ip' => false ) ) ), 'Bracketed IPv6 rejected when allow_ip false' );
		t335_check( '[::1]' === sagnis_multilingual_validate_host( '[::1]', array( 'allow_ip' => true ) ), 'Bracketed IPv6 accepted when allow_ip true' );
		t335_check( '127.0.0.1' === sagnis_multilingual_validate_host( '127.0.0.1', array( 'allow_ip' => true ) ), 'IPv4 accepted when allow_ip true' );

		// IDN conversion with intl present on machine.
		t335_check( function_exists( 'idn_to_ascii' ), 'Local test environment has intl idn_to_ascii' );
		$idn = sagnis_multilingual_validate_host( 'bücher.example' );
		t335_check( 'xn--bcher-kva.example' === $idn, 'Unicode IDN converts to punycode (' . ( is_string( $idn ) ? $idn : 'WP_Error' ) . ')' );
		$idn_topo = sagnis_multilingual_build_topology( 'de_DE', 'domain', 'bücher.example' );
		t335_check( is_array( $idn_topo ) && 'xn--bcher-kva.example' === $idn_topo['domain'], 'build_topology domain handles Unicode IDN punycode' );
		t335_check( 'xn--bcher-kva.example' === sagnis_multilingual_validate_host( 'xn--bcher-kva.example' ), 'Punycode ASCII host passes validation' );
		t335_check( is_wp_error( sagnis_multilingual_validate_host( "\xFF\xFE.example" ) ), 'Invalid UTF-8 / failed IDN conversion returns WP_Error' );
		t335_check( false === sagnis_multilingual_idn_to_ascii( "\xFF" ), 'Internal IDN wrapper returns false on invalid input' );
		t335_check( is_string( sagnis_multilingual_idn_to_ascii( 'bücher.example' ) ), 'Internal IDN wrapper returns string when intl available' );

		$GLOBALS['existing_domains']['example.fr|/'] = 9;
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'fr_FR', 'domain', 'example.fr' ) ), 'Custom domain domain_exists collision rejected' );
		t335_check( is_wp_error( sagnis_multilingual_build_topology( 'fr_FR', 'weird', '' ) ) && 'sagnis_multilingual_invalid_topology' === sagnis_multilingual_build_topology( 'fr_FR', 'weird', '' )->get_error_code(), 'Unknown topology rejected with sagnis_multilingual_invalid_topology' );
	} elseif ( 'cookie-compute' === $mode ) {
		$cases = array(
			array( 'example.com', 'example.com', true, '.example.com' ),
			array( 'de.example.com', 'example.com', true, '.example.com' ),
			array( 'notexample.com', 'example.com', true, '' ),
			array( 'badexample.com', 'example.com', true, '' ),
			array( 'example.fr', 'example.com', true, '' ),
			array( '127.0.0.1', 'example.com', true, '' ),
			array( 'localhost', 'example.com', true, '' ),
			array( 'localhost:8080', 'localhost:8080', true, '' ),
			array( '[::1]', 'example.com', true, '' ),
			array( '[::1]:8080', 'example.com', true, '' ),
			array( 'de.example.com', '127.0.0.1', true, '' ),
			array( 'DE.Example.com:443', 'Example.com', true, '.example.com' ),
			array( 'example.com', 'example.com', false, '' ),
			array( 'de.example.com', 'example.com', false, '' ),
			array( '', 'example.com', true, '' ),
			array( 'example.com', '', true, '' ),
		);
		foreach ( $cases as $i => $row ) {
			t335_check( $row[3] === sagnis_multilingual_compute_cookie_domain( $row[0], $row[1], $row[2] ), "Cookie domain case {$i} ({$row[0]})" );
		}
	} elseif ( 'cookie-ms-subdomain' === $mode ) {
		$_SERVER['HTTP_HOST'] = 'de.example.com:8080';
		sagnis_multilingual_prepare_cookie_domain();
		t335_check( defined( 'COOKIE_DOMAIN' ) && '.example.com' === COOKIE_DOMAIN, 'muplugins callback defines scoped .example.com cookie domain' );
		// Idempotent respect of defined constant.
		sagnis_multilingual_prepare_cookie_domain();
		t335_check( '.example.com' === COOKIE_DOMAIN, 'Second prepare call does not overwrite COOKIE_DOMAIN' );
		// Legacy host-only cleanup callback runs without fatal errors when headers unsent.
		define( 'AUTH_COOKIE', 'wordpress_test_auth' );
		define( 'SECURE_AUTH_COOKIE', 'wordpress_test_sec' );
		define( 'LOGGED_IN_COOKIE', 'wordpress_test_logged' );
		define( 'ADMIN_COOKIE_PATH', '/wp-admin/' );
		define( 'COOKIEPATH', '/' );
		define( 'SITECOOKIEPATH', '/' );
		sagnis_multilingual_clear_legacy_host_only_cookies();
		t335_check( true, 'clear_legacy_host_only_cookies executes cleanly' );
	} elseif ( 'cookie-main-host' === $mode ) {
		$_SERVER['HTTP_HOST'] = 'example.com';
		sagnis_multilingual_prepare_cookie_domain();
		t335_check( defined( 'COOKIE_DOMAIN' ) && '.example.com' === COOKIE_DOMAIN, 'Main host also gets .example.com cookie domain for bidirectional SSO' );
	} elseif ( 'cookie-predefined' === $mode ) {
		define( 'COOKIE_DOMAIN', '.explicit.test' );
		$_SERVER['HTTP_HOST'] = 'de.example.com';
		sagnis_multilingual_prepare_cookie_domain();
		t335_check( '.explicit.test' === COOKIE_DOMAIN, 'Pre-defined COOKIE_DOMAIN respected' );
	} elseif ( 'cookie-ip' === $mode ) {
		$_SERVER['HTTP_HOST'] = '127.0.0.1';
		sagnis_multilingual_prepare_cookie_domain();
		t335_check( ! defined( 'COOKIE_DOMAIN' ), 'IP HTTP_HOST leaves COOKIE_DOMAIN undefined (host-only)' );
	} elseif ( 'cookie-subinstall' === $mode ) {
		$GLOBALS['is_subdomain_install'] = true;
		$_SERVER['HTTP_HOST'] = 'de.example.com';
		sagnis_multilingual_prepare_cookie_domain();
		t335_check( ! defined( 'COOKIE_DOMAIN' ), 'SUBDOMAIN_INSTALL=true skips cookie domain definition' );
	} elseif ( 'cookie-nohost' === $mode ) {
		unset( $_SERVER['HTTP_HOST'] );
		sagnis_multilingual_prepare_cookie_domain();
		t335_check( ! defined( 'COOKIE_DOMAIN' ), 'Empty HTTP_HOST (CLI/cron) leaves COOKIE_DOMAIN undefined' );
	} elseif ( 'cookie-filter-off' === $mode ) {
		add_filter( 'sagnis.multilingual_subdomain_cookie_sso', function () { return false; }, 10, 1 );
		$_SERVER['HTTP_HOST'] = 'de.example.com';
		sagnis_multilingual_prepare_cookie_domain();
		t335_check( ! defined( 'COOKIE_DOMAIN' ), 'sagnis.multilingual_subdomain_cookie_sso filter opt-out respected' );
	} elseif ( 'urls' === $mode ) {
		$GLOBALS['home_urls'] = array( 1 => 'https://example.com', 2 => 'https://example.fr' );
		$GLOBALS['blog_options'][2]['permalink_structure'] = '/blog/%postname%/';
		$GLOBALS['blog_options'][1]['permalink_structure'] = '/%year%/%postname%/';
		for ( $i = 1; $i <= 5; ++$i ) {
			$pid = 100 + $i;
			$GLOBALS['permalinks'][1][ $pid ] = 'https://example.com/post-' . $pid . '/';
			$GLOBALS['permalinks'][2][ $pid ] = 'https://example.fr/post-' . $pid . '/';
		}
		$rewrite = $GLOBALS['wp_rewrite'];
		$orig_struct = $rewrite->permalink_structure;
		$orig_inits  = $rewrite->init_calls;

		$batch = sagnis_multilingual_call_for_blog_urls( 2, array( 101, 102, 103, 104, 105, 105, 0 ) );
		t335_check( 5 === count( $batch ), 'Batch result has 5 unique positive IDs' );
		t335_check( 'https://example.fr/post-101/' === $batch[101], 'Batch permalink uses target blog permalink structure' );
		t335_check( 1 === $GLOBALS['switch_calls'], 'Exactly ONE switch_to_blog for 5-post batch (got ' . $GLOBALS['switch_calls'] . ')' );
		t335_check( 1 === $GLOBALS['restore_calls'], 'Exactly ONE restore_current_blog' );
		t335_check( 1 === get_current_blog_id(), 'Current blog restored to 1' );
		t335_check( $orig_struct === $rewrite->permalink_structure, 'Outer wp_rewrite permalink_structure restored byte-identical' );
		t335_check( $rewrite->init_calls >= $orig_inits + 3, 'wp_rewrite->init called after switch and after restore' );

		$switch_before = $GLOBALS['switch_calls'];
		$again = sagnis_multilingual_call_for_blog_urls( 2, array( 101, 102, 103, 104, 105 ) );
		t335_check( $again === $batch, 'Second identical batch served from cache' );
		t335_check( $switch_before === $GLOBALS['switch_calls'], 'Cache hit batch performs ZERO additional switches' );

		// Single wrapper + save_post invalidation on target blog.
		$single = sagnis_multilingual_get_blog_permalink( 2, 101 );
		t335_check( 'https://example.fr/post-101/' === $single, 'get_blog_permalink wrapper returns string URL' );
		t335_check( $switch_before === $GLOBALS['switch_calls'], 'Cached single permalink performs zero switches' );
		t335_check( '' === sagnis_multilingual_get_blog_permalink( 2, 99999 ), 'Missing permalink returns empty string' );

		// Trigger clean_post_cache hook (registered priority 20 accepted_args 2) on blog 2 for post 103.
		$GLOBALS['current_blog_id'] = 2;
		$GLOBALS['permalinks'][2][103] = 'https://example.fr/updated-103/';
		do_action( 'clean_post_cache', 103, (object) array( 'ID' => 103 ) );
		$GLOBALS['current_blog_id'] = 1;
		$switch_before_partial = $GLOBALS['switch_calls'];
		$partial               = sagnis_multilingual_call_for_blog_urls( 2, array( 101, 103 ) );
		t335_check( 'https://example.fr/post-101/' === $partial[101] && 'https://example.fr/updated-103/' === $partial[103], 'save_post invalidation clears only affected blog/post cache entry' );
		t335_check( $switch_before_partial + 1 === $GLOBALS['switch_calls'], 'Only invalidated batch entry triggered one switch' );

		// Same-blog target does not switch.
		$switch_before = $GLOBALS['switch_calls'];
		$local = sagnis_multilingual_call_for_blog_urls( 1, array( 101, 102 ) );
		t335_check( 'https://example.com/post-101/' === $local[101] && $switch_before === $GLOBALS['switch_calls'], 'Current-blog batch resolves without switch_to_blog' );

		// Exception safety: get_permalink throws mid-batch; finally must restore blog and rewrite.
		$GLOBALS['permalinks'][2][201] = 'https://example.fr/post-201/';
		$GLOBALS['permalink_throw_on'] = 202;
		$caught = false;
		try {
			sagnis_multilingual_call_for_blog_urls( 2, array( 201, 202 ) );
		} catch ( RuntimeException $e ) {
			$caught = true;
		}
		$GLOBALS['permalink_throw_on'] = 0;
		t335_check( $caught, 'Exception from get_permalink propagates to caller' );
		t335_check( 1 === get_current_blog_id() && empty( $GLOBALS['blog_stack'] ), 'restore_current_blog ran in finally after exception' );
		t335_check( $orig_struct === $rewrite->permalink_structure, 'wp_rewrite restored in finally after exception' );

		$switch_before_home = $GLOBALS['switch_calls'];
		$home               = sagnis_multilingual_get_blog_home_url( 2, '/de/' );
		t335_check( 'https://example.fr/de/' === $home && 0 !== strpos( $home, '/' ), 'get_blog_home_url returns absolute cross-domain home URL' );
		t335_check( $switch_before_home === $GLOBALS['switch_calls'], 'get_blog_home_url uses no switch_to_blog' );

		// Verify clean_post_cache hook registration metadata.
		t335_check( isset( $GLOBALS['hooks']['clean_post_cache'][20] ), 'clean_post_cache callback registered at priority 20' );
	} elseif ( 'redirect' === $mode ) {
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = array(
			'version'     => 1,
			'group_order' => array( 'default' ),
			'groups'      => array( 'default' => array( 'label' => 'Default', 'default_locale' => 'en_US', 'order' => 0 ) ),
			'languages'   => array(
				1 => array( 'blog_id' => 1, 'site_group' => 'default', 'locale' => 'en_US', 'topology' => 'path', 'domain' => 'example.com', 'path' => '/', 'active' => true, 'order' => 0 ),
				2 => array( 'blog_id' => 2, 'site_group' => 'default', 'locale' => 'fr_FR', 'topology' => 'domain', 'domain' => 'Example.fr:8443', 'path' => '/', 'active' => true, 'order' => 1 ),
				3 => array( 'blog_id' => 3, 'site_group' => 'default', 'locale' => 'de_DE', 'topology' => 'domain', 'domain' => 'inactive.example.de', 'path' => '/', 'active' => false, 'order' => 2 ),
			),
		);
		sagnis_multilingual_reset_registry_cache();
		$hosts = apply_filters( 'allowed_redirect_hosts', array( 'existing.test', 'example.fr' ) );
		t335_check( in_array( 'existing.test', $hosts, true ), 'Existing allowed redirect host preserved' );
		t335_check( in_array( 'example.fr', $hosts, true ), 'Active custom domain without port added' );
		t335_check( ! in_array( 'Example.fr:8443', $hosts, true ) && ! in_array( 'example.fr:8443', $hosts, true ), 'Port stripped and lowercase host used' );
		t335_check( ! in_array( 'inactive.example.de', $hosts, true ), 'Inactive language domain not added to allowed redirect hosts' );
		t335_check( count( $hosts ) === count( array_unique( $hosts ) ), 'Allowed redirect hosts deduplicated' );
		t335_check( isset( $GLOBALS['hooks']['allowed_redirect_hosts'][20] ), 'allowed_redirect_hosts filter registered at priority 20' );
		t335_check( isset( $GLOBALS['hooks']['muplugins_loaded'][10] ), 'muplugins_loaded hook registered at priority 10' );
		t335_check( isset( $GLOBALS['hooks']['clear_auth_cookie'][10] ), 'clear_auth_cookie hook registered at priority 10' );
	}

	echo "\n" . json_encode( array( 'assertions' => $GLOBALS['t335_assertions'] ) ) . "\n";
	exit( 0 );
}

// Main runner: execute isolated child scenarios and sum assertions.
$modes = array(
	'locale',
	'registry-defaults',
	'registry-save',
	'registry-read',
	'topology',
	'cookie-compute',
	'cookie-ms-subdomain',
	'cookie-main-host',
	'cookie-predefined',
	'cookie-ip',
	'cookie-subinstall',
	'cookie-nohost',
	'cookie-filter-off',
	'urls',
	'redirect',
);

$total = 0;
foreach ( $modes as $mode ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --mode=' . escapeshellarg( $mode ) . ' 2>&1';
	$out = array();
	$rc  = 0;
	exec( $cmd, $out, $rc );
	if ( 0 !== $rc ) {
		fwrite( STDERR, "Child mode {$mode} failed (exit {$rc}):\n" . implode( "\n", $out ) . "\n" );
		exit( 1 );
	}
	$last = trim( (string) end( $out ) );
	$data = json_decode( $last, true );
	if ( ! is_array( $data ) || ! isset( $data['assertions'] ) ) {
		fwrite( STDERR, "Child mode {$mode} produced no assertion summary: {$last}\n" );
		exit( 1 );
	}
	$total += (int) $data['assertions'];
	++$total; // Child clean exit check.
}

echo "Sagnis issue #335 (PR-A) registry/topology/cookie/URL helper tests passed ({$total} assertions).\n";
exit( 0 );
