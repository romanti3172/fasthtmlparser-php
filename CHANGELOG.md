# Changelog

Releases before this file are described in the GitHub releases and tags of the repository.

## Unreleased

Bringing the port up to z3l.FastHtmlParser 1.9 (to be released as 1.10.0 with the .NET version and the other ports).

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
- Conformance with the .NET version for these features (`FeatureConformanceTest`) on 613 pages. `tools/conformance`
  is the canonical copy of the tool from z3l.FastHtmlParser, and `testdata/features` holds the .NET data of all
  features (Markdown, Sanitize, JSON-LD and Article too, for the next stages).

### Fixed

- `href()`, `src()` and the links of `form()` / `markdown()` give the address of the .NET version for relative links
  that net/url refuses or writes otherwise: with a control char (`jav&#9;ascript:x` is a path relative to the page,
  the char kept as written), with `:` in the first segment (`java script:x`, `:x`), and a path that needs escaping
  keeps its parentheses and escapes as written (`/a b/c(d)` gives `https://example.com/a b/c(d)`, not `c%28d%29`).
