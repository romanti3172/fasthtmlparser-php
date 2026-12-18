<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * @internal A JSON reader that accepts what System.Text.Json's Utf8JsonReader accepts with the options of the .NET
 * JSON-LD reader: trailing commas, comments skipped (a U+2028 or U+2029 in a // comment is an error, as there), at
 * most 64 levels, several values one after another. Objects keep the order of their properties and a property
 * written twice (JsonObject), numbers keep their text (JsonNumber). json_decode does neither.
 *
 * The input is valid UTF-8 (the caller scrubs it). Strings are decoded; an escaped surrogate without its pair
 * becomes U+FFFD.
 */
final class Json
{
    private const SPACE = " \t\n\r";
    /** what ends the plain run of a string: the quote, a backslash, a control char */
    private const STRING_STOP = "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
        . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F";
    private const NUMBER = '/\G-?(?:0|[1-9][0-9]*)(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?/';
    /** what may follow a number (Utf8JsonReader's delimiters) */
    private const AFTER_NUMBER = ",}] \n\r\t/";

    private int $i = 0;
    private int $n;
    private int $depth = 0;

    private function __construct(private readonly string $s, private readonly int $maxDepth)
    {
        $this->n = strlen($s);
    }

    /**
     * Reads the values of $s, one after another, into $values. On a mistake the values read before it stay in
     * $values, $error gets the message and the result is false.
     *
     * @param list<mixed> $values
     */
    public static function readAll(string $s, array &$values, ?string &$error, int $maxDepth = 64): bool
    {
        $reader = new self($s, $maxDepth);
        try {
            $reader->skip();
            while ($reader->i < $reader->n) {
                $values[] = $reader->value();
                $reader->skip();
            }
            $error = null;
            return true;
        } catch (\UnexpectedValueException $e) {
            $error = $e->getMessage();
            return false;
        }
    }

    /**
     * The one value of $s (several values or a mistake throw \UnexpectedValueException).
     */
    public static function parse(string $s, int $maxDepth = 64): mixed
    {
        $values = [];
        if (!self::readAll($s, $values, $error, $maxDepth)) {
            throw new \UnexpectedValueException($error);
        }
        if (count($values) !== 1) {
            throw new \UnexpectedValueException('Expected one JSON value, found ' . count($values));
        }
        return $values[0];
    }

    /** A value as JSON: no spaces, numbers as written, strings with their non-ASCII chars and slashes as they are. */
    public static function write(mixed $value): string
    {
        if ($value instanceof JsonObject) {
            $out = '';
            foreach ($value->names as $k => $name) {
                $out .= ($k === 0 ? '' : ',') . self::quote($name) . ':' . self::write($value->values[$k]);
            }
            return '{' . $out . '}';
        }
        if (is_array($value)) {
            $out = '';
            foreach ($value as $k => $item) {
                $out .= ($k === 0 ? '' : ',') . self::write($item);
            }
            return '[' . $out . ']';
        }
        return match (true) {
            is_string($value) => self::quote($value),
            $value instanceof JsonNumber => $value->text,
            $value === true => 'true',
            $value === false => 'false',
            $value === null => 'null',
            is_int($value), is_float($value) => json_encode($value),
            default => throw new \InvalidArgumentException('Not a JSON value: ' . get_debug_type($value)),
        };
    }

    private static function quote(string $s): string
    {
        return json_encode($s, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    }

    private function fail(string $message): never
    {
        throw new \UnexpectedValueException($message . ' at byte ' . $this->i . '.');
    }

    private function unexpected(string $what): never
    {
        if ($this->i >= $this->n) {
            $this->fail('Unexpected end of data, expected ' . $what);
        }
        $this->fail("'" . $this->s[$this->i] . "' is invalid, expected " . $what);
    }

    /** Skips whitespace and comments. */
    private function skip(): void
    {
        $s = $this->s;
        while (true) {
            $this->i += strspn($s, self::SPACE, $this->i);
            if ($this->i >= $this->n || $s[$this->i] !== '/') {
                return;
            }
            $next = $this->i + 1 < $this->n ? $s[$this->i + 1] : '';
            if ($next === '*') {
                $end = strpos($s, '*/', $this->i + 2);
                if ($end === false) {
                    $this->fail('Expected end of comment');
                }
                $this->i = $end + 2;
            } elseif ($next === '/') {
                // to the end of the line; a line or paragraph separator (U+2028, U+2029) is an error there
                $j = $this->i + 2;
                while (true) {
                    $j += strcspn($s, "\n\r\xE2", $j);
                    if ($j >= $this->n || $s[$j] !== "\xE2") {
                        break;
                    }
                    if ($j + 2 < $this->n && $s[$j + 1] === "\x80" && ($s[$j + 2] === "\xA8" || $s[$j + 2] === "\xA9")) {
                        $this->i = $j;
                        $this->fail('Found a line or paragraph separator in a comment');
                    }
                    $j++;
                }
                $this->i = $j;
            } else {
                $this->fail("'/' is invalid, expected a comment");
            }
        }
    }

    private function value(): mixed
    {
        $s = $this->s;
        $c = $s[$this->i];
        switch ($c) {
            case '{':
                return $this->object();
            case '[':
                return $this->array();
            case '"':
                $this->i++;
                return $this->string();
            case 't':
                return $this->literal('true', true);
            case 'f':
                return $this->literal('false', false);
            case 'n':
                return $this->literal('null', null);
        }
        if ($c === '-' || ($c >= '0' && $c <= '9')) {
            if (preg_match(self::NUMBER, $s, $m, 0, $this->i) !== 1) {
                $this->i++;
                $this->unexpected('a digit');
            }
            $this->i += strlen($m[0]);
            if ($this->i < $this->n && !str_contains(self::AFTER_NUMBER, $s[$this->i])) {
                $this->unexpected('the end of the number');
            }
            return new JsonNumber($m[0]);
        }
        $this->unexpected('a value');
    }

    private function literal(string $word, ?bool $value): ?bool
    {
        if (substr_compare($this->s, $word, $this->i, strlen($word)) !== 0) {
            $this->fail("'" . $this->s[$this->i] . "' starts no valid literal, expected '$word'");
        }
        $this->i += strlen($word);
        return $value;
    }

    private function open(): void
    {
        if ($this->depth >= $this->maxDepth) {
            $this->fail('The maximum depth of ' . $this->maxDepth . ' is exceeded');
        }
        $this->depth++;
        $this->i++;
        $this->skip();
    }

    private function object(): JsonObject
    {
        $this->open();
        $names = [];
        $values = [];
        $s = $this->s;
        if ($this->i < $this->n && $s[$this->i] === '}') {
            $this->i++;
            $this->depth--;
            return new JsonObject($names, $values);
        }
        while (true) {
            if ($this->i >= $this->n || $s[$this->i] !== '"') {
                $this->unexpected("a property name in double quotes");
            }
            $this->i++;
            $names[] = $this->string();
            $this->i += strspn($s, self::SPACE, $this->i); // no comment between the name and ':'
            if ($this->i >= $this->n || $s[$this->i] !== ':') {
                $this->unexpected("':' after the property name");
            }
            $this->i++;
            $this->skip();
            if ($this->i >= $this->n) {
                $this->unexpected('a value');
            }
            $values[] = $this->value();
            $this->skip();
            $c = $this->i < $this->n ? $s[$this->i] : '';
            if ($c === ',') {
                $this->i++;
                $this->skip();
                if ($this->i < $this->n && $s[$this->i] === '}') {
                    break; // a trailing comma
                }
            } elseif ($c === '}') {
                break;
            } else {
                $this->unexpected("',' or '}'");
            }
        }
        $this->i++;
        $this->depth--;
        return new JsonObject($names, $values);
    }

    /** @return list<mixed> */
    private function array(): array
    {
        $this->open();
        $values = [];
        $s = $this->s;
        if ($this->i < $this->n && $s[$this->i] === ']') {
            $this->i++;
            $this->depth--;
            return $values;
        }
        while (true) {
            if ($this->i >= $this->n) {
                $this->unexpected('a value');
            }
            $values[] = $this->value();
            $this->skip();
            $c = $this->i < $this->n ? $s[$this->i] : '';
            if ($c === ',') {
                $this->i++;
                $this->skip();
                if ($this->i < $this->n && $s[$this->i] === ']') {
                    break; // a trailing comma
                }
            } elseif ($c === ']') {
                break;
            } else {
                $this->unexpected("',' or ']'");
            }
        }
        $this->i++;
        $this->depth--;
        return $values;
    }

    /** The string that starts at $this->i (after the opening quote), decoded. */
    private function string(): string
    {
        $s = $this->s;
        $out = '';
        $i = $this->i;
        while (true) {
            $j = $i + strcspn($s, self::STRING_STOP, $i);
            if ($j >= $this->n) {
                $this->i = $j;
                $this->fail('Expected the end of the string');
            }
            $c = $s[$j];
            if ($c === '"') {
                $this->i = $j + 1;
                return $out === '' ? substr($s, $i, $j - $i) : $out . substr($s, $i, $j - $i);
            }
            if ($c !== '\\') {
                $this->i = $j;
                $this->fail('A control char (0x' . bin2hex($c) . ') is not allowed in a string');
            }
            $out .= substr($s, $i, $j - $i);
            $e = $j + 1 < $this->n ? $s[$j + 1] : '';
            switch ($e) {
                case '"':
                case '\\':
                case '/':
                    $out .= $e;
                    $i = $j + 2;
                    break;
                case 'b':
                    $out .= "\x08";
                    $i = $j + 2;
                    break;
                case 'f':
                    $out .= "\x0C";
                    $i = $j + 2;
                    break;
                case 'n':
                    $out .= "\n";
                    $i = $j + 2;
                    break;
                case 'r':
                    $out .= "\r";
                    $i = $j + 2;
                    break;
                case 't':
                    $out .= "\t";
                    $i = $j + 2;
                    break;
                case 'u':
                    $unit = $this->hex4($j + 2);
                    $i = $j + 6;
                    if ($unit >= 0xD800 && $unit <= 0xDBFF) {
                        // a pair: the low half must follow as an escape of its own
                        if ($i + 1 < $this->n && $s[$i] === '\\' && $s[$i + 1] === 'u') {
                            $low = $this->hex4($i + 2);
                            if ($low >= 0xDC00 && $low <= 0xDFFF) {
                                $out .= Chars::utf8(0x10000 + (($unit - 0xD800) << 10) + ($low - 0xDC00));
                                $i += 6;
                                break;
                            }
                        }
                        $out .= "\u{FFFD}";
                    } elseif ($unit >= 0xDC00 && $unit <= 0xDFFF) {
                        $out .= "\u{FFFD}";
                    } else {
                        $out .= Chars::utf8($unit);
                    }
                    break;
                default:
                    $this->i = $j + 1;
                    $this->fail('\'' . $e . '\' is not a valid escape');
            }
        }
    }

    /** The four hex digits at $at as a number. */
    private function hex4(int $at): int
    {
        $hex = substr($this->s, $at, 4);
        if (strlen($hex) !== 4 || !ctype_xdigit($hex)) {
            $this->i = $at;
            $this->fail('Expected four hex digits after \\u');
        }
        return (int) hexdec($hex);
    }
}
