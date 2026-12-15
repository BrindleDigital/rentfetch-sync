<?php
/**
 * Connect embedded SightMaps to the website's existing analytics.
 *
 * @package rentfetch-sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Discover maps in the browser, including maps outside Rent Fetch templates.
 * This is deliberately independent of enabled property-data integrations.
 *
 * @return void
 */
function rfs_enqueue_sightmap_metrics() {
	if ( '1' !== get_option( 'rentfetch_options_enable_analytics', '1' ) ||
		'1' !== get_option( 'rentfetch_options_enable_sightmap_metrics', '1' ) ) {
		return;
	}

	// Start observing in the head so parser-inserted and lazy-loaded maps are found early.
	wp_enqueue_script(
		'rentfetch-sightmap-metrics',
		RENTFETCHSYNC_PATH . 'assets/js/rentfetch-sightmap-metrics.js',
		array(),
		RENTFETCHSYNC_VERSION,
		false
	);
	wp_localize_script(
		'rentfetch-sightmap-metrics',
		'rentfetchSightMapSettings',
		array(
			'debug' => '1' === get_option( 'rentfetch_options_enable_analytics_debug', '0' ) && current_user_can( 'manage_options' ),
		)
	);
}
add_action( 'wp_enqueue_scripts', 'rfs_enqueue_sightmap_metrics' );

/**
 * Add the vendor-specific control to the existing Analytics settings page.
 *
 * @return void
 */
function rfs_sightmap_metrics_settings() {
	?>
	<div class="row">
		<div class="section">
			<label class="label-large" for="rentfetch_options_enable_sightmap_metrics">SightMap Analytics</label>
			<p class="description">Track interactions with embedded SightMaps on any page, including unit selections, filter changes, calculator use, and Apply clicks. Uses your existing Google Analytics or Tag Manager setup. Tag Manager requires matching event triggers and tags.</p>
			<input type="hidden" name="rfs_sightmap_metrics_settings_present" value="1">
			<label>
				<input type="checkbox" name="rentfetch_options_enable_sightmap_metrics" id="rentfetch_options_enable_sightmap_metrics" <?php checked( get_option( 'rentfetch_options_enable_sightmap_metrics', '1' ), '1' ); ?>>
				Enable SightMap analytics (requires analytics tracking above)
			</label>
		</div>
	</div>
	<?php
}
add_action( 'rentfetch_do_settings_general_analytics', 'rfs_sightmap_metrics_settings', 20 );

/**
 * Save only a submitted Analytics form, preserving the option on other tabs.
 *
 * @return void
 */
function rfs_save_sightmap_metrics_settings() {
	if ( ! isset( $_POST['rfs_sightmap_metrics_settings_present'] ) ||
		! function_exists( 'rentfetch_settings_get_tab' ) ||
		'general' !== rentfetch_settings_get_tab() ||
		'analytics' !== rentfetch_settings_get_section() ||
		! current_user_can( 'manage_options' ) ) {
		return;
	}

	check_admin_referer( 'rentfetch_main_options_nonce_action', 'rentfetch_main_options_nonce_field' );
	update_option( 'rentfetch_options_enable_sightmap_metrics', isset( $_POST['rentfetch_options_enable_sightmap_metrics'] ) ? '1' : '0' );
}
add_action( 'rentfetch_save_settings', 'rfs_save_sightmap_metrics_settings', 20 );
