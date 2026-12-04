<?php
// Developer test script: command line only. Never reachable from the web.
if ( PHP_SAPI !== 'cli' ) {
	http_response_code( 404 );
	exit;
}
/**
 * Automated Integration Test Suite for High-Traffic Cache-Safe Metering & Scope settings
 */

// Start output buffering to prevent headers from being sent prematurely, allowing setcookie() to succeed
ob_start();

// Define WP_DOING_AJAX and DOING_AJAX to force wp_send_json to call wp_die() instead of calling PHP's die/exit
if ( ! defined( 'WP_DOING_AJAX' ) ) {
	define( 'WP_DOING_AJAX', true );
}
if ( ! defined( 'DOING_AJAX' ) ) {
	define( 'DOING_AJAX', true );
}

define( 'WP_USE_THEMES', false );
require_once dirname( __FILE__ ) . '/../../../wp-load.php';

// Force current user to be guest (logged out) for the duration of the test run
wp_set_current_user( 0 );

header( 'Content-Type: text/plain' );

// Turn on error reporting but do not crash on notices/warnings
ini_set( 'display_errors', 1 );
error_reporting( E_ALL & ~E_NOTICE & ~E_WARNING );

// Define test helper to clear guest views cookie
function clear_guest_views() {
	if ( isset( $_COOKIE['presspaywall_g_views'] ) ) {
		unset( $_COOKIE['presspaywall_g_views'] );
	}
	$_COOKIE['presspaywall_g_views'] = '';
	
	// Also clear from headers if any
	header_remove('Set-Cookie');
}

// Helper to sync cookies from Set-Cookie headers into $_COOKIE for the current request
function sync_cookies_from_headers() {
	$headers = headers_list();
	foreach ( $headers as $header ) {
		if ( stripos( $header, 'Set-Cookie:' ) === 0 ) {
			$cookie_str = substr( $header, 11 );
			$parts = explode( ';', $cookie_str );
			$cookie_part = trim( $parts[0] );
			$kv = explode( '=', $cookie_part, 2 );
			if ( count( $kv ) === 2 ) {
				$name = urldecode( $kv[0] );
				$val = urldecode( $kv[1] );
				$_COOKIE[ $name ] = $val;
			}
		}
	}
}

// Helper to inspect current guest views count
function get_guest_views_count() {
	$cookie_val = isset( $_COOKIE['presspaywall_g_views'] ) ? $_COOKIE['presspaywall_g_views'] : '';
	if ( empty( $cookie_val ) ) {
		return 0;
	}
	$parts = explode( '|', $cookie_val );
	$count = 0;
	foreach ( $parts as $part ) {
		if ( ! empty( $part ) ) {
			$count++;
		}
	}
	return $count;
}

// Helper to capture AJAX JSON response
function test_ajax_call( $paywall, $post_id ) {
	$_POST['post_id'] = $post_id;
	
	ob_start();
	try {
		$paywall->ajax_check_high_traffic_access();
	} catch ( Throwable $e ) {
		// Catch wp_die/send_json exit exception
	}
	$output = ob_get_clean();
	sync_cookies_from_headers();
	return json_decode( $output, true );
}

echo "==================================================\n";
echo "PressPaywall: Starting High-Traffic Integration Tests\n";
echo "==================================================\n\n";

// Backup original settings
$original_settings = get_option( 'presspaywall_settings', array() );

// Instanciate the Paywall Engine
$paywall = new PressPaywall_Paywall();

try {
	// ----------------------------------------------------
	// TEST 1: paywall_scope = 'restricted_only'
	// ----------------------------------------------------
	echo "--- Running Test 1: Scope = restricted_only ---\n";
	
	$test_settings = array(
		'global_paywall_enabled' => 1,
		'high_traffic_mode'      => 1,
		'enable_metered_wall'    => 1,
		'paywall_scope'          => 'restricted_only',
		'paywall_categories'     => array( 3, 4 ), // Category 3 and 4 are Premium/Restricted
	);
	update_option( 'presspaywall_settings', $test_settings );

	clear_guest_views();

	// Post 7 is Free (Category 2). Post 6 is Premium (Category 3). Post 5 is Premium (Category 4).
	// Under restricted_only scope, the free post should be completely free and NOT count towards the meter.
	echo "Verifying initial access...\n";
	$can_view_free = $paywall->can_view_post( 7 );
	$can_view_prem = $paywall->can_view_post( 6 );
	echo "Can view free post (7): " . ( $can_view_free ? 'YES' : 'NO' ) . " (Expected: YES)\n";
	echo "Can view premium post (6): " . ( $can_view_prem ? 'YES' : 'NO' ) . " (Expected: YES)\n";
	assert( $can_view_free === true );
	assert( $can_view_prem === true );

	// Record a view on Free Post (7) - should NOT count since it's free and scope is restricted_only
	echo "Recording view on free post (7)...\n";
	$paywall->record_post_view( 7 );
	sync_cookies_from_headers();
	$views_after_free = get_guest_views_count();
	echo "Guest views count after free view: $views_after_free (Expected: 0)\n";
	assert( $views_after_free === 0 );

	// Record a view on Premium Post (6) - counts as 1st premium view
	echo "Recording view on premium post (6)...\n";
	$paywall->record_post_view( 6 );
	sync_cookies_from_headers();
	$views_after_prem = get_guest_views_count();
	echo "Guest views count after premium view 1: $views_after_prem (Expected: 1)\n";
	assert( $views_after_prem === 1 );

	// Record a view on another Premium Post (5) - counts as 2nd premium view (reaches lock limit)
	echo "Recording view on premium post (5)...\n";
	$paywall->record_post_view( 5 );
	sync_cookies_from_headers();
	$views_after_prem2 = get_guest_views_count();
	echo "Guest views count after premium view 2: $views_after_prem2 (Expected: 2)\n";
	assert( $views_after_prem2 === 2 );

	// Verify that now premium post is locked, but free post is still open
	echo "Checking access after limit exceeded...\n";
	$can_view_free_locked = $paywall->can_view_post( 7 );
	$can_view_prem_locked = $paywall->can_view_post( 6 );
	echo "Can view free post (7) after limit: " . ( $can_view_free_locked ? 'YES' : 'NO' ) . " (Expected: YES)\n";
	echo "Can view premium post (6) after limit: " . ( $can_view_prem_locked ? 'YES' : 'NO' ) . " (Expected: NO)\n";
	assert( $can_view_free_locked === true );
	assert( $can_view_prem_locked === false );

	echo "Test 1 Passed!\n\n";

	// ----------------------------------------------------
	// TEST 2: paywall_scope = 'hybrid_meter'
	// ----------------------------------------------------
	echo "--- Running Test 2: Scope = hybrid_meter ---\n";
	
	$test_settings['paywall_scope'] = 'hybrid_meter';
	update_option( 'presspaywall_settings', $test_settings );

	clear_guest_views();

	// Record a view on Free Post (7). In hybrid mode, this view should count towards the meter.
	echo "Recording view on free post (7) in hybrid mode...\n";
	$paywall->record_post_view( 7 );
	sync_cookies_from_headers();
	$views_hybrid = get_guest_views_count();
	echo "Guest views count after free view in hybrid mode: $views_hybrid (Expected: 1)\n";
	assert( $views_hybrid === 1 );

	// Record a view on Premium Post (6) - now count is 2 (limit exceeded)
	echo "Recording view on premium post (6) in hybrid mode...\n";
	$paywall->record_post_view( 6 );
	sync_cookies_from_headers();
	$views_hybrid2 = get_guest_views_count();
	echo "Guest views count after second view in hybrid mode: $views_hybrid2 (Expected: 2)\n";
	assert( $views_hybrid2 === 2 );

	// Verify access: Premium post (6) should now be blocked because limit (2) is exceeded.
	// Free post (7) should still be allowed since it's free and hybrid only locks restricted categories.
	$can_view_free_hybrid = $paywall->can_view_post( 7 );
	$can_view_prem_hybrid = $paywall->can_view_post( 6 );
	echo "Can view free post (7) under hybrid limit: " . ( $can_view_free_hybrid ? 'YES' : 'NO' ) . " (Expected: YES)\n";
	echo "Can view premium post (6) under hybrid limit: " . ( $can_view_prem_hybrid ? 'YES' : 'NO' ) . " (Expected: NO)\n";
	assert( $can_view_free_hybrid === true );
	assert( $can_view_prem_hybrid === false );

	echo "Test 2 Passed!\n\n";

	// ----------------------------------------------------
	// TEST 3: paywall_scope = 'global_lock'
	// ----------------------------------------------------
	echo "--- Running Test 3: Scope = global_lock ---\n";
	
	$test_settings['paywall_scope'] = 'global_lock';
	update_option( 'presspaywall_settings', $test_settings );

	clear_guest_views();

	// Record a view on Free Post (7).
	echo "Recording view on free post (7) in global mode...\n";
	$paywall->record_post_view( 7 );
	sync_cookies_from_headers();
	$views_global = get_guest_views_count();
	echo "Guest views count after free view in global mode: $views_global (Expected: 1)\n";
	assert( $views_global === 1 );

	// Record a view on Premium Post (6) - count is 2 (limit exceeded)
	echo "Recording view on premium post (6) in global mode...\n";
	$paywall->record_post_view( 6 );
	sync_cookies_from_headers();
	$views_global2 = get_guest_views_count();
	echo "Guest views count after second view in global mode: $views_global2 (Expected: 2)\n";
	assert( $views_global2 === 2 );

	// Verify access: Both Premium post (6) AND Free post (7) should be blocked now, because global_lock applies to all content.
	$can_view_free_global = $paywall->can_view_post( 7 );
	$can_view_prem_global = $paywall->can_view_post( 6 );
	echo "Can view free post (7) under global lock: " . ( $can_view_free_global ? 'YES' : 'NO' ) . " (Expected: NO)\n";
	echo "Can view premium post (6) under global lock: " . ( $can_view_prem_global ? 'YES' : 'NO' ) . " (Expected: NO)\n";
	assert( $can_view_free_global === false );
	assert( $can_view_prem_global === false );

	echo "Test 3 Passed!\n\n";

	// ----------------------------------------------------
	// TEST 4: AJAX Check Endpoint
	// ----------------------------------------------------
	echo "--- Running Test 4: AJAX Check Endpoint ---\n";

	// Set up global lock settings
	$test_settings['paywall_scope'] = 'global_lock';
	update_option( 'presspaywall_settings', $test_settings );

	// Hook both normal and AJAX die handlers to throw exceptions
	$die_exception_handler = function($h) {
		return function( $message ) {
			throw new Exception( 'WP_DIE: ' . $message );
		};
	};
	add_filter( 'wp_die_handler', $die_exception_handler );
	add_filter( 'wp_die_ajax_handler', $die_exception_handler );

	// Case A: Allowed (Clean guest cookie)
	clear_guest_views();
	$ajax_allowed = test_ajax_call( $paywall, 6 );
	echo "AJAX Allowed response success: " . ( isset( $ajax_allowed['success'] ) && $ajax_allowed['success'] ? 'TRUE' : 'FALSE' ) . "\n";
	echo "AJAX Allowed response allowed: " . ( isset( $ajax_allowed['data']['allowed'] ) && $ajax_allowed['data']['allowed'] ? 'TRUE' : 'FALSE' ) . "\n";
	assert( $ajax_allowed['success'] === true );
	assert( $ajax_allowed['data']['allowed'] === true );

	// Record another view via AJAX call to Post 5, reaching the limit (count = 2)
	$ajax_allowed2 = test_ajax_call( $paywall, 5 );
	echo "AJAX Allowed response 2 success: " . ( isset( $ajax_allowed2['success'] ) && $ajax_allowed2['success'] ? 'TRUE' : 'FALSE' ) . "\n";
	assert( $ajax_allowed2['success'] === true );

	// Case B: Blocked (Guest cookie has 2 views, limit exceeded)
	$ajax_blocked = test_ajax_call( $paywall, 6 );
	echo "AJAX Blocked response success: " . ( isset( $ajax_blocked['success'] ) && $ajax_blocked['success'] ? 'TRUE' : 'FALSE' ) . "\n";
	echo "AJAX Blocked response allowed: " . ( isset( $ajax_blocked['data']['allowed'] ) && $ajax_blocked['data']['allowed'] ? 'TRUE' : 'FALSE' ) . "\n";
	echo "AJAX Blocked response paywall_html length: " . ( isset( $ajax_blocked['data']['paywall_html'] ) ? strlen( $ajax_blocked['data']['paywall_html'] ) : 0 ) . "\n";
	assert( $ajax_blocked['success'] === true );
	assert( $ajax_blocked['data']['allowed'] === false );
	assert( strpos( $ajax_blocked['data']['paywall_html'], 'ap-promo-modal-backdrop' ) !== false );

	echo "Test 4 Passed!\n\n";

	echo "==================================================\n";
	echo "ALL TESTS PASSED SUCCESSFULLY!\n";
	echo "==================================================\n";

} catch ( Throwable $e ) {
	echo "\n!!! TEST FAILED !!!\n";
	echo "Error: " . $e->getMessage() . "\n";
	echo "File: " . $e->getFile() . "\n";
	echo "Line: " . $e->getLine() . "\n";
}

// Restore original settings
update_option( 'presspaywall_settings', $original_settings );

// Flush buffer and exit
ob_end_flush();
exit;
