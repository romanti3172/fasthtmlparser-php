# Changelog

Releases before this file are described in the GitHub releases and tags of the repository.

## 1.10.0 (2026-12-19)

The port catches up with z3l.FastHtmlParser and takes its version number: from 1.10.0 the .NET library and every
port are released together, with the same features and the same results on the same conformance data.

### Added

- `HtmlNode::attributes()`: every attribute of a tag in source order, as a browser reads them: names in lower case,
  values decoded, of duplicate names only the first. Each `TagAttribute` has `name`, `value`, `body()` (as written)
  and `hasValue()`. `attrs()` (names and values as written) stays as it was.
- Forms: `HtmlNode::form()`, `HtmlDocument::forms()`, `HtmlNode::forms()`; `HtmlForm` has `action()`, `method()`,
  `enctype()`, `controls()` and `fields($submitter)`: the `[name, value]` pairs a browser submits, by the HTML
  form-submission rules (disabled controls and fieldsets, checkboxes and radio buttons, selects, textareas,
  `form="id"`, the submitter, image buttons, CR LF line breaks). `HtmlForm::encode()` makes the urlencoded body in
  their order.
- HTML to Markdown: `HtmlDocument::markdown()`, `HtmlNode::markdown()` (the tag with its content) and
  `Html::toMarkdown()`, with `MarkdownOptions` (`links`, `images`). CommonMark with the GitHub tables, strikethrough
  and task lists: headings, lists (nested, numbered from `start`, tasks, definition lists), quotes, code spans and
  fenced code blocks with their language, tables with `colspan` / `rowspan` (layout tables as their blocks), links and
  images made absolute against the page URL (lazy images from `data-src`), escaping only where Markdown would read the
  text as its own. One pass over the tag list, linear time on any markup; the output is byte for byte that of the .NET
  version on all 613 conformance pages (3,065 strings).
- HTML sanitizer: `HtmlDocument::sanitize()`, `HtmlNode::sanitize()` (the tag with its content) and
  `Html::sanitize()`, with `SanitizeOptions`: the sets of allowed tags, attributes, URL attributes, schemes and CSS
  properties and the tags removed with their content (arrays keyed by name, starting with the defaults), and
  `allowDataAttributes`, `allowDataImages`, `absoluteUrls`, `linkRel`. The result is written anew (lower-case tags,
  quoted and escaped values, every element closed, the end tags a browser implies); event handlers, `srcdoc`, script,
  style, template, svg, math and the other raw-text and foreign tags are never kept; hidden `javascript:` schemes, CSS
  with `url(` / `expression` / escapes and bad `srcset` candidates are dropped; relative links made absolute against
  the page. One pass over the tag list, linear time on any markup; the output is byte for byte that of the .NET version
  on all 613 conformance pages (3,099 strings).
- JSON-LD: `HtmlDocument::jsonLd()` and `Html::jsonLd($html, $url)` read the `<script type="application/ld+json">`
  blocks of a page into `StructuredData` (`items`, `errors`, `find()`, `findAll()`, `findById()`) of
  `StructuredItem` (`types` without the schema.org prefix, `id`, `position`, `source`, `value`; `is()`, `has()`,
  `getString(s)()`, `getDecimal()`, `getUrl(s)()`, `getItem(s)()`). Arrays and `"@graph"` are opened, `{"@id"}`
  references followed, addresses made absolute against the page URL; broken blocks are read again with the usual
  mistakes put right (raw line breaks and bad escapes in strings, trailing commas and semicolons, comments, CDATA,
  several objects in one block, a block escaped as HTML) and the rest are named in `errors`. The values keep the JSON
  as written (`JsonObject`: property order and repeated properties; `JsonNumber`: the text of a number), read by the
  port's own JSON reader, which accepts exactly what System.Text.Json accepts with the options of the .NET version;
  `getDecimal()` gives the text of the .NET `decimal`. Identical to the .NET version on all 613 conformance pages.
- Article extraction: `HtmlDocument::article()` and `Html::article($html, $url)` give the main content of a page by
  the method of Mozilla's Readability as a `ReadableArticle`: `title`, `byline`, `excerpt`, `siteName`,
  `publishedTime`, `image` (from JSON-LD, Open Graph, Twitter and Dublin Core metadata, or from the page), `language`,
  `content` (clean HTML written by the sanitizer, links and lazy images absolute), `textContent()`, `markdown()` and
  `length()` (UTF-16 code units). `HtmlDocument::isProbablyReadable()` / `Html::isProbablyReadable()` is the quick
  test of Readability's `isProbablyReaderable`. The page is not changed (the parts left out are marked in the tag
  list, the text is counted in one pass), linear time on hostile markup. Identical to the .NET version on all 613
  conformance pages and on the 130 test pages of Mozilla Readability (every field of the article); 2.5 to 3 times
  faster than fivefilters/readability.php over those pages.
- Conformance with the .NET version for these features (`FeatureConformanceTest`) on 613 pages; the article data is
  that of .NET with `Length` the same on every OS (the UTF-16 length of the text, its lines joined with LF), so
  `length()` is compared as it is. `tools/conformance`
  is the canonical copy of the tool from z3l.FastHtmlParser, and `testdata/features` holds the .NET data of all
  features (Markdown, Sanitize, JSON-LD and Article too, for the next stages).

### Fixed

- `sanitize()` of a page with `<tr>`, `<li>`, `<td>` or the like threw a `TypeError` on PHP 8.1: the rule of the end
  tags a browser implies came out as another array there (an engine quirk with a `?:` inside an array literal).
- The visible text (`text()`, `Html::toText()`) with a run of 100,000 spaces and more threw a `TypeError`: PCRE ran
  out of JIT stack. Whitespace runs are matched possessively and trimmed at the end with a
  loop; text with `<pre>` no longer takes quadratic time in the number of tags.

- Links made absolute against the page are written as System.Uri writes them in more cases (`sanitize()` and
  JSON-LD addresses; `href()` and `markdown()` where the display string is concerned): a `%` that starts no escape
  becomes `%25`, `\` is `/` in the path of http(s), ftp, ws and file pages (`/\x` is the path `//x`), an escaped dot
  is a dot for `..` (`%2e%2e/`), `%5C` stays escaped, a `#` in the fragment stays as written unless the fragment has
  an escape that stays, an IPv6 host keeps its brackets, and of non-ASCII text only the chars an IRI may hold are
  written as they are (U+FFFD, U+0080–U+009F, noncharacters and private use outside the query stay escaped).
- A relative link with an empty fragment (`#`, `page.html#`) keeps it, as System.Uri does: `href="#"` on
  `https://example.com/p?q#top` gives `https://example.com/p?q#`, not the fragment of the page.
- `href()`, `src()` and the links of `form()` / `markdown()` give the address of the .NET version for relative links
  that net/url refuses or writes otherwise: with a control char (`jav&#9;ascript:x` is a path relative to the page,
  the char kept as written), with `:` in the first segment (`java script:x`, `:x`), and a path that needs escaping
  keeps its parentheses and escapes as written (`/a b/c(d)` gives `https://example.com/a b/c(d)`, not `c%28d%29`).
