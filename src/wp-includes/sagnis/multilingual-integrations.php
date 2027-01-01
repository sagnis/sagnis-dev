<?php
/**
 * Sagnis multilingual REST API fields, WXR reconciliation, and compatibility notices (#338).
 *
 * - Adds read-only `sagnis_language` and `sagnis_translations` REST fields to linkable post types,
 *   with N+1-free collection priming on `the_posts` scoped to main REST queries and cache
 *   invalidation on `switch_blog`.
 * - Reconciles imported `_sagnis_translation_group` postmeta mirrors against the authoritative
 *   network translation link table after `wordpress-importer` runs (zero custom WXR tags).
 * - Displays a one-time import reconciliation summary on `import.php` and an informational
 *   network-admin warning when legacy plugin-based content multilingual plugins are active.
 *
 * Including this file performs hook registration only — zero SQL queries and zero option writes.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns a reference to the per-request REST field cache storage.
 *
 * Structure:
 * - `items`: `blog_id => ( post_id => list of sibling arrays with blog_id, post_id, locale, url, status )`.
 *
 * @return array
 */
function &sagnis_multilingual_rest_cache_storage() {
	static $cache = array( 'items' => array() );
	return $cache;
}

/**
 * Resets the REST field cache completely (e.g. on `switch_blog` or `rest_api_init`).
 *
 * @return void
 */
function sagnis_multilingual_reset_rest_cache() {
	$cache = &sagnis_multilingual_rest_cache_storage();
	$cache = array( 'items' => array() );
	if ( function_exists( 'sagnis_multilingual_reset_translations_cache' ) ) {
		sagnis_multilingual_reset_translations_cache();
	}
}

/**
 * `switch_blog` callback clearing memoized REST translation caches on blog context changes.
 *
 * Priming builds local arrays and commits to cache storage only after URL resolution finishes,
 * so internal blog switches during priming never corrupt partially built cache data.
 *
 * @return void
 */
function sagnis_multilingual_on_switch_blog_reset_rest_cache() {
	sagnis_multilingual_reset_rest_cache();
}

/**
 * Normalizes a lookup entry map/list into the cached REST sibling list shape (self pair excluded).
 *
 * @param array $entries      Entry map/list with `blog_id`, `post_id`, `locale`, `url`.
 * @param int   $self_blog_id Current blog ID (self pair excluded).
 * @param int   $self_post_id Current post ID (self pair excluded).
 * @return array List of arrays with `blog_id`, `post_id`, `locale`, `url`, `status`.
 */
function sagnis_multilingual_rest_items_from_entries( array $entries, $self_blog_id, $self_post_id ) {
	$list = array();
	foreach ( $entries as $m ) {
		if ( ! is_array( $m ) || ! isset( $m['blog_id'], $m['post_id'] ) ) {
			continue;
		}
		$sbid = (int) $m['blog_id'];
		$spid = (int) $m['post_id'];
		if ( $sbid < 1 || $spid < 1 || ( $sbid === (int) $self_blog_id && $spid === (int) $self_post_id ) ) {
			continue;
		}
		$locale = isset( $m['locale'] ) ? (string) $m['locale'] : '';
		if ( '' === $locale ) {
			continue;
		}
		$list[] = array(
			'blog_id' => $sbid,
			'post_id' => $spid,
			'locale'  => $locale,
			'url'     => isset( $m['url'] ) ? (string) $m['url'] : '',
			'status'  => 'publish',
		);
	}
	return $list;
}

/**
 * Registers `sagnis_language` and `sagnis_translations` read-only REST fields (`rest_api_init`).
 *
 * @return void
 */
function sagnis_multilingual_register_rest_fields() {
	sagnis_multilingual_reset_rest_cache();

	/**
	 * Filters whether Sagnis registers its additional multilingual REST fields on post types.
	 *
	 * Set to false to disable field registration when a custom integration already owns the
	 * `sagnis_language` or `sagnis_translations` field names.
	 *
	 * @param bool $enabled Whether to register Sagnis multilingual REST fields. Default true.
	 */
	$enabled = apply_filters( 'sagnis.multilingual_rest_fields_enabled', true );
	if ( ! $enabled || ! function_exists( 'register_rest_field' ) ) {
		return;
	}

	$types = array_values( array_unique( sagnis_multilingual_get_linkable_post_types() ) );
	foreach ( $types as $post_type ) {
		register_rest_field(
			$post_type,
			'sagnis_language',
			array(
				'get_callback' => 'sagnis_multilingual_rest_get_language_field',
				'schema'       => array(
					'description' => 'Language locale and Sagnis site group of the content site.',
					'type'        => 'object',
					'context'     => array( 'view', 'edit' ),
					'readonly'    => true,
					'required'    => array( 'locale', 'site_group' ),
					'properties'  => array(
						'locale'     => array( 'type' => 'string' ),
						'site_group' => array( 'type' => 'string' ),
					),
				),
			)
		);

		register_rest_field(
			$post_type,
			'sagnis_translations',
			array(
				'get_callback' => 'sagnis_multilingual_rest_get_translations_field',
				'schema'       => array(
					'description'          => 'Published translations of this item within the same site group, keyed by locale. Read-only in Alpha 11. Omits non-published counterparts and returns an empty object when none exist.',
					'type'                 => 'object',
					'context'              => array( 'view', 'edit' ),
					'readonly'             => true,
					'additionalProperties' => array(
						'type'       => 'object',
						'properties' => array(
							'blog_id' => array( 'type' => 'integer' ),
							'post_id' => array( 'type' => 'integer' ),
							'url'     => array( 'type' => 'string' ),
							'status'  => array( 'type' => 'string' ),
						),
						'required'   => array( 'blog_id', 'post_id', 'url', 'status' ),
					),
				),
			)
		);
	}
}

/**
 * `get_callback` for the read-only `sagnis_language` REST field.
 *
 * For registry blogs returns the canonical registry `locale` and `site_group`. For blogs not
 * present in the registry (e.g. non-language subsites) returns the blog's `WPLANG` option
 * normalized when non-empty (`''`/`false` become `'en_US'`) and `'site_group' => ''`.
 *
 * @param array $object     Prepared post response array (includes `'id'`).
 * @param string $field_name Field name (unused).
 * @param mixed $request    REST request object (unused).
 * @return array Shape `{ locale: string, site_group: string }`.
 */
function sagnis_multilingual_rest_get_language_field( $object, $field_name = '', $request = null ) {
	unset( $object, $field_name, $request );

	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	$entry   = sagnis_multilingual_get_language_by_blog( $blog_id );
	if ( is_array( $entry ) ) {
		return array(
			'locale'     => isset( $entry['locale'] ) ? (string) $entry['locale'] : 'en_US',
			'site_group' => isset( $entry['site_group'] ) ? (string) $entry['site_group'] : '',
		);
	}

	$wplang = function_exists( 'get_option' ) ? get_option( 'WPLANG', '' ) : '';
	$wplang = is_string( $wplang ) ? trim( $wplang ) : '';
	$locale = 'en_US';
	if ( '' !== $wplang ) {
		$normalized = function_exists( 'sagnis_multilingual_normalize_locale' ) ? sagnis_multilingual_normalize_locale( $wplang ) : $wplang;
		$locale     = is_string( $normalized ) && '' !== $normalized && ! is_wp_error( $normalized ) ? $normalized : 'en_US';
	}

	return array(
		'locale'     => $locale,
		'site_group' => '',
	);
}

/**
 * Converts a list of sibling rows into the locale-keyed REST map shape.
 *
 * @param array $siblings List of arrays with `blog_id`, `post_id`, `locale`, `url`, `status`.
 * @return array|stdClass Locale-keyed map or empty stdClass (`{}` in JSON).
 */
function sagnis_multilingual_format_rest_translations_map( array $siblings ) {
	$map = array();
	foreach ( $siblings as $m ) {
		if ( ! is_array( $m ) || ! isset( $m['locale'] ) || '' === (string) $m['locale'] ) {
			continue;
		}
		$map[ (string) $m['locale'] ] = array(
			'blog_id' => isset( $m['blog_id'] ) ? (int) $m['blog_id'] : 0,
			'post_id' => isset( $m['post_id'] ) ? (int) $m['post_id'] : 0,
			'url'     => isset( $m['url'] ) ? (string) $m['url'] : '',
			'status'  => 'publish',
		);
	}
	return empty( $map ) ? new stdClass() : $map;
}

/**
 * `get_callback` for the read-only `sagnis_translations` REST field.
 *
 * Reads only from the primed static cache when available (zero SQL per item on collections).
 * On cache miss (e.g. unprimed single-item lookup) performs one bounded lookup via
 * `sagnis_multilingual_get_translations` and memoizes the sibling list for subsequent reads.
 *
 * @param array $object     Prepared post response array (`$object['id']` is the local post ID).
 * @param string $field_name Field name (unused).
 * @param mixed $request    REST request object (unused).
 * @return array|stdClass Locale-keyed map of published sibling translations or empty stdClass.
 */
function sagnis_multilingual_rest_get_translations_field( $object, $field_name = '', $request = null ) {
	unset( $field_name, $request );

	$pid = 0;
	if ( is_array( $object ) && isset( $object['id'] ) ) {
		$pid = (int) $object['id'];
	} elseif ( is_object( $object ) && isset( $object->id ) ) {
		$pid = (int) $object->id;
	}
	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	if ( $pid < 1 ) {
		return new stdClass();
	}

	$cache = &sagnis_multilingual_rest_cache_storage();
	if ( isset( $cache['items'][ $blog_id ] ) && is_array( $cache['items'][ $blog_id ] ) && array_key_exists( $pid, $cache['items'][ $blog_id ] ) ) {
		return sagnis_multilingual_format_rest_translations_map( $cache['items'][ $blog_id ][ $pid ] );
	}

	$members = sagnis_multilingual_get_translations( $blog_id, $pid );
	$list    = sagnis_multilingual_rest_items_from_entries( is_array( $members ) ? $members : array(), $blog_id, $pid );

	$cache = &sagnis_multilingual_rest_cache_storage();
	$cache['items'][ $blog_id ][ $pid ] = $list;

	return sagnis_multilingual_format_rest_translations_map( $list );
}

/**
 * `the_posts` filter priming `sagnis_translations` static cache for main REST collection queries.
 *
 * Runs only during REST requests for the main query. Resolves all unprimed input posts in one
 * batch lookup and resolves sibling permalinks grouped per target blog (at most one blog switch
 * per distinct target language blog for the whole page), so per-item REST callbacks run zero SQL
 * and zero blog switches.
 *
 * @param array $posts    Queried post objects (or response-like arrays).
 * @param mixed $wp_query WP_Query instance running the query (optional).
 * @return array Unchanged `$posts`.
 */
function sagnis_multilingual_prime_rest_translations_cache( $posts, $wp_query = null ) {
	if ( ! defined( 'REST_REQUEST' ) || ! REST_REQUEST || ! is_array( $posts ) || empty( $posts ) ) {
		return $posts;
	}
	if ( is_object( $wp_query ) && method_exists( $wp_query, 'is_main_query' ) && ! $wp_query->is_main_query() ) {
		return $posts;
	}

	$pids = array();
	foreach ( $posts as $p ) {
		$pid = 0;
		if ( is_object( $p ) && isset( $p->ID ) ) {
			$pid = (int) $p->ID;
		} elseif ( is_array( $p ) && isset( $p['id'] ) ) {
			$pid = (int) $p['id'];
		}
		if ( $pid > 0 ) {
			$pids[ $pid ] = $pid;
		}
	}
	if ( empty( $pids ) ) {
		return $posts;
	}

	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	$first_post = reset( $posts );
	$first_type = '';
	if ( is_object( $first_post ) && isset( $first_post->post_type ) ) {
		$first_type = (string) $first_post->post_type;
	} elseif ( is_array( $first_post ) && isset( $first_post['type'] ) ) {
		$first_type = (string) $first_post['type'];
	}
	if ( '' !== $first_type && ! in_array( $first_type, sagnis_multilingual_get_linkable_post_types(), true ) ) {
		return $posts;
	}
	if ( sagnis_multilingual_get_language_by_blog( $blog_id ) && ! sagnis_multilingual_blog_group_has_multiple_languages( $blog_id ) ) {
		return $posts;
	}

	$cache = &sagnis_multilingual_rest_cache_storage();
	$known = isset( $cache['items'][ $blog_id ] ) && is_array( $cache['items'][ $blog_id ] ) ? $cache['items'][ $blog_id ] : array();

	$missing_ids = array();
	foreach ( $pids as $pid ) {
		if ( ! array_key_exists( $pid, $known ) ) {
			$missing_ids[] = $pid;
		}
	}
	if ( empty( $missing_ids ) ) {
		return $posts;
	}

	$batch = sagnis_multilingual_batch_get_translations(
		$blog_id,
		$missing_ids,
		array( 'published_only' => true, 'with_urls' => true )
	);

	// Build into a local array first so internal switch_blog resets during URL resolution cannot touch it.
	$primed = array();
	foreach ( $missing_ids as $pid ) {
		$siblings = isset( $batch[ $pid ] ) && is_array( $batch[ $pid ] ) ? $batch[ $pid ] : array();
		$primed[ $pid ] = sagnis_multilingual_rest_items_from_entries( $siblings, $blog_id, $pid );
	}

	$cache = &sagnis_multilingual_rest_cache_storage();
	foreach ( $primed as $pid => $list ) {
		$cache['items'][ $blog_id ][ $pid ] = $list;
	}

	return $posts;
}

/**
 * Returns a reference to in-memory WXR import collection state.
 *
 * @return array Structure `{ active: bool, collected: array<int, string> }`.
 */
function &sagnis_multilingual_wxr_state_storage() {
	static $state = array(
		'active'    => false,
		'collected' => array(),
	);
	return $state;
}

/**
 * `import_start` callback resetting WXR mirror collection state.
 *
 * @return void
 */
function sagnis_multilingual_on_wxr_import_start() {
	$state              = &sagnis_multilingual_wxr_state_storage();
	$state['active']    = true;
	$state['collected'] = array();
	$state['seen']      = array();
	if ( function_exists( 'add_filter' ) ) {
		add_filter( 'wp_import_post_meta', 'sagnis_multilingual_filter_wxr_post_meta', 10, 3 );
	}
}

/**
 * `wp_import_post_meta` filter capturing `_sagnis_translation_group` and withholding it from `add_post_meta`.
 *
 * Runs in WP Importer before `process_post_metas` loops rows and calls `add_post_meta`. Collecting
 * values here and removing them from `$postmeta` guarantees the importer never appends duplicate or
 * non-string mirror rows to an existing or new post; only canonical `sync_post_mirror` writes mirrors
 * after reconciliation decides the authoritative cluster UUID.
 *
 * @param array $postmeta Meta rows for a post (`key`, `value` entries).
 * @param int   $post_id  Local post ID.
 * @param array $post     Raw WXR post array (unused).
 * @return array Filtered meta rows without `_sagnis_translation_group`.
 */
function sagnis_multilingual_filter_wxr_post_meta( $postmeta, $post_id, $post = array() ) {
	unset( $post );
	$state = &sagnis_multilingual_wxr_state_storage();
	if ( empty( $state['active'] ) || ! is_array( $postmeta ) ) {
		return $postmeta;
	}
	$pid = (int) $post_id;
	if ( $pid < 1 ) {
		return $postmeta;
	}
	foreach ( $postmeta as $mk => $meta ) {
		$key = is_array( $meta ) && isset( $meta['key'] ) ? (string) $meta['key'] : '';
		if ( '_sagnis_translation_group' !== $key ) {
			continue;
		}
		$state['seen'][ $pid ] = true;
		if ( is_string( $meta['value'] ) ) {
			$state['collected'][ $pid ] = trim( $meta['value'] );
		}
		unset( $postmeta[ $mk ] );
	}
	return $postmeta;
}

/**
 * `import_post_meta` callback collecting `_sagnis_translation_group` values in memory only.
 *
 * Runs right after the importer's `add_post_meta`, so `$post_id` is the newly created local ID.
 * Zero SQL or option writes happen here and nothing is echoed.
 *
 * @param int    $post_id Newly created local post ID.
 * @param string $key     Imported meta key.
 * @param mixed  $value   Imported meta value.
 * @return void
 */
function sagnis_multilingual_on_wxr_import_post_meta( $post_id, $key, $value ) {
	$state = &sagnis_multilingual_wxr_state_storage();
	if ( ! empty( $state['active'] ) && '_sagnis_translation_group' === $key ) {
		$state['seen'][ (int) $post_id ] = true;
		if ( is_string( $value ) ) {
			$state['collected'][ (int) $post_id ] = trim( $value );
		}
	}
}

/**
 * `import_end` callback running link reconciliation and storing a short-lived summary transient.
 *
 * Always resets in-memory collection state in `finally` before reconciling. Never echoes output.
 *
 * @return void
 */
function sagnis_multilingual_on_wxr_import_end() {
	$state = &sagnis_multilingual_wxr_state_storage();
	if ( empty( $state['active'] ) ) {
		return;
	}

	$map  = is_array( $state['collected'] ) ? $state['collected'] : array();
	$seen = isset( $state['seen'] ) && is_array( $state['seen'] ) ? array_keys( $state['seen'] ) : array();
	$state['active']    = false;
	$state['collected'] = array();
	$state['seen']      = array();
	if ( function_exists( 'remove_filter' ) ) {
		remove_filter( 'wp_import_post_meta', 'sagnis_multilingual_filter_wxr_post_meta', 10 );
	}

	$summary = array(
		'posts_linked'        => 0,
		'skipped_collisions'  => 0,
		'mirror_cleaned'      => 0,
	);

	try {
		$computed = sagnis_multilingual_reconcile_wxr_groups( $map );
		if ( is_array( $computed ) ) {
			foreach ( array_keys( $summary ) as $k ) {
				if ( isset( $computed[ $k ] ) ) {
					$summary[ $k ] = (int) $computed[ $k ];
				}
			}
		}
		// Posts that carried only non-string values never entered reconcile; align their mirrors to link rows (or remove).
		$extra_blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
		foreach ( $seen as $seen_pid ) {
			$seen_pid = (int) $seen_pid;
			if ( $seen_pid > 0 && ! array_key_exists( $seen_pid, $map ) ) {
				$row = sagnis_multilingual_get_post_link_row( $extra_blog_id, $seen_pid );
				sagnis_multilingual_sync_post_mirror( $extra_blog_id, $seen_pid, is_array( $row ) && isset( $row['group_uuid'] ) ? (string) $row['group_uuid'] : null );
			}
		}
	} catch ( Throwable $e ) {
		// Fail closed with zero summary rather than breaking importer completion.
	}

	$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	if ( $user_id > 0 && function_exists( 'set_transient' ) ) {
		$ttl = defined( 'MINUTE_IN_SECONDS' ) ? ( 5 * MINUTE_IN_SECONDS ) : 300;
		set_transient( 'sagnis_multilingual_wxr_summary_' . $user_id, $summary, $ttl );
	}
}

/**
 * Checks whether a string is a canonical hex UUID accepted by `wp_is_uuid`.
 *
 * @param string $uuid Lowercase candidate UUID string.
 * @return bool
 */
function sagnis_multilingual_is_valid_wxr_uuid( $uuid ) {
	if ( ! is_string( $uuid ) || '' === $uuid ) {
		return false;
	}
	if ( function_exists( 'wp_is_uuid' ) ) {
		return (bool) wp_is_uuid( $uuid );
	}
	return (bool) preg_match( '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $uuid );
}

/**
 * Resolves a target cluster UUID for a raw WXR `_sagnis_translation_group` value on a site group.
 *
 * Preserves the original lowercase UUID when it is a valid UUID and either has no rows in the
 * link table yet or all its existing rows belong to `$site_group`. Otherwise (invalid raw value
 * or cross-site-group UUID collision) derives a deterministic UUID-v4-format remap string from
 * `(network_id, site_group, raw_value)` so sequential imports converge without extra storage.
 *
 * @param mixed  $raw        Raw meta value string from WXR.
 * @param string $site_group Target blog's site group slug.
 * @param array  $uuid_groups Map of lowercase UUID => array of existing `site_group` strings.
 * @return string Target cluster UUID string.
 */
function sagnis_multilingual_resolve_wxr_target_uuid( $raw, $site_group, array $uuid_groups ) {
	$raw      = is_string( $raw ) ? $raw : (string) $raw;
	$u        = strtolower( trim( $raw ) );
	$groups_u = isset( $uuid_groups[ $u ] ) && is_array( $uuid_groups[ $u ] ) ? $uuid_groups[ $u ] : array();
	$other    = array_diff( $groups_u, array( (string) $site_group ) );

	if ( sagnis_multilingual_is_valid_wxr_uuid( $u ) && ( empty( $groups_u ) || empty( $other ) ) ) {
		return $u;
	}

	$network_id = function_exists( 'get_current_network_id' ) ? (int) get_current_network_id() : 1;
	$h          = md5( 'sagnis-wxr-remap:' . $network_id . '|' . (string) $site_group . '|' . (string) $raw );
	$h[12]      = '4';
	$h[16]      = '8';
	return substr( $h, 0, 8 ) . '-' . substr( $h, 8, 4 ) . '-' . substr( $h, 12, 4 ) . '-' . substr( $h, 16, 4 ) . '-' . substr( $h, 20, 12 );
}

/**
 * Reconciles imported `_sagnis_translation_group` mirror meta into translation link rows.
 *
 * Must run on the target blog's current blog context (`get_current_blog_id()`). Never reads
 * postmeta as link truth: link membership is only in `translation_links`, and postmeta is kept
 * as an exact 1:1 mirror of each linked post's row.
 *
 * Summary semantics (always integer counts):
 * - `posts_linked`: number of input candidate posts linked to their resolved target cluster
 *   after reconciliation (counted once per post, including already-identical idempotent rows).
 * - `skipped_collisions`: candidate posts not linked due to an occupied cluster/blog slot,
 *   an existing link to a different cluster, or a link-service `WP_Error`. When no link row
 *   exists for the post (occupied slot / link error), its imported mirror meta is removed so
 *   mirror 1:1 holds; when a pre-existing link row in a different cluster exists, its link row
 *   is kept and its mirror is restored to that authoritative link row's UUID.
 * - `mirror_cleaned`: input posts that exist on the current blog but have a non-linkable
 *   `post_type` and therefore had their `_sagnis_translation_group` mirror meta removed.
 *
 * Non-registry current blogs return a zero summary immediately and leave both link rows and
 * postmeta completely untouched. Nonexistent post IDs are skipped with zero side effects.
 *
 * @param array $post_id_to_uuid Map of local post ID => raw `_sagnis_translation_group` string.
 * @return array Summary array with integer keys `posts_linked`, `skipped_collisions`, `mirror_cleaned`.
 */
function sagnis_multilingual_reconcile_wxr_groups( array $post_id_to_uuid ) {
	$summary = array(
		'posts_linked'       => 0,
		'skipped_collisions' => 0,
		'mirror_cleaned'     => 0,
	);

	global $wpdb;
	if ( ! is_object( $wpdb ) ) {
		return $summary;
	}

	$blog_id = function_exists( 'get_current_blog_id' ) ? (int) get_current_blog_id() : 1;
	$entry   = sagnis_multilingual_get_language_by_blog( $blog_id );
	if ( ! is_array( $entry ) || ! isset( $entry['site_group'] ) || '' === (string) $entry['site_group'] || empty( $post_id_to_uuid ) ) {
		return $summary;
	}

	$raw_by_id = array();
	foreach ( $post_id_to_uuid as $raw_pid => $raw_val ) {
		$pid = (int) $raw_pid;
		if ( $pid > 0 && ( is_string( $raw_val ) || is_numeric( $raw_val ) ) ) {
			$raw_by_id[ $pid ] = (string) $raw_val;
		}
	}
	if ( empty( $raw_by_id ) ) {
		return $summary;
	}

	$group   = (string) $entry['site_group'];
	$linkable = sagnis_multilingual_get_linkable_post_types();
	$table   = $wpdb->get_blog_prefix( $blog_id ) . 'posts';
	$ids_in  = implode( ', ', array_map( 'absint', array_keys( $raw_by_id ) ) );
	$sql     = "SELECT ID, post_type FROM {$table} WHERE ID IN ({$ids_in})";

	$prev_suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	try {
		$rows = $wpdb->get_results( $sql );
	} finally {
		if ( method_exists( $wpdb, 'suppress_errors' ) ) {
			$wpdb->suppress_errors( $prev_suppress );
		}
	}

	$types_by_id = array();
	if ( is_array( $rows ) ) {
		foreach ( $rows as $row ) {
			if ( is_object( $row ) && isset( $row->ID ) ) {
				$types_by_id[ (int) $row->ID ] = isset( $row->post_type ) ? (string) $row->post_type : '';
			}
		}
	}

	$candidates = array();
	foreach ( $raw_by_id as $pid => $raw_val ) {
		if ( ! isset( $types_by_id[ $pid ] ) ) {
			continue; // Nonexistent post on this blog: skip cleanly.
		}
		if ( ! in_array( $types_by_id[ $pid ], $linkable, true ) ) {
			sagnis_multilingual_sync_post_mirror( $blog_id, $pid, null );
			++$summary['mirror_cleaned'];
			continue;
		}
		$candidates[ $pid ] = $raw_val;
	}

	if ( empty( $candidates ) ) {
		return $summary;
	}

	$valid_uuids = array();
	foreach ( $candidates as $raw_val ) {
		$u = strtolower( trim( (string) $raw_val ) );
		if ( sagnis_multilingual_is_valid_wxr_uuid( $u ) ) {
			$valid_uuids[ $u ] = $u;
		}
	}
	$valid_uuids = array_values( $valid_uuids );

	$uuid_groups  = array();
	$links_table = sagnis_multilingual_links_table();
	if ( ! empty( $valid_uuids ) ) {
		$placeholders = implode( ', ', array_fill( 0, count( $valid_uuids ), '%s' ) );
		$usql         = $wpdb->prepare( "SELECT DISTINCT group_uuid, site_group FROM {$links_table} WHERE group_uuid IN ({$placeholders})", $valid_uuids );

		$prev_suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
		try {
			$urows = $wpdb->get_results( $usql );
		} finally {
			if ( method_exists( $wpdb, 'suppress_errors' ) ) {
				$wpdb->suppress_errors( $prev_suppress );
			}
		}
		if ( is_array( $urows ) && empty( $wpdb->last_error ) ) {
			foreach ( $urows as $urow ) {
				if ( is_object( $urow ) && isset( $urow->group_uuid ) ) {
					$ug = strtolower( (string) $urow->group_uuid );
					$uuid_groups[ $ug ][] = (string) ( isset( $urow->site_group ) ? $urow->site_group : '' );
				}
			}
		}
	}
	$uuid_groups_flat = array();
	foreach ( $uuid_groups as $ug => $sg_map ) {
		$uuid_groups_flat[ $ug ] = array_values( $sg_map );
	}

	$target_by_raw = array();
	$target_by_pid = array();
	foreach ( $candidates as $pid => $raw_val ) {
		if ( ! array_key_exists( $raw_val, $target_by_raw ) ) {
			$target_by_raw[ $raw_val ] = sagnis_multilingual_resolve_wxr_target_uuid( $raw_val, $group, $uuid_groups_flat );
		}
		$target_by_pid[ $pid ] = $target_by_raw[ $raw_val ];
	}

	ksort( $candidates, SORT_NUMERIC );
	foreach ( $candidates as $pid => $raw_val ) {
		$target_uuid = $target_by_pid[ $pid ];
		$existing    = sagnis_multilingual_get_post_link_row( $blog_id, $pid );

		if ( is_array( $existing ) && isset( $existing['group_uuid'] ) ) {
			if ( strtolower( (string) $existing['group_uuid'] ) === $target_uuid ) {
				sagnis_multilingual_sync_post_mirror( $blog_id, $pid, $target_uuid );
				++$summary['posts_linked'];
			} else {
				// Never move an existing link row across clusters; restore its single canonical mirror to its link row UUID.
				sagnis_multilingual_sync_post_mirror( $blog_id, $pid, (string) $existing['group_uuid'] );
				++$summary['skipped_collisions'];
			}
			continue;
		}

		$res = sagnis_multilingual_link_post_to_cluster( $target_uuid, $group, $blog_id, $pid, 'manual', array() );
		if ( is_wp_error( $res ) || ! is_array( $res ) || empty( $res['group_uuid'] ) ) {
			sagnis_multilingual_sync_post_mirror( $blog_id, $pid, null );
			++$summary['skipped_collisions'];
			continue;
		}

		// Ensure mirror equals the exact cluster UUID returned by the link service.
		if ( strtolower( (string) $res['group_uuid'] ) !== $target_uuid ) {
			sagnis_multilingual_sync_post_mirror( $blog_id, $pid, (string) $res['group_uuid'] );
		}
		++$summary['posts_linked'];
	}

	return $summary;
}

/**
 * Renders the one-time WXR reconciliation summary notice on `import.php`.
 *
 * Reads and immediately deletes the current user's summary transient; never echoes raw strings.
 *
 * @return void
 */
function sagnis_multilingual_render_wxr_import_summary_notice() {
	$screen_ok = false;
	if ( function_exists( 'get_current_screen' ) ) {
		$screen = get_current_screen();
		if ( is_object( $screen ) && isset( $screen->base ) && 'import' === $screen->base ) {
			$screen_ok = true;
		}
	}
	if ( ! $screen_ok && isset( $GLOBALS['pagenow'] ) && is_string( $GLOBALS['pagenow'] ) && 'import.php' === $GLOBALS['pagenow'] ) {
		$screen_ok = true;
	}
	if ( ! $screen_ok ) {
		return;
	}

	if ( ! function_exists( 'current_user_can' ) || ( ! current_user_can( 'import' ) && ! current_user_can( 'manage_options' ) ) ) {
		return;
	}

	$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	if ( $user_id < 1 || ! function_exists( 'get_transient' ) ) {
		return;
	}

	$key     = 'sagnis_multilingual_wxr_summary_' . $user_id;
	$summary = get_transient( $key );
	if ( function_exists( 'delete_transient' ) ) {
		delete_transient( $key );
	}
	if ( ! is_array( $summary ) ) {
		return;
	}

	$linked  = isset( $summary['posts_linked'] ) ? (int) $summary['posts_linked'] : 0;
	$skipped = isset( $summary['skipped_collisions'] ) ? (int) $summary['skipped_collisions'] : 0;
	$cleaned = isset( $summary['mirror_cleaned'] ) ? (int) $summary['mirror_cleaned'] : 0;

	$message = sprintf(
		'Sagnis multilingual links: %d posts linked, %d skipped due to existing slots, %d link mirrors cleaned.',
		$linked,
		$skipped,
		$cleaned
	);

	echo '<div class="notice notice-info is-dismissible"><p>' . esc_html( $message ) . '</p></div>';
}

/**
 * Returns plugin basenames of third-party content-multilingual plugins that conflict with native per-site languages.
 *
 * @return string[] Candidate plugin basenames.
 */
function sagnis_multilingual_get_conflicting_plugin_slugs() {
	return array(
		'polylang/polylang.php',
		'polylang-pro/polylang.php',
		'sitepress-multilingual-cms/sitepress.php',
		'weglot/weglot.php',
		'translatepress-multilingual/index.php',
		'gtranslate/gtranslate.php',
	);
}

/**
 * Renders an informational warning on Network Admin → Multilingual when content-multilingual plugins are active.
 *
 * Informational only: never calls `deactivate_plugins`, writes options, or uses dismissal meta state.
 *
 * @return void
 */
function sagnis_multilingual_render_plugin_conflict_notice() {
	if ( ! function_exists( 'is_network_admin' ) || ! is_network_admin() ) {
		return;
	}
	if ( ! isset( $_GET['page'] ) || ! is_string( $_GET['page'] ) ) {
		return;
	}
	$raw_page = function_exists( 'wp_unslash' ) ? wp_unslash( $_GET['page'] ) : $_GET['page'];
	$page     = function_exists( 'sanitize_key' ) ? sanitize_key( $raw_page ) : preg_replace( '/[^a-z0-9_-]/', '', strtolower( (string) $raw_page ) );
	if ( 'sagnis-multilingual' !== $page ) {
		return;
	}
	if ( ! function_exists( 'current_user_can' ) || ! current_user_can( 'manage_network' ) ) {
		return;
	}

	if ( ! function_exists( 'is_plugin_active_for_network' ) || ! function_exists( 'is_plugin_active' ) || ! function_exists( 'get_plugins' ) ) {
		$plugin_file = ABSPATH . 'wp-admin/includes/plugin.php';
		if ( is_file( $plugin_file ) ) {
			require_once $plugin_file;
		}
	}
	if ( ! function_exists( 'is_plugin_active_for_network' ) || ! function_exists( 'is_plugin_active' ) || ! function_exists( 'get_plugins' ) ) {
		return;
	}

	$matched = array();
	foreach ( sagnis_multilingual_get_conflicting_plugin_slugs() as $slug ) {
		if ( is_plugin_active_for_network( $slug ) || is_plugin_active( $slug ) ) {
			$matched[] = $slug;
		}
	}
	if ( empty( $matched ) ) {
		return;
	}

	$warning = sprintf(
		'Sagnis native multilingual manages languages per site and should not be combined with plugin content-multilingual models on the same content. The following active plugins may conflict with per-site language URLs and queries: %s. Review your plugins before editing content.',
		implode( ', ', $matched )
	);
	$plugins_url = function_exists( 'network_admin_url' ) ? network_admin_url( 'plugins.php' ) : '';

	echo '<div class="notice notice-warning"><p>' . esc_html( $warning );
	if ( '' !== $plugins_url ) {
		echo ' <a href="' . esc_url( $plugins_url ) . '">' . esc_html( 'Open Network Admin Plugins' ) . '</a>';
	}
	echo '</p></div>';
}

if ( function_exists( 'add_action' ) ) {
	add_action( 'rest_api_init', 'sagnis_multilingual_register_rest_fields', 10, 0 );
	add_action( 'switch_blog', 'sagnis_multilingual_on_switch_blog_reset_rest_cache', 99, 0 );
	add_action( 'import_start', 'sagnis_multilingual_on_wxr_import_start', 1, 0 );
	add_action( 'import_post_meta', 'sagnis_multilingual_on_wxr_import_post_meta', 10, 3 );
	add_action( 'import_end', 'sagnis_multilingual_on_wxr_import_end', 20, 0 );
	add_action( 'admin_notices', 'sagnis_multilingual_render_wxr_import_summary_notice', 20, 0 );
	add_action( 'network_admin_notices', 'sagnis_multilingual_render_plugin_conflict_notice', 10, 0 );
}
if ( function_exists( 'add_filter' ) ) {
	add_filter( 'the_posts', 'sagnis_multilingual_prime_rest_translations_cache', 20, 2 );
}
