<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * The structured data of a page (schema.org and the like): the items it describes, such as a product with its offers,
 * a breadcrumb list, an article or an organization, as jsonLd() read them.
 *
 * $items are the items at the top of the blocks: an array and a "@graph" are opened, so a page with
 * {"@graph":[{"@type":"WebPage"},{"@type":"Product"}]} gives two items. The items inside them (the offers of a
 * product, its brand) are read with StructuredItem::getItems() or found anywhere with findAll().
 *
 * A block that is not JSON even after the usual mistakes are put right (raw line breaks and \' in strings, trailing
 * commas and semicolons, comments, CDATA, several objects one after another) is left out and named in $errors;
 * nothing is thrown.
 *
 *     $data = HtmlDocument::parse($html, $url)->jsonLd();
 *     if ($product = $data->find('Product')) {
 *         $offer = $product->getItem('offers');
 *         echo $product->getString('name'), ': ', $offer?->getDecimal('price'), ' ', $offer?->getString('priceCurrency');
 *     }
 *     foreach ($data->find('BreadcrumbList')?->getItems('itemListElement') ?? [] as $crumb) {
 *         echo $crumb->getString('name') ?? $crumb->getItem('item')?->getString('name');
 *     }
 */
final class StructuredData
{
    private const MAX_DEPTH = 64;
    private static ?self $empty = null;
    /** @var array<string, StructuredItem>|null */
    private ?array $ids = null;

    /**
     * @internal
     * @param list<StructuredItem> $items
     * @param list<StructuredDataError> $errors
     * @param ?Url $base the page URL, for making addresses absolute
     */
    public function __construct(
        /** @var list<StructuredItem> the items at the top of the blocks, in the order of the page */
        public readonly array $items,
        /** @var list<StructuredDataError> the blocks that could not be read */
        public readonly array $errors,
        private readonly ?Url $base = null,
    ) {
        foreach ($items as $item) {
            $item->owner = $this;
        }
    }

    /** No items and no errors: what an empty page gives. */
    public static function empty(): self
    {
        return self::$empty ??= new self([], []);
    }

    /** @internal the page URL, parsed */
    public function base(): ?Url
    {
        return $this->base;
    }

    /**
     * Every item of the type, at the top or inside another one (a Product in the mainEntity of a WebPage, the Offer
     * items of a product), in the order of the page. The type is compared without the schema.org prefix and the case:
     * "product" finds "https://schema.org/Product", but not "ProductGroup".
     *
     * @return list<StructuredItem>
     */
    public function findAll(string $type): array
    {
        $type = StructuredItem::shortType($type);
        $found = [];
        foreach ($this->items as $item) {
            self::walk($item->value, $item, 0, $found, $type);
        }
        return $found;
    }

    /** The first item of the type, at the top or inside another one; null when there is none. See findAll(). */
    public function find(string $type): ?StructuredItem
    {
        return $this->findAll($type)[0] ?? null;
    }

    /**
     * The item with this "@id", at the top or inside another one, as it is written (no address is made absolute). A
     * reference (an object with only "@id") does not count. Null when there is none.
     */
    public function findById(string $id): ?StructuredItem
    {
        if ($this->ids === null) {
            $ids = [];
            foreach ($this->items as $item) {
                self::index($item->value, $item, 0, $ids);
            }
            $this->ids = $ids;
        }
        return $this->ids[$id] ?? null;
    }

    /** @param list<StructuredItem> $found */
    private static function walk(mixed $value, StructuredItem $top, int $depth, array &$found, string $type): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $v) {
                self::walk($v, $top, $depth + 1, $found, $type);
            }
            return;
        }
        if (!$value instanceof JsonObject) {
            return;
        }
        if (StructuredItem::hasType($value, $type)) {
            $found[] = $depth === 0 ? $top : $top->nested($value);
        }
        foreach ($value->names as $k => $name) {
            if ($name !== '@context' && $name !== '@graph') {
                self::walk($value->values[$k], $top, $depth + 1, $found, $type);
            }
        }
    }

    /** @param array<string, StructuredItem> $ids */
    private static function index(mixed $value, StructuredItem $top, int $depth, array &$ids): void
    {
        if ($depth > self::MAX_DEPTH) {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $v) {
                self::index($v, $top, $depth + 1, $ids);
            }
            return;
        }
        if (!$value instanceof JsonObject) {
            return;
        }
        $id = StructuredItem::idOf($value);
        if ($id !== null && !isset($ids[$id]) && !StructuredItem::isReference($value)) {
            $ids[$id] = $depth === 0 ? $top : $top->nested($value);
        }
        foreach ($value->names as $k => $name) {
            if ($name !== '@context' && $name !== '@graph') {
                self::index($value->values[$k], $top, $depth + 1, $ids);
            }
        }
    }
}
