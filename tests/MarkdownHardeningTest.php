<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Z3l\FastHtmlParser\Html;
use Z3l\FastHtmlParser\HtmlDocument;

/**
 * markdown() on hostile, broken and random markup: it takes linear time, the result stays in proportion to the page,
 * nothing throws (the cases of MarkdownHardeningTests in the .NET version).
 */
final class MarkdownHardeningTest extends TestCase
{
    private const MANY = 100_000;

    /** Markup on which a naive conversion takes quadratic time, recursion as deep as the page, or megabytes of padding. */
    private static function hostile(string $name): string
    {
        $many = self::MANY;
        return match ($name) {
            'deep quotes' => str_repeat('<blockquote>', $many) . 'x' . str_repeat('</blockquote>', $many),
            'deep lists' => str_repeat('<ul><li>', $many) . 'x',
            'deep lists with text' => str_repeat('<ol start=999999999><li>a', $many),
            'deep definitions' => str_repeat('<dl><dd>a', $many),
            'deep bold' => str_repeat('<b>', $many) . 'x' . str_repeat('</b>', $many),
            'deep divs' => str_repeat('<div>', $many) . 'x' . str_repeat('</div>', $many),
            'headings in headings' => str_repeat('<h1>', $many) . 'x',
            'pairs over many blocks' => '<b><i><del><q><sub><sup><a href=x>' . str_repeat('<p>a</p>', $many),
            'unclosed links' => str_repeat('<a href=x>y', $many),
            'line breaks' => str_repeat('<br>', $many) . 'x' . str_repeat('<p><br>a<br></p>', $many),
            'stray end tags' => str_repeat('</div></p></b>', $many),
            'special chars' => str_repeat('&amp;*_[]`<~|\\#-+>1.', $many),
            'special chars at block starts' => str_repeat('<p># - + > 1. ===</p><li>---</li>', $many),
            'code spans' => str_repeat('<code>`</code><code>a|b</code>', $many),
            'long runs of backticks' => '<code>' . str_repeat('`', $many) . '</code><pre>' . str_repeat('`', $many) . "\n"
                . str_repeat("`\n", $many) . '</pre>',
            'pre in pre' => str_repeat('<pre>', $many) . 'x',
            'a table per cell' => str_repeat('<table><tr><td>', intdiv($many, 4)) . 'x',
            'many rows' => '<table>' . str_repeat('<tr><td>a<td>b', $many) . '</table>',
            'wide cells' => str_repeat('<table><tr><td colspan=1000>a<td>b</table>', intdiv($many, 10)),
            'wide and tall cells' => '<table><tr>' . str_repeat('<td rowspan=65534 colspan=1000>a', 50)
                . str_repeat('<tr><td>c', $many) . '</table>',
            'a tall cell in every row' => '<table>' . str_repeat('<tr><td rowspan=65534>a<td>b', intdiv($many, 10)) . '</table>',
            'rows of growing width' => '<table>' . implode('', array_map(
                static fn (int $n): string => '<tr>' . str_repeat('<td>a', $n),
                range(1, 400)
            )) . '</table>',
            'lists in cells' => '<table><tr><td>a<td>' . str_repeat('<ul><li>x', intdiv($many, 10)) . '</table>',
            'captions' => '<table>' . str_repeat('<caption>c</caption>', $many) . '<tr><td>a<td>b</table>',
            'images' => str_repeat("<img src='a b(c' alt='[x]' title='\"t\"'>", $many),
            'long attribute values' => '<a href="' . str_repeat('a(', $many) . '" title="' . str_repeat('"\\', $many) . '">x</a>',
            'joined pairs' => str_repeat('<b>a</b><b>b</b>', $many),
            'escaped heading ends' => str_repeat('<h2>' . str_repeat('#', 100) . '</h2>', intdiv($many, 10)),
        };
    }

    /** @return array<string, array{string}> */
    public static function hostileMarkup(): array
    {
        $names = ['deep quotes', 'deep lists', 'deep lists with text', 'deep definitions', 'deep bold', 'deep divs',
            'headings in headings', 'pairs over many blocks', 'unclosed links', 'line breaks', 'stray end tags',
            'special chars', 'special chars at block starts', 'code spans', 'long runs of backticks', 'pre in pre',
            'a table per cell', 'many rows', 'wide cells', 'wide and tall cells', 'a tall cell in every row',
            'rows of growing width', 'lists in cells', 'captions', 'images', 'long attribute values', 'joined pairs',
            'escaped heading ends'];
        return array_combine($names, array_map(static fn (string $n): array => [$n], $names));
    }

    #[DataProvider('hostileMarkup')]
    public function testHostileMarkupIsConvertedInLinearTime(string $name): void
    {
        $html = self::hostile($name);
        $doc = HtmlDocument::parse($html);

        // Well under a second when linear, also on a slow CI runner; a quadratic run takes minutes.
        $started = microtime(true);
        $markdown = $doc->markdown();
        $again = $doc->markdown();
        $seconds = microtime(true) - $started;
        $this->assertLessThan(10.0, $seconds, sprintf('%s: converted twice in %.1f s', $name, $seconds));

        // What a page can grow by most is the prefix of nested quotes and lists, at most 64 chars before every line,
        // also before the blank line between two paragraphs: some 130 chars for "<p>x".
        $this->assertLessThanOrEqual(40 * strlen($html) + 4096, strlen($markdown), "$name: " . strlen($html) . ' bytes of HTML gave ' . strlen($markdown));
        $this->assertSame($markdown, $again, $name);
    }

    public function testDeepNestingIsIndentedUpToALimit(): void
    {
        // 40 lists in each other: the first 32 are indented by two chars each, the rest stay at that depth
        $lines = explode("\n", Html::toMarkdown(str_repeat('<ul><li>level', 40)));
        $this->assertCount(40, $lines);
        $this->assertSame('- level', $lines[0]);
        $this->assertSame(str_repeat(' ', 62) . '- level', $lines[31]);
        $this->assertSame(str_repeat(' ', 64) . 'level', $lines[32]);
        $this->assertSame(str_repeat(' ', 64) . 'level', $lines[39]);

        // lists numbered from 999,999,999: eleven chars each, so five of them fit
        $wide = Html::toMarkdown(str_repeat('<ol start=999999999><li>n', 8) . str_repeat('<br>line', 3));
        foreach (explode("\n", $wide) as $line) {
            $this->assertLessThanOrEqual(64 + 16, strlen($line), $wide);
        }
        $this->assertStringContainsString(str_repeat(' ', 44) . '999999999. n', $wide);
    }

    public function testHostileMarkupKeepsItsText(): void
    {
        // what is too deep to be indented or too wide to be a table is still there
        $this->assertStringContainsString('the text', Html::toMarkdown(str_repeat('<blockquote><ul><li>', 5000) . 'the text'));
        $this->assertStringContainsString('the text', Html::toMarkdown(str_repeat('<table><tr><td colspan=1000>a<td>b</table>', 5000) . 'the text'));

        $wide = Html::toMarkdown('<table><tr>' . str_repeat('<td rowspan=65534 colspan=1000>a', 50) . str_repeat('<tr><td>cell', 1000) . '</table>');
        $this->assertSame(1000, substr_count($wide, 'cell'));
    }

    public function testPageCutAnywhereIsConverted(): void
    {
        // a page that was not loaded to its end, cut inside a tag, an attribute, an entity, a table
        $pages = glob(__DIR__ . '/../testdata/{books,quotes,webscraper}/*.html', GLOB_BRACE);
        $this->assertNotEmpty($pages);
        foreach ($pages as $path) {
            $html = file_get_contents($path);
            mt_srand(strlen($html));
            for ($n = 0; $n < 60; $n++) {
                $cut = substr($html, 0, mt_rand(0, strlen($html) - 1));
                $markdown = Html::toMarkdown($cut);
                $this->assertFalse(
                    str_starts_with($markdown, "\n") || str_ends_with($markdown, "\n") || str_ends_with($markdown, ' '),
                    basename($path) . ' cut at ' . strlen($cut)
                );
            }
        }
    }

    private const PIECES = [
        '<div>', '</div>', '<p>', '</p>', '<h1>', '</h1>', '<h3>', '</h3>', '<blockquote>', '</blockquote>',
        '<ul>', '</ul>', '<ol>', '</ol>', '<li>', '</li>', '<dl>', '<dt>', '<dd>', '</dl>', '<pre>', '</pre>', '<hr>', '<br>',
        '<b>', '</b>', '<i>', '</i>', '<del>', '</del>', '<a href="/u">', "<a href='x y(z'>", '</a>', '<code>', '</code>',
        '<span>', '</span>', '<q>', '</q>', '<sub>', '</sub>', '<img src="i.png" alt="a]b">', '<input type=checkbox>',
        '<table>', '</table>', '<tr>', '</tr>', '<td>', '</td>', '<th>', '<td colspan=3 rowspan=2>', '<caption>', '<thead>', '</thead>',
        '<script>', '</script>', '<!-- c -->', '<svg>', '</svg>', '<x-y>', '</x-y>', '<', '>', '</', '<a href=',
        'text', ' ', "\n", 'word ', '1. ', '- ', '# ', '> ', '*', '_', '`', '[x]', '(y)', '|', '~~', '\\', '&amp;', '&lt;b&gt;', '&#42;', '&nbsp;', '---', 'é', '日本', '😀',
    ];

    public function testRandomMarkupIsConverted(): void
    {
        mt_srand(20261120);
        $pieces = count(self::PIECES);

        for ($n = 0; $n < 4000; $n++) {
            $source = '';
            for ($i = 0, $length = mt_rand(1, 79); $i < $length; $i++) {
                $source .= self::PIECES[mt_rand(0, $pieces - 1)];
            }

            $doc = HtmlDocument::parse($source);
            $markdown = $doc->markdown();

            // no line break at the ends, no line that ends with a space other than the two of a line break
            $this->assertFalse(str_starts_with($markdown, "\n") || str_ends_with($markdown, "\n") || str_ends_with($markdown, ' '), $source);
            if (!str_contains($markdown, '```')) { // the lines of a code block are as they are written in the page
                foreach (explode("\n", $markdown) as $line) {
                    $this->assertFalse(str_ends_with($line, ' ') && !str_ends_with($line, '  '), "a line ends with a space: [$line]\n$source");
                    $this->assertFalse(str_ends_with($line, '   '), "a line ends with three spaces: [$line]\n$source");
                }
            }
            $this->assertSame(1, preg_match('//u', $markdown), $source);

            // every tag gives the same Markdown again (nothing is left over from one conversion to the next)
            for ($i = 0, $size = min(5, $doc->size()); $i < $size; $i++) {
                $this->assertSame($doc->node($i)->markdown(), $doc->node($i)->markdown(), $source);
            }
        }
    }
}
