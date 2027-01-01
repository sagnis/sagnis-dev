<?php
/**
 * Sagnis admin-only hooks: welcome panel, admin icon styling, and identity links.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enqueues Sagnis admin identity styles.
 *
 * @param string $hook_suffix Current admin page hook suffix.
 */
function sagnis_admin_enqueue_styles( $hook_suffix ) {
	unset( $hook_suffix );
	if ( sagnis_branding_is_stock() ) {
		// Stock theme uses core admin styles without Sagnis CSS overrides.
		return;
	}
	wp_enqueue_style(
		'sagnis-admin',
		sagnis_admin_asset_url( 'admin.css' ),
		array(),
		sagnis_version()
	);
}

/**
 * Replaces core's default welcome panel action with the Sagnis welcome panel.
 *
 * Runs on admin_init so admin-filters.php has already registered core callbacks.
 */
function sagnis_replace_welcome_panel_hook() {
	if ( sagnis_branding_is_stock() ) {
		// Keep core's stock WordPress welcome panel in stock theme.
		return;
	}
	remove_action( 'welcome_panel', 'wp_welcome_panel' );
	add_action( 'welcome_panel', 'sagnis_render_welcome_panel' );
}

/**
 * Renders a rich Sagnis welcome panel using self-contained sagnis-wp-* classes.
 *
 * Avoids core .welcome-panel-column/.welcome-panel-header class collisions that
 * caused narrow headings and low-contrast copy on the initial placeholder panel.
 */
function sagnis_render_welcome_panel() {
	$compat = sagnis_wordpress_compatibility_version();

	if ( ! sagnis_branding_is_sagnis() ) {
		$theme  = sagnis_branding_theme();
		$brand  = (string) $theme['brand_name'];
		$tag    = isset( $theme['tagline'] ) && '' !== $theme['tagline'] ? (string) $theme['tagline'] : __( 'Manage your posts and pages, customize your site, and review updates from one place. Core updates install verified signed builds (or manual ZIPs) so upstream packages never overwrite your installation automatically.' );
		$accent = isset( $theme['accent_color'] ) && preg_match( '/^#[0-9A-Fa-f]{6}$/', (string) $theme['accent_color'] ) ? (string) $theme['accent_color'] : '';
		$badge_style = '' !== $accent ? ' style="background-color:' . esc_attr( $accent ) . ';"' : '';
		?>
		<div class="sagnis-wp-welcome sagnis-wp-welcome-custom">
			<div class="sagnis-wp-hero">
				<div class="sagnis-wp-hero-text">
					<?php if ( ! empty( $theme['logo_url'] ) ) : ?>
						<img src="<?php echo esc_url( (string) $theme['logo_url'] ); ?>" alt="<?php echo esc_attr( $brand ); ?>" style="max-height:64px;max-width:240px;width:auto;height:auto;margin-bottom:12px;" />
					<?php endif; ?>
					<h2><?php echo esc_html( sprintf( 'Welcome to %s', $brand ) ); ?></h2>
					<p><?php echo esc_html( $tag ); ?></p>
					<span class="sagnis-wp-badge"<?php echo $badge_style; ?>><?php echo esc_html( sprintf( 'Release %s · WordPress %s compatibility', sagnis_version(), $compat ) ); ?></span>
				</div>
			</div>

			<div class="sagnis-wp-grid">
				<div class="sagnis-wp-card">
					<h3><?php esc_html_e( 'Get started' ); ?></h3>
					<ul>
						<li><a href="<?php echo esc_url( admin_url( 'customize.php' ) ); ?>"><?php esc_html_e( 'Customize your site' ); ?></a></li>
						<li><a href="<?php echo esc_url( admin_url( 'nav-menus.php' ) ); ?>"><?php esc_html_e( 'Set up navigation menus' ); ?></a></li>
						<li><a href="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>"><?php esc_html_e( 'Review site settings' ); ?></a></li>
					</ul>
				</div>
				<div class="sagnis-wp-card">
					<h3><?php esc_html_e( 'Create content' ); ?></h3>
					<ul>
						<li><a href="<?php echo esc_url( admin_url( 'post-new.php' ) ); ?>"><?php esc_html_e( 'Write a new post' ); ?></a></li>
						<li><a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=page' ) ); ?>"><?php esc_html_e( 'Add a page' ); ?></a></li>
						<li><a href="<?php echo esc_url( admin_url( 'edit-comments.php' ) ); ?>"><?php esc_html_e( 'Moderate comments' ); ?></a></li>
					</ul>
				</div>
				<div class="sagnis-wp-card">
					<h3><?php esc_html_e( 'Updates &amp; maintenance' ); ?></h3>
					<p class="sagnis-wp-card-note"><?php esc_html_e( 'Core updates install verified signed builds (manual ZIP fallback). Plugin and theme updates are managed on the Updates screen.' ); ?></p>
					<ul>
						<li><a href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>"><?php esc_html_e( 'Updates screen' ); ?></a></li>
						<li><a href="<?php echo esc_url( admin_url( 'plugins.php' ) ); ?>"><?php esc_html_e( 'Installed plugins' ); ?></a></li>
					</ul>
				</div>
				<div class="sagnis-wp-card">
					<h3><?php esc_html_e( 'Site information' ); ?></h3>
					<ul>
						<li><a href="<?php echo esc_url( admin_url( 'about.php' ) ); ?>"><?php esc_html_e( 'About' ); ?></a></li>
						<li><a href="<?php echo esc_url( admin_url( 'credits.php' ) ); ?>"><?php esc_html_e( 'Credits' ); ?></a></li>
						<li><a href="<?php echo esc_url( admin_url( 'freedoms.php' ) ); ?>"><?php esc_html_e( 'Freedoms and License' ); ?></a></li>
					</ul>
				</div>
			</div>
		</div>
		<?php
		return;
	}
	?>
	<div class="sagnis-wp-welcome">
		<div class="sagnis-wp-hero">
			<div class="sagnis-wp-hero-logo">
				<img src="<?php echo esc_url( sagnis_asset_url( 'sagnis-logo-white.svg' ) ); ?>" alt="Sagnis" width="230" height="154" />
			</div>
			<div class="sagnis-wp-hero-text">
				<h2><?php esc_html_e( 'Welcome to Sagnis!' ); ?></h2>
				<p>Sagnis is an enhancement layer on top of WordPress Core — quieter background behavior, fewer unnecessary calls home, and signed native core updates from your chosen channel, fully compatible with the WordPress plugin and theme ecosystem.</p>
				<span class="sagnis-wp-badge">Sagnis <?php echo esc_html( sagnis_version() ); ?> &middot; WordPress <?php echo esc_html( $compat ); ?> compatibility</span>
			</div>
		</div>

		<div class="sagnis-wp-grid">
			<div class="sagnis-wp-card">
				<h3>Get started</h3>
				<ul>
					<li><a href="<?php echo esc_url( admin_url( 'customize.php' ) ); ?>">Customize your site</a></li>
					<li><a href="<?php echo esc_url( admin_url( 'nav-menus.php' ) ); ?>">Set up navigation menus</a></li>
					<li><a href="<?php echo esc_url( admin_url( 'options-general.php' ) ); ?>">Review site settings</a></li>
				</ul>
			</div>
			<div class="sagnis-wp-card">
				<h3>Create content</h3>
				<ul>
					<li><a href="<?php echo esc_url( admin_url( 'post-new.php' ) ); ?>">Write a new post</a></li>
					<li><a href="<?php echo esc_url( admin_url( 'post-new.php?post_type=page' ) ); ?>">Add a page</a></li>
					<li><a href="<?php echo esc_url( admin_url( 'edit-comments.php' ) ); ?>">Moderate comments</a></li>
				</ul>
			</div>
			<div class="sagnis-wp-card">
				<h3>Updates &amp; maintenance</h3>
				<p class="sagnis-wp-card-note">Core updates install verified Ed25519-signed builds from your selected channel, with manual verified ZIP fallback and auto-updates off by default.</p>
				<ul>
					<li><a href="<?php echo esc_url( admin_url( 'update-core.php' ) ); ?>">Updates screen</a></li>
					<li><a href="<?php echo esc_url( sagnis_releases_url() ); ?>" target="_blank" rel="noopener noreferrer">Download Sagnis releases</a></li>
				</ul>
			</div>
			<div class="sagnis-wp-card">
				<h3>Sagnis resources</h3>
				<ul>
					<li><a href="<?php echo esc_url( admin_url( 'about.php' ) ); ?>">About Sagnis</a></li>
					<li><a href="<?php echo esc_url( sagnis_docs_url() ); ?>" target="_blank" rel="noopener noreferrer">Documentation</a></li>
					<li><a href="<?php echo esc_url( sagnis_home_url() ); ?>" target="_blank" rel="noopener noreferrer">Sagnis website</a></li>
					<li><a href="<?php echo esc_url( sagnis_support_url() ); ?>" target="_blank" rel="noopener noreferrer">Support and issues</a></li>
				</ul>
			</div>
		</div>
	</div>
	<?php
}

/**
 * Adds a sagnis-admin class to the admin body tag for scoped Sagnis styling.
 *
 * @param string $classes Space-separated admin body classes.
 * @return string
 */
function sagnis_admin_body_class( $classes ) {
	if ( sagnis_branding_is_stock() ) {
		return $classes;
	}
	return $classes . ' sagnis-admin';
}

/**
 * Hides the WordPress.org Events and News widget.
 *
 * Removes dashboard_primary via the documented dashboard setup action so it
 * also disappears from Screen Options. The Sagnis replacement is registered
 * separately and only uses local release metadata.
 */
function sagnis_hide_wordpress_news_widget() {
	remove_meta_box( 'dashboard_primary', 'dashboard', 'side' );
}

/**
 * Hides Quick Draft while retaining normal post creation and draft access.
 */
function sagnis_hide_quick_draft_widget() {
	remove_meta_box( 'dashboard_quick_press', 'dashboard', 'side' );
}

/**
 * Whether the network is still in its compact one-site state.
 *
 * @return bool
 */
function sagnis_is_compact_multisite() {
	if ( ! is_multisite() || ! function_exists( 'get_sites' ) ) {
		return false;
	}

	$sites = get_sites(
		array(
			'number' => 2,
			'fields' => 'ids',
		)
	);

	return 1 === count( $sites );
}

/**
 * Hides Core's network switcher while the network has only its main site.
 */
function sagnis_hide_compact_multisite_menu() {
	if ( ! sagnis_is_compact_multisite() ) {
		return;
	}

	global $submenu;

	if ( empty( $submenu['index.php'] ) ) {
		return;
	}

	foreach ( $submenu['index.php'] as $index => $item ) {
		if ( isset( $item[2] ) && 'my-sites.php' === $item[2] ) {
			unset( $submenu['index.php'][ $index ] );
		}
	}

	if ( current_user_can( 'create_sites' ) ) {
		$submenu['index.php'][20] = array(
			__( 'Add new site' ),
			'create_sites',
			network_admin_url( 'site-new.php' ),
		);
	}
}

/**
 * Replaces Core's one-site network toolbar with the sole site action.
 *
 * @param WP_Admin_Bar $wp_admin_bar Admin bar instance.
 */
function sagnis_compact_multisite_admin_bar( $wp_admin_bar ) {
	if ( ! sagnis_is_compact_multisite() ) {
		return;
	}

	$wp_admin_bar->remove_node( 'my-sites' );
	$wp_admin_bar->remove_node( 'add-new-site' );

	if ( current_user_can( 'create_sites' ) ) {
		$wp_admin_bar->add_node(
			array(
				'id'    => 'sagnis-add-site',
				'parent' => 'new-content',
				'title' => __( 'Add new site' ),
				'href'   => network_admin_url( 'site-new.php' ),
			)
		);
	}
}

// Pure admin-screen gettext/Add Site/editor modules consolidated in admin bootstrap (Option B, #333).
require_once __DIR__ . '/site-creation.php';
require_once __DIR__ . '/settings.php';
require_once __DIR__ . '/updates-ui.php';
require_once __DIR__ . '/dashboard.php';
require_once __DIR__ . '/admin-help.php';
require_once __DIR__ . '/editor.php';
require_once __DIR__ . '/about.php';
require_once __DIR__ . '/privacy.php';
require_once __DIR__ . '/info-pages.php';
require_once __DIR__ . '/admin-calls-home.php';
require_once __DIR__ . '/news.php';
require_once __DIR__ . '/multilingual-admin.php';

add_action( 'admin_enqueue_scripts', 'sagnis_admin_enqueue_styles' );
add_action( 'admin_init', 'sagnis_replace_welcome_panel_hook', 5 );
add_action( 'wp_dashboard_setup', 'sagnis_hide_wordpress_news_widget', 99 );
add_action( 'wp_dashboard_setup', 'sagnis_register_news_widget', 100 );
add_action( 'wp_dashboard_setup', 'sagnis_hide_quick_draft_widget', 99 );
add_filter( 'admin_body_class', 'sagnis_admin_body_class' );
add_action( 'admin_menu', 'sagnis_hide_compact_multisite_menu', 100 );
add_action( 'admin_bar_menu', 'sagnis_compact_multisite_admin_bar', 1000 );
