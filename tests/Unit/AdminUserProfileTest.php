<?php

use Brain\Monkey\Functions;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class AdminUserProfileTest extends WCB2B_TestCase {

    use WCB2B_Customer_Groups_Fixture;

    /** @var WCB2B_Admin_Users */
    private $admin;

    /** @var bool */
    private $can_edit_users = false;

    protected function setUp(): void {
        parent::setUp();
        require_once self::package_dir() . 'includes/wcb2b-functions.php';
        require_once self::package_dir() . 'includes/wcb2b-customer-groups.php';
        $this->stub_customer_groups();
        Functions\when( 'current_user_can' )->alias( function () {
            return $this->can_edit_users;
        } );
        Functions\when( 'wp_unslash' )->returnArg();
        Functions\when( 'wc_delete_product_transients' )->justReturn( null );
        $this->user_meta[7]['wcb2b_status'] = 1;
        $_POST = array(
            'wcb2b_unpaid_limit'      => '0',
            'wcb2b_group'             => '10',
            'wcb2b_additional_groups' => array( '40' ),
            'wcb2b_status'            => '1'
        );
        $this->admin = require self::package_dir() . 'includes/classes/class-wcb2b-admin-users.php';
    }

    public function test_customer_cannot_change_own_b2b_fields() {
        $this->admin->user_profile_update( 7 );

        $this->assertArrayNotHasKey( 'wcb2b_group', $this->user_meta[7] );
        $this->assertArrayNotHasKey( 'wcb2b_unpaid_limit', $this->user_meta[7] );
        $this->assertSame( array(), $this->additional_rows( 7 ) );
    }

    public function test_user_editor_saves_groups() {
        $this->can_edit_users = true;

        $this->admin->user_profile_update( 7 );

        $this->assertSame( 10, $this->user_meta[7]['wcb2b_group'] );
        $this->assertSame( array( 40 ), $this->additional_rows( 7 ) );
    }
}
