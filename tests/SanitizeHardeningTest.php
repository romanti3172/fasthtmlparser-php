<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Z3l\FastHtmlParser\Html;
use Z3l\FastHtmlParser\HtmlDocument;

/**
 * sanitize() on hostile markup: linear time, nothing throws, and sanitizing the result again changes nothing (the
 * sanitizer cases of ArticleAndSanitizerHardeningTests in the .NET version). Before 1.8.1 the .NET sanitizer looked
 * through all the open elements at every block (6 s for 100,000 nested divs, 1 MB); the scan for the elements a block
 * ends is bounded, and skipped when none is open.
 */
final class SanitizeHardeningTest extends TestCase
{
    private const MANY = 100_000;

    /** @internal also used by ArticleTest */
    public static function hostile(string $name): string
    {
        $many = self::MANY;
        $quarter = intdiv($many, 4);
        return match ($name) {
            'deep divs' => str_repeat('<div>', $many) . 'text, with commas' . str_repeat('</div>', $many),
            'deep divs with line breaks' => str_repeat('<div>x<br>', $quarter) . str_repeat('</div>', $quarter),
            'deep headings' => '<title>A title of the page here</title>' . str_repeat('<h2>', $many) . 'x' . str_repeat('</h2>', $many),
            'deep bylines' => str_repeat('<div class="author">', $many) . 'x' . str_repeat('</div>', $many),
            'deep articles' => str_repeat('<article>', $quarter) . str_repeat('text of an article, long enough to count. ', 10) . str_repeat('</article>', $quarter),
            'deep spans' => str_repeat('<span>', $many) . 'x',
            'unclosed paragraphs' => str_repeat('<p>a', $many),
            'unclosed list items' => '<ul>' . str_repeat('<li>a', $many),
            'unclosed cells' => str_repeat('<table><tr><td>a', $quarter),
            'cells out of tables' => str_repeat('<p><td><div>a', $quarter),
            'many paragraphs' => '<div>' . str_repeat('<div class="x"><p>Some text, with commas, long enough to count as a paragraph.</p></div>', $quarter) . '</div>',
            // the open elements a block ends are looked for among at most 1024: thousands of unclosed <font> are not
            'unclosed fonts before blocks' => str_repeat('<font>', $many) . str_repeat('<p>a', $many),
            'list items under buttons' => '<ul>' . str_repeat('<li><button>', $quarter) . 'x',
        };
    }

    /** @return array<string, array{string}> */
    public static function hostileMarkup(): array
    {
        $names = ['deep divs', 'deep divs with line breaks', 'deep headings', 'deep bylines', 'deep articles', 'deep spans',
            'unclosed paragraphs', 'unclosed list items', 'unclosed cells', 'cells out of tables', 'many paragraphs',
            'unclosed fonts before blocks', 'list items under buttons'];
        return array_combine($names, array_map(static fn (string $n): array => [$n], $names));
    }

    #[DataProvider('hostileMarkup')]
    public function testHostileMarkupIsSanitizedInLinearTime(string $name): void
    {
        $doc = HtmlDocument::parse('<html><body>' . self::hostile($name) . '</body></html>');

        // Well under a second when linear, also on a slow CI runner; a quadratic run takes minutes.
        $started = microtime(true);
        $sanitized = $doc->sanitize();
        $seconds = microtime(true) - $started;
        $this->assertLessThan(10.0, $seconds, sprintf('%s: sanitized in %.1f s', $name, $seconds));
        $this->assertSame($sanitized, Html::sanitize($sanitized), $name);
    }

    public function testAPageCutAnywhereIsSanitizedAndStable(): void
    {
        $page = file_get_contents(__DIR__ . '/../testdata/books/index.html');
        for ($cut = 0; $cut < strlen($page); $cut += 97) {
            $sanitized = Html::sanitize(substr($page, 0, $cut));
            $this->assertSame($sanitized, Html::sanitize($sanitized), "cut at $cut");
        }
    }
}
