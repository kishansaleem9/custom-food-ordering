<?php
/**
 * AJAX endpoints: order placement (public) and kitchen operations (admin).
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * All state-changing requests are nonce-verified; admin actions additionally
 * require the edit_others_posts capability. Public order placement is
 * rate-limited per IP. Manual-payment orders may attach a screenshot; online
 * payments return a hosted-checkout redirect.
 */
class CFOS_Ajax {

	const RATE_LIMIT_MAX      = 5;
	const RATE_LIMIT_WINDOW   = 600;     // seconds.
	const SCREENSHOT_MAX_SIZE = 2097152; // 2 MB.

	/**
	 * Register AJAX hooks.
	 */
	public function init() {
		add_action( 'wp_ajax_cfos_place_order', array( $this, 'place_order' ) );
		add_action( 'wp_ajax_nopriv_cfos_place_order', array( $this, 'place_order' ) );

		add_action( 'wp_ajax_cfos_track_order', array( $this, 'track_order' ) );
		add_action( 'wp_ajax_nopriv_cfos_track_order', array( $this, 'track_order' ) );

		// Kitchen actions also register nopriv so the frontend Kitchen
		// Display page ([cfos_kitchen] + access key) works on tablets that
		// aren't logged in; verify_kitchen_access() gates every call.
		foreach ( array( 'cfos_kitchen_poll', 'cfos_update_order_status', 'cfos_update_payment_status', 'cfos_update_eta' ) as $kitchen_action ) {
			$method = str_replace( 'cfos_', '', $kitchen_action );
			add_action( 'wp_ajax_' . $kitchen_action, array( $this, $method ) );
			add_action( 'wp_ajax_nopriv_' . $kitchen_action, array( $this, $method ) );
		}
	}

	/**
	 * Kitchen endpoints accept either a capable logged-in user or the secret
	 * kitchen access key (for the frontend display page). Ends the request
	 * with a 403 when neither holds.
	 */
	private function verify_kitchen_access() {
		check_ajax_referer( 'cfos_admin_nonce', 'nonce' );

		if ( current_user_can( 'edit_others_posts' ) ) {
			return;
		}

		$stored = (string) CFOS_Loader::get_settings()['kitchen_key'];
		$sent   = isset( $_POST['kitchen_key'] ) ? sanitize_text_field( wp_unslash( $_POST['kitchen_key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- nonce verified above.
		if ( '' !== $stored && '' !== $sent && hash_equals( $stored, $sent ) ) {
			return;
		}

		wp_send_json_error( array( 'message' => __( 'Insufficient permissions.', 'custom-food-ordering' ) ), 403 );
	}

	/**
	 * Public order tracking: order ID + matching phone number required.
	 * Returns only customer-safe fields; a wrong pair gets a generic
	 * "not found" so order IDs can't be probed for other people's data.
	 */
	public function track_order() {
		check_ajax_referer( 'cfos_frontend_nonce', 'nonce' );

		// Separate, more generous limit than ordering: 30 lookups / 10 min.
		$limit_key = 'cfos_trl_' . md5( ( isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown' ) . wp_salt( 'nonce' ) );
		$lookups   = (int) get_transient( $limit_key );
		if ( $lookups >= 30 ) {
			wp_send_json_error( array( 'message' => __( 'Too many attempts. Please wait a few minutes.', 'custom-food-ordering' ) ), 429 );
		}
		set_transient( $limit_key, $lookups + 1, self::RATE_LIMIT_WINDOW );

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$phone    = isset( $_POST['phone'] ) ? preg_replace( '/[^0-9]/', '', (string) wp_unslash( $_POST['phone'] ) ) : '';

		$not_found = array( 'message' => __( 'No order found for that order number and phone.', 'custom-food-ordering' ) );

		$post = $order_id ? get_post( $order_id ) : null;
		if ( ! $post || 'food_order' !== $post->post_type || strlen( $phone ) < 6 ) {
			wp_send_json_error( $not_found, 404 );
		}

		$stored_phone = preg_replace( '/[^0-9]/', '', (string) get_post_meta( $order_id, '_cfos_customer_phone', true ) );
		if ( '' === $stored_phone || ! hash_equals( $stored_phone, $phone ) ) {
			wp_send_json_error( $not_found, 404 );
		}

		$order = CFOS_Orders::to_array( $order_id );

		$items = array();
		foreach ( $order['items'] as $line ) {
			$items[] = array(
				'name' => $line['name'],
				'qty'  => $line['qty'],
			);
		}

		wp_send_json_success(
			array(
				'order_id'    => $order['id'],
				'status'      => $order['status'],
				'order_type'  => $order['order_type'],
				'status_log'  => $order['status_log'],
				'eta_minutes' => $order['eta_minutes'],
				'created_ts'  => $order['created_ts'],
				'now_ts'      => time(),
				'total'       => $order['total'],
				'items'       => $items,
			)
		);
	}

	/**
	 * Kitchen ETA override (admin only).
	 */
	public function update_eta() {
		$this->verify_kitchen_access();

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$minutes  = isset( $_POST['minutes'] ) ? (int) $_POST['minutes'] : 0;

		$result = CFOS_Orders::update_eta( $order_id, $minutes );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success( array( 'order_id' => $order_id, 'eta_minutes' => $result ) );
	}

	/**
	 * Handle checkout: verify nonce, rate limit, validate, recalculate, save.
	 * Manual gateways may attach a payment screenshot; online gateways return
	 * a redirect the browser must follow to complete payment.
	 */
	public function place_order() {
		check_ajax_referer( 'cfos_frontend_nonce', 'nonce' );

		if ( $this->is_rate_limited() ) {
			wp_send_json_error(
				array( 'message' => __( 'Too many orders from your connection. Please wait a few minutes.', 'custom-food-ordering' ) ),
				429
			);
		}

		// phpcs:ignore WordPress.Security.NonceVerification.Missing -- verified via check_ajax_referer above.
		$input = wp_unslash( $_POST );

		$order = CFOS_Orders::validate( $input );
		if ( is_wp_error( $order ) ) {
			wp_send_json_error( array( 'message' => $order->get_error_message() ), 400 );
		}

		// Validate any screenshot BEFORE creating the order so a bad file is
		// a clean rejection, not a saved order with missing proof.
		$has_screenshot = 'manual' === $order['payment_type']
			&& ! empty( $_FILES['payment_screenshot'] )
			&& ! empty( $_FILES['payment_screenshot']['tmp_name'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated in validate_screenshot().
		if ( $has_screenshot ) {
			$file_check = $this->validate_screenshot( $_FILES['payment_screenshot'] ); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput
			if ( is_wp_error( $file_check ) ) {
				wp_send_json_error( array( 'message' => $file_check->get_error_message() ), 400 );
			}
		}

		$order_id = CFOS_Orders::create( $order );
		if ( is_wp_error( $order_id ) ) {
			wp_send_json_error(
				array( 'message' => __( 'We could not save your order. Please try again.', 'custom-food-ordering' ) ),
				500
			);
		}

		$screenshot_note = '';
		if ( $has_screenshot ) {
			$attached = $this->attach_screenshot( $order_id );
			if ( is_wp_error( $attached ) ) {
				// The order is valid and saved; a failed upload must not lose the sale.
				$screenshot_note = __( 'Your order was saved, but the screenshot could not be attached. The restaurant will verify your Transaction ID instead.', 'custom-food-ordering' );
			}
		}

		$this->bump_rate_limit();

		/**
		 * Fires after an order is created. The bundled webhook module listens
		 * here; payment gateways may also hook in.
		 *
		 * @param int   $order_id New order ID.
		 * @param array $order    Validated order data (server-recalculated prices).
		 */
		do_action( 'cfos_after_order_created', $order_id, $order );

		$response = array(
			'order_id' => (int) $order_id,
			'total'    => $order['total'],
			'message'  => __( 'Order received! We are preparing it now.', 'custom-food-ordering' ),
		);
		if ( '' !== $screenshot_note ) {
			$response['note'] = $screenshot_note;
		}

		// Online gateways: hand the browser a hosted-checkout form to submit.
		if ( 'online' === $order['payment_type'] ) {
			/**
			 * Filter that online gateways implement for their own slug.
			 * Expected return: array{url:string, fields:array<string,string>}
			 * or WP_Error.
			 *
			 * @param mixed  $result   null until a gateway claims the method.
			 * @param string $method   Payment method slug.
			 * @param int    $order_id Order ID.
			 * @param array  $order    Validated order data.
			 */
			$redirect = apply_filters( 'cfos_process_online_payment', null, $order['payment_method'], $order_id, $order );

			if ( is_wp_error( $redirect ) || ! is_array( $redirect ) || empty( $redirect['url'] ) ) {
				CFOS_Orders::update_status( $order_id, 'cancelled' );
				wp_send_json_error(
					array(
						'message' => is_wp_error( $redirect )
							? $redirect->get_error_message()
							: __( 'Online payment could not be started. Please choose another method.', 'custom-food-ordering' ),
					),
					502
				);
			}

			$response['redirect'] = array(
				'url'    => esc_url_raw( $redirect['url'] ),
				'fields' => isset( $redirect['fields'] ) && is_array( $redirect['fields'] ) ? array_map( 'strval', $redirect['fields'] ) : array(),
			);
			$response['message']  = __( 'Redirecting you to the secure payment page…', 'custom-food-ordering' );
		}

		wp_send_json_success( $response );
	}

	/**
	 * Pre-flight checks on an uploaded payment screenshot.
	 *
	 * @param array $file One $_FILES entry.
	 * @return true|WP_Error
	 */
	private function validate_screenshot( $file ) {
		if ( ! is_array( $file ) || UPLOAD_ERR_OK !== (int) $file['error'] ) {
			return new WP_Error( 'cfos_upload_failed', __( 'The screenshot could not be uploaded. Please try a smaller image.', 'custom-food-ordering' ) );
		}
		if ( (int) $file['size'] > self::SCREENSHOT_MAX_SIZE ) {
			return new WP_Error( 'cfos_upload_too_big', __( 'The screenshot must be 2 MB or smaller.', 'custom-food-ordering' ) );
		}

		$check = wp_check_filetype_and_ext( $file['tmp_name'], $file['name'] );
		$allowed = array( 'jpg', 'jpeg', 'png', 'webp' );
		if ( empty( $check['ext'] ) || ! in_array( strtolower( $check['ext'] ), $allowed, true ) ) {
			return new WP_Error( 'cfos_upload_bad_type', __( 'Only JPG, PNG, or WebP screenshots are accepted.', 'custom-food-ordering' ) );
		}

		return true;
	}

	/**
	 * Move the validated screenshot into the media library and attach it to
	 * the order.
	 *
	 * @param int $order_id Order ID.
	 * @return int|WP_Error Attachment ID.
	 */
	private function attach_screenshot( $order_id ) {
		require_once ABSPATH . 'wp-admin/includes/file.php';
		require_once ABSPATH . 'wp-admin/includes/image.php';

		$uploaded = wp_handle_upload(
			$_FILES['payment_screenshot'], // phpcs:ignore WordPress.Security.ValidatedSanitizedInput -- validated in validate_screenshot().
			array(
				'test_form' => false,
				'mimes'     => array(
					'jpg|jpeg' => 'image/jpeg',
					'png'      => 'image/png',
					'webp'     => 'image/webp',
				),
			)
		);

		if ( ! is_array( $uploaded ) || isset( $uploaded['error'] ) ) {
			return new WP_Error( 'cfos_upload_failed', __( 'Upload failed.', 'custom-food-ordering' ) );
		}

		$attachment_id = wp_insert_attachment(
			array(
				'post_mime_type' => $uploaded['type'],
				/* translators: %d: order ID. */
				'post_title'     => sprintf( __( 'Payment proof — order #%d', 'custom-food-ordering' ), $order_id ),
				'post_status'    => 'inherit',
				'post_parent'    => $order_id,
			),
			$uploaded['file'],
			$order_id,
			true
		);

		if ( is_wp_error( $attachment_id ) ) {
			return $attachment_id;
		}

		wp_update_attachment_metadata( $attachment_id, wp_generate_attachment_metadata( $attachment_id, $uploaded['file'] ) );
		update_post_meta( $order_id, '_cfos_payment_screenshot', (int) $attachment_id );

		return (int) $attachment_id;
	}

	/**
	 * Kitchen dashboard polling endpoint (admin only).
	 */
	public function kitchen_poll() {
		$this->verify_kitchen_access();

		$after_id = isset( $_REQUEST['after_id'] ) ? absint( $_REQUEST['after_id'] ) : 0;
		$orders   = CFOS_Orders::get_active_orders( $after_id );

		$has_new_pending = false;
		$max_id          = $after_id;
		foreach ( $orders as $order ) {
			$max_id = max( $max_id, $order['id'] );
			if ( 'pending' === $order['status'] ) {
				$has_new_pending = true;
			}
		}

		wp_send_json_success(
			array(
				'orders'  => $orders,
				'last_id' => $max_id,
				'alert'   => $has_new_pending && $after_id > 0, // Only alert on genuinely new orders, not initial load.
			)
		);
	}

	/**
	 * Update an order's status from the kitchen dashboard (admin only).
	 */
	public function update_order_status() {
		$this->verify_kitchen_access();

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$status   = isset( $_POST['status'] ) ? sanitize_key( wp_unslash( $_POST['status'] ) ) : '';

		$result = CFOS_Orders::update_status( $order_id, $status );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success( array( 'order_id' => $order_id, 'status' => $status ) );
	}

	/**
	 * Update an order's payment status (Mark Paid) from the kitchen (admin only).
	 */
	public function update_payment_status() {
		$this->verify_kitchen_access();

		$order_id = isset( $_POST['order_id'] ) ? absint( $_POST['order_id'] ) : 0;
		$status   = isset( $_POST['payment_status'] ) ? sanitize_key( wp_unslash( $_POST['payment_status'] ) ) : '';

		$result = CFOS_Orders::update_payment_status( $order_id, $status );
		if ( is_wp_error( $result ) ) {
			wp_send_json_error( array( 'message' => $result->get_error_message() ), 400 );
		}

		wp_send_json_success( array( 'order_id' => $order_id, 'payment_status' => $status ) );
	}

	/**
	 * Whether the current IP has exceeded the order rate limit.
	 *
	 * @return bool
	 */
	private function is_rate_limited() {
		$count = (int) get_transient( $this->rate_limit_key() );
		return $count >= self::RATE_LIMIT_MAX;
	}

	/**
	 * Increment the rate-limit counter for the current IP.
	 */
	private function bump_rate_limit() {
		$key   = $this->rate_limit_key();
		$count = (int) get_transient( $key );
		set_transient( $key, $count + 1, self::RATE_LIMIT_WINDOW );
	}

	/**
	 * Transient key derived from a hash of the client IP (no raw IP stored).
	 *
	 * @return string
	 */
	private function rate_limit_key() {
		$ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : 'unknown';
		return 'cfos_rl_' . md5( $ip . wp_salt( 'nonce' ) );
	}
}
