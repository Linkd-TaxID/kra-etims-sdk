<?php
/**
 * Customer-facing parts: the optional buyer KRA PIN at checkout and the signed
 * receipt details on the order page and in emails.
 *
 * @package TaxID_Etims_For_WooCommerce
 */

declare(strict_types=1);

use TaxID\Etims\Invoice;

defined( 'ABSPATH' ) || exit;

final class TaxID_WC_Frontend {

	public static function register(): void {
		$settings = TaxID_WC_Settings::get();
		if ( 'yes' === $settings['collect_buyer_pin'] ) {
			add_filter( 'woocommerce_checkout_fields', array( self::class, 'classic_field' ) );
			add_action( 'woocommerce_after_checkout_validation', array( self::class, 'validate_classic' ), 10, 2 );
			add_action( 'woocommerce_checkout_create_order', array( self::class, 'save_classic' ), 10, 2 );
			add_action( 'woocommerce_init', array( self::class, 'block_field' ) );
		}
		add_action( 'woocommerce_order_details_after_order_table', array( self::class, 'order_details' ) );
		add_action( 'woocommerce_email_after_order_table', array( self::class, 'email' ), 10, 4 );
	}

	// ---- buyer PIN -----------------------------------------------------------------

	/** @param array<string, array<string, mixed>> $fields */
	public static function classic_field( array $fields ): array {
		$fields['billing']['billing_kra_pin'] = array(
			'type'        => 'text',
			'label'       => __( 'KRA PIN (for a business tax invoice)', 'taxid-etims-for-woocommerce' ),
			'placeholder' => 'P051234567A',
			'required'    => false,
			'class'       => array( 'form-row-wide' ),
			'priority'    => 35,
			'maxlength'   => 11,
		);
		return $fields;
	}

	/** @param array<string, mixed> $data */
	public static function validate_classic( array $data, WP_Error $errors ): void {
		$pin = strtoupper( trim( (string) ( $data['billing_kra_pin'] ?? '' ) ) );
		if ( '' !== $pin && 1 !== preg_match( Invoice::KRA_PIN_PATTERN, $pin ) ) {
			$errors->add( 'validation', __( 'Enter a valid KRA PIN, like P051234567A, or leave it empty.', 'taxid-etims-for-woocommerce' ) );
		}
	}

	/** @param array<string, mixed> $data */
	public static function save_classic( WC_Order $order, array $data ): void {
		$pin = strtoupper( trim( (string) ( $data['billing_kra_pin'] ?? '' ) ) );
		if ( '' !== $pin ) {
			$order->update_meta_data( '_taxid_buyer_pin', $pin );
		}
	}

	/** Block checkout (WooCommerce 8.9+): stored as _wc_other/taxid/kra-pin, which the mapper reads. */
	public static function block_field(): void {
		if ( ! function_exists( 'woocommerce_register_additional_checkout_field' ) ) {
			return;
		}
		woocommerce_register_additional_checkout_field(
			array(
				'id'                => 'taxid/kra-pin',
				'label'             => __( 'KRA PIN (for a business tax invoice)', 'taxid-etims-for-woocommerce' ),
				'optionalLabel'     => __( 'KRA PIN (optional, for a business tax invoice)', 'taxid-etims-for-woocommerce' ),
				'location'          => 'order',
				'type'              => 'text',
				'required'          => false,
				'attributes'        => array(
					'autocomplete' => 'off',
					'maxLength'    => 11,
				),
				'sanitize_callback' => static fn ( $value ) => strtoupper( trim( (string) $value ) ),
				'validate_callback' => static function ( $value ) {
					if ( '' !== (string) $value && 1 !== preg_match( Invoice::KRA_PIN_PATTERN, (string) $value ) ) {
						return new WP_Error( 'taxid_invalid_pin', __( 'Enter a valid KRA PIN, like P051234567A, or leave it empty.', 'taxid-etims-for-woocommerce' ) );
					}
					return true;
				},
			)
		);
	}

	// ---- receipt display ---------------------------------------------------------------

	public static function order_details( WC_Order $order ): void {
		self::receipt( $order, false );
	}

	public static function email( WC_Order $order, bool $sent_to_admin, bool $plain_text, $email = null ): void {
		self::receipt( $order, $plain_text );
	}

	private static function receipt( WC_Order $order, bool $plain_text ): void {
		if ( 'SIGNED' !== $order->get_meta( TaxID_WC_Fiscaliser::STATUS ) ) {
			return;
		}
		$rows = array(
			__( 'KRA CU invoice number', 'taxid-etims-for-woocommerce' ) => (string) $order->get_meta( '_taxid_cu_invoice_number' ),
			__( 'Control unit', 'taxid-etims-for-woocommerce' )          => (string) $order->get_meta( '_taxid_sdc_id' ),
			__( 'Receipt signature', 'taxid-etims-for-woocommerce' )     => (string) $order->get_meta( '_taxid_receipt_signature' ),
			__( 'Verification data', 'taxid-etims-for-woocommerce' )     => (string) $order->get_meta( '_taxid_qr_payload' ),
		);
		$rows = array_filter( $rows, static fn ( string $v ): bool => '' !== $v );
		if ( $plain_text ) {
			echo "\n" . esc_html( strtoupper( __( 'KRA eTIMS tax receipt', 'taxid-etims-for-woocommerce' ) ) ) . "\n";
			foreach ( $rows as $label => $value ) {
				echo esc_html( $label . ': ' . $value ) . "\n";
			}
			return;
		}
		echo '<section class="taxid-etims-receipt"><h2>' . esc_html__( 'KRA eTIMS tax receipt', 'taxid-etims-for-woocommerce' ) . '</h2><table class="shop_table"><tbody>';
		foreach ( $rows as $label => $value ) {
			echo '<tr><th scope="row">' . esc_html( $label ) . '</th><td style="word-break:break-all">' . esc_html( $value ) . '</td></tr>';
		}
		echo '</tbody></table></section>';
	}
}
