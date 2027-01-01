# fasthtmlparser for PHP

[![CI](https://github.com/romanti3172/fasthtmlparser-php/actions/workflows/ci.yml/badge.svg)](https://github.com/romanti3172/fasthtmlparser-php/actions/workflows/ci.yml)
[![Packagist](https://img.shields.io/packagist/v/z3l/fasthtmlparser)](https://packagist.org/packages/z3l/fasthtmlparser)

PHP port of [z3l.FastHtmlParser](https://github.com/romanti3172/z3l.FastHtmlParser): a fast HTML / XML parser for
scraping, with **XPath 1.0** and **CSS selectors**. It is built for extracting data, not for building a DOM: a page
becomes a flat list of tags that hold only positions in the source. Text, attributes and entities are read when you
ask for them, and the values are substrings of the page.

**[fasthtmlparser.com](https://fasthtmlparser.com)** · [Documentation](https://fasthtmlparser.com/docs) · [Benchmarks](#benchmarks) · [License](#license)

## Features

- **CSS selectors and XPath 1.0**: `$doc->css(...)`, `$doc->xpath(...)`, compiled and cached.
- **Text as a reader sees it**, attributes decoded, links made absolute.
- **Forms** as a browser submits them: `$form->fields(null)`.
- **HTML to Markdown** with tables, lists and code blocks: `$doc->markdown()`.
- **Article extraction** by the method of Mozilla's Readability: `$doc->article()`.
- **HTML sanitizer** for untrusted markup: `$doc->sanitize()`.
- **JSON-LD**: the schema.org products, prices and articles of a page: `$doc->jsonLd()`.
- **The same results** as the .NET original and the ports to [other languages](https://fasthtmlparser.com/#languages), checked on the same test pages.

## Install

```
composer require z3l/fasthtmlparser
```

No dependencies. PHP 8.1 or later. With `ext-mbstring` (installed almost everywhere) names and `lower-case()` /
`upper-case()` fold non-ASCII letters too; without it they fold ASCII only.

## Quick start

```php
use Z3l\FastHtmlParser\HtmlDocument;

$html = '<article class="book"><h3><a href="b/1">A Light in the Attic</a></h3><p class="price">£51.77</p></article>';
$doc = HtmlDocument::parse($html, 'https://example.com/');

foreach ($doc->css('article.book') as $book) {
    $link = $book->cssFirst('h3 a');
    echo $link->text(), ' ', $link->href(), ' ', $book->cssFirst('p.price')->text(), "\n";
}
echo $doc->markdown();
```

## Documentation

- [Documentation](https://fasthtmlparser.com/docs) and [guides](https://fasthtmlparser.com/guides): HTML to Markdown, article
  extraction, JSON-LD.
- Try it without installing: [the tag tree, CSS and XPath of any page](https://fasthtmlparser.com/#try), [a page as Markdown for RAG](https://fasthtmlparser.com/html-to-markdown-for-rag).
- Below: [the API in one page](#the-api-in-one-page), [forms](#forms), [markdown](#markdown), [sanitizing HTML](#sanitizing-html), [structured data (JSON-LD)](#structured-data-json-ld), [article extraction](#article-extraction),
  [benchmarks](#benchmarks).

## The API in one page

```php
use Z3l\FastHtmlParser\{Attr, Html, HtmlDocument, Query, Tag, XPathQuery};

$doc = HtmlDocument::parse($page, 'https://example.com/catalog/'); // UTF-8; a byte order mark is skipped

// CSS selectors, as querySelectorAll / querySelector / matches
foreach ($doc->css('article.product_pod') as $pod) {
    $title = $pod->cssFirst('h3 a')->attr('title');
    $price = $pod->cssFirst('p.price_color')->text();
}
$doc->cssFirst('ul#menu > li:last-child a')->attr('href');
$doc->css('tr:has(> td.price)');
$card->css('> span'); // the children of $card

// XPath 1.0
$doc->xpath("//div[@class='card']//span[@class='price']");
$doc->xpathValues("//a[contains(@href, '/product/')]/@href");
$doc->xpathValue("//dt[.='Price']/following-sibling::dd[1]");
$doc->xpathValue('count(//table//tr)'); // "12"

// compile once, reuse on any number of pages
$titles = XPathQuery::compile('//article//h3/a/@title');
$titles->values($doc);

// search by name, class, id, attribute, text
foreach ($doc->findAll(Query::by(Tag::Article)->hasClass('product_pod')) as $pod) {
    $pod->find(Query::by(Tag::P)->hasClass('price_color'))->text();
}

// one-call shortcuts (findByName*, findAllByName*, isName*, parentByName, nextSiblingByName, attribute*, ...)
$pod = $doc->findByNameClass(Tag::Article, 'product_pod');
$pod->findByNameItemprop(Tag::Span, 'price')->text();
$doc->findByNameText(Tag::Dt, 'Price')->nextSiblingByName(Tag::Dd)->text();
$doc->findByNameClass('my-widget', 'x'); // any name works as a string

// reading a tag
$tag->text();              // visible text, entities decoded
$tag->textLineBreaks();    // <br> and block elements → new line, <p> and headings → paragraph
$tag->attr(Attr::DATA_SRC); // decoded value; attrRaw(): as written; hasAttr(), attrs()
$tag->href();              // absolute URL, resolved against the page URL; src() for src
$tag->hrefMailTo();        // the address of a mailto: link; hrefTelephone() for tel:
$tag->source();            // the opening tag without '<' and '>'
foreach ($tag->attributes() as $a) { // every attribute in source order, as a browser reads them
    $a->name; $a->value;   // name in lower case, value decoded; $a->body(): as written; $a->hasValue()
}
$tag->name(); $tag->tag(); $tag->depth(); $tag->index(); $tag->start(); $tag->end();

// navigation
$tag->parent(); $tag->children(); $tag->nextSibling(); $tag->previousSibling(); $tag->next(); $tag->previous();
$tag->parentMatching(Query::by(Tag::Table));
$tag->textAfterUntil(Query::by(Tag::Br)); // the source between the tag and the next <br>
```

Queries: `Query::by(Tag::Div)`, `Query::by('custom-tag')` or `Query::any()`, then `->hasClass`, `->id`, `->attr`,
`->text`, `->idStartsWith`, `->textStartsWith`, `->body`, `->bodyStartsWith`, `->source`. Queries are immutable.
`Tag` (a string-backed enum: `Tag::Div->value` is `"div"`) and `Attr` (string constants; `Attr::CLASS_` for `class`,
which cannot name a constant) cover about 250 tag and 230 attribute names (HTML, SVG, MathML, RSS, Atom, sitemap);
any other name works as a string. Every method that takes a tag name takes a `Tag` or a `string`.

A missing tag is `null`; a missing value is `""`. The string methods (`css`, `xpath`, ...) compile and cache the query
and throw `CssSelectorException` / `XPathException` (both `InvalidArgumentException`s) on an invalid one; `xpath()` on
an expression that gives a number or string throws an `XPathException` (use `xpathValue`). `Html::toText`,
`Html::toTextLineBreaks` and `Html::decode` work on HTML fragments. A document is a `Countable` and iterable list of
its tags.

Documents are read-only. `CssQuery` and `XPathQuery` are immutable. The tags are kept as arrays of positions; a tag
object (`HtmlNode`) is made the first time a search, a selector or `node($i)` returns it.

CSS: type, `*`, `#id`, `.class`, attribute selectors with all operators and the `i` / `s` flags, the four combinators,
selector lists, `:first-child`, `:last-child`, `:only-child`, `:*-of-type`, `:nth-child(An+B [of S])` and its
relatives, `:not()`, `:is()`, `:where()`, `:has()`, `:empty`, `:root`, `:scope`, `:link`, `:checked`, `:disabled`,
`:enabled`, `:required`, `:optional`, `:contains("text")`. XPath: all axes except namespace, predicates, `|`, the
operators and all XPath 1.0 functions, plus `ends-with()`, `lower-case()`, `upper-case()`. HTML rules apply: names are
case-insensitive, the string-value of an element is its visible text, attribute values and text are decoded.

Parsing follows what a browser makes of the page where it matters for scraping: HTML5 optional end tags (`<li>`, `<p>`,
`<td>`, `<tr>`, `<option>` without end tags give the same elements as a browser), raw text in `<script>`, `<style>`,
`<textarea>`, `<title>`, comments as HTML5 reads them, void elements, nesting flattened past 512 levels, all 2125
named entities, CR LF read as LF. XML documents (RSS, Atom, sitemaps) are parsed by XML rules. Not done: full HTML5
tree construction (no implied `<tbody>` or `<html>`), and documents are read-only.

## Forms

`form()` gives the form of a tag (the `<form>` itself or the form a control belongs to), `forms()` all forms of the
page (or inside a tag). `fields($submitter)` returns what a browser sends when the form is submitted: `[name, value]`
pairs in document order, since a name can repeat.

```php
$form = $doc->find(Query::by(Tag::Form)->id('form1'))->form();

$form->action();   // absolute URL
$form->method();   // "get" / "post"
$form->fields();   // [['__VIEWSTATE', '...'], ['__EVENTVALIDATION', '...'], ['txtSearch', 'phone']]

// an ASP.NET postback: send the clicked button too
$button = $doc->find(Query::by(Tag::Input)->attr('name', 'btnSearch'));
$body = HtmlForm::encode($form->fields($button)); // urlencoded, in document order
```

As in a browser: controls without a name and disabled ones (also inside `<fieldset disabled>`) are left out, a checkbox
or radio button is sent only when checked (with its value or `on`), a `select` sends its selected option or the first
enabled one, an option without `value` sends its text, a `textarea` its text, line breaks are sent as CR LF, controls
outside the form with `form="id"` belong to it, and submit buttons are sent only as the submitter (an image button
sends `name.x=0` and `name.y=0`). File inputs are left out. `controls()` lists the controls of the form, `enctype()`
gives the encoding. `HtmlForm::encode()` keeps the order and the repeated names, which `http_build_query()` would not.

## Markdown

`markdown()` gives a page, or any part of it, as Markdown: for a language model, a search index, a note to keep.

```php
use Z3l\FastHtmlParser\{Html, HtmlDocument, MarkdownOptions, Query, Tag};

$doc = HtmlDocument::parse($html, 'https://example.com/blog/post');

$page = $doc->markdown();                                     // the whole page
$article = $doc->find(Query::by(Tag::Article))?->markdown();  // one part of it
$specs = $doc->cssFirst('table.specs')?->markdown();          // "| Name | Value |\n| --- | --- |\n| ..."

// only the text and its structure: less to read for a language model
$text = $doc->find(Query::by(Tag::Main))?->markdown(new MarkdownOptions(links: false, images: false));

Html::toMarkdown('<h2>Title</h2><p>Some <b>bold</b> text</p>');   // "## Title\n\nSome **bold** text"
```

- Headings, paragraphs, line breaks, emphasis, strikethrough, quotes, rules, nested lists (numbered from their `start`,
  task lists with checkboxes), definition lists, code spans, code blocks with their language (`class="language-…"`),
  links and images with their titles.
- A table of data becomes a GitHub table: `colspan` and `rowspan` keep the columns in place, and a table without
  a heading row gets an empty one. A table that only lays out a page (a table inside it, a single column,
  `role="presentation"`) is written as the blocks in its cells.
- Only what a browser shows: `head`, `script`, `style`, `noscript`, `template`, comments, `svg` and form controls
  are left out.
- Links and images are absolute when the document has a page URL, the same addresses as `href()` / `src()` give.
  An image that a script loads on scroll is taken from `data-src`; a link without an address or with a script
  is written as its text.
- Text gets a backslash only where Markdown would read it as its own: `snake_case`, `2 * 3`, `[1]` and `AT&T` stay as
  they are; `*text*`, or a line that starts with `#`, `-` or `1.`, is escaped.
- The Markdown renders as the page reads. Emphasis that Markdown would not take for emphasis (`**Note:**text`,
  `文**「字」**文`) gets an empty comment next to it, two lists in a row get different markers, a link around
  several blocks becomes a link in each of them.
- One pass over the parsed tags, no object per tag, linear time on any markup. Lines end with LF; the result has
  no line break at its start or end. `Html::toMarkdown()` converts a fragment without a page URL: links stay as
  written.

The output is byte for byte the output of the .NET version (see below), so the same page gives the same Markdown in
every language.

## Sanitizing HTML

`sanitize()` makes untrusted HTML (comments, posts, e-mails, scraped pages) safe to put in a page.

```php
use Z3l\FastHtmlParser\{Html, HtmlDocument, SanitizeOptions};

$safe = Html::sanitize('<p onclick="steal()">Hi <script>alert(1)</script></p>');   // "<p>Hi </p>"

$options = new SanitizeOptions(linkRel: 'nofollow noopener');   // every link gets this rel
unset($options->allowedAttributes['style']);
$options->allowedTags['iframe'] = true;                          // video embeds
unset($options->removedWithContent['iframe']);
$comment = HtmlDocument::parse($html, 'https://example.com/post/1')->sanitize($options);   // relative links made absolute

$part = $doc->cssFirst('article')?->sanitize();                  // one tag with its content
```

- Only the allowed tags, attributes, URL schemes (`http`, `https`, `mailto`, `tel`, relative) and CSS properties
  with plain values are kept. Every set of `SanitizeOptions` is an array keyed by name that starts with the defaults
  (`SanitizeOptions::DEFAULT_TAGS`, ...) and can be changed in place or given to the constructor; the switches are
  `allowDataAttributes`, `allowDataImages` (`data:image/png` and the like in `img src`), `absoluteUrls` and `linkRel`.
  A tag that is not allowed is left out and its text stays; `script`, `style`, form controls, frames and media go with
  their content.
- Never kept, whatever the options say: event handlers, `srcdoc`, `script`, `style`, `template`, `noscript`, `svg`,
  `math` and the other tags whose content a browser does not read as HTML. Hidden schemes (`JaVaScRiPt:`,
  `jav&#x09;ascript:`, entities, control chars) are found; CSS with `url(`, `expression` or escapes is dropped.
- The result is written anew: lower-case tags, attributes in double quotes, every text and value escaped, every
  element closed and the end tags a browser would imply written where it would imply them. On random broken markup
  the HTML5 parser of PHP 8.4 (`Dom\HTMLDocument`) finds only allowed elements and attributes in the result, and
  sanitizing it again changes nothing (`SanitizeTest`).
- One pass over the parsed tags, linear time on any markup (100,000 nested or unclosed tags: `SanitizeHardeningTest`).
  `Html::sanitize()` sanitizes a fragment without a page URL: links stay as written.

The output is byte for byte the output of the .NET version (see below).

| Sanitize with the default policy | fasthtmlparser | HTML Purifier | symfony/html-sanitizer |
|---|---:|---:|---:|
| A comment, 1 KB | **185 μs**, 16 KB | 1.02 ms, 56 KB | 397 μs, 1.1 MB |
| quotes, 11 KB | **1.48 ms**, 89 KB | 6.79 ms, 251 KB | 3.14 ms, 1.3 MB |
| laptops, 38 KB | **3.49 ms**, 132 KB | 16.46 ms, 652 KB | 7.91 ms, 1.6 MB |
| books, 51 KB | **4.80 ms**, 220 KB | 23.66 ms, 775 KB | 11.38 ms, 1.6 MB |

PHP 8.4 with the JIT, Ryzen 7 3800X; time per call and the peak of PHP memory in a call; `php bench.php 2 sanitize`
(see Benchmarks).

## Structured data (JSON-LD)

`jsonLd()` reads the `<script type="application/ld+json">` blocks of a page: the products, offers, breadcrumbs,
articles and organizations it describes for search engines.

```php
use Z3l\FastHtmlParser\{Html, HtmlDocument};

$data = HtmlDocument::parse($html, 'https://shop.example.com/p/1')->jsonLd();

if ($product = $data->find('Product')) {              // at the top, in "@graph" or inside another item
    $offer = $product->getItem('offers');
    echo $product->getString('name'), ': ', $offer?->getDecimal('price'), ' ', $offer?->getString('priceCurrency');
    echo $product->getUrl('image');                    // absolute with the page URL, from a string or an ImageObject
}
foreach ($data->find('BreadcrumbList')?->getItems('itemListElement') ?? [] as $crumb) {
    echo $crumb->getString('name') ?? $crumb->getItem('item')?->getString('name');
}

$price = Html::jsonLd($html, $url)->find('Offer')?->getDecimal('price');   // the same in one call
```

- `$data->items` are the items at the top of the blocks (arrays and `"@graph"` opened, a block of `"@context"` only
  gives none); `find()` / `findAll()` find a type at any depth, compared without the schema.org prefix and the case;
  `findById()` and `getItems()` follow `{"@id"}` references. `$data->errors` names the blocks that could not be read
  (`StructuredDataError`: `position` of the `<script` in bytes, `message`); nothing is thrown.
- A `StructuredItem` has `types` (without `https://schema.org/`), `id`, `position`, `source`
  (`StructuredDataSource::JsonLd`) and `value`, and the getters `is()`, `has()`, `getString()`, `getStrings()`,
  `getDecimal()`, `getUrl()`, `getUrls()`, `getItem()`, `getItems()`. They take the different ways sites write one
  thing: `1990` and `"1990"` (and `"1 990,50"`, `"1,990.50"`) give the same `getDecimal()`, a value or an array of
  them, `{"@value": ...}`, `&amp;` and `&nbsp;` in strings decoded.
- `getDecimal()` gives the number as text, as .NET writes a `decimal` (`"1990.50"`, `"86.99"`, 28 places at most):
  no digit is lost to a float; cast it or give it to bcmath as you need.
- `value` is the item as the page wrote it, a `JsonObject`: the properties in their order, a property written twice
  kept twice (`get()` gives the last one, as JSON readers do), numbers as `JsonNumber` with their text. `toArray()`
  gives it in the form of `json_decode($json, true)`, `json()` writes it as JSON again. `json_decode` cannot be used
  for this: it turns numbers into floats and keeps only the last of a repeated property.
- A block that is not JSON is read again with the usual mistakes put right: raw line breaks and bad escapes (`\'`)
  in strings, trailing commas and semicolons, comments, `<!-- -->` and CDATA around the JSON, several objects in one
  block, a block escaped as HTML (`{&quot;@type&quot;...`). The JSON reader is the port's own and accepts exactly what
  System.Text.Json accepts with the options of the .NET version (64 levels at most); hostile blocks (100,000 `[`, a
  string of a megabyte) take linear time.
- The items have the form of JSON-LD whatever the source: microdata and Open Graph will come as calls of their own.

The result is that of the .NET version: the same items, values, getters, errors and `find` results on every
conformance page (see below), and on random pages and nine saved product and news pages checked against .NET itself.

| JSON-LD of a page: HTML → the values of its blocks | fasthtmlparser | Dom\HTMLDocument + json_decode | DOMDocument + json_decode | regex + json_decode |
|---|---:|---:|---:|---:|
| bbc, 374 KB | 2.54 ms, 370 KB | 4.68 ms, 2.6 MB | 9.65 ms, 4 KB | 218 μs, 5 KB |
| engadget, 341 KB | 2.70 ms, 370 KB | 5.13 ms, 2.7 MB | 9.91 ms, 41 KB | 251 μs, 78 KB |
| guardian-1, 1.1 MB | 1.77 ms, 370 KB | 7.66 ms, 3.8 MB | 22.35 ms, 4 KB | 502 μs, 6 KB |
| nike, 797 KB | 4.56 ms, 690 KB | 8.67 ms, 4.1 MB | 18.61 ms, 83 KB | 567 μs, 103 KB |
| nytimes-5, 922 KB | 1.92 ms, 210 KB | 6.53 ms, 3.5 MB | 16.20 ms, 31 KB | 450 μs, 49 KB |
| schema-org-context-object, 448 KB | 1.83 ms, 218 KB | 4.20 ms, 2.6 MB | 9.63 ms, 42 KB | 334 μs, 76 KB |
| theverge, 207 KB | 887 μs, 210 KB | 2.05 ms, 1.9 MB | 4.63 ms, 23 KB | 153 μs, 39 KB |
| wikipedia-2, 1016 KB | 13.37 ms, 2.5 MB | 27.06 ms, 10.2 MB | 47.66 ms, 4 KB | 426 μs, 6 KB |
| wikipedia-jsonld, 172 KB | 2.86 ms, 370 KB | 4.58 ms, 2.6 MB | 8.25 ms, 4 KB | 83 μs, 5 KB |

PHP 8.4 with the JIT, Ryzen 7 3800X; time per call and the peak of PHP memory in a call; `php bench.php 2 jsonld`
with the saved pages in `bench/local` (see Benchmarks). The others only find the blocks and `json_decode` them (no
repairs, no items out of `"@graph"`, numbers as floats); the memory of libxml (`DOMDocument`) is not counted by PHP.
The regular expression does not parse the page at all, so it is the fastest, and the first to miss a block (in a
comment, a template, an attribute written otherwise) or to take one that is not there.

## Article extraction

`article()` finds the main content of a page, by the method of Mozilla's Readability (the reader view of Firefox):
the article without the menus, sidebars, comments, ads and footers around it.

```php
use Z3l\FastHtmlParser\{Html, HtmlDocument};

$doc = HtmlDocument::parse($html, 'https://example.com/news/2026/11/foxes');

if ($doc->isProbablyReadable() && ($article = $doc->article()) !== null) {   // the quick test passes over lists
    echo "{$article->title} by {$article->byline}, {$article->publishedTime}\n";
    $markdown = $article->markdown();      // for a language model
    $clean = $article->content;            // clean HTML, safe to show
}

$article = Html::article($html, $url);     // the same in one call; null for "" and for a page without text
```

- `title`, `byline`, `excerpt`, `siteName`, `publishedTime`, `image` from JSON-LD, Open Graph, Twitter and Dublin
  Core metadata, or from the page itself (`<title>` without the site name, a byline, the first paragraph);
  `language` from `<html lang>`. Each is null when it is not found. `{"@id"}` references in JSON-LD are not followed
  here, as in the .NET version: on real pages the publisher they lead to is the company rather than the site, and
  `og:site_name` / `og:image` are what the site meant.
- `content` is the article as clean HTML, written by `sanitize()`: paragraphs, headings, lists, tables of data, links,
  images (lazy ones from `data-src`) and code, absolute with the page URL; `markdown()` and `textContent()` are made
  from it. `length()` is the length of `textContent()` in UTF-16 code units, as .NET and JavaScript count it.
- `isProbablyReadable(int $minContentLength = 140, float $minScore = 20)` is Readability's `isProbablyReaderable`:
  enough paragraphs of shown text outside the parts that look like sidebars; much faster than `article()`.
- The page is not changed: what Readability removes is marked in the tag list, the text is counted in one pass, and
  the time grows linearly with the page also on hostile markup (100,000 nested divs, headings or bylines).
- The result is that of the .NET version byte for byte (every field of the article, see below). On the 130 test pages
  of Mozilla Readability the text of the article matches the one Readability.js gives at 0.99 (mean F1 by words).

| Article of a page: HTML → title, metadata, content | fasthtmlparser | fivefilters/readability.php 4.1 | andreskrey/readability.php 2.1 |
|---|---:|---:|---:|
| all 130 test pages of Mozilla Readability | **1.54 s** | 4.67 s | 4.72 s |
| hukumusume, 24 KB | **11.0 ms**, 539 KB | 49.2 ms, 1.3 MB | 30.9 ms, 48 KB |
| ietf-1, 63 KB | **14.4 ms**, 893 KB | 31.0 ms, 1.4 MB | 16.9 ms, 143 KB |
| medicalnewstoday, 147 KB | 9.25 ms, 900 KB | 43.7 ms, 1.8 MB | **8.67 ms**, 151 KB |
| telegraph, 206 KB | **11.5 ms**, 1.5 MB | 30.7 ms, 2.3 MB | 22.3 ms, 220 KB |
| wikipedia-4, 286 KB | **45.0 ms**, 3.1 MB | 194.9 ms, 2.8 MB | 69.6 ms, 291 KB |
| yahoo-2, 1.6 MB | **22.2 ms**, 2.9 MB | 73.4 ms, 5.9 MB | 107.1 ms, 1.6 MB |
| text like that of Readability.js (mean F1 of words, 130 pages) | **0.990** | 0.985 | 0.936 |

PHP 8.4 with the JIT, Ryzen 7 3800X; time per call (parse included) and the peak of PHP memory in a call;
`FHP_READABILITY_PAGES=<readability>/test/test-pages php bench.php 2 article` (see Benchmarks). fivefilters builds
the page with `Dom\HTMLDocument` (lexbor), andreskrey with `DOMDocument` (libxml2): that memory is not counted by PHP.
andreskrey/readability.php is abandoned and needs psr/log 1, so it is installed apart, in `bench/andreskrey`.
`isProbablyReadable()` of all 130 pages takes 269 ms, fivefilters' `Readerable::isProbablyReaderable()` 443 ms.

## Same results as the .NET version

The conformance tests compare the port with z3l.FastHtmlParser 1.4.1 (.NET) on 121 pages: the test fixtures, the
broken-markup snippets of the .NET cross-check tests, extra edge cases (entities, raw text, comments, XML, custom
elements, 600-deep nesting, Unicode whitespace, links of every kind, line breaks), and every fixture with
`</li> </p> </td> </tr>` left out, plus three copies of each with random end tags dropped, names upper-cased and the
page cut off, and copies saved with CR LF and with a lone CR.

- `ConformanceTest::testTagsTextsAttributesNavigationAndLinks`, every tag (over 15,000): names, parents, depths,
  positions, visible text, text with line breaks, 10 attribute values, the opening tag source, next / previous tag and
  sibling, children, the resolved href and src, mailto: and tel: values, and the text after the tag must be identical.
- `ConformanceTest::testXPathAndCssResults`, 569 queries: every string of the .NET XPath and CSS tests plus extra ones
  for the axes, functions and selectors. Whether each one compiles must be the same (119 are invalid); the 228 XPath
  and 222 CSS queries that compile are run on every page, on the document and from three tags of the page, and every
  CSS selector is also matched against every tag. Selected tags and values must be identical.

- `FeatureConformanceTest`: `attributes()` of every tag, and every form (action, method, enctype, controls, the fields
  with no submitter and with each control as the submitter) and the form of every tag, on the 121 pages above and on
  492 pages made from the HTML of the .NET feature tests; compared with z3l.FastHtmlParser's current sources
  (`testdata/features`, which also holds the data of the features not ported yet).
- `FeatureConformanceTest::testMarkdown`: `markdown()` of each of the 613 pages with the default options, without links
  and images and without images, `Html::toMarkdown()` of the source, and `markdown()` of the first blocks of each kind
  (`article, main, table, ul, ol, blockquote, pre, dl, form, p`) with and without links: 3,065 strings, all identical.
  `MarkdownTest` has the cases of the .NET unit tests and the Markdown the .NET version saved for the fixture pages,
  `MarkdownHardeningTest` the hostile markup (100,000-deep nesting, huge tables, long runs of special chars).
- `FeatureConformanceTest::testSanitize`: `sanitize()` of each of the 613 pages with the default options and with the
  two option sets of `Features.cs` (every switch of `SanitizeOptions` used), `Html::sanitize()` of the source, and
  `sanitize()` of the same blocks: 3,099 strings, all identical. `SanitizeTest` has the XSS cases of the .NET unit
  tests and the random-markup check, `SanitizeHardeningTest` the hostile markup.
- `FeatureConformanceTest::testJsonLd`: `jsonLd()` of each of the 613 pages: every item with its types, id, position
  and value (compared as JSON with the numbers as written), what each getter gives for each of its properties, the
  positions of the blocks that could not be read, `findAll()` of every type and `findById()` of every id on the page:
  all identical. `JsonLdTest` has the cases of the .NET unit tests, the hostile blocks and the limits of `decimal`.
- `FeatureConformanceTest::testArticle`: `isProbablyReadable()` and every field of `article()` (title, byline,
  excerpt, siteName, publishedTime, image, language, content, textContent, length) on each of the 613 pages, and
  `ArticleTest::testMozillaTestPagesGiveTheSameArticlesAsDotNet` the same on the 130 test pages of Mozilla Readability
  (`testdata/features/expected-articles`; the pages are not in this repository: clone github.com/mozilla/readability
  and set `FHP_READABILITY_PAGES` to its `test/test-pages`, as the CI does): all identical. `ArticleTest` has the
  cases of the .NET unit tests and the hostile markup.

All pass, with one documented exception: on the page nested 600 levels deep, where the .NET result depends on the
order of an unstable sort.

PHP strings are UTF-8 bytes, so positions (`start()`, `end()`) are **byte offsets** into the source, as in the Go, Rust
and Python ports: `substr($doc->source(), $tag->start(), ...)` works with them. (.NET, Java and JavaScript count UTF-16
units; the conformance data holds byte offsets, so every port is checked against the same numbers.) XPath counts as
.NET does: `string-length()` gives UTF-16 units (an emoji is 2), `substring()` and `translate()` work on characters.
Intended differences: `textLineBreaks()` joins lines with `"\n"` on every OS (.NET uses `Environment.NewLine`), a
missing value is `""` where .NET returns null (`Html::toMarkdown('')` too), `getDecimal()` gives the text of the
.NET decimal, and a JSON string with an escaped half of a surrogate pair (`"\ud800"`) gives U+FFFD where .NET throws. Links resolved against the page are written
as .NET's `System.Uri` writes them (host in lower case, no default port, readable escapes, the chars of the link kept
as written, a control char or a `:` in the first segment of a relative link too); absolute links are returned as
written.

The expected output in `testdata/conformance` and `testdata/features` is produced by `tools/conformance`, a small .NET
program that references the z3l.FastHtmlParser package; it is shared with the other ports (see
`tools/conformance/README.md`).

## Benchmarks

`cd bench && composer install && php bench.php` (PHP 8.4 with opcache and the tracing JIT, AMD Ryzen 7 3800X, Windows;
median time per call after a one-second warm-up). `Dom\HTMLDocument` is the HTML5 parser built into PHP 8.4 (lexbor);
`DOMDocument` is libxml2's HTML parser; Symfony's DomCrawler 7.4 parses with `Dom\HTMLDocument` on PHP 8.4 and selects
with symfony/css-selector; simple_html_dom is simplehtmldom 2.0-RC2. Before timing, the benchmark checks that every
library extracts exactly the same records.

Parse a page:

| Page | fasthtmlparser | Dom\HTMLDocument | DOMDocument | DomCrawler | simple_html_dom |
|---|---:|---:|---:|---:|---:|
| quotes, 11 KB | **153 μs** | 257 μs | 443 μs | 840 μs | 584 μs |
| laptops, 38 KB | **418 μs** | 754 μs | 1.34 ms | 2.61 ms | 2.67 ms |
| books, 51 KB | **560 μs** | 765 μs | 1.45 ms | 2.33 ms | 3.26 ms |
| books x10, 510 KB | **4.90 ms** | 9.62 ms | 15.46 ms | 26.89 ms | 49.53 ms |
| books without `</li>` `</p>` | **533 μs** | 766 μs | 1.48 ms | 2.41 ms | 2.24 ms |

Scrape a page: parse and extract the records. Books: 20 × title, price, rating; quotes: 10 × text, author, tags.

| Task | fasthtmlparser `find` | CSS | XPath | Dom\HTMLDocument CSS | Dom\XPath | DOMDocument + DOMXPath | DomCrawler CSS | DomCrawler XPath | simple_html_dom |
|---|---:|---:|---:|---:|---:|---:|---:|---:|---:|
| books | **680 μs** | 844 μs | 944 μs | 1.08 ms | 1.20 ms | 2.01 ms | 4.57 ms | 3.18 ms | 2.86 ms |
| quotes | **273 μs** | 330 μs |  | 420 μs |  |  | 1.98 ms |  | 965 μs |

HTML → Markdown: fasthtmlparser parses the page and calls `markdown()`; league/html-to-markdown 5.2 converts the
page with `strip_tags`, `hard_break` and the head, scripts and styles removed. Memory is the peak of one call as PHP
counts it: the DOM that league/html-to-markdown builds lives in libxml2 and is not in its figures.

| Page | fasthtmlparser | league/html-to-markdown | fasthtmlparser memory | league/html-to-markdown memory |
|---|---:|---:|---:|---:|
| quotes, 11 KB | **595 μs** | 4.11 ms | 89 KB | 19 KB |
| laptops, 38 KB | **1.31 ms** | 12.36 ms | 132 KB | 49 KB |
| books, 51 KB | **1.54 ms** | 15.57 ms | 209 KB | 58 KB |
| books x10, 510 KB | **15.92 ms** | 39.78 ms | 1.3 MB | 1.4 MB |
| books without `</li>` `</p>` | **1.77 ms** | 15.98 ms | 209 KB | 54 KB |

The full output is in `bench-results.md`. paquettg/php-html-parser is not included: its last release needs
guzzlehttp/psr7 1.x, which Composer refuses to install because of its security advisories.

## Development

```
composer install
vendor/bin/phpunit                                          # API and conformance tests
php tools/gen.php ../z3l.FastHtmlParser/src/z3l.FastHtmlParser   # tag, attribute and entity tables, shortcuts
cd bench && composer install && php bench.php               # benchmarks (they load the library from ../src)
```

Releases: push a tag `v<version>`; Packagist reads the version from the tag.

- `src/Parser.php`: the scanner and the HTML5 optional-end-tag rules (port of `ParsingCore.cs`); it writes the tags
  into parallel arrays of the document
- `src/Attrs.php`, `src/Decode.php`, `src/Text.php`, `src/TextLines.php`: attributes, character references, visible
  text, text with line breaks
- `src/Markdown.php`: HTML → Markdown in one pass over the tag list (port of `Core/Markdown/MarkdownConverter*.cs`)
- `src/HtmlDocument.php`, `src/HtmlNode.php`, `src/Query.php`: search, navigation and the generated shortcuts;
  `src/Links.php`: href / src; `src/TagAttribute.php`: what `attributes()` returns
- `src/HtmlForm.php`: forms and the fields they submit (port of `HtmlForm.cs`)
- `src/ArticleExtractor.php`, `src/ReadableArticle.php`: article extraction (port of `Core/Readability`,
  `ReadableArticle.cs`)
- `src/JsonLdReader.php`, `src/StructuredData.php`, `src/StructuredItem.php`: JSON-LD (port of `Core/JsonLd`,
  `StructuredData.cs`, `StructuredItem.cs`); `src/Json.php`, `src/JsonObject.php`, `src/JsonNumber.php`: the JSON
  reader and its values; `src/DotNetDecimal.php`: numbers parsed and written as .NET's `decimal`
- `src/CssQuery.php`, `src/CssCompiler.php`: CSS selectors; `src/XPathQuery.php`, `src/XPathCompiler.php`: XPath 1.0
- `src/Tag.php`, `src/TagNames.php`, `src/Attr.php`, `src/Entities.php`: generated by `tools/gen.php` from the C#
  sources
- `bench/`: benchmarks in their own Composer project, so the library has no dependencies

## License

**Source-available.** Free for individuals and for companies with fewer than 100 people and under about USD 1 million
annual revenue, commercial use included. Larger organizations pay once: USD 1,000 for every z3l library, all versions
([commercial license](https://github.com/romanti3172/z3l.FastHtmlParser/blob/main/COMMERCIAL-LICENSE.md),
[pricing](https://fasthtmlparser.com/#pricing)).

The free part is the [PolyForm Small Business License 1.0.0](https://polyformproject.org/licenses/small-business/1.0.0)
(SPDX `PolyForm-Small-Business-1.0.0`) with additional permissions: see [LICENSE.md](LICENSE.md). It is not an
OSI open-source license.
