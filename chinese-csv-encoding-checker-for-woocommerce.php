<?php
/**
 * Plugin Name:       Chinese CSV Encoding Checker for WooCommerce
 * Plugin URI:        https://wordpress.org/plugins/chinese-csv-encoding-checker-for-woocommerce/
 * Description:       Fix garbled Chinese supplier CSVs before WooCommerce import: Big5/GBK/Shift-JIS detection, repaired UTF-8 download, duplicate SKU and orphan variation checks.
 * Version:           0.1.1
 * Author:            Lawrence Lam
 * License:           GPLv2 or later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       chinese-csv-encoding-checker-for-woocommerce
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 *
 * This plugin is not affiliated with or endorsed by WooCommerce or
 * Automattic. "WooCommerce" is a trademark of Automattic Inc.
 *
 * @package Csv_Import_Preflight_Checker_For_WooCommerce
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'CIPC_VERSION', '0.1.1' );
define( 'CIPC_PLUGIN_FILE', __FILE__ );

require_once plugin_dir_path( __FILE__ ) . 'includes/class-cipc-validator.php';
require_once plugin_dir_path( __FILE__ ) . 'includes/class-cipc-admin.php';

/**
 * Register the admin UI.
 *
 * Translations hosted on WordPress.org are loaded automatically by
 * WordPress itself (since 4.6).
 *
 * @return void
 */
function cipc_init() {

	if ( is_admin() ) {
		$admin = new CIPC_Admin();
		$admin->register();
	}
}
add_action( 'plugins_loaded', 'cipc_init' );
