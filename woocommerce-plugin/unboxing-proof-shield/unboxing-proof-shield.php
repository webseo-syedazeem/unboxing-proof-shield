<?php
/**
 * Plugin Name:       Unboxing Proof Shield
 * Plugin URI:        https://unboxingproofshield.com
 * Description:       Stop fake empty-box and damaged-item claims. Generates a unique QR code per WooCommerce order for guided customer unboxing videos. Fully HPOS compatible.
 * Version:           1.2.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Unboxing Proof Shield
 * Author URI:        https://unboxingproofshield.com
 * License:           GPL v2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       unboxing-proof-shield
 * WC requires at least: 7.0
 * WC tested up to:   9.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'UPS_SHIELD_VERSION', '1.2.0' );
define( 'UPS_SHIELD_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'UPS_SHIELD_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

// Declare WooCommerce High-Performance Order Storage (HPOS) compatibility.
add_action( 'before_woocommerce_init', function () {
	if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
		\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
	}
} );

require_once UPS_SHIELD_PLUGIN_DIR . 'includes/class-ups-api.php';
require_once UPS_SHIELD_PLUGIN_DIR . 'includes/class-ups-orders.php';
require_once UPS_SHIELD_PLUGIN_DIR . 'includes/class-ups-admin.php';

/**
 * Initialize plugin after plugins are loaded.
 */
function ups_shield_init() {
	if ( ! class_exists( 'WooCommerce' ) ) {
		add_action( 'admin_notices', function () {
			echo '<div class="notice notice-error"><p><strong>Unboxing Proof Shield</strong> requires WooCommerce to be installed and active.</p></div>';
		} );
		return;
	}

	UPS_Shield_Orders::init();
	UPS_Shield_Admin::init();
}
add_action( 'plugins_loaded', 'ups_shield_init' );

/**
 * Set sensible default options on activation.
 */
register_activation_hook( __FILE__, function () {
	$defaults = array(
		'api_base_url'   => 'https://unboxing-proof-shield.onrender.com',
		'api_key'        => '',
		'brand_color'    => '#0b6b53',
		'slip_text'      => 'Scan before you open. Record your unboxing to protect your refund.',
		'page_text'      => 'Record your unboxing to protect your refund.',
		'notify_email'   => get_option( 'admin_email' ),
		'plan_tier'      => 'free',
		'retention_days' => 7,
	);
	if ( ! get_option( 'ups_shield_settings' ) ) {
		add_option( 'ups_shield_settings', $defaults );
	}
} );
