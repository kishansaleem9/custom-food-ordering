<?php
/**
 * Custom post types, taxonomy, and food item meta boxes.
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

/**
 * Registers food_item / food_order CPTs, the food_category taxonomy, and the
 * v2 meta boxes: regular/sale price, ingredients, and an add-ons repeater.
 */
class CFOS_CPT {

	const META_PRICE       = '_cfos_price';        // Regular price.
	const META_SALE_PRICE  = '_cfos_sale_price';
	const META_INGREDIENTS = '_cfos_ingredients';
	const META_ADDONS      = '_cfos_addons';       // v2 flat repeater: [{name, price}].
	const META_MODIFIERS   = '_cfos_modifiers';    // Legacy v1 grouped JSON (read-only fallback).
	const META_PREP_TIME   = '_cfos_prep_time';

	/**
	 * Hook everything up.
	 */
	public function init() {
		add_action( 'init', array( $this, 'register_post_types' ) );
		add_action( 'init', array( $this, 'register_taxonomies' ) );
		add_action( 'add_meta_boxes', array( $this, 'add_meta_boxes' ) );
		add_action( 'save_post_food_item', array( $this, 'save_food_item_meta' ), 10, 2 );
		add_filter( 'manage_food_item_posts_columns', array( $this, 'admin_columns' ) );
		add_action( 'manage_food_item_posts_custom_column', array( $this, 'admin_column_content' ), 10, 2 );

		// Food items use the classic editor: themes/builders that restyle the
		// block editor often hide the meta-box area, which makes the price and
		// add-on fields unreachable. The classic editor always shows them.
		add_filter( 'use_block_editor_for_post_type', array( $this, 'disable_block_editor' ), 100, 2 );
	}

	/**
	 * Force the classic editor for food_item so the details meta box is
	 * always visible regardless of theme/builder editor customizations.
	 *
	 * @param bool   $use_block_editor Whether to use the block editor.
	 * @param string $post_type        Post type being edited.
	 * @return bool
	 */
	public function disable_block_editor( $use_block_editor, $post_type ) {
		if ( 'food_item' === $post_type ) {
			return false;
		}
		return $use_block_editor;
	}

	/**
	 * Add a Price column to the Food Items list so unset prices are obvious.
	 *
	 * @param array $columns Existing columns.
	 * @return array
	 */
	public function admin_columns( $columns ) {
		$new = array();
		foreach ( $columns as $key => $label ) {
			$new[ $key ] = $label;
			if ( 'title' === $key ) {
				$new['cfos_price'] = __( 'Price', 'custom-food-ordering' );
			}
		}
		return $new;
	}

	/**
	 * Render the Price column.
	 *
	 * @param string $column  Column key.
	 * @param int    $post_id Post ID.
	 */
	public function admin_column_content( $column, $post_id ) {
		if ( 'cfos_price' !== $column ) {
			return;
		}
		$pricing  = self::get_item_price( $post_id );
		$currency = CFOS_Loader::get_settings()['currency'];

		if ( $pricing['regular'] <= 0 ) {
			echo '<span style="color:#b91c1c;font-weight:600;">' . esc_html__( 'No price set!', 'custom-food-ordering' ) . '</span>';
			return;
		}
		if ( $pricing['on_sale'] ) {
			echo '<del>' . esc_html( $currency . number_format_i18n( $pricing['regular'], 2 ) ) . '</del> ';
		}
		echo '<strong>' . esc_html( $currency . number_format_i18n( $pricing['effective'], 2 ) ) . '</strong>';
	}

	/**
	 * Register the food_item and food_order post types.
	 */
	public function register_post_types() {
		register_post_type(
			'food_item',
			array(
				'labels'       => array(
					'name'          => __( 'Food Items', 'custom-food-ordering' ),
					'singular_name' => __( 'Food Item', 'custom-food-ordering' ),
					'add_new_item'  => __( 'Add New Food Item', 'custom-food-ordering' ),
					'edit_item'     => __( 'Edit Food Item', 'custom-food-ordering' ),
				),
				'public'       => true,
				'has_archive'  => false,
				'menu_icon'    => 'dashicons-food',
				'supports'     => array( 'title', 'editor', 'thumbnail' ),
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'food-item' ),
			)
		);

		// Orders hold customer PII: never public, admin UI only.
		register_post_type(
			'food_order',
			array(
				'labels'              => array(
					'name'          => __( 'Food Orders', 'custom-food-ordering' ),
					'singular_name' => __( 'Food Order', 'custom-food-ordering' ),
				),
				'public'              => false,
				'exclude_from_search' => true,
				'publicly_queryable'  => false,
				'show_ui'             => true,
				'show_in_menu'        => false,
				'show_in_rest'        => false,
				'supports'            => array( 'title' ),
				'capability_type'     => 'post',
				'capabilities'        => array(
					'create_posts' => 'do_not_allow',
				),
				'map_meta_cap'        => true,
			)
		);
	}

	/**
	 * Register the food_category taxonomy.
	 */
	public function register_taxonomies() {
		register_taxonomy(
			'food_category',
			'food_item',
			array(
				'labels'       => array(
					'name'          => __( 'Food Categories', 'custom-food-ordering' ),
					'singular_name' => __( 'Food Category', 'custom-food-ordering' ),
				),
				'hierarchical' => true,
				'public'       => true,
				'show_in_rest' => true,
				'rewrite'      => array( 'slug' => 'food-category' ),
			)
		);
	}

	/**
	 * Seed default categories (activation only).
	 */
	public function seed_default_terms() {
		foreach ( array( 'Appetizers', 'Mains', 'Drinks' ) as $term ) {
			if ( ! term_exists( $term, 'food_category' ) ) {
				wp_insert_term( $term, 'food_category' );
			}
		}
	}

	/* ---------------------------------------------------------------------
	 * Price / add-on accessors (single source of truth for frontend + orders)
	 * ------------------------------------------------------------------- */

	/**
	 * Get the pricing for an item.
	 *
	 * @param int $item_id Item ID.
	 * @return array{regular:float,sale:float,effective:float,on_sale:bool}
	 */
	public static function get_item_price( $item_id ) {
		$regular = round( max( 0, (float) get_post_meta( $item_id, self::META_PRICE, true ) ), 2 );
		$sale    = round( max( 0, (float) get_post_meta( $item_id, self::META_SALE_PRICE, true ) ), 2 );
		$on_sale = $sale > 0 && $sale < $regular;

		return array(
			'regular'   => $regular,
			'sale'      => $sale,
			'effective' => $on_sale ? $sale : $regular,
			'on_sale'   => $on_sale,
		);
	}

	/**
	 * Flat add-on list for an item: [{name, price}].
	 *
	 * Reads the v2 repeater meta; falls back to flattening legacy v1 grouped
	 * modifiers so existing items keep working after the upgrade.
	 *
	 * @param int $item_id Item ID.
	 * @return array<int,array{name:string,price:float}>
	 */
	public static function get_item_addons( $item_id ) {
		$addons = get_post_meta( $item_id, self::META_ADDONS, true );
		if ( is_array( $addons ) && ! empty( $addons ) ) {
			return $addons;
		}

		// Legacy fallback: flatten v1 groups into a single add-on list.
		$legacy = get_post_meta( $item_id, self::META_MODIFIERS, true );
		$flat   = array();
		if ( is_array( $legacy ) ) {
			foreach ( $legacy as $group ) {
				if ( empty( $group['options'] ) || ! is_array( $group['options'] ) ) {
					continue;
				}
				$label = isset( $group['label'] ) ? (string) $group['label'] : '';
				foreach ( $group['options'] as $option ) {
					if ( ! isset( $option['name'] ) ) {
						continue;
					}
					$flat[] = array(
						'name'  => $label ? $label . ': ' . $option['name'] : (string) $option['name'],
						'price' => isset( $option['price'] ) ? round( (float) $option['price'], 2 ) : 0.0,
					);
				}
			}
		}
		return $flat;
	}

	/**
	 * Modifier config in the grouped shape order validation and the frontend
	 * modal consume: a single optional multi-select "Add-ons" group.
	 *
	 * @param int $item_id Item ID.
	 * @return array
	 */
	public static function get_modifier_config( $item_id ) {
		$addons = self::get_item_addons( $item_id );
		if ( empty( $addons ) ) {
			return array();
		}
		return array(
			array(
				'label'    => __( 'Add-ons', 'custom-food-ordering' ),
				'required' => false,
				'multiple' => true,
				'options'  => $addons,
			),
		);
	}

	/* ---------------------------------------------------------------------
	 * Meta boxes
	 * ------------------------------------------------------------------- */

	/**
	 * Register the food item details meta box.
	 */
	public function add_meta_boxes() {
		add_meta_box(
			'cfos_food_item_details',
			__( 'Food Item Details', 'custom-food-ordering' ),
			array( $this, 'render_food_item_meta_box' ),
			'food_item',
			'normal',
			'high'
		);
	}

	/**
	 * Render price, sale price, ingredients, prep time, and the add-ons repeater.
	 *
	 * @param WP_Post $post Current post.
	 */
	public function render_food_item_meta_box( $post ) {
		wp_nonce_field( 'cfos_save_food_item', 'cfos_food_item_nonce' );

		$price       = get_post_meta( $post->ID, self::META_PRICE, true );
		$sale_price  = get_post_meta( $post->ID, self::META_SALE_PRICE, true );
		$ingredients = get_post_meta( $post->ID, self::META_INGREDIENTS, true );
		$prep_time   = get_post_meta( $post->ID, self::META_PREP_TIME, true );
		$addons      = self::get_item_addons( $post->ID );
		$currency    = CFOS_Loader::get_settings()['currency'];
		?>
		<div class="cfos-meta">
			<div class="cfos-meta__row">
				<p>
					<label for="cfos_price"><strong>
						<?php
						/* translators: %s: currency symbol. */
						echo esc_html( sprintf( __( 'Regular Price (%s)', 'custom-food-ordering' ), trim( $currency ) ) );
						?>
					</strong></label><br />
					<input type="number" step="0.01" min="0" id="cfos_price" name="cfos_price"
						value="<?php echo esc_attr( $price ); ?>" />
				</p>
				<p>
					<label for="cfos_sale_price"><strong><?php esc_html_e( 'Sale Price (optional)', 'custom-food-ordering' ); ?></strong></label><br />
					<input type="number" step="0.01" min="0" id="cfos_sale_price" name="cfos_sale_price"
						value="<?php echo esc_attr( $sale_price ); ?>" />
					<span class="description"><?php esc_html_e( 'Shown as the current price when lower than the regular price.', 'custom-food-ordering' ); ?></span>
				</p>
				<p>
					<label for="cfos_prep_time"><strong><?php esc_html_e( 'Preparation Time (minutes)', 'custom-food-ordering' ); ?></strong></label><br />
					<input type="number" step="1" min="0" id="cfos_prep_time" name="cfos_prep_time"
						value="<?php echo esc_attr( $prep_time ); ?>" />
				</p>
			</div>

			<p>
				<label for="cfos_ingredients"><strong><?php esc_html_e( 'Item Description / Ingredients', 'custom-food-ordering' ); ?></strong></label><br />
				<textarea id="cfos_ingredients" name="cfos_ingredients" rows="3" class="large-text"
					placeholder="<?php esc_attr_e( 'e.g. Beef patty, cheddar, lettuce, house sauce', 'custom-food-ordering' ); ?>"><?php echo esc_textarea( $ingredients ); ?></textarea>
			</p>

			<h4><?php esc_html_e( 'Add-ons / Modifiers', 'custom-food-ordering' ); ?></h4>
			<p class="description"><?php esc_html_e( 'Optional extras the customer can pick. Leave the price at 0 for free options.', 'custom-food-ordering' ); ?></p>

			<table class="widefat cfos-repeater" id="cfos-addons-repeater" data-cfos-repeater>
				<thead>
					<tr>
						<th><?php esc_html_e( 'Option Name', 'custom-food-ordering' ); ?></th>
						<th class="cfos-repeater__price">
							<?php
							/* translators: %s: currency symbol. */
							echo esc_html( sprintf( __( 'Extra Price (%s)', 'custom-food-ordering' ), trim( $currency ) ) );
							?>
						</th>
						<th class="cfos-repeater__actions"></th>
					</tr>
				</thead>
				<tbody>
					<?php foreach ( $addons as $index => $addon ) : ?>
						<tr>
							<td><input type="text" name="cfos_addon_name[]" class="regular-text"
								value="<?php echo esc_attr( $addon['name'] ); ?>" /></td>
							<td><input type="number" step="0.01" min="0" name="cfos_addon_price[]"
								value="<?php echo esc_attr( $addon['price'] ); ?>" /></td>
							<td><button type="button" class="button-link-delete" data-cfos-repeater-remove aria-label="<?php esc_attr_e( 'Remove add-on', 'custom-food-ordering' ); ?>">&times;</button></td>
						</tr>
					<?php endforeach; ?>
				</tbody>
				<tfoot>
					<tr>
						<td colspan="3">
							<button type="button" class="button" data-cfos-repeater-add
								data-cfos-repeater-row='<tr><td><input type="text" name="cfos_addon_name[]" class="regular-text" /></td><td><input type="number" step="0.01" min="0" name="cfos_addon_price[]" value="0" /></td><td><button type="button" class="button-link-delete" data-cfos-repeater-remove>&times;</button></td></tr>'>
								<?php esc_html_e( '+ Add Option', 'custom-food-ordering' ); ?>
							</button>
						</td>
					</tr>
				</tfoot>
			</table>
		</div>
		<?php
	}

	/**
	 * Persist meta box fields with full validation.
	 *
	 * @param int     $post_id Post ID.
	 * @param WP_Post $post    Post object.
	 */
	public function save_food_item_meta( $post_id, $post ) {
		if ( ! isset( $_POST['cfos_food_item_nonce'] )
			|| ! wp_verify_nonce( sanitize_key( wp_unslash( $_POST['cfos_food_item_nonce'] ) ), 'cfos_save_food_item' ) ) {
			return;
		}
		if ( defined( 'DOING_AUTOSAVE' ) && DOING_AUTOSAVE ) {
			return;
		}
		if ( wp_is_post_revision( $post_id ) || 'food_item' !== $post->post_type ) {
			return;
		}
		if ( ! current_user_can( 'edit_post', $post_id ) ) {
			return;
		}

		if ( isset( $_POST['cfos_price'] ) ) {
			update_post_meta( $post_id, self::META_PRICE, round( max( 0, (float) wp_unslash( $_POST['cfos_price'] ) ), 2 ) );
		}

		if ( isset( $_POST['cfos_sale_price'] ) ) {
			$sale = round( max( 0, (float) wp_unslash( $_POST['cfos_sale_price'] ) ), 2 );
			if ( $sale > 0 ) {
				update_post_meta( $post_id, self::META_SALE_PRICE, $sale );
			} else {
				delete_post_meta( $post_id, self::META_SALE_PRICE );
			}
		}

		if ( isset( $_POST['cfos_ingredients'] ) ) {
			update_post_meta( $post_id, self::META_INGREDIENTS, sanitize_textarea_field( wp_unslash( $_POST['cfos_ingredients'] ) ) );
		}

		if ( isset( $_POST['cfos_prep_time'] ) ) {
			update_post_meta( $post_id, self::META_PREP_TIME, absint( wp_unslash( $_POST['cfos_prep_time'] ) ) );
		}

		// Add-ons repeater: paired name/price arrays; empty names are dropped.
		$names  = isset( $_POST['cfos_addon_name'] ) && is_array( $_POST['cfos_addon_name'] )
			? array_map( 'sanitize_text_field', wp_unslash( $_POST['cfos_addon_name'] ) ) : array();
		$prices = isset( $_POST['cfos_addon_price'] ) && is_array( $_POST['cfos_addon_price'] )
			? array_map( 'floatval', wp_unslash( $_POST['cfos_addon_price'] ) ) : array();

		$addons = array();
		foreach ( $names as $index => $name ) {
			$name = trim( $name );
			if ( '' === $name ) {
				continue;
			}
			$addons[] = array(
				'name'  => $name,
				'price' => isset( $prices[ $index ] ) ? round( max( 0, $prices[ $index ] ), 2 ) : 0.0,
			);
		}

		if ( ! empty( $addons ) ) {
			update_post_meta( $post_id, self::META_ADDONS, $addons );
			// The v2 repeater supersedes any legacy grouped config.
			delete_post_meta( $post_id, self::META_MODIFIERS );
		} else {
			delete_post_meta( $post_id, self::META_ADDONS );
		}
	}
}
