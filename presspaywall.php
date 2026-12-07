<?php
/**
 * Plugin Name: PressPaywall
 * Plugin URI: https://github.com/google-deepmind/presspaywall
 * Description: A lightweight, high-conversion metered paywall plugin with B2B corporate wholesale subscriptions, dynamic audience segmentation, multi-currency checkout, and reader monetization.
 * Version: 2.3.0
 * Author: Auxano Support Ltd
 * Author URI: https://deepmind.google
 * License: GPLv2 or later
 * Text Domain: presspaywall
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Define constants
define( 'PRESSPAYWALL_VERSION', '2.3.0' );
define( 'PRESSPAYWALL_PATH', plugin_dir_path( __FILE__ ) );
define( 'PRESSPAYWALL_URL', plugin_dir_url( __FILE__ ) );

// Licensing is for client installs; this site runs the plugin directly, so it makes no licence calls.
if ( ! defined( 'PRESSPAYWALL_LICENSING_ENABLED' ) ) {
	define( 'PRESSPAYWALL_LICENSING_ENABLED', false );
}

// Geo-pricing for this site: visitors in Nigeria see and pay in Naira (NGN); everyone outside
// Nigeria sees and pays in US dollars. Unknown location defaults to Naira. See PressPaywall_Geo.
if ( ! defined( 'PRESSPAYWALL_GEO_PRICING' ) ) {
	define( 'PRESSPAYWALL_GEO_PRICING', true );
}

// Require the main class file
require_once PRESSPAYWALL_PATH . 'includes/class-presspaywall.php';

// Activation and Deactivation Hooks
register_activation_hook( __FILE__, array( 'PressPaywall', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PressPaywall', 'deactivate' ) );

/**
 * Initialize the plugin.
 */
function run_presspaywall() {
	load_plugin_textdomain( 'presspaywall', false, dirname( plugin_basename( __FILE__ ) ) . '/languages' );

	if ( class_exists( 'PressPaywall' ) ) {
		$plugin = PressPaywall::get_instance();
		$plugin->run();
	}
}
add_action( 'plugins_loaded', 'run_presspaywall' );
