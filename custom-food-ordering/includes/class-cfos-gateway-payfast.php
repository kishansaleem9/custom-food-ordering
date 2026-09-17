<?php
/**
 * PayFast Pakistan (GoPayFast) redirect gateway.
 *
 * Flow: order is created unpaid -> server fetches an access token from the
 * PayFast API -> customer's browser auto-submits a POST form to the PayFast
 * hosted checkout -> PayFast confirms back to our REST callback, which
 * validates the hash and marks the order paid.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * First implementation of the CFOS online-gateway contract: it registers
 * itself via cfos_payment_methods (type "online") and handles
 * cfos_process_online_payment for its own slug.
 */
class CFOS_Gateway_PayFast {

	const SLUG = 'payfast';

	const API_BASE_SANDBOX = 'https://ipguat.apps.net.pk/Ecommerce/api/Transaction/';
	const API_BASE_LIVE    = 'https://ipg1.apps.net.pk/Ecommerce/api/Transaction/';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_filter( 'cfos_payment_methods', array( $this, 'register_method' ) );
		add_filter( 'cfos_process_online_payment', array( $this, 'process' ), 10, 4 );
		add_action( 'rest_api_init', array( $this, 'register_callback_route' ) );
	}

	/**
	 * PayFast settings with defaults.
	 *
	 * @return array{enabled:string,merchant_id:string,secured_key:string,mode:string}
	 */
	public static function settings() {
		$all = CFOS_Loader::get_payment_settings();
		return wp_parse_args(
			isset( $all['payfast'] ) && is_array( $all['payfast'] ) ? $all['payfast'] : array(),
			array(
				'enabled'     => '',
				'merchant_id' => '',
				'secured_key' => '',
				'mode'        => 'sandbox',
			)
		);
	}

	/**
	 * API base URL for the configured mode.
	 *
	 * @return string
	 */
	public static function api_base() {
		$settings = self::settings();
		$base     = 'live' === $settings['mode'] ? self::API_BASE_LIVE : self::API_BASE_SANDBOX;

		/**
		 * Filter the PayFast API base URL (endpoints occasionally change).
		 *
		 * @param string $base API base URL, trailing slash included.
		 * @param string $mode 'sandbox' or 'live'.
		 */
		return apply_filters( 'cfos_payfast_api_base', $base, $settings['mode'] );
	}

	/**
	 * Whether the gateway is configured and enabled.
	 *
	 * @return bool
	 */
	public static function is_available() {
		$settings = self::settings();
		return ! empty( $settings['enabled'] ) && '' !== $settings['merchant_id'] && '' !== $settings['secured_key'];
	}

	/**
	 * Add PayFast to the checkout payment methods.
	 *
	 * @param array $methods Existing methods.
	 * @return array
	 */
	public function register_method( $methods ) {
		if ( self::is_available() ) {
			$methods[ self::SLUG ] = array(
				'label'        => __( 'Pay Online (Card / Wallet — PayFast)', 'custom-food-ordering' ),
				'type'         => 'online',
				'requires_tid' => false,
				'details'      => array(),
				'instructions' => __( 'You will be redirected to the secure PayFast page to pay by card, EasyPaisa, JazzCash, or bank account.', 'custom-food-ordering' ),
			);
		}
		return $methods;
	}

	/**
	 * Handle cfos_process_online_payment for our slug: fetch an access token
	 * and return the hosted-checkout form the browser must auto-submit.
	 *
	 * @param mixed  $result   Prior result (null unless another gateway matched).
	 * @param string $method   Selected payment method slug.
	 * @param int    $order_id Order ID.
	 * @param array  $order    Validated order data.
	 * @return mixed array{url:string,fields:array}|WP_Error, or $result untouched.
	 */
	public function process( $result, $method, $order_id, $order ) {
		if ( self::SLUG !== $method ) {
			return $result;
		}
		if ( ! self::is_available() ) {
			return new WP_Error( 'cfos_payfast_unavailable', __( 'Online payment is not available right now.', 'custom-food-ordering' ) );
		}

		$settings = self::settings();
		$amount   = number_format( (float) $order['total'], 2, '.', '' );

		$token_response = wp_remote_post(
			self::api_base() . 'GetAccessToken',
			array(
				'timeout' => 20,
				'body'    => array(
					'MERCHANT_ID'   => $settings['merchant_id'],
					'SECURED_KEY'   => $settings['secured_key'],
					'BASKET_ID'     => (string) $order_id,
					'TXNAMT'        => $amount,
					'CURRENCY_CODE' => 'PKR',
				),
			)
		);

		if ( is_wp_error( $token_response ) ) {
			return new WP_Error( 'cfos_payfast_token', __( 'Could not reach the payment provider. Please try again or choose another method.', 'custom-food-ordering' ) );
		}

		$body  = json_decode( wp_remote_retrieve_body( $token_response ), true );
		$token = is_array( $body ) && ! empty( $body['ACCESS_TOKEN'] ) ? (string) $body['ACCESS_TOKEN'] : '';
		if ( '' === $token ) {
			return new WP_Error( 'cfos_payfast_token', __( 'The payment provider rejected the request. Please try again or choose another method.', 'custom-food-ordering' ) );
		}

		update_post_meta( $order_id, '_cfos_payfast_token', $token );

		$callback = rest_url( 'cfos/v1/payfast/callback' );

		return array(
			'url'    => self::api_base() . 'PostTransaction',
			'fields' => array(
				'MERCHANT_ID'            => $settings['merchant_id'],
				'MERCHANT_NAME'          => get_bloginfo( 'name' ),
				'TOKEN'                  => $token,
				'PROCCODE'               => '00',
				'TXNAMT'                 => $amount,
				'CURRENCY_CODE'          => 'PKR',
				'CUSTOMER_MOBILE_NO'     => preg_replace( '/[^0-9+]/', '', $order['customer_phone'] ),
				'CUSTOMER_EMAIL_ADDRESS' => '',
				'SIGNATURE'              => wp_generate_password( 12, false, false ),
				'VERSION'                => 'CFOS-' . CFOS_VERSION,
				'TXNDESC'                => sprintf( 'Order #%d', $order_id ),
				'SUCCESS_URL'            => add_query_arg( array( 'cfos_result' => 'success' ), $callback ),
				'FAILURE_URL'            => add_query_arg( array( 'cfos_result' => 'failure' ), $callback ),
				'CHECKOUT_URL'           => $callback,
				'BASKET_ID'              => (string) $order_id,
				'ORDER_DATE'             => gmdate( 'Y-m-d H:i:s' ),
			),
		);
	}

	/**
	 * Register the public callback route PayFast returns the customer (and
	 * its server-to-server confirmation) to.
	 */
	public function register_callback_route() {
		register_rest_route(
			'cfos/v1',
			'/payfast/callback',
			array(
				'methods'             => array( 'GET', 'POST' ),
				'callback'            => array( $this, 'handle_callback' ),
				'permission_callback' => '__return_true', // Public by design; authenticity is proven by the validation hash.
			)
		);
	}

	/**
	 * Validate the PayFast response and settle the order.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function handle_callback( $request ) {
		$basket_id       = absint( $request->get_param( 'basket_id' ) );
		$err_code        = sanitize_text_field( (string) $request->get_param( 'err_code' ) );
		$transaction_id  = sanitize_text_field( (string) $request->get_param( 'transaction_id' ) );
		$validation_hash = sanitize_text_field( (string) $request->get_param( 'validation_hash' ) );

		$order = $basket_id ? get_post( $basket_id ) : null;
		if ( ! $order || 'food_order' !== $order->post_type ) {
			return $this->redirect_response( 'failure' );
		}

		$settings = self::settings();
		$expected = hash( 'sha256', $basket_id . '|' . $settings['secured_key'] . '|' . $settings['merchant_id'] );

		/**
		 * Filter the callback validation result. Return true only when the
		 * response is proven authentic and successful.
		 *
		 * @param bool            $valid   Default validation verdict.
		 * @param WP_REST_Request $request Full callback request.
		 * @param int             $basket_id Order ID.
		 */
		$valid = apply_filters(
			'cfos_payfast_validate',
			hash_equals( $expected, $validation_hash ) && in_array( $err_code, array( '000', '00', '0' ), true ),
			$request,
			$basket_id
		);

		if ( ! $valid ) {
			// Leave the order unpaid; the kitchen sees it and can follow up.
			update_post_meta( $basket_id, '_cfos_payfast_last_error', $err_code );
			return $this->redirect_response( 'failure', $basket_id );
		}

		// Idempotent: repeated callbacks for a paid order change nothing.
		if ( 'paid' !== get_post_meta( $basket_id, '_cfos_payment_status', true ) ) {
			CFOS_Orders::update_payment_status( $basket_id, 'paid' );
			if ( '' !== $transaction_id ) {
				update_post_meta( $basket_id, '_cfos_transaction_id', $transaction_id );
			}

			/**
			 * Fires when an online gateway confirms payment.
			 *
			 * @param int    $order_id Order ID.
			 * @param string $gateway  Gateway slug.
			 * @param string $ref      Gateway transaction reference.
			 */
			do_action( 'cfos_order_paid', $basket_id, self::SLUG, $transaction_id );
		}

		return $this->redirect_response( 'success', $basket_id );
	}

	/**
	 * Send the customer's browser back to the site with a result flag.
	 *
	 * @param string $result   'success' or 'failure'.
	 * @param int    $order_id Order ID (optional).
	 * @return WP_REST_Response
	 */
	private function redirect_response( $result, $order_id = 0 ) {
		/**
		 * Filter where customers land after PayFast checkout.
		 *
		 * @param string $url      Destination URL.
		 * @param string $result   'success' or 'failure'.
		 * @param int    $order_id Order ID.
		 */
		$url = apply_filters(
			'cfos_payfast_return_url',
			add_query_arg(
				array(
					'cfos_payment' => $result,
					'cfos_order'   => $order_id,
				),
				home_url( '/' )
			),
			$result,
			$order_id
		);

		$response = new WP_REST_Response( null, 302 );
		$response->header( 'Location', esc_url_raw( $url ) );
		return $response;
	}
}
