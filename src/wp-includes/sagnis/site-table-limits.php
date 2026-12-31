<?php
/**
 * Sagnis site-table width and identifier-limit policy (#252).
 *
 * Policy:
 * - SAGNIS_SITE_TABLE_WIDTH (persisted in sitemeta `sagnis_site_table_width`) is a
 *   minimum leading-zero width, never a maximum. Site IDs with more digits use
 *   their full decimal representation (str_pad never truncates).
 * - Exceeding the minimum width never blocks site creation. Only generated table
 *   identifiers exceeding the database identifier limit (64 bytes/chars by
 *   default for MySQL/MariaDB) block creation, validated before any site row or
 *   site-table writes via pre_wp_insert_site.
 * - Third-party plugins and drop-ins resolve prefixes through the public
 *   $wpdb->get_blog_prefix() / wpdb_blog_prefix contract and receive policy data
 *   through preflight filters (additional plugin tables and preflight result).
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Returns configured minimum leading-zero site ID width (0 for legacy layout).
 *
 * @return int
 */
function sagnis_site_table_get_configured_min_width() {
	if ( defined( 'SAGNIS_SITE_TABLE_WIDTH' ) ) {
		return (int) SAGNIS_SITE_TABLE_WIDTH;
	}
	if ( function_exists( 'sagnis_get_site_table_width' ) ) {
		return (int) sagnis_get_site_table_width();
	}
	return 0;
}

/**
 * Returns maximum table identifier length allowed by database policy (default 64).
 *
 * @return int
 */
function sagnis_site_table_get_identifier_max_length() {
	$length = 64;
	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'sagnis.site_table_identifier_max_length', 64 );
		if ( is_int( $filtered ) && $filtered >= 16 ) {
			$length = $filtered;
		}
	}
	return $length;
}

/**
 * Computes all generated site-table names for a given site ID using public prefix resolution.
 *
 * @param int   $site_id Site ID (candidate or existing).
 * @param array $additional_tables Optional plugin-supplied additional table names.
 * @return array List of expected table names (unique strings).
 */
function sagnis_site_table_get_expected_names( $site_id, array $additional_tables = array() ) {
	global $wpdb;

	$site_id = (int) $site_id;
	$prefix  = is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ? (string) $wpdb->get_blog_prefix( $site_id ) : '';
	$suffixes = is_object( $wpdb ) && method_exists( $wpdb, 'tables' ) ? (array) $wpdb->tables( 'blog', false ) : array();

	$tables = array();
	foreach ( $suffixes as $suffix ) {
		$tables[] = $prefix . (string) $suffix;
	}

	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'sagnis.site_table_preflight_additional_tables', array_values( $additional_tables ), $site_id, $prefix );
		if ( is_array( $filtered ) ) {
			$additional_tables = $filtered;
		}
	}
	foreach ( $additional_tables as $extra ) {
		if ( is_string( $extra ) && '' !== $extra ) {
			$tables[] = $extra;
		}
	}

	return array_values( array_unique( $tables ) );
}

/**
 * Validates generated site-table identifiers for a given site ID without performing any writes.
 *
 * Exceeding minimum leading-zero width is reported as metadata only (not an error).
 * Only invalid site IDs or identifiers exceeding maximum length invalidate the result.
 *
 * @param int   $site_id Site ID to validate.
 * @param array $additional_tables Optional extra plugin table names to validate.
 * @return array Result array (also filtered by sagnis.site_table_identifier_preflight_result).
 */
function sagnis_site_table_validate_identifiers_for_id( $site_id, array $additional_tables = array() ) {
	global $wpdb;

	$site_id    = (int) $site_id;
	$prefix     = is_object( $wpdb ) && method_exists( $wpdb, 'get_blog_prefix' ) ? (string) $wpdb->get_blog_prefix( $site_id ) : '';
	$min_width  = sagnis_site_table_get_configured_min_width();
	$max_length = sagnis_site_table_get_identifier_max_length();
	$id_digits  = strlen( (string) max( 0, $site_id ) );

	$tables   = sagnis_site_table_get_expected_names( $site_id, $additional_tables );
	$lengths  = array();
	$errors   = array();
	$longest  = '';
	$max_seen = 0;
	foreach ( $tables as $table ) {
		$len = strlen( $table );
		$lengths[ $table ] = $len;
		if ( $len > $max_seen ) {
			$max_seen = $len;
			$longest  = $table;
		}
		if ( $len > $max_length ) {
			$errors[] = sprintf(
				/* translators: 1: table name, 2: identifier byte length, 3: maximum length. */
				__( 'Table identifier "%1$s" is %2$d characters long, exceeding the %3$d-character database identifier limit.', 'sagnis-admin' ),
				$table,
				$len,
				$max_length
			);
		}
	}

	if ( $site_id < 1 ) {
		$errors[] = __( 'Site ID must be a positive integer.', 'sagnis-admin' );
	}

	$result = array(
		'site_id'             => $site_id,
		'prefix'              => $prefix,
		'min_width'           => $min_width,
		'id_digits'           => $id_digits,
		'exceeds_min_width'   => ( $min_width > 0 && $id_digits > $min_width ),
		'max_length'          => $max_length,
		'longest_table'       => $longest,
		'longest_length'      => $max_seen,
		'tables'              => $lengths,
		'errors'              => $errors,
		'valid'               => empty( $errors ),
	);

	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'sagnis.site_table_identifier_preflight_result', $result, $site_id, $prefix );
		if ( is_array( $filtered ) ) {
			$result = $filtered;
			$result['errors'] = isset( $result['errors'] ) && is_array( $result['errors'] ) ? $result['errors'] : array();
			$result['valid']  = empty( $result['errors'] );
		}
	}

	return $result;
}

/**
 * Resolves the next candidate site ID that wp_insert_site() auto-increment would assign.
 *
 * Filterable for deterministic unit tests and dry-run tooling. Read-only (no writes).
 *
 * @return int Positive next site ID.
 */
function sagnis_site_table_get_next_site_id_for_preflight() {
	global $wpdb;

	$filtered = function_exists( 'apply_filters' ) ? apply_filters( 'sagnis.site_table_preflight_next_site_id', null ) : null;
	if ( is_numeric( $filtered ) && (int) $filtered >= 1 ) {
		return (int) $filtered;
	}

	if ( ! is_object( $wpdb ) ) {
		return 1;
	}

	$suppress = method_exists( $wpdb, 'suppress_errors' ) ? $wpdb->suppress_errors( true ) : false;
	$next_id  = 0;
	if ( method_exists( $wpdb, 'get_var' ) ) {
			// MySQL 8 caches information_schema.TABLES stats (information_schema_stats_expiry);
		// disable stats cache for this session before reading AUTO_INCREMENT.
		if ( method_exists( $wpdb, 'query' ) ) {
			$wpdb->query( 'SET SESSION information_schema_stats_expiry = 0' );
		}
		$auto_inc = null;
		if ( method_exists( $wpdb, 'prepare' ) ) {
			$auto_inc = $wpdb->get_var( $wpdb->prepare( 'SELECT AUTO_INCREMENT FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = %s', $wpdb->blogs ) );
		}
		$max_existing = (int) $wpdb->get_var( "SELECT MAX(blog_id) FROM {$wpdb->blogs}" );
		$next_id      = max( is_numeric( $auto_inc ) ? (int) $auto_inc : 0, $max_existing + 1, 1 );
	}
	if ( method_exists( $wpdb, 'suppress_errors' ) ) {
		$wpdb->suppress_errors( $suppress );
	}

	return max( 1, $next_id );
}

/**
 * Builds actionable WP_Error message from a failed identifier preflight result.
 *
 * @param array $result Preflight result array.
 * @return string Human-readable actionable error message.
 */
function sagnis_site_table_format_preflight_error_message( $result ) {
	$offending = array();
	if ( isset( $result['tables'] ) && is_array( $result['tables'] ) ) {
		foreach ( $result['tables'] as $name => $len ) {
			if ( $len > (int) $result['max_length'] ) {
				$offending[] = sprintf( '%s (%d chars)', $name, $len );
			}
		}
	}
	$details = implode( ', ', array_slice( $offending, 0, 5 ) );
	return sprintf(
		/* translators: 1: site ID, 2: maximum identifier length, 3: offending table names with lengths, 4: minimum configured width. */
		__( 'Site creation was stopped before any database writes: site ID %1$s would create table identifiers longer than the %2$d-character database limit (%3$s). Sagnis uses your configured site-table width (%4$d) as a minimum, not a maximum, so site IDs beyond that width use their full decimal digits and are never truncated. Reduce the table prefix or plan a supported site-table width migration before creating more sites.', 'sagnis-admin' ),
		(int) $result['site_id'],
		(int) $result['max_length'],
		'' !== $details ? $details : implode( '; ', $result['errors'] ),
		(int) $result['min_width']
	);
}

/**
 * Pre-insert preflight filter for wp_insert_site() (via pre_wp_insert_site Core hook).
 *
 * Runs before $wpdb->insert() into wp_blogs, so a predictable identifier-limit
 * failure leaves zero site rows and zero site tables behind.
 *
 * @param mixed $pre       Pre-insert short-circuit value (null or WP_Error).
 * @param array $site_data Prepared site data.
 * @return mixed null to proceed, or WP_Error to abort before any writes.
 */
function sagnis_site_table_preflight_identifiers_on_insert( $pre, $site_data ) {
	if ( is_wp_error( $pre ) ) {
		return $pre;
	}

	$site_id = sagnis_site_table_get_next_site_id_for_preflight();
	$result  = sagnis_site_table_validate_identifiers_for_id( $site_id );
	$GLOBALS['sagnis_last_site_table_preflight'] = $result;

	if ( ! $result['valid'] ) {
		return new WP_Error(
			'sagnis_site_table_identifier_too_long',
			sagnis_site_table_format_preflight_error_message( $result ),
			array(
				'site_id'      => $site_id,
				'min_width'    => $result['min_width'],
				'max_length'   => $result['max_length'],
				'tables'       => $result['tables'],
				'preflight'    => 'no_writes',
			)
		);
	}

	return $pre;
}

/**
 * Computes character-digit headroom between current max site ID and 64-char identifier limit.
 *
 * @param int $max_length Identifier max length.
 * @param string $base_prefix Base table prefix (e.g. wp_).
 * @param array $suffixes Blog table suffixes.
 * @param int $current_max_site_id Current highest site ID in use.
 * @return array{max_digits:int,used_digits:int,remaining_ratio:float,exceeded:bool}
 */
function sagnis_site_table_compute_headroom( $max_length, $base_prefix, array $suffixes, $current_max_site_id ) {
	$suffix_lengths = array_map( 'strlen', array_map( 'strval', $suffixes ) );
	$max_suffix_len = ! empty( $suffix_lengths ) ? max( $suffix_lengths ) : 0;
	$fixed_chars    = strlen( (string) $base_prefix ) + 1 + $max_suffix_len;
	$max_digits     = max( 1, (int) $max_length - $fixed_chars );
	$current_max    = max( 1, (int) $current_max_site_id );
	$used_digits    = strlen( (string) $current_max );
	$remaining      = max( 0, $max_digits - $used_digits );
	$ratio          = $remaining / $max_digits;

	return array(
		'max_digits'     => $max_digits,
		'used_digits'    => $used_digits,
		'remaining_ratio'=> $ratio,
		'exceeded'       => ( $used_digits > $max_digits ),
	);
}

/**
 * Returns filterable headroom warning threshold ratio (default 0.05 = 5% remaining).
 *
 * @return float
 */
function sagnis_site_table_get_headroom_warning_ratio() {
	$ratio = 0.05;
	if ( function_exists( 'apply_filters' ) ) {
		$filtered = apply_filters( 'sagnis.site_table_headroom_warning_ratio', 0.05 );
		if ( is_numeric( $filtered ) && (float) $filtered > 0 && (float) $filtered < 1 ) {
			$ratio = (float) $filtered;
		}
	}
	return $ratio;
}

/**
 * Registers Sagnis identifier headroom test into Site Health tests array.
 *
 * @param array $tests Site Health tests array.
 * @return array
 */
function sagnis_site_table_register_headroom_health_test( $tests ) {
	if ( ! is_array( $tests ) ) {
		$tests = array();
	}
	$tests['direct']['sagnis_site_table_headroom'] = array(
		'label' => __( 'Sagnis site-table identifier headroom', 'sagnis-admin' ),
		'test'  => 'sagnis_site_health_site_table_headroom_test',
	);
	return $tests;
}

/**
 * Site Health check: warns when 5% (filterable) or less of identifier digit headroom remains.
 *
 * @return array Site Health test result.
 */
function sagnis_site_health_site_table_headroom_test() {
	global $wpdb;

	$max_length   = sagnis_site_table_get_identifier_max_length();
	$base_prefix  = is_object( $wpdb ) && isset( $wpdb->base_prefix ) ? (string) $wpdb->base_prefix : 'wp_';
	$suffixes     = is_object( $wpdb ) && method_exists( $wpdb, 'tables' ) ? (array) $wpdb->tables( 'blog', false ) : array( 'posts' );
	$next_id      = sagnis_site_table_get_next_site_id_for_preflight();
	$current_max  = max( 1, $next_id - 1 );
	$headroom     = sagnis_site_table_compute_headroom( $max_length, $base_prefix, $suffixes, $current_max );
	$threshold    = sagnis_site_table_get_headroom_warning_ratio();
	$min_width    = sagnis_site_table_get_configured_min_width();
	$pct          = round( $headroom['remaining_ratio'] * 100, 2 );

	$warning_threshold_pct = round( $threshold * 100, 2 );

	if ( $headroom['exceeded'] ) {
		$status = 'critical';
		$color  = 'red';
		$label  = __( 'Site-table identifiers exceed the database length limit', 'sagnis-admin' );
	} elseif ( $headroom['remaining_ratio'] <= $threshold ) {
		$status = 'recommended';
		$color  = 'orange';
		$label  = __( 'Site-table identifier headroom is running low', 'sagnis-admin' );
	} else {
		$status = 'good';
		$color  = 'green';
		$label  = __( 'Site-table identifier headroom is sufficient', 'sagnis-admin' );
	}

	$description = sprintf(
		/* translators: 1: base prefix, 2: minimum leading-zero width, 3: current max site ID, 4: max site ID decimal digits that fit, 5: remaining percentage, 6: warning threshold percentage, 7: max identifier length. */
		__( 'Base table prefix <code>%1$s</code>, configured minimum site-ID width %2$d, current maximum site ID %3$d. Site IDs can grow to %4$d decimal digits before reaching the %7$d-character database identifier limit (%5$s%% identifier digit headroom remaining; warning threshold %6$s%%). Sagnis never truncates site IDs beyond the minimum width and blocks creation before any writes only when generated table names would exceed the identifier limit. Plan future layout/prefix changes with a supported width-migration plan.', 'sagnis-admin' ),
		esc_html( $base_prefix ),
		$min_width,
		$current_max,
		$headroom['max_digits'],
		$pct,
		$warning_threshold_pct,
		$max_length
	);

	return array(
		'label'       => $label,
		'status'      => $status,
		'badge'       => array(
			'label' => __( 'Sagnis table limits', 'sagnis-admin' ),
			'color' => $color,
		),
		'description' => '<p>' . $description . '</p>',
		'test'        => 'sagnis_site_table_identifier_headroom',
	);
}

/**
 * Renders an actionable warning on Network Admin Add Site before site creation when
 * the next site ID would exceed identifier length limits.
 */
function sagnis_site_table_preflight_admin_notice() {
	global $pagenow, $wpdb;

	if ( ! is_string( $pagenow ) || 'site-new.php' !== $pagenow ) {
		return;
	}
	if ( function_exists( 'current_user_can' ) && ! current_user_can( 'create_sites' ) ) {
		return;
	}
	if ( ! is_object( $wpdb ) || ! function_exists( 'is_multisite' ) || ! is_multisite() ) {
		return;
	}

	$site_id = sagnis_site_table_get_next_site_id_for_preflight();
	$result  = sagnis_site_table_validate_identifiers_for_id( $site_id );
	if ( $result['valid'] ) {
		return;
	}

	echo '<div class="notice notice-warning"><p><strong>' . esc_html__( 'Sagnis site creation warning:', 'sagnis-admin' ) . '</strong> ' . esc_html( sagnis_site_table_format_preflight_error_message( $result ) ) . '</p></div>';
}

if ( function_exists( 'add_filter' ) ) {
	add_filter( 'pre_wp_insert_site', 'sagnis_site_table_preflight_identifiers_on_insert', 10, 2 );
	add_filter( 'site_status_tests', 'sagnis_site_table_register_headroom_health_test' );
}
if ( function_exists( 'add_action' ) ) {
	add_action( 'network_admin_notices', 'sagnis_site_table_preflight_admin_notice' );
}
