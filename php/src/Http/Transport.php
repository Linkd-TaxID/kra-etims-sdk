<?php

declare(strict_types=1);

namespace TaxID\Etims\Http;

/**
 * Sends one HTTP request. Implement this to route the SDK through another
 * HTTP stack (the WooCommerce plugin uses WordPress's wp_remote_request).
 *
 * Throw TransportException when no response arrives. Set its $requestNotSent
 * only when the request provably never left (DNS failure, connection refused,
 * TLS handshake failure); otherwise the SDK treats a mutation as ambiguous.
 */
interface Transport
{
    /**
     * @param array<string, string> $headers
     */
    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): Response;
}
