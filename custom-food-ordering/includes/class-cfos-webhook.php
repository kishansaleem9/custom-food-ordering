<?php
/**
 * Webhook dispatch to the central API on order creation.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * POSTs a signed JSON payload to the configured endpoint whenever
 * cfos_after_order_created fires.
 */
class CFOS_Webhook {

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'cfos_after_order_created', array( $this, 'dispatch' ), 10, 2 );
	}

	/**
	 * Resolve the webhook URL: constant > filter > saved setting.
	 *
	 * @return string Validated URL or empty string.
	 */
	public static function get_url() {
		$url = defined( 'CFOS_WEBHOOK_URL' ) ? CFOS_WEBHOOK_URL : CFOS_Loader::get_settings()['webhook_url'];

		/**
		 * Filter the outgoing webhook URL.
		 *
		 * @param string $url Webhook endpoint URL.
		 */
		$url = apply_filters( 'cfos_webhook_url', $url );

		return $url ? (string) wp_http_validate_url( $url ) : '';
	}

	/**
	 * Send the order payload to the central API.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $order    Validated order data.
	 */
	public function dispatch( $order_id, $order ) {
		$url = self::get_url();
		if ( ! $url ) {
			return;
		}

		$payload = array(
			'event'     => 'order.created',
			'site_url'  => home_url(),
			'order_id'  => (int) $order_id,
			'order'     => $order,
			'timestamp' => time(),
			'version'   => CFOS_VERSION,
		);

		/**
		 * Filter the webhook payload before dispatch.
		 *
		 * @param array $payload  Payload body.
		 * @param int   $order_id Order ID.
		 */
		$payload = apply_filters( 'cfos_webhook_payload', $payload, $order_id );

		$body      = wp_json_encode( $payload );
		$secret    = (string) get_option( 'cfos_webhook_secret', '' );
		$signature = $secret ? hash_hmac( 'sha256', $body, $secret ) : '';

		/**
		 * Filter whether the webhook request should block (default: fire-and-forget).
		 *
		 * @param bool $blocking Whether to wait for the response.
		 */
		$blocking = apply_filters( 'cfos_webhook_blocking', false );

		$response = wp_remote_post(
			$url,
			array(
				'timeout'  => $blocking ? 10 : 2,
				'blocking' => $blocking,
				'headers'  => array(
					'Content-Type'     => 'application/json',
					'X-CFOS-Signature' => $signature,
					'X-CFOS-Site'      => home_url(),
				),
				'body'     => $body,
			)
		);

		if ( is_wp_error( $response ) && defined( 'WP_DEBUG' ) && WP_DEBUG ) {
			error_log( 'CFOS webhook failed for order ' . (int) $order_id . ': ' . $response->get_error_message() ); // phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log
		}
	}
}
