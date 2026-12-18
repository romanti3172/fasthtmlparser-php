<?php

declare(strict_types=1);

namespace Z3l\FastHtmlParser;

/**
 * Where on the page a StructuredItem was written.
 *
 * Every source gives its items in one form, that of JSON-LD (see StructuredItem::$value), so code that reads them does
 * not depend on the source. This version reads JSON-LD; microdata and Open Graph come later with calls of their own,
 * and jsonLd() keeps giving JSON-LD only.
 */
enum StructuredDataSource
{
    /** A <script type="application/ld+json"> block. */
    case JsonLd;

    /** Microdata: itemscope, itemtype and itemprop attributes. Not read yet. */
    case Microdata;

    /** Open Graph and the like: <meta property="og:..."> tags. Not read yet. */
    case OpenGraph;
}
