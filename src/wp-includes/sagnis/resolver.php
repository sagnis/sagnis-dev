<?php
/**
 * Early PHP-only resolver for Sagnis mixed-address Multisite requests.
 *
 * This file is loaded by ms-settings.php before Core's domain/path lookup.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function sagnis_resolver_host() {
	$host = strtolower( trim( stripslashes( (string) ( $_SERVER['HTTP_HOST'] ?? '' ) ) ) );
	if ( '' === $host || preg_match( '/[\x00-\x20\/\\\\@]/', $host ) ) {
		return false;
	}
	if ( str_starts_with( $host, '[' ) ) {
		$close = strpos( $host, ']' );
		if ( false === $close ) {
			return false;
		}
		$host = substr( $host, 0, $close + 1 ) . ( preg_match( '/^:\d+$/', substr( $host, $close + 1 ) ) ? substr( $host, $close + 1 ) : '' );
	} elseif ( substr_count( $host, ':' ) > 1 ) {
		return false;
	}
	if ( str_ends_with( $host, ':80' ) || str_ends_with( $host, ':443' ) ) {
		$host = substr( $host, 0, strrpos( $host, ':' ) );
	}
	return rtrim( $host, '.' );
}

function sagnis_resolver_path() {
	$uri = (string) ( $_SERVER['REQUEST_URI'] ?? '/' );
	$path = (string) parse_url( $uri, PHP_URL_PATH );
	if ( '' === $path || false === $path || preg_match( '/%(?:2f|5c|2e|00)/i', $path ) ) {
		return false;
	}
	$path = rawurldecode( $path );
	if ( false !== strpos( $path, "\0" ) || preg_match( '#(?:^|/)\.\.?(?:/|$)#', $path ) ) {
		return false;
	}
	return trailingslashit( '/' . ltrim( preg_replace( '#/{2,}#', '/', $path ), '/' ) );
}

function sagnis_resolver_mapping( $site_id ) {
	global $wpdb;
	$table = $wpdb->base_prefix . 'blogmeta';
	$value = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT meta_value FROM {$table} WHERE blog_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1",
			$site_id,
			'sagnis_domain_mapping'
		)
	);
	if ( ! is_string( $value ) || '' === $value ) {
		return false;
	}
	$mapping = maybe_unserialize( $value );
	return is_array( $mapping ) ? $mapping : false;
}

/**
 * Loads all Sagnis domain mappings in a single query.
 *
 * @return array<int, array> Map of blog_id to latest mapping array.
 */
function sagnis_resolver_all_mappings() {
	global $wpdb;

	if ( ! is_object( $wpdb ) || empty( $wpdb->base_prefix ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) ) {
		return array();
	}
	$table = $wpdb->base_prefix . 'blogmeta';
	$rows  = $wpdb->get_results(
		$wpdb->prepare(
			"SELECT blog_id, meta_value FROM {$table} WHERE meta_key = %s ORDER BY blog_id ASC, meta_id DESC",
			'sagnis_domain_mapping'
		)
	);
	if ( ! is_array( $rows ) || empty( $rows ) ) {
		return array();
	}
	$mappings = array();
	foreach ( $rows as $row ) {
		$blog_id = (int) ( $row->blog_id ?? 0 );
		if ( $blog_id <= 0 || isset( $mappings[ $blog_id ] ) ) {
			continue;
		}
		$value = $row->meta_value ?? null;
		if ( ! is_string( $value ) || '' === $value ) {
			continue;
		}
		$mapping = maybe_unserialize( $value );
		if ( is_array( $mapping ) ) {
			$mappings[ $blog_id ] = $mapping;
		}
	}
	return $mappings;
}

/**
 * Resolves the request to a mapped site.
 *
 * @return WP_Site|false|null Site, fail-closed false, or null when no Sagnis
 *                           mappings exist and Core should handle the request.
 */
function sagnis_resolve_request_site() {
	global $wpdb;

	$host = sagnis_resolver_host();
	$path = sagnis_resolver_path();
	if ( false === $host || false === $path ) {
		return false;
	}

	$mappings = sagnis_resolver_all_mappings();
	// Share zero-mapping proof with URL filters in this request so urls.php skips get_site_meta() queries.
	$GLOBALS['sagnis_has_domain_mappings'] = empty( $mappings ) ? false : true;
	if ( empty( $mappings ) ) {
		return null;
	}

	$ids          = array_map( 'intval', array_keys( $mappings ) );
	$placeholders = implode( ', ', array_fill( 0, count( $ids ), '%d' ) );
	$prepare_args = array_merge( array( "SELECT * FROM {$wpdb->blogs} WHERE blog_id IN ({$placeholders}) ORDER BY blog_id ASC" ), $ids );
	$rows         = $wpdb->get_results( call_user_func_array( array( $wpdb, 'prepare' ), $prepare_args ) );

	$candidates = array();
	foreach ( (array) $rows as $row ) {
		$blog_id = (int) $row->blog_id;
		$mapping = $mappings[ $blog_id ] ?? sagnis_resolver_mapping( $blog_id );
		if ( ! is_array( $mapping ) ) {
			continue;
		}
		if ( 'active' !== ( $mapping['status'] ?? '' ) || empty( $mapping['verified'] ) ) {
			continue;
		}
		$claims = array( $mapping['domain'] . '|' . $mapping['path'] );
		foreach ( (array) ( $mapping['aliases'] ?? array() ) as $alias ) {
			$claims[] = $alias . '|' . $mapping['path'];
		}
		foreach ( $claims as $claim ) {
			list( $claim_host, $raw_claim_path ) = explode( '|', $claim, 2 );
			if ( '' === trim( (string) $claim_host ) ) {
				continue;
			}
			$claim_path = trailingslashit( '/' . ltrim( (string) $raw_claim_path, '/' ) );
			if ( $host === strtolower( $claim_host ) && str_starts_with( $path, $claim_path ) ) {
				$candidates[] = array( 'row' => $row, 'mapping' => $mapping, 'length' => strlen( $claim_path ) );
			}
		}
	}
	if ( empty( $candidates ) ) {
		return false;
	}
	usort( $candidates, static fn( $a, $b ) => $b['length'] <=> $a['length'] );
	if ( isset( $candidates[1] ) && $candidates[0]['length'] === $candidates[1]['length'] && (int) $candidates[0]['row']->blog_id !== (int) $candidates[1]['row']->blog_id ) {
		return false;
	}

	$selected = $candidates[0];
	$network  = WP_Network::get_by_path( $host, $selected['mapping']['path'], null );
	if ( ! $network ) {
		return null;
	}
	$GLOBALS['sagnis_current_domain_mapping'] = $selected['mapping'];
	if ( ! defined( 'COOKIEPATH' ) ) {
		define( 'COOKIEPATH', $selected['mapping']['path'] );
	}
	if ( ! defined( 'SITECOOKIEPATH' ) ) {
		define( 'SITECOOKIEPATH', $selected['mapping']['path'] );
	}
	if ( ! defined( 'ADMIN_COOKIE_PATH' ) ) {
		define( 'ADMIN_COOKIE_PATH', trailingslashit( $selected['mapping']['path'] ) . 'wp-admin' );
	}
	if ( ! defined( 'COOKIE_DOMAIN' ) ) {
		define( 'COOKIE_DOMAIN', '' );
	}
	$scheme = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) ) ? 'https' : 'http';
	if ( $host !== strtolower( (string) $selected['mapping']['domain'] ) || $scheme !== $selected['mapping']['scheme'] ) {
		header( 'Location: ' . $selected['mapping']['scheme'] . '://' . $selected['mapping']['domain'] . (string) ( $_SERVER['REQUEST_URI'] ?? '/' ), true, 301 );
		exit;
	}
	$selected['row']->domain = $selected['mapping']['domain'];
	$selected['row']->path   = $selected['mapping']['path'];
	return new WP_Site( $selected['row'] );
}
