<?php

declare(strict_types=1);

use TaxID\Etims\Tests\Assert;

const SIGNED_RECEIPT = array(
	'purchaseId'       => 10432,
	'clientReference'  => 'WC-201',
	'requestId'        => 'req-1',
	'status'           => 'SIGNED',
	'cuInvoiceNumber'  => 'KRACU0100000001/1 NS',
	'sdcId'            => 'KRACU0100000001',
	'receiptSignature' => 'V249J39CFJ48HE2W',
	'kraQrPayload'     => '07122026#145500#KRACU0100000001#1#internal#V249J39CFJ48HE2W',
	'vscuTimestamp'    => '20261207145501',
);

$paid_order = static function ( int $id = 201 ): WC_Order {
	$order = new WC_Order( $id, '5800.00' );
	$order->add( 'line_item', 11, array( 'name' => 'Consulting', 'qty' => 2, 'total' => '5000.00', 'total_tax' => '800.00', 'product' => new WC_Product( 70, 'SRV-001' ) ) );
	return $order;
};
$sale_posts = static fn (): array => array_values( array_filter( WPStub::$requests, static fn ( $r ) => 'POST' === $r['method'] && str_ends_with( $r['url'], '/v2/etims/sale' ) ) );

return array(
	'paid order is queued, sent once and signed' => function () use ( $paid_order, $sale_posts ): void {
		$order        = $paid_order();
		WPStub::$http = static fn () => wp_stub_reply( 200, SIGNED_RECEIPT );
		do_action( 'woocommerce_order_status_processing', 201, $order );
		do_action( 'woocommerce_order_status_completed', 201, $order ); // later status: no second queue
		WPStub::run_scheduled();
		Assert::same( 'SIGNED', $order->get_meta( '_taxid_status' ) );
		Assert::same( 'KRACU0100000001/1 NS', $order->get_meta( '_taxid_cu_invoice_number' ) );
		Assert::same( 10432, $order->get_meta( '_taxid_purchase_id' ) );
		Assert::same( 1, count( $sale_posts() ) );
		$post = $sale_posts()[0];
		Assert::same( $order->get_meta( '_taxid_payload' ), $post['body'], 'the stored bytes are the bytes sent' );
		Assert::same( TaxID_WC_Fiscaliser::idempotency_key( 'WC-201' ), $post['headers']['Idempotency-Key'] );
		Assert::true( str_contains( implode( "\n", $order->notes ), 'KRA eTIMS receipt signed: KRACU0100000001/1 NS' ) );
	},
	'a timeout leads to a lookup, never a second submission' => function () use ( $paid_order, $sale_posts ): void {
		$order        = $paid_order();
		WPStub::$http = static function ( array $r ) {
			if ( str_contains( $r['url'], '/sales/search' ) ) {
				Assert::same( 'https://sandbox.example.test/v2/etims/sales/search?clientReference=WC-201', $r['url'] );
				return wp_stub_reply( 200, SIGNED_RECEIPT );
			}
			return new WP_Error( 'http_request_failed', 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received' );
		};
		TaxID_WC_Fiscaliser::queue( $order, TaxID_WC_Settings::get() );
		WPStub::run_scheduled( 1 );
		Assert::same( 'LOOKUP', $order->get_meta( '_taxid_status' ) );
		WPStub::run_scheduled();
		Assert::same( 'SIGNED', $order->get_meta( '_taxid_status' ) );
		Assert::same( 1, count( $sale_posts() ), 'exactly one POST /sale' );
	},
	'when TaxID has no record, the same bytes are resent under the same key' => function () use ( $paid_order, $sale_posts ): void {
		$order        = $paid_order();
		$calls        = 0;
		WPStub::$http = static function ( array $r ) use ( &$calls ) {
			if ( str_contains( $r['url'], '/sales/search' ) ) {
				return wp_stub_reply( 404, array( 'status' => 'ERROR', 'code' => 'NOT_FOUND', 'message' => 'No sale' ) );
			}
			return ++$calls === 1 ? wp_stub_reply( 502, array( 'status' => 'ERROR', 'code' => 'KRA_UPSTREAM_ERROR', 'message' => 'x' ) ) : wp_stub_reply( 200, SIGNED_RECEIPT );
		};
		TaxID_WC_Fiscaliser::queue( $order, TaxID_WC_Settings::get() );
		WPStub::run_scheduled();
		$posts = $sale_posts();
		Assert::same( 'SIGNED', $order->get_meta( '_taxid_status' ) );
		Assert::same( 2, count( $posts ) );
		Assert::same( $posts[0]['body'], $posts[1]['body'] );
		Assert::same( $posts[0]['headers']['Idempotency-Key'], $posts[1]['headers']['Idempotency-Key'] );
	},
	'a request that never left is retried later with the same bytes' => function () use ( $paid_order, $sale_posts ): void {
		$order        = $paid_order();
		$calls        = 0;
		WPStub::$http = static function () use ( &$calls ) {
			return ++$calls === 1
			? new WP_Error( 'http_request_failed', 'cURL error 7: Failed to connect to sandbox.example.test port 443' )
			: wp_stub_reply( 200, SIGNED_RECEIPT );
		};
		TaxID_WC_Fiscaliser::queue( $order, TaxID_WC_Settings::get() );
		WPStub::run_scheduled( 1 );
		Assert::same( 'QUEUED', $order->get_meta( '_taxid_status' ) );
		Assert::same( 'taxid_etims_submit', WPStub::$scheduled[0]['hook'] );
		Assert::true( WPStub::$scheduled[0]['delay'] >= 60, 'backs off' );
		WPStub::run_scheduled();
		Assert::same( 'SIGNED', $order->get_meta( '_taxid_status' ) );
		Assert::same( $sale_posts()[0]['body'], $sale_posts()[1]['body'] );
	},
	'a definitive refusal stops; a new attempt uses a new reference and key' => function () use ( $paid_order, $sale_posts ): void {
		$order        = $paid_order();
		$calls        = 0;
		WPStub::$http = static function () use ( &$calls ) {
			return ++$calls === 1
			? wp_stub_reply( 400, array( 'status' => 'ERROR', 'code' => 'VALIDATION_FAILED', 'message' => 'Request validation failed.' ) )
			: wp_stub_reply( 200, array( 'clientReference' => 'WC-201-R2' ) + SIGNED_RECEIPT );
		};
		TaxID_WC_Fiscaliser::queue( $order, TaxID_WC_Settings::get() );
		WPStub::run_scheduled();
		Assert::same( 'ERROR', $order->get_meta( '_taxid_status' ) );
		Assert::same( '1', $order->get_meta( '_taxid_attention' ) );
		Assert::same( array(), WPStub::$scheduled, 'nothing retries on its own' );
		Assert::true( TaxID_WC_Fiscaliser::start_new_attempt( $order ) );
		WPStub::run_scheduled();
		$second = $sale_posts()[1];
		Assert::same( 'SIGNED', $order->get_meta( '_taxid_status' ) );
		Assert::same( 'WC-201-R2', json_decode( $second['body'], true )['clientReference'] );
		Assert::same( TaxID_WC_Fiscaliser::idempotency_key( 'WC-201-R2' ), $second['headers']['Idempotency-Key'] );
		Assert::same( false, TaxID_WC_Fiscaliser::start_new_attempt( $order ), 'never after a signed receipt' );
	},
	'a pending receipt is polled until signed' => function () use ( $paid_order ): void {
		$order        = $paid_order();
		WPStub::$http = static fn ( array $r ) => str_contains( $r['url'], '/status' )
			? wp_stub_reply( 200, SIGNED_RECEIPT )
			: wp_stub_reply( 202, array( 'status' => 'PENDING_SYNC', 'cuInvoiceNumber' => null, 'sdcId' => null, 'receiptSignature' => null, 'kraQrPayload' => null, 'vscuTimestamp' => null ) + SIGNED_RECEIPT );
		TaxID_WC_Fiscaliser::queue( $order, TaxID_WC_Settings::get() );
		WPStub::run_scheduled( 1 );
		Assert::same( 'PENDING_SYNC', $order->get_meta( '_taxid_status' ) );
		Assert::same( 'taxid_etims_check', WPStub::$scheduled[0]['hook'] );
		WPStub::run_scheduled();
		Assert::same( 'SIGNED', $order->get_meta( '_taxid_status' ) );
		Assert::same( 'https://sandbox.example.test/v2/etims/sales/10432/status', end( WPStub::$requests )['url'] );
	},
	'a misconfigured store records why nothing was sent' => function () use ( $paid_order ): void {
		wp_stub_settings( array( 'supplier_pin' => '' ) );
		$order = $paid_order();
		TaxID_WC_Fiscaliser::queue( $order, TaxID_WC_Settings::get() );
		Assert::same( 'ERROR', $order->get_meta( '_taxid_status' ) );
		Assert::true( str_contains( (string) $order->get_meta( '_taxid_last_error' ), 'KRA PIN' ) );
		Assert::same( array(), WPStub::$requests );
	},
	'classification follows the SDK flags' => function (): void {
		$c = fn ( Throwable $e ) => TaxID_WC_Fiscaliser::classify( $e );
		Assert::same( 'lookup', $c( new TaxID\Etims\Exception\AmbiguousStateException() ) );
		Assert::same( 'lookup', $c( new TaxID\Etims\Exception\ConflictException( 'reused' ) ) );
		Assert::same( 'retry', $c( new TaxID\Etims\Exception\RateLimitException( 'slow' ) ) );
		Assert::same( 'retry', $c( new TaxID\Etims\Exception\WorkerDeferredException( 'later', array( 'retryable' => true ) ) ) );
		Assert::same( 'failed', $c( new TaxID\Etims\Exception\SalesNotAcceptedException( 'wrong origin' ) ) );
		Assert::same( 'failed', $c( new TaxID\Etims\Exception\AuthenticationException( 'bad key' ) ) );
		Assert::same( 'failed', $c( new InvalidArgumentException( 'bad input' ) ) );
	},
	'only connection-phase cURL errors prove nothing was sent' => function (): void {
		Assert::same( true, TaxID_WC_WP_Transport::proves_not_sent( 'cURL error 6: Could not resolve host: x' ) );
		Assert::same( true, TaxID_WC_WP_Transport::proves_not_sent( 'cURL error 28: Connection timed out after 10001 milliseconds' ) );
		Assert::same( false, TaxID_WC_WP_Transport::proves_not_sent( 'cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received' ) );
		Assert::same( false, TaxID_WC_WP_Transport::proves_not_sent( 'cURL error 56: Recv failure' ) );
		Assert::same( false, TaxID_WC_WP_Transport::proves_not_sent( 'A valid URL was not provided.' ) );
	},
);
