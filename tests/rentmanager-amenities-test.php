<?php
/** Standalone WordPress assignment checks. No HTTP or database. */
define( 'ABSPATH', dirname( __DIR__ ) . '/' );
require ABSPATH . 'lib/api/rentmanager/amenities-rentmanager.php';
require ABSPATH . 'lib/api/rentmanager/api-functions-rentmanager.php';

function check( $ok, $message ) {
	if ( ! $ok ) { throw new RuntimeException( $message ); }
}
function sanitize_text_field( $value ) { return trim( strip_tags( $value ) ); }
class WP_Error {
	private $code;
	private $id;
	function __construct( $code, $id = null ) { $this->code = $code; $this->id = $id; }
	function get_error_code() { return $this->code; }
	function get_error_data() { return $this->id; }
}
function is_wp_error( $value ) { return $value instanceof WP_Error; }
function term_exists( $name, $taxonomy ) {
	check( 'amenities' === $taxonomy, 'Only inspect amenities.' );
	if ( is_int( $name ) ) {
		return in_array( $name, $GLOBALS['terms'], true ) ? array( 'term_id' => (string) $name ) : null;
	}
	return isset( $GLOBALS['terms'][ $name ] ) ? array( 'term_id' => (string) $GLOBALS['terms'][ $name ] ) : null;
}
function wp_insert_term( $name, $taxonomy ) {
	check( 'amenities' === $taxonomy && ! isset( $GLOBALS['terms'][ $name ] ), 'Reuse existing terms.' );
	if ( 'Failed' === $name ) { return new WP_Error( 'insert_failed' ); }
	$GLOBALS['terms'][ $name ] = count( $GLOBALS['terms'] ) + 1;
	if ( 'Concurrent' === $name ) { return new WP_Error( 'term_exists', $GLOBALS['terms'][ $name ] ); }
	return term_exists( $name, $taxonomy );
}
function wp_get_object_terms( $post, $taxonomy, $args ) {
	check( 23 === $post && 'amenities' === $taxonomy && 'ids' === $args['fields'], 'Inspect property term IDs.' );
	return $GLOBALS['assigned'];
}
function wp_add_object_terms( $post, $ids, $taxonomy ) {
	check( 23 === $post && 'amenities' === $taxonomy, 'Append only to the target property.' );
	foreach ( $ids as $id ) {
		if ( $id !== ( $GLOBALS['skip'] ?? null ) ) { $GLOBALS['assigned'][] = $id; }
	}
	return $ids;
}
function wp_remove_object_terms( $post, $ids, $taxonomy ) {
	check( 23 === $post && 'amenities' === $taxonomy, 'Remove only from the target property.' );
	$GLOBALS['assigned'] = array_values( array_diff( $GLOBALS['assigned'], $ids ) );
	return true;
}
$terms = array( 'Original' => 1, 'Gym' => 2 );
$assigned = array( 1, 2 );
foreach ( array( null, '', array(), array( ' ' ), array( 'Gym', null ), array( 'Gym', 'Failed' ) ) as $value ) {
	rfs_rentmanager_sync_property_amenities( 23, array( 'RentFetchAmenities' => $value ) );
	check( array( 1, 2 ) === $assigned, 'An empty, invalid or failed lookup must preserve every assignment.' );
}
for ( $i = 0; $i < 2; ++$i ) {
	rfs_rentmanager_sync_property_amenities( 23, array( 'RentFetchAmenities' => array( 'Gym', ' Pool ', 'Pool' ) ) );
	check( array( 2, 3 ) === $assigned && 3 === count( $terms ), 'Replace stale assignments, reuse or create, and avoid duplicates.' );
}

$skip = 4;
$ok = rfs_rentmanager_sync_property_amenities( 23, array( 'RentFetchAmenities' => array( 'Original', 'Concurrent' ) ) );
check( ! $ok && array( 2, 3 ) === $assigned, 'A silent assignment miss must roll back additions and keep the previous list.' );
unset( $skip );
$ok = rfs_rentmanager_sync_property_amenities( 23, array( 'RentFetchAmenities' => array( 'Concurrent', 'Gym' ) ) );
check( $ok && array( 2, 4 ) === $assigned, 'A later sync replaces the whole set.' );
unset( $terms['Concurrent'] );
$assigned = array( 2, 3 );
$ok = rfs_rentmanager_sync_property_amenities( 23, array( 'RentFetchAmenities' => array( 'Concurrent' ) ) );
check( $ok && array( 4 ) === $assigned, 'Reuse the term created by a competing sync on this attempt.' );

function get_post_meta( $id, $key, $single ) { return $GLOBALS['meta'][ $key ] ?? ''; }
function update_post_meta( $id, $key, $value ) { $GLOBALS['meta'][ $key ] = $value; }
function wp_update_post() {}
function esc_html( $text ) { return $text; }
function sanitize_title( $text ) { return $text; }
function sanitize_key( $text ) { return $text; }
function wp_slash( $text ) { return $text; }
function wp_json_encode( $value ) { return json_encode( $value ); }
function current_time( $format ) { return '2026-12-14'; }
function apply_filters( $tag, $default ) { return $default; }
function rfs_mark_sync_succeeded() {}
$args = array( 'wordpress_unit_post_id' => 24, 'property_id' => 'EX' );
$unit = array( 'UnitID' => 3, 'UnitTypeID' => 4, 'Name' => '101', 'IsVacant' => true, 'Leases' => array() );
rfs_rentmanager_update_unit_meta( $args, $unit + array( 'RentFetchAmenities' => array( 'Balcony', 'Dishwasher', 'Balcony' ) ) );
check( 'Balcony, Dishwasher' === $meta['amenities'], 'Save unit names as a comma-separated string.' );
rfs_rentmanager_update_unit_meta( $args, $unit );
check( 'Balcony, Dishwasher' === $meta['amenities'], 'Older APIs preserve saved unit amenities.' );
rfs_rentmanager_update_unit_meta( $args, $unit + array( 'RentFetchAmenities' => array() ) );
check( '' === $meta['amenities'], 'An explicit empty unit assignment list clears unit features.' );
echo "Rent Manager amenity assignment checks passed.\n";
