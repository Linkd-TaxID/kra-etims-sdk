<?php
/**
 * Admin screens: product tax fields, the order's KRA eTIMS box and order actions.
 *
 * @package TaxID_Etims_For_WooCommerce
 */

declare(strict_types=1);

use Automattic\WooCommerce\Internal\DataStores\Orders\CustomOrdersTableController;

defined( 'ABSPATH' ) || exit;

final class TaxID_WC_Admin {

	public static function register(): void {
		add_action( 'woocommerce_product_options_tax', array( self::class, 'product_fields' ) );
		add_action( 'woocommerce_admin_process_product_object', array( self::class, 'save_product_fields' ) );
		add_action( 'add_meta_boxes', array( self::class, 'meta_box' ) );
		add_filter( 'woocommerce_order_actions', array( self::class, 'order_actions' ), 10, 2 );
		add_action( 'woocommerce_order_action_taxid_etims_send', array( self::class, 'action_send' ) );
		add_action( 'woocommerce_order_action_taxid_etims_check', array( self::class, 'action_check' ) );
		add_action( 'woocommerce_order_action_taxid_etims_new_attempt', array( self::class, 'action_new_attempt' ) );
		add_action( 'admin_notices', array( self::class, 'notices' ) );
	}

	// ---- products ----------------------------------------------------------------

	public static function product_fields(): void {
		echo '<div class="options_group show_if_simple show_if_variable show_if_external">';
		woocommerce_wp_select(
			array(
				'id'          => '_taxid_tax_band',
				'label'       => __( 'KRA eTIMS tax band', 'taxid-etims-for-woocommerce' ),
				'options'     => array(
					''  => __( 'Store default', 'taxid-etims-for-woocommerce' ),
					'A' => __( 'A: Exempt (0%)', 'taxid-etims-for-woocommerce' ),
					'B' => __( 'B: Standard VAT (16%)', 'taxid-etims-for-woocommerce' ),
					'C' => __( 'C: Zero-rated (0%)', 'taxid-etims-for-woocommerce' ),
					'D' => __( 'D: Non-VAT (0%)', 'taxid-etims-for-woocommerce' ),
					'E' => __( 'E: Special rate (8%)', 'taxid-etims-for-woocommerce' ),
				),
				'desc_tip'    => true,
				'description' => __( 'The band KRA applies to this product. It should agree with the WooCommerce tax class.', 'taxid-etims-for-woocommerce' ),
			)
		);
		woocommerce_wp_text_input(
			array(
				'id'                => '_taxid_item_cls_cd',
				'label'             => __( 'KRA item classification code', 'taxid-etims-for-woocommerce' ),
				'placeholder'       => __( 'Store default', 'taxid-etims-for-woocommerce' ),
				'custom_attributes' => array( 'pattern' => '[0-9]{8,10}' ),
				'desc_tip'          => true,
				'description'       => __( 'The 8 to 10 digit KRA commodity code. Search the codes in your TaxID workspace.', 'taxid-etims-for-woocommerce' ),
			)
		);
		echo '</div>';
	}

	public static function save_product_fields( WC_Product $product ): void {
		// phpcs:disable WordPress.Security.NonceVerification.Missing -- WooCommerce verified the product form nonce.
		$band = isset( $_POST['_taxid_tax_band'] ) ? sanitize_text_field( wp_unslash( $_POST['_taxid_tax_band'] ) ) : '';
		$cls  = isset( $_POST['_taxid_item_cls_cd'] ) ? preg_replace( '/\D/', '', sanitize_text_field( wp_unslash( $_POST['_taxid_item_cls_cd'] ) ) ) : '';
		// phpcs:enable
		$product->update_meta_data( '_taxid_tax_band', in_array( $band, array( 'A', 'B', 'C', 'D', 'E' ), true ) ? $band : '' );
		$product->update_meta_data( '_taxid_item_cls_cd', 1 === preg_match( '/^[0-9]{8,10}$/', (string) $cls ) ? $cls : '' );
	}

	// ---- orders ------------------------------------------------------------------

	public static function meta_box(): void {
		$screen = class_exists( CustomOrdersTableController::class ) && function_exists( 'wc_get_container' )
			&& wc_get_container()->get( CustomOrdersTableController::class )->custom_orders_table_usage_is_enabled()
			? wc_get_page_screen_id( 'shop-order' )
			: 'shop_order';
		add_meta_box( 'taxid-etims', __( 'KRA eTIMS', 'taxid-etims-for-woocommerce' ), array( self::class, 'render_meta_box' ), $screen, 'side', 'default' );
	}

	/** @param WP_Post|WC_Order $post_or_order */
	public static function render_meta_box( $post_or_order ): void {
		$order = $post_or_order instanceof WC_Order ? $post_or_order : wc_get_order( $post_or_order->ID );
		if ( ! $order ) {
			return;
		}
		$status = (string) $order->get_meta( TaxID_WC_Fiscaliser::STATUS );
		echo '<p><strong>' . esc_html__( 'Status:', 'taxid-etims-for-woocommerce' ) . '</strong> ' . esc_html( self::status_label( $status ) ) . '</p>';
		$rows = array(
			__( 'CU invoice number', 'taxid-etims-for-woocommerce' ) => '_taxid_cu_invoice_number',
			__( 'Control unit', 'taxid-etims-for-woocommerce' )      => '_taxid_sdc_id',
			__( 'Receipt signature', 'taxid-etims-for-woocommerce' ) => '_taxid_receipt_signature',
			__( 'Signed at', 'taxid-etims-for-woocommerce' )         => '_taxid_vscu_timestamp',
			__( 'Reference', 'taxid-etims-for-woocommerce' )         => TaxID_WC_Fiscaliser::REFERENCE,
			__( 'TaxID purchase ID', 'taxid-etims-for-woocommerce' ) => TaxID_WC_Fiscaliser::PURCHASE_ID,
			__( 'Request ID', 'taxid-etims-for-woocommerce' )        => TaxID_WC_Fiscaliser::REQUEST_ID,
		);
		echo '<ul class="taxid-etims-details">';
		foreach ( $rows as $label => $key ) {
			$value = (string) $order->get_meta( $key );
			if ( '' !== $value ) {
				echo '<li>' . esc_html( $label ) . ': <code>' . esc_html( $value ) . '</code></li>';
			}
		}
		echo '</ul>';
		$error = (string) $order->get_meta( TaxID_WC_Fiscaliser::LAST_ERROR );
		if ( '' !== $error && 'SIGNED' !== $status ) {
			echo '<p class="description">' . esc_html__( 'Last problem:', 'taxid-etims-for-woocommerce' ) . ' ' . esc_html( $error ) . '</p>';
		}
		if ( '1' === $order->get_meta( TaxID_WC_Fiscaliser::ATTENTION ) ) {
			echo '<p><mark class="order-status status-on-hold"><span>' . esc_html__( 'Needs attention', 'taxid-etims-for-woocommerce' ) . '</span></mark></p>';
		}
		echo '<p class="description">' . esc_html__( 'Use the order actions menu to send, check or retry.', 'taxid-etims-for-woocommerce' ) . '</p>';
	}

	public static function status_label( string $status ): string {
		$labels = array(
			''                        => __( 'Not sent', 'taxid-etims-for-woocommerce' ),
			'QUEUED'                  => __( 'Queued for sending', 'taxid-etims-for-woocommerce' ),
			'LOOKUP'                  => __( 'Outcome unknown; checking TaxID', 'taxid-etims-for-woocommerce' ),
			'ERROR'                   => __( 'Not sent (fix the problem, then start a new attempt)', 'taxid-etims-for-woocommerce' ),
			'SKIPPED'                 => __( 'Not needed (zero total)', 'taxid-etims-for-woocommerce' ),
			'SIGNED'                  => __( 'Signed by KRA', 'taxid-etims-for-woocommerce' ),
			'PENDING_SYNC'            => __( 'Accepted; waiting for KRA signature', 'taxid-etims-for-woocommerce' ),
			'OUTCOME_UNKNOWN'         => __( 'Reconciling with KRA', 'taxid-etims-for-woocommerce' ),
			'RECONCILIATION_REQUIRED' => __( 'Reconciling with KRA', 'taxid-etims-for-woocommerce' ),
			'NOT_SENT'                => __( 'Not sent to KRA', 'taxid-etims-for-woocommerce' ),
			'FAILED'                  => __( 'Rejected by KRA', 'taxid-etims-for-woocommerce' ),
		);
		return $labels[ $status ] ?? $status;
	}

	/**
	 * @param array<string, string> $actions
	 * @param WC_Order|null         $order
	 */
	public static function order_actions( array $actions, $order = null ): array {
		if ( ! $order instanceof WC_Order || ! current_user_can( 'manage_woocommerce' ) ) {
			return $actions;
		}
		$status = (string) $order->get_meta( TaxID_WC_Fiscaliser::STATUS );
		if ( '' === $status || TaxID_WC_Fiscaliser::QUEUED === $status ) {
			$actions['taxid_etims_send'] = __( 'Send to KRA eTIMS now', 'taxid-etims-for-woocommerce' );
		}
		if ( TaxID_WC_Fiscaliser::LOOKUP === $status || in_array( $status, TaxID_WC_Fiscaliser::PENDING_STATUSES, true ) ) {
			$actions['taxid_etims_check'] = __( 'Check KRA eTIMS status', 'taxid-etims-for-woocommerce' );
		}
		if ( in_array( $status, TaxID_WC_Fiscaliser::FINAL_FAILURES, true ) ) {
			$actions['taxid_etims_new_attempt'] = __( 'Start a new KRA eTIMS attempt', 'taxid-etims-for-woocommerce' );
		}
		return $actions;
	}

	public static function action_send( WC_Order $order ): void {
		$status = (string) $order->get_meta( TaxID_WC_Fiscaliser::STATUS );
		if ( '' === $status ) {
			TaxID_WC_Fiscaliser::queue( $order, TaxID_WC_Settings::get() );
			return;
		}
		if ( TaxID_WC_Fiscaliser::QUEUED === $status ) {
			$order->update_meta_data( TaxID_WC_Fiscaliser::TRIES, 0 );
			$order->delete_meta_data( TaxID_WC_Fiscaliser::ATTENTION );
			$order->save();
			TaxID_WC_Fiscaliser::schedule( 'taxid_etims_submit', array( $order->get_id() ), 0 );
		}
	}

	public static function action_check( WC_Order $order ): void {
		$order->update_meta_data( TaxID_WC_Fiscaliser::TRIES, 0 );
		$order->delete_meta_data( TaxID_WC_Fiscaliser::ATTENTION );
		$order->save();
		$hook = TaxID_WC_Fiscaliser::LOOKUP === $order->get_meta( TaxID_WC_Fiscaliser::STATUS ) ? 'taxid_etims_lookup' : 'taxid_etims_check';
		TaxID_WC_Fiscaliser::schedule( $hook, array( $order->get_id() ), 0 );
	}

	public static function action_new_attempt( WC_Order $order ): void {
		TaxID_WC_Fiscaliser::start_new_attempt( $order );
	}

	/** One notice listing how many orders need attention. */
	public static function notices(): void {
		if ( ! current_user_can( 'manage_woocommerce' ) ) {
			return;
		}
		$count = get_transient( 'taxid_etims_attention_count' );
		if ( false === $count ) {
			$count = count(
				wc_get_orders(
					array(
						'limit'      => 50,
						'return'     => 'ids',
						'meta_key'   => TaxID_WC_Fiscaliser::ATTENTION, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
						'meta_value' => '1', // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
					)
				)
			);
			set_transient( 'taxid_etims_attention_count', $count, 10 * MINUTE_IN_SECONDS );
		}
		if ( (int) $count > 0 ) {
			echo '<div class="notice notice-warning"><p>' . esc_html(
				sprintf(
					/* translators: %d: number of orders */
					_n( '%d order needs attention for KRA eTIMS. Open it and check its KRA eTIMS box.', '%d orders need attention for KRA eTIMS. Open them and check their KRA eTIMS box.', (int) $count, 'taxid-etims-for-woocommerce' ),
					(int) $count
				)
			) . '</p></div>';
		}
	}
}
