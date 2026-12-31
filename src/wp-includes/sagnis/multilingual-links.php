<?php
/**
 * Sagnis native multilingual cross-blog translation link table and service (#335-B).
 *
 * Source of truth for translation membership is the network-global link table
 * (`$wpdb->base_prefix . 'translation_links'`, never blog-padded). The per-post
 * `_sagnis_translation_group` postmeta value is a 1:1 WXR export/import mirror only
 * and is never read by runtime lookups. All link + mirror writes run inside a single
 * InnoDB transaction; post caches are invalidated only after COMMIT.
 *
 * Schema DDL is strictly version-gated to admin (`is_admin()` + `manage_network` on
 * `admin_init`, or lazy admin/CLI write ensure) and explicit provisioning calls.
 * Front-end GET requests and lookup functions never execute DDL: read helpers run
 * with suppressed SQL errors and return empty arrays when the table is absent.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns the network-global translation links table name.
 *
 * Uses global `$wpdb->base_prefix` directly (never blog-padded, never switch_to_blog).
 *
 * @return string Full table name (e.g. `sagnis_translation_links`).
 */
function sagnis_multilingual_links_table() {
	global $wpdb;
	$base = is_object( $wpdb ) && isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : '';
	return $base . 'translation_links';
}

/**
 * Returns the dbDelta CREATE TABLE statement for the translation links table.
 *
 * Columns and index definitions follow the shared #335 data contract; every column
 * and key sits on its own line using core dbDelta conventions.
 *
 * @return string CREATE TABLE SQL string (single statement, no trailing semicolon needed).
 */
function sagnis_multilingual_get_links_schema_sql() {
	global $wpdb;
	$table   = sagnis_multilingual_links_table();
	$collate = is_object( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' ) ? (string) $wpdb->get_charset_collate() : '';

	return "CREATE TABLE {$table} (\n"
		. "id bigint(20) unsigned NOT NULL AUTO_INCREMENT,\n"
		. "group_uuid char(36) NOT NULL,\n"
		. "site_group varchar(32) NOT NULL,\n"
		. "blog_id bigint(20) unsigned NOT NULL,\n"
		. "post_id bigint(20) unsigned NOT NULL,\n"
		. "post_type varchar(20) NOT NULL,\n"
		. "link_mode varchar(20) NOT NULL DEFAULT 'manual',\n"
		. "source_blog_id bigint(20) unsigned DEFAULT NULL,\n"
		. "source_post_id bigint(20) unsigned DEFAULT NULL,\n"
		. "created_at datetime NOT NULL,\n"
		. "updated_at datetime NOT NULL,\n"
		. "PRIMARY KEY (id),\n"
		. "UNIQUE KEY blog_post (blog_id, post_id),\n"
		. "UNIQUE KEY cluster_blog (group_uuid, blog_id),\n"
		. "KEY group_site (group_uuid, site_group)\n"
		. ") {$collate}";
}

/**
 * Maximum table identifier length allowed by site-table-limits policy (default 64).
 *
 * @return int Maximum identifier length.
 */
function sagnis_multilingual_links_max_identifier_length() {
	if ( function_exists( 'sagnis_site_table_get_identifier_max_length' ) ) {
		return (int) sagnis_site_table_get_identifier_max_length();
	}
	$max_length = 64;
	if ( function_exists( 'apply_filters' ) ) {
		/**
		 * Filters the maximum database identifier length used for Sagnis table preflights.
		 *
		 * Reuses the site-table-limits filter contract when site-table-limits.php is not loaded.
		 *
		 * @param int $max_length Default maximum identifier length (64).
		 */
		$filtered = apply_filters( 'sagnis.site_table_identifier_max_length', 64 );
		if ( is_int( $filtered ) && $filtered >= 1 ) {
			$max_length = $filtered;
		}
	}
	return $max_length;
}

/**
 * Ensures the shared translation links table exists via dbDelta and sets schema sitemeta.
 *
 * Callable ONLY from admin/CLI version-gated handlers or explicit provisioning paths —
 * NEVER from a front-end GET request. Returns WP_Error before running dbDelta if the
 * generated table identifier is empty, contains non-identifier characters, or exceeds
 * the database maximum identifier length.
 *
 * @return true|WP_Error True on success, WP_Error on identifier or DDL failure.
 */
function sagnis_multilingual_ensure_links_table() {
	global $wpdb;

	if ( ! is_object( $wpdb ) ) {
		return new WP_Error( 'sagnis_multilingual_link_table_create_failed', 'Database connection object is unavailable.' );
	}

	$table     = sagnis_multilingual_links_table();
	$max_length = sagnis_multilingual_links_max_identifier_length();
	if ( '' === $table || ! preg_match( '/^[A-Za-z0-9_]+$/D', $table ) || $max_length < 1 || strlen( $table ) > $max_length ) {
		return new WP_Error( 'sagnis_multilingual_link_table_invalid_identifier', sprintf( 'Generated link table identifier "%s" is invalid or exceeds the maximum identifier length of %d.', $table, $max_length ) );
	}

	if ( ! function_exists( 'dbDelta' ) ) {
		$upgrade_file = ABSPATH . 'wp-admin/includes/upgrade.php';
		if ( is_file( $upgrade_file ) ) {
			require_once $upgrade_file;
		}
	}
	if ( ! function_exists( 'dbDelta' ) ) {
		return new WP_Error( 'sagnis_multilingual_link_table_create_failed', 'WordPress dbDelta helper is unavailable.' );
	}

	$prev_suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		$wpdb->last_error = '';
		dbDelta( sagnis_multilingual_get_links_schema_sql() );
		if ( ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'sagnis_multilingual_link_table_create_failed', 'Link table schema creation failed: ' . (string) $wpdb->last_error );
		}

		$found = $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $table ) );
		if ( ! empty( $wpdb->last_error ) || ! is_string( $found ) || '' === $found ) {
			return new WP_Error( 'sagnis_multilingual_link_table_create_failed', 'Link table is still missing after dbDelta execution.' );
		}
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev_suppress );
		}
	}

	if ( function_exists( 'update_site_option' ) ) {
		update_site_option( 'sagnis_translation_schema_version', 1 );
	}
	return true;
}

/**
 * `admin_init` callback ensuring link schema once per request for super-admins.
 *
 * Requires admin context, `manage_network` capability and sitemeta schema version < 1.
 * Never runs on front-end requests and never for non-super-admin administrators.
 */
function sagnis_multilingual_maybe_ensure_links_table() {
	static $done = false;
	if ( $done ) {
		return;
	}
	if ( function_exists( 'is_admin' ) && ! is_admin() ) {
		return;
	}
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_network' ) ) {
		return;
	}
	if ( ! function_exists( 'get_site_option' ) || (int) get_site_option( 'sagnis_translation_schema_version', 0 ) >= 1 ) {
		return;
	}

	$done = true;
	sagnis_multilingual_ensure_links_table();
}

/**
 * Lazily ensures link schema on version-gated admin or WP-CLI write calls only.
 *
 * Front-end (non-admin, non-CLI) requests never invoke dbDelta from this path.
 *
 * @return true|WP_Error True when table creation is already done/not required, WP_Error on DDL failure.
 */
function sagnis_multilingual_lazy_ensure_links_table() {
	static $attempted = false;
	if ( $attempted ) {
		return true;
	}

	$is_admin = function_exists( 'is_admin' ) && is_admin();
	$is_cli   = defined( 'WP_CLI' ) && WP_CLI;
	if ( ! $is_admin && ! $is_cli ) {
		return true;
	}
	if ( ! function_exists( 'get_site_option' ) || (int) get_site_option( 'sagnis_translation_schema_version', 0 ) >= 1 ) {
		return true;
	}

	$attempted = true;
	return sagnis_multilingual_ensure_links_table();
}

/**
 * Cleans post cache on a specific blog context and always restores current blog.
 *
 * Must only be called AFTER the surrounding link/mirror transaction has committed.
 *
 * @param int $blog_id Blog ID owning the post.
 * @param int $post_id Post ID.
 */
function sagnis_multilingual_clean_link_post_cache( $blog_id, $post_id ) {
	$blog_id = (int) $blog_id;
	$post_id = (int) $post_id;
	if ( $blog_id < 1 || $post_id < 1 || ! function_exists( 'clean_post_cache' ) ) {
		return;
	}
	if ( function_exists( 'switch_to_blog' ) && function_exists( 'restore_current_blog' ) ) {
		try {
			switch_to_blog( $blog_id );
			clean_post_cache( $post_id );
		} finally {
			restore_current_blog();
		}
		return;
	}
	clean_post_cache( $post_id );
}

/**
 * Writes (or deletes when $group_uuid_or_null is null) the single postmeta mirror value.
 *
 * Uses direct prefixed $wpdb queries on the target blog's postmeta table (no blog switch)
 * so mirror writes participate in the caller's open InnoDB transaction. Delete-then-insert
 * guarantees at most one `_sagnis_translation_group` meta row per post. Callers are
 * responsible for cleaning post caches after transaction commit.
 *
 * @param int         $blog_id              Target blog ID.
 * @param int         $post_id              Target post ID.
 * @param string|null $group_uuid_or_null   Cluster UUID to mirror, or null to remove mirror.
 * @return true|WP_Error True on success, WP_Error on database failure.
 */
function sagnis_multilingual_sync_post_mirror( $blog_id, $post_id, $group_uuid_or_null ) {
	global $wpdb;

	$blog_id = absint( $blog_id );
	$post_id = absint( $post_id );
	if ( $blog_id < 1 || $post_id < 1 || ! is_object( $wpdb ) ) {
		return new WP_Error( 'sagnis_multilingual_mirror_sync_failed', 'Invalid blog or post ID for postmeta mirror sync.' );
	}

	$table = $wpdb->get_blog_prefix( $blog_id ) . 'postmeta';
	$prev  = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		$del = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE post_id = %d AND meta_key = %s", $post_id, '_sagnis_translation_group' ) );
		if ( false === $del || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'sagnis_multilingual_mirror_sync_failed', 'Failed to delete stale translation group mirror meta: ' . (string) $wpdb->last_error );
		}

		if ( null !== $group_uuid_or_null ) {
			$ins = $wpdb->query( $wpdb->prepare( "INSERT INTO {$table} (post_id, meta_key, meta_value) VALUES (%d, %s, %s)", $post_id, '_sagnis_translation_group', (string) $group_uuid_or_null ) );
			if ( false === $ins || ! empty( $wpdb->last_error ) ) {
				return new WP_Error( 'sagnis_multilingual_mirror_sync_failed', 'Failed to insert translation group mirror meta: ' . (string) $wpdb->last_error );
			}
		}
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}

	return true;
}

/**
 * Mints a fresh globally unique translation cluster UUID v4.
 *
 * Loops `wp_generate_uuid4()` until `SELECT 1` finds zero existing rows with that
 * `group_uuid` in the link table so a UUID never maps to two clusters or two site groups.
 *
 * @return string UUID v4 string not present in the link table.
 */
function sagnis_multilingual_mint_group_uuid() {
	global $wpdb;

	$table = sagnis_multilingual_links_table();
	$prev  = is_object( $wpdb ) && method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		for ( $i = 0; $i < 100; ++$i ) {
			if ( function_exists( 'wp_generate_uuid4' ) ) {
				$uuid = wp_generate_uuid4();
			} else {
				$bytes           = random_bytes( 16 );
				$bytes[6]        = chr( ( ord( $bytes[6] ) & 0x0f ) | 0x40 );
				$bytes[8]        = chr( ( ord( $bytes[8] ) & 0x3f ) | 0x80 );
				$hex             = bin2hex( $bytes );
				$uuid            = substr( $hex, 0, 8 ) . '-' . substr( $hex, 8, 4 ) . '-' . substr( $hex, 12, 4 ) . '-' . substr( $hex, 16, 4 ) . '-' . substr( $hex, 20, 12 );
			}
			if ( ! is_string( $uuid ) || '' === $uuid || ! is_object( $wpdb ) ) {
				continue;
			}
			$existing = $wpdb->get_var( $wpdb->prepare( "SELECT 1 FROM {$table} WHERE group_uuid = %s LIMIT 1", $uuid ) );
			if ( empty( $wpdb->last_error ) && ( null === $existing || false === $existing || '' === $existing ) ) {
				return $uuid;
			}
		}
	} finally {
		if ( is_object( $wpdb ) && method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}

	// Extremely unlikely loop exhaustion fallback: time-derived v4-shaped identifier.
	return '00000000-0000-4000-8000-' . substr( md5( uniqid( (string) mt_rand(), true ) ), 0, 12 );
}

/**
 * Returns the linkable post types allowlist.
 *
 * Default `array( 'post', 'page' )` excludes built-in non-editorial types. Filterable via
 * `sagnis.multilingual_linkable_post_types`; `revision` and `attachment` are always rejected.
 *
 * @return string[] Sanitized linkable post type names.
 */
function sagnis_multilingual_get_linkable_post_types() {
	$types = array( 'post', 'page' );
	/**
	 * Filters the post types allowed to participate in multilingual translation clusters.
	 *
	 * Must be a non-empty list of registered public post type slugs (max 20 characters) that
	 * exist on all linked blogs. `revision` and `attachment` are stripped unconditionally.
	 *
	 * @param string[] $types Allowed post type slugs (default `array( 'post', 'page' )`).
	 */
	$filtered = apply_filters( 'sagnis.multilingual_linkable_post_types', $types );
	if ( is_array( $filtered ) ) {
		$types = $filtered;
	}

	$clean = array();
	foreach ( $types as $type ) {
		if ( ! is_string( $type ) ) {
			continue;
		}
		$type = strtolower( trim( $type ) );
		if ( '' === $type || strlen( $type ) > 20 || ! preg_match( '/^[a-z0-9_\-]+$/D', $type ) ) {
			continue;
		}
		if ( in_array( $type, array( 'revision', 'attachment', 'auto-draft' ), true ) ) {
			continue;
		}
		$clean[ $type ] = $type;
	}
	return array_values( $clean );
}

/**
 * Reads post status and post_type rows for a batch of IDs on one blog via direct prefixed SQL.
 *
 * Runs one SELECT on `$wpdb->get_blog_prefix( $blog_id ) . 'posts'` with suppressed SQL
 * errors so missing tables never emit SQL errors on front-end requests.
 *
 * @param int   $blog_id   Blog ID owning the posts table.
 * @param int[] $post_ids  Candidate post IDs (sanitized to positive ints).
 * @return array Map of `post_id => array( 'post_status' => string, 'post_type' => string )`.
 */
function sagnis_multilingual_get_posts_rows( $blog_id, array $post_ids ) {
	global $wpdb;

	$blog_id = absint( $blog_id );
	$ids     = array();
	foreach ( $post_ids as $raw_id ) {
		$pid = absint( $raw_id );
		if ( $pid > 0 ) {
			$ids[ $pid ] = $pid;
		}
	}
	if ( $blog_id < 1 || empty( $ids ) || ! is_object( $wpdb ) ) {
		return array();
	}

	$table  = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
	$sql    = "SELECT ID, post_status, post_type FROM {$table} WHERE ID IN (" . implode( ', ', array_map( 'absint', $ids ) ) . ')';
	$prev   = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	$rows   = null;
	try {
		$rows = $wpdb->get_results( $sql );
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}

	$out = array();
	if ( ! is_array( $rows ) || ! empty( $wpdb->last_error ) ) {
		return $out;
	}
	foreach ( $rows as $row ) {
		if ( is_object( $row ) && isset( $row->ID ) ) {
			$out[ (int) $row->ID ] = array(
				'post_status' => isset( $row->post_status ) ? (string) $row->post_status : '',
				'post_type'   => isset( $row->post_type ) ? (string) $row->post_type : '',
			);
		}
	}
	return $out;
}

/**
 * Reads the link row for a single (blog_id, post_id) pair.
 *
 * @param int $blog_id Blog ID.
 * @param int $post_id Post ID.
 * @return array|null `array( 'group_uuid' => string, 'site_group' => string )` or null when unlinked/missing table.
 */
function sagnis_multilingual_get_post_link_row( $blog_id, $post_id ) {
	global $wpdb;

	$blog_id = absint( $blog_id );
	$post_id = absint( $post_id );
	if ( $blog_id < 1 || $post_id < 1 || ! is_object( $wpdb ) ) {
		return null;
	}

	$table = sagnis_multilingual_links_table();
	$prev  = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	$row   = null;
	try {
		$row = $wpdb->get_row( $wpdb->prepare( "SELECT group_uuid, site_group FROM {$table} WHERE blog_id = %d AND post_id = %d LIMIT 1", $blog_id, $post_id ) );
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}

	if ( ! is_object( $row ) || ! empty( $wpdb->last_error ) || ! isset( $row->group_uuid ) ) {
		return null;
	}
	return array(
		'group_uuid' => (string) $row->group_uuid,
		'site_group' => isset( $row->site_group ) ? (string) $row->site_group : '',
	);
}

/**
 * Normalizes a provenance argument into nullable source blog/post integer fields.
 *
 * @param mixed $provenance Raw provenance array.
 * @return array `array( 'source_blog_id' => int|null, 'source_post_id' => int|null )`.
 */
function sagnis_multilingual_normalize_provenance( $provenance ) {
	$provenance = is_array( $provenance ) ? $provenance : array();
	$sb         = isset( $provenance['source_blog_id'] ) ? absint( $provenance['source_blog_id'] ) : 0;
	$sp         = isset( $provenance['source_post_id'] ) ? absint( $provenance['source_post_id'] ) : 0;
	return array(
		'source_blog_id' => $sb > 0 ? $sb : null,
		'source_post_id' => $sp > 0 ? $sp : null,
	);
}

/**
 * Formats link row objects/arrays into canonical member shape sorted by blog_id ascending.
 *
 * @param array $rows Link row objects (from $wpdb) or arrays.
 * @return array Sequential list of `array( 'blog_id', 'post_id', 'post_type', 'site_group' )`.
 */
function sagnis_multilingual_format_link_members( array $rows ) {
	$members = array();
	foreach ( $rows as $row ) {
		$arr = is_object( $row ) ? get_object_vars( $row ) : (array) $row;
		if ( ! isset( $arr['blog_id'], $arr['post_id'] ) ) {
			continue;
		}
		$members[] = array(
			'blog_id'    => (int) $arr['blog_id'],
			'post_id'    => (int) $arr['post_id'],
			'post_type'  => isset( $arr['post_type'] ) ? (string) $arr['post_type'] : '',
			'site_group' => isset( $arr['site_group'] ) ? (string) $arr['site_group'] : '',
		);
	}
	usort( $members, 'sagnis_multilingual_compare_link_members' );
	return $members;
}

/**
 * Comparator sorting formatted link members by `blog_id` ascending.
 *
 * @param array $a First member.
 * @param array $b Second member.
 * @return int Comparison result.
 */
function sagnis_multilingual_compare_link_members( $a, $b ) {
	return (int) $a['blog_id'] <=> (int) $b['blog_id'];
}

/**
 * Core transactional multi-member link function.
 *
 * Validates the entire batch before any write: manual link mode only in Alpha 11, unique
 * positive blog_id keys and post IDs, registry language membership with one shared
 * `site_group`, target `$group_uuid` ownership (never another site group's UUID), post
 * existence (`WP_Error` on missing; drafts/trash allowed), single common linkable post
 * type, no two different clusters merged, and strict `(group_uuid, blog_id)` slot
 * occupancy (never retargets an existing slot even if its post is in `trash`).
 *
 * Insert path runs START TRANSACTION with suppressed errors, inserts new link rows
 * (`link_mode` always `'manual'`), refreshes `_sagnis_translation_group` mirrors for every
 * final cluster member inside the same transaction, commits, cleans post caches, and fires
 * `sagnis.multilingual_linked` once. Pure idempotent calls write nothing and fire nothing.
 *
 * @param array       $blog_post_map  Map of `blog_id => post_id` (>= 1 unique blogs).
 * @param string      $link_mode      Link mode (`'manual'` only in Alpha 11).
 * @param array       $provenance_map Optional map `blog_id => array( 'source_blog_id' => ..., 'source_post_id' => ... )`.
 * @param string|null $group_uuid     Optional target cluster UUID to join/pin (must belong to same site group).
 * @return array|WP_Error `array( 'group_uuid' => string, 'members' => array(...) )` or WP_Error.
 */
function sagnis_multilingual_link_posts( array $blog_post_map, $link_mode = 'manual', $provenance_map = array(), $group_uuid = null ) {
	global $wpdb;

	if ( 'manual' !== $link_mode ) {
		return new WP_Error( 'sagnis_multilingual_invalid_link_mode', 'Only manual translation links are supported in Alpha 11.' );
	}
	if ( ! is_object( $wpdb ) || empty( $blog_post_map ) ) {
		return new WP_Error( 'sagnis_multilingual_invalid_ids', 'Blog-to-post map must be a non-empty array with an available database connection.' );
	}

	$map        = array();
	$seen_blogs = array();
	foreach ( $blog_post_map as $raw_blog_id => $raw_post_id ) {
		if ( ( ! is_int( $raw_blog_id ) && ! is_string( $raw_blog_id ) ) || ! is_numeric( $raw_blog_id ) || ! is_numeric( $raw_post_id ) ) {
			return new WP_Error( 'sagnis_multilingual_invalid_ids', 'Blog and post IDs must be positive integers.' );
		}
		$bid = absint( $raw_blog_id );
		$pid = absint( $raw_post_id );
		if ( $bid < 1 || $pid < 1 || (int) $raw_blog_id !== $bid || (int) $raw_post_id !== $pid ) {
			return new WP_Error( 'sagnis_multilingual_invalid_ids', 'Blog and post IDs must be positive integers.' );
		}
		if ( isset( $seen_blogs[ $bid ] ) ) {
			return new WP_Error( 'sagnis_multilingual_duplicate_blog', 'Batch map cannot target the same blog_id twice.' );
		}
		$seen_blogs[ $bid ] = true;
		$map[ $bid ]        = $pid;
	}

	// Lazy schema ensure on admin/CLI only (front-end GET never triggers DDL here).
	$ensure = sagnis_multilingual_lazy_ensure_links_table();
	if ( is_wp_error( $ensure ) ) {
		return $ensure;
	}

	// Validate registry language entries and hard site-group boundary.
	$site_group = null;
	foreach ( array_keys( $map ) as $bid ) {
		$lang = sagnis_multilingual_get_language_by_blog( $bid );
		if ( ! is_array( $lang ) || empty( $lang['site_group'] ) || ! is_string( $lang['site_group'] ) ) {
			return new WP_Error( 'sagnis_multilingual_unregistered_blog', sprintf( 'Blog %d is not registered in the multilingual language registry.', $bid ) );
		}
		if ( null === $site_group ) {
			$site_group = $lang['site_group'];
		} elseif ( $lang['site_group'] !== $site_group ) {
			return new WP_Error( 'sagnis_multilingual_cross_group_forbidden', 'All linked blogs must belong to the same site group.' );
		}
	}

	$has_pinned_uuid = ( null !== $group_uuid && '' !== $group_uuid );
	if ( $has_pinned_uuid ) {
		if ( ! is_string( $group_uuid ) || ! preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/iD', $group_uuid ) ) {
			return new WP_Error( 'sagnis_multilingual_invalid_group_uuid', 'Pinned group_uuid must be a 36-character UUID string.' );
		}
		$group_uuid = strtolower( $group_uuid );
	} else {
		$group_uuid = null;
	}

	// Batch-verify post existence, single common post_type, and linkable type (status unrestricted).
	$post_type_expected = null;
	foreach ( $map as $bid => $pid ) {
		$posts_map = sagnis_multilingual_get_posts_rows( $bid, array( $pid ) );
		if ( ! isset( $posts_map[ $pid ] ) ) {
			return new WP_Error( 'sagnis_multilingual_post_not_found', sprintf( 'Post %d does not exist on blog %d.', $pid, $bid ) );
		}
		$pt = (string) $posts_map[ $pid ]['post_type'];
		if ( null === $post_type_expected ) {
			$post_type_expected = $pt;
		} elseif ( $pt !== $post_type_expected ) {
			return new WP_Error( 'sagnis_multilingual_post_type_mismatch', 'All posts in a translation cluster must share the same post_type.' );
		}
	}
	if ( null === $post_type_expected || ! in_array( $post_type_expected, sagnis_multilingual_get_linkable_post_types(), true ) ) {
		return new WP_Error( 'sagnis_multilingual_post_type_mismatch', sprintf( 'Post type "%s" is not linkable.', (string) $post_type_expected ) );
	}

	$links_table = sagnis_multilingual_links_table();
	$prev        = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		// Fetch link rows for exact input (blog_id, post_id) pairs in one query.
		$pair_sql_parts = array();
		foreach ( $map as $bid => $pid ) {
			$pair_sql_parts[] = sprintf( '(blog_id = %d AND post_id = %d)', $bid, $pid );
		}
		$input_rows = $wpdb->get_results( "SELECT blog_id, post_id, group_uuid, site_group FROM {$links_table} WHERE " . implode( ' OR ', $pair_sql_parts ) );
		if ( ! empty( $wpdb->last_error ) || ! is_array( $input_rows ) ) {
			return new WP_Error( 'sagnis_multilingual_link_table_missing', 'Translation links table is unavailable.' );
		}

		$existing_by_pair = array();
		$distinct_groups  = array();
		foreach ( $input_rows as $row ) {
			$k                           = (int) $row->blog_id . ':' . (int) $row->post_id;
			$existing_by_pair[ $k ]      = (string) $row->group_uuid;
			$distinct_groups[ (string) $row->group_uuid ] = true;
		}

		if ( count( $distinct_groups ) > 1 ) {
			return new WP_Error( 'sagnis_multilingual_posts_in_different_clusters', 'Input posts belong to different existing translation clusters; merging clusters is not allowed.' );
		}

		if ( count( $distinct_groups ) === 1 ) {
			$existing_uuid = (string) key( $distinct_groups );
			if ( $has_pinned_uuid && $group_uuid !== $existing_uuid ) {
				return new WP_Error( 'sagnis_multilingual_post_already_linked', 'One or more input posts already belong to a different translation cluster.' );
			}
			$target_uuid = $existing_uuid;
		} elseif ( $has_pinned_uuid ) {
			$target_uuid = $group_uuid;
		} else {
			$target_uuid = sagnis_multilingual_mint_group_uuid();
		}

		// Read ALL rows currently in target cluster to verify group ownership and slot occupancy.
		$cluster_rows = $wpdb->get_results( $wpdb->prepare( "SELECT blog_id, post_id, post_type, group_uuid, site_group FROM {$links_table} WHERE group_uuid = %s", $target_uuid ) );
		if ( ! is_array( $cluster_rows ) || ! empty( $wpdb->last_error ) ) {
			return new WP_Error( 'sagnis_multilingual_link_insert_failed', 'Unable to read target translation cluster rows.' );
		}
		$cluster_by_blog = array();
		foreach ( $cluster_rows as $crow ) {
			if ( (string) $crow->site_group !== $site_group ) {
				return new WP_Error( 'sagnis_multilingual_cross_group_forbidden', 'Target cluster UUID belongs to a different site group.' );
			}
			$cluster_by_blog[ (int) $crow->blog_id ] = (int) $crow->post_id;
		}

		$to_insert = array();
		foreach ( $map as $bid => $pid ) {
			$k = $bid . ':' . $pid;
			if ( isset( $existing_by_pair[ $k ] ) ) {
				if ( $existing_by_pair[ $k ] === $target_uuid && isset( $cluster_by_blog[ $bid ] ) && $cluster_by_blog[ $bid ] === $pid ) {
					// Already in this exact cluster: idempotent member.
					continue;
				}
				return new WP_Error( 'sagnis_multilingual_post_already_linked', sprintf( 'Post %d on blog %d already belongs to another translation cluster.', $pid, $bid ) );
			}
			if ( isset( $cluster_by_blog[ $bid ] ) ) {
				return new WP_Error( 'sagnis_multilingual_blog_already_in_cluster', sprintf( 'Blog %d already has a different post linked in cluster %s.', $bid, $target_uuid ) );
			}
			$prov = isset( $provenance_map[ $bid ] ) ? sagnis_multilingual_normalize_provenance( $provenance_map[ $bid ] ) : array( 'source_blog_id' => null, 'source_post_id' => null );
			$to_insert[] = array(
				'group_uuid'     => $target_uuid,
				'site_group'     => $site_group,
				'blog_id'        => $bid,
				'post_id'        => $pid,
				'post_type'      => $post_type_expected,
				'link_mode'      => 'manual',
				'source_blog_id' => $prov['source_blog_id'],
				'source_post_id' => $prov['source_post_id'],
			);
		}

		if ( empty( $to_insert ) ) {
			return array(
				'group_uuid' => $target_uuid,
				'members'    => sagnis_multilingual_format_link_members( $cluster_rows ),
			);
		}

		$new_member_rows = array();
		$linked_members  = array();
		foreach ( $to_insert as $m ) {
			$member_row      = array(
				'blog_id'    => (int) $m['blog_id'],
				'post_id'    => (int) $m['post_id'],
				'post_type'  => (string) $m['post_type'],
				'site_group' => (string) $m['site_group'],
			);
			$new_member_rows[] = $member_row;
			$linked_members[]  = $member_row;
		}
		$all_members = sagnis_multilingual_format_link_members( array_merge( $cluster_rows, $new_member_rows ) );

		// Transactional insert of link rows + full-cluster mirror refresh.
		$wpdb->query( 'START TRANSACTION' );
		try {
			$now = function_exists( 'current_time' ) ? (string) current_time( 'mysql' ) : gmdate( 'Y-m-d H:i:s' );
			foreach ( $to_insert as $row_data ) {
				$insert_data               = $row_data;
				$insert_data['created_at'] = $now;
				$insert_data['updated_at'] = $now;
				$inserted                  = $wpdb->insert( $links_table, $insert_data );
				if ( false === $inserted || ! empty( $wpdb->last_error ) ) {
					$wpdb->query( 'ROLLBACK' );
					return new WP_Error( 'sagnis_multilingual_link_insert_failed', 'Failed to insert translation link row (unique slot or blog_post constraint): ' . (string) $wpdb->last_error );
				}
			}

			foreach ( $all_members as $member ) {
				$sync = sagnis_multilingual_sync_post_mirror( $member['blog_id'], $member['post_id'], $target_uuid );
				if ( is_wp_error( $sync ) ) {
					$wpdb->query( 'ROLLBACK' );
					return new WP_Error( 'sagnis_multilingual_link_insert_failed', 'Failed to write translation group postmeta mirror: ' . $sync->get_error_message() );
				}
			}

			$commit_res = $wpdb->query( 'COMMIT' );
			if ( false === $commit_res || ! empty( $wpdb->last_error ) ) {
				$wpdb->query( 'ROLLBACK' );
				return new WP_Error( 'sagnis_multilingual_link_insert_failed', 'Failed to commit translation link transaction.' );
			}
		} catch ( \Throwable $e ) {
			$wpdb->query( 'ROLLBACK' );
			throw $e;
		}
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}

	// Post-commit cache invalidation only.
	foreach ( $all_members as $member ) {
		sagnis_multilingual_clean_link_post_cache( $member['blog_id'], $member['post_id'] );
	}

	/**
	 * Fires after a batch of translation link rows and their mirrors are committed.
	 *
	 * @param string $group_uuid     Cluster UUID shared by the linked posts.
	 * @param string $site_group     Owning site group slug.
	 * @param array  $linked_members Newly inserted link members (`blog_id`, `post_id`, `post_type`, `site_group`).
	 */
	do_action( 'sagnis.multilingual_linked', $target_uuid, $site_group, $linked_members );

	return array(
		'group_uuid' => $target_uuid,
		'members'    => $all_members,
	);
}

/**
 * Links a single post into an explicit cluster UUID (or creates/mints when null).
 *
 * Thin wrapper around `sagnis_multilingual_link_posts` sharing its single transaction.
 *
 * @param string|null $group_uuid_or_null Target cluster UUID or null to resolve/mint.
 * @param string      $site_group         Expected site group slug (must match blog's registry group).
 * @param int         $blog_id            Blog ID.
 * @param int         $post_id            Post ID.
 * @param string      $link_mode          Link mode (`'manual'`).
 * @param array       $provenance         Optional `source_blog_id` / `source_post_id` provenance for new row.
 * @return array|WP_Error `array( 'group_uuid' => string, 'created' => bool )` or WP_Error.
 */
function sagnis_multilingual_link_post_to_cluster( $group_uuid_or_null, $site_group, $blog_id, $post_id, $link_mode = 'manual', $provenance = array() ) {
	$blog_id = absint( $blog_id );
	$post_id = absint( $post_id );
	$entry   = $blog_id > 0 ? sagnis_multilingual_get_language_by_blog( $blog_id ) : null;
	if ( ! is_array( $entry ) || ! is_string( $site_group ) || '' === $site_group || (string) $entry['site_group'] !== $site_group ) {
		return new WP_Error( 'sagnis_multilingual_cross_group_forbidden', 'Provided site_group does not match the blog registry site_group.' );
	}

	$target_uuid = ( null === $group_uuid_or_null || '' === $group_uuid_or_null ) ? null : (string) $group_uuid_or_null;
	$pre_row     = sagnis_multilingual_get_post_link_row( $blog_id, $post_id );
	$pre_uuid    = is_array( $pre_row ) ? $pre_row['group_uuid'] : null;

	$res = sagnis_multilingual_link_posts(
		array( $blog_id => $post_id ),
		$link_mode,
		array( $blog_id => sagnis_multilingual_normalize_provenance( $provenance ) ),
		$target_uuid
	);
	if ( is_wp_error( $res ) ) {
		return $res;
	}
	return array(
		'group_uuid' => (string) $res['group_uuid'],
		'created'    => ( null === $pre_uuid ),
	);
}

/**
 * Returns true when a WP_Error code is a potentially transient concurrent-write conflict.
 *
 * @param WP_Error $error Error object.
 * @return bool Whether one fresh re-read retry is appropriate.
 */
function sagnis_multilingual_is_link_race_error( $error ) {
	if ( ! is_wp_error( $error ) ) {
		return false;
	}
	return in_array(
		$error->get_error_code(),
		array(
			'sagnis_multilingual_link_insert_failed',
			'sagnis_multilingual_post_already_linked',
			'sagnis_multilingual_blog_already_in_cluster',
			'sagnis_multilingual_posts_in_different_clusters',
		),
		true
	);
}

/**
 * Atomic pair-link entry point used by admin Create/Duplicate buttons.
 *
 * Links `( $blog_id, $post_id )` (source) with `( $other_blog_id, $other_post_id )` (target).
 * Provenance (`source_blog_id`/`source_post_id`) is written ONLY onto the target row when
 * target is the newly inserted member:
 * - Source already in cluster G: target joins G (idempotent `created=false` if target already
 *   sits at exact pair in G; `WP_Error` if target is in a different cluster).
 * - Source unlinked, target unlinked: both join one new cluster; provenance on target row.
 * - Source unlinked, target already in cluster H: source joins H symmetrically (`created=true`
 *   when source row inserted) without touching target's existing row or provenance.
 * - Same blog or non-positive IDs rejected.
 *
 * Concurrency: on a concurrent-writer unique/slot conflict, rolls back and re-reads fresh link
 * rows once to converge onto the winning cluster without surfacing SQL errors.
 *
 * @param int    $blog_id        Source blog ID.
 * @param int    $post_id        Source post ID.
 * @param int    $other_blog_id  Target blog ID.
 * @param int    $other_post_id  Target post ID.
 * @param array  $provenance     Optional `source_blog_id` / `source_post_id` for target row.
 * @param string $link_mode      Link mode (`'manual'`).
 * @return array|WP_Error `array( 'group_uuid' => string, 'created' => bool )` or WP_Error.
 */
function sagnis_multilingual_link_into_cluster( $blog_id, $post_id, $other_blog_id, $other_post_id, $provenance = array(), $link_mode = 'manual' ) {
	foreach ( array( $blog_id, $post_id, $other_blog_id, $other_post_id ) as $raw ) {
		if ( ! is_numeric( $raw ) || (int) $raw <= 0 ) {
			return new WP_Error( 'sagnis_multilingual_invalid_ids', 'All blog and post IDs must be positive integers.' );
		}
	}
	$blog_id       = absint( $blog_id );
	$post_id       = absint( $post_id );
	$other_blog_id = absint( $other_blog_id );
	$other_post_id = absint( $other_post_id );

	if ( $blog_id === $other_blog_id ) {
		return new WP_Error( 'sagnis_multilingual_same_blog_link', 'Cannot link two posts on the same blog.' );
	}

	$prov = sagnis_multilingual_normalize_provenance( $provenance );

	// At most 2 attempts (initial attempt + 1 fresh-read retry for concurrent writer races).
	for ( $attempt = 0; $attempt < 2; ++$attempt ) {
		$src_row = sagnis_multilingual_get_post_link_row( $blog_id, $post_id );
		$tgt_row = sagnis_multilingual_get_post_link_row( $other_blog_id, $other_post_id );

		if ( is_array( $src_row ) ) {
			$group_uuid = $src_row['group_uuid'];
			if ( is_array( $tgt_row ) ) {
				if ( $tgt_row['group_uuid'] === $group_uuid ) {
					return array( 'group_uuid' => $group_uuid, 'created' => false );
				}
				return new WP_Error( 'sagnis_multilingual_post_already_linked', 'Target post already belongs to a different translation cluster.' );
			}

			$res = sagnis_multilingual_link_posts(
				array( $other_blog_id => $other_post_id ),
				$link_mode,
				array( $other_blog_id => $prov ),
				$group_uuid
			);
			if ( is_wp_error( $res ) ) {
				if ( 0 === $attempt && sagnis_multilingual_is_link_race_error( $res ) ) {
					continue;
				}
				return $res;
			}
			return array( 'group_uuid' => (string) $res['group_uuid'], 'created' => true );
		}

		if ( is_array( $tgt_row ) ) {
			// Source unlinked, target already linked: link source symmetrically into target's cluster H
			// without altering target's existing row provenance.
			$res = sagnis_multilingual_link_post_to_cluster(
				$tgt_row['group_uuid'],
				$tgt_row['site_group'],
				$blog_id,
				$post_id,
				$link_mode,
				array()
			);
			if ( is_wp_error( $res ) ) {
				if ( 0 === $attempt && sagnis_multilingual_is_link_race_error( $res ) ) {
					continue;
				}
				return $res;
			}
			return array( 'group_uuid' => (string) $res['group_uuid'], 'created' => (bool) $res['created'] );
		}

		// Both unlinked: create pair cluster with provenance on target row only.
		$res = sagnis_multilingual_link_posts(
			array( $blog_id => $post_id, $other_blog_id => $other_post_id ),
			$link_mode,
			array( $other_blog_id => $prov ),
			null
		);
		if ( is_wp_error( $res ) ) {
			if ( 0 === $attempt && sagnis_multilingual_is_link_race_error( $res ) ) {
				continue;
			}
			return $res;
		}
		return array( 'group_uuid' => (string) $res['group_uuid'], 'created' => true );
	}

	return new WP_Error( 'sagnis_multilingual_link_insert_failed', 'Unable to converge translation link after concurrent write.' );
}

/**
 * Unlinks a single post from its cluster without touching other cluster rows or posts.
 *
 * Deletes only that `(blog_id, post_id)` link row and its `_sagnis_translation_group`
 * postmeta mirror in one transaction. Remaining rows (including an inert 1-row cluster)
 * and their mirrors stay intact. Idempotent: returns true and fires no action when the
 * post was not linked. Never deletes or trashes posts. Performs zero DDL.
 *
 * @param int $blog_id Blog ID.
 * @param int $post_id Post ID.
 * @return true|WP_Error True on success (or no link row), WP_Error on DB failure.
 */
function sagnis_multilingual_unlink_post( $blog_id, $post_id ) {
	global $wpdb;

	$blog_id = absint( $blog_id );
	$post_id = absint( $post_id );
	if ( $blog_id < 1 || $post_id < 1 ) {
		return true;
	}
	if ( ! is_object( $wpdb ) ) {
		return true;
	}

	$existing = sagnis_multilingual_get_post_link_row( $blog_id, $post_id );
	if ( null === $existing ) {
		return true;
	}

	$table = sagnis_multilingual_links_table();
	$prev  = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		$wpdb->query( 'START TRANSACTION' );
		$del = $wpdb->query( $wpdb->prepare( "DELETE FROM {$table} WHERE blog_id = %d AND post_id = %d", $blog_id, $post_id ) );
		if ( false === $del || ! empty( $wpdb->last_error ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'sagnis_multilingual_unlink_failed', 'Failed to delete translation link row: ' . (string) $wpdb->last_error );
		}

		$mirror = sagnis_multilingual_sync_post_mirror( $blog_id, $post_id, null );
		if ( is_wp_error( $mirror ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'sagnis_multilingual_unlink_failed', 'Failed to remove translation group mirror: ' . $mirror->get_error_message() );
		}

		$commit = $wpdb->query( 'COMMIT' );
		if ( false === $commit || ! empty( $wpdb->last_error ) ) {
			$wpdb->query( 'ROLLBACK' );
			return new WP_Error( 'sagnis_multilingual_unlink_failed', 'Failed to commit unlink transaction.' );
		}
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}

	sagnis_multilingual_clean_link_post_cache( $blog_id, $post_id );

	/**
	 * Fires after a single post's translation link row and mirror were removed.
	 *
	 * Remaining cluster rows are intentionally untouched (a 1-row cluster is inert).
	 *
	 * @param string $group_uuid Cluster UUID the post was unlinked from.
	 * @param int    $blog_id    Blog ID of the unlinked post.
	 * @param int    $post_id    Unlinked post ID.
	 */
	do_action( 'sagnis.multilingual_unlinked', $existing['group_uuid'], $blog_id, $post_id );

	return true;
}

/**
 * `before_delete_post` callback removing only the deleted post's link row and mirror.
 *
 * Trashing (`wp_trash_post`/`trashed_post`) intentionally has NO callback here so trash
 * preserves link membership and mirror.
 *
 * @param int $post_id Post ID being permanently deleted.
 */
function sagnis_multilingual_on_before_delete_post( $post_id ) {
	$post_id = absint( $post_id );
	if ( $post_id < 1 ) {
		return;
	}
	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	sagnis_multilingual_unlink_post( $blog_id, $post_id );
}

/**
 * Returns ordered language map `blog_id => order` from in-memory registry.
 *
 * @return array Map of integer blog_id to integer language order.
 */
function sagnis_multilingual_get_language_order_map() {
	$map = array();
	foreach ( sagnis_multilingual_get_languages() as $lang ) {
		$map[ (int) $lang['blog_id'] ] = (int) $lang['order'];
	}
	return $map;
}

/**
 * Comparator sorting translation lookup entries by registry language order then blog_id.
 *
 * Expects entries with precomputed private `'_order'` key.
 *
 * @param array $a First entry.
 * @param array $b Second entry.
 * @return int Comparison result.
 */
function sagnis_multilingual_compare_translation_entries( $a, $b ) {
	$oa = isset( $a['_order'] ) ? (int) $a['_order'] : PHP_INT_MAX;
	$ob = isset( $b['_order'] ) ? (int) $b['_order'] : PHP_INT_MAX;
	if ( $oa !== $ob ) {
		return $oa <=> $ob;
	}
	return (int) $a['blog_id'] <=> (int) $b['blog_id'];
}

/**
 * Public single-post translation lookup shared by #336, #337, #338.
 *
 * Reads `translation_links` only (never postmeta mirror), enforces `site_group` defense
 * match, filters status and self flags, resolves URLs at most once per target blog when
 * requested, and returns entries keyed by integer `blog_id` sorted by language order.
 *
 * @param int   $blog_id Input blog ID.
 * @param int   $post_id Input post ID.
 * @param array $args    `include_self` (default false), `published_only` (default true), `with_urls` (default true).
 * @return array Map of `int blog_id => array( 'blog_id', 'post_id', 'post_type', 'locale', 'site_group', 'status', 'url' )`.
 */
function sagnis_multilingual_get_translations( $blog_id, $post_id, $args = array( 'include_self' => false, 'published_only' => true, 'with_urls' => true ) ) {
	global $wpdb;

	$defaults = array( 'include_self' => false, 'published_only' => true, 'with_urls' => true );
	$args     = function_exists( 'wp_parse_args' ) ? wp_parse_args( $args, $defaults ) : array_merge( $defaults, is_array( $args ) ? $args : array() );

	$blog_id = absint( $blog_id );
	$post_id = absint( $post_id );
	if ( $blog_id < 1 || $post_id < 1 || ! is_object( $wpdb ) ) {
		return array();
	}

	$table = sagnis_multilingual_links_table();
	$prev  = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		$input_row = $wpdb->get_row( $wpdb->prepare( "SELECT group_uuid, site_group FROM {$table} WHERE blog_id = %d AND post_id = %d LIMIT 1", $blog_id, $post_id ) );
		if ( ! is_object( $input_row ) || ! empty( $wpdb->last_error ) ) {
			return array();
		}
		$group_uuid = (string) $input_row->group_uuid;
		$site_group = (string) $input_row->site_group;

		$lang_self = sagnis_multilingual_get_language_by_blog( $blog_id );
		if ( is_array( $lang_self ) && isset( $lang_self['site_group'] ) && (string) $lang_self['site_group'] !== $site_group ) {
			return array();
		}

		$cluster_rows = $wpdb->get_results( $wpdb->prepare( "SELECT blog_id, post_id, post_type, site_group FROM {$table} WHERE group_uuid = %s AND site_group = %s", $group_uuid, $site_group ) );
		if ( ! is_array( $cluster_rows ) || ! empty( $wpdb->last_error ) ) {
			return array();
		}
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}

	$ids_by_blog = array();
	foreach ( $cluster_rows as $row ) {
		$bid = (int) $row->blog_id;
		$pid = (int) $row->post_id;
		$ids_by_blog[ $bid ][ $pid ] = true;
	}

	$posts_by_blog = array();
	foreach ( $ids_by_blog as $bid => $pids ) {
		$posts_by_blog[ $bid ] = sagnis_multilingual_get_posts_rows( $bid, array_keys( $pids ) );
	}

	$order_map     = sagnis_multilingual_get_language_order_map();
	$include_self  = ! empty( $args['include_self'] );
	$published_only = ! empty( $args['published_only'] );
	$with_urls     = ! empty( $args['with_urls'] );

	$entries = array();
	foreach ( $cluster_rows as $row ) {
		$bid  = (int) $row->blog_id;
		$pid  = (int) $row->post_id;
		if ( ! $include_self && $bid === $blog_id && $pid === $post_id ) {
			continue;
		}
		if ( ! isset( $posts_by_blog[ $bid ][ $pid ] ) ) {
			continue;
		}
		$status = (string) $posts_by_blog[ $bid ][ $pid ]['post_status'];
		if ( $published_only && 'publish' !== $status ) {
			continue;
		}
		$lang     = sagnis_multilingual_get_language_by_blog( $bid );
		$locale   = is_array( $lang ) && isset( $lang['locale'] ) ? (string) $lang['locale'] : '';
		$entries[] = array(
			'_order'     => isset( $order_map[ $bid ] ) ? (int) $order_map[ $bid ] : PHP_INT_MAX,
			'blog_id'    => $bid,
			'post_id'    => $pid,
			'post_type'  => (string) $row->post_type,
			'locale'     => $locale,
			'site_group' => (string) $row->site_group,
			'status'     => $status,
			'url'        => '',
		);
	}

	usort( $entries, 'sagnis_multilingual_compare_translation_entries' );

	if ( $with_urls && ! empty( $entries ) ) {
		$surviving_by_blog = array();
		foreach ( $entries as $entry ) {
			$surviving_by_blog[ $entry['blog_id'] ][] = $entry['post_id'];
		}
		$urls_by_blog = array();
		foreach ( $surviving_by_blog as $bid => $pids ) {
			$urls_by_blog[ $bid ] = sagnis_multilingual_call_for_blog_urls( $bid, $pids );
		}
		foreach ( $entries as &$entry ) {
			$u = $urls_by_blog[ $entry['blog_id'] ];
			if ( isset( $u[ $entry['post_id'] ] ) && is_string( $u[ $entry['post_id'] ] ) ) {
				$entry['url'] = $u[ $entry['post_id'] ];
			}
		}
		unset( $entry );
	}

	$out = array();
	foreach ( $entries as $entry ) {
		unset( $entry['_order'] );
		$out[ (int) $entry['blog_id'] ] = $entry;
	}
	return $out;
}

/**
 * Batch translation lookup for a list-table page on one input blog.
 *
 * Runs 2 link-table queries (input rows by `post_id IN (...)`, then sibling rows by
 * `group_uuid IN (...) AND blog_id != %d` with per-cluster `site_group` check) plus at most
 * 1 direct prefixed status query per distinct sibling blog — query count is independent of
 * the number of input `$post_ids` and uses ZERO `switch_to_blog` calls. Reads link table only.
 *
 * @param int   $blog_id  Input blog ID (list table's current blog).
 * @param int[] $post_ids Input post IDs on `$blog_id`.
 * @param array $args     `published_only` (default true).
 * @return array `array( int input_post_id => array( int sibling_blog_id => entry_array ) )` (all input keys present).
 */
function sagnis_multilingual_batch_get_translations( $blog_id, array $post_ids, $args = array( 'published_only' => true ) ) {
	global $wpdb;

	$defaults       = array( 'published_only' => true );
	$args           = function_exists( 'wp_parse_args' ) ? wp_parse_args( $args, $defaults ) : array_merge( $defaults, is_array( $args ) ? $args : array() );
	$blog_id        = absint( $blog_id );
	$published_only = ! empty( $args['published_only'] );

	$ids  = array();
	$seen = array();
	foreach ( $post_ids as $raw_id ) {
		$pid = absint( $raw_id );
		if ( $pid > 0 && ! isset( $seen[ $pid ] ) ) {
			$seen[ $pid ] = true;
			$ids[]        = $pid;
		}
	}

	$out = array();
	foreach ( $ids as $pid ) {
		$out[ $pid ] = array();
	}
	if ( $blog_id < 1 || empty( $ids ) || ! is_object( $wpdb ) ) {
		return $out;
	}

	$table  = sagnis_multilingual_links_table();
	$id_in  = implode( ', ', $ids );
	$prev   = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		$own_rows = $wpdb->get_results( "SELECT post_id, group_uuid, site_group FROM {$table} WHERE blog_id = {$blog_id} AND post_id IN ({$id_in})" );
		if ( ! is_array( $own_rows ) || ! empty( $wpdb->last_error ) || empty( $own_rows ) ) {
			return $out;
		}

		$inputs_by_group = array();
		$group_site      = array();
		foreach ( $own_rows as $row ) {
			$g = (string) $row->group_uuid;
			if ( ! isset( $inputs_by_group[ $g ] ) ) {
				$inputs_by_group[ $g ] = array();
			}
			$inputs_by_group[ $g ][ (int) $row->post_id ] = true;
			$group_site[ $g ]                            = (string) $row->site_group;
		}

		$guuids         = array_keys( $inputs_by_group );
		$placeholders   = implode( ', ', array_fill( 0, count( $guuids ), '%s' ) );
		$prepare_args   = array_merge( array( "SELECT group_uuid, blog_id, post_id, post_type, site_group FROM {$table} WHERE group_uuid IN ({$placeholders}) AND blog_id != %d" ), $guuids, array( $blog_id ) );
		$sibling_rows   = call_user_func_array( array( $wpdb, 'prepare' ), $prepare_args );
		$sibling_rows   = $wpdb->get_results( $sibling_rows );
		if ( ! is_array( $sibling_rows ) || ! empty( $wpdb->last_error ) || empty( $sibling_rows ) ) {
			return $out;
		}
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev );
		}
	}

	// Filter defensive group match and collect distinct sibling post IDs per blog.
	$candidates_by_blog = array();
	$sibling_items      = array();
	foreach ( $sibling_rows as $row ) {
		$g    = (string) $row->group_uuid;
		$sbid = (int) $row->blog_id;
		$spid = (int) $row->post_id;
		if ( $sbid === $blog_id || ! isset( $group_site[ $g ] ) || (string) $row->site_group !== $group_site[ $g ] || ! isset( $inputs_by_group[ $g ] ) ) {
			continue;
		}
		$sibling_items[] = array(
			'group_uuid' => $g,
			'blog_id'    => $sbid,
			'post_id'    => $spid,
			'post_type'  => (string) $row->post_type,
			'site_group' => (string) $row->site_group,
		);
		$candidates_by_blog[ $sbid ][ $spid ] = true;
	}

	if ( empty( $sibling_items ) ) {
		return $out;
	}

	$status_by_blog = array();
	foreach ( $candidates_by_blog as $sbid => $spids ) {
		$status_by_blog[ $sbid ] = sagnis_multilingual_get_posts_rows( $sbid, array_keys( $spids ) );
	}

	$order_map = sagnis_multilingual_get_language_order_map();
	foreach ( $sibling_items as $item ) {
		$sbid = $item['blog_id'];
		$spid = $item['post_id'];
		if ( ! isset( $status_by_blog[ $sbid ][ $spid ] ) ) {
			continue;
		}
		$status = (string) $status_by_blog[ $sbid ][ $spid ]['post_status'];
		if ( $published_only && 'publish' !== $status ) {
			continue;
		}
		$lang   = sagnis_multilingual_get_language_by_blog( $sbid );
		$locale = is_array( $lang ) && isset( $lang['locale'] ) ? (string) $lang['locale'] : '';
		$entry  = array(
			'_order'     => isset( $order_map[ $sbid ] ) ? (int) $order_map[ $sbid ] : PHP_INT_MAX,
			'blog_id'    => $sbid,
			'post_id'    => $spid,
			'post_type'  => $item['post_type'],
			'locale'     => $locale,
			'site_group' => $item['site_group'],
			'status'     => $status,
			'url'        => '',
		);
		foreach ( array_keys( $inputs_by_group[ $item['group_uuid'] ] ) as $input_pid ) {
			if ( isset( $out[ $input_pid ] ) ) {
				$out[ $input_pid ][ $sbid ] = $entry;
			}
		}
	}

	foreach ( $out as $input_pid => $by_blog ) {
		if ( ! empty( $by_blog ) ) {
			uasort( $by_blog, 'sagnis_multilingual_compare_translation_entries' );
		}
		$sorted = array();
		foreach ( $by_blog as $sbid => $entry ) {
			unset( $entry['_order'] );
			$sorted[ (int) $sbid ] = $entry;
		}
		$out[ $input_pid ] = $sorted;
	}

	return $out;
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'admin_init', 'sagnis_multilingual_maybe_ensure_links_table', 1, 0 );
	add_action( 'before_delete_post', 'sagnis_multilingual_on_before_delete_post', 10, 1 );
}
