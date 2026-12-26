<?php
/**
 * Sagnis-owned dashboard news widget.
 *
 * Deliberately uses local release metadata and links only. It does not fetch
 * WordPress.org feeds, geolocate the administrator, or block dashboard loads
 * on a remote request.
 *
 * @package Sagnis
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the Sagnis Updates dashboard widget.
 */
function sagnis_register_news_widget() {
	if ( ! function_exists( 'wp_add_dashboard_widget' ) || ( function_exists( 'sagnis_branding_is_stock' ) && sagnis_branding_is_stock() ) ) {
		return;
	}

	wp_add_dashboard_widget(
		'sagnis_news',
		apply_filters( 'sagnis.news_widget_title', __( 'Sagnis Updates', 'sagnis-admin' ) ),
		'sagnis_render_news_widget'
	);
}

/**
 * Renders the local, non-blocking Sagnis dashboard update card.
 */
function sagnis_render_news_widget() {
	$version = function_exists( 'sagnis_artifact_version' ) ? sagnis_artifact_version() : sagnis_version();
	$channel = function_exists( 'sagnis_channel_display_label' ) ? sagnis_channel_display_label() : 'Alpha';
	$url     = apply_filters( 'sagnis.news_release_url', 'https://github.com/sagnis/sagnis-dev/releases' );
	$updates = function_exists( 'admin_url' ) ? admin_url( 'update-core.php' ) : '#';
	?>
	<div class="sagnis-news-widget">
		<p>
			<strong><?php esc_html_e( 'Current Sagnis build', 'sagnis-admin' ); ?></strong><br>
			<?php echo esc_html( $version ); ?> · <?php echo esc_html( $channel ); ?>
		</p>
		<p><?php esc_html_e( 'Sagnis updates are verified before installation. Automatic Sagnis updates remain opt-in.', 'sagnis-admin' ); ?></p>
		<p>
			<a href="<?php echo esc_url( $updates ); ?>"><?php esc_html_e( 'Open Updates', 'sagnis-admin' ); ?></a>
			<span aria-hidden="true"> · </span>
			<a href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'Release notes', 'sagnis-admin' ); ?></a>
		</p>
	</div>
	<?php
}
