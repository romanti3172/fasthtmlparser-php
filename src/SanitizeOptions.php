<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * What sanitize() keeps of untrusted HTML: the tags, attributes, URL schemes and CSS properties that are allowed.
 *
 * Each set is an array keyed by name (`['a' => true, ...]`, case is ignored) and starts with the defaults: add a name
 * with `$options->allowedTags['iframe'] = true`, take one out with `unset($options->allowedAttributes['style'])`, or
 * give a whole set to the constructor.
 *
 * The result is written anew, never copied from the input: every kept tag is written by its lower-case name with its
 * kept attributes in double quotes, every text is escaped, and every element that is opened is closed. So a browser
 * reads the result as the sanitizer wrote it, whatever was in the input.
 *
 * Whatever is in the sets, these are never written: attributes whose name starts with "on" (event handlers), srcdoc,
 * and the tags script, style, template, noscript, noembed, noframes, xmp, plaintext, listing, base, meta, link, frame,
 * frameset, svg and math: in a browser their content is not read as HTML, so escaping it does not make it safe.
 *
 *     $options = new SanitizeOptions(linkRel: 'nofollow noopener');
 *     $options->allowedTags['iframe'] = true;              // video embeds
 *     unset($options->removedWithContent['iframe']);
 *     $options->allowedAttributes['allowfullscreen'] = true;
 *     unset($options->allowedAttributes['style']);
 *     $safe = Html::sanitize($comment, $options);
 */
final class SanitizeOptions
{
    /** The default tags of $allowedTags: text, lists, tables, links, images and the page sections; no forms, frames or media. */
    public const DEFAULT_TAGS = [
        'a', 'abbr', 'acronym', 'address', 'area', 'article', 'aside', 'b', 'bdi', 'bdo', 'big', 'blockquote', 'br',
        'caption', 'center', 'cite', 'code', 'col', 'colgroup', 'data', 'dd', 'del', 'details', 'dfn', 'dir', 'div',
        'dl', 'dt', 'em', 'figcaption', 'figure', 'font', 'footer', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header',
        'hgroup', 'hr', 'i', 'img', 'ins', 'kbd', 'li', 'main', 'map', 'mark', 'menu', 'nav', 'ol', 'p', 'picture',
        'pre', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'section', 'small', 'source', 'span', 'strike', 'strong', 'sub',
        'summary', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'time', 'tr', 'tt', 'u', 'ul', 'var', 'wbr',
    ];

    /** The default attributes of $allowedAttributes. */
    public const DEFAULT_ATTRIBUTES = [
        'abbr', 'align', 'alt', 'axis', 'bgcolor', 'border', 'cellpadding', 'cellspacing', 'cite', 'class', 'clear',
        'color', 'cols', 'colspan', 'compact', 'coords', 'datetime', 'dir', 'face', 'headers', 'height', 'href',
        'hreflang', 'hspace', 'id', 'lang', 'nowrap', 'open', 'rel', 'rev', 'reversed', 'rowspan', 'rules', 'scope',
        'shape', 'size', 'sizes', 'span', 'src', 'srcset', 'start', 'style', 'summary', 'target', 'title', 'type',
        'usemap', 'valign', 'value', 'vspace', 'width',
    ];

    /** The default attributes of $urlAttributes. */
    public const DEFAULT_URL_ATTRIBUTES = [
        'action', 'background', 'cite', 'data', 'formaction', 'href', 'icon', 'longdesc', 'manifest', 'ping',
        'poster', 'profile', 'src', 'srcset', 'usemap', 'xlink:href',
    ];

    /** The default schemes of $allowedSchemes. */
    public const DEFAULT_SCHEMES = ['http', 'https', 'mailto', 'tel'];

    /** The default properties of $allowedCssProperties. */
    public const DEFAULT_CSS_PROPERTIES = [
        'background-color', 'border', 'border-bottom', 'border-bottom-color', 'border-bottom-style',
        'border-bottom-width', 'border-collapse', 'border-color', 'border-left', 'border-left-color',
        'border-left-style', 'border-left-width', 'border-radius', 'border-right', 'border-right-color',
        'border-right-style', 'border-right-width', 'border-spacing', 'border-style', 'border-top', 'border-top-color',
        'border-top-style', 'border-top-width', 'border-width', 'caption-side', 'clear', 'color', 'direction',
        'display', 'float', 'font', 'font-family', 'font-size', 'font-style', 'font-variant', 'font-weight', 'height',
        'letter-spacing', 'line-height', 'list-style-position', 'list-style-type', 'margin', 'margin-bottom',
        'margin-left', 'margin-right', 'margin-top', 'max-height', 'max-width', 'min-height', 'min-width', 'padding',
        'padding-bottom', 'padding-left', 'padding-right', 'padding-top', 'table-layout', 'text-align',
        'text-decoration', 'text-indent', 'text-transform', 'unicode-bidi', 'vertical-align', 'white-space', 'width',
        'word-break', 'word-spacing', 'word-wrap',
    ];

    /** The default tags of $removedWithContent. */
    public const DEFAULT_REMOVED_WITH_CONTENT = [
        'applet', 'audio', 'button', 'canvas', 'datalist', 'embed', 'frame', 'frameset', 'iframe', 'math',
        'noembed', 'noframes', 'noscript', 'object', 'plaintext', 'script', 'select', 'style', 'svg', 'template',
        'textarea', 'title', 'video', 'xmp',
    ];

    /**
     * Tags that are kept. A tag that is not in the set is left out, its content stays (unless the tag is in
     * $removedWithContent).
     *
     * @var array<string, true>
     */
    public array $allowedTags;

    /**
     * Attributes that are kept on every allowed tag: href, src, alt, title, class, id, style, the table and list
     * attributes, and the old presentation attributes (align, width, color, ...).
     *
     * @var array<string, true>
     */
    public array $allowedAttributes;

    /**
     * Attributes that hold a URL: a value whose scheme is not in $allowedSchemes is left out with its attribute
     * (javascript:, data:, vbscript:). srcset is checked URL by URL.
     *
     * @var array<string, true>
     */
    public array $urlAttributes;

    /**
     * URL schemes that are kept: http, https, mailto, tel. A relative URL has none and is kept.
     *
     * @var array<string, true>
     */
    public array $allowedSchemes;

    /**
     * CSS properties kept in a style attribute (when style is allowed): colors, fonts, text alignment, margins,
     * padding, borders, sizes. A value with url(, expression, a backslash, a comment or '<' is left out with its
     * property.
     *
     * @var array<string, true>
     */
    public array $allowedCssProperties;

    /**
     * Tags that are left out together with their content: script, style, form controls with their options, frames,
     * objects, media players with their fallback text, title, svg, math. Taking a tag out of this set keeps its
     * content as text; an allowed tag is kept whether it is here or not.
     *
     * @var array<string, true>
     */
    public array $removedWithContent;

    /**
     * @param list<string>|null $allowedTags the tags that are kept; null: DEFAULT_TAGS
     * @param list<string>|null $allowedAttributes the attributes kept on every allowed tag; null: DEFAULT_ATTRIBUTES
     * @param list<string>|null $urlAttributes the attributes that hold a URL; null: DEFAULT_URL_ATTRIBUTES
     * @param list<string>|null $allowedSchemes the URL schemes that are kept; null: DEFAULT_SCHEMES
     * @param list<string>|null $allowedCssProperties the CSS properties kept in style; null: DEFAULT_CSS_PROPERTIES
     * @param list<string>|null $removedWithContent the tags left out with their content; null: DEFAULT_REMOVED_WITH_CONTENT
     * @param bool $allowDataAttributes keeps data-* attributes
     * @param bool $allowDataImages keeps images inlined in the page: a data:image/... URL (png, gif, jpeg, webp, avif,
     *   bmp, ico; not svg) in src of img
     * @param bool $absoluteUrls relative URLs are made absolute when the document has a page URL
     * @param ?string $linkRel when set, every kept link (a with href) gets this rel in place of its own:
     *   "nofollow noopener" for links in comments
     */
    public function __construct(
        ?array $allowedTags = null,
        ?array $allowedAttributes = null,
        ?array $urlAttributes = null,
        ?array $allowedSchemes = null,
        ?array $allowedCssProperties = null,
        ?array $removedWithContent = null,
        public bool $allowDataAttributes = false,
        public bool $allowDataImages = false,
        public bool $absoluteUrls = true,
        public ?string $linkRel = null,
    ) {
        $this->allowedTags = self::set($allowedTags ?? self::DEFAULT_TAGS);
        $this->allowedAttributes = self::set($allowedAttributes ?? self::DEFAULT_ATTRIBUTES);
        $this->urlAttributes = self::set($urlAttributes ?? self::DEFAULT_URL_ATTRIBUTES);
        $this->allowedSchemes = self::set($allowedSchemes ?? self::DEFAULT_SCHEMES);
        $this->allowedCssProperties = self::set($allowedCssProperties ?? self::DEFAULT_CSS_PROPERTIES);
        $this->removedWithContent = self::set($removedWithContent ?? self::DEFAULT_REMOVED_WITH_CONTENT);
    }

    /**
     * @param list<string> $names
     * @return array<string, true>
     */
    private static function set(array $names): array
    {
        return array_fill_keys($names, true);
    }
}
