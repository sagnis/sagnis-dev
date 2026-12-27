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
	$suppress = $wpdb->suppress_errors();
	$value = $wpdb->get_var(
		$wpdb->prepare(
			"SELECT meta_value FROM {$table} WHERE blog_id = %d AND meta_key = %s ORDER BY meta_id DESC LIMIT 1",
			$site_id,
			'sagnis_domain_mapping'
		)
	);
	$wpdb->suppress_errors( $suppress );
	if ( ! is_string( $value ) || '' === $value ) {
		return false;
	}
	$mapping = maybe_unserialize( $value );
	return is_array( $mapping ) ? $mapping : false;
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

	$rows      = $wpdb->get_results( "SELECT * FROM {$wpdb->blogs} ORDER BY blog_id ASC" );
	$candidates = array();
	$has_maps   = false;
	foreach ( (array) $rows as $row ) {
		$mapping = sagnis_resolver_mapping( (int) $row->blog_id );
		if ( ! is_array( $mapping ) ) {
			continue;
		}
		$has_maps = true;
		if ( 'active' !== ( $mapping['status'] ?? '' ) || empty( $mapping['verified'] ) ) {
			continue;
		}
		$claims = array( $mapping['domain'] . '|' . $mapping['path'] );
		foreach ( (array) ( $mapping['aliases'] ?? array() ) as $alias ) {
			$claims[] = $alias . '|' . $mapping['path'];
		}
		foreach ( $claims as $claim ) {
			list( $claim_host, $claim_path ) = explode( '|', $claim, 2 );
			if ( $host === strtolower( $claim_host ) && str_starts_with( $path, $claim_path ) ) {
				$candidates[] = array( 'row' => $row, 'mapping' => $mapping, 'length' => strlen( $claim_path ) );
			}
		}
	}
	if ( ! $has_maps ) {
		return null;
	}
	if ( empty( $candidates ) ) {
		return false;
	}
	usort( $candidates, static fn( $a, $b ) => $b['length'] <=> $a['length'] );
	if ( isset( $candidates[1] ) && $candidates[0]['length'] === $candidates[1]['length'] && (int) $candidates[0]['row']->blog_id !== (int) $candidates[1]['row']->blog_id ) {
		return false;
	}

	$selected = $candidates[0];
	$network  = WP_Network::get_instance( (int) $selected['row']->site_id );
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
