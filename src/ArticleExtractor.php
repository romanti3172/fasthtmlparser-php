<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * @internal Finds the main content of a page by the method of Mozilla's Readability (the reader view of Firefox), on
 * the tag list as the parser recorded it: nothing is removed or moved, what Readability removes is marked (port of
 * ArticleExtractor.cs and ArticleExtractor.Metadata.cs from z3l.FastHtmlParser).
 *
 * 1. Scripts, styles, form controls, menus, hidden elements and, by their class and id, the parts that are unlikely
 *    to be content (sidebars, comments, footers, ads) are marked as left out.
 * 2. The text of every element is counted once, in one pass: its length, commas and the text of its links.
 * 3. Each paragraph (p, pre, td, a div with no blocks in it, the loose text of a div) of 25 chars and more gives points
 *    to its parent, half of them to the grandparent and less to the next three ancestors; an ancestor starts with
 *    points for its tag and its class and id. The points of an element are lowered by the share of link text.
 * 4. The element with most points, moved up the tree where its ancestors are as good, is the article, together with
 *    those of its siblings that are good enough.
 * 5. In the article, the parts that look like lists of links, forms, share buttons or ads are left out, and the rest
 *    is written by the sanitizer with the attributes of content only.
 * 6. When the article has less than 500 chars of text, it is looked for again with fewer rules, and the longest one
 *    is taken.
 *
 * Positions are byte offsets into the UTF-8 source; lengths of text are counted in UTF-16 code units, as .NET counts
 * them, so that the thresholds (25 chars, 500 chars, ...) give the same results.
 */
final class ArticleExtractor
{

    private const FLAG_STRIP_UNLIKELYS = 1;
    private const FLAG_WEIGHT_CLASSES = 2;
    private const FLAG_CLEAN_CONDITIONALLY = 4;
    private const CHAR_THRESHOLD = 500;
    private const TOP_CANDIDATES = 5;

    // A byline, a title heading, an ad label are short: an element with more markup than this is none of them, and its
    // text is not read (on deeply nested markup reading it for every element would take quadratic time).
    private const SHORT_ELEMENT_CHARS = 4096;

    // the flags read once from the attributes
    private const HIDDEN = 1;
    private const UNLIKELY_ROLE = 2;
    private const AUTHOR_MARK = 4;
    private const HASH_LINK = 8;
    private const PRESENTATION = 16;
    private const ITEMPROP_NAME = 32;
    private const MODAL_DIALOG = 64;
    private const NOT_DATA_TABLE = 1;
    private const HAS_SUMMARY = 2;

    // the tag of an element is in a <table>, in <code> / <pre>, in <figure>
    private const IN_TABLE = 1;
    private const IN_CODE = 2;
    private const IN_FIGURE = 4;

    // the flags of the counted text (Stats.BlockInside, ...)
    private const S_BLOCK_INSIDE = 1;
    private const S_ANY_BLOCK = 2;
    private const S_DATA_HINTS = 4;
    private const S_VIDEO = 8;
    private const S_DATA_TABLE_INSIDE = 16;
    private const S_REACHED = 32;

    private const K = TagNames::KEYS;

    private const REMOVED_TAGS = [
        self::K['script'] => true, self::K['style'] => true, self::K['noscript'] => true, self::K['template'] => true,
        self::K['title'] => true, self::K['meta'] => true, self::K['link'] => true, self::K['base'] => true,
        self::K['svg'] => true, self::K['iframe'] => true, self::K['object'] => true, self::K['embed'] => true,
        self::K['applet'] => true, self::K['canvas'] => true, self::K['audio'] => true, self::K['video'] => true,
        self::K['button'] => true, self::K['select'] => true, self::K['textarea'] => true, self::K['input'] => true,
        self::K['option'] => true, self::K['optgroup'] => true, self::K['datalist'] => true, self::K['dialog'] => true,
        self::K['frameset'] => true, self::K['frame'] => true, self::K['noembed'] => true, self::K['noframes'] => true,
        self::K['param'] => true, self::K['source'] => true, self::K['track'] => true, self::K['map'] => true,
        self::K['area'] => true,
    ];

    // The tags whose presence makes a div a container rather than a paragraph (Readability's DIV_TO_P_ELEMS).
    private const DIV_TO_P_TAGS = [
        self::K['blockquote'] => true, self::K['dl'] => true, self::K['div'] => true, self::K['img'] => true,
        self::K['ol'] => true, self::K['p'] => true, self::K['pre'] => true, self::K['table'] => true,
        self::K['ul'] => true,
    ];

    // The tags that end a run of loose text in a div.
    private const BLOCK_TAGS = [
        self::K['address'] => true, self::K['article'] => true, self::K['aside'] => true, self::K['blockquote'] => true,
        self::K['details'] => true, self::K['dialog'] => true, self::K['dd'] => true, self::K['div'] => true,
        self::K['dl'] => true, self::K['dt'] => true, self::K['fieldset'] => true, self::K['figcaption'] => true,
        self::K['figure'] => true, self::K['footer'] => true, self::K['form'] => true, self::K['h1'] => true,
        self::K['h2'] => true, self::K['h3'] => true, self::K['h4'] => true, self::K['h5'] => true, self::K['h6'] => true,
        self::K['header'] => true, self::K['hgroup'] => true, self::K['hr'] => true, self::K['li'] => true,
        self::K['main'] => true, self::K['nav'] => true, self::K['ol'] => true, self::K['p'] => true,
        self::K['pre'] => true, self::K['section'] => true, self::K['table'] => true, self::K['ul'] => true,
        self::K['tr'] => true, self::K['td'] => true, self::K['th'] => true, self::K['tbody'] => true,
        self::K['thead'] => true, self::K['tfoot'] => true, self::K['caption'] => true, self::K['img'] => true,
        self::K['body'] => true, self::K['html'] => true,
    ];

    // Readability's "textish" tags of _getTextDensity: span, li, td and DIV_TO_P_ELEMS.
    private const TEXTISH_TAGS = [
        self::K['span'] => true, self::K['li'] => true, self::K['td'] => true, self::K['blockquote'] => true,
        self::K['dl'] => true, self::K['div'] => true, self::K['img'] => true, self::K['ol'] => true,
        self::K['p'] => true, self::K['pre'] => true, self::K['table'] => true, self::K['ul'] => true,
    ];

    // the tags an article is made of; the others are written as div when they are a part of the article
    private const COMMON_TAGS = [
        self::K['div'] => true, self::K['article'] => true, self::K['section'] => true, self::K['p'] => true,
        self::K['ol'] => true, self::K['ul'] => true, self::K['pre'] => true, self::K['blockquote'] => true,
        self::K['table'] => true, self::K['figure'] => true, self::K['main'] => true, self::K['h1'] => true,
        self::K['h2'] => true, self::K['h3'] => true, self::K['h4'] => true, self::K['h5'] => true, self::K['h6'] => true,
        self::K['body'] => true, self::K['html'] => true,
    ];

    private const UNLIKELY_ROLES = ['menu', 'menubar', 'complementary', 'navigation', 'alert', 'alertdialog', 'dialog'];

    private const COMMAS = ['،', '﹐', '︐', '︑', '⹁', '⸴', '⸲', '，'];

    // ----- Readability's patterns -----
    // .NET \s is char.IsWhiteSpace; \w is [\p{L}\p{Mn}\p{Nd}\p{Pc}] of a UTF-16 char (a char outside the BMP is two
    // surrogates, neither of them a word char). The ASCII patterns work on bytes, the others on valid UTF-8.

    private const S = Chars::UNICODE_SPACE;
    private const SU = '[\t-\r \x{85}\x{A0}\x{1680}\x{2000}-\x{200A}\x{2028}\x{2029}\x{202F}\x{205F}\x{3000}]';
    private const WU = '(?:(?![\x{10000}-\x{10FFFF}])[\p{L}\p{Mn}\p{Nd}\p{Pc}])';

    private const UNLIKELY = '/-ad-|ai2html|banner|breadcrumbs|combx|comment|community|cover-wrap|disqus|extra|footer|gdpr|header|legends|menu|related|remark|replies|rss|shoutbox|sidebar|skyscraper|social|sponsor|supplemental|ad-break|agegate|pagination|pager|popup|yom-remote/i';
    private const MAYBE_CANDIDATE = '/and|article|body|column|content|main|mathjax|shadow/i';
    private const POSITIVE = '/article|body|content|entry|hentry|h-entry|main|page|pagination|post|text|blog|story/i';
    private const NEGATIVE = '/-ad-|hidden|^hid$| hid$| hid |^hid |banner|combx|comment|com-|contact|footer|gdpr|masthead|media|meta|outbrain|promo|related|scroll|share|shoutbox|sidebar|skyscraper|sponsor|shopping|tags|widget/i';
    private const BYLINE = '/byline|author|dateline|writtenby|p-author/i';
    private const SHARE = '/(?:(?<!' . self::WU . ')|_)(?:share|sharedaddy)(?:(?!' . self::WU . ')|_)/iu';
    private const HIDDEN_STYLE = '/display' . self::S . '*+:' . self::S . '*+none|visibility' . self::S . '*+:' . self::S . '*+hidden/i';
    // "live.bilibili": the '.' is any one UTF-16 char but \n
    private const VIDEOS = '~//(www\.)?((dailymotion|youtube|youtube-nocookie|player\.vimeo|v\.qq|bilibili|live(?:[^\n\x80-\xff]|[\xc0-\xdf][\x80-\xbf]|[\xe0-\xef][\x80-\xbf][\x80-\xbf])bilibili)\.com|(archive|upload\.wikimedia)\.org|player\.twitch\.tv)~i';
    private const AD_WORDS = '/^(ad(vertising|vertisement)?|pub(licité)?|werb(ung)?|广告|Реклама|Anuncio)$/iu';
    private const LOADING_WORDS = '/^((loading|正在加载|Загрузка|chargement|cargando)(…|\.\.\.)?)$/iu';
    private const NOT_WORDS = '/(?:[^\p{L}\p{Mn}\p{Nd}\p{Pc}]|[\x{10000}-\x{10FFFF}])++/u';
    private const SPACES = '/' . self::S . '++/'; // possessive: no stack for a long run
    private const SPACE = '/' . self::S . '/';

    // A name that ends there: "og:image" is not the start of "og:image:type" (whose "image/jpeg" took the place of
    // the image's address). The start is free, as in Readability: "og:article:author" gives "article:author".
    private const META_PROPERTY = '/' . self::SU . '*+(article|dc|dcterm|og|twitter)' . self::SU . '*+:' . self::SU
        . '*+(author|creator|description|published_time|title|site_name|image|image:src|image:url|image:secure_url)(?!'
        . self::WU . '|[:.-])' . self::SU . '*+/iu';
    private const META_NAME = '/^' . self::S . '*+(?:(dc|dcterm|og|twitter|parsely|weibo:(article|webpage))' . self::S
        . '*+[-\.:]' . self::S . '*+)?(author|creator|pub-date|description|title|site_name|date|image|image:src)'
        . self::S . '*+$/i';

    private const SEPARATOR_CLASS = '[|\-–—\\\\\/>»]';
    private const SEPARATOR = '/ ' . self::SEPARATOR_CLASS . ' /u';
    private const HIERARCHICAL = '/ [\\\\\/>»] /u';
    private const BEFORE_LAST_SEPARATOR = '/(.*)' . self::SEPARATOR_CLASS . ' .*/u';
    private const AFTER_FIRST_SEPARATOR = '/[^|\-–—\\\\\/>»]*' . self::SEPARATOR_CLASS . '(.*)/u';
    private const SEPARATOR_CHARS = '/' . self::SEPARATOR_CLASS . '+/u';

    private const ARTICLE_TYPES = [
        'Article' => true, 'AdvertiserContentArticle' => true, 'NewsArticle' => true, 'AnalysisNewsArticle' => true,
        'AskPublicNewsArticle' => true, 'BackgroundNewsArticle' => true, 'OpinionNewsArticle' => true,
        'ReportageNewsArticle' => true, 'ReviewNewsArticle' => true, 'Report' => true, 'SatiricalArticle' => true,
        'ScholarlyArticle' => true, 'MedicalScholarlyArticle' => true, 'SocialMediaPosting' => true,
        'BlogPosting' => true, 'LiveBlogPosting' => true, 'DiscussionForumPosting' => true, 'TechArticle' => true,
        'APIReference' => true, 'Recipe' => true, 'HowTo' => true,
    ];

    /** What the article keeps: the tags and attributes of content, no classes, ids or styles. */
    private static ?SanitizeOptions $contentOptions = null;

    private readonly string $src;
    private readonly bool $ascii;
    private readonly int $count;
    /** @var list<int> */
    private readonly array $keys;
    /** @var list<int> */
    private readonly array $parents;
    /** @var list<int> */
    private readonly array $starts;
    /** @var list<int> */
    private readonly array $ends;
    /** @var list<int> */
    private readonly array $innerStarts;
    /** @var list<int> */
    private readonly array $innerEnds;
    /** @var list<bool> */
    private array $isElement = [];

    // read once from the attributes
    /** @var array<int, string> */
    private array $class = [];
    /** @var array<int, string> */
    private array $id = [];
    /** @var list<int> */
    private array $attributes = [];
    /** @var array<int, int> */
    private array $tableHints = [];
    /** @var list<int> */
    private array $ancestors = [];

    /** @var array{?string, ?string, ?string, ?string, ?string, ?string} title, byline, excerpt, siteName, publishedTime, image */
    private array $metadata = [null, null, null, null, null, null];
    /** @var array<int, bool> of the current attempt */
    private array $dataTables = [];
    /** the byline found in the page by the first attempt that found one */
    private ?string $pageByline = null;
    private ?string $articleTitle = null;
    private bool $articleTitleRead = false;

    // ----- the counted text of the current attempt (Readability's measures of each element) -----
    /** @var list<int> the element's own text: whitespace runs as one char */
    private array $sOwn = [];
    /** @var list<int> */
    private array $sText = [];
    /** @var list<int> */
    private array $sCommas = [];
    /** @var list<int> the text of links, a "#" link counted at 0.3 */
    private array $sLink = [];
    /** @var list<int> the text that no block inside the element holds */
    private array $sInlineText = [];
    /** @var list<int> */
    private array $sInlineCommas = [];
    /** @var list<int> */
    private array $sInlineLink = [];
    /** @var list<int> */
    private array $sP = [];
    /** @var list<int> */
    private array $sImg = [];
    /** @var list<int> */
    private array $sLi = [];
    /** @var list<int> */
    private array $sInput = [];
    /** @var list<int> */
    private array $sEmbed = [];
    /** @var list<int> */
    private array $sTr = [];
    /** @var list<int> */
    private array $sTd = [];
    /** @var list<int> */
    private array $sTh = [];
    /** @var list<int> */
    private array $sTables = [];
    /** @var list<int> */
    private array $sHeadingText = [];
    /** @var list<int> */
    private array $sListText = [];
    /** @var list<int> */
    private array $sTextishText = [];
    /** @var list<int> non-whitespace chars of the element's own text */
    private array $sWords = [];
    /** @var list<int> the same of all its text */
    private array $sAllWords = [];
    /** @var list<int> child elements that are not left out */
    private array $sElements = [];
    /** @var list<int> the most cells of a row in it */
    private array $sMaxCells = [];
    /** @var list<int> S_* flags */
    private array $sFlags = [];

    private function __construct(private readonly HtmlDocument $doc)
    {
        $this->src = $doc->source;
        $this->ascii = preg_match('/[\x80-\xff]/', $doc->source) !== 1;
        $this->count = $doc->size;
        $this->keys = $doc->keys;
        $this->parents = $doc->parents;
        $this->starts = $doc->starts;
        $this->ends = $doc->ends;
        $this->innerStarts = $doc->innerStarts;
        $this->innerEnds = $doc->innerEnds;
        $this->readAttributes();
    }

    public static function extract(HtmlDocument $doc): ?ReadableArticle
    {
        if ($doc->size === 0) {
            return null;
        }
        return (new self($doc))->run();
    }

    /** Readability's isProbablyReaderable: enough shown paragraphs of text outside the parts that look like sidebars. */
    public static function isProbablyReadable(HtmlDocument $doc, int $minContentLength, float $minScore): bool
    {
        $count = $doc->size;
        $keys = $doc->keys;
        $parents = $doc->parents;
        $div = self::K['div'];
        $withBr = [];
        foreach ($keys as $i => $key) {
            if ($key === self::K['br'] && $parents[$i] >= 0 && $keys[$parents[$i]] === $div) {
                $withBr[$parents[$i]] = true;
            }
        }

        $score = 0.0;
        $ascii = preg_match('/[\x80-\xff]/', $doc->source) !== 1;
        // The text of each candidate is read from its own markup: paragraphs nested in each other would read the
        // same text again and again. Past this many chars read the page counts as not readable.
        $budget = 4 * ($ascii ? strlen($doc->source) : Chars::utf16Length($doc->source)) + 65536;
        $p = self::K['p'];
        $li = self::K['li'];
        for ($i = 0; $i < $count; $i++) {
            $key = $keys[$i];
            if (!($key === $p || $key === self::K['pre'] || $key === self::K['article'] || isset($withBr[$i]))) {
                continue;
            }

            $tag = $doc->at($i);
            if (self::hasAttribute($doc, $i, 'hidden')) {
                continue;
            }
            if (Chars::equalOrdinalIgnoreCase(Chars::trimUnicode($tag->attr('aria-hidden')), 'true')
                && !str_contains($tag->attr('class'), 'fallback-image')) {
                continue;
            }
            if (preg_match(self::HIDDEN_STYLE, $tag->attr('style')) === 1) {
                continue;
            }

            $match = $tag->attr('class') . ' ' . $tag->attr('id');
            if (preg_match(self::UNLIKELY, $match) === 1 && preg_match(self::MAYBE_CANDIDATE, $match) !== 1) {
                continue;
            }

            if ($key === $p) {
                $inItem = false;
                for ($a = $parents[$i]; $a >= 0 && !$inItem; $a = $parents[$a]) {
                    $inItem = $keys[$a] === $li;
                }
                if ($inItem) {
                    continue;
                }
            }

            // textContent.trim(): the whitespace inside counts
            $size = $doc->ends[$i] - $doc->starts[$i];
            $budget -= $ascii ? $size : Chars::utf16Length(substr($doc->source, $doc->starts[$i], $size));
            if ($budget < 0) {
                return false;
            }
            $length = self::rawTextLength($doc, $i);
            if ($length < $minContentLength) {
                continue;
            }

            $score += sqrt($length - $minContentLength);
            if ($score > $minScore) {
                return true;
            }
        }
        return false;
    }

    private static function hasAttribute(HtmlDocument $doc, int $i, string $name): bool
    {
        $s = new AttrScanner($doc->source, $doc->starts[$i], self::openEnd($doc, $i));
        while ($s->next()) {
            if ($s->nameLength === strlen($name) && strncasecmp(substr($doc->source, $s->nameStart, $s->nameLength), $name, $s->nameLength) === 0) {
                return true;
            }
        }
        return false;
    }

    private static function openEnd(HtmlDocument $doc, int $i): int
    {
        return $doc->innerStarts[$i] > 0 && $doc->innerEnds[$i] > 0 ? $doc->innerStarts[$i] - 1 : $doc->ends[$i];
    }

    /** An element: not a comment, doctype, XML declaration or other "!..." / "?..." markup. */
    private static function elementAt(HtmlDocument $doc, int $i): bool
    {
        $key = $doc->keys[$i];
        if ($key >= 0) {
            return $key !== self::K['!--'] && $key !== self::K['!doctype'] && $key !== self::K['?xml'];
        }
        $name = $doc->customs[$i];
        return $name !== '' && $name[0] !== '!' && $name[0] !== '?';
    }

    /** Whether the markup of an element is at most SHORT_ELEMENT_CHARS UTF-16 chars long. */
    private function isShort(int $i): bool
    {
        $bytes = $this->ends[$i] - $this->starts[$i];
        if ($bytes <= self::SHORT_ELEMENT_CHARS || $this->ascii) {
            return $bytes <= self::SHORT_ELEMENT_CHARS;
        }
        if ($bytes > 3 * self::SHORT_ELEMENT_CHARS) {
            return false; // a UTF-16 char is at most 3 bytes
        }
        return Chars::utf16Length(substr($this->src, $this->starts[$i], $bytes)) <= self::SHORT_ELEMENT_CHARS;
    }

    // ----- one attempt -----

    private function run(): ?ReadableArticle
    {
        $this->metadata = $this->readMetadata();
        $title = $this->metadata[0] ?? $this->articleTitle();

        $best = null;
        $flags = self::FLAG_STRIP_UNLIKELYS | self::FLAG_WEIGHT_CLASSES | self::FLAG_CLEAN_CONDITIONALLY;
        while (true) {
            $attempt = $this->grab($flags, $title);
            if ($best === null || $attempt[1] > $best[1]) {
                $best = $attempt;
            }
            if ($attempt[1] >= self::CHAR_THRESHOLD) {
                break;
            }

            if (($flags & self::FLAG_STRIP_UNLIKELYS) !== 0) {
                $flags &= ~self::FLAG_STRIP_UNLIKELYS;
            } elseif (($flags & self::FLAG_WEIGHT_CLASSES) !== 0) {
                $flags &= ~self::FLAG_WEIGHT_CLASSES;
            } elseif (($flags & self::FLAG_CLEAN_CONDITIONALLY) !== 0) {
                $flags &= ~self::FLAG_CLEAN_CONDITIONALLY;
            } else {
                break;
            }
        }

        if ($best[1] === 0) {
            return null;
        }

        $excerpt = $this->metadata[2];
        if ($excerpt === null || Chars::trimUnicode($excerpt) === '') {
            $excerpt = HtmlDocument::parse($best[0])->findByName(Tag::P)?->text();
        }

        return new ReadableArticle(
            $best[0],
            $this->doc->url,
            title: self::nullIfEmpty($title),
            byline: self::nullIfEmpty($this->metadata[1] ?? $this->pageByline),
            excerpt: self::nullIfEmpty($excerpt),
            siteName: self::nullIfEmpty($this->metadata[3]),
            publishedTime: self::nullIfEmpty($this->metadata[4]),
            image: self::nullIfEmpty($this->metadata[5]),
            language: self::nullIfEmpty($this->language()),
        );
    }

    /** @return array{string, int} the content and the length of its text */
    private function grab(int $flags, ?string $title): array
    {
        $excluded = $this->exclude($flags, $title);
        $this->countText($excluded);

        $top = $this->topCandidate($flags, $score, $initialized);
        $siblings = $top >= 0 ? $this->siblings($top, $score, $initialized) : $this->fallback();

        $clean = $this->clean($flags, $excluded);

        // Readability's renames: a div with no blocks in it is a paragraph, an h1 in the article an h2, and a part of the
        // article that is not a common block (a td, a form, a span) a div.
        $renames = [];
        $div = self::K['div'];
        $h1 = self::K['h1'];
        foreach ($this->sFlags as $i => $f) {
            if (($f & self::S_REACHED) === 0) {
                continue;
            }
            $key = $this->keys[$i];
            if ($key === $div && ($f & self::S_ANY_BLOCK) === 0) {
                $renames[$i] = 'p';
            } elseif ($key === $h1) {
                $renames[$i] = 'h2';
            }
        }
        foreach ($siblings as $s) {
            if (!isset(self::COMMON_TAGS[$this->keys[$s]])) {
                $renames[$s] = 'div';
            }
        }

        $writer = new Sanitizer($this->doc, self::$contentOptions ??= self::contentOptions());
        $writer->lazyImages = true;
        foreach ($siblings as $s) {
            if ($clean[$s]) {
                continue;
            }
            $writer->write($s, $this->starts[$s], $this->ends[$s], $clean, $renames);
        }
        $content = $writer->result();

        return [$content, Chars::utf16Length(Text::clearTags($content))];
    }

    private static function contentOptions(): SanitizeOptions
    {
        return new SanitizeOptions(
            allowedTags: [
                'a', 'abbr', 'address', 'article', 'b', 'bdi', 'bdo', 'big', 'blockquote', 'br', 'caption', 'center',
                'cite', 'code', 'col', 'colgroup', 'data', 'dd', 'del', 'details', 'dfn', 'div', 'dl', 'dt', 'em',
                'figcaption', 'figure', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'hr', 'i', 'img', 'ins', 'kbd',
                'li', 'main', 'mark', 'ol', 'p', 'picture', 'pre', 'q', 'rp', 'rt', 'ruby', 's', 'samp', 'section',
                'small', 'source', 'span', 'strike', 'strong', 'sub', 'summary', 'sup', 'table', 'tbody', 'td', 'tfoot',
                'th', 'thead', 'time', 'tr', 'tt', 'u', 'ul', 'var', 'wbr',
            ],
            allowedAttributes: [
                'abbr', 'alt', 'cite', 'colspan', 'datetime', 'dir', 'headers', 'height', 'href', 'lang', 'open',
                'reversed', 'rowspan', 'scope', 'sizes', 'span', 'src', 'srcset', 'start', 'title', 'type', 'value',
                'width',
            ],
            // the text of a formula stays, as text
            removedWithContent: array_values(array_diff(SanitizeOptions::DEFAULT_REMOVED_WITH_CONTENT, ['math'])),
        );
    }

    // ----- the attributes -----

    private function readAttributes(): void
    {
        $src = $this->src;
        $keys = $this->keys;
        $parents = $this->parents;
        $table = self::K['table'];
        $code = self::K['code'];
        $pre = self::K['pre'];
        $figure = self::K['figure'];
        for ($i = 0; $i < $this->count; $i++) {
            $parent = $parents[$i];
            $inherited = 0;
            if ($parent >= 0) {
                $inherited = $this->ancestors[$parent];
                $pk = $keys[$parent];
                if ($pk === $table) {
                    $inherited |= self::IN_TABLE;
                } elseif ($pk === $code || $pk === $pre) {
                    $inherited |= self::IN_CODE;
                } elseif ($pk === $figure) {
                    $inherited |= self::IN_FIGURE;
                }
            }
            $this->ancestors[$i] = $inherited;

            $element = self::elementAt($this->doc, $i);
            $this->isElement[$i] = $element;
            if (!$element) {
                $this->attributes[$i] = 0;
                continue;
            }

            // most tags have no attributes: nothing but the name, spaces and '/' before the '>'
            $start = $this->starts[$i];
            $openEnd = $this->innerStarts[$i] > 0 && $this->innerEnds[$i] > 0 ? $this->innerStarts[$i] - 1 : $this->ends[$i];
            $nameEnd = $start + 1 < $openEnd ? $start + 1 + strcspn($src, " \t\n\x0b\x0c\r/>", $start + 1, $openEnd - $start - 1) : $openEnd;
            if ($nameEnd >= $openEnd || $nameEnd + strspn($src, " \t\n\x0b\x0c\r/", $nameEnd, $openEnd - $nameEnd) >= $openEnd) {
                $this->attributes[$i] = 0;
                continue;
            }
            $s = new AttrScanner($src, $start, $openEnd);
            $flags = 0;
            $modal = false;
            $dialog = false;
            while ($s->next()) {
                $name = strtolower(substr($src, $s->nameStart, $s->nameLength));
                $value = $s->valueStart >= 0 ? substr($src, $s->valueStart, $s->valueLength) : '';
                switch ($name) {
                    case 'class':
                        $this->class[$i] ??= self::decode($value);
                        break;
                    case 'id':
                        $this->id[$i] ??= self::decode($value);
                        break;
                    case 'hidden':
                        $flags |= self::HIDDEN;
                        break;
                    case 'aria-hidden':
                        if (self::isTrue($value)) {
                            $flags |= self::HIDDEN;
                        }
                        break;
                    case 'style':
                        if (preg_match(self::HIDDEN_STYLE, self::decode($value)) === 1) {
                            $flags |= self::HIDDEN;
                        }
                        break;
                    case 'role':
                        $role = Chars::trimUnicode($value);
                        foreach (self::UNLIKELY_ROLES as $unlikely) {
                            if (Chars::equalOrdinalIgnoreCase($role, $unlikely)) {
                                $flags |= self::UNLIKELY_ROLE;
                            }
                        }
                        if (Chars::equalOrdinalIgnoreCase($role, 'presentation')) {
                            $flags |= self::PRESENTATION;
                        }
                        if (Chars::equalOrdinalIgnoreCase($role, 'dialog')) {
                            $dialog = true;
                        }
                        break;
                    case 'aria-modal':
                        $modal = self::isTrue($value);
                        break;
                    case 'summary':
                        if (Chars::trimUnicode($value) !== '') {
                            $this->tableHints[$i] = ($this->tableHints[$i] ?? 0) | self::HAS_SUMMARY;
                        }
                        break;
                    case 'datatable':
                        if (Chars::trimUnicode($value) === '0') {
                            $this->tableHints[$i] = ($this->tableHints[$i] ?? 0) | self::NOT_DATA_TABLE;
                        }
                        break;
                    case 'rel':
                        if (Chars::equalOrdinalIgnoreCase(Chars::trimUnicode($value), 'author')) {
                            $flags |= self::AUTHOR_MARK;
                        }
                        break;
                    case 'itemprop':
                        if (stripos($value, 'author') !== false) {
                            $flags |= self::AUTHOR_MARK;
                        }
                        if (stripos($value, 'name') !== false) {
                            $flags |= self::ITEMPROP_NAME;
                        }
                        break;
                    case 'href':
                        if (str_starts_with(self::trimStart($value), '#')) {
                            $flags |= self::HASH_LINK;
                        }
                        break;
                }
            }
            if ($modal && $dialog) {
                $flags |= self::MODAL_DIALOG;
            }
            $this->attributes[$i] = $flags;
        }
    }

    private static function isTrue(string $value): bool
    {
        return Chars::equalOrdinalIgnoreCase(Chars::trimUnicode($value), 'true');
    }

    private static function trimStart(string $s): string
    {
        if ($s === '' || (ord($s[0]) < 0x80 && strspn($s, Chars::SPACE, 0, 1) === 0)) {
            return $s;
        }
        return preg_replace('/^' . self::S . '++/', '', $s) ?? $s;
    }

    private static function decode(string $raw): string
    {
        return Decode::needsDecoding($raw) ? Decode::decode($raw, true) : $raw;
    }

    private function hasClassOrId(int $i): bool
    {
        return isset($this->class[$i]) || isset($this->id[$i]);
    }

    private function matchString(int $i): string
    {
        $c = $this->class[$i] ?? null;
        $id = $this->id[$i] ?? null;
        return $c === null ? $id ?? '' : ($id === null ? $c : $c . ' ' . $id);
    }

    private function classWeight(int $i, int $flags): int
    {
        if (($flags & self::FLAG_WEIGHT_CLASSES) === 0) {
            return 0;
        }

        $weight = 0;
        $c = $this->class[$i] ?? '';
        if ($c !== '') {
            if (preg_match(self::NEGATIVE, $c) === 1) {
                $weight -= 25;
            }
            if (preg_match(self::POSITIVE, $c) === 1) {
                $weight += 25;
            }
        }
        $id = $this->id[$i] ?? '';
        if ($id !== '') {
            if (preg_match(self::NEGATIVE, $id) === 1) {
                $weight -= 25;
            }
            if (preg_match(self::POSITIVE, $id) === 1) {
                $weight += 25;
            }
        }
        return $weight;
    }

    // ----- what is left out -----

    /**
     * The tags left out of this attempt, with what is inside them; the byline found in the page is kept for the next.
     *
     * @return list<bool>
     */
    private function exclude(int $flags, ?string $title): array
    {
        $count = $this->count;
        $keys = $this->keys;
        $parents = $this->parents;
        $excluded = array_fill(0, $count, false);
        $strip = ($flags & self::FLAG_STRIP_UNLIKELYS) !== 0;
        $lookForByline = $this->metadata[1] === null && $this->pageByline === null;
        $lookForTitle = $title !== null && $title !== '';
        $html = self::K['html'];
        $head = self::K['head'];
        $body = self::K['body'];
        $a = self::K['a'];
        $h1 = self::K['h1'];
        $h2 = self::K['h2'];

        for ($i = 0; $i < $count; $i++) {
            $parent = $parents[$i];
            if (($parent >= 0 && $excluded[$parent]) || !$this->isElement[$i]) {
                $excluded[$i] = true;
                continue;
            }

            $key = $keys[$i];
            $attributes = $this->attributes[$i];
            if (isset(self::REMOVED_TAGS[$key]) || ($attributes & (self::HIDDEN | self::MODAL_DIALOG)) !== 0) {
                $excluded[$i] = true;
                continue;
            }
            if ($key === $html || $key === $head) {
                continue;
            }

            if ($lookForByline && (($attributes & self::AUTHOR_MARK) !== 0
                    || ($this->hasClassOrId($i) && preg_match(self::BYLINE, $this->matchString($i)) === 1))
                && $this->isShort($i)) {
                // Readability measures textContent with its whitespace, only trimmed: a block laid out over
                // many indented lines is no byline
                $rawLength = self::rawTextLength($this->doc, $i);
                $text = $rawLength > 0 && $rawLength < 100 ? $this->doc->at($i)->text() : '';
                if ($text !== '') {
                    // a part of it marked as the name is the more exact byline
                    $end = $this->ends[$i];
                    for ($k = $i + 1; $k < $count && $this->starts[$k] <= $end; $k++) {
                        if (($this->attributes[$k] & self::ITEMPROP_NAME) !== 0) {
                            $itemName = $this->doc->at($k)->text();
                            if ($itemName !== '') {
                                $text = $itemName;
                                break;
                            }
                        }
                    }
                    $this->pageByline = $text; // found once: Readability keeps it for the next attempts
                    $lookForByline = false;
                    $excluded[$i] = true;
                    continue;
                }
            }

            if ($lookForTitle && ($key === $h1 || $key === $h2) && $this->isShort($i)) {
                $heading = $this->doc->at($i)->text();
                if ($heading !== '' && self::textSimilarity($title, $heading) > 0.75) {
                    $lookForTitle = false;
                    $excluded[$i] = true;
                    continue;
                }
            }

            if ($strip && $key !== $body) {
                if (($attributes & self::UNLIKELY_ROLE) !== 0) {
                    $excluded[$i] = true;
                    continue;
                }

                if ($key !== $a && ($this->ancestors[$i] & (self::IN_TABLE | self::IN_CODE)) === 0 && $this->hasClassOrId($i)) {
                    $match = $this->matchString($i);
                    if (preg_match(self::UNLIKELY, $match) === 1 && preg_match(self::MAYBE_CANDIDATE, $match) !== 1) {
                        $excluded[$i] = true;
                        continue;
                    }
                }
            }
        }
        return $excluded;
    }

    // ----- the text -----

    /**
     * The text of $t as the counting reads it: markup left out (up to the next '>', or the rest when there is none),
     * a character reference as its first UTF-16 char (a char outside the BMP as an 'x': one char that is no space).
     */
    private static function plain(string $t): string
    {
        if (strpbrk($t, '<&') === false) {
            return $t;
        }
        $out = '';
        $n = strlen($t);
        $i = 0;
        while ($i < $n) {
            $j = $i + strcspn($t, '<&', $i);
            if ($j > $i) {
                $out .= substr($t, $i, $j - $i);
                $i = $j;
                if ($i >= $n) {
                    break;
                }
            }
            if ($t[$i] === '<') {
                if (Parser::isMarkupStart($t, $i, $n)) {
                    $close = strpos($t, '>', $i + 1);
                    if ($close === false) {
                        break;
                    }
                    $i = $close + 1;
                } else {
                    $out .= '<';
                    $i++;
                }
                continue;
            }
            $decoded = Decode::decodeReference($t, $i + 1, $consumed);
            if ($decoded === null || $decoded === '') {
                $out .= '&';
                $i++;
                continue;
            }
            $i += 1 + $consumed;
            $b = ord($decoded[0]);
            $out .= $b < 0x80 ? $decoded[0] : ($b < 0xe0 ? substr($decoded, 0, 2) : ($b < 0xf0 ? substr($decoded, 0, 3) : 'x'));
        }
        return $out;
    }

    /**
     * The length of the text of an element as the DOM's textContent.trim() gives it: every char counts, whitespace too,
     * a character reference as one; scripts, styles and comments give nothing.
     */
    private static function rawTextLength(HtmlDocument $doc, int $index): int
    {
        $innerStart = $doc->innerStarts[$index];
        $innerEnd = $doc->innerEnds[$index];
        if ($innerStart <= 0 || $innerEnd <= 0) {
            return 0;
        }

        $src = $doc->source;
        $count = $doc->size;
        $starts = $doc->starts;
        $ends = $doc->ends;
        $keys = $doc->keys;
        $end = min($innerEnd + 1, strlen($src));
        $pos = $innerStart;
        $text = '';
        $script = self::K['script'];
        $style = self::K['style'];
        $noscript = self::K['noscript'];
        $template = self::K['template'];

        for ($k = $index + 1; $k < $count; $k++) {
            $childStart = $starts[$k];
            if ($childStart >= $end) {
                break;
            }
            if ($childStart > $pos) {
                $text .= self::plain(substr($src, $pos, $childStart - $pos));
            }

            $key = $keys[$k];
            if ($key === $script || $key === $style || $key === $noscript || $key === $template || !self::elementAt($doc, $k)) {
                $childEnd = $ends[$k];
                if ($pos < $childEnd + 1) {
                    $pos = $childEnd + 1;
                }
                while ($k + 1 < $count && $starts[$k + 1] <= $childEnd) {
                    $k++;
                }
            } else {
                $next = $doc->innerStarts[$k] > 0 && $doc->innerEnds[$k] > 0 ? $doc->innerStarts[$k] : $ends[$k] + 1;
                if ($pos < $next) {
                    $pos = $next;
                }
            }
        }
        if ($end > $pos) {
            $text .= self::plain(substr($src, $pos, $end - $pos));
        }
        return Chars::utf16Length(Chars::trimUnicode($text));
    }

    /** Counts the text of Source[$from..$to) for $owner: whitespace runs as one char, a character reference as one. */
    private function gap(int $from, int $to, int $owner): void
    {
        $n = strlen($this->src);
        if ($to > $n) {
            $to = $n;
        }
        if ($to <= $from) {
            return;
        }

        $t = substr($this->src, $from, $to - $from);
        $ascii = $this->ascii;
        if (strpbrk($t, '<&') !== false) {
            $t = self::plain($t);
            if ($t === '') {
                return;
            }
            $ascii = false; // a character reference may be any char
        }
        $len = strlen($t);
        if (strspn($t, Chars::SPACE) === $len) {
            $this->sOwn[$owner]++;
            return;
        }
        if ($ascii || preg_match('/[\x80-\xff]/', $t) !== 1) {
            $runs = preg_match_all('/[\t-\r ]++/', $t, $m);
            $words = $len - ($runs === 0 ? 0 : strlen(implode('', $m[0])));
            $commas = substr_count($t, ',');
        } else {
            $spaces = preg_match_all(self::SPACE, $t);
            $runs = $spaces === 0 ? 0 : preg_match_all(self::SPACES, $t);
            $words = Chars::utf16Length($t) - $spaces;
            $commas = substr_count($t, ',');
            foreach (self::COMMAS as $comma) {
                $commas += substr_count($t, $comma);
            }
        }
        $this->sOwn[$owner] += $words + $runs;
        $this->sWords[$owner] += $words;
        $this->sCommas[$owner] += $commas;
        $this->sInlineCommas[$owner] += $commas;
    }

    /**
     * The text of every element that is not left out, counted in one pass: each piece of text between two tags
     * belongs to the innermost element open there, and then to all its ancestors.
     *
     * @param list<bool> $excluded
     */
    private function countText(array $excluded): void
    {
        $count = $this->count;
        $zero = array_fill(0, $count, 0);
        $this->sOwn = $this->sText = $this->sCommas = $this->sLink = $this->sInlineText = $this->sInlineCommas
            = $this->sInlineLink = $this->sP = $this->sImg = $this->sLi = $this->sInput = $this->sEmbed = $this->sTr
            = $this->sTd = $this->sTh = $this->sTables = $this->sHeadingText = $this->sListText = $this->sTextishText
            = $this->sWords = $this->sAllWords = $this->sElements = $this->sMaxCells = $this->sFlags = $zero;

        $keys = $this->keys;
        $starts = $this->starts;
        $ends = $this->ends;
        $innerStarts = $this->innerStarts;
        $innerEnds = $this->innerEnds;
        $stack = [];
        $top = 0;
        $pos = 0;
        $input = self::K['input'];
        $select = self::K['select'];
        $textarea = self::K['textarea'];
        $button = self::K['button'];
        $iframe = self::K['iframe'];
        $object = self::K['object'];
        $embed = self::K['embed'];

        for ($i = 0; $i < $count; $i++) {
            $tagStart = $starts[$i];

            while ($top > 0 && $ends[$stack[$top - 1]] < $tagStart) {
                $open = $stack[--$top];
                $this->gap($pos, $innerEnds[$open] + 1, $open);
                if ($pos < $ends[$open] + 1) {
                    $pos = $ends[$open] + 1;
                }
            }
            if ($top > 0) {
                $this->gap($pos, $tagStart, $stack[$top - 1]);
            }

            $container = $innerStarts[$i] > 0 && $innerEnds[$i] > 0;
            $pos = $container ? $innerStarts[$i] : $ends[$i] + 1;
            $key = $keys[$i];

            if ($excluded[$i]) {
                if ($top > 0 && $key >= 0 && $this->isElement[$i]) {
                    $owner = $stack[$top - 1];
                    if ($key === $input || $key === $select || $key === $textarea || $key === $button) {
                        $this->sInput[$owner]++;
                    } elseif ($key === $iframe || $key === $object || $key === $embed) {
                        if ($this->isVideo($i)) {
                            $this->sFlags[$owner] |= self::S_VIDEO;
                        } else {
                            $this->sEmbed[$owner]++;
                        }
                    }
                }

                $nodeEnd = $ends[$i];
                if ($pos < $nodeEnd + 1) {
                    $pos = $nodeEnd + 1;
                }
                while ($i + 1 < $count && $starts[$i + 1] <= $nodeEnd) {
                    $i++;
                }
                continue;
            }

            $this->sFlags[$i] |= self::S_REACHED;
            if ($container && !($key >= 0 && Parser::isVoid($key))) {
                $stack[$top++] = $i;
            }
        }

        while ($top > 0) {
            $open = $stack[--$top];
            $this->gap($pos, $innerEnds[$open] + 1, $open);
            if ($pos < $ends[$open] + 1) {
                $pos = $ends[$open] + 1;
            }
        }

        $parents = $this->parents;
        $a = self::K['a'];
        $p = self::K['p'];
        $img = self::K['img'];
        $li = self::K['li'];
        $tr = self::K['tr'];
        $td = self::K['td'];
        $th = self::K['th'];
        $table = self::K['table'];
        $ul = self::K['ul'];
        $ol = self::K['ol'];
        $h1 = self::K['h1'];
        $h6 = self::K['h6'];
        $caption = self::K['caption'];
        $hints = [self::K['thead'] => true, self::K['tfoot'] => true, self::K['colgroup'] => true, self::K['col'] => true, $th => true];

        // From the last tag to the first: every element is done before its parent.
        for ($i = $count - 1; $i >= 0; $i--) {
            $f = $this->sFlags[$i];
            if (($f & self::S_REACHED) === 0) {
                continue;
            }

            $key = $keys[$i];
            $text = $this->sText[$i] += $this->sOwn[$i];
            $this->sInlineText[$i] += $this->sOwn[$i];
            $this->sAllWords[$i] += $this->sWords[$i];
            if ($key === $a) {
                $this->sLink[$i] = ($this->attributes[$i] & self::HASH_LINK) !== 0 ? (int) ($text * 0.3) : $text;
            }

            $parent = $parents[$i];
            if ($parent < 0 || ($this->sFlags[$parent] & self::S_REACHED) === 0) {
                continue;
            }

            $this->sText[$parent] += $text;
            $this->sAllWords[$parent] += $this->sAllWords[$i];
            $this->sCommas[$parent] += $this->sCommas[$i];
            $this->sLink[$parent] += $this->sLink[$i];
            $this->sP[$parent] += $this->sP[$i] + ($key === $p ? 1 : 0);
            $this->sImg[$parent] += $this->sImg[$i] + ($key === $img ? 1 : 0);
            $this->sLi[$parent] += $this->sLi[$i] + ($key === $li ? 1 : 0);
            $this->sInput[$parent] += $this->sInput[$i];
            $this->sEmbed[$parent] += $this->sEmbed[$i];
            $this->sTr[$parent] += $this->sTr[$i] + ($key === $tr ? 1 : 0);
            $this->sTd[$parent] += $this->sTd[$i] + ($key === $td ? 1 : 0);
            $this->sTh[$parent] += $this->sTh[$i] + ($key === $th ? 1 : 0);
            $this->sTables[$parent] += $this->sTables[$i] + ($key === $table ? 1 : 0);
            $pf = $this->sFlags[$parent];
            if (($f & self::S_DATA_HINTS) !== 0 || isset($hints[$key]) || ($key === $caption && $text > 0)) {
                $pf |= self::S_DATA_HINTS;
            }
            $this->sHeadingText[$parent] += $this->sHeadingText[$i] + ($key >= $h1 && $key <= $h6 ? $text : 0);
            $this->sListText[$parent] += $key === $ul || $key === $ol ? $text : $this->sListText[$i];
            $this->sTextishText[$parent] += $this->sTextishText[$i] + (isset(self::TEXTISH_TAGS[$key]) ? $text : 0);
            $pf |= $f & self::S_VIDEO;
            $this->sElements[$parent]++;
            $cells = $key === $tr ? $this->sTd[$i] + $this->sTh[$i] : $this->sMaxCells[$i];
            if ($cells > $this->sMaxCells[$parent]) {
                $this->sMaxCells[$parent] = $cells;
            }
            if (($f & self::S_DATA_TABLE_INSIDE) !== 0 || ($key === $table && $this->isDataTable($i))) {
                $pf |= self::S_DATA_TABLE_INSIDE;
            }
            if (($f & self::S_BLOCK_INSIDE) !== 0 || isset(self::DIV_TO_P_TAGS[$key])) {
                $pf |= self::S_BLOCK_INSIDE;
            }
            if (($f & self::S_ANY_BLOCK) !== 0 || isset(self::BLOCK_TAGS[$key]) || isset(self::DIV_TO_P_TAGS[$key])) {
                $pf |= self::S_ANY_BLOCK;
            }
            $this->sFlags[$parent] = $pf;
            if (!isset(self::BLOCK_TAGS[$key])) {
                $this->sInlineText[$parent] += $this->sInlineText[$i];
                $this->sInlineCommas[$parent] += $this->sInlineCommas[$i];
                $this->sInlineLink[$parent] += $key === $a ? $this->sLink[$i] : $this->sInlineLink[$i];
            }
        }
    }

    private function isVideo(int $i): bool
    {
        $src = $this->src;
        $s = new AttrScanner($src, $this->starts[$i], self::openEnd($this->doc, $i));
        while ($s->next()) {
            if ($s->valueStart >= 0 && preg_match(self::VIDEOS, substr($src, $s->valueStart, $s->valueLength)) === 1) {
                return true;
            }
        }
        $innerStart = $this->innerStarts[$i];
        $innerEnd = $this->innerEnds[$i];
        if ($this->keys[$i] === self::K['object'] && $innerStart > 0 && $innerEnd >= $innerStart) {
            return preg_match(self::VIDEOS, substr($src, $innerStart, $innerEnd - $innerStart + 1)) === 1;
        }
        return false;
    }

    private function linkDensity(int $i): float
    {
        $text = $this->sText[$i];
        return $text === 0 ? 0.0 : $this->sLink[$i] / $text;
    }

    // ----- the candidates -----

    /**
     * @param array<int, float> $score the points of the elements that have them
     * @param array<int, true> $initialized
     */
    private function topCandidate(int $flags, ?array &$score, ?array &$initialized): int
    {
        $score = [];
        $initialized = [];
        $merged = [];
        $keys = $this->keys;
        $parents = $this->parents;
        $div = self::K['div'];
        $p = self::K['p'];
        $paragraphs = [$p => true, self::K['pre'] => true, self::K['td'] => true, self::K['section'] => true,
            self::K['h2'] => true, self::K['h3'] => true, self::K['h4'] => true, self::K['h5'] => true, self::K['h6'] => true];

        for ($i = 0; $i < $this->count; $i++) {
            $f = $this->sFlags[$i];
            if (($f & self::S_REACHED) === 0 || isset($merged[$i])) {
                continue;
            }

            $key = $keys[$i];
            $paragraph = isset($paragraphs[$key]) || ($key === $div && ($f & self::S_BLOCK_INSIDE) === 0);

            // A div with only a <p> in it and no text of its own is that paragraph (Readability puts the p in its place).
            if ($key === $div && $this->sElements[$i] === 1 && $this->sWords[$i] === 0 && $this->linkDensity($i) < 0.25) {
                $only = $this->onlyChild($i);
                if ($only >= 0 && $keys[$only] === $p) {
                    $merged[$only] = true;
                    $paragraph = true;
                }
            }

            if ($paragraph) {
                $text = $this->sText[$i];
                if ($text >= 25 && $parents[$i] >= 0) {
                    $this->score($parents[$i], 1 + $this->sCommas[$i] + 1 + min(intdiv($text, 100), 3), $flags, $score, $initialized);
                }
            } elseif ($key === $div && $this->sInlineText[$i] >= 25) {
                // the loose text of a div with blocks in it: Readability puts it in a <p> of its own
                $inline = $this->sInlineText[$i];
                $this->score($i, 1 + $this->sInlineCommas[$i] + 1 + min(intdiv($inline, 100), 3), $flags, $score, $initialized);
            }
        }

        // the points of an element are lowered by the share of the text of its links
        if ($initialized === []) {
            return -1;
        }
        ksort($initialized);
        $candidates = [];
        foreach ($initialized as $i => $_) {
            $score[$i] *= 1 - $this->linkDensity($i);
            $candidates[] = $i;
        }

        usort($candidates, static fn (int $a, int $b): int => ($score[$b] <=> $score[$a]) ?: $a <=> $b);
        $top = $candidates[0];
        if ($this->isBody($top)) {
            return -1;
        }

        // When three of the other good candidates are inside one ancestor of the best one, that ancestor is the article.
        $alternatives = [];
        $n = min(self::TOP_CANDIDATES, count($candidates));
        for ($k = 1; $k < $n; $k++) {
            if (fdiv($score[$candidates[$k]], $score[$top]) >= 0.75) {
                $alternatives[] = $candidates[$k];
            }
        }
        if (count($alternatives) >= 3) {
            for ($ancestor = $parents[$top]; $ancestor >= 0 && !$this->isBody($ancestor); $ancestor = $parents[$ancestor]) {
                $inside = 0;
                foreach ($alternatives as $a) {
                    if ($this->isAncestor($ancestor, $a)) {
                        $inside++;
                    }
                }
                if ($inside >= 3) {
                    $top = $ancestor;
                    break;
                }
            }
        }
        if (!isset($initialized[$top])) {
            $this->initialize($top, $flags, $score, $initialized);
        }

        // Up the tree while the parent has more points; an ancestor with much less ends the search.
        $parentOfTop = $parents[$top];
        $lastScore = $score[$top];
        $threshold = $lastScore / 3;
        while ($parentOfTop >= 0 && !$this->isBody($parentOfTop)) {
            if (!isset($initialized[$parentOfTop])) {
                $parentOfTop = $parents[$parentOfTop];
                continue;
            }
            $parentScore = $score[$parentOfTop];
            if ($parentScore < $threshold) {
                break;
            }
            if ($parentScore > $lastScore) {
                $top = $parentOfTop;
                break;
            }
            $lastScore = $parentScore;
            $parentOfTop = $parents[$parentOfTop];
        }

        // An only child is its parent's content.
        for ($parent = $parents[$top]; $parent >= 0 && !$this->isBody($parent) && $this->sElements[$parent] === 1; $parent = $parents[$top]) {
            $top = $parent;
        }
        if (!isset($initialized[$top])) {
            $this->initialize($top, $flags, $score, $initialized);
        }
        return $top;
    }

    /**
     * @param array<int, float> $score
     * @param array<int, true> $initialized
     */
    private function score(int $start, int $points, int $flags, array &$score, array &$initialized): void
    {
        $html = self::K['html'];
        $ancestor = $start;
        for ($level = 0; $level < 5 && $ancestor >= 0; $level++, $ancestor = $this->parents[$ancestor]) {
            // Readability skips the root element: its parent is the document
            if ($this->keys[$ancestor] === $html) {
                continue;
            }

            if (!isset($initialized[$ancestor])) {
                $this->initialize($ancestor, $flags, $score, $initialized);
            }
            $divider = $level === 0 ? 1 : ($level === 1 ? 2 : $level * 3);
            $score[$ancestor] += $points / $divider;
        }
    }

    /**
     * @param array<int, float> $score
     * @param array<int, true> $initialized
     */
    private function initialize(int $i, int $flags, array &$score, array &$initialized): void
    {
        static $points = null;
        $points ??= [
            self::K['div'] => 5,
            self::K['pre'] => 3, self::K['td'] => 3, self::K['blockquote'] => 3,
            self::K['address'] => -3, self::K['ol'] => -3, self::K['ul'] => -3, self::K['dl'] => -3, self::K['dd'] => -3,
            self::K['dt'] => -3, self::K['li'] => -3, self::K['form'] => -3,
            self::K['h1'] => -5, self::K['h2'] => -5, self::K['h3'] => -5, self::K['h4'] => -5, self::K['h5'] => -5,
            self::K['h6'] => -5, self::K['th'] => -5,
        ];
        $initialized[$i] = true;
        $score[$i] = (float) (($points[$this->keys[$i]] ?? 0) + $this->classWeight($i, $flags));
    }

    private function isBody(int $i): bool
    {
        $key = $this->keys[$i];
        return $key === self::K['body'] || $key === self::K['html'];
    }

    private function isAncestor(int $ancestor, int $i): bool
    {
        for ($p = $this->parents[$i]; $p >= 0; $p = $this->parents[$p]) {
            if ($p === $ancestor) {
                return true;
            }
        }
        return false;
    }

    private function onlyChild(int $parent): int
    {
        $end = $this->ends[$parent];
        for ($i = $parent + 1; $i < $this->count && $this->starts[$i] <= $end; $i++) {
            if ($this->parents[$i] === $parent && ($this->sFlags[$i] & self::S_REACHED) !== 0) {
                return $i;
            }
        }
        return -1;
    }

    /**
     * The elements of an element, in order, that are not left out.
     *
     * @return list<int>
     */
    private function children(int $parent): array
    {
        $children = [];
        $end = $parent >= 0 ? $this->ends[$parent] : PHP_INT_MAX;
        for ($i = $parent + 1; $i < $this->count; $i++) {
            if ($this->starts[$i] > $end) {
                break;
            }
            if ($this->parents[$i] === $parent && ($this->sFlags[$i] & self::S_REACHED) !== 0) {
                $children[] = $i;
            }
        }
        return $children;
    }

    /**
     * The best one and those of its siblings that are good enough.
     *
     * @param array<int, float> $score
     * @param array<int, true> $initialized
     * @return list<int>
     */
    private function siblings(int $top, array $score, array $initialized): array
    {
        $parent = $this->parents[$top];
        if ($parent < 0) {
            return [$top];
        }

        $result = [];
        $threshold = max(10, $score[$top] * 0.2);
        $topClass = $this->class[$top] ?? null;

        foreach ($this->children($parent) as $sibling) {
            if ($sibling === $top) {
                $result[] = $sibling;
                continue;
            }

            $bonus = 0.0;
            if ($topClass !== null && $topClass !== '' && $topClass === ($this->class[$sibling] ?? null)) {
                $bonus += $score[$top] * 0.2;
            }

            if (isset($initialized[$sibling]) && $score[$sibling] + $bonus >= $threshold) {
                $result[] = $sibling;
            } elseif ($this->keys[$sibling] === self::K['p']) {
                $text = $this->sText[$sibling];
                $density = $this->linkDensity($sibling);
                if ($text > 80 && $density < 0.25) {
                    $result[] = $sibling;
                } elseif ($text < 80 && $text > 0 && $density == 0) {
                    $t = $this->doc->at($sibling)->text();
                    if (str_contains($t, '. ') || str_ends_with($t, '.')) {
                        $result[] = $sibling;
                    }
                }
            }
        }
        return $result;
    }

    /**
     * No candidate: the body is the article (or the whole page, when it has no body).
     *
     * @return list<int>
     */
    private function fallback(): array
    {
        $body = self::K['body'];
        for ($i = 0; $i < $this->count; $i++) {
            if ($this->keys[$i] === $body && ($this->sFlags[$i] & self::S_REACHED) !== 0) {
                return [$i];
            }
        }
        return $this->children(-1);
    }

    // ----- cleaning the article -----

    /**
     * The parts of the article that are left out of it: lists of links, forms, share buttons and the like.
     *
     * @param list<bool> $excluded
     * @return list<bool>
     */
    private function clean(int $flags, array $excluded): array
    {
        $clean = $excluded;
        $conditionally = ($flags & self::FLAG_CLEAN_CONDITIONALLY) !== 0;
        $keys = $this->keys;
        $table = self::K['table'];

        $this->dataTables = [];
        foreach ($this->sFlags as $i => $f) {
            if (($f & self::S_REACHED) !== 0 && $keys[$i] === $table && $this->isDataTable($i)) {
                $this->dataTables[$i] = true;
            }
        }

        $h1 = self::K['h1'];
        $h2 = self::K['h2'];
        $p = self::K['p'];
        $div = self::K['div'];
        $aside = self::K['aside'];
        $footer = self::K['footer'];
        $conditional = [self::K['form'] => true, self::K['fieldset'] => true, $table => true, self::K['ul'] => true, $div => true];
        for ($i = 0; $i < $this->count; $i++) {
            $f = $this->sFlags[$i];
            if (($f & self::S_REACHED) === 0 || $clean[$i]) {
                continue;
            }

            $parent = $this->parents[$i];
            if ($parent >= 0 && $clean[$parent]) {
                $clean[$i] = true;
                continue;
            }

            $key = $keys[$i];

            // headings that look like the parts of a page around the article
            if (($key === $h1 || $key === $h2) && $this->classWeight($i, $flags) < 0) {
                $clean[$i] = true;
                continue;
            }

            if ($this->hasClassOrId($i) && $this->sText[$i] < 500 && preg_match(self::SHARE, Chars::scrub($this->matchString($i))) === 1) {
                $clean[$i] = true;
                continue;
            }

            // what Readability's _clean removes from the article
            if ($key === $aside || $key === $footer) {
                $clean[$i] = true;
                continue;
            }

            // an empty paragraph
            if (($key === $p || ($key === $div && ($f & self::S_ANY_BLOCK) === 0)) && $this->sAllWords[$i] === 0
                && $this->sImg[$i] === 0 && $this->sEmbed[$i] === 0 && ($f & self::S_VIDEO) === 0) {
                $clean[$i] = true;
                continue;
            }

            if ($conditionally && isset($conditional[$key])) {
                $clean[$i] = $this->shouldClean($i, $key, $flags);
            }
        }
        return $clean;
    }

    /** Readability's _cleanConditionally: whether an element of the article is more likely not a part of it. */
    private function shouldClean(int $i, int $key, int $flags): bool
    {
        $text = $this->sText[$i];
        $f = $this->sFlags[$i];
        $isList = $key === self::K['ul'] || $key === self::K['ol'] || ($text > 0 && $this->sListText[$i] / $text > 0.9);

        if ($key === self::K['table'] && isset($this->dataTables[$i])) {
            return false;
        }
        if (($this->ancestors[$i] & self::IN_TABLE) !== 0 && $this->inDataTable($i)) {
            return false;
        }
        if (($this->ancestors[$i] & self::IN_CODE) !== 0) {
            return false;
        }
        if (($f & self::S_DATA_TABLE_INSIDE) !== 0) {
            return false;
        }

        $weight = $this->classWeight($i, $flags);
        if ($weight < 0) {
            return true;
        }
        if ($this->sCommas[$i] >= 10) {
            return false;
        }
        if (($f & self::S_VIDEO) !== 0) {
            return false;
        }

        if ($text < 40 && $this->isShort($i)) {
            $t = Chars::scrub($this->doc->at($i)->text());
            if (preg_match(self::AD_WORDS, $t) === 1 || preg_match(self::LOADING_WORDS, $t) === 1) {
                return true;
            }
        }

        $p = $this->sP[$i];
        $img = $this->sImg[$i];
        $li = $this->sLi[$i] - 100;
        $input = $this->sInput[$i];
        $embed = $this->sEmbed[$i];
        $linkDensity = $this->linkDensity($i);
        $headingDensity = $text === 0 ? 0.0 : $this->sHeadingText[$i] / $text;
        $textDensity = $text === 0 ? 0.0 : $this->sTextishText[$i] / $text;
        $inFigure = ($this->ancestors[$i] & self::IN_FIGURE) !== 0;

        $remove = (!$inFigure && $img > 1 && $p / $img < 0.5)
            || (!$isList && $li > $p)
            || ($input > intdiv($p, 3))
            || (!$isList && !$inFigure && $headingDensity < 0.9 && $text < 25 && ($img === 0 || $img > 2) && $linkDensity > 0)
            || (!$isList && $weight < 25 && $linkDensity > 0.2)
            || ($weight >= 25 && $linkDensity > 0.5)
            || (($embed === 1 && $text < 75) || $embed > 1)
            || ($img === 0 && $textDensity == 0);

        // a list of images stays: every item holds one image
        if ($remove && $isList && $this->sLi[$i] === $img && $img > 0) {
            return false;
        }
        return $remove;
    }

    /** Readability's _markDataTables: a table of data, not of the layout of the page. */
    private function isDataTable(int $i): bool
    {
        $hints = $this->tableHints[$i] ?? 0;
        if (($this->attributes[$i] & self::PRESENTATION) !== 0 || ($hints & self::NOT_DATA_TABLE) !== 0) {
            return false;
        }
        if (($hints & self::HAS_SUMMARY) !== 0 || ($this->sFlags[$i] & self::S_DATA_HINTS) !== 0) {
            return true;
        }
        if ($this->sTables[$i] > 0) {
            return false; // a table with tables in it is the layout of a page
        }

        $rows = $this->sTr[$i];
        $columns = $this->sMaxCells[$i];
        if ($rows === 1 || $columns === 1) {
            return false;
        }
        if ($rows >= 10 || $columns > 4) {
            return true;
        }
        return $rows * $columns > 10;
    }

    private function inDataTable(int $i): bool
    {
        for ($p = $this->parents[$i]; $p >= 0; $p = $this->parents[$p]) {
            if (isset($this->dataTables[$p])) {
                return true;
            }
        }
        return false;
    }

    private function language(): ?string
    {
        $html = self::K['html'];
        foreach ($this->keys as $i => $key) {
            if ($key === $html) {
                return Chars::trimUnicode($this->doc->at($i)->attr('lang'));
            }
        }
        return null;
    }

    private static function nullIfEmpty(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = Chars::trimUnicode($value);
        return $value === '' ? null : $value;
    }

    /** How much of $b is in $a, by words: 1 when every word of $b is in $a. */
    private static function textSimilarity(string $a, string $b): float
    {
        $tokensA = array_flip(self::words(Chars::lowerInvariant($a)));
        $tokensB = self::words(Chars::lowerInvariant($b));
        if ($tokensA === [] || $tokensB === []) {
            return 0.0;
        }

        $unique = [];
        foreach ($tokensB as $t) {
            if (!isset($tokensA[$t])) {
                $unique[] = $t;
            }
        }
        $distance = Chars::utf16Length(implode(' ', $unique)) / Chars::utf16Length(implode(' ', $tokensB));
        return 1 - $distance;
    }

    /** @return list<string> the words of the text: what \W+ splits it into, without the empty ones */
    private static function words(string $s): array
    {
        $words = preg_split(self::NOT_WORDS, Chars::scrub($s), -1, PREG_SPLIT_NO_EMPTY);
        return $words === false ? [] : array_map('strval', $words);
    }

    // ----- the metadata: JSON-LD first, then the meta tags -----

    /** @return array{?string, ?string, ?string, ?string, ?string, ?string} */
    private function readMetadata(): array
    {
        $jsonLd = $this->readJsonLd();
        $values = [];
        $src = $this->src;
        $meta = self::K['meta'];

        foreach ($this->keys as $i => $key) {
            if ($key !== $meta) {
                continue;
            }

            $name = null;
            $property = null;
            $content = null;
            $s = new AttrScanner($src, $this->starts[$i], self::openEnd($this->doc, $i));
            while ($s->next()) {
                if ($s->valueStart < 0) {
                    continue;
                }
                $attribute = strtolower(substr($src, $s->nameStart, $s->nameLength));
                $value = substr($src, $s->valueStart, $s->valueLength);
                if ($attribute === 'name') {
                    $name ??= self::decode($value);
                } elseif ($attribute === 'property') {
                    $property ??= self::decode($value);
                } elseif ($attribute === 'content') {
                    $content ??= self::decode($value);
                }
            }
            if ($content === null) {
                continue;
            }
            $content = Chars::trimUnicode($content);
            if ($content === '') {
                continue;
            }

            $matched = false;
            if ($property !== null && preg_match_all(self::META_PROPERTY, Chars::scrub($property), $m) > 0) {
                foreach ($m[0] as $match) {
                    $values[Chars::lowerInvariant(preg_replace(self::SPACES, '', $match))] = $content; // the last one counts, as in Readability
                    $matched = true;
                }
            }
            if (!$matched && $name !== null && preg_match(self::META_NAME, $name) === 1) {
                $values[str_replace('.', ':', Chars::lowerInvariant(preg_replace(self::SPACES, '', $name)))] = $content;
            }
        }

        $get = static function (string ...$keys) use ($values): ?string {
            foreach ($keys as $key) {
                if (isset($values[$key])) {
                    return $values[$key];
                }
            }
            return null;
        };

        $title = $jsonLd[0] ?? $get('dc:title', 'dcterm:title', 'og:title', 'weibo:article:title', 'weibo:webpage:title', 'title', 'twitter:title', 'parsely-title');
        $byline = $jsonLd[1] ?? $get('dc:creator', 'dcterm:creator', 'author', 'parsely-author');
        $excerpt = $jsonLd[2] ?? $get('dc:description', 'dcterm:description', 'og:description', 'weibo:article:description', 'weibo:webpage:description', 'description', 'twitter:description');
        $siteName = $jsonLd[3] ?? $get('og:site_name');
        $publishedTime = $jsonLd[4] ?? $get('article:published_time', 'parsely-pub-date', 'dc:date', 'dcterm:date');
        $image = $jsonLd[5] ?? $get('og:image', 'twitter:image', 'twitter:image:src', 'og:image:url', 'og:image:secure_url');

        // article:author is often the address of the author's page, which is no name
        if ($byline === null) {
            $author = $get('article:author');
            if ($author !== null && !str_contains($author, '://')) {
                $byline = $author;
            }
        }

        return [
            self::tidy($title),
            self::tidy($byline),
            self::tidy($excerpt),
            self::tidy($siteName),
            self::tidy($publishedTime),
            $image === null ? null : self::webAddress($this->resolve(Chars::trimUnicode($image))),
        ];
    }

    private static function tidy(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        // the values may hold entities written twice ("&amp;amp;") and line breaks
        $value = Chars::trimUnicode(preg_replace(self::SPACES, ' ', Decode::decode($value, false)));
        return $value === '' ? null : $value;
    }

    /** The address when it is an http or https one (made absolute, or relative on a page without an address); null otherwise. */
    private static function webAddress(string $url): ?string
    {
        if ($url === '') {
            return null;
        }
        $uri = Links::absoluteUrl($url);
        if ($uri === null || ($uri->scheme === 'file' && strncasecmp($url, 'file:', 5) !== 0)) {
            // relative: it has no scheme of its own, unless a ':' comes before any '/', '?' or '#'
            $colon = strpos($url, ':');
            $stop = strcspn($url, '/?#');
            return $colon !== false && ($stop === strlen($url) || $colon < $stop) ? null : $url;
        }
        $scheme = Chars::asciiLower($uri->scheme);
        return $scheme === 'http' || $scheme === 'https' ? $url : null;
    }

    /** A URL from the metadata made absolute against the page, when the page has an address. */
    private function resolve(string $url): string
    {
        $base = $this->doc->base();
        return $base === null ? $url : Links::resolveString($url, $base);
    }

    /**
     * The metadata of the first item of an article type in the JSON-LD of the page. The blocks are read by
     * JsonLdReader (arrays and "@graph" opened, broken blocks put right where it can be done); the fields are taken as
     * Readability takes them. {"@id"} references are not followed on purpose: on real pages the publisher they lead
     * to is the company rather than the site, and the "primaryimage" may be any picture of the text, while
     * og:site_name and og:image, which come next, are what the site meant.
     *
     * @return array{?string, ?string, ?string, ?string, ?string, ?string}
     */
    private function readJsonLd(): array
    {
        foreach (JsonLdReader::read($this->doc)->items as $item) {
            foreach ($item->types as $type) {
                if (self::isArticleType($type)) {
                    return $this->readArticle($item->value);
                }
            }
        }
        return [null, null, null, null, null, null];
    }

    private static function isArticleType(?string $type): bool
    {
        if ($type === null || $type === '') {
            return false;
        }
        $slash = strrpos($type, '/');
        if ($slash !== false) {
            $type = substr($type, $slash + 1); // "http://example.org/vocab/NewsArticle"
        }
        return isset(self::ARTICLE_TYPES[$type]);
    }

    /** @return array{?string, ?string, ?string, ?string, ?string, ?string} */
    private function readArticle(JsonObject $article): array
    {
        // strings as written: entities are decoded once, by tidy(), as for the meta tags
        $name = self::string($article, 'name');
        $headline = self::string($article, 'headline');
        if ($name !== null && $headline !== null && $name !== $headline) {
            // both: the name, unless only the headline is like the title of the page
            $pageTitle = $this->articleTitle();
            $title = $pageTitle !== null && self::textSimilarity($headline, $pageTitle) > 0.75 && self::textSimilarity($name, $pageTitle) <= 0.75
                ? $headline
                : $name;
        } else {
            $title = $headline ?? $name;
        }

        $byline = $article->has('author') ? self::names($article->get('author')) : null;
        $excerpt = self::string($article, 'description');
        $publisher = $article->get('publisher');
        $siteName = $publisher instanceof JsonObject ? self::string($publisher, 'name') : null;
        $publishedTime = self::string($article, 'datePublished');
        $image = $article->has('image') ? self::imageUrl($article->get('image')) : null;
        return [$title, $byline, $excerpt, $siteName, $publishedTime, $image];
    }

    private static function string(JsonObject $element, string $property): ?string
    {
        $value = $element->get($property);
        if (!is_string($value)) {
            return null;
        }
        $value = Chars::trimUnicode($value);
        return $value === '' ? null : $value;
    }

    /** "name" of an object, the names of an array of them joined with ", ", or a plain string. */
    private static function names(mixed $author): ?string
    {
        if (is_string($author)) {
            return $author;
        }
        if ($author instanceof JsonObject) {
            return self::string($author, 'name');
        }
        if (is_array($author)) {
            $names = [];
            foreach ($author as $item) {
                $one = self::names($item);
                if ($one !== null && $one !== '') {
                    $names[] = Chars::trimUnicode($one);
                }
            }
            return $names === [] ? null : implode(', ', $names);
        }
        return null;
    }

    private static function imageUrl(mixed $image): ?string
    {
        if (is_string($image)) {
            return $image;
        }
        if ($image instanceof JsonObject) {
            return self::string($image, 'url') ?? self::string($image, 'contentUrl');
        }
        if (is_array($image)) {
            foreach ($image as $item) {
                $url = self::imageUrl($item);
                if ($url !== null && $url !== '') {
                    return $url;
                }
            }
        }
        return null;
    }

    // ----- the title -----

    private function pageTitle(): ?string
    {
        $title = self::K['title'];
        foreach ($this->keys as $i => $key) {
            if ($key === $title) {
                $text = Chars::trimUnicode($this->doc->at($i)->text());
                return $text === '' ? null : $text;
            }
        }
        return null;
    }

    /**
     * Readability's _getArticleTitle: the <title> without the name of the site ("Title | Site", "Site: Title"), or
     * the only <h1> when the title is too short or too long. Read once: it depends on the page only.
     */
    private function articleTitle(): ?string
    {
        if (!$this->articleTitleRead) {
            $this->articleTitle = $this->readArticleTitle();
            $this->articleTitleRead = true;
        }
        return $this->articleTitle;
    }

    private function readArticleTitle(): ?string
    {
        $original = $this->pageTitle();
        if ($original === null) {
            return $this->heading();
        }
        $original = Chars::scrub($original);

        $title = $original;
        $hierarchical = false;

        if (preg_match(self::SEPARATOR, $title) === 1) {
            $hierarchical = preg_match(self::HIERARCHICAL, $title) === 1;
            // before the last separator; if that is too short, after the first one
            $title = preg_replace(self::BEFORE_LAST_SEPARATOR, '$1', $original);
            if (self::wordCount($title) < 3) {
                $title = preg_replace(self::AFTER_FIRST_SEPARATOR, '$1', $original);
            }
        } elseif (str_contains($title, ': ')) {
            $heading = false;
            $h1 = self::K['h1'];
            $h2 = self::K['h2'];
            $trimmed = Chars::trimUnicode($title);
            foreach ($this->keys as $i => $key) {
                if (($key === $h1 || $key === $h2) && Chars::trimUnicode($this->doc->at($i)->text()) === $trimmed) {
                    $heading = true;
                    break;
                }
            }
            if (!$heading) {
                $title = substr($original, strrpos($original, ':') + 1);
                if (self::wordCount($title) < 3) {
                    $title = substr($original, strpos($original, ':') + 1);
                } elseif (self::wordCount(substr($original, 0, strpos($original, ':'))) > 5) {
                    $title = $original;
                }
            }
        } else {
            $length = Chars::utf16Length($title);
            if ($length > 150 || $length < 15) {
                $h1 = $this->heading();
                if ($h1 !== null) {
                    $title = $h1;
                }
            }
        }

        $title = preg_replace(self::SPACES, ' ', Chars::trimUnicode($title));
        $words = self::wordCount($title);
        if ($words <= 4 && (!$hierarchical || $words !== self::wordCount(preg_replace(self::SEPARATOR_CHARS, '', $original)) - 1)) {
            $title = $original;
        }
        return $title;
    }

    /** The text of the only <h1> of the page; null when it has none or more than one. */
    private function heading(): ?string
    {
        $found = null;
        $h1 = self::K['h1'];
        foreach ($this->keys as $i => $key) {
            if ($key !== $h1) {
                continue;
            }
            if ($found !== null) {
                return null;
            }
            $found = $this->doc->at($i)->text();
        }
        if ($found === null) {
            return null;
        }
        $found = Chars::trimUnicode($found);
        return $found === '' ? null : $found;
    }

    private static function wordCount(string $text): int
    {
        $text = Chars::trimUnicode($text);
        return $text === '' ? 0 : count(preg_split(self::SPACES, $text));
    }
}
