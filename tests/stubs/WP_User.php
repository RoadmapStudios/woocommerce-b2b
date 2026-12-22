<?php

/**
 * Minimal WP_User: roles come from a static map keyed by user ID
 */
class WP_User {

    /** @var array<int, string[]> */
    public static $roles_by_id = array();

    /** @var int */
    public $ID;

    /** @var string[] */
    public $roles = array();

    public function __construct( $id = 0 ) {
        $this->ID    = (int) $id;
        $this->roles = isset( self::$roles_by_id[ $this->ID ] ) ? self::$roles_by_id[ $this->ID ] : array();
    }
}
