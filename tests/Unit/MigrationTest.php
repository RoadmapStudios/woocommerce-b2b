<?php

use Brain\Monkey\Functions;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class MigrationTest extends WCB2B_TestCase {

    use WCB2B_Customer_Groups_Fixture;

    /** @var int[] Users returned by the _wcb2b_mg_groups meta query */
    private $snippet_users = array( 7 );

    /** @var array<int, int> Group ID => menu_order written */
    private $priorities = array();

    protected function setUp(): void {
        parent::setUp();
        require_once self::package_dir() . 'includes/wcb2b-customer-groups.php';
        require_once self::package_dir() . 'includes/wcb2b-update-functions.php';
        $this->stub_customer_groups();
        Functions\when( 'get_users' )->alias( function () {
            return $this->snippet_users;
        } );
        Functions\when( 'wp_update_post' )->alias( function ( $post ) {
            $this->priorities[ $post['ID'] ] = $post['menu_order'];
            return $post['ID'];
        } );
    }

    public function test_copies_snippet_groups_without_primary() {
        $this->set_primary( 7, '10' );
        $this->user_meta[7]['_wcb2b_mg_groups'] = array( 10, 20, 55 );

        wcb2b_migrate_additional_groups_430();

        $this->assertSame( array( 20 ), $this->additional_rows( 7 ) );
    }

    public function test_second_run_adds_no_duplicates() {
        $this->set_primary( 7, '10' );
        $this->user_meta[7]['_wcb2b_mg_groups'] = array( 10, 20, 55 );

        wcb2b_migrate_additional_groups_430();
        wcb2b_migrate_additional_groups_430();

        $this->assertSame( array( 20 ), $this->additional_rows( 7 ) );
    }

    public function test_priority_list_becomes_menu_order() {
        $this->snippet_users = array();
        $this->options['_wcb2b_mg_priority'] = array( 30, 55, 10 );

        wcb2b_migrate_additional_groups_430();

        $this->assertSame( array( 30 => 2, 10 => 1 ), $this->priorities );
    }

    public function test_no_snippet_data_changes_nothing() {
        $this->snippet_users = array();

        $this->assertTrue( wcb2b_migrate_additional_groups_430() );
        $this->assertSame( array(), $this->priorities );
    }

    public function test_snippet_data_is_kept() {
        $this->user_meta[7]['_wcb2b_mg_groups'] = array( 20 );

        wcb2b_migrate_additional_groups_430();

        $this->assertSame( array( 20 ), $this->user_meta[7]['_wcb2b_mg_groups'] );
    }
}
