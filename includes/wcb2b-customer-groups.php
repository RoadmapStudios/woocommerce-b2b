<?php

/**
 * WooCommerce B2B customer groups
 *
 * A customer has one primary group (user meta wcb2b_group) and any number of
 * additional groups (user meta wcb2b_additional_groups, one row per group).
 * The group with the highest priority (group post menu_order) applies,
 * ties go to the lowest group ID.
 *
 * @version 4.3.0
 */

defined( 'ABSPATH' ) || exit;

if ( ! function_exists( 'wcb2b_is_group' ) ) {

    /**
     * Whether an ID belongs to an existing B2B group
     *
     * @param mixed $group_id Group ID
     * @return bool
     */
    function wcb2b_is_group( $group_id ) {
        $group_id = (int) $group_id;
        return $group_id > 0 && 'wcb2b_group' === get_post_type( $group_id );
    }

}

if ( ! function_exists( 'wcb2b_get_group_priority' ) ) {

    /**
     * Group priority, higher wins
     *
     * @param int $group_id Group ID
     * @return int
     */
    function wcb2b_get_group_priority( $group_id ) {
        return (int) get_post_field( 'menu_order', $group_id );
    }

}

if ( ! function_exists( 'wcb2b_get_additional_groups' ) ) {

    /**
     * Additional groups of a customer that still exist, in stored order
     *
     * @param int $user_id User ID
     * @return int[]
     */
    function wcb2b_get_additional_groups( $user_id ) {
        $group_ids = array_map( 'intval', (array) get_user_meta( $user_id, 'wcb2b_additional_groups', false ) );
        return array_values( array_unique( array_filter( $group_ids, 'wcb2b_is_group' ) ) );
    }

}

if ( ! function_exists( 'wcb2b_set_additional_groups' ) ) {

    /**
     * Replace the additional groups of a customer
     *
     * Keeps only existing groups, once each, and never the primary group
     *
     * @param int $user_id User ID
     * @param array $group_ids Group IDs
     * @return int[] The group IDs stored
     */
    function wcb2b_set_additional_groups( $user_id, array $group_ids ) {
        $primary_id = (int) get_user_meta( $user_id, 'wcb2b_group', true );
        $group_ids  = array_unique( array_filter( array_map( 'intval', $group_ids ), 'wcb2b_is_group' ) );
        $group_ids  = array_values( array_diff( $group_ids, array( $primary_id ) ) );

        delete_user_meta( $user_id, 'wcb2b_additional_groups' );
        foreach ( $group_ids as $group_id ) {
            add_user_meta( $user_id, 'wcb2b_additional_groups', $group_id, false );
        }
        return $group_ids;
    }

}

if ( ! function_exists( 'wcb2b_resolve_group' ) ) {

    /**
     * Pick the group that applies among several candidates
     *
     * @param array $candidate_ids Group IDs
     * @param int $user_id User ID
     * @return int
     */
    function wcb2b_resolve_group( array $candidate_ids, $user_id ) {
        $candidate_ids = array_values( array_unique( array_map( 'intval', $candidate_ids ) ) );
        $ranked = $candidate_ids;
        usort( $ranked, function( $a, $b ) {
            $priority = wcb2b_get_group_priority( $b ) - wcb2b_get_group_priority( $a );
            return 0 !== $priority ? $priority : $a - $b;
        } );
        $group_id = $ranked[0];
        if ( count( $candidate_ids ) > 1 ) {
            $group_id = (int) apply_filters( 'wcb2b_resolve_customer_group', $group_id, $candidate_ids, (int) $user_id );
        }
        return $group_id;
    }

}

if ( ! function_exists( 'wcb2b_remove_group_from_customers' ) ) {

    /**
     * Remove a group from every customer's additional groups
     *
     * @param int $group_id Group ID
     * @return bool
     */
    function wcb2b_remove_group_from_customers( $group_id ) {
        return delete_metadata( 'user', 0, 'wcb2b_additional_groups', (int) $group_id, true );
    }

}
