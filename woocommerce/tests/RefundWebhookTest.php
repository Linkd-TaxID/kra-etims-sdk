<?php

declare(strict_types=1);

use TaxID\Etims\Tests\Assert;

$signed_order = static function (): WC_Order {
	$order = new WC_Order( 301, '5916.00' );
	$order->add( 'line_item', 11, array( 'name' => 'Consulting', 'qty' => 2, 'total' => '5000.00', 'total_tax' => '800.00', 'product' => new WC_Product( 70, 'SRV-001' ) ) );
	$order->add( 'shipping', 12, array( 'name' => 'Courier', 'total' => '100.00', 'total_tax' => '16.00' ) );
	WPStub::$http = static fn () => wp_stub_reply( 200, array( 'purchaseId' => 555, 'clientReference' => 'WC-301' ) + SIGNED_RECEIPT );
	TaxID_WC_Fiscaliser::queue( $order, TaxID_WC_Settings::get() );
	WPStub::run_scheduled();
	WPStub::$requests = array();
	return $order;
};
$credit_note_signed = array( 'creditNoteId' => 900, 'originalPurchaseId' => 555, 'status' => 'SIGNED', 'cuInvoiceNumber' => 'KRACU0100000001/2 NC', 'sdcId' => 'KRACU0100000001', 'receiptSignature' => 'X1' );

$signed_request = static function ( array $event, ?string $secret = null ): WP_REST_Request {
	$secret = $secret ?? base64_encode( str_repeat( "\x07", 32 ) );
	$body   = json_encode( $event );
	$ts     = (string) time();
	$id     = $event['eventId'];
	$mac    = hash_hmac( 'sha256', "{$ts}.{$id}.{$body}", base64_decode( $secret ) );
	// As WordPress stores them: lower-case, underscores, list values.
	return new WP_REST_Request( $body, array( 'x_taxid_signature' => array( "v1={$mac}" ), 'x_taxid_timestamp' => array( $ts ), 'x_taxid_event_id' => array( $id ), 'content_type' => array( 'application/json' ) ) );
};

return array(
	'a full refund reverses the whole receipt' => function () use ( $signed_order, $credit_note_signed ): void {
		$order            = $signed_order();
		$refund           = new WC_Order_Refund( 401, 301, '5916.00', 'Customer returned it' );
		$order->refunded  = '5916.00';
		WPStub::$http     = static fn () => wp_stub_reply( 201, $credit_note_signed );
		do_action( 'woocommerce_order_refunded', 301, 401 );
		WPStub::run_scheduled();
		$post = WPStub::$requests[0];
		Assert::same( 'https://sandbox.example.test/v2/etims/sale/555/credit-note', $post['url'] );
		Assert::same( array( 'clientReference' => 'WC-301-CN401', 'reason' => 'Customer returned it' ), json_decode( $post['body'], true ) );
		Assert::same( TaxID_WC_Fiscaliser::idempotency_key( 'WC-301-CN401' ), $post['headers']['Idempotency-Key'] );
		Assert::same( 'SIGNED', $refund->get_meta( '_taxid_cn_status' ) );
		Assert::true( str_contains( implode( "\n", $order->notes ), 'KRA credit note for refund #401 signed' ) );
	},
	'an item refund returns the matching receipt lines' => function () use ( $signed_order, $credit_note_signed ): void {
		$order           = $signed_order();
		$refund          = new WC_Order_Refund( 402, 301, '2900.00' );
		$order->refunded = '2900.00';
		$refund->items[] = new WC_Order_Item_Stub( array( 'type' => 'line_item', 'name' => 'Consulting', 'qty' => -1, 'total' => '-2500', 'meta' => array( '_refunded_item_id' => 11 ) ) );
		WPStub::$http    = static fn () => wp_stub_reply( 201, $credit_note_signed );
		do_action( 'woocommerce_order_refunded', 301, 402 );
		WPStub::run_scheduled();
		Assert::same( array( array( 'originalItemSeq' => 1, 'qty' => '1' ) ), json_decode( WPStub::$requests[0]['body'], true )['returnLines'] );
	},
	'an amount-only partial refund is flagged, not guessed' => function () use ( $signed_order ): void {
		$order           = $signed_order();
		$refund          = new WC_Order_Refund( 403, 301, '100.00' );
		$order->refunded = '100.00';
		do_action( 'woocommerce_order_refunded', 301, 403 );
		WPStub::run_scheduled();
		Assert::same( array(), WPStub::$requests );
		Assert::same( 'ERROR', $refund->get_meta( '_taxid_cn_status' ) );
		Assert::same( '1', $order->get_meta( '_taxid_attention' ) );
	},
	'an ambiguous credit note is replayed with the same bytes and key' => function () use ( $signed_order, $credit_note_signed ): void {
		$order           = $signed_order();
		new WC_Order_Refund( 404, 301, '5916.00' );
		$order->refunded = '5916.00';
		$calls           = 0;
		WPStub::$http = static function () use ( &$calls, $credit_note_signed ) {
			return ++$calls === 1 ? wp_stub_reply( 504, '' ) : wp_stub_reply( 201, $credit_note_signed );
		};
		do_action( 'woocommerce_order_refunded', 301, 404 );
		WPStub::run_scheduled();
		Assert::same( 2, count( WPStub::$requests ) );
		Assert::same( WPStub::$requests[0]['body'], WPStub::$requests[1]['body'] );
		Assert::same( WPStub::$requests[0]['headers']['Idempotency-Key'], WPStub::$requests[1]['headers']['Idempotency-Key'] );
	},
	'a signed webhook updates the order once' => function () use ( $signed_request ): void {
		$order = new WC_Order( 501, '116.00' );
		$order->meta['_taxid_purchase_id'] = 777;
		$order->meta['_taxid_status']      = 'PENDING_SYNC';
		$event    = array( 'eventId' => 'b52b1ab6-83c7-4c61-bcfd-0aa00fc6bbde', 'eventType' => 'receipt.signed', 'purchaseId' => 777, 'status' => 'SIGNED', 'cuInvoiceNumber' => 'KRACU0100000001/9 NS', 'sdcId' => 'KRACU0100000001', 'receiptSignature' => 'SIG9', 'kraQrPayload' => 'q', 'vscuTimestamp' => '20261207150000' );
		$response = TaxID_WC_Webhook::receive( $signed_request( $event ) );
		Assert::same( array( 200, 'applied' ), array( $response->status, $response->data['status'] ) );
		Assert::same( 'SIGNED', $order->get_meta( '_taxid_status' ) );
		Assert::same( 'KRACU0100000001/9 NS', $order->get_meta( '_taxid_cu_invoice_number' ) );
		$again = TaxID_WC_Webhook::receive( $signed_request( $event ) );
		Assert::same( 'duplicate', $again->data['status'] );
	},
	'webhooks with a bad signature or for other stores are not applied' => function () use ( $signed_request ): void {
		$order = new WC_Order( 502, '116.00' );
		$order->meta['_taxid_purchase_id'] = 778;
		$order->meta['_taxid_status']      = 'PENDING_SYNC';
		$event = array( 'eventId' => '4453f548-d927-8143-9233-a985226865f4', 'eventType' => 'receipt.signed', 'purchaseId' => 778, 'status' => 'SIGNED' );
		Assert::same( 401, TaxID_WC_Webhook::receive( $signed_request( $event, base64_encode( str_repeat( "\x08", 32 ) ) ) )->status );
		Assert::same( 'PENDING_SYNC', $order->get_meta( '_taxid_status' ) );
		$other = array( 'eventId' => '11111111-2222-4333-8444-555555555555', 'purchaseId' => 99999 ) + $event;
		Assert::same( 'ignored', TaxID_WC_Webhook::receive( $signed_request( $other ) )->data['status'] );
	},
	'a webhook that finds the order busy asks TaxID to retry' => function () use ( $signed_request ): void {
		$order = new WC_Order( 503, '116.00' );
		$order->meta['_taxid_purchase_id'] = 779;
		add_option( 'taxid_etims_lock_503', (string) time() );
		$event    = array( 'eventId' => '66666666-2222-4333-8444-555555555555', 'eventType' => 'receipt.signed', 'purchaseId' => 779, 'status' => 'SIGNED' );
		$response = TaxID_WC_Webhook::receive( $signed_request( $event ) );
		Assert::same( 503, $response->status );
		delete_option( 'taxid_etims_lock_503' );
		Assert::same( 'applied', TaxID_WC_Webhook::receive( $signed_request( $event ) )->data['status'], 'the retry is not treated as a duplicate' );
	},
);
