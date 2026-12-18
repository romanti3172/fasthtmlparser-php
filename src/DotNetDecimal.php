<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * @internal Numbers parsed into a .NET decimal (96-bit integer and a scale of 0 to 28) and written as
 * decimal.ToString(CultureInfo.InvariantCulture) writes them, so that "1.50" stays "1.50" and the rounding of long
 * numbers is that of .NET. The 96-bit integer is kept as a string of digits: no extension is needed.
 */
final class DotNetDecimal
{
    /** the largest 96-bit integer that can still be multiplied by 10: 0x19999999_99999999_99999999 */
    private const MAX_DIV_10 = '7922816251426433759354395033';
    private const MAX_PLUS_1 = '79228162514264337593543950336';
    /** what the integer becomes when rounding makes it overflow: 0x19999999_99999999_9999999A, with the scale one less */
    private const OVERFLOW_ROUNDED = '7922816251426433759354395034';
    /** NumberBuffer of a decimal: 29 digits, one to round with, and the terminator */
    private const MAX_DIGITS = 30;

    private function __construct()
    {
    }

    /**
     * A JSON number (valid JSON syntax) as JsonElement.TryGetDecimal reads it (Utf8Parser); null when it does not fit.
     */
    public static function fromJson(string $text): ?string
    {
        if (preg_match('/^(-?)([0-9]+)(?:\.([0-9]+))?(?:[eE]([+-]?)([0-9]+))?$/', $text, $m) !== 1) {
            return null;
        }
        $negative = $m[1] === '-';
        $int = $m[2];
        $fraction = $m[3] ?? '';

        $int = ltrim($int, '0'); // leading zeros are thrown away and not counted
        $tail = false;
        // every digit from the first one after the leading zeros counts towards the buffer; past it, whether one is not 0
        $all = $int . $fraction;
        $length = strlen($all);
        for ($k = self::MAX_DIGITS - 1; $k < $length; $k++) {
            if ($all[$k] !== '0') {
                $tail = true;
                break;
            }
        }
        $digits = substr($int, 0, self::MAX_DIGITS);
        $scale = strlen($int);
        if ($fraction !== '') {
            $from = 0;
            if ($digits === '') {
                // nothing copied yet: the zeros after the point are leading ones too
                $from = strspn($fraction, '0');
                $scale -= $from;
            }
            $digits .= substr($fraction, $from, self::MAX_DIGITS - strlen($digits));
        }

        if (isset($m[5]) && $m[5] !== '') {
            $exponent = ltrim($m[5], '0');
            $exponent = strlen($exponent) > 10 ? 4294967295 : min((int) $exponent, 4294967295);
            if ($m[4] === '-') {
                $scale = $scale < -2147483648 + $exponent ? -2147483648 : $scale - $exponent;
            } else {
                if ($scale > 2147483647 - $exponent) {
                    return null;
                }
                $scale += $exponent;
            }
        }
        return self::toDecimal($digits, $scale, $negative, $tail);
    }

    /**
     * Text as decimal.TryParse(text, NumberStyles.AllowLeadingSign | NumberStyles.AllowDecimalPoint,
     * CultureInfo.InvariantCulture) reads it; null when it cannot. Only an optional sign, digits and one point.
     */
    public static function parse(string $text): ?string
    {
        if (preg_match('/^([+-]?)([0-9]*)(?:\.([0-9]*))?$/', $text, $m) !== 1 || ($m[2] === '' && ($m[3] ?? '') === '')) {
            return null;
        }
        $negative = $m[1] === '-';
        $digits = '';
        $scale = 0;
        $tail = false;
        $nonZero = false;
        $count = 0;
        foreach ([$m[2], $m[3] ?? ''] as $part => $run) {
            $length = strlen($run);
            for ($k = 0; $k < $length; $k++) {
                $ch = $run[$k];
                if ($ch !== '0' || $nonZero) {
                    if ($count < self::MAX_DIGITS) {
                        $digits .= $ch;
                    } elseif ($ch !== '0') {
                        $tail = true;
                    }
                    if ($part === 0) {
                        $scale++;
                    }
                    $count++;
                    $nonZero = true;
                } elseif ($part === 1) {
                    $scale--;
                }
            }
        }
        return self::toDecimal($digits, $scale, $negative, $tail);
    }

    /**
     * Number.TryNumberToDecimal: the digits (no leading zero), the place of the point ($scale digits before it) and
     * whether digits past the buffer were not 0, as the decimal's text; null when it does not fit.
     */
    private static function toDecimal(string $digits, int $e, bool $negative, bool $tail): ?string
    {
        if ($digits === '') {
            return self::format('', max(0, min(28, -$e)), false);
        }
        if ($e > 29) {
            return null;
        }
        $n = strlen($digits);
        $p = 0;
        $c = $digits[0];
        $value = '';
        while (($e > 0 || ($c !== '' && $e > -28)) && self::fits($value, $c)) {
            $value .= $c === '' ? '0' : $c;
            if ($value === '0') {
                $value = '';
            }
            if ($c !== '') {
                $p++;
                $c = $p < $n ? $digits[$p] : '';
            }
            $e--;
        }
        if ($c !== '' && $c >= '5') {
            $round = true;
            if ($c === '5' && ($value === '' || ((int) $value[-1]) % 2 === 0)) {
                // exactly half, and the integer is even: no rounding when nothing but zeros follows
                $zeros = !$tail;
                for ($q = $p + 1; $q < $n && $zeros; $q++) {
                    $zeros = $digits[$q] === '0';
                }
                $round = !$zeros;
            }
            if ($round) {
                $value = self::increment($value);
                if ($value === self::MAX_PLUS_1) {
                    $value = self::OVERFLOW_ROUNDED;
                    $e++;
                }
            }
        }
        if ($e > 0) {
            return null;
        }
        if ($e <= -29) {
            return self::format('', 28, false);
        }
        return self::format($value, -$e, $negative);
    }

    /** Whether value * 10 + digit still fits in 96 bits, as .NET checks it. */
    private static function fits(string $value, string $c): bool
    {
        $length = strlen($value);
        $max = strlen(self::MAX_DIV_10);
        if ($length !== $max) {
            return $length < $max;
        }
        $cmp = strcmp($value, self::MAX_DIV_10);
        return $cmp < 0 || ($cmp === 0 && ($c === '' || $c <= '5'));
    }

    private static function increment(string $value): string
    {
        $i = strlen($value) - 1;
        while ($i >= 0 && $value[$i] === '9') {
            $value[$i] = '0';
            $i--;
        }
        if ($i < 0) {
            return '1' . $value;
        }
        $value[$i] = (string) ((int) $value[$i] + 1);
        return $value;
    }

    /** The integer with the scale as decimal.ToString() writes it: "-0" is "0". */
    private static function format(string $value, int $scale, bool $negative): string
    {
        $value = ltrim($value, '0');
        $sign = $negative && $value !== '' ? '-' : '';
        if ($scale === 0) {
            return $sign . ($value === '' ? '0' : $value);
        }
        $value = str_pad($value, $scale + 1, '0', STR_PAD_LEFT);
        return $sign . substr($value, 0, -$scale) . '.' . substr($value, -$scale);
    }
}
