<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * A JSON number as the page wrote it ("1.50", "1e3", "2599000"): the text is kept, so no digit or trailing zero is
 * lost to a float. value() gives it as a PHP int or float.
 */
final class JsonNumber implements \Stringable
{
    /** @param string $text the number as written: valid JSON number syntax */
    public function __construct(public readonly string $text)
    {
    }

    /** The number as a PHP int when it is a whole number that fits, otherwise as a float. */
    public function value(): int|float
    {
        if (strpbrk($this->text, '.eE') === false) {
            $int = filter_var($this->text, FILTER_VALIDATE_INT);
            if ($int !== false) {
                return $int;
            }
        }
        return (float) $this->text;
    }

    public function __toString(): string
    {
        return $this->text;
    }
}
