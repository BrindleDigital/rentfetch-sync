<?php
/** Run with: php tests/test-sightmap-metrics.php */
define( 'ABSPATH', __DIR__ );
define( 'RENTFETCHSYNC_PATH', '/plugins/rentfetch-sync/' );
define( 'RENTFETCHSYNC_VERSION', 'test' );
$options = array();
$enqueued = array();
$localized = array();
$route = array( 'general', 'analytics' );
$can_manage = true;
$nonce_checks = 0;
function add_action() {}
function get_option( $key, $default = false ) { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( $key, $value ) { $GLOBALS['options'][ $key ] = $value; }
function wp_enqueue_script( ...$args ) { $GLOBALS['enqueued'][] = $args; }
function wp_localize_script( ...$args ) { $GLOBALS['localized'][] = $args; }
function current_user_can() { return $GLOBALS['can_manage']; }
function rentfetch_settings_get_tab() { return $GLOBALS['route'][0]; }
function rentfetch_settings_get_section() { return $GLOBALS['route'][1]; }
function check_admin_referer( $action, $field ) {
	if ( 'rentfetch_main_options_nonce_action' !== $action || 'rentfetch_main_options_nonce_field' !== $field ) {
		throw new Exception( 'Unexpected nonce contract' );
	}
	++$GLOBALS['nonce_checks'];
}
function verify( $condition, $message ) { if ( ! $condition ) { throw new Exception( $message ); } }
require dirname( __DIR__ ) . '/lib/initialization/sightmap-metrics.php';

rfs_enqueue_sightmap_metrics();
verify( 1 === count( $enqueued ) && false === $enqueued[0][4], 'Discover maps sitewide from the head without requiring a data integration.' );
verify( false === $localized[0][2]['debug'], 'Debug defaults off.' );
foreach ( array( 'rentfetch_options_enable_analytics', 'rentfetch_options_enable_sightmap_metrics' ) as $key ) {
	$options[ $key ] = '0';
	$enqueued = array();
	rfs_enqueue_sightmap_metrics();
	verify( array() === $enqueued, 'Both the master and SightMap setting must control enqueueing.' );
	unset( $options[ $key ] );
}
$options['rentfetch_options_enable_analytics_debug'] = '1';
$can_manage = false;
$localized = array();
rfs_enqueue_sightmap_metrics();
verify( false === $localized[0][2]['debug'], 'Visitors never receive administrator debug logging.' );
$can_manage = true;
$localized = array();
rfs_enqueue_sightmap_metrics();
verify( true === $localized[0][2]['debug'], 'Administrators can inspect events when debug is enabled.' );

$options['rentfetch_options_enable_sightmap_metrics'] = '1';
$_POST = array();
rfs_save_sightmap_metrics_settings();
verify( '1' === $options['rentfetch_options_enable_sightmap_metrics'] && 0 === $nonce_checks, 'Do not reset the setting when the field was not rendered.' );
$_POST = array( 'rfs_sightmap_metrics_settings_present' => '1' );
$route = array( 'general', 'data-sync' );
rfs_save_sightmap_metrics_settings();
verify( '1' === $options['rentfetch_options_enable_sightmap_metrics'], 'Other sections preserve the setting.' );
$route = array( 'general', 'analytics' );
$can_manage = false;
rfs_save_sightmap_metrics_settings();
verify( '1' === $options['rentfetch_options_enable_sightmap_metrics'] && 0 === $nonce_checks, 'Unprivileged requests cannot save.' );
$can_manage = true;
rfs_save_sightmap_metrics_settings();
verify( '0' === $options['rentfetch_options_enable_sightmap_metrics'] && 1 === $nonce_checks, 'Unchecked values save only after nonce verification.' );
$_POST['rentfetch_options_enable_sightmap_metrics'] = 'on';
rfs_save_sightmap_metrics_settings();
verify( '1' === $options['rentfetch_options_enable_sightmap_metrics'] && 2 === $nonce_checks, 'Checked values enable tracking.' );
echo "SightMap metrics enqueue and settings tests passed.\n";
