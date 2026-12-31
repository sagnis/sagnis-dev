<?php
/**
 * Network Admin site creation with editable domain and path (#278).
 *
 * Keeps structured wp_blogs domain/path storage while allowing full domain or
 * path input instead of a fixed prefix/suffix constraint.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates a domain/host (with optional port) without scheme, credentials,
 * query string, or fragment.
 *
 * @param mixed $raw Raw domain input.
 * @return string|WP_Error Lowercase canonical host[:port] or error.
 */
function sagnis_site_creation_validate_domain_input( $raw ) {
	if ( ! is_string( $raw ) ) {
		return new WP_Error( 'domain_invalid', __( 'Enter a valid domain such as blog.example.com or 127.0.0.1:8080, without http://.', 'sagnis-admin' ) );
	}
	$domain = trim( $raw );
	if ( '' === $domain ) {
		return new WP_Error( 'domain_empty', __( 'Enter a site domain.', 'sagnis-admin' ) );
	}
	if ( false !== stripos( $domain, '://' ) || preg_match( '/^(https?|ftp):/i', $domain ) ) {
		return new WP_Error( 'domain_scheme', __( 'Enter the domain only — do not include http:// or https://.', 'sagnis-admin' ) );
	}
	if ( preg_match( '/[\s\x00-\x1F\/\\\\?#@%]/', $domain ) || false !== strpos( $domain, '..' ) || str_ends_with( $domain, '.' ) ) {
		return new WP_Error( 'domain_chars', __( 'Domain may only contain letters, numbers, hyphens, and dots, with an optional port (no spaces, slashes, credentials, or query strings).', 'sagnis-admin' ) );
	}

	$domain = strtolower( $domain );

	if ( str_starts_with( $domain, '[' ) ) {
		if ( ! preg_match( '/^\[([0-9a-f:]+)\](?::([0-9]{1,5}))?$/i', $domain, $m ) || ! filter_var( $m[1], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6 ) ) {
			return new WP_Error( 'domain_host', __( 'Enter a valid IPv6 host address in brackets.', 'sagnis-admin' ) );
		}
		$port = isset( $m[2] ) ? (int) $m[2] : 0;
		if ( isset( $m[2] ) && ( $port < 1 || $port > 65535 ) ) {
			return new WP_Error( 'domain_port', __( 'Port must be between 1 and 65535.', 'sagnis-admin' ) );
		}
		return '[' . $m[1] . ']' . ( isset( $m[2] ) ? ':' . $port : '' );
	}

	$port = '';
	$host = $domain;
	if ( false !== strpos( $domain, ':' ) ) {
		if ( substr_count( $domain, ':' ) > 1 ) {
			return new WP_Error( 'domain_host', __( 'Use brackets for IPv6 addresses, such as [::1]:8080.', 'sagnis-admin' ) );
		}
		$parts = explode( ':', $domain, 2 );
		$host  = $parts[0];
		$p     = $parts[1];
		if ( '' === $p || ! ctype_digit( $p ) || (int) $p < 1 || (int) $p > 65535 ) {
			return new WP_Error( 'domain_port', __( 'Port must be a number between 1 and 65535.', 'sagnis-admin' ) );
		}
		$port = ':' . (int) $p;
	}

	$is_ipv4 = (bool) filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4 );
	$is_host = (bool) preg_match( '/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)*$/', $host ) && strlen( $host ) <= 253;
	if ( ! $is_ipv4 && ! $is_host ) {
		return new WP_Error( 'domain_syntax', __( 'Domain must use valid labels separated by dots (letters, numbers, hyphens; labels cannot start or end with a hyphen).', 'sagnis-admin' ) );
	}

	return $host . $port;
}

/**
 * Validates and canonicalizes a site path to leading/trailing slash form.
 *
 * Only canonical slash normalization is applied; domain and path characters
 * are otherwise not rewritten. Rejects dot segments, encoded characters,
 * query/fragment strings, and reserved first-segment paths.
 *
 * @param mixed $raw Raw path input.
 * @return string|WP_Error Canonical path ('/' or '/segment/.../') or WP_Error.
 */
function sagnis_site_creation_validate_path_input( $raw ) {
	if ( ! is_string( $raw ) ) {
		return new WP_Error( 'path_invalid', __( 'Enter a valid site path such as / or /site/.', 'sagnis-admin' ) );
	}
	$path = trim( $raw );
	if ( preg_match( '/[\s\x00-\x1F\\\\?#%]/', $path ) ) {
		return new WP_Error( 'path_chars', __( 'Path may not contain spaces, backslashes, percent signs, query strings, or fragments.', 'sagnis-admin' ) );
	}

	$collapsed = preg_replace( '#/{2,}#', '/', $path );
	$trimmed   = trim( $collapsed, '/' );
	$path_norm = '' === $trimmed ? '/' : '/' . $trimmed . '/';

	if ( preg_match( '#(^|/)\.\.?(/|$)#', $path_norm ) ) {
		return new WP_Error( 'path_dots', __( 'Path segments cannot be "." or "..".', 'sagnis-admin' ) );
	}

	$first_segment = explode( '/', trim( $path_norm, '/' ) )[0];
	if ( '' !== $first_segment ) {
		$reserved = function_exists( 'get_subdirectory_reserved_names' ) ? get_subdirectory_reserved_names() : array( 'page', 'comments', 'blog', 'files', 'feed', 'wp-admin', 'wp-content', 'wp-includes', 'wp-json', 'embed' );
		if ( in_array( strtolower( $first_segment ), array_map( 'strtolower', (array) $reserved ), true ) ) {
			return new WP_Error(
				'path_reserved',
				sprintf(
					/* translators: %s: reserved first path segment. */
					__( 'The path segment "%s" is reserved by WordPress for core/admin functions and cannot be the first segment of a site path.', 'sagnis-admin' ),
					$first_segment
				)
			);
		}
	}

	return $path_norm;
}

/**
 * Validates a proposed site domain and path for a network, including duplicates.
 *
 * @param mixed $raw_domain Raw domain.
 * @param mixed $raw_path   Raw path.
 * @param int   $network_id Network ID.
 * @return array|WP_Error array{domain:string,path:string} or WP_Error.
 */
function sagnis_site_creation_validate_new_site_address( $raw_domain, $raw_path, $network_id = 1 ) {
	$domain = sagnis_site_creation_validate_domain_input( $raw_domain );
	if ( is_wp_error( $domain ) ) {
		return $domain;
	}
	$path = sagnis_site_creation_validate_path_input( $raw_path );
	if ( is_wp_error( $path ) ) {
		return $path;
	}
	if ( domain_exists( $domain, $path, (int) $network_id ) ) {
		return new WP_Error(
			'site_address_duplicate',
			sprintf(
				/* translators: 1: domain, 2: path. */
				__( 'A site with domain %1$s and path %2$s already exists in this network. Choose a different domain or path.', 'sagnis-admin' ),
				$domain,
				$path
			)
		);
	}
	return array( 'domain' => $domain, 'path' => $path );
}

/**
 * Default domain and path values for the Add Site form from current network.
 *
 * @return array{domain:string,path:string}
 */
function sagnis_new_site_form_defaults() {
	$network = get_network();
	$domain  = is_object( $network ) ? (string) $network->domain : '';
	$path    = '/site/';
	if ( '' !== $domain && function_exists( 'domain_exists' ) ) {
		$base_path = '/site';
		$suffix    = 1;
		while ( $suffix <= 100 && domain_exists( $domain, $path, get_current_network_id() ) ) {
			++$suffix;
			$path = $base_path . '-' . $suffix . '/';
		}
	}
	return array(
		'domain' => $domain,
		'path'   => $path,
	);
}

/**
 * Renders the Domain and Path fields on the Network Admin Add Site form.
 *
 * @param array $form_values Current form values ('domain' and 'path' keys).
 */
function sagnis_render_new_site_address_fields( $form_values ) {
	$form_values = is_array( $form_values ) ? $form_values : array();
	$domain      = isset( $form_values['domain'] ) ? (string) $form_values['domain'] : '';
	$path        = isset( $form_values['path'] ) ? (string) $form_values['path'] : '';
	?>
		<tr class="form-field form-required">
			<th scope="row">
				<label for="site-address">
					<?php _e( 'Domain' ); echo ' ' . wp_required_field_indicator(); ?>
				</label>
			</th>
			<td>
				<input name="blog[domain]" type="text" class="regular-text code" id="site-address" value="<?php echo esc_attr( $domain ); ?>" aria-describedby="site-address-desc" autocapitalize="none" autocorrect="off" required />
				<p class="description" id="site-address-desc">
					<?php _e( 'Enter the full domain (e.g. blog.example.com or 127.0.0.1:8080) without http:// or https://. Defaults to the network domain and can be customized.' ); ?>
				</p>
			</td>
		</tr>
		<tr class="form-field form-required">
			<th scope="row">
				<label for="site-path">
					<?php _e( 'Path' ); echo ' ' . wp_required_field_indicator(); ?>
				</label>
			</th>
			<td>
				<input name="blog[path]" type="text" class="regular-text code" id="site-path" value="<?php echo esc_attr( $path ); ?>" aria-describedby="site-path-desc" autocapitalize="none" autocorrect="off" required />
				<p class="description" id="site-path-desc">
					<?php _e( 'Enter a site path such as / or /site/. Paths are normalized with leading and trailing slashes. Reserved network and admin paths cannot be used.' ); ?>
				</p>
			</td>
		</tr>
	<?php
}

/**
 * Handles Add Site POST submission. Validates all inputs before creating any
 * user or site, and cleans up partial site/user state on creation failure.
 *
 * @param array $blog       Raw blog POST array (slashed).
 * @param mixed $wplang_raw Optional WPLANG POST value (slashed).
 * @return array{redirect?:string,errors:array,values:array}
 */
function sagnis_handle_network_add_site( $blog, $wplang_raw = null ) {
	if ( ! is_array( $blog ) ) {
		return array(
			'errors' => array( __( 'Cannot create an empty site.', 'sagnis-admin' ) ),
			'values' => sagnis_new_site_form_defaults(),
		);
	}
	if ( ! current_user_can( 'create_sites' ) ) {
		wp_die( esc_html__( 'Sorry, you are not allowed to add sites to this network.', 'sagnis-admin' ) );
	}

	$values = array(
		'domain' => isset( $blog['domain'] ) ? (string) wp_unslash( $blog['domain'] ) : '',
		'path'   => isset( $blog['path'] ) ? (string) wp_unslash( $blog['path'] ) : '',
		'title'  => isset( $blog['title'] ) ? (string) wp_unslash( $blog['title'] ) : '',
		'email'  => isset( $blog['email'] ) ? (string) wp_unslash( $blog['email'] ) : '',
	);

	$errors  = array();
	$domain  = sagnis_site_creation_validate_domain_input( $values['domain'] );
	if ( is_wp_error( $domain ) ) {
		$errors[] = $domain->get_error_message();
	}
	$path = sagnis_site_creation_validate_path_input( $values['path'] );
	if ( is_wp_error( $path ) ) {
		$errors[] = $path->get_error_message();
	}
	if ( '' === trim( $values['title'] ) ) {
		$errors[] = __( 'Enter a site title.', 'sagnis-admin' );
	}
	$email = sanitize_email( trim( $values['email'] ) );
	if ( '' === trim( $values['email'] ) ) {
		$errors[] = __( 'Enter an administrator email address.', 'sagnis-admin' );
	} elseif ( ! is_email( $email ) ) {
		$errors[] = __( 'Enter a valid email address.', 'sagnis-admin' );
	}

	$network_id = get_current_network_id();
	if ( ! is_wp_error( $domain ) && ! is_wp_error( $path ) && domain_exists( $domain, $path, $network_id ) ) {
		$errors[] = sprintf(
			/* translators: 1: domain, 2: path. */
			__( 'A site with domain %1$s and path %2$s already exists in this network.', 'sagnis-admin' ),
			$domain,
			$path
		);
	}

	if ( ! empty( $errors ) ) {
		return array( 'errors' => array_values( array_unique( $errors ) ), 'values' => $values );
	}

	$title = trim( $values['title'] );
	$meta  = array( 'public' => 1 );
	if ( null !== $wplang_raw ) {
		$wplang = (string) wp_unslash( $wplang_raw );
		if ( '' === $wplang ) {
			$meta['WPLANG'] = '';
		} elseif ( in_array( $wplang, get_available_languages(), true ) ) {
			$meta['WPLANG'] = $wplang;
		} elseif ( current_user_can( 'install_languages' ) && function_exists( 'wp_can_install_language_pack' ) && wp_can_install_language_pack() ) {
			$lang_code = wp_download_language_pack( $wplang );
			if ( $lang_code ) {
				$meta['WPLANG'] = $lang_code;
			}
		}
	}

	$password          = 'N/A';
	$user_id           = email_exists( $email );
	$created_user_here = false;
	if ( ! $user_id ) {
		$username_base = sanitize_user( str_replace( array( '.', ':' ), '-', $domain ), true );
		if ( '' === $username_base ) {
			$username_base = 'siteadmin';
		}
		$username = $username_base;
		if ( username_exists( $username ) ) {
			return array(
				'errors' => array( sprintf( __( 'The suggested username %s already exists. Choose a domain or email address that does not conflict with an existing username.', 'sagnis-admin' ), $username ) ),
				'values' => $values,
			);
		}
		do_action( 'pre_network_site_new_created_user', $email );
		$password          = wp_generate_password( 12, false );
		$user_id           = wpmu_create_user( $username, $password, $email );
		if ( false === $user_id ) {
			return array(
				'errors' => array( __( 'There was an error creating the site administrator user.', 'sagnis-admin' ) ),
				'values' => $values,
			);
		}
		$created_user_here = true;
		do_action( 'network_site_new_created_user', $user_id );
	}

	global $wpdb;
	$wpdb->hide_errors();
	$id = wpmu_create_blog( $domain, $path, $title, $user_id, $meta, $network_id );
	$wpdb->show_errors();

	if ( is_wp_error( $id ) ) {
		// Never delete a site looked up by domain after wpmu_create_blog() fails: on WP_Error
		// no site was inserted by this call, so a site now at that address belongs to another request.
		// Only clean up the administrator user account created by this request.
		if ( $created_user_here && function_exists( 'wpmu_delete_user' ) ) {
			wpmu_delete_user( $user_id );
		}
		return array( 'errors' => array( $id->get_error_message() ), 'values' => $values );
	}

	if ( ! is_super_admin( $user_id ) && ! get_user_option( 'primary_blog', $user_id ) ) {
		update_user_option( $user_id, 'primary_blog', $id, true );
	}
	wpmu_new_site_admin_notification( $id, $user_id );
	wpmu_welcome_notification( $id, $user_id, $password, $title, array( 'public' => 1 ) );

	return array(
		'redirect' => add_query_arg(
			array(
				'update' => 'added',
				'id'     => $id,
			),
			'site-new.php'
		),
		'errors'   => array(),
		'values'   => $values,
	);
}
