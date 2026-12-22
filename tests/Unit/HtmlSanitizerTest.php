<?php

declare(strict_types=1);

use Noerd\Helpers\HtmlSanitizer;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('drops a link whose scheme is not allowed', function (string $href): void {
    $html = HtmlSanitizer::sanitize('<a href="' . $href . '">x</a>');

    expect($html)->toBe('<a>x</a>');
})->with([
    'javascript' => ['javascript:alert(1)'],
    'mixed case' => ['JaVaScRiPt:alert(1)'],
    'tab inside the scheme' => ['java&#9;script:alert(1)'],
    'newline inside the scheme' => ['java&#10;script:alert(1)'],
    'leading control character' => ['&#1;javascript:alert(1)'],
    'leading spaces' => ['   javascript:alert(1)'],
    'data' => ['data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg=='],
    'vbscript' => ['vbscript:msgbox(1)'],
    'nothing' => [''],
]);

it('keeps links with an allowed scheme and relative links', function (string $href): void {
    $html = HtmlSanitizer::sanitize('<a href="' . $href . '">x</a>');

    expect($html)->toContain('href="' . $href . '"');
})->with([
    'https' => ['https://example.test/page'],
    'mixed case https' => ['HTTPS://example.test/page'],
    'mailto' => ['mailto:info@example.test'],
    'tel' => ['tel:+4912345'],
    'absolute path' => ['/imprint'],
    'relative path' => ['docs/page.html'],
    'fragment' => ['#section'],
    'query' => ['?page=2'],
]);

it('drops an image source with a disguised scheme', function (): void {
    expect(HtmlSanitizer::sanitize('<img src="java&#9;script:alert(1)" alt="x">'))->toBe('<img alt="x">');
});

it('drops an image only for documents', function (): void {
    $html = '<p>a <img src="https://example.test/x.png"></p>';

    expect(HtmlSanitizer::sanitize($html))->toContain('<img')
        ->and(HtmlSanitizer::sanitizeForDocument($html))->not->toContain('<img');
});

it('keeps the allowed markup, unwraps unknown elements and drops what runs', function (string $html, string $expected): void {
    expect(HtmlSanitizer::sanitize($html))->toBe($expected);
})->with([
    'script' => ['<p>a<script>alert(1)</script></p>', '<p>a</p>'],
    'form' => ['<form><input value="x"><p>a</p></form><p>b</p>', '<p>b</p>'],
    'svg' => ['<svg onload="x()"><p>a</p></svg>b', 'b'],
    'unknown element' => ['<section><p>a <font color="red">b</font></p></section>', '<p>a b</p>'],
    'script in an unknown element' => ['<section><script>x()</script>a</section>', 'a'],
    'comment' => ['<p>a<!-- b --></p>', '<p>a</p>'],
    'event handler and style' => ['<p onclick="x()" style="color:red" class="b">a</p>', '<p>a</p>'],
    'start of a list' => ['<ol start="3" type="a"><li>a</li></ol>', '<ol start="3"><li>a</li></ol>'],
    'new tab' => ['<a href="/x" target="_blank">a</a>', '<a href="/x" target="_blank" rel="noopener noreferrer">a</a>'],
    'umlauts' => ['<p>Größe</p>', '<p>Größe</p>'],
    'blank' => ['  ', ''],
]);
