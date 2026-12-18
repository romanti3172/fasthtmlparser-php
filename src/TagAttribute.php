<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * An attribute of a tag, as HtmlNode::attributes() returns it: the name in lower case and the value decoded, as a
 * browser reads them.
 */
final class TagAttribute implements \Stringable
{
    /** @internal Made by HtmlNode::attributes(). $valueStart is -1 for an attribute without a value. */
    public function __construct(
        /** The name in lower case (DATA-ID → data-id). */
        public readonly string $name,
        /**
         * The value with character references decoded (title="It&#39;s" → It's), as HtmlNode::attr() returns it;
         * "" for an attribute without a value (<input disabled>).
         */
        public readonly string $value,
        private readonly ?HtmlDocument $doc = null,
        private readonly int $valueStart = -1,
        private readonly int $valueLength = 0,
    ) {
    }

    /** The value exactly as written in the source, as HtmlNode::attrRaw() returns it. */
    public function body(): string
    {
        return $this->hasValue() ? substr($this->doc->source(), $this->valueStart, $this->valueLength) : '';
    }

    /** Whether the attribute has a value: false for <input disabled>, true for disabled="". */
    public function hasValue(): bool
    {
        return $this->doc !== null && $this->valueStart >= 0;
    }

    /** name="value", or the name alone for an attribute without a value. */
    public function __toString(): string
    {
        return $this->hasValue() ? $this->name . '="' . $this->value . '"' : $this->name;
    }
}
