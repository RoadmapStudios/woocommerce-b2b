<?php

use Brain\Monkey\Functions;

/**
 * @runTestsInSeparateProcesses
 * @preserveGlobalState disabled
 */
class RestGroupPriorityTest extends WCB2B_TestCase {

    /** @var WCB2B_API_Groups */
    private $api;

    protected function setUp(): void {
        parent::setUp();
        defined( 'ARRAY_N' ) || define( 'ARRAY_N', 'ARRAY_N' );
        require_once self::package_dir() . 'includes/legacy/api/class-wcb2b-api-groups.php';
        Functions\when( 'get_post_meta' )->justReturn( '' );
        Functions\when( 'get_post_status' )->justReturn( 'publish' );
        Functions\when( 'get_post' )->alias( function ( $id ) {
            return (object) array( 'ID' => (int) $id, 'post_title' => 'Gold', 'menu_order' => 0 );
        } );
        $this->api = new WCB2B_API_Groups();
    }

    public function test_group_response_has_priority() {
        $group = $this->api->prepare_item_for_response( (object) array( 'ID' => 5, 'menu_order' => 4 ), null );

        $this->assertSame( 4, $group->priority );
    }

    public function test_create_passes_priority() {
        Functions\when( 'get_page_by_title' )->justReturn( null );
        Functions\expect( 'wp_insert_post' )->once()->with( Mockery::on( function ( $args ) {
            return 3 === $args['menu_order'];
        } ) )->andReturn( 5 );

        $this->api->create_item( array( 'name' => 'Gold', 'priority' => '3' ) );
    }

    public function test_update_sets_priority() {
        Functions\expect( 'wp_update_post' )->once()->with( array( 'ID' => 5, 'menu_order' => 2 ) )->andReturn( 5 );

        $this->api->update_item( array( 'id' => 5, 'priority' => 2 ) );
    }
}
