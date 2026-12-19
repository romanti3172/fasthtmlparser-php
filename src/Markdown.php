<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * @internal HTML → Markdown (CommonMark with the GitHub tables, strikethrough and task lists) in one pass over the tag
 * list. Port of Core/Markdown/MarkdownConverter*.cs from z3l.FastHtmlParser; positions are byte offsets.
 *
 * The tags are read as the parser recorded them, in document order; the text is what the source has between them.
 * Elements that end with something (a block, a list item, "**") are kept on a stack of frames, by their position in the
 * source; all others (span, font, custom tags) need nothing: their end tags are skipped as markup in the text. What is
 * written before a piece of content (a line break, a blank line, the indent of a list, its marker, "**") is only noted
 * and written when the content comes, so empty elements give nothing and no line ends with a space. The time and the
 * size of the result grow linearly with the page on any markup.
 *
 * Where .NET looks at one UTF-16 char, this port looks at one UTF-8 sequence: a char outside the BMP counts as the
 * surrogate .NET sees there (punctuation for the rules of emphasis, never a letter or a space).
 */
final class Markdown
{
    // ----- what a tag is in Markdown (MarkdownKinds.cs) -----

    private const INLINE = 0;     // span, font, label, custom tags, ...: only its content counts
    private const SKIP = 1;       // script, style, head, svg, select, ...: nothing of it is text of the page
    private const BLOCK = 2;      // div, p, section, ...: a paragraph of its own
    private const HEADING = 3;    // h1-h6
    // inline pairs, in this order
    private const STRONG = 4;
    private const EM = 5;
    private const DEL = 6;
    private const SUB = 7;
    private const SUP = 8;
    private const QUOTE = 9;
    private const LINK = 10;
    private const IMAGE = 11;
    private const CODE = 12;      // code, kbd, samp, tt
    private const PRE = 13;       // pre, listing, xmp, plaintext
    private const BR = 14;
    private const HR = 15;
    private const LIST = 16;      // ul, menu, dir
    private const ORDERED_LIST = 17;
    private const LIST_ITEM = 18;
    private const BLOCKQUOTE = 19;
    private const TERM = 20;      // dt
    private const DEFINITION = 21; // dd
    private const TABLE = 22;
    private const TABLE_ROW = 23;
    private const TABLE_CELL = 24; // td, th
    private const TABLE_PART = 25; // thead, tbody, tfoot
    private const CAPTION = 26;
    private const INPUT = 27;

    private const KIND_NAMES = [
        self::SKIP => [
            // not shown by a browser
            'head', 'title', 'script', 'style', 'noscript', 'template', 'noframes', 'noembed', '!--', '!doctype', '?xml',
            'meta', 'link', 'base', 'basefont', 'bgsound', 'param', 'source', 'track', 'col', 'colgroup', 'datalist',
            'wbr', 'area', 'map', 'frame', 'frameset', 'nextid', 'spacer',
            // shown, but not as text: pictures, players, form controls
            'svg', 'canvas', 'iframe', 'embed', 'object', 'applet', 'audio', 'video', 'select', 'option', 'optgroup',
            'textarea', 'keygen', 'isindex', 'progress', 'meter',
        ],
        self::BLOCK => [
            'html', 'body', 'p', 'div', 'section', 'article', 'aside', 'nav', 'header', 'footer', 'main', 'address',
            'figure', 'figcaption', 'form', 'fieldset', 'legend', 'details', 'summary', 'dialog', 'dl', 'hgroup',
            'search', 'center', 'marquee', 'multicol',
        ],
        self::HEADING => ['h1', 'h2', 'h3', 'h4', 'h5', 'h6'],
        self::STRONG => ['strong', 'b'],
        self::EM => ['em', 'i', 'cite', 'dfn', 'var'],
        self::DEL => ['del', 's', 'strike'],
        self::SUB => ['sub'],
        self::SUP => ['sup'],
        self::QUOTE => ['q'],
        self::LINK => ['a'],
        self::IMAGE => ['img'],
        self::CODE => ['code', 'kbd', 'samp', 'tt'],
        self::PRE => ['pre', 'listing', 'xmp', 'plaintext'],
        self::BR => ['br'],
        self::HR => ['hr'],
        self::LIST => ['ul', 'menu', 'dir'],
        self::ORDERED_LIST => ['ol'],
        self::LIST_ITEM => ['li'],
        self::BLOCKQUOTE => ['blockquote'],
        self::TERM => ['dt'],
        self::DEFINITION => ['dd'],
        self::TABLE => ['table'],
        self::TABLE_ROW => ['tr'],
        self::TABLE_CELL => ['td', 'th'],
        self::TABLE_PART => ['thead', 'tbody', 'tfoot'],
        self::CAPTION => ['caption'],
        self::INPUT => ['input'],
    ];

    private const KEY_H1 = TagNames::KEYS['h1'];
    private const KEY_CODE = TagNames::KEYS['code'];
    private const KEY_TH = TagNames::KEYS['th'];
    private const KEY_THEAD = TagNames::KEYS['thead'];

    /** @var array<int, int> the kind of every tag key */
    private static array $kinds = [];

    // ----- breaks: what separates the next content from what is written, in rising order -----

    private const NONE = 0;
    private const HARD = 1;   // <br>: a line break inside a paragraph
    private const LINE = 2;   // the next line: a list item, a table row
    private const BLANK = 3;  // a blank line: the next block

    // Deeper lists and quotes are not indented any more: every line of a page starts with at most this much.
    private const MAX_PREFIX_DEPTH = 32;
    private const MAX_PREFIX_WIDTH = 64;

    private const MARKER_BULLET = 1;
    private const MARKER_DEFINITION = 2;
    private const MARKER_NUMBER = 3; // + the number

    private const MAX_LIST_NUMBER = 999_999_999; // CommonMark: at most nine digits

    // What makes "**" before or after it count as emphasis where the text alone would not; nothing of it is shown.
    private const EMPTY_COMMENT = '<!---->';

    // The chars that may need a backslash wherever they stand. '#', '-', '+', '>', '=' and digits only start something
    // at the start of a block: see blockStart().
    private const SPECIAL = ['\\' => true, '`' => true, '*' => true, '_' => true, '[' => true, ']' => true,
        '<' => true, '&' => true, '|' => true, '~' => true];

    // char classes (cls())
    private const C_SPACE = 1;    // c <= ' ' or char.IsWhiteSpace
    private const C_PUNCT = 2;    // char.IsPunctuation or char.IsSymbol
    private const C_SURR = 4;     // outside the BMP: a surrogate in .NET
    private const C_WORD = 8;     // char.IsLetterOrDigit
    private const C_WHITE = 16;   // char.IsWhiteSpace

    /** @var array<string, int> */
    private static array $classes = [];
    /** what ends a run of chars that writeText() copies as they are */
    private static string $plainStop = '';
    /** the same for collectText() */
    private static string $collectStop = '';

    private const PLAIN_PATH_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789-._~/?=&#+,;';
    private const LANGUAGE_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789+-#._';
    private const ALNUM = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';

    // ----- the page -----

    private HtmlDocument $doc;
    private string $src;
    /** @var list<int> */
    private array $keys;
    /** @var list<int> */
    private array $starts;
    /** @var list<int> */
    private array $ends;
    /** @var list<int> */
    private array $innerStarts;
    /** @var list<int> */
    private array $innerEnds;
    /** @var list<int> */
    private array $parents;
    private int $count;
    private bool $links;
    private bool $images;
    private bool $pageRead = false;
    private ?Url $pageBase = null;
    private string $pageUrl = '';
    private ?string $pageSite = null;     // "https://example.com": what a link that starts with "/" is put after
    private ?string $pageFolder = null;   // "https://example.com/dir/": the same for a link that starts with a name
    private ?string $resolvedPrefix = null; // set by resolveUrl()

    // ----- the result: $out and then $buf; only $buf is ever shortened or changed -----

    private string $out = '';
    private int $outLen = 0;
    private string $buf = '';

    // ----- the open elements -----

    /** @var array<int, int> the last char of the element */
    private array $fEnd = [];
    /** @var array<int, int> the last char of its content */
    private array $fInnerEnd = [];
    /** @var array<int, int> */
    private array $fKind = [];
    /** @var array<int, int> what its kind needs: a list its next number (-1: bullets), a cell its colspan */
    private array $fA = [];
    /** @var array<int, int> the list around a list, the rowspan of a cell */
    private array $fB = [];
    /** @var array<int, int> the marker of a list */
    private array $fC = [];
    private int $frameCount = 0;
    private int $listFrame = -1;         // the innermost open list, or -1
    private int $lastListEnd = -1;       // the length of the result when the last list ended
    private int $lastListDepth = 0;      // the prefixes around that list
    private bool $lastListOrdered = false;
    private bool $lastListOther = false; // it had the other marker

    // ----- what is written before the next content -----

    private int $break = self::NONE;
    private int $breakDepth = PHP_INT_MAX; // how many of the prefixes the blank line keeps
    private bool $pendingSpace = false;  // whitespace seen: one space before the next text
    private bool $lineEmpty = true;      // nothing is written on the line (in the table cell) yet
    private bool $blockStart = true;     // the next char is where Markdown looks for "#", "-", "1." and the like
    private int $headingPending = 0;     // the level of a heading whose "## " is not written yet
    private int $headingStart = 0;       // where the text of the heading starts in the result
    private bool $inHeading = false;

    // ----- the prefixes of the lines: lists and quotes -----

    /** @var array<int, int> of a list item: its indent; 0: a quote, "> " */
    private array $pWidth = [];
    /** @var array<int, int> the marker that takes the place of the indent on the first line; 0 when it is written */
    private array $pMarker = [];
    /** @var array<int, bool> "*" and "1)" in place of "-" and "1." */
    private array $pOther = [];
    private int $prefixCount = 0;
    private int $prefixWidth = 0;        // the chars they put before every line
    private int $markerPending = 0;      // markers not written yet
    private int $cellPrefixBase = 0;     // the prefixes from here on are of lists inside the open table cell

    // ----- the open inline pairs, outermost first -----

    /** @var array<int, int> */
    private array $wKind = [];
    /** @var array<int, bool> its start is written */
    private array $wOpened = [];
    private int $wrapCount = 0;
    private int $wrapsOpened = 0;
    private int $wrapsToOpen = 0;
    private int $active = 0;             // a bit per kind: <b><b>x</b></b> is one pair
    private int $lastClose = self::INLINE; // the "**", "*" or "~~" written last, to join it with the same one right after
    private int $lastClosePosition = 0;
    private int $linkDepth = 0;          // inside the text of a link or of an image: brackets are escaped
    private int $bracket = -2;           // where the last plain ']' is in the result
    private int $closeRisk = 0;          // 1: the "**", "*" or "~~" written last comes after a punctuation char
    private int $closePosition = 0;      // where that marker ends in the result
    private string $closeMarker = "\0";  // its char
    private string $linkUrl = '';        // of the open link
    private ?string $linkPrefix = null;  // what its address is put after, see resolveUrl()
    private int $titleStart = 0;
    private int $titleLength = 0;

    // ----- one table at a time: a table with a table inside is not written as a table -----

    private int $tEnd = 0;               // the last char of the table
    private int $tColumns = 0;           // of its widest row
    private int $tRows = 0;              // rows written
    private int $tColumn = 0;            // in the open row: where the next cell goes
    private int $tRowEnd = 0;            // the last char of the open row
    private bool $tRowOpen = false;
    private bool $tHeaderRow = false;    // the first row is the heading row
    private bool $tSpans = false;        // a cell has a colspan or a rowspan
    private bool $inTable = false;
    private bool $gap = false;           // in a table, outside its cells: nothing there is text of the table
    private int $cellDepth = 0;          // 1 inside a cell
    /** @var array<int, int> per column, the rows below the current one that a cell with a rowspan covers */
    private array $covered = [];
    private int $coveredCount = 0;

    // The cells that may still be written without content, to make the rows of a table even. A row of 1000 columns
    // (colspan="1000") above 50,000 short rows would otherwise make megabytes of "|  |" out of a small page.
    private int $padBudget;

    /** The whole document as Markdown. */
    public static function document(HtmlDocument $doc, ?MarkdownOptions $options): string
    {
        return self::convert($doc, 0, -1, 0, PHP_INT_MAX, $options);
    }

    /** A tag as Markdown: the tag itself with its content. */
    public static function node(HtmlNode $n, ?MarkdownOptions $options): string
    {
        return self::convert($n->doc, $n->index, $n->index, $n->start, $n->end, $options);
    }

    /**
     * The Markdown of source[$start..$end]; $first is the first tag that starts in it, $root the tag that was asked
     * for, or -1.
     */
    private static function convert(HtmlDocument $doc, int $first, int $root, int $start, int $end, ?MarkdownOptions $options): string
    {
        $source = $doc->source;
        $n = strlen($source);
        if ($end >= $n) {
            $end = $n - 1;
        }
        if ($start > $end) {
            return '';
        }
        if (self::$kinds === []) {
            self::init();
        }

        // the length as .NET counts it (UTF-16 code units): it sets how much padding the tables of the page may get
        $bytes = count_chars($start === 0 && $end === $n - 1 ? $source : substr($source, $start, $end - $start + 1), 0);
        $length = $end - $start + 1;
        for ($b = 0x80; $b < 0xC0; $b++) {
            $length -= $bytes[$b]; // a continuation byte
        }
        for ($b = 0xF0; $b < 0xF8; $b++) {
            $length += $bytes[$b]; // a char outside the BMP: two code units
        }
        $c = new self($doc, $options ?? new MarkdownOptions(), $length);
        $c->run($first, $root, $start, $end);
        return $c->out . $c->buf;
    }

    private static function init(): void
    {
        $kinds = array_fill(0, count(TagNames::NAMES), self::INLINE);
        foreach (self::KIND_NAMES as $kind => $names) {
            foreach ($names as $name) {
                $kinds[TagNames::KEYS[$name]] = $kind;
            }
        }

        $classes = [];
        for ($o = 0; $o < 128; $o++) {
            $ch = chr($o);
            $c = 0;
            if ($o <= 0x20) {
                $c |= self::C_SPACE;
            }
            if ($o === 0x20 || ($o >= 0x09 && $o <= 0x0d)) {
                $c |= self::C_WHITE;
            }
            if ($o > 0x20 && $o < 0x7f && strspn($ch, self::ALNUM) === 0) {
                $c |= self::C_PUNCT;
            }
            if (strspn($ch, self::ALNUM) === 1) {
                $c |= self::C_WORD;
            }
            $classes[$ch] = $c;
        }
        self::$classes = $classes;

        $controls = '';
        for ($o = 0; $o <= 0x20; $o++) {
            $controls .= chr($o);
        }
        // the first bytes of the whitespace chars outside ASCII
        self::$plainStop = $controls . "\\`*_[]<&|~\xC2\xE1\xE2\xE3";
        self::$collectStop = $controls . "<&\xC2\xE1\xE2\xE3";
        self::$kinds = $kinds;
    }

    private function __construct(HtmlDocument $doc, MarkdownOptions $options, int $length)
    {
        $this->doc = $doc;
        $this->src = $doc->source;
        $this->keys = $doc->keys;
        $this->starts = $doc->starts;
        $this->ends = $doc->ends;
        $this->innerStarts = $doc->innerStarts;
        $this->innerEnds = $doc->innerEnds;
        $this->parents = $doc->parents;
        $this->count = $doc->size;
        $this->links = $options->links;
        $this->images = $options->images;

        // cells written only to make the rows of a table even, see scanTable()
        $this->padBudget = 4 * $length + 4096;
    }

    // ----- the result -----

    private function len(): int
    {
        return $this->outLen + strlen($this->buf);
    }

    /** The last byte of the result; "" when it is empty. */
    private function lastByte(): string
    {
        if ($this->buf !== '') {
            return $this->buf[-1];
        }
        return $this->outLen > 0 ? $this->out[-1] : '';
    }

    private function byteAt(int $pos): string
    {
        return $pos >= $this->outLen ? $this->buf[$pos - $this->outLen] : $this->out[$pos];
    }

    private function setByteAt(int $pos, string $c): void
    {
        if ($pos >= $this->outLen) {
            $this->buf[$pos - $this->outLen] = $c;
        } else {
            $this->out[$pos] = $c;
        }
    }

    /** The last char of the result (one UTF-8 sequence); the result is not empty. */
    private function lastChar(): string
    {
        $tail = strlen($this->buf) >= 4 ? substr($this->buf, -4) : substr($this->out, -4) . $this->buf;
        $i = strlen($tail) - 1;
        while ($i > 0 && $i > strlen($tail) - 4 && (ord($tail[$i]) & 0xC0) === 0x80) {
            $i--;
        }
        $ch = substr($tail, $i);
        return strlen($ch) === self::charLength(ord($ch[0])) ? $ch : $tail[-1];
    }

    /** Takes the last $n bytes off the result. */
    private function truncate(int $n): void
    {
        if (strlen($this->buf) > 4096) {
            // what is kept back is moved out first, so that shortening never copies much
            $this->out .= substr($this->buf, 0, -64);
            $this->outLen = strlen($this->out);
            $this->buf = substr($this->buf, -64);
        }
        if (strlen($this->buf) < $n) {
            $this->buf = substr($this->out, -64) . $this->buf;
            $this->out = substr($this->out, 0, -64);
            $this->outLen = strlen($this->out);
        }
        $this->buf = substr($this->buf, 0, -$n);
    }

    // ----- chars -----

    private static function charLength(int $lead): int
    {
        if ($lead < 0xC0) {
            return 1;
        }
        return $lead < 0xE0 ? 2 : ($lead < 0xF0 ? 3 : 4);
    }

    /** The char (UTF-8 sequence) at $i; "\0" past the end. */
    private static function charAt(string $s, int $i): string
    {
        if (!isset($s[$i])) {
            return "\0";
        }
        $o = ord($s[$i]);
        return $o < 0x80 ? $s[$i] : substr($s, $i, self::charLength($o));
    }

    /** The class of a char (C_*), as .NET sees it. */
    private static function cls(string $ch): int
    {
        $c = self::$classes[$ch] ?? null;
        if ($c !== null) {
            return $c;
        }
        if (strlen($ch) >= 4) {
            $c = self::C_SURR;
        } elseif (preg_match('/^' . Chars::UNICODE_SPACE . '$/', $ch) === 1) {
            $c = self::C_SPACE | self::C_WHITE;
        } elseif (preg_match('/^[\p{P}\p{S}]$/u', $ch) === 1) {
            $c = self::C_PUNCT;
        } elseif (preg_match('/^[\p{L}\p{Nd}]$/u', $ch) === 1) {
            $c = self::C_WORD;
        } else {
            $c = 0;
        }
        if (count(self::$classes) < 65536) {
            self::$classes[$ch] = $c;
        }
        return $c;
    }

    private static function isSpace(string $ch): bool
    {
        return (self::cls($ch) & self::C_SPACE) !== 0;
    }

    /** A punctuation char for the rules of emphasis: Unicode punctuation and symbols (an emoji is one). */
    private static function isPunctuation(string $ch): bool
    {
        return (self::cls($ch) & (self::C_PUNCT | self::C_SURR)) !== 0;
    }

    /** The whitespace at the start of $s, as .NET's Trim() sees it, in bytes. */
    private static function leadingSpace(string $s): int
    {
        $n = strlen($s);
        $i = 0;
        while ($i < $n) {
            $o = ord($s[$i]);
            if ($o === 0x20 || ($o >= 0x09 && $o <= 0x0d)) {
                $i++;
                continue;
            }
            if ($o === 0xC2 || $o === 0xE1 || $o === 0xE2 || $o === 0xE3) {
                $ch = substr($s, $i, $o === 0xC2 ? 2 : 3);
                if ((self::cls($ch) & self::C_WHITE) !== 0) {
                    $i += strlen($ch);
                    continue;
                }
            }
            break;
        }
        return $i;
    }

    /** The length of $s without the whitespace at its end, as .NET's TrimEnd() sees it. */
    private static function trimmedEnd(string $s): int
    {
        $i = strlen($s);
        while ($i > 0) {
            $o = ord($s[$i - 1]);
            if ($o === 0x20 || ($o >= 0x09 && $o <= 0x0d)) {
                $i--;
                continue;
            }
            if ($o >= 0x80 && $i >= 2) {
                $two = substr($s, $i - 2, 2);
                if ($two === "\xC2\x85" || $two === "\xC2\xA0") {
                    $i -= 2;
                    continue;
                }
                if ($i >= 3 && (self::cls(substr($s, $i - 3, 3)) & self::C_WHITE) !== 0) {
                    $i -= 3;
                    continue;
                }
            }
            break;
        }
        return $i;
    }

    private static function trim(string $s): string
    {
        if ($s === '' || (($o = ord($s[0])) > 0x20 && $o < 0x80 && ($o = ord($s[-1])) > 0x20 && $o < 0x80)) {
            return $s;
        }
        $start = self::leadingSpace($s);
        if ($start === strlen($s)) {
            return '';
        }
        $end = self::trimmedEnd($s);
        return $start === 0 && $end === strlen($s) ? $s : substr($s, $start, $end - $start);
    }

    // ----- the open elements -----

    private function push(int $i, int $kind, int $a = 0, int $b = 0, int $c = 0): void
    {
        $f = $this->frameCount++;
        $this->fEnd[$f] = $this->ends[$i];
        $this->fInnerEnd[$f] = $this->innerEnds[$i];
        $this->fKind[$f] = $kind;
        $this->fA[$f] = $a;
        $this->fB[$f] = $b;
        $this->fC[$f] = $c;
    }

    private function run(int $first, int $root, int $start, int $end): void
    {
        $starts = $this->starts;
        $ends = $this->ends;
        $innerStarts = $this->innerStarts;
        $innerEnds = $this->innerEnds;
        $keys = $this->keys;
        $kinds = self::$kinds;
        $count = $this->count;
        $pos = $start; // the source is written up to here

        for ($i = $first; $i < $count; $i++) {
            $tagStart = $starts[$i];
            if ($tagStart > $end) {
                break;
            }

            while ($this->frameCount > 0 && $this->fEnd[$this->frameCount - 1] < $tagStart) {
                $pos = $this->closeFrame($pos);
            }
            if ($tagStart > $pos) {
                $this->text($pos, $tagStart);
            }

            // a tag without an end (<br>, <img>, a comment) has no content
            $container = $innerStarts[$i] > 0 && $innerEnds[$i] > 0;
            $pos = $container ? $innerStarts[$i] : $ends[$i] + 1;

            $key = $keys[$i];
            if ($key < 0) {
                continue; // a custom tag: only its content counts
            }
            $kind = $kinds[$key];
            if ($kind === self::INLINE) {
                continue;
            }

            if ($this->inTable && $this->tRowOpen && $this->cellDepth === 0 && $tagStart > $this->tRowEnd) {
                $this->endRow();
            }

            if ($this->openTag($i, $kind, $container, $i === $root)) {
                // written as a whole, or left out: the tags inside it are passed over
                $nodeEnd = $ends[$i];
                $pos = $nodeEnd + 1;
                while ($i + 1 < $count && $starts[$i + 1] <= $nodeEnd) {
                    $i++;
                }
            }
        }

        while ($this->frameCount > 0) {
            $pos = $this->closeFrame($pos);
        }
        $this->text($pos, $end + 1);
    }

    /** Returns true when the element is done with: its content is not to be read as tags and text. */
    private function openTag(int $i, int $kind, bool $container, bool $isRoot): bool
    {
        if ($this->gap) {
            // Between the cells of a table only the parts of the table count, and what is wrapped around them.
            switch ($kind) {
                case self::TABLE:
                case self::TABLE_ROW:
                case self::TABLE_CELL:
                case self::TABLE_PART:
                case self::CAPTION:
                case self::STRONG:
                case self::EM:
                case self::DEL:
                case self::SUB:
                case self::SUP:
                case self::QUOTE:
                case self::LINK:
                    break;

                case self::SKIP:
                case self::CODE:
                case self::PRE:
                    return true;

                default:
                    return false;
            }
        }

        switch ($kind) {
            case self::SKIP:
                return !$isRoot; // asked for directly (a title's markdown()), it still gives its text

            case self::BLOCK:
                $this->break(self::BLANK);
                if ($container) {
                    $this->push($i, self::BLOCK);
                }
                return false;

            case self::HEADING:
                $this->break(self::BLANK);
                if (!$container) {
                    return false;
                }
                if ($this->inHeading || $this->cellDepth > 0) {
                    $this->push($i, self::BLOCK);
                    return false;
                }
                $this->inHeading = true;
                $this->headingPending = $this->keys[$i] - self::KEY_H1 + 1;
                $this->push($i, self::HEADING);
                return false;

            case self::STRONG:
            case self::EM:
            case self::DEL:
            case self::SUB:
            case self::SUP:
            case self::QUOTE:
                if ($container && $this->activate($kind)) {
                    $this->push($i, $kind);
                }
                return false;

            case self::LINK:
                // a link inside a link is its text
                if ($container && $this->links && ($this->active & (1 << (self::LINK - self::STRONG))) === 0
                    && $this->readLink($i) && $this->activate(self::LINK)) {
                    $this->push($i, self::LINK);
                }
                return false;

            case self::IMAGE:
                if ($this->images) {
                    $this->writeImage($i);
                }
                return false;

            case self::CODE:
                if (!$container) {
                    return false;
                }
                $this->writeCode($i);
                return true;

            case self::PRE:
                if (!$container) {
                    return false;
                }
                if ($this->inHeading || $this->cellDepth > 0) {
                    // one line there: a code span, set apart as a block is
                    $this->break(self::BLANK);
                    $this->writeCode($i);
                    $this->break(self::BLANK);
                } else {
                    $this->writePre($i);
                }
                return true;

            case self::BR:
                $this->break(self::HARD);
                return false;

            case self::HR:
                $this->break(self::BLANK);
                if ($this->inHeading || $this->cellDepth > 0) {
                    return false; // no rule in one line: what it separates is set apart
                }
                $this->startLine();
                $this->buf .= '---';
                $this->lineEmpty = false;
                $this->blockStart = false;
                $this->break(self::BLANK);
                return false;

            case self::LIST:
            case self::ORDERED_LIST:
                // a list in a list item follows its text on the next line; any other list is a block of its own
                $this->break($this->prefixCount > 0 && $this->pWidth[$this->prefixCount - 1] !== 0 ? self::LINE : self::BLANK);
                if (!$container) {
                    return false;
                }

                // Two lists of one kind with nothing between them would be read as one list:
                // the second one gets the other marker ("*" for "-", "1)" for "1.").
                $ordered = $kind === self::ORDERED_LIST;
                $other = $this->lastListEnd === $this->len() && $this->lastListOrdered === $ordered
                    && $this->lastListDepth === $this->prefixCount && !$this->lastListOther;

                $this->push($i, self::LIST, $ordered ? $this->readStart($i) : -1, $this->listFrame, $other ? 1 : 0);
                $this->listFrame = $this->frameCount - 1;
                return false;

            case self::LIST_ITEM:
                $this->break(self::LINE);
                $this->lastListEnd = -1;
                if (!$container) {
                    return false;
                }

                $marker = self::MARKER_BULLET;
                $width = 2;
                $other = false;
                $list = $this->listFrame;
                if ($list >= 0) {
                    $other = $this->fC[$list] !== 0;
                    $number = $this->fA[$list];
                    if ($number >= 0) {
                        $marker = self::MARKER_NUMBER + $number;
                        $width = strlen((string) $number) + 2;
                        if ($number < self::MAX_LIST_NUMBER) {
                            $this->fA[$list]++;
                        }
                    }
                }

                if (!$this->canIndent($width)) {
                    $this->push($i, self::LIST_ITEM);
                    return false;
                }
                $this->pushPrefix($width, $marker, $other);
                $this->push($i, self::LIST_ITEM, 1);
                return false;

            case self::BLOCKQUOTE:
                $this->break(self::BLANK);
                if (!$container) {
                    return false;
                }
                if (!$this->canIndent(2) || $this->inHeading || $this->cellDepth > 0) {
                    $this->push($i, self::BLOCK);
                    return false;
                }
                $this->pushPrefix(0, 0, false);
                $this->push($i, self::BLOCKQUOTE);
                return false;

            case self::TERM:
                $this->break(self::BLANK);
                if ($container) {
                    $this->push($i, self::TERM);
                }
                return false;

            case self::DEFINITION:
                $this->break(self::LINE);
                if (!$container) {
                    return false;
                }
                if (!$this->canIndent(2)) {
                    $this->push($i, self::LIST_ITEM);
                    return false;
                }
                $this->pushPrefix(2, self::MARKER_DEFINITION, false);
                $this->push($i, self::LIST_ITEM, 1);
                return false;

            case self::INPUT:
                $this->writeCheckbox($i);
                return false;

            case self::TABLE:
                $this->openTable($i, $container);
                return false;

            case self::TABLE_ROW:
                $this->openRow($i, $container);
                return false;

            case self::TABLE_CELL:
                $this->openCell($i, $container);
                return false;

            case self::CAPTION:
                return $this->openCaption($i, $container);

            default: // thead, tbody, tfoot
                return false;
        }
    }

    /** Ends the innermost open element; returns the position after it. */
    private function closeFrame(int $pos): int
    {
        $f = --$this->frameCount;
        $kind = $this->fKind[$f];
        $this->text($pos, $this->fInnerEnd[$f] + 1);

        switch ($kind) {
            case self::BLOCK:
                $this->break(self::BLANK);
                break;

            case self::HEADING:
                $written = $this->headingPending === 0;
                $this->inHeading = false;
                $this->headingPending = 0;
                $this->pendingSpace = false;
                $this->break(self::BLANK);
                if ($written) {
                    $this->escapeHeadingEnd();
                }
                break;

            case self::STRONG:
            case self::EM:
            case self::DEL:
            case self::SUB:
            case self::SUP:
            case self::QUOTE:
            case self::LINK:
                $this->deactivate($kind);
                break;

            case self::LIST:
                $this->listFrame = $this->fB[$f];
                $this->lastListEnd = $this->len();
                $this->lastListOrdered = $this->fA[$f] >= 0;
                $this->lastListOther = $this->fC[$f] !== 0;
                $this->lastListDepth = $this->prefixCount;
                $this->break(self::BLANK);
                break;

            case self::LIST_ITEM:
                // A blank line asked for at the end of an item (</p></li>, </ul></li>) is not one between the items.
                if ($this->fA[$f] !== 0 && $this->popPrefix() && $this->break > self::LINE) {
                    $this->break = self::LINE;
                }
                $this->lastListEnd = -1; // a list in the next item is not a neighbour of the one that ended in this item
                $this->break(self::LINE);
                break;

            case self::BLOCKQUOTE:
                $this->popPrefix();
                $this->break(self::BLANK);
                break;

            case self::TERM:
                $this->break(self::LINE);
                break;

            case self::TABLE:
                $this->closeTable();
                break;

            case self::TABLE_CELL:
                $this->closeCell($this->fA[$f], $this->fB[$f]);
                break;

            case self::CAPTION:
                $this->break(self::BLANK);
                $this->gap = true;
                break;
        }

        return $this->fEnd[$f] + 1;
    }

    // ----- text -----

    /** Writes the source text [$from, $to): what is between two tags. */
    private function text(int $from, int $to): void
    {
        if ($to <= $from || $this->gap) {
            return;
        }
        $text = substr($this->src, $from, $to - $from);
        if (strpbrk($text, '<&') !== false) {
            $text = self::clean($text);
        }
        $this->writeText($text);
    }

    /** Whether the '<' at $i starts markup: as in HTML5, only before an ASCII letter, '/', '!' or '?'. */
    private static function isMarkupStart(string $s, int $i): bool
    {
        if (!isset($s[$i + 1])) {
            return false;
        }
        $o = ord($s[$i + 1]) | 0x20;
        return ($o >= 0x61 && $o <= 0x7a) || $s[$i + 1] === '/' || $s[$i + 1] === '!' || $s[$i + 1] === '?';
    }

    /**
     * The text without what is left of the markup in it (end tags, a tag cut off by the next one) and with its
     * character references decoded.
     */
    private static function clean(string $text): string
    {
        $out = '';
        $n = strlen($text);
        $i = 0;
        while (true) {
            $k = strcspn($text, '<&', $i);
            if ($k > 0) {
                $out .= substr($text, $i, $k);
                $i += $k;
            }
            if ($i >= $n) {
                break;
            }
            if ($text[$i] === '<') {
                if (self::isMarkupStart($text, $i)) {
                    $close = strpos($text, '>', $i + 1);
                    if ($close === false) {
                        break; // an unfinished tag: the rest is markup
                    }
                    $i = $close + 1;
                    continue;
                }
                $out .= '<';
                $i++;
                continue;
            }
            $decoded = Decode::decodeReference($text, $i + 1, $consumed);
            if ($decoded !== null) {
                $out .= $decoded;
                $i += 1 + $consumed;
                continue;
            }
            $out .= '&';
            $i++;
        }
        return $out;
    }

    /**
     * The text of source[$from..$to): tags, comments and invisible content removed, character references decoded.
     * Whitespace is collapsed and trimmed, or with $preserve kept as written (line breaks as LF, <br> as a line
     * break). $raw: the content is text only, nothing in it is a tag or a character reference.
     */
    private function collectText(int $from, int $to, bool $preserve, bool $raw = false): string
    {
        if ($to <= $from) {
            return '';
        }
        $text = substr($this->src, $from, $to - $from);
        $n = strlen($text);
        $out = '';
        $space = false;
        $stop = $preserve ? ($raw ? "\r" : "<&\r") : self::$collectStop;
        $i = 0;

        while ($i < $n) {
            $k = strcspn($text, $stop, $i);
            if ($k > 0) {
                if ($space) {
                    $out .= ' ';
                    $space = false;
                }
                $out .= substr($text, $i, $k);
                $i += $k;
                continue;
            }

            $c = $text[$i];
            if ($c === '<' && !$raw && self::isMarkupStart($text, $i)) {
                if ($preserve && self::isLineBreakTag($text, $i)) {
                    $out .= "\n";
                }
                $last = Text::skipMarkup($text, $i);
                if ($last < 0) {
                    break;
                }
                $i = $last + 1;
                continue;
            }

            $ch = $c;
            $advance = 1;
            if ($c === '&' && !$raw) {
                $decoded = Decode::decodeReference($text, $i + 1, $consumed);
                if ($decoded !== null) {
                    $ch = $decoded;
                    $advance = 1 + $consumed;
                }
            } elseif (ord($c) >= 0x80) {
                $ch = self::charAt($text, $i);
                $advance = strlen($ch);
            }

            if ($preserve) {
                if ($ch === "\r") {
                    // CR LF and a lone CR are line breaks, as a browser reads the page
                    if ($i + $advance < $n && $text[$i + $advance] === "\n") {
                        $i += $advance;
                        continue;
                    }
                    $ch = "\n";
                }
                $out .= $ch;
            } elseif ((self::cls(self::charAt($ch, 0)) & self::C_SPACE) !== 0) {
                $space = $out !== '';
            } else {
                if ($space) {
                    $out .= ' ';
                    $space = false;
                }
                $out .= $ch;
            }
            $i += $advance;
        }

        return $out;
    }

    /** Whether the tag at $i is a <br>. */
    private static function isLineBreakTag(string $text, int $i): bool
    {
        return $i + 3 < strlen($text)
            && (ord($text[$i + 1]) | 0x20) === 0x62
            && (ord($text[$i + 2]) | 0x20) === 0x72
            && ($text[$i + 3] === '>' || $text[$i + 3] === '/' || (self::cls(self::charAt($text, $i + 3)) & self::C_WHITE) !== 0);
    }

    // ----- attributes -----

    /** Position of the '>' that ends the opening tag. */
    private function openTagEnd(int $i): int
    {
        $end = $this->innerStarts[$i] > 0 && $this->innerEnds[$i] > 0 ? $this->innerStarts[$i] - 1 : $this->ends[$i];
        return min($end, strlen($this->src));
    }

    private function scanner(int $i): AttrScanner
    {
        return new AttrScanner($this->src, $this->starts[$i], $this->openTagEnd($i));
    }

    /** The value of the first attribute with that name as written, or "". */
    private function attribute(int $i, string $name): string
    {
        $s = $this->scanner($i);
        $length = strlen($name);
        while ($s->next()) {
            if ($s->nameLength === $length && strncasecmp(substr($this->src, $s->nameStart, $length), $name, $length) === 0) {
                return $s->valueStart < 0 ? '' : substr($this->src, $s->valueStart, $s->valueLength);
            }
        }
        return '';
    }

    private static function decoded(string $raw): string
    {
        return strpbrk($raw, "&\r") !== false ? Decode::decode($raw, true) : $raw;
    }

    /** The number an ordered list starts with. */
    private function readStart(int $i): int
    {
        $value = self::trim($this->attribute($i, 'start'));
        if ($value === '' || strlen($value) > 9 || strspn($value, '0123456789') !== strlen($value)) {
            return 1;
        }
        return (int) $value;
    }

    // ----- links and images -----

    /** Reads href and title of an <a>; false when it is not a link to write (no address, a script). */
    private function readLink(int $i): bool
    {
        $src = $this->src;
        $href = '';
        $hasHref = false;
        $hasTitle = false;
        $titleStart = 0;
        $titleLength = 0;

        $s = $this->scanner($i);
        while ($s->next()) {
            if ($s->nameLength === 4) {
                if ($hasHref || strncasecmp(substr($src, $s->nameStart, 4), 'href', 4) !== 0) {
                    continue;
                }
                $hasHref = true;
                if ($s->valueStart >= 0) {
                    $href = substr($src, $s->valueStart, $s->valueLength);
                }
            } elseif ($s->nameLength === 5) {
                if ($hasTitle || strncasecmp(substr($src, $s->nameStart, 5), 'title', 5) !== 0) {
                    continue;
                }
                $hasTitle = true;
                if ($s->valueStart >= 0) {
                    $titleStart = $s->valueStart;
                    $titleLength = $s->valueLength;
                }
            }
        }

        if (!$hasHref) {
            return false;
        }
        $url = $this->resolveUrl($href);
        if (!self::isUsableUrl($url)) {
            return false;
        }

        $this->linkUrl = $url;
        $this->linkPrefix = $this->resolvedPrefix;
        $this->titleStart = $titleStart;
        $this->titleLength = $titleLength;
        return true;
    }

    /**
     * The address as href() gives it: character references decoded and, when the page has a URL, made absolute:
     * $this->resolvedPrefix, if there is one, followed by what is returned. Null for an empty address and for "#".
     */
    private function resolveUrl(string $raw): ?string
    {
        $this->resolvedPrefix = null;
        $raw = self::trim($raw);
        if ($raw === '' || $raw === '#') {
            return null;
        }

        $decode = strpbrk($raw, "&\r") !== false;
        if (!$decode && (strncasecmp($raw, 'http://', 7) === 0 || strncasecmp($raw, 'https://', 8) === 0)) {
            return $raw; // already what it would be resolved to
        }

        if (!$this->pageRead) {
            $this->pageRead = true;
            $this->pageUrl = $this->doc->url;
            $this->pageBase = $this->doc->base();
            if ($this->pageBase !== null) {
                [$this->pageSite, $this->pageFolder] = $this->doc->pagePrefixes();
            }
        }
        if ($this->pageBase === null) {
            return $decode ? Decode::decode($raw, true) : $raw;
        }

        // Most links of a page are plain paths ("/catalogue/page-2.html", "item.html?id=5"): resolved, they are the
        // address of the site or of the folder of the page followed by the link as it is written.
        if (!$decode && self::isPlainPath($raw)) {
            $prefix = $raw[0] === '/' ? $this->pageSite : $this->pageFolder;
            if ($prefix !== null) {
                $this->resolvedPrefix = $prefix;
                return $raw;
            }
        }

        return Links::correctLink($raw, $this->pageUrl, $this->pageBase);
    }

    /**
     * A link that is made absolute by putting it after the address of the site or of the folder of the page: a path of
     * plain chars with nothing to resolve in it (no "." or ".." names, no "//", no percent-escapes), that starts with
     * "/" or with a name.
     */
    private static function isPlainPath(string $link): bool
    {
        $first = $link[0];
        if ($first === '/' ? (isset($link[1]) && $link[1] === '/') : strspn($first, self::ALNUM) === 0) {
            return false;
        }
        if (strspn($link, self::PLAIN_PATH_CHARS) !== strlen($link)) {
            return false;
        }

        // a name that is or ends with a dot, an empty name, an empty query or fragment
        $last = $link[-1];
        return !str_contains($link, '/.') && !str_contains($link, './') && !str_contains($link, '//')
            && $last !== '.' && $last !== '?' && $last !== '#'
            && !str_contains($link, '.?') && !str_contains($link, '.#');
    }

    /** An address worth writing: not a script and not a file packed into the page. */
    private static function isUsableUrl(?string $url): bool
    {
        if ($url === null || $url === '') {
            return false;
        }

        // every scheme left out has a ':' among its first chars
        $colon = strpos(substr($url, 0, 12), ':');
        if ($colon === false) {
            return true;
        }
        $scheme = strtolower(substr($url, 0, $colon));
        return $scheme !== 'javascript' && $scheme !== 'vbscript' && $scheme !== 'data';
    }

    private function writeImage(int $i): void
    {
        $src = $this->src;
        $source = '';
        $lazy = '';
        $alt = '';
        $title = '';
        $lazyRank = 0;

        $s = $this->scanner($i);
        while ($s->next()) {
            if ($s->valueStart < 0 || $s->valueLength === 0) {
                continue;
            }
            $length = $s->nameLength;
            if ($length !== 3 && $length !== 5 && $length !== 8 && $length !== 13) {
                continue;
            }
            $name = strtolower(substr($src, $s->nameStart, $length));
            $value = substr($src, $s->valueStart, $s->valueLength);
            switch ($name) {
                case 'src':
                    if ($source === '') {
                        $source = $value;
                    }
                    break;
                case 'alt':
                    if ($alt === '') {
                        $alt = $value;
                    }
                    break;
                case 'title':
                    if ($title === '') {
                        $title = $value;
                    }
                    break;
                // Images loaded by a script when they scroll into view: the real address is in one of these,
                // and src, if there is one, is a placeholder.
                case 'data-src':
                    if ($lazyRank < 3) {
                        $lazy = $value;
                        $lazyRank = 3;
                    }
                    break;
                case 'data-lazy-src':
                    if ($lazyRank < 2) {
                        $lazy = $value;
                        $lazyRank = 2;
                    }
                    break;
                case 'data-original':
                    if ($lazyRank < 1) {
                        $lazy = $value;
                        $lazyRank = 1;
                    }
                    break;
            }
        }

        $url = $this->resolveUrl($lazy);
        if (!self::isUsableUrl($url)) {
            $url = $this->resolveUrl($source);
            if (!self::isUsableUrl($url)) {
                return;
            }
        }
        $prefix = $this->resolvedPrefix;

        $this->beginContent('!');
        $this->buf .= '![';
        $this->lineEmpty = false;
        $this->blockStart = false;

        $text = self::trim(self::decoded($alt));
        if ($text !== '') {
            $this->linkDepth++;
            $this->writeText($text);
            $this->linkDepth--;
            $this->pendingSpace = false;
        }

        $this->buf .= '](';
        $this->writeUrl($prefix, $url);
        if ($title !== '') {
            $this->writeTitle($title);
        }
        $this->buf .= ')';
    }

    /** A checkbox that starts a list item makes it a task: "- [x] done". */
    private function writeCheckbox(int $i): void
    {
        if ($this->prefixCount === 0) {
            return;
        }
        $marker = $this->pMarker[$this->prefixCount - 1];
        if ($marker === 0 || $marker === self::MARKER_DEFINITION) {
            return;
        }

        $isCheckbox = false;
        $isChecked = false;
        $s = $this->scanner($i);
        while ($s->next()) {
            if ($s->nameLength === 4 && $s->valueStart >= 0 && strncasecmp(substr($this->src, $s->nameStart, 4), 'type', 4) === 0) {
                $isCheckbox = strcasecmp(self::trim(substr($this->src, $s->valueStart, $s->valueLength)), 'checkbox') === 0;
            } elseif ($s->nameLength === 7 && strncasecmp(substr($this->src, $s->nameStart, 7), 'checked', 7) === 0) {
                $isChecked = true;
            }
        }
        if (!$isCheckbox) {
            return;
        }

        $this->beginContent('['); // the marker of the item
        $this->buf .= $isChecked ? '[x]' : '[ ]';
        $this->lineEmpty = false;
        $this->blockStart = false;
        $this->pendingSpace = true;
    }

    // ----- code -----

    /** <code>, <kbd>, <samp>, <tt>: a code span. */
    private function writeCode(int $i): void
    {
        $code = $this->collectText($this->innerStarts[$i], $this->innerEnds[$i] + 1, false);
        if ($code === '') {
            return;
        }

        // the fence is one backtick longer than the longest run of them in the code
        $fence = str_repeat('`', self::longestRun($code) + 1);
        $pad = $code[0] === '`' || $code[-1] === '`' ? ' ' : '';

        $this->beginContent('`');
        if ($this->cellDepth > 0) {
            $code = str_replace('|', '\\|', $code); // a table is split into cells before its code spans are read
        }
        $this->buf .= $fence . $pad . $code . $pad . $fence;
        $this->lineEmpty = false;
        $this->blockStart = false;
    }

    /** <pre>: a fenced code block, with the language of class="language-…". */
    private function writePre(int $i): void
    {
        // the content of <xmp> is text as written, with its tags and character references
        $code = $this->collectText($this->innerStarts[$i], $this->innerEnds[$i] + 1, true, Parser::isRawText($this->keys[$i]));

        // a line break right after <pre> is not part of its text
        $start = $code !== '' && $code[0] === "\n" ? 1 : 0;
        $end = self::trimmedEnd($code);
        if ($end <= $start) {
            return;
        }
        $code = substr($code, $start, $end - $start);

        $language = $this->readLanguage($i);

        $this->break(self::BLANK);
        $this->startLine();

        $fence = str_repeat('`', max(3, self::longestRun($code) + 1));
        $this->buf .= $fence . $language;

        foreach (explode("\n", $code) as $line) {
            $this->newLine($line === '');
            $this->buf .= $line;
        }

        $this->newLine(false);
        $this->buf .= $fence;
        $this->lineEmpty = false;
        $this->blockStart = false;
        $this->break(self::BLANK);
    }

    /** The language of a code block: class="language-x" or "lang-x" on the <pre> or on its <code>. */
    private function readLanguage(int $i): string
    {
        $language = self::languageOf($this->attribute($i, 'class'));
        if ($language !== '' || $i + 1 >= $this->count) {
            return $language;
        }
        $child = $i + 1;
        return $this->starts[$child] < $this->ends[$i] && $this->keys[$child] === self::KEY_CODE
            ? self::languageOf($this->attribute($child, 'class')) : '';
    }

    private static function languageOf(string $classes): string
    {
        if ($classes === '') {
            return '';
        }
        foreach (preg_split('/' . Chars::UNICODE_SPACE . '++/', $classes) as $name) {
            if (strncasecmp($name, 'language-', 9) === 0) {
                $prefix = 9;
            } elseif (strncasecmp($name, 'lang-', 5) === 0) {
                $prefix = 5;
            } else {
                continue;
            }
            $length = strlen($name);
            if ($length === $prefix || $length > $prefix + 32) {
                continue;
            }
            $name = substr($name, $prefix);
            if (strspn($name, self::LANGUAGE_CHARS) === strlen($name)) {
                return $name;
            }
        }
        return '';
    }

    private static function longestRun(string $text): int
    {
        if (!str_contains($text, '`')) {
            return 0;
        }
        $longest = 0;
        $n = strlen($text);
        for ($i = strpos($text, '`'); $i !== false && $i < $n;) {
            $run = strspn($text, '`', $i);
            if ($run > $longest) {
                $longest = $run;
            }
            $i = $i + $run < $n ? strpos($text, '`', $i + $run) : false;
        }
        return $longest;
    }

    // ----- breaks -----

    /** Asks for a break before the next content. Nothing is written until that content comes. */
    private function break(int $level): void
    {
        // Not between the cells of a table, and not before the first content of a list item: "- " and its text are one line.
        if ($this->gap || $this->markerPending > 0) {
            return;
        }

        if ($this->inHeading) {
            // a heading is one line
            if ($this->headingPending === 0) {
                $this->pendingSpace = true;
            }
            return;
        }

        // "**" and "[…](…)" do not reach over blocks: they end here and start again with the next text
        if ($level >= self::LINE && $this->wrapsOpened > 0) {
            $this->closeWrappers();
        }

        // <br><br> is a paragraph; where a block starts or ends anyway, a <br> adds nothing
        if ($level === self::HARD && $this->break !== self::NONE) {
            $level = $this->break === self::HARD ? self::BLANK : $this->break;
        }

        if ($level > $this->break) {
            $this->break = $level;
        }
        if ($this->prefixCount < $this->breakDepth) {
            $this->breakDepth = $this->prefixCount;
        }
        $this->pendingSpace = false;
    }

    /** Before any content that is not text; $next is its first char. */
    private function beginContent(string $next): void
    {
        if (($this->break | $this->markerPending | $this->headingPending | $this->wrapsToOpen | $this->closeRisk) !== 0
            || $this->pendingSpace) {
            $this->beginContentSlow($next);
        }
    }

    /**
     * Writes what was put off until some content comes: the break, the prefixes, a space, the inline pairs.
     * $next is the first char of that content.
     */
    private function beginContentSlow(string $next): void
    {
        if (($this->break | $this->markerPending | $this->headingPending) !== 0) {
            $this->flushBlockStart();
        } elseif ($this->pendingSpace) {
            if (!$this->lineEmpty) {
                $this->buf .= ' ';
            }
            $this->pendingSpace = false;
        }

        if ($this->closeRisk !== 0) {
            // "**" after a punctuation char ends the emphasis only before whitespace or punctuation ("right-flanking"):
            // in "**Note:**text" it would stay two asterisks. An empty comment after it is such punctuation.
            if ($this->closePosition === $this->len() && !self::isSpace($next) && !self::isPunctuation($next)) {
                $this->buf .= self::EMPTY_COMMENT;
            }
            $this->closeRisk = 0;
        }

        if ($this->wrapsToOpen !== 0) {
            $this->openWrappers($next);
        }
    }

    /** The same for what is not inline: a rule, a code block, a table row. */
    private function startLine(): void
    {
        if (($this->break | $this->markerPending | $this->headingPending) !== 0) {
            $this->flushBlockStart();
        }
        $this->pendingSpace = false;
    }

    private function flushBlockStart(): void
    {
        $level = $this->break;
        $this->break = self::NONE;
        $this->pendingSpace = false;

        if ($this->cellDepth > 0) {
            // A table cell is one line: a break in it is <br>, and of a list only the markers are left.
            if ($level !== self::NONE && !$this->lineEmpty) {
                $this->buf .= '<br>';
            }
            $this->writeMarkers($this->cellPrefixBase);
            $this->lineEmpty = true;
            $this->breakDepth = PHP_INT_MAX;
            return;
        }

        $empty = $this->len() === 0;
        if (!$empty) {
            switch ($level) {
                case self::HARD:
                    $this->buf .= "  \n";
                    break;
                case self::LINE:
                    $this->buf .= "\n";
                    break;
                case self::BLANK:
                    $this->buf .= "\n" . $this->blankLine() . "\n";
                    break;
            }
        }

        if ($empty || $level !== self::NONE) {
            $this->buf .= $this->prefix();
            $this->lineEmpty = true;
            $this->blockStart = true;
        } else {
            $this->writeMarkers(0); // no new line (a list in a heading)
        }

        if ($this->headingPending !== 0) {
            $this->buf .= str_repeat('#', $this->headingPending) . ' ';
            $this->headingPending = 0;
            $this->headingStart = $this->len();
            $this->blockStart = false;
        }

        $this->breakDepth = PHP_INT_MAX;
    }

    /** A line break inside a block that is written as a whole (a code block, a table). */
    private function newLine(bool $blank): void
    {
        $prefix = $this->prefix();
        $this->buf .= "\n" . ($blank ? rtrim($prefix, ' ') : $prefix);
    }

    /** "## C #" would lose its "#": a run of '#' at the end, after a space, closes the heading. */
    private function escapeHeadingEnd(): void
    {
        $last = $this->len() - 1;
        if ($last < $this->headingStart || $this->byteAt($last) !== '#') {
            return;
        }

        $run = $last;
        while ($run > $this->headingStart && $this->byteAt($run - 1) === '#') {
            $run--;
        }
        if ($run > $this->headingStart && $this->byteAt($run - 1) !== ' ') {
            return;
        }

        // a backslash before the run: everything from there on is '#'
        $this->setByteAt($run, '\\');
        $this->buf .= '#';
    }

    // ----- prefixes: what every line of a list item or of a quote starts with -----

    /** Whether one more prefix of that width (2 for a quote) may be put before the lines. */
    private function canIndent(int $width): bool
    {
        return $this->prefixCount < self::MAX_PREFIX_DEPTH && $this->prefixWidth + $width <= self::MAX_PREFIX_WIDTH;
    }

    private function pushPrefix(int $width, int $marker, bool $other): void
    {
        $p = $this->prefixCount++;
        $this->pWidth[$p] = $width;
        $this->pMarker[$p] = $marker;
        $this->pOther[$p] = $other;
        $this->prefixWidth += $width === 0 ? 2 : $width;
        if ($marker !== 0) {
            $this->markerPending++;
        }
    }

    /** Returns false when the marker was never written: the item had no content. */
    private function popPrefix(): bool
    {
        $p = --$this->prefixCount;
        $this->prefixWidth -= $this->pWidth[$p] === 0 ? 2 : $this->pWidth[$p];
        if ($this->pMarker[$p] === 0) {
            return true;
        }
        $this->markerPending--;
        return false;
    }

    /** What every line starts with; the markers not written yet take the place of their indent. */
    private function prefix(): string
    {
        $s = '';
        for ($p = 0; $p < $this->prefixCount; $p++) {
            if ($this->pMarker[$p] !== 0) {
                $s .= $this->marker($p);
            } elseif ($this->pWidth[$p] === 0) {
                $s .= '> ';
            } else {
                $s .= str_repeat(' ', $this->pWidth[$p]);
            }
        }
        return $s;
    }

    private function writeMarkers(int $from): void
    {
        for ($p = $from; $p < $this->prefixCount; $p++) {
            if ($this->pMarker[$p] !== 0) {
                $this->buf .= $this->marker($p);
            }
        }
    }

    private function marker(int $p): string
    {
        $marker = $this->pMarker[$p];
        if ($marker === self::MARKER_BULLET) {
            $s = $this->pOther[$p] ? '* ' : '- ';
        } elseif ($marker === self::MARKER_DEFINITION) {
            $s = ': ';
        } else {
            $s = ($marker - self::MARKER_NUMBER) . ($this->pOther[$p] ? ') ' : '. ');
        }
        $this->pMarker[$p] = 0;
        $this->markerPending--;
        return $s;
    }

    /** The blank line between two blocks: a quote goes on over it (">"), an indent is not needed. */
    private function blankLine(): string
    {
        $depth = min($this->breakDepth, $this->prefixCount);
        $s = '';
        for ($p = 0; $p < $depth; $p++) {
            $s .= $this->pWidth[$p] === 0 ? '> ' : str_repeat(' ', $this->pWidth[$p]);
        }
        return rtrim($s, ' ');
    }

    // ----- inline pairs: ** * ~~ <sub> <sup> " and links -----

    private function activate(int $kind): bool
    {
        $bit = 1 << ($kind - self::STRONG);
        if (($this->active & $bit) !== 0) {
            return false;
        }
        $this->active |= $bit;
        $w = $this->wrapCount++;
        $this->wKind[$w] = $kind;
        $this->wOpened[$w] = false;
        $this->wrapsToOpen++;
        return true;
    }

    private function deactivate(int $kind): void
    {
        $opened = $this->wOpened[--$this->wrapCount];
        $this->active &= ~(1 << ($kind - self::STRONG));

        if ($opened) {
            $this->wrapsOpened--;
            $this->writeClose($kind); // right after the last text: a space seen since then goes after it
        } else {
            $this->wrapsToOpen--;
        }
    }

    /** Starts the pairs that are not written yet; $next is the first char of the content after them. */
    private function openWrappers(string $next): void
    {
        $inRun = false; // the last thing written is "*" or "**" of this call: the next one goes on the same run

        for ($w = 0; $w < $this->wrapCount; $w++) {
            if ($this->wOpened[$w]) {
                continue;
            }
            $this->wOpened[$w] = true;
            $this->wrapsOpened++;

            $kind = $this->wKind[$w];
            if ($kind !== self::STRONG && $kind !== self::EM && $kind !== self::DEL) {
                $this->writeOpen($kind);
                $inRun = false;
                continue;
            }

            $marker = $kind === self::STRONG ? '**' : ($kind === self::EM ? '*' : '~~');
            $star = $kind !== self::DEL;
            if ($star && $inRun) {
                $this->buf .= $marker;
                continue;
            }

            // the char after the run of markers that starts here: "**" and "*" in a row are one run
            $after = $w + 1;
            if ($star) {
                while ($after < $this->wrapCount && ($this->wKind[$after] === self::STRONG || $this->wKind[$after] === self::EM)) {
                    $after++;
                }
            }

            $inRun = $this->openPair($kind, $marker, $after < $this->wrapCount ? self::firstChar($this->wKind[$after]) : $next) && $star;
        }

        $this->wrapsToOpen = 0;
    }

    /** The first char of what starts a pair. */
    private static function firstChar(int $kind): string
    {
        return match ($kind) {
            self::STRONG, self::EM => '*',
            self::DEL => '~',
            self::QUOTE => '"',
            self::LINK => '[',
            default => '<',
        };
    }

    private function closeWrappers(): void
    {
        for ($w = $this->wrapCount - 1; $w >= 0; $w--) {
            if (!$this->wOpened[$w]) {
                continue;
            }
            $this->wOpened[$w] = false;
            $this->wrapsToOpen++;
            $this->writeClose($this->wKind[$w]);
        }
        $this->wrapsOpened = 0;
    }

    private function writeOpen(int $kind): void
    {
        switch ($kind) {
            case self::SUB:
                $this->buf .= '<sub>';
                break;
            case self::SUP:
                $this->buf .= '<sup>';
                break;
            case self::QUOTE:
                $this->buf .= '"';
                break;
            default: // a link
                // "Look!" right before a link would make an image of it
                if ($this->lastByte() === '!') {
                    $this->setByteAt($this->len() - 1, '\\');
                    $this->buf .= '!';
                }
                $this->buf .= '[';
                $this->linkDepth++;
                break;
        }
    }

    private function writeClose(int $kind): void
    {
        switch ($kind) {
            case self::STRONG:
                $this->closePair($kind, '**');
                break;
            case self::EM:
                $this->closePair($kind, '*');
                break;
            case self::DEL:
                $this->closePair($kind, '~~');
                break;
            case self::SUB:
                $this->buf .= '</sub>';
                break;
            case self::SUP:
                $this->buf .= '</sup>';
                break;
            case self::QUOTE:
                $this->buf .= '"';
                break;
            default: // a link
                $this->linkDepth--;
                $this->buf .= '](';
                $this->writeUrl($this->linkPrefix, $this->linkUrl);
                if ($this->titleLength > 0) {
                    $this->writeTitle(substr($this->src, $this->titleStart, $this->titleLength));
                }
                $this->buf .= ')';
                break;
        }
    }

    /**
     * Starts "**", "*" or "~~"; $after is the char that follows the run of markers it starts. Returns false when nothing
     * is written: the pair goes on from the same one that has just ended.
     */
    private function openPair(int $kind, string $marker, string $after): bool
    {
        $len = $this->len();

        // <b>a</b><b>b</b>: "**a****b**" is not read as two bold words; the two are written as one, "**ab**"
        if ($this->lastClose === $kind && $this->lastClosePosition === $len - strlen($marker)) {
            $this->truncate(strlen($marker));
            $this->lastClose = self::INLINE;
            return false;
        }

        // "**" before a punctuation char starts emphasis only after whitespace or punctuation ("left-flanking"):
        // in "text**(x)**" it would stay two asterisks. An empty comment before it is such punctuation.
        if (!$this->lineEmpty && $len > 0 && self::isPunctuation($after)
            && (self::cls($this->lastChar()) & (self::C_SPACE | self::C_PUNCT)) === 0) {
            $this->buf .= self::EMPTY_COMMENT;
        }

        $this->buf .= $marker;
        return true;
    }

    private function closePair(int $kind, string $marker): void
    {
        // What decides whether the run of markers this one is part of ends the emphasis is the char before the run.
        $len = $this->len();
        $sameRun = $this->closePosition === $len && $this->closeMarker === $marker[0];
        $risk = $sameRun ? $this->closeRisk !== 0 : $len > 0 && self::isPunctuation($this->lastChar());

        $this->lastClose = $kind;
        $this->lastClosePosition = $len;
        $this->buf .= $marker;

        $this->closePosition = $len + strlen($marker);
        $this->closeMarker = $marker[0];
        $this->closeRisk = $risk ? 1 : 0;
    }

    /** The address of a link, $prefix and $url in a row: without spaces, and with parentheses only when they pair up. */
    private function writeUrl(?string $prefix, string $url): void
    {
        // the parentheses of the whole address
        $open = 0;
        if ($prefix !== null && strpbrk($prefix, '()') !== false) {
            $open = self::countParentheses($prefix, $open);
        }
        if ($open >= 0) {
            $open = self::countParentheses($url, $open);
        }
        $paired = $open === 0;

        if ($prefix !== null) {
            $this->buf .= self::urlPart($prefix, $paired);
        }
        $this->buf .= self::urlPart($url, $paired);
    }

    /** How many "(" are open after $url; -1 when a ")" has none. */
    private static function countParentheses(string $url, int $open): int
    {
        $n = strlen($url);
        for ($i = strcspn($url, '()'); $i < $n; $i += 1 + strcspn($url, '()', $i + 1)) {
            if ($url[$i] === '(') {
                $open++;
            } elseif (--$open < 0) {
                return -1;
            }
        }
        return $open;
    }

    /** @var array<string, string>|null */
    private static ?array $urlChars = null;

    private static function urlPart(string $url, bool $paired): string
    {
        if (strcspn($url, " <>\\()\x00\x01\x02\x03\x04\x05\x06\x07\x08\t\n\x0b\x0c\r\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f") === strlen($url)) {
            return $url;
        }
        if (self::$urlChars === null) {
            $map = [' ' => '%20', '<' => '%3C', '>' => '%3E', '\\' => '%5C'];
            for ($o = 0; $o < 0x20; $o++) {
                $map[chr($o)] = ''; // tabs and line breaks are not part of an address
            }
            self::$urlChars = $map;
        }
        $map = self::$urlChars;
        if (!$paired) {
            $map['('] = '%28';
            $map[')'] = '%29';
        }
        return strtr($url, $map);
    }

    /** The title of a link or of an image: ' "title"' after its address. */
    private function writeTitle(string $raw): void
    {
        $title = self::trim(self::decoded($raw));
        if ($title === '') {
            return;
        }
        $title = addcslashes($title, '"\\');
        if (strcspn($title, "\x00\x01\x02\x03\x04\x05\x06\x07\x08\t\n\x0b\x0c\r\x0e\x0f\x10\x11\x12\x13\x14\x15\x16\x17\x18\x19\x1a\x1b\x1c\x1d\x1e\x1f") !== strlen($title)) {
            $title = preg_replace('/[\x00-\x1f]/', ' ', $title); // one line
        }
        $this->buf .= ' "' . $title . '"';
    }

    // ----- text -----

    /**
     * Writes text (no markup, references decoded): whitespace collapsed to single spaces, and a backslash before every
     * char that Markdown would read as its own where it stands. Chars that are safe there are left alone:
     * "snake_case", "a * b", "2 < 3", "AT&T", "[1]".
     */
    private function writeText(string $text): void
    {
        $n = strlen($text);
        for ($i = 0; $i < $n; $i++) {
            $c = $text[$i];
            $o = ord($c);
            $ch = $c;

            if ($o >= 0x80) {
                $ch = substr($text, $i, self::charLength($o));
                if (($o === 0xC2 || $o === 0xE1 || $o === 0xE2 || $o === 0xE3) && (self::cls($ch) & self::C_WHITE) !== 0) {
                    $o = 0; // whitespace
                    $i += strlen($ch) - 1;
                }
            }

            if ($o <= 0x20) {
                $this->pendingSpace = true;

                // the indent of the source (a line break and a run of spaces between two tags) is passed over at once
                if ($i + 1 < $n && ord($text[$i + 1]) <= 0x20) {
                    $run = strspn($text, " \n\t\r", $i + 1);
                    if ($i + 1 + $run >= $n) {
                        return;
                    }
                    $i += $run;
                }
                continue;
            }

            if (($this->break | $this->markerPending | $this->headingPending | $this->wrapsToOpen | $this->closeRisk) !== 0) {
                $this->beginContentSlow($ch);
            } elseif ($this->pendingSpace) {
                if (!$this->lineEmpty) {
                    $this->buf .= ' ';
                }
                $this->pendingSpace = false;
            }

            if ($o < 0x80) {
                if ($this->blockStart) {
                    $last = $this->blockStartEscape($text, $i);
                    if ($last >= 0) {
                        $i = $last;
                        $this->lineEmpty = false;
                        $this->blockStart = false;
                        continue;
                    }
                }

                // "[text]" is plain text until "(", "[" or ":" comes right after it
                if (($c === '(' || $c === '[' || $c === ':') && $this->bracket === $this->len() - 1) {
                    $this->setByteAt($this->bracket, '\\');
                    $this->buf .= ']';
                }

                if (isset(self::SPECIAL[$c])) {
                    $this->escape($text, $i, $c);
                    $this->lineEmpty = false;
                    $this->blockStart = false;
                    continue;
                }
                $this->buf .= $c;
            } else {
                $this->buf .= $ch;
                $i += strlen($ch) - 1;
            }
            $this->lineEmpty = false;
            $this->blockStart = false;

            // what follows up to the next space or special char is written as it is
            if (($this->break | $this->markerPending | $this->headingPending | $this->wrapsToOpen | $this->closeRisk) === 0) {
                $run = strcspn($text, self::$plainStop, $i + 1);
                if ($run > 0) {
                    $this->buf .= substr($text, $i + 1, $run);
                    $i += $run;
                }
            }
        }
    }

    /** Writes one of the SPECIAL chars, with a backslash where it would not be plain text. */
    private function escape(string $text, int $i, string $c): void
    {
        $next = self::charAt($text, $i + 1); // "\0": not known, the text goes on in another tag
        $len = $this->len();

        switch ($c) {
            case '\\':
                // a backslash is plain text unless it stands before something it could escape
                $escape = $next === "\0" || (strlen($next) === 1 && (self::cls($next) & self::C_PUNCT) !== 0);
                break;

            case '*':
                // emphasis needs a "*" that touches a word: "2 * 3" is plain text
                $escape = $this->lineEmpty || ($len > 0 ? $this->lastByte() : "\n") !== ' ' || $next === "\0" || !self::isSpace($next);
                break;

            case '_':
                // inside a word "_" is plain text: snake_case
                $previous = $len > 0 ? $this->lastChar() : "\n";
                $escape = (self::cls($previous) & self::C_WORD) === 0 || (self::cls($next) & self::C_WORD) === 0;
                break;

            case '[':
                // in a list item "[ ]" and "[x]" would be read as the checkbox of a task
                $escape = $this->linkDepth > 0 || ($this->prefixCount > 0 && self::isTaskBox($text, $i));
                break;

            case ']':
                $escape = $this->linkDepth > 0;
                if (!$escape) {
                    $this->bracket = $len;
                }
                break;

            case '<':
                // a tag or an autolink: "2 < 3" is plain text
                $escape = $next === "\0" || $next === '/' || $next === '!' || $next === '?'
                    || (strlen($next) === 1 && (ord($next) | 0x20) >= 0x61 && (ord($next) | 0x20) <= 0x7a);
                break;

            case '&':
                $escape = self::isReference($text, $i);
                break;

            case '|':
                $escape = $this->cellDepth > 0;
                break;

            case '~':
                // strikethrough is "~~": "~5 minutes" is plain text
                $escape = $next === '~' || ($len > 0 && $this->lastByte() === '~');
                break;

            default: // '`'
                $escape = true;
                break;
        }

        $this->buf .= $escape ? '\\' . $c : $c;
    }

    /**
     * The first char of a block: what would start a heading, a list, a quote, a rule or a table there gets a backslash.
     * Returns the index of the last char written when more than the backslash was written, otherwise -1.
     */
    private function blockStartEscape(string $text, int $i): int
    {
        $c = $text[$i];
        $n = strlen($text);

        switch ($c) {
            case '#':
                // "# heading": up to six '#' and a space
                $end = $i + 1 + strspn($text, '#', $i + 1);
                if ($end - $i <= 6 && ($end === $n || self::isSpace(self::charAt($text, $end)))) {
                    $this->buf .= '\\';
                }
                break;

            case '>':
                $this->buf .= '\\';
                break;

            case '+':
                $next = self::charAt($text, $i + 1);
                if ($next === "\0" || self::isSpace($next)) {
                    $this->buf .= '\\';
                }
                break;

            case '-':
                $next = self::charAt($text, $i + 1);
                if ($next === "\0" || self::isSpace($next) || self::isRuleLine($text, $i)) {
                    $this->buf .= '\\';
                }
                break;

            case '=':
            case '|':
            case ':':
                if (self::isRuleLine($text, $i)) {
                    $this->buf .= '\\';
                }
                break;

            case '0': case '1': case '2': case '3': case '4':
            case '5': case '6': case '7': case '8': case '9':
                // "1. item", "1) item": up to nine digits
                $end = $i + 1 + ($i + 1 < $n ? strspn($text, '0123456789', $i + 1, 8) : 0);
                if ($end < $n && ($text[$end] === '.' || $text[$end] === ')')
                    && ($end + 1 === $n || self::isSpace(self::charAt($text, $end + 1)))) {
                    $this->buf .= substr($text, $i, $end - $i) . '\\' . $text[$end];
                    return $end;
                }
                break;
        }

        return -1;
    }

    /**
     * Whether the text from $i on has only what a rule ("---"), a heading underline ("===") or the second line of a
     * table ("--- | ---") is made of.
     */
    private static function isRuleLine(string $text, int $i): bool
    {
        return strspn($text, "-=_*|: \t", $i) === strlen($text) - $i;
    }

    /** Whether the '[' at $i starts "[ ]" or "[x]". */
    private static function isTaskBox(string $text, int $i): bool
    {
        $n = strlen($text);
        $end = $i + 1;
        if ($end < $n && ($text[$end] === 'x' || $text[$end] === 'X')) {
            $end++;
        } else {
            while ($end < $n) {
                $ch = self::charAt($text, $end);
                if (!self::isSpace($ch)) {
                    break;
                }
                $end += strlen($ch); // written as one space
            }
            if ($end === $i + 1) {
                return false;
            }
        }
        return $end < $n && $text[$end] === ']';
    }

    /** Whether the '&' at $i starts what looks like a character reference: "&copy;", "&#169;". */
    private static function isReference(string $text, int $i): bool
    {
        $n = strlen($text);
        $start = $i + 1;
        if ($start < $n && $text[$start] === '#') {
            $start++;
        }
        $end = $start + ($start < $n ? strspn($text, self::ALNUM, $start, 32) : 0);
        return $end > $start && $end < $n && $text[$end] === ';';
    }

    // ----- tables: a table of data is written as a GitHub table, any other one as the blocks in its cells -----

    private function openTable(int $i, bool $container): void
    {
        if ($this->inTable) {
            return;
        }

        $this->break(self::BLANK);
        if (!$container) {
            return;
        }

        if ($this->inHeading || $this->cellDepth > 0 || !$this->scanTable($i)) {
            $this->push($i, self::BLOCK);
            return;
        }

        $this->inTable = true;
        $this->gap = true;
        $this->push($i, self::TABLE);
    }

    private function closeTable(): void
    {
        if ($this->tRowOpen) {
            $this->endRow();
        }
        $this->inTable = false;
        $this->gap = false;
        $this->clearCovered();
        $this->break(self::BLANK);
    }

    private function openRow(int $i, bool $container): void
    {
        if (!$this->inTable) {
            $this->break(self::BLANK);
            if ($container) {
                $this->push($i, self::BLOCK);
            }
            return;
        }

        if ($this->cellDepth > 0) {
            return;
        }
        if ($this->tRowOpen) {
            $this->endRow();
        }
        $this->beginRow($container ? $this->ends[$i] : $this->tEnd);
    }

    private function openCell(int $i, bool $container): void
    {
        if (!$this->inTable) {
            $this->break(self::BLANK);
            if ($container) {
                $this->push($i, self::BLOCK);
            }
            return;
        }

        if ($this->cellDepth > 0) {
            $this->pendingSpace = true;
            return;
        }

        if (!$this->tRowOpen) {
            $this->beginRow($this->tEnd); // a cell outside any <tr>
        }

        $colspan = 1;
        $rowspan = 1;
        if ($this->tSpans) {
            [$colspan, $rowspan] = $this->readSpans($i);
        }

        // the columns a cell of a row above reaches down to
        $free = $this->firstFree($this->tColumn);
        if ($free > $this->tColumn) {
            $this->buf .= str_repeat('  |', $free - $this->tColumn);
            $this->tColumn = $free;
        }

        $this->buf .= ' ';
        $this->cellDepth = 1;
        $this->gap = false;
        $this->cellPrefixBase = $this->prefixCount;
        $this->lineEmpty = true;
        $this->blockStart = false;
        $this->pendingSpace = false;
        $this->break = self::NONE;

        if ($container) {
            $this->push($i, self::TABLE_CELL, $colspan, $rowspan);
        } else {
            $this->closeCell($colspan, $rowspan);
        }
    }

    private function closeCell(int $colspan, int $rowspan): void
    {
        if ($this->wrapsOpened > 0) {
            $this->closeWrappers();
        }
        $this->pendingSpace = false;
        $this->break = self::NONE;
        $this->breakDepth = PHP_INT_MAX;

        $this->buf .= ' |' . str_repeat('  |', $colspan - 1);

        if ($rowspan > 1) {
            $this->cover($this->tColumn, $colspan, $rowspan);
        }
        $this->tColumn += $colspan;

        $this->cellDepth = 0;
        $this->gap = true;
        $this->lineEmpty = false;
    }

    /** <caption>: a paragraph before the table. */
    private function openCaption(int $i, bool $container): bool
    {
        if (!$this->inTable) {
            $this->break(self::BLANK);
            if ($container) {
                $this->push($i, self::BLOCK);
            }
            return false;
        }

        if (!$container) {
            return false;
        }
        if ($this->cellDepth > 0 || $this->tRowOpen || $this->tRows > 0) {
            return true; // no place for it after the rows
        }

        $this->gap = false;
        $this->push($i, self::CAPTION);
        return false;
    }

    private function beginRow(int $rowEnd): void
    {
        if ($this->tRows === 0 && !$this->tHeaderRow) {
            // a Markdown table starts with a heading row: an empty one when the table has none
            $this->startLine();
            $this->buf .= '|' . str_repeat('  |', $this->tColumns);
            $this->newLine(false);
            $this->buf .= '|' . str_repeat(' --- |', $this->tColumns);
            $this->break = self::LINE;
        }

        $this->startLine();
        $this->buf .= '|';
        $this->tRowOpen = true;
        $this->tRowEnd = $rowEnd;
        $this->tColumn = 0;
        $this->lineEmpty = false;
        $this->blockStart = false;
    }

    private function endRow(): void
    {
        // every row has all the columns
        if ($this->tColumn < $this->tColumns) {
            $this->buf .= str_repeat('  |', $this->tColumns - $this->tColumn);
            $this->tColumn = $this->tColumns;
        }

        $this->tRowOpen = false;
        $this->uncoverRow(0);

        if ($this->tRows === 0 && $this->tHeaderRow) {
            $this->newLine(false);
            $this->buf .= '|' . str_repeat(' --- |', $this->tColumns);
        }

        $this->tRows++;
        $this->break = self::LINE;
    }

    // ----- rowspan -----

    /** The first column from $column on that no cell of a row above covers. */
    private function firstFree(int $column): int
    {
        while ($column < $this->coveredCount && $this->covered[$column] > 0) {
            $column++;
        }
        return $column;
    }

    /** A cell at $column also takes the place of cells in the rows below. */
    private function cover(int $column, int $colspan, int $rowspan): void
    {
        $end = $column + $colspan;
        for ($c = $this->coveredCount; $c < $end; $c++) {
            $this->covered[$c] = 0;
        }
        if ($end > $this->coveredCount) {
            $this->coveredCount = $end;
        }
        for ($c = $column; $c < $end; $c++) {
            $this->covered[$c] = $rowspan;
        }
    }

    /**
     * Ends a row for the cells that reach down from it and from the rows above. Returns the width of the row: $width,
     * or more if a cell from above covers a column further to the right.
     */
    private function uncoverRow(int $width): int
    {
        $covered = &$this->covered;
        for ($c = 0, $n = $this->coveredCount; $c < $n; $c++) {
            if ($covered[$c] <= 0) {
                continue;
            }
            if ($c >= $width) {
                $width = $c + 1;
            }
            $covered[$c]--;
        }
        return $width;
    }

    private function clearCovered(): void
    {
        $this->covered = [];
        $this->coveredCount = 0;
    }

    /** @return array{int, int} colspan and rowspan */
    private function readSpans(int $i): array
    {
        $colspan = 1;
        $rowspan = 1;
        $s = $this->scanner($i);
        while ($s->next()) {
            if ($s->nameLength !== 7 || $s->valueStart < 0) {
                continue;
            }
            $name = strtolower(substr($this->src, $s->nameStart, 7));
            // the limits of the HTML standard
            if ($name === 'colspan') {
                $colspan = self::parseSpan(substr($this->src, $s->valueStart, $s->valueLength), 1000);
            } elseif ($name === 'rowspan') {
                $rowspan = self::parseSpan(substr($this->src, $s->valueStart, $s->valueLength), 65534);
            }
        }
        return [$colspan, $rowspan];
    }

    private static function parseSpan(string $value, int $max): int
    {
        $start = self::leadingSpace($value);
        $digits = strspn($value, '0123456789', $start);
        $span = 0;
        for ($i = $start, $end = $start + $digits; $i < $end; $i++) {
            $span = $span * 10 + (ord($value[$i]) - 0x30);
            if ($span > $max) {
                return $max;
            }
        }
        return $span === 0 ? 1 : $span;
    }

    // ----- what kind of table -----

    /**
     * Reads the table once before it is written: how many columns it has, whether its first row is a heading row, and
     * whether it is a table of data at all. Returns false for a table that is written as plain blocks: one with a table
     * inside or with a single column (a page layout), one row of blocks, role="presentation". The rows and cells are
     * counted exactly as they are written afterwards.
     */
    private function scanTable(int $index): bool
    {
        $starts = $this->starts;
        $ends = $this->ends;
        $keys = $this->keys;
        $kinds = self::$kinds;
        $count = $this->count;
        $end = $ends[$index];
        $cellEnd = -1;
        $scan = ['rows' => 0, 'columns' => 0, 'cells' => 0, 'column' => 0, 'rowEnd' => 0, 'rowCells' => 0,
            'rowOpen' => false, 'rowInHead' => false, 'rowAllHeadings' => false, 'headerRow' => false];
        $blocks = false;
        $spans = false;

        for ($j = $index + 1; $j < $count; $j++) {
            $start = $starts[$j];
            if ($start > $end) {
                break;
            }
            $key = $keys[$j];
            if ($key < 0) {
                continue;
            }
            $kind = $kinds[$key];
            if ($kind === self::INLINE) {
                continue;
            }

            if ($scan['rowOpen'] && $start > $scan['rowEnd'] && $start > $cellEnd && !$this->endScanRow($scan)) {
                $this->clearCovered();
                return false;
            }

            switch ($kind) {
                case self::TABLE:
                    $this->clearCovered();
                    return false;

                case self::SKIP:
                    $nodeEnd = $ends[$j];
                    while ($j + 1 < $count && $starts[$j + 1] <= $nodeEnd) {
                        $j++;
                    }
                    break;

                case self::TABLE_ROW:
                    if ($start < $cellEnd) {
                        break;
                    }
                    if ($scan['rowOpen'] && !$this->endScanRow($scan)) {
                        $this->clearCovered();
                        return false;
                    }
                    self::beginScanRow($scan, $this->innerStarts[$j] > 0 && $this->innerEnds[$j] > 0 ? $ends[$j] : $end);
                    $parent = $this->parents[$j];
                    $scan['rowInHead'] = $parent >= 0 && $keys[$parent] === self::KEY_THEAD;
                    break;

                case self::TABLE_CELL:
                    if ($start < $cellEnd) {
                        break;
                    }
                    if (!$scan['rowOpen']) {
                        self::beginScanRow($scan, $end);
                    }

                    $colspan = 1;
                    $rowspan = 1;
                    if (stripos(substr($this->src, $start, $this->openTagEnd($j) - $start), 'span') !== false) {
                        [$colspan, $rowspan] = $this->readSpans($j);
                        if ($colspan > 1 || $rowspan > 1) {
                            $spans = true;
                        }
                    }

                    $scan['column'] = $this->firstFree($scan['column']);
                    if ($rowspan > 1) {
                        $this->cover($scan['column'], $colspan, $rowspan);
                    }
                    $scan['column'] += $colspan;

                    $scan['cells']++;
                    $scan['rowCells']++;
                    if ($key !== self::KEY_TH) {
                        $scan['rowAllHeadings'] = false;
                    }
                    $cellEnd = $ends[$j];
                    break;

                case self::BLOCK:
                case self::HEADING:
                case self::PRE:
                case self::HR:
                case self::LIST:
                case self::ORDERED_LIST:
                case self::LIST_ITEM:
                case self::BLOCKQUOTE:
                case self::TERM:
                case self::DEFINITION:
                    if ($start < $cellEnd) {
                        $blocks = true;
                    }
                    break;
            }
        }

        $fits = !$scan['rowOpen'] || $this->endScanRow($scan);
        $this->clearCovered();

        if (!$fits || $scan['columns'] < 2 || ($scan['rows'] === 1 && !$scan['headerRow'] && $blocks)) {
            return false;
        }

        $role = strtolower(self::trim($this->attribute($index, 'role')));
        if ($role === 'presentation' || $role === 'none') {
            return false;
        }

        $this->padBudget -= self::paddingCost($scan);

        $this->tEnd = $end;
        $this->tColumns = $scan['columns'];
        $this->tRows = 0;
        $this->tColumn = 0;
        $this->tRowEnd = 0;
        $this->tRowOpen = false;
        $this->tHeaderRow = $scan['headerRow'];
        $this->tSpans = $spans;
        return true;
    }

    /** @param array<string, int|bool> $scan */
    private static function beginScanRow(array &$scan, int $rowEnd): void
    {
        $scan['rowOpen'] = true;
        $scan['rowEnd'] = $rowEnd;
        $scan['column'] = 0;
        $scan['rowCells'] = 0;
        $scan['rowInHead'] = false;
        $scan['rowAllHeadings'] = true;
    }

    /**
     * Ends a row of the scan. False when the table already needs more padding than the page may get: the empty cells
     * only grow from row to row, so it is written as blocks, and the scan stops here. Ending a row costs as many steps
     * as the row is wide, which is never more than its cells and empty cells: stopping at the budget keeps the scan
     * linear.
     *
     * @param array<string, int|bool> $scan
     */
    private function endScanRow(array &$scan): bool
    {
        $width = $this->uncoverRow($scan['column']);
        if ($width > $scan['columns']) {
            $scan['columns'] = $width;
        }

        // the heading row: the row of a <thead>, or a first row of <th> only
        if ($scan['rows'] === 0) {
            $scan['headerRow'] = $scan['rowInHead'] || ($scan['rowCells'] > 0 && $scan['rowAllHeadings']);
        }

        $scan['rows']++;
        $scan['rowOpen'] = false;
        return self::paddingCost($scan) <= $this->padBudget;
    }

    /**
     * The chars the empty cells of the table and its delimiter row add to the Markdown.
     *
     * @param array<string, int|bool> $scan
     */
    private static function paddingCost(array $scan): int
    {
        $empty = $scan['rows'] * $scan['columns'] - $scan['cells'];
        return $empty * 3 + $scan['columns'] * 12;
    }
}
