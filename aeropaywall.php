<?php
/**
 * Plugin Name: AeroPaywall
 * Plugin URI: https://github.com/google-deepmind/aeropaywall
 * Description: A lightweight, resource-friendly metered paywall plugin with B2B signups, dynamic user segmentation, modern HTML notifications, and subscriber settings.
 * Version: 1.0.0
 * Author: Antigravity
 * Author URI: https://deepmind.google
 * License: GPLv2 or later
 * Text Domain: aeropaywall
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

// Define constants
define( 'AEROPAYWALL_VERSION', '1.0.0' );
define( 'AEROPAYWALL_PATH', plugin_dir_path( __FILE__ ) );
define( 'AEROPAYWALL_URL', plugin_dir_url( __FILE__ ) );

// Require the main class file
require_once AEROPAYWALL_PATH . 'includes/class-aeropaywall.php';

// Activation and Deactivation Hooks
register_activation_hook( __FILE__, array( 'AeroPaywall', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'AeroPaywall', 'deactivate' ) );

/**
 * Initialize the plugin.
 */
function run_aeropaywall() {
	if ( class_exists( 'AeroPaywall' ) ) {
		$plugin = new AeroPaywall();
		$plugin->run();
	}
}
add_action( 'plugins_loaded', 'run_aeropaywall' );
