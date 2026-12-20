<?php
/**
 * Plugin Name:       Takeed Payment Monitor for WooCommerce
 * Description:       A read-only inbox of WooCommerce orders where the money and the order status disagree, on any payment gateway. It only alerts: it never changes an order, a status, stock or a refund.
 * Version:           1.0.0
 * Requires at least: 6.5
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Author:            Takeed
 * Author URI:        https://profiles.wordpress.org/anishamdi/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       takeed-payment-monitor
 * Domain Path:       /languages
 * WC requires at least: 8.0
 * WC tested up to:   11.3
 *
 * @package TakeedPaymentMonitor
 */

defined( 'ABSPATH' ) || exit;

define( 'TAKPM_VERSION', '1.0.0' );
define( 'TAKPM_FILE', __FILE__ );
define( 'TAKPM_DIR', plugin_dir_path( __FILE__ ) );

require_once TAKPM_DIR . 'includes/class-takpm-clock.php';
require_once TAKPM_DIR . 'includes/class-takpm-settings.php';
require_once TAKPM_DIR . 'includes/class-takpm-store.php';
require_once TAKPM_DIR . 'includes/class-takpm-snapshot.php';
require_once TAKPM_DIR . 'includes/class-takpm-orders.php';
require_once TAKPM_DIR . 'includes/class-takpm-checks.php';
require_once TAKPM_DIR . 'includes/class-takpm-messages.php';
require_once TAKPM_DIR . 'includes/class-takpm-scanner.php';
require_once TAKPM_DIR . 'includes/class-takpm-scheduler.php';
require_once TAKPM_DIR . 'includes/class-takpm-digest.php';
require_once TAKPM_DIR . 'includes/class-takpm-admin.php';
require_once TAKPM_DIR . 'includes/class-takpm-plugin.php';

// Declare compatibility with WooCommerce High-Performance Order Storage and the Cart & Checkout blocks.
add_action(
	'before_woocommerce_init',
	static function () {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', TAKPM_FILE, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', TAKPM_FILE, true );
		}
	}
);

register_activation_hook( __FILE__, array( 'Takpm_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Takpm_Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Takpm_Plugin', 'boot' ) );
