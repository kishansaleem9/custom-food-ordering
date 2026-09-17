<?php
/**
 * Script and style registration.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers assets early and enqueues them where needed. Frontend assets are
 * enqueued from the shortcode render (Elementor-safe) and, as an early-head
 * optimization, when the shortcode is detected in singular post content.
 * Appearance settings are emitted as CSS variables via inline style.
 */
class CFOS_Assets {

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'wp_enqueue_scripts', array( $this, 'register_frontend' ) );
		add_action( 'admin_enqueue_scripts', array( $this, 'admin' ) );
	}

	/**
	 * Register frontend assets; enqueue immediately when the shortcode is
	 * visible in singular content (styles land in the head).
	 */
	public function register_frontend() {
		wp_register_style( 'cfos-frontend', CFOS_PLUGIN_URL . 'assets/css/style.css', array(), CFOS_VERSION );
		wp_register_script( 'cfos-frontend', CFOS_PLUGIN_URL . 'assets/js/frontend.js', array(), CFOS_VERSION, true );

		if ( is_singular() ) {
			$post = get_post();
			if ( $post && has_shortcode( $post->post_content, 'cfos_menu' ) ) {
				self::enqueue_frontend();
			}
		}
	}

	/**
	 * Enqueue frontend assets + data. Safe to call multiple times and from
	 * inside shortcode rendering (styles then print in the footer, which
	 * covers Elementor/builder contexts).
	 */
	public static function enqueue_frontend() {
		if ( wp_script_is( 'cfos-frontend', 'enqueued' ) ) {
			return;
		}

		wp_enqueue_style( 'cfos-frontend' );
		wp_add_inline_style( 'cfos-frontend', self::appearance_css() );
		wp_enqueue_script( 'cfos-frontend' );

		$delivery = CFOS_Loader::get_delivery_settings();

		$payments = array();
		foreach ( CFOS_Orders::payment_methods() as $slug => $method ) {
			$payments[ $slug ] = array(
				'label'        => $method['label'],
				'requiresTid'  => ! empty( $method['requires_tid'] ),
				'details'      => array_values( $method['details'] ),
				'instructions' => $method['instructions'],
			);
		}

		$zones = array();
		if ( 'zones' === $delivery['fee_mode'] ) {
			foreach ( $delivery['zones'] as $index => $zone ) {
				$zones[] = array(
					'index' => $index,
					'name'  => $zone['name'],
					'fee'   => (float) $zone['fee'],
				);
			}
		}

		wp_localize_script(
			'cfos-frontend',
			'cfosData',
			array(
				'ajaxUrl'    => admin_url( 'admin-ajax.php' ),
				'nonce'      => wp_create_nonce( 'cfos_frontend_nonce' ),
				'currency'   => CFOS_Loader::get_settings()['currency'],
				'payments'   => $payments,
				'zones'      => $zones,
				'flatFee'    => 'flat' === $delivery['fee_mode'] ? round( max( 0, (float) $delivery['flat_fee'] ), 2 ) : 0,
				'minOrder'   => round( max( 0, (float) $delivery['min_order'] ), 2 ),
				'orderTypes' => CFOS_Orders::order_types(),
				'trackingPage' => CFOS_Loader::get_settings()['tracking_page'],
				'statusLabels' => array(
					'pending'    => __( 'In Queue', 'custom-food-ordering' ),
					'preparing'  => __( 'Preparing', 'custom-food-ordering' ),
					'on_the_way' => __( 'On the Way', 'custom-food-ordering' ),
					'ready'      => __( 'Ready for Pickup', 'custom-food-ordering' ),
					'completed'  => __( 'Completed', 'custom-food-ordering' ),
					'cancelled'  => __( 'Cancelled', 'custom-food-ordering' ),
				),
				'i18n'       => array(
					'addToCart'   => __( 'Add to Order', 'custom-food-ordering' ),
					'orderNow'    => __( 'Order Now', 'custom-food-ordering' ),
					'emptyCart'   => __( 'Your cart is empty.', 'custom-food-ordering' ),
					'placing'     => __( 'Placing order…', 'custom-food-ordering' ),
					'placeOrder'  => __( 'Place Order', 'custom-food-ordering' ),
					'networkFail' => __( 'Connection problem. Please try again.', 'custom-food-ordering' ),
					'remove'      => __( 'Remove', 'custom-food-ordering' ),
					'required'    => __( 'Please make the required selections.', 'custom-food-ordering' ),
					'tidMissing'  => __( 'Please enter the Transaction ID (TID) from your payment.', 'custom-food-ordering' ),
					'zoneMissing' => __( 'Please select your delivery zone.', 'custom-food-ordering' ),
					'belowMin'    => __( 'Minimum order amount is', 'custom-food-ordering' ),
					'subtotal'    => __( 'Subtotal', 'custom-food-ordering' ),
					'deliveryFee' => __( 'Delivery Fee', 'custom-food-ordering' ),
					'free'        => __( 'Free', 'custom-food-ordering' ),
					'added'       => __( 'Added ✓', 'custom-food-ordering' ),
					'paymentOk'   => __( 'Payment received — your order is confirmed and being prepared!', 'custom-food-ordering' ),
					'paymentFail' => __( 'Payment was not completed. Your order is on hold — please try again or contact us.', 'custom-food-ordering' ),
					'trackOrder'  => __( 'Track your order', 'custom-food-ordering' ),
					'yourOrder'   => __( 'Order', 'custom-food-ordering' ),
					'etaAbout'    => __( 'Estimated: ~%s min', 'custom-food-ordering' ),
					'etaSoon'     => __( 'Any moment now!', 'custom-food-ordering' ),
					'track'       => __( 'Track', 'custom-food-ordering' ),
					'dismiss'     => __( 'Dismiss', 'custom-food-ordering' ),
					'checking'    => __( 'Checking…', 'custom-food-ordering' ),
				),
			)
		);
	}

	/**
	 * Appearance settings as CSS custom properties.
	 *
	 * @return string
	 */
	private static function appearance_css() {
		$a = CFOS_Loader::get_appearance_settings();

		$radius       = 'square' === $a['corner_style'] ? '0px' : '12px';
		$small_radius = 'square' === $a['corner_style'] ? '0px' : '8px';

		switch ( $a['image_style'] ) {
			case 'circle':
				$image_radius = '50%';
				break;
			case 'rounded':
				$image_radius = '14px';
				break;
			default:
				$image_radius = '0px';
		}

		return sprintf(
			'.cfos-menu,.cfos-drawer,.cfos-modal,.cfos-cart-toggle{--cfos-accent:%1$s;--cfos-btn-text:%2$s;--cfos-card-bg:%3$s;--cfos-radius:%4$s;--cfos-radius-sm:%5$s;--cfos-img-radius:%6$s;}',
			esc_attr( $a['primary_color'] ),
			esc_attr( $a['button_text'] ),
			esc_attr( $a['card_background'] ),
			esc_attr( $radius ),
			esc_attr( $small_radius ),
			esc_attr( $image_radius )
		);
	}

	/**
	 * Current image style mode (used by the template as a data attribute).
	 *
	 * @return string square|rounded|circle
	 */
	public static function image_style() {
		return CFOS_Loader::get_appearance_settings()['image_style'];
	}

	/**
	 * Admin assets: CFOS pages plus the food_item editor (add-ons repeater).
	 *
	 * @param string $hook Current admin page hook suffix.
	 */
	public function admin( $hook ) {
		$is_cfos_page   = false !== strpos( $hook, 'cfos' );
		$is_item_editor = in_array( $hook, array( 'post.php', 'post-new.php' ), true ) && 'food_item' === get_current_screen()->post_type;

		if ( ! $is_cfos_page && ! $is_item_editor ) {
			return;
		}

		wp_enqueue_style( 'cfos-admin', CFOS_PLUGIN_URL . 'assets/css/admin.css', array(), CFOS_VERSION );
		wp_enqueue_script( 'cfos-admin', CFOS_PLUGIN_URL . 'assets/js/admin.js', array(), CFOS_VERSION, true );
		wp_localize_script( 'cfos-admin', 'cfosAdmin', self::admin_data( '' ) );
	}

	/**
	 * Kitchen Display assets on the FRONTEND ([cfos_kitchen] page). Only
	 * called after the shortcode has verified access.
	 *
	 * @param string $kitchen_key Access key the device authenticated with
	 *                            ('' for logged-in staff, who use capability).
	 */
	public static function enqueue_kitchen( $kitchen_key = '' ) {
		wp_enqueue_style( 'cfos-admin', CFOS_PLUGIN_URL . 'assets/css/admin.css', array(), CFOS_VERSION );
		wp_enqueue_script( 'cfos-admin', CFOS_PLUGIN_URL . 'assets/js/admin.js', array(), CFOS_VERSION, true );
		wp_localize_script( 'cfos-admin', 'cfosAdmin', self::admin_data( $kitchen_key ) );
	}

	/**
	 * Shared cfosAdmin config for the kitchen board (admin and frontend).
	 *
	 * @param string $kitchen_key Access key to send with kitchen AJAX calls.
	 * @return array
	 */
	private static function admin_data( $kitchen_key ) {
		return array(
				'ajaxUrl'      => admin_url( 'admin-ajax.php' ),
				'nonce'        => wp_create_nonce( 'cfos_admin_nonce' ),
				'kitchenKey'   => (string) $kitchen_key,
				'currency'     => CFOS_Loader::get_settings()['currency'],
				'pollInterval' => 10000,
				'i18n'         => array(
					'pending'    => __( 'Pending', 'custom-food-ordering' ),
					'preparing'  => __( 'Preparing', 'custom-food-ordering' ),
					'on_the_way' => __( 'On the Way', 'custom-food-ordering' ),
					'completed'  => __( 'Completed', 'custom-food-ordering' ),
					'cancelled'  => __( 'Cancelled', 'custom-food-ordering' ),
					'onWay'      => __( 'On the Way', 'custom-food-ordering' ),
					'eta'        => __( 'ETA', 'custom-food-ordering' ),
					'delivery'  => __( 'Delivery', 'custom-food-ordering' ),
					'pickup'    => __( 'Pickup', 'custom-food-ordering' ),
					'noOrders'  => __( 'No active orders.', 'custom-food-ordering' ),
					'start'     => __( 'Start Preparing', 'custom-food-ordering' ),
					'complete'  => __( 'Complete', 'custom-food-ordering' ),
					'cancel'    => __( 'Cancel', 'custom-food-ordering' ),
					'copied'    => __( 'Copied!', 'custom-food-ordering' ),
					'copy'      => __( 'Copy', 'custom-food-ordering' ),
					'tid'       => __( 'TID', 'custom-food-ordering' ),
					'zone'      => __( 'Zone', 'custom-food-ordering' ),
					'markPaid'  => __( 'Mark Paid', 'custom-food-ordering' ),
					'screenshot' => __( 'View payment screenshot', 'custom-food-ordering' ),
					'pay_paid'  => __( 'Paid', 'custom-food-ordering' ),
					'pay_pending_verification' => __( 'Needs Verification', 'custom-food-ordering' ),
					'pay_unpaid' => __( 'Unpaid (online)', 'custom-food-ordering' ),
					'pay_cod'   => __( 'Collect on Delivery', 'custom-food-ordering' ),
				),
		);
	}
}
