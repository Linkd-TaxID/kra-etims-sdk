<?php
/**
 * Plugin Name:          TaxID eTIMS for WooCommerce
 * Plugin URI:           https://taxid.co.ke
 * Description:          Sends paid WooCommerce orders to KRA eTIMS through TaxID, keeps the signed receipt on each order, and turns refunds into KRA credit notes.
 * Version:              0.1.0
 * Requires at least:    6.4
 * Requires PHP:         8.1
 * Requires Plugins:     woocommerce
 * Author:               Linkd TaxID
 * Author URI:           https://taxid.co.ke
 * Text Domain:          taxid-etims-for-woocommerce
 * Domain Path:          /languages
 * WC requires at least: 8.6
 * WC tested up to:      9.6
 * License:              Proprietary
 *
 * @package TaxID_Etims_For_WooCommerce
 */

declare(strict_types=1);

defined( 'ABSPATH' ) || exit;

define( 'TAXID_ETIMS_WC_VERSION', '0.1.0' );
define( 'TAXID_ETIMS_WC_FILE', __FILE__ );

/**
 * The PHP SDK: bundled under lib/ in release builds (see woocommerce/build.sh),
 * or read from the SDK repository's php/ folder during development.
 */
function taxid_etims_wc_load_sdk(): bool {
	if ( class_exists( 'TaxID\\Etims\\Client' ) ) {
		return true; // Already loaded, for example through Composer.
	}
	foreach ( array( __DIR__ . '/lib/taxid-etims/autoload.php', dirname( __DIR__, 2 ) . '/php/autoload.php' ) as $autoload ) {
		if ( is_readable( $autoload ) ) {
			require_once $autoload;
			return class_exists( 'TaxID\\Etims\\Client' );
		}
	}
	return false;
}

add_action(
	'before_woocommerce_init',
	static function (): void {
		if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'custom_order_tables', __FILE__, true );
			\Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility( 'cart_checkout_blocks', __FILE__, true );
		}
	}
);

add_action(
	'plugins_loaded',
	static function (): void {
		$problem = null;
		if ( ! class_exists( 'WooCommerce' ) ) {
			$problem = __( 'TaxID eTIMS for WooCommerce needs WooCommerce to be active.', 'taxid-etims-for-woocommerce' );
		} elseif ( ! function_exists( 'mb_substr' ) ) {
			$problem = __( 'TaxID eTIMS for WooCommerce needs the PHP mbstring extension.', 'taxid-etims-for-woocommerce' );
		} elseif ( ! taxid_etims_wc_load_sdk() ) {
			$problem = __( 'TaxID eTIMS for WooCommerce is missing its bundled SDK. Reinstall the plugin from a release zip.', 'taxid-etims-for-woocommerce' );
		}
		if ( null !== $problem ) {
			add_action(
				'admin_notices',
				static function () use ( $problem ): void {
					echo '<div class="notice notice-error"><p>' . esc_html( $problem ) . '</p></div>';
				}
			);
			return;
		}
		foreach ( array( 'settings', 'wp-transport', 'order-mapper', 'fiscaliser', 'webhook', 'admin', 'frontend' ) as $part ) {
			require_once __DIR__ . "/includes/class-{$part}.php";
		}
		TaxID_WC_Settings::register();
		TaxID_WC_Fiscaliser::register();
		TaxID_WC_Webhook::register();
		TaxID_WC_Frontend::register();
		if ( is_admin() ) {
			TaxID_WC_Admin::register();
		}
	}
);

add_filter(
	'plugin_action_links_' . plugin_basename( __FILE__ ),
	static function ( array $links ): array {
		$url = admin_url( 'admin.php?page=wc-settings&tab=taxid_etims' );
		array_unshift( $links, '<a href="' . esc_url( $url ) . '">' . esc_html__( 'Settings', 'taxid-etims-for-woocommerce' ) . '</a>' );
		return $links;
	}
);
