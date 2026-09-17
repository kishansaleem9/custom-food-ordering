<?php
/**
 * Main singleton loader.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Boots every module and centralizes shared plugin settings.
 */
final class CFOS_Loader {

	/**
	 * Singleton instance.
	 *
	 * @var CFOS_Loader|null
	 */
	private static $instance = null;

	/**
	 * Module instances, keyed by slug (cpt, ajax, rest, ...).
	 *
	 * @var array<string,object>
	 */
	public $modules = array();

	/**
	 * Get (and lazily create) the singleton.
	 *
	 * @return CFOS_Loader
	 */
	public static function instance() {
		if ( null === self::$instance ) {
			self::$instance = new self();
		}
		return self::$instance;
	}

	/**
	 * Private constructor: load files, instantiate modules, register i18n.
	 */
	private function __construct() {
		$this->includes();

		$this->modules['cpt']       = new CFOS_CPT();
		$this->modules['orders']    = new CFOS_Orders();
		$this->modules['ajax']      = new CFOS_Ajax();
		$this->modules['rest']      = new CFOS_REST();
		$this->modules['webhook']   = new CFOS_Webhook();
		$this->modules['payfast']   = new CFOS_Gateway_PayFast();
		$this->modules['customers'] = new CFOS_Customers();
		$this->modules['shortcode'] = new CFOS_Shortcode();
		$this->modules['admin']     = new CFOS_Admin();
		$this->modules['assets']    = new CFOS_Assets();

		foreach ( $this->modules as $module ) {
			if ( method_exists( $module, 'init' ) ) {
				$module->init();
			}
		}

		add_action( 'init', array( $this, 'load_textdomain' ) );
	}

	/**
	 * Require all module class files.
	 */
	private function includes() {
		$files = array(
			'class-cfos-cpt.php',
			'class-cfos-orders.php',
			'class-cfos-ajax.php',
			'class-cfos-rest.php',
			'class-cfos-webhook.php',
			'class-cfos-gateway-payfast.php',
			'class-cfos-customers.php',
			'class-cfos-shortcode.php',
			'class-cfos-admin.php',
			'class-cfos-assets.php',
		);
		foreach ( $files as $file ) {
			require_once CFOS_PLUGIN_DIR . 'includes/' . $file;
		}
	}

	/**
	 * Load translations.
	 */
	public function load_textdomain() {
		load_plugin_textdomain( 'custom-food-ordering', false, dirname( plugin_basename( CFOS_PLUGIN_FILE ) ) . '/languages' );
	}

	/**
	 * Fetch an option array merged over defaults.
	 *
	 * @param string $option   Option name.
	 * @param array  $defaults Default values.
	 * @return array
	 */
	private static function option_with_defaults( $option, array $defaults ) {
		$value = get_option( $option, array() );
		return wp_parse_args( is_array( $value ) ? $value : array(), $defaults );
	}

	/**
	 * General settings.
	 *
	 * @return array{webhook_url:string,currency:string}
	 */
	public static function get_settings() {
		return self::option_with_defaults(
			'cfos_settings',
			array(
				'webhook_url'   => '',
				'currency'      => 'Rs ',
				'tracking_page' => '',
				'kitchen_key'   => '',
			)
		);
	}

	/**
	 * Payment gateway settings.
	 *
	 * @return array<string,array>
	 */
	public static function get_payment_settings() {
		return self::option_with_defaults(
			'cfos_payment_settings',
			array(
				'cod'       => array(
					'enabled'      => '1',
					'instructions' => '',
				),
				'easypaisa' => array(
					'enabled'      => '',
					'title'        => '',
					'number'       => '',
					'instructions' => '',
				),
				'jazzcash'  => array(
					'enabled'      => '',
					'title'        => '',
					'number'       => '',
					'instructions' => '',
				),
				'bank'      => array(
					'enabled'      => '',
					'bank_name'    => '',
					'title'        => '',
					'iban'         => '',
					'instructions' => '',
				),
				'payfast'   => array(
					'enabled'     => '',
					'merchant_id' => '',
					'secured_key' => '',
					'mode'        => 'sandbox',
				),
			)
		);
	}

	/**
	 * Delivery & pickup settings.
	 *
	 * @return array
	 */
	public static function get_delivery_settings() {
		return self::option_with_defaults(
			'cfos_delivery_settings',
			array(
				'delivery_enabled' => '1',
				'pickup_enabled'   => '1',
				'min_order'        => 0,
				'fee_mode'          => 'flat', // flat|zones.
				'flat_fee'          => 0,
				'zones'             => array(), // [{name, fee}].
				'default_prep_time' => 20,     // Minutes; ETA floor.
				'delivery_buffer'   => 30,     // Minutes added for delivery orders.
			)
		);
	}

	/**
	 * Appearance settings.
	 *
	 * @return array
	 */
	public static function get_appearance_settings() {
		return self::option_with_defaults(
			'cfos_appearance_settings',
			array(
				'primary_color'   => '#d64541',
				'button_text'     => '#ffffff',
				'card_background' => '#ffffff',
				'corner_style'    => 'rounded', // rounded|square.
				'image_style'     => 'square',  // square|rounded|circle.
			)
		);
	}

	private function __clone() {}

	public function __wakeup() {
		_doing_it_wrong( __METHOD__, 'Unserializing CFOS_Loader is not allowed.', '1.0.0' );
	}
}
