<?php
/**
 * WP-CLI eval-file tests/test-engrain-sightmap-selection.php --skip-plugins --skip-themes.
 * All HTTP is mocked; no content is written.
 *
 * @package rentfetch-sync
 */

$root = dirname( __DIR__ );
require_once $root . '/lib/api/engrain/api-client-engrain.php';
require_once $root . '/lib/api/engrain/update-wp-engrain.php';
require_once $root . '/lib/api/engrain/sync-helpers-engrain.php';

function rfs_sightmap_check( $condition, $message ) {
	if ( ! $condition ) { throw new RuntimeException( $message ); }
}

$prefix = '/v1/assets/15859/multifamily/sightmaps';
$maps = array(
	array( 'id' => '1', 'asset_id' => '15859', 'tags' => array( 'primary' ), 'updated_at' => '2026-01-01', 'pricing' => null ),
	array( 'id' => '3', 'asset_id' => '15859', 'tags' => array(), 'updated_at' => '2026-01-03', 'pricing' => null ),
	array( 'id' => '2', 'asset_id' => '15859', 'tags' => array(), 'updated_at' => '2026-01-02', 'pricing' => null ),
);
$row = function ( $map_id, $price = 1797, $date = '2099-01-01' ) {
	return array( 'unit_id' => '10', 'asset_id' => '15859', 'sightmap_id' => $map_id, 'base_price' => $price, 'all_in_min_price' => null === $price ? null : $price + 112.14, 'all_in_max_price' => null === $price ? null : $price + 112.14, 'available_on' => $date );
};
$fixtures = array(
	$prefix => array( 200, array( 'data' => $maps ) ),
	$prefix . '/3/units/pricing' => array( 200, array( 'data' => array() ) ),
	$prefix . '/2/units/pricing' => array( 200, array( 'data' => array( $row( '2' ) ) ) ),
	$prefix . '/1/units/pricing' => array( 200, array( 'data' => array( $row( '1', 999 ) ) ) ),
);
$base_fixtures = $fixtures;
$requests = array();
$args = array( 'property_id' => '15859', 'wordpress_property_post_id' => 0, 'credentials' => array( 'engrain' => array( 'api_key' => 'fixture-key' ) ) );
$http_filter = function ( $pre, $request, $url ) use ( &$fixtures, &$requests ) {
	$path = wp_parse_url( $url, PHP_URL_PATH );
	parse_str( wp_parse_url( $url, PHP_URL_QUERY ) ?? '', $query );
	$key = $path . ( isset( $query['page'] ) ? '?page=' . $query['page'] : '' );
	rfs_sightmap_check( isset( $fixtures[ $key ] ), 'Unexpected HTTP request: ' . $url );
	$requests[] = $key;
	return array( 'response' => array( 'code' => $fixtures[ $key ][0] ), 'body' => wp_json_encode( $fixtures[ $key ][1] ), 'headers' => array(), 'cookies' => array() );
};
$fetch = function () use ( $args, &$requests ) {
	$requests = array();
	return rfs_engrain_add_all_in_pricing_to_contexts( $args, array( '10' => array( 'minimum_rent' => 100, 'is_available' => true, 'apply_online_url' => 'https://example.com/apply' ) ) );
};
add_filter( 'pre_http_request', $http_filter, PHP_INT_MAX, 3 );

try {
	$contexts = $fetch();
	rfs_sightmap_check( 1797.0 === $contexts['10']['minimum_rent'] && 1909.14 === $contexts['10']['all_in_min_price'] && $contexts['10']['is_available'], 'Skip the newest empty map and select the newest populated map without configuration permissions.' );
	rfs_sightmap_check( array( $prefix, $prefix . '/3/units/pricing', $prefix . '/2/units/pricing' ) === $requests, 'Stop at the newest complete nonempty result; do not merge older map prices.' );
	rfs_sightmap_check( 'https://example.com/apply' === $contexts['10']['apply_online_url'], 'Process leasing enrichment must survive.' );

	$fixtures[ $prefix . '/3/units/pricing' ] = array( 200, array( 'data' => array( $row( '3', 2000 ) ) ) );
	rfs_sightmap_check( 2000.0 === $fetch()['10']['minimum_rent'] && 2 === count( $requests ), 'When multiple maps have data, the newest must win.' );
	$fixtures[ $prefix ] = array( 200, array( 'data' => array( $maps[2], $maps[0], $maps[1] ) ) );
	rfs_sightmap_check( 2000.0 === $fetch()['10']['minimum_rent'], 'API list order must not affect recency selection.' );
	$tied = $maps;
	$tied[2]['updated_at'] = $tied[1]['updated_at'];
	rfs_sightmap_check( '2' === rfs_engrain_select_sightmap( $tied )['id'], 'Equal edit times must use a stable ID tie-breaker.' );

	$fixtures = $base_fixtures;
	foreach ( array( '1', '2', '3' ) as $id ) { $fixtures[ $prefix . '/' . $id . '/units/pricing' ] = array( 200, array( 'data' => array() ) ); }
	rfs_sightmap_check( null === $fetch() && 4 === count( $requests ), 'All-empty map responses must preserve stored pricing and unit inventory.' );
	$fixtures[ $prefix . '/3/units/pricing' ] = array( 403, array( 'message' => 'Access denied' ) );
	$fixtures[ $prefix . '/2/units/pricing' ] = array( 500, array() );
	rfs_sightmap_check( null === $fetch(), 'A mix of empty and failed maps must preserve stored inventory.' );

	$fixtures = $base_fixtures;
	$fixtures[ $prefix . '/3/units/pricing' ] = array( 403, array( 'message' => 'Access denied' ) );
	rfs_sightmap_check( 1797.0 === $fetch()['10']['minimum_rent'], 'An inaccessible newer map must not prevent a complete older response.' );
	$fixtures[ $prefix . '/3/units/pricing' ] = array( 200, array( 'data' => array( $row( '3', 2000 ) ), 'paging' => array( 'next_url' => 'https://api.sightmap.com' . $prefix . '/3/units/pricing?page=2' ) ) );
	$fixtures[ $prefix . '/3/units/pricing?page=2' ] = array( 500, array() );
	rfs_sightmap_check( 1797.0 === $fetch()['10']['minimum_rent'], 'An incomplete paginated result must not win over a complete older map.' );
	$page_two = $row( '3', 2100 );
	$page_two['unit_id'] = '11';
	$fixtures[ $prefix . '/3/units/pricing?page=2' ] = array( 200, array( 'data' => array( $page_two ) ) );
	$contexts = $fetch();
	rfs_sightmap_check( 2 === count( $contexts ) && 2000.0 === $contexts['10']['minimum_rent'] && 2100.0 === $contexts['11']['minimum_rent'], 'All successful pages must be retained.' );

	$invalid_rows = array( array( 'asset_id' => '15859', 'sightmap_id' => '3' ), array_merge( $row( '3' ), array( 'asset_id' => 'other' ) ), $row( 'other' ) );
	foreach ( $invalid_rows as $invalid_row ) {
		$fixtures[ $prefix . '/3/units/pricing' ] = array( 200, array( 'data' => array( $invalid_row ) ) );
		rfs_sightmap_check( 1797.0 === $fetch()['10']['minimum_rent'], 'Malformed or wrong-asset/map rows must not establish authoritative inventory.' );
	}
	$fixtures[ $prefix . '/3/units/pricing' ] = array( 200, array( 'data' => array( $row( '3' ), $row( '3' ) ) ) );
	rfs_sightmap_check( 1797.0 === $fetch()['10']['minimum_rent'], 'Duplicate unit rows must not establish authoritative inventory.' );

	$fixtures[ $prefix . '/3/units/pricing' ] = array( 200, array( 'data' => array( $row( '3', null, null ) ) ) );
	$contexts = $fetch();
	rfs_sightmap_check( ! $contexts['10']['is_available'] && null === $contexts['10']['minimum_rent'] && 2 === count( $requests ), 'Nonempty sold-out inventory remains authoritative, even if older maps still advertise units.' );
	$fixtures[ $prefix ] = array( 200, array( 'data' => array() ) );
	rfs_sightmap_check( null === $fetch() && 1 === count( $requests ), 'Missing maps must preserve stored inventory.' );
	$fixtures[ $prefix ] = array( 403, array() );
	rfs_sightmap_check( null === $fetch() && 1 === count( $requests ), 'A failed instance list must preserve stored inventory.' );
} finally {
	remove_filter( 'pre_http_request', $http_filter, PHP_INT_MAX );
}

echo "Engrain SightMap selection tests passed: newest populated map, null configuration, empty/failed maps, pagination, validation, sold-out inventory, and pricing.\n";
