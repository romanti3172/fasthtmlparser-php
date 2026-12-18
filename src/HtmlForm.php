<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * A <form> and what a browser would send when it is submitted: action(), method(), enctype() and the fields().
 * Get one with HtmlNode::form(), HtmlDocument::forms() or HtmlNode::forms().
 */
final class HtmlForm implements \Stringable
{
    private const FORM = TagNames::KEYS['form'];
    private const INPUT = TagNames::KEYS['input'];
    private const SELECT = TagNames::KEYS['select'];
    private const TEXTAREA = TagNames::KEYS['textarea'];
    private const BUTTON = TagNames::KEYS['button'];
    private const OPTION = TagNames::KEYS['option'];
    private const OPTGROUP = TagNames::KEYS['optgroup'];
    private const FIELDSET = TagNames::KEYS['fieldset'];
    private const LEGEND = TagNames::KEYS['legend'];

    /** @var list<HtmlNode>|null */
    private ?array $controls = null;

    /** @internal Made by HtmlNode::form() and forms(). */
    public function __construct(private readonly HtmlNode $node)
    {
    }

    /** The <form> tag. */
    public function node(): HtmlNode
    {
        return $this->node;
    }

    /**
     * The URL the form is sent to: the action attribute decoded and made absolute against the page URL, or the page
     * URL when the form has no action.
     */
    public function action(): string
    {
        $doc = $this->node->doc;
        return Links::correctLink(Attrs::attrRaw($this->node, Attr::ACTION), $doc->url, $doc->base());
    }

    /** "get" (the default), "post" or "dialog". */
    public function method(): string
    {
        return match (self::lowerTrimmed($this->node, Attr::METHOD)) {
            'post' => 'post',
            'dialog' => 'dialog',
            default => 'get',
        };
    }

    /** "application/x-www-form-urlencoded" (the default), "multipart/form-data" or "text/plain". */
    public function enctype(): string
    {
        return match (self::lowerTrimmed($this->node, Attr::ENCTYPE)) {
            'multipart/form-data' => 'multipart/form-data',
            'text/plain' => 'text/plain',
            default => 'application/x-www-form-urlencoded',
        };
    }

    /**
     * The controls of the form in document order: the input, select, textarea and button tags inside it, and those
     * outside it that name it with form="id".
     *
     * @return list<HtmlNode>
     */
    public function controls(): array
    {
        if ($this->controls !== null) {
            return $this->controls;
        }
        $controls = [];
        $doc = $this->node->doc;
        $keys = $doc->keys;
        for ($i = 0, $n = $doc->size; $i < $n; $i++) {
            if (self::isControlKey($keys[$i])) {
                $tag = $doc->at($i);
                if (self::owner($tag) === $this->node) {
                    $controls[] = $tag;
                }
            }
        }
        return $this->controls = $controls;
    }

    /**
     * The name / value pairs a browser sends when the form is submitted, in document order; names repeat, so they are
     * [name, value] pairs (encode() makes the urlencoded body). As in a browser:
     * - controls without a name and disabled ones (disabled, or inside <fieldset disabled>) are left out;
     * - a checkbox or radio button is sent only when checked, with its value or "on"; of the radio buttons with one
     *   name only the last checked one is;
     * - a select sends its selected options; one without multiple sends its last selected option, or the first option
     *   that is not disabled when none is selected; an option without a value sends its text;
     * - a textarea sends its text; line breaks are sent as CR LF (in every value);
     * - submit buttons are sent only as the $submitter: pass the button that is "clicked" (an ASP.NET postback often
     *   needs it); an image button sends name.x=0 and name.y=0;
     * - file inputs are left out.
     *
     * @return list<array{string, string}>
     */
    public function fields(?HtmlNode $submitter = null): array
    {
        $controls = $this->controls();
        $fields = [];

        // radio buttons with one name: only the last checked one is checked
        $checkedRadios = [];
        foreach ($controls as $c) {
            if ($c->key === self::INPUT && self::inputType($c) === 'radio' && Attrs::hasAttribute($c, Attr::CHECKED)) {
                $checkedRadios[$c->attr(Attr::NAME)] = $c;
            }
        }

        foreach ($controls as $c) {
            if (self::isDisabled($c)) {
                continue;
            }
            $name = $c->attr(Attr::NAME);

            switch ($c->key) {
                case self::INPUT:
                    $type = self::inputType($c);
                    switch ($type) {
                        case 'image':
                            if ($c === $submitter) {
                                self::add($fields, $name === '' ? 'x' : $name . '.x', '0');
                                self::add($fields, $name === '' ? 'y' : $name . '.y', '0');
                            }
                            break;
                        case 'submit':
                            if ($c === $submitter && $name !== '') {
                                self::add($fields, $name, $c->attr(Attr::VALUE));
                            }
                            break;
                        case 'reset':
                        case 'button':
                        case 'file':
                            break;
                        case 'checkbox':
                        case 'radio':
                            if ($name === '' || !Attrs::hasAttribute($c, Attr::CHECKED)) {
                                break;
                            }
                            if ($type === 'radio' && $checkedRadios[$name] !== $c) {
                                break;
                            }
                            self::add($fields, $name, Attrs::hasAttribute($c, Attr::VALUE) ? $c->attr(Attr::VALUE) : 'on');
                            break;
                        default:
                            if ($name !== '') {
                                self::add($fields, $name, self::inputValue($c, $type));
                            }
                    }
                    break;

                case self::BUTTON:
                    if ($c === $submitter && $name !== '' && self::buttonType($c) === 'submit') {
                        self::add($fields, $name, $c->attr(Attr::VALUE));
                    }
                    break;

                case self::SELECT:
                    if ($name !== '') {
                        self::addSelected($fields, $c, $name);
                    }
                    break;

                case self::TEXTAREA:
                    if ($name !== '') {
                        self::add($fields, $name, self::textareaValue($c));
                    }
                    break;
            }
        }
        return $fields;
    }

    /**
     * The fields as an application/x-www-form-urlencoded body ("a=1&b=x+y"), in their order: what a browser sends
     * (http_build_query() takes the names as keys, so a repeated name is lost).
     *
     * @param iterable<array{string, string}> $fields [name, value] pairs, as fields() returns them
     */
    public static function encode(iterable $fields): string
    {
        $parts = [];
        foreach ($fields as [$name, $value]) {
            $parts[] = self::encodeComponent($name) . '=' . self::encodeComponent($value);
        }
        return implode('&', $parts);
    }

    /** "POST https://example.com/login": the method in upper case and the action. */
    public function __toString(): string
    {
        return strtoupper($this->method()) . ' ' . $this->action();
    }

    /** @internal The form of a tag: see HtmlNode::form(). */
    public static function of(HtmlNode $n): ?self
    {
        if ($n->key === self::FORM) {
            return new self($n);
        }
        $owner = self::owner($n);
        return $owner === null ? null : new self($owner);
    }

    /** The form owner of a tag, as a browser finds it: the form attribute first, then the nearest enclosing form. */
    private static function owner(HtmlNode $n): ?HtmlNode
    {
        if (self::isControlKey($n->key) && Attrs::hasAttribute($n, Attr::FORM)) {
            $id = $n->attr(Attr::FORM);
            if ($id === '') {
                return null;
            }
            $target = $n->doc->find(Query::any()->id($id));
            return $target !== null && $target->key === self::FORM ? $target : null;
        }
        for ($i = $n->parentIndex, $doc = $n->doc; $i >= 0; $i = $doc->parents[$i]) {
            if ($doc->keys[$i] === self::FORM) {
                return $doc->at($i);
            }
        }
        return null;
    }

    private static function isControlKey(int $key): bool
    {
        return $key === self::INPUT || $key === self::SELECT || $key === self::TEXTAREA || $key === self::BUTTON;
    }

    /** The decoded value of the attribute, trimmed and in lower case, as .NET Trim().ToLowerInvariant(). */
    private static function lowerTrimmed(HtmlNode $n, string $attribute): string
    {
        return Chars::lowerInvariant(Chars::trimUnicode($n->attr($attribute)));
    }

    private static function inputType(HtmlNode $input): string
    {
        return self::lowerTrimmed($input, Attr::TYPE);
    }

    private static function buttonType(HtmlNode $button): string
    {
        $type = self::lowerTrimmed($button, Attr::TYPE);
        return $type === 'reset' || $type === 'button' ? $type : 'submit';
    }

    /** The value of an input as a browser sanitizes it: text fields drop line breaks, url and email also trim. */
    private static function inputValue(HtmlNode $input, string $type): string
    {
        $value = $input->attr(Attr::VALUE);
        return match ($type) {
            'url', 'email' => trim(self::stripLineBreaks($value), " \t\n\f\r"),
            'hidden', 'checkbox', 'radio', 'number', 'range', 'color', 'date', 'month', 'week', 'time',
            'datetime-local' => $value,
            // text, search, tel, password, and an unknown type, which is a text field
            default => self::stripLineBreaks($value),
        };
    }

    private static function stripLineBreaks(string $s): string
    {
        return strpbrk($s, "\r\n") === false ? $s : str_replace(["\r", "\n"], '', $s);
    }

    /** The text of a textarea: character references decoded, a line break right after the start tag dropped. */
    private static function textareaValue(HtmlNode $textarea): string
    {
        // the content as written (body() trims it); the decoder makes line breaks LF
        if ($textarea->innerStart <= 0 || $textarea->innerEnd <= 0) {
            return '';
        }
        $raw = Chars::slice($textarea->doc->source, $textarea->innerStart, $textarea->innerEnd + 1);
        $text = Decode::decode($raw, false);
        return str_starts_with($text, "\n") ? substr($text, 1) : $text;
    }

    /** @param list<array{string, string}> $fields */
    private static function addSelected(array &$fields, HtmlNode $select, string $name): void
    {
        $options = $select->findAll(Query::by(Tag::Option));

        if (Attrs::hasAttribute($select, Attr::MULTIPLE)) {
            foreach ($options as $o) {
                if (Attrs::hasAttribute($o, Attr::SELECTED) && !self::isDisabledOption($o)) {
                    self::add($fields, $name, self::optionValue($o));
                }
            }
            return;
        }

        // one option at most: the last selected one; with none, a drop-down (display size 1) selects the first enabled one
        $chosen = null;
        foreach ($options as $o) {
            if (Attrs::hasAttribute($o, Attr::SELECTED)) {
                $chosen = $o;
            }
        }
        if ($chosen === null && self::displaySize($select) === 1) {
            foreach ($options as $o) {
                if (!self::isDisabledOption($o)) {
                    $chosen = $o;
                    break;
                }
            }
        }
        if ($chosen !== null && !self::isDisabledOption($chosen)) {
            self::add($fields, $name, self::optionValue($chosen));
        }
    }

    /** The size attribute as .NET int.TryParse reads it; 1 when it is missing, not a number or not positive. */
    private static function displaySize(HtmlNode $select): int
    {
        // digits with a sign, whitespace around them and '\0' at the end, as .NET allows
        $s = Chars::trimUnicode($select->attr(Attr::SIZE));
        if (preg_match('/^[\t-\r ]*([+-]?)0*([0-9]+)[\t-\r ]*\x00*$/D', $s, $m) !== 1 || $m[1] === '-') {
            return 1;
        }
        $digits = $m[2];
        if (strlen($digits) > 10 || (strlen($digits) === 10 && strcmp($digits, '2147483647') > 0)) {
            return 1; // does not fit an int
        }
        $size = (int) $digits;
        return $size > 0 ? $size : 1;
    }

    private static function optionValue(HtmlNode $option): string
    {
        return Attrs::hasAttribute($option, Attr::VALUE) ? $option->attr(Attr::VALUE) : $option->text();
    }

    private static function isDisabledOption(HtmlNode $option): bool
    {
        if (Attrs::hasAttribute($option, Attr::DISABLED)) {
            return true;
        }
        $parent = $option->parent();
        return $parent !== null && $parent->key === self::OPTGROUP && Attrs::hasAttribute($parent, Attr::DISABLED);
    }

    /** disabled, or inside a <fieldset disabled> but not inside the first <legend> of that fieldset. */
    private static function isDisabled(HtmlNode $control): bool
    {
        if (Attrs::hasAttribute($control, Attr::DISABLED)) {
            return true;
        }
        $child = $control;
        for ($parent = $control->parent(); $parent !== null; $child = $parent, $parent = $parent->parent()) {
            if ($parent->key !== self::FIELDSET || !Attrs::hasAttribute($parent, Attr::DISABLED)) {
                continue;
            }
            $legend = null;
            foreach ($parent->children() as $c) {
                if ($c->key === self::LEGEND) {
                    $legend = $c;
                    break;
                }
            }
            if ($legend !== $child) {
                return true;
            }
        }
        return false;
    }

    /**
     * Adds a name / value pair with line breaks as CR LF, as a browser sends them.
     *
     * @param list<array{string, string}> $fields
     */
    private static function add(array &$fields, string $name, string $value): void
    {
        $fields[] = [self::normalizeLineBreaks($name), self::normalizeLineBreaks($value)];
    }

    private static function normalizeLineBreaks(string $s): string
    {
        if (strpbrk($s, "\r\n") === false) {
            return $s;
        }
        return str_replace("\n", "\r\n", str_replace("\r", "\n", str_replace("\r\n", "\n", $s)));
    }

    /** WHATWG application/x-www-form-urlencoded: ASCII alphanumerics and *-._ kept, space as '+', the rest %XX. */
    private static function encodeComponent(string $s): string
    {
        return str_replace('%2A', '*', urlencode($s));
    }
}
