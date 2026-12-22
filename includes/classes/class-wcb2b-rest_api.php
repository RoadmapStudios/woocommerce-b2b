<?php

/**
 * WooCommerce B2B REST API support
 *
 * @version 4.3.0
 */

defined( 'ABSPATH' ) || exit;

/**
 * WCB2B_Rest_Controller Class
 */
class WCB2B_Rest_Controller {

    /**
     * Constructor
     */
    public function __construct() {
        $this->init_hooks();
    }

    /**
     * Init current class hooks
     */
    public function init_hooks() {
        add_action( 'rest_api_init', array( $this, 'add_group_controller' ), 10 );
        // Before WooCommerce registers its routes, so the fields' validation lands in the route args
        add_action( 'rest_api_init', array( $this, 'register_customer_group_fields' ), 5 );
        add_action( 'rest_api_init', array( $this, 'add_product_taxonomy_meta' ) );
        add_filter( 'woocommerce_rest_prepare_customer', array( $this, 'add_customer_meta' ), 90, 2 );
        add_filter( 'woocommerce_rest_prepare_shop_order_object', array( $this, 'add_order_meta' ), 90, 2 );
        add_filter( 'woocommerce_rest_prepare_product_object', array( $this, 'add_product_meta' ), 90, 2 );
        add_filter( 'woocommerce_rest_prepare_product_variation_object', array( $this, 'add_product_meta' ), 90, 2 );
        add_filter( 'woocommerce_rest_pre_insert_shop_order_object', array( $this, 'pre_insert_order' ), 10, 3 );
        add_filter( 'woocommerce_rest_pre_insert_product_object', array( $this, 'pre_insert_product' ), 10, 3 );
    }

    /**
     * Add new REST API class
     */
    public function add_group_controller() {
        include_once WCB2B_ABSPATH . 'includes/legacy/api/class-wcb2b-api-groups.php';
        $controller = new WCB2B_API_Groups();
        $controller->register_routes();
    }

    /**
     * Add support for term meta to REST API
     */
    public function add_product_taxonomy_meta() {
        register_rest_field( 'product_cat',
            'meta', array(
                'get_callback'    => function( $object, $field, $request ) {
                    return get_term_meta( $object['id'] );
                },
                'update_callback' => function( $values, $object, $field ) {
                    $result = true;
                    if ( is_array( $values ) ) {
                        foreach ( $values as $key => $value ) {
                            $result &= update_term_meta( $object->term_id, $key, $value );
                        }
                    }
                    return $result;
                },
                'schema'          => null,
            )
        );
        register_rest_field( 'product_brand',
            'meta', array(
                'get_callback'    => function( $object, $field, $request ) {
                    return get_term_meta( $object['id'] );
                },
                'update_callback' => function( $values, $object, $field ) {
                    $result = true;
                    if ( is_array( $values ) ) {
                        foreach ( $values as $key => $value ) {
                            $result &= update_term_meta( $object->term_id, $key, $value );
                        }
                    }
                    return $result;
                },
                'schema'          => null,
            )
        );
    }

    /**
     * Add customer fields to REST API
     *
     * @param object $response REST API response object
     * @param object $customer Current customer object
     * @return object
     */
    public function add_customer_meta( $response, $customer ) {
        // Invoice email
        $response->data['billing']['invoice_email'] = $response->data['wcb2b_invoice_email'] = get_user_meta( $customer->ID, 'billing_invoice_email', true );

        // VAT number
        $response->data['billing']['vat_number'] = $response->data['wcb2b_vat_number'] = get_user_meta( $customer->ID, 'billing_vat', true );

        // Business certificate
        $response->data['business_certificate'] = $response->data['wcb2b_business_certificate'] = get_user_meta( $customer->ID, 'business_certificate', true );

        // Status
        $response->data['wcb2b_status'] = (int)get_user_meta( $customer->ID, 'wcb2b_status', true );

        // Upnaid orders limit
        $response->data['wcb2b_unpaid_limit'] = (int)get_user_meta( $customer->ID, 'wcb2b_unpaid_limit', true );

        // Primary group
        $response->data['wcb2b_group'] = $this->group_summary( get_user_meta( $customer->ID, 'wcb2b_group', true ) );

        // Additional groups, highest priority first
        $additional = array();
        foreach ( wcb2b_get_additional_groups( $customer->ID ) as $group_id ) {
            if ( $summary = $this->group_summary( $group_id ) ) {
                $summary['priority'] = wcb2b_get_group_priority( $group_id );
                $additional[] = $summary;
            }
        }
        usort( $additional, function( $a, $b ) {
            return 0 !== $b['priority'] - $a['priority'] ? $b['priority'] - $a['priority'] : $a['id'] - $b['id'];
        } );
        $response->data['wcb2b_additional_groups'] = $additional;

        // Group that applies
        $active_group_id = wcb2b_get_customer_group( $customer->ID );
        $response->data['wcb2b_active_group'] = $active_group_id ? $this->group_summary( $active_group_id ) : array();

        return $response;
    }

    /**
     * Register writable customer group fields and their schema
     */
    public function register_customer_group_fields() {
        register_rest_field( 'customer', 'wcb2b_group', array(
            'update_callback' => array( $this, 'update_customer_group' ),
            'schema'          => array(
                'description' => __( 'Primary group. Write a group ID, 0 to clear. Read as id, name and discount.', 'woocommerce-b2b' ),
                'type'        => array( 'integer', 'object', 'array' ),
                'context'     => array( 'view', 'edit' ),
                'arg_options' => array(
                    'validate_callback' => array( $this, 'validate_customer_group' ),
                    'sanitize_callback' => array( $this, 'sanitize_customer_group' )
                )
            )
        ) );
        register_rest_field( 'customer', 'wcb2b_additional_groups', array(
            'update_callback' => array( $this, 'update_customer_additional_groups' ),
            'schema'          => array(
                'description' => __( 'Additional groups. Write a list of group IDs, which replaces the current list. Read as id, name, discount and priority.', 'woocommerce-b2b' ),
                'type'        => 'array',
                'items'       => array( 'type' => 'integer' ),
                'context'     => array( 'view', 'edit' ),
                'arg_options' => array(
                    'validate_callback' => array( $this, 'validate_customer_additional_groups' ),
                    'sanitize_callback' => array( $this, 'sanitize_customer_additional_groups' )
                )
            )
        ) );
        register_rest_field( 'customer', 'wcb2b_active_group', array(
            'schema' => array(
                'description' => __( 'Group that applies to the customer: the one with the highest priority.', 'woocommerce-b2b' ),
                'type'        => array( 'object', 'array' ),
                'context'     => array( 'view', 'edit' ),
                'readonly'    => true
            )
        ) );
    }

    /**
     * Validate a primary group ID
     *
     * @param mixed $value Requested value
     * @param WP_REST_Request|null $request Current request
     * @param string $param Parameter name
     * @return true|WP_Error
     */
    public function validate_customer_group( $value, $request, $param ) {
        $value = $this->sanitize_customer_group( $value );
        if ( $this->is_non_customer_request( $request ) ) {
            // A client writing back what it read changes nothing
            return 0 === $value ? true : $this->not_customer_error();
        }
        if ( is_numeric( $value ) && ( 0 === (int) $value || wcb2b_is_group( $value ) ) ) {
            return true;
        }
        return $this->invalid_group_error( array( $value ) );
    }

    /**
     * Validate a list of additional group IDs
     *
     * @param mixed $value Requested value
     * @param WP_REST_Request|null $request Current request
     * @param string $param Parameter name
     * @return true|WP_Error
     */
    public function validate_customer_additional_groups( $value, $request, $param ) {
        $value = $this->sanitize_customer_additional_groups( $value );
        if ( $this->is_non_customer_request( $request ) ) {
            // A client writing back what it read changes nothing
            return array() === $value ? true : $this->not_customer_error();
        }
        if ( ! is_array( $value ) ) {
            return $this->invalid_group_error( array( $value ) );
        }
        $invalid = array_filter( $value, function( $group_id ) {
            return ! is_numeric( $group_id ) || ! wcb2b_is_group( $group_id );
        } );
        return empty( $invalid ) ? true : $this->invalid_group_error( $invalid );
    }

    /**
     * Accept a group as written (ID) or as read (id, name, discount), an empty read as 0
     *
     * @param mixed $value Requested value
     * @return mixed Group ID, or the value unchanged when it has no recognizable shape
     */
    public function sanitize_customer_group( $value ) {
        if ( is_object( $value ) ) {
            $value = (array) $value;
        }
        if ( is_array( $value ) ) {
            if ( isset( $value['id'] ) ) {
                $value = $value['id'];
            } elseif ( empty( $value ) ) {
                return 0;
            }
        }
        return is_numeric( $value ) ? (int) $value : $value;
    }

    /**
     * Accept additional groups as written (IDs) or as read (id, name, discount, priority)
     *
     * @param mixed $value Requested value
     * @return mixed Group IDs, or the value unchanged when it is not a list
     */
    public function sanitize_customer_additional_groups( $value ) {
        if ( ! is_array( $value ) ) {
            return $value;
        }
        return array_map( function( $group ) {
            if ( is_object( $group ) ) {
                $group = (array) $group;
            }
            if ( is_array( $group ) && isset( $group['id'] ) ) {
                $group = $group['id'];
            }
            return is_numeric( $group ) ? (int) $group : $group;
        }, array_values( $value ) );
    }

    /**
     * Validate a group field and its sibling field of the same request
     *
     * Batch requests skip argument validation, so update callbacks check both fields before writing either
     *
     * @param string $field Field being written
     * @param mixed $value Its value
     * @param WP_REST_Request|array|null $request Current request
     * @return true|WP_Error
     */
    private function validate_group_fields( $field, $value, $request ) {
        $fields = array(
            'wcb2b_group'             => 'validate_customer_group',
            'wcb2b_additional_groups' => 'validate_customer_additional_groups'
        );
        foreach ( $fields as $name => $validator ) {
            if ( $name !== $field && ! isset( $request[ $name ] ) ) {
                continue;
            }
            $valid = $this->$validator( $name === $field ? $value : $request[ $name ], null, $name );
            if ( true !== $valid ) {
                return $valid;
            }
        }
        return true;
    }

    /**
     * Set the primary group of a customer
     *
     * @param mixed $value Group ID
     * @param WP_User $user Customer
     * @param string $field_name Field name
     * @param WP_REST_Request|array|null $request Current request
     * @return true|WP_Error
     */
    public function update_customer_group( $value, $user, $field_name = 'wcb2b_group', $request = null ) {
        $value = $this->sanitize_customer_group( $value );
        if ( ! wcb2b_has_role( $user->ID, 'customer' ) ) {
            return 0 === $value ? true : $this->not_customer_error();
        }
        $valid = $this->validate_group_fields( 'wcb2b_group', $value, $request );
        if ( true !== $valid ) {
            return $valid;
        }
        update_user_meta( $user->ID, 'wcb2b_group', $value );
        // The new primary group must not stay among the additional groups
        wcb2b_set_additional_groups( $user->ID, wcb2b_get_additional_groups( $user->ID ) );
        return true;
    }

    /**
     * Replace the additional groups of a customer
     *
     * @param mixed $value Group IDs
     * @param WP_User $user Customer
     * @param string $field_name Field name
     * @param WP_REST_Request|array|null $request Current request
     * @return true|WP_Error
     */
    public function update_customer_additional_groups( $value, $user, $field_name = 'wcb2b_additional_groups', $request = null ) {
        $value = $this->sanitize_customer_additional_groups( $value );
        if ( ! wcb2b_has_role( $user->ID, 'customer' ) ) {
            return array() === $value ? true : $this->not_customer_error();
        }
        $valid = $this->validate_group_fields( 'wcb2b_additional_groups', $value, $request );
        if ( true !== $valid ) {
            return $valid;
        }
        wcb2b_set_additional_groups( $user->ID, $value );
        return true;
    }

    /**
     * Group id, name and discount, or an empty array
     *
     * @param mixed $group_id Group ID
     * @return array
     */
    private function group_summary( $group_id ) {
        if ( ! $group_id || ! $group = get_post( $group_id ) ) {
            return array();
        }
        return array(
            'id'       => $group->ID,
            'name'     => $group->post_title,
            'discount' => get_post_meta( $group->ID, 'wcb2b_group_discount', true )
        );
    }

    /**
     * Whether a request updates an existing user who is not a customer
     *
     * WooCommerce ignores errors returned by field update callbacks, so this is checked while validating
     *
     * @param WP_REST_Request|array|null $request Current request
     * @return bool
     */
    private function is_non_customer_request( $request ) {
        return ! empty( $request['id'] ) && ! wcb2b_has_role( (int) $request['id'], 'customer' );
    }

    /**
     * Error for unknown group IDs
     *
     * @param array $group_ids Invalid values
     * @return WP_Error
     */
    private function invalid_group_error( array $group_ids ) {
        return new WP_Error( 'wcb2b_rest_invalid_group', sprintf( __( 'Invalid group ID: %s', 'woocommerce-b2b' ), implode( ', ', array_map( function( $value ) {
            return is_scalar( $value ) ? (string) $value : gettype( $value );
        }, $group_ids ) ) ), array( 'status' => 400 ) );
    }

    /**
     * Error for users without the customer role
     *
     * @return WP_Error
     */
    private function not_customer_error() {
        return new WP_Error( 'wcb2b_rest_not_customer', __( 'Groups can only be set on customers', 'woocommerce-b2b' ), array( 'status' => 400 ) );
    }

    /**
     * Add order fields to REST API
     *
     * @param object $response REST API response object
     * @param object $order Current order object
     * @return object
     */
    public function add_order_meta( $response, $order ) {
        // External invoice number
        $response->data['wcb2b_external_invoice_number'] = (int)$order->get_meta( '_wcb2b_external_invoice_number', true );
        // Group
        $response->data['wcb2b_group'] = (int)$order->get_meta( '_wcb2b_group', true );
        // Total weight
        $response->data['wcb2b_total_weight'] = (int)$order->get_meta( '_total_weight', true );
        return $response;
    }

    /**
     * Add product fields to REST API
     *
     * @param object $response REST API response object
     * @param object $product Current product object
     * @return object
     */
    public function add_product_meta( $response, $product ) {
        // Hidden prices
        $response->data['wcb2b_group_visibility'] = get_post_meta( $product->get_ID(), 'wcb2b_product_group_visibility' );

        // Group prices
        $response->data['wcb2b_group_prices'] = get_post_meta( $product->get_ID(), 'wcb2b_product_group_prices' );

        // Group tier prices
        $response->data['wcb2b_group_tier_prices'] = get_post_meta( $product->get_ID(), 'wcb2b_product_group_tier_prices' );

        // Barcode
        $response->data['wcb2b_barcode'] = get_post_meta( $product->get_ID(), 'wcb2b_barcode' );

        // Package quantity
        $response->data['wcb2b_package_quantity'] = get_post_meta( $product->get_ID(), 'wcb2b_product_group_packages' );

        // Minimum quantity
        $response->data['wcb2b_min_quantity'] = get_post_meta( $product->get_ID(), 'wcb2b_product_group_min' );

        // Maximum quantity
        $response->data['wcb2b_max_quantity'] = get_post_meta( $product->get_ID(), 'wcb2b_product_group_max' );

        // Hidden prices
        $response->data['wcb2b_group_hide_prices'] = get_post_meta( $product->get_ID(), 'wcb2b_product_group_hide_prices' );
        
        return $response;
    }

    /**
     * Prepare order meta
     *
     * @param object $order Current order object
     * @param object $response REST API response object
     * @param bool $creating If is creating a new object
     * @return object
     */
    public function pre_insert_order( $order, $request, $creating ) {
        if ( isset( $request['line_items'] ) ) {
            $products = array_unique( array_column( $request['line_items'], 'product_id' ) );
            $customer_id = $order->get_customer_id();
            if ( $customer_group_id = wcb2b_get_customer_group( $customer_id ) ) {
                if ( get_post_meta( $customer_group_id, 'wcb2b_group_tax_exemption', true ) ) {
                    $order->update_meta_data( 'is_vat_exempt', 'yes', true, 'edit' );
                }
            }
            foreach ( $order->get_items() as $item_id => $item ) {
                $product_id = $item->get_product_id();
                if ( $variation_id = $item->get_variation_id() ) {
                    $product_id = $variation_id;
                }
                if ( in_array( $product_id, $products ) ) {
                    $qty = $item->get_quantity();
                    $unit_price = $item->get_subtotal() / $qty;

                    $group_price = (float) wcb2b_get_group_price(
                        $unit_price,
                        $product_id,
                        'price',
                        $customer_id,
                        $qty
                    );
                    // Set prices
                    $item->set_subtotal( $group_price * $qty );
                    $item->set_total( $group_price * $qty );
                    // Make new taxes calculations
                    $item->calculate_taxes();
                }
            }
        }
        return $order;
    }

    /**
     * Prepare product meta
     *
     * @param object $product Current product object
     * @param object $response REST API response object
     * @param bool $creating If is creating a new object
     * @return object
     */
    public function pre_insert_product( $product, $request, $creating ) {
        if ( isset( $request['meta_data'] ) && is_array( $request['meta_data'] ) ) {
            $meta = array(
                'wcb2b_product_group_prices',
                'wcb2b_product_group_tier_prices',
                'wcb2b_product_group_packages',
                'wcb2b_product_group_min',
                'wcb2b_product_group_max'
            );
            foreach ( $request['meta_data'] as $meta_data ) {
                if ( in_array( $meta_data['key'], $meta ) ) {
                    $current_value = get_post_meta( $product->get_id(), $meta_data['key'], true );
                    if ( ! is_array( $current_value ) ) {
                        $current_value = array();
                    }
                    $product->update_meta_data( $meta_data['key'], array_replace_recursive(
                        $current_value,
                        $meta_data['value']
                    ), isset( $meta_data['id'] ) ? $meta_data['id'] : '' );
                }
            }
        }
        return $product;
    }

}

return new WCB2B_Rest_Controller();