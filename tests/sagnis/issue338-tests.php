<?php
/**
 * Standalone unit tests for #338 (REST fields, WXR reconciliation, compatibility notices).
 *
 * Runs isolated child PHP processes (`--mode=<name>`) with a PDO SQLite `$wpdb` double that
 * enforces real link-table unique constraints, real Wave 1 multilingual/link modules, real
 * `WP_Error` and real `rest_validate_value_from_schema()` from core `rest-api.php`.
 */

$root = dirname( __DIR__, 2 );

if ( isset( $argv[1] ) && 0 === strpos( $argv[1], '--mode=' ) ) {
	$mode = substr( $argv[1], 7 );

	define( 'ABSPATH', $root . '/src/' );
	define( 'MINUTE_IN_SECONDS', 60 );
	if ( 'rest_priming' === $mode ) {
		define( 'REST_REQUEST', true );
	}

	error_reporting( E_ALL );

	$GLOBALS['t338_assertions']         = 0;
	$GLOBALS['t338_extra']              = array();
	$GLOBALS['t338_mode']               = $mode;
	$GLOBALS['php_warnings']            = array();
	$GLOBALS['hooks']                   = array();
	$GLOBALS['site_options']            = array();
	$GLOBALS['blog_options']            = array();
	$GLOBALS['option_writes']           = 0;
	$GLOBALS['transients']              = array();
	$GLOBALS['transient_set_calls']     = array();
	$GLOBALS['transient_del_calls']     = array();
	$GLOBALS['current_blog_id']         = 1;
	$GLOBALS['blog_stack']              = array();
	$GLOBALS['network_id']              = 1;
	$GLOBALS['switch_calls']            = 0;
	$GLOBALS['restore_calls']           = 0;
	$GLOBALS['switch_targets']          = array();
	$GLOBALS['clean_post_cache_calls']  = array();
	$GLOBALS['available_languages']     = array( 'de_DE', 'fr_FR', 'es_ES', 'it_IT', 'pt_BR', 'lt_LT' );
	$GLOBALS['is_admin_ctx']            = false;
	$GLOBALS['is_network_admin']        = false;
	$GLOBALS['user_caps']               = array();
	$GLOBALS['user_id']                 = 1;
	$GLOBALS['screen_base']             = null;
	$GLOBALS['pagenow']                 = 'index.php';
	$GLOBALS['network_active_plugins']  = array();
	$GLOBALS['active_plugins_list']     = array();
	$GLOBALS['deactivate_calls']        = array();
	$GLOBALS['registered_rest_fields']  = array();
	$GLOBALS['register_rest_field_calls'] = 0;
	$GLOBALS['enabled_filter_seen']     = array();

	set_error_handler(
		static function ( $severity, $message, $file = '', $line = 0 ) {
			if ( ! ( error_reporting() & $severity ) ) {
				return true;
			}
			$GLOBALS['php_warnings'][] = $message . ' (' . $file . ':' . $line . ')';
			return true;
		},
		E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED
	);

	require_once ABSPATH . 'wp-includes/class-wp-error.php';

	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function __( $text, $domain = 'default' ) {
		unset( $domain );
		return $text;
	}
	function _n( $single, $plural, $number, $domain = 'default' ) {
		unset( $plural, $domain );
		return 1 === (int) $number ? $single : $single;
	}
	function number_format_i18n( $number ) {
		return (string) $number;
	}
	function _doing_it_wrong( $function_name, $message, $version ) {
		$GLOBALS['php_warnings'][] = 'doing_it_wrong: ' . $function_name . ' ' . $message;
	}
	function wp_sprintf( $pattern, ...$args ) {
		return vsprintf( $pattern, $args );
	}
	function absint( $n ) {
		return abs( (int) $n );
	}
	function sanitize_text_field( $s ) {
		return trim( strip_tags( (string) $s ) );
	}
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
	function esc_html( $text ) {
		return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
	}
	function esc_url( $url ) {
		return htmlspecialchars( (string) $url, ENT_QUOTES, 'UTF-8' );
	}
	function trailingslashit( $s ) {
		return rtrim( (string) $s, '/' ) . '/';
	}
	function untrailingslashit( $s ) {
		return rtrim( (string) $s, '/' );
	}
	function wp_parse_args( $args, $defaults = array() ) {
		$parsed = is_array( $args ) ? $args : array();
		return array_merge( $defaults, $parsed );
	}
	function wp_is_uuid( $uuid, $version = null ) {
		if ( ! is_string( $uuid ) ) {
			return false;
		}
		if ( is_numeric( $version ) ) {
			if ( 4 !== (int) $version ) {
				return false;
			}
			return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $uuid );
		}
		return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $uuid );
	}
	function add_filter( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['hooks'][ $tag ][ (int) $priority ][] = array( 'cb' => $cb, 'args' => (int) $accepted_args );
		return true;
	}
	function add_action( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
		return add_filter( $tag, $cb, $priority, $accepted_args );
	}
	function remove_filter( $tag, $cb, $priority = 10 ) {
		if ( empty( $GLOBALS['hooks'][ $tag ][ (int) $priority ] ) ) {
			return false;
		}
		foreach ( $GLOBALS['hooks'][ $tag ][ (int) $priority ] as $i => $item ) {
			if ( $item['cb'] === $cb ) {
				unset( $GLOBALS['hooks'][ $tag ][ (int) $priority ][ $i ] );
			}
		}
		$GLOBALS['hooks'][ $tag ][ (int) $priority ] = array_values( $GLOBALS['hooks'][ $tag ][ (int) $priority ] );
		return true;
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
				$value = call_user_func_array( $item['cb'], array_slice( $all, 0, $item['args'] ) );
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
				call_user_func_array( $item['cb'], array_slice( $args, 0, $item['args'] ) );
			}
		}
	}
	function t338_find_hook( $tag, $cb ) {
		if ( empty( $GLOBALS['hooks'][ $tag ] ) ) {
			return null;
		}
		foreach ( $GLOBALS['hooks'][ $tag ] as $priority => $items ) {
			foreach ( $items as $item ) {
				if ( $item['cb'] === $cb ) {
					return array( 'priority' => (int) $priority, 'args' => (int) $item['args'], 'cb' => $item['cb'] );
				}
			}
		}
		return null;
	}
	function get_available_languages() {
		return $GLOBALS['available_languages'];
	}
	function get_site_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['site_options'] ) ? $GLOBALS['site_options'][ $key ] : $default;
	}
	function update_site_option( $key, $value ) {
		++$GLOBALS['option_writes'];
		$GLOBALS['site_options'][ $key ] = $value;
		return true;
	}
	function add_site_option( $key, $value ) {
		return update_site_option( $key, $value );
	}
	function get_network() {
		return (object) array( 'domain' => 'example.test', 'path' => '/' );
	}
	function get_current_network_id() {
		return (int) $GLOBALS['network_id'];
	}
	function get_current_blog_id() {
		return (int) $GLOBALS['current_blog_id'];
	}
	function get_option( $name, $default = false ) {
		$bid = (int) $GLOBALS['current_blog_id'];
		return array_key_exists( $name, $GLOBALS['blog_options'][ $bid ] ?? array() ) ? $GLOBALS['blog_options'][ $bid ][ $name ] : $default;
	}
	function get_blog_option( $blog_id, $name, $default = false ) {
		return array_key_exists( $name, $GLOBALS['blog_options'][ (int) $blog_id ] ?? array() ) ? $GLOBALS['blog_options'][ (int) $blog_id ][ $name ] : $default;
	}
	function update_option( $name, $value ) {
		unset( $name, $value );
		++$GLOBALS['option_writes'];
		return true;
	}
	function switch_to_blog( $blog_id ) {
		global $wpdb;
		$prev                       = (int) $GLOBALS['current_blog_id'];
		$GLOBALS['blog_stack'][]    = $prev;
		$GLOBALS['current_blog_id'] = (int) $blog_id;
		++$GLOBALS['switch_calls'];
		$GLOBALS['switch_targets'][] = (int) $blog_id;
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'set_blog_id' ) ) {
			$wpdb->set_blog_id( (int) $blog_id );
		}
		if ( isset( $GLOBALS['wp_rewrite'] ) && is_object( $GLOBALS['wp_rewrite'] ) ) {
			$GLOBALS['wp_rewrite']->init();
		}
		do_action( 'switch_blog', (int) $blog_id, $prev, 'switch' );
		return true;
	}
	function restore_current_blog() {
		global $wpdb;
		++$GLOBALS['restore_calls'];
		if ( empty( $GLOBALS['blog_stack'] ) ) {
			return false;
		}
		$prev                       = (int) $GLOBALS['current_blog_id'];
		$GLOBALS['current_blog_id'] = (int) array_pop( $GLOBALS['blog_stack'] );
		$cur                        = (int) $GLOBALS['current_blog_id'];
		if ( isset( $wpdb ) && is_object( $wpdb ) && method_exists( $wpdb, 'set_blog_id' ) ) {
			$wpdb->set_blog_id( $cur );
		}
		if ( isset( $GLOBALS['wp_rewrite'] ) && is_object( $GLOBALS['wp_rewrite'] ) ) {
			$GLOBALS['wp_rewrite']->init();
		}
		do_action( 'switch_blog', $cur, $prev, 'restore' );
		return true;
	}
	function get_permalink( $post_id = 0 ) {
		$bid   = (int) $GLOBALS['current_blog_id'];
		$homes = array(
			1 => 'https://example.test/',
			2 => 'https://example.test/de/',
			3 => 'https://example.test/fr/',
			4 => 'https://brand-b.test/fr/',
			5 => 'https://example.test/lt/',
			6 => 'https://group-a.test/it/',
			7 => 'https://group-b.test/es/',
			8 => 'https://group-b.test/pt/',
		);
		$base = isset( $homes[ $bid ] ) ? $homes[ $bid ] : 'https://example.test/b' . $bid . '/';
		return $base . 'p-' . (int) $post_id . '/';
	}
	function wp_generate_uuid4() {
		$bytes    = random_bytes( 16 );
		$bytes[6] = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
		$bytes[8] = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
		$hex      = bin2hex( $bytes );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}
	function current_time( $type = 'mysql' ) {
		unset( $type );
		return gmdate( 'Y-m-d H:i:s' );
	}
	function clean_post_cache( $post_id ) {
		$GLOBALS['clean_post_cache_calls'][] = array( (int) $GLOBALS['current_blog_id'], (int) $post_id );
	}
	function is_admin() {
		return (bool) $GLOBALS['is_admin_ctx'];
	}
	function is_network_admin() {
		return (bool) $GLOBALS['is_network_admin'];
	}
	function current_user_can( $cap ) {
		return ! empty( $GLOBALS['user_caps'][ $cap ] );
	}
	function get_current_user_id() {
		return (int) $GLOBALS['user_id'];
	}
	function get_current_screen() {
		return null === $GLOBALS['screen_base'] ? null : (object) array( 'base' => (string) $GLOBALS['screen_base'] );
	}
	function set_transient( $key, $value, $expiration = 0 ) {
		$GLOBALS['transients'][ $key ]   = $value;
		$GLOBALS['transient_set_calls'][] = array( $key, $expiration );
		return true;
	}
	function get_transient( $key ) {
		return array_key_exists( $key, $GLOBALS['transients'] ) ? $GLOBALS['transients'][ $key ] : false;
	}
	function delete_transient( $key ) {
		unset( $GLOBALS['transients'][ $key ] );
		$GLOBALS['transient_del_calls'][] = $key;
		return true;
	}
	function t338_get_rest_fields( $type = null ) {
		global $wp_rest_additional_fields;
		if ( ! is_array( $wp_rest_additional_fields ) ) {
			return array();
		}
		return null === $type ? $wp_rest_additional_fields : ( $wp_rest_additional_fields[ $type ] ?? array() );
	}
	function t338_reset_rest_fields_global() {
		global $wp_rest_additional_fields;
		$wp_rest_additional_fields = array();
	}

	function is_plugin_active_for_network( $slug ) {
		return in_array( $slug, $GLOBALS['network_active_plugins'], true );
	}
	function is_plugin_active( $slug ) {
		return in_array( $slug, $GLOBALS['active_plugins_list'], true ) || in_array( $slug, $GLOBALS['network_active_plugins'], true );
	}
	function get_plugins() {
		return array();
	}
	function deactivate_plugins( $plugins ) {
		$GLOBALS['deactivate_calls'][] = $plugins;
	}
	function network_admin_url( $path = '' ) {
		return 'https://example.test/wp-admin/network/' . ltrim( (string) $path, '/' );
	}
	class T338_Rewrite_Stub {
		public $permalink_structure = '/%postname%/';
		public function init() {}
	}
	$GLOBALS['wp_rewrite'] = new T338_Rewrite_Stub();

	// Real core REST schema validator (pure function definitions, no include-time hooks).
	require_once ABSPATH . 'wp-includes/rest-api.php';

	/**
	 * PDO SQLite wpdb test double with real tables, unique constraints and query logging.
	 */
	class T338_SQLite_WPDB {
		public $base_prefix = 'sagnis_';
		public $prefix = 'sagnis_00001_';
		public $posts = 'sagnis_00001_posts';
		public $postmeta = 'sagnis_00001_postmeta';
		public $blogid = 1;
		public $last_error = '';
		public $insert_id = 0;
		public $num_queries = 0;
		public $prefix_width = 5;
		public $pdo;
		public $query_log = array();
		public $suppress_errors_flag = false;
		public $on_distinct_group_select = null;

		public function __construct() {
			$this->pdo = new PDO( 'sqlite::memory:', null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		}
		public function set_blog_id( $blog_id ) {
			$this->blogid   = (int) $blog_id;
			$this->prefix   = $this->get_blog_prefix( $blog_id );
			$this->posts    = $this->prefix . 'posts';
			$this->postmeta = $this->prefix . 'postmeta';
		}
		public function links_table_name() {
			return $this->base_prefix . 'translation_links';
		}
		public function get_blog_prefix( $blog_id ) {
			return $this->base_prefix . str_pad( (string) (int) $blog_id, $this->prefix_width, '0', STR_PAD_LEFT ) . '_';
		}
		public function get_charset_collate() {
			return '';
		}
		public function suppress_errors( $suppress = true ) {
			$prev                     = $this->suppress_errors_flag;
			$this->suppress_errors_flag = (bool) $suppress;
			return $prev;
		}
		public function prepare( $query, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = array_values( $args[0] );
			}
			$idx  = 0;
			$self = $this;
			return preg_replace_callback(
				'/%[dsf%]/',
				static function ( $m ) use ( &$idx, $args, $self ) {
					$tok = $m[0];
					if ( '%%' === $tok ) {
						return '%';
					}
					$val = $args[ $idx ] ?? null;
					++$idx;
					if ( '%d' === $tok ) {
						return (string) (int) $val;
					}
					if ( '%f' === $tok ) {
						return sprintf( '%.6F', (float) $val );
					}
					return $self->pdo->quote( (string) $val );
				},
				$query
			);
		}
		private function raw_run( $sql, $mode ) {
			$this->last_error = '';
			++$this->num_queries;
			$this->query_log[] = $sql;
			$trim              = trim( $sql );
			$up                = strtoupper( $trim );
			try {
				if ( 0 === strpos( $up, 'START TRANSACTION' ) ) {
					$this->pdo->exec( 'BEGIN' );
					return true;
				}
				if ( 'COMMIT' === $up || 'ROLLBACK' === $up ) {
					$this->pdo->exec( $up );
					return true;
				}
				if ( is_callable( $this->on_distinct_group_select ) && 0 === stripos( $trim, 'SELECT DISTINCT group_uuid, site_group FROM' ) ) {
					$cb = $this->on_distinct_group_select;
					$this->on_distinct_group_select = null;
					$cb();
				}
				if ( 'all' === $mode ) {
					$stmt = $this->pdo->query( $sql );
					return $stmt ? $stmt->fetchAll( PDO::FETCH_OBJ ) : array();
				}
				if ( 'row' === $mode ) {
					$stmt = $this->pdo->query( $sql );
					$row  = $stmt ? $stmt->fetch( PDO::FETCH_OBJ ) : false;
					return false !== $row ? $row : null;
				}
				if ( 'var' === $mode ) {
					$stmt = $this->pdo->query( $sql );
					$val  = $stmt ? $stmt->fetchColumn() : false;
					return false !== $val ? $val : null;
				}
				return $this->pdo->exec( $sql );
			} catch ( PDOException $e ) {
				$this->last_error = $e->getMessage();
				if ( 'all' === $mode ) {
					return array();
				}
				if ( 'row' === $mode || 'var' === $mode ) {
					return null;
				}
				return false;
			}
		}
		public function query( $sql ) {
			return $this->raw_run( $sql, 'exec' );
		}
		public function get_results( $sql, $output = 'OBJECT' ) {
			unset( $output );
			return $this->raw_run( $sql, 'all' );
		}
		public function get_row( $sql, $output = 'OBJECT' ) {
			unset( $output );
			return $this->raw_run( $sql, 'row' );
		}
		public function get_var( $sql, $x = null, $y = null ) {
			unset( $x, $y );
			return $this->raw_run( $sql, 'var' );
		}
		public function insert( $table, $data, $format = null ) {
			unset( $format );
			$cols = array_keys( $data );
			$vals = array();
			foreach ( $data as $v ) {
				$vals[] = null === $v ? 'NULL' : ( is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ) );
			}
			$res = $this->raw_run( "INSERT INTO {$table} (" . implode( ', ', $cols ) . ') VALUES (' . implode( ', ', $vals ) . ')', 'exec' );
			if ( false !== $res ) {
				$this->insert_id = (int) $this->pdo->lastInsertId();
			}
			return $res;
		}
		public function delete( $table, $where, $where_format = null ) {
			unset( $where_format );
			$parts = array();
			foreach ( $where as $k => $v ) {
				$parts[] = $k . ' = ' . ( null === $v ? 'NULL' : $this->pdo->quote( (string) $v ) );
			}
			return $this->raw_run( "DELETE FROM {$table} WHERE " . implode( ' AND ', $parts ), 'exec' );
		}
	}

	function dbDelta( $queries, $execute = true ) {
		unset( $queries, $execute );
		return array();
	}

	global $wpdb;
	$wpdb = new T338_SQLite_WPDB();

	require_once ABSPATH . 'wp-includes/sagnis/multilingual.php';
	// Link schema version marked current so lazy_ensure_links_table never runs DDL on fake tables.
	$GLOBALS['site_options']['sagnis_translation_schema_version'] = 1;

	/**
	 * Test assertion helper.
	 */
	function t338_check( $cond, $msg ) {
		++$GLOBALS['t338_assertions'];
		if ( ! $cond ) {
			fwrite( STDERR, "FAIL [{$GLOBALS['t338_mode']}]: {$msg}\n" );
			exit( 1 );
		}
	}

	/**
	 * Creates a fresh database instance, blog tables and registry in sitemeta.
	 *
	 * `$blogs_spec` maps blog_id => array( 'locale', 'site_group', 'wplang' (optional) ).
	 */
	function t338_setup_world( array $blogs_spec, $current_blog = 1 ) {
		global $wpdb;
		$wpdb = new T338_SQLite_WPDB();

		$groups      = array( 'default' => array( 'label' => 'Default', 'default_locale' => 'en_US', 'order' => 0 ) );
		$group_order = array( 'default' );
		$languages   = array();
		$order       = 0;
		foreach ( $blogs_spec as $bid => $spec ) {
			$sg = $spec['site_group'];
			if ( ! isset( $groups[ $sg ] ) ) {
				$group_order[]        = $sg;
				$groups[ $sg ] = array( 'label' => ucfirst( $sg ), 'default_locale' => $spec['locale'], 'order' => count( $group_order ) );
			}
			$languages[ (int) $bid ] = array(
				'blog_id'    => (int) $bid,
				'site_group' => $sg,
				'locale'     => $spec['locale'],
				'topology'   => 'path',
				'domain'     => 'example.test',
				'path'       => 1 === (int) $bid ? '/' : '/b' . (int) $bid . '/',
				'active'     => true,
				'order'      => $order++,
			);
		}
		ksort( $languages );
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = array(
			'version'     => 1,
			'group_order' => $group_order,
			'groups'      => $groups,
			'languages'   => $languages,
		);
		sagnis_multilingual_reset_registry_cache();

		$lt = $wpdb->links_table_name();
		$wpdb->pdo->exec(
			"CREATE TABLE {$lt} (
				id INTEGER PRIMARY KEY AUTOINCREMENT,
				group_uuid TEXT NOT NULL,
				site_group TEXT NOT NULL,
				blog_id INTEGER NOT NULL,
				post_id INTEGER NOT NULL,
				post_type TEXT NOT NULL,
				link_mode TEXT NOT NULL DEFAULT 'manual',
				source_blog_id INTEGER DEFAULT NULL,
				source_post_id INTEGER DEFAULT NULL,
				created_at TEXT NOT NULL,
				updated_at TEXT NOT NULL
			)"
		);
		$wpdb->pdo->exec( "CREATE UNIQUE INDEX blog_post ON {$lt} (blog_id, post_id)" );
		$wpdb->pdo->exec( "CREATE UNIQUE INDEX cluster_blog ON {$lt} (group_uuid, blog_id)" );
		$wpdb->pdo->exec( "CREATE INDEX group_site ON {$lt} (group_uuid, site_group)" );

		$physical_bids = array_values( array_unique( array_merge( array_map( 'intval', array_keys( $blogs_spec ) ), array( 1, 2, 3, 4, 5, 6, 99 ) ) ) );
		foreach ( $physical_bids as $bid ) {
			$prefix = $wpdb->get_blog_prefix( (int) $bid );
			$wpdb->pdo->exec( "CREATE TABLE {$prefix}posts (ID INTEGER PRIMARY KEY, post_status TEXT NOT NULL DEFAULT 'publish', post_type TEXT NOT NULL DEFAULT 'post', post_title TEXT NOT NULL DEFAULT '')" );
			if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
			$wpdb->pdo->exec( "CREATE TABLE {$prefix}postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)" );
		}

		$all_bids = array( 1, 2, 3, 4, 5, 6, 7, 8, 96, 97, 98, 99 );
		$defaults = array( 1 => '', 2 => 'de_DE', 3 => 'fr_FR', 4 => 'fr_FR', 5 => 'lt_LT', 6 => 'it_IT', 7 => 'es_ES', 8 => 'pt_BR' );
		foreach ( $all_bids as $bid ) {
			$wpl = array_key_exists( $bid, $defaults ) ? $defaults[ $bid ] : 'en_US';
			if ( isset( $blogs_spec[ $bid ]['wplang'] ) ) {
				$wpl = $blogs_spec[ $bid ]['wplang'];
			}
			$GLOBALS['blog_options'][ $bid ] = array( 'WPLANG' => $wpl );
		}
		if ( array_key_exists( 98, $blogs_spec ) && array_key_exists( 'wplang', $blogs_spec[ 98 ] ) ) {
			$GLOBALS['blog_options'][ 98 ]['WPLANG'] = $blogs_spec[ 98 ]['wplang'];
		}

		$GLOBALS['current_blog_id']         = (int) $current_blog;
		$GLOBALS['blog_stack']              = array();
		$GLOBALS['switch_calls']            = 0;
		$GLOBALS['restore_calls']           = 0;
		$GLOBALS['switch_targets']          = array();
		t338_reset_rest_fields_global();
		$wpdb->set_blog_id( (int) $current_blog );
		sagnis_multilingual_reset_rest_cache();
		$uc = &sagnis_multilingual_url_cache_storage();
		$uc = array();
		$ws = &sagnis_multilingual_wxr_state_storage();
		$ws = array( 'active' => false, 'collected' => array() );
	}

	function t338_seed_post( $blog_id, $post_id, $post_type = 'post', $post_status = 'publish', $title = '' ) {
		global $wpdb;
		$t = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
		$wpdb->pdo->exec( $wpdb->prepare( "INSERT INTO {$t} (ID, post_status, post_type, post_title) VALUES (%d, %s, %s, %s)", (int) $post_id, (string) $post_status, (string) $post_type, (string) $title ) );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
	}

	function t338_set_post_status( $blog_id, $post_id, $status ) {
		global $wpdb;
		$t = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
		$wpdb->pdo->exec( $wpdb->prepare( "UPDATE {$t} SET post_status = %s WHERE ID = %d", (string) $status, (int) $post_id ) );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
	}

	function t338_seed_link( $group_uuid, $site_group, $blog_id, $post_id, $post_type = 'post' ) {
		global $wpdb;
		$t   = $wpdb->links_table_name();
		$now = gmdate( 'Y-m-d H:i:s' );
		$ok  = $wpdb->insert(
			$t,
			array(
				'group_uuid'     => (string) $group_uuid,
				'site_group'     => (string) $site_group,
				'blog_id'        => (int) $blog_id,
				'post_id'        => (int) $post_id,
				'post_type'      => (string) $post_type,
				'link_mode'      => 'manual',
				'created_at'     => $now,
				'updated_at'     => $now,
			)
		);
		if ( false === $ok ) {
			t338_check( false, 'Direct link seed failed: ' . $wpdb->last_error );
		}
		sagnis_multilingual_sync_post_mirror( $blog_id, $post_id, $group_uuid );
	}

	function t338_set_raw_meta( $blog_id, $post_id, $value ) {
		global $wpdb;
		$t = $wpdb->get_blog_prefix( $blog_id ) . 'postmeta';
		$wpdb->pdo->exec( $wpdb->prepare( "INSERT INTO {$t} (post_id, meta_key, meta_value) VALUES (%d, %s, %s)", (int) $post_id, '_sagnis_translation_group', (string) $value ) );
	}

	function t338_get_meta_values( $blog_id, $post_id ) {
		global $wpdb;
		$t    = $wpdb->get_blog_prefix( $blog_id ) . 'postmeta';
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM {$t} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", (int) $post_id, '_sagnis_translation_group' ) );
		return array_map( static function ( $r ) { return (string) $r->meta_value; }, is_array( $rows ) ? $rows : array() );
	}

	function t338_links_rows( $where_sql = '' ) {
		global $wpdb;
		$t    = $wpdb->links_table_name();
		$rows = $wpdb->get_results( "SELECT * FROM {$t}" . ( '' !== $where_sql ? ' WHERE ' . $where_sql : '' ) . ' ORDER BY blog_id ASC, post_id ASC' );
		return is_array( $rows ) ? $rows : array();
	}

	/**
	 * Verifies exact 1:1 postmeta mirror <-> link table invariant on given blogs (two-way).
	 */
	function t338_mirror_invariant_errors( array $blog_ids ) {
		global $wpdb;
		$errors   = array();
		$lt       = $wpdb->links_table_name();
		$in_blogs = implode( ', ', array_map( 'absint', $blog_ids ) );
		foreach ( t338_links_rows( "blog_id IN ({$in_blogs})" ) as $row ) {
			$bid  = (int) $row->blog_id;
			$pid  = (int) $row->post_id;
			$uuid = (string) $row->group_uuid;
			$vals = t338_get_meta_values( $bid, $pid );
			if ( count( $vals ) !== 1 || $vals[0] !== $uuid ) {
				$errors[] = "Link row ({$bid},{$pid},{$uuid}) mirror mismatch: " . json_encode( $vals );
			}
		}
		foreach ( $blog_ids as $bid ) {
			$t = $wpdb->get_blog_prefix( (int) $bid ) . 'postmeta';
			$meta_rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$t} WHERE meta_key = '_sagnis_translation_group'" );
			foreach ( is_array( $meta_rows ) ? $meta_rows : array() as $mr ) {
				$pid  = (int) $mr->post_id;
				$vals = t338_get_meta_values( (int) $bid, $pid );
				if ( count( $vals ) !== 1 ) {
					$errors[] = "Duplicate mirror meta rows on ({$bid},{$pid}): " . count( $vals );
					continue;
				}
				$cnt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$lt} WHERE blog_id = %d AND post_id = %d AND group_uuid = %s", (int) $bid, $pid, (string) $mr->meta_value ) );
				if ( 1 !== $cnt ) {
					$errors[] = "Orphan/stale mirror meta on ({$bid},{$pid},{$mr->meta_value}) link_count={$cnt}";
				}
			}
		}
		return $errors;
	}

	/**
	 * Runs `$fn` capturing echoed output and returns the string.
	 */
	function t338_capture( $fn ) {
		ob_start();
		$fn();
		return (string) ob_get_clean();
	}

	// Named test callbacks (no anonymous closures passed to hooks).
	function t338_filter_disable_rest_fields( $enabled ) {
		$GLOBALS['enabled_filter_seen'][] = $enabled;
		return false;
	}
	function t338_filter_add_book_post_type( $types ) {
		$types[] = 'book';
		return $types;
	}

	class T338_Query_Stub {
		public $main = true;
		public function is_main_query() {
			return (bool) $this->main;
		}
	}
	class T338_No_Main_Query_Stub {}

	$module_file = ABSPATH . 'wp-includes/sagnis/multilingual-integrations.php';

	// Load module for every mode EXCEPT hooks_load (which measures include-time side effects itself).
	if ( 'hooks_load' !== $mode ) {
		require_once $module_file;
	}

	switch ( $mode ) {
		case 'hooks_load': {
			// Measure real queries / option writes at include time.
			$wpdb->num_queries = 0;
			$wpdb->query_log   = array();
			$before_writes     = $GLOBALS['option_writes'];
			require_once $module_file;
			t338_check( 0 === $wpdb->num_queries, 'Zero SQL queries at module include time' );
			t338_check( $before_writes === $GLOBALS['option_writes'], 'Zero option writes at module include time' );
			t338_check( array() === $wpdb->query_log, 'Query log empty after module include' );

			$expected_hooks = array(
				array( 'action', 'rest_api_init', 'sagnis_multilingual_register_rest_fields', 10, 0 ),
				array( 'action', 'switch_blog', 'sagnis_multilingual_on_switch_blog_reset_rest_cache', 99, 0 ),
				array( 'action', 'import_start', 'sagnis_multilingual_on_wxr_import_start', 1, 0 ),
				array( 'action', 'import_post_meta', 'sagnis_multilingual_on_wxr_import_post_meta', 10, 3 ),
				array( 'action', 'import_end', 'sagnis_multilingual_on_wxr_import_end', 20, 0 ),
				array( 'action', 'admin_notices', 'sagnis_multilingual_render_wxr_import_summary_notice', 20, 0 ),
				array( 'action', 'network_admin_notices', 'sagnis_multilingual_render_plugin_conflict_notice', 10, 0 ),
			);
			foreach ( $expected_hooks as $h ) {
				$found = t338_find_hook( $h[1], $h[2] );
				t338_check( null !== $found, "Hook {$h[1]} registered for {$h[2]}" );
				t338_check( null !== $found && $h[3] === $found['priority'], "Hook {$h[1]} priority is {$h[3]}" );
				t338_check( null !== $found && $h[4] === $found['args'], "Hook {$h[1]} accepted_args is {$h[4]}" );
				t338_check( null !== $found && is_string( $found['cb'] ), "Hook {$h[1]} uses named string callback (no closure)" );
			}
			$pf = t338_find_hook( 'the_posts', 'sagnis_multilingual_prime_rest_translations_cache' );
			t338_check( null !== $pf, 'the_posts filter registered for priming' );
			t338_check( null !== $pf && 20 === $pf['priority'], 'the_posts priming priority is 20' );
			t338_check( null !== $pf && 2 === $pf['args'], 'the_posts priming accepted_args is 2' );
			t338_check( is_string( $pf['cb'] ), 'the_posts priming callback is named string' );

			$src = (string) file_get_contents( $module_file );
			t338_check( false !== strpos( $src, "if ( ! defined( 'ABSPATH' ) )" ), 'Module has ABSPATH guard' );
			t338_check( 1 === preg_match( '/apply_filters\(\s*[\'"]sagnis\./', $src ), 'Module applies exactly one custom sagnis.* filter (rest_fields_enabled)' );
			t338_check( false === strpos( $src, "apply_filters( 'sagnis_" ) && false === strpos( $src, "do_action( 'sagnis_" ), 'Zero underscore sagnis_ hook tags' );
			t338_check( false !== strpos( $src, '@param bool $enabled' ), 'PHPDoc @param present on custom sagnis.* filter' );
			t338_check( 0 === substr_count( $src, '__(' ), 'Module uses zero __() translation calls (keeps .pot unchanged)' );
			t338_check( 0 === substr_count( $src, 'update_callback' ), 'Module never passes update_callback key in register_rest_field args' );

			// All functions declared by module file have canonical prefix.
			foreach ( get_defined_functions()['user'] as $fn ) {
				$rf = new ReflectionFunction( $fn );
				if ( $rf->getFileName() === realpath( $module_file ) ) {
					t338_check( 0 === strpos( $fn, 'sagnis_multilingual_' ), "Module function {$fn} uses sagnis_multilingual_ prefix" );
				}
			}
			break;
		}

		case 'rest_register': {
			$spec = array(
				1 => array( 'locale' => 'en_US', 'site_group' => 'default' ),
				2 => array( 'locale' => 'de_DE', 'site_group' => 'default' ),
				3 => array( 'locale' => 'fr_FR', 'site_group' => 'brand-b' ),
			);
			t338_setup_world( $spec, 1 );

			// Seed some cache so rest_api_init reset is observable.
			$c = &sagnis_multilingual_rest_cache_storage();
			$c['items'][1][999] = array( array( 'blog_id' => 2, 'post_id' => 1, 'locale' => 'de_DE', 'url' => 'https://x', 'status' => 'publish' ) );
			do_action( 'rest_api_init' );
			t338_check( array() === sagnis_multilingual_rest_cache_storage()['items'], 'rest_api_init resets static REST cache' );

			t338_check( 2 === count( t338_get_rest_fields( 'post' ) ) && 2 === count( t338_get_rest_fields( 'page' ) ) && 2 === count( t338_get_rest_fields() ), 'Two fields registered on each default linkable post type (post, page only)' );
			foreach ( array( 'post', 'page' ) as $pt ) {
				foreach ( array( 'sagnis_language', 'sagnis_translations' ) as $fname ) {
					$def = t338_get_rest_fields( $pt )[ $fname ] ?? null;
					t338_check( is_array( $def ), "Field {$fname} registered for {$pt}" );
					t338_check( is_string( $def['get_callback'] ) && function_exists( $def['get_callback'] ), "{$fname} uses callable string get_callback for {$pt}" );
					t338_check( null === $def['update_callback'], "{$fname} has null update_callback in real core register_rest_field storage (read-only) for {$pt}" );
					$s = $def['schema'];
					t338_check( 'object' === $s['type'], "{$fname} schema type is object" );
					t338_check( true === $s['readonly'], "{$fname} schema readonly is true" );
					t338_check( array( 'view', 'edit' ) === $s['context'], "{$fname} schema context is view and edit" );
					t338_check( is_string( $s['description'] ) && '' !== $s['description'], "{$fname} schema description non-empty string literal" );
					if ( 'sagnis_language' === $fname ) {
						t338_check( array( 'locale', 'site_group' ) === $s['required'], 'sagnis_language required keys exact' );
						t338_check( array( 'type' => 'string' ) === $s['properties']['locale'] && array( 'type' => 'string' ) === $s['properties']['site_group'], 'sagnis_language properties types string' );
					} else {
						t338_check( isset( $s['additionalProperties']['type'] ) && 'object' === $s['additionalProperties']['type'], 'sagnis_translations additionalProperties type object' );
						t338_check( array( 'blog_id', 'post_id', 'url', 'status' ) === $s['additionalProperties']['required'], 'sagnis_translations additionalProperties required exact' );
						t338_check( 'integer' === $s['additionalProperties']['properties']['blog_id']['type'] && 'integer' === $s['additionalProperties']['properties']['post_id']['type'], 'blog_id and post_id schema integer' );
						t338_check( 'string' === $s['additionalProperties']['properties']['url']['type'] && 'string' === $s['additionalProperties']['properties']['status']['type'], 'url and status schema string' );
					}
				}
			}

			$lang_schema = t338_get_rest_fields( 'post' )['sagnis_language']['schema'];
			$lang_cases  = array(
				array( 1, array( 'locale' => 'en_US', 'site_group' => 'default' ) ),
				array( 2, array( 'locale' => 'de_DE', 'site_group' => 'default' ) ),
				array( 3, array( 'locale' => 'fr_FR', 'site_group' => 'brand-b' ) ),
			);
			$GLOBALS['blog_options'][99]['WPLANG'] = 'fr_FR';
			$lang_cases[] = array( 99, array( 'locale' => 'fr_FR', 'site_group' => '' ) );
			$GLOBALS['blog_options'][98]['WPLANG'] = '';
			$lang_cases[] = array( 98, array( 'locale' => 'en_US', 'site_group' => '' ) );
			$GLOBALS['blog_options'][98]['WPLANG'] = false;
			$lang_cases[] = array( 98, array( 'locale' => 'en_US', 'site_group' => '' ) );
			$GLOBALS['blog_options'][97]['WPLANG'] = 'es_ES';
			$lang_cases[] = array( 97, array( 'locale' => 'es_ES', 'site_group' => '' ) );

			foreach ( $lang_cases as $case ) {
				$GLOBALS['current_blog_id'] = $case[0];
				$val = sagnis_multilingual_rest_get_language_field( array( 'id' => 1 ), 'sagnis_language', null );
				t338_check( $val === $case[1], 'sagnis_language exact shape on blog ' . $case[0] . ': ' . json_encode( $val ) );
				t338_check( array( 'locale', 'site_group' ) === array_keys( $val ), 'sagnis_language keys exact on blog ' . $case[0] );
				t338_check( true === rest_validate_value_from_schema( $val, $lang_schema, 'sagnis_language' ), 'sagnis_language passes real rest_validate_value_from_schema on blog ' . $case[0] );
				$json_decoded = json_decode( json_encode( array( 'sagnis_language' => $val ) ), false );
				t338_check( is_object( $json_decoded->sagnis_language ), 'sagnis_language serializes as JSON object' );
			}
			t338_check( is_wp_error( rest_validate_value_from_schema( array( 'locale' => 123, 'site_group' => 'default' ), $lang_schema, 'sagnis_language' ) ), 'Validator negative check rejects non-string locale (validator genuinely active)' );
			t338_check( is_wp_error( rest_validate_value_from_schema( array( 'site_group' => 'default' ), $lang_schema, 'sagnis_language' ) ), 'Validator negative check rejects missing required locale' );

			// Custom linkable post type via filter + enabled=false filter.
			t338_reset_rest_fields_global();
			add_filter( 'sagnis.multilingual_linkable_post_types', 't338_filter_add_book_post_type', 10, 1 );
			sagnis_multilingual_register_rest_fields();
			t338_check( isset( t338_get_rest_fields( 'book' )['sagnis_language'] ) && isset( t338_get_rest_fields( 'book' )['sagnis_translations'] ), 'Custom linkable post type book receives both fields' );
			t338_check( 3 === count( t338_get_rest_fields() ) && 2 === count( t338_get_rest_fields( 'book' ) ), '3 post types have 2 fields each with 3 linkable types' );

			t338_reset_rest_fields_global();
			add_filter( 'sagnis.multilingual_rest_fields_enabled', 't338_filter_disable_rest_fields', 10, 1 );
			sagnis_multilingual_register_rest_fields();
			t338_check( array() === t338_get_rest_fields(), 'sagnis.multilingual_rest_fields_enabled=false skips all register_rest_field calls (zero fields in global)' );
			t338_check( $GLOBALS['enabled_filter_seen'] === array( true ), 'Filter receives default boolean true' );
			break;
		}

		case 'rest_fields': {
			$spec = array(
				1 => array( 'locale' => 'en_US', 'site_group' => 'default' ),
				2 => array( 'locale' => 'de_DE', 'site_group' => 'default' ),
				3 => array( 'locale' => 'fr_FR', 'site_group' => 'default' ),
				4 => array( 'locale' => 'fr_FR', 'site_group' => 'brand-b' ),
				5 => array( 'locale' => 'lt_LT', 'site_group' => 'default' ),
			);
			t338_setup_world( $spec, 1 );

			$u1 = '11111111-1111-4111-8111-111111111111';
			$u2 = '22222222-2222-4222-8222-222222222222';
			$ua = '33333333-3333-4333-8333-333333333333';
			$ub = '44444444-4444-4444-8444-444444444444';

			// Cluster U1: publish on blogs 1, 2, 3; draft on blog 5; rogue row same UUID in brand-b on blog 4.
			t338_seed_post( 1, 10, 'post', 'publish' );
			t338_seed_post( 2, 20, 'post', 'publish' );
			t338_seed_post( 3, 30, 'post', 'publish' );
			t338_seed_post( 5, 50, 'post', 'draft' );
			t338_seed_post( 4, 40, 'post', 'publish' );
			t338_seed_link( $u1, 'default', 1, 10 );
			t338_seed_link( $u1, 'default', 2, 20 );
			t338_seed_link( $u1, 'default', 3, 30 );
			t338_seed_link( $u1, 'default', 5, 50 );
			t338_seed_link( $u1, 'brand-b', 4, 40 ); // Rogue cross-group UUID reuse row.

			// Cluster U2: only non-published siblings.
			t338_seed_post( 1, 11, 'post', 'publish' );
			t338_seed_post( 2, 21, 'post', 'draft' );
			t338_seed_post( 3, 31, 'post', 'trash' );
			t338_seed_post( 5, 51, 'post', 'pending' );
			t338_seed_link( $u2, 'default', 1, 11 );
			t338_seed_link( $u2, 'default', 2, 21 );
			t338_seed_link( $u2, 'default', 3, 31 );
			t338_seed_link( $u2, 'default', 5, 51 );

			// Unlinked post 12.
			t338_seed_post( 1, 12, 'post', 'publish' );

			// Same numeric post ID 55 on blogs 1 & 2 in different clusters (switch_blog cache bleed check).
			t338_seed_post( 1, 55, 'post', 'publish' );
			t338_seed_post( 2, 66, 'post', 'publish' );
			t338_seed_post( 2, 55, 'post', 'publish' );
			t338_seed_post( 1, 88, 'post', 'publish' );
			t338_seed_link( $ua, 'default', 1, 55 );
			t338_seed_link( $ua, 'default', 2, 66 );
			t338_seed_link( $ub, 'default', 2, 55 );
			t338_seed_link( $ub, 'default', 1, 88 );

			$GLOBALS['current_blog_id'] = 1;
			$map10 = sagnis_multilingual_rest_get_translations_field( array( 'id' => 10 ), 'sagnis_translations', null );
			t338_check( is_array( $map10 ), 'Non-empty translations returns array map' );
			t338_check( array( 'de_DE', 'fr_FR' ) === array_keys( $map10 ), 'Map keys are published sibling locales only in expected order: ' . json_encode( array_keys( $map10 ) ) );
			t338_check( $map10['de_DE'] === array( 'blog_id' => 2, 'post_id' => 20, 'url' => 'https://example.test/de/p-20/', 'status' => 'publish' ), 'de_DE sibling entry exact shape and absolute /de/ URL' );
			t338_check( $map10['fr_FR'] === array( 'blog_id' => 3, 'post_id' => 30, 'url' => 'https://example.test/fr/p-30/', 'status' => 'publish' ), 'fr_FR sibling from default group (not brand-b blog 4 p40) wins cleanly' );
			t338_check( ! isset( $map10['lt_LT'] ), 'Draft counterpart on blog 5 omitted from REST map' );
			t338_check( ! isset( $map10['en_US'] ), 'Self locale en_US excluded from sibling map' );
			$tr_schema = t338_get_rest_fields( 'post' )['sagnis_translations']['schema'] ?? null;
			if ( ! is_array( $tr_schema ) ) {
				sagnis_multilingual_register_rest_fields();
				$tr_schema = t338_get_rest_fields( 'post' )['sagnis_translations']['schema'];
			}
			t338_check( true === rest_validate_value_from_schema( $map10, $tr_schema, 'sagnis_translations' ), 'Non-empty sagnis_translations map passes real rest_validate_value_from_schema' );
			$decoded10 = json_decode( json_encode( array( 'sagnis_translations' => $map10 ) ), false );
			t338_check( is_object( $decoded10->sagnis_translations ) && ! is_array( $decoded10->sagnis_translations ), 'Decoded non-empty sagnis_translations is stdClass object, never array' );
			t338_check( is_object( $decoded10->sagnis_translations->de_DE ) && $decoded10->sagnis_translations->de_DE->post_id === 20 && is_int( $decoded10->sagnis_translations->de_DE->blog_id ), 'JSON decoded entry fields have exact object/int types' );

			// Negative schema check on malformed entry.
			$bad_map = array( 'de_DE' => array( 'blog_id' => 'two', 'post_id' => 20, 'url' => 'https://x', 'status' => 'publish' ) );
			t338_check( is_wp_error( rest_validate_value_from_schema( $bad_map, $tr_schema, 'sagnis_translations' ) ), 'Non-integer blog_id fails real schema validation' );

			// Post 11 with only draft/trash/pending siblings and post 12 unlinked must serialize to {}.
			foreach ( array( 11, 12 ) as $empty_pid ) {
				$val = sagnis_multilingual_rest_get_translations_field( array( 'id' => $empty_pid ), 'sagnis_translations', null );
				t338_check( $val instanceof stdClass, "Post {$empty_pid} empty result is stdClass instance" );
				t338_check( '{}' === json_encode( $val ), "Post {$empty_pid} json_encode is exact '{}' string (never '[]')" );
				$lang = sagnis_multilingual_rest_get_language_field( array( 'id' => $empty_pid ), 'sagnis_language', null );
				$body = json_encode( array( 'id' => $empty_pid, 'sagnis_language' => $lang, 'sagnis_translations' => $val ) );
				t338_check( false !== strpos( $body, '"sagnis_translations":{}' ), "Full REST JSON body for post {$empty_pid} contains literal \"sagnis_translations\":{}" );
				t338_check( false === strpos( $body, '"sagnis_translations":[]' ), "Full REST JSON body for post {$empty_pid} never contains [] for translations" );
				$decoded = json_decode( $body, false );
				t338_check( is_object( $decoded->sagnis_translations ) && is_object( $decoded->sagnis_language ), "json_decode(..., false) yields stdClass for both fields on post {$empty_pid}" );
				t338_check( true === rest_validate_value_from_schema( $val, $tr_schema, 'sagnis_translations' ), "Empty stdClass passes real rest_validate_value_from_schema for post {$empty_pid}" );
			}

			// Blog 2 perspective: includes en_US and fr_FR, excludes self de_DE.
			$GLOBALS['current_blog_id'] = 2;
			sagnis_multilingual_reset_rest_cache();
			$map20 = sagnis_multilingual_rest_get_translations_field( array( 'id' => 20 ), 'sagnis_translations', null );
			t338_check( isset( $map20['en_US'] ) && $map20['en_US']['blog_id'] === 1 && $map20['en_US']['post_id'] === 10, 'Blog 2 perspective sees English blog 1 post 10' );
			t338_check( isset( $map20['fr_FR'] ) && $map20['fr_FR']['post_id'] === 30, 'Blog 2 perspective sees French blog 3 post 30' );
			t338_check( ! isset( $map20['de_DE'] ), 'Blog 2 perspective excludes own locale de_DE' );

			// Status transition draft removes from field; republish restores.
			$GLOBALS['current_blog_id'] = 1;
			t338_set_post_status( 2, 20, 'draft' );
			sagnis_multilingual_reset_rest_cache();
			$map_after_draft = sagnis_multilingual_rest_get_translations_field( array( 'id' => 10 ), 'sagnis_translations', null );
			t338_check( ! isset( $map_after_draft['de_DE'] ) && isset( $map_after_draft['fr_FR'] ), 'Drafted German sibling omitted after cache reset' );
			t338_set_post_status( 2, 20, 'publish' );
			sagnis_multilingual_reset_rest_cache();
			$map_after_pub = sagnis_multilingual_rest_get_translations_field( array( 'id' => 10 ), 'sagnis_translations', null );
			t338_check( isset( $map_after_pub['de_DE'] ), 'Republished German sibling appears again' );

			// Single-item fallback caches result: first call queries DB, repeat call runs 0 SQL queries.
			sagnis_multilingual_reset_rest_cache();
			$q0 = $wpdb->num_queries;
			$first = sagnis_multilingual_rest_get_translations_field( array( 'id' => 10 ), 'sagnis_translations', null );
			$q1 = $wpdb->num_queries;
			$second = sagnis_multilingual_rest_get_translations_field( array( 'id' => 10 ), 'sagnis_translations', null );
			$q2 = $wpdb->num_queries;
			t338_check( $q1 > $q0, 'Unprimed single-item fallback executes DB queries' );
			t338_check( $q2 === $q1, 'Memoized single-item repeat callback executes 0 SQL queries' );
			t338_check( $first === $second, 'Memoized fallback result identical across calls' );

			// switch_blog cache isolation with same post ID 55 on blog 1 and blog 2.
			sagnis_multilingual_reset_rest_cache();
			switch_to_blog( 1 );
			$on_blog1_55 = sagnis_multilingual_rest_get_translations_field( array( 'id' => 55 ), 'sagnis_translations', null );
			t338_check( isset( $on_blog1_55['de_DE'] ) && $on_blog1_55['de_DE']['post_id'] === 66 && ! isset( $on_blog1_55['en_US'] ), 'Blog 1 post 55 returns German sibling 66' );
			$cb = &sagnis_multilingual_rest_cache_storage();
			t338_check( isset( $cb['items'][1][55] ), 'Cache populated for blog 1 post 55' );
			switch_to_blog( 2 ); // Fires switch_blog action -> cache reset.
			t338_check( array() === sagnis_multilingual_rest_cache_storage()['items'], 'switch_blog to blog 2 resets cached items completely' );
			$on_blog2_55 = sagnis_multilingual_rest_get_translations_field( array( 'id' => 55 ), 'sagnis_translations', null );
			t338_check( isset( $on_blog2_55['en_US'] ) && $on_blog2_55['en_US']['blog_id'] === 1 && $on_blog2_55['en_US']['post_id'] === 88 && ! isset( $on_blog2_55['de_DE'] ), 'Blog 2 post 55 after switch returns its own English sibling (never blog 1 cached German map)' );
			restore_current_blog();
			t338_check( 1 === get_current_blog_id(), 'restore_current_blog restored blog 1' );
			break;
		}

		case 'rest_priming': {
			$spec = array(
				1 => array( 'locale' => 'en_US', 'site_group' => 'default' ),
				2 => array( 'locale' => 'de_DE', 'site_group' => 'default' ),
				3 => array( 'locale' => 'fr_FR', 'site_group' => 'default' ),
			);
			t338_setup_world( $spec, 1 );

			for ( $i = 0; $i < 20; ++$i ) {
				$p1 = 1000 + $i;
				$p2 = 2000 + $i;
				$p3 = 3000 + $i;
				$u  = sprintf( '55000000-0000-4000-8000-%012d', $i );
				t338_seed_post( 1, $p1, 'post', 'publish' );
				t338_seed_post( 2, $p2, 'post', 5 === $i ? 'draft' : 'publish' ); // Item i=5 has draft German counterpart.
				t338_seed_post( 3, $p3, 'post', 'publish' );
				t338_seed_link( $u, 'default', 1, $p1 );
				t338_seed_link( $u, 'default', 2, $p2 );
				t338_seed_link( $u, 'default', 3, $p3 );
			}
			// Two unlinked blog 1 posts.
			t338_seed_post( 1, 1500, 'post', 'publish' );
			t338_seed_post( 1, 1501, 'post', 'publish' );

			$count_link_queries = static function () use ( $wpdb ) {
				$cnt = 0;
				foreach ( $wpdb->query_log as $q ) {
					if ( false !== strpos( $q, 'sagnis_translation_links' ) ) {
						++$cnt;
					}
				}
				return $cnt;
			};

			$measure = static function ( array $pids ) use ( $wpdb, $count_link_queries ) {
				sagnis_multilingual_reset_rest_cache();
				$uc = &sagnis_multilingual_url_cache_storage();
				$uc = array();
				$GLOBALS['switch_calls']   = 0;
				$GLOBALS['switch_targets'] = array();
				$wpdb->num_queries         = 0;
				$wpdb->query_log           = array();

				$posts = array_map( static function ( $pid ) { return (object) array( 'ID' => $pid ); }, $pids );
				$query = new T338_Query_Stub();
				$query->main = true;

				$returned = apply_filters( 'the_posts', $posts, $query );
				$link_q   = $count_link_queries();
				$total_prime_q = $wpdb->num_queries;
				$prime_switches = $GLOBALS['switch_calls'];
				$switch_targets = array_count_values( $GLOBALS['switch_targets'] );

				// Now run per-item REST field callbacks on cold query/switch counters.
				$wpdb->num_queries         = 0;
				$wpdb->query_log           = array();
				$GLOBALS['switch_calls']   = 0;
				$maps = array();
				foreach ( $pids as $pid ) {
					$maps[ $pid ] = sagnis_multilingual_rest_get_translations_field( array( 'id' => $pid ), 'sagnis_translations', null );
				}
				$cb_queries  = $wpdb->num_queries;
				$cb_switches = $GLOBALS['switch_calls'];

				return array( $returned, $link_q, $total_prime_q, $prime_switches, $switch_targets, $cb_queries, $cb_switches, $maps );
			};

			$ids_2  = array( 1000, 1001 );
			$ids_20 = range( 1000, 1019 );

			list( $ret2, $lq2, $pq2, $sw2, $st2, $cbq2, $cbs2, $maps2 ) = $measure( $ids_2 );
			t338_check( 2 === count( $ret2 ) && $ret2[0]->ID === 1000, 'the_posts returns posts array unchanged for 2 items' );
			t338_check( 0 === $cbq2, 'Field callbacks after priming execute 0 SQL queries for 2 items' );
			t338_check( 0 === $cbs2, 'Field callbacks after priming execute 0 blog switches for 2 items' );
			t338_check( isset( $maps2[1000]['de_DE'], $maps2[1000]['fr_FR'] ) && $maps2[1000]['de_DE']['post_id'] === 2000 && $maps2[1000]['fr_FR']['post_id'] === 3000, 'Primed 2-item results contain exact sibling post IDs' );
			t338_check( 'https://example.test/de/p-2000/' === $maps2[1000]['de_DE']['url'] && 'https://example.test/fr/p-3000/' === $maps2[1000]['fr_FR']['url'], 'Primed URLs resolved via batch URL helper match exact absolute permalinks' );

			list( $ret20, $lq20, $pq20, $sw20, $st20, $cbq20, $cbs20, $maps20 ) = $measure( $ids_20 );
			t338_check( 20 === count( $ret20 ), 'the_posts returns 20 items unchanged' );
			t338_check( $lq20 === $lq2, "Link-table SQL count constant independent of page size (2 items: {$lq2}, 20 items: {$lq20})" );
			t338_check( $lq20 <= 2, 'Link-table SQL during priming bounded to <= 2 constant batch queries' );
			t338_check( $pq20 === $pq2, "Total priming SQL query count constant independent of 2 vs 20 items ({$pq2} vs {$pq20})" );
			t338_check( 0 === $cbq20, 'Field callbacks after priming execute 0 SQL queries for 20 items (N+1-free)' );
			t338_check( 0 === $cbs20, 'Field callbacks after priming execute 0 switch_to_blog calls for 20 items' );
			t338_check( $sw20 <= 2, "Priming switched blogs at most once per target blog ({$sw20} switches for 2 target blogs)" );
			t338_check( ( $st20[2] ?? 0 ) <= 1 && ( $st20[3] ?? 0 ) <= 1, 'At most 1 switch to blog 2 and at most 1 switch to blog 3 during whole-page priming' );
			t338_check( ( $st20[2] ?? 0 ) >= 1, 'Priming actually switched to blog 2 once to resolve cold permalinks' );

			for ( $i = 0; $i < 20; ++$i ) {
				$pid = 1000 + $i;
				$m   = $maps20[ $pid ];
				if ( 5 === $i ) {
					t338_check( ! isset( $m['de_DE'] ) && isset( $m['fr_FR'] ) && $m['fr_FR']['post_id'] === 3005, "Primed item {$pid} excludes draft German counterpart and includes published French" );
				} else {
					t338_check(
						isset( $m['de_DE'], $m['fr_FR'] )
						&& $m['de_DE'] === array( 'blog_id' => 2, 'post_id' => 2000 + $i, 'url' => 'https://example.test/de/p-' . ( 2000 + $i ) . '/', 'status' => 'publish' )
						&& $m['fr_FR']['post_id'] === 3000 + $i,
						"Primed item {$pid} map has exact sibling IDs, URLs, status and locale keys"
					);
				}
			}

			// Unlinked posts primed to empty map: cached so callbacks run 0 SQL and return stdClass '{}'.
			$u_info = $measure( array( 1500, 1501 ) );
			t338_check( 0 === $u_info[5] && 0 === $u_info[6], 'Unlinked primed posts callbacks run 0 SQL and 0 switches' );
			foreach ( $u_info[7] as $m ) {
				t338_check( $m instanceof stdClass && '{}' === json_encode( $m ), 'Primed unlinked post serializes to {}' );
			}
			// Mixed primed page: already-cached entries skipped on second the_posts pass with 0 SQL queries.
			apply_filters( 'the_posts', array( (object) array( 'ID' => 1000 ), (object) array( 'ID' => 1002 ) ), new T338_Query_Stub() );
			$before_repeat = $wpdb->num_queries;
			$mixed_posts = array( (object) array( 'ID' => 1000 ), (object) array( 'ID' => 1002 ) );
			apply_filters( 'the_posts', $mixed_posts, new T338_Query_Stub() );
			t338_check( $wpdb->num_queries === $before_repeat, 'Second the_posts pass for already-primed IDs runs 0 SQL queries' );

			// Secondary query (is_main_query() false) must not prime.
			sagnis_multilingual_reset_rest_cache();
			$qsec = new T338_Query_Stub();
			$qsec->main = false;
			$before_sec = $wpdb->num_queries;
			apply_filters( 'the_posts', array( (object) array( 'ID' => 1000 ) ), $qsec );
			t338_check( array() === sagnis_multilingual_rest_cache_storage()['items'], 'Secondary query is_main_query=false does NOT prime cache' );
			t338_check( $wpdb->num_queries === $before_sec, 'Skipped secondary priming runs 0 SQL queries' );
			// Fallback field callback still works after skipped priming.
			$fallback_map = sagnis_multilingual_rest_get_translations_field( array( 'id' => 1000 ), 'sagnis_translations', null );
			t338_check( isset( $fallback_map['de_DE'] ) && $fallback_map['de_DE']['post_id'] === 2000, 'Field callback fallback lookup works after skipped secondary priming' );

			// Array-shaped posts with 'id' key supported; empty/non-array posts and invalid entries safe.
			sagnis_multilingual_reset_rest_cache();
			$arr_posts = array( array( 'id' => 1002 ) );
			apply_filters( 'the_posts', $arr_posts, new T338_Query_Stub() );
			$arr_map = sagnis_multilingual_rest_get_translations_field( array( 'id' => 1002 ), 'sagnis_translations', null );
			t338_check( isset( $arr_map['de_DE'] ) && $arr_map['de_DE']['post_id'] === 2002, 'Array posts with id key primed correctly' );
			$before_junk = $wpdb->num_queries;
			t338_check( array() === apply_filters( 'the_posts', array(), new T338_Query_Stub() ), 'Empty posts array returned unchanged' );
			t338_check( 'str' === apply_filters( 'the_posts', 'str', new T338_Query_Stub() ), 'Non-array posts value returned unchanged' );
			$junk = array( (object) array( 'title' => 'no id' ) );
			t338_check( $junk === apply_filters( 'the_posts', $junk, new T338_Query_Stub() ), 'Posts without IDs returned unchanged without warnings' );
			t338_check( $wpdb->num_queries === $before_junk, 'Junk/empty the_posts inputs run 0 SQL queries' );

			// Object wp_query without is_main_query method still primes safely.
			sagnis_multilingual_reset_rest_cache();
			apply_filters( 'the_posts', array( (object) array( 'ID' => 1003 ) ), new T338_No_Main_Query_Stub() );
			t338_check( isset( sagnis_multilingual_rest_cache_storage()['items'][1][1003] ), 'WP_Query-like object without is_main_query method still primes safely' );
			break;
		}

		case 'rest_nonrest': {
			$spec = array(
				1 => array( 'locale' => 'en_US', 'site_group' => 'default' ),
				2 => array( 'locale' => 'de_DE', 'site_group' => 'default' ),
			);
			t338_setup_world( $spec, 1 );
			t338_seed_post( 1, 10, 'post', 'publish' );
			t338_seed_post( 2, 20, 'post', 'publish' );
			$u = '66666666-6666-4666-8666-666666666666';
			t338_seed_link( $u, 'default', 1, 10 );
			t338_seed_link( $u, 'default', 2, 20 );

			t338_check( ! defined( 'REST_REQUEST' ), 'REST_REQUEST constant not defined in non-REST child' );
			$wpdb->num_queries = 0;
			$posts = array( (object) array( 'ID' => 10 ) );
			$ret = apply_filters( 'the_posts', $posts, new T338_Query_Stub() );
			t338_check( $ret === $posts, 'Non-REST the_posts returns posts unchanged' );
			t338_check( 0 === $wpdb->num_queries, 'Non-REST front-end the_posts priming performs 0 SQL queries (zero overhead)' );
			t338_check( array() === sagnis_multilingual_rest_cache_storage()['items'], 'Non-REST the_posts leaves REST cache empty' );
			break;
		}

		case 'wxr_pure': {
			$spec = array(
				1 => array( 'locale' => 'en_US', 'site_group' => 'default' ),
				2 => array( 'locale' => 'de_DE', 'site_group' => 'default' ),
				3 => array( 'locale' => 'fr_FR', 'site_group' => 'default' ),
				4 => array( 'locale' => 'it_IT', 'site_group' => 'group-a' ),
				5 => array( 'locale' => 'es_ES', 'site_group' => 'group-b' ),
				6 => array( 'locale' => 'pt_BR', 'site_group' => 'group-b' ),
			);
			t338_setup_world( $spec, 1 );

			// 1. Non-registry blog 99 left completely untouched (including postmeta and link rows).
			t338_setup_world( $spec, 99 );
			t338_seed_post( 99, 9001, 'post', 'publish' );
			t338_set_raw_meta( 99, 9001, '  raw-untouched-value  ' );
			$rows_before = count( t338_links_rows() );
			$sum99 = sagnis_multilingual_reconcile_wxr_groups( array( 9001 => 'not-a-uuid' ) );
			t338_check( array( 'posts_linked' => 0, 'skipped_collisions' => 0, 'mirror_cleaned' => 0 ) === $sum99, 'Non-registry blog returns zero summary' );
			t338_check( $rows_before === count( t338_links_rows() ), 'Non-registry blog link row count unchanged' );
			t338_check( array( '  raw-untouched-value  ' ) === t338_get_meta_values( 99, 9001 ), 'Non-registry blog raw postmeta left byte-identical untouched' );

			// Empty input map on registered blog: 0 summary and 0 SQL queries.
			$GLOBALS['current_blog_id'] = 1;
			$wpdb->num_queries = 0;
			$sum_empty = sagnis_multilingual_reconcile_wxr_groups( array() );
			t338_check( array( 'posts_linked' => 0, 'skipped_collisions' => 0, 'mirror_cleaned' => 0 ) === $sum_empty, 'Empty input map returns zero summary' );
			t338_check( 0 === $wpdb->num_queries, 'Empty input map short-circuits with 0 SQL queries' );

			// 2. Sequential upload 1 & 2 in same group preserving original UUID.
			$u = '11111111-2222-4333-8444-555555555555';
			$u_upper = strtoupper( $u );
			t338_setup_world( $spec, 1 );
			t338_seed_post( 1, 101, 'post', 'publish' );
			t338_seed_post( 2, 201, 'post', 'publish' );
			t338_set_raw_meta( 1, 101, '  ' . $u_upper . '  ' ); // Simulate importer add_post_meta raw value.

			$r1 = sagnis_multilingual_reconcile_wxr_groups( array( 101 => $u_upper ) );
			t338_check( array( 'posts_linked' => 1, 'skipped_collisions' => 0, 'mirror_cleaned' => 0 ) === $r1, 'Upload 1 summary exact (1 linked)' );
			$rows1 = t338_links_rows();
			t338_check( 1 === count( $rows1 ), 'Upload 1 creates exactly 1 link table row' );
			t338_check( $u === (string) $rows1[0]->group_uuid && 'default' === (string) $rows1[0]->site_group && 1 === (int) $rows1[0]->blog_id && 101 === (int) $rows1[0]->post_id, 'Upload 1 row preserves original lowercase UUID and default group on blog 1' );
			t338_check( array( $u ) === t338_get_meta_values( 1, 101 ), 'Post 101 mirror postmeta normalized to exact lowercase UUID (1 row)' );
			t338_check( array() === sagnis_multilingual_get_translations( 1, 101 ), 'After upload 1 get_translations returns [] (singleton inert, 0 siblings)' );
			t338_check( array() === t338_mirror_invariant_errors( array( 1, 2 ) ), 'Mirror 1:1 invariant holds after upload 1' );

			$GLOBALS['current_blog_id'] = 2;
			$r2 = sagnis_multilingual_reconcile_wxr_groups( array( 201 => $u ) );
			t338_check( array( 'posts_linked' => 1, 'skipped_collisions' => 0, 'mirror_cleaned' => 0 ) === $r2, 'Upload 2 summary exact (1 linked)' );
			t338_check( 2 === count( t338_links_rows( "group_uuid = '{$u}'" ) ), 'Cluster U now has exactly 2 link rows' );
			$t1 = sagnis_multilingual_get_translations( 1, 101 );
			t338_check( 1 === count( $t1 ) && isset( $t1[2] ) && $t1[2]['post_id'] === 201 && 'de_DE' === $t1[2]['locale'] && 'publish' === $t1[2]['status'], 'Blog 1 get_translations finds German sibling 201' );
			$t2 = sagnis_multilingual_get_translations( 2, 201 );
			t338_check( 1 === count( $t2 ) && isset( $t2[1] ) && $t2[1]['post_id'] === 101 && 'en_US' === $t2[1]['locale'], 'Blog 2 get_translations finds English sibling 101' );
			t338_check( array() === t338_mirror_invariant_errors( array( 1, 2 ) ), 'Mirror 1:1 invariant holds after upload 2' );

			// Idempotent re-run on blog 1 for already-linked post 101.
			$GLOBALS['current_blog_id'] = 1;
			$rid = sagnis_multilingual_reconcile_wxr_groups( array( 101 => $u ) );
			t338_check( 1 === $rid['posts_linked'] && 2 === count( t338_links_rows( "group_uuid = '{$u}'" ) ), 'Re-running same reconcile is idempotent (counted once per input post, no duplicate rows)' );

			// 3. Cross-group UUID collision -> deterministic remap; run 2 joins run 1 cluster in group-b.
			$v  = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
			$col_spec = $spec;
			t338_setup_world( $col_spec, 4 );
			t338_seed_post( 4, 40, 'post', 'publish' );
			t338_seed_post( 5, 50, 'post', 'publish' );
			t338_seed_post( 6, 60, 'post', 'publish' );
			t338_seed_link( $v, 'group-a', 4, 40 );

			$GLOBALS['current_blog_id'] = 5;
			$cr1 = sagnis_multilingual_reconcile_wxr_groups( array( 50 => $v ) );
			$map_link_row = sagnis_multilingual_get_post_link_row( 5, 50 );
			$mapped = is_array( $map_link_row ) ? (string) $map_link_row['group_uuid'] : '';
			t338_check( 1 === $cr1['posts_linked'] && 0 === $cr1['skipped_collisions'], 'Cross-group collision run 1 links post 50 into remapped cluster' );
			t338_check( '' !== $mapped && $mapped !== $v, 'Remapped target UUID differs from original cross-group UUID V' );
			t338_check( wp_is_uuid( $mapped ) && wp_is_uuid( $mapped, 4 ), 'Remapped UUID passes both wp_is_uuid($m) and wp_is_uuid($m, 4)' );
			$expected_mapped = sagnis_multilingual_resolve_wxr_target_uuid( $v, 'group-b', array( $v => array( 'group-a' ) ) );
			t338_check( $mapped === $expected_mapped, 'Remap formula matches documented md5/network/group/raw derivation' );
			t338_check( array( $mapped ) === t338_get_meta_values( 5, 50 ), 'Run 1 remapped post mirror matches remapped UUID (1 row)' );
			t338_check( 1 === count( t338_links_rows( "group_uuid = '{$v}'" ) ), 'Original group-a cluster V still has exactly 1 row' );
			t338_check( array( $v ) === t338_get_meta_values( 4, 40 ), 'Original group-a post 40 mirror untouched' );

			// Simulate second separate upload run on blog 6 in same group-b with same raw V.
			$GLOBALS['current_blog_id'] = 6;
			$cr2 = sagnis_multilingual_reconcile_wxr_groups( array( 60 => $v ) );
			$map2_row = sagnis_multilingual_get_post_link_row( 6, 60 );
			t338_check( 1 === $cr2['posts_linked'] && is_array( $map2_row ) && $map2_row['group_uuid'] === $mapped, 'Run 2 in separate call remaps to identical deterministic UUID string' );
			$t5 = sagnis_multilingual_get_translations( 5, 50 );
			t338_check( 1 === count( $t5 ) && isset( $t5[6] ) && $t5[6]['post_id'] === 60, 'Remapped posts on blogs 5 and 6 find each other' );
			$t4 = sagnis_multilingual_get_translations( 4, 40 );
			t338_check( array() === $t4, 'Original group-a singleton remains isolated (0 translations, never linked across groups)' );
			t338_check( array() === t338_mirror_invariant_errors( array( 4, 5, 6 ) ), 'Mirror 1:1 invariant holds across cross-group remap runs' );
			$GLOBALS['t338_extra']['remapped_v'] = $mapped;

			// Network ID participates in remap salt.
			$GLOBALS['network_id'] = 2;
			$mapped_net2 = sagnis_multilingual_resolve_wxr_target_uuid( $v, 'group-b', array() );
			t338_check( $mapped_net2 !== $mapped && wp_is_uuid( $mapped_net2, 4 ), 'Different network_id produces different valid v4 remap UUID' );
			$GLOBALS['network_id'] = 1;

			// 4. Invalid non-UUID raw: same blog slot conflict in single run, different blogs join across runs.
			t338_setup_world( $col_spec, 5 );
			t338_seed_post( 5, 51, 'post', 'publish' );
			t338_seed_post( 5, 52, 'post', 'publish' );
			t338_seed_post( 6, 61, 'post', 'publish' );
			t338_set_raw_meta( 5, 51, 'not-a-uuid' );
			t338_set_raw_meta( 5, 52, 'not-a-uuid' );
			t338_set_raw_meta( 6, 61, 'not-a-uuid' );

			$inv1 = sagnis_multilingual_reconcile_wxr_groups( array( 52 => 'not-a-uuid', 51 => 'not-a-uuid' ) );
			$inv_row51 = sagnis_multilingual_get_post_link_row( 5, 51 );
			$inv_map = is_array( $inv_row51 ) ? (string) $inv_row51['group_uuid'] : '';
			t338_check( 1 === $inv1['posts_linked'] && 1 === $inv1['skipped_collisions'], 'Two posts with same invalid raw on same blog: first (sorted ID 51) linked, second slot-skipped' );
			t338_check( wp_is_uuid( $inv_map, 4 ) && 'not-a-uuid' !== $inv_map, 'Invalid raw mapped to deterministic valid v4 UUID' );
			t338_check( array() === t338_get_meta_values( 5, 52 ), 'Skipped second post on same blog has its invalid mirror meta removed' );
			t338_check( array( $inv_map ) === t338_get_meta_values( 5, 51 ), 'First post mirror normalized to mapped UUID' );

			$GLOBALS['current_blog_id'] = 6;
			$inv2 = sagnis_multilingual_reconcile_wxr_groups( array( 61 => 'not-a-uuid' ) );
			$inv_row61 = sagnis_multilingual_get_post_link_row( 6, 61 );
			t338_check( 1 === $inv2['posts_linked'] && is_array( $inv_row61 ) && $inv_row61['group_uuid'] === $inv_map, 'Different blog in separate run with same invalid raw maps to identical target UUID and links together' );
			$t5inv = sagnis_multilingual_get_translations( 5, 51 );
			t338_check( 1 === count( $t5inv ) && isset( $t5inv[6] ) && $t5inv[6]['post_id'] === 61, 'Posts with invalid raw on blogs 5 and 6 now linked as translations' );
			t338_check( array() === t338_mirror_invariant_errors( array( 5, 6 ) ), 'Mirror 1:1 invariant holds for invalid raw reconciliation' );
			$GLOBALS['t338_extra']['invalid_mapped'] = $inv_map;

			// 5. Occupied (group_uuid, blog_id) slot skip: existing link + mirror untouched, skipped mirror removed.
			t338_setup_world( $spec, 1 );
			$u2 = '22222222-3333-4444-8555-666666666666';
			t338_seed_post( 1, 110, 'post', 'publish' );
			t338_seed_post( 1, 111, 'post', 'publish' );
			t338_seed_link( $u2, 'default', 1, 110 );
			t338_set_raw_meta( 1, 111, $u2 ); // Raw mirror written by importer before reconcile.
			$skip_sum = sagnis_multilingual_reconcile_wxr_groups( array( 111 => $u2 ) );
			t338_check( array( 'posts_linked' => 0, 'skipped_collisions' => 1, 'mirror_cleaned' => 0 ) === $skip_sum, 'Occupied slot skip summary exact (skipped_collisions=1, mirror_cleaned=0)' );
			t338_check( null === sagnis_multilingual_get_post_link_row( 1, 111 ), 'Skipped post 111 got no link row' );
			t338_check( array() === t338_get_meta_values( 1, 111 ), 'Skipped post 111 raw postmeta mirror removed cleanly' );
			$exist_row = sagnis_multilingual_get_post_link_row( 1, 110 );
			t338_check( is_array( $exist_row ) && $exist_row['group_uuid'] === $u2 && array( $u2 ) === t338_get_meta_values( 1, 110 ), 'Pre-existing post 110 link row and mirror unchanged' );
			t338_check( array() === t338_mirror_invariant_errors( array( 1 ) ), 'Mirror 1:1 invariant holds after occupied slot skip' );

			// 6. Already linked to a different cluster -> leave row and matching mirror untouched.
			$u_other = '99999999-9999-4999-8999-999999999999';
			t338_seed_post( 1, 130, 'post', 'publish' );
			t338_seed_link( $u_other, 'default', 1, 130 );
			$other_sum = sagnis_multilingual_reconcile_wxr_groups( array( 130 => $u ) );
			t338_check( 1 === $other_sum['skipped_collisions'] && 0 === $other_sum['posts_linked'], 'Already-linked-to-other-cluster post counted in skipped_collisions' );
			$r130 = sagnis_multilingual_get_post_link_row( 1, 130 );
			t338_check( is_array( $r130 ) && $r130['group_uuid'] === $u_other && array( $u_other ) === t338_get_meta_values( 1, 130 ), 'Existing link row and its matching mirror left intact when post already linked elsewhere' );
			t338_check( array() === t338_mirror_invariant_errors( array( 1 ) ), 'Mirror 1:1 invariant holds after already-linked-other-cluster skip' );

			// 6b. Already linked to target cluster but importer wrote duplicate/stale postmeta -> mirror repaired.
			t338_seed_post( 1, 131, 'post', 'publish' );
			t338_seed_link( $u, 'default', 1, 131 );
			t338_set_raw_meta( 1, 131, $u_other ); // Extra stale raw meta row left by importer.
			$repair_sum = sagnis_multilingual_reconcile_wxr_groups( array( 131 => $u ) );
			t338_check( 1 === $repair_sum['posts_linked'] && array( $u ) === t338_get_meta_values( 1, 131 ), 'Already-linked target cluster syncs mirror back to canonical single value' );
			t338_check( array() === t338_mirror_invariant_errors( array( 1 ) ), 'Mirror 1:1 invariant holds after mirror repair' );

			// 6c. Already-linked to OTHER cluster with conflicting raw mirror appended -> link row kept, mirror repaired to link row UUID.
			$u_c3 = '33333333-3333-4333-8333-333333333333';
			t338_seed_post( 1, 132, 'post', 'publish' );
			t338_seed_link( $u_c3, 'default', 1, 132 );
			t338_set_raw_meta( 1, 132, $u ); // Importer appended foreign cluster UUID to postmeta.
			$conf_sum = sagnis_multilingual_reconcile_wxr_groups( array( 132 => $u ) );
			$r132 = sagnis_multilingual_get_post_link_row( 1, 132 );
			t338_check( is_array( $r132 ) && $r132['group_uuid'] === $u_c3 && array( $u_c3 ) === t338_get_meta_values( 1, 132 ), 'Cross-cluster collision repairs duplicate/foreign mirror rows back to authoritative link row UUID' );
			t338_check( 1 === $conf_sum['skipped_collisions'] && array() === t338_mirror_invariant_errors( array( 1 ) ), 'Collision repair mirror 1:1 invariant holds with skipped_collisions=1' );

			// 6d. wp_import_post_meta filter intercepts string+non-string mirror rows before add_post_meta and detaches on import_end.
			t338_seed_post( 1, 133, 'attachment', 'publish' );
			sagnis_multilingual_on_wxr_import_start();
			$raw_meta_rows = array(
				array( 'key' => '_sagnis_translation_group', 'value' => $u ),
				array( 'key' => '_sagnis_translation_group', 'value' => 'a:1:{i:0;s:3:"bad";}' ),
				array( 'key' => 'custom_field', 'value' => 'keep-me' ),
			);
			$filtered_meta = apply_filters( 'wp_import_post_meta', $raw_meta_rows, 133, array() );
			$left_keys = array();
			foreach ( $filtered_meta as $fm ) { $left_keys[] = $fm['key']; }
			t338_check( array( 'custom_field' ) === $left_keys, 'wp_import_post_meta filter strips all _sagnis_translation_group rows while keeping other meta' );
			if ( function_exists( 'add_post_meta' ) ) {
				foreach ( $filtered_meta as $fm ) { add_post_meta( 133, $fm['key'], $fm['value'] ); }
			}
			t338_check( array() === t338_get_meta_values( 1, 133 ), 'Importer loop over filtered meta writes zero raw mirror rows to DB before reconcile' );
			sagnis_multilingual_on_wxr_import_end();
			$after_meta = apply_filters( 'wp_import_post_meta', array( array( 'key' => '_sagnis_translation_group', 'value' => 'x' ) ), 133, array() );
			t338_check( 1 === count( $after_meta ) && array() === t338_get_meta_values( 1, 133 ) && array() === t338_mirror_invariant_errors( array( 1 ) ), 'wp_import_post_meta filter detached after import_end and mirror invariant holds' );

			// 7. Non-linkable post types mirror cleaned + missing IDs skipped safely.
			t338_seed_post( 1, 140, 'attachment', 'publish' );
			t338_seed_post( 1, 141, 'revision', 'inherit' );
			t338_set_raw_meta( 1, 140, $u );
			t338_set_raw_meta( 1, 141, $u );
			$nl_sum = sagnis_multilingual_reconcile_wxr_groups( array( 140 => $u, 141 => $u, 999991 => $u, 0 => $u ) );
			t338_check( array( 'posts_linked' => 0, 'skipped_collisions' => 0, 'mirror_cleaned' => 2 ) === $nl_sum, 'Non-linkable post types cleaned mirror count=2; nonexistent/invalid IDs ignored' );
			t338_check( array() === t338_get_meta_values( 1, 140 ) && array() === t338_get_meta_values( 1, 141 ), 'Non-linkable mirror postmeta rows removed' );
			t338_check( null === sagnis_multilingual_get_post_link_row( 1, 140 ) && null === sagnis_multilingual_get_post_link_row( 1, 999991 ), 'No link rows created for non-linkable or nonexistent posts' );
			t338_check( array() === t338_mirror_invariant_errors( array( 1 ) ), 'Mirror 1:1 invariant holds after non-linkable cleanup' );

			// 8. Link service WP_Error race path: blog slot occupied between pre-check and link primitive call.
			$u_race = '77777777-7777-4777-8777-777777777777';
			t338_seed_post( 2, 70, 'post', 'publish' );
			t338_seed_post( 1, 170, 'post', 'publish' );
			t338_seed_post( 1, 190, 'post', 'publish' );
			t338_seed_link( $u_race, 'default', 2, 70 );
			t338_set_raw_meta( 1, 170, $u_race );
			// Simulate concurrent admin linking post 190 into same cluster on blog 1 right after DISTINCT group pre-check.
			$wpdb->on_distinct_group_select = static function () use ( $u_race ) {
				t338_seed_link( $u_race, 'default', 1, 190 );
			};
			$race_sum = sagnis_multilingual_reconcile_wxr_groups( array( 170 => $u_race ) );
			t338_check( 1 === $race_sum['skipped_collisions'] && 0 === $race_sum['posts_linked'], 'Link service WP_Error race (blog slot already_in_cluster) handled as skipped_collisions' );
			t338_check( null === sagnis_multilingual_get_post_link_row( 1, 170 ) && array() === t338_get_meta_values( 1, 170 ), 'Race-failed link post has neither link row nor leftover mirror' );
			$race_existing = sagnis_multilingual_get_post_link_row( 1, 190 );
			t338_check( is_array( $race_existing ) && $race_existing['group_uuid'] === $u_race && array( $u_race ) === t338_get_meta_values( 1, 190 ), 'Concurrently inserted competing link row and its mirror preserved untouched' );
			t338_check( array() === t338_mirror_invariant_errors( array( 1, 2 ) ), 'Mirror 1:1 invariant holds after link service WP_Error race path' );

			// 9. before_delete_post integration unlinks cleanly after WXR import reconciliation.
			$u_del = '88888888-8888-4888-8888-888888888888';
			t338_seed_post( 1, 180, 'post', 'publish' );
			sagnis_multilingual_reconcile_wxr_groups( array( 180 => $u_del ) );
			t338_check( is_array( sagnis_multilingual_get_post_link_row( 1, 180 ) ), 'Post 180 linked via reconcile before delete hook' );
			do_action( 'before_delete_post', 180 );
			t338_check( null === sagnis_multilingual_get_post_link_row( 1, 180 ) && array() === t338_get_meta_values( 1, 180 ), 'before_delete_post removes link row and mirror after WXR reconcile' );
			t338_check( array() === t338_mirror_invariant_errors( array( 1 ) ), 'Mirror 1:1 invariant holds after delete hook' );
			break;
		}

		case 'wxr_remap_repeat': {
			// Fresh independent PHP process recomputing cross-group remap from clean state.
			$spec = array(
				1 => array( 'locale' => 'en_US', 'site_group' => 'default' ),
				4 => array( 'locale' => 'it_IT', 'site_group' => 'group-a' ),
				5 => array( 'locale' => 'es_ES', 'site_group' => 'group-b' ),
			);
			t338_setup_world( $spec, 5 );
			t338_seed_post( 4, 40, 'post', 'publish' );
			t338_seed_post( 5, 50, 'post', 'publish' );
			$v = 'aaaaaaaa-bbbb-4ccc-8ddd-eeeeeeeeeeee';
			t338_seed_link( $v, 'group-a', 4, 40 );
			$res = sagnis_multilingual_reconcile_wxr_groups( array( 50 => $v ) );
			t338_check( 1 === $res['posts_linked'], 'Fresh process remap run links post' );
			$row = sagnis_multilingual_get_post_link_row( 5, 50 );
			$GLOBALS['t338_extra']['remapped_v'] = is_array( $row ) ? $row['group_uuid'] : '';
			$res_i = sagnis_multilingual_reconcile_wxr_groups( array( 50 => $v ) );
			t338_check( 1 === $res_i['posts_linked'] && $res_i['skipped_collisions'] === 0, 'Repeat reconcile in fresh process is idempotent for already-linked post' );
			break;
		}

		case 'wxr_invalid_repeat': {
			$spec = array(
				1 => array( 'locale' => 'en_US', 'site_group' => 'default' ),
				5 => array( 'locale' => 'es_ES', 'site_group' => 'group-b' ),
			);
			t338_setup_world( $spec, 5 );
			t338_seed_post( 5, 51, 'post', 'publish' );
			$GLOBALS['current_blog_id'] = 5;
			$res = sagnis_multilingual_reconcile_wxr_groups( array( 51 => 'not-a-uuid' ) );
			t338_check( 1 === $res['posts_linked'], 'Fresh invalid raw remap run links post' );
			$row = sagnis_multilingual_get_post_link_row( 5, 51 );
			$GLOBALS['t338_extra']['invalid_mapped'] = is_array( $row ) ? $row['group_uuid'] : '';
			break;
		}

		case 'wxr_hooks': {
			$spec = array(
				1 => array( 'locale' => 'en_US', 'site_group' => 'default' ),
				2 => array( 'locale' => 'de_DE', 'site_group' => 'default' ),
			);
			t338_setup_world( $spec, 1 );
			$GLOBALS['is_admin_ctx'] = true;
			$GLOBALS['user_id']      = 7;
			$GLOBALS['user_caps']    = array( 'import' => true, 'manage_options' => true );
			$GLOBALS['site_options']['sagnis_translation_schema_version'] = 1;

			$u = '31313131-3131-4131-8131-313131313131';
			t338_seed_post( 1, 401, 'post', 'publish' );
			t338_seed_post( 1, 402, 'attachment', 'inherit' );
			t338_seed_post( 1, 403, 'post', 'publish' );

			// Simulate WP Importer writing add_post_meta then firing import_post_meta.
			ob_start();
			do_action( 'import_start' );
			t338_set_raw_meta( 1, 401, '  ' . strtoupper( $u ) . '  ' );
			do_action( 'import_post_meta', 401, '_sagnis_translation_group', '  ' . strtoupper( $u ) . '  ' );
			do_action( 'import_post_meta', 401, '_thumbnail_id', '88' );
			do_action( 'import_post_meta', 401, 'title', 'Post title meta' );
			do_action( 'import_post_meta', 401, '_sagnis_translation_group', 12345 ); // Non-string ignored.
			do_action( 'import_post_meta', 401, '_sagnis_translation_group', array( 'bad' ) ); // Array ignored.

			t338_set_raw_meta( 1, 402, $u );
			do_action( 'import_post_meta', 402, '_sagnis_translation_group', $u );

			do_action( 'import_end' );
			$hook_echo = ob_get_clean();

			t338_check( '' === $hook_echo, 'import_start/import_post_meta/import_end callbacks echo exactly zero bytes' );
			$key = 'sagnis_multilingual_wxr_summary_7';
			t338_check( isset( $GLOBALS['transients'][ $key ] ) && is_array( $GLOBALS['transients'][ $key ] ), 'Summary transient stored under user-specific key' );
			$tr = $GLOBALS['transients'][ $key ];
			t338_check( array( 'posts_linked', 'skipped_collisions', 'mirror_cleaned' ) === array_keys( $tr ), 'Summary transient has exact 3 expected keys' );
			foreach ( $tr as $k => $v ) {
				t338_check( is_int( $v ), "Summary transient field {$k} is integer" );
			}
			t338_check( array( 'posts_linked' => 1, 'skipped_collisions' => 0, 'mirror_cleaned' => 1 ) === $tr, 'Hook import summary counts exact (1 post linked, 1 attachment mirror cleaned)' );
			t338_check( $GLOBALS['transient_set_calls'][0][1] === 300, 'Summary transient TTL is 5 minutes (300s)' );
			$ws = &sagnis_multilingual_wxr_state_storage();
			t338_check( false === $ws['active'] && array() === $ws['collected'], 'WXR collector flag reset to false and collected map empty after import_end' );

			$linked_row = sagnis_multilingual_get_post_link_row( 1, 401 );
			t338_check( is_array( $linked_row ) && $linked_row['group_uuid'] === $u && array( $u ) === t338_get_meta_values( 1, 401 ), 'Import hook linked post 401 into trimmed lowercase original UUID cluster' );
			t338_check( array() === t338_get_meta_values( 1, 402 ) && null === sagnis_multilingual_get_post_link_row( 1, 402 ), 'Non-linkable attachment mirror cleaned via import_end reconcile' );

			// Meta arriving after import_end (no active import) must not leak into next import.
			t338_seed_post( 1, 405, 'post', 'publish' );
			t338_set_raw_meta( 1, 405, '99999999-aaaa-4bbb-8ccc-dddddddddddd' );
			do_action( 'import_post_meta', 405, '_sagnis_translation_group', '99999999-aaaa-4bbb-8ccc-dddddddddddd' );
			t338_check( array() === $ws['collected'], 'import_post_meta outside active import ignored (no post-import leakage)' );

			// import_end without import_start returns early and leaves existing transient alone.
			ob_start();
			do_action( 'import_end' );
			$orphan_end_echo = ob_get_clean();
			t338_check( '' === $orphan_end_echo && get_transient( $key ) === $tr, 'import_end without import_start is a no-op and echoes nothing' );

			// New clean import start resets map (collected leftovers cleared) and empty run overwrites summary with zeros.
			$links_count_before = count( t338_links_rows() );
			ob_start();
			do_action( 'import_start' );
			t338_check( array() === $ws['collected'] && true === $ws['active'], 'import_start resets collected map and sets active=true' );
			do_action( 'import_end' );
			$empty_end_echo = ob_get_clean();
			t338_check( '' === $empty_end_echo, 'Empty second import hooks echo nothing' );
			t338_check( array( 'posts_linked' => 0, 'skipped_collisions' => 0, 'mirror_cleaned' => 0 ) === get_transient( $key ), 'Second empty import writes fresh zero summary (old collected data did not leak)' );
			t338_check( count( t338_links_rows() ) === $links_count_before, 'Link table row count unchanged by empty second import' );

			// User ID 0 skips transient store cleanly while reconciliation still runs.
			$GLOBALS['user_id'] = 0;
			t338_seed_post( 1, 410, 'post', 'publish' );
			$u410 = '51515151-5151-4151-8151-515151515151';
			do_action( 'import_start' );
			t338_set_raw_meta( 1, 410, $u410 );
			do_action( 'import_post_meta', 410, '_sagnis_translation_group', $u410 );
			do_action( 'import_end' );
			t338_check( ! isset( $GLOBALS['transients']['sagnis_multilingual_wxr_summary_0'] ), 'No transient stored when current user ID is 0' );
			t338_check( is_array( sagnis_multilingual_get_post_link_row( 1, 410 ) ), 'Reconciliation still runs and links posts when user ID is 0' );

			// One-time admin notice behavior.
			$GLOBALS['user_id']     = 7;
			$GLOBALS['pagenow']     = 'import.php';
			$GLOBALS['screen_base'] = 'import';

			// Wrong screen: transient preserved, zero output.
			$GLOBALS['screen_base'] = 'edit';
			$GLOBALS['pagenow']     = 'edit.php';
			set_transient( $key, array( 'posts_linked' => 4, 'skipped_collisions' => 2, 'mirror_cleaned' => 1 ), 300 );
			$out_wrong = t338_capture( static function () { do_action( 'admin_notices' ); } );
			t338_check( '' === $out_wrong, 'Summary notice prints nothing on non-import admin screen' );
			t338_check( false !== get_transient( $key ), 'Transient not deleted when shown on wrong screen' );

			// Correct screen base 'import': prints once and deletes transient.
			$GLOBALS['screen_base'] = 'import';
			$out_once = t338_capture( static function () { do_action( 'admin_notices' ); } );
			t338_check( false !== strpos( $out_once, '<div class="notice notice-info is-dismissible"><p>' ), 'Summary notice has expected info notice wrapper' );
			t338_check( false !== strpos( $out_once, '4 posts linked, 2 skipped due to existing slots, 1 link mirrors cleaned.' ), 'Summary notice contains escaped integer counts sentence' );
			t338_check( false === get_transient( $key ), 'Transient deleted immediately after read' );
			$out_twice = t338_capture( static function () { do_action( 'admin_notices' ); } );
			t338_check( '' === $out_twice, 'Summary notice renders only once (second render empty)' );

			// Fallback via $pagenow when get_current_screen returns null; also manage_options cap fallback.
			$GLOBALS['screen_base'] = null;
			$GLOBALS['pagenow']     = 'import.php';
			$GLOBALS['user_caps']   = array( 'manage_options' => true );
			set_transient( $key, array( 'posts_linked' => 1, 'skipped_collisions' => 0, 'mirror_cleaned' => 0 ), 300 );
			$out_pagenow = t338_capture( static function () { do_action( 'admin_notices' ); } );
			t338_check( false !== strpos( $out_pagenow, '1 posts linked, 0 skipped' ), 'Notice renders via pagenow=import.php fallback with manage_options cap' );

			// Capability check: neither import nor manage_options -> no render, transient kept.
			$GLOBALS['user_caps'] = array();
			set_transient( $key, array( 'posts_linked' => 1, 'skipped_collisions' => 0, 'mirror_cleaned' => 0 ), 300 );
			$out_nocap = t338_capture( static function () { do_action( 'admin_notices' ); } );
			t338_check( '' === $out_nocap && false !== get_transient( $key ), 'User without import/manage_options cap sees no notice and transient not consumed' );

			// XSS string values in transient cast to int -> zero script output.
			$GLOBALS['user_caps'] = array( 'import' => true );
			set_transient( $key, array( 'posts_linked' => '<script>alert(1)</script>', 'skipped_collisions' => 'abc', 'mirror_cleaned' => -3 ), 300 );
			$out_xss = t338_capture( static function () { do_action( 'admin_notices' ); } );
			t338_check( false === strpos( $out_xss, '<script>' ) && false !== strpos( $out_xss, '0 posts linked, 0 skipped due to existing slots, -3 link mirrors cleaned.' ), 'Notice casts transient counts to int preventing any HTML/script injection' );

			// Unregistered blog through full importer hooks leaves importer postmeta untouched.
			$GLOBALS['current_blog_id'] = 99;
			t338_seed_post( 99, 990, 'post', 'publish' );
			$u_raw = '64646464-6464-4464-8464-646464646464';
			ob_start();
			do_action( 'import_start' );
			t338_set_raw_meta( 99, 990, $u_raw );
			do_action( 'import_post_meta', 990, '_sagnis_translation_group', $u_raw );
			do_action( 'import_end' );
			$nonreg_echo = ob_get_clean();
			t338_check( '' === $nonreg_echo, 'Non-registry blog importer hooks echo zero bytes' );
			t338_check( array( $u_raw ) === t338_get_meta_values( 99, 990 ), 'Non-registry blog importer-written raw postmeta left completely untouched' );
			t338_check( null === sagnis_multilingual_get_post_link_row( 99, 990 ), 'Non-registry blog gets zero link rows' );
			break;
		}

		case 'plugin_notice': {
			t338_setup_world( array( 1 => array( 'locale' => 'en_US', 'site_group' => 'default' ) ), 1 );
			$GLOBALS['is_network_admin'] = true;
			$GLOBALS['user_caps']        = array( 'manage_network' => true );
			$_GET['page']                = 'sagnis-multilingual';

			// Negative contexts -> zero output.
			$GLOBALS['is_network_admin'] = false;
			t338_check( '' === t338_capture( 'sagnis_multilingual_render_plugin_conflict_notice' ), 'Notice hidden when is_network_admin() false' );

			$GLOBALS['is_network_admin'] = true;
			unset( $_GET['page'] );
			t338_check( '' === t338_capture( 'sagnis_multilingual_render_plugin_conflict_notice' ), 'Notice hidden when $_GET[page] missing' );

			$_GET['page'] = 'other-settings';
			t338_check( '' === t338_capture( 'sagnis_multilingual_render_plugin_conflict_notice' ), 'Notice hidden on other page slug' );

			$_GET['page'] = array( 'sagnis-multilingual' );
			t338_check( '' === t338_capture( 'sagnis_multilingual_render_plugin_conflict_notice' ), 'Array $_GET[page] handled safely with empty output' );
			t338_check( array() === $GLOBALS['php_warnings'], 'Array $_GET[page] triggered zero PHP warnings/notices' );

			$_GET['page'] = 'sagnis-multilingual';
			$GLOBALS['user_caps'] = array();
			t338_check( '' === t338_capture( 'sagnis_multilingual_render_plugin_conflict_notice' ), 'Notice hidden for user without manage_network capability' );
			$GLOBALS['user_caps'] = array( 'manage_network' => true );

			$wpdb->num_queries = 0;
			t338_check( '' === t338_capture( 'sagnis_multilingual_render_plugin_conflict_notice' ), 'Notice hidden when none of the 6 conflicting plugins active' );
			t338_check( 0 === $wpdb->num_queries, 'Plugin notice makes zero SQL queries when checking slugs' );

			// Each of the 6 slugs individually network-active or per-site active.
			$slugs = array(
				'polylang/polylang.php',
				'polylang-pro/polylang.php',
				'sitepress-multilingual-cms/sitepress.php',
				'weglot/weglot.php',
				'translatepress-multilingual/index.php',
				'gtranslate/gtranslate.php',
			);
			foreach ( $slugs as $idx => $slug ) {
				foreach ( array( 'network', 'site' ) as $scope ) {
					$GLOBALS['network_active_plugins'] = 'network' === $scope ? array( $slug ) : array();
					$GLOBALS['active_plugins_list']    = 'site' === $scope ? array( $slug ) : array();
					$ow_before = $GLOBALS['option_writes'];
					$out = t338_capture( 'sagnis_multilingual_render_plugin_conflict_notice' );
					t338_check( false !== strpos( $out, '<div class="notice notice-warning"><p>' ), "Notice warning div rendered for {$slug} ({$scope})" );
					t338_check( false !== strpos( $out, esc_html( $slug ) ), "Notice names plugin basename {$slug}" );
					t338_check( false !== strpos( $out, '<a href="' . esc_url( network_admin_url( 'plugins.php' ) ) . '">' ), "Notice contains escaped link to Network Admin plugins.php for {$slug}" );
					foreach ( $slugs as $other ) {
						if ( $other !== $slug ) {
							t338_check( false === strpos( $out, esc_html( $other ) ), "Inactive plugin {$other} not listed in notice for {$slug}" );
						}
					}
					t338_check( array() === $GLOBALS['deactivate_calls'], "deactivate_plugins never called for {$slug} ({$scope})" );
					t338_check( $GLOBALS['option_writes'] === $ow_before, "Zero option writes during plugin notice for {$slug} ({$scope})" );
				}
			}

			// Multiple plugins active -> all matched slugs listed once; non-active not listed.
			$GLOBALS['network_active_plugins'] = array( 'polylang/polylang.php', 'sitepress-multilingual-cms/sitepress.php' );
			$GLOBALS['active_plugins_list']    = array( 'weglot/weglot.php' );
			$out_multi = t338_capture( 'sagnis_multilingual_render_plugin_conflict_notice' );
			t338_check( false !== strpos( $out_multi, esc_html( implode( ', ', array( 'polylang/polylang.php', 'sitepress-multilingual-cms/sitepress.php', 'weglot/weglot.php' ) ) ) ), 'Multiple active plugins listed together in fixed candidate order' );
			t338_check( false === strpos( $out_multi, 'polylang-pro/polylang.php' ), 'Non-active polylang-pro not listed in multi notice' );
			t338_check( array() === $GLOBALS['deactivate_calls'], 'deactivate_plugins still never called after all notice renders' );
			t338_check( array() === $GLOBALS['php_warnings'], 'Zero PHP warnings across all plugin notice cases' );
			break;
		}

		default:
			fwrite( STDERR, "Unknown mode: {$mode}\n" );
			exit( 2 );
	}

	if ( ! empty( $GLOBALS['php_warnings'] ) ) {
		fwrite( STDERR, "FAIL [{$mode}]: unexpected PHP warnings/notices captured: " . json_encode( $GLOBALS['php_warnings'] ) . "\n" );
		exit( 1 );
	}

	echo "\n===T338JSON===\n" . json_encode( array( 'assertions' => (int) $GLOBALS['t338_assertions'], 'extra' => $GLOBALS['t338_extra'] ) );
	exit( 0 );
}

// Parent orchestrator.
$modes = array(
	'hooks_load',
	'rest_register',
	'rest_fields',
	'rest_priming',
	'rest_nonrest',
	'wxr_pure',
	'wxr_remap_repeat',
	'wxr_invalid_repeat',
	'wxr_hooks',
	'plugin_notice',
);

$total  = 0;
$extras = array();
$check  = static function ( $cond, $msg ) use ( &$total ) {
	++$total;
	if ( ! $cond ) {
		fwrite( STDERR, "FAIL (parent): {$msg}\n" );
		exit( 1 );
	}
};

foreach ( $modes as $mode ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --mode=' . escapeshellarg( $mode ) . ' 2>&1';
	exec( $cmd, $lines, $rc );
	$out    = implode( "\n", $lines );
	$marker = '===T338JSON===';
	$pos    = strrpos( $out, $marker );
	$parsed = false !== $pos ? json_decode( trim( substr( $out, $pos + strlen( $marker ) ) ), true ) : null;
	if ( 0 !== $rc || ! is_array( $parsed ) || ! isset( $parsed['assertions'] ) ) {
		fwrite( STDERR, "FAIL: child mode {$mode} failed (exit {$rc}):\n{$out}\n" );
		exit( 1 );
	}
	$total += (int) $parsed['assertions'];
	$extras[ $mode ] = isset( $parsed['extra'] ) && is_array( $parsed['extra'] ) ? $parsed['extra'] : array();
}

// Cross-process remap determinism checks (independent PHP processes produce identical strings).
$check(
	isset( $extras['wxr_pure']['remapped_v'], $extras['wxr_remap_repeat']['remapped_v'] )
	&& is_string( $extras['wxr_pure']['remapped_v'] )
	&& '' !== $extras['wxr_pure']['remapped_v']
	&& $extras['wxr_pure']['remapped_v'] === $extras['wxr_remap_repeat']['remapped_v'],
	'Cross-group collision remap UUID is byte-identical across two completely separate PHP processes'
);
$check(
	isset( $extras['wxr_pure']['invalid_mapped'], $extras['wxr_invalid_repeat']['invalid_mapped'] )
	&& is_string( $extras['wxr_pure']['invalid_mapped'] )
	&& '' !== $extras['wxr_pure']['invalid_mapped']
	&& $extras['wxr_pure']['invalid_mapped'] === $extras['wxr_invalid_repeat']['invalid_mapped'],
	'Invalid raw value remap UUID is byte-identical across two completely separate PHP processes'
);

// Verify bootstrap.php require wiring position and WXR export core filter contract.
$boot = (string) file_get_contents( $root . '/src/wp-includes/sagnis/bootstrap.php' );
$m_req   = "require_once __DIR__ . '/multilingual.php';";
$mi_req  = "require_once __DIR__ . '/multilingual-integrations.php';";
$mr_req  = "require_once __DIR__ . '/multilingual-routing.php';";
$boot_order_ok = 1 === substr_count( $boot, $mi_req )
	&& 1 === substr_count( $boot, $mr_req )
	&& false !== strpos( $boot, $m_req )
	&& strpos( $boot, $mi_req ) > strpos( $boot, $m_req )
	&& strpos( $boot, $mr_req ) > strpos( $boot, $m_req );
$check( $boot_order_ok, 'bootstrap.php requires multilingual-integrations.php once after multilingual.php alongside multilingual-routing.php' );
$check( substr_count( $boot, "multilingual-integrations.php" ) === 1, 'bootstrap.php includes multilingual-integrations.php exactly once' );

$export_src = (string) file_get_contents( $root . '/src/wp-admin/includes/export.php' );
$check( false !== strpos( $export_src, "if ( '_edit_lock' === \$meta_key )" ), 'Core exporter wxr_filter_postmeta only skips _edit_lock (underscore _sagnis_translation_group exported)' );
$check( false !== strpos( $export_src, '<wp:postmeta>' ) && false !== strpos( $export_src, '<wp:meta_key>' ) && false !== strpos( $export_src, 'wxr_version' ), 'Core exporter emits standard WXR wp:wxr_version and wp:postmeta/wp:meta_key tags unchanged' );

// Verify pinned official importer metadata in harness once present (checked in CI/native runner).

// make-pot --check passes cleanly (plain literal strings only).
exec( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $root . '/tools/i18n/make-pot.php' ) . ' --check 2>&1', $pot_lines, $pot_rc );
$check( 0 === $pot_rc, 'tools/i18n/make-pot.php --check passes with no .pot changes: ' . implode( ' ', $pot_lines ) );

if ( $total < 280 ) {
	fwrite( STDERR, "FAIL: assertion count {$total} is below required 280 minimum\n" );
	exit( 1 );
}

echo "Sagnis issue #338 tests passed ({$total} assertions).\n";
exit( 0 );
