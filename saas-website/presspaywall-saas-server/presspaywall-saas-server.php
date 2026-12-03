<?php
/**
 * Plugin Name: PressPaywall SaaS Licensing Server
 * Plugin URI: https://github.com/google-deepmind/aeropaywall
 * Description: Centralized SaaS licensing server plugin for PressPaywall. Manages client domains, database license keys, exposes REST validation endpoints, and runs yearly renewals cron.
 * Version: 2.1.0
 * Author: Antigravity
 * Author URI: https://deepmind.google
 * License: GPLv2 or later
 * Text Domain: presspaywall-saas-server
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Define constants
define( 'PRESSPAYWALL_SAAS_SERVER_VERSION', '2.1.0' );
define( 'PRESSPAYWALL_SAAS_SERVER_PATH', plugin_dir_path( __FILE__ ) );
define( 'PRESSPAYWALL_SAAS_SERVER_URL', plugin_dir_url( __FILE__ ) );

// Backward compatibility constants
if ( ! defined( 'AEROPAYWALL_SAAS_SERVER_VERSION' ) ) {
	define( 'AEROPAYWALL_SAAS_SERVER_VERSION', PRESSPAYWALL_SAAS_SERVER_VERSION );
}
if ( ! defined( 'AEROPAYWALL_SAAS_SERVER_PATH' ) ) {
	define( 'AEROPAYWALL_SAAS_SERVER_PATH', PRESSPAYWALL_SAAS_SERVER_PATH );
}
if ( ! defined( 'AEROPAYWALL_SAAS_SERVER_URL' ) ) {
	define( 'AEROPAYWALL_SAAS_SERVER_URL', PRESSPAYWALL_SAAS_SERVER_URL );
}

// Load components
require_once PRESSPAYWALL_SAAS_SERVER_PATH . 'includes/class-presspaywall-saas-db.php';
require_once PRESSPAYWALL_SAAS_SERVER_PATH . 'includes/class-presspaywall-saas-server.php';
require_once PRESSPAYWALL_SAAS_SERVER_PATH . 'includes/class-presspaywall-saas-admin.php';

class PressPaywall_SaaS_Server_Plugin {

	/**
	 * Core server instance.
	 */
	private $server;
	private $admin;

	/**
	 * Constructor.
	 */
	public function __construct() {
		$this->server = new PressPaywall_SaaS_Server();
		$this->admin  = new PressPaywall_SaaS_Admin();
	}

	/**
	 * Run the licensing server.
	 */
	public function run() {
		$this->server->init();
		$this->admin->init();
	}

	/**
	 * Activation hook routine.
	 */
	public static function activate() {
		// Create the licensing table
		PressPaywall_SaaS_DB::create_tables();
	}

	/**
	 * Deactivation hook routine.
	 */
	public static function deactivate() {
		// Clean renewals schedule
		wp_clear_scheduled_hook( 'presspaywall_saas_daily_cron' );
		wp_clear_scheduled_hook( 'aeropaywall_saas_daily_cron' );
	}
}

// Register lifecycle hooks
register_activation_hook( __FILE__, array( 'PressPaywall_SaaS_Server_Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'PressPaywall_SaaS_Server_Plugin', 'deactivate' ) );

// Boot the server plugin
function run_presspaywall_saas_server() {
	$plugin = new PressPaywall_SaaS_Server_Plugin();
	$plugin->run();
}
add_action( 'plugins_loaded', 'run_presspaywall_saas_server' );

// Backward compatibility class aliases
if ( ! class_exists( 'AeroPaywall_SaaS_Server_Plugin' ) ) {
	class_alias( 'PressPaywall_SaaS_Server_Plugin', 'AeroPaywall_SaaS_Server_Plugin' );
}

add_action( 'plugins_loaded', 'run_aeropaywall_saas_server' );
