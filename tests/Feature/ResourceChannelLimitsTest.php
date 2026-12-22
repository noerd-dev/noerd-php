<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Noerd\Models\NoerdUser;
use Noerd\Resources\ResourceChannelLimits;
use Noerd\Resources\ResourceContext;
use Noerd\Tests\TestCase;

uses(TestCase::class);

it('counts the calls of a channel per minute, each person in each tenant alone', function (): void {
    config(['noerd.resources.channels.mcp.rate_limit' => 2]);
    [$ada, $bob] = array_map(fn(int $id): NoerdUser => (new NoerdUser())->forceFill(['id' => $id]), [1, 2]);
    $attempt = fn(NoerdUser $user, int $tenantId, string $channel = ResourceContext::MCP): bool => ResourceChannelLimits::attempt($channel, new ResourceContext($tenantId, $channel, user: $user));

    expect([$attempt($ada, 1), $attempt($ada, 1), $attempt($ada, 1)])->toBe([true, true, false])
        ->and($attempt($ada, 2))->toBeTrue()
        ->and($attempt($bob, 1))->toBeTrue()
        ->and($attempt($ada, 1, ResourceContext::AGENT))->toBeTrue();

    $this->travel(61)->seconds();

    expect($attempt($ada, 1))->toBeTrue();
});

it('counts nothing while the limit is no positive number', function (mixed $limit): void {
    config(['noerd.resources.channels.api' => ['rate_limit' => $limit, 'rate_limit_per_ip' => $limit]]);
    $context = new ResourceContext(1, ResourceContext::API);
    $restLimit = RateLimiter::limiter(ResourceChannelLimits::API_LIMITER)(Request::create('/api/resources/zz_things'));

    expect(ResourceChannelLimits::attempt(ResourceContext::API, $context))->toBeTrue()
        ->and(ResourceChannelLimits::attemptFrom('192.0.2.1'))->toBeTrue()
        ->and(RateLimiter::attempts('noerd-resources:api:ip:192.0.2.1'))->toBe(0)
        ->and($restLimit->maxAttempts)->toBe(PHP_INT_MAX);
})->with(['null' => null, 'zero' => 0, 'a word' => 'none']);

it('falls back to the limits of the package for a channel the config does not name', function (): void {
    config(['noerd.resources.channels' => ['screen' => ['max_per_page' => 'all']]]);

    expect(ResourceChannelLimits::ratePerMinute(ResourceContext::AGENT))->toBe(120)
        ->and(ResourceChannelLimits::maxPerPageOf(ResourceContext::AGENT))->toBe(50)
        ->and(ResourceChannelLimits::maxPerPageOf(ResourceContext::SCREEN))->toBe(100);
});
