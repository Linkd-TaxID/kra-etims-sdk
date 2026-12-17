<?php

declare(strict_types=1);

namespace TaxID\Etims\Tests;

use RuntimeException;
use Throwable;

final class AssertionFailed extends RuntimeException
{
}

final class Assert
{
    public static function same(mixed $expected, mixed $actual, string $message = ''): void
    {
        if ($expected !== $actual) {
            self::fail(($message !== '' ? "{$message}: " : '') . 'expected ' . self::show($expected) . ', got ' . self::show($actual));
        }
    }

    public static function true(bool $condition, string $message = 'expected true'): void
    {
        if (!$condition) {
            self::fail($message);
        }
    }

    /**
     * @template T of Throwable
     * @param class-string<T> $class
     * @return T
     */
    public static function throws(string $class, callable $fn, string $messagePattern = ''): Throwable
    {
        try {
            $fn();
        } catch (Throwable $e) {
            if (!$e instanceof $class) {
                self::fail("expected {$class}, got " . get_class($e) . ': ' . $e->getMessage());
            }
            if ($messagePattern !== '' && preg_match($messagePattern, $e->getMessage()) !== 1) {
                self::fail("message '{$e->getMessage()}' does not match {$messagePattern}");
            }
            return $e;
        }
        self::fail("expected {$class}, nothing was thrown");
    }

    private static function show(mixed $value): string
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return $json === false ? var_export($value, true) : $json;
    }

    private static function fail(string $message): never
    {
        // Report the test's line, not this helper's.
        foreach (debug_backtrace() as $frame) {
            if (isset($frame['file']) && $frame['file'] !== __FILE__) {
                $message .= ' (' . basename($frame['file']) . ':' . $frame['line'] . ')';
                break;
            }
        }
        throw new AssertionFailed($message);
    }
}
