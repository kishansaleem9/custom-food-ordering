<?php
/**
 * Uninstall: remove plugin options. Order and menu data is intentionally
 * preserved (business records); define CFOS_REMOVE_ALL_DATA as true in
 * wp-config.php before uninstalling to purge posts as well.
 *
 * @package CFOS
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

delete_option( 'cfos_settings' );
delete_option( 'cfos_webhook_secret' );

if ( defined( 'CFOS_REMOVE_ALL_DATA' ) && CFOS_REMOVE_ALL_DATA ) {
	$cfos_posts = get_posts(
		array(
			'post_type'      => array( 'food_item', 'food_order' ),
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'fields'         => 'ids',
		)
	);
	foreach ( $cfos_posts as $cfos_post_id ) {
		wp_delete_post( $cfos_post_id, true );
	}

	$cfos_terms = get_terms(
		array(
			'taxonomy'   => 'food_category',
			'hide_empty' => false,
			'fields'     => 'ids',
		)
	);
	if ( ! is_wp_error( $cfos_terms ) ) {
		foreach ( $cfos_terms as $cfos_term_id ) {
			wp_delete_term( $cfos_term_id, 'food_category' );
		}
	}
}
