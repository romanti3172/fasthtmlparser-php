<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * A JSON object as the page wrote it: the properties in their order, a property written twice kept twice (get()
 * gives the last one, as a JSON reader does), numbers as JsonNumber with their text.
 *
 * Values: JsonObject, list (a JSON array), string, JsonNumber, bool, null. toArray() gives the object in the form of
 * json_decode($json, true); json() writes it as JSON again.
 *
 *     foreach ($item->value as $name => $value) { ... }   // every property, in order
 *     $item->value->get('offers');
 *     $item->value->toArray();                            // ['@type' => 'Product', 'offers' => [...]]
 *
 * @implements \IteratorAggregate<string, mixed>
 */
final class JsonObject implements \IteratorAggregate, \Countable, \Stringable
{
    /** @var array<array-key, int>|null name => index of its last occurrence, made on the first lookup */
    private ?array $index = null;

    /**
     * @param list<string> $names the names of the properties, in order
     * @param list<mixed> $values their values, in the same order
     */
    public function __construct(public readonly array $names, public readonly array $values)
    {
    }

    /** Whether the object has the property. */
    public function has(string $name): bool
    {
        $this->index ??= array_flip($this->names);
        return isset($this->index[$name]);
    }

    /** The value of the property (the last one when it is written twice); null when it is missing (see has()). */
    public function get(string $name): mixed
    {
        $this->index ??= array_flip($this->names);
        $i = $this->index[$name] ?? null;
        return $i === null ? null : $this->values[$i];
    }

    /**
     * @internal the value of the property into $value; false when it is missing
     */
    public function tryGet(string $name, mixed &$value): bool
    {
        $this->index ??= array_flip($this->names);
        $i = $this->index[$name] ?? null;
        if ($i === null) {
            return false;
        }
        $value = $this->values[$i];
        return true;
    }

    /** The number of properties, a repeated one counted each time. */
    public function count(): int
    {
        return count($this->names);
    }

    /** Every property in order: name => value (a repeated name comes twice). */
    public function getIterator(): \Generator
    {
        foreach ($this->names as $i => $name) {
            yield $name => $this->values[$i];
        }
    }

    /**
     * The object as json_decode($json, true) gives it: objects as arrays by name (the last of a repeated property),
     * arrays as lists, numbers as int or float.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $out = [];
        foreach ($this->names as $i => $name) {
            $out[$name] = self::plain($this->values[$i]);
        }
        return $out;
    }

    private static function plain(mixed $value): mixed
    {
        if ($value instanceof self) {
            return $value->toArray();
        }
        if ($value instanceof JsonNumber) {
            return $value->value();
        }
        if (is_array($value)) {
            return array_map(self::plain(...), $value);
        }
        return $value;
    }

    /** The object written as JSON: no spaces, properties in order, numbers as the page wrote them. */
    public function json(): string
    {
        return Json::write($this);
    }

    public function __toString(): string
    {
        return Json::write($this);
    }
}
