<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/** A block of structured data that could not be read, even after the usual mistakes of sites were put right. */
final class StructuredDataError implements \Stringable
{
    /**
     * @param StructuredDataSource $source the kind of the block
     * @param int $position where the block starts in the page: the byte offset of "<script"
     * @param string $message what is wrong, as the JSON reader said it
     */
    public function __construct(
        public readonly StructuredDataSource $source,
        public readonly int $position,
        public readonly string $message,
    ) {
    }

    public function __toString(): string
    {
        return $this->source->name . ' at ' . $this->position . ': ' . $this->message;
    }
}
