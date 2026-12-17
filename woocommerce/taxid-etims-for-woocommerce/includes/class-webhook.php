<?php
/**
 * Receives TaxID receipt events at /wp-json/taxid-etims/v1/webhook.
 *
 * Every delivery is authenticated with the signing secret over the raw request
 * bytes before anything is read from it. Events are deduplicated by event ID.
 *
 * @package TaxID_Etims_For_WooCommerce
 */

declare(strict_types=1);

use TaxID\Etims\Exception\WebhookVerificationException;
use TaxID\Etims\Webhooks;

defined( 'ABSPATH' ) || exit;

final class TaxID_WC_Webhook {

	public const NAMESPACE = 'taxid-etims/v1';

	private const RECEIPT_EVENTS = array(
		'receipt.signed',
		'receipt.failed',
		'receipt.outcome_unknown',
		'receipt.reconciliation_required',
		'receipt.not_sent',
		'receipt.reconciled',
	);

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'routes' ) );
		add_action( 'taxid_etims_forget_event', array( self::class, 'forget_event' ) );
	}

	public static function routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/webhook',
			array(
				'methods'             => 'POST',
				'callback'            => array( self::class, 'receive' ),
				// Authentication is the HMAC signature, checked in receive() over the raw body.
				'permission_callback' => '__return_true',
			)
		);
	}

	public static function receive( WP_REST_Request $request ): WP_REST_Response {
		$settings = TaxID_WC_Settings::get();
		$secret   = (string) $settings['webhook_secret'];
		if ( '' === $secret ) {
			return new WP_REST_Response( array( 'error' => 'webhooks are not configured' ), 503 );
		}
		$raw = (string) $request->get_body();
		try {
			$verified = Webhooks::verify(
				$raw,
				self::headers( $request->get_headers() ),
				$secret,
				array( 'requireV1' => 'yes' === $settings['webhook_require_v1'] )
			);
		} catch ( WebhookVerificationException $e ) {
			return new WP_REST_Response( array( 'error' => 'invalid signature' ), 401 );
		}

		$event = json_decode( $raw, true );
		if ( ! is_array( $event ) ) {
			return new WP_REST_Response( array( 'error' => 'body is not a JSON object' ), 400 );
		}
		$event_id = $verified['eventId'] ?? ( is_string( $event['eventId'] ?? null ) ? $event['eventId'] : null );
		if ( null !== $event_id && ! self::first_time( $event_id ) ) {
			return new WP_REST_Response( array( 'status' => 'duplicate' ), 200 );
		}

		$type = (string) ( $event['eventType'] ?? '' );
		if ( ! in_array( $type, self::RECEIPT_EVENTS, true ) ) {
			return new WP_REST_Response( array( 'status' => 'ignored' ), 200 );
		}
		$purchase_id = (int) ( $event['purchaseId'] ?? 0 );
		$target      = $purchase_id > 0 ? self::find( $purchase_id ) : null;
		if ( null === $target ) {
			// Not one of this store's receipts (another store or channel on the branch).
			return new WP_REST_Response( array( 'status' => 'ignored' ), 200 );
		}

		$applied = TaxID_WC_Fiscaliser::locked(
			'',
			$target->get_id(),
			static function ( $object ) use ( $event ): void {
				if ( $object instanceof WC_Order_Refund ) {
					$order = wc_get_order( $object->get_parent_id() );
					if ( $order ) {
						TaxID_WC_Fiscaliser::apply_credit_note_result( $object, $order, array( 'creditNoteId' => $event['purchaseId'] ) + $event );
					}
					return;
				}
				TaxID_WC_Fiscaliser::apply_sale_result( $object, $event );
			},
			$target instanceof WC_Order_Refund
		);
		if ( ! $applied ) {
			if ( null !== $event_id ) {
				delete_option( self::seen_key( $event_id ) );
			}
			// TaxID retries failed deliveries; the order is busy right now.
			return new WP_REST_Response( array( 'status' => 'busy' ), 503 );
		}
		return new WP_REST_Response( array( 'status' => 'applied' ), 200 );
	}

	/**
	 * WP_REST_Request lower-cases header names and turns dashes into underscores;
	 * the verifier expects the wire names.
	 *
	 * @param array<string, list<string>> $headers
	 * @return array<string, list<string>>
	 */
	public static function headers( array $headers ): array {
		$out = array();
		foreach ( $headers as $name => $values ) {
			$out[ str_replace( '_', '-', (string) $name ) ] = $values;
		}
		return $out;
	}

	/** @return WC_Order|WC_Order_Refund|null */
	private static function find( int $purchase_id ) {
		foreach ( array( array( 'shop_order', TaxID_WC_Fiscaliser::PURCHASE_ID ), array( 'shop_order_refund', TaxID_WC_Fiscaliser::CN_ID ) ) as [ $type, $meta ] ) {
			$ids = wc_get_orders(
				array(
					'type'       => $type,
					'limit'      => 1,
					'return'     => 'ids',
					'meta_key'   => $meta, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_key
					'meta_value' => (string) $purchase_id, // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_value
				)
			);
			if ( array() !== $ids ) {
				$object = wc_get_order( (int) $ids[0] );
				return $object ?: null;
			}
		}
		return null;
	}

	/** Remember an event ID for a week; false when it was already seen. */
	private static function first_time( string $event_id ): bool {
		$key = self::seen_key( $event_id );
		if ( ! add_option( $key, (string) time(), '', false ) ) {
			return false;
		}
		wp_schedule_single_event( time() + WEEK_IN_SECONDS, 'taxid_etims_forget_event', array( $key ) );
		return true;
	}

	private static function seen_key( string $event_id ): string {
		return 'taxid_etims_evt_' . md5( $event_id );
	}

	public static function forget_event( string $key ): void {
		if ( str_starts_with( $key, 'taxid_etims_evt_' ) ) {
			delete_option( $key );
		}
	}
}
