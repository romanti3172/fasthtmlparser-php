<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Z3l\FastHtmlParser\HtmlDocument;
use Z3l\FastHtmlParser\HtmlForm;

/**
 * The features built on the parser, compared with what z3l.FastHtmlParser (.NET) makes of the same pages
 * (tools/conformance/Features.cs; the format is described in tools/conformance/README.md). Tags are named by their
 * index in document order. Two sets of pages: the parser's conformance pages (testdata/conformance/input, expected in
 * testdata/features/expected-conformance) and the pages made from the .NET feature tests (testdata/features/input,
 * expected in testdata/features/expected). This port has attributes() and forms so far: the other fields of the data
 * (Markdown, Sanitize, JSON-LD, Article) are not read yet.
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
