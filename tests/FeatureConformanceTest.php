<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Z3l\FastHtmlParser\Html;
use Z3l\FastHtmlParser\HtmlDocument;
use Z3l\FastHtmlParser\HtmlForm;
use Z3l\FastHtmlParser\Json;
use Z3l\FastHtmlParser\JsonObject;
use Z3l\FastHtmlParser\MarkdownOptions;
use Z3l\FastHtmlParser\ReadableArticle;
use Z3l\FastHtmlParser\SanitizeOptions;
use Z3l\FastHtmlParser\StructuredData;
use Z3l\FastHtmlParser\StructuredItem;

/**
 * The features built on the parser, compared with what z3l.FastHtmlParser (.NET) makes of the same pages
 * (tools/conformance/Features.cs; the format is described in tools/conformance/README.md). Tags are named by their
 * index in document order. Two sets of pages: the parser's conformance pages (testdata/conformance/input, expected in
 * testdata/features/expected-conformance) and the pages made from the .NET feature tests (testdata/features/input,
 * expected in testdata/features/expected). Article() on the test pages of Mozilla Readability is in ArticleTest.
 */
final class FeatureConformanceTest extends TestCase
{
    private const DATA = __DIR__ . '/../testdata/';
    private const PAGE_URL = 'https://Example.com:443/catalog/page-1.html?sort=asc#top'; // as in tools/conformance

    /** input dir => expected dir */
    private const SETS = [
        'conformance/input' => 'features/expected-conformance',
        'features/input' => 'features/expected',
    ];

    /** @return array<string, array{string, string}> */
    public static function pages(): array
    {
        $out = [];
        foreach (self::SETS as $input => $expected) {
            $files = glob(self::DATA . $expected . '/*.json');
            sort($files, SORT_STRING);
            foreach ($files as $file) {
                $name = basename($file, '.json');
                $out["$expected/$name"] = [$input . '/' . $name . '.html', $expected . '/' . $name . '.json'];
            }
        }
        return $out;
    }

    public function testBothSetsArePresent(): void
    {
        $pages = self::pages();
        $this->assertGreaterThanOrEqual(600, count($pages));
        foreach ($pages as [$input]) {
            $this->assertFileExists(self::DATA . $input);
        }
    }

    #[DataProvider('pages')]
    public function testAttributesAndForms(string $input, string $expected): void
    {
        $want = json_decode(file_get_contents(self::DATA . $expected), true, 512, JSON_THROW_ON_ERROR);
        $doc = HtmlDocument::parse(file_get_contents(self::DATA . $input), self::PAGE_URL);

        $this->assertSame($want['attributes'], self::attributes($doc), 'attributes');
        $this->assertSame($want['forms'], self::forms($doc), 'forms');
        $this->assertSame($want['formOf'], self::formOf($doc), 'formOf');
    }

    /**
     * markdown(): the page with each option set, Html::toMarkdown() of the source (no page URL), and the first blocks
     * of each kind (article, main, table, ul, ol, blockquote, pre, dl, form, p) with and without links and images.
     */
    #[DataProvider('pages')]
    public function testMarkdown(string $input, string $expected): void
    {
        $want = json_decode(file_get_contents(self::DATA . $expected), true, 512, JSON_THROW_ON_ERROR)['markdown'];
        $html = file_get_contents(self::DATA . $input);
        $doc = HtmlDocument::parse($html, self::PAGE_URL);
        $plain = new MarkdownOptions(links: false, images: false);

        $this->assertSame($want['page'], $doc->markdown(), 'page');
        $this->assertSame($want['pageNoLinksNoImages'], $doc->markdown($plain), 'pageNoLinksNoImages');
        $this->assertSame($want['pageLinksOnly'], $doc->markdown(new MarkdownOptions(images: false)), 'pageLinksOnly');
        $this->assertSame($want['text'], Html::toMarkdown(str_starts_with($html, "\xEF\xBB\xBF") ? substr($html, 3) : $html), 'text');

        // the same tags as Css("article, main, table, ul, ol, blockquote, pre, dl, form, p").Take(6) in .NET
        $scopes = array_slice($doc->css('article, main, table, ul, ol, blockquote, pre, dl, form, p'), 0, 6);
        $this->assertSame(array_map(static fn (array $s): int => $s[0], $want['scopes']), array_map(static fn ($n): int => $n->index(), $scopes), 'scope tags');
        foreach ($scopes as $k => $n) {
            $this->assertSame($want['scopes'][$k], [$n->index(), $n->markdown(), $n->markdown($plain)], 'scope ' . $n->index());
        }
    }

    /**
     * sanitize(): the page with the default options and with the two sets of Features.cs, Html::sanitize() of the
     * source (no page URL), and the same blocks as for markdown().
     */
    #[DataProvider('pages')]
    public function testSanitize(string $input, string $expected): void
    {
        $want = json_decode(file_get_contents(self::DATA . $expected), true, 512, JSON_THROW_ON_ERROR)['sanitize'];
        $html = file_get_contents(self::DATA . $input);
        $doc = HtmlDocument::parse($html, self::PAGE_URL);

        $this->assertSame($want['page'], $doc->sanitize(), 'page');
        $this->assertSame($want['pageA'], $doc->sanitize(self::sanitizeA()), 'pageA');
        $this->assertSame($want['pageB'], $doc->sanitize(self::sanitizeB()), 'pageB');
        $this->assertSame($want['text'], Html::sanitize(str_starts_with($html, "\xEF\xBB\xBF") ? substr($html, 3) : $html), 'text');

        $scopes = array_slice($doc->css('article, main, table, ul, ol, blockquote, pre, dl, form, p'), 0, 6);
        $this->assertSame(array_map(static fn (array $s): int => $s[0], $want['scopes']), array_map(static fn ($n): int => $n->index(), $scopes), 'scope tags');
        foreach ($scopes as $k => $n) {
            $this->assertSame($want['scopes'][$k], [$n->index(), $n->sanitize()], 'scope ' . $n->index());
        }
    }

    /**
     * jsonLd(): every item with its types, id, position, value (compared as JSON with the numbers as written: the
     * expected file is read with this port's own reader, which keeps them) and what every getter gives for each of
     * its properties; the positions of the blocks that could not be read; findAll() for every type on the page and
     * findById() for every id.
     */
    #[DataProvider('pages')]
    public function testJsonLd(string $input, string $expected): void
    {
        $want = Json::parse(file_get_contents(self::DATA . $expected))->get('jsonLd');
        $data = HtmlDocument::parse(file_get_contents(self::DATA . $input), self::PAGE_URL)->jsonLd();

        $wantItems = $want->get('items');
        $this->assertSame(count($wantItems), count($data->items), 'items');
        foreach ($data->items as $k => $item) {
            $w = $wantItems[$k];
            $this->assertSame(Json::write($w->get('types')), Json::write($item->types), "item $k: types");
            $this->assertSame($w->get('id'), $item->id, "item $k: id");
            $this->assertSame((int) $w->get('position')->text, $item->position, "item $k: position");
            $this->assertSame(Json::write($w->get('value')), Json::write($item->value), "item $k: value");
            $wantGetters = $w->get('getters');
            $getters = self::getters($item);
            $this->assertSame($wantGetters->names, $getters->names, "item $k: properties");
            foreach ($getters->names as $g => $name) {
                $this->assertSame(Json::write($wantGetters->values[$g]), Json::write($getters->values[$g]), "item $k: getters of $name");
            }
        }
        $this->assertSame(Json::write($want->get('errors')), Json::write(array_map(static fn ($e): int => $e->position, $data->errors)), 'errors');

        $types = [];
        $ids = [];
        foreach ($data->items as $item) {
            self::collect($item->value, $types, $ids, 0);
        }
        $this->assertSame(self::sortedNames($want->get('findAll')), self::sorted(array_keys($types)), 'findAll: types');
        foreach ($want->get('findAll') as $type => $found) {
            $this->assertSame(Json::write($found), Json::write(array_map(self::short(...), $data->findAll((string) $type))), "findAll $type");
        }
        $this->assertSame(self::sortedNames($want->get('findById')), self::sorted(array_keys($ids)), 'findById: ids');
        foreach ($want->get('findById') as $id => $found) {
            $item = $data->findById((string) $id);
            $this->assertSame(Json::write($found), Json::write($item === null ? null : self::short($item)), "findById $id");
        }
    }

    /**
     * isProbablyReadable() and article(): every field of the article, byte for byte. "length" is in UTF-16 code units;
     * the data was made on Windows, where .NET joins the lines of TextContent with CR LF (Environment.NewLine) and counts
     * both chars, so it is compared with length() plus the number of line breaks (textContent() joins them with LF).
     */
    #[DataProvider('pages')]
    public function testArticle(string $input, string $expected): void
    {
        $want = json_decode(file_get_contents(self::DATA . $expected), true, 512, JSON_THROW_ON_ERROR);
        $doc = HtmlDocument::parse(file_get_contents(self::DATA . $input), self::PAGE_URL);

        $this->assertSame($want['probablyReadable'], $doc->isProbablyReadable(), 'probablyReadable');
        $this->assertSame($want['article'], self::articleFields($doc->article()), 'article');
    }

    /**
     * The fields of Article() of Features.cs, in its order.
     *
     * @internal also used by ArticleTest
     * @return array<string, mixed>|null
     */
    public static function articleFields(?ReadableArticle $article): ?array
    {
        if ($article === null) {
            return null;
        }
        $text = $article->textContent();
        return [
            'title' => $article->title,
            'byline' => $article->byline,
            'excerpt' => $article->excerpt,
            'siteName' => $article->siteName,
            'publishedTime' => $article->publishedTime,
            'image' => $article->image,
            'language' => $article->language,
            'content' => $article->content,
            'textContent' => $text,
            'length' => $article->length() + substr_count($text, "\n"),
        ];
    }

    /** What each getter gives for each property of the item (the first time a name comes: getters read the last). */
    private static function getters(StructuredItem $item): JsonObject
    {
        $names = [];
        $values = [];
        foreach ($item->value->names as $name) {
            if (in_array($name, $names, true)) {
                continue;
            }
            $names[] = $name;
            $values[] = new JsonObject(['string', 'strings', 'decimal', 'url', 'urls', 'items'], [
                $item->getString($name),
                $item->getStrings($name),
                $item->getDecimal($name),
                $item->getUrl($name),
                $item->getUrls($name),
                array_map(self::short(...), $item->getItems($name)),
            ]);
        }
        return new JsonObject($names, $values);
    }

    private static function short(StructuredItem $item): JsonObject
    {
        return new JsonObject(['types', 'id', 'value'], [$item->types, $item->id, $item->value]);
    }

    /** Every "@type" and "@id" in the value, as Collect of Features.cs gathers them. */
    private static function collect(mixed $value, array &$types, array &$ids, int $depth): void
    {
        if ($depth > 64) {
            return;
        }
        if (is_array($value)) {
            foreach ($value as $v) {
                self::collect($v, $types, $ids, $depth + 1);
            }
            return;
        }
        if (!$value instanceof JsonObject) {
            return;
        }
        foreach ($value as $name => $v) {
            if ($name === '@type') {
                foreach (is_array($v) ? $v : [$v] as $t) {
                    if (is_string($t)) {
                        $types[$t] = true;
                    }
                }
            } elseif ($name === '@id') {
                if (is_string($v)) {
                    $ids[$v] = true;
                }
            } else {
                self::collect($v, $types, $ids, $depth + 1);
            }
        }
    }

    /** @return list<string> */
    private static function sortedNames(JsonObject $o): array
    {
        return self::sorted($o->names);
    }

    /** @return list<string> */
    private static function sorted(array $keys): array
    {
        $keys = array_map('strval', $keys);
        sort($keys, SORT_STRING);
        return $keys;
    }

    /** SanitizeA() of Features.cs. */
    private static function sanitizeA(): SanitizeOptions
    {
        $options = new SanitizeOptions(linkRel: 'nofollow noopener');
        unset($options->allowedAttributes['style']);
        $options->allowedTags['iframe'] = true;
        unset($options->removedWithContent['iframe']);
        $options->allowedSchemes['ftp'] = true;
        unset($options->allowedCssProperties['color']);
        return $options;
    }

    /** SanitizeB() of Features.cs. */
    private static function sanitizeB(): SanitizeOptions
    {
        return new SanitizeOptions(allowDataAttributes: true, allowDataImages: true, absoluteUrls: false);
    }

    /** @return list<array{int, list<array{string, string, string, bool}>}> */
    private static function attributes(HtmlDocument $doc): array
    {
        $out = [];
        foreach ($doc as $i => $n) {
            $row = [];
            foreach ($n->attributes() as $a) {
                $row[] = [$a->name, $a->value, $a->body(), $a->hasValue()];
            }
            if ($row !== []) {
                $out[] = [$i, $row];
            }
        }
        return $out;
    }

    /** @return list<array<string, mixed>> in the order of the keys of Features.cs */
    private static function forms(HtmlDocument $doc): array
    {
        $out = [];
        foreach ($doc->forms() as $form) {
            $controls = [];
            $bySubmitter = [];
            foreach ($form->controls() as $c) {
                $controls[] = $c->index();
                $bySubmitter[] = [$c->index(), $form->fields($c)];
            }
            $out[] = [
                'tag' => $form->node()->index(),
                'action' => $form->action(),
                'method' => $form->method(),
                'enctype' => $form->enctype(),
                'controls' => $controls,
                'fields' => $form->fields(),
                'fieldsBySubmitter' => $bySubmitter,
            ];
        }
        return $out;
    }

    /** @return list<array{int, int}> */
    private static function formOf(HtmlDocument $doc): array
    {
        $out = [];
        foreach ($doc as $i => $n) {
            $form = $n->form();
            if ($form instanceof HtmlForm) {
                $out[] = [$i, $form->node()->index()];
            }
        }
        return $out;
    }
}
