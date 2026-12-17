<?php
/**
 * Turns a WooCommerce order into a TaxID sale invoice.
 *
 * The receipt must show what the customer paid, to the cent. WooCommerce keeps
 * line prices ex-tax with extra precision, so each line is rebuilt from its
 * VAT-inclusive totals: the unit price is the subtotal per unit rounded up to
 * the cent, and anything that rounding or a coupon adds becomes a line discount.
 * The line total therefore equals the paid amount exactly, and the SDK splits
 * VAT from it with KRA's rules.
 *
 * @package TaxID_Etims_For_WooCommerce
 */

declare(strict_types=1);

use TaxID\Etims\Decimal;
use TaxID\Etims\Invoice;
use TaxID\Etims\Tax;

defined( 'ABSPATH' ) || exit;

/**
 * Maps orders to invoices. Uses only WC_Order and WC_Product getters, so it can
 * be tested without WordPress.
 */
final class TaxID_WC_Order_Mapper {

	public const NAIROBI = 'Africa/Nairobi';

	/** KRA payment type codes: 01 cash, 02 credit, 03 cash/credit, 04 bank cheque, 05 card, 06 mobile money, 07 other. */
	private const PAYMENT_TYPES = array( '01', '02', '03', '04', '05', '06', '07' );

	/**
	 * @param array<string, mixed> $settings Plugin settings (see TaxID_WC_Settings::defaults()).
	 */
	public function __construct( private array $settings ) {
	}

	/**
	 * @param WC_Order $order   The paid order.
	 * @param string   $invc_no The client reference to send (stable per attempt).
	 * @return array{invoice: array<string, mixed>, line_map: array<int, int>, warnings: list<string>}
	 *         line_map: WooCommerce order item id => 1-based line sequence on the receipt.
	 * @throws InvalidArgumentException When the order cannot be expressed as a valid invoice.
	 */
	public function map( $order, string $invc_no ): array {
		$items    = array();
		$line_map = array();
		$warnings = array();
		$wc_tax   = Decimal::of( '0' );

		foreach ( $order->get_items( 'line_item' ) as $item_id => $item ) {
			$product = $item->get_product();
			$band    = $this->band_for( $product );
			$cls     = $this->classification_for( $product );
			$code    = $this->item_code( $product, (int) $item_id );
			$items[] = $this->line(
				(string) $item->get_name(),
				$code,
				$band,
				$cls,
				self::dec( $item->get_quantity() ),
				self::dec( $item->get_subtotal() )->plus( self::dec( $item->get_subtotal_tax() ) ),
				self::dec( $item->get_total() )->plus( self::dec( $item->get_total_tax() ) )
			);
			$line_map[ (int) $item_id ] = count( $items );
			$wc_tax                     = $wc_tax->plus( self::dec( $item->get_total_tax() ) );
		}

		foreach ( $order->get_items( 'shipping' ) as $item_id => $item ) {
			$gross = self::dec( $item->get_total() )->plus( self::dec( $item->get_total_tax() ) );
			if ( $gross->isZero() ) {
				continue; // Free shipping adds nothing to the receipt.
			}
			$items[]                    = $this->line(
				'Shipping: ' . $item->get_name(),
				'SHIPPING',
				(string) $this->settings['shipping_tax_band'],
				(string) $this->settings['shipping_item_cls_cd'],
				Decimal::of( '1' ),
				$gross,
				$gross
			);
			$line_map[ (int) $item_id ] = count( $items );
			$wc_tax                     = $wc_tax->plus( self::dec( $item->get_total_tax() ) );
		}

		foreach ( $order->get_items( 'fee' ) as $item_id => $item ) {
			$gross = self::dec( $item->get_total() )->plus( self::dec( $item->get_total_tax() ) );
			if ( $gross->isNegative() ) {
				throw new InvalidArgumentException(
					sprintf( 'Fee "%s" is negative. Use a coupon for discounts; negative fees cannot appear on a KRA receipt.', $item->get_name() )
				);
			}
			if ( $gross->isZero() ) {
				continue;
			}
			$items[]                    = $this->line(
				(string) $item->get_name(),
				'FEE-' . (int) $item_id,
				(string) $this->settings['default_tax_band'],
				(string) $this->settings['default_item_cls_cd'],
				Decimal::of( '1' ),
				$gross,
				$gross
			);
			$line_map[ (int) $item_id ] = count( $items );
			$wc_tax                     = $wc_tax->plus( self::dec( $item->get_total_tax() ) );
		}

		if ( array() === $items ) {
			throw new InvalidArgumentException( 'The order has no chargeable lines to fiscalise.' );
		}

		$extra = array( 'pmtTyCd' => $this->payment_type( (string) $order->get_payment_method() ) );
		$pin   = $this->buyer_pin( $order );
		if ( '' !== $pin ) {
			$extra['custPin'] = $pin;
			$extra['custNm']  = $this->buyer_name( $order );
		}

		$invoice = Invoice::build(
			(string) $this->settings['supplier_pin'],
			(string) $this->settings['branch_id'],
			$invc_no,
			$this->confirm_dt( $order ),
			$items,
			$extra
		);

		$paid = self::dec( $order->get_total() )->toFixed( 2 );
		if ( $paid !== $invoice['totAmt'] ) {
			$warnings[] = sprintf(
				'The receipt total (KES %s) differs from the order total (KES %s), for example because of a gift card or store credit.',
				$invoice['totAmt'],
				$paid
			);
		}
		$wc_tax_text = $wc_tax->toFixed( 2 );
		if ( Decimal::of( $wc_tax_text )->minus( $invoice['totTaxAmt'] )->round( 2 )->compare( '1' ) > 0
			|| Decimal::of( $invoice['totTaxAmt'] )->minus( $wc_tax_text )->round( 2 )->compare( '1' ) > 0 ) {
			$warnings[] = sprintf(
				'WooCommerce charged KES %s VAT but the KRA tax bands give KES %s. Check the products\' eTIMS tax bands and your WooCommerce tax rates.',
				$wc_tax_text,
				$invoice['totTaxAmt']
			);
		}

		return array(
			'invoice'  => $invoice,
			'line_map' => $line_map,
			'warnings' => $warnings,
		);
	}

	/**
	 * One VAT-inclusive line whose total is exactly $gross_total.
	 *
	 * @return array<string, string|null>
	 */
	private function line( string $name, string $code, string $band, string $cls, Decimal $qty, Decimal $gross_subtotal, Decimal $gross_total ): array {
		if ( $qty->compare( '0' ) <= 0 ) {
			throw new InvalidArgumentException( sprintf( 'Line "%s" has no quantity.', $name ) );
		}
		$subtotal = Decimal::of( $gross_subtotal->toFixed( 2 ) );
		$total    = Decimal::of( $gross_total->toFixed( 2 ) );
		$quantity = Decimal::of( $qty->toFixed( 4 ) );
		// Unit price rounded up to the cent, so qty × unit covers the subtotal.
		$unit = $subtotal->div( $quantity )->truncate( 2 );
		if ( Decimal::of( $unit->times( $quantity )->toFixed( 2 ) )->compare( $subtotal ) < 0 ) {
			$unit = $unit->plus( '0.01' );
		}
		$gross    = Decimal::of( $unit->times( $quantity )->toFixed( 2 ) );
		$discount = $gross->minus( $total );
		if ( $discount->isNegative() ) {
			throw new InvalidArgumentException( sprintf( 'Line "%s" costs more after discounts than before; it cannot be expressed on a KRA receipt.', $name ) );
		}
		$options = array(
			'qty'      => $quantity->toString(),
			'discount' => $discount->toFixed( 2 ),
		);
		if ( '' !== $cls ) {
			$options['itemClsCd'] = $cls;
		}
		return Tax::calculateItem( mb_substr( $name, 0, 200, 'UTF-8' ), $code, $unit->toFixed( 2 ), $band, $options );
	}

	/** @param WC_Product|false|null $product */
	private function band_for( $product ): string {
		$band = $product ? (string) $this->product_meta( $product, '_taxid_tax_band' ) : '';
		$band = '' !== $band ? $band : (string) $this->settings['default_tax_band'];
		if ( ! in_array( $band, Tax::TAX_BANDS, true ) ) {
			throw new InvalidArgumentException( sprintf( 'Tax band "%s" is not one of A, B, C, D, E.', $band ) );
		}
		return $band;
	}

	/** @param WC_Product|false|null $product */
	private function classification_for( $product ): string {
		$cls = $product ? trim( (string) $this->product_meta( $product, '_taxid_item_cls_cd' ) ) : '';
		$cls = '' !== $cls ? $cls : trim( (string) $this->settings['default_item_cls_cd'] );
		if ( '' !== $cls && 1 !== preg_match( '/^[0-9]{8,10}$/', $cls ) ) {
			throw new InvalidArgumentException( sprintf( 'Item classification code "%s" must be 8 to 10 digits.', $cls ) );
		}
		return $cls;
	}

	/**
	 * Variations inherit the parent product's eTIMS settings unless they set their own.
	 *
	 * @param WC_Product $product
	 */
	private function product_meta( $product, string $key ): string {
		$value = (string) $product->get_meta( $key );
		if ( '' === $value && $product->get_parent_id() > 0 && function_exists( 'wc_get_product' ) ) {
			$parent = wc_get_product( $product->get_parent_id() );
			$value  = $parent ? (string) $parent->get_meta( $key ) : '';
		}
		return $value;
	}

	/** @param WC_Product|false|null $product */
	private function item_code( $product, int $item_id ): string {
		$sku = $product ? trim( (string) $product->get_sku() ) : '';
		if ( '' !== $sku ) {
			return mb_substr( $sku, 0, 50, 'UTF-8' );
		}
		return $product ? 'WC-' . $product->get_id() : 'WC-ITEM-' . $item_id;
	}

	private function payment_type( string $gateway ): string {
		foreach ( preg_split( '/\R/', (string) $this->settings['payment_type_map'] ) ?: array() as $line ) {
			$parts = array_map( 'trim', explode( '=', $line, 2 ) );
			if ( 2 === count( $parts ) && '' !== $parts[0] && strcasecmp( $parts[0], $gateway ) === 0 && in_array( $parts[1], self::PAYMENT_TYPES, true ) ) {
				return $parts[1];
			}
		}
		if ( 'cod' === $gateway ) {
			return '01';
		}
		if ( 'cheque' === $gateway ) {
			return '04';
		}
		if ( false !== stripos( $gateway, 'mpesa' ) || false !== stripos( $gateway, 'm-pesa' ) ) {
			return '06';
		}
		$default = (string) $this->settings['default_payment_type'];
		return in_array( $default, self::PAYMENT_TYPES, true ) ? $default : '07';
	}

	/** @param WC_Order $order */
	private function buyer_pin( $order ): string {
		foreach ( array( '_taxid_buyer_pin', '_wc_other/taxid/kra-pin', '_wc_billing/taxid/kra-pin' ) as $key ) {
			$pin = strtoupper( trim( (string) $order->get_meta( $key ) ) );
			if ( '' !== $pin ) {
				if ( 1 !== preg_match( Invoice::KRA_PIN_PATTERN, $pin ) ) {
					throw new InvalidArgumentException( sprintf( 'Buyer KRA PIN "%s" is not valid (expected A000000000B).', $pin ) );
				}
				return $pin;
			}
		}
		return '';
	}

	/** @param WC_Order $order */
	private function buyer_name( $order ): string {
		$name = trim( (string) $order->get_billing_company() );
		if ( '' === $name ) {
			$name = trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
		}
		return '' !== $name ? mb_substr( $name, 0, 60, 'UTF-8' ) : 'N/A';
	}

	/** @param WC_Order $order */
	private function confirm_dt( $order ): string {
		$date = $order->get_date_paid() ?: $order->get_date_created();
		$when = $date ? new DateTimeImmutable( '@' . $date->getTimestamp() ) : new DateTimeImmutable( 'now' );
		return $when->setTimezone( new DateTimeZone( self::NAIROBI ) )->format( 'YmdHis' );
	}

	/**
	 * WooCommerce returns amounts as strings or floats; floats are formatted with
	 * six decimals (WooCommerce's own precision) before they become exact decimals.
	 */
	public static function dec( mixed $value ): Decimal {
		if ( is_float( $value ) ) {
			$value = sprintf( '%.6F', $value );
		}
		$text = trim( (string) $value );
		return Decimal::of( '' === $text ? '0' : $text );
	}
}
