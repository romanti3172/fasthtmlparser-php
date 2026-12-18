<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * @internal Writes the allowed part of a document anew, in one pass over the tag list (port of SanitizerWriter.cs and
 * SanitizerPolicy.cs from z3l.FastHtmlParser; positions are byte offsets into the UTF-8 source).
 *
 * Nothing of the input is copied as it is: a kept tag is written by its lower-case name with its kept attributes in
 * double quotes (their values decoded, checked and escaped), every text is decoded and escaped, comments and what is
 * left of markup in the text (end tags, a tag cut off) are dropped, and every element that is opened is closed where
 * the parser ended it. A browser therefore reads the result as it was written, whatever the parser made of the input:
 * the result has only allowed tags, and no text in it can start markup.
 */
final class Sanitizer
{
    // Never written, whatever the options say: a browser does not read their content as HTML (raw text, foreign
    // content, a template), or they change how the rest of the page is read (base, meta, link).
    private const FORBIDDEN = ['script', 'style', 'template', 'noscript', 'noembed', 'noframes', 'xmp', 'plaintext',
        'base', 'meta', 'link', 'frame', 'frameset', 'svg', 'math', '!--', '!doctype', '?xml', 'listing'];

    // How many open elements endImplied() looks through for the one to end. The parser nests at most 512 deep; the
    // bound keeps markup nested deeper than that, or open elements that are not nested (thousands of unclosed <font>),
    // from making the pass quadratic.
    private const MAX_IMPLIED_SCAN = 1024;

    // A browser keeps the first attribute of a name; the names written are remembered for the first 32 of a tag.
    private const MAX_SEEN = 32;

    private const TABLE = TagNames::KEYS['table'];
    private const A = TagNames::KEYS['a'];
    private const IMG = TagNames::KEYS['img'];
    private const COMMENT = TagNames::KEYS['!--'];
    private const DOCTYPE = TagNames::KEYS['!doctype'];
    private const XML_DECLARATION = TagNames::KEYS['?xml'];

    /** The parts of a table: outside a table a browser drops these tags (and keeps their text). */
    private const TABLE_PARTS = [
        TagNames::KEYS['tr'] => true, TagNames::KEYS['td'] => true, TagNames::KEYS['th'] => true,
        TagNames::KEYS['tbody'] => true, TagNames::KEYS['thead'] => true, TagNames::KEYS['tfoot'] => true,
        TagNames::KEYS['caption'] => true, TagNames::KEYS['col'] => true, TagNames::KEYS['colgroup'] => true,
    ];

    private const ESCAPES = ['&' => '&amp;', '<' => '&lt;', '>' => '&gt;', '"' => '&quot;', "\u{A0}" => '&nbsp;', "\0" => "\u{FFFD}"];
    private const ALNUM = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789';
    private const SCHEME_CHARS = self::ALNUM . '+-.';
    private const ATTRIBUTE_NAME_CHARS = self::ALNUM . '-_:.';
    private const CUSTOM_NAME_CHARS = self::ALNUM . '-';
    private const CSS_NAME_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ-';
    private const CSS_VALUE_CHARS = self::ALNUM . ' #%.,()-+!/_\'"';
    private const FORBIDDEN_CSS = ['url', 'image', 'expression', 'element(', 'paint(', 'binding', 'behavior', 'javascript', 'vbscript', 'src('];
    private const DATA_IMAGE_TYPES = ['image/png', 'image/gif', 'image/jpeg', 'image/jpg', 'image/webp', 'image/avif',
        'image/bmp', 'image/x-icon', 'image/vnd.microsoft.icon'];
    private const LAZY_ATTRIBUTES = ['data-src', 'data-original', 'data-lazy-src', 'data-lazy', 'data-url', 'data-hi-res-src'];
    private const PLACEHOLDERS = ['blank', 'placeholder', 'loading', 'lazy', 'spacer', 'pixel'];

    // ----- the policy: the options read once per call -----

    /** @var array<int, bool> allowed, by tag key */
    private array $allowed = [];
    /** @var array<int, bool> removed with the content, by tag key */
    private array $removed = [];
    /** @var array<string, true> */
    private array $allowedTags;
    /** @var array<string, true> */
    private array $removedTags;
    /** @var array<string, true> */
    private array $attributes;
    /** @var array<string, true> */
    private array $urlAttributes;
    /** @var array<string, true> */
    private array $schemes;
    /** @var array<string, true> */
    private array $cssProperties;
    private bool $dataAttributes;
    private bool $dataImages;
    private bool $absoluteUrls;
    private ?string $linkRel;
    /** Used by the article extractor: lazy images get their real address, see lazySource(). */
    public bool $lazyImages = false;

    // ----- the document -----

    private string $src;
    private int $srcLength;
    /** @var list<int> */
    private array $keys;
    /** @var list<string> */
    private array $customs;
    /** @var list<int> */
    private array $starts;
    /** @var list<int> */
    private array $ends;
    /** @var list<int> */
    private array $innerStarts;
    /** @var list<int> */
    private array $innerEnds;
    private int $count;

    // ----- the result and the open elements -----

    private string $out = '';
    private int $frameCount = 0;
    /** @var array<int, int> */
    private array $fEnd = [];
    /** @var array<int, int> */
    private array $fInnerEnd = [];
    /** @var array<int, int> */
    private array $fKey = [];
    /** @var array<int, string> */
    private array $fName = [];
    /** @var array<int, bool> its end tag is already written: a tag the browser ends there was written inside it */
    private array $fClosed = [];
    /** written <table> elements that are open: the parts of a table are kept only in one */
    private int $openTables = 0;
    /** @var array<int, int> per tag key, the written elements that are open and not ended early */
    private array $openByKey = [];

    /** @var array<string, mixed>|null the policy of the default options, made once */
    private static ?array $defaultPolicy = null;
    /** @var list<bool> per tag key: void */
    private static array $void = [];
    /** @var array<int, array{?array{t: array<int, true>, s: array<int, true>, k: list<int>}, ?array{t: array<int, true>, s: array<int, true>, k: list<int>}}> */
    private static array $implied = [];
    /** @var list<int> per tag key: 0 */
    private static array $zeros = [];

    public function __construct(private readonly HtmlDocument $doc, ?SanitizeOptions $options)
    {
        if (self::$zeros === []) {
            self::init();
        }
        $p = $options === null ? (self::$defaultPolicy ??= self::policy(new SanitizeOptions())) : self::policy($options);
        $this->allowed = $p['allowed'];
        $this->removed = $p['removed'];
        $this->allowedTags = $p['allowedTags'];
        $this->removedTags = $p['removedTags'];
        $this->attributes = $p['attributes'];
        $this->urlAttributes = $p['urlAttributes'];
        $this->schemes = $p['schemes'];
        $this->cssProperties = $p['cssProperties'];
        $this->dataAttributes = $p['dataAttributes'];
        $this->dataImages = $p['dataImages'];
        $this->absoluteUrls = $p['absoluteUrls'];
        $this->linkRel = $p['linkRel'];
        $this->openByKey = self::$zeros;

        $this->src = $doc->source;
        $this->srcLength = strlen($doc->source);
        $this->keys = $doc->keys;
        $this->customs = $doc->customs;
        $this->starts = $doc->starts;
        $this->ends = $doc->ends;
        $this->innerStarts = $doc->innerStarts;
        $this->innerEnds = $doc->innerEnds;
        $this->count = $doc->size;
    }

    private static function init(): void
    {
        $n = count(TagNames::NAMES);
        for ($key = 0; $key < $n; $key++) {
            self::$void[$key] = Parser::isVoid($key);
            [$pRule, $rule] = Parser::impliedEnds($key);
            if ($pRule !== null || $rule !== null) {
                self::$implied[$key] = [$pRule, $rule];
            }
        }
        self::$zeros = array_fill(0, $n, 0);
    }

    /**
     * The options read once per call (the sets ignore case), so a change of the options is seen by the next call.
     *
     * @return array<string, mixed>
     */
    private static function policy(SanitizeOptions $options): array
    {
        $allowedTags = array_change_key_case($options->allowedTags, CASE_LOWER);
        $removedTags = array_change_key_case($options->removedWithContent, CASE_LOWER);
        $none = array_fill(0, count(TagNames::NAMES), false);
        $allowed = $none;
        foreach (array_intersect_key(TagNames::KEYS, $allowedTags) as $key) {
            $allowed[$key] = true;
        }
        foreach (self::FORBIDDEN as $name) {
            $allowed[TagNames::KEYS[$name]] = false;
        }
        $removed = $none;
        foreach (array_intersect_key(TagNames::KEYS, $removedTags) as $key) {
            $removed[$key] = true;
        }
        $rel = $options->linkRel === null ? '' : Chars::trimUnicode($options->linkRel);
        return [
            'allowed' => $allowed,
            'removed' => $removed,
            'allowedTags' => $allowedTags,
            'removedTags' => $removedTags,
            'attributes' => array_change_key_case($options->allowedAttributes, CASE_LOWER),
            'urlAttributes' => array_change_key_case($options->urlAttributes, CASE_LOWER),
            'schemes' => array_change_key_case($options->allowedSchemes, CASE_LOWER),
            'cssProperties' => array_change_key_case($options->allowedCssProperties, CASE_LOWER),
            'dataAttributes' => $options->allowDataAttributes,
            'dataImages' => $options->allowDataImages,
            'absoluteUrls' => $options->absoluteUrls,
            'linkRel' => $rel === '' ? null : $rel,
        ];
    }

    // ----- the entry points -----

    public static function document(HtmlDocument $doc, ?SanitizeOptions $options): string
    {
        // A page that starts with "<?xml" is parsed as XML, without the rules by which HTML closes tags (a <p> before
        // a <div>). A browser reads the result as HTML, and there "<?xml ...>" is a comment: so is "<!xml ...>",
        // which keeps the parser in HTML.
        $source = $doc->source;
        $start = 0;
        $n = strlen($source);
        while ($start < $n) {
            $w = Chars::spaceAt($source, $start, $n);
            if ($w === 0 && substr_compare($source, "\u{FEFF}", $start, 3) === 0) {
                $w = 3;
            }
            if ($w === 0) {
                break;
            }
            $start += $w;
        }
        if ($n - $start >= 5 && substr_compare($source, '<?xml', $start, 5, true) === 0) {
            $html = substr($source, 0, $start + 1) . '!' . substr($source, $start + 2);
            return self::document(HtmlDocument::parse($html, $doc->url), $options);
        }

        $writer = new self($doc, $options);
        $writer->write(0, 0, PHP_INT_MAX, null, null);
        return $writer->out;
    }

    public static function node(HtmlNode $n, ?SanitizeOptions $options): string
    {
        $doc = $n->document();
        $i = $n->index();
        $writer = new self($doc, $options);
        $writer->write($i, $doc->starts[$i], $doc->ends[$i], null, null);
        return $writer->out;
    }

    /** The result written so far. */
    public function result(): string
    {
        return $this->out;
    }

    /** Writes raw markup the caller made (used by the article extractor for its wrapper). */
    public function appendRaw(string $markup): void
    {
        $this->out .= $markup;
    }

    // ----- the tags -----

    /**
     * Source[$start..$end]: $first is the first tag that starts in it. Tags marked in $excluded are left out with their
     * content; a kept tag with a name in $renames is written by that name (it must be an allowed one).
     *
     * @param array<int, bool>|null $excluded
     * @param array<int, string>|null $renames
     */
    public function write(int $first, int $start, int $end, ?array $excluded, ?array $renames): void
    {
        $count = $this->count;
        if ($end >= $this->srcLength) {
            $end = $this->srcLength - 1;
        }
        if ($start > $end) {
            return;
        }
        $keys = $this->keys;
        $starts = $this->starts;
        $ends = $this->ends;
        $innerStarts = $this->innerStarts;
        $innerEnds = $this->innerEnds;

        $baseFrames = $this->frameCount;
        $pos = $start;

        for ($i = $first; $i < $count; $i++) {
            $tagStart = $starts[$i];
            if ($tagStart > $end) {
                break;
            }

            while ($this->frameCount > $baseFrames && $this->fEnd[$this->frameCount - 1] < $tagStart) {
                $pos = $this->close($pos);
            }
            if ($tagStart > $pos) {
                $this->text($pos, $tagStart);
            }

            $container = $innerStarts[$i] > 0 && $innerEnds[$i] > 0;
            $pos = $container ? $innerStarts[$i] : $ends[$i] + 1;

            $key = $keys[$i];
            if (($excluded !== null && ($excluded[$i] ?? false)) || !$this->isElement($key, $i)) {
                $skip = true;
            } elseif (($key >= 0 ? $this->allowed[$key] : $this->allowsCustom($this->customs[$i]))
                && ($this->openTables > 0 || !isset(self::TABLE_PARTS[$key]))) {
                $renamed = $renames[$i] ?? null;
                $name = $renamed ?? ($key >= 0 ? TagNames::NAMES[$key] : $this->customs[$i]);
                $nameKey = $key;
                if ($key >= 0 && $renamed !== null) {
                    $k = Parser::lookupTag($renamed);
                    if ($k >= 0) {
                        $nameKey = $k;
                    }
                }
                $this->endImplied($nameKey, $baseFrames);
                $this->openTag($name, $key, $i, $container);

                if ($key >= 0 && self::$void[$key]) {
                    $skip = true; // nothing is written inside a void element
                } elseif ($container) {
                    $this->push($ends[$i], $innerEnds[$i], $name, $nameKey);
                    if ($nameKey === self::TABLE) {
                        $this->openTables++;
                    }
                    $skip = false;
                } else {
                    // not closed and with no content (<p> at the end of the page, <div/>): closed right away
                    $this->out .= '</' . $name . '>';
                    $skip = true;
                }
            } else {
                // left out; its content stays unless it is one of the tags removed with it
                $skip = $key >= 0 ? $this->removed[$key] : isset($this->removedTags[$this->customs[$i]]);
            }

            if ($skip) {
                $nodeEnd = $ends[$i];
                if ($pos < $nodeEnd + 1) {
                    $pos = $nodeEnd + 1;
                }
                while ($i + 1 < $count && $starts[$i + 1] <= $nodeEnd) {
                    $i++;
                }
            }
        }

        while ($this->frameCount > $baseFrames) {
            $pos = $this->close($pos);
        }
        $this->text($pos, $end + 1);
    }

    /** An element: not a comment, doctype, XML declaration or other "!..." / "?..." markup. */
    private function isElement(int $key, int $i): bool
    {
        if ($key >= 0) {
            return $key !== self::COMMENT && $key !== self::DOCTYPE && $key !== self::XML_DECLARATION;
        }
        $name = $this->customs[$i];
        return $name !== '' && $name[0] !== '!' && $name[0] !== '?';
    }

    /** Whether a custom tag (a name not in Tag) is kept: it is in the set and is a plain name. */
    private function allowsCustom(string $name): bool
    {
        return isset($this->allowedTags[$name]) && $name !== '' && ctype_alpha($name[0])
            && strspn($name, self::CUSTOM_NAME_CHARS) === strlen($name);
    }

    /**
     * Writes the end tags that a browser puts before a tag of $key: a block ends an open <p>, an <li> the open <li>,
     * with the elements inside them. The parser ended them already, unless a tag between them that stops the rule (a
     * <td> out of a table, a <button>) is left out of the result: then they are ended here, as a browser that reads
     * the result will end them.
     */
    private function endImplied(int $key, int $baseFrames): void
    {
        if ($key < 0) {
            return;
        }
        if (!isset(self::$implied[$key])) {
            return;
        }
        [$pRule, $rule] = self::$implied[$key];
        if ($pRule !== null && $this->anyOpen($pRule['k'])) {
            $this->endImpliedBy($pRule['t'], $pRule['s'], $baseFrames);
        }
        if ($rule !== null && $this->anyOpen($rule['k'])) {
            $this->endImpliedBy($rule['t'], $rule['s'], $baseFrames);
        }
    }

    /**
     * Whether an element of one of these tags is open: mostly none is, and the stack is not looked through.
     *
     * @param list<int> $keys
     */
    private function anyOpen(array $keys): bool
    {
        foreach ($keys as $k) {
            if ($this->openByKey[$k] > 0) {
                return true;
            }
        }
        return false;
    }

    /**
     * @param array<int, true> $targets
     * @param array<int, true> $stops
     */
    private function endImpliedBy(array $targets, array $stops, int $baseFrames): void
    {
        $last = max($baseFrames, $this->frameCount - self::MAX_IMPLIED_SCAN);
        for ($j = $this->frameCount - 1; $j >= $last; $j--) {
            $key = $this->fKey[$j];
            if ($this->fClosed[$j] || $key < 0) {
                continue;
            }
            if (isset($targets[$key])) {
                for ($k = $this->frameCount - 1; $k >= $j; $k--) {
                    if ($this->fClosed[$k]) {
                        continue;
                    }
                    $this->fClosed[$k] = true;
                    $innerKey = $this->fKey[$k];
                    if ($innerKey >= 0) {
                        $this->openByKey[$innerKey]--;
                    }
                    if ($innerKey === self::TABLE) {
                        $this->openTables--;
                    }
                    $this->out .= '</' . $this->fName[$k] . '>';
                }
                return;
            }
            if (isset($stops[$key])) {
                return;
            }
        }
    }

    private function push(int $end, int $innerEnd, string $name, int $key): void
    {
        $f = $this->frameCount++;
        $this->fEnd[$f] = $end;
        $this->fInnerEnd[$f] = $innerEnd;
        $this->fName[$f] = $name;
        $this->fKey[$f] = $key;
        $this->fClosed[$f] = false;
        if ($key >= 0) {
            $this->openByKey[$key]++;
        }
    }

    private function close(int $pos): int
    {
        $f = --$this->frameCount;
        $this->text($pos, $this->fInnerEnd[$f] + 1);
        if (!$this->fClosed[$f]) {
            $key = $this->fKey[$f];
            if ($key >= 0) {
                $this->openByKey[$key]--;
            }
            if ($key === self::TABLE) {
                $this->openTables--;
            }
            $this->out .= '</' . $this->fName[$f] . '>';
        }
        return max($pos, $this->fEnd[$f] + 1);
    }

    // ----- text -----

    /**
     * Source[$from, $to) as text: what is left of markup in it (end tags, a tag the parser did not record, a tag cut
     * off at the end) is dropped, character references are decoded, and '&', '<', '>' and U+00A0 are written as
     * references.
     */
    private function text(int $from, int $to): void
    {
        if ($to > $this->srcLength) {
            $to = $this->srcLength;
        }
        if ($to <= $from) {
            return;
        }

        $length = $to - $from;
        $run = strcspn($this->src, "<&>\r\xC2", $from, $length);
        if ($run === $length) {
            $this->out .= substr($this->src, $from, $length);
            return;
        }

        $text = substr($this->src, $from, $length);
        $out = substr($text, 0, $run);
        $i = $run;
        while ($i < $length) {
            $c = $text[$i];
            if ($c === '<') {
                $next = $text[$i + 1] ?? '';
                if ($next !== '' && (ctype_alpha($next) || $next === '/' || $next === '!' || $next === '?')) {
                    $close = strpos($text, '>', $i + 1);
                    if ($close === false) {
                        break; // an unfinished tag: the rest is markup
                    }
                    $i = $close + 1;
                } else {
                    $out .= '&lt;';
                    $i++;
                }
            } elseif ($c === '&') {
                $decoded = Decode::decodeReference($text, $i + 1, $consumed);
                if ($decoded !== null) {
                    $out .= self::escape($decoded);
                    $i += $consumed + 1;
                } else {
                    $out .= '&amp;';
                    $i++;
                }
            } elseif ($c === '>') {
                $out .= '&gt;';
                $i++;
            } elseif ($c === "\r") {
                // a browser reads CR LF and a lone CR as LF
                if ($i + 1 >= $length || $text[$i + 1] !== "\n") {
                    $out .= "\n";
                }
                $i++;
            } elseif ($i + 1 < $length && $text[$i + 1] === "\xA0") { // "\xC2\xA0": U+00A0
                $out .= '&nbsp;';
                $i += 2;
            } else {
                $out .= "\xC2";
                $i++;
            }
            if ($i < $length) {
                $run = strcspn($text, "<&>\r\xC2", $i);
                if ($run > 0) {
                    $out .= substr($text, $i, $run);
                    $i += $run;
                }
            }
        }
        $this->out .= $out;
    }

    /** Text or a value with '&', '<', '>', '"' and U+00A0 written as references, NUL as U+FFFD. */
    private static function escape(string $s): string
    {
        return strpbrk($s, "&<>\"\xC2\0") === false ? $s : strtr($s, self::ESCAPES);
    }

    // ----- tags and attributes -----

    private function openTag(string $name, int $key, int $i, bool $container): void
    {
        $src = $this->src;
        $out = '<' . $name;

        $openEnd = $container ? $this->innerStarts[$i] - 1 : $this->ends[$i];
        if ($openEnd > $this->srcLength) {
            $openEnd = $this->srcLength;
        }
        $isLink = $key === self::A;
        $isImage = $key === self::IMG;
        $hasHref = false;
        $linkRel = $isLink ? $this->linkRel : null;

        /** @var array<string, true> $written the names written, to write each one once: a browser keeps the first */
        $written = [];
        $writtenCount = 0;

        $lazySource = $isImage && $this->lazyImages ? $this->lazySource($this->starts[$i], $openEnd) : null;

        $s = new AttrScanner($src, $this->starts[$i], $openEnd);
        while ($s->next()) {
            $nameLength = $s->nameLength;
            if ($nameLength === 0) {
                continue;
            }
            $rawName = substr($src, $s->nameStart, $nameLength);
            if (!ctype_alpha($rawName[0]) || strspn($rawName, self::ATTRIBUTE_NAME_CHARS) !== $nameLength) {
                continue;
            }
            $lower = strtr($rawName, 'ABCDEFGHIJKLMNOPQRSTUVWXYZ', 'abcdefghijklmnopqrstuvwxyz');
            if (str_starts_with($lower, 'on') || $lower === 'srcdoc') {
                continue; // event handlers; a page of its own
            }
            if ($linkRel !== null && $lower === 'rel') {
                continue;
            }

            $data = $nameLength > 5 && str_starts_with($lower, 'data-');
            if (!($data && $this->dataAttributes) && !isset($this->attributes[$lower])) {
                continue;
            }
            if (isset($written[$lower])) {
                continue;
            }

            $hasValue = $s->valueStart >= 0;
            $rawValue = $hasValue ? substr($src, $s->valueStart, $s->valueLength) : '';
            if ($lazySource !== null && $lower === 'src') {
                $value = $this->checkUrl($lazySource, true);
                if ($value === null) {
                    continue;
                }
            } elseif ($lower === 'style') {
                $value = $hasValue ? $this->sanitizeStyle(self::decode($rawValue)) : null;
                if ($value === null || $value === '') {
                    continue;
                }
            } elseif (isset($this->urlAttributes[$lower])) {
                if (!$hasValue) {
                    continue;
                }
                $value = $lower === 'srcset'
                    ? $this->checkSrcset(self::decode($rawValue))
                    : $this->checkUrl(self::decode($rawValue), $isImage && $lower === 'src');
                if ($value === null) {
                    continue;
                }
                if ($isLink && $lower === 'href') {
                    $hasHref = true;
                }
            } else {
                $value = $hasValue ? self::decode($rawValue) : null;
            }

            if ($writtenCount < self::MAX_SEEN) {
                $written[$lower] = true;
                $writtenCount++;
            }
            $out .= $value === null ? ' ' . $lower : ' ' . $lower . '="' . self::escape($value) . '"';
        }

        if ($lazySource !== null && !isset($written['src'])) {
            $lazy = $this->checkUrl($lazySource, true);
            if ($lazy !== null) {
                $out .= ' src="' . self::escape($lazy) . '"';
            }
        }

        if ($linkRel !== null && $hasHref) {
            $out .= ' rel="' . self::escape($linkRel) . '"';
        }

        $this->out .= $out . '>';
    }

    private static function decode(string $raw): string
    {
        return Decode::needsDecoding($raw) ? Decode::decode($raw, true) : $raw;
    }

    /**
     * The address of a lazy image (data-src, data-original, ...) when its src is missing or a placeholder (a data:
     * URL, a "blank" or "loading" picture). Null when the image has its own.
     */
    private function lazySource(int $tagStart, int $openEnd): ?string
    {
        $src = null;
        $lazy = null;
        $s = new AttrScanner($this->src, $tagStart, $openEnd);
        while ($s->next()) {
            if ($s->valueStart < 0 || $s->valueLength === 0) {
                continue;
            }
            $name = Chars::asciiLower(substr($this->src, $s->nameStart, $s->nameLength));
            $value = substr($this->src, $s->valueStart, $s->valueLength);
            if ($name === 'src') {
                $src ??= self::decode($value);
            } elseif ($lazy === null && in_array($name, self::LAZY_ATTRIBUTES, true)) {
                $decoded = Chars::trimUnicode(self::decode($value));
                if ($decoded !== '' && strncasecmp($decoded, 'data:', 5) !== 0) {
                    $lazy = $decoded;
                }
            }
        }

        if ($lazy === null) {
            return null;
        }
        $s = $src === null ? '' : Chars::trimUnicode($src);
        if ($s === '' || strncasecmp($s, 'data:', 5) === 0) {
            return $lazy;
        }
        foreach (self::PLACEHOLDERS as $word) {
            if (stripos($s, $word) !== false) {
                return $lazy;
            }
        }
        return null;
    }

    // ----- URLs -----

    /**
     * The URL to write, or null to leave the attribute out: a URL with a scheme must have an allowed one; a relative
     * URL is kept, made absolute when the options ask for it and the page has an address.
     */
    private function checkUrl(string $decoded, bool $imageSource): ?string
    {
        // As a browser reads a URL: no leading and trailing C0 controls and spaces, no tabs and line breaks anywhere.
        $value = trim($decoded, "\x00..\x20");
        if (strpbrk($value, "\t\n\r") !== false) {
            $value = str_replace(["\t", "\n", "\r"], '', $value);
        }
        if ($value === '') {
            return $value;
        }

        $colon = self::scheme($value);
        if ($colon === -2) {
            return null; // invalid
        }
        if ($colon > 0) {
            $scheme = Chars::asciiLower(substr($value, 0, $colon));
            if (isset($this->schemes[$scheme])) {
                return $value;
            }
            if ($imageSource && $this->dataImages && $scheme === 'data' && self::isDataImage($value)) {
                return $value;
            }
            return null;
        }
        return $this->absoluteUrls ? $this->absolute($value) : $value;
    }

    /**
     * The position of the ':' after the scheme (> 0), -1 for a relative URL, -2 for an invalid one. A scheme is
     * letters, digits, '+', '-' and '.' after a letter, up to a ':' that comes before any '/', '?' or '#'. A ':' there
     * after anything else makes the URL invalid here (left out), so no browser can read a scheme in it.
     */
    private static function scheme(string $url): int
    {
        $p = strcspn($url, ':/?#');
        if ($p === strlen($url) || $url[$p] !== ':') {
            return -1;
        }
        return $p > 0 && ctype_alpha($url[0]) && strspn($url, self::SCHEME_CHARS, 0, $p) === $p ? $p : -2;
    }

    private static function isDataImage(string $url): bool
    {
        $n = strlen($url);
        foreach (self::DATA_IMAGE_TYPES as $type) {
            $t = strlen($type);
            if ($n > 5 + $t && substr_compare($url, $type, 5, $t, true) === 0 && ($url[5 + $t] === ';' || $url[5 + $t] === ',')) {
                return true;
            }
        }
        return false;
    }

    private function absolute(string $relative): string
    {
        $base = $this->doc->base();
        if ($base === null) {
            return $relative;
        }
        $absolute = Links::resolveRelative($relative, $base);
        if ($absolute === null) {
            return $relative;
        }
        // made from the page's own address, so its scheme is the page's: still checked, as every other one is
        $colon = self::scheme($absolute);
        return $colon > 0 && isset($this->schemes[Chars::asciiLower(substr($absolute, 0, $colon))]) ? $absolute : $relative;
    }

    /** The candidates of a srcset with an allowed URL, joined with ", "; null when none is left. */
    private function checkSrcset(string $s): ?string
    {
        $parts = [];
        $n = strlen($s);
        $i = 0;
        while ($i < $n) {
            while ($i < $n) {
                if ($s[$i] === ',') {
                    $i++;
                } elseif (($w = Chars::spaceAt($s, $i, $n)) > 0) {
                    $i += $w;
                } else {
                    break;
                }
            }
            if ($i >= $n) {
                break;
            }

            $urlStart = $i;
            while ($i < $n && Chars::spaceAt($s, $i, $n) === 0) {
                $i++;
            }
            $url = substr($s, $urlStart, $i - $urlStart);
            $descriptor = '';
            if ($url[-1] === ',') {
                $url = rtrim($url, ',');
            } else {
                $descriptorStart = $i;
                $comma = strpos($s, ',', $i);
                $i = $comma === false ? $n : $comma;
                $descriptor = Chars::trimUnicode(substr($s, $descriptorStart, $i - $descriptorStart));
            }

            if ($url === '') {
                continue;
            }
            // a data: URL holds commas: its candidate cannot be split from the next one safely
            if (strncasecmp($url, 'data:', 5) === 0) {
                return $parts !== [] ? implode(', ', $parts) : null;
            }

            $checked = $this->checkUrl($url, false);
            if ($checked !== null && $checked !== '') {
                $parts[] = $descriptor === '' ? $checked : $checked . ' ' . $descriptor;
            }
        }
        return $parts !== [] ? implode(', ', $parts) : null;
    }

    // ----- CSS -----

    /**
     * The declarations of a style attribute with an allowed property and a plain value, as "name: value; ...". A
     * value is plain when it has no backslash (no CSS escapes), no comment, no '<', no ';' in quotes, its quotes are
     * paired, and it calls no function that loads or runs something (url, image, expression, ...).
     */
    private function sanitizeStyle(string $css): ?string
    {
        if ($css === '') {
            return null;
        }

        $result = null;
        foreach (explode(';', $css) as $declaration) {
            $colon = strpos($declaration, ':');
            if ($colon === false || $colon === 0) {
                continue;
            }
            $name = Chars::trimUnicode(substr($declaration, 0, $colon));
            $value = Chars::trimUnicode(substr($declaration, $colon + 1));
            if ($name === '' || $value === '' || strspn($name, self::CSS_NAME_CHARS) !== strlen($name)) {
                continue;
            }
            $name = Chars::asciiLower($name);
            if (!isset($this->cssProperties[$name]) || !self::isPlainCssValue($value)) {
                continue;
            }
            $result = $result === null ? $name . ': ' . $value : $result . '; ' . $name . ': ' . $value;
        }
        return $result;
    }

    private static function isPlainCssValue(string $value): bool
    {
        $n = strlen($value);
        $i = strspn($value, self::CSS_VALUE_CHARS);
        while ($i < $n) {
            $c = ord($value[$i]);
            if ($c < 0x80) {
                return false;
            }
            // a font name in another script: a letter of the BMP (one UTF-16 char in .NET; a surrogate is no letter)
            $length = $c >= 0xf0 ? 4 : ($c >= 0xe0 ? 3 : 2);
            if ($length === 4 || !preg_match('/^\p{L}$/u', substr($value, $i, $length))) {
                return false;
            }
            $i += $length;
            $i += strspn($value, self::CSS_VALUE_CHARS, $i);
        }
        if ((substr_count($value, "'") & 1) !== 0 || (substr_count($value, '"') & 1) !== 0) {
            return false;
        }
        if (str_contains($value, '/*')) {
            return false;
        }

        // ignoring ASCII case: .NET's OrdinalIgnoreCase does not fold U+0131 or U+017F to 'i' or 's' either
        foreach (self::FORBIDDEN_CSS as $function) {
            if (stripos($value, $function) !== false) {
                return false;
            }
        }
        return true;
    }
}
