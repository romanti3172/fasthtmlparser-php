<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * The main content of a page, as HtmlDocument::article() found it: the text of the article without the menus,
 * sidebars, comments, ads and footers around it, and what the page says about it (title, author, date, site, image).
 *
 *     $article = HtmlDocument::parse($html, $url)->article();
 *     if ($article !== null) {
 *         echo $article->title, "\n";
 *         echo $article->markdown();     // the article for a language model
 *     }
 */
final class ReadableArticle
{
    private ?string $text = null;
    private ?string $markdownText = null;

    /** @internal made by HtmlDocument::article() */
    public function __construct(
        /**
         * The article as clean HTML: paragraphs, headings, lists, tables, links, images, quotes and code, without
         * scripts, styles, classes, ids, forms and the parts that are not the article. Links and images are absolute
         * when the page has a URL. It is safe to show: it is written by the sanitizer (sanitize()).
         */
        public readonly string $content,
        private readonly string $pageUrl,
        /**
         * The title: from the page's metadata (JSON-LD, Open Graph, Twitter, Dublin Core), otherwise its <title>
         * without the site name, or its only <h1>. Null when the page has none.
         */
        public readonly ?string $title = null,
        /** The author: from the metadata, otherwise from a byline in the page ("By John Smith"). Null when not found. */
        public readonly ?string $byline = null,
        /** A short description: from the metadata, otherwise the first paragraph of the article. */
        public readonly ?string $excerpt = null,
        /** The name of the site (og:site_name, the publisher in JSON-LD). Null when not found. */
        public readonly ?string $siteName = null,
        /**
         * The publication time as the page gives it (datePublished, article:published_time), usually ISO 8601:
         * new DateTimeImmutable() reads it. Null when not found.
         */
        public readonly ?string $publishedTime = null,
        /** The main image (og:image, twitter:image, the image in JSON-LD), absolute when the page has a URL. Null when not found. */
        public readonly ?string $image = null,
        /** The language of the page (<html lang>). Null when not given. */
        public readonly ?string $language = null,
    ) {
    }

    /** The text of the article, with its paragraphs and lines (joined with "\n"). */
    public function textContent(): string
    {
        return $this->text ??= TextLines::clearTagsLineBreaks($this->content);
    }

    /** The article as Markdown: headings, lists, links, images, tables, code blocks and quotes. */
    public function markdown(): string
    {
        return $this->markdownText ??= HtmlDocument::parse($this->content, $this->pageUrl)->markdown();
    }

    /** The length of textContent() in UTF-16 code units, as .NET and JavaScript count it. */
    public function length(): int
    {
        return Chars::utf16Length($this->textContent());
    }
}
