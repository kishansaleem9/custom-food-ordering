<?php
/**
 * Plugin Name:       Custom Food Ordering System
 * Plugin URI:        https://kishansaleem.pro/plugins/custom-food-ordering
 * Description:       Modular food ordering system: menu grid/slider, cart drawer, local payment gateways (COD, EasyPaisa, JazzCash, Bank Transfer), delivery zones, appearance customizer, kitchen dashboard, and central-API webhooks.
 * Version:           2.3.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Kishan Saleem
 * Author URI:        https://kishansaleem.pro
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       custom-food-ordering
 * Domain Path:       /languages
 *
 * @package CFOS
 */

defined( 'ABSPATH' ) || exit;

define( 'CFOS_VERSION', '2.3.0' );
define( 'CFOS_PLUGIN_FILE', __FILE__ );
define( 'CFOS_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'CFOS_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

require_once CFOS_PLUGIN_DIR . 'includes/class-cfos-loader.php';

/**
 * Access the main plugin instance.
 *
 * @return CFOS_Loader
 */
function cfos() {
	return CFOS_Loader::instance();
}

add_action( 'plugins_loaded', 'cfos' );

/**
 * Activation: register content types so rewrite rules exist, seed defaults, flush.
 */
function cfos_activate() {
	require_once CFOS_PLUGIN_DIR . 'includes/class-cfos-cpt.php';

	$cpt = new CFOS_CPT();
	$cpt->register_post_types();
	$cpt->register_taxonomies();
	$cpt->seed_default_terms();

	// Per-site webhook signing secret, generated once.
	if ( ! get_option( 'cfos_webhook_secret' ) ) {
		add_option( 'cfos_webhook_secret', wp_generate_password( 64, false, false ), '', false );
	}

	flush_rewrite_rules();
}
register_activation_hook( __FILE__, 'cfos_activate' );

/**
 * Deactivation: flush rewrite rules only. No data is removed.
 */
function cfos_deactivate() {
	flush_rewrite_rules();
}
register_deactivation_hook( __FILE__, 'cfos_deactivate' );
