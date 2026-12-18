<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/** Helpers for HTML fragments and lists of tags. */
final class Html
{
    private function __construct()
    {
    }

    /** The visible text of an HTML fragment, as HtmlNode::text() gives it for a tag's content. */
    public static function toText(string $html): string
    {
        return Text::clearTags($html);
    }

    /** The text of an HTML fragment with the visible line structure kept, as HtmlNode::textLineBreaks(). */
    public static function toTextLineBreaks(string $html): string
    {
        return TextLines::clearTagsLineBreaks($html);
    }

    /**
     * Converts HTML to Markdown: headings, lists, links, images, tables, code blocks, quotes and emphasis; see
     * HtmlDocument::markdown(). To make the links absolute, parse the page with its URL and call markdown() on the
     * document: HtmlDocument::parse($html, $url)->markdown().
     */
    public static function toMarkdown(string $html, ?MarkdownOptions $options = null): string
    {
        return $html === '' ? '' : HtmlDocument::parse($html)->markdown($options);
    }

    /**
     * Makes untrusted HTML safe to put in a page: only the allowed tags, attributes, URL schemes and CSS properties are
     * kept; see HtmlDocument::sanitize() and SanitizeOptions. To make relative links absolute, parse the page with its
     * URL and call sanitize() on the document.
     *
     *     Html::sanitize('<p onclick="steal()">Hi <script>alert(1)</script></p>');   // "<p>Hi </p>"
     */
    public static function sanitize(string $html, ?SanitizeOptions $options = null): string
    {
        return $html === '' ? '' : HtmlDocument::parse($html)->sanitize($options);
    }

    /**
     * The JSON-LD of a page (schema.org structured data): HtmlDocument::parse($html, $url)->jsonLd(), and
     * StructuredData::empty() for "".
     *
     *     $price = Html::jsonLd($html, $url)->find('Offer')?->getDecimal('price');
     */
    public static function jsonLd(string $html, string $url = ''): StructuredData
    {
        return $html === '' ? StructuredData::empty() : HtmlDocument::parse($html, $url)->jsonLd();
    }

    /** Decodes the HTML character references in text (&amp;amp;, &amp;#169;, ...); CR LF and a lone CR become LF. */
    public static function decode(string $text): string
    {
        return Decode::decode($text, false);
    }

    /**
     * The tags of the list at the level of the first one (the outermost tags of a findAll() result).
     *
     * @param list<HtmlNode> $nodes
     * @return list<HtmlNode>
     */
    public static function firstLevel(array $nodes): array
    {
        return self::level($nodes, null);
    }

    /**
     * The tags of the list with the name, at the level of the first tag of the list.
     *
     * @param list<HtmlNode> $nodes
     * @return list<HtmlNode>
     */
    public static function firstLevelByName(array $nodes, Tag|string $name): array
    {
        return self::level($nodes, Query::by($name));
    }

    /**
     * The tags of the list with the name and the class, at the level of the first tag of the list.
     *
     * @param list<HtmlNode> $nodes
     * @return list<HtmlNode>
     */
    public static function firstLevelByNameClass(array $nodes, Tag|string $name, string $cls): array
    {
        return self::level($nodes, Query::by($name)->hasClass($cls));
    }

    private static function level(array $nodes, ?Query $q): array
    {
        $out = [];
        if ($nodes === []) {
            return $out;
        }
        $depth = $nodes[0]->depth;
        foreach ($nodes as $n) {
            if ($n->depth === $depth && ($q === null || $q->matches($n))) {
                $out[] = $n;
            }
        }
        return $out;
    }
}
