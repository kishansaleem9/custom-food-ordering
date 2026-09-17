<?php
/**
 * Order tracking: lookup form + timeline shell (filled by frontend.js).
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;
?>
<div class="cfos-tracker" id="cfos-tracker" data-cfos-tracker>
	<form class="cfos-tracker__form" id="cfos-tracker-form">
		<h3><?php esc_html_e( 'Track Your Order', 'custom-food-ordering' ); ?></h3>
		<div class="cfos-tracker__fields">
			<p>
				<label for="cfos-track-id"><?php esc_html_e( 'Order Number', 'custom-food-ordering' ); ?></label>
				<input type="number" min="1" id="cfos-track-id" required
					placeholder="<?php esc_attr_e( 'e.g. 128', 'custom-food-ordering' ); ?>" />
			</p>
			<p>
				<label for="cfos-track-phone"><?php esc_html_e( 'Phone Number', 'custom-food-ordering' ); ?></label>
				<input type="tel" id="cfos-track-phone" required
					placeholder="<?php esc_attr_e( 'The number you ordered with', 'custom-food-ordering' ); ?>" />
			</p>
		</div>
		<div class="cfos-tracker__notice" id="cfos-tracker-notice" hidden role="alert"></div>
		<button type="submit" class="cfos-btn cfos-btn--primary"><?php esc_html_e( 'Track Order', 'custom-food-ordering' ); ?></button>
	</form>

	<div class="cfos-tracker__result" id="cfos-tracker-result" hidden>
		<div class="cfos-tracker__head">
			<h3 id="cfos-tracker-title"></h3>
			<p class="cfos-tracker__eta" id="cfos-tracker-eta"></p>
		</div>
		<ol class="cfos-timeline" id="cfos-timeline"></ol>
		<p class="cfos-tracker__items" id="cfos-tracker-items"></p>
	</div>
</div>
