<?php
/**
 * SDK transport over wp_remote_request, so requests honour the site's proxy,
 * CA bundle and HTTP filters.
 *
 * @package TaxID_Etims_For_WooCommerce
 */

declare(strict_types=1);

use TaxID\Etims\Http\Response;
use TaxID\Etims\Http\Transport;
use TaxID\Etims\Http\TransportException;

defined( 'ABSPATH' ) || exit;

final class TaxID_WC_WP_Transport implements Transport {

	/** cURL errors that prove the request never left: resolution, connect, TLS handshake. */
	private const NOT_SENT = array( 5, 6, 7, 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 83, 90, 91 );

	public function send( string $method, string $url, array $headers, ?string $body, float $timeoutSeconds ): Response {
		$args = array(
			'method'      => $method,
			'headers'     => $headers,
			'timeout'     => $timeoutSeconds,
			'redirection' => 0,
			'sslverify'   => true,
		);
		if ( null !== $body ) {
			$args['body'] = $body;
		}
		$response = wp_remote_request( $url, $args );
		if ( is_wp_error( $response ) ) {
			$message = $response->get_error_message();
			throw new TransportException( $message, self::proves_not_sent( $message ) );
		}
		$received = array();
		foreach ( wp_remote_retrieve_headers( $response ) as $name => $value ) {
			$received[ strtolower( (string) $name ) ] = is_array( $value ) ? implode( ', ', $value ) : (string) $value;
		}
		return new Response( (int) wp_remote_retrieve_response_code( $response ), $received, (string) wp_remote_retrieve_body( $response ) );
	}

	/**
	 * WordPress reports cURL failures as "cURL error N: ...". Anything else, including
	 * a timeout after connecting (error 28), may have reached TaxID.
	 */
	public static function proves_not_sent( string $message ): bool {
		if ( 1 !== preg_match( '/cURL error (\d+)/i', $message, $m ) ) {
			return false;
		}
		$code = (int) $m[1];
		if ( 28 === $code ) {
			return 1 === preg_match( '/Connection timed out after|Resolving timed out|connect\(\) timed out/i', $message );
		}
		return in_array( $code, self::NOT_SENT, true );
	}
}
