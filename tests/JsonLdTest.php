<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser\Tests;

use PHPUnit\Framework\TestCase;
use Z3l\FastHtmlParser\Html;
use Z3l\FastHtmlParser\HtmlDocument;
use Z3l\FastHtmlParser\JsonNumber;
use Z3l\FastHtmlParser\JsonObject;
use Z3l\FastHtmlParser\StructuredData;
use Z3l\FastHtmlParser\StructuredDataSource;
use Z3l\FastHtmlParser\StructuredItem;

/**
 * jsonLd() and the item model: the blocks of a page as the shops write them, the mistakes in them that are put right,
 * and the getters (JsonLdTests of the .NET version).
 */
final class JsonLdTest extends TestCase
{
    private static function read(string $html, string $url = ''): StructuredData
    {
        return HtmlDocument::parse($html, $url)->jsonLd();
    }

    private static function page(string ...$blocks): string
    {
        $out = '<html><head>';
        foreach ($blocks as $b) {
            $out .= '<script type="application/ld+json">' . $b . '</script>';
        }
        return $out . '</head><body></body></html>';
    }

    /** @param list<StructuredItem> $items @return list<string> */
    private static function firstTypes(array $items): array
    {
        return array_map(static fn (StructuredItem $i): string => $i->types[0], $items);
    }

    // ----- what the shops write -----

    public function testProductWithAnOffer(): void
    {
        $data = self::read(self::page('{"@context":"https://schema.org","@type":"Product","name":"X","offers":{"@type":"Offer","price":"21699","priceCurrency":"RUB"}}'));

        $this->assertCount(1, $data->items);
        $this->assertCount(0, $data->errors);
        $product = $data->items[0];
        $this->assertSame(StructuredDataSource::JsonLd, $product->source);
        $this->assertSame(['Product'], $product->types);
        $this->assertTrue($product->is('Product'));
        $this->assertTrue($product->is('product'));
        $this->assertTrue($product->is('https://schema.org/Product'));
        $this->assertFalse($product->is('Offer'));
        $this->assertSame('X', $product->getString('name'));

        $offer = $product->getItem('offers');
        $this->assertTrue($offer->is('Offer'));
        $this->assertSame('21699', $offer->getDecimal('price'));
        $this->assertSame('21699', $offer->getString('price'));
        $this->assertSame('RUB', $offer->getString('priceCurrency'));
        $this->assertSame($product, $data->find('Product'));
        $this->assertSame('21699', $data->find('Offer')->getDecimal('price'));
    }

    public function testGraphIsOpened(): void
    {
        $data = self::read(self::page(<<<'JSON'
            {"@context":"https://schema.org/","@graph":[{"@type":"BreadcrumbList","itemListElement":[{"@type":"ListItem","position":1,"name":"Главная","item":"https://www.mvideo.ru/"}]},
            {"@type":"Product","name":"Смартфон Apple iPhone 16 128GB Black (без RuStore)","sku":"30074323","brand":{"@type":"Brand","name":"Apple"},
            "offers":{"@type":"Offer","url":"https://www.mvideo.ru/products/30074323","price":69999,"priceCurrency":"RUB","availability":"https://schema.org/InStock"}}]}
            JSON));

        $this->assertSame(['BreadcrumbList', 'Product'], self::firstTypes($data->items));
        $product = $data->find('Product');
        $this->assertSame('Apple', $product->getItem('brand')->getString('name'));
        $this->assertSame('30074323', $product->getString('sku'));
        $this->assertSame('69999', $product->getItem('offers')->getDecimal('price'));
        $this->assertSame('69999', $product->getItem('offers')->getString('price'));
        $this->assertSame('https://schema.org/InStock', $product->getItem('offers')->getString('availability'));
        $this->assertSame('Главная', $data->find('ListItem')->getString('name'));
    }

    public function testArrayAtTheTopAndVariants(): void
    {
        $data = self::read(self::page(<<<'JSON'
            [{"@context":"https://schema.org","@type":"ProductGroup","@id":"https://www.nike.com/t/air-force-1#group","name":"Air Force 1 Low Men's Shoes","productGroupID":"XVPIszaq",
            "hasVariant":[{"@type":"Product","name":"Size 6","size":"6","offers":{"@type":"Offer","price":73.97,"priceCurrency":"USD"}},
            {"@type":"Product","name":"Size 6.5","size":"6.5","offers":{"@type":"Offer","price":"73.97","priceCurrency":"USD","availability":"https://schema.org/OutOfStock"}}]}]
            JSON));

        $this->assertCount(1, $data->items);
        $this->assertSame('https://www.nike.com/t/air-force-1#group', $data->items[0]->id);
        $this->assertFalse($data->items[0]->is('Product'));

        $variants = $data->findAll('Product');
        $this->assertCount(2, $variants);
        $this->assertSame(['6', '6.5'], array_map(static fn ($v) => $v->getString('size'), $variants));
        $this->assertSame('73.97', $variants[0]->getItem('offers')->getDecimal('price'));
        $this->assertSame('73.97', $variants[1]->getItem('offers')->getDecimal('price'));
        $this->assertCount(2, $data->items[0]->getItems('hasVariant'));
        $this->assertSame($data->items[0], $data->findById('https://www.nike.com/t/air-force-1#group'));
    }

    public function testTrailingCommaAfterTheBlock(): void
    {
        $data = self::read(<<<'HTML'
            <script type="application/ld+json">
            {"@context":"https://schema.org","@type":"BreadcrumbList","itemListElement":[
            {"@type":"ListItem","position":1,"item":{"@id":"https://kaspi.kz/shop/","name":"Kaspi Магазин"}},
            {"@type":"ListItem","position":2,"item":{"@id":"https://kaspi.kz/shop/c/smartphones%20and%20gadgets","name":"Телефоны и гаджеты"}},
            {"@type":"ListItem","position":3,"item":{"@id":"https://kaspi.kz/shop/c/smartphones","name":"Смартфоны"}}]},
            </script>
            HTML);

        $this->assertCount(0, $data->errors);
        $crumbs = $data->find('BreadcrumbList')->getItems('itemListElement');
        // "item" has a name of its own: a crumb, not a reference to follow
        $this->assertSame(['Kaspi Магазин', 'Телефоны и гаджеты', 'Смартфоны'], array_map(static fn ($c) => $c->getItem('item')->getString('name'), $crumbs));
        $this->assertSame(['1', '2', '3'], array_map(static fn ($c) => $c->getString('position'), $crumbs));
        $this->assertSame('https://kaspi.kz/shop/c/smartphones', $crumbs[2]->getUrl('item'));
    }

    public function testRelativeAddressesAreMadeAbsolute(): void
    {
        $block = <<<'JSON'
            {"@context":"https://schema.org","@type":"BreadcrumbList","itemListElement":[
            {"@type":"ListItem","position":1,"name":"Главная","item":"/"},
            {"@type":"ListItem","position":2,"name":"Электроника","item":"/c/el"},
            {"@type":"ListItem","position":3,"item":{"@id":"/c/phones","name":"Смартфоны"}}]}
            JSON;
        $crumbs = self::read(self::page($block), 'https://shop.example.com/p/iphone-16')->find('BreadcrumbList')->getItems('itemListElement');
        $this->assertSame(['https://shop.example.com/', 'https://shop.example.com/c/el', 'https://shop.example.com/c/phones'],
            array_map(static fn ($c) => $c->getUrl('item'), $crumbs));

        // without the address of the page they stay as written
        $crumbs = self::read(self::page($block))->find('BreadcrumbList')->getItems('itemListElement');
        $this->assertSame('/c/el', $crumbs[1]->getUrl('item'));
    }

    public function testAddressesAsSystemUriMakesThem(): void
    {
        $item = self::read(self::page(<<<'JSON'
            {"@type":"Thing","a":"Сметана 15%, 250 г","b":"A\\B\\x","c":"//cdn.example.com/1.jpg","d":"https:x","e":"mailto:a@b.c","f":"x#a#b","g":"%2e%2e/up"}
            JSON), 'https://example.com/catalog/page.html')->items[0];

        $this->assertSame('https://example.com/catalog/Сметана 15%25, 250 г', $item->getUrl('a'));
        $this->assertSame('https://example.com/catalog/A/B/x', $item->getUrl('b'));
        $this->assertSame('https://cdn.example.com/1.jpg', $item->getUrl('c'));
        $this->assertSame('https://example.com/catalog/x', $item->getUrl('d'));
        $this->assertSame('mailto:a@b.c', $item->getUrl('e'));
        $this->assertSame('https://example.com/catalog/x#a#b', $item->getUrl('f'));
        $this->assertSame('https://example.com/up', $item->getUrl('g'));
    }

    public function testImagesAsStringsArraysAndObjects(): void
    {
        $product = self::read(self::page(<<<'JSON'
            {"@type":"Product","name":"x",
             "image":["/i/1.jpg",{"@type":"ImageObject","url":"https://cdn.example.com/2.jpg"},{"@type":"ImageObject","contentUrl":"3.jpg"}],
             "logo":{"@type":"ImageObject","url":"/logo.png"}}
            JSON), 'https://example.com/p/1')->items[0];

        $this->assertSame('https://example.com/i/1.jpg', $product->getUrl('image'));
        $this->assertSame(['https://example.com/i/1.jpg', 'https://cdn.example.com/2.jpg', 'https://example.com/p/3.jpg'], $product->getUrls('image'));
        $this->assertSame('https://example.com/logo.png', $product->getUrl('logo'));
        $this->assertNull($product->getUrl('video'));
        $this->assertSame([], $product->getUrls('video'));
    }

    public function testHtmlEntitiesInStringsAreDecoded(): void
    {
        $product = self::read(self::page('{"@type":"Product","name":"Сметана 15%, 250&nbsp;г","brand":"Tom &amp; Jerry","description":"AT&T  "}'))->items[0];

        $this->assertSame("Сметана 15%, 250\u{A0}г", $product->getString('name'));
        $this->assertSame('Tom & Jerry', $product->getString('brand'));
        $this->assertSame('AT&T', $product->getString('description'));
        // the value itself is as the page wrote it
        $this->assertSame('Tom &amp; Jerry', $product->value->get('brand'));
    }

    public function testReferencesByIdAreFollowed(): void
    {
        $data = self::read(self::page(<<<'JSON'
            {"@context":"https://schema.org","@graph":[
             {"@type":"WebPage","@id":"https://example.com/p/#webpage","name":"Page","breadcrumb":{"@id":"https://example.com/p/#breadcrumb"},"isPartOf":{"@id":"https://example.com/#website"}},
             {"@type":"BreadcrumbList","@id":"https://example.com/p/#breadcrumb","itemListElement":[{"@type":"ListItem","position":1,"name":"Home"}]},
             {"@type":"WebSite","@id":"https://example.com/#website","name":"Example","publisher":{"@id":"https://example.com/#org"}},
             {"@type":"Organization","@id":"https://example.com/#org","name":"Example Inc.","logo":{"@type":"ImageObject","@id":"https://example.com/#logo","url":"https://example.com/logo.png"}}]}
            JSON));

        $page = $data->find('WebPage');
        $this->assertSame($data->find('BreadcrumbList'), $page->getItem('breadcrumb'));
        $this->assertSame('Example Inc.', $page->getItem('isPartOf')->getItem('publisher')->getString('name'));
        // an id that is nowhere on the page: the reference itself
        $missing = self::read(self::page('{"@type":"WebPage","breadcrumb":{"@id":"#none"}}'))->items[0]->getItem('breadcrumb');
        $this->assertSame('#none', $missing->id);
        $this->assertSame([], $missing->types);
        // nested items are found by id too; references are not items
        $this->assertSame('https://example.com/logo.png', $data->findById('https://example.com/#logo')->getUrl('url'));
        $this->assertTrue($data->findById('https://example.com/p/#breadcrumb')->is('BreadcrumbList'));
        $this->assertNull($data->findById('#none'));
    }

    public function testGetUrlOfAReferenceIsTheAddressOfTheItem(): void
    {
        $data = self::read(self::page(<<<'JSON'
            {"@context":"https://schema.org","@graph":[
             {"@type":"Article","@id":"https://example.com/p/#article","image":{"@id":"https://example.com/p/#primaryimage"},"thumbnailUrl":"https://example.com/t.jpg"},
             {"@type":"ImageObject","@id":"https://example.com/p/#primaryimage","url":"https://example.com/photo.jpg","contentUrl":"https://example.com/photo.jpg"}]}
            JSON));

        $article = $data->find('Article');
        $this->assertSame('https://example.com/photo.jpg', $article->getUrl('image'));
        $this->assertSame(['https://example.com/photo.jpg'], $article->getUrls('image'));
        // an id that is nowhere on the page: the id itself, as before
        $this->assertSame('https://example.com/#none', self::read(self::page('{"@type":"Article","image":{"@id":"https://example.com/#none"}}'))->items[0]->getUrl('image'));
    }

    public function testBlocksOfThePageInOrderWithPositions(): void
    {
        $first = '<script type="application/ld+json">{"@type":"Organization","name":"A"}</script>';
        $second = '<script type="application/ld+json">[{"@type":"WebSite"},{"@type":"Product","name":"B"}]</script>';
        $html = '<html><head><title>t</title>' . $first . '<script>var x = {"@type":"Product"};</script>'
            . '<script type="application/json">{"@type":"Product"}</script></head><body><p>text</p>' . $second . '</body></html>';

        $data = self::read($html);
        $this->assertSame(['Organization', 'WebSite', 'Product'], self::firstTypes($data->items));
        $this->assertSame(strpos($html, $first), $data->items[0]->position);
        $this->assertSame(strpos($html, $second), $data->items[1]->position);
        $this->assertSame($data->items[1]->position, $data->items[2]->position);
    }

    public function testTypeAttributeVariants(): void
    {
        foreach (['application/ld+json', 'APPLICATION/LD+JSON', ' application/ld+json ', 'application/ld+json; charset=utf-8'] as $type) {
            $this->assertCount(1, self::read("<script type=\"$type\">{\"@type\":\"Thing\"}</script>")->items, $type);
        }
        foreach (['application/json', 'text/javascript', 'application/ld+json2', ''] as $type) {
            $this->assertCount(0, self::read("<script type=\"$type\">{\"@type\":\"Thing\"}</script>")->items, $type);
        }
        $this->assertCount(0, self::read('<script>{"@type":"Thing"}</script>')->items);
    }

    public function testTypes(): void
    {
        $item = self::read(self::page('{"@type":["http://schema.org/Product","schema:Thing","https://example.com/vocab/Widget",""," "]}'))->items[0];
        $this->assertSame(['Product', 'Thing', 'https://example.com/vocab/Widget'], $item->types);
        $this->assertTrue($item->is('thing'));
        $this->assertSame('Product, Thing, https://example.com/vocab/Widget', (string) $item);

        $untyped = self::read(self::page('{"name":"no type"}'))->items[0];
        $this->assertSame([], $untyped->types);
        $this->assertSame('no type', $untyped->getString('name'));

        // findAll compares the whole type
        $data = self::read(self::page('{"@type":"NewsArticle","author":{"@type":"Person","name":"A"}}'));
        $this->assertNull($data->find('Article'));
        $this->assertSame('A', $data->find('person')->getString('name'));
    }

    public function testContextOnlyIsNoItem(): void
    {
        $data = self::read(self::page('{"@context":"https://schema.org"}', '{"@context":"https://schema.org","@graph":[]}', '[]', '{}', '42', '"text"'));
        $this->assertCount(0, $data->items);
        $this->assertCount(0, $data->errors);
        $this->assertCount(0, self::read('<script type="application/ld+json"></script><script type="application/ld+json">  </script>')->items);
    }

    public function testGraphRootWithATypeOfItsOwnIsAnItemToo(): void
    {
        $data = self::read(self::page('{"@type":"WebPage","name":"page","@graph":[{"@type":"Product","name":"p"}]}'));
        $this->assertSame(['WebPage', 'Product'], self::firstTypes($data->items));
        $this->assertCount(1, $data->findAll('Product'), 'the graph is not walked twice');
    }

    // ----- mistakes put right -----

    public function testRawLineBreaksAndTabsInStrings(): void
    {
        $data = self::read(self::page("{\"@type\":\"Product\",\"name\":\"Line one\nline two\",\"description\":\"a\tb\r\nc\u{1}\"}"));
        $this->assertCount(0, $data->errors);
        $this->assertSame("Line one\nline two", $data->items[0]->getString('name'));
        $this->assertSame("a\tb\r\nc\u{1}", $data->items[0]->getString('description'));
    }

    public function testBadEscapesInStrings(): void
    {
        $item = self::read(self::page('{"@type":"Product","name":"Men\\\'s shoes","sku":"A\\B\\x","ok":"A\\"\\\\\\/","half":"\\u12"}'))->items[0];
        $this->assertSame("Men's shoes", $item->getString('name'));
        $this->assertSame('A\\B\\x', $item->getString('sku'));
        $this->assertSame('A"\\/', $item->getString('ok'));
        $this->assertSame('\\u12', $item->getString('half'));
    }

    public function testWrappersCommentsAndTrailingCommas(): void
    {
        foreach ([
            '<![CDATA[{"@type":"Thing","name":"a"}]]>',
            "//<![CDATA[\n{\"@type\":\"Thing\",\"name\":\"a\"}\n//]]>",
            '<!--{"@type":"Thing","name":"a"}-->',
            '{"@type":"Thing","name":"a"};',
            ' {"@type":"Thing","name":"a",} ; ',
            "/* made by a plugin */ {\"@type\":\"Thing\", // a comment\n  \"name\":\"a\"}",
            '[{"@type":"Thing","name":"a"},]',
        ] as $block) {
            $data = self::read(self::page($block));
            $this->assertCount(0, $data->errors, $block);
            $this->assertCount(1, $data->items, $block);
            $this->assertSame('a', $data->items[0]->getString('name'), $block);
        }
    }

    public function testSeveralObjectsInOneBlock(): void
    {
        foreach ([
            '{"@type":"Organization"}{"@type":"Product"}',
            '{"@type":"Organization"} {"@type":"Product"}',
            '{"@type":"Organization"},{"@type":"Product"}',
            "{\"@type\":\"Organization\",\"name\":\"a\nb\"},\n{\"@type\":\"Product\"}",
        ] as $block) {
            $data = self::read(self::page($block));
            $this->assertCount(0, $data->errors, $block);
            $this->assertSame(['Organization', 'Product'], self::firstTypes($data->items), $block);
        }
    }

    public function testBlockEscapedAsHtml(): void
    {
        $data = self::read(self::page('{&quot;@type&quot;:&quot;Product&quot;,&quot;name&quot;:&quot;Tom &amp;amp; Jerry&quot;}', '{&#34;@type&#34;:&#34;Thing&#34;}'));
        $this->assertCount(0, $data->errors);
        $this->assertSame('Tom & Jerry', $data->find('Product')->getString('name'));
        $this->assertNotNull($data->find('Thing'));

        // mangled beyond that (seen on a page of the Telegraph): an error
        $this->assertCount(1, self::read(self::page('{ & #34;@type&# 34;: & #34;Thing&# 34;}'))->errors);
    }

    public function testBrokenBlockIsAnErrorAndTheOthersAreRead(): void
    {
        $html = self::page('{"@type":"Organization","name":"A"}', '{"@type":"Product","name":"B" "price":1}', 'undefined', '{"@type":"Thing"}');
        $data = self::read($html);

        $this->assertSame(['Organization', 'Thing'], self::firstTypes($data->items));
        $this->assertCount(2, $data->errors);
        foreach ($data->errors as $e) {
            $this->assertSame(StructuredDataSource::JsonLd, $e->source);
            $this->assertNotSame('', $e->message);
        }
        $scripts = [];
        for ($i = strpos($html, '<script'); $i !== false; $i = strpos($html, '<script', $i + 1)) {
            $scripts[] = $i;
        }
        $this->assertSame([$scripts[1], $scripts[2]], array_map(static fn ($e) => $e->position, $data->errors));
        $this->assertStringStartsWith('JsonLd at ', (string) $data->errors[0]);

        // what was read before the mistake is kept
        $data = self::read(self::page('{"@type":"Organization"}{"@type":"Product" "name":"x"}'));
        $this->assertSame(['Organization'], self::firstTypes($data->items));
        $this->assertCount(1, $data->errors);
    }

    public function testHostileBlocksDoNotThrowOrHang(): void
    {
        $start = microtime(true);
        $blocks = [
            str_repeat('[', 100_000),
            str_repeat('{"a":', 70) . '1' . str_repeat('}', 70),
            '{"a":"' . str_repeat('\\', 99_999) . '"}',
            '"' . str_repeat('x', 1_000_000),
            str_repeat('{', 50_000) . str_repeat('}', 50_000),
            str_repeat('[', 7) . '{"@type":"Deep"}' . str_repeat(']', 7),
        ];
        $data = self::read(self::page(...$blocks));
        $this->assertLessThan(10, microtime(true) - $start);
        $this->assertSame(['Deep'], self::firstTypes($data->items));
        $this->assertCount(5, $data->errors);

        // deep but legal: found within the limits, not walked past them
        $deep = self::read(self::page(str_repeat('{"a":', 60) . '{"@type":"Thing"}' . str_repeat('}', 60)));
        $this->assertCount(0, $deep->errors);
        $this->assertCount(1, $deep->findAll('Thing'));
    }

    // ----- values -----

    public function testStringsFromAnyValue(): void
    {
        $item = self::read(self::page(<<<'JSON'
            {"@type":"Thing","s":"  a  ","n":1.50,"t":true,"f":false,"z":null,"e":"","w":"   ","arr":["", "first", "second"],
             "nums":[1, "2", null, {"@value":"3"}, {"x":1}, [4]],"v":{"@value":"value","@language":"ru"},"o":{"name":"x"}}
            JSON))->items[0];

        $this->assertSame('a', $item->getString('s'));
        $this->assertSame('1.50', $item->getString('n'));
        $this->assertSame('true', $item->getString('t'));
        $this->assertSame('false', $item->getString('f'));
        $this->assertNull($item->getString('z'));
        $this->assertNull($item->getString('e'));
        $this->assertNull($item->getString('w'));
        $this->assertSame('first', $item->getString('arr'));
        $this->assertSame(['first', 'second'], $item->getStrings('arr'));
        $this->assertSame(['1', '2', '3', '4'], $item->getStrings('nums'));
        $this->assertSame(['a'], $item->getStrings('s'));
        $this->assertSame([], $item->getStrings('missing'));
        $this->assertSame('value', $item->getString('v'));
        $this->assertNull($item->getString('o'));
        $this->assertNull($item->getString('missing'));
        $this->assertTrue($item->has('z'));
        $this->assertFalse($item->has('missing'));
        $this->assertCount(0, $item->getItems('s'));
        $this->assertCount(1, $item->getItems('o'));
        $this->assertCount(2, $item->getItems('nums'));
        $this->assertNull($item->getItem('missing'));
    }

    public function testNumbers(): void
    {
        $item = self::read(self::page(<<<'JSON'
            {"@type":"Offer","a":2599000,"b":"86.99","c":"1 990","d":"1 990,50","e":"1,990.50","f":"1.990,50","g":"1,990","h":"12,5",
             "i":"1,000,000","j":"1.000.000","k":"-5","l":"$86.99","m":"","n":"abc","o":["", "7"],"p":{"@value":"8.5"},"q":true,"r":"1'990","s":"+3","t":1e3,"u":"0.0"}
            JSON))->items[0];

        $this->assertSame('2599000', $item->getDecimal('a'));
        $this->assertSame('86.99', $item->getDecimal('b'));
        $this->assertSame('1990', $item->getDecimal('c'));
        $this->assertSame('1990.50', $item->getDecimal('d'));
        $this->assertSame('1990.50', $item->getDecimal('e'));
        $this->assertSame('1990.50', $item->getDecimal('f'));
        $this->assertSame('1990', $item->getDecimal('g'));
        $this->assertSame('12.5', $item->getDecimal('h'));
        $this->assertSame('1000000', $item->getDecimal('i'));
        $this->assertSame('1000000', $item->getDecimal('j'));
        $this->assertSame('-5', $item->getDecimal('k'));
        $this->assertNull($item->getDecimal('l'));
        $this->assertNull($item->getDecimal('m'));
        $this->assertNull($item->getDecimal('n'));
        $this->assertSame('7', $item->getDecimal('o'));
        $this->assertSame('8.5', $item->getDecimal('p'));
        $this->assertNull($item->getDecimal('q'));
        $this->assertSame('1990', $item->getDecimal('r'));
        $this->assertSame('3', $item->getDecimal('s'));
        $this->assertSame('1000', $item->getDecimal('t'));
        $this->assertSame('0.0', $item->getDecimal('u'));
        $this->assertNull($item->getDecimal('missing'));
    }

    /**
     * decimal as .NET has it: 28 places at most, 96 bits, half to even on the last digit; a JSON number counts its 30th
     * digit as a digit past the end when it rounds (Utf8Parser), a string does not (decimal.TryParse). Checked in .NET.
     */
    public function testDecimalLimits(): void
    {
        $item = self::read(self::page(<<<'JSON'
            {"@type":"T","a":79228162514264337593543950335,"b":79228162514264337593543950336,"c":0.1234567890123456789012345678901,"d":1e-40,
             "e":1e28,"f":1e29,"g":-0.00,"h":"0012.3400","i":1.00000000000000000000000000005,"j":1.00000000000000000000000000015,"k":"99999999999999999999999999999",
             "l":"1.00000000000000000000000000005"}
            JSON))->items[0];

        $this->assertSame('79228162514264337593543950335', $item->getDecimal('a'));
        $this->assertNull($item->getDecimal('b'));
        $this->assertSame('0.1234567890123456789012345679', $item->getDecimal('c'));
        $this->assertSame('0.0000000000000000000000000000', $item->getDecimal('d'));
        $this->assertSame('10000000000000000000000000000', $item->getDecimal('e'));
        $this->assertNull($item->getDecimal('f'));
        $this->assertSame('0.00', $item->getDecimal('g'));
        $this->assertSame('12.3400', $item->getDecimal('h'));
        $this->assertSame('1.0000000000000000000000000001', $item->getDecimal('i'));
        $this->assertSame('1.0000000000000000000000000002', $item->getDecimal('j'));
        $this->assertNull($item->getDecimal('k'));
        $this->assertSame('1.0000000000000000000000000000', $item->getDecimal('l'));
    }

    // ----- the value: JSON as the page wrote it -----

    public function testValueKeepsOrderDuplicatesAndNumberText(): void
    {
        $item = self::read(self::page('{"@type":"T","b":1,"a":2.50,"b":3, "big":123456789012345678901234567890, /* c */ "n":[1e3,-0,null,true],"o":{"x":"é\u00e9\n"}}'))->items[0];
        $value = $item->value;

        $this->assertSame(['@type', 'b', 'a', 'b', 'big', 'n', 'o'], $value->names);
        $this->assertSame('3', (string) $value->get('b'), 'the last of a repeated property');
        $this->assertInstanceOf(JsonNumber::class, $value->get('a'));
        $this->assertSame('2.50', $value->get('a')->text);
        $this->assertSame(2.5, $value->get('a')->value());
        $this->assertSame(1000.0, $value->get('n')[0]->value());
        $this->assertInstanceOf(JsonObject::class, $value->get('o'));
        $this->assertSame('{"@type":"T","b":1,"a":2.50,"b":3,"big":123456789012345678901234567890,"n":[1e3,-0,null,true],"o":{"x":"éé\n"}}', $value->json());
        $this->assertSame(['@type' => 'T', 'b' => 3, 'a' => 2.5, 'big' => 1.2345678901234568E+29, 'n' => [1000.0, 0, null, true], 'o' => ['x' => "éé\n"]], $value->toArray());
        $this->assertCount(7, $value);
        $pairs = [];
        foreach ($value as $name => $v) {
            $pairs[] = $name;
        }
        $this->assertSame($value->names, $pairs);
    }

    // ----- the document and the helpers -----

    public function testEmptyPage(): void
    {
        $data = StructuredData::empty();
        $this->assertSame($data, Html::jsonLd(''));
        $this->assertSame([], $data->items);
        $this->assertSame([], $data->errors);
        $this->assertNull($data->find('Product'));
        $this->assertNull($data->findById('x'));
        $this->assertCount(0, self::read('')->items);
        $this->assertCount(0, self::read('<p>no data</p>')->items);
    }

    public function testHtmlJsonLdIsJsonLdOfTheParsedPage(): void
    {
        $url = 'https://example.com/p/1';
        $html = self::page('{"@type":"Product","name":"X","image":"/1.jpg","offers":{"@type":"Offer","price":"10"}}');

        $data = Html::jsonLd($html, $url);
        $this->assertSame(self::read($html, $url)->items[0]->value->json(), $data->items[0]->value->json());
        $this->assertSame('https://example.com/1.jpg', $data->find('Product')->getUrl('image'));
        $this->assertSame('10', $data->find('Offer')->getDecimal('price'));
    }

    public function testItemsOutliveTheDocument(): void
    {
        $doc = HtmlDocument::parse(self::page('{"@type":"Product","name":"kept"}'));
        $data = $doc->jsonLd();
        unset($doc);
        gc_collect_cycles();
        $this->assertSame('kept', $data->items[0]->getString('name'));
    }

    public function testNonAsciiAndSurrogates(): void
    {
        $item = self::read(self::page("{\"@type\":\"Thing\",\"name\":\"Ёлка 🎄 \\ud83c\\udf84\",\"bad\":\"\xFFx\",\"lone\":\"\\ud800x\"}"))->items[0];
        $this->assertSame('Ёлка 🎄 🎄', $item->getString('name'));
        $this->assertSame("\u{FFFD}x", $item->getString('bad'));
        // .NET throws InvalidOperationException here (an escaped surrogate without its pair); this port gives U+FFFD
        $this->assertSame("\u{FFFD}x", $item->getString('lone'));
    }

    public function testPagesDoNotThrow(): void
    {
        $files = [];
        foreach (["conformance/input", "books", "quotes", "webscraper"] as $dir) {
            $files = [...$files, ...(glob(__DIR__ . "/../testdata/$dir/*.html") ?: [])];
        }
        $this->assertNotEmpty($files);
        foreach ($files as $file) {
            $data = HtmlDocument::parse(file_get_contents($file), 'https://example.com/')->jsonLd();
            foreach ($data->items as $item) {
                $this->assertInstanceOf(JsonObject::class, $item->value, $file);
            }
        }
    }
}
