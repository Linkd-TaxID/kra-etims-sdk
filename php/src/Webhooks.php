<?php

declare(strict_types=1);

namespace TaxID\Etims;

use InvalidArgumentException;
use TaxID\Etims\Exception\WebhookVerificationException;

/**
 * Inbound webhook verification, ported from the Python and TypeScript SDKs and
 * tested against TaxID's published signature vectors.
 *
 *   $raw = file_get_contents('php://input');     // exact bytes, before json_decode
 *   $verified = Webhooks::verify($raw, getallheaders(), $secret, ['requireV1' => true]);
 *   if ($verified['eventId'] !== null && already_handled($verified['eventId'])) { http_response_code(200); return; }
 *
 * v1 signatures cover "timestamp.eventId.body" and are rejected outside 300 s.
 */
final class Webhooks
{
    private const LEGACY_SIGNATURE = '/^sha256=[0-9a-f]{64}$/D';
    private const V1_SIGNATURE = '/^v1=[0-9a-f]{64}$/D';
    private const UNIX_SECONDS = '/^(?:0|[1-9][0-9]{0,18})$/D';
    private const EVENT_ID = '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D';
    private const BASE64 = '/^(?:[A-Za-z0-9+\/]{4})*(?:[A-Za-z0-9+\/]{2}==|[A-Za-z0-9+\/]{3}=)?$/D';
    private const LEGACY_HEADER = 'x-tiaas-signature';
    private const SIGNATURE_HEADER = 'x-taxid-signature';
    private const TIMESTAMP_HEADER = 'x-taxid-timestamp';
    private const EVENT_ID_HEADER = 'x-taxid-event-id';
    private const SIGNING_HEADERS = [self::LEGACY_HEADER, self::SIGNATURE_HEADER, self::TIMESTAMP_HEADER, self::EVENT_ID_HEADER];

    /** Verify the legacy `X-TIaaS-Signature: sha256=<hex>` header over the exact request bytes. */
    public static function verifySignature(string $rawBody, ?string $signature, string $secretBase64): bool
    {
        if ($signature === null || preg_match(self::LEGACY_SIGNATURE, $signature) !== 1) {
            return false;
        }
        $key = self::decodeSecret($secretBase64);
        if ($key === null) {
            return false;
        }
        return hash_equals(hash_hmac('sha256', $rawBody, $key), substr($signature, 7));
    }

    /**
     * Authenticate an inbound webhook. Header names are case-insensitive; values may be
     * strings or single-element lists (as from some frameworks). Any v1 signature or
     * timestamp header requires all three v1 headers and a valid v1 signature, even if
     * the legacy one matches.
     *
     * @param array<string, string|list<string>> $headers
     * @param array{requireV1?: bool, toleranceSeconds?: int|float, now?: int|float} $options
     * @return array{signatureVersion: 'v1'|'legacy', eventId: ?string}
     * @throws WebhookVerificationException on a missing, invalid or stale signature
     */
    public static function verify(string $rawBody, array $headers, string $secretBase64, array $options = []): array
    {
        $signing = self::signingHeaders($headers);
        $requireV1 = $options['requireV1'] ?? false;
        if (!$requireV1 && !isset($signing[self::SIGNATURE_HEADER]) && !isset($signing[self::TIMESTAMP_HEADER])) {
            if (!self::verifySignature($rawBody, $signing[self::LEGACY_HEADER] ?? null, $secretBase64)) {
                throw new WebhookVerificationException('Invalid or missing legacy webhook signature');
            }
            return ['signatureVersion' => 'legacy', 'eventId' => null];
        }
        $signature = $signing[self::SIGNATURE_HEADER] ?? '';
        $timestamp = $signing[self::TIMESTAMP_HEADER] ?? '';
        $eventId = $signing[self::EVENT_ID_HEADER] ?? '';
        if ($signature === '' || $timestamp === '' || $eventId === '') {
            throw new WebhookVerificationException('Missing v1 webhook signing header');
        }
        if (preg_match(self::V1_SIGNATURE, $signature) !== 1
            || preg_match(self::UNIX_SECONDS, $timestamp) !== 1
            || preg_match(self::EVENT_ID, $eventId) !== 1) {
            throw new WebhookVerificationException('Malformed v1 webhook signing header');
        }
        $tolerance = $options['toleranceSeconds'] ?? 300;
        if (!is_finite((float) $tolerance) || $tolerance < 0) {
            throw new InvalidArgumentException('Webhook timestamp tolerance must be finite and nonnegative');
        }
        $now = $options['now'] ?? time();
        // Compare as decimals so 19-digit timestamps neither overflow nor lose precision.
        $difference = Decimal::of(self::plainNumber($now))->minus($timestamp);
        $absolute = $difference->isNegative() ? Decimal::of('0')->minus($difference) : $difference;
        if ($absolute->compare(self::plainNumber($tolerance)) > 0) {
            throw new WebhookVerificationException('Webhook timestamp is outside the allowed tolerance');
        }
        $key = self::decodeSecret($secretBase64);
        if ($key === null) {
            throw new WebhookVerificationException('Invalid webhook signing secret');
        }
        $expected = hash_hmac('sha256', "{$timestamp}.{$eventId}." . $rawBody, $key);
        if (!hash_equals($expected, substr($signature, 3))) {
            throw new WebhookVerificationException('Invalid v1 webhook signature');
        }
        return ['signatureVersion' => 'v1', 'eventId' => $eventId];
    }

    private static function decodeSecret(string $secretBase64): ?string
    {
        if (preg_match(self::BASE64, $secretBase64) !== 1) {
            return null;
        }
        $key = base64_decode($secretBase64, true);
        return $key !== false && strlen($key) === 32 ? $key : null;
    }

    /**
     * @param array<string, string|list<string>> $headers
     * @return array<string, string>
     */
    private static function signingHeaders(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $name => $value) {
            $lower = strtolower((string) $name);
            if (!in_array($lower, self::SIGNING_HEADERS, true)) {
                continue;
            }
            if (is_array($value)) {
                if (count($value) !== 1) {
                    throw new WebhookVerificationException('Repeated webhook signing header');
                }
                $value = (string) reset($value);
            }
            // Some stacks join repeated headers with commas. Refuse both forms.
            if (isset($normalized[$lower]) || str_contains($value, ',')) {
                throw new WebhookVerificationException('Repeated webhook signing header');
            }
            $normalized[$lower] = $value;
        }
        return $normalized;
    }

    private static function plainNumber(int|float|string $value): string
    {
        if (is_int($value) || is_string($value)) {
            return (string) $value;
        }
        if (!is_finite($value)) {
            throw new InvalidArgumentException('Webhook clock must return finite Unix seconds');
        }
        return rtrim(rtrim(sprintf('%.6F', $value), '0'), '.');
    }
}
