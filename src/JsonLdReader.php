<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * @internal The JSON-LD blocks of a page (<script type="application/ld+json">) read into items. A block is read as it
 * is first; when that fails, the mistakes sites make are put right and it is read again.
 */
final class JsonLdReader
{
    private const MAX_ARRAY_DEPTH = 8;

    private function __construct()
    {
    }

    public static function read(HtmlDocument $doc): StructuredData
    {
        $items = [];
        $errors = [];
        $source = $doc->source;
        foreach (array_keys($doc->keys, TagNames::KEYS['script'], true) as $i) {
            $start = $doc->innerStarts[$i];
            $end = $doc->innerEnds[$i];
            if ($start <= 0 || $end < $start || !self::isJsonLd($doc->at($i)->attr('type'))) {
                continue;
            }
            $text = self::clean(Chars::scrub(substr($source, $start, $end - $start + 1)));
            if ($text === '') {
                continue;
            }
            $values = self::readValues($text, $error);
            if ($error !== null) {
                $errors[] = new StructuredDataError(StructuredDataSource::JsonLd, $doc->starts[$i], $error);
            }
            foreach ($values as $value) {
                self::add($value, $doc->starts[$i], $items, 0);
            }
        }
        return new StructuredData($items, $errors, $doc->base());
    }

    /** "application/ld+json", in any case, with spaces or with parameters after a ';'. */
    public static function isJsonLd(string $type): bool
    {
        if ($type === '') {
            return false;
        }
        $semicolon = strpos($type, ';');
        if ($semicolon !== false) {
            $type = substr($type, 0, $semicolon);
        }
        $type = Chars::trimSpace($type);
        return strlen($type) === 19 && strcasecmp($type, 'application/ld+json') === 0;
    }

    /** The block without what wraps the JSON: spaces, <!-- -->, CDATA, a trailing ';' or ','. */
    public static function clean(string $text): string
    {
        while (true) {
            $length = strlen($text);
            $text = Chars::trimSpace($text);
            if (str_starts_with($text, '<!--')) {
                $text = substr($text, 4);
            }
            if (str_ends_with($text, '-->')) {
                $text = substr($text, 0, -3);
            }
            if (str_starts_with($text, '<![CDATA[')) {
                $text = substr($text, 9);
            }
            if (str_ends_with($text, ']]>')) {
                $text = substr($text, 0, -3);
            }
            // "//<![CDATA[" and "//]]>" are comments, which the reader skips
            $text = rtrim($text, " \t\r\n;,");
            if (strlen($text) === $length) {
                return $text;
            }
        }
    }

    /**
     * The values of the block; when it cannot be read, those read before the mistake, and the message in $error.
     *
     * @return list<mixed>
     */
    public static function readValues(string $text, ?string &$error, bool $decoded = false): array
    {
        $values = [];
        if (Json::readAll($text, $values, $error)) {
            return $values;
        }

        // raw line breaks and tabs in strings, \' and other escapes JSON does not have
        $partial = $values;
        $repaired = self::repair($text);
        if ($repaired !== null) {
            $second = [];
            if (Json::readAll($repaired, $second, $ignored)) {
                $error = null;
                return $second;
            }
            if (count($second) > count($partial)) {
                $partial = $second;
            }
        }

        // {...},{...}: objects with commas between them, as if in an array
        if ($text[0] === '{') {
            $third = [];
            if (Json::readAll('[' . ($repaired ?? $text) . ']', $third, $ignored)) {
                $error = null;
                return $third;
            }
        }

        // the whole block escaped as HTML: {&quot;@type&quot;:&quot;Product&quot;}
        if (!$decoded && $partial === [] && (str_contains($text, '&quot;') || str_contains($text, '&#34;'))) {
            $fourth = self::readValues(self::clean(Decode::decode($text, false)), $decodedError, true);
            if ($decodedError === null) {
                $error = null;
                return $fourth;
            }
            if ($fourth !== []) {
                $partial = $fourth;
            }
        }
        return $partial;
    }

    /**
     * The text with what breaks JSON inside strings put right: control chars (a line break, a tab) escaped, \' made a
     * plain quote, a backslash before a char that is no escape made a backslash of its own. Null when there was
     * nothing to change.
     */
    public static function repair(string $text): ?string
    {
        $out = '';
        $changed = false;
        $n = strlen($text);
        $i = 0;
        while ($i < $n) {
            // outside a string: up to the next quote
            $j = strpos($text, '"', $i);
            if ($j === false) {
                $out .= substr($text, $i);
                break;
            }
            $out .= substr($text, $i, $j - $i + 1);
            $i = $j + 1;
            // inside: up to the closing quote
            while ($i < $n) {
                $k = $i + strcspn($text, "\"\\\x00\x01\x02\x03\x04\x05\x06\x07\x08\x09\x0A\x0B\x0C\x0D\x0E\x0F"
                    . "\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1A\x1B\x1C\x1D\x1E\x1F", $i);
                $out .= substr($text, $i, $k - $i);
                if ($k >= $n) {
                    $i = $n;
                    break;
                }
                $c = $text[$k];
                if ($c === '"') {
                    $out .= '"';
                    $i = $k + 1;
                    break;
                }
                if ($c === '\\') {
                    $next = $k + 1 < $n ? $text[$k + 1] : "\0";
                    if (str_contains("\"\\/bfnrt", $next) && $next !== "\0") {
                        $out .= '\\' . $next;
                        $i = $k + 2;
                    } elseif ($next === 'u' && $k + 5 < $n && ctype_xdigit(substr($text, $k + 2, 4))) {
                        $out .= substr($text, $k, 6);
                        $i = $k + 6;
                    } elseif ($next === "'") {
                        $out .= "'";
                        $i = $k + 2;
                        $changed = true;
                    } else {
                        $out .= '\\\\';
                        $i = $k + 1;
                        $changed = true;
                    }
                    continue;
                }
                $out .= match ($c) {
                    "\n" => '\n',
                    "\r" => '\r',
                    "\t" => '\t',
                    default => sprintf('\u%04x', ord($c)),
                };
                $i = $k + 1;
                $changed = true;
            }
        }
        return $changed ? $out : null;
    }

    /**
     * The items of a value: an object (or the items of its "@graph"), the objects of an array.
     *
     * @param list<StructuredItem> $items
     */
    private static function add(mixed $value, int $position, array &$items, int $depth): void
    {
        if (is_array($value)) {
            if ($depth >= self::MAX_ARRAY_DEPTH) {
                return;
            }
            foreach ($value as $item) {
                self::add($item, $position, $items, $depth + 1);
            }
            return;
        }
        if (!$value instanceof JsonObject) {
            return;
        }

        if ($value->tryGet('@graph', $graph)) {
            // the object itself only when it is an item too: {"@context":...,"@graph":[...]} is not
            if ($value->has('@type')) {
                $items[] = new StructuredItem($value, StructuredDataSource::JsonLd, $position);
            }
            if ($depth < self::MAX_ARRAY_DEPTH) {
                self::add($graph, $position, $items, $depth + 1);
            }
            return;
        }

        foreach ($value->names as $name) {
            if ($name !== '@context') {
                $items[] = new StructuredItem($value, StructuredDataSource::JsonLd, $position);
                return;
            }
        }
    }
}
