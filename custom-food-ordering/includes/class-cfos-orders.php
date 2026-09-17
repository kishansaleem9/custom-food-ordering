<?php
/**
 * Order model: validation, server-side price recalculation, persistence.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Creates and manages food_order posts. All monetary values — item prices,
 * delivery fees, and the total — are recalculated from stored settings and
 * meta; client-supplied amounts are never trusted.
 */
class CFOS_Orders {

	const STATUSES = array( 'pending', 'preparing', 'on_the_way', 'completed', 'cancelled' );

	const PAYMENT_STATUSES = array( 'cod', 'pending_verification', 'unpaid', 'paid' );

	/**
	 * No hooks needed; this is a service class.
	 */
	public function init() {}

	/**
	 * Enabled payment methods with customer-facing details.
	 *
	 * @return array<string,array{label:string,requires_tid:bool,details:array<int,string>,instructions:string}>
	 */
	public static function payment_methods() {
		$settings = CFOS_Loader::get_payment_settings();
		$methods  = array();

		if ( ! empty( $settings['cod']['enabled'] ) ) {
			$methods['cod'] = array(
				'label'        => __( 'Cash on Delivery', 'custom-food-ordering' ),
				'type'         => 'cod',
				'requires_tid' => false,
				'details'      => array(),
				'instructions' => $settings['cod']['instructions'],
			);
		}

		if ( ! empty( $settings['easypaisa']['enabled'] ) ) {
			$methods['easypaisa'] = array(
				'label'        => __( 'EasyPaisa', 'custom-food-ordering' ),
				'type'         => 'manual',
				'requires_tid' => true,
				'details'      => array_filter(
					array(
						$settings['easypaisa']['title'] ? __( 'Account Title:', 'custom-food-ordering' ) . ' ' . $settings['easypaisa']['title'] : '',
						$settings['easypaisa']['number'] ? __( 'EasyPaisa Number:', 'custom-food-ordering' ) . ' ' . $settings['easypaisa']['number'] : '',
					)
				),
				'instructions' => $settings['easypaisa']['instructions'],
			);
		}

		if ( ! empty( $settings['jazzcash']['enabled'] ) ) {
			$methods['jazzcash'] = array(
				'label'        => __( 'JazzCash', 'custom-food-ordering' ),
				'type'         => 'manual',
				'requires_tid' => true,
				'details'      => array_filter(
					array(
						$settings['jazzcash']['title'] ? __( 'Account Title:', 'custom-food-ordering' ) . ' ' . $settings['jazzcash']['title'] : '',
						$settings['jazzcash']['number'] ? __( 'JazzCash Number:', 'custom-food-ordering' ) . ' ' . $settings['jazzcash']['number'] : '',
					)
				),
				'instructions' => $settings['jazzcash']['instructions'],
			);
		}

		if ( ! empty( $settings['bank']['enabled'] ) ) {
			$methods['bank'] = array(
				'label'        => __( 'Bank Transfer', 'custom-food-ordering' ),
				'type'         => 'manual',
				'requires_tid' => true,
				'details'      => array_filter(
					array(
						$settings['bank']['bank_name'] ? __( 'Bank:', 'custom-food-ordering' ) . ' ' . $settings['bank']['bank_name'] : '',
						$settings['bank']['title'] ? __( 'Account Title:', 'custom-food-ordering' ) . ' ' . $settings['bank']['title'] : '',
						$settings['bank']['iban'] ? __( 'IBAN / Account #:', 'custom-food-ordering' ) . ' ' . $settings['bank']['iban'] : '',
					)
				),
				'instructions' => $settings['bank']['instructions'],
			);
		}

		/**
		 * Filter the available payment methods. Third-party gateways may add
		 * entries: slug => {label, requires_tid, details[], instructions}.
		 *
		 * @param array $methods Payment methods.
		 */
		return apply_filters( 'cfos_payment_methods', $methods );
	}

	/**
	 * Enabled order types.
	 *
	 * @return string[] Subset of ['delivery','pickup'].
	 */
	public static function order_types() {
		$settings = CFOS_Loader::get_delivery_settings();
		$types    = array();
		if ( ! empty( $settings['delivery_enabled'] ) ) {
			$types[] = 'delivery';
		}
		if ( ! empty( $settings['pickup_enabled'] ) ) {
			$types[] = 'pickup';
		}
		return $types;
	}

	/**
	 * Resolve the delivery fee for a request.
	 *
	 * @param array $input Unslashed request data (reads delivery_zone).
	 * @return array{fee:float,zone:string}|WP_Error
	 */
	public static function resolve_delivery_fee( array $input ) {
		$settings = CFOS_Loader::get_delivery_settings();

		if ( 'zones' === $settings['fee_mode'] && ! empty( $settings['zones'] ) ) {
			if ( ! isset( $input['delivery_zone'] ) || '' === $input['delivery_zone'] ) {
				return new WP_Error( 'cfos_no_zone', __( 'Please select your delivery zone.', 'custom-food-ordering' ) );
			}
			$index = absint( $input['delivery_zone'] );
			if ( ! isset( $settings['zones'][ $index ] ) ) {
				return new WP_Error( 'cfos_bad_zone', __( 'Invalid delivery zone.', 'custom-food-ordering' ) );
			}
			$zone = $settings['zones'][ $index ];
			return array(
				'fee'  => round( max( 0, (float) $zone['fee'] ), 2 ),
				'zone' => sanitize_text_field( $zone['name'] ),
			);
		}

		return array(
			'fee'  => round( max( 0, (float) $settings['flat_fee'] ), 2 ),
			'zone' => '',
		);
	}

	/**
	 * Validate raw (already unslashed) order input and build a clean order array.
	 *
	 * @param array $input Unslashed request data.
	 * @return array|WP_Error Clean order data or error.
	 */
	public static function validate( array $input ) {
		$name = isset( $input['customer_name'] ) ? sanitize_text_field( $input['customer_name'] ) : '';
		if ( '' === $name || strlen( $name ) > 100 ) {
			return new WP_Error( 'cfos_invalid_name', __( 'Please provide your name.', 'custom-food-ordering' ) );
		}

		$phone = isset( $input['customer_phone'] ) ? sanitize_text_field( $input['customer_phone'] ) : '';
		if ( ! preg_match( '/^\+?[0-9\s\-\(\)]{6,20}$/', $phone ) ) {
			return new WP_Error( 'cfos_invalid_phone', __( 'Please provide a valid phone number.', 'custom-food-ordering' ) );
		}

		$order_type = isset( $input['order_type'] ) ? sanitize_key( $input['order_type'] ) : '';
		if ( ! in_array( $order_type, self::order_types(), true ) ) {
			return new WP_Error( 'cfos_invalid_type', __( 'This order type is not available.', 'custom-food-ordering' ) );
		}

		$address = isset( $input['customer_address'] ) ? sanitize_textarea_field( $input['customer_address'] ) : '';
		if ( 'delivery' === $order_type && '' === $address ) {
			return new WP_Error( 'cfos_invalid_address', __( 'A delivery address is required.', 'custom-food-ordering' ) );
		}

		$methods = self::payment_methods();
		$payment = isset( $input['payment_method'] ) ? sanitize_key( $input['payment_method'] ) : '';
		if ( ! array_key_exists( $payment, $methods ) ) {
			return new WP_Error( 'cfos_invalid_payment', __( 'Invalid payment method.', 'custom-food-ordering' ) );
		}

		// Manual gateways (EasyPaisa / JazzCash / Bank) require a transaction reference.
		$transaction_id = isset( $input['transaction_id'] ) ? sanitize_text_field( $input['transaction_id'] ) : '';
		if ( ! empty( $methods[ $payment ]['requires_tid'] ) ) {
			if ( strlen( $transaction_id ) < 4 || strlen( $transaction_id ) > 60 ) {
				return new WP_Error(
					'cfos_missing_tid',
					__( 'Please enter the Transaction ID (TID) from your payment.', 'custom-food-ordering' )
				);
			}
		}

		$items = self::validate_items( isset( $input['items'] ) ? $input['items'] : null );
		if ( is_wp_error( $items ) ) {
			return $items;
		}

		$subtotal = 0.0;
		foreach ( $items as $line ) {
			$subtotal += $line['line_total'];
		}
		$subtotal = round( $subtotal, 2 );

		$delivery = CFOS_Loader::get_delivery_settings();
		$min      = round( max( 0, (float) $delivery['min_order'] ), 2 );
		if ( $min > 0 && $subtotal < $min ) {
			return new WP_Error(
				'cfos_below_minimum',
				sprintf(
					/* translators: %s: formatted minimum order amount. */
					__( 'The minimum order amount is %s.', 'custom-food-ordering' ),
					CFOS_Loader::get_settings()['currency'] . number_format_i18n( $min, 2 )
				)
			);
		}

		$delivery_fee = 0.0;
		$zone_name    = '';
		if ( 'delivery' === $order_type ) {
			$resolved = self::resolve_delivery_fee( $input );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$delivery_fee = $resolved['fee'];
			$zone_name    = $resolved['zone'];
		}

		$payment_type = isset( $methods[ $payment ]['type'] ) ? $methods[ $payment ]['type'] : 'manual';

		return array(
			'customer_name'    => $name,
			'customer_phone'   => $phone,
			'customer_address' => $address,
			'order_type'       => $order_type,
			'payment_method'   => $payment,
			'payment_type'     => $payment_type,
			'transaction_id'   => $transaction_id,
			'delivery_zone'    => $zone_name,
			'delivery_fee'     => $delivery_fee,
			'items'            => $items,
			'subtotal'         => $subtotal,
			'total'            => round( $subtotal + $delivery_fee, 2 ),
			'status'           => 'pending',
		);
	}

	/**
	 * Validate cart line items against the database; recalculate every price.
	 *
	 * Expected shape: [{id, qty, modifiers:[{group, option}]}], where group/option
	 * index into the item's modifier config from CFOS_CPT::get_modifier_config().
	 *
	 * @param mixed $raw_items Items from the request (JSON string or array).
	 * @return array|WP_Error
	 */
	public static function validate_items( $raw_items ) {
		if ( is_string( $raw_items ) ) {
			$raw_items = json_decode( $raw_items, true );
		}
		if ( ! is_array( $raw_items ) || empty( $raw_items ) || count( $raw_items ) > 50 ) {
			return new WP_Error( 'cfos_empty_cart', __( 'Your cart is empty or invalid.', 'custom-food-ordering' ) );
		}

		$items = array();
		foreach ( $raw_items as $raw ) {
			if ( ! is_array( $raw ) || empty( $raw['id'] ) ) {
				return new WP_Error( 'cfos_bad_item', __( 'Invalid cart item.', 'custom-food-ordering' ) );
			}

			$item_id = absint( $raw['id'] );
			$post    = get_post( $item_id );
			if ( ! $post || 'food_item' !== $post->post_type || 'publish' !== $post->post_status ) {
				return new WP_Error( 'cfos_unknown_item', __( 'An item in your cart is no longer available.', 'custom-food-ordering' ) );
			}

			$qty = isset( $raw['qty'] ) ? absint( $raw['qty'] ) : 1;
			if ( $qty < 1 || $qty > 99 ) {
				return new WP_Error( 'cfos_bad_qty', __( 'Invalid quantity.', 'custom-food-ordering' ) );
			}

			$pricing    = CFOS_CPT::get_item_price( $item_id );
			$base_price = $pricing['effective'];
			$config     = CFOS_CPT::get_modifier_config( $item_id );

			$chosen     = array();
			$mods_price = 0.0;
			if ( ! empty( $raw['modifiers'] ) && is_array( $raw['modifiers'] ) ) {
				foreach ( $raw['modifiers'] as $sel ) {
					if ( ! is_array( $sel ) || ! isset( $sel['group'], $sel['option'] ) ) {
						return new WP_Error( 'cfos_bad_modifier', __( 'Invalid item options.', 'custom-food-ordering' ) );
					}
					$g = absint( $sel['group'] );
					$o = absint( $sel['option'] );
					// Reject selections that don't exist in the stored config.
					if ( ! isset( $config[ $g ]['options'][ $o ] ) ) {
						return new WP_Error( 'cfos_bad_modifier', __( 'Invalid item options.', 'custom-food-ordering' ) );
					}
					$option      = $config[ $g ]['options'][ $o ];
					$mods_price += (float) $option['price'];
					$chosen[]    = array(
						'group'  => sanitize_text_field( $config[ $g ]['label'] ),
						'option' => sanitize_text_field( $option['name'] ),
						'price'  => round( (float) $option['price'], 2 ),
					);
				}
			}

			// Enforce required modifier groups (legacy configs may set required).
			foreach ( $config as $g_index => $group ) {
				if ( ! empty( $group['required'] ) ) {
					$satisfied = false;
					if ( ! empty( $raw['modifiers'] ) && is_array( $raw['modifiers'] ) ) {
						foreach ( $raw['modifiers'] as $sel ) {
							if ( is_array( $sel ) && isset( $sel['group'] ) && absint( $sel['group'] ) === $g_index ) {
								$satisfied = true;
								break;
							}
						}
					}
					if ( ! $satisfied ) {
						return new WP_Error(
							'cfos_missing_modifier',
							sprintf(
								/* translators: 1: item name, 2: modifier group label. */
								__( '%1$s requires a selection for "%2$s".', 'custom-food-ordering' ),
								$post->post_title,
								$group['label']
							)
						);
					}
				}
			}

			$unit_price = round( $base_price + $mods_price, 2 );
			$items[]    = array(
				'id'         => $item_id,
				'name'       => sanitize_text_field( $post->post_title ),
				'qty'        => $qty,
				'unit_price' => $unit_price,
				'modifiers'  => $chosen,
				'line_total' => round( $unit_price * $qty, 2 ),
			);
		}

		return $items;
	}

	/**
	 * Persist a validated order as a food_order post.
	 *
	 * @param array $order Clean order data from self::validate().
	 * @return int|WP_Error New order ID.
	 */
	public static function create( array $order ) {
		$order_id = wp_insert_post(
			array(
				'post_type'   => 'food_order',
				'post_status' => 'publish',
				'post_title'  => 'Order', // Placeholder; renamed with the real ID below.
			),
			true
		);
		if ( is_wp_error( $order_id ) ) {
			return $order_id;
		}

		wp_update_post(
			array(
				'ID'         => $order_id,
				/* translators: 1: order ID, 2: customer name. */
				'post_title' => sprintf( __( 'Order #%1$d — %2$s', 'custom-food-ordering' ), $order_id, $order['customer_name'] ),
			)
		);

		update_post_meta( $order_id, '_cfos_customer_name', $order['customer_name'] );
		update_post_meta( $order_id, '_cfos_customer_phone', $order['customer_phone'] );
		update_post_meta( $order_id, '_cfos_customer_address', $order['customer_address'] );
		update_post_meta( $order_id, '_cfos_order_type', $order['order_type'] );
		update_post_meta( $order_id, '_cfos_payment_method', $order['payment_method'] );
		update_post_meta( $order_id, '_cfos_transaction_id', $order['transaction_id'] );
		update_post_meta( $order_id, '_cfos_delivery_zone', $order['delivery_zone'] );
		update_post_meta( $order_id, '_cfos_delivery_fee', $order['delivery_fee'] );
		update_post_meta( $order_id, '_cfos_items', $order['items'] );
		update_post_meta( $order_id, '_cfos_subtotal', $order['subtotal'] );
		update_post_meta( $order_id, '_cfos_total', $order['total'] );
		update_post_meta( $order_id, '_cfos_status', 'pending' );

		// Initial payment status follows the method type: gateway payments
		// stay unpaid until the callback confirms; manual transfers need
		// verification; COD is collected on delivery.
		switch ( $order['payment_type'] ) {
			case 'online':
				$payment_status = 'unpaid';
				break;
			case 'cod':
				$payment_status = 'cod';
				break;
			default:
				$payment_status = 'pending_verification';
		}
		update_post_meta( $order_id, '_cfos_payment_status', $payment_status );

		// Status timeline starts at pending.
		update_post_meta(
			$order_id,
			'_cfos_status_log',
			array(
				array(
					'status' => 'pending',
					'time'   => time(),
				),
			)
		);

		// ETA: slowest item's prep time (with a configurable floor), plus a
		// delivery buffer for delivery orders. Kitchen can override later.
		$delivery_settings = CFOS_Loader::get_delivery_settings();
		$max_prep          = 0;
		foreach ( $order['items'] as $line ) {
			$max_prep = max( $max_prep, (int) get_post_meta( $line['id'], CFOS_CPT::META_PREP_TIME, true ) );
		}
		$eta = max( $max_prep, (int) $delivery_settings['default_prep_time'] );
		if ( 'delivery' === $order['order_type'] ) {
			$eta += (int) $delivery_settings['delivery_buffer'];
		}
		update_post_meta( $order_id, '_cfos_eta_minutes', max( 5, $eta ) );

		return $order_id;
	}

	/**
	 * Override an order's estimated time (kitchen control).
	 *
	 * @param int $order_id Order ID.
	 * @param int $minutes  New ETA in minutes (5–240).
	 * @return int|WP_Error The stored ETA.
	 */
	public static function update_eta( $order_id, $minutes ) {
		$post = get_post( $order_id );
		if ( ! $post || 'food_order' !== $post->post_type ) {
			return new WP_Error( 'cfos_not_found', __( 'Order not found.', 'custom-food-ordering' ) );
		}
		$minutes = min( 240, max( 5, (int) $minutes ) );
		update_post_meta( $order_id, '_cfos_eta_minutes', $minutes );
		return $minutes;
	}

	/**
	 * Update an order's payment status (whitelisted, manual or gateway-driven).
	 *
	 * @param int    $order_id Order ID.
	 * @param string $status   New payment status.
	 * @return true|WP_Error
	 */
	public static function update_payment_status( $order_id, $status ) {
		$post = get_post( $order_id );
		if ( ! $post || 'food_order' !== $post->post_type ) {
			return new WP_Error( 'cfos_not_found', __( 'Order not found.', 'custom-food-ordering' ) );
		}
		if ( ! in_array( $status, self::PAYMENT_STATUSES, true ) ) {
			return new WP_Error( 'cfos_bad_payment_status', __( 'Invalid payment status.', 'custom-food-ordering' ) );
		}
		$old = get_post_meta( $order_id, '_cfos_payment_status', true );
		update_post_meta( $order_id, '_cfos_payment_status', $status );

		/**
		 * Fires after an order's payment status changes.
		 *
		 * @param int    $order_id Order ID.
		 * @param string $status   New payment status.
		 * @param string $old      Previous payment status.
		 */
		do_action( 'cfos_payment_status_changed', $order_id, $status, $old );

		return true;
	}

	/**
	 * Update an order's status (whitelisted).
	 *
	 * @param int    $order_id Order ID.
	 * @param string $status   New status.
	 * @return true|WP_Error
	 */
	public static function update_status( $order_id, $status ) {
		$post = get_post( $order_id );
		if ( ! $post || 'food_order' !== $post->post_type ) {
			return new WP_Error( 'cfos_not_found', __( 'Order not found.', 'custom-food-ordering' ) );
		}
		if ( ! in_array( $status, self::STATUSES, true ) ) {
			return new WP_Error( 'cfos_bad_status', __( 'Invalid status.', 'custom-food-ordering' ) );
		}
		$old = get_post_meta( $order_id, '_cfos_status', true );
		update_post_meta( $order_id, '_cfos_status', $status );

		// Append to the customer-visible timeline.
		$log = get_post_meta( $order_id, '_cfos_status_log', true );
		$log = is_array( $log ) ? $log : array();
		$log[] = array(
			'status' => $status,
			'time'   => time(),
		);
		update_post_meta( $order_id, '_cfos_status_log', $log );

		/**
		 * Fires after an order status changes.
		 *
		 * @param int    $order_id Order ID.
		 * @param string $status   New status.
		 * @param string $old      Previous status.
		 */
		do_action( 'cfos_order_status_changed', $order_id, $status, $old );

		return true;
	}

	/**
	 * Shape an order for JSON output (admin polling / REST).
	 *
	 * @param int $order_id Order ID.
	 * @return array|null
	 */
	public static function to_array( $order_id ) {
		$post = get_post( $order_id );
		if ( ! $post || 'food_order' !== $post->post_type ) {
			return null;
		}
		$items = get_post_meta( $order_id, '_cfos_items', true );

		$screenshot_id  = (int) get_post_meta( $order_id, '_cfos_payment_screenshot', true );
		$screenshot     = $screenshot_id ? wp_get_attachment_image_url( $screenshot_id, 'thumbnail' ) : '';
		$screenshot_big = $screenshot_id ? wp_get_attachment_image_url( $screenshot_id, 'full' ) : '';

		return array(
			'id'             => (int) $order_id,
			'name'           => (string) get_post_meta( $order_id, '_cfos_customer_name', true ),
			'phone'          => (string) get_post_meta( $order_id, '_cfos_customer_phone', true ),
			'address'        => (string) get_post_meta( $order_id, '_cfos_customer_address', true ),
			'order_type'     => (string) get_post_meta( $order_id, '_cfos_order_type', true ),
			'payment'        => (string) get_post_meta( $order_id, '_cfos_payment_method', true ),
			'transaction_id' => (string) get_post_meta( $order_id, '_cfos_transaction_id', true ),
			'zone'           => (string) get_post_meta( $order_id, '_cfos_delivery_zone', true ),
			'delivery_fee'   => (float) get_post_meta( $order_id, '_cfos_delivery_fee', true ),
			'items'          => is_array( $items ) ? $items : array(),
			'subtotal'       => (float) get_post_meta( $order_id, '_cfos_subtotal', true ),
			'total'          => (float) get_post_meta( $order_id, '_cfos_total', true ),
			'status'         => (string) get_post_meta( $order_id, '_cfos_status', true ),
			'payment_status' => (string) get_post_meta( $order_id, '_cfos_payment_status', true ),
			'screenshot'     => $screenshot ? $screenshot : '',
			'screenshot_full' => $screenshot_big ? $screenshot_big : '',
			'status_log'     => is_array( get_post_meta( $order_id, '_cfos_status_log', true ) ) ? get_post_meta( $order_id, '_cfos_status_log', true ) : array(),
			'eta_minutes'    => (int) get_post_meta( $order_id, '_cfos_eta_minutes', true ),
			'created_ts'     => (int) get_post_time( 'U', true, $post ),
			'created'        => get_post_time( 'c', true, $post ),
		);
	}

	/**
	 * Query active kitchen orders (pending/preparing), newest first.
	 *
	 * @param int $after_id Only return orders with ID greater than this.
	 * @return array[] Arrays from self::to_array().
	 */
	public static function get_active_orders( $after_id = 0 ) {
		$query = new WP_Query(
			array(
				'post_type'      => 'food_order',
				'post_status'    => 'publish',
				'posts_per_page' => 50,
				'orderby'        => 'ID',
				'order'          => 'DESC',
				'no_found_rows'  => true,
				'fields'         => 'ids',
				'meta_query'     => array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
					array(
						'key'     => '_cfos_status',
						'value'   => array( 'pending', 'preparing', 'on_the_way' ),
						'compare' => 'IN',
					),
				),
			)
		);

		$orders = array();
		foreach ( $query->posts as $id ) {
			if ( $after_id && $id <= $after_id ) {
				continue;
			}
			$order = self::to_array( $id );
			if ( $order ) {
				$orders[] = $order;
			}
		}
		return $orders;
	}
}
