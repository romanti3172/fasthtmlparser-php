every scraper returns the same records

PHP 8.4.27 (Windows, JIT on); median time per call

Parse a page:

| Page | fasthtmlparser | Dom\HTMLDocument | DOMDocument | DomCrawler | simple_html_dom |
|---|---:|---:|---:|---:|---:|
| quotes, 11 KB | 153 μs | 257 μs | 443 μs | 840 μs | 584 μs |
| laptops, 38 KB | 418 μs | 754 μs | 1.34 ms | 2.61 ms | 2.67 ms |
| books, 51 KB | 560 μs | 765 μs | 1.45 ms | 2.33 ms | 3.26 ms |
| books x10, 510 KB | 4.90 ms | 9.62 ms | 15.46 ms | 26.89 ms | 49.53 ms |
| books without `</li>` `</p>` | 533 μs | 766 μs | 1.48 ms | 2.41 ms | 2.24 ms |

Scrape a page (parse + extract the records):

| Task | Time |
|---|---:|
| books, fasthtmlparser find | 680 μs |
| books, fasthtmlparser CSS | 844 μs |
| books, fasthtmlparser XPath | 944 μs |
| books, Dom\HTMLDocument CSS | 1.08 ms |
| books, Dom\HTMLDocument XPath | 1.20 ms |
| books, DOMDocument + DOMXPath | 2.01 ms |
| books, DomCrawler CSS | 4.57 ms |
| books, DomCrawler XPath | 3.18 ms |
| books, simple_html_dom | 2.86 ms |
| quotes, fasthtmlparser find | 273 μs |
| quotes, fasthtmlparser CSS | 330 μs |
| quotes, Dom\HTMLDocument CSS | 420 μs |
| quotes, DomCrawler CSS | 1.98 ms |
| quotes, simple_html_dom | 965 μs |

HTML → Markdown (fasthtmlparser: parse + markdown(); time, and the memory at the peak of a call):

| Page | fasthtmlparser | league/html-to-markdown | fasthtmlparser memory | league/html-to-markdown memory |
|---|---:|---:|---:|---:|
| quotes, 11 KB | 595 μs | 4.11 ms | 89 KB | 19 KB |
| laptops, 38 KB | 1.31 ms | 12.36 ms | 132 KB | 49 KB |
| books, 51 KB | 1.54 ms | 15.57 ms | 209 KB | 58 KB |
| books x10, 510 KB | 15.92 ms | 39.78 ms | 1.3 MB | 1.4 MB |
| books without `</li>` `</p>` | 1.77 ms | 15.98 ms | 209 KB | 54 KB |

Sanitize untrusted HTML with the default policy (fasthtmlparser: parse + sanitize(); time, and the memory at the peak of a call):

| Page | fasthtmlparser | HTML Purifier | symfony/html-sanitizer | fasthtmlparser memory | HTML Purifier memory | symfony/html-sanitizer memory |
|---|---:|---:|---:|---:|---:|---:|
| comment, 1 KB | 185 μs | 1.02 ms | 397 μs | 16 KB | 56 KB | 1.1 MB |
| quotes, 11 KB | 1.48 ms | 6.79 ms | 3.14 ms | 89 KB | 251 KB | 1.3 MB |
| laptops, 38 KB | 3.49 ms | 16.46 ms | 7.91 ms | 132 KB | 652 KB | 1.6 MB |
| books, 51 KB | 4.80 ms | 23.66 ms | 11.38 ms | 220 KB | 775 KB | 1.6 MB |
| books x10, 510 KB | 50.67 ms | 55.71 ms | 107.10 ms | 1.5 MB | 2.4 MB | 7.1 MB |
| books without `</li>` `</p>` | 5.14 ms | 21.56 ms | 9.03 ms | 220 KB | 743 KB | 1.6 MB |

JSON-LD of a page: HTML → the values of its blocks (fasthtmlparser: parse + jsonLd(); time, and the memory at the peak of a call):

| Page | fasthtmlparser | Dom\HTMLDocument + json_decode | DOMDocument + json_decode | regex + json_decode | fasthtmlparser memory | Dom\HTMLDocument + json_decode memory | DOMDocument + json_decode memory | regex + json_decode memory |
|---|---:|---:|---:|---:|---:|---:|---:|---:|
| jsonld-bbc, 374 KB | 2.54 ms | 4.68 ms | 9.65 ms | 218 μs | 370 KB | 2.6 MB | 4 KB | 5 KB |
| jsonld-engadget, 341 KB | 2.70 ms | 5.13 ms | 9.91 ms | 251 μs | 370 KB | 2.7 MB | 41 KB | 78 KB |
| jsonld-guardian-1, 1.1 MB | 1.77 ms | 7.66 ms | 22.35 ms | 502 μs | 370 KB | 3.8 MB | 4 KB | 6 KB |
| jsonld-nike, 797 KB | 4.56 ms | 8.67 ms | 18.61 ms | 567 μs | 690 KB | 4.1 MB | 83 KB | 103 KB |
| jsonld-nytimes-5, 922 KB | 1.92 ms | 6.53 ms | 16.20 ms | 450 μs | 210 KB | 3.5 MB | 31 KB | 49 KB |
| jsonld-schema-org-context-object, 448 KB | 1.83 ms | 4.20 ms | 9.63 ms | 334 μs | 218 KB | 2.6 MB | 42 KB | 76 KB |
| jsonld-theverge, 207 KB | 887 μs | 2.05 ms | 4.63 ms | 153 μs | 210 KB | 1.9 MB | 23 KB | 39 KB |
| jsonld-wikipedia-2, 1016 KB | 13.37 ms | 27.06 ms | 47.66 ms | 426 μs | 2.5 MB | 10.2 MB | 4 KB | 6 KB |
| jsonld-wikipedia-jsonld, 172 KB | 2.86 ms | 4.58 ms | 8.25 ms | 83 μs | 370 KB | 2.6 MB | 4 KB | 5 KB |

The article of a page (Readability) on the 130 test pages of Mozilla Readability:

| | fasthtmlparser | fivefilters/readability.php | andreskrey/readability.php |
|---|---:|---:|---:|
| articles found | 130 | 130 | 129 |
| text like Readability.js (mean F1 of words) | 0.990 | 0.985 | 0.936 |
| all 130 pages, time | 1541.78 ms | 4674.19 ms | 4717.94 ms |

Time and the memory at the peak of a call (fasthtmlparser: parse + article(); the memory of the libxml / lexbor DOM
the others build is not counted by PHP):

| Page | fasthtmlparser | fivefilters/readability.php | andreskrey/readability.php | fasthtmlparser memory | fivefilters/readability.php memory | andreskrey/readability.php memory |
|---|---:|---:|---:|---:|---:|---:|
| hukumusume, 24 KB | 11.03 ms | 49.23 ms | 30.86 ms | 539 KB | 1.3 MB | 48 KB |
| ietf-1, 63 KB | 14.36 ms | 31.00 ms | 16.93 ms | 893 KB | 1.4 MB | 143 KB |
| medicalnewstoday, 147 KB | 9.25 ms | 43.67 ms | 8.67 ms | 900 KB | 1.8 MB | 151 KB |
| telegraph, 206 KB | 11.50 ms | 30.73 ms | 22.25 ms | 1.5 MB | 2.3 MB | 220 KB |
| wikipedia-4, 286 KB | 44.99 ms | 194.86 ms | 69.61 ms | 3.1 MB | 2.8 MB | 291 KB |
| yahoo-2, 1.6 MB | 22.19 ms | 73.42 ms | 107.11 ms | 2.9 MB | 5.9 MB | 1.6 MB |

isProbablyReadable (parse included), all 130 pages: fasthtmlparser 268.81 ms (121 readable), fivefilters/readability.php 442.59 ms (122 readable)
