<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * One item of the structured data of a page: a product, an offer, a breadcrumb list, an article, a person... with its
 * properties as the page wrote them.
 *
 * $value is the item in the form of JSON-LD, whatever the source: an object with "@type", maybe "@id", and its
 * properties, where an item inside it is an object and a property given more than once is an array.
 *
 * Sites write the same thing in different ways: a price as 1990 or "1990", one image as a string and several as an
 * array, a brand as "Apple" or {"@type":"Brand","name":"Apple"}. The get methods take each of these: a number and a
 * string give the same getString() and getDecimal(), an array gives its first value, and getItems() follows an
 * {"@id":...} reference to the item with that id. Read through them rather than through $value.
 */
final class StructuredItem implements \Stringable
{
    private const SCHEMA_PREFIXES = ['https://schema.org/', 'http://schema.org/', 'https://www.schema.org/', 'http://www.schema.org/', 'schema:'];

    /**
     * @var list<string> the types ("@type") without the schema.org prefix: "https://schema.org/Product" gives
     * "Product". Empty when the item has none. A type of another vocabulary is kept whole.
     */
    public readonly array $types;

    /** the "@id" as it is written (often an address or "#product"); null when there is none */
    public readonly ?string $id;

    /** @internal the structured data the item belongs to, for references and the page URL */
    public ?StructuredData $owner = null;

    /**
     * @internal
     * @param JsonObject $value the item as a JSON object, in the form of JSON-LD
     * @param StructuredDataSource $source where the item was written
     * @param int $position where its block starts in the page: the byte offset of "<script". An item inside another
     *                      one has the position of that one.
     */
    public function __construct(
        public readonly JsonObject $value,
        public readonly StructuredDataSource $source,
        public readonly int $position,
    ) {
        $this->types = self::typesOf($value);
        $this->id = self::idOf($value);
    }

    /**
     * Whether the item is of the type, compared without the schema.org prefix and the case. Only the type itself: a
     * NewsArticle is not an Article here.
     */
    public function is(string $type): bool
    {
        $type = self::shortType($type);
        foreach ($this->types as $t) {
            if (Chars::equalOrdinalIgnoreCase($t, $type)) {
                return true;
            }
        }
        return false;
    }

    /** Whether the item has the property, whatever its value. */
    public function has(string $property): bool
    {
        return $this->value->has($property);
    }

    /**
     * The value of the property as text: a string trimmed and with HTML entities decoded (sites put &amp;amp; and
     * &amp;nbsp; into JSON), a number as it is written, "true" or "false"; the first one of an array; the "@value" of
     * a value object. Null when the property is missing, empty or an item.
     */
    public function getString(string $property): ?string
    {
        return $this->value->tryGet($property, $value) ? self::text($value) : null;
    }

    /**
     * Every value of the property as text (see getString()): one for a single value, those of an array, none when
     * missing.
     *
     * @return list<string>
     */
    public function getStrings(string $property): array
    {
        if (!$this->value->tryGet($property, $value)) {
            return [];
        }
        if (!is_array($value)) {
            $one = self::text($value);
            return $one === null ? [] : [$one];
        }
        $list = [];
        foreach ($value as $item) {
            $text = self::text($item);
            if ($text !== null) {
                $list[] = $text;
            }
        }
        return $list;
    }

    /**
     * The value of the property as a number, written as .NET writes a decimal ("1990", "86.99", "1.50"): a JSON
     * number, or a string such as "1990", "1 990,50" or "1,990.50" (spaces and the thousands separator are dropped).
     * The first one of an array. Null when the property is missing or is not a number. The text keeps every digit:
     * cast it to float, or give it to bcmath, as the use needs.
     */
    public function getDecimal(string $property): ?string
    {
        return $this->value->tryGet($property, $value) ? self::number($value) : null;
    }

    /**
     * The value of the property as an address, made absolute against the address of the page when it has one: a
     * string, or the "url", "contentUrl" or "@id" of an item (an ImageObject). The first one of an array. Null when
     * missing.
     */
    public function getUrl(string $property): ?string
    {
        return $this->value->tryGet($property, $value) ? $this->url($value) : null;
    }

    /**
     * Every address of the property (see getUrl()), such as all the images of a product.
     *
     * @return list<string>
     */
    public function getUrls(string $property): array
    {
        if (!$this->value->tryGet($property, $value)) {
            return [];
        }
        if (!is_array($value)) {
            $one = $this->url($value);
            return $one === null ? [] : [$one];
        }
        $list = [];
        foreach ($value as $item) {
            $url = $this->url($item);
            if ($url !== null) {
                $list[] = $url;
            }
        }
        return $list;
    }

    /** The first item of the property (see getItems()); null when there is none. */
    public function getItem(string $property): ?StructuredItem
    {
        return $this->getItems($property)[0] ?? null;
    }

    /**
     * The items of the property: one for an object, those of an array. A reference ({"@id":"#offer"}) gives the item
     * with that id on the page when there is one. Strings and numbers are not items: read them with getString().
     *
     * @return list<StructuredItem>
     */
    public function getItems(string $property): array
    {
        if (!$this->value->tryGet($property, $value)) {
            return [];
        }
        if ($value instanceof JsonObject) {
            return [$this->item($value)];
        }
        if (!is_array($value)) {
            return [];
        }
        $list = [];
        foreach ($value as $item) {
            if ($item instanceof JsonObject) {
                $list[] = $this->item($item);
            }
        }
        return $list;
    }

    /** The types and the id, for the debugger. */
    public function __toString(): string
    {
        return ($this->types === [] ? '(no type)' : implode(', ', $this->types)) . ($this->id === null ? '' : ' ' . $this->id);
    }

    /** @internal an item inside this one */
    public function nested(JsonObject $value): self
    {
        $item = new self($value, $this->source, $this->position);
        $item->owner = $this->owner;
        return $item;
    }

    private function item(JsonObject $value): self
    {
        if (self::isReference($value) && ($id = self::idOf($value)) !== null && ($target = $this->owner?->findById($id)) !== null) {
            return $target;
        }
        return $this->nested($value);
    }

    // ----- values -----

    private static function text(mixed $value): ?string
    {
        if (is_string($value)) {
            if ($value === '') {
                return null;
            }
            if (str_contains($value, '&')) {
                $value = Decode::decode($value, false);
            }
            $value = Chars::trimSpace($value);
            return $value === '' ? null : $value;
        }
        if ($value instanceof JsonNumber) {
            return $value->text;
        }
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $first = self::text($item);
                if ($first !== null) {
                    return $first;
                }
            }
            return null;
        }
        if ($value instanceof JsonObject) {
            return $value->tryGet('@value', $inner) && !$inner instanceof JsonObject ? self::text($inner) : null;
        }
        return null;
    }

    private static function number(mixed $value): ?string
    {
        if ($value instanceof JsonNumber) {
            return DotNetDecimal::fromJson($value->text);
        }
        if (is_string($value)) {
            return self::parseNumber(self::text($value));
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                $first = self::number($item);
                if ($first !== null) {
                    return $first;
                }
            }
            return null;
        }
        if ($value instanceof JsonObject) {
            return $value->tryGet('@value', $inner) && !$inner instanceof JsonObject ? self::number($inner) : null;
        }
        return null;
    }

    /**
     * @internal "1990", "1 990,50", "1,990.50", "1.990,50", "-5": the separator that comes last is the decimal one. The
     * number as .NET writes a decimal; null when the text is no number.
     */
    public static function parseNumber(?string $text): ?string
    {
        if ($text === null || $text === '') {
            return null;
        }
        $buffer = '';
        $dots = 0;
        $commas = 0;
        $lastDot = -1;
        $lastComma = -1;
        $n = strlen($text);
        for ($i = 0; $i < $n;) {
            $space = Chars::spaceAt($text, $i, $n);
            if ($space > 0) {
                $i += $space; // 1 990, U+00A0, U+202F
                continue;
            }
            $c = $text[$i];
            if ($c === "'") {
                $i++;
                continue;
            }
            if ($c === "\xE2" && substr_compare($text, "\u{2019}", $i, 3) === 0) {
                $i += 3;
                continue;
            }
            $length = strlen($buffer);
            if ($c === '.') {
                $dots++;
                $lastDot = $length;
            } elseif ($c === ',') {
                $commas++;
                $lastComma = $length;
            } elseif (!($c >= '0' && $c <= '9') && !($length === 0 && ($c === '-' || $c === '+'))) {
                return null;
            }
            $buffer .= $c;
            $i++;
        }

        // the decimal separator, or -1 when there is none
        $length = strlen($buffer);
        if ($dots > 0 && $commas > 0) {
            $point = max($lastDot, $lastComma);
        } elseif ($commas === 1) {
            $point = $length - $lastComma - 1 === 3 ? -1 : $lastComma; // "1,990" is a thousand
        } elseif ($dots === 1) {
            $point = $lastDot;
        } else {
            $point = -1; // "1,000,000", "1.000.000"
        }

        $written = '';
        for ($i = 0; $i < $length; $i++) {
            $c = $buffer[$i];
            if ($c === '.' || $c === ',') {
                if ($i !== $point) {
                    continue;
                }
                $c = '.';
            }
            $written .= $c;
        }
        return DotNetDecimal::parse($written);
    }

    private function url(mixed $value): ?string
    {
        if (is_string($value)) {
            $url = self::text($value);
        } elseif ($value instanceof JsonObject) {
            $url = $this->objectUrl($value);
        } elseif (is_array($value)) {
            $url = null;
            foreach ($value as $item) {
                if (is_string($item)) {
                    $url = self::text($item);
                } elseif ($item instanceof JsonObject) {
                    $url = $this->objectUrl($item);
                }
                if ($url !== null) {
                    break;
                }
            }
        } else {
            return null;
        }
        return $url === null ? null : $this->resolve($url);
    }

    private function objectUrl(JsonObject $item): ?string
    {
        // {"@id":"#primaryimage"}: the address of the ImageObject with that id, not the id itself
        if (self::isReference($item) && ($id = self::idOf($item)) !== null && ($target = $this->owner?->findById($id)) !== null) {
            $item = $target->value;
        }
        foreach (['url', 'contentUrl', '@id'] as $name) {
            if ($item->tryGet($name, $inner) && ($found = self::text($inner)) !== null) {
                return $found;
            }
        }
        return null;
    }

    private function resolve(string $url): string
    {
        $base = $this->owner?->base();
        return $base === null ? $url : Links::resolveString($url, $base);
    }

    // ----- types and ids -----

    /** @internal the type without the schema.org prefix */
    public static function shortType(string $type): string
    {
        $type = Chars::trimSpace($type);
        foreach (self::SCHEMA_PREFIXES as $prefix) {
            if (strncasecmp($type, $prefix, strlen($prefix)) === 0) {
                return substr($type, strlen($prefix));
            }
        }
        return $type;
    }

    /** @return list<string> */
    private static function typesOf(JsonObject $value): array
    {
        if (!$value->tryGet('@type', $type)) {
            return [];
        }
        if (is_string($type)) {
            return $type !== '' && ($short = self::shortType($type)) !== '' ? [$short] : [];
        }
        if (!is_array($type)) {
            return [];
        }
        $list = [];
        foreach ($type as $item) {
            if (is_string($item) && $item !== '' && ($short = self::shortType($item)) !== '') {
                $list[] = $short;
            }
        }
        return $list;
    }

    /** @internal whether the object has the type (given short); compared without the prefix and the case */
    public static function hasType(JsonObject $value, string $type): bool
    {
        if (!$value->tryGet('@type', $types)) {
            return false;
        }
        if (is_string($types)) {
            return Chars::equalOrdinalIgnoreCase(self::shortType($types), $type);
        }
        if (!is_array($types)) {
            return false;
        }
        foreach ($types as $item) {
            if (is_string($item) && Chars::equalOrdinalIgnoreCase(self::shortType($item), $type)) {
                return true;
            }
        }
        return false;
    }

    /** @internal the "@id" when it is a string that is not blank, trimmed */
    public static function idOf(JsonObject $value): ?string
    {
        if (!$value->tryGet('@id', $id) || !is_string($id)) {
            return null;
        }
        $id = Chars::trimSpace($id);
        return $id === '' ? null : $id;
    }

    /** @internal an object that only points to an item: {"@id":"#product"} */
    public static function isReference(JsonObject $value): bool
    {
        if ($value->names === []) {
            return false;
        }
        foreach ($value->names as $name) {
            if ($name !== '@id') {
                return false;
            }
        }
        return true;
    }
}
