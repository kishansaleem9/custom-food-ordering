<?php
/**
 * Customer database: auto-saved profiles, marketing list, CSV export.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Stores one cfos_customer post per phone number, updated on every order.
 * Renders the Customers admin page with WhatsApp quick-chat links and a CSV
 * export for offer campaigns.
 */
class CFOS_Customers {

	/**
	 * Register hooks.
	 */
	public function init() {
		add_action( 'init', array( $this, 'register_post_type' ) );
		add_action( 'cfos_after_order_created', array( $this, 'upsert_from_order' ), 10, 2 );
		add_action( 'admin_post_cfos_export_customers', array( $this, 'export_csv' ) );
	}

	/**
	 * Private data-only storage; the admin UI is our own page.
	 */
	public function register_post_type() {
		register_post_type(
			'cfos_customer',
			array(
				'public'              => false,
				'exclude_from_search' => true,
				'publicly_queryable'  => false,
				'show_ui'             => false,
				'show_in_rest'        => false,
				'supports'            => array( 'title' ),
				'capability_type'     => 'post',
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Digits-only phone key used for lookups.
	 *
	 * @param string $phone Raw phone.
	 * @return string
	 */
	public static function phone_key( $phone ) {
		return preg_replace( '/[^0-9]/', '', (string) $phone );
	}

	/**
	 * WhatsApp-ready international number. Pakistani local format (0XXX…)
	 * becomes 92XXX…; anything else passes through digits-only.
	 *
	 * @param string $phone Raw phone.
	 * @return string
	 */
	public static function whatsapp_number( $phone ) {
		$digits = self::phone_key( $phone );
		if ( strlen( $digits ) === 11 && '0' === $digits[0] ) {
			$digits = '92' . substr( $digits, 1 );
		}

		/**
		 * Filter the number used for wa.me links.
		 *
		 * @param string $digits International digits.
		 * @param string $phone  Original phone string.
		 */
		return apply_filters( 'cfos_whatsapp_number', $digits, $phone );
	}

	/**
	 * Find a customer post ID by phone.
	 *
	 * @param string $phone Raw phone.
	 * @return int 0 when not found.
	 */
	public static function find_by_phone( $phone ) {
		$key = self::phone_key( $phone );
		if ( '' === $key ) {
			return 0;
		}
		$found = get_posts(
			array(
				'post_type'      => 'cfos_customer',
				'post_status'    => 'publish',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_cfos_phone_key', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
				'meta_value'     => $key,              // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
			)
		);
		return $found ? (int) $found[0] : 0;
	}

	/**
	 * Create or refresh the customer profile after every order.
	 *
	 * @param int   $order_id Order ID.
	 * @param array $order    Validated order data.
	 */
	public function upsert_from_order( $order_id, $order ) {
		$key = self::phone_key( $order['customer_phone'] );
		if ( '' === $key ) {
			return;
		}

		$customer_id = self::find_by_phone( $order['customer_phone'] );

		if ( ! $customer_id ) {
			$customer_id = wp_insert_post(
				array(
					'post_type'   => 'cfos_customer',
					'post_status' => 'publish',
					'post_title'  => $order['customer_name'],
				)
			);
			if ( ! $customer_id || is_wp_error( $customer_id ) ) {
				return;
			}
			update_post_meta( $customer_id, '_cfos_phone_key', $key );
			update_post_meta( $customer_id, '_cfos_order_count', 0 );
			update_post_meta( $customer_id, '_cfos_total_spent', 0 );
		}

		// Latest details win; history counters accumulate.
		wp_update_post(
			array(
				'ID'         => $customer_id,
				'post_title' => $order['customer_name'],
			)
		);
		update_post_meta( $customer_id, '_cfos_name', $order['customer_name'] );
		update_post_meta( $customer_id, '_cfos_phone', $order['customer_phone'] );
		if ( '' !== $order['customer_address'] ) {
			update_post_meta( $customer_id, '_cfos_address', $order['customer_address'] );
		}
		if ( '' !== $order['delivery_zone'] ) {
			update_post_meta( $customer_id, '_cfos_zone', $order['delivery_zone'] );
		}
		update_post_meta( $customer_id, '_cfos_order_count', (int) get_post_meta( $customer_id, '_cfos_order_count', true ) + 1 );
		update_post_meta( $customer_id, '_cfos_total_spent', round( (float) get_post_meta( $customer_id, '_cfos_total_spent', true ) + (float) $order['total'], 2 ) );
		update_post_meta( $customer_id, '_cfos_last_order_id', (int) $order_id );
		update_post_meta( $customer_id, '_cfos_last_order_date', current_time( 'mysql' ) );

		/**
		 * Fires after a customer profile is created or updated from an order.
		 *
		 * @param int   $customer_id Customer post ID.
		 * @param int   $order_id    Order ID.
		 * @param array $order       Order data.
		 */
		do_action( 'cfos_customer_updated', $customer_id, $order_id, $order );
	}

	/**
	 * Query customers, newest activity first, optional name/phone search.
	 *
	 * @param string $search Search term.
	 * @return array[] Rows for the admin table / CSV.
	 */
	public static function get_customers( $search = '' ) {
		$args = array(
			'post_type'      => 'cfos_customer',
			'post_status'    => 'publish',
			'posts_per_page' => 500,
			'orderby'        => 'modified',
			'order'          => 'DESC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
		);
		if ( '' !== $search ) {
			$args['s'] = $search;
		}

		$ids = get_posts( $args );

		// Also match phone digits when the title search finds nothing.
		if ( empty( $ids ) && '' !== $search && self::phone_key( $search ) !== '' ) {
			unset( $args['s'] );
			$args['meta_query'] = array( // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query
				array(
					'key'     => '_cfos_phone_key',
					'value'   => self::phone_key( $search ),
					'compare' => 'LIKE',
				),
			);
			$ids = get_posts( $args );
		}

		$rows = array();
		foreach ( $ids as $id ) {
			$rows[] = array(
				'id'         => (int) $id,
				'name'       => (string) get_post_meta( $id, '_cfos_name', true ),
				'phone'      => (string) get_post_meta( $id, '_cfos_phone', true ),
				'address'    => (string) get_post_meta( $id, '_cfos_address', true ),
				'zone'       => (string) get_post_meta( $id, '_cfos_zone', true ),
				'orders'     => (int) get_post_meta( $id, '_cfos_order_count', true ),
				'spent'      => (float) get_post_meta( $id, '_cfos_total_spent', true ),
				'last_order' => (string) get_post_meta( $id, '_cfos_last_order_date', true ),
			);
		}
		return $rows;
	}

	/**
	 * Customers admin page (registered from CFOS_Admin).
	 */
	public static function render_admin_page() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'custom-food-ordering' ) );
		}

		$search = isset( $_GET['cfos_search'] ) ? sanitize_text_field( wp_unslash( $_GET['cfos_search'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only filter.
		$rows     = self::get_customers( $search );
		$currency = CFOS_Loader::get_settings()['currency'];

		$export_url = wp_nonce_url(
			admin_url( 'admin-post.php?action=cfos_export_customers' ),
			'cfos_export_customers'
		);
		?>
		<div class="wrap cfos-customers">
			<h1>
				<?php esc_html_e( 'Customers', 'custom-food-ordering' ); ?>
				<a href="<?php echo esc_url( $export_url ); ?>" class="page-title-action"><?php esc_html_e( 'Export CSV', 'custom-food-ordering' ); ?></a>
			</h1>
			<p class="description"><?php esc_html_e( 'Everyone who has ordered, saved automatically. Use WhatsApp to send offers, or export the CSV into any SMS/marketing tool.', 'custom-food-ordering' ); ?></p>

			<form method="get">
				<input type="hidden" name="page" value="cfos-customers" />
				<p class="search-box" style="float:none;margin:12px 0;">
					<input type="search" name="cfos_search" value="<?php echo esc_attr( $search ); ?>"
						placeholder="<?php esc_attr_e( 'Search name or phone…', 'custom-food-ordering' ); ?>" />
					<button class="button"><?php esc_html_e( 'Search', 'custom-food-ordering' ); ?></button>
				</p>
			</form>

			<table class="widefat striped">
				<thead>
					<tr>
						<th><?php esc_html_e( 'Name', 'custom-food-ordering' ); ?></th>
						<th><?php esc_html_e( 'Phone', 'custom-food-ordering' ); ?></th>
						<th><?php esc_html_e( 'Address', 'custom-food-ordering' ); ?></th>
						<th><?php esc_html_e( 'Orders', 'custom-food-ordering' ); ?></th>
						<th><?php esc_html_e( 'Total Spent', 'custom-food-ordering' ); ?></th>
						<th><?php esc_html_e( 'Last Order', 'custom-food-ordering' ); ?></th>
						<th></th>
					</tr>
				</thead>
				<tbody>
					<?php if ( empty( $rows ) ) : ?>
						<tr><td colspan="7"><?php esc_html_e( 'No customers yet.', 'custom-food-ordering' ); ?></td></tr>
					<?php endif; ?>
					<?php foreach ( $rows as $row ) : ?>
						<tr>
							<td><strong><?php echo esc_html( $row['name'] ); ?></strong></td>
							<td><?php echo esc_html( $row['phone'] ); ?></td>
							<td><?php echo esc_html( $row['address'] . ( $row['zone'] ? ' (' . $row['zone'] . ')' : '' ) ); ?></td>
							<td><?php echo esc_html( number_format_i18n( $row['orders'] ) ); ?></td>
							<td><?php echo esc_html( $currency . number_format_i18n( $row['spent'], 2 ) ); ?></td>
							<td><?php echo esc_html( $row['last_order'] ? mysql2date( get_option( 'date_format' ), $row['last_order'] ) : '—' ); ?></td>
							<td>
								<?php $wa = self::whatsapp_number( $row['phone'] ); ?>
								<?php if ( '' !== $wa ) : ?>
									<a class="button" target="_blank" rel="noopener"
										href="<?php echo esc_url( 'https://wa.me/' . rawurlencode( $wa ) ); ?>">
										<?php esc_html_e( 'WhatsApp', 'custom-food-ordering' ); ?>
									</a>
								<?php endif; ?>
							</td>
						</tr>
					<?php endforeach; ?>
				</tbody>
			</table>
		</div>
		<?php
	}

	/**
	 * Stream the customer list as CSV (admin-post handler).
	 */
	public function export_csv() {
		if ( ! current_user_can( 'edit_others_posts' ) ) {
			wp_die( esc_html__( 'Insufficient permissions.', 'custom-food-ordering' ) );
		}
		check_admin_referer( 'cfos_export_customers' );

		$rows = self::get_customers();

		nocache_headers();
		header( 'Content-Type: text/csv; charset=utf-8' );
		header( 'Content-Disposition: attachment; filename=cfos-customers-' . gmdate( 'Y-m-d' ) . '.csv' );

		$out = fopen( 'php://output', 'w' );
		fputcsv( $out, array( 'Name', 'Phone', 'Address', 'Zone', 'Orders', 'Total Spent', 'Last Order' ) );
		foreach ( $rows as $row ) {
			fputcsv(
				$out,
				array(
					$row['name'],
					$row['phone'],
					$row['address'],
					$row['zone'],
					$row['orders'],
					$row['spent'],
					$row['last_order'],
				)
			);
		}
		fclose( $out ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose
		exit;
	}
}
