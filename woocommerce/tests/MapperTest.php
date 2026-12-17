<?php

declare(strict_types=1);

use TaxID\Etims\Tests\Assert;

$map = static function ( WC_Order $order, array $settings = array() ): array {
	wp_stub_settings( $settings );
	return ( new TaxID_WC_Order_Mapper( TaxID_WC_Settings::get() ) )->map( $order, 'WC-' . $order->get_id() );
};

return array(
	'a VAT-inclusive line matches the paid total and KRA split' => function () use ( $map ): void {
		$order = new WC_Order( 101, '5800.00' );
		$order->add( 'line_item', 1, array( 'name' => 'Consulting', 'qty' => 1, 'total' => '5000.000000', 'total_tax' => '800.000000', 'product' => new WC_Product( 7, 'SRV-001' ) ) );
		$out  = $map( $order );
		$line = $out['invoice']['itemList'][0];
		Assert::same( '5800.00', $out['invoice']['totAmt'] );
		Assert::same( array( '5800.00', '5000.00', '800.00', 'SRV-001', '10101601' ), array( $line['totAmt'], $line['taxblAmt'], $line['taxAmt'], $line['itemCd'], $line['itemClsCd'] ) );
		Assert::same( array(), $out['warnings'] );
		Assert::same( array( 1 => 1 ), $out['line_map'] );
		Assert::same( '20261207145500', $out['invoice']['confirmDt'], 'paid time in Nairobi (UTC+3)' );
		Assert::same( '01', $out['invoice']['pmtTyCd'], 'cash on delivery' );
	},
	'uneven unit prices round up and the cent comes back as a discount' => function () use ( $map ): void {
		// 3 × 33.333… = 100.00 paid: unit 33.34, supply 100.02, discount 0.02.
		$order = new WC_Order( 102, '100.00' );
		$order->add( 'line_item', 1, array( 'name' => 'Pens', 'qty' => 3, 'total' => '86.206897', 'total_tax' => '13.793103', 'product' => new WC_Product( 8, 'PEN' ) ) );
		$line = $map( $order )['invoice']['itemList'][0];
		Assert::same( array( '33.34', '100.02', '0.02', '100.00' ), array( $line['uprc'], $line['splyAmt'], $line['dcAmt'], $line['totAmt'] ) );
	},
	'a coupon becomes the line discount' => function () use ( $map ): void {
		$order = new WC_Order( 103, '1044.00' );
		$order->add( 'line_item', 1, array( 'name' => 'Shoes', 'qty' => 2, 'subtotal' => '1000.000000', 'subtotal_tax' => '160.000000', 'total' => '900.000000', 'total_tax' => '144.000000', 'product' => new WC_Product( 9, 'SHOE' ) ) );
		$line = $map( $order )['invoice']['itemList'][0];
		Assert::same( array( '580.00', '1160.00', '116.00', '1044.00', '900.00', '144.00' ), array( $line['uprc'], $line['splyAmt'], $line['dcAmt'], $line['totAmt'], $line['taxblAmt'], $line['taxAmt'] ) );
	},
	'shipping, product bands and variations inheriting the parent' => function () use ( $map ): void {
		$parent = new WC_Product( 20, 'FLOUR' );
		$parent->meta['_taxid_tax_band']    = 'A';
		$parent->meta['_taxid_item_cls_cd'] = '10101601';
		$variation = new WC_Product( 21, 'FLOUR-2KG', 20 );
		$order     = new WC_Order( 104, '516.00' );
		$order->add( 'line_item', 5, array( 'name' => 'Flour 2kg', 'qty' => 2, 'total' => '400.00', 'total_tax' => '0', 'product' => $variation ) );
		$order->add( 'shipping', 6, array( 'name' => 'Courier', 'total' => '100.00', 'total_tax' => '16.00' ) );
		$out = $map( $order );
		Assert::same( array( 'A', 'B' ), array_column( $out['invoice']['itemList'], 'taxTyCd' ) );
		Assert::same( array( '10101601', '78102200' ), array_column( $out['invoice']['itemList'], 'itemClsCd' ) );
		Assert::same( 'Shipping: Courier', $out['invoice']['itemList'][1]['itemNm'] );
		Assert::same( array( 5 => 1, 6 => 2 ), $out['line_map'] );
		Assert::same( '516.00', $out['invoice']['totAmt'] );
	},
	'mixed bands without classification codes explain what to fix' => function () use ( $map ): void {
		$a = new WC_Product( 30, 'A1' );
		$a->meta['_taxid_tax_band'] = 'A';
		$order = new WC_Order( 105, '216.00' );
		$order->add( 'line_item', 1, array( 'name' => 'Exempt', 'total' => '100', 'product' => $a ) );
		$order->add( 'line_item', 2, array( 'name' => 'Taxed', 'total' => '100', 'total_tax' => '16', 'product' => new WC_Product( 31, 'B1' ) ) );
		$out = $map( $order, array( 'default_item_cls_cd' => '' ) );
		Assert::throws( InvalidArgumentException::class, fn () => \TaxID\Etims\Payload::sale( $out['invoice'] ), '/mixed-band \(A, B\).*itemClsCd/' );
	},
	'buyer PIN and name go on the invoice' => function () use ( $map ): void {
		$order = new WC_Order( 106, '116.00' );
		$order->meta['_wc_other/taxid/kra-pin'] = 'A000123456B';
		$order->billing['company']              = 'Duka la Mfano Ltd';
		$order->add( 'line_item', 1, array( 'name' => 'Item', 'total' => '100', 'total_tax' => '16', 'product' => new WC_Product( 40, 'I1' ) ) );
		$invoice = $map( $order )['invoice'];
		Assert::same( array( 'A000123456B', 'Duka la Mfano Ltd' ), array( $invoice['custPin'], $invoice['custNm'] ) );
		$order->meta['_wc_other/taxid/kra-pin'] = 'not-a-pin';
		Assert::throws( InvalidArgumentException::class, fn () => $map( $order ), '/not valid/' );
	},
	'payment types: mapping lines, M-Pesa detection and the default' => function () use ( $map ): void {
		$order = new WC_Order( 107, '116.00' );
		$order->add( 'line_item', 1, array( 'name' => 'Item', 'total' => '100', 'total_tax' => '16', 'product' => new WC_Product( 41, 'I1' ) ) );
		foreach ( array( 'woo-mpesa-payment-gateway' => '06', 'bacs' => '07', 'stripe' => '05' ) as $gateway => $code ) {
			$order->gateway = $gateway;
			Assert::same( $code, $map( $order, array( 'payment_type_map' => "bacs=07\nbogus=99" ) )['invoice']['pmtTyCd'], $gateway );
		}
	},
	'differences from WooCommerce totals and tax are reported, not hidden' => function () use ( $map ): void {
		$order = new WC_Order( 108, '1000.00' ); // e.g. KES 160 paid by gift card
		$order->add( 'line_item', 1, array( 'name' => 'Item', 'total' => '1000', 'total_tax' => '0', 'product' => new WC_Product( 42, 'I1' ) ) );
		$order->total = '840.00';
		$warnings     = $map( $order )['warnings'];
		Assert::same( 2, count( $warnings ) );
		Assert::true( str_contains( $warnings[0], 'differs from the order total' ) );
		Assert::true( str_contains( $warnings[1], 'charged KES 0.00 VAT' ) );
	},
	'negative fees are refused' => function () use ( $map ): void {
		$order = new WC_Order( 109, '90.00' );
		$order->add( 'line_item', 1, array( 'name' => 'Item', 'total' => '100', 'product' => new WC_Product( 43, 'I1' ) ) );
		$order->add( 'fee', 2, array( 'name' => 'Loyalty', 'total' => '-10' ) );
		Assert::throws( InvalidArgumentException::class, fn () => $map( $order ), '/negative/' );
	},
);
