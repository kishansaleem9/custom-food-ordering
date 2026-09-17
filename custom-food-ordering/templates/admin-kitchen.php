<?php
/**
 * Kitchen dashboard template. Variable in scope: $orders (array of order arrays).
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

$cfos_currency = CFOS_Loader::get_settings()['currency'];
$cfos_last_id  = 0;
foreach ( $orders as $cfos_order ) {
	$cfos_last_id = max( $cfos_last_id, $cfos_order['id'] );
}
?>
<div class="wrap cfos-kitchen" id="cfos-kitchen" data-last-id="<?php echo esc_attr( $cfos_last_id ); ?>">
	<h1>
		<?php esc_html_e( 'Kitchen Orders', 'custom-food-ordering' ); ?>
		<span class="cfos-kitchen__live" id="cfos-kitchen-live">● <?php esc_html_e( 'Live', 'custom-food-ordering' ); ?></span>
	</h1>
	<p class="description"><?php esc_html_e( 'This board refreshes every 10 seconds. New pending orders trigger a sound alert.', 'custom-food-ordering' ); ?></p>

	<div id="cfos-kitchen-board" class="cfos-kitchen__board">
		<?php if ( empty( $orders ) ) : ?>
			<p class="cfos-kitchen__empty"><?php esc_html_e( 'No active orders.', 'custom-food-ordering' ); ?></p>
		<?php endif; ?>

		<?php foreach ( $orders as $cfos_order ) : ?>
			<div class="cfos-order-card cfos-order-card--<?php echo esc_attr( $cfos_order['status'] ); ?>"
				data-order-id="<?php echo esc_attr( $cfos_order['id'] ); ?>"
				data-order-type="<?php echo esc_attr( $cfos_order['order_type'] ); ?>">
				<?php
				$cfos_status_labels = array(
					'pending'    => __( 'Pending', 'custom-food-ordering' ),
					'preparing'  => __( 'Preparing', 'custom-food-ordering' ),
					'on_the_way' => __( 'On the Way', 'custom-food-ordering' ),
					'completed'  => __( 'Completed', 'custom-food-ordering' ),
					'cancelled'  => __( 'Cancelled', 'custom-food-ordering' ),
				);
				?>
				<div class="cfos-order-card__head">
					<strong>#<?php echo esc_html( $cfos_order['id'] ); ?> — <?php echo esc_html( $cfos_order['name'] ); ?></strong>
					<span class="cfos-order-card__status">
						<?php echo esc_html( isset( $cfos_status_labels[ $cfos_order['status'] ] ) ? $cfos_status_labels[ $cfos_order['status'] ] : $cfos_order['status'] ); ?>
					</span>
				</div>
				<ul class="cfos-order-card__items">
					<?php foreach ( $cfos_order['items'] as $cfos_line ) : ?>
						<li>
							<?php echo esc_html( $cfos_line['qty'] . ' × ' . $cfos_line['name'] ); ?>
							<?php if ( ! empty( $cfos_line['modifiers'] ) ) : ?>
								<small>(<?php echo esc_html( implode( ', ', wp_list_pluck( $cfos_line['modifiers'], 'option' ) ) ); ?>)</small>
							<?php endif; ?>
						</li>
					<?php endforeach; ?>
				</ul>
				<div class="cfos-order-card__meta">
					<span><?php echo esc_html( 'delivery' === $cfos_order['order_type'] ? __( 'Delivery', 'custom-food-ordering' ) : __( 'Pickup', 'custom-food-ordering' ) ); ?></span>
					<span><?php echo esc_html( $cfos_order['phone'] ); ?></span>
					<strong><?php echo esc_html( $cfos_currency . number_format_i18n( $cfos_order['total'], 2 ) ); ?></strong>
				</div>
				<div class="cfos-order-card__payment">
					<?php
					$cfos_pay_labels = array(
						'paid'                 => __( 'Paid', 'custom-food-ordering' ),
						'pending_verification' => __( 'Needs Verification', 'custom-food-ordering' ),
						'unpaid'               => __( 'Unpaid (online)', 'custom-food-ordering' ),
						'cod'                  => __( 'Collect on Delivery', 'custom-food-ordering' ),
					);
					$cfos_pay_status = isset( $cfos_pay_labels[ $cfos_order['payment_status'] ] ) ? $cfos_order['payment_status'] : 'cod';
					?>
					<span class="cfos-pay-badge cfos-pay-badge--<?php echo esc_attr( $cfos_pay_status ); ?>">
						<?php echo esc_html( $cfos_pay_labels[ $cfos_pay_status ] ); ?>
					</span>
					<?php
					$cfos_pay_bits = array( $cfos_order['payment'] );
					if ( '' !== $cfos_order['transaction_id'] ) {
						$cfos_pay_bits[] = __( 'TID:', 'custom-food-ordering' ) . ' ' . $cfos_order['transaction_id'];
					}
					if ( '' !== $cfos_order['zone'] ) {
						$cfos_pay_bits[] = __( 'Zone:', 'custom-food-ordering' ) . ' ' . $cfos_order['zone'];
					}
					echo esc_html( implode( ' · ', $cfos_pay_bits ) );
					?>
					<?php if ( '' !== $cfos_order['screenshot'] ) : ?>
						<a class="cfos-pay-screenshot" href="<?php echo esc_url( $cfos_order['screenshot_full'] ); ?>" target="_blank" rel="noopener">
							<img src="<?php echo esc_url( $cfos_order['screenshot'] ); ?>" alt="<?php esc_attr_e( 'Payment screenshot', 'custom-food-ordering' ); ?>" />
						</a>
					<?php endif; ?>
				</div>
				<?php if ( 'delivery' === $cfos_order['order_type'] && '' !== $cfos_order['address'] ) : ?>
					<p class="cfos-order-card__address"><?php echo esc_html( $cfos_order['address'] ); ?></p>
				<?php endif; ?>
				<div class="cfos-order-card__eta" data-cfos-eta-wrap>
					<span><?php esc_html_e( 'ETA', 'custom-food-ordering' ); ?></span>
					<button type="button" class="button" data-cfos-eta="-5" aria-label="<?php esc_attr_e( 'Reduce ETA by 5 minutes', 'custom-food-ordering' ); ?>">&minus;5</button>
					<strong data-cfos-eta-value><?php echo esc_html( $cfos_order['eta_minutes'] ); ?></strong><?php esc_html_e( 'm', 'custom-food-ordering' ); ?>
					<button type="button" class="button" data-cfos-eta="5" aria-label="<?php esc_attr_e( 'Increase ETA by 5 minutes', 'custom-food-ordering' ); ?>">+5</button>
				</div>
				<div class="cfos-order-card__actions">
					<?php if ( 'pending' === $cfos_order['status'] ) : ?>
						<button type="button" class="button button-primary" data-cfos-status="preparing"><?php esc_html_e( 'Start Preparing', 'custom-food-ordering' ); ?></button>
					<?php endif; ?>
					<?php if ( 'preparing' === $cfos_order['status'] && 'delivery' === $cfos_order['order_type'] ) : ?>
						<button type="button" class="button button-primary" data-cfos-status="on_the_way"><?php esc_html_e( 'On the Way', 'custom-food-ordering' ); ?></button>
					<?php endif; ?>
					<button type="button" class="button" data-cfos-status="completed"><?php esc_html_e( 'Complete', 'custom-food-ordering' ); ?></button>
					<?php if ( 'paid' !== $cfos_pay_status ) : ?>
						<button type="button" class="button" data-cfos-pay="paid"><?php esc_html_e( 'Mark Paid', 'custom-food-ordering' ); ?></button>
					<?php endif; ?>
					<button type="button" class="button button-link-delete" data-cfos-status="cancelled"><?php esc_html_e( 'Cancel', 'custom-food-ordering' ); ?></button>
				</div>
			</div>
		<?php endforeach; ?>
	</div>
</div>
