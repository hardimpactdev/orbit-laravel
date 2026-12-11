<?php

declare(strict_types=1);

use HardImpact\Orbit\Facades\EdgeCache;
use Illuminate\Support\Facades\Http;

it('records purges and supports assertions via EdgeCache::fake()', function (): void {
    Http::fake();

    $fake = EdgeCache::fake();

    EdgeCache::assertNothingPurged();

    EdgeCache::purgeSite(soft: true);
    EdgeCache::purgeTags(['overview:articles', 'seo'], soft: false);
    EdgeCache::purgePaths(['/articles/hello'], soft: false);

    EdgeCache::assertPurgedCount(3);
    EdgeCache::assertPurgedSite(soft: true);
    EdgeCache::assertPurgedTags(['overview:articles'], soft: false);
    EdgeCache::assertPurgedPaths('/articles/hello', soft: false);

    expect($fake->recorded())->toHaveCount(3);

    Http::assertNothingSent();
});

it('throws when calling purge assertions without EdgeCache::fake()', function (): void {
    expect(fn () => EdgeCache::assertNothingPurged())
        ->toThrow(LogicException::class, 'EdgeCache::fake()');
});
