<?php
/**
 * Plugin Name:       LDS UPS Live Rates
 * Description:       Live UPS rates for WooCommerce, calculated by cart weight, with commercial or residential address detection and adult signature.
 * Version:           0.2.0
 * Author:            Limantour Design Studio
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * Update URI:        https://github.com/godardcreative/lds-ups-live-rates
 * Text Domain:       lds-ups-live-rates
 */

// Update URI keeps WordPress.org from ever offering an update for this
// slug: if someone published a plugin there named lds-ups-live-rates, sites
// would otherwise be offered their code as an "update."

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'LDS_UPS_VERSION', '0.2.0' );
define( 'LDS_UPS_FILE', __FILE__ );

require_once __DIR__ . '/includes/class-lds-github-updater.php';

// Updates come from GitHub releases. The filters are cheap, and WordPress
// also checks for updates from cron, so this is not limited to is_admin().
new LDS_GitHub_Updater( __FILE__, 'godardcreative/lds-ups-live-rates', LDS_UPS_VERSION, 'LDS UPS Live Rates' );

add_action( 'woocommerce_shipping_init', function () {
	require_once __DIR__ . '/includes/class-lds-ups-api.php';
	require_once __DIR__ . '/includes/class-lds-ups-shipping-method.php';
} );

add_filter( 'woocommerce_shipping_methods', function ( $methods ) {
	$methods['lds_ups'] = 'LDS_UPS_Shipping_Method';
	return $methods;
} );

add_filter( 'plugin_action_links_' . plugin_basename( __FILE__ ), function ( $links ) {
	$url = admin_url( 'admin.php?page=wc-settings&tab=shipping&section=lds_ups' );
	array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'lds-ups-live-rates' ) . '</a>' );
	return $links;
} );
