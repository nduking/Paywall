<?php
/**
 * Plugin Name: PressPaywall
 * Plugin URI: https://github.com/google-deepmind/aeropaywall
 * Description: A lightweight, high-conversion metered paywall plugin with B2B corporate wholesale subscriptions, dynamic audience segmentation, multi-currency checkout, and reader monetization.
 * Version: 2.1.0
 * Author: Antigravity
 * Author URI: https://deepmind.google
 * License: GPLv2 or later
 * Text Domain: presspaywall
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Define constants
define( 'PRESSPAYWALL_VERSION', '2.1.0' );
define( 'PRESSPAYWALL_PATH', plugin_dir_path( __FILE__ ) );
define( 'PRESSPAYWALL_URL', plugin_dir_url( __FILE__ ) );

// Licensing is switched off for this site: the paywall never needs a licence key, never contacts
// a licensing server and never shows licence warnings. (The distributable client-plugin/ build does
// not define this, so licensing stays on there.) Set to true to turn licensing back on.
if ( ! defined( 'PRESSPAYWALL_LICENSING_ENABLED' ) ) {
	define( 'PRESSPAYWALL_LICENSING_ENABLED', false );
}

// Geo-pricing for this site: visitors in Nigeria see and pay in Naira (NGN); everyone outside
// Nigeria sees and pays in US dollars. Unknown location defaults to Naira. See PressPaywall_Geo.
if ( ! defined( 'PRESSPAYWALL_GEO_PRICING' ) ) {
	define( 'PRESSPAYWALL_GEO_PRICING', true );
}

// Backward compatibility constants
if ( ! defined( 'AEROPAYWALL_VERSION' ) ) {
	define( 'AEROPAYWALL_VERSION', PRESSPAYWALL_VERSION );
}
if ( ! defined( 'AEROPAYWALL_PATH' ) ) {
	define( 'AEROPAYWALL_PATH', PRESSPAYWALL_PATH );
}
if ( ! defined( 'AEROPAYWALL_URL' ) ) {
	define( 'AEROPAYWALL_URL', PRESSPAYWALL_URL );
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

// Backward compatibility initialization alias
if ( ! function_exists( 'run_aeropaywall' ) ) {
	function run_aeropaywall() {
		run_presspaywall();
	}
}
