<?php
/**
 * Canonical URL generation for Sagnis mixed-address sites.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function sagnis_site_domain_mapping_for_url( $blog_id = null ) {
	static $mapping_cache = array();

	$blog_id = $blog_id ? (int) $blog_id : ( function_exists( 'get_current_blog_id' ) ? get_current_blog_id() : 0 );
	if ( ! $blog_id || ! function_exists( 'get_site_meta' ) ) {
		return false;
	}
	// Resolver already queried network-wide mappings on this request and proved none exist.
	if ( isset( $GLOBALS['sagnis_has_domain_mappings'] ) && false === $GLOBALS['sagnis_has_domain_mappings'] ) {
		return false;
	}
	if ( array_key_exists( $blog_id, $mapping_cache ) ) {
		return $mapping_cache[ $blog_id ];
	}
	if ( count( $mapping_cache ) >= 512 ) {
		$mapping_cache = array(); // Bound cache size for long switch_to_blog() loops.
	}
	$mapping  = get_site_meta( $blog_id, 'sagnis_domain_mapping', true );
	$resolved = is_array( $mapping ) && 'active' === ( $mapping['status'] ?? '' ) && ! empty( $mapping['verified'] ) ? $mapping : false;
	$mapping_cache[ $blog_id ] = $resolved;
	return $resolved;
}

function sagnis_canonicalize_site_url( $url, $path, $scheme, $blog_id = null ) {
	$mapping = sagnis_site_domain_mapping_for_url( $blog_id );
	if ( ! $mapping || ! is_string( $url ) || '' === $url ) {
		return $url;
	}
	$parsed = wp_parse_url( $url );
	if ( ! is_array( $parsed ) || empty( $parsed['host'] ) ) {
		return $url;
	}
	$site     = get_site( $blog_id ?: get_current_blog_id() );
	$old_path = $site ? trailingslashit( (string) $site->path ) : '/';
	$url_path = isset( $parsed['path'] ) ? (string) $parsed['path'] : '/';
	$suffix   = str_starts_with( $url_path, $old_path ) ? substr( $url_path, strlen( $old_path ) ) : ltrim( $url_path, '/' );
	$base     = untrailingslashit( (string) $mapping['path'] );
	$result   = $mapping['scheme'] . '://' . $mapping['domain'] . ( '' === $base ? '' : $base );
	if ( '' !== $suffix ) {
		$result .= '/' . ltrim( $suffix, '/' );
	} elseif ( '/' === $mapping['path'] ) {
		$result .= '/';
	}
	if ( isset( $parsed['query'] ) && '' !== $parsed['query'] ) {
		$result .= '?' . $parsed['query'];
	}
	if ( isset( $parsed['fragment'] ) && '' !== $parsed['fragment'] ) {
		$result .= '#' . $parsed['fragment'];
	}
	return $result;
}

function sagnis_filter_canonical_home_url( $url, $path, $orig_scheme, $blog_id = null ) {
	return sagnis_canonicalize_site_url( $url, $path, $orig_scheme, $blog_id );
}

function sagnis_filter_canonical_site_url( $url, $path, $scheme, $blog_id = null ) {
	return sagnis_canonicalize_site_url( $url, $path, $scheme, $blog_id );
}

add_filter( 'home_url', 'sagnis_filter_canonical_home_url', 20, 4 );
add_filter( 'site_url', 'sagnis_filter_canonical_site_url', 20, 4 );
