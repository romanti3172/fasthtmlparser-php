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
| Page | fasthtmlparser | HTML Purifier | symfony/html-sanitizer | fasthtmlparser memory | HTML Purifier memory | symfony/html-sanitizer memory |
|---|---:|---:|---:|---:|---:|---:|
| comment, 1 KB | 234 μs | 792 μs | 317 μs | 72 KB | 56 KB | 1.1 MB |
| quotes, 11 KB | 1.41 ms | 5.18 ms | 2.49 ms | 131 KB | 251 KB | 1.3 MB |
| laptops, 38 KB | 3.14 ms | 12.54 ms | 5.74 ms | 165 KB | 652 KB | 1.6 MB |
| books, 51 KB | 4.44 ms | 15.75 ms | 7.50 ms | 257 KB | 775 KB | 1.6 MB |
| books x10, 510 KB | 42.61 ms | 39.86 ms | 73.69 ms | 1.5 MB | 2.4 MB | 7.1 MB |
| books without `</li>` `</p>` | 4.29 ms | 14.58 ms | 6.64 ms | 257 KB | 743 KB | 1.6 MB |

