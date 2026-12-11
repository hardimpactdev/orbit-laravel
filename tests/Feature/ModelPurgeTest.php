<?php

declare(strict_types=1);

use HardImpact\Orbit\Facades\EdgeCache;
use HardImpact\Orbit\Tests\Fixtures\FakeArticle;
use Illuminate\Support\Facades\DB;

it('purges model tags on create, slug rename, and delete', function (): void {
    EdgeCache::fake();

    $article = FakeArticle::query()->create([
        'slug' => 'initial-slug',
        'title' => 'Initial',
    ]);

    EdgeCache::assertPurgedTags(['path:/articles/initial-slug', 'overview:articles', 'seo'], soft: false);

    $article->update(['slug' => 'renamed-slug']);

    EdgeCache::assertPurgedTags([
        'path:/articles/renamed-slug',
        'path:/articles/initial-slug',
        'overview:articles',
        'seo',
    ], soft: false);

    $article->delete();

    EdgeCache::assertPurgedCount(3);
});

it('waits for database transaction commit and skips purge on rollback', function (): void {
    EdgeCache::fake();

    try {
        DB::transaction(function (): void {
            FakeArticle::query()->create([
                'slug' => 'rolled-back',
                'title' => 'Rolled Back',
            ]);

            EdgeCache::assertNothingPurged();

            throw new RuntimeException('abort transaction');
        });
    } catch (RuntimeException) {
        // Expected rollback
    }

    EdgeCache::assertNothingPurged();

    DB::transaction(function (): void {
        FakeArticle::query()->create([
            'slug' => 'committed',
            'title' => 'Committed',
        ]);

        EdgeCache::assertNothingPurged();
    });

    EdgeCache::assertPurgedCount(1);
    EdgeCache::assertPurgedTags(['path:/articles/committed', 'overview:articles', 'seo'], soft: false);
});
