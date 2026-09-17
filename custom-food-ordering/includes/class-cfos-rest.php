<?php
/**
 * REST API: cfos/v1 namespace.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Public menu endpoint plus authenticated order management, useful for the
 * central API and headless clients.
 */
class CFOS_REST {

	const NS = 'cfos/v1';

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'rest_api_init', array( $this, 'register_routes' ) );
	}

	/**
	 * Route definitions.
	 */
	public function register_routes() {
		register_rest_route(
			self::NS,
			'/menu',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_menu' ),
				'permission_callback' => '__return_true', // Menu data is public.
			)
		);

		register_rest_route(
			self::NS,
			'/orders',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_orders' ),
				'permission_callback' => array( $this, 'can_manage_orders' ),
				'args'                => array(
					'after_id' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NS,
			'/orders/(?P<id>\d+)/status',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'set_order_status' ),
				'permission_callback' => array( $this, 'can_manage_orders' ),
				'args'                => array(
					'id'     => array(
						'type'              => 'integer',
						'required'          => true,
						'sanitize_callback' => 'absint',
					),
					'status' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_key',
						'validate_callback' => function ( $value ) {
							return in_array( $value, CFOS_Orders::STATUSES, true );
						},
					),
				),
			)
		);
	}

	/**
	 * Permission callback for order routes.
	 *
	 * @return bool
	 */
	public function can_manage_orders() {
		return current_user_can( 'edit_others_posts' );
	}

	/**
	 * GET /menu — categories with their published items.
	 *
	 * @return WP_REST_Response
	 */
	public function get_menu() {
		$items = get_posts(
			array(
				'post_type'      => 'food_item',
				'post_status'    => 'publish',
				'posts_per_page' => 200,
				'orderby'        => 'menu_order title',
				'order'          => 'ASC',
			)
		);

		$data = array();
		foreach ( $items as $item ) {
			$terms       = get_the_terms( $item, 'food_category' );
			$pricing     = CFOS_CPT::get_item_price( $item->ID );
			$ingredients = (string) get_post_meta( $item->ID, CFOS_CPT::META_INGREDIENTS, true );
			$data[]      = array(
				'id'            => $item->ID,
				'name'          => $item->post_title,
				'description'   => '' !== $ingredients ? $ingredients : wp_strip_all_tags( $item->post_content ),
				'price'         => $pricing['effective'],
				'regular_price' => $pricing['regular'],
				'sale_price'    => $pricing['on_sale'] ? $pricing['sale'] : null,
				'prep_time'     => (int) get_post_meta( $item->ID, CFOS_CPT::META_PREP_TIME, true ),
				'addons'        => CFOS_CPT::get_item_addons( $item->ID ),
				'categories'    => ( $terms && ! is_wp_error( $terms ) ) ? wp_list_pluck( $terms, 'name' ) : array(),
				'image'         => get_the_post_thumbnail_url( $item, 'medium_large' ),
			);
		}

		return rest_ensure_response( array( 'items' => $data ) );
	}

	/**
	 * GET /orders — active kitchen orders.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_orders( $request ) {
		return rest_ensure_response(
			array( 'orders' => CFOS_Orders::get_active_orders( (int) $request['after_id'] ) )
		);
	}

	/**
	 * POST /orders/{id}/status — update an order's status.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function set_order_status( $request ) {
		$result = CFOS_Orders::update_status( (int) $request['id'], (string) $request['status'] );
		if ( is_wp_error( $result ) ) {
			$result->add_data( array( 'status' => 400 ) );
			return $result;
		}
		return rest_ensure_response( CFOS_Orders::to_array( (int) $request['id'] ) );
	}
}
