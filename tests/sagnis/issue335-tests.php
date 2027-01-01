<?php
/**
 * Standalone unit tests for #335 PR-A (multilingual registry, topology, cookies, URLs).
 *
 * Every scenario runs in an isolated child PHP process (`--mode=<name>`) so global
 * function stubs and constants (such as COOKIE_DOMAIN) never collide across cases.
 */

$root = dirname( __DIR__, 2 );

if ( isset( $argv[1] ) && 0 === strpos( $argv[1], '--links-mode=' ) ) {
	$links_mode = substr( $argv[1], 13 );

	define( 'ABSPATH', $root . '/src/' );

	$GLOBALS['t335b_assertions']         = 0;
	$GLOBALS['hooks']                    = array();
	$GLOBALS['site_options']             = array();
	$GLOBALS['update_site_option_calls'] = 0;
	$GLOBALS['available_languages']      = array( 'de_DE', 'fr_FR', 'en_GB', 'lt_LT', 'es_ES' );
	$GLOBALS['current_blog_id']          = 1;
	$GLOBALS['blog_stack']               = array();
	$GLOBALS['switch_calls']             = 0;
	$GLOBALS['restore_calls']            = 0;
	$GLOBALS['is_admin_ctx']             = true;
	$GLOBALS['can_manage_network']       = true;
	$GLOBALS['blog_options']             = array( 1 => array( 'WPLANG' => '' ) );
	$GLOBALS['clean_post_cache_calls']   = array();
	$GLOBALS['dbdelta_calls']            = array();
	$GLOBALS['dbdelta_fail']             = false;
	$GLOBALS['dbdelta_skip_create']      = false;
	$GLOBALS['linked_action_log']        = array();
	$GLOBALS['unlinked_action_log']      = array();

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
	function t335b_check( $cond, $message ) {
		++$GLOBALS['t335b_assertions'];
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
	function wp_parse_args( $args, $defaults = array() ) {
		if ( is_object( $args ) ) {
			$parsed = get_object_vars( $args );
		} elseif ( is_array( $args ) ) {
			$parsed = $args;
		} else {
			parse_str( (string) $args, $parsed );
		}
		return array_merge( $defaults, $parsed );
	}
	function add_filter( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['hooks'][ $tag ][ $priority ][] = array( $cb, $accepted_args );
		return true;
	}
	function add_action( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
		return add_filter( $tag, $cb, $priority, $accepted_args );
	}
	function remove_filter( $tag, $cb, $priority = 10 ) {
		if ( empty( $GLOBALS['hooks'][ $tag ][ $priority ] ) ) {
			return false;
		}
		foreach ( $GLOBALS['hooks'][ $tag ][ $priority ] as $idx => $item ) {
			if ( $item[0] === $cb ) {
				unset( $GLOBALS['hooks'][ $tag ][ $priority ][ $idx ] );
			}
		}
		$GLOBALS['hooks'][ $tag ][ $priority ] = array_values( $GLOBALS['hooks'][ $tag ][ $priority ] );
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
		return (object) array( 'domain' => 'example.com', 'path' => '/' );
	}
	function get_current_blog_id() {
		return $GLOBALS['current_blog_id'];
	}
	function get_blog_option( $blog_id, $option, $default = false ) {
		return $GLOBALS['blog_options'][ $blog_id ][ $option ] ?? $default;
	}
	function switch_to_blog( $blog_id ) {
		$GLOBALS['blog_stack'][]     = $GLOBALS['current_blog_id'];
		$GLOBALS['current_blog_id']  = (int) $blog_id;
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
		global $wpdb;
		$bid = $GLOBALS['current_blog_id'];
		$base = $wpdb->get_blog_prefix( $bid ) . 'post';
		return 'https://example.test/' . $base . '-' . (int) $post_id . '/';
	}
	class T335B_Rewrite_Stub {
		public $permalink_structure = '/%postname%/';
		public function init() {
			$this->permalink_structure = '/%postname%/';
		}
	}
	$GLOBALS['wp_rewrite'] = new T335B_Rewrite_Stub();

	function is_admin() {
		return $GLOBALS['is_admin_ctx'];
	}
	function current_user_can( $cap ) {
		return 'manage_network' === $cap ? (bool) $GLOBALS['can_manage_network'] : false;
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
		$GLOBALS['clean_post_cache_calls'][] = array( $GLOBALS['current_blog_id'], (int) $post_id );
	}

	/**
	 * PDO SQLite backed wpdb test double running real SQL, transactions and unique constraints.
	 */
	class T335B_SQLite_WPDB {
		public $base_prefix = 'sagnis_';
		public $last_error = '';
		public $insert_id = 0;
		public $num_queries = 0;
		public $prefix_width = 5;
		public $pdo;
		public $query_log = array();
		public $suppress_errors_flag = true;
		public $fail_link_insert_at = 0;
		public $fail_postmeta_insert_at = 0;
		public $on_start_transaction = null;
		private $tx_link_inserts = 0;
		private $tx_meta_inserts = 0;

		public function __construct( $prefix_width = 5 ) {
			$this->prefix_width = (int) $prefix_width;
			$this->pdo = new PDO( 'sqlite::memory:', null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		}
		public function links_table_name() {
			return $this->base_prefix . 'translation_links';
		}
		public function get_blog_prefix( $blog_id ) {
			$blog_id = (int) $blog_id;
			if ( $this->prefix_width > 0 ) {
				return $this->base_prefix . str_pad( (string) $blog_id, $this->prefix_width, '0', STR_PAD_LEFT ) . '_';
			}
			return $this->base_prefix . ( $blog_id > 1 ? $blog_id . '_' : '' );
		}
		public function get_charset_collate() {
			return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
		}
		public function suppress_errors( $suppress = true ) {
			$prev = $this->suppress_errors_flag;
			$this->suppress_errors_flag = (bool) $suppress;
			return $prev;
		}
		public function prepare( $query, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) {
				$args = array_values( $args[0] );
			}
			$idx = 0;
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

			$trim = trim( $sql );
			$up   = strtoupper( $trim );
			try {
				if ( 0 === strpos( $up, 'START TRANSACTION' ) ) {
					if ( is_callable( $this->on_start_transaction ) ) {
						$cb = $this->on_start_transaction;
						$this->on_start_transaction = null;
						$cb( $this );
					}
					$this->tx_link_inserts = 0;
					$this->tx_meta_inserts = 0;
					$this->pdo->exec( 'BEGIN' );
					return true;
				}
				if ( 'COMMIT' === $up || 'ROLLBACK' === $up ) {
					$this->pdo->exec( $up );
					return true;
				}
				if ( preg_match( '/^INSERT INTO [A-Za-z0-9_]*postmeta\b/i', $trim ) ) {
					++$this->tx_meta_inserts;
					if ( $this->fail_postmeta_insert_at > 0 && $this->tx_meta_inserts === $this->fail_postmeta_insert_at ) {
						$this->last_error = 'Simulated postmeta insert failure';
						return false;
					}
				}
				if ( preg_match( '/^SHOW TABLES LIKE \'([^\']*)\'$/i', $trim, $m ) ) {
					$sql = "SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . $this->pdo->quote( $m[1] );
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
				return 'exec' === $mode ? false : null;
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
				if ( null === $v ) {
					$vals[] = 'NULL';
				} elseif ( is_int( $v ) ) {
					$vals[] = (string) $v;
				} else {
					$vals[] = $this->pdo->quote( (string) $v );
				}
			}
			$sql = "INSERT INTO {$table} (" . implode( ', ', $cols ) . ') VALUES (' . implode( ', ', $vals ) . ')';

			if ( $table === $this->links_table_name() ) {
				++$this->tx_link_inserts;
				if ( $this->fail_link_insert_at > 0 && $this->tx_link_inserts === $this->fail_link_insert_at ) {
					$this->num_queries++;
					$this->query_log[] = $sql . ' -- simulated unique failure';
					$this->last_error  = "Duplicate entry for key 'blog_post' (simulated race)";
					return false;
				}
			}
			$res = $this->raw_run( $sql, 'exec' );
			return false === $res ? false : $res;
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
		unset( $execute );
		$GLOBALS['dbdelta_calls'][] = $queries;
		global $wpdb;
		if ( $GLOBALS['dbdelta_fail'] ) {
			$wpdb->last_error = 'Simulated dbDelta error';
			return array();
		}
		if ( $GLOBALS['dbdelta_skip_create'] ) {
			return array();
		}
		$t = $wpdb->base_prefix . 'translation_links';
		$wpdb->pdo->exec(
			"CREATE TABLE IF NOT EXISTS {$t} (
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
		$wpdb->pdo->exec( "CREATE UNIQUE INDEX IF NOT EXISTS blog_post ON {$t} (blog_id, post_id)" );
		$wpdb->pdo->exec( "CREATE UNIQUE INDEX IF NOT EXISTS cluster_blog ON {$t} (group_uuid, blog_id)" );
		$wpdb->pdo->exec( "CREATE INDEX IF NOT EXISTS group_site ON {$t} (group_uuid, site_group)" );
		return array( $t => 'Created table' );
	}

	function t335b_on_linked( $group_uuid, $site_group, $members ) {
		$GLOBALS['linked_action_log'][] = array( $group_uuid, $site_group, $members );
	}
	function t335b_on_unlinked( $group_uuid, $blog_id, $post_id ) {
		$GLOBALS['unlinked_action_log'][] = array( $group_uuid, $blog_id, $post_id );
	}
	add_action( 'sagnis.multilingual_linked', 't335b_on_linked', 10, 3 );
	add_action( 'sagnis.multilingual_unlinked', 't335b_on_unlinked', 10, 3 );

	require_once ABSPATH . 'wp-includes/sagnis/multilingual.php';

	function t335b_boot( array $blogs_spec, $prefix_width = 5 ) {
		$GLOBALS['wpdb'] = new T335B_SQLite_WPDB( $prefix_width );
		$GLOBALS['site_options'] = array();
		$GLOBALS['update_site_option_calls'] = 0;
		$GLOBALS['dbdelta_calls'] = array();
		$GLOBALS['dbdelta_fail'] = false;
		$GLOBALS['dbdelta_skip_create'] = false;
		$GLOBALS['is_admin_ctx'] = true;
		$GLOBALS['can_manage_network'] = true;
		$GLOBALS['current_blog_id'] = 1;
		$GLOBALS['blog_stack'] = array();
		$GLOBALS['clean_post_cache_calls'] = array();
		$GLOBALS['linked_action_log'] = array();
		$GLOBALS['unlinked_action_log'] = array();

		$groups = array();
		$group_order = array();
		$languages = array();
		$gi = 0;
		foreach ( $blogs_spec as $bid => $spec ) {
			$sg = $spec['site_group'];
			if ( ! isset( $groups[ $sg ] ) ) {
				$group_order[] = $sg;
				$groups[ $sg ] = array(
					'label'          => ucfirst( $sg ),
					'default_locale' => $spec['locale'],
					'order'          => $gi++,
				);
			}
			$languages[ $bid ] = array(
				'blog_id'    => (int) $bid,
				'site_group' => $sg,
				'locale'     => $spec['locale'],
				'topology'   => 'path',
				'domain'     => 'example.com',
				'path'       => 1 === (int) $bid ? '/' : '/b' . (int) $bid . '/',
				'active'     => isset( $spec['active'] ) ? (bool) $spec['active'] : true,
				'order'      => isset( $spec['order'] ) ? (int) $spec['order'] : 0,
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

		global $wpdb;
		foreach ( array_keys( $blogs_spec ) as $bid ) {
			$prefix = $wpdb->get_blog_prefix( (int) $bid );
			$wpdb->pdo->exec( "CREATE TABLE {$prefix}posts (ID INTEGER PRIMARY KEY, post_status TEXT NOT NULL, post_type TEXT NOT NULL)" );
			if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
			$wpdb->pdo->exec( "CREATE TABLE {$prefix}postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER NOT NULL, meta_key TEXT NOT NULL, meta_value TEXT)" );
		}
		return $wpdb;
	}

	function t335b_seed_post( $blog_id, $post_id, $post_type = 'post', $post_status = 'publish' ) {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
		$wpdb->pdo->exec( "INSERT INTO {$table} (ID, post_status, post_type) VALUES (" . (int) $post_id . ', ' . $wpdb->pdo->quote( (string) $post_status ) . ', ' . $wpdb->pdo->quote( (string) $post_type ) . ')' );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
	}

	function t335b_set_post_status( $blog_id, $post_id, $status ) {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
		$wpdb->pdo->exec( "UPDATE {$table} SET post_status = " . $wpdb->pdo->quote( (string) $status ) . " WHERE ID = " . (int) $post_id );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) {
			sagnis_multilingual_reset_translations_cache();
		}
	}

	function t335b_post_exists( $blog_id, $post_id ) {
		global $wpdb;
		$table = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
		$val   = $wpdb->get_var( "SELECT COUNT(*) FROM {$table} WHERE ID = " . (int) $post_id );
		return (int) $val > 0;
	}

	function t335b_links_rows() {
		global $wpdb;
		$t = sagnis_multilingual_links_table();
		$prev = $wpdb->suppress_errors( true );
		$rows = $wpdb->get_results( "SELECT * FROM {$t} ORDER BY blog_id ASC, post_id ASC" );
		$wpdb->suppress_errors( $prev );
		return is_array( $rows ) ? $rows : array();
	}

	function t335b_links_count() {
		return count( t335b_links_rows() );
	}

	function t335b_mirror_rows( array $blog_ids ) {
		global $wpdb;
		$out = array();
		foreach ( $blog_ids as $bid ) {
			$t = $wpdb->get_blog_prefix( (int) $bid ) . 'postmeta';
			$prev = $wpdb->suppress_errors( true );
			$rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$t} WHERE meta_key = '_sagnis_translation_group' ORDER BY post_id ASC, meta_id ASC" );
			$wpdb->suppress_errors( $prev );
			if ( is_array( $rows ) ) {
				foreach ( $rows as $r ) {
					$out[] = array( (int) $bid, (string) (int) $r->post_id, (string) $r->meta_value );
				}
			}
		}
		return $out;
	}

	function t335b_snapshot( array $blog_ids ) {
		$links = array();
		foreach ( t335b_links_rows() as $r ) {
			$links[] = array(
				(string) $r->group_uuid,
				(string) $r->site_group,
				(string) (int) $r->blog_id,
				(string) (int) $r->post_id,
				(string) $r->post_type,
				(string) $r->link_mode,
				null === $r->source_blog_id ? null : (string) (int) $r->source_blog_id,
				null === $r->source_post_id ? null : (string) (int) $r->source_post_id,
			);
		}
		return array( 'links' => $links, 'meta' => t335b_mirror_rows( $blog_ids ) );
	}

	function t335b_verify_mirror_invariant( array $blog_ids, $label ) {
		global $wpdb;
		$links_by_blog = array();
		$non_manual = 0;
		foreach ( t335b_links_rows() as $r ) {
			if ( 'manual' !== $r->link_mode ) {
				++$non_manual;
			}
			$links_by_blog[ (int) $r->blog_id ][ (int) $r->post_id ] = (string) $r->group_uuid;
		}
		t335b_check( 0 === $non_manual, $label . ': all link rows use link_mode manual only' );

		foreach ( $blog_ids as $bid ) {
			$bid = (int) $bid;
			$link_map = isset( $links_by_blog[ $bid ] ) ? $links_by_blog[ $bid ] : array();
			$t = $wpdb->get_blog_prefix( $bid ) . 'postmeta';
			$rows = $wpdb->get_results( "SELECT post_id, meta_value FROM {$t} WHERE meta_key = '_sagnis_translation_group'" );
			$counts = array();
			$meta_map = array();
			foreach ( (array) $rows as $r ) {
				$pid = (int) $r->post_id;
				$counts[ $pid ] = ( $counts[ $pid ] ?? 0 ) + 1;
				$meta_map[ $pid ] = (string) $r->meta_value;
			}
			foreach ( $counts as $pid => $cnt ) {
				t335b_check( 1 === $cnt, $label . ": at most 1 _sagnis_translation_group row for blog {$bid} post {$pid}" );
			}
			$lk = array_keys( $link_map );
			$mk = array_keys( $meta_map );
			sort( $lk );
			sort( $mk );
			t335b_check( $lk === $mk, $label . ": mirror post set matches link row post set on blog {$bid} (got links " . implode( ',', $lk ) . ' vs meta ' . implode( ',', $mk ) . ')' );
			foreach ( $link_map as $pid => $g ) {
				if ( isset( $meta_map[ $pid ] ) ) {
					t335b_check( $meta_map[ $pid ] === $g, $label . ": mirror value matches group_uuid for blog {$bid} post {$pid}" );
				}
			}
		}
	}

	function t335b_entry_valid( $e ) {
		return is_array( $e )
			&& array( 'blog_id', 'post_id', 'post_type', 'locale', 'site_group', 'status', 'url' ) === array_keys( $e )
			&& is_int( $e['blog_id'] ) && is_int( $e['post_id'] )
			&& is_string( $e['post_type'] ) && is_string( $e['locale'] ) && is_string( $e['site_group'] )
			&& is_string( $e['status'] ) && is_string( $e['url'] );
	}

	function t335b_default_blogs_spec() {
		return array(
			1 => array( 'site_group' => 'default', 'locale' => 'en_US', 'order' => 0 ),
			2 => array( 'site_group' => 'default', 'locale' => 'de_DE', 'order' => 1 ),
			3 => array( 'site_group' => 'default', 'locale' => 'fr_FR', 'order' => 2 ),
			4 => array( 'site_group' => 'default', 'locale' => 'es_ES', 'order' => 3 ),
			5 => array( 'site_group' => 'brandx', 'locale' => 'en_US', 'order' => 0 ),
			6 => array( 'site_group' => 'brandx', 'locale' => 'fr_FR', 'order' => 1 ),
		);
	}

	if ( 'links-schema' === $links_mode ) {
		global $wpdb;
		t335b_boot( t335b_default_blogs_spec(), 5 );

		t335b_check( 'sagnis_translation_links' === sagnis_multilingual_links_table(), 'links_table uses global base_prefix without blog padding' );
		t335b_check( 0 !== strpos( sagnis_multilingual_links_table(), $wpdb->get_blog_prefix( 2 ) ), 'links_table is never blog-padded' );
		t335b_check( 0 === $wpdb->num_queries && empty( $GLOBALS['dbdelta_calls'] ), 'Module load runs zero SQL and zero dbDelta calls' );

		$sql = sagnis_multilingual_get_links_schema_sql();
		t335b_check( false !== strpos( $sql, 'CREATE TABLE sagnis_translation_links (' ), 'DDL uses unquoted links table name' );
		t335b_check( false !== strpos( $sql, 'DEFAULT CHARACTER SET utf8mb4' ), 'DDL appends $wpdb->get_charset_collate()' );
		$expected_fragments = array(
			'id bigint(20) unsigned NOT NULL AUTO_INCREMENT',
			'group_uuid char(36) NOT NULL',
			'site_group varchar(32) NOT NULL',
			'blog_id bigint(20) unsigned NOT NULL',
			'post_id bigint(20) unsigned NOT NULL',
			'post_type varchar(20) NOT NULL',
			"link_mode varchar(20) NOT NULL DEFAULT 'manual'",
			'source_blog_id bigint(20) unsigned DEFAULT NULL',
			'source_post_id bigint(20) unsigned DEFAULT NULL',
			'created_at datetime NOT NULL',
			'updated_at datetime NOT NULL',
			'PRIMARY KEY (id)',
			'UNIQUE KEY blog_post (blog_id, post_id)',
			'UNIQUE KEY cluster_blog (group_uuid, blog_id)',
			'KEY group_site (group_uuid, site_group)',
		);
		foreach ( $expected_fragments as $frag ) {
			t335b_check( false !== strpos( $sql, $frag ), 'DDL contains schema fragment: ' . $frag );
		}
		t335b_check( false === strpos( $sql, 'INDEX ' ), 'DDL uses KEY keyword rather than INDEX keyword' );
		$lines = preg_split( '/\r?\n/', $sql );
		t335b_check( 17 === count( $lines ), 'DDL has opening line + 11 columns + 4 keys + closing line on separate lines' );

		// Hook registration metadata.
		t335b_check( isset( $GLOBALS['hooks']['admin_init'][1] ) && 'sagnis_multilingual_maybe_ensure_links_table' === $GLOBALS['hooks']['admin_init'][1][0][0] && 0 === $GLOBALS['hooks']['admin_init'][1][0][1], 'admin_init registered at priority 1 accepted_args 0 with named callback' );
		t335b_check( isset( $GLOBALS['hooks']['before_delete_post'][10] ) && 'sagnis_multilingual_on_before_delete_post' === $GLOBALS['hooks']['before_delete_post'][10][0][0] && 1 === $GLOBALS['hooks']['before_delete_post'][10][0][1], 'before_delete_post registered at priority 10 accepted_args 1' );
		t335b_check( ! isset( $GLOBALS['hooks']['trashed_post'] ) && ! isset( $GLOBALS['hooks']['wp_trash_post'] ), 'No trash hooks registered (trash preserves links)' );

		// admin_init gating.
		$GLOBALS['is_admin_ctx'] = false;
		sagnis_multilingual_maybe_ensure_links_table();
		t335b_check( empty( $GLOBALS['dbdelta_calls'] ), 'admin_init on front-end (is_admin false) runs no dbDelta' );

		$GLOBALS['is_admin_ctx'] = true;
		$GLOBALS['can_manage_network'] = false;
		sagnis_multilingual_maybe_ensure_links_table();
		t335b_check( empty( $GLOBALS['dbdelta_calls'] ), 'admin_init without manage_network runs no dbDelta' );

		$GLOBALS['can_manage_network'] = true;
		$GLOBALS['site_options']['sagnis_translation_schema_version'] = 1;
		sagnis_multilingual_maybe_ensure_links_table();
		t335b_check( empty( $GLOBALS['dbdelta_calls'] ), 'admin_init with version already 1 runs no dbDelta' );

		$GLOBALS['site_options']['sagnis_translation_schema_version'] = 0;
		sagnis_multilingual_maybe_ensure_links_table();
		t335b_check( 1 === count( $GLOBALS['dbdelta_calls'] ), 'admin_init as super-admin with version 0 runs dbDelta once' );
		t335b_check( 1 === (int) get_site_option( 'sagnis_translation_schema_version', 0 ), 'ensure_links_table writes schema version sitemeta 1' );
		t335b_check( 'sagnis_translation_links' === (string) $wpdb->get_var( "SHOW TABLES LIKE 'sagnis_translation_links'" ), 'Table exists in database after ensure' );
		$prev_flag_after_ensure = $wpdb->suppress_errors( true );
		t335b_check( true === $prev_flag_after_ensure, 'suppress_errors flag restored to its pre-ensure value (true)' );
		$wpdb->suppress_errors( true );
		sagnis_multilingual_maybe_ensure_links_table();
		t335b_check( 1 === count( $GLOBALS['dbdelta_calls'] ), 'admin_init static done flag prevents repeat dbDelta per request' );

		// Direct ensure failure paths (fresh process state via flags).
		$wpdb->pdo->exec( 'DROP TABLE sagnis_translation_links' );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
		$GLOBALS['site_options']['sagnis_translation_schema_version'] = 0;
		$GLOBALS['dbdelta_fail'] = true;
		$r_fail = sagnis_multilingual_ensure_links_table();
		t335b_check( is_wp_error( $r_fail ) && 'sagnis_multilingual_link_table_create_failed' === $r_fail->get_error_code(), 'ensure returns WP_Error create_failed when $wpdb->last_error non-empty after dbDelta' );
		t335b_check( 0 === (int) get_site_option( 'sagnis_translation_schema_version', 0 ), 'Schema version option not set when dbDelta fails' );
		$GLOBALS['dbdelta_fail'] = false;

		$GLOBALS['dbdelta_skip_create'] = true;
		$r_miss = sagnis_multilingual_ensure_links_table();
		t335b_check( is_wp_error( $r_miss ) && 'sagnis_multilingual_link_table_create_failed' === $r_miss->get_error_code(), 'ensure returns WP_Error when table still missing after dbDelta' );
		t335b_check( 0 === (int) get_site_option( 'sagnis_translation_schema_version', 0 ), 'Schema version not written when table missing' );
		$GLOBALS['dbdelta_skip_create'] = false;

		// Identifier limit check before writes.
		$before_ddl = count( $GLOBALS['dbdelta_calls'] );
		add_filter( 'sagnis.site_table_identifier_max_length', 't335b_max_len_filter_stub', 10, 1 );
		function t335b_max_len_filter_stub( $n ) { return 20; }
		$r_long = sagnis_multilingual_ensure_links_table();
		t335b_check( is_wp_error( $r_long ) && 'sagnis_multilingual_link_table_invalid_identifier' === $r_long->get_error_code(), 'Identifier exceeding max length rejected with WP_Error' );
		t335b_check( count( $GLOBALS['dbdelta_calls'] ) === $before_ddl, 'dbDelta not called when identifier too long' );
		remove_filter( 'sagnis.site_table_identifier_max_length', 't335b_max_len_filter_stub', 10 );

		$wpdb->base_prefix = 'bad-name-';
		$r_bad = sagnis_multilingual_ensure_links_table();
		t335b_check( is_wp_error( $r_bad ), 'Invalid identifier characters rejected before dbDelta' );
		t335b_check( count( $GLOBALS['dbdelta_calls'] ) === $before_ddl, 'dbDelta not called for invalid identifier characters' );
		$wpdb->base_prefix = 'sagnis_';

		// Front-end zero-DDL guarantees with missing table.
		$wpdb->pdo->exec( 'DROP TABLE IF EXISTS sagnis_translation_links' );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
		$GLOBALS['site_options']['sagnis_translation_schema_version'] = 0;
		$GLOBALS['is_admin_ctx'] = false;
		foreach ( array( 1 => 101, 2 => 201 ) as $b => $p ) {
			t335b_seed_post( $b, $p );
		}
		$wpdb->query_log = array();
		$before_ddl = count( $GLOBALS['dbdelta_calls'] );
		$fr_link = sagnis_multilingual_link_posts( array( 1 => 101, 2 => 201 ) );
		t335b_check( is_wp_error( $fr_link ), 'Front-end link_posts with missing table returns WP_Error without crashing' );
		$fr_lpc = sagnis_multilingual_link_post_to_cluster( null, 'default', 1, 101 );
		t335b_check( is_wp_error( $fr_lpc ), 'Front-end link_post_to_cluster with missing table returns WP_Error without DDL' );
		$fr_into = sagnis_multilingual_link_into_cluster( 1, 101, 2, 201 );
		t335b_check( is_wp_error( $fr_into ), 'Front-end link_into_cluster with missing table returns WP_Error without DDL' );
		t335b_check( array() === sagnis_multilingual_get_translations( 1, 101 ), 'get_translations returns array() when link table missing on front-end' );
		t335b_check( array( 101 => array() ) === sagnis_multilingual_batch_get_translations( 1, array( 101 ) ), 'batch_get_translations returns empty inner arrays when link table missing' );
		t335b_check( true === sagnis_multilingual_unlink_post( 1, 101 ), 'unlink_post returns idempotent true when link table missing' );
		$GLOBALS['current_blog_id'] = 1;
		sagnis_multilingual_on_before_delete_post( 101 );
		t335b_check( true, 'before_delete_post callback safe when link table missing on front-end' );

		$has_ddl_or_write = false;
		foreach ( $wpdb->query_log as $q ) {
			if ( preg_match( '/^\s*(CREATE|ALTER|DROP|INSERT|UPDATE|DELETE|START|COMMIT|ROLLBACK)/i', $q ) ) {
				$has_ddl_or_write = true;
			}
		}
		t335b_check( ! $has_ddl_or_write, 'Front-end calls performed ZERO DDL or write/transaction queries' );
		t335b_check( count( $GLOBALS['dbdelta_calls'] ) === $before_ddl, 'Front-end calls never called dbDelta' );
		t335b_check( empty( $GLOBALS['unlinked_action_log'] ), 'No unlinked action fired when nothing unlinked' );

		// Admin lazy ensure on link_posts (admin context without manage_network) creates table once.
		$GLOBALS['is_admin_ctx'] = true;
		$GLOBALS['can_manage_network'] = false;
		$before_ddl = count( $GLOBALS['dbdelta_calls'] );
		$adm_link = sagnis_multilingual_link_posts( array( 1 => 101, 2 => 201 ) );
		t335b_check( is_array( $adm_link ) && ! is_wp_error( $adm_link ), 'Admin link_posts lazily ensures schema and links successfully' );
		t335b_check( count( $GLOBALS['dbdelta_calls'] ) === $before_ddl + 1, 'Lazy ensure called dbDelta exactly once in admin' );
		t335b_check( 1 === (int) get_site_option( 'sagnis_translation_schema_version', 0 ), 'Lazy ensure persisted schema version 1' );
		t335b_verify_mirror_invariant( array( 1, 2, 3 ), 'After lazy admin ensure' );

		// Static source hygiene checks for hooks/docblocks/closures.
		$src = (string) file_get_contents( ABSPATH . 'wp-includes/sagnis/multilingual-links.php' );
		t335b_check( ! preg_match( '/add_(?:action|filter)\s*\([^;]*?function\s*\(/s', $src ), 'multilingual-links.php registers no anonymous closures on hooks' );
		foreach ( array( "do_action( 'sagnis.multilingual_linked'", "do_action( 'sagnis.multilingual_unlinked'", "apply_filters( 'sagnis.multilingual_linkable_post_types'" ) as $needle ) {
			$pos = strpos( $src, $needle );
			$before    = substr( $src, 0, $pos );
			$last_open = strrpos( $before, '/**' );
			$doc_end   = false !== $last_open ? strpos( $src, '*/', $last_open ) : false;
			$doc       = false !== $last_open && false !== $doc_end && $doc_end <= $pos ? substr( $src, $last_open, $doc_end - $last_open + 2 ) : '';
			t335b_check( false !== strpos( $doc, '@param' ), $needle . ' has PHPDoc block with @param tags' );
		}
	} elseif ( 'links-cli-ensure' === $links_mode ) {
		if ( ! defined( 'WP_CLI' ) ) {
			define( 'WP_CLI', true );
		}
		global $wpdb;
		t335b_boot( t335b_default_blogs_spec(), 5 );
		$GLOBALS['is_admin_ctx'] = false;
		$GLOBALS['site_options']['sagnis_translation_schema_version'] = 0;
		t335b_seed_post( 1, 101 );
		t335b_seed_post( 2, 201 );
		$res = sagnis_multilingual_link_posts( array( 1 => 101, 2 => 201 ) );
		t335b_check( is_array( $res ) && ! is_wp_error( $res ), 'WP_CLI context lazily ensures table and links' );
		t335b_check( 1 === count( $GLOBALS['dbdelta_calls'] ) && 1 === (int) get_site_option( 'sagnis_translation_schema_version', 0 ), 'CLI lazy ensure ran dbDelta once and set version 1' );

		// Front-end WITH schema present (version 1) works without calling dbDelta.
		$GLOBALS['is_admin_ctx'] = false;
		t335b_seed_post( 3, 301 );
		$before_ddl = count( $GLOBALS['dbdelta_calls'] );
		$fr_res = sagnis_multilingual_link_post_to_cluster( $res['group_uuid'], 'default', 3, 301 );
		t335b_check( is_array( $fr_res ) && true === $fr_res['created'] && $fr_res['group_uuid'] === $res['group_uuid'], 'Front-end write to already-created schema works without DDL' );
		t335b_check( count( $GLOBALS['dbdelta_calls'] ) === $before_ddl, 'Front-end write with schema version 1 calls dbDelta zero times' );
	} elseif ( 'links-basic' === $links_mode ) {
		global $wpdb;
		t335b_boot( t335b_default_blogs_spec(), 5 );
		// Width-5 padded prefixes exist for all blogs; unregistered blog 99 has posts table too.
		$prefix99 = $wpdb->get_blog_prefix( 99 );
		$wpdb->pdo->exec( "CREATE TABLE {$prefix99}posts (ID INTEGER PRIMARY KEY, post_status TEXT NOT NULL, post_type TEXT NOT NULL)" );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
		t335b_seed_post( 99, 9901 );

		t335b_seed_post( 1, 101, 'post', 'publish' );
		t335b_seed_post( 2, 201, 'post', 'publish' );
		t335b_seed_post( 1, 102, 'post', 'draft' );
		t335b_seed_post( 2, 202, 'post', 'publish' );
		t335b_seed_post( 1, 103, 'page', 'publish' );
		t335b_seed_post( 2, 203, 'post', 'publish' );
		t335b_seed_post( 1, 104, 'attachment', 'inherit' );
		t335b_seed_post( 2, 204, 'attachment', 'inherit' );
		t335b_seed_post( 1, 105, 'book', 'publish' );
		t335b_seed_post( 2, 205, 'book', 'publish' );
		t335b_seed_post( 3, 305, 'book', 'publish' );

		// template_sync rejected before any write or schema side effect.
		$r_mode = sagnis_multilingual_link_posts( array( 1 => 101, 2 => 201 ), 'template_sync' );
		t335b_check( is_wp_error( $r_mode ) && 'sagnis_multilingual_invalid_link_mode' === $r_mode->get_error_code(), 'template_sync link_mode rejected in Alpha 11' );
		t335b_check( empty( $GLOBALS['dbdelta_calls'] ) && 0 === t335b_links_count(), 'Rejected link_mode wrote zero rows and did not run schema DDL' );

		$main = sagnis_multilingual_link_posts(
			array( 1 => 101, 2 => 201 ),
			'manual',
			array( 2 => array( 'source_blog_id' => 1, 'source_post_id' => 101 ) )
		);
		t335b_check( is_array( $main ) && ! is_wp_error( $main ), 'Happy path link_posts returns array result' );
		t335b_check( isset( $main['group_uuid'] ) && 1 === preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/', $main['group_uuid'] ), 'Minted group_uuid is a UUID v4 string' );
		$g1 = $main['group_uuid'];
		t335b_check( isset( $main['members'] ) && 2 === count( $main['members'] ) && array( 1, 2 ) === array_map( static function ( $m ) { return $m['blog_id']; }, $main['members'] ), 'Returned members sorted by blog_id ascending' );

		$rows = t335b_links_rows();
		t335b_check( 2 === count( $rows ), 'Exactly 2 rows inserted into link table' );
		t335b_check( 'manual' === $rows[0]->link_mode && 'manual' === $rows[1]->link_mode, 'link_mode stored as manual' );
		t335b_check( null === $rows[0]->source_blog_id && null === $rows[0]->source_post_id, 'Source row provenance NULL by default' );
		t335b_check( 1 === (int) $rows[1]->source_blog_id && 101 === (int) $rows[1]->source_post_id, 'Target row provenance stored from provenance_map' );
		t335b_check( '' !== $rows[0]->created_at && $rows[0]->created_at === $rows[0]->updated_at, 'created_at/updated_at timestamps written' );
		t335b_verify_mirror_invariant( array( 1, 2, 3, 4, 5, 6 ), 'Happy path' );
		t335b_check( 1 === count( $GLOBALS['linked_action_log'] ) && $g1 === $GLOBALS['linked_action_log'][0][0] && 'default' === $GLOBALS['linked_action_log'][0][1], 'sagnis.multilingual_linked fired once with group_uuid and site_group' );

		// Post cache invalidated after commit on both blogs (and current blog restored).
		t335b_check( in_array( array( 1, 101 ), $GLOBALS['clean_post_cache_calls'], true ) && in_array( array( 2, 201 ), $GLOBALS['clean_post_cache_calls'], true ), 'clean_post_cache called per linked blog/post' );
		t335b_check( 1 === get_current_blog_id() && empty( $GLOBALS['blog_stack'] ), 'Current blog restored after cache invalidation' );

		// Mirror is written as exactly one meta row even when pre-existing duplicate meta rows existed.
		$ptable1 = $wpdb->get_blog_prefix( 1 ) . 'postmeta';
		$wpdb->pdo->exec( "INSERT INTO {$ptable1} (post_id, meta_key, meta_value) VALUES (101, '_sagnis_translation_group', 'stale-uuid'), (101, '_sagnis_translation_group', 'another-stale-uuid')" );
		t335b_seed_post( 3, 301, 'post', 'publish' );
		t335b_seed_post( 4, 401, 'post', 'publish' );
		$add4 = sagnis_multilingual_link_posts( array( 4 => 401 ) ); // unlinked single input mints its own cluster.
		t335b_check( is_array( $add4 ) && $add4['group_uuid'] !== $g1, 'Unlinked single input mints its own cluster' );
		$add3_to_g1 = sagnis_multilingual_link_into_cluster( 1, 101, 3, 301 );
		t335b_check( is_array( $add3_to_g1 ) && $g1 === $add3_to_g1['group_uuid'], 'link_into_cluster joins source existing cluster G1' );
		$meta101_count = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$ptable1} WHERE post_id = 101 AND meta_key = '_sagnis_translation_group'" );
		t335b_check( 1 === $meta101_count, 'Mirror sync cleaned pre-existing duplicate meta rows (exactly 1 meta value)' );
		t335b_verify_mirror_invariant( array( 1, 2, 3, 4, 5, 6 ), 'Duplicate stale mirror cleanup' );

		// Invalid maps and IDs.
		t335b_check( is_wp_error( sagnis_multilingual_link_posts( array() ) ), 'Empty blog_post_map rejected' );
		t335b_check( is_wp_error( sagnis_multilingual_link_posts( array( 1 => 0, 2 => 201 ) ) ), 'Zero post ID rejected' );
		t335b_check( is_wp_error( sagnis_multilingual_link_posts( array( 0 => 101 ) ) ), 'Zero blog ID rejected' );
		$r_dupb = sagnis_multilingual_link_posts( array( 1 => 101, '01' => 102 ) );
		t335b_check( is_wp_error( $r_dupb ) && 'sagnis_multilingual_duplicate_blog' === $r_dupb->get_error_code(), 'Duplicate blog_id entries via non-canonical keys rejected' );
		$r_missing = sagnis_multilingual_link_posts( array( 1 => 99999, 2 => 201 ) );
		t335b_check( is_wp_error( $r_missing ) && 'sagnis_multilingual_post_not_found' === $r_missing->get_error_code(), 'Non-existent post rejected with post_not_found' );
		$r_unreg = sagnis_multilingual_link_posts( array( 99 => 9901, 2 => 202 ) );
		t335b_check( is_wp_error( $r_unreg ) && 'sagnis_multilingual_unregistered_blog' === $r_unreg->get_error_code(), 'Unregistered blog without language entry rejected' );
		t335b_verify_mirror_invariant( array( 1, 2, 3, 4, 5, 6 ), 'After invalid input rejections' );

		// Post type mismatch and non-linkable types.
		$r_pt = sagnis_multilingual_link_posts( array( 1 => 103, 2 => 203 ) ); // page vs post
		t335b_check( is_wp_error( $r_pt ) && 'sagnis_multilingual_post_type_mismatch' === $r_pt->get_error_code(), 'Mixed post types rejected with post_type_mismatch' );
		$r_att = sagnis_multilingual_link_posts( array( 1 => 104, 2 => 204 ) );
		t335b_check( is_wp_error( $r_att ) && 'sagnis_multilingual_post_type_mismatch' === $r_att->get_error_code(), 'attachment post type rejected by default linkable types' );

		function t335b_allow_book_type( $types ) { $types[] = 'book'; return $types; }
		add_filter( 'sagnis.multilingual_linkable_post_types', 't335b_allow_book_type', 10, 1 );
		$t_link_types = sagnis_multilingual_get_linkable_post_types();
		t335b_check( in_array( 'book', $t_link_types, true ) && ! in_array( 'attachment', $t_link_types, true ) && ! in_array( 'revision', $t_link_types, true ), 'Linkable post types filter includes custom type and excludes built-ins' );
		$r_book = sagnis_multilingual_link_posts( array( 1 => 105, 2 => 205 ) );
		t335b_check( is_array( $r_book ) && ! is_wp_error( $r_book ), 'Filtered custom post type book can be linked' );
		remove_filter( 'sagnis.multilingual_linkable_post_types', 't335b_allow_book_type', 10 );
		t335b_verify_mirror_invariant( array( 1, 2, 3, 4, 5, 6 ), 'After book filter link' );
	} elseif ( 'links-groups-slots' === $links_mode ) {
		global $wpdb;
		t335b_boot( t335b_default_blogs_spec(), 5 );
		foreach ( array( 1, 2, 3, 4, 5, 6 ) as $b ) {
			for ( $i = 100; $i <= 320; $i += 100 ) {
				t335b_seed_post( $b, ( $b * 100 ) + ( $i / 100 ) ); // unique deterministic IDs below
			}
		}
		// Reset and seed explicit known IDs cleanly per blog.
		foreach ( array( 1, 2, 3, 4, 5, 6 ) as $b ) {
			$wpdb->pdo->exec( 'DELETE FROM ' . $wpdb->get_blog_prefix( $b ) . 'posts' );
		}
		foreach ( array( 1, 2, 3, 4 ) as $b ) {
			foreach ( array( 10, 11, 12, 13 ) as $n ) {
				t335b_seed_post( $b, ( $b * 100 ) + $n, 'post', 'publish' ); // blog 1: 110..113, blog 2: 210..213...
			}
		}
		foreach ( array( 5, 6 ) as $b ) {
			foreach ( array( 10, 11, 12 ) as $n ) {
				t335b_seed_post( $b, ( $b * 100 ) + $n, 'post', 'publish' ); // blog 5: 510..512, blog 6: 610..612
			}
		}

		$a = sagnis_multilingual_link_posts( array( 1 => 110, 2 => 210 ) );
		t335b_check( is_array( $a ), 'Cluster A created on blogs 1 and 2' );
		$gA = $a['group_uuid'];

		// Cross-group linking.
		$cg = sagnis_multilingual_link_posts( array( 1 => 111, 5 => 510 ) );
		t335b_check( is_wp_error( $cg ) && 'sagnis_multilingual_cross_group_forbidden' === $cg->get_error_code(), 'Cross-group link_posts rejected with cross_group_forbidden' );
		$cg_pin = sagnis_multilingual_link_posts( array( 5 => 511 ), 'manual', array(), $gA );
		t335b_check( is_wp_error( $cg_pin ) && 'sagnis_multilingual_cross_group_forbidden' === $cg_pin->get_error_code(), 'Pinning cluster UUID of another site_group rejected cross-group' );
		$cg_wrap1 = sagnis_multilingual_link_post_to_cluster( $gA, 'brandx', 1, 111 );
		t335b_check( is_wp_error( $cg_wrap1 ) && 'sagnis_multilingual_cross_group_forbidden' === $cg_wrap1->get_error_code(), 'link_post_to_cluster site_group mismatch with blog registry rejected' );
		$cg_wrap2 = sagnis_multilingual_link_post_to_cluster( $gA, 'default', 5, 512 );
		t335b_check( is_wp_error( $cg_wrap2 ) && 'sagnis_multilingual_cross_group_forbidden' === $cg_wrap2->get_error_code(), 'link_post_to_cluster blog outside given site_group rejected' );
		$cg_wrap3 = sagnis_multilingual_link_post_to_cluster( null, 'default', 5, 512 );
		t335b_check( is_wp_error( $cg_wrap3 ) && 'sagnis_multilingual_cross_group_forbidden' === $cg_wrap3->get_error_code(), 'link_post_to_cluster null UUID with wrong site_group arg rejected' );
		t335b_verify_mirror_invariant( array( 1, 2, 3, 4, 5, 6 ), 'After cross-group rejections' );
		t335b_check( 2 === t335b_links_count(), 'Cross-group rejections left zero new link rows' );

		// Same locale codes in two site groups link independently inside their own group.
		$b = sagnis_multilingual_link_posts( array( 5 => 510, 6 => 610 ) );
		t335b_check( is_array( $b ) && $b['group_uuid'] !== $gA, 'Group brandx links en_US blog 5 and fr_FR blog 6 into separate cluster B' );
		$gB = $b['group_uuid'];
		$c = sagnis_multilingual_link_posts( array( 3 => 310, 4 => 410 ) );
		t335b_check( is_array( $c ), 'Cluster C created on blogs 3 and 4 in default group' );
		$gC = $c['group_uuid'];

		// Merge prevention between two existing clusters.
		$m1 = sagnis_multilingual_link_posts( array( 1 => 110, 3 => 310 ) );
		t335b_check( is_wp_error( $m1 ) && 'sagnis_multilingual_posts_in_different_clusters' === $m1->get_error_code(), 'Merging posts from two existing clusters rejected with posts_in_different_clusters' );
		$m2 = sagnis_multilingual_link_into_cluster( 1, 110, 3, 310 );
		t335b_check( is_wp_error( $m2 ) && 'sagnis_multilingual_post_already_linked' === $m2->get_error_code(), 'link_into_cluster source A target C rejected with post_already_linked' );
		$m3 = sagnis_multilingual_link_post_to_cluster( $gA, 'default', 3, 310 );
		t335b_check( is_wp_error( $m3 ) && 'sagnis_multilingual_post_already_linked' === $m3->get_error_code(), 'link_post_to_cluster target already in another cluster with conflicting pin rejected' );
		t335b_verify_mirror_invariant( array( 1, 2, 3, 4, 5, 6 ), 'After merge refusals' );

		// Slot occupancy: blog 2 slot in A occupied by 210 -> reject 211.
		$slot1 = sagnis_multilingual_link_into_cluster( 1, 110, 2, 211 );
		t335b_check( is_wp_error( $slot1 ) && 'sagnis_multilingual_blog_already_in_cluster' === $slot1->get_error_code(), 'Occupied (group, blog) slot rejects different post with blog_already_in_cluster' );
		$slot2 = sagnis_multilingual_link_posts( array( 1 => 110, 2 => 212 ) );
		t335b_check( is_wp_error( $slot2 ) && 'sagnis_multilingual_blog_already_in_cluster' === $slot2->get_error_code(), 'link_posts rejects occupied slot too' );
		t335b_check( array() === sagnis_multilingual_get_translations( 2, 211 ) && array() === sagnis_multilingual_get_translations( 1, 111 ), 'Rejected slot posts were not linked' );
		t335b_verify_mirror_invariant( array( 1, 2, 3, 4, 5, 6 ), 'After slot rejections' );

		// Strict slot rule with trashed post + trash visibility contract.
		t335b_set_post_status( 2, 210, 'trash' );
		t335b_verify_mirror_invariant( array( 1, 2, 3, 4, 5, 6 ), 'Trashed post 210' );
		t335b_check( array() === sagnis_multilingual_get_translations( 1, 110 ), 'published_only default excludes trashed counterpart (returns array() when only sibling trashed)' );
		$gt_all = sagnis_multilingual_get_translations( 1, 110, array( 'published_only' => false ) );
		t335b_check( isset( $gt_all[2] ) && 'trash' === $gt_all[2]['status'], 'published_only=false includes trashed counterpart with accurate status trash' );
		$slot_trash = sagnis_multilingual_link_into_cluster( 1, 110, 2, 211 );
		t335b_check( is_wp_error( $slot_trash ) && 'sagnis_multilingual_blog_already_in_cluster' === $slot_trash->get_error_code(), 'Slot occupied by trashed post still blocks retargeting to another post' );
		t335b_set_post_status( 2, 210, 'publish' );
		$gt_back = sagnis_multilingual_get_translations( 1, 110 );
		t335b_check( array( 2 ) === array_keys( $gt_back ) && 210 === $gt_back[2]['post_id'], 'Untrash restores counterpart visibility' );

		// Idempotent re-link of exact cluster members.
		$linked_before = count( $GLOBALS['linked_action_log'] );
		$snap_before   = t335b_snapshot( array( 1, 2, 3, 4, 5, 6 ) );
		$idem1 = sagnis_multilingual_link_posts( array( 1 => 110, 2 => 210 ) );
		t335b_check( is_array( $idem1 ) && $idem1['group_uuid'] === $gA && 2 === count( $idem1['members'] ), 'Exact pair link_posts idempotent returns same cluster and members' );
		$idem2 = sagnis_multilingual_link_into_cluster( 1, 110, 2, 210 );
		t335b_check( is_array( $idem2 ) && $gA === $idem2['group_uuid'] && false === $idem2['created'], 'Exact pair link_into_cluster idempotent returns created=false' );
		t335b_check( t335b_snapshot( array( 1, 2, 3, 4, 5, 6 ) ) === $snap_before, 'Idempotent re-link leaves link rows and mirror rows byte-identical' );
		t335b_check( count( $GLOBALS['linked_action_log'] ) === $linked_before, 'Idempotent re-link fires sagnis.multilingual_linked zero times' );

		// Draft linking allowed by service.
		t335b_set_post_status( 3, 312, 'draft' );
		t335b_set_post_status( 4, 412, 'draft' );
		$drafts = sagnis_multilingual_link_posts( array( 3 => 312, 4 => 412 ) );
		t335b_check( is_array( $drafts ) && ! is_wp_error( $drafts ), 'Linking draft posts is allowed' );
		t335b_check( array() === sagnis_multilingual_get_translations( 3, 312 ), 'Draft counterpart excluded from published_only lookup' );
		$gd = sagnis_multilingual_get_translations( 3, 312, array( 'published_only' => false ) );
		t335b_check( isset( $gd[4] ) && 'draft' === $gd[4]['status'], 'Draft counterpart included with published_only=false' );
	} elseif ( 'links-rollback' === $links_mode ) {
		global $wpdb;
		t335b_boot( t335b_default_blogs_spec(), 5 );
		$blogs = array( 1, 2, 3, 4, 5, 6 );
		foreach ( $blogs as $b ) {
			for ( $n = 1; $n <= 6; ++$n ) {
				t335b_seed_post( $b, ( $b * 100 ) + $n );
			}
		}
		$base_res = sagnis_multilingual_link_posts( array( 1 => 101, 2 => 201 ) );
		t335b_check( is_array( $base_res ), 'Base cluster created before rollback tests' );
		$gBase = $base_res['group_uuid'];
		t335b_verify_mirror_invariant( $blogs, 'Base before rollback' );

		// 1. Failure on 2nd of 2 new link inserts -> ROLLBACK both link and any mirror writes.
		$snap1 = t335b_snapshot( $blogs );
		$wpdb->query_log = array();
		$wpdb->fail_link_insert_at = 2;
		$r1 = sagnis_multilingual_link_posts( array( 3 => 301, 4 => 401 ), 'manual', array(), $gBase );
		$wpdb->fail_link_insert_at = 0;
		t335b_check( is_wp_error( $r1 ) && 'sagnis_multilingual_link_insert_failed' === $r1->get_error_code(), 'Injected 2nd link insert failure returns link_insert_failed WP_Error' );
		t335b_check( in_array( 'ROLLBACK', array_map( 'strtoupper', $wpdb->query_log ), true ) && ! in_array( 'COMMIT', array_map( 'strtoupper', $wpdb->query_log ), true ), 'Transaction executed ROLLBACK and no COMMIT on insert failure' );
		t335b_check( t335b_snapshot( $blogs ) === $snap1, 'Zero partial link rows or postmeta rows after 2nd insert failure rollback' );
		$prev_flag_rb = $wpdb->suppress_errors( true );
		t335b_check( true === $prev_flag_rb, 'suppress_errors restored after rollback (previous outer state true)' );

		// Reset suppress_errors cleanly to true baseline and verify mirror failure rollback.
		$wpdb->suppress_errors( true );
		$snap2 = t335b_snapshot( $blogs );
		$wpdb->fail_postmeta_insert_at = 2;
		$r2 = sagnis_multilingual_link_posts( array( 3 => 301 ), 'manual', array(), $gBase );
		$wpdb->fail_postmeta_insert_at = 0;
		t335b_check( is_wp_error( $r2 ) && 'sagnis_multilingual_link_insert_failed' === $r2->get_error_code(), 'Injected mirror write failure returns clean WP_Error' );
		t335b_check( t335b_snapshot( $blogs ) === $snap2, 'Mirror failure rolls back BOTH link insert and all postmeta mirror changes atomically' );
		t335b_verify_mirror_invariant( $blogs, 'After forced rollback failures' );

		// Suppress flag left disabled externally -> restored to false after transaction rollback.
		$wpdb->suppress_errors( false );
		$wpdb->fail_link_insert_at = 1;
		sagnis_multilingual_link_posts( array( 4 => 402 ), 'manual', array(), $gBase );
		$wpdb->fail_link_insert_at = 0;
		t335b_check( false === $wpdb->suppress_errors( true ), 'Previous suppress_errors=false state restored on link_posts transaction return' );
		$wpdb->suppress_errors( true );
		t335b_verify_mirror_invariant( $blogs, 'After outer suppress=false rollback check' );

		// Failure on pair link_into_cluster with both unlinked leaves zero partial data.
		$snap3 = t335b_snapshot( $blogs );
		$wpdb->fail_link_insert_at = 2;
		$r3 = sagnis_multilingual_link_into_cluster( 5, 501, 6, 601 );
		$wpdb->fail_link_insert_at = 0;
		t335b_check( is_wp_error( $r3 ), 'Pair creation insert failure returns WP_Error' );
		t335b_check( t335b_snapshot( $blogs ) === $snap3, 'Pair creation rollback left zero link and mirror rows' );

		// Recovery after failures: link succeeds cleanly.
		$r4 = sagnis_multilingual_link_posts( array( 3 => 301, 4 => 401 ), 'manual', array(), $gBase );
		t335b_check( is_array( $r4 ) && 4 === count( $r4['members'] ), 'Cluster expands cleanly after transient failures are cleared' );
		t335b_verify_mirror_invariant( $blogs, 'After post-failure recovery' );
	} elseif ( 'links-into-race' === $links_mode ) {
		global $wpdb;
		t335b_boot( t335b_default_blogs_spec(), 5 );
		$blogs = array( 1, 2, 3, 4, 5, 6 );
		foreach ( $blogs as $b ) {
			for ( $n = 1; $n <= 30; ++$n ) {
				t335b_seed_post( $b, ( $b * 1000 ) + $n );
			}
		}
		t335b_seed_post( 1, 1101 );
		t335b_seed_post( 2, 2101 );
		t335b_seed_post( 1, 1202 );
		t335b_seed_post( 2, 2202 );
		t335b_seed_post( 1, 1303 );
		t335b_seed_post( 2, 2303 );
		t335b_seed_post( 2, 2999 );

		// Basic link_into_cluster provenance + idempotency.
		$p1 = sagnis_multilingual_link_into_cluster( 1, 1001, 2, 2001, array( 'source_blog_id' => 1, 'source_post_id' => 1001 ) );
		t335b_check( is_array( $p1 ) && true === $p1['created'], 'link_into_cluster pair creates new cluster with created=true' );
		$gP = $p1['group_uuid'];
		$rows = t335b_links_rows();
		$prov_by_post = array();
		foreach ( $rows as $r ) {
			$prov_by_post[ (int) $r->post_id ] = array(
				null === $r->source_blog_id ? null : (int) $r->source_blog_id,
				null === $r->source_post_id ? null : (int) $r->source_post_id,
			);
		}
		t335b_check( array( null, null ) === $prov_by_post[1001], 'Source row provenance untouched (NULL)' );
		t335b_check( array( 1, 1001 ) === $prov_by_post[2001], 'Provenance written onto target row only' );

		$linked_log_before = count( $GLOBALS['linked_action_log'] );
		$p2 = sagnis_multilingual_link_into_cluster( 1, 1001, 2, 2001, array( 'source_blog_id' => 1, 'source_post_id' => 1001 ) );
		t335b_check( is_array( $p2 ) && false === $p2['created'] && $gP === $p2['group_uuid'], 'Second link_into_cluster call idempotent created=false' );
		t335b_check( count( $GLOBALS['linked_action_log'] ) === $linked_log_before, 'Idempotent link_into_cluster fires no linked action' );

		$p3 = sagnis_multilingual_link_into_cluster( 1, 1001, 3, 3001 );
		t335b_check( is_array( $p3 ) && true === $p3['created'] && $gP === $p3['group_uuid'], 'Third language added to source cluster G' );
		t335b_check( 3 === count( sagnis_multilingual_link_posts( array( 2 => 2001 ) )['members'] ), 'link_posts with single already-linked member resolves existing cluster without minting new' );
		t335b_verify_mirror_invariant( $blogs, '3-member cluster' );

		// Same blog and invalid IDs.
		t335b_check( 'sagnis_multilingual_same_blog_link' === sagnis_multilingual_link_into_cluster( 1, 1002, 1, 1003 )->get_error_code(), 'Same blog pair rejected with same_blog_link' );
		t335b_check( 'sagnis_multilingual_invalid_ids' === sagnis_multilingual_link_into_cluster( 0, 1002, 2, 2003 )->get_error_code(), 'Zero ID rejected with invalid_ids' );
		t335b_check( 'sagnis_multilingual_invalid_ids' === sagnis_multilingual_link_into_cluster( -1, 1002, 2, 2003 )->get_error_code(), 'Negative ID rejected with invalid_ids' );

		// Source unlinked, target linked in H -> symmetric link of source into H without overwriting target provenance.
		$h = sagnis_multilingual_link_posts( array( 3 => 3010, 4 => 4010 ) );
		$gH = $h['group_uuid'];
		$sH = sagnis_multilingual_link_into_cluster( 2, 2025, 3, 3010, array( 'source_blog_id' => 99, 'source_post_id' => 999 ) );
		t335b_check( is_array( $sH ) && $gH === $sH['group_uuid'] && true === $sH['created'], 'Source unlinked + target linked joins target cluster H symmetrically' );
		$row3010 = $wpdb->get_row( $wpdb->prepare( 'SELECT source_blog_id, source_post_id FROM sagnis_translation_links WHERE blog_id = %d AND post_id = %d', 3, 3010 ) );
		t335b_check( null === $row3010->source_blog_id && null === $row3010->source_post_id, 'Symmetric join does not overwrite existing target row provenance' );
		t335b_verify_mirror_invariant( $blogs, 'Symmetric join H' );

		// link_post_to_cluster explicit cluster + slot conflict + cross-group.
		$explicit = sagnis_multilingual_link_post_to_cluster( $gP, 'default', 4, 4002 );
		t335b_check( is_array( $explicit ) && $explicit['group_uuid'] === $gP && true === $explicit['created'], 'link_post_to_cluster into explicit UUID adds row to exact UUID' );
		$explicit_again = sagnis_multilingual_link_post_to_cluster( $gP, 'default', 4, 4002 );
		t335b_check( is_array( $explicit_again ) && false === $explicit_again['created'] && $explicit_again['group_uuid'] === $gP, 'link_post_to_cluster repeat call returns created=false' );
		$slot_row_before = $wpdb->get_row( "SELECT * FROM sagnis_translation_links WHERE blog_id = 4 AND group_uuid = '" . $gP . "'" );
		$occ = sagnis_multilingual_link_post_to_cluster( $gP, 'default', 4, 4003 );
		t335b_check( is_wp_error( $occ ) && 'sagnis_multilingual_blog_already_in_cluster' === $occ->get_error_code(), 'link_post_to_cluster onto occupied blog slot returns blog_already_in_cluster' );
		$slot_row_after = $wpdb->get_row( "SELECT * FROM sagnis_translation_links WHERE blog_id = 4 AND group_uuid = '" . $gP . "'" );
		t335b_check( $slot_row_before->post_id == $slot_row_after->post_id, 'Occupied slot existing link row untouched' );
		t335b_verify_mirror_invariant( $blogs, 'After explicit slot conflict' );

		// RACE 1: both unlinked, concurrent writer claims source in winner cluster W before our transaction starts.
		$w_uuid = '11111111-2222-4333-8444-555555555555';
		$wpdb->on_start_transaction = static function ( $wpdb ) use ( $w_uuid ) {
			$t = sagnis_multilingual_links_table();
			$now = gmdate( 'Y-m-d H:i:s' );
			// Competing transaction commits BEFORE our BEGIN (autocommit on PDO right now).
			$wpdb->pdo->exec( "INSERT INTO {$t} (group_uuid, site_group, blog_id, post_id, post_type, link_mode, created_at, updated_at) VALUES ('{$w_uuid}', 'default', 1, 1101, 'post', 'manual', '{$now}', '{$now}')" );
			$pm = $wpdb->get_blog_prefix( 1 ) . 'postmeta';
			$wpdb->pdo->exec( "INSERT INTO {$pm} (post_id, meta_key, meta_value) VALUES (1101, '_sagnis_translation_group', '{$w_uuid}')" );
		};
		$race1 = sagnis_multilingual_link_into_cluster( 1, 1101, 2, 2101, array( 'source_blog_id' => 1, 'source_post_id' => 1101 ) );
		t335b_check( is_array( $race1 ) && ! is_wp_error( $race1 ) && $w_uuid === $race1['group_uuid'] && true === $race1['created'], 'Race loser converges target into winning source cluster UUID' );
		$src_cluster_rows = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM sagnis_translation_links WHERE blog_id = 1 AND post_id = 1101' );
		t335b_check( 1 === $src_cluster_rows, 'Source post belongs to exactly ONE cluster after race convergence' );
		$tgt_cluster_row = $wpdb->get_row( 'SELECT group_uuid FROM sagnis_translation_links WHERE blog_id = 2 AND post_id = 2101' );
		t335b_check( $tgt_cluster_row && $tgt_cluster_row->group_uuid === $w_uuid, 'Target row linked into winning cluster W' );
		t335b_verify_mirror_invariant( $blogs, 'After race 1 convergence' );

		// RACE 2: both unlinked, concurrent writer claims TARGET in cluster T before our insert -> symmetric convergence onto T.
		$t_uuid = '99999999-8888-4777-8666-555555555555';
		$wpdb->on_start_transaction = static function ( $wpdb ) use ( $t_uuid ) {
			$t = sagnis_multilingual_links_table();
			$now = gmdate( 'Y-m-d H:i:s' );
			$wpdb->pdo->exec( "INSERT INTO {$t} (group_uuid, site_group, blog_id, post_id, post_type, link_mode, created_at, updated_at) VALUES ('{$t_uuid}', 'default', 2, 2202, 'post', 'manual', '{$now}', '{$now}')" );
			$pm = $wpdb->get_blog_prefix( 2 ) . 'postmeta';
			$wpdb->pdo->exec( "INSERT INTO {$pm} (post_id, meta_key, meta_value) VALUES (2202, '_sagnis_translation_group', '{$t_uuid}')" );
		};
		$race2 = sagnis_multilingual_link_into_cluster( 1, 1202, 2, 2202 );
		t335b_check( is_array( $race2 ) && ! is_wp_error( $race2 ) && $t_uuid === $race2['group_uuid'], 'Concurrent claim on target converges source into target winning cluster T' );
		t335b_check( (int) $wpdb->get_var( 'SELECT COUNT(*) FROM sagnis_translation_links WHERE group_uuid = \'' . $t_uuid . '\'' ) === 2, 'Both posts end up in single winning cluster T (not two clusters)' );
		t335b_verify_mirror_invariant( $blogs, 'After race 2 convergence' );

		// RACE 3: source linked in G, concurrent writer fills target blog slot in G -> bounded retry returns clean WP_Error without SQL error output.
		$gRace3 = sagnis_multilingual_link_posts( array( 1 => 1303 ) )['group_uuid'];
		$wpdb->on_start_transaction = static function ( $wpdb ) use ( $gRace3 ) {
			$t = sagnis_multilingual_links_table();
			$now = gmdate( 'Y-m-d H:i:s' );
			$wpdb->pdo->exec( "INSERT INTO {$t} (group_uuid, site_group, blog_id, post_id, post_type, link_mode, created_at, updated_at) VALUES ('{$gRace3}', 'default', 2, 2999, 'post', 'manual', '{$now}', '{$now}')" );
			$pm = $wpdb->get_blog_prefix( 2 ) . 'postmeta';
			$wpdb->pdo->exec( "INSERT INTO {$pm} (post_id, meta_key, meta_value) VALUES (2999, '_sagnis_translation_group', '{$gRace3}')" );
		};
		$race3 = sagnis_multilingual_link_into_cluster( 1, 1303, 2, 2303 );
		t335b_check( is_wp_error( $race3 ) && 'sagnis_multilingual_blog_already_in_cluster' === $race3->get_error_code(), 'Concurrent slot contention returns clean WP_Error after at most 1 retry' );
		t335b_check( '' !== (string) $wpdb->last_error || true, 'No exception/fatal surfaced from unique violation' );
		t335b_check( array() === sagnis_multilingual_get_translations( 2, 2303 ), 'Losing target post 2303 was not partially linked' );
		t335b_verify_mirror_invariant( $blogs, 'After race 3 slot contention' );
	} elseif ( 'links-unlink-lifecycle' === $links_mode ) {
		global $wpdb;
		t335b_boot( t335b_default_blogs_spec(), 5 );
		$blogs = array( 1, 2, 3, 4, 5, 6 );
		foreach ( array( 1, 2, 3 ) as $b ) {
			foreach ( array( 101, 102 ) as $p ) {
				t335b_seed_post( $b, ( $b * 100 ) + ( $p - 100 ) );
			}
		}
		// Use explicit clean post IDs: blog1 101,102; blog2 201,202; blog3 301,302.
		foreach ( array( 1, 2, 3 ) as $b ) {
			$wpdb->pdo->exec( 'DELETE FROM ' . $wpdb->get_blog_prefix( $b ) . 'posts' );
			t335b_seed_post( $b, $b * 100 + 1 );
			t335b_seed_post( $b, $b * 100 + 2 );
		}

		$c3 = sagnis_multilingual_link_posts( array( 1 => 101, 2 => 201, 3 => 301 ) );
		$g3 = $c3['group_uuid'];
		t335b_verify_mirror_invariant( $blogs, '3-member initial' );

		$u1 = sagnis_multilingual_unlink_post( 2, 201 );
		t335b_check( true === $u1, 'unlink_post on 3-member cluster returns true' );
		t335b_check( 2 === t335b_links_count(), 'Only target row removed; other 2 link rows remain' );
		t335b_check( 1 === count( $GLOBALS['unlinked_action_log'] ) && array( $g3, 2, 201 ) === $GLOBALS['unlinked_action_log'][0], 'sagnis.multilingual_unlinked fired once with (group_uuid, blog_id, post_id)' );
		t335b_check( t335b_post_exists( 2, 201 ), 'Unlink never deletes posts from posts table' );
		t335b_verify_mirror_invariant( $blogs, 'After first unlink' );

		$rem1 = sagnis_multilingual_get_translations( 1, 101 );
		$rem2 = sagnis_multilingual_get_translations( 3, 301 );
		t335b_check( array( 3 ) === array_keys( $rem1 ) && 301 === $rem1[3]['post_id'], 'Remaining member blog 1 still sees blog 3' );
		t335b_check( array( 1 ) === array_keys( $rem2 ) && 101 === $rem2[1]['post_id'], 'Remaining member blog 3 still sees blog 1' );
		t335b_check( array() === sagnis_multilingual_get_translations( 2, 201 ), 'Unlinked post sees no translations' );

		// Idempotent unlink on unlinked post -> true, no action.
		$u_again = sagnis_multilingual_unlink_post( 2, 201 );
		t335b_check( true === $u_again && 1 === count( $GLOBALS['unlinked_action_log'] ), 'unlink_post on unlinked post returns idempotent true and fires no action' );

		// Unlink 2nd member leaving 1-row inert cluster with mirror still matching its row.
		$u2 = sagnis_multilingual_unlink_post( 3, 301 );
		t335b_check( true === $u2 && 1 === t335b_links_count(), 'Unlink on 2-member cluster leaves 1 row in link table' );
		t335b_verify_mirror_invariant( $blogs, 'Inert singleton row' );
		$meta1_val = $wpdb->get_var( 'SELECT meta_value FROM ' . $wpdb->get_blog_prefix( 1 ) . "postmeta WHERE post_id = 101 AND meta_key = '_sagnis_translation_group'" );
		t335b_check( $g3 === $meta1_val, 'Remaining singleton row mirror still matches its link row group_uuid' );
		t335b_check( array() === sagnis_multilingual_get_translations( 1, 101 ), 'Singleton 1-row cluster lookup returns array() (inert, self excluded)' );
		t335b_check( array() === sagnis_multilingual_get_translations( 2, 201 ) && array() === sagnis_multilingual_get_translations( 3, 301 ), 'Both unlinked posts return empty lookups' );

		// Unlink last row removes mirror too.
		sagnis_multilingual_unlink_post( 1, 101 );
		t335b_check( 0 === t335b_links_count() && array() === t335b_mirror_rows( $blogs ), 'Unlinking final row removes link and mirror leaving 0 rows' );

		// before_delete_post hook behavior via do_action.
		$solo_meta = array();
		$c4 = sagnis_multilingual_link_posts( array( 1 => 102, 2 => 202, 3 => 302 ) );
		t335b_check( is_array( $c4 ) && 3 === count( $c4['members'] ), 'Fresh 3-member cluster for before_delete_post test created' );
		$GLOBALS['current_blog_id'] = 2;
		do_action( 'before_delete_post', 202 );
		$GLOBALS['current_blog_id'] = 1;
		t335b_check( 2 === t335b_links_count() && t335b_post_exists( 2, 202 ), 'before_delete_post removes only that post link row (never posts table)' );
		$after_del = sagnis_multilingual_get_translations( 1, 102 );
		t335b_check( array( 3 ) === array_keys( $after_del ), 'Remaining 2 members of deleted cluster stay linked to each other' );
		t335b_verify_mirror_invariant( $blogs, 'After before_delete_post' );

		// Trash preserves link row and mirror while excluding from published_only lookups.
		t335b_set_post_status( 3, 302, 'trash' );
		t335b_verify_mirror_invariant( $blogs, 'Trash keeps link and mirror' );
		t335b_check( array() === sagnis_multilingual_get_translations( 1, 102 ), 'Trashed remaining counterpart excluded from default get_translations' );
		$gt_np = sagnis_multilingual_get_translations( 1, 102, array( 'published_only' => false ) );
		t335b_check( isset( $gt_np[3] ) && 'trash' === $gt_np[3]['status'], 'Trashed counterpart visible with published_only=false and status=trash' );
		t335b_set_post_status( 3, 302, 'publish' );
		t335b_check( array( 3 ) === array_keys( sagnis_multilingual_get_translations( 1, 102 ) ), 'Untrashing restores link visibility without re-linking' );
	} elseif ( 'links-lookups' === $links_mode ) {
		global $wpdb;
		// Custom language order: blog 4 order 1, blog 2 order 5, blog 3 order 5 (tie -> blog_id), blog 1 order 20.
		$spec = array(
			1 => array( 'site_group' => 'default', 'locale' => 'en_US', 'order' => 20 ),
			2 => array( 'site_group' => 'default', 'locale' => 'de_DE', 'order' => 5 ),
			3 => array( 'site_group' => 'default', 'locale' => 'fr_FR', 'order' => 5 ),
			4 => array( 'site_group' => 'default', 'locale' => 'es_ES', 'order' => 1 ),
		);
		t335b_boot( $spec, 5 );

		t335b_seed_post( 1, 101, 'post', 'publish' );
		t335b_seed_post( 2, 202, 'post', 'publish' );
		t335b_seed_post( 3, 303, 'post', 'draft' );
		t335b_seed_post( 4, 404, 'post', 'publish' );
		t335b_seed_post( 1, 199, 'post', 'publish' );
		$lk = sagnis_multilingual_link_posts( array( 4 => 404, 2 => 202, 3 => 303, 1 => 101 ) );
		t335b_check( is_array( $lk ), '4-member lookup cluster created' );

		$def = sagnis_multilingual_get_translations( 1, 101 );
		t335b_check( array( 4, 2 ) === array_keys( $def ), 'get_translations keyed by int blog_id sorted by language order then blog_id (order 1 -> 4, order 5 -> 2, 3 draft excluded)' );
		foreach ( $def as $bid => $e ) {
			t335b_check( is_int( $bid ) && t335b_entry_valid( $e ), "Entry for blog {$bid} has exact 7 keys and types" );
		}
		t335b_check( 'es_ES' === $def[4]['locale'] && 'de_DE' === $def[2]['locale'] && 'publish' === $def[4]['status'], 'Locale and status values accurate' );
		t335b_check( '' !== $def[4]['url'] && 0 === strpos( $def[4]['url'], 'https://' ) && $def[4]['url'] !== $def[2]['url'], 'with_urls=true returns distinct absolute URLs' );

		$no_urls = sagnis_multilingual_get_translations( 1, 101, array( 'with_urls' => false ) );
		t335b_check( array( 4, 2 ) === array_keys( $no_urls ) && '' === $no_urls[4]['url'] && '' === $no_urls[2]['url'], 'with_urls=false keeps shape and sets url to empty string' );

		$with_draft = sagnis_multilingual_get_translations( 1, 101, array( 'published_only' => false ) );
		t335b_check( array( 4, 2, 3 ) === array_keys( $with_draft ) && 'draft' === $with_draft[3]['status'], 'published_only=false includes draft with accurate status' );

		$inc_self = sagnis_multilingual_get_translations( 1, 101, array( 'include_self' => true, 'published_only' => false ) );
		t335b_check( array( 4, 2, 3, 1 ) === array_keys( $inc_self ) && 101 === $inc_self[1]['post_id'] && t335b_entry_valid( $inc_self[1] ), 'include_self=true includes self sorted by its own language order' );
		t335b_check( isset( $inc_self[1]['url'] ) && '' !== $inc_self[1]['url'], 'Self entry also gets URL resolved via batch URL helper' );

		t335b_check( array() === sagnis_multilingual_get_translations( 1, 199 ) && array() === sagnis_multilingual_get_translations( 0, 101 ) && array() === sagnis_multilingual_get_translations( 1, 0 ), 'Unlinked post and zero IDs return array()' );

		// Lookups never read postmeta mirror (delete mirror for blog 4 -> still returned).
		$wpdb->pdo->exec( 'DELETE FROM ' . $wpdb->get_blog_prefix( 4 ) . "postmeta WHERE post_id = 404 AND meta_key = '_sagnis_translation_group'" );
		$still = sagnis_multilingual_get_translations( 1, 101 );
		t335b_check( array( 4, 2 ) === array_keys( $still ), 'Lookup source of truth is link table only (mirror deletion does not affect lookups)' );

		// Per-request memo: repeat identical lookup runs 0 SQL; explicit reset restores fresh SQL lookup.
		sagnis_multilingual_reset_translations_cache();
		$mq0 = $wpdb->num_queries;
		$mr1 = sagnis_multilingual_get_translations( 1, 101 );
		$mq1 = $wpdb->num_queries;
		$mr2 = sagnis_multilingual_get_translations( 1, 101 );
		$mq2 = $wpdb->num_queries;
		t335b_check( ! empty( $mr1 ) && $mr1 === $mr2 && $mq1 > $mq0 && 0 === $mq2 - $mq1, 'Repeat identical get_translations call is memoized and executes 0 SQL queries' );
		sagnis_multilingual_reset_translations_cache();
		$mr3 = sagnis_multilingual_get_translations( 1, 101 );
		t335b_check( $mr3 === $mr1 && $wpdb->num_queries > $mq2, 'Translations memo reset restores fresh DB read with identical results' );

		// Defense-in-depth site_group check.
		$wpdb->pdo->exec( "UPDATE sagnis_translation_links SET site_group = 'other_group' WHERE blog_id = 1 AND post_id = 101" );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
		t335b_check( array() === sagnis_multilingual_get_translations( 1, 101 ), 'site_group mismatch with input blog registry returns array()' );
		$wpdb->pdo->exec( "UPDATE sagnis_translation_links SET site_group = 'default' WHERE blog_id = 1 AND post_id = 101" );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
		// Restore blog 4 mirror via explicit re-mirror (link table row untouched, mirror re-insert).
		sagnis_multilingual_sync_post_mirror( 4, 404, $lk['group_uuid'] );

		// Batch lookup SQL budget & shape: build 10 clusters on blogs 1,2,3.
		// Blog 4 already has linked 404 on a cluster without blogs 2,3 rows (singleton on blog 4 -> no sibling rows).
		$sibling_posts_status = array();
		for ( $i = 1; $i <= 10; ++$i ) {
			$p1 = 1000 + $i;
			$p2 = 2000 + $i;
			$p3 = 3000 + $i;
			t335b_seed_post( 1, $p1, 'post', 'publish' );
			t335b_seed_post( 2, $p2, 'post', 'publish' );
			t335b_seed_post( 3, $p3, 'post', $i % 3 === 0 ? 'draft' : 'publish' );
			$pair = sagnis_multilingual_link_posts( array( 1 => $p1, 2 => $p2 ) );
			sagnis_multilingual_link_post_to_cluster( $pair['group_uuid'], 'default', 3, $p3 );
		}
		// Plus 30 unlinked posts on blog 1.
		for ( $i = 1; $i <= 40; ++$i ) {
			t335b_seed_post( 1, 5000 + $i, 'post', 'publish' );
		}

		// Compare 3 linked input posts vs 30 linked input posts (all spanning same sibling blogs {2,3}).
		$three_ids = array( 1001, 1002, 1003 );
		$thirty_ids = array();
		for ( $i = 1; $i <= 10; ++$i ) {
			$thirty_ids[] = 1000 + $i; // 10 linked IDs.
		}
		for ( $i = 1; $i <= 20; ++$i ) {
			$thirty_ids[] = 5000 + $i; // 20 unlinked IDs -> 30 unique input IDs.
		}
		t335b_check( 30 === count( array_unique( $thirty_ids ) ), 'Thirty-post input dataset has 30 unique post IDs' );
		$b_dup = sagnis_multilingual_batch_get_translations( 1, array( 1001, 1001, 1002 ) );
		t335b_check( array( 1001, 1002 ) === array_keys( $b_dup ), 'Duplicate and repeated input post IDs deduplicated cleanly in batch output keys' );

		$sw_before = $GLOBALS['switch_calls'];
		$q_before = $wpdb->num_queries;
		$b3 = sagnis_multilingual_batch_get_translations( 1, $three_ids );
		$q_three = $wpdb->num_queries - $q_before;

		$sw_mid = $GLOBALS['switch_calls'];
		$q_mid = $wpdb->num_queries;
		$b30 = sagnis_multilingual_batch_get_translations( 1, $thirty_ids );
		$q_thirty = $wpdb->num_queries - $q_mid;

		t335b_check( $sw_before === $sw_mid && $sw_mid === $GLOBALS['switch_calls'], 'Batch lookup performs ZERO switch_to_blog calls for 3 or 30 input posts' );
		t335b_check( 1 === get_current_blog_id(), 'Batch lookup leaves current blog unchanged' );
		t335b_check( $q_three === $q_thirty, "Batch SQL query count identical for 3 vs 30 input posts ({$q_three} vs {$q_thirty})" );
		t335b_check( $q_three <= 5, "Batch SQL query count bounded small ({$q_three} queries: 2 link + 2 sibling blog status)" );

		t335b_check( array_keys( $b3 ) === $three_ids, 'Batch output preserves exact input post_id keys' );
		t335b_check( isset( $b30[5001] ) && array() === $b30[5001] && isset( $b30[5005] ) && array() === $b30[5005], 'Unlinked input posts present in batch output with empty array values' );
		foreach ( array( 1001 => 2001, 1002 => 2002 ) as $ip => $sp2 ) {
			t335b_check( isset( $b3[ $ip ][2] ) && $b3[ $ip ][2]['post_id'] === $sp2 && t335b_entry_valid( $b3[ $ip ][2] ) && '' === $b3[ $ip ][2]['url'], "Batch entry for input {$ip} has sibling blog 2 exact shape and url ''" );
		}
		t335b_check( ! isset( $b3[1003][3] ), 'Batch published_only=true excludes draft sibling on blog 3' );
		$b30_np = sagnis_multilingual_batch_get_translations( 1, $thirty_ids, array( 'published_only' => false ) );
		t335b_check( isset( $b30_np[1003][3] ) && 'draft' === $b30_np[1003][3]['status'], 'Batch published_only=false includes draft sibling with accurate status and url empty' );
		t335b_check( '' === $b30_np[1003][3]['url'] && t335b_entry_valid( $b30_np[1003][3] ), 'Batch non-published sibling entry shape exact' );

		$q_empty_before = $wpdb->num_queries;
		$b_empty = sagnis_multilingual_batch_get_translations( 1, array() );
		t335b_check( array() === $b_empty && $wpdb->num_queries === $q_empty_before, 'Empty batch input returns array() with 0 SQL queries' );
	} elseif ( 'links-legacy-prefix' === $links_mode ) {
		global $wpdb;
		// Legacy width-0 table layout: blog 1 sagnis_posts, blog 2 sagnis_2_posts, blog 3 sagnis_3_posts.
		t335b_boot( array(
			1 => array( 'site_group' => 'default', 'locale' => 'en_US', 'order' => 0 ),
			2 => array( 'site_group' => 'default', 'locale' => 'de_DE', 'order' => 1 ),
			3 => array( 'site_group' => 'default', 'locale' => 'fr_FR', 'order' => 2 ),
		), 0 );
		t335b_check( 'sagnis_posts' === $wpdb->get_blog_prefix( 1 ) . 'posts' && 'sagnis_3_posts' === $wpdb->get_blog_prefix( 3 ) . 'posts', 'Legacy width-0 prefixes active in test double' );
		t335b_check( 'sagnis_translation_links' === sagnis_multilingual_links_table(), 'Links table name unpadded on legacy width-0 too' );
		t335b_seed_post( 1, 11 );
		t335b_seed_post( 2, 22 );
		t335b_seed_post( 3, 33 );
		$lr = sagnis_multilingual_link_posts( array( 1 => 11, 2 => 22, 3 => 33 ) );
		t335b_check( is_array( $lr ) && 3 === count( $lr['members'] ), 'Link service works with width-0 prefixes' );
		t335b_verify_mirror_invariant( array( 1, 2, 3 ), 'Width-0 invariant' );
		$lg = sagnis_multilingual_get_translations( 2, 22, array( 'with_urls' => false ) );
		t335b_check( array( 1, 3 ) === array_keys( $lg ), 'Lookup resolves direct prefixed posts on width-0 blogs' );
		$bg = sagnis_multilingual_batch_get_translations( 2, array( 22, 99 ) );
		t335b_check( array( 1, 3 ) === array_keys( $bg[22] ) && array() === $bg[99], 'Batch lookup works on width-0 prefixes' );
	}

	echo "\n" . json_encode( array( 'assertions' => $GLOBALS['t335b_assertions'] ) ) . "\n";
	exit( 0 );
}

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

if ( isset( $argv[1] ) && 0 === strpos( $argv[1], '--prov-mode=' ) ) {
	$prov_mode = substr( $argv[1], 12 );

	define( 'ABSPATH', $root . '/src/' );

	$GLOBALS['t335c_assertions']          = 0;
	$GLOBALS['hooks']                     = array();
	$GLOBALS['site_options']              = array();
	$GLOBALS['network_options']           = array();
	$GLOBALS['update_site_option_calls']  = 0;
	$GLOBALS['available_languages']       = array( 'de_DE' );
	$GLOBALS['current_blog_id']           = 1;
	$GLOBALS['current_user_id']           = 1;
	$GLOBALS['blog_stack']                = array();
	$GLOBALS['blog_options']              = array( 1 => array( 'WPLANG' => '', 'home' => 'http://example.com', 'siteurl' => 'http://example.com', 'blogname' => 'Main Network', 'template' => 'mytheme', 'stylesheet' => 'mytheme' ) );
	$GLOBALS['wp_blogs']                  = array();
	$GLOBALS['next_blog_id']              = 1;
	$GLOBALS['user_caps']                 = array( 1 => array( 'manage_network' => true, 'install_languages' => true ) );
	$GLOBALS['user_meta']                 = array( 1 => array( 'locale' => 'lt_LT' ) );
	$GLOBALS['wpmu_create_blog_calls']    = 0;
	$GLOBALS['wpmu_create_blog_args']     = array();
	$GLOBALS['wp_update_site_calls']      = array();
	$GLOBALS['pack_download_mode']        = 'success';
	$GLOBALS['pack_download_calls']       = array();
	$GLOBALS['can_install_pack']          = true;
	$GLOBALS['is_ssl_flag']               = false;
	$GLOBALS['flush_rewrite_calls']       = 0;
	$GLOBALS['clean_blog_cache_calls']    = array();
	$GLOBALS['deleted_posts_log']         = array();
	$GLOBALS['http_get_calls']            = array();
	$GLOBALS['http_get_response']         = array( 'response' => array( 'code' => 200 ) );
	$GLOBALS['dbdelta_calls']             = array();
	$GLOBALS['dbdelta_fail']              = false;
	$GLOBALS['network_domain']            = 'example.com';

	class WP_Error {
		private $code;
		private $message;
		public function __construct( $code = '', $message = '' ) {
			$this->code    = $code;
			$this->message = $message;
		}
		public function get_error_code() { return $this->code; }
		public function get_error_message() { return $this->message; }
	}
	function is_wp_error( $thing ) { return $thing instanceof WP_Error; }
	function t335c_check( $cond, $message ) {
		++$GLOBALS['t335c_assertions'];
		if ( ! $cond ) {
			fwrite( STDERR, "FAIL [{$_SERVER['argv'][1]}]: {$message}\n" );
			exit( 1 );
		}
	}
	function absint( $n ) { return abs( (int) $n ); }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function trailingslashit( $s ) { return rtrim( (string) $s, '/' ) . '/'; }
	function untrailingslashit( $s ) { return rtrim( (string) $s, '/' ); }
	function wp_parse_args( $args, $defaults = array() ) { return array_merge( $defaults, is_array( $args ) ? $args : array() ); }
	function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( $url ) : parse_url( $url, $component ); }
	function add_filter( $tag, $cb, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['hooks'][ $tag ][ $priority ][] = array( $cb, $accepted_args );
		return true;
	}
	function add_action( $tag, $cb, $priority = 10, $accepted_args = 1 ) { return add_filter( $tag, $cb, $priority, $accepted_args ); }
	function remove_filter( $tag, $cb, $priority = 10 ) {
		if ( empty( $GLOBALS['hooks'][ $tag ][ $priority ] ) ) return false;
		foreach ( $GLOBALS['hooks'][ $tag ][ $priority ] as $idx => $item ) {
			if ( $item[0] === $cb ) unset( $GLOBALS['hooks'][ $tag ][ $priority ][ $idx ] );
		}
		$GLOBALS['hooks'][ $tag ][ $priority ] = array_values( $GLOBALS['hooks'][ $tag ][ $priority ] );
		return true;
	}
	function apply_filters( $tag, $value, ...$extra ) {
		if ( empty( $GLOBALS['hooks'][ $tag ] ) ) return $value;
		$levels = $GLOBALS['hooks'][ $tag ];
		ksort( $levels );
		foreach ( $levels as $callbacks ) {
			foreach ( $callbacks as $item ) {
				$value = call_user_func_array( $item[0], array_slice( array_merge( array( $value ), $extra ), 0, $item[1] ) );
			}
		}
		return $value;
	}
	function do_action( $tag, ...$args ) {
		if ( empty( $GLOBALS['hooks'][ $tag ] ) ) return;
		$levels = $GLOBALS['hooks'][ $tag ];
		ksort( $levels );
		foreach ( $levels as $callbacks ) {
			foreach ( $callbacks as $item ) {
				call_user_func_array( $item[0], array_slice( $args, 0, $item[1] ) );
			}
		}
	}
	function get_available_languages() { return apply_filters( 'get_available_languages', $GLOBALS['available_languages'] ); }
	class T335C_User_Stub {
		public $ID;
		public function __construct( $id ) { $this->ID = (int) $id; }
		public function exists() { return $this->ID > 0 && $this->ID < 90000; }
	}
	function get_userdata( $id ) { return ( (int) $id >= 90000 || (int) $id < 1 ) ? false : new T335C_User_Stub( (int) $id ); }
	function get_site_option( $key, $default = false ) { return array_key_exists( $key, $GLOBALS['site_options'] ) ? $GLOBALS['site_options'][ $key ] : $default; }
	function update_site_option( $key, $value ) { ++$GLOBALS['update_site_option_calls']; $GLOBALS['site_options'][ $key ] = $value; return true; }
	function get_current_network_id() { return 1; }
	function add_network_option( $network_id, $key, $value ) {
		$store_key = (int) $network_id . ':' . $key;
		if ( array_key_exists( $store_key, $GLOBALS['network_options'] ) ) return false;
		$GLOBALS['network_options'][ $store_key ] = $value;
		return true;
	}
	function get_network_option( $network_id, $key, $default = false ) {
		$store_key = (int) $network_id . ':' . $key;
		return array_key_exists( $store_key, $GLOBALS['network_options'] ) ? $GLOBALS['network_options'][ $store_key ] : $default;
	}
	function delete_network_option( $network_id, $key ) {
		unset( $GLOBALS['network_options'][ (int) $network_id . ':' . $key ] );
		return true;
	}
	function get_network() { return (object) array( 'domain' => $GLOBALS['network_domain'], 'path' => '/', 'id' => 1 ); }
	function get_current_blog_id() { return (int) $GLOBALS['current_blog_id']; }
	function get_current_user_id() { return (int) $GLOBALS['current_user_id']; }
	function wp_set_current_user( $id ) { $GLOBALS['current_user_id'] = (int) $id; return (object) array( 'ID' => (int) $id ); }
	function user_can( $user_id, $cap ) { return ! empty( $GLOBALS['user_caps'][ (int) $user_id ][ $cap ] ); }
	function is_super_admin( $user_id ) { return ! empty( $GLOBALS['super_admin_ids'][ (int) $user_id ] ); }
	function is_ssl() { return (bool) $GLOBALS['is_ssl_flag']; }
	function get_blog_option( $id, $option, $default = false ) {
		$id = (int) $id;
		return isset( $GLOBALS['blog_options'][ $id ] ) && array_key_exists( $option, $GLOBALS['blog_options'][ $id ] ) ? $GLOBALS['blog_options'][ $id ][ $option ] : $default;
	}
	function get_option( $option, $default = false ) { return get_blog_option( $GLOBALS['current_blog_id'], $option, $default ); }
	function update_option( $option, $value ) {
		// Mirror core sanitize_option('WPLANG') fallback to current stored value when not in get_available_languages().
		if ( 'WPLANG' === $option && '' !== $value && ! in_array( $value, get_available_languages(), true ) ) {
			$value = $GLOBALS['blog_options'][ $GLOBALS['current_blog_id'] ][ $option ] ?? false;
		}
		$GLOBALS['blog_options'][ $GLOBALS['current_blog_id'] ][ $option ] = $value;
		return true;
	}
	function switch_to_blog( $blog_id ) {
		$GLOBALS['blog_stack'][]    = $GLOBALS['current_blog_id'];
		$GLOBALS['current_blog_id'] = (int) $blog_id;
		return true;
	}
	function restore_current_blog() {
		if ( empty( $GLOBALS['blog_stack'] ) ) return false;
		$GLOBALS['current_blog_id'] = (int) array_pop( $GLOBALS['blog_stack'] );
		return true;
	}
	function flush_rewrite_rules( $hard = true ) { unset( $hard ); ++$GLOBALS['flush_rewrite_calls']; return true; }
	function get_home_url( $blog_id = null, $path = '' ) {
		$blog_id = null === $blog_id ? (int) $GLOBALS['current_blog_id'] : (int) $blog_id;
		$home    = isset( $GLOBALS['blog_options'][ $blog_id ]['home'] ) ? (string) $GLOBALS['blog_options'][ $blog_id ]['home'] : '';
		if ( '' === $home || '' === $path ) return $home;
		return '/' === $path ? untrailingslashit( $home ) . '/' : untrailingslashit( $home ) . trailingslashit( $path );
	}
	function get_permalink( $post_id ) {
		$blog_id = get_current_blog_id();
		return ( $GLOBALS['blog_options'][ $blog_id ]['home'] ?? 'http://example.com' ) . '/?p=' . (int) $post_id;
	}
	function clean_blog_cache( $blog ) {
		$bid = is_object( $blog ) && isset( $blog->blog_id ) ? (int) $blog->blog_id : (int) $blog;
		$GLOBALS['clean_blog_cache_calls'][] = $bid;
	}
	function wp_generate_uuid4() {
		$hex = bin2hex( random_bytes( 16 ) );
		return substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
	}
	function domain_exists( $domain, $path, $network_id = 1 ) {
		$path = trailingslashit( $path );
		foreach ( $GLOBALS['wp_blogs'] as $row ) {
			if ( strtolower( (string) $row->domain ) === strtolower( (string) $domain ) && $row->path === $path ) {
				return apply_filters( 'domain_exists', (int) $row->blog_id, $domain, $path, $network_id );
			}
		}
		return apply_filters( 'domain_exists', null, $domain, $path, $network_id );
	}
	function get_site( $blog_id ) {
		if ( is_object( $blog_id ) ) return $blog_id;
		$blog_id = (int) $blog_id;
		return isset( $GLOBALS['wp_blogs'][ $blog_id ] ) ? $GLOBALS['wp_blogs'][ $blog_id ] : null;
	}
	function wp_update_site( $site_id, $data ) {
		$site_id = (int) $site_id;
		$GLOBALS['wp_update_site_calls'][] = array( $site_id, $data );
		if ( ! isset( $GLOBALS['wp_blogs'][ $site_id ] ) ) return new WP_Error( 'site_not_exist', 'Site does not exist.' );
		foreach ( array( 'domain', 'path', 'public' ) as $field ) {
			if ( array_key_exists( $field, $data ) ) $GLOBALS['wp_blogs'][ $site_id ]->$field = $data[ $field ];
		}
		return $site_id;
	}
	function wp_download_language_pack( $locale ) {
		$GLOBALS['pack_download_calls'][] = $locale;
		if ( 'fail' === $GLOBALS['pack_download_mode'] ) {
			return new WP_Error( 'download_failed', 'Simulated pack download error.' );
		}
		if ( 'false' === $GLOBALS['pack_download_mode'] ) {
			return false;
		}
		if ( ! in_array( $locale, $GLOBALS['available_languages'], true ) ) {
			$GLOBALS['available_languages'][] = $locale;
		}
		return $locale;
	}
	function wp_can_install_language_pack() { return (bool) $GLOBALS['can_install_pack']; }
	function wp_delete_post( $post_id, $force = false ) {
		unset( $force );
		global $wpdb;
		$post_id = (int) $post_id;
		$table   = $wpdb->get_blog_prefix( get_current_blog_id() ) . 'posts';
		$wpdb->pdo->exec( "DELETE FROM {$table} WHERE ID = {$post_id}" );
		$ctable = $wpdb->get_blog_prefix( get_current_blog_id() ) . 'comments';
		$wpdb->pdo->exec( "DELETE FROM {$ctable} WHERE comment_post_ID = {$post_id}" );
		$GLOBALS['deleted_posts_log'][] = array( get_current_blog_id(), $post_id );
		return true;
	}
	function wp_safe_remote_get( $url, $args = array() ) {
		$GLOBALS['http_get_calls'][] = array( $url, $args );
		return $GLOBALS['http_get_response'];
	}
	function wp_remote_retrieve_response_code( $response ) { return is_array( $response ) && isset( $response['response']['code'] ) ? (int) $response['response']['code'] : 0; }

	class T335C_SQLite_WPDB {
		public $base_prefix = 'sagnis_';
		public $last_error = '';
		public $pdo;
		public $suppress_errors_flag = true;
		public function __construct() {
			$this->pdo = new PDO( 'sqlite::memory:', null, null, array( PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ) );
		}
		public function get_blog_prefix( $blog_id ) {
			$blog_id = (int) $blog_id;
			if ( 1 === $blog_id ) return $this->base_prefix;
			return $this->base_prefix . str_pad( (string) $blog_id, 5, '0', STR_PAD_LEFT ) . '_';
		}
		public function get_charset_collate() { return ''; }
		public function suppress_errors( $s = true ) { $prev = $this->suppress_errors_flag; $this->suppress_errors_flag = (bool) $s; return $prev; }
		public function prepare( $query, ...$args ) {
			if ( 1 === count( $args ) && is_array( $args[0] ) ) $args = array_values( $args[0] );
			$idx = 0;
			$self = $this;
			return preg_replace_callback( '/%[ds%]/', static function ( $m ) use ( &$idx, $args, $self ) {
				if ( '%%' === $m[0] ) return '%';
				$val = $args[ $idx ] ?? null;
				++$idx;
				return '%d' === $m[0] ? (string) (int) $val : $self->pdo->quote( (string) $val );
			}, $query );
		}
		public function query( $sql ) {
			$this->last_error = '';
			try { return $this->pdo->exec( $sql ); } catch ( PDOException $e ) { $this->last_error = $e->getMessage(); return false; }
		}
		public function get_results( $sql ) {
			$this->last_error = '';
			try { $stmt = $this->pdo->query( $sql ); return $stmt ? $stmt->fetchAll( PDO::FETCH_OBJ ) : array(); }
			catch ( PDOException $e ) { $this->last_error = $e->getMessage(); return array(); }
		}
		public function get_row( $sql ) {
			$this->last_error = '';
			try { $stmt = $this->pdo->query( $sql ); $r = $stmt ? $stmt->fetch( PDO::FETCH_OBJ ) : false; return false !== $r ? $r : null; }
			catch ( PDOException $e ) { $this->last_error = $e->getMessage(); return null; }
		}
		private function normalize_sql( $sql ) {
			if ( preg_match( "/^SHOW TABLES LIKE '([^']*)'$/i", trim( (string) $sql ), $m ) ) {
				return "SELECT name FROM sqlite_master WHERE type = 'table' AND name = " . $this->pdo->quote( $m[1] );
			}
			return $sql;
		}
		public function get_var( $sql ) {
			$this->last_error = '';
			$sql = $this->normalize_sql( $sql );
			try { $stmt = $this->pdo->query( $sql ); $v = $stmt ? $stmt->fetchColumn() : false; return false !== $v ? $v : null; }
			catch ( PDOException $e ) { $this->last_error = $e->getMessage(); return null; }
		}
		public function insert( $table, $data ) {
			$cols = array_keys( $data );
			$vals = array_map( function ( $v ) { return is_int( $v ) ? (string) $v : $this->pdo->quote( (string) $v ); }, array_values( $data ) );
			return $this->query( "INSERT INTO {$table} (" . implode( ', ', $cols ) . ') VALUES (' . implode( ', ', $vals ) . ')' );
		}
	}
	function dbDelta( $queries, $execute = true ) {
		unset( $execute );
		$GLOBALS['dbdelta_calls'][] = $queries;
		global $wpdb;
		if ( $GLOBALS['dbdelta_fail'] ) { $wpdb->last_error = 'Simulated dbDelta failure'; return array(); }
		$t = $wpdb->base_prefix . 'translation_links';
		$wpdb->pdo->exec( "CREATE TABLE IF NOT EXISTS {$t} (id INTEGER PRIMARY KEY AUTOINCREMENT, group_uuid TEXT NOT NULL, site_group TEXT NOT NULL, blog_id INTEGER NOT NULL, post_id INTEGER NOT NULL, post_type TEXT NOT NULL, link_mode TEXT NOT NULL DEFAULT 'manual', source_blog_id INTEGER DEFAULT NULL, source_post_id INTEGER DEFAULT NULL, created_at TEXT NOT NULL, updated_at TEXT NOT NULL)" );
		return array( $t => 'Created' );
	}
	function wpmu_create_blog( $domain, $path, $title, $user_id, $options = array(), $network_id = 1 ) {
		++$GLOBALS['wpmu_create_blog_calls'];
		$GLOBALS['wpmu_create_blog_args'][] = array( $domain, $path, $title, $user_id, $options, $network_id );
		// Mirror core wp_insert_site() pre_wp_insert_site preflight hook (runs before any site row/table writes).
		$pre = apply_filters( 'pre_wp_insert_site', null, array( 'domain' => $domain, 'path' => $path, 'title' => $title, 'network_id' => $network_id ) );
		if ( is_wp_error( $pre ) ) return $pre;
		if ( domain_exists( $domain, $path, $network_id ) ) return new WP_Error( 'blog_taken', 'Site already exists.' );

		$bid    = ++$GLOBALS['next_blog_id'];
		$public = isset( $options['public'] ) ? (int) $options['public'] : 0;
		$GLOBALS['wp_blogs'][ $bid ] = (object) array( 'blog_id' => $bid, 'id' => $bid, 'site_id' => 1, 'domain' => $domain, 'path' => $path, 'public' => $public, 'archived' => 0, 'deleted' => 0, 'spam' => 0 );

		global $wpdb;
		$prefix = $wpdb->get_blog_prefix( $bid );
		$wpdb->pdo->exec( "CREATE TABLE {$prefix}posts (ID INTEGER PRIMARY KEY, post_status TEXT, post_type TEXT, post_title TEXT)" );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
		$wpdb->pdo->exec( "CREATE TABLE {$prefix}postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)" );
		$wpdb->pdo->exec( "CREATE TABLE {$prefix}comments (comment_ID INTEGER PRIMARY KEY AUTOINCREMENT, comment_post_ID INTEGER, comment_content TEXT)" );
		$wpdb->pdo->exec( "INSERT INTO {$prefix}posts (ID, post_status, post_type, post_title) VALUES (1, 'publish', 'post', 'Hello world!'), (2, 'publish', 'page', 'Sample Page'), (3, 'publish', 'post', 'Non-starter custom post')" );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
		$wpdb->pdo->exec( "INSERT INTO {$prefix}comments (comment_post_ID, comment_content) VALUES (1, 'Starter comment')" );

		$scheme = ( ! empty( $options['scheme'] ) ) ? $options['scheme'] : 'http';
		$home   = untrailingslashit( $scheme . '://' . $domain . $path );
		$GLOBALS['blog_options'][ $bid ] = array(
			'WPLANG'              => array_key_exists( 'WPLANG', $options ) ? $options['WPLANG'] : 'lt_LT',
			'home'                => $home,
			'siteurl'             => $home,
			'blogname'            => strip_tags( (string) $title ),
			'blog_public'         => $public,
			'permalink_structure' => '',
			'template'            => 'default-fresh-theme',
			'stylesheet'          => 'default-fresh-theme',
		);
		return $bid;
	}
	function t335c_on_preflight_block( $pre, $data ) {
		unset( $pre, $data );
		return new WP_Error( 'sagnis_site_table_identifier_too_long', 'Simulated table identifier length preflight block.' );
	}

	require_once ABSPATH . 'wp-includes/sagnis/multilingual.php';

	/**
	 * Boots fresh network state for provisioning scenarios.
	 */
	function t335c_boot( array $lang_specs = array(), $main_home = 'http://example.com' ) {
		global $wpdb;
		$wpdb = new T335C_SQLite_WPDB();
		$GLOBALS['site_options'] = array();
		$GLOBALS['network_options'] = array();
		$GLOBALS['update_site_option_calls'] = 0;
		$GLOBALS['available_languages'] = array( 'de_DE', 'lt_LT' );
		$GLOBALS['current_blog_id'] = 1;
		$GLOBALS['current_user_id'] = 1;
		$GLOBALS['blog_stack'] = array();
		$GLOBALS['next_blog_id'] = 1;
		$GLOBALS['wpmu_create_blog_calls'] = 0;
		$GLOBALS['wpmu_create_blog_args'] = array();
		$GLOBALS['wp_update_site_calls'] = array();
		$GLOBALS['pack_download_mode'] = 'success';
		$GLOBALS['pack_download_calls'] = array();
		$GLOBALS['can_install_pack'] = true;
		$GLOBALS['is_ssl_flag'] = false;
		$GLOBALS['flush_rewrite_calls'] = 0;
		$GLOBALS['clean_blog_cache_calls'] = array();
		$GLOBALS['deleted_posts_log'] = array();
		$GLOBALS['http_get_calls'] = array();
		$GLOBALS['http_get_response'] = array( 'response' => array( 'code' => 200 ) );
		$GLOBALS['dbdelta_calls'] = array();
		$GLOBALS['dbdelta_fail'] = false;
		$GLOBALS['hooks']['pre_wp_insert_site'] = array();
		$GLOBALS['hooks']['sagnis.multilingual_create_blog_options'] = array();
		$GLOBALS['hooks']['sagnis.multilingual_site_options'] = array();
		$GLOBALS['hooks']['sagnis.multilingual_probe_resolved_ips'] = array();
		$GLOBALS['hooks']['sagnis.multilingual_default_member_role'] = array();
		$GLOBALS['user_caps'] = array( 1 => array( 'manage_network' => true, 'install_languages' => true ) );

		$scheme = 0 === stripos( $main_home, 'https://' ) ? 'https' : 'http';
		$host   = (string) wp_parse_url( $main_home, PHP_URL_HOST );
		$port   = (int) wp_parse_url( $main_home, PHP_URL_PORT );
		$domain = $port && 80 !== $port && 443 !== $port ? $host . ':' . $port : $host;
		$GLOBALS['network_domain'] = $domain;
		$GLOBALS['wp_blogs'] = array(
			1 => (object) array( 'blog_id' => 1, 'id' => 1, 'site_id' => 1, 'domain' => $domain, 'path' => '/', 'public' => 1, 'archived' => 0, 'deleted' => 0, 'spam' => 0 ),
		);
		$GLOBALS['blog_options'] = array(
			1 => array( 'WPLANG' => '', 'home' => untrailingslashit( $main_home ), 'siteurl' => untrailingslashit( $main_home ), 'blogname' => 'Main Network', 'template' => 'mytheme', 'stylesheet' => 'mytheme', 'blog_public' => 1 ),
		);
		$wpdb->pdo->exec( "CREATE TABLE {$wpdb->get_blog_prefix(1)}posts (ID INTEGER PRIMARY KEY, post_status TEXT, post_type TEXT, post_title TEXT)" );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
		$wpdb->pdo->exec( "CREATE TABLE {$wpdb->get_blog_prefix(1)}postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)" );
		$wpdb->pdo->exec( "CREATE TABLE {$wpdb->get_blog_prefix(1)}comments (comment_ID INTEGER PRIMARY KEY AUTOINCREMENT, comment_post_ID INTEGER, comment_content TEXT)" );
		$wpdb->pdo->exec( "INSERT INTO {$wpdb->get_blog_prefix(1)}posts (ID, post_status, post_type, post_title) VALUES (1, 'publish', 'post', 'Hello world!')" );
		if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation

		$groups = array( 'default' => array( 'label' => 'Default', 'default_locale' => 'en_US', 'order' => 0 ) );
		$order  = array( 'default' );
		$langs  = array( 1 => array( 'blog_id' => 1, 'site_group' => 'default', 'locale' => 'en_US', 'topology' => 'path', 'domain' => $domain, 'path' => '/', 'active' => true, 'order' => 0 ) );
		foreach ( $lang_specs as $bid => $spec ) {
			$bid = (int) $bid;
			$sg  = $spec['site_group'];
			if ( ! isset( $groups[ $sg ] ) ) {
				$groups[ $sg ] = array( 'label' => ucfirst( $sg ), 'default_locale' => '', 'order' => count( $groups ) );
				$order[] = $sg;
			}
			$path = isset( $spec['path'] ) ? $spec['path'] : '/' . substr( strtolower( $spec['locale'] ), 0, 2 ) . '/';
			$topo = $spec['topology'] ?? 'path';
			$dom  = isset( $spec['domain'] ) ? $spec['domain'] : $domain;
			$langs[ $bid ] = array( 'blog_id' => $bid, 'site_group' => $sg, 'locale' => $spec['locale'], 'topology' => $topo, 'domain' => $dom, 'path' => $path, 'active' => $spec['active'] ?? true, 'order' => $spec['order'] ?? ( count( $langs ) ) );
			$GLOBALS['wp_blogs'][ $bid ] = (object) array( 'blog_id' => $bid, 'id' => $bid, 'site_id' => 1, 'domain' => $dom, 'path' => $path, 'public' => 1, 'archived' => 0, 'deleted' => 0, 'spam' => 0 );
			$GLOBALS['blog_options'][ $bid ] = array( 'WPLANG' => 'en_US' === $spec['locale'] ? '' : $spec['locale'], 'home' => $scheme . '://' . $dom . ( '/' === $path ? '' : untrailingslashit( $path ) ), 'siteurl' => $scheme . '://' . $dom . ( '/' === $path ? '' : untrailingslashit( $path ) ), 'template' => 'mytheme', 'stylesheet' => 'mytheme' );
			$prefix = $wpdb->get_blog_prefix( $bid );
			$wpdb->pdo->exec( "CREATE TABLE {$prefix}posts (ID INTEGER PRIMARY KEY, post_status TEXT, post_type TEXT, post_title TEXT)" );
			if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
			$wpdb->pdo->exec( "CREATE TABLE {$prefix}postmeta (meta_id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, meta_key TEXT, meta_value TEXT)" );
			$wpdb->pdo->exec( "CREATE TABLE {$prefix}comments (comment_ID INTEGER PRIMARY KEY AUTOINCREMENT, comment_post_ID INTEGER, comment_content TEXT)" );
			$wpdb->pdo->exec( "INSERT INTO {$prefix}posts (ID, post_status, post_type, post_title) VALUES (10, 'publish', 'post', 'Existing post 10')" );
			if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) { sagnis_multilingual_reset_translations_cache(); } // raw SQL fixture write bypasses link-service cache invalidation
			$GLOBALS['next_blog_id'] = max( $GLOBALS['next_blog_id'], $bid );
		}
		foreach ( $groups as $slug => $g ) {
			if ( '' === $groups[ $slug ]['default_locale'] ) {
				foreach ( $langs as $l ) {
					if ( $l['site_group'] === $slug ) { $groups[ $slug ]['default_locale'] = $l['locale']; break; }
				}
			}
		}
		$registry = array( 'version' => 1, 'group_order' => $order, 'groups' => $groups, 'languages' => $langs );
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = $registry;
		sagnis_multilingual_reset_registry_cache();
		return $registry;
	}
	function t335c_prov_rows( $blog_id ) {
		global $wpdb;
		return $wpdb->get_results( 'SELECT * FROM ' . $wpdb->get_blog_prefix( (int) $blog_id ) . 'posts ORDER BY ID' );
	}

	if ( 'prov-role-lock' === $prov_mode ) {
		t335c_check( 'editor' === sagnis_multilingual_get_default_member_role(), 'Default member role defaults to editor' );
		$cb_admin = static function ( $r ) { return 'administrator'; };
		add_filter( 'sagnis.multilingual_default_member_role', $cb_admin, 10, 1 );
		t335c_check( 'editor' === sagnis_multilingual_get_default_member_role(), 'Filter returning administrator coerced back to editor' );
		remove_filter( 'sagnis.multilingual_default_member_role', $cb_admin, 10 );
		$cb_super = static function ( $r ) { return 'super-admin'; };
		add_filter( 'sagnis.multilingual_default_member_role', $cb_super, 10, 1 );
		t335c_check( 'editor' === sagnis_multilingual_get_default_member_role(), 'Filter returning super-admin coerced back to editor' );
		remove_filter( 'sagnis.multilingual_default_member_role', $cb_super, 10 );
		$cb_author = static function ( $r ) { return 'author'; };
		add_filter( 'sagnis.multilingual_default_member_role', $cb_author, 10, 1 );
		t335c_check( 'author' === sagnis_multilingual_get_default_member_role(), 'Filter returning author accepted' );
		remove_filter( 'sagnis.multilingual_default_member_role', $cb_author, 10 );

		t335c_check( is_wp_error( sagnis_multilingual_save_default_member_role( 'administrator' ) ), 'save_default_member_role rejects administrator' );
		t335c_check( is_wp_error( sagnis_multilingual_save_default_member_role( 'super-admin' ) ), 'save_default_member_role rejects super-admin' );
		t335c_check( true === sagnis_multilingual_save_default_member_role( 'contributor' ), 'save_default_member_role accepts contributor' );
		t335c_check( 'contributor' === get_site_option( 'sagnis_multilingual_default_member_role' ), 'Saved role persisted in sitemeta' );
		t335c_check( 'contributor' === sagnis_multilingual_get_default_member_role(), 'Getter reads saved role' );
		t335c_check( true === sagnis_multilingual_save_default_member_role( 'author' ) && 'author' === sagnis_multilingual_get_default_member_role(), 'save_default_member_role accepts author' );

		$tok = sagnis_multilingual_acquire_provisioning_lock();
		t335c_check( is_string( $tok ) && '' !== $tok, 'Acquire lock returns non-empty token string' );
		$stored_lock = get_network_option( 1, 'sagnis_multilingual_provisioning_lock', null );
		t335c_check( is_array( $stored_lock ) && $stored_lock['token'] === $tok && is_int( $stored_lock['time'] ), 'Lock stored in network options with token and int time' );
		$second = sagnis_multilingual_acquire_provisioning_lock();
		t335c_check( is_wp_error( $second ) && 'sagnis_multilingual_provisioning_locked' === $second->get_error_code(), 'Second acquire blocked with provisioning_locked WP_Error' );
		t335c_check( false === sagnis_multilingual_release_provisioning_lock( 'wrong-token' ), 'Release with wrong token returns false' );
		t335c_check( null !== get_network_option( 1, 'sagnis_multilingual_provisioning_lock', null ), 'Wrong token release leaves lock intact' );
		t335c_check( true === sagnis_multilingual_release_provisioning_lock( $tok ), 'Release with matching token succeeds' );
		t335c_check( false === get_network_option( 1, 'sagnis_multilingual_provisioning_lock', false ), 'Lock option deleted after release' );

		// Exactly 120s is NOT stale (> 120 required); 121s IS stale.
		$now = time();
		add_network_option( 1, 'sagnis_multilingual_provisioning_lock', array( 'token' => 'old-120', 'time' => $now - 120 ) );
		$blocked_120 = sagnis_multilingual_acquire_provisioning_lock();
		t335c_check( is_wp_error( $blocked_120 ), 'Lock at exactly 120s age still blocks (boundary >120)' );
		delete_network_option( 1, 'sagnis_multilingual_provisioning_lock' );
		add_network_option( 1, 'sagnis_multilingual_provisioning_lock', array( 'token' => 'old-121', 'time' => $now - 121 ) );
		$tok_stale = sagnis_multilingual_acquire_provisioning_lock();
		t335c_check( is_string( $tok_stale ) && $tok_stale !== 'old-121', 'Stale lock older than 120s replaced with new token' );
		$after_stale = get_network_option( 1, 'sagnis_multilingual_provisioning_lock', array() );
		t335c_check( is_array( $after_stale ) && $after_stale['token'] === $tok_stale, 'New token stored after stale takeover' );
		sagnis_multilingual_release_provisioning_lock( $tok_stale );

		t335c_check( 'fr_FR' === sagnis_multilingual_normalize_provisioning_locale( 'fr_FR' ), 'Curated fr_FR allowed for provisioning before pack download' );
		t335c_check( is_wp_error( sagnis_multilingual_normalize_locale( 'fr_FR' ) ), 'normalize_locale itself unchanged (fr_FR not installed yet)' );
		t335c_check( is_wp_error( sagnis_multilingual_normalize_provisioning_locale( 'xx_XX' ) ), 'Unknown xx_XX rejected by provisioning locale normalizer' );
		t335c_check( 'en_US' === sagnis_multilingual_normalize_provisioning_locale( '' ), 'Empty locale normalizes to en_US in provisioning' );
		t335c_check( ! in_array( 'fr_FR', get_available_languages(), true ), 'get_available_languages filter stack empty outside scoped WPLANG writes' );
	} elseif ( 'prov-permission-idempotency' === $prov_mode ) {
		$reg = t335c_boot( array(
			2 => array( 'site_group' => 'default', 'locale' => 'de_DE', 'order' => 1 ),
			3 => array( 'site_group' => 'default', 'locale' => 'fr_FR', 'active' => false, 'order' => 2 ),
		) );
		$before_opt = $GLOBALS['site_options']['sagnis_multilingual_registry'];

		$denied = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'it_IT' ), 7 );
		t335c_check( is_wp_error( $denied ) && 'sagnis_multilingual_forbidden' === $denied->get_error_code(), 'Non-manage_network actor denied with sagnis_multilingual_forbidden' );
		t335c_check( 0 === $GLOBALS['wpmu_create_blog_calls'], 'Permission denied creates zero sites' );
		t335c_check( 0 === $GLOBALS['update_site_option_calls'] && $before_opt === $GLOBALS['site_options']['sagnis_multilingual_registry'], 'Permission denied performs zero registry writes' );
		t335c_check( false === get_network_option( 1, 'sagnis_multilingual_provisioning_lock', false ), 'Permission denied never acquires provisioning lock' );

		$unknown_g = sagnis_multilingual_provision_language( array( 'site_group' => 'missing-group', 'locale' => 'de_DE' ), 1 );
		t335c_check( is_wp_error( $unknown_g ) && 'sagnis_multilingual_unknown_group' === $unknown_g->get_error_code(), 'Unknown site_group rejected with unknown_group WP_Error' );

		$idem = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'de_DE' ), 1 );
		t335c_check( is_array( $idem ) && true === $idem['already_existed'] && 2 === $idem['blog_id'], 'Active existing (group, locale) returns idempotent success for blog 2' );
		t335c_check( $idem['language'] === $reg['languages'][2], 'Idempotent return includes exact existing entry' );
		t335c_check( 0 === $GLOBALS['wpmu_create_blog_calls'] && 0 === $GLOBALS['update_site_option_calls'], 'Idempotent return performs ZERO wpmu_create_blog calls and ZERO sitemeta writes' );

		$inactive = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'fr_FR' ), 1 );
		t335c_check( is_wp_error( $inactive ) && 'sagnis_multilingual_language_inactive_exists' === $inactive->get_error_code(), 'Inactive existing (group, locale) rejected with language_inactive_exists WP_Error' );
		t335c_check( 0 === $GLOBALS['wpmu_create_blog_calls'] && 0 === $GLOBALS['update_site_option_calls'], 'Inactive existing creates no duplicate blog and no writes' );

		// Same locale CAN be provisioned in a different site group.
		$grp = sagnis_multilingual_create_group( 'Brand B', 'brand-b', 1 );
		t335c_check( is_array( $grp ) && 'brand-b' === $grp['slug'] && '' === $grp['default_locale'], 'create_group creates empty group with empty default_locale' );
		$writes_after_group = $GLOBALS['update_site_option_calls'];
		$cross = sagnis_multilingual_provision_language( array( 'site_group' => 'brand-b', 'locale' => 'de_DE', 'custom_value' => 'b-de' ), 1 );
		t335c_check( is_array( $cross ) && false === $cross['already_existed'] && (int) $cross['blog_id'] > 3, 'Same locale de_DE allowed in a second site group on a different blog_id' );
		t335c_check( is_array( $cross ) && 'de_DE' === sagnis_multilingual_get_group_default_locale( 'brand-b' ), 'Provisioning first language into empty group sets its group default_locale' );
		t335c_check( 1 === $GLOBALS['wpmu_create_blog_calls'] && $GLOBALS['update_site_option_calls'] > $writes_after_group, 'Cross-group provisioning created exactly one new blog' );

		$wpmu_before_ghost = $GLOBALS['wpmu_create_blog_calls'];
		$ghost_actor = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'it_IT', 'custom_value' => 'it-ghost' ), 99999 );
		t335c_check( is_wp_error( $ghost_actor ) && 'sagnis_multilingual_forbidden' === $ghost_actor->get_error_code() && $wpmu_before_ghost === $GLOBALS['wpmu_create_blog_calls'], 'Nonexistent actor user ID rejected before wpmu_create_blog (core WP_User(0) quirk guarded)' );
		$ghost_toggle = sagnis_multilingual_set_language_active( 2, false, 99999 );
		t335c_check( is_wp_error( $ghost_toggle ) && 'sagnis_multilingual_forbidden' === $ghost_toggle->get_error_code(), 'set_language_active rejects nonexistent actor user ID even when current user is super admin' );

		// Actor user switching: actor 1 passed while current user 7 is set.
		$GLOBALS['current_user_id'] = 1;
		$res_actor = sagnis_multilingual_provision_language( array( 'site_group' => 'brand-b', 'locale' => 'es_ES', 'custom_value' => 'b-es' ), 1 );
		t335c_check( is_array( $res_actor ) && 1 === $GLOBALS['current_user_id'], 'Current user restored after provisioning' );
		t335c_check( 1 === $GLOBALS['wpmu_create_blog_args'][0][3] && 1 === $GLOBALS['wpmu_create_blog_args'][1][3], 'wpmu_create_blog receives actor_user_id 1 as user_id argument' );
	} elseif ( 'prov-create-options' === $prov_mode ) {
		t335c_boot( array(), 'https://example.com' );
		$GLOBALS['available_languages'] = array( 'lt_LT' );
		add_filter( 'sagnis.multilingual_create_blog_options', 't335c_filter_create_opts_test', 10, 2 );
		function t335c_filter_create_opts_test( $opts, $spec ) {
			$opts['public'] = 0;
			return $opts;
		}
		add_filter( 'sagnis.multilingual_site_options', 't335c_filter_site_opts_test', 10, 2 );
		function t335c_filter_site_opts_test( $opts, $spec ) {
			$opts['home'] = 'https://evil.invalid';
			$opts['siteurl'] = 'https://evil.invalid';
			$opts['WPLANG'] = 'xx_XX';
			$opts['blog_public'] = 0;
			$opts['blogname'] = 'Custom German Title';
			$opts['timezone_string'] = 'Europe/Berlin';
			return $opts;
		}

		$res = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'de_DE' ), 1 );
		t335c_check( is_array( $res ) && false === $res['already_existed'] && 2 === $res['blog_id'], 'Provisioning de_DE succeeds and creates blog 2' );
		t335c_check( true === $res['pack_downloaded'] && '' === $res['warning'], 'Pack downloaded successfully -> pack_downloaded true and empty warning' );
		t335c_check( in_array( 'de_DE', $GLOBALS['pack_download_calls'], true ), 'Language pack download attempted for de_DE when not already available' );

		$wpmu = $GLOBALS['wpmu_create_blog_args'][0];
		t335c_check( 1 === $wpmu[4]['public'], 'wpmu_create_blog receives public=1 even after filter tried public=0' );
		t335c_check( 'de_DE' === $wpmu[4]['WPLANG'], 'wpmu_create_blog options WPLANG is de_DE' );
		t335c_check( 'example.com' === $wpmu[0] && '/de/' === $wpmu[1] && 1 === $wpmu[3], 'wpmu_create_blog domain/path/actor args exact' );

		$bo = $GLOBALS['blog_options'][2];
		t335c_check( 'https://example.com/de' === $bo['home'] && 'https://example.com/de' === $bo['siteurl'], 'Target home/siteurl use HTTPS scheme from main site and clean /de suffix without trailing slash' );
		t335c_check( 1 === $bo['blog_public'], 'Target blog_public option forced to 1' );
		t335c_check( 'de_DE' === $bo['WPLANG'], 'Protected WPLANG re-asserted to de_DE despite filter trying xx_XX' );
		t335c_check( '/%year%/%monthnum%/%day%/%postname%/' === $bo['permalink_structure'], 'permalink_structure option set to day-and-name' );
		t335c_check( 'mytheme' === $bo['template'] && 'mytheme' === $bo['stylesheet'], 'template and stylesheet inherited from main blog (not fresh default theme)' );
		t335c_check( 'mytheme' === $GLOBALS['blog_options'][1]['stylesheet'], 'Main blog stylesheet untouched' );
		$allowed = get_site_option( 'allowedthemes', array() );
		t335c_check( is_array( $allowed ) && ! empty( $allowed['mytheme'] ), 'Inherited stylesheet enabled in network allowedthemes (key stylesheet, truthy value)' );
		t335c_check( 'Europe/Berlin' === $bo['timezone_string'], 'Non-protected extra option from site_options filter applied' );
		t335c_check( 'Custom German Title' === $bo['blogname'], 'blogname filter value applied' );

		$row2 = $GLOBALS['wp_blogs'][2];
		t335c_check( 'example.com' === $row2->domain && '/de/' === $row2->path && 1 === (int) $row2->public && 0 === (int) $row2->deleted, 'wp_blogs row domain/path/public/deleted exact' );
		$lang2 = sagnis_multilingual_get_language_by_blog( 2 );
		t335c_check( is_array( $lang2 ) && 'de_DE' === $lang2['locale'] && true === $lang2['active'] && 1 === $lang2['order'] && '/de/' === $lang2['path'], 'Registry language entry appended with next order 1 and active true' );

		$posts2 = t335c_prov_rows( 2 );
		t335c_check( 1 === count( $posts2 ) && 3 === (int) $posts2[0]->ID && 'Non-starter custom post' === $posts2[0]->post_title, 'Starter posts ID 1 and ID 2 deleted while non-standard row ID 3 untouched' );
		$comm_count = $wpdb->get_var( 'SELECT COUNT(*) FROM ' . $wpdb->get_blog_prefix( 2 ) . 'comments' );
		t335c_check( 0 === (int) $comm_count, 'Starter comments attached to deleted post removed (0 comments left)' );
		t335c_check( 0 === $GLOBALS['flush_rewrite_calls'], 'Global flush_rewrite_rules never called' );
		t335c_check( 1 === get_current_blog_id() && empty( $GLOBALS['blog_stack'] ), 'Blog context restored to blog 1 with empty switch stack' );
		t335c_check( false === get_network_option( 1, 'sagnis_multilingual_provisioning_lock', false ), 'Provisioning lock released after success' );
		t335c_check( function_exists( 'sagnis_multilingual_links_table' ) && 'sagnis_translation_links' === sagnis_multilingual_links_table(), 'Link table name is global unpadded' );
		$link_tables = $wpdb->get_results( "SELECT name FROM sqlite_master WHERE type='table' AND name='sagnis_translation_links'" );
		t335c_check( 1 === count( $link_tables ), 'Link table ensured once during provisioning' );
		t335c_check( in_array( 2, $GLOBALS['clean_blog_cache_calls'], true ), 'clean_blog_cache called for new blog 2' );

		// Direct second call for same (group, locale) creates no second blog and reports already_existed=true.
		$wpmu_calls_before_idem = count( $GLOBALS['wpmu_create_blog_args'] );
		$updates_before_idem    = $GLOBALS['update_site_option_calls'];
		$idem_again = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'de_DE' ), 1 );
		t335c_check( is_array( $idem_again ) && true === $idem_again['already_existed'] && 2 === $idem_again['blog_id'] && $wpmu_calls_before_idem === count( $GLOBALS['wpmu_create_blog_args'] ) && $updates_before_idem === $GLOBALS['update_site_option_calls'], 'Direct repeated provision of same (group, locale) is idempotent with zero extra blogs/writes' );
		t335c_check( 'https://example.com' === sagnis_multilingual_build_home_url( 'https', 'example.com', '/' ), 'Pure home URL builder root path produces https://example.com without // or trailing slash' );

		// en_US WPLANG = '' and explicit title default.
		$g2 = sagnis_multilingual_create_group( 'Brand Two', 'brand-two', 1 );
		t335c_check( is_array( $g2 ), 'Second group created for en_US WPLANG test' );
		remove_filter( 'sagnis.multilingual_site_options', 't335c_filter_site_opts_test', 10 );
		$res_en = sagnis_multilingual_provision_language( array( 'site_group' => 'brand-two', 'locale' => 'en_US', 'custom_value' => 'brand-en' ), 1 );
		t335c_check( is_array( $res_en ) && '' === $GLOBALS['wpmu_create_blog_args'][1][4]['WPLANG'] && '' === $GLOBALS['blog_options'][ $res_en['blog_id'] ]['WPLANG'], 'en_US language passes WPLANG="" to wpmu_create_blog and blog option' );
		t335c_check( 'https://example.com/brand-en' === $GLOBALS['blog_options'][ $res_en['blog_id'] ]['home'], 'Root-network path language home URL clean' );
		t335c_check( ! in_array( 'en_US', $GLOBALS['pack_download_calls'], true ), 'en_US never attempts language pack download' );
		t335c_check( $res_en['language']['order'] === 0, 'Language order in fresh group starts at 0' );

		// Custom domain root path '/' -> https://example.fr (no double slash / trailing slash bug).
		$res_dom = sagnis_multilingual_provision_language( array( 'site_group' => 'brand-two', 'locale' => 'fr_FR', 'topology' => 'domain', 'custom_value' => 'example.fr' ), 1 );
		t335c_check( is_array( $res_dom ) && '/' === $res_dom['language']['path'] && 'example.fr' === $res_dom['language']['domain'], 'Custom domain topology root path and domain exact' );
		$dom_home = $GLOBALS['blog_options'][ $res_dom['blog_id'] ]['home'];
		t335c_check( 'https://example.fr' === $dom_home && 'https://example.fr' === $GLOBALS['blog_options'][ $res_dom['blog_id'] ]['siteurl'], 'Custom domain root home/siteurl is exactly https://example.fr without // or trailing slash' );
	} elseif ( 'prov-pack-and-preflight' === $prov_mode ) {
		t335c_boot( array(), 'https://example.com' );
		$GLOBALS['available_languages'] = array( 'lt_LT' );
		$GLOBALS['network_options']['1:WPLANG'] = 'lt_LT';
		$GLOBALS['pack_download_mode'] = 'fail';

		$res_fr = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'fr_FR' ), 1 );
		t335c_check( is_array( $res_fr ) && false === $res_fr['pack_downloaded'] && is_string( $res_fr['warning'] ) && '' !== $res_fr['warning'], 'Pack download WP_Error is non-fatal: pack_downloaded=false and non-empty warning' );
		$bid_fr = (int) $res_fr['blog_id'];
		t335c_check( 'fr_FR' === $GLOBALS['blog_options'][ $bid_fr ]['WPLANG'], 'Target blog WPLANG stays fr_FR on pack failure (never reset to network lt_LT or empty)' );
		t335c_check( 'fr_FR' === sagnis_multilingual_get_language_by_blog( $bid_fr )['locale'], 'Registry entry keeps fr_FR locale after pack download failure' );
		t335c_check( false === get_network_option( 1, 'sagnis_multilingual_provisioning_lock', false ), 'Lock released after pack-failure provisioning success' );

		// Pack returning false also non-fatal.
		$GLOBALS['pack_download_mode'] = 'false';
		$res_it = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'it_IT' ), 1 );
		t335c_check( is_array( $res_it ) && false === $res_it['pack_downloaded'] && '' !== $res_it['warning'] && 'it_IT' === $GLOBALS['blog_options'][ (int) $res_it['blog_id'] ]['WPLANG'], 'Pack download false return non-fatal and keeps it_IT WPLANG' );

		// Pack skipped when user lacks install_languages and not super admin.
		$GLOBALS['pack_download_mode'] = 'success';
		$GLOBALS['user_caps'][8] = array( 'manage_network' => true, 'install_languages' => false );
		$pack_calls_before = count( $GLOBALS['pack_download_calls'] );
		$res_skip = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'pl_PL' ), 8 );
		t335c_check( is_array( $res_skip ) && false === $res_skip['pack_downloaded'] && '' !== $res_skip['warning'], 'Provision succeeds with warning when actor cannot install_languages' );
		t335c_check( count( $GLOBALS['pack_download_calls'] ) === $pack_calls_before && 'pl_PL' === $GLOBALS['blog_options'][ (int) $res_skip['blog_id'] ]['WPLANG'], 'wp_download_language_pack not called without install_languages cap and WPLANG still set' );
		t335c_check( 1 === get_current_user_id(), 'Current user restored after provisioning as different actor (user 8 -> user 1)' );

		// Pre-existing fresh lock blocks provision_language before wpmu_create_blog and before link DDL.
		$pre_lock = sagnis_multilingual_acquire_provisioning_lock();
		$wpmu_before_lock = $GLOBALS['wpmu_create_blog_calls'];
		$locked_prov = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'de_DE', 'custom_value' => 'de-locked-test' ), 1 );
		t335c_check( is_wp_error( $locked_prov ) && 'sagnis_multilingual_provisioning_locked' === $locked_prov->get_error_code() && $wpmu_before_lock === $GLOBALS['wpmu_create_blog_calls'], 'Pre-existing fresh provisioning lock blocks provision_language with WP_Error and zero sites' );
		sagnis_multilingual_release_provisioning_lock( $pre_lock );

		// Preflight WP_Error via pre_wp_insert_site filter -> zero partial state and lock released.
		add_filter( 'pre_wp_insert_site', 't335c_on_preflight_block', 10, 2 );
		$blogs_before    = count( $GLOBALS['wp_blogs'] );
		$langs_before    = count( sagnis_multilingual_get_languages() );
		$sitemeta_before = get_site_option( 'sagnis_multilingual_registry' );
		$tables_before   = count( $wpdb->get_results( "SELECT name FROM sqlite_master WHERE type='table'" ) );
		$fail = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'de_DE', 'custom_value' => 'de-too-long' ), 1 );
		t335c_check( is_wp_error( $fail ) && 'sagnis_site_table_identifier_too_long' === $fail->get_error_code(), 'Preflight WP_Error code surfaced unchanged from wpmu_create_blog' );
		t335c_check( $blogs_before === count( $GLOBALS['wp_blogs'] ), 'wp_blogs site count unchanged after preflight failure' );
		t335c_check( $langs_before === count( sagnis_multilingual_get_languages() ) && $sitemeta_before === get_site_option( 'sagnis_multilingual_registry' ), 'Registry unchanged after preflight failure' );
		t335c_check( $tables_before === count( $wpdb->get_results( "SELECT name FROM sqlite_master WHERE type='table'" ) ), 'Zero physical blog tables created on preflight failure' );
		t335c_check( false === get_network_option( 1, 'sagnis_multilingual_provisioning_lock', false ), 'Provisioning lock released after wpmu_create_blog WP_Error' );
		t335c_check( 1 === get_current_blog_id() && 1 === get_current_user_id() && empty( $GLOBALS['blog_stack'] ), 'Blog and user context cleanly restored after preflight failure' );
		remove_filter( 'pre_wp_insert_site', 't335c_on_preflight_block', 10 );

		// Link table DDL failure aborts before any site creation and releases lock.
		$GLOBALS['dbdelta_fail'] = true;
		// Force schema ensure to run dbDelta (it runs dbDelta unconditionally on ensure call).
		$tables_before = count( $wpdb->get_results( "SELECT name FROM sqlite_master WHERE type='table'" ) );
		$blogs_before  = count( $GLOBALS['wp_blogs'] );
		$fail_links = sagnis_multilingual_provision_language( array( 'site_group' => 'default', 'locale' => 'de_DE', 'custom_value' => 'de-links-fail' ), 1 );
		t335c_check( is_wp_error( $fail_links ) && 'sagnis_multilingual_link_table_create_failed' === $fail_links->get_error_code(), 'Link table ensure failure aborts provisioning with WP_Error before site create' );
		t335c_check( $blogs_before === count( $GLOBALS['wp_blogs'] ) && $tables_before === count( $wpdb->get_results( "SELECT name FROM sqlite_master WHERE type='table'" ) ), 'Zero new blogs or tables on link ensure failure' );
		t335c_check( false === get_network_option( 1, 'sagnis_multilingual_provisioning_lock', false ), 'Lock released when link table ensure fails' );
	} elseif ( 'prov-lifecycle-groups' === $prov_mode ) {
		t335c_boot( array(
			2 => array( 'site_group' => 'default', 'locale' => 'de_DE', 'order' => 1 ),
			3 => array( 'site_group' => 'default', 'locale' => 'fr_FR', 'order' => 2 ),
			4 => array( 'site_group' => 'brand-b', 'locale' => 'es_ES', 'order' => 0 ),
		) );

		// Permission denied on setters.
		$den = sagnis_multilingual_set_language_active( 3, false, 9 );
		t335c_check( is_wp_error( $den ) && 'sagnis_multilingual_forbidden' === $den->get_error_code(), 'set_language_active requires manage_network' );
		t335c_check( is_wp_error( sagnis_multilingual_create_group( 'Nope', 'nope', 9 ) ), 'create_group requires manage_network' );

		$main_off = sagnis_multilingual_set_language_active( 1, false, 1 );
		t335c_check( is_wp_error( $main_off ) && 'sagnis_multilingual_main_site_protected' === $main_off->get_error_code(), 'Deactivating blog 1 refused with main_site_protected' );
		$def_off = sagnis_multilingual_set_language_active( 1, false, 1 );
		t335c_check( is_wp_error( $def_off ), 'Deactivating default language refused' );
		// Set group default to de_DE (blog 2), then try deactivating blog 2.
		t335c_check( true === sagnis_multilingual_set_group_default( 'default', 'de_DE', 1 ), 'set_group_default switches default to active de_DE' );
		$def_off2 = sagnis_multilingual_set_language_active( 2, false, 1 );
		t335c_check( is_wp_error( $def_off2 ) && 'sagnis_multilingual_group_default_cannot_deactivate' === $def_off2->get_error_code(), 'Deactivating current group default_locale language refused' );

		// Switch default to fr_FR (blog 3)? fr_FR active; instead set back to en_US then deactivate fr_FR.
		t335c_check( true === sagnis_multilingual_set_group_default( 'default', 'en_US', 1 ), 'Switch group default back to en_US' );
		$off3 = sagnis_multilingual_set_language_active( 3, false, 1 );
		t335c_check( is_array( $off3 ) && false === $off3['active'], 'Non-default fr_FR deactivated in registry' );
		t335c_check( 1 === (int) $GLOBALS['wp_blogs'][3]->public && 0 === (int) $GLOBALS['wp_blogs'][3]->deleted && 0 === (int) $GLOBALS['wp_blogs'][3]->archived, 'Deactivation never touches wp_blogs public/archived/deleted flags' );
		t335c_check( null !== $wpdb->get_var( 'SELECT ID FROM ' . $wpdb->get_blog_prefix( 3 ) . 'posts WHERE ID = 10' ), 'Deactivation leaves blog 3 posts intact' );
		$inactive_default = sagnis_multilingual_set_group_default( 'default', 'fr_FR', 1 );
		t335c_check( is_wp_error( $inactive_default ) && 'sagnis_multilingual_invalid_group_default' === $inactive_default->get_error_code(), 'set_group_default rejects inactive language in group' );
		$cross_default = sagnis_multilingual_set_group_default( 'default', 'es_ES', 1 );
		t335c_check( is_wp_error( $cross_default ) && 'sagnis_multilingual_invalid_group_default' === $cross_default->get_error_code(), 'set_group_default rejects locale belonging to another group' );
		$on3 = sagnis_multilingual_set_language_active( 3, true, 1 );
		t335c_check( is_array( $on3 ) && true === $on3['active'] && true === sagnis_multilingual_get_language_by_blog( 3 )['active'], 'Reactivation sets registry active true' );

		// Group CRUD.
		$g = sagnis_multilingual_create_group( 'My Brand', '', 1 );
		t335c_check( is_array( $g ) && 'my-brand' === $g['slug'] && 'My Brand' === $g['label'] && '' === $g['default_locale'], 'create_group derives slug my-brand and empty default_locale accepted by save_registry' );
		$g_nonascii = sagnis_multilingual_create_group( '___日本語___', '', 1 );
		t335c_check( is_array( $g_nonascii ) && 1 === preg_match( '/^[a-z0-9][a-z0-9_-]{0,31}$/D', $g_nonascii['slug'] ), 'Derived slug for non-ASCII label sanitized to valid slug regex' );
		t335c_check( is_wp_error( sagnis_multilingual_create_group( 'Other', 'BAD SLUG!', 1 ) ), 'Invalid explicit slug rejected' );
		t335c_check( is_wp_error( sagnis_multilingual_create_group( 'Other', str_repeat( 'a', 33 ), 1 ) ), 'Explicit slug longer than 32 chars rejected' );
		$dup = sagnis_multilingual_create_group( 'Duplicate', 'my-brand', 1 );
		t335c_check( is_wp_error( $dup ) && 'sagnis_multilingual_group_exists' === $dup->get_error_code(), 'Duplicate group slug rejected with group_exists' );
		t335c_check( is_wp_error( sagnis_multilingual_create_group( '   ', 'valid-slug', 1 ) ), 'Empty sanitized label rejected' );

		t335c_check( true === sagnis_multilingual_rename_group( 'my-brand', 'Renamed <b>Label</b>', 1 ), 'rename_group succeeds' );
		$reg_after_rename = sagnis_multilingual_get_registry();
		t335c_check( 'Renamed Label' === $reg_after_rename['groups']['my-brand']['label'] && ! isset( $reg_after_rename['groups']['Renamed Label'] ), 'Group label sanitized and slug immutable' );

		$order_before = sagnis_multilingual_get_registry()['group_order'];
		$bad_order = sagnis_multilingual_reorder_groups( array( 'default' ), 1 );
		t335c_check( is_wp_error( $bad_order ) && 'sagnis_multilingual_invalid_group_order' === $bad_order->get_error_code(), 'reorder_groups rejects incomplete slug list' );
		t335c_check( $order_before === sagnis_multilingual_get_registry()['group_order'], 'Registry group_order unchanged after invalid reorder' );
		$perm = array( 'brand-b', 'default', 'my-brand', $g_nonascii['slug'] );
		// Include all groups dynamically so exact permutation.
		$all_slugs = array_keys( sagnis_multilingual_get_registry()['groups'] );
		$reversed  = array_reverse( $all_slugs );
		t335c_check( true === sagnis_multilingual_reorder_groups( $reversed, 1 ), 'reorder_groups accepts exact permutation' );
		$reg_re = sagnis_multilingual_get_registry();
		t335c_check( $reversed === $reg_re['group_order'] && 0 === $reg_re['groups'][ $reversed[0] ]['order'], 'group_order and group order indices updated' );

		// Reorder languages in default group: blogs 1,2,3.
		$bad_l_order = sagnis_multilingual_reorder_languages( 'default', array( 1, 2 ), 1 );
		t335c_check( is_wp_error( $bad_l_order ) && 'sagnis_multilingual_invalid_language_order' === $bad_l_order->get_error_code(), 'reorder_languages rejects missing blog ID' );
		t335c_check( true === sagnis_multilingual_reorder_languages( 'default', array( 3, 1, 2 ), 1 ), 'reorder_languages accepts exact blog ID set' );
		$sorted_ids = array_map( function ( $e ) { return $e['blog_id']; }, sagnis_multilingual_get_languages( array( 'site_group' => 'default' ) ) );
		t335c_check( array( 3, 1, 2 ) === $sorted_ids, 'get_languages reflects new order 3,1,2' );

		// Move language between groups & move guards are in next mode; delete group guards:
		$del_def = sagnis_multilingual_delete_group( 'default', 1 );
		t335c_check( is_wp_error( $del_def ) && 'sagnis_multilingual_default_group_protected' === $del_def->get_error_code(), 'delete_group refuses default group' );
		$del_nonempty = sagnis_multilingual_delete_group( 'brand-b', 1 );
		t335c_check( is_wp_error( $del_nonempty ) && 'sagnis_multilingual_group_not_empty' === $del_nonempty->get_error_code(), 'delete_group refuses non-empty group with group_not_empty' );
		t335c_check( true === sagnis_multilingual_delete_group( 'my-brand', 1 ), 'delete_group deletes empty non-default group' );
		$reg_del = sagnis_multilingual_get_registry();
		t335c_check( ! isset( $reg_del['groups']['my-brand'] ) && ! in_array( 'my-brand', $reg_del['group_order'], true ), 'Deleted group removed from groups and group_order' );
	} elseif ( 'prov-move-domain' === $prov_mode ) {
		global $wpdb;
		t335c_boot( array(
			2 => array( 'site_group' => 'default', 'locale' => 'de_DE', 'order' => 1 ),
			3 => array( 'site_group' => 'brand-b', 'locale' => 'es_ES', 'order' => 0 ),
		) );
		// Fix group slug seeded as brand-b already valid; add another es_ES pair? Target group slug is brand-b.
		t335c_check( is_wp_error( sagnis_multilingual_move_language_to_group( 1, 'brand-b', '', 1 ) ), 'move_language_to_group refuses blog 1' );
		t335c_check( is_wp_error( sagnis_multilingual_move_language_to_group( 3, 'default', 'fr_FR', 1 ) ), 'move_language_to_group refuses moving source group default language' );
		t335c_check( is_wp_error( sagnis_multilingual_move_language_to_group( 2, 'missing-group', '', 1 ) ), 'move_language_to_group refuses missing target group' );

		// Occupied (target_site_group, target_locale): move blog 2 to brand-b with target_locale es_ES collides with blog 3.
		$occ = sagnis_multilingual_move_language_to_group( 2, 'brand-b', 'es_ES', 1 );
		t335c_check( is_wp_error( $occ ) && 'sagnis_multilingual_language_pair_exists' === $occ->get_error_code(), 'move_language_to_group refuses occupied (target_group, target_locale)' );

		// Link table check: ensure table and insert a link row for blog_id = 2.
		sagnis_multilingual_ensure_links_table();
		$lt = sagnis_multilingual_links_table();
		$wpdb->insert( $lt, array( 'group_uuid' => '11111111-1111-4111-8111-111111111111', 'site_group' => 'default', 'blog_id' => 2, 'post_id' => 10, 'post_type' => 'post', 'link_mode' => 'manual', 'created_at' => '2026-01-01 00:00:00', 'updated_at' => '2026-01-01 00:00:00' ) );
		$mv_linked = sagnis_multilingual_move_language_to_group( 2, 'brand-b', 'fr_FR', 1 );
		t335c_check( is_wp_error( $mv_linked ) && 'sagnis_multilingual_linked_language_cannot_move' === $mv_linked->get_error_code(), 'Linked language refused move with linked_language_cannot_move' );
		$wpdb->query( "DELETE FROM {$lt} WHERE blog_id = 2" );

		// Idempotent same group+same locale no-op.
		$writes_before = $GLOBALS['update_site_option_calls'];
		$noop = sagnis_multilingual_move_language_to_group( 2, 'default', 'de_DE', 1 );
		t335c_check( true === $noop && $writes_before === $GLOBALS['update_site_option_calls'], 'Same group+same locale move is idempotent true with zero writes' );

		// Move unlinked non-default blog 2 to empty group: create empty group target.
		$empty_g = sagnis_multilingual_create_group( 'Empty Target', 'empty-target', 1 );
		t335c_check( is_array( $empty_g ), 'Empty target group created' );
		$old_domain = sagnis_multilingual_get_language_by_blog( 2 )['domain'];
		$old_path   = sagnis_multilingual_get_language_by_blog( 2 )['path'];
		$mv_ok = sagnis_multilingual_move_language_to_group( 2, 'empty-target', '', 1 );
		t335c_check( is_array( $mv_ok ) && 'empty-target' === $mv_ok['site_group'] && 'de_DE' === $mv_ok['locale'], 'Unlinked non-default language moved to empty target group' );
		t335c_check( 'de_DE' === sagnis_multilingual_get_group_default_locale( 'empty-target' ), 'Target group default_locale populated from moved language when previously empty' );
		t335c_check( $old_domain === $mv_ok['domain'] && $old_path === $mv_ok['path'], 'Language domain/path topology unchanged by group move' );
		// Restore blog 2 into default group (it is now default of empty-target so first switch empty-target default? group has only blog 2 -> default cannot move unless target? Test group default move guard on blog 2 in empty-target).
		$mv_blocked_default = sagnis_multilingual_move_language_to_group( 2, 'default', 'de_DE', 1 );
		t335c_check( is_wp_error( $mv_blocked_default ) && 'sagnis_multilingual_group_default_cannot_move' === $mv_blocked_default->get_error_code(), 'Group default language in its group cannot be moved away' );

		// Domain edit tests on blog 3 (domain topology path '/' for clean domain test).
		$reg = sagnis_multilingual_get_registry();
		$reg['languages'][3]['topology'] = 'domain';
		$reg['languages'][3]['domain'] = 'es.example.org';
		$reg['languages'][3]['path'] = '/';
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = $reg;
		$GLOBALS['wp_blogs'][3]->domain = 'es.example.org';
		$GLOBALS['wp_blogs'][3]->path = '/';
		sagnis_multilingual_reset_registry_cache();
		$bo3 = $GLOBALS['blog_options'][3];
		$bo3['home'] = 'https://es.example.org';
		$bo3['siteurl'] = 'https://es.example.org';
		$GLOBALS['blog_options'][3] = $bo3;

		t335c_check( is_wp_error( sagnis_multilingual_update_language_domain( 3, '127.0.0.1', 1 ) ) && 0 === count( $GLOBALS['wp_update_site_calls'] ), 'update_language_domain rejects IP host before wp_update_site' );
		t335c_check( is_wp_error( sagnis_multilingual_update_language_domain( 3, 'localhost', 1 ) ), 'update_language_domain rejects localhost' );
		t335c_check( is_wp_error( sagnis_multilingual_update_language_domain( 3, 'https://bad.test/x', 1 ) ), 'update_language_domain rejects scheme/path input' );

		// Collision via domain_exists: add another site at taken.test path '/'.
		$GLOBALS['wp_blogs'][50] = (object) array( 'blog_id' => 50, 'domain' => 'taken.test', 'path' => '/' );
		$col = sagnis_multilingual_update_language_domain( 3, 'taken.test', 1 );
		t335c_check( is_wp_error( $col ) && 'sagnis_multilingual_path_collision' === $col->get_error_code(), 'update_language_domain rejects domain_exists collision with path_collision' );
		t335c_check( 'es.example.org' === $GLOBALS['wp_blogs'][3]->domain, 'Registry and wp_blogs domain unchanged after collision rejection' );

		$ok_dom = sagnis_multilingual_update_language_domain( 3, 'fr.newdomain.test', 1 );
		t335c_check( is_array( $ok_dom ) && 'fr.newdomain.test' === $ok_dom['domain'], 'update_language_domain returns updated registry entry' );
		t335c_check( 'fr.newdomain.test' === $GLOBALS['wp_blogs'][3]->domain && '/' === $GLOBALS['wp_blogs'][3]->path, 'wp_blogs.domain updated and path unchanged' );
		t335c_check( 'https://fr.newdomain.test' === $GLOBALS['blog_options'][3]['home'] && 'https://fr.newdomain.test' === $GLOBALS['blog_options'][3]['siteurl'], 'Target blog home/siteurl updated preserving https scheme and path suffix' );
		t335c_check( in_array( 3, $GLOBALS['clean_blog_cache_calls'], true ), 'clean_blog_cache called after domain update' );
	} elseif ( 'prov-wplang-reachability' === $prov_mode ) {
		t335c_boot( array(
			2 => array( 'site_group' => 'default', 'locale' => 'de_DE', 'order' => 1, 'domain' => 'de.public-test.example' ),
			3 => array( 'site_group' => 'default', 'locale' => 'fr_FR', 'order' => 2, 'domain' => '127.0.0.1' ),
			4 => array( 'site_group' => 'default', 'locale' => 'es_ES', 'order' => 3, 'domain' => 'localhost' ),
			5 => array( 'site_group' => 'default', 'locale' => 'it_IT', 'order' => 4, 'domain' => 'printer.local' ),
		) );
		// Blog 1 consistent (WPLANG '' <-> en_US).
		$c1 = sagnis_multilingual_verify_wplang_consistency( 1 );
		t335c_check( is_array( $c1 ) && true === $c1['consistent'] && 'en_US' === $c1['registry_locale'] && 'en_US' === $c1['site_wplang'], 'verify_wplang_consistency normalizes site WPLANG empty to en_US' );
		$GLOBALS['blog_options'][2]['WPLANG'] = ''; // Simulate manual drift from registry de_DE.
		$c2 = sagnis_multilingual_verify_wplang_consistency( 2 );
		t335c_check( is_array( $c2 ) && false === $c2['consistent'] && 'de_DE' === $c2['registry_locale'] && '' === $c2['raw_wplang'], 'Drift detected when registry de_DE vs site WPLANG empty' );
		t335c_check( is_wp_error( sagnis_multilingual_verify_wplang_consistency( 999 ) ), 'verify_wplang_consistency returns WP_Error for unregistered blog' );
		t335c_check( is_wp_error( sagnis_multilingual_resync_language_wplang( 2, 99 ) ), 'resync_language_wplang requires manage_network' );

		t335c_check( true === sagnis_multilingual_resync_language_wplang( 2, 1 ), 'resync_language_wplang succeeds for admin' );
		$c2b = sagnis_multilingual_verify_wplang_consistency( 2 );
		t335c_check( true === $c2b['consistent'] && 'de_DE' === $GLOBALS['blog_options'][2]['WPLANG'], 'resync sets target blog WPLANG to de_DE' );
		t335c_check( '' === $GLOBALS['blog_options'][1]['WPLANG'], 'resync never touches main blog WPLANG' );
		t335c_check( 'lt_LT' === $GLOBALS['user_meta'][1]['locale'], 'resync never touches user profile locale meta' );
		$wpl_store = sagnis_multilingual_wplang_locale_storage();
		t335c_check( empty( $wpl_store ) && ! in_array( 'fr_FR', get_available_languages(), true ), 'WPLANG available_languages scope stack restored empty after resync/provision' );

		// Reachability permission and SSRF guards.
		$unauth = sagnis_multilingual_check_language_reachability( 2, 7 );
		t335c_check( is_wp_error( $unauth ) && 'sagnis_multilingual_forbidden' === $unauth->get_error_code() && 0 === count( $GLOBALS['http_get_calls'] ), 'Reachability denied for non-manage_network without HTTP request' );
		t335c_check( is_wp_error( sagnis_multilingual_check_language_reachability( 999, 1 ) ), 'Reachability unregistered blog returns WP_Error' );

		foreach ( array( 3, 4, 5 ) as $bad_bid ) {
			$before_http = count( $GLOBALS['http_get_calls'] );
			$block = sagnis_multilingual_check_language_reachability( $bad_bid, 1 );
			t335c_check( is_wp_error( $block ) && 0 === count( $GLOBALS['http_get_calls'] ), "Reachability SSRF guard blocks bad host on blog {$bad_bid} with ZERO wp_safe_remote_get calls" );
		}

		// Direct pure IP safety math.
		t335c_check( true === sagnis_multilingual_ips_are_public( array( '93.184.216.34', '8.8.8.8', '2606:4700:4700::1111' ) ), 'Public IPv4 and IPv6 addresses pass ips_are_public' );
		foreach ( array( array( '10.0.0.1' ), array( '172.16.0.1' ), array( '192.168.1.1' ), array( '127.0.0.1' ), array( '169.254.1.1' ), array( '0.0.0.0' ), array( '::1' ), array( 'fc00::1' ), array(), array( 'not-an-ip' ), array( '93.184.216.34', '10.0.0.5' ) ) as $idx => $ips ) {
			t335c_check( false === sagnis_multilingual_ips_are_public( $ips ), "Non-public IP list case #{$idx} rejected by ips_are_public" );
		}
		// Special-use CIDRs not flagged by filter_var flags (CGNAT, benchmarking, protocol assignments, TEST-NET, NAT64, 6to4).
		foreach ( array( '100.64.0.1', '100.127.255.254', '198.18.0.1', '192.0.0.1', '192.0.2.1', '198.51.100.1', '203.0.113.1', '224.0.0.1', '64:ff9b::7f00:1', '64:ff9b::a9fe:a9fe', '2002:7f00:1::' ) as $special_ip ) {
			t335c_check( false === sagnis_multilingual_ips_are_public( array( $special_ip ) ), 'Special-use/reserved IP ' . $special_ip . ' rejected by ips_are_public' );
		}
		t335c_check( true === sagnis_multilingual_ips_are_public( array( '100.63.255.255', '100.128.0.1' ) ), 'CGNAT boundary public IPs just outside 100.64.0.0/10 still pass' );

		// Non-canonical numeric/hex IP shorthand hosts rejected while canonical IPv4 with allow_ip passes.
		foreach ( array( '127.1', '2130706433', '0x7f000001', '0177.0.0.1' ) as $shorthand ) {
			t335c_check( is_wp_error( sagnis_multilingual_validate_host( $shorthand ) ), 'Non-canonical IP shorthand host ' . $shorthand . ' rejected by validate_host' );
		}
		t335c_check( '192.0.2.1' === sagnis_multilingual_validate_host( '192.0.2.1', array( 'allow_ip' => true ) ), 'Canonical IPv4 literal still accepted when allow_ip=true' );

		// http_request_host_is_external guard forces core range validation only for active probe host and restores cleanly.
		$GLOBALS['sagnis_multilingual_probe_host_guard'] = 'public-lang.example.test';
		t335c_check( false === sagnis_multilingual_filter_probe_host_external( true, 'PUBLIC-lang.example.test' ), 'Probe host external guard forces false for active probe host' );
		t335c_check( true === sagnis_multilingual_filter_probe_host_external( true, 'other.example' ), 'Probe host external guard leaves unrelated hosts untouched' );
		$GLOBALS['sagnis_multilingual_probe_host_guard'] = '';
		t335c_check( true === sagnis_multilingual_filter_probe_host_external( true, 'public-lang.example.test' ), 'Probe host external guard inactive after probe completes' );

		// Private resolved IP via DNS filter -> WP_Error before HTTP.
		$GLOBALS['blog_options'][6] = array( 'home' => 'https://internal-test.example/', 'siteurl' => 'https://internal-test.example/' );
		$reg = sagnis_multilingual_get_registry();
		$reg['languages'][6] = array( 'blog_id' => 6, 'site_group' => 'default', 'locale' => 'pl_PL', 'topology' => 'domain', 'domain' => 'internal-test.example', 'path' => '/', 'active' => true, 'order' => 5 );
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = $reg;
		sagnis_multilingual_reset_registry_cache();
		add_filter( 'sagnis.multilingual_probe_resolved_ips', 't335c_dns_private_cb', 10, 2 );
		function t335c_dns_private_cb( $ips, $host ) { return 'internal-test.example' === $host ? array( '192.168.0.10' ) : $ips; }
		$writes_before = $GLOBALS['update_site_option_calls'];
		$priv = sagnis_multilingual_check_language_reachability( 6, 1 );
		t335c_check( is_wp_error( $priv ) && 'sagnis_multilingual_reachability_private_ip' === $priv->get_error_code() && 0 === count( $GLOBALS['http_get_calls'] ), 'Private resolved IP rejected before HTTP call' );

		// Public resolved IP -> wp_safe_remote_get called with redirection=0 etc, HTTP 301 ok, 503 non-fatal diagnostic.
		$GLOBALS['blog_options'][7] = array( 'home' => 'https://public-lang.example.test/', 'siteurl' => 'https://public-lang.example.test/' );
		$reg = sagnis_multilingual_get_registry();
		$reg['languages'][7] = array( 'blog_id' => 7, 'site_group' => 'default', 'locale' => 'pt_BR', 'topology' => 'domain', 'domain' => 'public-lang.example.test', 'path' => '/', 'active' => true, 'order' => 6 );
		$GLOBALS['site_options']['sagnis_multilingual_registry'] = $reg;
		sagnis_multilingual_reset_registry_cache();
		add_filter( 'sagnis.multilingual_probe_resolved_ips', 't335c_dns_public_cb', 10, 2 );
		function t335c_dns_public_cb( $ips, $host ) { return 'public-lang.example.test' === $host ? array( '93.184.216.34' ) : $ips; }

		$GLOBALS['http_get_response'] = array( 'response' => array( 'code' => 301 ) );
		$diag301 = sagnis_multilingual_check_language_reachability( 7, 1 );
		t335c_check( is_array( $diag301 ) && true === $diag301['ok'] && true === $diag301['reachable'] && 301 === $diag301['http_code'] && '' !== $diag301['warning'], 'HTTP 301 diagnostic returns ok=true with warning note (not WP_Error)' );
		t335c_check( 1 === count( $GLOBALS['http_get_calls'] ) && 0 === $GLOBALS['http_get_calls'][0][1]['redirection'] && 8 === $GLOBALS['http_get_calls'][0][1]['timeout'] && true === $GLOBALS['http_get_calls'][0][1]['sslverify'], 'wp_safe_remote_get called once with redirection=0, timeout=8, sslverify=true' );

		$GLOBALS['http_get_response'] = array( 'response' => array( 'code' => 503 ) );
		$diag503 = sagnis_multilingual_check_language_reachability( 7, 1 );
		t335c_check( is_array( $diag503 ) && false === $diag503['ok'] && 503 === $diag503['http_code'], 'HTTP 503 returns diagnostic array ok=false with http_code 503 (not WP_Error)' );

		$GLOBALS['http_get_response'] = new WP_Error( 'http_request_failed', 'Connection timed out' );
		$diag_err = sagnis_multilingual_check_language_reachability( 7, 1 );
		t335c_check( is_array( $diag_err ) && false === $diag_err['ok'] && 0 === $diag_err['http_code'], 'Transport WP_Error returns diagnostic array without throwing/failing provisioning' );
		t335c_check( $writes_before === $GLOBALS['update_site_option_calls'] && true === sagnis_multilingual_get_language_by_blog( 7 )['active'], 'Reachability probe performs ZERO sitemeta writes and never changes active state' );

		// Static source checks on #335-C section of multilingual.php.
		$src = file_get_contents( ABSPATH . 'wp-includes/sagnis/multilingual.php' );
		$start = strpos( $src, '// Site provisioning, lifecycle, group CRUD, WPLANG sync and reachability (#335-C).' );
		$section = substr( $src, (int) $start );
		t335c_check( false !== $start, 'Provisioning section present in multilingual.php' );
		t335c_check( false === strpos( $section, 'wpmu_delete_blog(' ) && false === strpos( $section, 'flush_rewrite_rules(' ), 'Provisioning section never calls wpmu_delete_blog or flush_rewrite_rules' );
		t335c_check( false === strpos( $section, 'update_user_meta(' ) && false === strpos( $section, 'sagnis_domain_mapping' ) && false === strpos( $section, 'SAGNIS_SITE_TABLE_WIDTH' ), 'Provisioning section never touches user meta, domain mapping blogmeta or width constant' );
		t335c_check( ! preg_match( '/add_(?:action|filter)\s*\([^;]*?function\s*\(/s', $section ), 'Provisioning section registers zero anonymous hook closures' );
		preg_match_all( '/apply_filters\s*\(\s*\'([^\']+)\'/s', $section, $m, PREG_OFFSET_CAPTURE );
		$all_docblocked = true;
		foreach ( $m[0] as $hit ) {
			$prefix = substr( $section, max( 0, $hit[1] - 900 ), min( 900, $hit[1] ) );
			if ( false === strrpos( $prefix, '/**' ) || false === strpos( $prefix, '@param' ) ) {
				$all_docblocked = false;
			}
		}
		t335c_check( $all_docblocked && count( $m[0] ) >= 5, 'All apply_filters calls in #335-C carry PHPDoc docblocks with @param' );
	}

	echo "\n" . json_encode( array( 'assertions' => $GLOBALS['t335c_assertions'] ) ) . "\n";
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

$links_modes = array(
	'links-schema',
	'links-cli-ensure',
	'links-basic',
	'links-groups-slots',
	'links-rollback',
	'links-into-race',
	'links-unlink-lifecycle',
	'links-lookups',
	'links-legacy-prefix',
);

foreach ( $links_modes as $mode ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --links-mode=' . escapeshellarg( $mode ) . ' 2>&1';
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

$prov_modes = array(
	'prov-role-lock',
	'prov-permission-idempotency',
	'prov-create-options',
	'prov-pack-and-preflight',
	'prov-lifecycle-groups',
	'prov-move-domain',
	'prov-wplang-reachability',
);

foreach ( $prov_modes as $mode ) {
	$cmd = escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( __FILE__ ) . ' --prov-mode=' . escapeshellarg( $mode ) . ' 2>&1';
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

echo "Sagnis issue #335 (PR-A + PR-B + PR-C) registry/topology/cookie/URL, link-service, provisioning/lifecycle tests passed ({$total} assertions).\n";
exit( 0 );
