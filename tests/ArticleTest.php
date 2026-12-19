<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Z3l\FastHtmlParser\Html;
use Z3l\FastHtmlParser\HtmlDocument;
use Z3l\FastHtmlParser\ReadableArticle;

/**
 * article(): the main content of a page and its metadata, as Mozilla's Readability finds them (ArticleTests and the
 * Article parts of ArticleAndSanitizerHardeningTests and SanitizerAndReadabilityPackageTests of the .NET version).
 */
final class ArticleTest extends TestCase
{
    private const PARAGRAPH =
        'The quick brown fox jumps over the lazy dog, again and again, while the reporters watch, take notes, and ask '
        . 'whether the dog will ever wake up, which, as everyone knows, it never does before noon.';

    private static function page(string $head, string $body): string
    {
        return '<!doctype html><html lang="en"><head><meta charset="utf-8">' . $head . '</head><body>' . $body . '</body></html>';
    }

    private static function newsBody(): string
    {
        $p = self::PARAGRAPH;
        return '<nav class="menu"><ul><li><a href="/">Home</a></li><li><a href="/news">News</a></li><li><a href="/sport">Sport</a></li></ul></nav>'
            . '<div class="sidebar"><h3>Popular</h3><ul><li><a href="/a">Another story people read</a></li><li><a href="/b">And one more story</a></li></ul></div>'
            . '<div id="main"><article class="post">'
            . '<h1>Foxes and dogs: a story of a long morning</h1>'
            . '<p class="byline">By <a rel="author" href="/authors/jane">Jane Doe</a></p>'
            . "<p>$p</p>"
            . '<p style="color:red" onclick="track()">A second paragraph, with <a href="/more">a link</a> and <b>bold</b> text, '
            . 'long enough to count as a paragraph of the story and not as a caption, as the rules say.</p>'
            . '<img data-src="/img/fox.jpg" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" alt="A fox">'
            . '<script>var tracking = 1;</script>'
            . "<p>$p $p</p>"
            . '<div class="share-buttons"><a href="https://twitter.com/share">Tweet</a> <a href="https://facebook.com/share">Share</a></div>'
            . '<p hidden>A hidden paragraph that a reader does not see, so it is not a part of the article that is shown.</p>'
            . '</article></div>'
            . '<div id="comments"><h3>Comments</h3><p>First! What a great story about a fox, I loved every word of it, really.</p></div>'
            . '<footer class="footer"><p>Copyright 2026 Example News. All rights reserved. Terms of use and privacy policy.</p></footer>';
    }

    private static function article(string $html, string $url = ''): ?ReadableArticle
    {
        return HtmlDocument::parse($html, $url)->article();
    }

    public function testTheArticleIsTheStoryWithoutTheRestOfThePage(): void
    {
        $article = self::article(self::page('<title>Foxes and dogs: a story of a long morning | Example News</title>', self::newsBody()),
            'https://news.example.com/2026/11/foxes');

        $this->assertNotNull($article);
        $text = $article->textContent();
        $this->assertStringContainsString('The quick brown fox jumps over the lazy dog', $text);
        $this->assertStringContainsString('A second paragraph', $text);
        foreach (['Home', 'Popular', 'First!', 'Copyright', 'tracking', 'hidden paragraph', 'Tweet'] as $notArticle) {
            $this->assertStringNotContainsString($notArticle, $text);
        }

        // clean HTML: no scripts, handlers, styles, classes; the links and the lazy image absolute
        $content = $article->content;
        $this->assertDoesNotMatchRegularExpression('/onclick|style=|class=|<script/i', $content);
        $this->assertStringContainsString('<a href="https://news.example.com/more">a link</a>', $content);
        $this->assertStringContainsString('<img src="https://news.example.com/img/fox.jpg" alt="A fox">', $content);
        $this->assertStringContainsString('[a link](https://news.example.com/more)', $article->markdown());
        $this->assertStringContainsString('![A fox](https://news.example.com/img/fox.jpg)', $article->markdown());

        $this->assertSame('Foxes and dogs: a story of a long morning', $article->title);
        $this->assertSame('By Jane Doe', $article->byline); // the text of the byline element, as Readability takes it
        $this->assertSame('en', $article->language);
        $this->assertSame(strlen($article->textContent()), $article->length()); // ASCII: bytes are UTF-16 chars
        $this->assertStringStartsWith('The quick brown fox', $article->excerpt);
    }

    public function testMetadataFromJsonLdComesFirst(): void
    {
        $jsonLd = '<script type="application/ld+json">{"@context":"https://schema.org","@graph":[{"@type":"WebSite","name":"Site"},'
            . '{"@type":"NewsArticle","headline":"Foxes and dogs","author":[{"@type":"Person","name":"Jane Doe"},{"name":"John Roe"}],'
            . '"datePublished":"2026-11-20T08:00:00Z","description":"What the fox did.","publisher":{"name":"Example News"},'
            . '"image":{"@type":"ImageObject","url":"/img/lead.jpg"}}]}</script>';
        $meta = '<meta property="og:title" content="OG title"><meta property="og:site_name" content="OG site">'
            . '<meta name="author" content="Meta Author"><meta property="og:image" content="https://cdn.example.com/og.jpg">';

        $article = self::article(self::page('<title>Page title</title>' . $jsonLd . $meta, self::newsBody()), 'https://news.example.com/2026/11/foxes');

        $this->assertNotNull($article);
        $this->assertSame('Foxes and dogs', $article->title);
        $this->assertSame('Jane Doe, John Roe', $article->byline);
        $this->assertSame('What the fox did.', $article->excerpt);
        $this->assertSame('Example News', $article->siteName);
        $this->assertSame('2026-11-20T08:00:00Z', $article->publishedTime);
        $this->assertSame('https://news.example.com/img/lead.jpg', $article->image);
    }

    public function testMetadataFromJsonLdReferencesLeaveItToTheMetaTagsYoast(): void
    {
        // Yoast gives the author, the publisher and the image as {"@id"} references into the graph. They are not
        // followed, as in Readability: the publisher is the company, not the site, and the "primaryimage" may be any
        // picture of the text, so og:site_name and og:image win
        $jsonLd = '<script type="application/ld+json">{"@context":"https://schema.org","@graph":['
            . '{"@type":"Article","@id":"https://news.example.com/foxes/#article","headline":"Foxes and dogs",'
            . '"author":{"@id":"https://news.example.com/#/schema/person/jane"},"publisher":{"@id":"https://news.example.com/#organization"},'
            . '"image":{"@id":"https://news.example.com/foxes/#primaryimage"},"datePublished":"2026-11-20T08:00:00+00:00"},'
            . '{"@type":"ImageObject","@id":"https://news.example.com/foxes/#primaryimage","url":"https://news.example.com/img/lead.jpg"},'
            . '{"@type":"Organization","@id":"https://news.example.com/#organization","name":"Example News"},'
            . '{"@type":"Person","@id":"https://news.example.com/#/schema/person/jane","name":"Jane Doe"}]}</script>';
        $meta = '<meta property="og:site_name" content="OG site"><meta property="og:image" content="https://cdn.example.com/og.jpg">';

        $article = self::article(self::page('<title>Page title</title>' . $jsonLd . $meta, self::newsBody()), 'https://news.example.com/foxes/');

        $this->assertNotNull($article);
        $this->assertSame('Foxes and dogs', $article->title);
        $this->assertSame('2026-11-20T08:00:00+00:00', $article->publishedTime);
        $this->assertSame('OG site', $article->siteName);
        $this->assertSame('https://cdn.example.com/og.jpg', $article->image);
    }

    public function testMetadataFromJsonLdAsSitesWriteIt(): void
    {
        // a raw line break in a string and a trailing semicolon: not JSON, read anyway
        $jsonLd = "<script type=\"application/ld+json\">\n{\"@type\":\"NewsArticle\",\"headline\":\"Foxes and dogs\","
            . "\"description\":\"What the fox\ndid.\",\"author\":\"Jane Doe\"};\n</script>";

        $article = self::article(self::page('<title>Page title</title>' . $jsonLd, self::newsBody()), 'https://news.example.com/x');

        $this->assertSame('Foxes and dogs', $article?->title);
        $this->assertSame('What the fox did.', $article?->excerpt);
        $this->assertSame('Jane Doe', $article?->byline);
    }

    public function testImageIsTheImageNotItsTypeOrSize(): void
    {
        // og:image:type came after og:image and took its place: "image/jpeg" as the address of the image
        $meta = '<meta property="og:image" content="https://cdn.example.com/lead.webp">'
            . '<meta property="og:image:width" content="1920"><meta property="og:image:type" content="image/jpeg">'
            . '<meta property="og:title:alt" content="not the title"><meta property="og:title" content="The title">';
        $article = self::article(self::page($meta, self::newsBody()), 'https://news.example.com/x');

        $this->assertSame('https://cdn.example.com/lead.webp', $article?->image);
        $this->assertSame('The title', $article?->title);
    }

    /** @return list<array{string}> */
    public static function scriptImages(): array
    {
        return [['javascript:alert(1)'], ['data:image/svg+xml,<svg onload=alert(1)>'], ['vbscript:x']];
    }

    #[DataProvider('scriptImages')]
    public function testImageIsAWebAddressOnly(string $image): void
    {
        $meta = "<meta property=\"og:image\" content=\"$image\">";
        $this->assertNull(self::article(self::page($meta, self::newsBody()), 'https://news.example.com/x')?->image);
        $this->assertNull(self::article(self::page($meta, self::newsBody()))?->image);
        $this->assertSame('/img/a.png', self::article(self::page('<meta property="og:image" content="/img/a.png">', self::newsBody()))?->image);
    }

    public function testMetadataFromMetaTagsWhenThereIsNoJsonLd(): void
    {
        $meta = '<meta property="og:title" content="The &amp; title"><meta property="og:site_name" content="Example News">'
            . '<meta name="author" content="Meta Author"><meta property="article:published_time" content="2026-11-21">'
            . '<meta name="description" content="A description."><meta name="twitter:image" content="/t.jpg">'
            . '<script type="application/ld+json">{ broken json</script>';

        $article = self::article(self::page('<title>Page title</title>' . $meta, self::newsBody()), 'https://news.example.com/x');

        $this->assertNotNull($article);
        $this->assertSame('The & title', $article->title);
        $this->assertSame('Meta Author', $article->byline);
        $this->assertSame('A description.', $article->excerpt);
        $this->assertSame('Example News', $article->siteName);
        $this->assertSame('2026-11-21', $article->publishedTime);
        $this->assertSame('https://news.example.com/t.jpg', $article->image);
    }

    /** @return list<array{string, string}> */
    public static function titles(): array
    {
        return [
            ['A long article title about foxes | Example News', 'A long article title about foxes'],
            ['Example News - A long article title about foxes and dogs', 'A long article title about foxes and dogs'],
            ['Example News: A long article title about foxes', 'A long article title about foxes'],
            ['Short | Site', 'Short | Site'],
        ];
    }

    #[DataProvider('titles')]
    public function testTitleWithoutTheSiteName(string $title, string $expected): void
    {
        $p = self::PARAGRAPH;
        $article = self::article(self::page("<title>$title</title>", "<div><p>$p</p><p>$p</p></div>"));

        $this->assertSame($expected, $article?->title);
    }

    public function testAPageWithoutTextHasNoArticle(): void
    {
        $this->assertNull(self::article(''));
        $this->assertNull(self::article('<html><body><script>x()</script><img src=a.png></body></html>'));
        $this->assertNull(Html::article(''));
    }

    public function testAShortPageStillGivesItsText(): void
    {
        // less than 500 chars: Readability tries again with fewer rules and takes the longest result
        $article = self::article(self::page('<title>Note</title>', '<div class="comment"><p>Only a short note here, in a part named comment.</p></div>'));

        $this->assertNotNull($article);
        $this->assertSame('Only a short note here, in a part named comment.', $article->textContent());
    }

    public function testDataTablesAreKeptLayoutListsOfLinksAreNot(): void
    {
        $rows = '';
        for ($i = 1; $i <= 12; $i++) {
            $rows .= sprintf('<tr><td>Fox %d</td><td>%d kg</td><td>Forest</td></tr>', $i, $i * 3);
        }
        $p = self::PARAGRAPH;
        $body = "<div class=\"content\"><p>$p</p><table><tr><th>Name</th><th>Weight</th><th>Home</th></tr>$rows</table>"
            . "<p>$p</p><ul class=\"related\"><li><a href=\"/1\">Related one</a></li><li><a href=\"/2\">Related two</a></li></ul></div>";

        $article = self::article(self::page('<title>Foxes by weight in a forest near us</title>', $body));

        $this->assertNotNull($article);
        $this->assertStringContainsString('<th>Weight</th>', $article->content);
        $this->assertStringContainsString('| Fox 12 | 36 kg | Forest |', $article->markdown());
        $this->assertStringNotContainsString('Related one', $article->textContent());
    }

    public function testIsProbablyReadableForAnArticleNotForAListOfLinks(): void
    {
        $this->assertTrue(HtmlDocument::parse(self::page('', self::newsBody()))->isProbablyReadable());
        $this->assertTrue(HtmlDocument::parse(self::page('', self::newsBody()))->isProbablyReadable(minContentLength: 100, minScore: 5));

        $links = '';
        for ($i = 1; $i <= 50; $i++) {
            $links .= "<li><a href=\"/$i\">Story number $i</a></li>";
        }
        $this->assertFalse(HtmlDocument::parse(self::page('', "<ul>$links</ul>"))->isProbablyReadable());
        $p = self::PARAGRAPH;
        $this->assertFalse(HtmlDocument::parse(self::page('', "<p hidden>$p$p$p</p>"))->isProbablyReadable());
        $this->assertFalse(Html::isProbablyReadable(''));
    }

    public function testLengthCountsUtf16CharsAsDotNet(): void
    {
        // 'é' is two bytes and one UTF-16 char, '😀' four bytes and two UTF-16 chars
        $article = self::article(self::page('<title>Note</title>', '<p>Caf' . "\u{e9}" . ' ' . "\u{1F600}" . '</p>'));

        $this->assertSame("Caf\u{e9} \u{1F600}", $article?->textContent());
        $this->assertSame(7, $article->length());
    }

    /** @return array<string, array{string, string}> */
    public static function fixturePages(): array
    {
        return MarkdownTest::pages();
    }

    #[DataProvider('fixturePages')]
    public function testTheFixturePagesGiveAnArticleOrNothingAndNeverThrow(string $path, string $url): void
    {
        $article = self::article(file_get_contents(__DIR__ . '/../testdata/' . $path), $url);
        if ($article === null) {
            $this->addToAssertionCount(1);
            return;
        }
        $this->assertGreaterThan(0, $article->length(), $path);
        $this->assertIsString($article->markdown());
    }

    public function testHtmlArticleIsTheArticleOfTheParsedPage(): void
    {
        $html = '<html><head><title>A title of the story about foxes</title></head><body><nav><a href=/>Home</a></nav>'
            . '<article><p>The quick brown fox jumps over the lazy dog, again and again, while the reporters watch, take notes, and ask.</p>'
            . '<p>A second paragraph, long enough to count as one, with <a href="/more">a link</a> in it, as the rules say.</p></article></body></html>';

        $article = Html::article($html, 'https://example.com/news/1');
        $expected = HtmlDocument::parse($html, 'https://example.com/news/1')->article();

        $this->assertNotNull($article);
        $this->assertNotNull($expected);
        $this->assertSame($expected->content, $article->content);
        $this->assertSame($expected->title, $article->title);
        $this->assertStringContainsString('[a link](https://example.com/more)', $article->markdown());

        $this->assertNull(Html::article(''));
        $this->assertFalse(Html::isProbablyReadable(''));
        $this->assertFalse(Html::isProbablyReadable($html));
        $this->assertTrue(Html::isProbablyReadable($html, minContentLength: 50, minScore: 5));
    }

    // ----- hostile markup -----

    /** @return array<string, array{string}> */
    public static function hostileMarkup(): array
    {
        return SanitizeHardeningTest::hostileMarkup();
    }

    /**
     * article() and isProbablyReadable() on hostile markup: linear time, nothing throws. Before 1.8.1 the .NET article
     * extractor read the text of every nested heading, byline or small block.
     */
    #[DataProvider('hostileMarkup')]
    public function testHostileMarkupIsReadInLinearTime(string $name): void
    {
        $doc = HtmlDocument::parse('<html><body>' . SanitizeHardeningTest::hostile($name) . '</body></html>');

        // Well under a second or two when linear, also on a slow CI runner; a quadratic run takes minutes.
        $started = microtime(true);
        $doc->article();
        $doc->isProbablyReadable();
        $seconds = microtime(true) - $started;
        $this->assertLessThan(10.0, $seconds, sprintf('%s: read in %.1f s', $name, $seconds));
    }

    // ----- Mozilla's test pages -----

    /**
     * The test pages of Mozilla Readability (github.com/mozilla/readability, test/test-pages; Apache License 2.0) are
     * not in this repository. To check against them, clone that repository and set FHP_READABILITY_PAGES to its
     * test/test-pages folder (the CI does). Every page gives the same probablyReadable and article as .NET
     * (testdata/features/expected-articles, made by tools/conformance of z3l.FastHtmlParser), byte for byte.
     */
    public function testMozillaTestPagesGiveTheSameArticlesAsDotNet(): void
    {
        $root = self::mozillaPages();
        $expected = glob(__DIR__ . '/../testdata/features/expected-articles/*.json');
        $this->assertCount(130, $expected);
        $differ = [];
        foreach ($expected as $file) {
            $name = basename($file, '.json');
            $this->assertFileExists("$root/$name/source.html", 'the test pages no longer match the expected ones');
            $want = json_decode(file_get_contents($file), true, 512, JSON_THROW_ON_ERROR);
            $doc = HtmlDocument::parse(file_get_contents("$root/$name/source.html"), 'http://fakehost/test/page.html');
            $got = ['probablyReadable' => $doc->isProbablyReadable(), 'article' => FeatureConformanceTest::articleFields($doc->article())];
            if ($got !== $want) {
                $differ[] = $name;
            }
        }
        $this->assertSame([], $differ);
    }

    /**
     * The text of each article compared with the one Readability itself gives, word by word (F1), and the metadata
     * field by field, as the .NET test does.
     */
    public function testMozillaTestPagesGiveTheArticlesOfReadability(): void
    {
        $root = self::mozillaPages();
        $sum = 0.0;
        $pages = 0;
        $fields = 0;
        $fieldsSame = 0;
        $report = [];
        $dirs = glob("$root/*", GLOB_ONLYDIR);
        sort($dirs, SORT_STRING);
        foreach ($dirs as $dir) {
            $source = file_get_contents("$dir/source.html");
            $expected = Html::toText(file_get_contents("$dir/expected.html"));
            $metadata = json_decode(file_get_contents("$dir/expected-metadata.json"), true, 512, JSON_THROW_ON_ERROR);

            $article = self::article($source, 'http://fakehost/test/page.html');
            $f1 = self::f1($article === null ? '' : Html::toText($article->content), $expected);
            $sum += $f1;
            $pages++;
            if ($f1 < 0.8) {
                $report[] = sprintf('%s: F1 %.2f', basename($dir), $f1);
            }

            foreach (['title' => $article?->title, 'byline' => $article?->byline, 'excerpt' => $article?->excerpt,
                'siteName' => $article?->siteName, 'publishedTime' => $article?->publishedTime, 'lang' => $article?->language] as $name => $value) {
                if (!is_string($metadata[$name] ?? null)) {
                    continue;
                }
                $fields++;
                if (self::spaces($metadata[$name]) === self::spaces($value ?? '')) {
                    $fieldsSame++;
                }
            }
        }

        $this->assertGreaterThanOrEqual(0.98, $sum / $pages, implode("\n", $report));
        $this->assertGreaterThanOrEqual(0.97, $fieldsSame / $fields);
    }

    private static function mozillaPages(): string
    {
        $root = getenv('FHP_READABILITY_PAGES');
        if ($root === false || $root === '' || !is_dir($root)) {
            self::markTestSkipped('FHP_READABILITY_PAGES is not set: see the comment of this test.');
        }
        return $root;
    }

    private static function spaces(string $s): string
    {
        return trim(preg_replace('/\s+/u', ' ', $s));
    }

    private static function f1(string $actual, string $expected): float
    {
        $a = self::words($actual);
        $e = self::words($expected);
        if ($a === [] && $e === []) {
            return 1.0;
        }

        $bag = array_count_values($e);
        $common = 0;
        foreach ($a as $w) {
            if (($bag[$w] ?? 0) > 0) {
                $bag[$w]--;
                $common++;
            }
        }
        if ($common === 0) {
            return 0.0;
        }
        $precision = $common / count($a);
        $recall = $common / count($e);
        return 2 * $precision * $recall / ($precision + $recall);
    }

    /** @return list<string> */
    private static function words(string $text): array
    {
        return array_map('strval', preg_split('/\W+/u', mb_strtolower($text), -1, PREG_SPLIT_NO_EMPTY));
    }
}
