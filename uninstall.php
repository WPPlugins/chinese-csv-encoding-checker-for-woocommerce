<?php
/**
 * Uninstall cleanup.
 *
 * The plugin stores no settings and no product data. The only data it ever
 * writes is a short-lived report transient (15 minutes); remove any that
 * happen to still exist.
 *
 * @package Csv_Import_Preflight_Checker_For_WooCommerce
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

global $wpdb;

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-off uninstall cleanup of this plugin's own transients.
$wpdb->query(
	$wpdb->prepare(
		"DELETE FROM {$wpdb->options} WHERE option_name LIKE %s OR option_name LIKE %s",
		$wpdb->esc_like( '_transient_cipc_report_' ) . '%',
		$wpdb->esc_like( '_transient_timeout_cipc_report_' ) . '%'
	)
);
