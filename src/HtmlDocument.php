<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * A parsed HTML or XML page: a flat list of tags in document order. Each tag holds only positions in the source; text,
 * attributes and entities are read lazily, when they are asked for, and the values are substrings of the page.
 * Documents are read-only.
 *
 *     $doc = HtmlDocument::parse($html, 'https://example.com/catalog/');
 *     foreach ($doc->css('article.product_pod') as $pod) {
 *         $title = $pod->cssFirst('h3 a')->attr('title');
 *         $price = $pod->findByNameClass(Tag::P, 'price_color')->text();
 *     }
 *     $doc->xpathValue("//dt[.='Price']/following-sibling::dd[1]");
 *
 * @implements \IteratorAggregate<int, HtmlNode>
 */
final class HtmlDocument implements \IteratorAggregate, \Countable
{
    /** @internal */
    public readonly string $source;
    /** @internal */
    public readonly string $url;

    // The tags as parallel arrays, by index in document order. Tag objects are made when they are asked for.
    /**
     * @internal Tag key, or -1 for a name that is not in Tag
     * @var list<int>
     */
    public readonly array $keys;
    /**
     * @internal the lower-case name of a tag that is not in Tag, "" for the others
     * @var list<string>
     */
    public readonly array $customs;
    /**
     * @internal the index of the enclosing tag, -1 at the top level
     * @var list<int>
     */
    public readonly array $parents;
    /**
     * @internal the nesting depth, 0 at the top level
     * @var list<int>
     */
    public readonly array $depths;
    /**
     * @internal the opening '<'
     * @var list<int>
     */
    public readonly array $starts;
    /**
     * @internal the last '>': of the end tag when there is one, otherwise of the opening tag
     * @var list<int>
     */
    public readonly array $ends;
    /**
     * @internal right after the opening tag; 0 when the tag is not closed
     * @var list<int>
     */
    public readonly array $innerStarts;
    /**
     * @internal the last byte before the end tag; 0 when the tag is not closed
     * @var list<int>
     */
    public readonly array $innerEnds;
    /** @internal the number of tags */
    public readonly int $size;
    /** whether the page has a pre, listing or plaintext (see hasPre) */
    private ?bool $hasPre = null;

    /**
     * @internal Whether the page has a pre, listing or plaintext, looked up once: most pages have none, and then text()
     * does not look for one around each tag.
     */
    public function hasPre(): bool
    {
        if ($this->hasPre === null) {
            $keys = array_flip($this->keys);
            $this->hasPre = isset($keys[TagNames::KEYS['pre']]) || isset($keys[TagNames::KEYS['listing']])
                || isset($keys[TagNames::KEYS['plaintext']]);
        }
        return $this->hasPre;
    }

    /**
     * @internal the tag objects made so far
     * @var array<int, HtmlNode>
     */
    public array $made = [];
    /** @internal sibling links and positions, built by the first selector that needs them */
    public ?CssTree $cssTree = null;
    private ?Url $base = null;
    private bool $baseParsed = false;

    private function __construct(string $source, string $url)
    {
        $this->source = $source;
        $this->url = $url;
        [$this->keys, $this->customs, $this->parents, $this->depths, $this->starts, $this->ends, $this->innerStarts,
            $this->innerEnds] = Parser::parseTags($source);
        $this->size = count($this->keys);
    }

    /**
     * Parses an HTML or XML page given as a UTF-8 string (a leading byte order mark is skipped). With the page URL,
     * relative links (HtmlNode::href(), HtmlNode::src()) are resolved against it.
     */
    public static function parse(string $html, string $url = ''): self
    {
        if (str_starts_with($html, "\xEF\xBB\xBF")) {
            $html = substr($html, 3);
        }
        return new self($html, $url);
    }

    /** @internal the page URL parsed once, for resolving relative links */
    public function base(): ?Url
    {
        if (!$this->baseParsed) {
            $this->base = Links::absoluteUrl($this->url);
            $this->baseParsed = true;
        }
        return $this->base;
    }

    /** The page source. */
    public function source(): string
    {
        return $this->source;
    }

    /** The page URL given to parse(), or "". */
    public function url(): string
    {
        return $this->url;
    }

    /**
     * Every tag (comments included) in document order.
     *
     * @return list<HtmlNode>
     */
    public function nodes(): array
    {
        $out = [];
        for ($i = 0; $i < $this->size; $i++) {
            $out[] = $this->made[$i] ??= new HtmlNode($this, $i);
        }
        return $out;
    }

    /** The number of tags (comments included). */
    public function size(): int
    {
        return $this->size;
    }

    public function count(): int
    {
        return $this->size;
    }

    /** The tag at index $i in document order, or null when there is none. */
    public function node(int $i): ?HtmlNode
    {
        if ($i < 0 || $i >= $this->size) {
            return null;
        }
        return $this->made[$i] ??= new HtmlNode($this, $i);
    }

    /** @internal the tag at an index that exists */
    public function at(int $i): HtmlNode
    {
        return $this->made[$i] ??= new HtmlNode($this, $i);
    }

    /** @return \Generator<int, HtmlNode> */
    public function getIterator(): \Generator
    {
        for ($i = 0; $i < $this->size; $i++) {
            yield $i => $this->made[$i] ??= new HtmlNode($this, $i);
        }
    }

    // ----- search -----

    /** The first tag in the document that matches the query, or null. */
    public function find(Query $q): ?HtmlNode
    {
        return $q->findIn($this, 0, PHP_INT_MAX);
    }

    /**
     * All tags in the document that match the query.
     *
     * @return list<HtmlNode>
     */
    public function findAll(Query $q): array
    {
        return $q->findAllIn($this, 0, PHP_INT_MAX);
    }

    /**
     * The tags that match a CSS selector (as querySelectorAll). Throws CssSelectorException on an invalid selector.
     *
     * @return list<HtmlNode>
     */
    public function css(string $selector): array
    {
        return CssQuery::cached($selector)->all($this);
    }

    /** The first tag that matches a CSS selector, or null. */
    public function cssFirst(string $selector): ?HtmlNode
    {
        return CssQuery::cached($selector)->first($this);
    }

    /**
     * The tags an XPath expression selects. Throws XPathException on an invalid expression or one that gives
     * a number, string or boolean (use xpathValue()).
     *
     * @return list<HtmlNode>
     */
    public function xpath(string $expression): array
    {
        return XPathQuery::cached($expression)->nodes($this);
    }

    /** The first tag an XPath expression selects, or null. */
    public function xpathFirst(string $expression): ?HtmlNode
    {
        return $this->xpath($expression)[0] ?? null;
    }

    /**
     * The values an XPath expression selects: decoded attributes, text(), visible text of tags, or the result of
     * count(), string(), ... as one value.
     *
     * @return list<string>
     */
    public function xpathValues(string $expression): array
    {
        return XPathQuery::cached($expression)->values($this);
    }

    /** The first value an XPath expression selects, or "". */
    public function xpathValue(string $expression): string
    {
        return XPathQuery::cached($expression)->value($this) ?? '';
    }

    /**
     * All forms of the document, in document order.
     *
     * @return list<HtmlForm>
     */
    public function forms(): array
    {
        return array_map(static fn (HtmlNode $f): HtmlForm => new HtmlForm($f), $this->findAll(Query::by(Tag::Form)));
    }

    // ----- Sanitize -----

    /**
     * The whole document as safe HTML, to put in a page (comments, posts, e-mails, scraped content): only the allowed
     * tags, attributes, URL schemes and CSS properties are kept, see SanitizeOptions.
     *
     * - The result is written anew, never copied: kept tags by their lower-case names with their kept attributes in
     *   double quotes, text and attribute values decoded and escaped, every opened element closed (and the end tags a
     *   browser would imply written where it would imply them). Comments, end tags without a start and broken markup
     *   give nothing.
     * - Scripts, event handlers (on*), javascript: and other URLs with a scheme that is not allowed, CSS with url() or
     *   expression(), svg, math, style, template and the other tags whose content a browser does not read as HTML are
     *   never written.
     * - A tag that is not allowed is left out and its text stays; script, style, form controls, frames, media and the
     *   like are left out with their content (SanitizeOptions::$removedWithContent).
     * - With a page URL (HtmlDocument::parse($html, $url)) relative links and images are made absolute.
     *
     * One pass over the tags as the parser recorded them; the time grows linearly with the size of the HTML.
     *
     *     $safe = HtmlDocument::parse($userHtml)->sanitize();
     *
     *     $options = new SanitizeOptions(linkRel: 'nofollow noopener');
     *     unset($options->allowedAttributes['style']);
     *     $comment = HtmlDocument::parse($userHtml, 'https://example.com/post/1')->sanitize($options);
     */
    public function sanitize(?SanitizeOptions $options = null): string
    {
        return Sanitizer::document($this, $options);
    }

    // ----- Structured data -----

    /**
     * The JSON-LD of the page: the items of its <script type="application/ld+json"> blocks (schema.org products,
     * offers, breadcrumbs, articles, organizations...), with the blocks that could not be read in
     * StructuredData::$errors. Nothing is thrown.
     *
     * - Arrays and "@graph" are opened into items; a block of "@context" only gives none.
     * - The mistakes sites make are put right: raw line breaks and \' in strings, trailing commas and semicolons,
     *   comments, <!-- --> and CDATA around the JSON, several objects one after another, a block escaped as HTML.
     * - Each item keeps its JSON as the page wrote it (property order, numbers as text): StructuredItem::$value.
     * - With a page URL (HtmlDocument::parse($html, $url)) StructuredItem::getUrl() gives absolute addresses.
     *
     *     $data = HtmlDocument::parse($html, 'https://shop.example.com/p/1')->jsonLd();
     *     foreach ($data->findAll('Product') as $product) {
     *         $offer = $product->getItem('offers');
     *         echo $product->getString('name'), ': ', $offer?->getDecimal('price'), ' ', $offer?->getString('priceCurrency');
     *     }
     */
    public function jsonLd(): StructuredData
    {
        return JsonLdReader::read($this);
    }

    // ----- Article -----

    /**
     * The main content of the page, by the method of Mozilla's Readability (the reader view of Firefox): the article
     * without the menus, sidebars, comments, ads and footers around it, with its title, author, date, site and image.
     * Null for a page in which no text was found.
     *
     * The page is not changed: the parts that are not the article are marked in the tag list, its text is counted in
     * one pass, and the article is written as clean HTML by the sanitizer (ReadableArticle::$content), from which
     * ReadableArticle::markdown() and ReadableArticle::textContent() are made. Parse the page with its URL to get
     * absolute links and images.
     *
     *     $doc = HtmlDocument::parse($html, 'https://example.com/news/1');
     *     if ($doc->isProbablyReadable() && ($article = $doc->article()) !== null) {
     *         echo "{$article->title} by {$article->byline}, {$article->publishedTime}\n";
     *         file_put_contents('article.md', $article->markdown());
     *     }
     */
    public function article(): ?ReadableArticle
    {
        return ArticleExtractor::extract($this);
    }

    /**
     * A quick test of whether the page has an article to take: enough paragraphs of text that are shown and are not in
     * parts that look like sidebars or comments (Readability's isProbablyReaderable). Much faster than article(): use
     * it to pass over lists, search results and other pages without an article.
     *
     * @param int $minContentLength a paragraph counts when it has at least this many chars of text
     * @param float $minScore the page is readable when the paragraphs give more than this; each one gives the square
     *     root of its length less $minContentLength
     */
    public function isProbablyReadable(int $minContentLength = 140, float $minScore = 20): bool
    {
        return ArticleExtractor::isProbablyReadable($this, $minContentLength, $minScore);
    }

    // ----- Markdown -----

    /**
     * The whole document as Markdown: headings, lists, links, images, tables, code blocks, quotes and emphasis
     * (CommonMark with the GitHub tables, strikethrough and task lists).
     *
     * - Only what a browser shows is text: head, script, style, noscript, template, comments, svg and form controls are
     *   left out.
     * - Whitespace is collapsed as a browser collapses it; lines end with LF, and the result has no line break at its
     *   start or end.
     * - Text is escaped only where Markdown would read it as its own: snake_case, 2 * 3 and [1] stay as they are,
     *   *text* or a line that starts with # or 1. get a backslash.
     * - Links and images are absolute when the document has a page URL, as href() gives them; a link without an
     *   address, with "#" or with a script is written as its text.
     * - A table of data is written as a table (colspan and rowspan as empty cells, an empty heading row when it has
     *   none); a table used for the layout of a page as the blocks in its cells.
     *
     * The conversion reads the tags as the parser recorded them and makes no object per tag; its time grows linearly
     * with the size of the page on any markup.
     *
     *     $doc = HtmlDocument::parse($html, 'https://example.com/post/1');
     *     $page = $doc->markdown();
     *     $table = $doc->cssFirst('table.specs')?->markdown();   // "| Name | Value |\n| --- | --- |\n| ..."
     *     $plain = $doc->markdown(new MarkdownOptions(links: false, images: false));
     */
    public function markdown(?MarkdownOptions $options = null): string
    {
        return Markdown::document($this, $options);
    }

    /** @var array{?string, ?string}|null */
    private ?array $pagePrefixes = null;

    /**
     * @internal The address of the site and of the folder of the page ("https://example.com" for "/a/b",
     * "https://example.com/dir/" for "a/b"), for links that are a plain path; null when the page has no URL such links
     * can be put after. Made once per document, by resolving two links in the usual way.
     *
     * @return array{?string, ?string}
     */
    public function pagePrefixes(): array
    {
        if ($this->pagePrefixes === null) {
            $base = $this->base();
            $prefix = function (string $link) use ($base): ?string {
                $resolved = Links::correctLink($link, $this->url, $base);
                return str_ends_with($resolved, $link) ? substr($resolved, 0, -strlen($link)) : null;
            };
            $this->pagePrefixes = $base === null ? [null, null] : [$prefix('/x'), $prefix('x')];
        }
        return $this->pagePrefixes;
    }

    // <shortcuts document>
    // Generated by tools/gen.php; do not edit by hand.

    /** Returns the first tag with the id in the document, or null. */
    public function findById(string $id): ?HtmlNode
    {
        if ($id === '') {
            return null;
        }
        return $this->find(Query::any()->id($id));
    }

    /** Returns the first tag with the name in the document, or null. */
    public function findByName(Tag|string $name): ?HtmlNode
    {
        return $this->find(Query::by($name));
    }

    /** Returns the first tag with the name and the inner HTML in the document, or null. */
    public function findByNameBody(Tag|string $name, string $body): ?HtmlNode
    {
        return $this->find(Query::by($name)->body($body));
    }

    /** Returns the first tag with the name and the decoded attribute value in the document, or null. */
    public function findByNameAttribute(Tag|string $name, string $attribute, string $value): ?HtmlNode
    {
        return $this->find(Query::by($name)->attr($attribute, $value));
    }

    /** Returns the first tag with the name and the class in the document, or null. */
    public function findByNameClass(Tag|string $name, string $cls): ?HtmlNode
    {
        return $this->find(Query::by($name)->hasClass($cls));
    }

    /** Returns the first tag with the name, the class and the inner HTML in the document, or null. */
    public function findByNameClassBody(Tag|string $name, string $cls, string $body): ?HtmlNode
    {
        return $this->find(Query::by($name)->hasClass($cls)->body($body));
    }

    /** Returns the first tag with the name, and the class and visible text when they are not empty in the document, or null. */
    public function findByNameClassText(Tag|string $name, string $cls, string $text): ?HtmlNode
    {
        return $this->find(Query::optText(Query::optClass(Query::by($name), $cls), $text));
    }

    /** Returns the first tag with the name, and the id and visible text when they are not empty in the document, or null. */
    public function findByNameIdText(Tag|string $name, string $id, string $text): ?HtmlNode
    {
        return $this->find(Query::optText(Query::optId(Query::by($name), $id), $text));
    }

    /** Returns the first tag with the name and the visible text in the document, or null. */
    public function findByNameText(Tag|string $name, string $text): ?HtmlNode
    {
        return $this->find(Query::by($name)->text($text));
    }

    /** Returns the first tag with the name and the id in the document, or null. */
    public function findByNameId(Tag|string $name, string $id): ?HtmlNode
    {
        return $this->find(Query::by($name)->id($id));
    }

    /** Returns the first tag with the name whose id starts with the prefix in the document, or null. */
    public function findByNameIdStartsWith(Tag|string $name, string $idPrefix): ?HtmlNode
    {
        return $this->find(Query::by($name)->idStartsWith($idPrefix));
    }

    /** Returns the first tag with the name whose inner HTML starts with the prefix in the document, or null. */
    public function findByNameBodyStartsWith(Tag|string $name, string $bodyPrefix): ?HtmlNode
    {
        return $this->find(Query::by($name)->bodyStartsWith($bodyPrefix));
    }

    /** Returns the first tag with the name whose visible text starts with the prefix in the document, or null. */
    public function findByNameTextStartsWith(Tag|string $name, string $textPrefix): ?HtmlNode
    {
        if ($textPrefix === '') {
            return null;
        }
        return $this->find(Query::by($name)->textStartsWith($textPrefix));
    }

    /** Returns the first tag with the name and the class whose visible text starts with the prefix in the document, or null. */
    public function findByNameClassTextStartsWith(Tag|string $name, string $cls, string $textPrefix): ?HtmlNode
    {
        if ($textPrefix === '') {
            return null;
        }
        return $this->find(Query::by($name)->hasClass($cls)->textStartsWith($textPrefix));
    }

    /** Returns the first tag with the name and the itemprop in the document, or null. */
    public function findByNameItemprop(Tag|string $name, string $itemprop): ?HtmlNode
    {
        return $this->find(Query::by($name)->attr(Attr::ITEMPROP, $itemprop));
    }

    /**
     * Returns all tags with the name in the document.
     *
     * @return list<HtmlNode>
     */
    public function findAllByName(Tag|string $name): array
    {
        return $this->findAll(Query::by($name));
    }

    /**
     * Returns all tags with the name and the decoded attribute value in the document.
     *
     * @return list<HtmlNode>
     */
    public function findAllByNameAttribute(Tag|string $name, string $attribute, string $value): array
    {
        return $this->findAll(Query::by($name)->attr($attribute, $value));
    }

    /**
     * Returns all tags with the name and the class in the document.
     *
     * @return list<HtmlNode>
     */
    public function findAllByNameClass(Tag|string $name, string $cls): array
    {
        return $this->findAll(Query::by($name)->hasClass($cls));
    }

    /**
     * Returns all tags with the name and the id in the document.
     *
     * @return list<HtmlNode>
     */
    public function findAllByNameId(Tag|string $name, string $id): array
    {
        return $this->findAll(Query::by($name)->id($id));
    }

    /**
     * Returns all tags with the name whose id starts with the prefix in the document.
     *
     * @return list<HtmlNode>
     */
    public function findAllByNameIdStartsWith(Tag|string $name, string $idPrefix): array
    {
        return $this->findAll(Query::by($name)->idStartsWith($idPrefix));
    }

    /**
     * Returns all tags with the name and the itemprop in the document.
     *
     * @return list<HtmlNode>
     */
    public function findAllByNameItemprop(Tag|string $name, string $itemprop): array
    {
        return $this->findAll(Query::by($name)->attr(Attr::ITEMPROP, $itemprop));
    }

    /**
     * Returns all tags with the name whose inner HTML starts with the prefix in the document.
     *
     * @return list<HtmlNode>
     */
    public function findAllByNameBodyStartsWith(Tag|string $name, string $bodyPrefix): array
    {
        return $this->findAll(Query::by($name)->bodyStartsWith($bodyPrefix));
    }
    // </shortcuts document>
}
