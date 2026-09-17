<?php
/**
 * Menu template. Variables in scope from CFOS_Shortcode::render():
 * $items (WP_Post[]), $categories (WP_Term[]), $columns (int, 0 = auto),
 * $layout ('grid'|'slider'), $direct_buy (bool).
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

$cfos_currency  = CFOS_Loader::get_settings()['currency'];
$cfos_img_style = CFOS_Assets::image_style();

$cfos_classes = array( 'cfos-menu', 'cfos-menu--' . $layout );
if ( $columns ) {
	$cfos_classes[] = 'cfos-cols-' . $columns;
}
?>
<div class="<?php echo esc_attr( implode( ' ', $cfos_classes ) ); ?>"
	data-cfos-menu
	data-img-style="<?php echo esc_attr( $cfos_img_style ); ?>"
	data-direct-buy="<?php echo $direct_buy ? '1' : '0'; ?>">

	<?php if ( ! empty( $categories ) && 'grid' === $layout ) : ?>
	<nav class="cfos-filters" aria-label="<?php esc_attr_e( 'Menu categories', 'custom-food-ordering' ); ?>">
		<button type="button" class="cfos-filter is-active" data-cfos-filter="all">
			<?php esc_html_e( 'All', 'custom-food-ordering' ); ?>
		</button>
		<?php foreach ( $categories as $category ) : ?>
			<button type="button" class="cfos-filter" data-cfos-filter="<?php echo esc_attr( $category->slug ); ?>">
				<?php echo esc_html( $category->name ); ?>
			</button>
		<?php endforeach; ?>
	</nav>
	<?php endif; ?>

	<div class="cfos-grid" data-cfos-grid>
		<?php foreach ( $items as $item ) : ?>
			<?php
			$cfos_pricing   = CFOS_CPT::get_item_price( $item->ID );
			$cfos_prep_time = (int) get_post_meta( $item->ID, CFOS_CPT::META_PREP_TIME, true );
			$cfos_config    = CFOS_CPT::get_modifier_config( $item->ID );
			$cfos_desc      = get_post_meta( $item->ID, CFOS_CPT::META_INGREDIENTS, true );
			if ( '' === $cfos_desc ) {
				$cfos_desc = wp_trim_words( wp_strip_all_tags( $item->post_content ), 20 );
			}
			$cfos_terms = get_the_terms( $item, 'food_category' );
			$cfos_slugs = ( $cfos_terms && ! is_wp_error( $cfos_terms ) ) ? wp_list_pluck( $cfos_terms, 'slug' ) : array();
			?>
			<article class="cfos-card"
				data-cfos-categories="<?php echo esc_attr( implode( ' ', $cfos_slugs ) ); ?>"
				data-cfos-item="<?php
					echo esc_attr(
						wp_json_encode(
							array(
								'id'        => $item->ID,
								'name'      => $item->post_title,
								'price'     => $cfos_pricing['effective'],
								'modifiers' => $cfos_config,
							)
						)
					);
				?>">
				<?php if ( has_post_thumbnail( $item ) ) : ?>
					<div class="cfos-card__media"><?php echo get_the_post_thumbnail( $item, 'medium_large' ); ?></div>
				<?php else : ?>
					<div class="cfos-card__media cfos-card__media--empty" aria-hidden="true">🍽️</div>
				<?php endif; ?>
				<div class="cfos-card__body">
					<h3 class="cfos-card__title"><?php echo esc_html( $item->post_title ); ?></h3>
					<?php if ( '' !== $cfos_desc ) : ?>
						<div class="cfos-card__desc"><?php echo esc_html( $cfos_desc ); ?></div>
					<?php endif; ?>
					<div class="cfos-card__meta">
						<span class="cfos-card__price">
							<?php if ( $cfos_pricing['on_sale'] ) : ?>
								<del><?php echo esc_html( $cfos_currency . number_format_i18n( $cfos_pricing['regular'], 2 ) ); ?></del>
							<?php endif; ?>
							<?php echo esc_html( $cfos_currency . number_format_i18n( $cfos_pricing['effective'], 2 ) ); ?>
						</span>
						<?php if ( $cfos_prep_time > 0 ) : ?>
							<span class="cfos-card__prep">
								<?php
								/* translators: %d: preparation time in minutes. */
								echo esc_html( sprintf( __( '~%d min', 'custom-food-ordering' ), $cfos_prep_time ) );
								?>
							</span>
						<?php endif; ?>
					</div>
					<button type="button" class="cfos-btn cfos-btn--add" data-cfos-add>
						<?php echo $direct_buy ? esc_html__( 'Order Now', 'custom-food-ordering' ) : esc_html__( 'Add to Order', 'custom-food-ordering' ); ?>
					</button>
				</div>
			</article>
		<?php endforeach; ?>

		<?php if ( empty( $items ) ) : ?>
			<p class="cfos-empty"><?php esc_html_e( 'No menu items available yet.', 'custom-food-ordering' ); ?></p>
		<?php endif; ?>
	</div>
</div>
