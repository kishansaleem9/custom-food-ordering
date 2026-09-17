<?php
/**
 * Slide-out cart drawer, checkout form, and shared item modal shell.
 * Rendered once per page regardless of how many [cfos_menu] instances exist.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

$cfos_order_types = CFOS_Orders::order_types();
$cfos_payments    = CFOS_Orders::payment_methods();
$cfos_delivery    = CFOS_Loader::get_delivery_settings();
$cfos_zone_mode   = 'zones' === $cfos_delivery['fee_mode'] && ! empty( $cfos_delivery['zones'] );
?>

<!-- Modifier selection modal (populated by JS, shared by all menus) -->
<div class="cfos-modal" id="cfos-modal" hidden role="dialog" aria-modal="true" aria-labelledby="cfos-modal-title">
	<div class="cfos-modal__backdrop" data-cfos-modal-close></div>
	<div class="cfos-modal__panel">
		<button type="button" class="cfos-modal__close" data-cfos-modal-close aria-label="<?php esc_attr_e( 'Close', 'custom-food-ordering' ); ?>">&times;</button>
		<h3 id="cfos-modal-title" class="cfos-modal__title"></h3>
		<form id="cfos-modal-form" class="cfos-modal__form"></form>
		<div class="cfos-modal__footer">
			<div class="cfos-qty">
				<button type="button" class="cfos-qty__btn" data-cfos-qty="-1" aria-label="<?php esc_attr_e( 'Decrease quantity', 'custom-food-ordering' ); ?>">&minus;</button>
				<span class="cfos-qty__value" id="cfos-modal-qty">1</span>
				<button type="button" class="cfos-qty__btn" data-cfos-qty="1" aria-label="<?php esc_attr_e( 'Increase quantity', 'custom-food-ordering' ); ?>">+</button>
			</div>
			<button type="button" class="cfos-btn cfos-btn--primary" id="cfos-modal-confirm"></button>
		</div>
	</div>
</div>

<!-- Floating cart toggle -->
<button type="button" class="cfos-cart-toggle" id="cfos-cart-toggle" aria-label="<?php esc_attr_e( 'Open cart', 'custom-food-ordering' ); ?>">
	🛒 <span class="cfos-cart-toggle__count" id="cfos-cart-count">0</span>
</button>

<div class="cfos-drawer" id="cfos-drawer" hidden aria-label="<?php esc_attr_e( 'Your order', 'custom-food-ordering' ); ?>">
	<div class="cfos-drawer__backdrop" data-cfos-drawer-close></div>
	<aside class="cfos-drawer__panel">
		<header class="cfos-drawer__header">
			<h3><?php esc_html_e( 'Your Order', 'custom-food-ordering' ); ?></h3>
			<button type="button" class="cfos-drawer__close" data-cfos-drawer-close aria-label="<?php esc_attr_e( 'Close cart', 'custom-food-ordering' ); ?>">&times;</button>
		</header>

		<div class="cfos-drawer__items" id="cfos-cart-items">
			<p class="cfos-drawer__empty"><?php esc_html_e( 'Your cart is empty.', 'custom-food-ordering' ); ?></p>
		</div>

		<div class="cfos-drawer__totals" id="cfos-cart-totals">
			<div class="cfos-drawer__totals-row">
				<span><?php esc_html_e( 'Subtotal', 'custom-food-ordering' ); ?></span>
				<span id="cfos-cart-subtotal"></span>
			</div>
			<div class="cfos-drawer__totals-row" id="cfos-fee-row" hidden>
				<span><?php esc_html_e( 'Delivery Fee', 'custom-food-ordering' ); ?></span>
				<span id="cfos-cart-fee"></span>
			</div>
			<div class="cfos-drawer__totals-row cfos-drawer__totals-row--grand">
				<span><?php esc_html_e( 'Total', 'custom-food-ordering' ); ?></span>
				<strong id="cfos-cart-total"></strong>
			</div>
		</div>

		<form class="cfos-checkout" id="cfos-checkout-form" novalidate>
			<h4><?php esc_html_e( 'Checkout', 'custom-food-ordering' ); ?></h4>

			<p>
				<label for="cfos-name"><?php esc_html_e( 'Name', 'custom-food-ordering' ); ?> *</label>
				<input type="text" id="cfos-name" name="customer_name" required maxlength="100" autocomplete="name" />
			</p>
			<p>
				<label for="cfos-phone"><?php esc_html_e( 'Phone', 'custom-food-ordering' ); ?> *</label>
				<input type="tel" id="cfos-phone" name="customer_phone" required autocomplete="tel" />
			</p>

			<?php if ( count( $cfos_order_types ) > 0 ) : ?>
			<fieldset class="cfos-checkout__type">
				<legend><?php esc_html_e( 'Order Type', 'custom-food-ordering' ); ?></legend>
				<?php $cfos_first_type = true; ?>
				<?php foreach ( $cfos_order_types as $cfos_type ) : ?>
					<label>
						<input type="radio" name="order_type" value="<?php echo esc_attr( $cfos_type ); ?>" <?php checked( $cfos_first_type ); ?> />
						<?php echo esc_html( 'delivery' === $cfos_type ? __( 'Delivery', 'custom-food-ordering' ) : __( 'Pickup', 'custom-food-ordering' ) ); ?>
					</label>
					<?php $cfos_first_type = false; ?>
				<?php endforeach; ?>
			</fieldset>
			<?php endif; ?>

			<div id="cfos-delivery-fields">
				<?php if ( $cfos_zone_mode ) : ?>
				<p>
					<label for="cfos-zone"><?php esc_html_e( 'Delivery Zone', 'custom-food-ordering' ); ?> *</label>
					<select id="cfos-zone" name="delivery_zone">
						<option value=""><?php esc_html_e( '— Select your zone —', 'custom-food-ordering' ); ?></option>
						<?php foreach ( $cfos_delivery['zones'] as $cfos_index => $cfos_zone ) : ?>
							<option value="<?php echo esc_attr( $cfos_index ); ?>">
								<?php
								echo esc_html(
									$cfos_zone['name'] . ' — ' .
									( (float) $cfos_zone['fee'] > 0
										? CFOS_Loader::get_settings()['currency'] . number_format_i18n( (float) $cfos_zone['fee'], 2 )
										: __( 'Free', 'custom-food-ordering' ) )
								);
								?>
							</option>
						<?php endforeach; ?>
					</select>
				</p>
				<?php endif; ?>
				<p>
					<label for="cfos-address"><?php esc_html_e( 'Delivery Address', 'custom-food-ordering' ); ?> *</label>
					<textarea id="cfos-address" name="customer_address" rows="2" autocomplete="street-address"></textarea>
				</p>
			</div>

			<?php if ( ! empty( $cfos_payments ) ) : ?>
			<fieldset class="cfos-checkout__payment">
				<legend><?php esc_html_e( 'Payment Method', 'custom-food-ordering' ); ?></legend>
				<?php $cfos_first_pay = true; ?>
				<?php foreach ( $cfos_payments as $cfos_slug => $cfos_method ) : ?>
					<label>
						<input type="radio" name="payment_method" value="<?php echo esc_attr( $cfos_slug ); ?>" <?php checked( $cfos_first_pay ); ?> />
						<?php echo esc_html( $cfos_method['label'] ); ?>
					</label>
					<?php $cfos_first_pay = false; ?>
				<?php endforeach; ?>

				<!-- Selected gateway's account details + instructions (filled by JS) -->
				<div class="cfos-payment-info" id="cfos-payment-info" hidden></div>

				<div id="cfos-tid-field" hidden>
					<p>
						<label for="cfos-tid"><?php esc_html_e( 'Transaction ID (TID)', 'custom-food-ordering' ); ?> *</label>
						<input type="text" id="cfos-tid" name="transaction_id" maxlength="60"
							placeholder="<?php esc_attr_e( 'e.g. 8123456789', 'custom-food-ordering' ); ?>" />
						<span class="cfos-field-hint"><?php esc_html_e( 'Send the payment first, then enter the transaction reference from your receipt or SMS.', 'custom-food-ordering' ); ?></span>
					</p>
					<p>
						<label for="cfos-screenshot"><?php esc_html_e( 'Payment Screenshot (optional)', 'custom-food-ordering' ); ?></label>
						<input type="file" id="cfos-screenshot" name="payment_screenshot"
							accept="image/jpeg,image/png,image/webp" />
						<span class="cfos-field-hint"><?php esc_html_e( 'Attach a screenshot of your payment as extra proof. JPG, PNG, or WebP, up to 2 MB.', 'custom-food-ordering' ); ?></span>
					</p>
				</div>
			</fieldset>
			<?php endif; ?>

			<div class="cfos-checkout__notice" id="cfos-checkout-notice" hidden role="alert"></div>

			<button type="submit" class="cfos-btn cfos-btn--primary cfos-btn--block" id="cfos-place-order">
				<?php esc_html_e( 'Place Order', 'custom-food-ordering' ); ?>
			</button>
		</form>

		<div class="cfos-drawer__success" id="cfos-order-success" hidden>
			<p class="cfos-drawer__success-icon" aria-hidden="true">✅</p>
			<h4><?php esc_html_e( 'Order Received!', 'custom-food-ordering' ); ?></h4>
			<p id="cfos-order-success-msg"></p>
		</div>
	</aside>
</div>
