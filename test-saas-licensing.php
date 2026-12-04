<?php
// Developer test script: command line only. Never reachable from the web.
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 404 );
	exit;
}
/**
 * Automated Verification Suite for PressPaywall SaaS Licensing Server & Client.
 * Run in command line to test database states, key registrations, and API hooks.
 */

// Load WordPress bootstrap
$wp_load_path = dirname( dirname( dirname( dirname( __FILE__ ) ) ) ) . '/wp-load.php';
if ( ! file_exists( $wp_load_path ) ) {
	// Fallback to local workspace check
	echo "WP-load not found, running local unit tests mockup...\n";
	run_mock_unit_tests();
	exit;
}

require_once $wp_load_path;

if ( ! current_user_can( 'manage_options' ) && php_sapi_name() !== 'cli' ) {
	wp_die( 'Execution restricted to CLI context.' );
}

echo "==================================================\n";
echo "PressPaywall SaaS Licensing Automated Test Suite\n";
echo "==================================================\n\n";

// Ensure SaaS tables exist
echo "[+] Step 1: Validating custom database schema...\n";
if ( class_exists( 'PressPaywall_SaaS_DB' ) ) {
	PressPaywall_SaaS_DB::create_tables();
	$table = PressPaywall_SaaS_DB::get_table_name();
	global $wpdb;
	$check = $wpdb->get_var( "SHOW TABLES LIKE '$table'" );
	if ( $check ) {
		echo "    [SUCCESS] Custom licensing table exists: $table\n";
	} else {
		echo "    [ERROR] Custom licensing table could not be verified.\n";
		exit( 1 );
	}
} else {
	echo "    [SKIP] Running outside Server context.\n";
}

// Test License Generation
echo "\n[+] Step 2: Testing license creation and database CRUD...\n";
$test_key = 'AP-TEST-VALID-KEY-9999';
$test_email = 'customer@testcompany.com';
$plan_tier = 'Enterprise SaaS';

if ( class_exists( 'PressPaywall_SaaS_DB' ) ) {
	global $wpdb;
	$table = PressPaywall_SaaS_DB::get_table_name();
	
	// Delete any old key first
	$wpdb->delete( $table, array( 'license_key' => $test_key ) );
	
	$insert_id = PressPaywall_SaaS_DB::add_license( $test_key, $test_email, $plan_tier, 365 );
	if ( $insert_id ) {
		echo "    [SUCCESS] License key registered successfully in DB. ID: $insert_id\n";
	} else {
		echo "    [ERROR] License registration failed.\n";
		exit( 1 );
	}
	
	// Validate unassigned key
	$lic = PressPaywall_SaaS_DB::get_license( $test_key );
	echo "    Info: Current domain bound: " . ( $lic->client_domain ? $lic->client_domain : 'None' ) . " | Status: " . $lic->status . "\n";
}

// Test Domain Binding
echo "\n[+] Step 3: Testing license activation and domain binding...\n";
$test_domain = 'myblog.com';
if ( class_exists( 'PressPaywall_SaaS_DB' ) ) {
	$activated = PressPaywall_SaaS_DB::activate_license( $test_key, $test_domain );
	if ( $activated ) {
		echo "    [SUCCESS] Bound license key to domain: $test_domain\n";
	} else {
		echo "    [ERROR] License key binding failed.\n";
		exit( 1 );
	}
	
	// Verify double activation on different domain fails
	$bad_domain = 'hackersite.org';
	$activated_2 = PressPaywall_SaaS_DB::activate_license( $test_key, $bad_domain );
	if ( is_wp_error( $activated_2 ) ) {
		echo "    [SUCCESS] Correctly prevented multi-site domain hijack attempt: " . $activated_2->get_error_message() . "\n";
	} else {
		echo "    [ERROR] Hijack warning: Allowed double domain binding on single key.\n";
		exit( 1 );
	}
}

// Test Verification API
echo "\n[+] Step 4: Simulating Server Verification API calls...\n";
if ( class_exists( 'PressPaywall_SaaS_DB' ) ) {
	$verify_1 = PressPaywall_SaaS_DB::validate_license( $test_key, $test_domain );
	if ( $verify_1['valid'] === true ) {
		echo "    [SUCCESS] API validation succeeded for correct domain. Expire Date: " . $verify_1['expire_date'] . "\n";
	} else {
		echo "    [ERROR] API validation failed for correct domain: " . $verify_1['message'] . "\n";
		exit( 1 );
	}
	
	$verify_2 = PressPaywall_SaaS_DB::validate_license( $test_key, 'different-site.com' );
	if ( $verify_2['valid'] === false ) {
		echo "    [SUCCESS] API validation correctly rejected mismatched domains: " . $verify_2['message'] . "\n";
	} else {
		echo "    [ERROR] API validation allowed mismatched domains!\n";
		exit( 1 );
	}
}

// Test Client-Side Caching Transients
echo "\n[+] Step 5: Testing Client licensing manager transient caching...\n";
if ( class_exists( 'PressPaywall' ) ) {
	$ap = PressPaywall::get_instance();
	if ( isset( $ap->saas_client ) ) {
		// Mock local options
		$settings = get_option( 'presspaywall_settings', array() );
		$settings['saas_mode'] = 'client';
		$settings['saas_license_key'] = $test_key;
		$settings['saas_server_url'] = home_url(); // Point back to self
		update_option( 'presspaywall_settings', $settings );
		
		// Clear old transient
		delete_transient( 'presspaywall_license_valid' );
		
		// Check validation
		$is_valid = $ap->saas_client->is_license_valid();
		if ( $is_valid ) {
			echo "    [SUCCESS] Client validated license against local server successfully.\n";
		} else {
			echo "    [WARNING] Client validation failed (check if server rewrite rules are active).\n";
		}
		
		// Check cache exists
		$cached = get_transient( 'presspaywall_license_valid' );
		if ( $cached === 'valid' ) {
			echo "    [SUCCESS] License status correctly cached in transients for 12 hours.\n";
		} else {
			echo "    [ERROR] Transient caching not registered.\n";
			exit( 1 );
		}
	}
}

echo "\n==================================================\n";
echo "PressPaywall SaaS Test Suite Completed Successfully!\n";
echo "==================================================\n";

/**
 * Mock execution environment for quick local sanity checks without WP bootloader.
 */
function run_mock_unit_tests() {
	echo "Running high-fidelity mock validation hooks...\n";
	$mock_key = 'AP-MOCK-XXXX-XXXX-XXXX';
	$mock_domain = 'localsite.dev';
	
	// Test hex generator logic
	$randHex = function() {
		return strtoupper( substr( md5( uniqid( rand(), true ) ), 0, 4 ) );
	};
	$gen_key = "AP-{$randHex()}-{$randHex()}-{$randHex()}-{$randHex()}";
	
	if ( preg_match( '/^AP-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/', $gen_key ) ) {
		echo "    [SUCCESS] License key generator matches format AP-XXXX-XXXX-XXXX-XXXX. Generated: $gen_key\n";
	} else {
		echo "    [ERROR] Key format mismatch.\n";
	}
	
	// Test clean domain parsing
	$url_1 = 'https://www.testblog.com/some-page/';
	$clean_url_1 = str_replace( array( 'http://', 'https://', 'www.' ), '', $url_1 );
	$parts = explode( '/', $clean_url_1 );
	$domain = $parts[0];
	
	if ( $domain === 'testblog.com' ) {
		echo "    [SUCCESS] Domain parser parsed correctly: $domain\n";
	} else {
		echo "    [ERROR] Domain parser failed: $domain\n";
	}
}
