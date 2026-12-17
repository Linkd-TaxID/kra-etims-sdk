<?php

declare(strict_types=1);

namespace TaxID\Etims\Http;

use RuntimeException;

/** Default transport, built on ext-curl. */
final class CurlTransport implements Transport
{
    /** curl errors that prove the request never left: proxy/host resolution, connect, TLS handshake. */
    private const NOT_SENT = [5, 6, 7, 35, 51, 53, 54, 58, 59, 60, 64, 66, 77, 83, 90, 91];

    public function __construct()
    {
        if (!function_exists('curl_init')) {
            throw new RuntimeException('ext-curl is required for CurlTransport; pass another Transport to the client.');
        }
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): Response
    {
        $handle = curl_init($url);
        if ($handle === false) {
            throw new TransportException('Could not initialise curl', true);
        }
        $lines = [];
        foreach ($headers as $name => $value) {
            $lines[] = "{$name}: {$value}";
        }
        $received = [];
        curl_setopt_array($handle, [
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_HTTPHEADER => $lines,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT_MS => (int) ($timeoutSeconds * 1000),
            CURLOPT_CONNECTTIMEOUT_MS => (int) min($timeoutSeconds * 1000, 10000),
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS | CURLPROTO_HTTP,
            CURLOPT_HEADERFUNCTION => static function ($curl, string $line) use (&$received): int {
                $parts = explode(':', $line, 2);
                if (count($parts) === 2) {
                    $received[strtolower(trim($parts[0]))] = trim($parts[1]);
                } elseif (str_starts_with($line, 'HTTP/')) {
                    $received = []; // a new response (after 100 Continue) starts over
                }
                return strlen($line);
            },
        ]);
        if ($body !== null) {
            curl_setopt($handle, CURLOPT_POSTFIELDS, $body);
        }
        $text = curl_exec($handle);
        if ($text === false) {
            $errno = curl_errno($handle);
            $error = curl_error($handle);
            // A timeout before the connection was made also proves nothing was sent.
            $connected = (float) curl_getinfo($handle, CURLINFO_CONNECT_TIME) > 0.0;
            curl_close($handle);
            $notSent = in_array($errno, self::NOT_SENT, true) || ($errno === 28 && !$connected);
            throw new TransportException("curl error {$errno}: {$error}", $notSent);
        }
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        curl_close($handle);
        return new Response($status, $received, (string) $text);
    }
}
