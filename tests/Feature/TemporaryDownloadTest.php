<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Noerd\Resources\Download;
use Noerd\Services\TemporaryDownloadService;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    $this->temporaryDownloadService = app(TemporaryDownloadService::class);
    File::deleteDirectory($this->temporaryDownloadService->directory());
});

afterEach(fn() => File::deleteDirectory($this->temporaryDownloadService->directory()));

it('serves the file under its name to whoever holds the link, for an hour', function (): void {
    $kept = $this->temporaryDownloadService->keep(Download::of('Zz Größe.txt', 'content'));

    expect($kept)->toMatchArray(['name' => 'Zz Größe.txt', 'size' => 7]);

    $response = $this->get($kept['url'])->assertOk();
    expect($response->streamedContent())->toBe('content')
        ->and($response->headers->get('Content-Disposition'))->toStartWith('attachment');

    $this->get(preg_replace('/signature=[^&]+/', 'signature=zz', $kept['url']))->assertForbidden();

    $this->travel(TemporaryDownloadService::LIFETIME_MINUTES + 1)->minutes();
    $this->get($kept['url'])->assertForbidden();
});

it('finds nothing but the files it keeps', function (string $id): void {
    File::ensureDirectoryExists($this->temporaryDownloadService->directory());
    File::put($this->temporaryDownloadService->directory() . '/' . str_repeat('a', 40), 'without a name');

    expect($this->temporaryDownloadService->find($id))->toBeNull();
})->with([
    'a path' => ['../../../.env'],
    'no id' => ['unknown'],
    'a file without a name' => [str_repeat('a', 40)],
    'an unknown id' => [str_repeat('b', 40)],
]);

it('prunes only the files whose link has expired', function (): void {
    $old = $this->temporaryDownloadService->keep(Download::of('old.txt', 'old'));
    $fresh = $this->temporaryDownloadService->keep(Download::of('fresh.txt', 'fresh'));
    $path = fn(array $kept): string => $this->temporaryDownloadService->directory() . '/' . basename(parse_url($kept['url'], PHP_URL_PATH));

    foreach ([$path($old), $path($old) . '.json'] as $file) {
        touch($file, now()->subMinutes(TemporaryDownloadService::LIFETIME_MINUTES + 1)->getTimestamp());
    }

    expect($this->temporaryDownloadService->prune())->toBe(2)
        ->and(File::exists($path($old)))->toBeFalse()
        ->and(File::exists($path($fresh)))->toBeTrue();
});

it('shows only a file that runs nothing in the browser and saves every other one', function (string $name, ?string $mime, string $disposition): void {
    $response = Download::of($name, 'content', $mime)->inline()->response();

    expect($response->headers->get('Content-Disposition'))->toStartWith($disposition)
        ->and($response->headers->get('X-Content-Type-Options'))->toBe('nosniff');
})->with([
    'a PDF' => ['Zz.pdf', null, 'inline'],
    'a picture' => ['Zz.png', null, 'inline'],
    'a text with a charset' => ['Zz.txt', 'text/plain; charset=UTF-8', 'inline'],
    'a page' => ['Zz.html', 'text/html', 'attachment'],
    'a drawing' => ['Zz.svg', 'image/svg+xml', 'attachment'],
    'a script' => ['Zz.js', null, 'attachment'],
]);

it('hands out the text of a small text file only', function (string $contents, string $mime, ?string $text): void {
    expect(Download::of('zz', $contents, $mime)->text(maxBytes: 10))->toBe($text);
})->with([
    'a text' => ['a;b', 'text/csv', 'a;b'],
    'JSON' => ['{"a":1}', 'application/json', '{"a":1}'],
    'a PDF' => ['%PDF-1.4', 'application/pdf', null],
    'more than allowed' => ['01234567890', 'text/plain', null],
    'no UTF-8' => ["\xFF\xFE", 'text/plain', null],
]);
