<?php
/**
 * Plugin Name:       WCPOS – Point of Sale for WooCommerce
 * Plugin URI:        https://wordpress.org/plugins/woocommerce-pos/
 * Description:       A simple front-end for taking WooCommerce orders at the Point of Sale. Requires <a href="http://wordpress.org/plugins/woocommerce/">WooCommerce</a>.
 * Version:           2.1.0-beta.1
 * Author:            kilbot
 * Author URI:        http://wcpos.com
 * Text Domain:       woocommerce-pos
 * License:           GPL-3.0+
 * License URI:       http://www.gnu.org/licenses/gpl-3.0.txt
 * Domain Path:       /languages
 * Requires at least: 5.6
 * Tested up to:      7.2
 * Requires PHP:      7.4
 * Requires Plugins:  woocommerce
 * WC tested up to:   11.3.1
 * WC requires at least: 9.0
 *
 * @see      http://wcpos.com
 * @package WCPOS\WooCommercePOS
 */

namespace WCPOS\WooCommercePOS;

// Define plugin constants (use define() with checks to avoid conflicts when Pro plugin is active).
if ( ! \defined( __NAMESPACE__ . '\VERSION' ) ) {
	\define( __NAMESPACE__ . '\VERSION', '2.1.0-beta.1' );
}

/*
 * Serve the lightweight ping before the rest of the stack loads.
 *
 * The class_exists() guard is load-bearing. Pro bundles this same class and may
 * already have declared it from its own copy; require_once dedupes on resolved
 * path, so requiring ours unconditionally re-declares it and fatals. That happens
 * during the plugin include phase, which makes the Pro-is-active bail-out below
 * too late to help and takes down every route on the site.
 */
if ( ! class_exists( API\V2\Ping::class, false ) ) {
	require_once __DIR__ . '/includes/API/V2/Ping.php';
}
API\V2\Ping::maybe_serve();

if ( ! \defined( __NAMESPACE__ . '\TRANSLATION_VERSION' ) ) {
	// On next, this is wcpos/translations' moving jsDelivr branch ref, refreshed by the CDN within about 12 hours.
	// On main, the release workflow replaces it with a CalVer tag; resolve this one-line conflict in main's favour when merging next.
	\define( __NAMESPACE__ . '\TRANSLATION_VERSION', '2026.12.2' );
}
if ( ! \defined( __NAMESPACE__ . '\PLUGIN_NAME' ) ) {
	\define( __NAMESPACE__ . '\PLUGIN_NAME', 'woocommerce-pos' );
}
if ( ! \defined( __NAMESPACE__ . '\SHORT_NAME' ) ) {
	\define( __NAMESPACE__ . '\SHORT_NAME', 'wcpos' );
}
if ( ! \defined( __NAMESPACE__ . '\PLUGIN_FILE' ) ) {
	\define( __NAMESPACE__ . '\PLUGIN_FILE', plugin_basename( __FILE__ ) ); // 'woocommerce-pos/woocommerce-pos.php'
}
if ( ! \defined( __NAMESPACE__ . '\PLUGIN_PATH' ) ) {
	\define( __NAMESPACE__ . '\PLUGIN_PATH', trailingslashit( plugin_dir_path( __FILE__ ) ) );
}
if ( ! \defined( __NAMESPACE__ . '\PLUGIN_URL' ) ) {
	\define( __NAMESPACE__ . '\PLUGIN_URL', trailingslashit( plugin_dir_url( __FILE__ ) ) );
}

// If Pro plugin is active, bail out early to avoid conflicts.
// Pro includes all free plugin functionality, so there's no need to initialize both.
// We check the option directly since Pro may not have loaded yet (alphabetical order).
$wcpos_pro_plugin_file = 'woocommerce-pos-pro/woocommerce-pos-pro.php'; // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- namespaced file scope.
$wcpos_active_plugins  = get_option( 'active_plugins', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- namespaced file scope.
$wcpos_pro_is_active   = \in_array( $wcpos_pro_plugin_file, $wcpos_active_plugins, true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- namespaced file scope.

// Also check network-activated plugins on multisite.
if ( ! $wcpos_pro_is_active && is_multisite() ) {
	$wcpos_network_plugins = get_site_option( 'active_sitewide_plugins', array() ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- namespaced file scope.
	$wcpos_pro_is_active = isset( $wcpos_network_plugins[ $wcpos_pro_plugin_file ] ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- namespaced file scope.
}

if ( $wcpos_pro_is_active ) {
	return;
}

if ( file_exists( __DIR__ . '/vendor/autoload.php' ) ) {
	require_once __DIR__ . '/vendor/autoload.php';
}
if ( is_file( __DIR__ . '/includes/API/class-aliases.php' ) ) { // Absent only mid-update; see includes/load-integrity.php.
	require_once __DIR__ . '/includes/API/class-aliases.php';
}

// Error handling for autoload failure.
if ( ! class_exists( Bootstrap::class ) || ! class_exists( Activator::class ) || ! class_exists( Deactivator::class ) ) {
	add_action(
		'admin_notices',
		function (): void {
			?>
			<div class="notice notice-error">
				<p><?php esc_html_e( 'The WCPOS plugin failed to load correctly.', 'woocommerce-pos' ); ?></p>
			</div>
			<?php
		}
	);

	return; // Exit early if classes are not found.
}

Bootstrap::boot( __FILE__ );
