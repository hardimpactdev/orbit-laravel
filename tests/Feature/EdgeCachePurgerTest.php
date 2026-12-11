<?php

declare(strict_types=1);

use HardImpact\Orbit\EdgeCache\VarnishEdgeCachePurger;
use HardImpact\Orbit\Facades\EdgeCache;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

it('soft-purges the full site via POST /_orbit/edge-cache/purge derived from APP_URL without X-Purge-Keys', function (): void {
    config()->set('app.url', 'https://nckrtl.com');
    config()->set('orbit.edge_cache.purge.token', 'route-secret-token');

    Http::fake([
        'https://nckrtl.com/_orbit/edge-cache/purge' => Http::response([
            'status' => 'ok',
            'purged' => 14,
            'soft' => true,
            'message' => 'Purged 14 objects',
        ]),
    ]);

    $result = EdgeCache::purgeSite();

    expect($result->ok)->toBeTrue()
        ->and($result->skipped)->toBeFalse()
        ->and($result->purged)->toBe(14)
        ->and($result->soft)->toBeTrue()
        ->and($result->isSitePurge())->toBeTrue();

    Http::assertSent(function (HttpClientRequest $request): bool {
        return $request->method() === 'POST'
            && $request->url() === 'https://nckrtl.com/_orbit/edge-cache/purge'
            && $request->header(VarnishEdgeCachePurger::TOKEN_HEADER) === ['route-secret-token']
            && $request->header(VarnishEdgeCachePurger::SOFT_HEADER) === ['1']
            && $request->header(VarnishEdgeCachePurger::KEYS_HEADER) === [];
    });
});

it('hard-purges tags and paths with custom purge URL override', function (): void {
    config()->set('orbit.edge_cache.purge.url', 'https://edge.nckrtl.com/_orbit/edge-cache/purge');
    config()->set('orbit.edge_cache.purge.token', 'custom-token');

    Http::fake([
        'https://edge.nckrtl.com/_orbit/edge-cache/purge' => Http::response([
            'status' => 'ok',
            'purged' => 3,
            'soft' => false,
            'message' => 'Purged 3 objects',
        ]),
    ]);

    $tagResult = EdgeCache::purgeTags(['overview:articles', 'seo']);
    $pathResult = EdgeCache::purgePaths(['/', '/articles/hello?page=2', 'https://nckrtl.com/about']);

    expect($tagResult->ok)->toBeTrue()
        ->and($tagResult->purged)->toBe(3)
        ->and($tagResult->soft)->toBeFalse()
        ->and($pathResult->ok)->toBeTrue()
        ->and($pathResult->tags)->toBe(['path:/', 'path:/articles/hello', 'path:/about']);

    Http::assertSent(function (HttpClientRequest $request): bool {
        return $request->method() === 'POST'
            && $request->url() === 'https://edge.nckrtl.com/_orbit/edge-cache/purge'
            && $request->header(VarnishEdgeCachePurger::TOKEN_HEADER) === ['custom-token']
            && $request->header(VarnishEdgeCachePurger::KEYS_HEADER) === ['overview:articles seo']
            && $request->header(VarnishEdgeCachePurger::SOFT_HEADER) === [];
    });

    Http::assertSent(function (HttpClientRequest $request): bool {
        return $request->method() === 'POST'
            && $request->header(VarnishEdgeCachePurger::KEYS_HEADER) === ['path:/ path:/articles/hello path:/about'];
    });
});

it('chunks tag purges above 100 keys and sums purged counts', function (): void {
    config()->set('app.url', 'https://nckrtl.com');
    config()->set('orbit.edge_cache.purge.token', 'secret');

    Http::fake([
        'https://nckrtl.com/_orbit/edge-cache/purge' => Http::sequence()
            ->push(['status' => 'ok', 'purged' => 100, 'soft' => false])
            ->push(['status' => 'ok', 'purged' => 25, 'soft' => false]),
    ]);

    $tags = array_map(static fn (int $n): string => "item:{$n}", range(1, 125));
    $result = EdgeCache::purgeTags($tags);

    expect($result->ok)->toBeTrue()
        ->and($result->purged)->toBe(125);

    Http::assertSentCount(2);
});

it('gracefully skips purging when ORBIT_EDGE_CACHE_TOKEN is not configured', function (): void {
    config()->set('orbit.edge_cache.purge.token', null);

    Http::fake();

    expect(EdgeCache::configured())->toBeFalse();

    $result = EdgeCache::purgeSite();

    expect($result->ok)->toBeFalse()
        ->and($result->skipped)->toBeTrue()
        ->and($result->purged)->toBeNull();

    Http::assertNothingSent();
});

it('returns diagnostic failure on HTTP 404 and respects throw flag', function (): void {
    config()->set('app.url', 'https://nckrtl.com');
    config()->set('orbit.edge_cache.purge.token', 'wrong-token');

    Http::fake([
        'https://nckrtl.com/_orbit/edge-cache/purge' => Http::response('', 404),
    ]);

    Log::spy();

    $result = EdgeCache::purgeSite(throw: false);

    expect($result->ok)->toBeFalse()
        ->and($result->skipped)->toBeFalse()
        ->and($result->status)->toBe(404)
        ->and($result->error)->toContain('ORBIT_EDGE_CACHE_TOKEN');

    Log::shouldHaveReceived('warning')->once();

    expect(fn () => EdgeCache::purgeSite(throw: true))
        ->toThrow(RuntimeException::class, 'HTTP 404');
});
