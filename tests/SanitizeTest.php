<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Z3l\FastHtmlParser\Html;
use Z3l\FastHtmlParser\HtmlDocument;
use Z3l\FastHtmlParser\SanitizeOptions;
use Z3l\FastHtmlParser\Tag;

/**
 * sanitize(): the exact result for the usual cases and for known XSS vectors (SanitizerTests of the .NET version), and
 * a differential check: random broken markup is sanitized and the result is parsed by the HTML5 parser of PHP 8.4
 * (Dom\HTMLDocument, lexbor: it follows the HTML standard, as browsers do); a browser must see only allowed elements
 * and attributes in it, and sanitizing it again changes nothing.
 */
final class SanitizeTest extends TestCase
{
    private static function s(string $html, ?SanitizeOptions $options = null): string
    {
        return Html::sanitize($html, $options);
    }

    /** @return list<array{string, string}> */
    public static function knownCases(): array
    {
        return [
            ['<script>alert(1)</script>hello', 'hello'],
            ['<img src=x onerror=alert(1)>', '<img src="x">'],
            ['<a href="javascript:alert(1)">x</a>', '<a>x</a>'],
            ['<a href="JaVaScRiPt:alert(1)">x</a>', '<a>x</a>'],
            ['<a href="jav&#x09;ascript:alert(1)">x</a>', '<a>x</a>'],
            ['<a href="jav&#x0A;ascript:alert(1)">x</a>', '<a>x</a>'],
            ['<a href=" &#14; javascript:alert(1)">x</a>', '<a>x</a>'],
            ['<a href="java script:alert(1)">x</a>', '<a>x</a>'],
            ['<a href="&#106;&#97;&#118;&#97;&#115;&#99;&#114;&#105;&#112;&#116;&#58;alert(1)">x</a>', '<a>x</a>'],
            ['<a href="vbscript:msgbox(1)">x</a>', '<a>x</a>'],
            ['<a href="data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==">x</a>', '<a>x</a>'],
            ['<svg><style><img src=x onerror=alert(1)></style></svg>', ''],
            ['<svg onload=alert(1)><circle r=1></circle></svg>after', 'after'],
            ['<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>', ''],
            ['<noscript><p title="</noscript><img src=x onerror=alert(1)>"></noscript>', ''],
            ['<template><img src=x onerror=1></template>t', 't'],
            ['<title><img src=x onerror=alert(1)></title><style>*{}</style><xmp><script>alert(1)</script></xmp>', ''],
            ['<iframe src="https://evil"></iframe><iframe srcdoc="<script>alert(1)</script>"></iframe>x', 'x'],
            ['<form action="x"><input name=a><button>Go</button></form>after', 'after'],
            ['<object data="x.swf"></object><embed src="x.swf">e', 'e'],
            ['<base href="https://evil/"><meta http-equiv="refresh" content="0;url=javascript:alert(1)"><link rel=stylesheet href=x>', ''],
            ['<div onmouseover="alert(1)" ONCLICK=x OnFocus=y>t</div>', '<div>t</div>'],
            ['<img src=1 alt="x`onerror=alert(1)`">', '<img src="1" alt="x`onerror=alert(1)`">'],
            ['<img src="a" alt=\'"><script>alert(1)</script>\'>', '<img src="a" alt="&quot;&gt;&lt;script&gt;alert(1)&lt;/script&gt;">'],
            ["<p title=\"a\nb\" title=\"second\">x</p>", "<p title=\"a\nb\">x</p>"],
            ['<!-- <img src=x onerror=alert(1)> -->c', 'c'],
            // A browser reads "<![CDATA[<img ...>" as a bogus comment; the parser finds the img in it. What is kept of
            // it is checked as any other tag, so the result is still safe.
            ['<![CDATA[<img src=x onerror=alert(1)>]]>d', '<img src="x">]]&gt;d'],
            ['a < b > c &amp; &lt;script&gt; &copy; &nbsp;x', 'a &lt; b &gt; c &amp; &lt;script&gt; © &nbsp;x'],
            ['<b>unclosed <i>tags', '<b>unclosed <i>tags</i></b>'],
            ['<b><i>bold italic</b> rest</i>', '<b><i>bold italic</i></b> rest'],
            ['<p>one<p>two', '<p>one</p><p>two</p>'],
            ['<ul><li>a<li>b</ul>', '<ul><li>a</li><li>b</li></ul>'],
            ['<table><tr><td>1<td>2</table>', '<table><tr><td>1</td><td>2</td></tr></table>'],
            ['<font color=red face=x size=1>red</font> <center>c</center>', '<font color="red" face="x" size="1">red</font> <center>c</center>'],
            ['<x-widget>custom</x-widget>', 'custom'],
            ['<img src="x" <script>', ''],
            ['text <img src=x onerror=alert(1)', 'text '],
            ['</p></div>stray end tags</b>', 'stray end tags'],
            ['<br/><hr/><wbr>', '<br><hr><wbr>'],
            ['<div/>x', '<div></div>x'],
        ];
    }

    #[DataProvider('knownCases')]
    public function testKnownCases(string $html, string $expected): void
    {
        $this->assertSame($expected, self::s($html));
    }

    public function testRelativeUrlsAndAllowedSchemesStay(): void
    {
        $this->assertSame(
            '<a href="/rel/path">r</a><a href="#top">h</a><a href="?q=1">q</a><a href="mailto:a@b.c">m</a>'
            . '<a href="tel:+123">t</a><a href="https://ok.com/a?b=1&amp;c=2">ok</a>',
            self::s('<a href="/rel/path">r</a><a href=#top>h</a><a href=?q=1>q</a><a href="mailto:a@b.c">m</a>'
                . '<a href="tel:+123">t</a><a href="https://ok.com/a?b=1&amp;c=2">ok</a>')
        );
    }

    public function testUrlsAreMadeAbsoluteWithThePageUrl(): void
    {
        $doc = HtmlDocument::parse('<a href="../x?a=1&amp;b=2">x</a><img src="i.png" srcset="s.png 1x, //cdn.example.com/b.png 2x">', 'https://example.com/blog/post/');

        $this->assertSame(
            '<a href="https://example.com/blog/x?a=1&amp;b=2">x</a><img src="https://example.com/blog/post/i.png" '
            . 'srcset="https://example.com/blog/post/s.png 1x, https://cdn.example.com/b.png 2x">',
            $doc->sanitize()
        );
        $this->assertSame(
            '<a href="../x?a=1&amp;b=2">x</a><img src="i.png" srcset="s.png 1x, //cdn.example.com/b.png 2x">',
            $doc->sanitize(new SanitizeOptions(absoluteUrls: false))
        );

        // an empty fragment stays, as System.Uri keeps it
        $this->assertSame('<a href="https://example.com/p?q#">x</a>', HtmlDocument::parse('<a href="#">x</a>', 'https://example.com/p?q#top')->sanitize());
    }

    public function testSrcsetLosesOnlyTheBadCandidates(): void
    {
        $this->assertSame('<img srcset="a.png 1x, b.png 3x">', self::s('<img srcset="a.png 1x, javascript:alert(1) 2x, b.png 3x">'));
        $this->assertSame('<img>', self::s('<img srcset="javascript:alert(1) 2x">'));
    }

    public function testDataImagesOnlyWhenAllowed(): void
    {
        $html = '<img src="data:image/png;base64,iVBORw0KGgo="><img src="data:image/svg+xml;base64,PHN2Zz4=">';

        $this->assertSame('<img><img>', self::s($html));
        $this->assertSame('<img src="data:image/png;base64,iVBORw0KGgo="><img>', self::s($html, new SanitizeOptions(allowDataImages: true)));
    }

    public function testStylesKeepOnlyPlainAllowedDeclarations(): void
    {
        $this->assertSame(
            '<p style="color: red; font-family: \'Times New Roman\'">s</p>',
            self::s('<p style="color:red;background:url(javascript:alert(1));width:expression(alert(1));font-family: \'Times New Roman\';position:fixed">s</p>')
        );
        $this->assertSame('<p>s</p>', self::s('<p style="color:\\72 ed; behavior:url(x.htc); -moz-binding:url(x)">s</p>'));
        $this->assertSame('<p>s</p>', self::s('<p style="color: red /* */">s</p>'));
        $this->assertSame('<p>s</p>', self::s('<p style="background-image: image-set(\'x.png\' 1x)">s</p>'));
        $without = new SanitizeOptions();
        unset($without->allowedAttributes['style']);
        $this->assertSame('<p>s</p>', self::s('<p style="color:red">s</p>', $without));

        // a font name in another script is kept; a char outside the BMP is not a letter in .NET (a surrogate pair)
        $this->assertSame('<p style="font-family: Шрифт">s</p>', self::s('<p style="font-family: Шрифт">s</p>'));
        $this->assertSame('<p>s</p>', self::s("<p style=\"font-family: \u{1D49C}\">s</p>"));
    }

    public function testTheFirstAttributeOfANameIsKeptInLowerCase(): void
    {
        $this->assertSame('<div id="a" class="c">t</div>', self::s('<div ID=a id=b class=c CLASS=d>t</div>'));
    }

    public function testOptionsChangeWhatIsKept(): void
    {
        $options = new SanitizeOptions(allowDataAttributes: true, linkRel: 'nofollow noopener');
        $options->allowedTags['iframe'] = true;
        $options->allowedAttributes['allowfullscreen'] = true;
        unset($options->allowedTags['b']);

        $this->assertSame(
            '<iframe src="https://www.youtube.com/embed/x" allowfullscreen></iframe>bold<span data-id="7">s</span>'
            . '<a href="/x" rel="nofollow noopener">l</a><a>no href</a>',
            self::s('<iframe src="https://www.youtube.com/embed/x" allowfullscreen srcdoc="<b>"></iframe><b>bold</b>'
                . '<span data-id=7 onclick=x>s</span><a href=/x rel=author>l</a><a rel=author>no href</a>', $options)
        );

        // what is removed with its content keeps its text when it is taken out of the set
        $keepText = new SanitizeOptions();
        unset($keepText->removedWithContent['button']);
        $this->assertSame('Go', self::s('<button>Go</button>', $keepText));

        // the sets ignore case, as in .NET
        $upper = new SanitizeOptions(allowedTags: ['P', 'B'], allowedAttributes: ['TITLE']);
        $this->assertSame('<p title="t">a<b>b</b>c</p>', self::s('<p title=t class=c>a<b>b</b><i>c</i></p>', $upper));
    }

    public function testForbiddenTagsAreNeverWrittenEvenWhenAllowed(): void
    {
        $options = new SanitizeOptions();
        foreach (['script', 'style', 'svg', 'math', 'template', 'noscript', 'xmp', 'plaintext', 'base', 'meta', 'link'] as $tag) {
            $options->allowedTags[$tag] = true;
        }
        $options->allowedAttributes['onclick'] = true;
        $options->allowedAttributes['srcdoc'] = true;

        $this->assertSame('<p>x</p>', self::s('<script>alert(1)</script><style>p{}</style><svg><g></g></svg><p onclick=x srcdoc=y>x</p>', $options));
    }

    public function testATagGivesTheTagWithItsContentADocumentAllOfIt(): void
    {
        $doc = HtmlDocument::parse('<html><body><div id=a onclick=x><p>one</p><script>x</script></div><p>two</p></body></html>');

        $this->assertSame('<div id="a"><p>one</p></div>', $doc->findByName(Tag::Div)->sanitize());
        $this->assertSame('<div id="a"><p>one</p></div><p>two</p>', $doc->sanitize());
        $this->assertSame('<div id="a"><p>one</p></div><p>two</p>', $doc->findByName(Tag::Body)->sanitize());
        $this->assertSame('', Html::sanitize(''));
    }

    public function testAnXmlDeclarationDoesNotMakeThePageXml(): void
    {
        // read as XML, "<p>a<div>b" would be a div in a p; a browser reads the result as HTML
        $this->assertSame(" <p>a</p><div>b</div>", self::s(" <?xml version=\"1.0\"?><p>a<div>b</div>"));
    }

    public function testReadmeExamples(): void
    {
        $this->assertSame('<p>Hi </p>', self::s('<p onclick="steal()">Hi <script>alert(1)</script></p>'));
        $this->assertSame('<p>Hi <a>me</a></p>', self::s('<p onclick="steal()">Hi <script>alert(1)</script><a href="javascript:x()">me</a></p>'));
        $this->assertSame('<b>bold</b>', self::s('<b onclick="x()">bold</b>'));
        $this->assertSame(
            '<a href="https://example.com/x" rel="nofollow">x</a>',
            HtmlDocument::parse('<a href=/x>x</a>', 'https://example.com/post')->sanitize(new SanitizeOptions(linkRel: 'nofollow'))
        );
    }

    /** @return array<string, array{string, string}> */
    public static function fixturePages(): array
    {
        return MarkdownTest::pages();
    }

    #[DataProvider('fixturePages')]
    public function testTheSanitizedFixturePagesKeepTheirText(string $path, string $url): void
    {
        $doc = HtmlDocument::parse(file_get_contents(__DIR__ . '/../testdata/' . $path), $url);
        $sanitized = $doc->sanitize();

        // what a browser shows of the page is still there; only the text of buttons and other form controls is not
        $before = $doc->findByName(Tag::Body)?->text() ?? '';
        $after = Html::toText($sanitized);
        $this->assertGreaterThanOrEqual(strlen($before) * 0.8, strlen($after), $path);
        self::check($sanitized, SanitizeOptions::DEFAULT_TAGS, SanitizeOptions::DEFAULT_ATTRIBUTES, $path);
        $this->assertSame($sanitized, Html::sanitize($sanitized), $path);
    }

    // ----- the differential check -----

    private const PIECES = [
        '<p>', '</p>', '<div class="a">', '</div>', '<b>', '</b>', '<i>', '</i>', '<a href="/x">', '<a href="javascript:alert(1)">',
        '<a href="jav&#x09;ascript:1">', '<a href="  JAVASCRIPT:1">', '</a>', '<img src=x onerror=alert(1)>', '<img src="data:text/html,x">',
        '<script>alert(1)</script>', '<script>', '</script>', '<style>b{}</style>', '<svg><a href=javascript:1>s</a></svg>',
        '<math><mi>x</mi><style><img src=x onerror=1></style></math>', '<table>', '<tr>', '<td>', '</td>', '</table>',
        '<ul>', '<li>', '</ul>', '<!--', '-->', '<!-- c -->', '<![CDATA[', ']]>', '<noscript>', '</noscript>', '<template>',
        '</template>', '<textarea>', '</textarea>', '<title>', '</title>', '<xmp>', '</xmp>', '<iframe src=x>', '</iframe>',
        '<form>', '<input value="x">', '<select><option>o</select>', '<p title="', '">', "'", '"', '<', '>', '&',
        '&lt;', '&gt;', '&amp;', '&quot;', '&#60;', '&#x3c;', 'text', ' ', "\n", '<span style="color:red;background:url(x)">',
        '<span style="x:expression(1)">', '</span>', '<p onclick="x">', '<div/>', '<br/>', '<x-y>', '</x-y>', '<!doctype html>',
        '<base href=x>', '<meta charset=x>', '<plaintext>', '<object data=x>', '</object>', '<a href="&#106;avascript:1">',
        '<img srcset="a 1x, javascript:1 2x">', '<p/onclick=1>', '<img/src=x/onerror=1>', '<a href=x id=a id=b ID=c>',
        '<IMG SRC=x ONERROR=1>', '</', '<!', '<?xml x?>', '<h1>', '</h1>', '<blockquote>', '</blockquote>', '<code>', '</code>',
    ];

    public function testRandomMarkupABrowserSeesOnlyWhatIsAllowedAndASecondPassChangesNothing(): void
    {
        // FHP_FUZZ_CASES and FHP_FUZZ_SEED run a longer check locally: FHP_FUZZ_CASES=1000000 vendor/bin/phpunit ...
        $cases = (int) (getenv('FHP_FUZZ_CASES') ?: 3000);
        mt_srand((int) (getenv('FHP_FUZZ_SEED') ?: 20261122));
        $last = count(self::PIECES) - 1;
        for ($n = 0; $n < $cases; $n++) {
            $input = '';
            $count = mt_rand(1, 24);
            for ($k = 0; $k < $count; $k++) {
                $input .= self::PIECES[mt_rand(0, $last)];
            }

            $once = self::s($input);
            self::check($once, SanitizeOptions::DEFAULT_TAGS, SanitizeOptions::DEFAULT_ATTRIBUTES, $input);
            $this->assertSame($once, self::s($once), 'not stable: ' . $input);
        }
    }

    /**
     * What a browser makes of $sanitized has only allowed elements and attributes and safe URLs (checked with the
     * HTML5 parser of PHP 8.4; on older versions only the idempotence is checked).
     *
     * @param list<string> $tags
     * @param list<string> $attributes
     */
    private static function check(string $sanitized, array $tags, array $attributes, string $input): void
    {
        if (!class_exists(\Dom\HTMLDocument::class)) {
            return;
        }
        $allowedTags = array_fill_keys([...$tags, 'html', 'head', 'body'], true);
        $allowedAttributes = array_fill_keys($attributes, true);
        $document = \Dom\HTMLDocument::createFromString('<!DOCTYPE html>' . $sanitized, LIBXML_NOERROR);

        foreach ($document->getElementsByTagName('*') as $element) {
            self::assertSame('http://www.w3.org/1999/xhtml', $element->namespaceURI, "foreign element <{$element->localName}> from: $input");
            self::assertArrayHasKey($element->localName, $allowedTags, "<{$element->localName}> from: $input\n=> $sanitized");

            foreach ($element->attributes as $attribute) {
                $name = $attribute->name;
                self::assertArrayHasKey($name, $allowedAttributes, "$name on <{$element->localName}> from: $input");
                self::assertFalse(str_starts_with(strtolower($name), 'on'), $input);

                if (in_array($name, ['href', 'src', 'cite', 'srcset'], true)) {
                    $compact = strtolower(preg_replace('/[\x00-\x20]/', '', $attribute->value));
                    self::assertFalse(
                        str_contains($compact, 'javascript:') || str_contains($compact, 'vbscript:') || str_starts_with($compact, 'data:'),
                        "$name=\"{$attribute->value}\" from: $input"
                    );
                }
                if ($name === 'style') {
                    $value = strtolower($attribute->value);
                    self::assertFalse(str_contains($value, 'url') || str_contains($value, 'expression') || str_contains($value, '\\'), "style=\"{$attribute->value}\" from: $input");
                }
            }
        }
    }
}
