<?php

use Brain\Monkey\Functions;

/**
 * Shared fixture for customer group tests: a few groups with priorities and an in-memory user meta store
 */
trait WCB2B_Customer_Groups_Fixture {

    /**
     * Group ID => menu_order (priority). 99 is the guest group.
     *
     * @var array<int, int>
     */
    protected $groups = array( 10 => 0, 20 => 5, 30 => 5, 40 => 1, 99 => 0, 120 => 0 );

    /**
     * User ID => meta key => value. wcb2b_additional_groups holds a list of rows.
     *
     * @var array
     */
    protected $user_meta = array();

    protected function stub_customer_groups() {
        $this->options['wcb2b_guest_group'] = '99';
        WP_User::$roles_by_id = array( 7 => array( 'customer' ), 8 => array( 'shop_manager' ) );

        Functions\when( 'get_current_user_id' )->justReturn( 7 );
        Functions\when( 'get_post_type' )->alias( function ( $id ) {
            return isset( $this->groups[ (int) $id ] ) ? 'wcb2b_group' : false;
        } );
        Functions\when( 'get_post_status' )->alias( function ( $id ) {
            return isset( $this->groups[ (int) $id ] ) ? 'publish' : false;
        } );
        Functions\when( 'get_post_field' )->alias( function ( $field, $id ) {
            return isset( $this->groups[ (int) $id ] ) ? $this->groups[ (int) $id ] : '';
        } );
        Functions\when( 'get_the_author_meta' )->alias( function ( $key, $user_id ) {
            return isset( $this->user_meta[ $user_id ][ $key ] ) ? $this->user_meta[ $user_id ][ $key ] : '';
        } );
        Functions\when( 'get_user_meta' )->alias( function ( $user_id, $key, $single = false ) {
            $value = isset( $this->user_meta[ $user_id ][ $key ] ) ? $this->user_meta[ $user_id ][ $key ] : null;
            if ( $single ) {
                return null === $value ? '' : $value;
            }
            if ( null === $value ) {
                return array();
            }
            return array_map( 'strval', is_array( $value ) ? $value : array( $value ) );
        } );
        Functions\when( 'add_user_meta' )->alias( function ( $user_id, $key, $value ) {
            $this->user_meta[ $user_id ][ $key ][] = $value;
            return true;
        } );
        Functions\when( 'update_user_meta' )->alias( function ( $user_id, $key, $value ) {
            $this->user_meta[ $user_id ][ $key ] = $value;
            return true;
        } );
        Functions\when( 'delete_user_meta' )->alias( function ( $user_id, $key ) {
            unset( $this->user_meta[ $user_id ][ $key ] );
            return true;
        } );
    }

    protected function set_primary( $user_id, $group_id ) {
        $this->user_meta[ $user_id ]['wcb2b_group'] = $group_id;
    }

    protected function set_additional_rows( $user_id, array $group_ids ) {
        $this->user_meta[ $user_id ]['wcb2b_additional_groups'] = $group_ids;
    }

    protected function additional_rows( $user_id ) {
        $rows = isset( $this->user_meta[ $user_id ]['wcb2b_additional_groups'] ) ? $this->user_meta[ $user_id ]['wcb2b_additional_groups'] : array();
        return array_map( 'intval', $rows );
    }
}
