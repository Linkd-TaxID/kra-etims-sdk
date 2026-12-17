<?php

declare(strict_types=1);

namespace TaxID\Etims\Tests;

use TaxID\Etims\Http\Response;
use TaxID\Etims\Http\Transport;

/** Records requests and answers with a handler. */
final class FakeTransport implements Transport
{
    /** @var list<array{method: string, url: string, headers: array<string, string>, body: ?string}> */
    public array $calls = [];

    /** @param callable(array{method: string, url: string, headers: array<string, string>, body: ?string}): Response $handler */
    public function __construct(private $handler)
    {
    }

    public function send(string $method, string $url, array $headers, ?string $body, float $timeoutSeconds): Response
    {
        $call = ['method' => $method, 'url' => $url, 'headers' => $headers, 'body' => $body];
        $this->calls[] = $call;
        return ($this->handler)($call);
    }

    /** @param array<mixed>|string $body */
    public static function json(int $status, array|string $body, array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], is_string($body) ? $body : json_encode($body));
    }
}
