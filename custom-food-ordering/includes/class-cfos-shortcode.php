<?php
/**
 * [cfos_menu] shortcode.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Renders the menu (grid or slider), item modal shell, and cart drawer.
 * Assets are enqueued from inside render() so the shortcode also works in
 * Elementor widgets, page builders, and widget areas where the post-content
 * has_shortcode() check can't see it.
 */
class CFOS_Shortcode {

	/**
	 * Whether the drawer/modal shells were already printed on this page
	 * (multiple shortcodes on one page share a single cart + checkout).
	 *
	 * @var bool
	 */
	private static $shell_rendered = false;

	/**
	 * Register the shortcode.
	 */
	public function init() {
		add_shortcode( 'cfos_menu', array( $this, 'render' ) );
		add_shortcode( 'cfos_track_order', array( $this, 'render_tracker' ) );
		add_shortcode( 'cfos_kitchen', array( $this, 'render_kitchen' ) );
	}

	/**
	 * Frontend Kitchen Display page. Visible to logged-in staff
	 * (edit_others_posts) or, when a Kitchen Access Key is configured, to a
	 * device opening the page with ?key=<the key> — meant for kitchen tablets
	 * that stay logged out.
	 *
	 * @return string
	 */
	public function render_kitchen() {
		$authorized = current_user_can( 'edit_others_posts' );
		$used_key   = '';

		if ( ! $authorized ) {
			$stored = (string) CFOS_Loader::get_settings()['kitchen_key'];
			$sent   = isset( $_GET['key'] ) ? sanitize_text_field( wp_unslash( $_GET['key'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- the key itself is the credential.
			if ( '' !== $stored && '' !== $sent && hash_equals( $stored, $sent ) ) {
				$authorized = true;
				$used_key   = $sent;
			}
		}

		if ( ! $authorized ) {
			return '<div class="cfos-kitchen-locked"><p>'
				. esc_html__( 'This page is for restaurant staff. Log in with a staff account, or open the link that includes the kitchen access key.', 'custom-food-ordering' )
				. '</p></div>';
		}

		CFOS_Assets::enqueue_kitchen( $used_key );

		$orders = CFOS_Orders::get_active_orders();
		ob_start();
		echo '<div class="cfos-kitchen-front">';
		require CFOS_PLUGIN_DIR . 'templates/admin-kitchen.php';
		echo '</div>';
		return ob_get_clean();
	}

	/**
	 * Render the order tracking form + timeline shell.
	 *
	 * @return string
	 */
	public function render_tracker() {
		CFOS_Assets::enqueue_frontend();
		ob_start();
		require CFOS_PLUGIN_DIR . 'templates/track-order.php';
		return ob_get_clean();
	}

	/**
	 * Render the menu.
	 *
	 * @param array $atts Shortcode attributes.
	 * @return string
	 */
	public function render( $atts ) {
		$atts = shortcode_atts(
			array(
				'category'   => '',
				'columns'    => '',      // '', '2', '3', '4'.
				'layout'     => 'grid',  // grid|slider.
				'direct_buy' => 'false',
			),
			$atts,
			'cfos_menu'
		);

		$columns    = in_array( $atts['columns'], array( '2', '3', '4' ), true ) ? (int) $atts['columns'] : 0;
		$layout     = 'slider' === $atts['layout'] ? 'slider' : 'grid';
		$direct_buy = filter_var( $atts['direct_buy'], FILTER_VALIDATE_BOOLEAN );

		// Enqueue here so builders (Elementor et al.) always get the assets.
		CFOS_Assets::enqueue_frontend();

		$args = array(
			'post_type'      => 'food_item',
			'post_status'    => 'publish',
			'posts_per_page' => 200,
			'orderby'        => 'menu_order title',
			'order'          => 'ASC',
			'no_found_rows'  => true,
		);
		if ( '' !== $atts['category'] ) {
			$args['tax_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_tax_query
				array(
					'taxonomy' => 'food_category',
					'field'    => 'slug',
					'terms'    => array_map( 'sanitize_title', explode( ',', $atts['category'] ) ),
				),
			);
		}

		$items      = ( new WP_Query( $args ) )->posts;
		$categories = array();
		if ( '' === $atts['category'] ) {
			$categories = get_terms(
				array(
					'taxonomy'   => 'food_category',
					'hide_empty' => true,
				)
			);
			if ( is_wp_error( $categories ) ) {
				$categories = array();
			}
		}

		ob_start();
		require CFOS_PLUGIN_DIR . 'templates/menu-grid.php';
		if ( ! self::$shell_rendered ) {
			self::$shell_rendered = true;
			require CFOS_PLUGIN_DIR . 'templates/cart-drawer.php';
		}
		return ob_get_clean();
	}
}
