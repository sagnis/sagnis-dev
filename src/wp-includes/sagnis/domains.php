<?php
/**
 * Sagnis canonical domain and path mappings for Multisite.
 *
 * Core's blogs table remains the source of truth for the active site's
 * domain/path. This metadata adds scheme, verification, status, and aliases.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

function sagnis_normalize_mapping_domain( $domain ) {
	$domain = strtolower( rtrim( trim( (string) $domain ), '.' ) );
	if ( '' === $domain || false !== strpos( $domain, '/' ) || false !== strpos( $domain, '://' ) ) {
		return new WP_Error( 'sagnis_invalid_domain', __( 'The domain must be a hostname, not a URL.' ) );
	}
	$host = $domain;
	$port = '';
	if ( preg_match( '/^(.*):([0-9]+)$/', $domain, $matches ) ) {
		$host = $matches[1];
		$port = ':' . (int) $matches[2];
		if ( (int) $matches[2] < 1 || (int) $matches[2] > 65535 ) {
			return new WP_Error( 'sagnis_invalid_domain', __( 'The domain port is invalid.' ) );
		}
	}
	if ( strlen( $host ) > 253 || ! preg_match( '/^(?=.{1,253}$)(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)*[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?$/', $host ) ) {
		return new WP_Error( 'sagnis_invalid_domain', __( 'The domain contains invalid hostname characters.' ) );
	}
	return $host . $port;
}

function sagnis_normalize_mapping_path( $path ) {
	$path = trim( (string) $path );
	$path = trailingslashit( '/' . ltrim( '' === $path ? '/' : $path, '/' ) );
	$path = preg_replace( '#/{2,}#', '/', $path );
	if ( false !== strpos( $path, '..' ) || preg_match( '#[\x00-\x20<>"]#', $path ) ) {
		return new WP_Error( 'sagnis_invalid_path', __( 'The site path is invalid.' ) );
	}
	if ( in_array( $path, array( '/wp-admin/', '/wp-content/', '/wp-includes/', '/wp-json/' ), true ) ) {
		return new WP_Error( 'sagnis_reserved_path', __( 'That site path is reserved by Sagnis.' ) );
	}
	return $path;
}

function sagnis_normalize_domain_mapping( $mapping ) {
	$domain = sagnis_normalize_mapping_domain( $mapping['domain'] ?? '' );
	$path   = sagnis_normalize_mapping_path( $mapping['path'] ?? '/' );
	if ( is_wp_error( $domain ) ) {
		return $domain;
	}
	if ( is_wp_error( $path ) ) {
		return $path;
	}
	$scheme = strtolower( (string) ( $mapping['scheme'] ?? 'https' ) );
	if ( ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
		return new WP_Error( 'sagnis_invalid_scheme', __( 'The mapping scheme must be HTTP or HTTPS.' ) );
	}
	$aliases = array();
	foreach ( (array) ( $mapping['aliases'] ?? array() ) as $alias ) {
		$alias = sagnis_normalize_mapping_domain( $alias );
		if ( is_wp_error( $alias ) ) {
			return $alias;
		}
		$aliases[] = $alias;
	}
	return array(
		'domain'      => $domain,
		'path'        => $path,
		'scheme'      => $scheme,
		'status'      => in_array( $mapping['status'] ?? 'active', array( 'active', 'suspended', 'removed' ), true ) ? $mapping['status'] : 'suspended',
		'verified'    => ! empty( $mapping['verified'] ),
		'aliases'     => array_values( array_unique( $aliases ) ),
		'challenge'   => isset( $mapping['challenge'] ) ? sanitize_text_field( $mapping['challenge'] ) : '',
		'verified_at' => isset( $mapping['verified_at'] ) ? sanitize_text_field( $mapping['verified_at'] ) : '',
	);
}

function sagnis_validate_domain_mapping( $mapping, $site_id = 0, $network_id = null ) {
	$args  = array(
		'network_id' => $network_id ?: get_current_network_id(),
		'domain'     => $mapping['domain'],
		'path'       => $mapping['path'],
		'number'     => 10,
	);
	foreach ( get_sites( $args ) as $site ) {
		if ( (int) $site->id !== (int) $site_id ) {
			return new WP_Error( 'sagnis_mapping_conflict', __( 'That domain and path are already assigned to another site.' ) );
		}
	}
	foreach ( get_sites( array( 'network_id' => $args['network_id'], 'number' => 1000 ) ) as $site ) {
		if ( (int) $site->id === (int) $site_id ) {
			continue;
		}
		$existing = get_site_meta( $site->id, 'sagnis_domain_mapping', true );
		if ( is_array( $existing ) && 'removed' !== ( $existing['status'] ?? '' ) ) {
			$claims = array_merge( array( $existing['domain'] ), (array) ( $existing['aliases'] ?? array() ) );
			if ( in_array( $mapping['domain'], $claims, true ) || array_intersect( $mapping['aliases'], $claims ) ) {
				return new WP_Error( 'sagnis_mapping_conflict', __( 'That domain or alias is already assigned to another site.' ) );
			}
		}
	}
	return true;
}

function sagnis_save_domain_mapping( $site_id, $mapping ) {
	$mapping = sagnis_normalize_domain_mapping( $mapping );
	if ( is_wp_error( $mapping ) ) {
		return $mapping;
	}
	$valid = sagnis_validate_domain_mapping( $mapping, $site_id );
	if ( is_wp_error( $valid ) ) {
		return $valid;
	}
	return update_site_meta( $site_id, 'sagnis_domain_mapping', $mapping )
		? true
		: new WP_Error( 'sagnis_mapping_save_failed', __( 'The domain mapping could not be saved.' ) );
}

function sagnis_domain_mapping_rest_permission() {
	return current_user_can( 'manage_network_options' );
}

function sagnis_domain_mapping_rest_get( $request ) {
	$mapping = get_site_meta( absint( $request['site'] ), 'sagnis_domain_mapping', true );
	return is_array( $mapping ) ? $mapping : new WP_Error( 'sagnis_mapping_not_found', __( 'No domain mapping exists for this site.' ), array( 'status' => 404 ) );
}

function sagnis_domain_mapping_rest_save( $request ) {
	$site_id = absint( $request['site'] );
	$mapping = $request->get_json_params();
	if ( ! is_array( $mapping ) ) {
		$mapping = $request->get_params();
	}
	$mapping['verified'] = false;
	$mapping['status']   = 'suspended';
	$mapping['challenge'] = wp_generate_password( 32, false, false );
	$result = sagnis_save_domain_mapping( $site_id, $mapping );
	return is_wp_error( $result ) ? $result : sagnis_domain_mapping_rest_get( $request );
}

function sagnis_domain_mapping_rest_verify( $request ) {
	$site_id = absint( $request['site'] );
	$mapping = get_site_meta( $site_id, 'sagnis_domain_mapping', true );
	if ( ! is_array( $mapping ) || empty( $mapping['challenge'] ) || ! hash_equals( (string) $mapping['challenge'], (string) $request->get_param( 'challenge' ) ) ) {
		return new WP_Error( 'sagnis_invalid_mapping_challenge', __( 'The domain verification challenge is invalid.' ), array( 'status' => 403 ) );
	}
	$mapping['verified']    = true;
	$mapping['status']      = 'active';
	$mapping['verified_at'] = current_time( 'mysql', true );
	return sagnis_save_domain_mapping( $site_id, $mapping );
}

function sagnis_register_domain_mapping_rest_routes() {
	register_rest_route(
		'sagnis/v1',
		'/sites/(?P<site>\d+)/mapping',
		array(
			array(
				'methods'             => 'GET',
				'callback'            => 'sagnis_domain_mapping_rest_get',
				'permission_callback' => 'sagnis_domain_mapping_rest_permission',
			),
			array(
				'methods'             => 'POST',
				'callback'            => 'sagnis_domain_mapping_rest_save',
				'permission_callback' => 'sagnis_domain_mapping_rest_permission',
			),
		)
	);
	register_rest_route(
		'sagnis/v1',
		'/sites/(?P<site>\d+)/mapping/verify',
		array(
			'methods'             => 'POST',
			'callback'            => 'sagnis_domain_mapping_rest_verify',
			'permission_callback' => 'sagnis_domain_mapping_rest_permission',
		)
	);
}

function sagnis_register_site_domain_mapping( $site ) {
	if ( is_array( get_site_meta( $site->id, 'sagnis_domain_mapping', true ) ) ) {
		return;
	}
	sagnis_save_domain_mapping(
		$site->id,
		array(
			'domain'   => $site->domain,
			'path'     => $site->path,
			'scheme'   => is_ssl() ? 'https' : 'http',
			'status'   => 'active',
			'verified' => true,
		)
	);
}

function sagnis_validate_site_domain_mapping( $errors, $data, $old_site = null ) {
	$domain = sagnis_normalize_mapping_domain( $data['domain'] ?? ( $old_site ? $old_site->domain : '' ) );
	$path   = sagnis_normalize_mapping_path( $data['path'] ?? ( $old_site ? $old_site->path : '/' ) );
	foreach ( array( $domain, $path ) as $value ) {
		if ( is_wp_error( $value ) ) {
			$errors->add( $value->get_error_code(), $value->get_error_message() );
			return $errors;
		}
	}
	$valid = sagnis_validate_domain_mapping(
		array( 'domain' => $domain, 'path' => $path, 'aliases' => array() ),
		$old_site ? $old_site->id : 0,
		$data['network_id'] ?? null
	);
	if ( is_wp_error( $valid ) ) {
		$errors->add( $valid->get_error_code(), $valid->get_error_message() );
	}
	return $errors;
}

add_action( 'wp_validate_site_data', 'sagnis_validate_site_domain_mapping', 20, 3 );
add_action( 'wp_insert_site', 'sagnis_register_site_domain_mapping', 20 );
add_action( 'rest_api_init', 'sagnis_register_domain_mapping_rest_routes' );
