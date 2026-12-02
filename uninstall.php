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
wp_clear_scheduled_hook( 'aeropaywall_daily_cron' );

// 2. Delete plugin options (both current and legacy keys)
$options_to_delete = array(
	'presspaywall_settings',
	'presspaywall_stats',
	'presspaywall_promo_stats',
	'presspaywall_discounts',
	'presspaywall_discount_stats',
	'presspaywall_article_conversions',
	'presspaywall_demo_seeded',
	'presspaywall_pages_installed',
	'aeropaywall_settings',
	'aeropaywall_stats',
	'aeropaywall_promo_stats',
	'aeropaywall_discounts',
	'aeropaywall_discount_stats',
	'aeropaywall_article_conversions',
	'aeropaywall_demo_seeded',
	'aeropaywall_pages_installed',
	'aeropaywall_license_key',
	'aeropaywall_license_status',
	'aeropaywall_license_cached_data',
	'aeropaywall_license_grace_start',
	'aeropaywall_saas_activation_secret',
	'aeropaywall_payment_review',
	'aeropaywall_counters_db_version',
);

foreach ( $options_to_delete as $option ) {
	delete_option( $option );
}

// 3. Drop custom database tables
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}presspaywall_article_reads" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}aeropaywall_article_reads" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
$wpdb->query( "DROP TABLE IF EXISTS {$wpdb->prefix}aeropaywall_counters" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared

// 4. Delete user metadata created by the plugin
$wpdb->query( "DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE '_presspaywall_%' OR meta_key LIKE '_aeropaywall_%'" ); // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
