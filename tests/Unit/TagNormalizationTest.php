<?php

declare(strict_types=1);

use HardImpact\Orbit\EdgeCache\Contracts\HasEdgeCacheTags;
use HardImpact\Orbit\EdgeCache\Http\EdgeCacheRouteOptions;
use HardImpact\Orbit\EdgeCache\Presets\NoQueryParameters;
use HardImpact\Orbit\EdgeCache\Presets\PaginationOnly;
use HardImpact\Orbit\EdgeCache\TagNormalizer;
use HardImpact\Orbit\Tests\Fixtures\CustomFilterPreset;

it('normalizes, deduplicates, and flattens tags from strings, iterables, and taggable objects', function (): void {
    $taggable = new class implements HasEdgeCacheTags
    {
        public function edgeCacheTags(): array
        {
            return ['article:42', 'overview:articles'];
        }
    };

    expect(TagNormalizer::normalize('  site-shell ', ['overview:articles', '', null], $taggable, 'seo'))
        ->toBe(['site-shell', 'overview:articles', 'article:42', 'seo']);
});

it('rejects tags containing whitespace, control characters, or exceeding 256 bytes', function (string $badTag): void {
    expect(fn () => TagNormalizer::normalize($badTag))
        ->toThrow(InvalidArgumentException::class);
})->with([
    'internal space' => ['has space'],
    'tab' => ["has\ttab"],
    'newline' => ["has\nnewline"],
    'null byte' => ["has\0null"],
    'too long' => [str_repeat('a', 257)],
]);

it('converts paths and full URLs into Orbit path xkey tags', function (string $input, string $expected): void {
    expect(TagNormalizer::pathTag($input))->toBe($expected);
})->with([
    ['', 'path:/'],
    ['/', 'path:/'],
    ['articles', 'path:/articles'],
    ['/articles/hello', 'path:/articles/hello'],
    ['/articles/hello?page=2&utm_source=hn#comments', 'path:/articles/hello'],
    ['https://nckrtl.com/articles/hello?page=2', 'path:/articles/hello'],
    ['https://nckrtl.com', 'path:/'],
    ['https://nckrtl.com/', 'path:/'],
]);

it('splits xkey response headers into normalized tag lists', function (): void {
    expect(TagNormalizer::fromHeader('  site-shell   overview:articles  site-shell '))
        ->toBe(['site-shell', 'overview:articles'])
        ->and(TagNormalizer::fromHeader(null))->toBe([])
        ->and(TagNormalizer::fromHeader('   '))->toBe([]);
});

it('parses, serializes, and merges route middleware options cleanly', function (): void {
    $outer = new EdgeCacheRouteOptions(
        ttl: 3600,
        swr: 86400,
        tags: ['site-shell'],
        statuses: [200],
        withoutPresets: [PaginationOnly::class],
    );

    $middlewareString = $outer->toMiddlewareString();
    expect($middlewareString)->toStartWith('orbit.edge-cache:');

    [, $rawParams] = explode(':', $middlewareString, 2);
    $parsedOuter = EdgeCacheRouteOptions::fromMiddlewareParameters(explode(',', $rawParams));

    expect($parsedOuter)->toEqual($outer);

    $inner = EdgeCacheRouteOptions::fromMiddlewareParameters([
        '600',
        'tags=overview:articles|seo',
        'statuses=200|301|404',
        'presets='.CustomFilterPreset::class,
        'etag=false',
    ]);

    $merged = $outer->merge($inner);

    expect($merged->ttl)->toBe(600)
        ->and($merged->swr)->toBe(86400)
        ->and($merged->tags)->toBe(['site-shell', 'overview:articles', 'seo'])
        ->and($merged->statuses)->toBe([200, 301, 404])
        ->and($merged->presets)->toBe([CustomFilterPreset::class])
        ->and($merged->withoutPresets)->toBe([PaginationOnly::class])
        ->and($merged->etag)->toBeFalse();

    $replaced = $merged->merge(new EdgeCacheRouteOptions(onlyPresets: [NoQueryParameters::class]));

    expect($replaced->onlyPresets)->toBe([NoQueryParameters::class])
        ->and($replaced->presets)->toBe([])
        ->and($replaced->withoutPresets)->toBe([]);
});
