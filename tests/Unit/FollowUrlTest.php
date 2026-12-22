<?php

declare(strict_types=1);

use Noerd\Helpers\FollowUrl;
use Noerd\Resources\Answer;
use Noerd\Tests\TestCase;

uses(TestCase::class);

beforeEach(function (): void {
    config()->set('app.url', 'https://noerd.test');
});

it('follows an address of the application as a path', function (string $url, string $path): void {
    expect(FollowUrl::of([new Answer(url: $url)]))->toBe($path);
})->with([
    'a path' => ['/accounting/invoices/7/edit', '/accounting/invoices/7/edit'],
    'an address of the own host' => ['https://noerd.test/crm/accounts/3/edit?tab=2', '/crm/accounts/3/edit?tab=2'],
]);

it('follows no address that leads elsewhere', function (string $url): void {
    expect(FollowUrl::of([new Answer(url: $url)]))->toBeNull();
})->with([
    'another host' => 'https://evil.example/x',
    'another host without a scheme' => '//evil.example/x',
    'another host as a path of the own one' => 'https://noerd.test//evil.example/x',
    'another host behind a tab' => "/\t/evil.example/x",
]);

it('stays where it is without exactly one address', function (): void {
    expect(FollowUrl::of([new Answer('Done')]))->toBeNull()
        ->and(FollowUrl::of([new Answer(url: '/a'), new Answer(url: '/b')]))->toBeNull();
});
