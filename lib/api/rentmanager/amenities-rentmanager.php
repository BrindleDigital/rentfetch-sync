<?php
/** Rent Manager assignments arrive as a list of names, or are absent on older proxies. */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function rfs_rentmanager_amenity_names( $record ) {
	$values = $record['RentFetchAmenities'] ?? null;
	if ( ! is_array( $values ) || array_values( $values ) !== $values ) {
		return null;
	}

	$names = array();
	foreach ( $values as $value ) {
		$name = is_string( $value ) ? sanitize_text_field( $value ) : '';
		if ( '' === $name ) {
			return null;
		}
		$names[] = $name;
	}
	return array_values( array_unique( $names ) );
}

/**
 * A populated list owns the property's entire amenities taxonomy.
 * Return false on an incomplete write so the sync reports partial success.
 */
function rfs_rentmanager_sync_property_amenities( $post_id, $property ) {
	$names = rfs_rentmanager_amenity_names( $property );
	if ( ! $names ) {
		// Older proxies omit the field. Blank property lists keep existing assignments.
		return ! array_key_exists( 'RentFetchAmenities', $property ) || array() === $names;
	}
	if ( ! $post_id ) {
		return false;
	}

	$ids = array();
	foreach ( $names as $name ) {
		$term = term_exists( wp_slash( $name ), 'amenities' );
		if ( ! $term ) {
			$term = wp_insert_term( wp_slash( $name ), 'amenities' );
			// Property locks do not serialize creation of a term shared by two properties.
			if ( is_wp_error( $term ) && 'term_exists' === $term->get_error_code() ) {
				$term = term_exists( (int) $term->get_error_data(), 'amenities' );
			}
		}
		if ( is_wp_error( $term ) || empty( $term['term_id'] ) ) {
			return false;
		}
		$ids[] = (int) $term['term_id'];
	}

	$ids = array_unique( $ids );
	$current = wp_get_object_terms( $post_id, 'amenities', array( 'fields' => 'ids' ) );
	if ( is_wp_error( $current ) ) {
		return false;
	}

	// WordPress silently skips missing integer IDs during replacement. Append and
	// verify first so a skipped ID or failed relationship insert cannot erase the old list.
	$add = array_diff( $ids, $current );
	if ( $add ) {
		$result = wp_add_object_terms( $post_id, array_values( $add ), 'amenities' );
		$assigned = wp_get_object_terms( $post_id, 'amenities', array( 'fields' => 'ids' ) );
		if ( is_wp_error( $result ) || is_wp_error( $assigned ) || array_diff( $ids, $assigned ) ) {
			wp_remove_object_terms( $post_id, $add, 'amenities' );
			return false;
		}
	}

	$stale = array_diff( $current, $ids );
	if ( $stale ) {
		$result = wp_remove_object_terms( $post_id, array_map( 'intval', $stale ), 'amenities' );
		if ( is_wp_error( $result ) || ! $result ) {
			return false;
		}
		$remaining = wp_get_object_terms( $post_id, 'amenities', array( 'fields' => 'ids' ) );
		return ! is_wp_error( $remaining ) && ! array_diff( $remaining, $ids ) && ! array_diff( $ids, $remaining );
	}
	return true;
}
