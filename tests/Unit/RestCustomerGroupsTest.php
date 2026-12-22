<?php

use Brain\Monkey\Functions;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RestCustomerGroupsTest extends WCB2B_TestCase {

    use WCB2B_Customer_Groups_Fixture;

    /** @var WCB2B_Rest_Controller */
    private $controller;

    protected function setUp(): void {
        parent::setUp();
        require_once self::package_dir() . 'includes/wcb2b-functions.php';
        require_once self::package_dir() . 'includes/wcb2b-customer-groups.php';
        $this->stub_customer_groups();
        Functions\when( 'get_post' )->alias( function ( $id ) {
            $id = (int) $id;
            return isset( $this->groups[ $id ] ) ? (object) array( 'ID' => $id, 'post_title' => 'Group ' . $id, 'menu_order' => $this->groups[ $id ] ) : null;
        } );
        Functions\when( 'get_post_meta' )->justReturn( '5' );
        $this->controller = require self::package_dir() . 'includes/classes/class-wcb2b-rest_api.php';
    }

    private function customer_response( $user_id ) {
        $response = new stdClass();
        $response->data = array( 'billing' => array() );
        return $this->controller->add_customer_meta( $response, (object) array( 'ID' => $user_id ) )->data;
    }

    public function test_registers_three_customer_fields_before_wc_routes() {
        $fields = array();
        Functions\when( 'register_rest_field' )->alias( function ( $type, $name ) use ( &$fields ) {
            $fields[] = $type . ':' . $name;
        } );

        $this->controller->register_customer_group_fields();

        $this->assertSame( array( 'customer:wcb2b_group', 'customer:wcb2b_additional_groups', 'customer:wcb2b_active_group' ), $fields );
        $this->assertTrue( has_action( 'rest_api_init', array( $this->controller, 'register_customer_group_fields' ), 5 ) );
    }

    public function test_validate_rejects_unknown_group() {
        $error = $this->controller->validate_customer_additional_groups( array( 20, 55 ), null, 'wcb2b_additional_groups' );

        $this->assertInstanceOf( WP_Error::class, $error );
        $this->assertSame( 'wcb2b_rest_invalid_group', $error->get_error_code() );
        $this->assertSame( 400, $error->get_error_data()['status'] );
    }

    public function test_validate_accepts_zero_primary() {
        $this->assertTrue( $this->controller->validate_customer_group( 0, null, 'wcb2b_group' ) );
    }

    public function test_validate_refuses_non_customer_before_writing() {
        $error = $this->controller->validate_customer_additional_groups( array( 20 ), array( 'id' => 8 ), 'wcb2b_additional_groups' );

        $this->assertInstanceOf( WP_Error::class, $error );
        $this->assertSame( 'wcb2b_rest_not_customer', $error->get_error_code() );
        $this->assertSame( 400, $error->get_error_data()['status'] );
    }

    public function test_update_callback_revalidates_and_writes_nothing() {
        $this->set_additional_rows( 7, array( 20 ) );

        $result = $this->controller->update_customer_additional_groups( array( 55 ), new WP_User( 7 ) );

        $this->assertInstanceOf( WP_Error::class, $result );
        $this->assertSame( array( 20 ), $this->additional_rows( 7 ) );
    }

    public function test_update_refuses_non_customer() {
        $result = $this->controller->update_customer_group( 10, new WP_User( 8 ) );

        $this->assertInstanceOf( WP_Error::class, $result );
        $this->assertSame( 'wcb2b_rest_not_customer', $result->get_error_code() );
    }

    public function test_rest_primary_and_additional_in_one_request() {
        $this->set_additional_rows( 7, array( 20 ) );
        $user = new WP_User( 7 );

        $this->assertTrue( $this->controller->update_customer_group( 40, $user ) );
        $this->assertTrue( $this->controller->update_customer_additional_groups( array( 40, 20 ), $user ) );

        $this->assertSame( 40, $this->user_meta[7]['wcb2b_group'] );
        $this->assertSame( array( 20 ), $this->additional_rows( 7 ) );
    }

    public function test_customer_response_lists_groups() {
        $this->set_primary( 7, '10' );
        $this->set_additional_rows( 7, array( 30, 20 ) );

        $data = $this->customer_response( 7 );

        $this->assertSame( 10, $data['wcb2b_group']['id'] );
        $this->assertSame( array( 20, 30 ), array_column( $data['wcb2b_additional_groups'], 'id' ) );
        $this->assertSame( 5, $data['wcb2b_additional_groups'][0]['priority'] );
        $this->assertSame( 20, $data['wcb2b_active_group']['id'] );
    }

    public function test_customer_response_without_groups_keeps_shape() {
        $data = $this->customer_response( 7 );

        $this->assertSame( array(), $data['wcb2b_group'] );
        $this->assertSame( array(), $data['wcb2b_additional_groups'] );
        $this->assertSame( 99, $data['wcb2b_active_group']['id'] );
    }
}
