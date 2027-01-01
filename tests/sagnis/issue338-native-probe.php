<?php
/**
 * HTTP probe for #338 native MySQL/MariaDB REST, WXR and plugin/theme verification.
 *
 * Required from the test mu-plugin on `init` priority 1 when the token-protected
 * `s338_probe` query parameter matches S338_TOKEN. Never part of the packaged ZIP.
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

$P = array();
$payload_file = isset( $_SERVER['HTTP_X_S338_PAYLOAD_FILE'] ) ? (string) $_SERVER['HTTP_X_S338_PAYLOAD_FILE'] : '';
if ( '' !== $payload_file && is_file( $payload_file ) ) {
	$decoded = json_decode( (string) file_get_contents( $payload_file ), true );
	if ( is_array( $decoded ) ) {
		$P = $decoded;
	}
	@unlink( $payload_file );
}

@set_time_limit( 300 );
@ini_set( 'memory_limit', '512M' );

$action = isset( $P['action'] ) ? (string) $P['action'] : 'baseline';

$GLOBALS['S338_OUT'] = array(
	'action'      => $action,
	'completed'   => false,
	'php_warnings' => array(),
	'flushed'     => false,
);

/**
 * Recursively converts WP_Error to JSON-safe arrays.
 *
 * @param mixed $value Value.
 * @return mixed
 */
function s338_clean_value( $value ) {
	if ( is_object( $value ) && is_a( $value, 'WP_Error' ) ) {
		return array(
			'wp_error' => (string) $value->get_error_code(),
			'code'     => (string) $value->get_error_code(),
			'message'  => (string) $value->get_error_message(),
		);
	}
	if ( is_array( $value ) ) {
		$out = array();
		foreach ( $value as $k => $v ) {
			$out[ $k ] = s338_clean_value( $v );
		}
		return $out;
	}
	return $value;
}

/**
 * Shutdown-safe JSON flush.
 */
function s338_native_flush() {
	if ( ! empty( $GLOBALS['S338_OUT']['flushed'] ) ) {
		return;
	}
	$GLOBALS['S338_OUT']['flushed'] = true;
	$capture                       = '';
	while ( function_exists( 'ob_get_level' ) && ob_get_level() > 0 ) {
		$capture = (string) ob_get_clean() . $capture;
	}
	$last = error_get_last();
	if ( is_array( $last ) && isset( $last['type'] ) && E_ERROR === (int) $last['type'] ) {
		$GLOBALS['S338_OUT']['fatal_shutdown_error'] = $last;
	}
	if ( ! empty( $capture ) ) {
		$GLOBALS['S338_OUT']['pre_output_tail'] = substr( $capture, -2000 );
	}
	$GLOBALS['S338_OUT']['in_import_unfinished'] = ! empty( $GLOBALS['S338_IN_IMPORT'] );
	if ( function_exists( 'ms_is_switched' ) ) {
		$GLOBALS['S338_OUT']['ms_is_switched_final'] = ms_is_switched();
	}
	if ( ! headers_sent() ) {
		http_response_code( 200 );
		header( 'Content-Type: application/json; charset=utf-8', true );
	}
	echo "\n===S338JSON===\n" . wp_json_encode( s338_clean_value( $GLOBALS['S338_OUT'] ), JSON_UNESCAPED_SLASHES );
}

set_error_handler(
	static function ( $severity, $message, $file = '', $line = 0 ) {
		if ( ! ( error_reporting() & $severity ) ) {
			return true;
		}
		$GLOBALS['S338_OUT']['php_warnings'][] = array(
			'severity' => (int) $severity,
			'message'  => (string) $message,
			'file'     => (string) $file,
			'line'     => (int) $line,
		);
		return true;
	},
	E_WARNING | E_USER_WARNING | E_NOTICE | E_USER_NOTICE | E_DEPRECATED
);

register_shutdown_function( 's338_native_flush' );

/**
 * Inserts a post with exact byte-preserved slashed strings and verifies stored values.
 */
function s338_insert_exact_post( $blog_id, array $args ) {
	global $wpdb;
	$stored = null;
	$pid    = 0;
	switch_to_blog( (int) $blog_id );
	try {
		$clean_args = array(
			'post_title'   => wp_slash( (string) $args['post_title'] ),
			'post_content' => wp_slash( (string) $args['post_content'] ),
			'post_status'  => (string) ( $args['post_status'] ?? 'publish' ),
			'post_type'    => (string) ( $args['post_type'] ?? 'post' ),
			'post_author'  => 1,
		);
		if ( isset( $args['post_name'] ) && null !== $args['post_name'] && '' !== $args['post_name'] ) {
			$clean_args['post_name'] = (string) $args['post_name'];
		}
		if ( isset( $args['import_id'] ) ) {
			$clean_args['import_id'] = (int) $args['import_id'];
		}
		$res = wp_insert_post( $clean_args, true );
		if ( is_wp_error( $res ) ) {
			return array( 'error' => $res->get_error_code() . ': ' . $res->get_error_message() );
		}
		$pid = (int) $res;
		clean_post_cache( $pid );
	} finally {
		restore_current_blog();
	}

	$ptable = $wpdb->get_blog_prefix( (int) $blog_id ) . 'posts';
	$row    = $wpdb->get_row( $wpdb->prepare( "SELECT ID, post_title, post_content, post_status, post_type, post_name FROM {$ptable} WHERE ID = %d", $pid ) );
	return array(
		'post_id'       => $pid,
		'title'         => $row ? (string) $row->post_title : '',
		'content'       => $row ? (string) $row->post_content : '',
		'status'        => $row ? (string) $row->post_status : '',
		'post_type'     => $row ? (string) $row->post_type : '',
		'name'          => $row ? (string) $row->post_name : '',
		'matches_input' => $row ? ( (string) $row->post_title === (string) $args['post_title'] && (string) $row->post_content === (string) $args['post_content'] ) : false,
	);
}

/**
 * Collects posts, link rows, mirror meta values and mirror invariants on a blog via direct SQL.
 */
function s338_collect_target_snapshot( $blog_id ) {
	global $wpdb;
	$blog_id = (int) $blog_id;
	$p       = $wpdb->get_blog_prefix( $blog_id );
	$pt      = $p . 'posts';
	$pmt     = $p . 'postmeta';
	$lt      = sagnis_multilingual_links_table();

	$posts = $wpdb->get_results( "SELECT ID, post_title, post_content, post_type, post_status, post_name FROM {$pt} ORDER BY ID ASC" );
	$list  = array();
	foreach ( is_array( $posts ) ? $posts : array() as $row ) {
		$pid        = (int) $row->ID;
		$link_row   = $wpdb->get_row( $wpdb->prepare( "SELECT group_uuid, site_group, post_type FROM {$lt} WHERE blog_id = %d AND post_id = %d LIMIT 1", $blog_id, $pid ) );
		$meta_rows  = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM {$pmt} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", $pid, '_sagnis_translation_group' ) );
		$meta_vals  = array_map( static function ( $m ) { return (string) $m->meta_value; }, is_array( $meta_rows ) ? $meta_rows : array() );
		$list[]     = array(
			'ID'            => $pid,
			'post_title'    => (string) $row->post_title,
			'post_content'  => (string) $row->post_content,
			'post_type'     => (string) $row->post_type,
			'post_status'   => (string) $row->post_status,
			'post_name'     => (string) $row->post_name,
			'link_uuid'     => is_object( $link_row ) ? (string) $link_row->group_uuid : null,
			'link_site'     => is_object( $link_row ) ? (string) $link_row->site_group : null,
			'mirror_values' => $meta_vals,
			'translations'  => sagnis_multilingual_get_translations( $blog_id, $pid ),
		);
	}

	$links_for_blog = $wpdb->get_results( $wpdb->prepare( "SELECT group_uuid, site_group, blog_id, post_id, post_type FROM {$lt} WHERE blog_id = %d ORDER BY post_id ASC", $blog_id ) );
	$all_links      = $wpdb->get_results( "SELECT group_uuid, site_group, blog_id, post_id, post_type FROM {$lt} ORDER BY id ASC" );

	$invariant_errors = array();
	foreach ( is_array( $links_for_blog ) ? $links_for_blog : array() as $lr ) {
		$pid  = (int) $lr->post_id;
		$vals = t338_vals_for_post( $wpdb, $pmt, $pid );
		$uuid = (string) $lr->group_uuid;
		if ( count( $vals ) !== 1 || $vals[0] !== $uuid ) {
			$invariant_errors[] = "Link ({$blog_id},{$pid},{$uuid}) mirror mismatch: " . wp_json_encode( $vals );
		}
	}
	$all_meta = $wpdb->get_results( $wpdb->prepare( "SELECT post_id, meta_value FROM {$pmt} WHERE meta_key = %s", '_sagnis_translation_group' ) );
	foreach ( is_array( $all_meta ) ? $all_meta : array() as $mr ) {
		$pid = (int) $mr->post_id;
		$cnt = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$lt} WHERE blog_id = %d AND post_id = %d AND group_uuid = %s", $blog_id, $pid, (string) $mr->meta_value ) );
		if ( 1 !== $cnt ) {
			$invariant_errors[] = "Orphan or stale mirror meta on ({$blog_id},{$pid},{$mr->meta_value}) count={$cnt}";
		}
	}

	$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	$summary_tr = false;
	if ( $user_id > 0 ) {
		// Transients are stored in the blog options table active during import_end (the target blog).
		switch_to_blog( $blog_id );
		try {
			$summary_tr = get_transient( 'sagnis_multilingual_wxr_summary_' . $user_id );
		} finally {
			restore_current_blog();
		}
	}

	return array(
		'blog_id'           => $blog_id,
		'posts'             => $list,
		'links_for_blog'    => $links_for_blog,
		'all_links'         => $all_links,
		'all_link_count'    => (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt}" ),
		'invariant_errors'  => $invariant_errors,
		'summary_transient' => $summary_tr,
		'current_blog_id'   => get_current_blog_id(),
		'ms_is_switched'    => function_exists( 'ms_is_switched' ) ? ms_is_switched() : null,
	);
}

function t338_vals_for_post( $wpdb, $pmt, $pid ) {
	$rows = $wpdb->get_results( $wpdb->prepare( "SELECT meta_value FROM {$pmt} WHERE post_id = %d AND meta_key = %s ORDER BY meta_id ASC", (int) $pid, '_sagnis_translation_group' ) );
	return array_map( static function ( $m ) { return (string) $m->meta_value; }, is_array( $rows ) ? $rows : array() );
}

try {
	global $wpdb;
	// Default: act as super-admin except for session_nonce where cookie auth must speak for itself.
	if ( 'session_nonce' !== $action ) {
		wp_set_current_user( (int) ( $P['admin_user_id'] ?? 1 ) );
	}

	if ( 'baseline' === $action || 'inspect' === $action ) {
		sagnis_multilingual_reset_registry_cache();
		$lt = sagnis_multilingual_links_table();
		$prev = $wpdb->suppress_errors( true );
		$link_count = $wpdb->get_var( "SELECT COUNT(*) FROM {$lt}" );
		$wpdb->suppress_errors( $prev );
		$allowed = get_site_option( 'allowedthemes', array() );
		$GLOBALS['S338_OUT']['state'] = array(
			'is_multisite'         => is_multisite(),
			'siteurl_blog1'        => get_blog_option( 1, 'siteurl' ),
			'home_blog1'           => get_blog_option( 1, 'home' ),
			'permalink_blog1'      => get_blog_option( 1, 'permalink_structure' ),
			'template_blog1'       => get_blog_option( 1, 'template' ),
			'stylesheet_blog1'     => get_blog_option( 1, 'stylesheet' ),
			'wplang_blog1'         => get_blog_option( 1, 'WPLANG' ),
			'wplang_blog1_raw'     => get_blog_option( 1, 'WPLANG', null ),
			'allowedthemes'        => is_array( $allowed ) ? array_keys( $allowed ) : $allowed,
			'mail_count'           => (int) get_site_option( 's338_mail_counter', 0 ),
			'wp_import_predefined' => class_exists( 'WP_Import', false ),
			'link_table'           => $lt,
			'link_count'           => null === $link_count ? 0 : (int) $link_count,
			'registry'             => sagnis_multilingual_get_registry(),
			'languages'            => sagnis_multilingual_get_languages(),
			'current_blog_id'      => get_current_blog_id(),
			'current_user_id'      => get_current_user_id(),
		);
	} elseif ( 'create_group' === $action ) {
		$res = sagnis_multilingual_create_group( (string) ( $P['label'] ?? 'Group' ), (string) ( $P['slug'] ?? '' ), 1 );
		sagnis_multilingual_reset_registry_cache();
		$GLOBALS['S338_OUT']['result'] = $res;
	} elseif ( 'provision' === $action ) {
		$spec = isset( $P['spec'] ) && is_array( $P['spec'] ) ? $P['spec'] : array();
		$res  = sagnis_multilingual_provision_language( $spec, 1 );
		sagnis_multilingual_reset_registry_cache();
		$GLOBALS['S338_OUT']['result'] = $res;
		if ( is_array( $res ) && ! empty( $res['blog_id'] ) ) {
			$bid = (int) $res['blog_id'];
			$GLOBALS['S338_OUT']['blog_info'] = array(
				'blog_id'             => $bid,
				'get_blog_prefix'     => $wpdb->get_blog_prefix( $bid ),
				'WPLANG'              => get_blog_option( $bid, 'WPLANG' ),
				'home'                => get_blog_option( $bid, 'home' ),
				'siteurl'             => get_blog_option( $bid, 'siteurl' ),
				'permalink_structure' => get_blog_option( $bid, 'permalink_structure' ),
				'template'            => get_blog_option( $bid, 'template' ),
				'stylesheet'          => get_blog_option( $bid, 'stylesheet' ),
				'wp_blogs_row'        => $wpdb->get_row( $wpdb->prepare( "SELECT blog_id, domain, path, public FROM {$wpdb->blogs} WHERE blog_id = %d", $bid ) ),
			);
		}
	} elseif ( 'seed_content' === $action ) {
		$de_id  = (int) ( $P['de_blog_id'] ?? 0 );
		$fr_id  = (int) ( $P['fr_blog_id'] ?? 0 );
		$out    = array();
		$out['en_main'] = s338_insert_exact_post(
			1,
			array(
				'post_title'   => 'S338 English — "zitate" \\ test — ąžuolė',
				'post_content' => '<p>English body content with "quotes" and \\ backslash and UTF-8 ąžuolė.</p>',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);
		$out['de_main'] = s338_insert_exact_post(
			$de_id,
			array(
				'post_title'   => 'S338 Deutsche Fassung — Ümläute \\ "zitat" ąžuolė',
				'post_content' => '<p>Deutscher Inhalt mit "Anführungszeichen" und \\ Backslash — Ümläute öäü.</p>',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);
		$en_id = (int) $out['en_main']['post_id'];
		$de_post_id = (int) $out['de_main']['post_id'];
		$lk_main = sagnis_multilingual_link_into_cluster( 1, $en_id, $de_id, $de_post_id );
		$out['link_main'] = $lk_main;
		$u_main = is_array( $lk_main ) && isset( $lk_main['group_uuid'] ) ? (string) $lk_main['group_uuid'] : '';
		$out['U'] = $u_main;

		// Published blog 1 post linked ONLY to a DRAFT French post (SECRET-DRAFT-TITLE-UNTRANSLATED).
		$out['en_draft_sibling'] = s338_insert_exact_post(
			1,
			array(
				'post_title'   => 'S338 Published English with only draft counterpart',
				'post_content' => '<p>Published English body that has only a draft sibling.</p>',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);
		$out['fr_draft'] = s338_insert_exact_post(
			$fr_id,
			array(
				'post_title'   => 'SECRET-DRAFT-TITLE-UNTRANSLATED',
				'post_content' => '<p>SECRET-DRAFT-BODY-DO-NOT-EXPOSE</p>',
				'post_status'  => 'draft',
				'post_type'    => 'post',
				'post_name'    => 'secret-draft-untranslated',
			)
		);
		$lk_draft = sagnis_multilingual_link_into_cluster( 1, (int) $out['en_draft_sibling']['post_id'], $fr_id, (int) $out['fr_draft']['post_id'] );
		$out['link_draft_cluster'] = $lk_draft;
		$out['U_D'] = is_array( $lk_draft ) && isset( $lk_draft['group_uuid'] ) ? (string) $lk_draft['group_uuid'] : '';

		$out['en_unlinked'] = s338_insert_exact_post(
			1,
			array(
				'post_title'   => 'S338 Unlinked English Plain',
				'post_content' => '<p>Unlinked English content.</p>',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);
		$out['page_about_en'] = s338_insert_exact_post(
			1,
			array(
				'post_title'   => 'S338 About EN',
				'post_content' => '<p>About page English.</p>',
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_name'    => 'about',
			)
		);
		$out['page_about_de'] = s338_insert_exact_post(
			$de_id,
			array(
				'post_title'   => 'S338 Über uns DE',
				'post_content' => '<p>Über uns Seite.</p>',
				'post_status'  => 'publish',
				'post_type'    => 'page',
				'post_name'    => 'about',
			)
		);

		// Published post on French subdomain blog so its REST collection is non-empty.
		$out['fr_published'] = s338_insert_exact_post(
			$fr_id,
			array(
				'post_title'   => 'S338 Article Français Publié',
				'post_content' => '<p>Contenu français sur sous-domaine.</p>',
				'post_status'  => 'publish',
				'post_type'    => 'post',
			)
		);

		$permalink_pairs = array();
		foreach ( array( array( 1, (int) $out['page_about_en']['post_id'] ), array( $de_id, (int) $out['page_about_de']['post_id'] ) ) as $pair ) {
			switch_to_blog( $pair[0] );
			try {
				$permalink_pairs[] = array( 'blog_id' => $pair[0], 'post_id' => $pair[1], 'permalink' => get_permalink( $pair[1] ) );
			} finally {
				restore_current_blog();
			}
		}
		$out['about_permalinks'] = $permalink_pairs;

		$lt = sagnis_multilingual_links_table();
		$out['link_table_count'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt}" );
		$out['cluster_U_count']  = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$lt} WHERE group_uuid = %s", $u_main ) );
		$out['cluster_U_D_count'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$lt} WHERE group_uuid = %s", $out['U_D'] ) );
		$out['get_translations_en_main'] = sagnis_multilingual_get_translations( 1, $en_id );
		$out['get_translations_en_draft_sibling_published_only'] = sagnis_multilingual_get_translations( 1, (int) $out['en_draft_sibling']['post_id'] );
		$out['get_translations_en_draft_sibling_all'] = sagnis_multilingual_get_translations( 1, (int) $out['en_draft_sibling']['post_id'], array( 'include_self' => false, 'published_only' => false, 'with_urls' => false ) );
		$out['invariant_all_source_blogs'] = s338_collect_target_snapshot( 1 )['invariant_errors'];
		$GLOBALS['S338_OUT']['seed'] = $out;
	} elseif ( 'activate_site_only_plugin' === $action ) {
		require_once ABSPATH . 'wp-admin/includes/plugin.php';
		$de_id = (int) ( $P['de_blog_id'] ?? 2 );
		$act = null;
		switch_to_blog( 1 );
		try {
			$act = activate_plugin( 's338-site-only/s338-site-only.php', '', false, true );
		} finally {
			restore_current_blog();
		}
		$GLOBALS['S338_OUT']['activate_result'] = $act;
		$GLOBALS['S338_OUT']['active_plugins_blog1'] = get_blog_option( 1, 'active_plugins', array() );
		$GLOBALS['S338_OUT']['active_plugins_blog_de'] = get_blog_option( $de_id, 'active_plugins', array() );
	} elseif ( 'plugin_tax_menu_checks' === $action ) {
		$de_id = (int) ( $P['de_blog_id'] ?? 2 );
		$report = array();
		$menu_names_b1_before = array();
		switch_to_blog( 1 );
		try {
			foreach ( (array) wp_get_nav_menus() as $m ) {
				$menu_names_b1_before[] = (string) $m->name;
			}
		} finally {
			restore_current_blog();
		}
		$report['blog1_menu_names_before'] = $menu_names_b1_before;

		// Blog 1 permalink for `about` page before German changes.
		$p_about_b1 = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->get_blog_prefix(1)}posts WHERE post_type = 'page' AND post_name = %s LIMIT 1", 'about' ) );
		switch_to_blog( 1 );
		try {
			$report['about_permalink_blog1'] = get_permalink( (int) $p_about_b1 );
			$report['book_exists_blog1']     = post_type_exists( 'book' );
			$report['genre_exists_blog1']    = taxonomy_exists( 'genre' );
		} finally {
			restore_current_blog();
		}

		switch_to_blog( $de_id );
		try {
			$report['blog_de_prefix_in_switch'] = $wpdb->prefix;
			$report['book_exists_de']           = post_type_exists( 'book' );
			$report['genre_exists_de']          = taxonomy_exists( 'genre' );
			$t1 = wp_insert_term( 'S338 Fiction DE', 'genre', array( 'slug' => 's338-fiction-de' ) );
			$report['term_insert'] = $t1;
			$book_id = wp_insert_post(
				array(
					'post_title'   => 'S338 Buch DE',
					'post_name'    => 'buch-de',
					'post_content' => '<p>Buchinhalt.</p>',
					'post_status'  => 'publish',
					'post_type'    => 'book',
					'post_author'  => 1,
				),
				true
			);
			$report['book_post_id'] = $book_id;
			$menu_id = wp_create_nav_menu( 'S338 German Menu' );
			$report['menu_id'] = is_wp_error( $menu_id ) ? 0 : (int) $menu_id;
			if ( ! is_wp_error( $menu_id ) ) {
				$mi = wp_update_nav_menu_item(
					$menu_id,
					0,
					array(
						'menu-item-title'  => 'DE Link',
						'menu-item-url'    => home_url( '/' ),
						'menu-item-status' => 'publish',
					)
				);
				$report['menu_item_result_is_error'] = is_wp_error( $mi );
			}
			$p_about_b2 = $wpdb->get_var( $wpdb->prepare( "SELECT ID FROM {$wpdb->posts} WHERE post_type = 'page' AND post_name = %s LIMIT 1", 'about' ) );
			$report['about_permalink_blog_de'] = get_permalink( (int) $p_about_b2 );
			$report['book_permalink_de'] = is_wp_error( $book_id ) ? '' : get_permalink( (int) $book_id );
			$report['blog_de_menus'] = array_map( static function ( $m ) { return (string) $m->name; }, (array) wp_get_nav_menus() );
			$report['menu_count_de'] = count( (array) wp_get_nav_menus() );
			$report['theme_mods_template'] = get_option( 'stylesheet' );
		} finally {
			restore_current_blog();
		}

		// Switch back to blog 1: menu and term absent on blog 1 via core APIs too.
		switch_to_blog( 1 );
		try {
			$report['blog1_menu_names_after'] = array_map( static function ( $m ) { return (string) $m->name; }, (array) wp_get_nav_menus() );
			$term_on_b1 = get_term_by( 'slug', 's338-fiction-de', 'genre' );
			$report['blog1_term_lookup_found'] = (bool) $term_on_b1;
			$q_books_b1 = new WP_Query( array( 'post_type' => 'book', 'title' => 'S338 Buch DE', 'post_status' => 'publish', 'fields' => 'ids', 'posts_per_page' => 10 ) );
			$report['blog1_book_query_ids'] = array_map( 'intval', $q_books_b1->posts );
		} finally {
			restore_current_blog();
		}

		$p1 = $wpdb->get_blog_prefix( 1 );
		$p2 = $wpdb->get_blog_prefix( $de_id );
		$report['p1'] = $p1;
		$report['p2'] = $p2;
		$report['sql_term_count_blog1'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p1}terms WHERE slug = 's338-fiction-de'" );
		$report['sql_term_count_de']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p2}terms WHERE slug = 's338-fiction-de'" );
		$report['sql_book_count_blog1'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p1}posts WHERE post_type = 'book' AND post_title = 'S338 Buch DE'" );
		$report['sql_book_count_de']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p2}posts WHERE post_type = 'book' AND post_title = 'S338 Buch DE'" );
		$report['sql_menu_count_blog1'] = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p1}terms WHERE name = 'S338 German Menu'" );
		$report['sql_menu_count_de']    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$p2}terms WHERE name = 'S338 German Menu'" );
		$report['ms_is_switched_end']   = function_exists( 'ms_is_switched' ) ? ms_is_switched() : null;
		$report['current_blog_end']     = get_current_blog_id();
		$GLOBALS['S338_OUT']['report']  = $report;
	} elseif ( 'seed_post_on_blog' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 1 );
		$GLOBALS['S338_OUT']['post'] = s338_insert_exact_post(
			$bid,
			array(
				'post_title'   => (string) ( $P['title'] ?? 'Post' ),
				'post_content' => (string) ( $P['content'] ?? '<p>Content</p>' ),
				'post_status'  => (string) ( $P['post_status'] ?? 'publish' ),
				'post_type'    => (string) ( $P['post_type'] ?? 'post' ),
				'post_name'    => isset( $P['post_name'] ) && '' !== (string) $P['post_name'] ? (string) $P['post_name'] : null,
			)
		);
	} elseif ( 'collect_blog_snapshot' === $action ) {
		$bid = (int) ( $P['blog_id'] ?? 1 );
		$GLOBALS['S338_OUT']['snapshot'] = s338_collect_target_snapshot( $bid );
	} elseif ( 'session_nonce' === $action ) {
		$GLOBALS['S338_OUT']['user_id'] = (int) get_current_user_id();
		$GLOBALS['S338_OUT']['nonce']   = wp_create_nonce( 'wp_rest' );
	} elseif ( 'validate_fields_and_rest_do_request' === $action ) {
		// Same-process rest_do_request checks across switch_to_blog.
		$en_pid  = (int) ( $P['en_post_id'] ?? 0 );
		$de_pid  = (int) ( $P['de_post_id'] ?? 0 );
		$de_bid  = (int) ( $P['de_blog_id'] ?? 2 );
		$before_links = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . sagnis_multilingual_links_table() );

		$server = rest_get_server();
		unset( $server );
		if ( empty( $GLOBALS['wp_rest_additional_fields']['post'] ) ) {
			do_action( 'rest_api_init' );
		}
		$lang_schema = $GLOBALS['wp_rest_additional_fields']['post']['sagnis_language']['schema'] ?? null;
		$tr_schema   = $GLOBALS['wp_rest_additional_fields']['post']['sagnis_translations']['schema'] ?? null;

		$checks = array();
		// Anonymous GET for English post.
		wp_set_current_user( 0 );
		$req1  = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $en_pid );
		$resp1 = rest_do_request( $req1 );
		$r1    = rest_get_server()->response_to_data( $resp1, false );
		$checks['blog1_get_status_data_ok'] = isset( $r1['id'] ) && (int) $r1['id'] === $en_pid;
		$checks['blog1_sagnis_language'] = $r1['sagnis_language'] ?? null;
		$checks['blog1_sagnis_translations'] = $r1['sagnis_translations'] ?? null;

		// Switch to German blog and request a post on that blog in SAME process.
		switch_to_blog( $de_bid );
		try {
			wp_set_current_user( 0 );
			$req_de = new WP_REST_Request( 'GET', '/wp/v2/posts/' . $de_pid );
			$resp_de_obj = rest_do_request( $req_de );
			$r_de = rest_get_server()->response_to_data( $resp_de_obj, false );
			$checks['blog_de_get_status'] = $resp_de_obj->get_status();
			$checks['blog_de_id'] = isset( $r_de['id'] ) ? (int) $r_de['id'] : 0;
			$checks['blog_de_sagnis_language'] = $r_de['sagnis_language'] ?? null;
			$checks['blog_de_sagnis_translations'] = $r_de['sagnis_translations'] ?? null;
			$checks['blog_de_self_href'] = isset( $r_de['_links']['self'][0]['href'] ) ? (string) $r_de['_links']['self'][0]['href'] : '';
			if ( is_array( $lang_schema ) && isset( $r_de['sagnis_language'] ) ) {
				$checks['blog_de_lang_schema_valid'] = rest_validate_value_from_schema( $r_de['sagnis_language'], $lang_schema, 'sagnis_language' );
			}
			if ( is_array( $tr_schema ) && isset( $r_de['sagnis_translations'] ) ) {
				$val = $r_de['sagnis_translations'];
				$checks['blog_de_tr_schema_valid'] = rest_validate_value_from_schema( $val, $tr_schema, 'sagnis_translations' );
				$checks['blog_de_tr_is_object_or_assoc'] = is_array( $val ) || $val instanceof stdClass;
			}
			// Authenticated POST on German blog with spoofed read-only fields via rest_do_request.
			wp_set_current_user( 1 );
			$req_post = new WP_REST_Request( 'POST', '/wp/v2/posts' );
			$req_post->set_header( 'Content-Type', 'application/json' );
			$req_post->set_body( wp_json_encode( array(
				'title'               => 'S338 Internal REST Created DE',
				'status'              => 'publish',
				'sagnis_translations' => array( 'evil' => array( 'blog_id' => 999, 'post_id' => 999, 'url' => 'https://evil.example/', 'status' => 'publish' ) ),
				'sagnis_language'     => array( 'locale' => 'xx_XX', 'site_group' => 'evil' ),
			) ) );
			$created = rest_do_request( $req_post );
			$cd = $created->get_data();
			$checks['internal_post_status'] = $created->get_status();
			$checks['internal_post_id'] = isset( $cd['id'] ) ? (int) $cd['id'] : 0;
			$checks['internal_post_translations'] = $cd['sagnis_translations'] ?? null;
			$checks['internal_post_language'] = $cd['sagnis_language'] ?? null;
			$checks['internal_post_has_link_row'] = $checks['internal_post_id'] > 0 ? ( null !== sagnis_multilingual_get_post_link_row( $de_bid, $checks['internal_post_id'] ) ) : true;
		} finally {
			restore_current_blog();
		}

		// Back on blog 1: verify cache was invalidated cleanly and fresh blog 1 data returned.
		wp_set_current_user( 0 );
		$resp1_again = rest_do_request( new WP_REST_Request( 'GET', '/wp/v2/posts/' . $en_pid ) );
		$r1_again = rest_get_server()->response_to_data( $resp1_again, false );
		$checks['blog1_after_switch_sagnis_language'] = $r1_again['sagnis_language'] ?? null;
		$after_links = (int) $wpdb->get_var( 'SELECT COUNT(*) FROM ' . sagnis_multilingual_links_table() );
		$checks['link_count_before'] = $before_links;
		$checks['link_count_after']  = $after_links;
		$checks['current_blog_end']  = get_current_blog_id();
		$GLOBALS['S338_OUT']['checks'] = $checks;
	} elseif ( 'export_wxr' === $action ) {
		$bid      = (int) ( $P['blog_id'] ?? 1 );
		$path     = (string) ( $P['path'] ?? '' );
		$out_dir  = (string) ( $P['out_dir'] ?? '' );
		if ( '' === $path || '' === $out_dir || 0 !== strpos( $path, rtrim( $out_dir, '/' ) . '/' ) ) {
			$GLOBALS['S338_OUT']['error'] = 'Invalid export path outside designated out_dir';
		} else {
			if ( ! is_dir( $out_dir ) ) {
				mkdir( $out_dir, 0775, true );
			}
			$xml = '';
			require_once ABSPATH . 'wp-admin/includes/export.php';
			switch_to_blog( $bid );
			try {
				$before_level = ob_get_level();
				ob_start();
				try {
					export_wp( array( 'content' => 'all' ) );
					$xml = (string) ob_get_clean();
				} catch ( Throwable $ex ) {
					while ( ob_get_level() > $before_level ) {
						ob_end_clean();
					}
					throw $ex;
				}
			} finally {
				restore_current_blog();
			}
			$written = file_put_contents( $path, $xml, LOCK_EX );
			$GLOBALS['S338_OUT']['export'] = array(
				'blog_id'          => $bid,
				'path'             => $path,
				'bytes'            => strlen( $xml ),
				'written'          => $written,
				'has_wxr_version'  => false !== strpos( $xml, '<wp:wxr_version>' ),
				'has_postmeta_tag' => false !== strpos( $xml, '<wp:postmeta>' ),
				'has_meta_key'     => false !== strpos( $xml, '<wp:meta_key><![CDATA[_sagnis_translation_group]]></wp:meta_key>' ),
				'meta_key_count'   => substr_count( $xml, '<![CDATA[_sagnis_translation_group]]>' ),
			);
		}
	} elseif ( 'run_wxr_import' === $action ) {
		$blog_id      = (int) ( $P['blog_id'] ?? 0 );
		$importer_file = (string) ( $P['importer_path'] ?? '' );
		$wxr_file     = (string) ( $P['wxr_path'] ?? '' );
		$admin_id     = (int) ( $P['admin_user_id'] ?? 1 );
		if ( $blog_id < 1 || ! is_file( $importer_file ) || ! is_file( $wxr_file ) ) {
			$GLOBALS['S338_OUT']['error'] = 'Missing blog_id or nonexistent importer/WXR file: ' . $importer_file . ' / ' . $wxr_file;
		} else {
			wp_set_current_user( $admin_id );
			// WordPress admin bootstrap loads these files before WP_Import runs (post_exists(), etc.).
			require_once ABSPATH . 'wp-admin/includes/post.php';
			require_once ABSPATH . 'wp-admin/includes/comment.php';
			$pre_class = class_exists( 'WP_Import', false );
			if ( ! defined( 'WP_LOAD_IMPORTERS' ) ) {
				define( 'WP_LOAD_IMPORTERS', true );
			}
			require_once $importer_file;
			$post_class = class_exists( 'WP_Import', false );
			if ( ! $post_class ) {
				$GLOBALS['S338_OUT']['error'] = 'WP_Import class not defined after requiring wordpress-importer.php';
			} else {
				$target_prefix = $wpdb->get_blog_prefix( $blog_id );
				$before_ids    = array_map( 'intval', (array) $wpdb->get_col( "SELECT ID FROM {$target_prefix}posts" ) );
				$before_post_count = count( $before_ids );
				$lt = sagnis_multilingual_links_table();
				$links_before_target = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM {$lt} WHERE blog_id = %d", $blog_id ) );
				$links_before_all    = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt}" );

				$warn_before = count( $GLOBALS['S338_OUT']['php_warnings'] );
				$_POST = array();
				$importer = new WP_Import();
				$importer->fetch_attachments = false;
				$import_html = '';

				$GLOBALS['S338_IN_IMPORT'] = true;
				switch_to_blog( $blog_id );
				try {
					ob_start();
					try {
						$importer->import( $wxr_file, array( 'rewrite_urls' => false ) );
					} catch ( Throwable $ie ) {
						$import_html = (string) ob_get_clean();
						$GLOBALS['S338_OUT']['import_exception'] = get_class( $ie ) . ': ' . $ie->getMessage();
						throw $ie;
					}
					$import_html = (string) ob_get_clean();
					$GLOBALS['S338_OUT']['import_completed_call'] = true;
				} finally {
					restore_current_blog();
					$GLOBALS['S338_IN_IMPORT'] = false;
				}
				$warnings_during = array_slice( $GLOBALS['S338_OUT']['php_warnings'], $warn_before );

				$snap = s338_collect_target_snapshot( $blog_id );
				$after_ids = array();
				$new_ids   = array();
				foreach ( $snap['posts'] as $sp ) {
					$after_ids[] = (int) $sp['ID'];
					if ( ! in_array( (int) $sp['ID'], $before_ids, true ) ) {
						$new_ids[] = (int) $sp['ID'];
					}
				}
				$snap['new_post_ids']        = $new_ids;
				$snap['before_post_count']   = $before_post_count;
				$snap['after_post_count']    = count( $after_ids );
				$snap['links_before_target'] = $links_before_target;
				$snap['links_after_target']  = count( $snap['links_for_blog'] );
				$snap['links_before_all']    = $links_before_all;
				$snap['links_after_all']     = $snap['all_link_count'];
				$snap['import_html_tail']    = substr( $import_html, -500 );
				$snap['import_html_length']  = strlen( $import_html );
				$snap['warnings_during_import'] = $warnings_during;
				$snap['pre_class_existed']   = $pre_class;
				$snap['post_class_existed']  = $post_class;
				$snap['ms_is_switched_after_restore'] = function_exists( 'ms_is_switched' ) ? ms_is_switched() : null;
				$GLOBALS['S338_OUT']['import_snapshot'] = $snap;
			}
		}
	} elseif ( 'render_import_notice_once' === $action ) {
		$admin_id = (int) ( $P['admin_user_id'] ?? 1 );
		$bid      = (int) ( $P['blog_id'] ?? 1 );
		wp_set_current_user( $admin_id );
		switch_to_blog( $bid );
		try {
			$GLOBALS['pagenow'] = 'import.php';
			ob_start();
			sagnis_multilingual_render_wxr_import_summary_notice();
			$first = (string) ob_get_clean();
			ob_start();
			sagnis_multilingual_render_wxr_import_summary_notice();
			$second = (string) ob_get_clean();
			$uid = get_current_user_id();
			$GLOBALS['S338_OUT']['notice_first']  = $first;
			$GLOBALS['S338_OUT']['notice_second'] = $second;
			$GLOBALS['S338_OUT']['transient_after'] = get_transient( 'sagnis_multilingual_wxr_summary_' . $uid );
		} finally {
			restore_current_blog();
		}
	} elseif ( 'cross_group_guard' === $action ) {
		$ba = (int) ( $P['blog_a'] ?? 1 );
		$pa = (int) ( $P['post_a'] ?? 1 );
		$bb = (int) ( $P['blog_b'] ?? 2 );
		$pb = (int) ( $P['post_b'] ?? 2 );
		$lt = sagnis_multilingual_links_table();
		$before = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt}" );
		$res = sagnis_multilingual_link_into_cluster( $ba, $pa, $bb, $pb );
		$after = (int) $wpdb->get_var( "SELECT COUNT(*) FROM {$lt}" );
		$GLOBALS['S338_OUT']['guard'] = array(
			'result'        => $res,
			'links_before'  => $before,
			'links_after'   => $after,
			'row_a_still'   => sagnis_multilingual_get_post_link_row( $ba, $pa ),
			'row_b_still'   => sagnis_multilingual_get_post_link_row( $bb, $pb ),
		);
	} else {
		$GLOBALS['S338_OUT']['error'] = 'Unknown probe action: ' . $action;
	}

	$GLOBALS['S338_OUT']['completed'] = true;
} catch ( Throwable $e ) {
	$GLOBALS['S338_OUT']['fatal_caught'] = get_class( $e ) . ': ' . $e->getMessage();
	$GLOBALS['S338_OUT']['fatal_trace']  = substr( $e->getTraceAsString(), 0, 2000 );
}

s338_native_flush();
exit( 0 );
