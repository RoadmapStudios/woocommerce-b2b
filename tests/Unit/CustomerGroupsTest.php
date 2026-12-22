<?php

use Brain\Monkey\Filters;
use Brain\Monkey\Functions;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class CustomerGroupsTest extends WCB2B_TestCase {

    use WCB2B_Customer_Groups_Fixture;

    protected function setUp(): void {
        parent::setUp();
        require_once self::package_dir() . 'includes/wcb2b-functions.php';
        require_once self::package_dir() . 'includes/wcb2b-customer-groups.php';
        $this->stub_customer_groups();
    }

    public function test_no_additional_groups_returns_primary_unchanged() {
        $this->set_primary( 7, '10' );

        $this->assertSame( '10', wcb2b_get_customer_group( 7 ) );
    }

    public function test_no_groups_returns_guest_group() {
        $this->assertSame( '99', wcb2b_get_customer_group( 7 ) );
    }

    public function test_non_customer_role_ignores_additional_groups() {
        $this->set_additional_rows( 8, array( 20 ) );

        $this->assertFalse( wcb2b_get_customer_group( 8 ) );
    }

    public function test_highest_priority_wins() {
        $this->set_primary( 7, '10' );
        $this->set_additional_rows( 7, array( 40 ) );

        $this->assertSame( '40', wcb2b_get_customer_group( 7 ) );
    }

    public function test_tie_goes_to_lowest_id() {
        $this->set_primary( 7, '30' );
        $this->set_additional_rows( 7, array( 20 ) );

        $this->assertSame( '20', wcb2b_get_customer_group( 7 ) );
    }

    public function test_deleted_primary_falls_through_to_additional() {
        $this->set_primary( 7, '55' );
        $this->set_additional_rows( 7, array( 10 ) );

        $this->assertSame( '10', wcb2b_get_customer_group( 7 ) );
    }

    public function test_nonexistent_additional_group_is_ignored() {
        $this->set_primary( 7, '10' );
        $this->set_additional_rows( 7, array( 77 ) );

        $this->assertSame( '10', wcb2b_get_customer_group( 7 ) );
        $this->assertSame( array(), wcb2b_get_additional_groups( 7 ) );
    }

    public function test_original_flag_returns_resolved_group_without_filter() {
        $this->set_primary( 7, '10' );
        $this->set_additional_rows( 7, array( 40 ) );
        Filters\expectApplied( 'wcb2b_get_customer_group' )->never();

        $this->assertSame( '40', wcb2b_get_customer_group( 7, true ) );
    }

    public function test_resolve_filter_can_override() {
        $this->set_primary( 7, '10' );
        $this->set_additional_rows( 7, array( 40 ) );
        Filters\expectApplied( 'wcb2b_resolve_customer_group' )->once()->with( 40, array( 10, 40 ), 7 )->andReturn( 10 );

        $this->assertSame( '10', wcb2b_get_customer_group( 7 ) );
    }

    public function test_guest_primary_never_outranks_an_additional_group() {
        // Guest group 99 and group 120 both have priority 0: the lower ID would win a tie
        $this->set_primary( 7, '99' );
        $this->set_additional_rows( 7, array( 120 ) );

        $this->assertSame( '120', wcb2b_get_customer_group( 7 ) );
    }

    public function test_resolve_filter_skipped_for_single_candidate() {
        Filters\expectApplied( 'wcb2b_resolve_customer_group' )->never();

        $this->assertSame( 20, wcb2b_resolve_group( array( 20 ), 7 ) );
    }

    public function test_set_additional_groups_normalizes_input() {
        $this->set_primary( 7, '10' );

        $this->assertSame( array( 20, 40 ), wcb2b_set_additional_groups( 7, array( '20', 20, '10', 40, 'x', 55 ) ) );
        $this->assertSame( array( 20, 40 ), $this->additional_rows( 7 ) );
    }

    public function test_set_additional_groups_empty_clears() {
        $this->set_additional_rows( 7, array( 20 ) );

        $this->assertSame( array(), wcb2b_set_additional_groups( 7, array() ) );
        $this->assertSame( array(), $this->additional_rows( 7 ) );
    }

    public function test_remove_group_from_customers() {
        Functions\expect( 'delete_metadata' )->once()->with( 'user', 0, 'wcb2b_additional_groups', 20, true )->andReturn( true );

        $this->assertTrue( wcb2b_remove_group_from_customers( 20 ) );
    }
}
