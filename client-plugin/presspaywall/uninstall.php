<?php
/**
 * PressPaywall Uninstall Procedure.
 *
 * Runs only when the plugin is deleted via the WordPress Admin.
 * Cleans up options, custom database tables, cron jobs, and user metadata.
 *
 * @package PressPaywall
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// 1. Clear scheduled cron hooks
wp_clear_scheduled_hook( 'presspaywall_daily_cron' );

// 2. Delete plugin options
$options_to_delete = array(
	'presspaywall_settings',
	'presspaywall_stats',
	'presspaywall_promo_stats',
	'presspaywall_discounts',
	'presspaywall_discount_stats',
	'presspaywall_article_conversions',
	'presspaywall_demo_seeded',
	'presspaywall_pages_installed',
	'presspaywall_license_key',
	'presspaywall_license_status',
	'presspaywall_license_cached_data',
	'presspaywall_license_grace_start',
	'presspaywall_saas_activation_secret',
	'presspaywall_payment_review',
	'presspaywall_counters_db_version',
	'presspaywall_license_grace_count',
);

foreach ( $options_to_delete as $option ) {
	delete_option( $option );
}

// Per-payment records: pending checkouts, used transaction references, PayPal capture links.
$wpdb->query( "DELETE FROM {$wpdb->options} WHERE option_name LIKE 'presspaywall\\_pending\\_%' OR option_name LIKE 'presspaywall\\_txn\\_%' OR option_name LIKE 'presspaywall\\_ppcap\\_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// 3. Drop custom database tables
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}presspaywall_article_reads" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}presspaywall_counters" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// 4. Delete user metadata created by the plugin
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE '_presspaywall_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
