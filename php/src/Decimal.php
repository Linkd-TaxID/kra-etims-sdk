<?php

declare(strict_types=1);

namespace TaxID\Etims;

use InvalidArgumentException;

/**
 * Exact decimal arithmetic in pure PHP (no bcmath or gmp), matching the
 * Python SDK's Decimal and the TypeScript SDK's big.js setup: division to
 * 40 places, ROUND_HALF_UP, written scale kept ("1.50" stays "1.50").
 *
 * Values are immutable: an unsigned digit string, a sign and a scale.
 */
final class Decimal
{
    public const DIVISION_PLACES = 40;

    private const PLAIN = '/^-?(\d+\.?\d*|\.\d+)$/';

    private function __construct(
        private readonly bool $negative,
        /** Unsigned integer digits without leading zeros ("0" for zero). */
        private readonly string $digits,
        private readonly int $scale,
    ) {
    }

    /**
     * Normalise a decimal the way Python's str(Decimal(str(x))) does for plain
     * notation. Integers are accepted; floats never are, because a binary float
     * cannot carry an exact amount.
     */
    public static function normalize(string|int $value, string $field = 'value'): string
    {
        if (is_int($value)) {
            return (string) $value;
        }
        $raw = trim($value);
        if (preg_match(self::PLAIN, $raw) !== 1) {
            throw new InvalidArgumentException("{$field}: '{$raw}' is not a plain decimal");
        }
        $negative = str_starts_with($raw, '-');
        $unsigned = $negative ? substr($raw, 1) : $raw;
        $parts = explode('.', $unsigned, 2);
        $int = ltrim($parts[0], '0');
        $int = $int === '' ? '0' : $int;
        $frac = $parts[1] ?? '';
        return ($negative ? '-' : '') . ($frac !== '' ? "{$int}.{$frac}" : $int);
    }

    public static function of(string|int|self $value, string $field = 'value'): self
    {
        if ($value instanceof self) {
            return $value;
        }
        $text = self::normalize($value, $field);
        $negative = str_starts_with($text, '-');
        $unsigned = $negative ? substr($text, 1) : $text;
        $parts = explode('.', $unsigned, 2);
        $frac = $parts[1] ?? '';
        $digits = self::strip($parts[0] . $frac);
        return new self($negative && $digits !== '0', $digits, strlen($frac));
    }

    public function plus(string|int|self $other): self
    {
        $o = self::of($other);
        $scale = max($this->scale, $o->scale);
        $a = $this->scaledDigits($scale);
        $b = $o->scaledDigits($scale);
        if ($this->negative === $o->negative) {
            return self::make($this->negative, self::addDigits($a, $b), $scale);
        }
        $cmp = self::compareDigits($a, $b);
        if ($cmp === 0) {
            return self::make(false, '0', $scale);
        }
        return $cmp > 0
            ? self::make($this->negative, self::subDigits($a, $b), $scale)
            : self::make($o->negative, self::subDigits($b, $a), $scale);
    }

    public function minus(string|int|self $other): self
    {
        $o = self::of($other);
        return $this->plus(new self(!$o->negative && $o->digits !== '0', $o->digits, $o->scale));
    }

    public function times(string|int|self $other): self
    {
        $o = self::of($other);
        return self::make($this->negative !== $o->negative, self::mulDigits($this->digits, $o->digits), $this->scale + $o->scale);
    }

    /** Quotient rounded ROUND_HALF_UP to DIVISION_PLACES, as big.js with DP=40, RM=1. */
    public function div(string|int|self $other): self
    {
        $o = self::of($other);
        if ($o->digits === '0') {
            throw new InvalidArgumentException('Division by zero');
        }
        $places = self::DIVISION_PLACES;
        // |a|/|b| = A·10^-sa / (B·10^-sb); truncated quotient with one extra digit.
        $shift = $o->scale - $this->scale + $places + 1;
        $numerator = $this->digits;
        $denominator = $o->digits;
        if ($shift >= 0) {
            $numerator .= str_repeat('0', $shift);
        } else {
            $denominator .= str_repeat('0', -$shift);
        }
        [$quotient] = self::divDigits($numerator, $denominator);
        $rounded = self::roundLastDigitHalfUp($quotient);
        return self::make($this->negative !== $o->negative, $rounded, $places);
    }

    /** Round to $places, ROUND_HALF_UP (away from zero on a tie, as Python and big.js RM=1). */
    public function round(int $places): self
    {
        if ($places >= $this->scale) {
            return self::make($this->negative, $this->digits . str_repeat('0', $places - $this->scale), $places);
        }
        $drop = $this->scale - $places;
        $padded = str_pad($this->digits, $drop + 1, '0', STR_PAD_LEFT);
        $keep = substr($padded, 0, -$drop);
        $first = (int) $padded[strlen($padded) - $drop];
        if ($first >= 5) {
            $keep = self::addDigits($keep, '1');
        }
        return self::make($this->negative, self::strip($keep), $places);
    }

    /** Round toward zero to $places (used to test "at most N places"). */
    public function truncate(int $places): self
    {
        if ($places >= $this->scale) {
            return $this;
        }
        $drop = $this->scale - $places;
        $padded = str_pad($this->digits, $drop + 1, '0', STR_PAD_LEFT);
        return self::make($this->negative, self::strip(substr($padded, 0, -$drop)), $places);
    }

    /** Fixed notation with exactly $places decimals, ROUND_HALF_UP. */
    public function toFixed(int $places): string
    {
        return $this->round($places)->toString();
    }

    public function toString(): string
    {
        $digits = str_pad($this->digits, $this->scale + 1, '0', STR_PAD_LEFT);
        $text = $this->scale > 0
            ? substr($digits, 0, -$this->scale) . '.' . substr($digits, -$this->scale)
            : $digits;
        return ($this->negative ? '-' : '') . $text;
    }

    public function __toString(): string
    {
        return $this->toString();
    }

    public function compare(string|int|self $other): int
    {
        $o = self::of($other);
        if ($this->isZero() && $o->isZero()) {
            return 0;
        }
        if ($this->negative !== $o->negative) {
            return $this->negative ? -1 : 1;
        }
        $scale = max($this->scale, $o->scale);
        $cmp = self::compareDigits($this->scaledDigits($scale), $o->scaledDigits($scale));
        return $this->negative ? -$cmp : $cmp;
    }

    public function equals(string|int|self $other): bool
    {
        return $this->compare($other) === 0;
    }

    public function isZero(): bool
    {
        return $this->digits === '0';
    }

    public function isNegative(): bool
    {
        return $this->negative;
    }

    // ---- unsigned digit-string arithmetic ------------------------------------

    private static function make(bool $negative, string $digits, int $scale): self
    {
        $digits = self::strip($digits);
        return new self($negative && $digits !== '0', $digits, $scale);
    }

    private function scaledDigits(int $scale): string
    {
        return $this->digits === '0' ? '0' : $this->digits . str_repeat('0', $scale - $this->scale);
    }

    private static function strip(string $digits): string
    {
        $stripped = ltrim($digits, '0');
        return $stripped === '' ? '0' : $stripped;
    }

    private static function compareDigits(string $a, string $b): int
    {
        $a = self::strip($a);
        $b = self::strip($b);
        if (strlen($a) !== strlen($b)) {
            return strlen($a) <=> strlen($b);
        }
        return strcmp($a, $b) <=> 0;
    }

    private static function addDigits(string $a, string $b): string
    {
        $result = '';
        $carry = 0;
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0 || $j >= 0 || $carry; $i--, $j--) {
            $sum = ($i >= 0 ? (int) $a[$i] : 0) + ($j >= 0 ? (int) $b[$j] : 0) + $carry;
            $result = (string) ($sum % 10) . $result;
            $carry = intdiv($sum, 10);
        }
        return self::strip($result);
    }

    /** $a - $b for $a >= $b. */
    private static function subDigits(string $a, string $b): string
    {
        $result = '';
        $borrow = 0;
        for ($i = strlen($a) - 1, $j = strlen($b) - 1; $i >= 0; $i--, $j--) {
            $diff = (int) $a[$i] - ($j >= 0 ? (int) $b[$j] : 0) - $borrow;
            $borrow = $diff < 0 ? 1 : 0;
            $result = (string) ($diff + 10 * $borrow) . $result;
        }
        return self::strip($result);
    }

    private static function mulDigits(string $a, string $b): string
    {
        if ($a === '0' || $b === '0') {
            return '0';
        }
        // Base 10^4 limbs keep every partial product well inside a 64-bit int.
        $la = self::limbs($a);
        $lb = self::limbs($b);
        $out = array_fill(0, count($la) + count($lb), 0);
        foreach ($la as $i => $x) {
            $carry = 0;
            foreach ($lb as $j => $y) {
                $cur = $out[$i + $j] + $x * $y + $carry;
                $out[$i + $j] = $cur % 10000;
                $carry = intdiv($cur, 10000);
            }
            $k = $i + count($lb);
            while ($carry > 0) {
                $cur = $out[$k] + $carry;
                $out[$k] = $cur % 10000;
                $carry = intdiv($cur, 10000);
                $k++;
            }
        }
        $text = '';
        for ($i = count($out) - 1; $i >= 0; $i--) {
            $text .= str_pad((string) $out[$i], 4, '0', STR_PAD_LEFT);
        }
        return self::strip($text);
    }

    /** @return list<int> little-endian base-10^4 limbs */
    private static function limbs(string $digits): array
    {
        $limbs = [];
        for ($end = strlen($digits); $end > 0; $end -= 4) {
            $limbs[] = (int) substr($digits, max(0, $end - 4), min(4, $end));
        }
        return $limbs;
    }

    /**
     * Long division of non-negative digit strings.
     *
     * @return array{0: string, 1: string} quotient and remainder
     */
    private static function divDigits(string $numerator, string $denominator): array
    {
        $quotient = '';
        $remainder = '0';
        $length = strlen($numerator);
        for ($i = 0; $i < $length; $i++) {
            $remainder = self::strip($remainder . $numerator[$i]);
            $digit = 0;
            while (self::compareDigits($remainder, $denominator) >= 0) {
                $remainder = self::subDigits($remainder, $denominator);
                $digit++;
            }
            $quotient .= (string) $digit;
        }
        return [self::strip($quotient), $remainder];
    }

    /** Drop the last digit, rounding half up on it. */
    private static function roundLastDigitHalfUp(string $digits): string
    {
        if (strlen($digits) === 1) {
            return (int) $digits >= 5 ? '1' : '0';
        }
        $keep = substr($digits, 0, -1);
        return (int) substr($digits, -1) >= 5 ? self::addDigits($keep, '1') : self::strip($keep);
    }
}
