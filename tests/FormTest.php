<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Z3l\FastHtmlParser\HtmlDocument;
use Z3l\FastHtmlParser\HtmlForm;
use Z3l\FastHtmlParser\Query;
use Z3l\FastHtmlParser\Tag;
use Z3l\FastHtmlParser\TagAttribute;

/** The cases of the .NET FormTests and of the attributes() tests of CoreApiTests. */
final class FormTest extends TestCase
{
    /** @param list<array{string, string}> $fields */
    private static function show(array $fields): string
    {
        return implode(' ', array_map(static fn (array $f): string => $f[0] . '=' . $f[1], $fields));
    }

    private static function fieldsOf(string $html): string
    {
        return self::show(HtmlDocument::parse($html)->findByName(Tag::Form)->form()->fields());
    }

    public function testAttributesAllInSourceOrder(): void
    {
        $doc = HtmlDocument::parse(<<<'HTML'
            <A HREF="/x?a=1&amp;b=2" Data-Id=5 title='It&#39;s' disabled ID=1 id=2 empty="">x</A>
            HTML);
        $attributes = $doc->findByName(Tag::A)->attributes();

        $this->assertSame(['href', 'data-id', 'title', 'disabled', 'id', 'empty'], array_map(static fn (TagAttribute $a) => $a->name, $attributes));
        $this->assertSame(['/x?a=1&b=2', '5', "It's", '', '1', ''], array_map(static fn (TagAttribute $a) => $a->value, $attributes));
        $this->assertSame('/x?a=1&amp;b=2', $attributes[0]->body());
        $this->assertFalse($attributes[3]->hasValue());
        $this->assertTrue($attributes[5]->hasValue());
        $this->assertSame('data-id="5" disabled', $attributes[1] . ' ' . $attributes[3]);

        ['name' => $name, 'value' => $value] = get_object_vars($attributes[1]);
        $this->assertSame('data-id=5', "$name=$value");
    }

    public function testAttributesEmptyForNonElements(): void
    {
        $doc = HtmlDocument::parse('<!DOCTYPE html><!-- <b id=1> --><p>x</p>');
        $this->assertSame([], $doc->findByName(Tag::Doctype)->attributes());
        $this->assertSame([], $doc->findByName(Tag::Comment)->attributes());
        $this->assertSame([], $doc->findByName(Tag::P)->attributes());
    }

    public function testAttributesUnicodeNames(): void
    {
        // lowered char by char as .NET ToLowerInvariant (U+0130 kept); duplicates compared as OrdinalIgnoreCase,
        // which does not fold U+017F and U+0131 to ASCII (checked against .NET)
        $attributes = HtmlDocument::parse("<p DATA-\u{C4}=1 \u{17F}rc=2 data-\u{E4}=3 \u{131}d=4 \u{130}X=5 \u{212A}y=6 src=7>x</p>")
            ->findByName(Tag::P)->attributes();
        $names = array_map(static fn (TagAttribute $a) => $a->name, $attributes);
        if (!extension_loaded('mbstring')) {
            $this->assertSame(["data-\u{C4}", "\u{17F}rc", "data-\u{E4}", "\u{131}d", "\u{130}x", "\u{212A}y", 'src'], $names);
            return;
        }
        $this->assertSame(["data-\u{E4}", "\u{17F}rc", "\u{131}d", "\u{130}x", 'ky', 'src'], $names);
    }

    public function testFormActionMethodEnctype(): void
    {
        $doc = HtmlDocument::parse(<<<'HTML'
            <form id="f" action="/login?next=%2F&amp;x=1" method="POST"><input name="a" value="1"></form>
            <form><input name="b"></form>
            HTML, 'https://example.com/account/page');

        $forms = $doc->forms();
        $this->assertCount(2, $forms);

        $this->assertSame('https://example.com/login?next=%2F&x=1', $forms[0]->action());
        $this->assertSame('post', $forms[0]->method());
        $this->assertSame('application/x-www-form-urlencoded', $forms[0]->enctype());
        $this->assertSame('POST https://example.com/login?next=%2F&x=1', (string) $forms[0]);

        $this->assertSame('https://example.com/account/page', $forms[1]->action());
        $this->assertSame('get', $forms[1]->method());

        // a control gives its form
        $this->assertSame($forms[0]->node(), $doc->findByName(Tag::Input)->form()->node());
        $this->assertNull($doc->findByName(Tag::Body)?->form());
        $this->assertSame($forms[1]->node(), $forms[1]->node()->form()->node());

        // the forms inside a tag
        $this->assertCount(2, HtmlDocument::parse('<body><form></form><div><form></form></div></body>')->findByName(Tag::Body)->forms());
        $this->assertSame([], $forms[0]->node()->forms());
    }

    public function testMethodAndEnctypeAreTrimmedAndLowered(): void
    {
        $form = HtmlDocument::parse('<form method=" Dialog " enctype="MULTIPART/form-data&#xA0;"></form>')->forms()[0];
        $this->assertSame('dialog', $form->method());
        $this->assertSame('multipart/form-data', $form->enctype());
        $this->assertSame('text/plain', HtmlDocument::parse('<form enctype="text/plain">')->forms()[0]->enctype());
        $this->assertSame('get', HtmlDocument::parse('<form method="put">')->forms()[0]->method());
    }

    public function testFieldsAspNetPostback(): void
    {
        $doc = HtmlDocument::parse(<<<'HTML'
            <form method="post" action="./Default.aspx" id="form1">
              <input type="hidden" name="__VIEWSTATE" id="__VIEWSTATE" value="/wEPDwUK&#43;LTk=" />
              <input type="hidden" name="__EVENTVALIDATION" value="abc" />
              <input type="text" name="txtSearch" value="phone" />
              <input type="submit" name="btnSearch" value="Search" />
              <input type="submit" name="btnClear" value="Clear" />
            </form>
            HTML, 'https://example.com/app/Default.aspx');

        $form = $doc->findByName(Tag::Form)->form();
        $this->assertSame('https://example.com/app/Default.aspx', $form->action());
        $this->assertSame('__VIEWSTATE=/wEPDwUK+LTk= __EVENTVALIDATION=abc txtSearch=phone', self::show($form->fields()));

        $button = $doc->find(Query::by(Tag::Input)->attr('name', 'btnSearch'));
        $fields = $form->fields($button);
        $this->assertSame('__VIEWSTATE=/wEPDwUK+LTk= __EVENTVALIDATION=abc txtSearch=phone btnSearch=Search', self::show($fields));
        $this->assertSame('__VIEWSTATE=%2FwEPDwUK%2BLTk%3D&__EVENTVALIDATION=abc&txtSearch=phone&btnSearch=Search', HtmlForm::encode($fields));
    }

    public function testFieldsRules(): void
    {
        $doc = HtmlDocument::parse(<<<'HTML'
            <form id="f">
              <input name="noValue"><input value="no name"><input name="off" disabled value="x">
              <input type="checkbox" name="c1" checked><input type="checkbox" name="c2" value="yes" checked>
              <input type="checkbox" name="c3" value="no">
              <input type="radio" name="r" value="1" checked><input type="radio" name="r" value="2" checked>
              <select name="s1"><option disabled>a<option value="b">B</select>
              <select name="s2"><option>a<option selected>  b  c  <option selected>d</select>
              <select name="s3" multiple><option selected>a<option>b<option selected value="c">C</select>
              <select name="s4" size="3"><option>a</select>
              <select name="s5"><optgroup disabled><option selected>a</optgroup></select>
              <textarea name="t">
            line1
            line2 &amp; more</textarea>
              <fieldset disabled><legend><input name="inLegend" value="1"></legend><input name="inFieldset" value="2"></fieldset>
              <input type="file" name="file"><input type="reset" name="reset"><button name="b">B</button>
            </form>
            <input name="outside" value="o" form="f"><input name="other" value="x" form="missing">
            HTML);

        $this->assertSame(
            "noValue= c1=on c2=yes r=2 s1=b s2=d s3=a s3=c t=line1\r\nline2 & more inLegend=1 outside=o",
            self::show($doc->findByName(Tag::Form)->form()->fields()),
        );
        $this->assertNull($doc->find(Query::by(Tag::Input)->attr('name', 'other'))->form());
    }

    public function testFieldsAsTheStandardSays(): void
    {
        // value sanitization: text fields drop line breaks; email and url also trim whitespace
        $this->assertSame('e=a@b.c u=http://x/ t=ab', self::fieldsOf(
            '<form><input type="email" name="e" value="  a@b.c  "><input type="url" name="u" value=" http://x/ "><input name="t" value="a&#10;b"></form>'));

        // line breaks are sent as CR LF in every value, not only in a textarea
        $this->assertSame("h=l1\r\nl2", self::fieldsOf('<form><input type="hidden" name="h" value="l1&#10;l2"></form>'));

        // a control outside the form with form="id" belongs to it
        $this->assertSame('in=1 out=2 ta=x', self::fieldsOf(
            '<form id="f"><input name="in" value="1"></form><input name="out" value="2" form="f"><textarea name="ta" form="f">x</textarea>'));

        // an empty name is left out; so is an <input type=button>, which is never a submitter
        $this->assertSame('n=5', self::fieldsOf(
            '<form><input name="" value="nameless"><input type="button" name="x" value="X"><input name="n" value="5"></form>'));
    }

    /**
     * The snippets the .NET tests check against AngleSharp's form submission: the fields, and the fields with each
     * button, input type=submit and input type=image as the submitter.
     *
     * @return list<array{string, string, list<string>}>
     */
    public static function snippets(): array
    {
        return [
            ['<form method="post"><input name="a" value="1"><input type="hidden" name="h" value="x&amp;y"><input name="sp" value="a b+c"></form>',
                'a=1 h=x&y sp=a b+c', []],
            ['<form method="post"><input type="checkbox" name="c" checked><input type="checkbox" name="c" value="2" checked><input type="checkbox" name="d"></form>',
                'c=on c=2', []],
            ['<form method="post"><input type="radio" name="r" value="1" checked><input type="radio" name="r" value="2"><input type="radio" name="q" value="x" checked><input type="radio" name="q" value="y" checked></form>',
                'r=1 q=y', []],
            ['<form method="post"><select name="s"><option>one<option>two</select><select name="t"><option value="1">x<option value="2" selected>y</select></form>',
                's=one t=2', []],
            ['<form method="post"><select name="m" multiple><option selected>a<option>b<option selected>c</select><select name="e"></select></form>',
                'm=a m=c', []],
            ['<form method="post"><select name="d"><option disabled>a<option>b</select><select name="g"><optgroup label="x" disabled><option>a</optgroup><option>b</select></form>',
                'd=b g=b', []],
            ['<form method="post"><select name="z" size="4"><option>a<option>b</select><select name="w"><option selected disabled>a<option>b</select></form>',
                '', []],
            ["<form method=\"post\"><textarea name=\"t\">  first&lt;b&gt;</textarea><textarea name=\"u\">\nx\r\ny</textarea></form>",
                "t=  first<b> u=x\r\ny", []],
            ['<form method="post"><fieldset disabled><input name="a" value="1"><legend><input name="b" value="2"></legend></fieldset><fieldset><input name="c" disabled value="3"><input name="d" value="4"></fieldset></form>',
                'b=2 d=4', []],
            ['<form method="post"><fieldset disabled><legend>t</legend><legend><input name="second" value="1"></legend></fieldset></form>',
                '', []],
            ['<form method="post"><input name="a" value="1" form="nowhere"><input name="b" value="2"></form>',
                'b=2', []],
            ['<form method="post"><input type="submit" name="s" value="Go"><input type="image" name="i"><input type="file" name="f"><button name="b" value="v">B</button><input type="reset" name="r" value="R"></form>',
                '', ['s=Go', 'i.x=0 i.y=0', 'b=v']],
            ['<form method="post"><input type="weird" name="w" value="v"><input name="ünï" value="значение"><input type="number" name="n" value="5"></form>',
                'w=v ünï=значение n=5', []],
        ];
    }

    /** @param list<string> $bySubmitter */
    #[DataProvider('snippets')]
    public function testFieldsSnippets(string $html, string $fields, array $bySubmitter): void
    {
        $doc = HtmlDocument::parse('<!DOCTYPE html><html><body>' . $html . '</body></html>', 'https://example.com/');
        $form = $doc->findByName(Tag::Form)->form();
        $this->assertSame($fields, self::show($form->fields()));

        $buttons = array_values(array_filter($form->controls(), static fn ($n): bool =>
            $n->name() === 'button' || in_array($n->attr('type'), ['submit', 'image'], true)));
        $this->assertSame($bySubmitter, array_map(static fn ($b): string => self::show($b->form()->fields($b)), $buttons));
    }

    public function testFieldsLoginPage(): void
    {
        $html = file_get_contents(__DIR__ . '/../testdata/quotes/login.html');
        $fields = HtmlDocument::parse($html, 'https://quotes.toscrape.com/login')->findByName(Tag::Form)->form()->fields();

        $this->assertCount(3, $fields);
        $this->assertSame('csrf_token', $fields[0][0]);
        $this->assertGreaterThan(10, strlen($fields[0][1]));
        $this->assertSame([['username', ''], ['password', '']], array_slice($fields, 1));
    }

    public function testEncodeKeepsOrderAndRepeatedNames(): void
    {
        $this->assertSame('b=1&a=x+y&b=2&%C3%BC=%26%3D*-._%7E%0D%0A', HtmlForm::encode([
            ['b', '1'], ['a', 'x y'], ['b', '2'], ['ü', "&=*-._~\r\n"],
        ]));
        $this->assertSame('', HtmlForm::encode([]));
    }

    public function testSelectSizeIsReadAsANumber(): void
    {
        // a drop-down (display size 1) selects its first option when none is selected; a list box does not
        foreach (['' => 'a', '1' => 'a', ' +1 ' => 'a', '0' => 'a', '-2' => 'a', 'x' => 'a', '99999999999' => 'a', '2' => '', '02' => ''] as $size => $sent) {
            $html = '<form><select name="s" size="' . $size . '"><option>a</select></form>';
            $this->assertSame($sent === '' ? '' : "s=$sent", self::fieldsOf($html), "size=\"$size\"");
        }
    }
}
