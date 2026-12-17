<?php

declare(strict_types=1);

namespace TaxID\Etims;

use InvalidArgumentException;
use JsonException;
use TaxID\Etims\Exception\AmbiguousStateException;
use TaxID\Etims\Exception\AuthenticationException;
use TaxID\Etims\Exception\AuthorizationException;
use TaxID\Etims\Exception\ConflictException;
use TaxID\Etims\Exception\CreditNoteConflictException;
use TaxID\Etims\Exception\CreditNoteExceedsOriginalException;
use TaxID\Etims\Exception\CreditNoteOutcomeUnresolvedException;
use TaxID\Etims\Exception\IdempotentOutcomeUnresolvedException;
use TaxID\Etims\Exception\KRAConnectivityTimeoutException;
use TaxID\Etims\Exception\KRADeviceInstalledException;
use TaxID\Etims\Exception\KRADuplicateInvoiceException;
use TaxID\Etims\Exception\KRAInvalidBranchException;
use TaxID\Etims\Exception\KRAInvalidItemCodeException;
use TaxID\Etims\Exception\KRAInvalidPinException;
use TaxID\Etims\Exception\KRAResultException;
use TaxID\Etims\Exception\KRAServerException;
use TaxID\Etims\Exception\KRAVSCUMemoryFullException;
use TaxID\Etims\Exception\NotFoundException;
use TaxID\Etims\Exception\OSCUUnavailableException;
use TaxID\Etims\Exception\RateLimitException;
use TaxID\Etims\Exception\SalesNotAcceptedException;
use TaxID\Etims\Exception\ServiceUnavailableException;
use TaxID\Etims\Exception\StockRejectedException;
use TaxID\Etims\Exception\TaxIDException;
use TaxID\Etims\Exception\WorkerDeferredException;
use TaxID\Etims\Exception\WorkerStoppingException;
use TaxID\Etims\Exception\ZReportAlreadyIssuedException;
use TaxID\Etims\Http\CurlTransport;
use TaxID\Etims\Http\Response;
use TaxID\Etims\Http\Transport;
use TaxID\Etims\Http\TransportException;

/**
 * TaxID eTIMS client. One instance per branch credential.
 *
 *   $client = new Client(['apiKey' => getenv('TAXID_API_KEY')]);
 *   $receipt = $client->submitSale($invoice, 'INV-0001');
 *
 * A 202 PENDING_SYNC is accepted, not signed: follow it with getSaleStatus().
 * On an exception whose $ambiguous flag is set, keep the same idempotency key
 * and look the original up; never resubmit under a new key.
 */
final class Client
{
    public const VERSION = '0.1.0-alpha.0';
    public const DEFAULT_BASE_URL = 'https://api.taxid.co.ke';

    private const MUTATING = ['POST', 'PUT', 'PATCH', 'DELETE'];
    private const UNRESOLVED_IDEMPOTENCY = [
        'IDEMPOTENT_RESULT_LOOKUP_REQUIRED', 'IDEMPOTENT_IDENTITY_UNAVAILABLE', 'IDEMPOTENCY_SCOPE_UNBOUND',
    ];
    private const MACHINE_CODE = '/^[A-Z][A-Z0-9_]+$/';
    private const RESULT_ROUTES = [
        '#/v2/etims/sale$#' => 'sale',
        '#/v2/etims/sales/[^/]+/status$#' => 'saleStatus',
        '#/v2/etims/sales/search$#' => 'saleStatus',
        '#/v2/etims/sales/[^/]+/original$#' => 'saleOriginal',
        '#/v2/etims/sale/[^/]+/credit-note$#' => 'creditNote',
    ];
    private const CREDIT_NOTE_PATH = '#/v2/etims/sale/[^/]+/credit-note$#';
    private const STOCK_PATH = '#/v2/etims/stock/(adjustment|master)$#';
    /** TaxID accepts 1-200 characters without control characters (IdempotencyFilter). */
    private const IDEMPOTENCY_KEY = '/^[^\x00-\x1f\x7f]{1,200}$/u';
    private const KRA_SUCCESS_CODES = ['0', '00', '000', '0000', '001'];
    private const KRA_ERRORS = [
        '01' => [AuthenticationException::class, 'Authentication failed'],
        '10' => [KRAInvalidPinException::class, 'Invalid PIN Format: Expected A123456789B'],
        '11' => [KRAVSCUMemoryFullException::class, 'VSCU Memory Full: Device storage is at capacity'],
        '12' => [KRADuplicateInvoiceException::class, 'Duplicate Invoice Number'],
        '13' => [KRAInvalidItemCodeException::class, 'Invalid Item Code'],
        '14' => [KRAInvalidBranchException::class, 'Invalid Branch ID'],
        '20' => [KRAServerException::class, 'KRA Server Processing Error'],
        '96' => [KRAServerException::class, 'KRA System Error (transient)'],
        '99' => [KRAServerException::class, 'KRA Unknown System Error'],
        'E04' => [KRAInvalidBranchException::class, 'Device/Branch Not Found'],
        'E11' => [KRAVSCUMemoryFullException::class, 'VSCU Memory Full (prefixed)'],
        '994' => [KRADuplicateInvoiceException::class, 'Overlapping data (994) — original receipt evidence required'],
        '901' => [KRAResultException::class, 'Device not valid (901) — verify device enrollment and environment'],
        '902' => [KRADeviceInstalledException::class, 'Device installed (902) — verify retained identity and checkpoint'],
        '921' => [KRAResultException::class, 'VSCU sequence error (code 921) — inspect the original operation and documented adapter contract'],
    ];

    public readonly string $baseUrl;
    private readonly string $apiKey;
    private readonly float $timeout;
    private readonly Transport $transport;
    private readonly string $userAgent;
    /** @var array{httpStatus: int, requestId: ?string, environment: ?string, retryAfter: ?string}|null */
    private ?array $lastMetadata = null;

    /**
     * @param array{apiKey?: string, baseUrl?: string, timeout?: float, transport?: Transport, userAgent?: string} $options
     *        apiKey defaults to TAXID_API_KEY, baseUrl to TAXID_API_URL then https://api.taxid.co.ke,
     *        timeout to 30 seconds.
     */
    public function __construct(array $options = [])
    {
        $apiKey = $options['apiKey'] ?? self::env('TAXID_API_KEY');
        if ($apiKey === null || trim($apiKey) === '') {
            throw new AuthenticationException('An API key is required (apiKey or TAXID_API_KEY).');
        }
        $this->apiKey = $apiKey;
        $base = $options['baseUrl'] ?? self::env('TAXID_API_URL') ?? self::DEFAULT_BASE_URL;
        $this->baseUrl = rtrim(trim($base), '/');
        $this->timeout = $options['timeout'] ?? 30.0;
        $this->transport = $options['transport'] ?? new CurlTransport();
        $this->userAgent = $options['userAgent'] ?? ('taxid-etims-php/' . self::VERSION);
    }

    /** Never exposes the key. */
    public function __debugInfo(): array
    {
        return ['baseUrl' => $this->baseUrl];
    }

    /**
     * HTTP metadata of the most recent response (status, X-Request-Id, environment, Retry-After).
     *
     * @return array{httpStatus: int, requestId: ?string, environment: ?string, retryAfter: ?string}|null
     */
    public function lastResponseMetadata(): ?array
    {
        return $this->lastMetadata;
    }

    // ---- Sales --------------------------------------------------------------

    /**
     * Submit a sale built with Invoice::build(). Keep the idempotency key with
     * the sale: after an ambiguous failure, retry with the same key or look the
     * original up with findSale(['clientReference' => ...]).
     *
     * @param array<string, mixed> $invoice
     * @return array<string, mixed>
     */
    public function submitSale(array $invoice, string $idempotencyKey): array
    {
        self::requireKey($idempotencyKey, 'submitSale');
        self::checkClientReference((string) ($invoice['invcNo'] ?? ''), 'invcNo (sent as clientReference)');
        return $this->request('POST', '/v2/etims/sale', ['json' => Payload::sale($invoice), 'idempotencyKey' => $idempotencyKey]);
    }

    /**
     * Send a flat /v2 sale body you built yourself, or one you stored to replay
     * byte for byte (the WooCommerce plugin does this).
     *
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    public function submitSalePayload(array $payload, string $idempotencyKey): array
    {
        self::requireKey($idempotencyKey, 'submitSalePayload');
        if (isset($payload['clientReference'])) {
            self::checkClientReference((string) $payload['clientReference'], 'clientReference');
        }
        return $this->request('POST', '/v2/etims/sale', ['json' => $payload, 'idempotencyKey' => $idempotencyKey]);
    }

    /**
     * Current outcome by TaxID purchaseId. Poll with backoff and jitter;
     * RECONCILIATION_REQUIRED can still become SIGNED.
     *
     * @return array<string, mixed>
     */
    public function getSaleStatus(int $purchaseId): array
    {
        return $this->request('GET', '/v2/etims/sales/' . self::positiveId($purchaseId, 'purchaseId') . '/status');
    }

    /**
     * Inspect one original sale without submitting. Give exactly one of
     * clientReference, operationKey, requestId or transactionId.
     *
     * @param array{clientReference?: string, operationKey?: string, requestId?: string, transactionId?: string|int} $lookup
     * @return array<string, mixed>
     */
    public function findSale(array $lookup): array
    {
        $allowed = ['clientReference', 'operationKey', 'requestId', 'transactionId'];
        $given = array_filter($lookup, static fn ($v) => $v !== null && $v !== '');
        if (count($given) !== 1 || array_diff(array_keys($given), $allowed) !== []) {
            throw new InvalidArgumentException('Supply exactly one original sale lookup identity: ' . implode(', ', $allowed));
        }
        return $this->request('GET', '/v2/etims/sales/search', ['query' => array_map('strval', $given)]);
    }

    /** @return array<string, mixed> */
    public function getSaleOriginal(int $purchaseId): array
    {
        return $this->request('GET', '/v2/etims/sales/' . self::positiveId($purchaseId, 'purchaseId') . '/original');
    }

    /**
     * Return original quantities. Omit returnLines to reverse the remaining quantities.
     * A clientReference or idempotencyKey is required, and must be stable per correction.
     *
     * @param array{clientReference?: string, idempotencyKey?: string, reason?: string, reasonCode?: string,
     *              returnLines?: list<array{originalItemSeq: int, qty: string|int}>} $options
     * @return array<string, mixed>
     */
    public function issueCreditNote(int $purchaseId, array $options): array
    {
        $reference = $options['clientReference'] ?? null;
        $key = $options['idempotencyKey'] ?? null;
        if (($reference ?? '') === '' && ($key ?? '') === '') {
            throw new InvalidArgumentException('Credit notes require a stable clientReference or idempotencyKey');
        }
        if ($reference !== null) {
            self::checkClientReference($reference, 'clientReference');
        }
        if ($key !== null) {
            self::requireKey($key, 'issueCreditNote');
        }
        if (isset($options['reasonCode']) && preg_match('/^(0[1-9]|1[0-2])$/', $options['reasonCode']) !== 1) {
            throw new InvalidArgumentException('reasonCode must be 01 to 12');
        }
        $body = [];
        if ($reference !== null) {
            $body['clientReference'] = $reference;
        }
        if (isset($options['reason'])) {
            $body['reason'] = $options['reason'];
        }
        if (isset($options['returnLines'])) {
            $body['returnLines'] = array_map(static fn (array $l): array => [
                'originalItemSeq' => self::positiveId((int) $l['originalItemSeq'], 'originalItemSeq'),
                'qty' => Decimal::normalize($l['qty'], 'qty'),
            ], $options['returnLines']);
        }
        if (isset($options['reasonCode'])) {
            $body['reasonCode'] = $options['reasonCode'];
        }
        $request = [];
        if ($body !== []) {
            $request['json'] = $body;
        }
        if ($key !== null) {
            $request['idempotencyKey'] = $key;
        }
        return $this->request('POST', '/v2/etims/sale/' . self::positiveId($purchaseId, 'purchaseId') . '/credit-note', $request);
    }

    // ---- Items and customers ------------------------------------------------

    /**
     * Register a catalogue item. `sku` is yours; TaxID owns the fiscal item code.
     *
     * @param array{sku: string, itemNm: string, itemClsCd: string, taxTyCd: string, unitPrice: string|int,
     *              qty?: string|int, bcd?: ?string, pkgUnitCd?: string, qtyUnitCd?: string} $item
     * @return array<string, mixed>
     */
    public function registerItem(array $item): array
    {
        if (preg_match('/^[0-9]{8,10}$/', (string) ($item['itemClsCd'] ?? '')) !== 1) {
            throw new InvalidArgumentException('itemClsCd must be 8-10 digits');
        }
        if (!in_array($item['taxTyCd'] ?? null, Tax::TAX_BANDS, true)) {
            throw new InvalidArgumentException('taxTyCd must be one of A, B, C, D, E');
        }
        return $this->request('POST', '/v2/etims/items', ['json' => [
            'sku' => $item['sku'],
            'itemNm' => $item['itemNm'],
            'itemClsCd' => $item['itemClsCd'],
            'taxTyCd' => $item['taxTyCd'],
            'unitPrice' => Decimal::normalize($item['unitPrice'], 'unitPrice'),
            'qty' => Decimal::normalize($item['qty'] ?? '1', 'qty'),
            'bcd' => $item['bcd'] ?? null,
            'pkgUnitCd' => $item['pkgUnitCd'] ?? 'NT',
            'qtyUnitCd' => $item['qtyUnitCd'] ?? 'U',
        ]]);
    }

    /** @return array<string, mixed> a page: content, totalElements, totalPages, number, size */
    public function listItems(?int $page = null, ?int $size = null): array
    {
        return $this->request('GET', '/v2/etims/items', ['query' => self::pageQuery($page, $size)]);
    }

    /**
     * Deactivate an item (useYn=N). It stays in history.
     *
     * @return array<string, mixed>
     */
    public function deactivateItem(string $sku): array
    {
        if ($sku === '') {
            throw new InvalidArgumentException('sku is required');
        }
        return $this->request('DELETE', '/v2/etims/items/' . rawurlencode($sku));
    }

    /**
     * Read taxpayer information; does not register a customer.
     *
     * @return array<string, mixed>
     */
    public function lookupCustomer(string $pin): array
    {
        self::checkPin($pin);
        return $this->request('GET', '/v2/etims/customers/lookup', ['query' => ['pin' => $pin]]);
    }

    /** @return array<string, mixed> */
    public function registerCustomer(string $pin, string $name): array
    {
        self::checkPin($pin);
        if ($name === '' || mb_strlen($name, 'UTF-8') > 60) {
            throw new InvalidArgumentException('name must be 1-60 characters');
        }
        return $this->request('POST', '/v2/etims/customers', ['json' => ['pin' => $pin, 'name' => $name]]);
    }

    // ---- KRA reference data -------------------------------------------------

    /** @return list<array{code: string, name: string}> */
    public function taxBands(): array
    {
        return $this->request('GET', '/v2/etims/reference/tax-bands', ['array' => true]);
    }

    /** @return list<array{code: string, name: string}> */
    public function paymentTypes(): array
    {
        return $this->request('GET', '/v2/etims/reference/payment-types', ['array' => true]);
    }

    /**
     * Search cached KRA item classification codes by code or name fragment.
     *
     * @return array<string, mixed>
     */
    public function searchCommodityCodes(?string $q = null, ?int $page = null, ?int $size = null): array
    {
        $query = self::pageQuery($page, $size);
        if ($q !== null && $q !== '') {
            $query['q'] = $q;
        }
        return $this->request('GET', '/v2/etims/reference/commodity-codes', ['query' => $query]);
    }

    // ---- Device, reports and diagnostics ------------------------------------

    /** @return array<string, mixed> */
    public function deviceStatus(): array
    {
        return $this->request('GET', '/v2/etims/device');
    }

    /** @return array<string, mixed> */
    public function deviceHealth(): array
    {
        return $this->request('GET', '/v2/etims/device/health');
    }

    /**
     * Interim totals for a date (YYYY-MM-DD; the server defaults to today). Safe at any time.
     *
     * @return array<string, mixed>
     */
    public function getXReport(?string $date = null): array
    {
        return $this->request('GET', '/v2/reports/daily-x', self::dateQuery($date));
    }

    /**
     * Close the fiscal day. Once per date: a second call raises ZReportAlreadyIssuedException.
     *
     * @return array<string, mixed>
     */
    public function getZReport(?string $date = null): array
    {
        try {
            return $this->request('POST', '/v2/reports/daily-z', self::dateQuery($date));
        } catch (ConflictException $e) {
            if ($e instanceof ZReportAlreadyIssuedException) {
                throw $e;
            }
            $z = new ZReportAlreadyIssuedException(
                'Z-Report already issued for date=' . ($date ?? 'today') . ': ' . $e->getMessage(),
                ['code' => $e->errorCode, 'body' => $e->body],
                $e
            );
            self::copyResponseFields($e, $z);
            $z->reportDate = $date;
            throw $z;
        }
    }

    /**
     * Safe metadata for one of your requests, by its X-Request-Id.
     *
     * @return array<string, mixed>
     */
    public function requestDiagnostics(string $requestId): array
    {
        if ($requestId === '') {
            throw new InvalidArgumentException('requestId is required');
        }
        return $this->request('GET', '/v2/etims/diagnostics/requests/' . rawurlencode($requestId));
    }

    // ---- Webhook operations -------------------------------------------------

    /** @return array<string, mixed> */
    public function sendTestWebhook(): array
    {
        return $this->request('POST', '/v2/etims/webhooks/test');
    }

    /** @return array<string, mixed> */
    public function webhookDeliveries(int $page = 0, int $size = 25): array
    {
        return $this->request('GET', '/v2/etims/webhooks/deliveries', ['query' => self::pageQuery($page, $size)]);
    }

    /** @return array<string, mixed> */
    public function retryWebhookDelivery(int $deliveryId): array
    {
        return $this->request('POST', '/v2/etims/webhooks/deliveries/' . self::positiveId($deliveryId, 'deliveryId') . '/retry');
    }

    /** @return array<string, mixed> */
    public function webhookSigningSecretStatus(): array
    {
        return $this->request('GET', '/v2/etims/webhooks/signing-secret');
    }

    /**
     * Issue a new signing secret. It is shown once: store it immediately. Never
     * sent with an Idempotency-Key, so the secret is never cached.
     *
     * @return array<string, mixed>
     */
    public function issueWebhookSigningSecret(): array
    {
        return $this->request('POST', '/v2/etims/webhooks/signing-secret');
    }

    // ---- Transport ----------------------------------------------------------

    /**
     * Escape hatch for routes not wrapped yet. Same error mapping and validation.
     *
     * @param array{json?: mixed, idempotencyKey?: string, query?: array<string, string>, array?: bool} $options
     * @return array<mixed>
     */
    public function request(string $method, string $path, array $options = []): array
    {
        $upper = strtoupper($method);
        $mutating = in_array($upper, self::MUTATING, true);
        $idempotencyKey = $options['idempotencyKey'] ?? null;
        $urlPath = '/' . ltrim($path, '/');
        $url = $this->baseUrl . $urlPath;
        if (($options['query'] ?? []) !== []) {
            $url .= '?' . http_build_query($options['query'], '', '&', PHP_QUERY_RFC3986);
        }

        $headers = [
            'Authorization' => 'Bearer ' . $this->apiKey,
            'Accept' => 'application/json',
            'User-Agent' => $this->userAgent,
            'X-TIaaS-Service' => 'Handshake',
        ];
        if ($idempotencyKey !== null) {
            $headers['Idempotency-Key'] = $idempotencyKey;
        }
        $body = null;
        if (array_key_exists('json', $options)) {
            $headers['Content-Type'] = 'application/json';
            $body = Payload::encode($options['json']);
        }

        try {
            $response = $this->transport->send($upper, $url, $headers, $body, $this->timeout);
        } catch (TransportException $e) {
            throw self::transportError($e, $mutating, $idempotencyKey);
        }

        $fields = self::errorFields($response);
        $metadata = [
            'httpStatus' => $response->status,
            'requestId' => $response->header('X-Request-Id') ?? self::stringOrNull($fields['body']['requestId'] ?? null),
            'environment' => $response->header('X-TaxID-Environment') ?? self::stringOrNull($fields['body']['environment'] ?? null),
            'retryAfter' => $response->header('Retry-After'),
        ];
        $this->lastMetadata = $metadata;
        $resultKind = null;
        foreach (self::RESULT_ROUTES as $pattern => $kind) {
            if (preg_match($pattern, $urlPath) === 1) {
                $resultKind = $kind;
                break;
            }
        }
        $ok = $response->status >= 200 && $response->status < 300;

        try {
            $parsed = self::parseBody($response, $fields, $mutating, $urlPath, $idempotencyKey, ($options['array'] ?? false) === true);
            if ($resultKind !== null) {
                $problem = ResultValidator::problem($resultKind, $parsed);
                if ($problem !== null) {
                    $message = "Malformed or incomplete fiscal outcome ({$problem}); retain the original identity and inspect its status before replay.";
                    throw $mutating
                        ? new AmbiguousStateException($message, ['idempotencyKey' => $idempotencyKey])
                        : new TaxIDException($message);
                }
            }
            return $parsed;
        } catch (TaxIDException $error) {
            $mapped = $error;
            if ($resultKind !== null && $ok && $mutating && !$mapped->ambiguous && $mapped->resultCd === null) {
                $mapped = new AmbiguousStateException(
                    'Unusable fiscal mutation response; inspect the original operation before replay.',
                    ['idempotencyKey' => $idempotencyKey],
                    $error
                );
            }
            $mapped->httpStatus = $metadata['httpStatus'];
            $mapped->requestId = $metadata['requestId'];
            $mapped->environment = $metadata['environment'];
            $mapped->retryAfter = $metadata['retryAfter'];
            $mapped->idempotencyKey = $idempotencyKey;
            if ($mapped->errorCode === null && $fields['code'] !== null && !$ok) {
                $mapped->errorCode = $fields['code'];
            }
            throw $mapped;
        }
    }

    // ---- Helpers ------------------------------------------------------------

    private static function env(string $name): ?string
    {
        $value = getenv($name);
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    private static function requireKey(string $key, string $method): void
    {
        if (trim($key) === '') {
            throw new InvalidArgumentException("{$method} requires a stable idempotency key (for example your invoice number).");
        }
        if (preg_match(self::IDEMPOTENCY_KEY, $key) !== 1) {
            throw new InvalidArgumentException('idempotencyKey must be 1-200 characters without control characters');
        }
    }

    private static function checkClientReference(string $value, string $field): void
    {
        if (preg_match(Invoice::CLIENT_REFERENCE_PATTERN, $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be 1-100 characters of letters, digits and . _ : / - (TaxID rejects others)");
        }
    }

    private static function checkPin(string $pin): void
    {
        if (preg_match(Invoice::KRA_PIN_PATTERN, $pin) !== 1) {
            throw new InvalidArgumentException('A valid KRA PIN is required (A000000000B).');
        }
    }

    private static function positiveId(int $value, string $field): int
    {
        if ($value < 1) {
            throw new InvalidArgumentException("{$field} must be a positive integer");
        }
        return $value;
    }

    /** @return array<string, string> */
    private static function pageQuery(?int $page, ?int $size): array
    {
        $query = [];
        if ($page !== null) {
            if ($page < 0) {
                throw new InvalidArgumentException('page must be a non-negative integer');
            }
            $query['page'] = (string) $page;
        }
        if ($size !== null) {
            if ($size < 1) {
                throw new InvalidArgumentException('size must be a positive integer');
            }
            $query['size'] = (string) $size;
        }
        return $query;
    }

    /** @return array{query?: array<string, string>} */
    private static function dateQuery(?string $date): array
    {
        if ($date === null) {
            return [];
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            throw new InvalidArgumentException('date must be YYYY-MM-DD');
        }
        return ['query' => ['date' => $date]];
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function copyResponseFields(TaxIDException $from, TaxIDException $to): void
    {
        $to->httpStatus = $from->httpStatus;
        $to->requestId = $from->requestId;
        $to->environment = $from->environment;
        $to->retryAfter = $from->retryAfter;
        $to->idempotencyKey = $from->idempotencyKey;
    }

    /** @return array{body: array<string, mixed>, message: string, code: ?string} */
    private static function errorFields(Response $response): array
    {
        $body = [];
        try {
            $parsed = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
            if (is_array($parsed) && ($parsed === [] || !array_is_list($parsed))) {
                $body = $parsed;
            }
        } catch (JsonException) {
            // non-JSON body: fall back to text
        }
        $message = null;
        foreach (['message', 'detail', 'error', 'title'] as $key) {
            if (is_string($body[$key] ?? null) && $body[$key] !== '') {
                $message = $body[$key];
                break;
            }
        }
        if ($message === null) {
            $snippet = mb_substr($response->body, 0, 200, 'UTF-8');
            $message = $snippet !== '' ? $snippet : "HTTP {$response->status}";
        }
        $raw = $body['code'] ?? $body['errorCode'] ?? null;
        return ['body' => $body, 'message' => $message, 'code' => $raw === null ? null : (string) $raw];
    }

    private static function transportError(TransportException $cause, bool $mutating, ?string $idempotencyKey): TaxIDException
    {
        if ($cause->requestNotSent) {
            return new ServiceUnavailableException(
                'TaxID unreachable (' . $cause->getMessage() . '); the request was not sent.',
                ['retryable' => true, 'idempotencyKey' => $idempotencyKey],
                $cause
            );
        }
        if ($mutating) {
            $error = new AmbiguousStateException(AmbiguousStateException::DEFAULT_MESSAGE, ['idempotencyKey' => $idempotencyKey], $cause);
            $error->requiresReconciliation = true;
            return $error;
        }
        return new ServiceUnavailableException(
            'TaxID request failed before a response was received.',
            ['idempotencyKey' => $idempotencyKey],
            $cause
        );
    }

    /** @param array{body: array<string, mixed>, message: string, code: ?string} $fields */
    private static function raise503(array $fields, bool $mutating, ?string $idempotencyKey): never
    {
        ['body' => $body, 'message' => $message, 'code' => $code] = $fields;
        $opts = ['code' => $code, 'idempotencyKey' => $idempotencyKey, 'body' => $body];
        if (array_key_exists('oscu_code', $body)) {
            $error = new OSCUUnavailableException(
                $message !== '' ? $message : 'OSCU Temporarily Unavailable (code ' . $body['oscu_code'] . ')',
                ['ambiguous' => $mutating, 'resultCd' => (string) $body['oscu_code']] + $opts
            );
            $error->oscuCode = (string) $body['oscu_code'];
        } elseif ($code === 'KRA_CONNECTIVITY_TIMEOUT') {
            $error = new KRAConnectivityTimeoutException(
                'KRA connectivity timeout: the VSCU 24-hour offline ceiling was reached; sales are suspended until it syncs.',
                $opts
            );
        } elseif ($code === 'WORKER_STOPPING') {
            $error = new WorkerStoppingException("TaxID fiscal worker is stopping (HTTP 503): {$message}", ['retryable' => true] + $opts);
        } elseif ($code === 'SALES_NOT_ACCEPTED') {
            $error = new SalesNotAcceptedException(
                "TaxID process does not accept sales; nothing was stored or sent (HTTP 503): {$message} Point baseUrl at the TaxID API origin.",
                $opts
            );
        } else {
            $detail = $code !== null ? " [{$code}]" : '';
            $text = "TaxID service unavailable (HTTP 503){$detail}: {$message}";
            $error = $mutating
                ? new AmbiguousStateException("{$text} The original may have been applied; inspect it before any replay.", $opts)
                : new ServiceUnavailableException($text, $opts);
        }
        if (isset($body['vscu_code'])) {
            $error->vscuCode = (string) $body['vscu_code'];
        }
        $error->requiresReconciliation = $mutating && !$error->retryable && !$error instanceof SalesNotAcceptedException;
        throw $error;
    }

    /**
     * @param array{body: array<string, mixed>, message: string, code: ?string} $fields
     * @return array<mixed>
     */
    private static function parseBody(Response $response, array $fields, bool $mutating, string $path, ?string $idempotencyKey, bool $array): array
    {
        $status = $response->status;
        ['body' => $body, 'message' => $message, 'code' => $code] = $fields;
        $opts = ['code' => $code, 'idempotencyKey' => $idempotencyKey, 'body' => $body];
        $tag = static fn (?string $c): string => $c !== null ? " [{$c}]" : '';

        if ($status === 503) {
            self::raise503($fields, $mutating, $idempotencyKey);
        }
        if ($status >= 400) {
            switch ($status) {
                case 409:
                    if ($code === null && is_string($body['error'] ?? null) && preg_match(self::MACHINE_CODE, $body['error']) === 1) {
                        $code = $body['error'];
                        $opts['code'] = $code;
                    }
                    $msg = "Conflict (HTTP 409){$tag($code)}: {$message}";
                    if ($code !== null && in_array($code, self::UNRESOLVED_IDEMPOTENCY, true)) {
                        $class = self::unresolvedClass($path);
                        throw new $class("{$msg} Retain the original idempotency key and look up the original operation; do not resubmit under a new key.", $opts);
                    }
                    if (str_contains($path, '/credit-note')) {
                        $e = new CreditNoteConflictException($msg, $opts);
                        $e->existingCreditNoteId = is_int($body['existingCreditNoteId'] ?? null) ? $body['existingCreditNoteId'] : null;
                        $e->existingCuInvoiceNo = self::stringOrNull($body['existingCuInvoiceNo'] ?? null);
                        throw $e;
                    }
                    throw new ConflictException($msg, $opts);
                case 425:
                    $class = self::unresolvedClass($path);
                    throw new $class("Request with this idempotency key is still in flight (HTTP 425): {$message} Retain the original key and inspect its status before considering replay.", $opts);
                case 422:
                    if ($code === 'IDEMPOTENCY_KEY_REUSED' || $code === 'FISCAL_IDENTITY_CONFLICT') {
                        throw new ConflictException($message, $opts);
                    }
                    if ($code === 'CREDIT_NOTE_EXCEEDS_ORIGINAL' || $code === 'CREDIT_NOTE_QUANTITY_EXCEEDS_ORIGINAL') {
                        $e = new CreditNoteExceedsOriginalException($message, $opts);
                        $asDecimal = static fn ($v): ?string => $v === null ? null : (string) $v;
                        $e->remaining = $asDecimal($body['remaining'] ?? null);
                        $e->alreadyReversed = $asDecimal($body['alreadyReversed'] ?? null);
                        $e->originalItemSeq = is_int($body['originalItemSeq'] ?? null) ? $body['originalItemSeq'] : null;
                        $e->remainingQuantity = $asDecimal($body['remainingQuantity'] ?? null);
                        throw $e;
                    }
                    if (preg_match(self::STOCK_PATH, $path) === 1 && ($body['status'] ?? null) === 'REJECTED' && is_string($body['operationKey'] ?? null)) {
                        $e = new StockRejectedException(
                            'The control unit rejected this stock operation (HTTP 422); correct it and submit a new operation.',
                            ['code' => 'REJECTED'] + $opts
                        );
                        $e->result = $body;
                        throw $e;
                    }
                    if (array_key_exists('vscu_code', $body) || array_key_exists('oscu_code', $body)) {
                        $e = new TaxIDException(
                            "Control unit rejected the request (HTTP 422): {$message}",
                            ['resultCd' => (string) ($body['vscu_code'] ?? $body['oscu_code'])] + $opts
                        );
                        if (array_key_exists('vscu_code', $body)) {
                            $e->vscuCode = (string) $body['vscu_code'];
                        }
                        throw $e;
                    }
                    break;
                case 401:
                    throw new AuthenticationException("Authentication failed (HTTP 401){$tag($code)}: {$message}. Verify the API key is set and active.", $opts);
                case 403:
                    if ($code === 'WORKER_DEFERRED') {
                        throw new WorkerDeferredException("TaxID fiscal worker deferred the request (HTTP 403): {$message}", ['retryable' => true] + $opts);
                    }
                    throw new AuthorizationException("Authorization denied (HTTP 403){$tag($code)}: {$message}", $opts);
                case 404:
                    $e = new NotFoundException("Resource not found (HTTP 404){$tag($code)}: {$message}", $opts);
                    $e->taxidNotFound = ($body['status'] ?? null) === 'ERROR' && ($body['code'] ?? null) === 'NOT_FOUND' && is_string($body['message'] ?? null);
                    throw $e;
                case 429:
                    throw new RateLimitException("Rate limited (HTTP 429){$tag($code)}: {$message}", $opts);
                case 500:
                case 502:
                case 504:
                    if ($mutating) {
                        throw new AmbiguousStateException(AmbiguousStateException::DEFAULT_MESSAGE, $opts);
                    }
                    throw new ServiceUnavailableException("TaxID unavailable (HTTP {$status}).", $opts);
            }
            throw new TaxIDException("TaxID returned HTTP {$status}{$tag($code)}: {$message}", $opts);
        }

        if ($status === 204 || $status === 205) {
            return [];
        }
        try {
            $data = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        } catch (JsonException $e) {
            if ($mutating) {
                throw new AmbiguousStateException('Unreadable mutation response; inspect the original operation before retrying.', ['idempotencyKey' => $idempotencyKey], $e);
            }
            throw new TaxIDException("Non-JSON response from TaxID [{$status}]: " . mb_substr($response->body, 0, 200, 'UTF-8'));
        }
        if ($array && is_array($data) && array_is_list($data)) {
            return $data;
        }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) {
            throw new TaxIDException('Unexpected response format: expected JSON object, got ' . (is_array($data) ? 'array' : get_debug_type($data)));
        }
        self::raiseForResultCode($data, $status, $mutating, $idempotencyKey);
        return $data;
    }

    /** @param array<string, mixed> $body */
    private static function raiseForResultCode(array $body, int $status, bool $mutating, ?string $idempotencyKey): void
    {
        if (!array_key_exists('resultCd', $body)) {
            return;
        }
        $resultCd = trim((string) $body['resultCd']);
        if (in_array($resultCd, self::KRA_SUCCESS_CODES, true)) {
            return;
        }
        $resultMsg = is_string($body['resultMsg'] ?? null) ? $body['resultMsg'] : 'Unknown KRA error';
        $opts = ['resultCd' => $resultCd, 'idempotencyKey' => $idempotencyKey, 'body' => $body];
        if (isset(self::KRA_ERRORS[$resultCd])) {
            [$class, $label] = self::KRA_ERRORS[$resultCd];
            $error = new $class("{$label}: {$resultMsg}", $opts);
        } else {
            $error = new KRAResultException("KRA Error [{$resultCd}]: {$resultMsg}", $opts);
        }
        $error->resultCd = $resultCd;
        $error->httpStatus = $status;
        $error->requiresReconciliation = $mutating;
        throw $error;
    }

    /** @return class-string<IdempotentOutcomeUnresolvedException> */
    private static function unresolvedClass(string $path): string
    {
        return preg_match(self::CREDIT_NOTE_PATH, $path) === 1
            ? CreditNoteOutcomeUnresolvedException::class
            : IdempotentOutcomeUnresolvedException::class;
    }
}
