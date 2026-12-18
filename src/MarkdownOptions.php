<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * What markdown() keeps of a page besides its text.
 *
 *     $text = $doc->markdown(new MarkdownOptions(links: false, images: false)); // less to read for a language model
 */
final class MarkdownOptions
{
    /**
     * @param bool $links links are written as [text](address); false keeps only their text
     * @param bool $images images are written as ![alt](address); false leaves them out
     */
    public function __construct(
        public readonly bool $links = true,
        public readonly bool $images = true,
    ) {
    }
}
