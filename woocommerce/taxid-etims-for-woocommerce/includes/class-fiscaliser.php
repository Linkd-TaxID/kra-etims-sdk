<?php
/**
 * Sends paid orders and refunds to KRA eTIMS through TaxID, in the background.
 *
 * Safety rules, which match the TaxID SDKs:
 *  - The exact request body and idempotency key are stored on the order before
 *    the first send. Every retry replays those bytes with that key, so TaxID can
 *    never create two receipts for one order.
 *  - An ambiguous outcome (timeout, 5xx, unreadable reply) is followed by a
 *    lookup of the original, never by a fresh submission.
 *  - Only a definitive failure lets an administrator start a new attempt, which
 *    uses a new reference and key on purpose.
 *
 * @package TaxID_Etims_For_WooCommerce
 */

declare(strict_types=1);

use TaxID\Etims\Exception\ConflictException;
use TaxID\Etims\Exception\CreditNoteConflictException;
use TaxID\Etims\Exception\CreditNoteExceedsOriginalException;
use TaxID\Etims\Exception\NotFoundException;
use TaxID\Etims\Exception\RateLimitException;
use TaxID\Etims\Exception\SalesNotAcceptedException;
use TaxID\Etims\Exception\ServiceUnavailableException;
use TaxID\Etims\Exception\TaxIDException;
use TaxID\Etims\Payload;

defined( 'ABSPATH' ) || exit;

final class TaxID_WC_Fiscaliser {

	public const GROUP = 'taxid-etims';

	// Order meta.
	public const STATUS        = '_taxid_status';
	public const ATTEMPT       = '_taxid_attempt';
	public const REFERENCE     = '_taxid_client_reference';
	public const KEY           = '_taxid_idempotency_key';
	public const PAYLOAD       = '_taxid_payload';
	public const LINE_MAP      = '_taxid_line_map';
	public const PURCHASE_ID   = '_taxid_purchase_id';
	public const REQUEST_ID    = '_taxid_request_id';
	public const LAST_ERROR    = '_taxid_last_error';
	public const ATTENTION     = '_taxid_attention';
	public const TRIES         = '_taxid_tries';
	public const RECEIPT_KEYS  = array(
		'cuInvoiceNumber'  => '_taxid_cu_invoice_number',
		'sdcId'            => '_taxid_sdc_id',
		'receiptSignature' => '_taxid_receipt_signature',
		'kraQrPayload'     => '_taxid_qr_payload',
		'vscuTimestamp'    => '_taxid_vscu_timestamp',
	);
	// Refund meta.
	public const CN_STATUS  = '_taxid_cn_status';
	public const CN_ID      = '_taxid_credit_note_id';
	public const CN_REQUEST = '_taxid_cn_request';

	// Local statuses besides TaxID's own (SIGNED, PENDING_SYNC, OUTCOME_UNKNOWN,
	// RECONCILIATION_REQUIRED, NOT_SENT, FAILED).
	public const QUEUED = 'QUEUED';
	public const LOOKUP = 'LOOKUP';
	public const ERROR  = 'ERROR';

	public const PENDING_STATUSES = array( 'PENDING_SYNC', 'OUTCOME_UNKNOWN', 'RECONCILIATION_REQUIRED' );
	public const FINAL_FAILURES   = array( 'NOT_SENT', 'FAILED', self::ERROR );

	private const MAX_TRIES = 12;

	public static function register(): void {
		add_action( 'woocommerce_order_status_processing', array( self::class, 'on_paid_status' ), 20, 2 );
		add_action( 'woocommerce_order_status_completed', array( self::class, 'on_paid_status' ), 20, 2 );
		add_action( 'woocommerce_order_refunded', array( self::class, 'on_refund' ), 20, 2 );
		add_action( 'taxid_etims_submit', array( self::class, 'submit' ) );
		add_action( 'taxid_etims_lookup', array( self::class, 'lookup' ) );
		add_action( 'taxid_etims_check', array( self::class, 'check' ) );
		add_action( 'taxid_etims_credit_note', array( self::class, 'credit_note' ) );
		add_action( 'taxid_etims_credit_note_check', array( self::class, 'credit_note_check' ) );
	}

	// ---- triggers --------------------------------------------------------------

	/** @param int $order_id */
	public static function on_paid_status( $order_id, $order = null ): void {
		$order    = $order instanceof WC_Order ? $order : wc_get_order( $order_id );
		$settings = TaxID_WC_Settings::get();
		if ( ! $order || 'yes' !== $settings['enabled'] ) {
			return;
		}
		if ( 'completed' === $settings['trigger_status'] && 'completed' !== $order->get_status() ) {
			return;
		}
		self::queue( $order, $settings );
	}

	/** Queue an order once. Later status changes never queue it again. */
	public static function queue( WC_Order $order, array $settings ): void {
		if ( '' !== (string) $order->get_meta( self::STATUS ) ) {
			return;
		}
		$problems = TaxID_WC_Settings::problems( $settings );
		if ( array() !== $problems ) {
			self::fail( $order, __( 'Not sent to KRA eTIMS: ', 'taxid-etims-for-woocommerce' ) . implode( ' ', $problems ) );
			return;
		}
		if ( TaxID_WC_Order_Mapper::dec( $order->get_total() )->isZero() ) {
			$order->add_order_note( __( 'Not sent to KRA eTIMS: the order total is zero.', 'taxid-etims-for-woocommerce' ) );
			$order->update_meta_data( self::STATUS, 'SKIPPED' );
			$order->save();
			return;
		}
		$order->update_meta_data( self::STATUS, self::QUEUED );
		$order->update_meta_data( self::ATTEMPT, max( 1, (int) $order->get_meta( self::ATTEMPT ) ) );
		$order->save();
		self::schedule( 'taxid_etims_submit', array( $order->get_id() ), 0 );
	}

	/** @param int $order_id */
	public static function on_refund( $order_id, $refund_id ): void {
		self::schedule( 'taxid_etims_credit_note', array( (int) $refund_id ), 0 );
	}

	// ---- sale submission -------------------------------------------------------

	/** @param int $order_id */
	public static function submit( $order_id ): void {
		self::locked(
			'taxid_etims_submit',
			(int) $order_id,
			static function ( WC_Order $order ): void {
				if ( self::QUEUED !== $order->get_meta( self::STATUS ) ) {
					return; // Already resolved, waiting for a lookup, or failed.
				}
				$settings = TaxID_WC_Settings::get();
				if ( '' === (string) $order->get_meta( self::PAYLOAD ) && ! self::prepare( $order, $settings ) ) {
					return;
				}
				$payload = json_decode( (string) $order->get_meta( self::PAYLOAD ), true );
				try {
					$result = TaxID_WC_Settings::client( $settings )->submitSalePayload( $payload, (string) $order->get_meta( self::KEY ) );
					self::apply_sale_result( $order, $result );
				} catch ( Throwable $e ) {
					self::handle_submit_error( $order, $e );
				}
			}
		);
	}

	/**
	 * Map the order and store the exact payload and identity before any send.
	 */
	private static function prepare( WC_Order $order, array $settings ): bool {
		$attempt   = max( 1, (int) $order->get_meta( self::ATTEMPT ) );
		$reference = self::reference( $order, $settings, $attempt );
		try {
			$mapped  = ( new TaxID_WC_Order_Mapper( $settings ) )->map( $order, $reference );
			$payload = Payload::sale( $mapped['invoice'] );
		} catch ( InvalidArgumentException $e ) {
			self::fail( $order, __( 'Not sent to KRA eTIMS: ', 'taxid-etims-for-woocommerce' ) . $e->getMessage() );
			return false;
		}
		$order->update_meta_data( self::REFERENCE, $reference );
		$order->update_meta_data( self::KEY, self::idempotency_key( $reference ) );
		$order->update_meta_data( self::PAYLOAD, Payload::encode( $payload ) );
		$order->update_meta_data( self::LINE_MAP, wp_json_encode( $mapped['line_map'] ) );
		$order->update_meta_data( self::TRIES, 0 );
		foreach ( $mapped['warnings'] as $warning ) {
			$order->add_order_note( 'KRA eTIMS: ' . $warning );
		}
		$order->save();
		return true;
	}

	/**
	 * PREFIX-ORDERID, then PREFIX-ORDERID-R2 and so on for deliberate new attempts.
	 */
	public static function reference( WC_Order $order, array $settings, int $attempt ): string {
		$base = (string) $settings['invoice_prefix'] . '-' . $order->get_id();
		return $attempt > 1 ? $base . '-R' . $attempt : $base;
	}

	/** Unique per site, so two stores on one branch never share a key. */
	public static function idempotency_key( string $reference ): string {
		return 'wc:' . substr( hash( 'sha256', (string) home_url() ), 0, 12 ) . ':' . $reference;
	}

	private static function handle_submit_error( WC_Order $order, Throwable $e ): void {
		switch ( self::classify( $e ) ) {
			case 'lookup':
				self::set_status( $order, self::LOOKUP, __( 'The KRA eTIMS outcome is not known yet; TaxID will be checked before anything is resent.', 'taxid-etims-for-woocommerce' ), $e );
				$order->update_meta_data( self::TRIES, 0 );
				$order->save();
				self::schedule( 'taxid_etims_lookup', array( $order->get_id() ), self::delay( 1 ) );
				return;
			case 'retry':
				$tries = (int) $order->get_meta( self::TRIES ) + 1;
				$order->update_meta_data( self::TRIES, $tries );
				$order->update_meta_data( self::LAST_ERROR, $e->getMessage() );
				$order->save();
				if ( $tries >= self::MAX_TRIES ) {
					self::needs_attention( $order, __( 'TaxID stayed unavailable; nothing was sent. Use "Send to KRA eTIMS now" to try again.', 'taxid-etims-for-woocommerce' ) );
					return;
				}
				self::schedule( 'taxid_etims_submit', array( $order->get_id() ), self::delay( $tries, $e ) );
				return;
			default:
				self::fail( $order, __( 'KRA eTIMS refused the sale: ', 'taxid-etims-for-woocommerce' ) . $e->getMessage() );
		}
	}

	/**
	 * How to continue after an exception, from the SDK's flags.
	 *
	 * @return 'lookup'|'retry'|'failed'
	 */
	public static function classify( Throwable $e ): string {
		if ( ! $e instanceof TaxIDException ) {
			return 'failed';
		}
		if ( $e->ambiguous || $e->requiresReconciliation || $e instanceof ConflictException ) {
			return 'lookup';
		}
		if ( $e->retryable || $e instanceof RateLimitException
			|| ( $e instanceof ServiceUnavailableException && ! $e instanceof SalesNotAcceptedException ) ) {
			return 'retry';
		}
		return 'failed';
	}

	// ---- lookup and status checks ------------------------------------------------

	/** Find the original after an ambiguous outcome. Resend only when TaxID says it does not exist. */
	public static function lookup( $order_id ): void {
		self::locked(
			'taxid_etims_lookup',
			(int) $order_id,
			static function ( WC_Order $order ): void {
				if ( self::LOOKUP !== $order->get_meta( self::STATUS ) ) {
					return;
				}
				$client = TaxID_WC_Settings::client( TaxID_WC_Settings::get() );
				try {
					self::apply_sale_result( $order, $client->findSale( array( 'clientReference' => (string) $order->get_meta( self::REFERENCE ) ) ) );
				} catch ( NotFoundException $e ) {
					if ( $e->taxidNotFound ) {
						// TaxID has no such sale: replaying the same bytes and key is safe.
						$order->update_meta_data( self::STATUS, self::QUEUED );
						$order->update_meta_data( self::TRIES, 0 );
						$order->add_order_note( __( 'TaxID has no record of the sale; resending the same request.', 'taxid-etims-for-woocommerce' ) );
						$order->save();
						self::schedule( 'taxid_etims_submit', array( $order->get_id() ), 0 );
						return;
					}
					self::retry_later( $order, 'taxid_etims_lookup', $e );
				} catch ( Throwable $e ) {
					self::retry_later( $order, 'taxid_etims_lookup', $e );
				}
			}
		);
	}

	/** Poll a pending receipt. Webhooks usually get there first. */
	public static function check( $order_id ): void {
		self::locked(
			'taxid_etims_check',
			(int) $order_id,
			static function ( WC_Order $order ): void {
				$purchase_id = (int) $order->get_meta( self::PURCHASE_ID );
				if ( $purchase_id < 1 || ! in_array( $order->get_meta( self::STATUS ), self::PENDING_STATUSES, true ) ) {
					return;
				}
				try {
					self::apply_sale_result( $order, TaxID_WC_Settings::client( TaxID_WC_Settings::get() )->getSaleStatus( $purchase_id ) );
				} catch ( Throwable $e ) {
					self::retry_later( $order, 'taxid_etims_check', $e );
				}
			}
		);
	}

	private static function retry_later( WC_Order $order, string $hook, Throwable $e ): void {
		$tries = (int) $order->get_meta( self::TRIES ) + 1;
		$order->update_meta_data( self::TRIES, $tries );
		$order->update_meta_data( self::LAST_ERROR, $e->getMessage() );
		$order->save();
		if ( $tries >= self::MAX_TRIES * 3 ) {
			self::needs_attention( $order, __( 'The KRA eTIMS outcome could not be confirmed automatically. Use "Check KRA eTIMS status" or contact TaxID support with the request ID.', 'taxid-etims-for-woocommerce' ) );
			return;
		}
		self::schedule( $hook, array( $order->get_id() ), self::delay( $tries, $e ) );
	}

	/**
	 * Record a sale result (from a submission, lookup, status check or webhook).
	 *
	 * @param array<string, mixed> $result
	 */
	public static function apply_sale_result( WC_Order $order, array $result ): void {
		$status = (string) ( $result['status'] ?? '' );
		if ( isset( $result['purchaseId'] ) && (int) $result['purchaseId'] > 0 ) {
			$order->update_meta_data( self::PURCHASE_ID, (int) $result['purchaseId'] );
		}
		if ( isset( $result['requestId'] ) && is_string( $result['requestId'] ) ) {
			$order->update_meta_data( self::REQUEST_ID, $result['requestId'] );
		}
		foreach ( self::RECEIPT_KEYS as $field => $meta ) {
			if ( isset( $result[ $field ] ) && is_string( $result[ $field ] ) ) {
				$order->update_meta_data( $meta, $result[ $field ] );
			}
		}
		$previous = (string) $order->get_meta( self::STATUS );
		$order->update_meta_data( self::STATUS, $status );
		$order->update_meta_data( self::TRIES, 'SIGNED' === $status ? 0 : (int) $order->get_meta( self::TRIES ) );
		if ( 'SIGNED' === $status ) {
			$order->delete_meta_data( self::ATTENTION );
			$order->delete_meta_data( self::LAST_ERROR );
		}
		$order->save();

		if ( $previous !== $status ) {
			$order->add_order_note( self::status_note( $status, $result ) );
		}
		if ( in_array( $status, self::PENDING_STATUSES, true ) ) {
			self::schedule( 'taxid_etims_check', array( $order->get_id() ), self::delay( max( 1, (int) $order->get_meta( self::TRIES ) ) ) );
		}
	}

	/** @param array<string, mixed> $result */
	private static function status_note( string $status, array $result ): string {
		switch ( $status ) {
			case 'SIGNED':
				/* translators: %s: KRA control unit invoice number */
				return sprintf( __( 'KRA eTIMS receipt signed: %s.', 'taxid-etims-for-woocommerce' ), (string) ( $result['cuInvoiceNumber'] ?? '' ) );
			case 'PENDING_SYNC':
				return __( 'Accepted by TaxID; waiting for the KRA control unit to sign the receipt.', 'taxid-etims-for-woocommerce' );
			case 'OUTCOME_UNKNOWN':
			case 'RECONCILIATION_REQUIRED':
				return __( 'TaxID is reconciling this receipt with KRA. It may still be signed; nothing will be resent.', 'taxid-etims-for-woocommerce' );
			case 'NOT_SENT':
			case 'FAILED':
				$reason = is_string( $result['failureReason'] ?? null ) ? ' ' . $result['failureReason'] : '';
				/* translators: %s: status */
				return sprintf( __( 'KRA eTIMS receipt %s.', 'taxid-etims-for-woocommerce' ), strtolower( str_replace( '_', ' ', $status ) ) ) . $reason
					. ' ' . __( 'Use "Start a new KRA eTIMS attempt" after fixing the cause.', 'taxid-etims-for-woocommerce' );
		}
		/* translators: %s: status */
		return sprintf( __( 'KRA eTIMS status: %s.', 'taxid-etims-for-woocommerce' ), $status );
	}

	/**
	 * Deliberate new attempt after a definitive failure: new reference, new key, new payload.
	 */
	public static function start_new_attempt( WC_Order $order ): bool {
		if ( ! in_array( (string) $order->get_meta( self::STATUS ), self::FINAL_FAILURES, true ) ) {
			return false;
		}
		$had_payload = '' !== (string) $order->get_meta( self::PAYLOAD );
		$attempt     = max( 1, (int) $order->get_meta( self::ATTEMPT ) ) + ( $had_payload ? 1 : 0 );
		foreach ( array( self::PAYLOAD, self::KEY, self::REFERENCE, self::LINE_MAP, self::PURCHASE_ID, self::LAST_ERROR, self::ATTENTION, self::TRIES ) as $key ) {
			$order->delete_meta_data( $key );
		}
		$order->update_meta_data( self::ATTEMPT, $attempt );
		$order->update_meta_data( self::STATUS, self::QUEUED );
		/* translators: %d: attempt number */
		$order->add_order_note( sprintf( __( 'Starting KRA eTIMS attempt %d.', 'taxid-etims-for-woocommerce' ), $attempt ) );
		$order->save();
		self::schedule( 'taxid_etims_submit', array( $order->get_id() ), 0 );
		return true;
	}

	// ---- credit notes ------------------------------------------------------------

	public static function credit_note( $refund_id ): void {
		self::locked(
			'taxid_etims_credit_note',
			(int) $refund_id,
			static function ( WC_Order_Refund $refund ): void {
				$order = wc_get_order( $refund->get_parent_id() );
				if ( ! $order || in_array( $refund->get_meta( self::CN_STATUS ), array( 'SIGNED', self::ERROR, 'NOT_SENT', 'FAILED' ), true ) ) {
					return;
				}
				$sale_status = (string) $order->get_meta( self::STATUS );
				if ( 'SIGNED' !== $sale_status ) {
					if ( in_array( $sale_status, array_merge( self::PENDING_STATUSES, array( self::QUEUED, self::LOOKUP ) ), true ) ) {
						self::retry_credit_note_later( $refund, $order, null, 600 );
					} elseif ( '' !== $sale_status ) {
						$order->add_order_note( __( 'No KRA credit note for this refund: the sale has no signed KRA receipt.', 'taxid-etims-for-woocommerce' ) );
					}
					return;
				}
				if ( '' === (string) $refund->get_meta( self::CN_REQUEST ) && ! self::prepare_credit_note( $refund, $order ) ) {
					return;
				}
				$request = json_decode( (string) $refund->get_meta( self::CN_REQUEST ), true );
				$settings = TaxID_WC_Settings::get();
				try {
					$result = TaxID_WC_Settings::client( $settings )->issueCreditNote( (int) $order->get_meta( self::PURCHASE_ID ), $request );
					self::apply_credit_note_result( $refund, $order, $result );
				} catch ( CreditNoteConflictException $e ) {
					if ( null !== $e->existingCreditNoteId ) {
						self::apply_credit_note_result( $refund, $order, array( 'creditNoteId' => $e->existingCreditNoteId, 'status' => 'PENDING_SYNC', 'cuInvoiceNumber' => $e->existingCuInvoiceNo ) );
						return;
					}
					self::retry_credit_note_later( $refund, $order, $e );
				} catch ( CreditNoteExceedsOriginalException $e ) {
					self::fail_credit_note( $refund, $order, $e->getMessage() );
				} catch ( Throwable $e ) {
					if ( 'failed' === self::classify( $e ) ) {
						self::fail_credit_note( $refund, $order, $e->getMessage() );
						return;
					}
					// Ambiguous or transient: replaying the same body under the same key is idempotent.
					self::retry_credit_note_later( $refund, $order, $e );
				}
			},
			true
		);
	}

	private static function prepare_credit_note( WC_Order_Refund $refund, WC_Order $order ): bool {
		$reference = (string) $order->get_meta( self::REFERENCE ) . '-CN' . $refund->get_id();
		$request   = array(
			'clientReference' => $reference,
			'idempotencyKey'  => self::idempotency_key( $reference ),
			'reason'          => mb_substr( '' !== trim( (string) $refund->get_reason() ) ? (string) $refund->get_reason() : 'Refund', 0, 200, 'UTF-8' ),
		);
		$lines = self::return_lines( $refund, $order );
		if ( is_string( $lines ) ) {
			self::fail_credit_note( $refund, $order, $lines );
			return false;
		}
		if ( null !== $lines ) {
			$request['returnLines'] = $lines;
		}
		$refund->update_meta_data( self::CN_REQUEST, wp_json_encode( $request ) );
		$refund->update_meta_data( self::CN_STATUS, self::QUEUED );
		$refund->save();
		return true;
	}

	/**
	 * Which original receipt lines the refund returns.
	 *
	 * @return list<array{originalItemSeq: int, qty: string}>|string|null
	 *         null for a full reversal, a message when the refund cannot be expressed.
	 */
	public static function return_lines( WC_Order_Refund $refund, WC_Order $order ) {
		$refunded = TaxID_WC_Order_Mapper::dec( $refund->get_amount() );
		$paid     = TaxID_WC_Order_Mapper::dec( $order->get_total() );
		$previous = TaxID_WC_Order_Mapper::dec( $order->get_total_refunded() )->minus( $refunded );
		if ( $previous->isZero() && $refunded->toFixed( 2 ) === $paid->toFixed( 2 ) ) {
			return null; // Everything back: reverse all remaining quantities.
		}
		$payload = json_decode( (string) $order->get_meta( self::PAYLOAD ), true );
		if ( ! is_array( $payload ) || ! isset( $payload['items'] ) ) {
			return __( 'This receipt was issued as a single total, so only a full refund can be credited automatically. Issue the credit note from your TaxID workspace.', 'taxid-etims-for-woocommerce' );
		}
		$map   = json_decode( (string) $order->get_meta( self::LINE_MAP ), true );
		$map   = is_array( $map ) ? $map : array();
		$lines = array();
		foreach ( $refund->get_items( array( 'line_item', 'shipping', 'fee' ) ) as $item ) {
			$original = (int) $item->get_meta( '_refunded_item_id' );
			$qty      = abs( (float) $item->get_quantity() );
			if ( $original < 1 || ! isset( $map[ $original ] ) ) {
				continue;
			}
			if ( 'line_item' !== $item->get_type() ) {
				$qty = 1.0; // Shipping and fees are one unit on the receipt.
			}
			if ( $qty <= 0 ) {
				continue;
			}
			$lines[] = array(
				'originalItemSeq' => (int) $map[ $original ],
				'qty'             => rtrim( rtrim( sprintf( '%.4F', $qty ), '0' ), '.' ),
			);
		}
		if ( array() === $lines ) {
			return __( 'The refund names no returned items or quantities, so it cannot be matched to receipt lines. Refund by item quantity, or issue the credit note from your TaxID workspace.', 'taxid-etims-for-woocommerce' );
		}
		return $lines;
	}

	/** @param array<string, mixed> $result */
	public static function apply_credit_note_result( WC_Order_Refund $refund, WC_Order $order, array $result ): void {
		$status = (string) ( $result['status'] ?? '' );
		if ( isset( $result['creditNoteId'] ) && (int) $result['creditNoteId'] > 0 ) {
			$refund->update_meta_data( self::CN_ID, (int) $result['creditNoteId'] );
		}
		foreach ( self::RECEIPT_KEYS as $field => $meta ) {
			if ( isset( $result[ $field ] ) && is_string( $result[ $field ] ) ) {
				$refund->update_meta_data( $meta, $result[ $field ] );
			}
		}
		$previous = (string) $refund->get_meta( self::CN_STATUS );
		$refund->update_meta_data( self::CN_STATUS, $status );
		$refund->save();
		if ( $previous !== $status && 'SIGNED' === $status ) {
			/* translators: 1: refund ID, 2: KRA control unit invoice number */
			$order->add_order_note( sprintf( __( 'KRA credit note for refund #%1$d signed: %2$s.', 'taxid-etims-for-woocommerce' ), $refund->get_id(), (string) ( $result['cuInvoiceNumber'] ?? '' ) ) );
		} elseif ( $previous !== $status && in_array( $status, array( 'NOT_SENT', 'FAILED' ), true ) ) {
			self::fail_credit_note( $refund, $order, (string) ( $result['failureReason'] ?? $status ) );
		}
		if ( in_array( $status, self::PENDING_STATUSES, true ) ) {
			self::retry_credit_note_later( $refund, $order, null );
		}
	}

	private static function retry_credit_note_later( WC_Order_Refund $refund, WC_Order $order, ?Throwable $e, int $min_delay = 0 ): void {
		$tries = (int) $refund->get_meta( self::TRIES ) + 1;
		$refund->update_meta_data( self::TRIES, $tries );
		if ( null !== $e ) {
			$refund->update_meta_data( self::LAST_ERROR, $e->getMessage() );
		}
		$refund->save();
		if ( $tries >= self::MAX_TRIES * 3 ) {
			/* translators: %d: refund ID */
			$order->add_order_note( sprintf( __( 'The KRA credit note for refund #%d could not be confirmed automatically. Check it in your TaxID workspace.', 'taxid-etims-for-woocommerce' ), $refund->get_id() ) );
			$order->update_meta_data( self::ATTENTION, '1' );
			$order->save();
			return;
		}
		$status = (string) $refund->get_meta( self::CN_STATUS );
		$cn_id  = (int) $refund->get_meta( self::CN_ID );
		if ( $cn_id > 0 && in_array( $status, self::PENDING_STATUSES, true ) ) {
			self::schedule( 'taxid_etims_credit_note_check', array( $refund->get_id() ), max( $min_delay, self::delay( $tries, $e ) ) );
			return;
		}
		self::schedule( 'taxid_etims_credit_note', array( $refund->get_id() ), max( $min_delay, self::delay( $tries, $e ) ) );
	}

	/** Poll a pending credit note by its id; TaxID's status route serves sales and credit notes. */
	public static function credit_note_check( $refund_id ): void {
		self::locked(
			'taxid_etims_credit_note_check',
			(int) $refund_id,
			static function ( WC_Order_Refund $refund ): void {
				$order = wc_get_order( $refund->get_parent_id() );
				$cn_id = (int) $refund->get_meta( self::CN_ID );
				if ( ! $order || $cn_id < 1 || ! in_array( $refund->get_meta( self::CN_STATUS ), self::PENDING_STATUSES, true ) ) {
					return;
				}
				try {
					$result                 = TaxID_WC_Settings::client( TaxID_WC_Settings::get() )->getSaleStatus( $cn_id );
					$result['creditNoteId'] = $cn_id;
					self::apply_credit_note_result( $refund, $order, $result );
				} catch ( Throwable $e ) {
					self::retry_credit_note_later( $refund, $order, $e );
				}
			},
			true
		);
	}

	private static function fail_credit_note( WC_Order_Refund $refund, WC_Order $order, string $message ): void {
		$refund->update_meta_data( self::CN_STATUS, self::ERROR );
		$refund->update_meta_data( self::LAST_ERROR, $message );
		$refund->save();
		/* translators: 1: refund ID, 2: reason */
		$order->add_order_note( sprintf( __( 'No KRA credit note for refund #%1$d: %2$s', 'taxid-etims-for-woocommerce' ), $refund->get_id(), $message ) );
		$order->update_meta_data( self::ATTENTION, '1' );
		$order->save();
	}

	// ---- helpers -------------------------------------------------------------------

	private static function set_status( WC_Order $order, string $status, string $note, ?Throwable $e = null ): void {
		$order->update_meta_data( self::STATUS, $status );
		if ( null !== $e ) {
			$order->update_meta_data( self::LAST_ERROR, $e->getMessage() );
			if ( $e instanceof TaxIDException && null !== $e->requestId ) {
				$order->update_meta_data( self::REQUEST_ID, $e->requestId );
			}
		}
		$order->add_order_note( $note );
		$order->save();
	}

	private static function fail( WC_Order $order, string $message ): void {
		$order->update_meta_data( self::STATUS, self::ERROR );
		$order->update_meta_data( self::LAST_ERROR, $message );
		$order->update_meta_data( self::ATTENTION, '1' );
		$order->add_order_note( $message );
		$order->save();
	}

	private static function needs_attention( WC_Order $order, string $message ): void {
		$order->update_meta_data( self::ATTENTION, '1' );
		$order->add_order_note( $message );
		$order->save();
	}

	/** Exponential backoff with jitter, capped at an hour; honours Retry-After. */
	public static function delay( int $tries, ?Throwable $e = null ): int {
		if ( $e instanceof TaxIDException && null !== $e->retryAfter && ctype_digit( $e->retryAfter ) ) {
			return min( 3600, max( 1, (int) $e->retryAfter ) );
		}
		return min( 3600, 60 * ( 2 ** max( 0, $tries - 1 ) ) ) + random_int( 0, 30 );
	}

	/** @param list<int> $args */
	public static function schedule( string $hook, array $args, int $delay ): void {
		if ( ! function_exists( 'as_schedule_single_action' ) ) {
			return; // WooCommerce bundles Action Scheduler; this only guards odd setups.
		}
		if ( as_has_scheduled_action( $hook, $args, self::GROUP ) ) {
			return;
		}
		if ( $delay <= 0 ) {
			as_enqueue_async_action( $hook, $args, self::GROUP );
			return;
		}
		as_schedule_single_action( time() + $delay, $hook, $args, self::GROUP );
	}

	/**
	 * Run $work with the order (or refund) under a short-lived lock, so a webhook,
	 * a scheduled check and an admin action never act on one order at once. Work
	 * that finds the lock taken is rescheduled under $hook a minute later; an empty
	 * $hook (webhooks, admin actions) runs nothing and lets the caller report it.
	 *
	 * @return bool whether $work ran
	 */
	public static function locked( string $hook, int $id, callable $work, bool $refund = false ): bool {
		$lock = 'taxid_etims_lock_' . $id;
		if ( ! add_option( $lock, (string) time(), '', false ) ) {
			$since = (int) get_option( $lock );
			if ( $since > 0 && time() - $since < 300 ) {
				if ( '' !== $hook ) {
					self::schedule( $hook, array( $id ), 60 );
				}
				return false;
			}
			update_option( $lock, (string) time(), false ); // A crashed worker left it behind.
		}
		try {
			$object = wc_get_order( $id );
			$wanted = $refund ? WC_Order_Refund::class : WC_Order::class;
			if ( $object instanceof $wanted ) {
				$work( $object );
			}
		} finally {
			delete_option( $lock );
		}
		return true;
	}
}
