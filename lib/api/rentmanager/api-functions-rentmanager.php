<?php
/**
 * Rent manager api functions.
 *
 * @package rentfetch-sync
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Rent Manager works a little differently than the other APIs. We don't actually want the user to give use the list of property shortnames for this one,
// but instead we want to grab those from the Rent Manager API. This is because all properties are associated with a location, and we can only look them
// up by location. So we need to get from the user a list of the locations they'd like to sync (there might be more than 1), and we can get the properties from that,
// perhaps populating the setting field in the RFS settings with those properties by location.

/**
 * Sync a particular property from Rent Manager
 *
 * @param   array $args  everything needed to do this.
 *
 * @return  void.
 */
function rfs_do_rentmanager_sync( $args ) {
	if ( rfs_is_sync_locked() ) {
		return;
	}
	$enabled_shortnames = array_column( rfs_get_enabled_rentmanager_properties(), 'ShortName' );
	if ( empty( $args['property_id'] ) || ! in_array( (string) $args['property_id'], $enabled_shortnames, true ) ) {
		return;
	}
	
	// Increase memory limit to handle large datasets
	ini_set('memory_limit', '512M');
	
	// error_log('Starting rfs_do_rentmanager_sync for property: ' . ($args['property_id'] ?? 'unknown'));
	
	// remove various data that shouldn't still exist if the property should no longer be synced.
	rfs_rentmanager_remove_records_that_shouldnt_be_synced_property_deleted();

	// ~ With just the property ID, we can get property data, property images, and the floorplan data.
	// create a new post if needed, adding the post ID to the args if we do (don't need any API calls for this).
	$args = rfs_maybe_create_property( $args );

	// perform the API calls to get the data.
	$property_data = rfs_rentmanager_get_property_data( $args );
	if ( rfs_is_sync_locked() ) {
		return;
	}
	
	// error_log('Got property_data for ' . ($args['property_id'] ?? 'unknown'));
	
	if (!isset($property_data['PropertyID'])) {
		// error_log('PropertyID not found in property_data for ' . ($args['property_id'] ?? 'unknown'));
		return;
	}
	
	// update $args with the numerical rentmanager property ID, found in $property_data['PropertyID']. This is to allow for using a different API while their normal one gets fixed.
	if ( isset( $property_data['PropertyID'] ) ) {
		$args['rentmanager_property_id'] = $property_data['PropertyID'];
	}
	
	// error_log('Set rentmanager_property_id: ' . ($args['rentmanager_property_id'] ?? 'not set'));

	// get the data, then update the property post.
	rfs_rentmanager_update_property_meta( $args, $property_data );
	rfs_rentmanager_sync_property_description( $args );
	if ( rfs_is_sync_locked() ) {
		return;
	}

	// get the unit types (floorplans) data for this property.
	$unit_types_response = rfs_rentmanager_get_unit_types_data( $args );
	if ( rfs_is_sync_locked() ) {
		return;
	}
	$unit_types_data     = isset( $unit_types_response['unit_types'] ) && is_array( $unit_types_response['unit_types'] )
		? $unit_types_response['unit_types']
		: array();
	rfs_rentmanager_update_property_related_api_response( $args, 'unit_types_api', $unit_types_response );

	// error_log('Got unit_types_data for ' . ($args['property_id'] ?? 'unknown') . ': ' . (is_array($unit_types_data) ? count($unit_types_data) : 'not array') . ' items');

	// remove floorplans with no bed or bath data (where those are both missing).
	$unit_types_data = rfs_rentmanager_ignore_floorplans_with_no_bed_or_bath( $unit_types_data );

	// get the units data for the property.
	$units_response = rfs_rentmanager_get_units_data( $args );
	if ( rfs_is_sync_locked() ) {
		return;
	}
	$units_data     = isset( $units_response['units'] ) && is_array( $units_response['units'] )
		? $units_response['units']
		: array();
	rfs_rentmanager_update_property_related_api_response( $args, 'units_api', $units_response );
	rfs_rentmanager_record_profile_availability( $args, $units_response );
	// A failed availability read must preserve units AND their floorplan rollups.
	if ( empty( $units_response['success'] ) || empty( $units_response['delete_safe'] ) || empty( $unit_types_response['success'] ) || empty( $unit_types_response['delete_safe'] ) ) {
		return;
	}
	rfs_rentmanager_remove_unit_types_no_longer_in_api( $args, $unit_types_data, ! empty( $unit_types_response['delete_safe'] ) );
	
	// error_log('Got units_data for ' . ($args['property_id'] ?? 'unknown') . ': ' . (is_array($units_data) ? count($units_data) : 'not array') . ' items');
		
	if ( is_array( $units_data ) ) {
		
		// create the individual units, ignoring availability.
		foreach( $units_data as $unit ) {
			
			// A unit needs both documented identifiers to attach to the correct
			// floorplan and to participate safely in removal comparisons.
			if ( ! rfs_rentmanager_unit_has_sync_identifiers( $unit ) ) {
				continue;
			}
			
			$args['floorplan_id'] = $args['property_id'] . '-' . $unit['UnitTypeID'];
			$args['unit_id'] = $args['property_id'] . '-' . $unit['UnitTypeID'] . '-' . $unit['UnitID'];
			
			$args = rfs_maybe_create_unit( $args );
			
			if (!isset($args['wordpress_unit_post_id']) || !is_numeric($args['wordpress_unit_post_id']) || $args['wordpress_unit_post_id'] <= 0) {
				// error_log('Failed to create/get unit post for unit_id: ' . ($args['unit_id'] ?? 'unknown'));
				continue;
			}
			
			rfs_rentmanager_update_unit_meta( $args, $unit );
		}
		
		rfs_rentmanager_remove_units_no_longer_in_api( $args, $units_data, ! empty( $units_response['delete_safe'] ) );
	}

	// create the floorplans (we actually want to do this after the units, because if there are images attached to the unit_type, that should override unit images).
	foreach ( $unit_types_data as $floorplan ) {
		
		// continue if we don't have a $floorplan['Bedrooms'] and we don't have a valid $floorplan['Bathrooms']. We'd like to do this for price as well, but there are actually *none* of these in the API that have a price set.
		if ( !isset( $floorplan['Bedrooms'] ) && !isset( $floorplan['Bathrooms'] ) ) {
			continue;
		}
		
		// only create the floorplan if we have a valid UnitTypeID.
		if ( !isset( $floorplan['UnitTypeID'] ) ) {
			continue;
		}

		$floorplan_id         = $args['property_id'] . '-' . $floorplan['UnitTypeID'];
		$args['floorplan_id'] = $floorplan_id;

		// now that we have the floorplan ID, we can create that if needed, or just get the post ID if it already exists (returned in $args).
		$args = rfs_maybe_create_floorplan( $args );

		if (!isset($args['wordpress_floorplan_post_id']) || !is_numeric($args['wordpress_floorplan_post_id']) || $args['wordpress_floorplan_post_id'] <= 0) {
			// error_log('Failed to create/get floorplan post for floorplan_id: ' . ($args['floorplan_id'] ?? 'unknown'));
			continue;
		}

		// add the meta for this floorplan.
		rfs_rentmanager_update_floorplan_meta( $args, $floorplan );

	}
	
	// error_log('Completed rfs_do_rentmanager_sync for property: ' . ($args['property_id'] ?? 'unknown'));
}

/**
 * Keep related-record failures on the property without replacing the last
 * successful response stored on an individual floorplan or unit.
 *
 * @param array  $args     Sync args.
 * @param string $endpoint Related endpoint key.
 * @param array  $response Structured Rent Manager response.
 * @return void
 */
function rfs_rentmanager_update_property_related_api_response( $args, $endpoint, $response ) {
	if ( empty( $args['wordpress_property_post_id'] ) || ! is_array( $response ) ) {
		return;
	}

	$endpoint     = sanitize_key( $endpoint );
	$api_response = get_post_meta( $args['wordpress_property_post_id'], 'api_response', true );
	$api_response = is_array( $api_response ) ? $api_response : array();

	if ( ! empty( $response['success'] ) && ! empty( $response['delete_safe'] ) ) {
		if ( isset( $api_response[ $endpoint ] ) ) {
			unset( $api_response[ $endpoint ] );
			update_post_meta( $args['wordpress_property_post_id'], 'api_response', $api_response );
		}
		return;
	}

	$raw_response = $response['raw_response'] ?? $response;
	if ( ! is_scalar( $raw_response ) && null !== $raw_response ) {
		$raw_response = wp_json_encode( $raw_response );
	}

	$api_response[ $endpoint ] = array(
		'updated'     => current_time( 'mysql' ),
		'reason'      => sanitize_text_field( $response['reason'] ?? '' ),
		'delete_safe' => ! empty( $response['delete_safe'] ) ? 'true' : 'false',
		'status_code' => isset( $response['status_code'] ) ? absint( $response['status_code'] ) : '',
	);
	if ( ! empty( $response['error_message'] ) ) {
		$api_response[ $endpoint ]['error_message'] = sanitize_text_field( $response['error_message'] );
	}
	$api_response[ $endpoint ]['api_response'] = (string) $raw_response;

	update_post_meta( $args['wordpress_property_post_id'], 'api_response', $api_response );
}

/**
 * Get the property data from Rent Manager.
 *
 * @param   array $args  everything needed to do this.
 *
 * @return  array the property information.
 */
function rfs_rentmanager_get_property_data( $args ) {
	$rentmanager_company_code = $args['credentials']['rentmanager']['companycode'];

	$response = rfs_rentfetch_api_post( 'rentmanager/properties', array(
		'company_code'      => $rentmanager_company_code,
		'property_id'       => $args['property_id'],
		'include_amenities' => true,
	), 60 );

	if ( is_wp_error( $response ) ) {
		error_log( 'WP Remote error in rfs_rentmanager_get_property_data: ' . $response->get_error_message() );
		return array();
	}

	$http_code = wp_remote_retrieve_response_code( $response );
	if ( $http_code !== 200 ) {
		error_log( 'HTTP error in rfs_rentmanager_get_property_data: ' . $http_code );
		return array();
	}

	$response_body = wp_remote_retrieve_body( $response );
	$response_body = rentfetch_clean_json_string( $response_body );
	$property_data = json_decode( $response_body, true );
	if ( json_last_error() !== JSON_ERROR_NONE ) {
		error_log( 'JSON decode error in rfs_rentmanager_get_property_data: ' . json_last_error_msg() );
		return $response_body; // Return the cleaned JSON string if decode fails
	}

	return $property_data[0] ?? array(); // Ensure it returns an array
}

/**
 * Update the WordPress property post using the Rent Manager data.
 *
 * @param   array $args           everything needed to do this.
 * @param   array $property_data  the property data to update.
 *
 * @return  null nothing.
 */
function rfs_rentmanager_update_property_meta( $args, $property_data ) {
	// bail if we don't have the WordPress post ID.
	if ( ! isset( $args['wordpress_property_post_id'] ) || ! $args['wordpress_property_post_id'] ) {
		return;
	}

	// If property_data is a string (cleaned JSON from decode failure), save it directly
	if ( is_string( $property_data ) ) {
		$api_response = get_post_meta( $args['wordpress_property_post_id'], 'api_response', true );
		
		if ( ! is_array( $api_response ) ) {
			$api_response = array();
		}
	
		$api_response['properties_api'] = array(
			'updated'      => current_time( 'mysql' ),
			'api_response' => $property_data,
		);
		
		$success = update_post_meta( $args['wordpress_property_post_id'], 'api_response', $api_response );
		rfs_mark_sync_failed( $args['wordpress_property_post_id'], 'properties_api' );
		return;
	}

	// bail if we don't have the data to update this, updating the meta to give the error (we're checking for a valid PropertyID).
	if ( ! isset( $property_data['PropertyID'] ) ) {

		$property_data_string = wp_json_encode( $property_data );

		$api_response = get_post_meta( $args['wordpress_property_post_id'], 'api_response', true );

		if ( ! is_array( $api_response ) ) {
			$api_response = array();
		}

		// Clean the JSON string
		$property_data_string = rentfetch_clean_json_string( $property_data_string );

		$api_response['properties_api'] = array(
			'updated'      => current_time( 'mysql' ),
			'api_response' => $property_data_string,
		);

		$success = update_post_meta( $args['wordpress_property_post_id'], 'api_response', $api_response );
		rfs_mark_sync_failed( $args['wordpress_property_post_id'], 'properties_api' );

		return;
	}

	$property_id = $args['property_id'];
	$integration = $args['integration'];

	// * Update the title
	$post_info = array(
		'ID'         => $args['wordpress_property_post_id'],
		'post_title' => $property_data['Name'],
		'post_name'  => sanitize_title( $property_data['Name'] ), // update the permalink to match the new title.
	);

	wp_update_post( $post_info );

	$api_response = get_post_meta( $args['wordpress_property_post_id'], 'api_response', true );

	if ( ! is_array( $api_response ) ) {
		$api_response = array();
	}

	$property_data_string = wp_json_encode( $property_data );

	$api_response['properties_api'] = array(
		'updated'      => current_time( 'mysql' ),
		'api_response' => $property_data_string,
	);

	$street  = null;
	$city    = null;
	$state   = null;
	$zipcode = null;

	// figure out the addresses.
	if ( isset( $property_data['Addresses'] ) ) {
		foreach ( $property_data['Addresses'] as $address ) {

			// bail on this loop if it's not the primary.
			if ( ! isset( $address['IsPrimary'] ) ) {
				continue;
			}

			$street  = $address['Street'];
			$city    = $address['City'];
			$state   = $address['State'];
			$zipcode = $address['PostalCode'];
		}
	}

	$phone = null;

	if ( isset( $property_data['PhoneNumbers'] ) && is_array( $property_data['PhoneNumbers'] ) ) {
		foreach ( $property_data['PhoneNumbers'] as $phone_number ) {

			// bail on this loop if it's not the primary.
			if ( ! isset( $phone_number['IsPrimary'] ) ) {
				continue;
			}

			$phone = $phone_number['PhoneNumber'];
		}
	}

	$sanitize_mixed = static function( $value ) use ( &$sanitize_mixed ) {
		if ( is_array( $value ) ) {
			return array_map( $sanitize_mixed, $value );
		}

		if ( is_scalar( $value ) || null === $value ) {
			return sanitize_text_field( (string) $value );
		}

		return '';
	};
	
	// handle the images.	
	if ( isset( $property_data['Images'] ) && is_array( $property_data['Images'] ) ) {
		$images = $sanitize_mixed( $property_data['Images'] );
		$success = update_post_meta( $args['wordpress_property_post_id'], 'synced_property_images', $images );
	}

	// * Update the meta
	$meta = array(
		'property_id'  => sanitize_text_field( $property_id ),
		'address'      => sanitize_text_field( $street ),
		'city'         => sanitize_text_field( $city ),
		'state'        => sanitize_text_field( $state ),
		'zipcode'      => sanitize_text_field( $zipcode ),
		'phone'        => sanitize_text_field( $phone ),
		'email'        => sanitize_email( $property_data['Email'] ),
		'updated'      => current_time( 'mysql' ),
		'api_response' => $api_response,
	);

	foreach ( $meta as $key => $value ) {
		$success = update_post_meta( $args['wordpress_property_post_id'], $key, $value );
	}

	if ( rfs_rentmanager_sync_property_amenities( $args['wordpress_property_post_id'], $property_data ) ) {
		rfs_mark_sync_succeeded( $args['wordpress_property_post_id'], 'properties_api' );
	} else {
		rfs_mark_sync_partial( $args['wordpress_property_post_id'], 'properties_api' );
	}
}

/**
 * Get the unit types (floorplans) from Rent Manager.
 *
 * @param   array $args everything needed to do this.
 *
 * @return  array the unit types data.
 */
function rfs_rentmanager_get_unit_types_data( $args ) {
	$rentmanager_company_code = isset( $args['credentials']['rentmanager']['companycode'] ) ? $args['credentials']['rentmanager']['companycode'] : '';

	if ( ! $rentmanager_company_code || empty( $args['rentmanager_property_id'] ) ) {
		return array(
			'success'     => false,
			'delete_safe' => false,
			'unit_types'  => null,
			'reason'      => 'missing_credentials',
		);
	}

	$response = rfs_rentfetch_api_post( 'rentmanager/unit-types', array(
		'company_code' => $rentmanager_company_code,
		'property_id' => $args['rentmanager_property_id']
	), 30 );

	if ( is_wp_error( $response ) ) {
		error_log( 'WP Remote error in rfs_rentmanager_get_unit_types_data: ' . $response->get_error_message() );
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'unit_types'   => null,
			'reason'       => 'request_error',
			'raw_response' => $response->get_error_message(),
		);
	}

	$http_code = wp_remote_retrieve_response_code( $response );
	if ( $http_code !== 200 ) {
		error_log( 'HTTP error in rfs_rentmanager_get_unit_types_data: ' . $http_code );
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'unit_types'   => null,
			'reason'       => 'unexpected_response_code',
			'raw_response' => wp_remote_retrieve_body( $response ),
			'status_code'  => (int) $http_code,
		);
	}

	$response_body = wp_remote_retrieve_body( $response );
	$response_body = rentfetch_clean_json_string( $response_body );

	if ( '' === trim( (string) $response_body ) ) {
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'unit_types'   => null,
			'reason'       => 'blank_response',
			'raw_response' => $response_body,
			'status_code'  => (int) $http_code,
		);
	}

	$unit_types_data = json_decode( $response_body, true );
	if ( json_last_error() !== JSON_ERROR_NONE ) {
		error_log( 'JSON decode error in rfs_rentmanager_get_unit_types_data: ' . json_last_error_msg() );
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'unit_types'   => null,
			'reason'       => 'invalid_json',
			'raw_response' => $response_body,
			'status_code'  => (int) $http_code,
		);
	}

	if ( ! is_array( $unit_types_data ) ) {
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'unit_types'   => null,
			'reason'       => 'invalid_payload',
			'raw_response' => $response_body,
			'status_code'  => (int) $http_code,
		);
	}

	$unit_types = isset( $unit_types_data['UnitTypeID'] ) ? array( $unit_types_data ) : array_values( $unit_types_data ?: array() );
	$unit_type_ids = array();
	foreach ( $unit_types as $unit_type ) {
		if ( is_array( $unit_type ) && isset( $unit_type['UnitTypeID'] ) ) {
			$unit_type_ids[] = (string) $unit_type['UnitTypeID'];
		}
	}

	if ( ! empty( $unit_types ) && empty( $unit_type_ids ) ) {
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'unit_types'   => null,
			'reason'       => 'missing_unit_type_ids',
			'raw_response' => $response_body,
			'status_code'  => (int) $http_code,
		);
	}

	return array(
		'success'      => true,
		'delete_safe'  => true,
		'unit_types'   => $unit_types,
		'reason'       => empty( $unit_types ) ? 'valid_empty_unit_types_array' : 'valid_unit_types_array',
		'raw_response' => $response_body,
		'status_code'  => (int) $http_code,
	);
}

/**
 * Update the floorplan meta information.
 *
 * @param   array $args         everything needed to do this.
 * @param   array $floorplan_data  the floorplan data.
 *
 * @return  void.
 */
function rfs_rentmanager_update_floorplan_meta( $args, $floorplan_data ) {

	// If floorplan_data is a string (cleaned JSON from decode failure), save it directly
	if ( is_string( $floorplan_data ) ) {
		$api_response = get_post_meta( $args['wordpress_floorplan_post_id'], 'api_response', true );
		
		if ( ! is_array( $api_response ) ) {
			$api_response = array();
		}
	
		$api_response['unit_types_api'] = array(
			'updated'      => current_time( 'mysql' ),
			'api_response' => $floorplan_data,
		);
		
		$success = update_post_meta( $args['wordpress_floorplan_post_id'], 'api_response', $api_response );
		rfs_mark_sync_failed( $args['wordpress_floorplan_post_id'], 'unit_types_api' );
		return;
	}

	// Bail if we don't have the minimum floorplan data needed to treat this as a success.
	if ( ! isset( $floorplan_data['Name'] ) || '' === trim( (string) $floorplan_data['Name'] ) ) {
		$floorplan_data_string = wp_json_encode( $floorplan_data );

		$api_response = get_post_meta( $args['wordpress_floorplan_post_id'], 'api_response', true );

		if ( ! is_array( $api_response ) ) {
			$api_response = array();
		}

		$api_response['unit_types_api'] = array(
			'updated'      => current_time( 'mysql' ),
			'api_response' => rentfetch_clean_json_string( $floorplan_data_string ),
		);

		$success = update_post_meta( $args['wordpress_floorplan_post_id'], 'api_response', $api_response );
		rfs_mark_sync_failed( $args['wordpress_floorplan_post_id'], 'unit_types_api' );
		return;
	}

	$property_id  = $args['property_id'];
	$floorplan_id = $args['floorplan_id'];
	$integration  = $args['integration'];

	// * Update the title
	$post_info = array(
		'ID'         => (int) $args['wordpress_floorplan_post_id'],
		'post_title' => esc_html( $floorplan_data['Name'] ),
		'post_name'  => sanitize_title( $floorplan_data['Name'] ), // update the permalink to match the new title.
	);

	wp_update_post( $post_info );
	
	$images = null;
	
	if ( isset( $floorplan_data['Images'] ) && is_array( $floorplan_data['Images'] ) ) {
		$images = $floorplan_data['Images'];
	}
	
	// * Updates that involve querying the units
	$unit_query_args = array(
		'post_type'      => 'units',
		'posts_per_page' => -1, // Retrieve all matching units.
		'orderby'        => 'title',
		'order'          => 'ASC',
		'fields'         => 'ids', // Only retrieve post IDs.
		'meta_query'     => array(
			'relation' => 'AND',
			array(
				'key'   => 'floorplan_id',
				'value' => $floorplan_id,
			),
			array(
				'key'   => 'property_id',
				'value' => $property_id,
			),
		),
	);

	$unit_ids = get_posts( $unit_query_args );
	
	$floorplan_units_available_array = array();
	$floorplan_availability_date_array = array();
	$floorplan_rent_array = array();
	$floorplan_square_footage_array = array();

	if ( ! empty( $unit_ids ) ) {
		foreach ( $unit_ids as $unit_id ) {
			
			$unit_availability_date = get_post_meta( $unit_id, 'availability_date', true );
			$unit_minimum_rent = get_post_meta( $unit_id, 'minimum_rent', true );
			$unit_maximum_rent = get_post_meta( $unit_id, 'maximum_rent', true );
			$unit_square_footage = get_post_meta( $unit_id, 'sqrft', true );
			
			$floorplan_availability_date_array[] = $unit_availability_date;
			$floorplan_rent_array[] = $unit_minimum_rent;
			$floorplan_rent_array[] = $unit_maximum_rent;
			$floorplan_square_footage_array[] = $unit_square_footage;
			
		}
	} else {
		// silence is golden.
	}
	
	// get the floorplan min rent from the min value in the floorplan_rent_array, discarding all values below 100
	$floorplan_minimum_rent = null;
	if ( ! empty( $floorplan_rent_array ) ) {
		$floorplan_rent_array = array_filter( $floorplan_rent_array, function( $value ) {
			return $value >= 100;
		} );
		if ( ! empty( $floorplan_rent_array ) ) {
			$floorplan_minimum_rent = min( $floorplan_rent_array );
		}
	}

	// get the floorplan max rent from the max value in the floorplan_rent_array, discarding all values below 100
	$floorplan_maximum_rent = null;
	if ( ! empty( $floorplan_rent_array ) ) {
		$floorplan_rent_array = array_filter( $floorplan_rent_array, function( $value ) {
			return $value >= 100;
		} );
		if ( ! empty( $floorplan_rent_array ) ) {
			$floorplan_maximum_rent = max( $floorplan_rent_array );
		}
	}
	
	// get the minimum square footage from the floorplan_square_footage_array, discarding all values below 100
	$floorplan_minimum_square_footage = null;
	if ( ! empty( $floorplan_square_footage_array ) ) {
		$floorplan_square_footage_array = array_filter( $floorplan_square_footage_array, function( $value ) {
			return $value >= 100;
		} );
		if ( ! empty( $floorplan_square_footage_array ) ) {
			$floorplan_minimum_square_footage = min( $floorplan_square_footage_array );
		}
	}
	
	// get the maximum square footage from the floorplan_square_footage_array, discarding all values below 100
	$floorplan_maximum_square_footage = null;
	if ( ! empty( $floorplan_square_footage_array ) ) {
		$floorplan_square_footage_array = array_filter( $floorplan_square_footage_array, function( $value ) {
			return $value >= 100;
		} );
		if ( ! empty( $floorplan_square_footage_array ) ) {
			$floorplan_maximum_square_footage = max( $floorplan_square_footage_array );
		}
	}
	
	// Unit availability is authoritative. A floorplan is available when at
	// least one related unit has a derived current or future availability date.
	$floorplan_availability       = rfs_rentmanager_summarize_unit_availability_dates( $floorplan_availability_date_array );
	$floorplan_available_units    = $floorplan_availability['available_units'];
	$floorplan_availability_date  = $floorplan_availability['availability_date'];
	
	if ( isset( $floorplan_data['Bedrooms'] ) ) {
		// silence is golden.
	}

	// Save the API response for debugging/inspection
	$api_response = get_post_meta( $args['wordpress_floorplan_post_id'], 'api_response', true );

	if ( ! is_array( $api_response ) ) {
		$api_response = array();
	}

	$floorplan_data_string = wp_json_encode( $floorplan_data );

	$api_response['unit_types_api'] = array(
		'updated'      => current_time( 'mysql' ),
		'api_response' => $floorplan_data_string,
	);

	// * Update the meta
	$meta = array(
		'baths'     => floatval( $floorplan_data['Bathrooms'] ?? 0 ),
		'beds'      => floatval( $floorplan_data['Bedrooms'] ?? 0 ),
		'available_units' => floatval( $floorplan_available_units ?? 0 ),
		'floorplan_id' => $floorplan_id ?? '',
		'property_id' => $property_id ?? '',
		'maximum_rent' => $floorplan_maximum_rent ?? 0,
		'maximum_sqft' => $floorplan_maximum_square_footage ?? 0,
		'minimum_rent' => $floorplan_minimum_rent ?? 0,
		'minimum_sqft' => $floorplan_minimum_square_footage ?? 0,
		'floorplan_image_url' => $images ?? '',
		'floorplan_source' => 'rentmanager',
		'availability_date' => $floorplan_availability_date,
		'updated'   => current_time( 'mysql' ),
		'api_response' => $api_response,
	);

	foreach ( $meta as $key => $value ) {
		$success = update_post_meta( $args['wordpress_floorplan_post_id'], $key, $value );
	}

	rfs_mark_sync_succeeded( $args['wordpress_floorplan_post_id'], 'unit_types_api' );
}

function rfs_rentmanager_ignore_floorplans_with_no_bed_or_bath( $unit_types_data ) {
	
	$filtered_unit_types = array();
	
	if ( is_array( $unit_types_data ) ) {
		foreach ( $unit_types_data as $unit_type ) {
			$has_bed = isset( $unit_type['Bedrooms'] ) && is_numeric( $unit_type['Bedrooms'] ) && $unit_type['Bedrooms'] > 0;
			$has_bath = isset( $unit_type['Bathrooms'] ) && is_numeric( $unit_type['Bathrooms'] ) && $unit_type['Bathrooms'] > 0;
			
			if ( $has_bed || $has_bath ) {
				$filtered_unit_types[] = $unit_type;
			}
		}
	}
	
	return $filtered_unit_types;
}

function rfs_rentmanager_remove_unit_types_no_longer_in_api( $args, $unit_types_data, $delete_safe = true ) {
	if ( ! $delete_safe ) {
		return;
	}

	
	$existing_floorplan_query_args = array(
		'post_type'      => 'floorplans',
		'posts_per_page' => -1, // Retrieve all matching floorplans.
		'orderby'        => 'title',
		'order'          => 'ASC',
		'fields'         => 'ids', // Only retrieve post IDs.
		'meta_query'     => array(
			'relation' => 'AND',
			array(
				'key'   => 'property_id',
				'value' => $args['property_id'],
			),
			array(
				'key'   => 'floorplan_source',
				'value' => 'rentmanager',
			),
		),
	);

	$existing_floorplan_ids = get_posts( $existing_floorplan_query_args );
	
	$unit_type_ids_in_api = array();
	
	if ( is_array( $unit_types_data ) ) {
		foreach ( $unit_types_data as $unit_type ) {
			if ( isset( $unit_type['UnitTypeID'] ) ) {
				$unit_type_ids_in_api[] = $args['property_id'] . '-' . $unit_type['UnitTypeID'];
			}
		}
	}
	
	if ( ! empty( $existing_floorplan_ids ) ) {
		foreach ( $existing_floorplan_ids as $floorplan_post_id ) {
			$floorplan_id = get_post_meta( $floorplan_post_id, 'floorplan_id', true );
			if ( ! in_array( $floorplan_id, $unit_type_ids_in_api, true ) ) {
				wp_delete_post( $floorplan_post_id, true );
			}
		}
	}
}

/**
 * Get all of the unit data (including availability) for a property
 *
 * @param   array $args  everything needed to do this.
 *
 * @return  array  the unit data.
 */
function rfs_rentmanager_get_units_data( $args ) {
	$rentmanager_company_code = isset( $args['credentials']['rentmanager']['companycode'] ) ? $args['credentials']['rentmanager']['companycode'] : '';

	if ( ! $rentmanager_company_code || empty( $args['property_id'] ) ) {
		return array(
			'success'     => false,
			'delete_safe' => false,
			'units'       => null,
			'reason'      => 'missing_credentials',
		);
	}

	$response = rfs_rentfetch_api_post( 'rentmanager/units', array(
		'company_code'       => $rentmanager_company_code,
		'property_id'        => $args['property_id'],
		'lease_availability' => true,
		'compact_units'      => true,
		'include_amenities'  => true,
	), 120 );

	if ( is_wp_error( $response ) ) {
		error_log( 'WP Remote error in rfs_rentmanager_get_units_data: ' . $response->get_error_message() );
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'units'        => null,
			'reason'       => 'request_error',
			'raw_response' => $response->get_error_message(),
		);
	}

	$http_code = wp_remote_retrieve_response_code( $response );
	if ( $http_code !== 200 ) {
		error_log( 'HTTP error in rfs_rentmanager_get_units_data: ' . $http_code );
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'units'        => null,
			'reason'       => 'unexpected_response_code',
			'raw_response' => wp_remote_retrieve_body( $response ),
			'status_code'  => (int) $http_code,
		);
	}

	$response_body = wp_remote_retrieve_body( $response );

	if ( '' === trim( (string) $response_body ) ) {
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'units'        => null,
			'reason'       => 'blank_response',
			'raw_response' => $response_body,
			'status_code'  => (int) $http_code,
		);
	}

	$units_data = json_decode( $response_body, true );
	// Large properties should not allocate a second decoded copy just to pretty-print valid JSON.
	if ( JSON_ERROR_NONE !== json_last_error() ) {
		$response_body = rentfetch_clean_json_string( $response_body );
		$units_data = json_decode( $response_body, true );
	}
	if ( json_last_error() !== JSON_ERROR_NONE ) {
		error_log( 'JSON decode error in rfs_rentmanager_get_units_data: ' . json_last_error_msg() );
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'units'        => null,
			'reason'       => 'invalid_json',
			'raw_response' => $response_body,
			'status_code'  => (int) $http_code,
		);
	}

	if ( ! is_array( $units_data ) ) {
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'units'        => null,
			'reason'       => 'invalid_payload',
			'raw_response' => $response_body,
			'status_code'  => (int) $http_code,
		);
	}

	$units = isset( $units_data['UnitID'] ) ? array( $units_data ) : array_values( $units_data ?: array() );
	// A malformed proxy object must never be treated as a deliberate empty list.
	if ( preg_match( '/"RentFetchAmenities"\s*:\s*\{/', $response_body ) ) {
		$models = json_decode( $response_body );
		$models = isset( $models->UnitID ) ? array( $models ) : array_values( (array) $models );
		foreach ( $units as $index => $unit ) {
			if ( isset( $unit['RentFetchAmenities'] ) && ! is_array( $models[ $index ]->RentFetchAmenities ?? null ) ) {
				unset( $units[ $index ]['RentFetchAmenities'] );
			}
		}
		unset( $models );
	}
	$unit_ids    = array();
	$delete_safe = true;
	foreach ( $units as $index => $unit ) {
		if ( rfs_rentmanager_unit_has_sync_identifiers( $unit ) ) {
			$unit_ids[] = (string) $unit['UnitTypeID'] . '-' . (string) $unit['UnitID'];
		} else {
			// Continue syncing valid records, but do not delete anything based
			// on a response containing an unidentifiable unit.
			$delete_safe = false;
		}

		// Lease data is authoritative for Rent Manager availability. An older
		// proxy or a partial response must not silently fall back to vacancy.
		if ( ! is_array( $unit ) || ! array_key_exists( 'Leases', $unit ) ) {
			return array(
				'success'      => false,
				'delete_safe'  => false,
				'units'        => null,
				'reason'       => 'missing_leases_embed',
				'error_message' => 'RentFetch API returned HTTP 200, but at least one unit omitted the required Leases field. Verify that the lease-availability proxy is deployed.',
				'raw_response' => $response_body,
				'status_code'  => (int) $http_code,
			);
		}

		// Only retain the non-tenant lease fields used for availability.
		$units[ $index ]['Leases'] = rfs_rentmanager_normalize_leases( $unit['Leases'] );
	}

	if ( ! empty( $units ) && empty( $unit_ids ) ) {
		return array(
			'success'      => false,
			'delete_safe'  => false,
			'units'        => null,
			'reason'       => 'missing_unit_ids',
			'raw_response' => $response_body,
			'status_code'  => (int) $http_code,
		);
	}

	$availability = rfs_rentmanager_get_profile_availability( $args );
	if ( empty( $availability['success'] ) ) {
		return array( 'success' => false, 'delete_safe' => false, 'units' => null, 'reason' => 'availability_failed', 'availability' => $availability );
	}
	if ( empty( $availability['fallback'] ) ) {
		$detail_ids = array_fill_keys( array_map( 'strval', array_column( $units, 'UnitID' ) ), true );
		if ( array_diff_key( $availability['unit_ids'], $detail_ids ) ) {
			$availability['success'] = false;
			$availability['reason'] = 'availability_unit_details_missing';
			return array( 'success' => false, 'delete_safe' => false, 'units' => null, 'reason' => $availability['reason'], 'availability' => $availability );
		}
		foreach ( $units as $index => $unit ) {
			$units[ $index ]['RentFetchProfileAvailable'] = isset( $availability['unit_ids'][ (string) ( $unit['UnitID'] ?? '' ) ] );
		}
	}

	return array(
		'success'      => true,
		'delete_safe'  => $delete_safe,
		'units'        => $units,
		'availability' => $availability,
		'reason'       => empty( $units )
			? 'valid_empty_units_array'
			: ( $delete_safe ? 'valid_units_array' : 'valid_units_array_with_unusable_records' ),
		'raw_response' => $response_body,
		'status_code'  => (int) $http_code,
	);
}

/**
 * Determine whether a UnitModel can be related and compared safely.
 *
 * @param mixed $unit Rent Manager unit record.
 * @return bool Whether UnitID and UnitTypeID are usable positive identifiers.
 */
function rfs_rentmanager_unit_has_sync_identifiers( $unit ) {
	return is_array( $unit )
		&& isset( $unit['UnitID'], $unit['UnitTypeID'] )
		&& (int) $unit['UnitID'] > 0
		&& (int) $unit['UnitTypeID'] > 0;
}

/**
 * Normalize a Rent Manager date without shifting it across time zones.
 *
 * @param mixed $value Date value from Rent Manager.
 * @return string|null Date in Y-m-d format, or null when invalid.
 */
function rfs_rentmanager_normalize_date( $value ) {
	if ( ! is_scalar( $value ) || '' === trim( (string) $value ) ) {
		return null;
	}

	$value = trim( (string) $value );

	if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})/', $value, $matches ) ) {
		$year  = (int) $matches[1];
		$month = (int) $matches[2];
		$day   = (int) $matches[3];

		return checkdate( $month, $day, $year )
			? sprintf( '%04d-%02d-%02d', $year, $month, $day )
			: null;
	}

	if ( preg_match( '/^(\d{1,2})\/(\d{1,2})\/(\d{4})/', $value, $matches ) ) {
		$month = (int) $matches[1];
		$day   = (int) $matches[2];
		$year  = (int) $matches[3];

		return checkdate( $month, $day, $year )
			? sprintf( '%04d-%02d-%02d', $year, $month, $day )
			: null;
	}

	return null;
}

/**
 * Aggregate unit availability for floorplan and property-level consumers.
 *
 * Rent Fetch derives property availability from each floorplan's available
 * unit count and earliest Ymd availability date.
 *
 * @param array $availability_dates Unit availability date values.
 * @return array{available_units:int,availability_date:?string}
 */
function rfs_rentmanager_summarize_unit_availability_dates( $availability_dates ) {
	$normalized_dates = array();

	foreach ( (array) $availability_dates as $availability_date ) {
		$normalized_date = rfs_rentmanager_normalize_date( $availability_date );
		if ( null !== $normalized_date ) {
			$normalized_dates[] = $normalized_date;
		}
	}

	return array(
		'available_units'    => count( $normalized_dates ),
		'availability_date' => empty( $normalized_dates )
			? null
			: str_replace( '-', '', min( $normalized_dates ) ),
	);
}

/**
 * Get a unit's usable Rent Manager market-rent range for its availability.
 *
 * Availability must not depend on pricing being populated. Invalid or missing
 * MarketRent rows are ignored and produce a zero range while the unit remains
 * eligible to roll up availability.
 *
 * @param mixed       $market_rents  Rent Manager MarketRent records.
 * @param string|null $reference_date Unit availability date; defaults to today.
 * @param string|null $today          Current date override for deterministic tests.
 * @return array{minimum:float,maximum:float}
 */
function rfs_rentmanager_get_market_rent_range( $market_rents, $reference_date = null, $today = null ) {
	$rows = array();

	foreach ( (array) $market_rents as $market_rent ) {
		if ( ! is_array( $market_rent ) || ! array_key_exists( 'Amount', $market_rent ) || ! is_scalar( $market_rent['Amount'] ) ) {
			continue;
		}

		$amount = str_replace( ',', '', trim( (string) $market_rent['Amount'] ) );
		if ( ! is_numeric( $amount ) ) {
			continue;
		}

		$has_to_date = isset( $market_rent['ToDate'] ) && is_scalar( $market_rent['ToDate'] ) && '' !== trim( (string) $market_rent['ToDate'] );
		$create_date = isset( $market_rent['CreateDate'] ) && is_scalar( $market_rent['CreateDate'] )
			? strtotime( (string) $market_rent['CreateDate'] )
			: false;

		$rows[] = array(
			'amount'       => (float) $amount,
			'from_date'    => rfs_rentmanager_normalize_date( $market_rent['FromDate'] ?? null ),
			'to_date'      => rfs_rentmanager_normalize_date( $market_rent['ToDate'] ?? null ),
			'open_ended'   => ! $has_to_date,
			'create_date'  => $create_date,
		);
	}

	$today          = rfs_rentmanager_normalize_date( $today ) ?: current_time( 'Y-m-d' );
	$reference_date = rfs_rentmanager_normalize_date( $reference_date ) ?: $today;
	$selected       = array_values(
		array_filter(
			$rows,
			function ( $row ) use ( $reference_date ) {
				return null !== $row['from_date']
					&& $row['from_date'] <= $reference_date
					&& ( $row['open_ended'] || ( null !== $row['to_date'] && $row['to_date'] >= $reference_date ) );
			}
		)
	);

	if ( empty( $selected ) ) {
		$selected = array_values(
			array_filter(
				$rows,
				function ( $row ) use ( $today ) {
					return null !== $row['from_date']
						&& ( $row['open_ended'] || ( null !== $row['to_date'] && $row['to_date'] >= $today ) );
				}
			)
		);
	}

	if ( empty( $selected ) ) {
		$latest_create_date = false;
		foreach ( $rows as $row ) {
			if ( false !== $row['create_date'] && ( false === $latest_create_date || $row['create_date'] > $latest_create_date ) ) {
				$latest_create_date = $row['create_date'];
				$selected           = array( $row );
			}
		}
	}

	$amounts = array_column( $selected, 'amount' );

	return array(
		'minimum' => empty( $amounts ) ? 0.0 : min( $amounts ),
		'maximum' => empty( $amounts ) ? 0.0 : max( $amounts ),
	);
}

/**
 * Reduce embedded leases to the fields used for availability calculations.
 *
 * @param mixed $leases Embedded Rent Manager lease data.
 * @return array<int,array<string,mixed>> Normalized lease records.
 */
function rfs_rentmanager_normalize_leases( $leases ) {
	if ( ! is_array( $leases ) || empty( $leases ) ) {
		return array();
	}

	$is_list = array_keys( $leases ) === range( 0, count( $leases ) - 1 );
	if ( ! $is_list ) {
		$leases = array( $leases );
	}

	$normalized = array();
	$fields     = array(
		'MoveInDate',
		'MoveOutDate',
		'ExpectedMoveOutDate',
		'NoticeDate',
		'IsMoveOutConfirmed',
	);

	foreach ( $leases as $lease ) {
		if ( ! is_array( $lease ) ) {
			continue;
		}

		$record = array();
		foreach ( $fields as $field ) {
			$record[ $field ] = $lease[ $field ] ?? null;
		}

		$normalized[] = $record;
	}

	return $normalized;
}

/**
 * Determine whether Rent Manager reports a unit as vacant.
 *
 * @param array $unit Rent Manager unit data.
 * @return bool Whether the current unit status is vacant.
 */
function rfs_rentmanager_unit_is_vacant( $unit ) {
	if ( array_key_exists( 'IsVacant', $unit ) ) {
		return true === $unit['IsVacant'] || 'true' === strtolower( (string) $unit['IsVacant'] ) || '1' === (string) $unit['IsVacant'];
	}

	$current_status = $unit['CurrentUnitStatus'] ?? array();
	if ( isset( $current_status['UnitStatusType'] ) ) {
		$current_status = array( $current_status );
	}

	foreach ( (array) $current_status as $status ) {
		$status_type = $status['UnitStatusType'] ?? array();
		if ( array_key_exists( 'IsVacant', $status_type ) ) {
			return true === $status_type['IsVacant']
				|| 'true' === strtolower( (string) $status_type['IsVacant'] )
				|| '1' === (string) $status_type['IsVacant'];
		}

		$status_name = $status_type['Name'] ?? '';
		if ( 'vacant' === strtolower( trim( (string) $status_name ) ) ) {
			return true;
		}
	}

	return false;
}

/**
 * Derive availability from embedded Rent Manager leases.
 *
 * A future lease always makes the unit unavailable. Otherwise an active lease
 * on notice becomes available on its expected move-out date. A vacant unit with
 * no active or future lease is available today.
 *
 * @param array       $unit            Rent Manager unit data.
 * @param string|null $today           Optional Y-m-d date for deterministic tests.
 * @param int         $make_ready_days Optional make-ready buffer in days.
 * @return array{available:bool,availability_date:?string,reason:string}
 */
function rfs_rentmanager_derive_unit_availability( $unit, $today = null, $make_ready_days = 0 ) {
	$today = rfs_rentmanager_normalize_date( $today ?: current_time( 'Y-m-d' ) );
	if ( null === $today ) {
		return array(
			'available'         => false,
			'availability_date' => null,
			'reason'            => 'invalid_current_date',
		);
	}

	if ( array_key_exists( 'RentFetchProfileAvailable', $unit ) ) {
		if ( true !== $unit['RentFetchProfileAvailable'] ) {
			return array( 'available' => false, 'availability_date' => null, 'reason' => 'excluded_by_availability_profile' );
		}
		unset( $unit['RentFetchProfileAvailable'] );
		$calculated = rfs_rentmanager_derive_unit_availability( $unit, $today, $make_ready_days );
		// Profile membership decides eligibility; leases still supply the advertised date.
		$date = $calculated['availability_date'];
		if ( null === $date ) {
			$date = $today;
			foreach ( rfs_rentmanager_normalize_leases( $unit['Leases'] ?? array() ) as $lease ) {
				$start = rfs_rentmanager_normalize_date( $lease['MoveInDate'] );
				$end = rfs_rentmanager_normalize_date( $lease['MoveOutDate'] );
				if ( null !== $start && $start <= $today && null !== $end && $end > $date ) { $date = $end; }
			}
		}
		return array( 'available' => true, 'availability_date' => ( new DateTimeImmutable( $date ) )->format( 'm/d/Y' ), 'reason' => 'availability_profile' );
	}

	$leases        = rfs_rentmanager_normalize_leases( $unit['Leases'] ?? array() );
	$active_leases = array();

	foreach ( $leases as $lease ) {
		$move_in_date = rfs_rentmanager_normalize_date( $lease['MoveInDate'] ?? null );
		if ( null === $move_in_date ) {
			$move_out_date = rfs_rentmanager_normalize_date( $lease['MoveOutDate'] ?? null );

			if ( null !== $move_out_date && $move_out_date <= $today ) {
				continue;
			}

			return array(
				'available'         => false,
				'availability_date' => null,
				'reason'            => 'lease_missing_move_in_date',
			);
		}

		if ( $move_in_date > $today ) {
			return array(
				'available'         => false,
				'availability_date' => null,
				'reason'            => 'future_lease',
			);
		}

		$move_out_date = rfs_rentmanager_normalize_date( $lease['MoveOutDate'] ?? null );
		if ( null === $move_out_date || $move_out_date > $today ) {
			$active_leases[] = $lease;
		}
	}

	if ( ! empty( $active_leases ) ) {
		usort(
			$active_leases,
			static function( $first, $second ) {
				$first_date  = rfs_rentmanager_normalize_date( $first['MoveInDate'] ?? null ) ?: '';
				$second_date = rfs_rentmanager_normalize_date( $second['MoveInDate'] ?? null ) ?: '';
				return strcmp( $second_date, $first_date );
			}
		);

		$current_lease = $active_leases[0];
		$notice_date   = rfs_rentmanager_normalize_date( $current_lease['NoticeDate'] ?? null );
		$expected_date = rfs_rentmanager_normalize_date( $current_lease['ExpectedMoveOutDate'] ?? null );

		if ( null !== $expected_date ) {
			$make_ready_days = max( 0, (int) $make_ready_days );
			$available_date  = new DateTimeImmutable( $expected_date );

			if ( $make_ready_days > 0 ) {
				$available_date = $available_date->modify( '+' . $make_ready_days . ' days' );
			}

			$today_date = new DateTimeImmutable( $today );
			if ( $available_date < $today_date ) {
				$available_date = $today_date;
			}

			return array(
				'available'         => true,
				'availability_date' => $available_date->format( 'm/d/Y' ),
				'reason'            => null !== $notice_date
					? 'current_lease_on_notice'
					: 'current_lease_expected_move_out',
			);
		}

		return array(
			'available'         => false,
			'availability_date' => null,
			'reason'            => null !== $notice_date ? 'notice_without_expected_move_out' : 'active_lease',
		);
	}

	if ( rfs_rentmanager_unit_is_vacant( $unit ) ) {
		$available_date = new DateTimeImmutable( $today );

		return array(
			'available'         => true,
			'availability_date' => $available_date->format( 'm/d/Y' ),
			'reason'            => 'vacant_without_future_lease',
		);
	}

	return array(
		'available'         => false,
		'availability_date' => null,
		'reason'            => 'occupied_without_notice',
	);
}

function rfs_rentmanager_update_unit_meta( $args, $unit ) {
	
	// If unit is a string (cleaned JSON from decode failure), save it directly
	if ( is_string( $unit ) ) {
		$api_response = get_post_meta( $args['wordpress_unit_post_id'], 'api_response', true );
		
		if ( ! is_array( $api_response ) ) {
			$api_response = array();
		}
	
		$api_response['units_api'] = array(
			'updated'      => current_time( 'mysql' ),
			'api_response' => $unit,
		);
		
		$success = update_post_meta( $args['wordpress_unit_post_id'], 'api_response', $api_response );
		rfs_mark_sync_failed( $args['wordpress_unit_post_id'], 'units_api' );
		return;
	}
	
	if ( !isset( $unit['Name'] ) ) {
		rfs_mark_sync_failed( $args['wordpress_unit_post_id'], 'units_api' );
		return;
	}
	
	// update the post title from $unit['Name']
	$post_info = array(
		'ID'         => $args['wordpress_unit_post_id'],
		'post_title' => esc_html( $unit['Name'] ),
		'post_name'  => sanitize_title( $unit['Name'] ), // update the permalink to match the new title.
	);
	
	wp_update_post( $post_info );
	
	$make_ready_days = (int) apply_filters( 'rfs_rentmanager_make_ready_days', 0, $unit, $args );
	$availability    = rfs_rentmanager_derive_unit_availability( $unit, null, $make_ready_days );

	if ( ! $availability['available'] ) {
		if ( isset( $args['wordpress_unit_post_id'] ) && $args['wordpress_unit_post_id'] ) {
			wp_delete_post( $args['wordpress_unit_post_id'], true );
		}
		return;
	}

	$availability_date = $availability['availability_date'];
	
	$market_rent_range = rfs_rentmanager_get_market_rent_range( $unit['MarketRent'] ?? array(), $availability_date );
	$minimum_rent      = $market_rent_range['minimum'];
	$maximum_rent      = $market_rent_range['maximum'];
	
	// Save the API response for debugging/inspection
	$api_response = get_post_meta( $args['wordpress_unit_post_id'], 'api_response', true );

	if ( ! is_array( $api_response ) ) {
		$api_response = array();
	}

	$unit_data_string = wp_json_encode( $unit );

	$api_response['units_api'] = array(
		'updated'      => current_time( 'mysql' ),
		'api_response' => $unit_data_string,
	);

	// Normalize square footage to a positive integer; empty, missing, or zero values should be stored as null.
	$square_feet = (int) str_replace( ',', '', (string) ( $unit['SquareFootage'] ?? '' ) );
	$square_feet = $square_feet < 1 ? null : $square_feet;
	
	// * Update the meta
	$meta = array(
		'floor'                     => (int) ($unit['FloorID'] ?? 0),
		'maxoccupancy'              => (int) ($unit['MaxOccupancy'] ?? 0),
		'unit_id'                   => $args['property_id'] . '-' . ($unit['UnitTypeID'] ?? '') . '-' . ($unit['UnitID'] ?? ''),
		'floorplan_id'              => $args['property_id'] . '-' . ($unit['UnitTypeID'] ?? ''),
		'property_id'               => $args['property_id'],
		'apply_online_url'          => null,
		'availability_date'         => sanitize_text_field( $availability_date ),
		'baths'                     => floatval( $unit['Bathrooms'] ?? 0),
		'beds'                      => (int) ($unit['Bedrooms'] ?? 0),
		'deposit'                   => null,
		'minimum_rent'              => $minimum_rent,
		'maximum_rent'              => $maximum_rent,
		'sqrft'                     => $square_feet,
		'specials'                  => null,
		'unit_source'               => 'rentmanager',
		'rentmanager_availability_reason' => sanitize_key( $availability['reason'] ),
		'updated'                   => current_time( 'mysql' ),
		'api_response'              => $api_response,
	);

	$amenities = rfs_rentmanager_amenity_names( $unit );
	if ( null !== $amenities ) {
		$meta['amenities'] = wp_slash( implode( ', ', $amenities ) );
	}

	foreach ( $meta as $key => $value ) {
		$success = update_post_meta( $args['wordpress_unit_post_id'], $key, $value );
	}

	rfs_mark_sync_succeeded( $args['wordpress_unit_post_id'], 'units_api' );
}

function rfs_rentmanager_remove_units_no_longer_in_api( $args, $units_data, $delete_safe = true ) {
	if ( ! $delete_safe ) {
		return;
	}

	
	// Bail if we don't have the property ID.
	if ( ! isset( $args['property_id'] ) || ! $args['property_id'] ) {
		return;
	}
	
	// If units_data is a string (cleaned JSON from decode failure), we can't process it
	if ( is_string( $units_data ) ) {
		return;
	}
	
	// If units_data is not an array, bail
	if ( ! is_array( $units_data ) ) {
		return;
	}
	
	// Get all units in our database that belong to this property with unit_source 'rentmanager'.
	$all_units_in_db_for_property = get_posts(
		array(
			'post_type'      => 'units',
			'posts_per_page' => -1,
			'fields'         => 'ids',
			'meta_query'     => array(
				'relation' => 'AND',
				array(
					'key'     => 'property_id',
					'value'   => $args['property_id'],
					'compare' => '=',
				),
				array(
					'key'     => 'unit_source',
					'value'   => 'rentmanager',
					'compare' => '=',
				),
			),
		)
	);
	
	// Loop through each unit in the database, then check the $units_data to see if there's a corresponding unit.
	foreach ( $all_units_in_db_for_property as $unit_wordpress_id ) {
		$unit_id_in_db = (string) get_post_meta( $unit_wordpress_id, 'unit_id', true );
		$floorplan_id_in_db = (string) get_post_meta( $unit_wordpress_id, 'floorplan_id', true );
		
		$found = false;
		
		foreach ( $units_data as $unit_from_api ) {
			if ( isset( $unit_from_api['UnitTypeID'] ) && isset( $unit_from_api['UnitID'] ) ) {
				// Construct the expected unit_id and floorplan_id from API data
				$expected_unit_id = $args['property_id'] . '-' . $unit_from_api['UnitTypeID'] . '-' . $unit_from_api['UnitID'];
				$expected_floorplan_id = $args['property_id'] . '-' . $unit_from_api['UnitTypeID'];
				
				if ( $expected_unit_id === $unit_id_in_db && $expected_floorplan_id === $floorplan_id_in_db ) {
					$found = true;
					break;
				}
			}
		}
		
		// If not found, delete the unit from the database.
		if ( ! $found ) {
			wp_delete_post( $unit_wordpress_id, true );
		}
	}
}
