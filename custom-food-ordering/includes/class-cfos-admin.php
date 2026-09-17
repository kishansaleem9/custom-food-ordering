<?php
/**
 * Admin: Kitchen Orders dashboard, tabbed settings, and shortcode helper.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers the Food Orders admin menu, kitchen dashboard, the tabbed
 * settings screen (General / Payments / Delivery / Appearance), and the
 * Shortcode Helper documentation page.
 */
class CFOS_Admin {

	/**
	 * Settings tabs: slug => [label, option name].
	 *
	 * @var array<string,array{0:string,1:string}>
	 */
	private $tabs = array();

	/**
	 * Register hooks.
	 */
	public function init() {
		$this->tabs = array(
			'general'    => array( __( 'General', 'custom-food-ordering' ), 'cfos_settings' ),
			'payments'   => array( __( 'Payment Methods', 'custom-food-ordering' ), 'cfos_payment_settings' ),
			'delivery'   => array( __( 'Delivery & Pickup', 'custom-food-ordering' ), 'cfos_delivery_settings' ),
			'appearance' => array( __( 'Appearance', 'custom-food-ordering' ), 'cfos_appearance_settings' ),
		);

		add_action( 'admin_menu', array( $this, 'register_menu' ) );
		add_action( 'admin_init', array( $this, 'register_settings' ) );
	}

	/**
	 * Add the Food Orders menu and its subpages.
	 */
	public function register_menu() {
		add_menu_page(
			__( 'Food Orders', 'custom-food-ordering' ),
			__( 'Food Orders', 'custom-food-ordering' ),
			'edit_others_posts',
			'cfos-kitchen',
			array( $this, 'render_kitchen_page' ),
			'dashicons-store',
			26
		);

		add_submenu_page(
			'cfos-kitchen',
			__( 'Kitchen Orders', 'custom-food-ordering' ),
			__( 'Kitchen Orders', 'custom-food-ordering' ),
			'edit_others_posts',
			'cfos-kitchen',
			array( $this, 'render_kitchen_page' )
		);

		add_submenu_page(
			'cfos-kitchen',
			__( 'All Orders', 'custom-food-ordering' ),
			__( 'All Orders', 'custom-food-ordering' ),
			'edit_others_posts',
			'edit.php?post_type=food_order'
		);

		add_submenu_page(
			'cfos-kitchen',
			__( 'Customers', 'custom-food-ordering' ),
			__( 'Customers', 'custom-food-ordering' ),
			'edit_others_posts',
			'cfos-customers',
			array( 'CFOS_Customers', 'render_admin_page' )
		);

		add_submenu_page(
			'cfos-kitchen',
			__( 'Shortcode Helper', 'custom-food-ordering' ),
			__( 'Shortcode Helper', 'custom-food-ordering' ),
			'edit_others_posts',
			'cfos-shortcodes',
			array( $this, 'render_shortcode_page' )
		);

		add_submenu_page(
			'cfos-kitchen',
			__( 'CFOS Settings', 'custom-food-ordering' ),
			__( 'Settings', 'custom-food-ordering' ),
			'manage_options',
			'cfos-settings',
			array( $this, 'render_settings_page' )
		);
	}

	/**
	 * Kitchen dashboard page.
	 */
	public function render_kitchen_page() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'custom-food-ordering' ) );
		}
		$orders = CFOS_Orders::get_active_orders();
		require CFOS_PLUGIN_DIR . 'templates/admin-kitchen.php';
	}

	/* ---------------------------------------------------------------------
	 * Settings registration
	 * ------------------------------------------------------------------- */

	/**
	 * Register the four option groups with sanitize callbacks.
	 */
	public function register_settings() {
		register_setting( 'cfos_group_general', 'cfos_settings', array( 'sanitize_callback' => array( $this, 'sanitize_general' ) ) );
		register_setting( 'cfos_group_payments', 'cfos_payment_settings', array( 'sanitize_callback' => array( $this, 'sanitize_payments' ) ) );
		register_setting( 'cfos_group_delivery', 'cfos_delivery_settings', array( 'sanitize_callback' => array( $this, 'sanitize_delivery' ) ) );
		register_setting( 'cfos_group_appearance', 'cfos_appearance_settings', array( 'sanitize_callback' => array( $this, 'sanitize_appearance' ) ) );
	}

	/**
	 * General tab sanitizer.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize_general( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = array(
			'webhook_url'   => '',
			'currency'      => 'Rs ',
			'tracking_page' => '',
			'kitchen_key'   => '',
		);

		if ( ! empty( $input['tracking_page'] ) ) {
			$clean['tracking_page'] = esc_url_raw( trim( (string) $input['tracking_page'] ) );
		}

		if ( ! empty( $input['kitchen_key'] ) ) {
			$key = sanitize_text_field( trim( (string) $input['kitchen_key'] ) );
			if ( strlen( $key ) >= 8 ) {
				$clean['kitchen_key'] = $key;
			} else {
				add_settings_error( 'cfos_settings', 'cfos_kitchen_key', __( 'The kitchen access key must be at least 8 characters; it was not saved.', 'custom-food-ordering' ) );
			}
		}

		if ( ! empty( $input['webhook_url'] ) ) {
			$url = esc_url_raw( trim( (string) $input['webhook_url'] ) );
			if ( $url && wp_http_validate_url( $url ) ) {
				$clean['webhook_url'] = $url;
			} else {
				add_settings_error( 'cfos_settings', 'cfos_bad_webhook', __( 'The webhook URL is not valid and was not saved.', 'custom-food-ordering' ) );
			}
		}

		if ( isset( $input['currency'] ) && '' !== trim( (string) $input['currency'] ) ) {
			$clean['currency'] = sanitize_text_field( mb_substr( (string) $input['currency'], 0, 8 ) );
		}

		return $clean;
	}

	/**
	 * Payments tab sanitizer.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize_payments( $input ) {
		$input = is_array( $input ) ? $input : array();
		$clean = array();

		$fields = array(
			'cod'       => array( 'instructions' ),
			'easypaisa' => array( 'title', 'number', 'instructions' ),
			'jazzcash'  => array( 'title', 'number', 'instructions' ),
			'bank'      => array( 'bank_name', 'title', 'iban', 'instructions' ),
		);

		foreach ( $fields as $gateway => $keys ) {
			$raw               = isset( $input[ $gateway ] ) && is_array( $input[ $gateway ] ) ? $input[ $gateway ] : array();
			$clean[ $gateway ] = array( 'enabled' => empty( $raw['enabled'] ) ? '' : '1' );
			foreach ( $keys as $key ) {
				$value = isset( $raw[ $key ] ) ? (string) $raw[ $key ] : '';
				$clean[ $gateway ][ $key ] = 'instructions' === $key
					? sanitize_textarea_field( $value )
					: sanitize_text_field( $value );
			}
		}

		// PayFast online gateway.
		$raw              = isset( $input['payfast'] ) && is_array( $input['payfast'] ) ? $input['payfast'] : array();
		$clean['payfast'] = array(
			'enabled'     => empty( $raw['enabled'] ) ? '' : '1',
			'merchant_id' => isset( $raw['merchant_id'] ) ? sanitize_text_field( (string) $raw['merchant_id'] ) : '',
			'secured_key' => isset( $raw['secured_key'] ) ? sanitize_text_field( (string) $raw['secured_key'] ) : '',
			'mode'        => ( isset( $raw['mode'] ) && 'live' === $raw['mode'] ) ? 'live' : 'sandbox',
		);
		if ( ! empty( $clean['payfast']['enabled'] ) && ( '' === $clean['payfast']['merchant_id'] || '' === $clean['payfast']['secured_key'] ) ) {
			$clean['payfast']['enabled'] = '';
			add_settings_error( 'cfos_payment_settings', 'cfos_payfast_creds', __( 'PayFast needs both a Merchant ID and a Secured Key; it was left disabled.', 'custom-food-ordering' ) );
		}

		return $clean;
	}

	/**
	 * Delivery tab sanitizer.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize_delivery( $input ) {
		$input = is_array( $input ) ? $input : array();

		$clean = array(
			'delivery_enabled' => empty( $input['delivery_enabled'] ) ? '' : '1',
			'pickup_enabled'   => empty( $input['pickup_enabled'] ) ? '' : '1',
			'min_order'        => isset( $input['min_order'] ) ? round( max( 0, (float) $input['min_order'] ), 2 ) : 0,
			'fee_mode'         => ( isset( $input['fee_mode'] ) && 'zones' === $input['fee_mode'] ) ? 'zones' : 'flat',
			'flat_fee'         => isset( $input['flat_fee'] ) ? round( max( 0, (float) $input['flat_fee'] ), 2 ) : 0,
			'zones'            => array(),
			'default_prep_time' => isset( $input['default_prep_time'] ) ? min( 240, max( 5, absint( $input['default_prep_time'] ) ) ) : 20,
			'delivery_buffer'   => isset( $input['delivery_buffer'] ) ? min( 240, max( 0, absint( $input['delivery_buffer'] ) ) ) : 30,
		);

		if ( '' === $clean['delivery_enabled'] && '' === $clean['pickup_enabled'] ) {
			$clean['pickup_enabled'] = '1';
			add_settings_error( 'cfos_delivery_settings', 'cfos_no_types', __( 'At least one order type must stay enabled; Pickup was re-enabled.', 'custom-food-ordering' ) );
		}

		$names = isset( $input['zone_name'] ) && is_array( $input['zone_name'] ) ? $input['zone_name'] : array();
		$fees  = isset( $input['zone_fee'] ) && is_array( $input['zone_fee'] ) ? $input['zone_fee'] : array();
		foreach ( $names as $index => $name ) {
			$name = sanitize_text_field( trim( (string) $name ) );
			if ( '' === $name ) {
				continue;
			}
			$clean['zones'][] = array(
				'name' => $name,
				'fee'  => isset( $fees[ $index ] ) ? round( max( 0, (float) $fees[ $index ] ), 2 ) : 0,
			);
		}

		if ( 'zones' === $clean['fee_mode'] && empty( $clean['zones'] ) ) {
			$clean['fee_mode'] = 'flat';
			add_settings_error( 'cfos_delivery_settings', 'cfos_no_zones', __( 'Zone mode needs at least one zone; switched to flat rate.', 'custom-food-ordering' ) );
		}

		return $clean;
	}

	/**
	 * Appearance tab sanitizer.
	 *
	 * @param mixed $input Raw input.
	 * @return array
	 */
	public function sanitize_appearance( $input ) {
		$input    = is_array( $input ) ? $input : array();
		$defaults = CFOS_Loader::get_appearance_settings();

		$color = function ( $value, $fallback ) {
			$hex = sanitize_hex_color( (string) $value );
			return $hex ? $hex : $fallback;
		};

		return array(
			'primary_color'   => $color( isset( $input['primary_color'] ) ? $input['primary_color'] : '', $defaults['primary_color'] ),
			'button_text'     => $color( isset( $input['button_text'] ) ? $input['button_text'] : '', $defaults['button_text'] ),
			'card_background' => $color( isset( $input['card_background'] ) ? $input['card_background'] : '', $defaults['card_background'] ),
			'corner_style'    => ( isset( $input['corner_style'] ) && 'square' === $input['corner_style'] ) ? 'square' : 'rounded',
			'image_style'     => ( isset( $input['image_style'] ) && in_array( $input['image_style'], array( 'square', 'rounded', 'circle' ), true ) )
				? $input['image_style'] : 'square',
		);
	}

	/* ---------------------------------------------------------------------
	 * Settings page rendering
	 * ------------------------------------------------------------------- */

	/**
	 * Tabbed settings page.
	 */
	public function render_settings_page() {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'custom-food-ordering' ) );
		}

		$active = isset( $_GET['tab'] ) ? sanitize_key( wp_unslash( $_GET['tab'] ) ) : 'general'; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- tab selection only.
		if ( ! isset( $this->tabs[ $active ] ) ) {
			$active = 'general';
		}
		?>
		<div class="wrap cfos-settings">
			<h1><?php esc_html_e( 'Custom Food Ordering — Settings', 'custom-food-ordering' ); ?></h1>
			<?php settings_errors(); ?>

			<nav class="nav-tab-wrapper">
				<?php foreach ( $this->tabs as $slug => $tab ) : ?>
					<a class="nav-tab <?php echo $slug === $active ? 'nav-tab-active' : ''; ?>"
						href="<?php echo esc_url( admin_url( 'admin.php?page=cfos-settings&tab=' . $slug ) ); ?>">
						<?php echo esc_html( $tab[0] ); ?>
					</a>
				<?php endforeach; ?>
			</nav>

			<form method="post" action="options.php">
				<?php
				settings_fields( 'cfos_group_' . $active );
				call_user_func( array( $this, 'render_tab_' . $active ) );
				submit_button();
				?>
			</form>
		</div>
		<?php
	}

	/**
	 * General tab fields.
	 */
	public function render_tab_general() {
		$settings = CFOS_Loader::get_settings();
		$constant = defined( 'CFOS_WEBHOOK_URL' );
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="cfos-currency"><?php esc_html_e( 'Currency Symbol', 'custom-food-ordering' ); ?></label></th>
				<td>
					<input type="text" id="cfos-currency" name="cfos_settings[currency]" class="small-text"
						value="<?php echo esc_attr( $settings['currency'] ); ?>" maxlength="8" />
					<p class="description"><?php esc_html_e( 'Shown before every price, e.g. "Rs " or "PKR ".', 'custom-food-ordering' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cfos-tracking-page"><?php esc_html_e( 'Order Tracking Page', 'custom-food-ordering' ); ?></label></th>
				<td>
					<input type="url" id="cfos-tracking-page" name="cfos_settings[tracking_page]" class="regular-text"
						value="<?php echo esc_attr( $settings['tracking_page'] ); ?>"
						placeholder="<?php echo esc_attr( home_url( '/track-order/' ) ); ?>" />
					<p class="description"><?php esc_html_e( 'URL of the page containing [cfos_track_order]. Shown to customers after checkout so they can follow their order.', 'custom-food-ordering' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cfos-kitchen-key"><?php esc_html_e( 'Kitchen Access Key', 'custom-food-ordering' ); ?></label></th>
				<td>
					<input type="text" id="cfos-kitchen-key" name="cfos_settings[kitchen_key]" class="regular-text"
						value="<?php echo esc_attr( $settings['kitchen_key'] ); ?>" autocomplete="off"
						placeholder="<?php echo esc_attr( wp_generate_password( 12, false, false ) ); ?>" />
					<p class="description">
						<?php esc_html_e( 'For the frontend Kitchen Display page ([cfos_kitchen]): a tablet that is not logged in can open the page as /your-kitchen-page/?key=THISKEY. Minimum 8 characters; leave empty to require staff login only. Treat the link as a password.', 'custom-food-ordering' ); ?>
					</p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cfos-webhook"><?php esc_html_e( 'Webhook URL', 'custom-food-ordering' ); ?></label></th>
				<td>
					<input type="url" id="cfos-webhook" name="cfos_settings[webhook_url]" class="regular-text"
						value="<?php echo esc_attr( $settings['webhook_url'] ); ?>"
						placeholder="https://api.example.com/orders" <?php disabled( $constant ); ?> />
					<p class="description">
						<?php
						echo $constant
							? esc_html__( 'Locked by the CFOS_WEBHOOK_URL constant in wp-config.php.', 'custom-food-ordering' )
							: esc_html__( 'New orders are POSTed here as signed JSON. Leave empty to disable.', 'custom-food-ordering' );
						?>
					</p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Payment Methods tab fields.
	 */
	public function render_tab_payments() {
		$settings = CFOS_Loader::get_payment_settings();

		$gateways = array(
			'cod'       => array(
				'label'  => __( 'Cash on Delivery (COD)', 'custom-food-ordering' ),
				'fields' => array(),
			),
			'easypaisa' => array(
				'label'  => __( 'EasyPaisa', 'custom-food-ordering' ),
				'fields' => array(
					'title'  => __( 'Account Title', 'custom-food-ordering' ),
					'number' => __( 'EasyPaisa Mobile Number', 'custom-food-ordering' ),
				),
			),
			'jazzcash'  => array(
				'label'  => __( 'JazzCash', 'custom-food-ordering' ),
				'fields' => array(
					'title'  => __( 'Account Title', 'custom-food-ordering' ),
					'number' => __( 'JazzCash Mobile Number', 'custom-food-ordering' ),
				),
			),
			'bank'      => array(
				'label'  => __( 'Bank Transfer', 'custom-food-ordering' ),
				'fields' => array(
					'bank_name' => __( 'Bank Name', 'custom-food-ordering' ),
					'title'     => __( 'Account Title', 'custom-food-ordering' ),
					'iban'      => __( 'IBAN / Account Number', 'custom-food-ordering' ),
				),
			),
		);

		foreach ( $gateways as $slug => $gateway ) :
			$config = $settings[ $slug ];
			?>
			<div class="cfos-gateway postbox">
				<div class="cfos-gateway__head">
					<label>
						<input type="checkbox" name="cfos_payment_settings[<?php echo esc_attr( $slug ); ?>][enabled]"
							value="1" <?php checked( ! empty( $config['enabled'] ) ); ?> />
						<strong><?php echo esc_html( $gateway['label'] ); ?></strong>
					</label>
				</div>
				<table class="form-table" role="presentation">
					<?php foreach ( $gateway['fields'] as $key => $label ) : ?>
						<tr>
							<th scope="row"><?php echo esc_html( $label ); ?></th>
							<td>
								<input type="text" class="regular-text"
									name="cfos_payment_settings[<?php echo esc_attr( $slug ); ?>][<?php echo esc_attr( $key ); ?>]"
									value="<?php echo esc_attr( isset( $config[ $key ] ) ? $config[ $key ] : '' ); ?>" />
							</td>
						</tr>
					<?php endforeach; ?>
					<tr>
						<th scope="row"><?php esc_html_e( 'Payment Instructions', 'custom-food-ordering' ); ?></th>
						<td>
							<textarea class="large-text" rows="2"
								name="cfos_payment_settings[<?php echo esc_attr( $slug ); ?>][instructions]"><?php echo esc_textarea( isset( $config['instructions'] ) ? $config['instructions'] : '' ); ?></textarea>
							<p class="description"><?php esc_html_e( 'Shown to the customer when they select this method at checkout.', 'custom-food-ordering' ); ?></p>
						</td>
					</tr>
				</table>
			</div>
			<?php
		endforeach;
		?>
		<?php $payfast = CFOS_Loader::get_payment_settings()['payfast']; ?>
		<div class="cfos-gateway postbox">
			<div class="cfos-gateway__head">
				<label>
					<input type="checkbox" name="cfos_payment_settings[payfast][enabled]" value="1"
						<?php checked( ! empty( $payfast['enabled'] ) ); ?> />
					<strong><?php esc_html_e( 'PayFast Pakistan — Pay Online (Cards, EasyPaisa & JazzCash wallets, bank accounts)', 'custom-food-ordering' ); ?></strong>
				</label>
			</div>
			<table class="form-table" role="presentation">
				<tr>
					<th scope="row"><?php esc_html_e( 'Merchant ID', 'custom-food-ordering' ); ?></th>
					<td><input type="text" class="regular-text" name="cfos_payment_settings[payfast][merchant_id]"
						value="<?php echo esc_attr( $payfast['merchant_id'] ); ?>" autocomplete="off" /></td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Secured Key', 'custom-food-ordering' ); ?></th>
					<td>
						<input type="password" class="regular-text" name="cfos_payment_settings[payfast][secured_key]"
							value="<?php echo esc_attr( $payfast['secured_key'] ); ?>" autocomplete="new-password" />
						<p class="description"><?php esc_html_e( 'Both values come from your GoPayFast merchant portal (gopayfast.com).', 'custom-food-ordering' ); ?></p>
					</td>
				</tr>
				<tr>
					<th scope="row"><?php esc_html_e( 'Mode', 'custom-food-ordering' ); ?></th>
					<td>
						<label><input type="radio" name="cfos_payment_settings[payfast][mode]" value="sandbox"
							<?php checked( 'sandbox', $payfast['mode'] ); ?> /> <?php esc_html_e( 'Sandbox (testing)', 'custom-food-ordering' ); ?></label>
						&nbsp;&nbsp;
						<label><input type="radio" name="cfos_payment_settings[payfast][mode]" value="live"
							<?php checked( 'live', $payfast['mode'] ); ?> /> <?php esc_html_e( 'Live', 'custom-food-ordering' ); ?></label>
						<p class="description">
							<?php esc_html_e( 'Payments confirmed by PayFast automatically mark the order as Paid on the kitchen board.', 'custom-food-ordering' ); ?>
						</p>
					</td>
				</tr>
			</table>
		</div>

		<p class="description">
			<?php esc_html_e( 'For EasyPaisa, JazzCash, and Bank Transfer, customers see your account details at checkout, must enter their Transaction ID (TID), and can attach a payment screenshot. These orders appear as "Needs Verification" on the kitchen board until you press Mark Paid.', 'custom-food-ordering' ); ?>
		</p>
		<?php
	}

	/**
	 * Delivery & Pickup tab fields.
	 */
	public function render_tab_delivery() {
		$settings = CFOS_Loader::get_delivery_settings();
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><?php esc_html_e( 'Order Types', 'custom-food-ordering' ); ?></th>
				<td>
					<label><input type="checkbox" name="cfos_delivery_settings[delivery_enabled]" value="1"
						<?php checked( ! empty( $settings['delivery_enabled'] ) ); ?> /> <?php esc_html_e( 'Delivery', 'custom-food-ordering' ); ?></label>
					&nbsp;&nbsp;
					<label><input type="checkbox" name="cfos_delivery_settings[pickup_enabled]" value="1"
						<?php checked( ! empty( $settings['pickup_enabled'] ) ); ?> /> <?php esc_html_e( 'Pickup', 'custom-food-ordering' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cfos-min-order"><?php esc_html_e( 'Minimum Order Amount', 'custom-food-ordering' ); ?></label></th>
				<td>
					<input type="number" step="0.01" min="0" id="cfos-min-order"
						name="cfos_delivery_settings[min_order]" value="<?php echo esc_attr( $settings['min_order'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Orders below this subtotal are rejected. 0 disables the check.', 'custom-food-ordering' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cfos-prep-default"><?php esc_html_e( 'Default Preparation Time (min)', 'custom-food-ordering' ); ?></label></th>
				<td>
					<input type="number" step="1" min="5" max="240" id="cfos-prep-default"
						name="cfos_delivery_settings[default_prep_time]" value="<?php echo esc_attr( $settings['default_prep_time'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Used for the customer ETA when items have no preparation time set (the slowest item wins otherwise).', 'custom-food-ordering' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cfos-delivery-buffer"><?php esc_html_e( 'Delivery Time Estimate (min)', 'custom-food-ordering' ); ?></label></th>
				<td>
					<input type="number" step="1" min="0" max="240" id="cfos-delivery-buffer"
						name="cfos_delivery_settings[delivery_buffer]" value="<?php echo esc_attr( $settings['delivery_buffer'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Added on top of preparation time for delivery orders. Kitchen staff can adjust each order\'s ETA on the board.', 'custom-food-ordering' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Delivery Fee', 'custom-food-ordering' ); ?></th>
				<td>
					<label><input type="radio" name="cfos_delivery_settings[fee_mode]" value="flat"
						<?php checked( 'flat', $settings['fee_mode'] ); ?> /> <?php esc_html_e( 'Flat rate', 'custom-food-ordering' ); ?></label>
					&nbsp;&nbsp;
					<label><input type="radio" name="cfos_delivery_settings[fee_mode]" value="zones"
						<?php checked( 'zones', $settings['fee_mode'] ); ?> /> <?php esc_html_e( 'Per delivery zone', 'custom-food-ordering' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cfos-flat-fee"><?php esc_html_e( 'Flat Delivery Fee', 'custom-food-ordering' ); ?></label></th>
				<td>
					<input type="number" step="0.01" min="0" id="cfos-flat-fee"
						name="cfos_delivery_settings[flat_fee]" value="<?php echo esc_attr( $settings['flat_fee'] ); ?>" />
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Delivery Zones', 'custom-food-ordering' ); ?></th>
				<td>
					<table class="widefat cfos-repeater" style="max-width:560px" data-cfos-repeater>
						<thead>
							<tr>
								<th><?php esc_html_e( 'Zone Name', 'custom-food-ordering' ); ?></th>
								<th><?php esc_html_e( 'Fee', 'custom-food-ordering' ); ?></th>
								<th></th>
							</tr>
						</thead>
						<tbody>
							<?php foreach ( $settings['zones'] as $zone ) : ?>
								<tr>
									<td><input type="text" name="cfos_delivery_settings[zone_name][]" class="regular-text"
										value="<?php echo esc_attr( $zone['name'] ); ?>" /></td>
									<td><input type="number" step="0.01" min="0" name="cfos_delivery_settings[zone_fee][]"
										value="<?php echo esc_attr( $zone['fee'] ); ?>" /></td>
									<td><button type="button" class="button-link-delete" data-cfos-repeater-remove aria-label="<?php esc_attr_e( 'Remove zone', 'custom-food-ordering' ); ?>">&times;</button></td>
								</tr>
							<?php endforeach; ?>
						</tbody>
						<tfoot>
							<tr>
								<td colspan="3">
									<button type="button" class="button" data-cfos-repeater-add
										data-cfos-repeater-row='<tr><td><input type="text" name="cfos_delivery_settings[zone_name][]" class="regular-text" placeholder="Zone 1 - Sector A" /></td><td><input type="number" step="0.01" min="0" name="cfos_delivery_settings[zone_fee][]" value="0" /></td><td><button type="button" class="button-link-delete" data-cfos-repeater-remove>&times;</button></td></tr>'>
										<?php esc_html_e( '+ Add Zone', 'custom-food-ordering' ); ?>
									</button>
								</td>
							</tr>
						</tfoot>
					</table>
					<p class="description"><?php esc_html_e( 'In zone mode, customers must pick their zone at checkout and the fee is added to the total automatically.', 'custom-food-ordering' ); ?></p>
				</td>
			</tr>
		</table>
		<?php
	}

	/**
	 * Appearance tab fields.
	 */
	public function render_tab_appearance() {
		$settings = CFOS_Loader::get_appearance_settings();
		?>
		<table class="form-table" role="presentation">
			<tr>
				<th scope="row"><label for="cfos-primary"><?php esc_html_e( 'Primary Brand Color', 'custom-food-ordering' ); ?></label></th>
				<td>
					<input type="color" id="cfos-primary" name="cfos_appearance_settings[primary_color]"
						value="<?php echo esc_attr( $settings['primary_color'] ); ?>" />
					<p class="description"><?php esc_html_e( 'Buttons, active category tab, cart badge.', 'custom-food-ordering' ); ?></p>
				</td>
			</tr>
			<tr>
				<th scope="row"><label for="cfos-btn-text"><?php esc_html_e( 'Button Text Color', 'custom-food-ordering' ); ?></label></th>
				<td><input type="color" id="cfos-btn-text" name="cfos_appearance_settings[button_text]"
					value="<?php echo esc_attr( $settings['button_text'] ); ?>" /></td>
			</tr>
			<tr>
				<th scope="row"><label for="cfos-card-bg"><?php esc_html_e( 'Card Background', 'custom-food-ordering' ); ?></label></th>
				<td><input type="color" id="cfos-card-bg" name="cfos_appearance_settings[card_background]"
					value="<?php echo esc_attr( $settings['card_background'] ); ?>" /></td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Card Corners', 'custom-food-ordering' ); ?></th>
				<td>
					<label><input type="radio" name="cfos_appearance_settings[corner_style]" value="rounded"
						<?php checked( 'rounded', $settings['corner_style'] ); ?> /> <?php esc_html_e( 'Rounded', 'custom-food-ordering' ); ?></label>
					&nbsp;&nbsp;
					<label><input type="radio" name="cfos_appearance_settings[corner_style]" value="square"
						<?php checked( 'square', $settings['corner_style'] ); ?> /> <?php esc_html_e( 'Square', 'custom-food-ordering' ); ?></label>
				</td>
			</tr>
			<tr>
				<th scope="row"><?php esc_html_e( 'Item Image Style', 'custom-food-ordering' ); ?></th>
				<td>
					<label><input type="radio" name="cfos_appearance_settings[image_style]" value="square"
						<?php checked( 'square', $settings['image_style'] ); ?> /> <?php esc_html_e( 'Square', 'custom-food-ordering' ); ?></label>
					&nbsp;&nbsp;
					<label><input type="radio" name="cfos_appearance_settings[image_style]" value="rounded"
						<?php checked( 'rounded', $settings['image_style'] ); ?> /> <?php esc_html_e( 'Rounded', 'custom-food-ordering' ); ?></label>
					&nbsp;&nbsp;
					<label><input type="radio" name="cfos_appearance_settings[image_style]" value="circle"
						<?php checked( 'circle', $settings['image_style'] ); ?> /> <?php esc_html_e( 'Circular', 'custom-food-ordering' ); ?></label>
				</td>
			</tr>
		</table>
		<?php
	}

	/* ---------------------------------------------------------------------
	 * Shortcode helper page
	 * ------------------------------------------------------------------- */

	/**
	 * Copy-pasteable shortcode documentation.
	 */
	public function render_shortcode_page() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'custom-food-ordering' ) );
		}

		$examples = array(
			array( '[cfos_menu]', __( 'Full menu grid with category tabs, cart, and checkout.', 'custom-food-ordering' ) ),
			array( '[cfos_menu columns="3"]', __( 'Force a fixed column count: 2, 3, or 4.', 'custom-food-ordering' ) ),
			array( '[cfos_menu layout="slider"]', __( 'Horizontal swipeable slider instead of a grid.', 'custom-food-ordering' ) ),
			array( '[cfos_menu category="burgers"]', __( 'Only items from one category (use the category slug; comma-separate for several).', 'custom-food-ordering' ) ),
			array( '[cfos_menu direct_buy="true"]', __( '"Order Now" buttons: each item checks out instantly, bypassing the cart.', 'custom-food-ordering' ) ),
			array( '[cfos_menu columns="2" layout="grid" category="drinks" direct_buy="true"]', __( 'Attributes combine freely.', 'custom-food-ordering' ) ),
			array( '[cfos_track_order]', __( 'Order tracking page: customers enter their order number and phone to follow live status and estimated time.', 'custom-food-ordering' ) ),
			array( '[cfos_kitchen]', __( 'Frontend Kitchen Display page for staff: live order board with sound alerts. Requires staff login, or open with ?key=<Kitchen Access Key> on a tablet.', 'custom-food-ordering' ) ),
		);
		?>
		<div class="wrap cfos-shortcodes">
			<h1><?php esc_html_e( 'Shortcode Helper', 'custom-food-ordering' ); ?></h1>
			<p><?php esc_html_e( 'Paste any of these into a page, post, widget, or an Elementor Shortcode / Text Editor widget. Click Copy to grab one.', 'custom-food-ordering' ); ?></p>

			<table class="widefat striped" style="max-width:900px">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Shortcode', 'custom-food-ordering' ); ?></th>
						<th><?php esc_html_e( 'What it shows', 'custom-food-ordering' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $examples as $example ) : ?>
						<tr>
							<td><code class="cfos-shortcode-code"><?php echo esc_html( $example[0] ); ?></code></td>
							<td><?php echo esc_html( $example[1] ); ?></td>
							<td><button type="button" class="button" data-cfos-copy="<?php echo esc_attr( $example[0] ); ?>"><?php esc_html_e( 'Copy', 'custom-food-ordering' ); ?></button></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Attribute reference', 'custom-food-ordering' ); ?></h2>
			<table class="widefat striped" style="max-width:900px">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Attribute', 'custom-food-ordering' ); ?></th>
						<th><?php esc_html_e( 'Values', 'custom-food-ordering' ); ?></th>
						<th><?php esc_html_e( 'Default', 'custom-food-ordering' ); ?></th>
					</tr>
				</thead>
				<tbody>
					<tr><td><code>columns</code></td><td><code>2</code>, <code>3</code>, <code>4</code></td><td><?php esc_html_e( 'auto (responsive)', 'custom-food-ordering' ); ?></td></tr>
					<tr><td><code>layout</code></td><td><code>grid</code>, <code>slider</code></td><td><code>grid</code></td></tr>
					<tr><td><code>category</code></td><td><?php esc_html_e( 'category slug(s), comma-separated', 'custom-food-ordering' ); ?></td><td><?php esc_html_e( 'all categories', 'custom-food-ordering' ); ?></td></tr>
					<tr><td><code>direct_buy</code></td><td><code>true</code>, <code>false</code></td><td><code>false</code></td></tr>
				</tbody>
			</table>

			<h2><?php esc_html_e( 'Elementor', 'custom-food-ordering' ); ?></h2>
			<p><?php esc_html_e( 'Add a "Shortcode" widget anywhere in your layout and paste the shortcode. The menu adapts to the section or container width automatically; use columns="2" inside narrow columns.', 'custom-food-ordering' ); ?></p>
		</div>
		<?php
	}
}
