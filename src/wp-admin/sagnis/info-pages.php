<?php
/**
 * Sagnis About-nav Privacy and Get Involved pages.
 *
 * Attached through patches/core/0004-info-page-hooks.patch.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Enables Sagnis Privacy page body.
 *
 * @return true
 */
function sagnis_should_replace_about_privacy_body() {
	return sagnis_branding_is_sagnis();
}

/**
 * Enables Sagnis Contribute page body.
 *
 * @return true
 */
function sagnis_should_replace_about_contribute_body() {
	return sagnis_branding_is_sagnis();
}

/**
 * Shared About-nav tabs markup matching Sagnis labels.
 *
 * @param string $active_tab         One of about, credits, freedoms, privacy, contribute.
 * @param bool   $include_contribute Whether to include the Get Involved tab.
 * @param bool   $short_about_label  Whether to label the About tab "About" instead of "About Sagnis".
 */
function sagnis_info_page_tabs( $active_tab, $include_contribute = true, $short_about_label = false ) {
	$tabs = array(
		'about'      => array( admin_url( 'about.php' ), $short_about_label ? __( 'About' ) : __( 'About Sagnis' ) ),
		'credits'    => array( admin_url( 'credits.php' ), __( 'Credits' ) ),
		'freedoms'   => array( admin_url( 'freedoms.php' ), __( 'Freedoms' ) ),
		'privacy'    => array( admin_url( 'privacy.php' ), __( 'Privacy' ) ),
		'contribute' => array( admin_url( 'contribute.php' ), __( 'Get Involved' ) ),
	);
	if ( ! $include_contribute ) {
		unset( $tabs['contribute'] );
	}
	?>
	<nav class="about__header-navigation nav-tab-wrapper wp-clearfix" aria-label="<?php esc_attr_e( 'Secondary menu' ); ?>">
		<?php foreach ( $tabs as $key => $tab ) : ?>
			<?php if ( $key === $active_tab ) : ?>
				<a href="<?php echo esc_url( $tab[0] ); ?>" class="nav-tab nav-tab-active" aria-current="page"><?php echo esc_html( $tab[1] ); ?></a>
			<?php else : ?>
				<a href="<?php echo esc_url( $tab[0] ); ?>" class="nav-tab"><?php echo esc_html( $tab[1] ); ?></a>
			<?php endif; ?>
		<?php endforeach; ?>
	</nav>
	<?php
}

/**
 * Renders the Sagnis About -> Privacy page.
 */
function sagnis_render_about_privacy_body() {
	?>
	<div class="wrap about__container sagnis-about">
		<div class="about__header">
			<div class="about__header-title">
				<h1><?php esc_html_e( 'Privacy' ); ?></h1>
			</div>
			<p class="sagnis-about-tagline"><?php esc_html_e( 'How Sagnis handles updates, connections, and your site data.' ); ?></p>
		</div>

		<?php sagnis_info_page_tabs( 'privacy' ); ?>

		<div class="about__section has-2-columns">
			<div class="column has-subtle-background-color">
				<h3><?php esc_html_e( 'Signed core updates and privacy' ); ?></h3>
				<p>
					<?php esc_html_e( 'Sagnis disables WordPress.org core version-check requests and automatic WordPress.org core updates. Sagnis update checks read only public signed JSON files from sagnis.org (with a GitHub update-metadata mirror fallback) using GET requests with User-Agent SagnisUpdateCheck/<version>, no cookies, and no site URL; Sagnis automatic updates are off by default.' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'When a Sagnis update is installed natively or downloaded manually as a ZIP, the package comes from GitHub Releases. That connection to GitHub (github.com and GitHub content delivery hosts) processes technical connection details such as IP addresses under GitHub’s privacy policy.' ); ?>
				</p>
			</div>
			<div class="column has-subtle-background-color">
				<h3><?php esc_html_e( 'Plugin and theme updates contact WordPress.org' ); ?></h3>
				<p>
					<?php esc_html_e( 'Plugin and theme update checks remain enabled so you can receive ecosystem security and maintenance updates. They contact WordPress.org (api.wordpress.org and downloads.wordpress.org) and may send your site URL, plugin and theme identifiers and versions, PHP and database versions, and locale—just like standard WordPress.' ); ?>
				</p>
				<p>
					<?php esc_html_e( 'Automatic plugin and theme updates are disabled by default on new Sagnis installations; you can enable them per item from the Plugins or Themes screens.' ); ?>
				</p>
			</div>
		</div>

		<div class="about__section has-2-columns">
			<div class="column has-subtle-background-color">
				<h3><?php esc_html_e( 'No Sagnis telemetry or tracking' ); ?></h3>
				<p>
					<?php esc_html_e( 'Sagnis does not add analytics scripts, advertising, or automated reporting back to Sagnis project servers. Links to sagnis.org and GitHub are only opened when you choose to click them.' ); ?>
				</p>
			</div>
			<div class="column has-subtle-background-color">
				<h3><?php esc_html_e( 'Visitor features and your privacy policy' ); ?></h3>
				<p>
					<?php esc_html_e( 'Features you or your visitors enable—such as Gravatar avatars, external embeds, or pingbacks—follow standard WordPress behavior. Use the Sagnis section in the Privacy Policy Guide alongside plugin and theme suggestions to write a policy that matches your configuration.' ); ?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( admin_url( 'options-privacy.php' ) ); ?>"><?php esc_html_e( 'Privacy Settings' ); ?></a>
					<a class="button" href="<?php echo esc_url( admin_url( 'options-privacy.php?tab=policyguide' ) ); ?>"><?php esc_html_e( 'Privacy Policy Guide' ); ?></a>
				</p>
			</div>
		</div>

		<div class="return-to-dashboard">
			<a href="<?php echo esc_url( admin_url() ); ?>"><?php esc_html_e( 'Go to Dashboard' ); ?></a>
		</div>
	</div>
	<?php
}

/**
 * Renders the Sagnis About -> Get Involved page.
 */
function sagnis_render_about_contribute_body() {
	?>
	<div class="wrap about__container sagnis-about">
		<div class="about__header">
			<div class="about__header-title">
				<h1><?php esc_html_e( 'Get Involved' ); ?></h1>
			</div>
			<p class="sagnis-about-tagline"><?php esc_html_e( 'Help build and improve Sagnis.' ); ?></p>
		</div>

		<?php sagnis_info_page_tabs( 'contribute' ); ?>

		<div class="about__section sagnis-about-hero has-2-columns">
			<div class="column is-vertically-aligned-center is-left-padding-zero">
				<h2><?php esc_html_e( 'Contribute to Sagnis' ); ?></h2>
				<p class="is-subheading">
					<?php esc_html_e( 'Sagnis is open-source software developed on GitHub. Code, documentation, testing, and issue reports all help make releases better.' ); ?>
				</p>
				<p>
					<a class="button button-primary" href="<?php echo esc_url( sagnis_repository_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'View Source on GitHub' ); ?></a>
					<a class="button" href="<?php echo esc_url( sagnis_support_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Report an Issue' ); ?></a>
				</p>
			</div>
			<div class="column is-vertically-aligned-center is-right-padding-zero">
				<div class="sagnis-about-logo-card">
					<img src="<?php echo esc_url( sagnis_asset_url( 'sagnis-icon.svg' ) ); ?>" width="200" height="200" alt="Sagnis" />
				</div>
			</div>
		</div>

		<div class="about__section has-2-columns">
			<div class="column has-subtle-background-color">
				<h3><?php esc_html_e( 'Ways to help without code' ); ?></h3>
				<ul>
					<li><?php esc_html_e( 'Test alpha packages and installers and report reproducible bugs on GitHub Issues.' ); ?></li>
					<li><?php esc_html_e( 'Suggest improvements to the admin panel theme, dashboard, and branding.' ); ?></li>
					<li><?php esc_html_e( 'Review and improve documentation and installation guides.' ); ?></li>
				</ul>
				<p>
					<a href="<?php echo esc_url( sagnis_support_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Open or join a discussion on GitHub Issues' ); ?></a>
				</p>
			</div>
			<div class="column has-subtle-background-color">
				<h3><?php esc_html_e( 'Ways to help with code' ); ?></h3>
				<ul>
					<li><?php esc_html_e( 'Contribute PHP and JavaScript improvements using hooks and filters so core changes stay minimal.' ); ?></li>
					<li><?php esc_html_e( 'Add tests and maintain reproducible core patch files under patches/core.' ); ?></li>
					<li><?php esc_html_e( 'Read the build, packaging, and release architecture guide before opening a pull request.' ); ?></li>
				</ul>
				<p>
					<a href="<?php echo esc_url( sagnis_docs_url() ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Read Sagnis build and packaging docs' ); ?></a>
				</p>
			</div>
		</div>

		<div class="about__section has-subtle-background-color is-feature">
			<h3 class="is-section-header"><?php esc_html_e( 'Upstream WordPress ecosystem' ); ?></h3>
			<div class="column is-left-padding-zero is-right-padding-zero">
				<p>
					<?php
					printf(
						/* translators: %s: WordPress.org URL. */
						wp_kses_post( __( 'Sagnis is built on WordPress core. If you encounter an issue that belongs to WordPress itself, you can also participate in the <a href="%s">WordPress.org upstream open-source project</a>. Upstream contributors and licensing terms are credited on the Credits and Freedoms tabs.' ) ),
						esc_url( 'https://wordpress.org/' )
					);
					?>
				</p>
			</div>
		</div>

		<div class="return-to-dashboard">
			<a href="<?php echo esc_url( admin_url() ); ?>"><?php esc_html_e( 'Go to Dashboard' ); ?></a>
		</div>
	</div>
	<?php
}

add_filter( 'sagnis.replace_about_privacy_body', 'sagnis_should_replace_about_privacy_body' );
add_action( 'sagnis.render_about_privacy_body', 'sagnis_render_about_privacy_body' );
add_filter( 'sagnis.replace_about_contribute_body', 'sagnis_should_replace_about_contribute_body' );
add_action( 'sagnis.render_about_contribute_body', 'sagnis_render_about_contribute_body' );
