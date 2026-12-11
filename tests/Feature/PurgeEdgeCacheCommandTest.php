<?php

declare(strict_types=1);

use HardImpact\Orbit\EdgeCache\PurgeResult;
use HardImpact\Orbit\Facades\EdgeCache;

it('soft-purges the full site by default and supports --hard', function (): void {
    EdgeCache::fake();

    $this->artisan('orbit:cache:purge')
        ->expectsOutputToContain('Soft-purged 1 cached objects (site).')
        ->assertSuccessful();

    EdgeCache::assertPurgedSite(soft: true);

    $this->artisan('orbit:cache:purge', ['--hard' => true])
        ->expectsOutputToContain('Hard-purged 1 cached objects (site).')
        ->assertSuccessful();

    EdgeCache::assertPurgedSite(soft: false);
});

it('hard-purges tags and paths by default and supports --soft override', function (): void {
    EdgeCache::fake();

    $this->artisan('orbit:cache:purge', [
        '--tags' => ['overview:articles,seo'],
        '--paths' => ['/articles/hello', '/'],
    ])
        ->expectsOutputToContain('Hard-purged 4 cached objects')
        ->assertSuccessful();

    EdgeCache::assertPurgedTags([
        'overview:articles',
        'seo',
        'path:/articles/hello',
        'path:/',
    ], soft: false);

    $this->artisan('orbit:cache:purge', [
        '--tags' => ['seo'],
        '--soft' => true,
    ])
        ->expectsOutputToContain('Soft-purged 1 cached objects (seo).')
        ->assertSuccessful();

    EdgeCache::assertPurgedTags(['seo'], soft: true);
});

it('rejects combining --soft and --hard', function (): void {
    EdgeCache::fake();

    $this->artisan('orbit:cache:purge', ['--soft' => true, '--hard' => true])
        ->expectsOutputToContain('Cannot combine --soft and --hard.')
        ->assertFailed();

    EdgeCache::assertNothingPurged();
});

it('fails when unconfigured unless --allow-unconfigured is provided', function (): void {
    EdgeCache::fake()->unconfigured();

    $this->artisan('orbit:cache:purge')
        ->assertFailed();

    $this->artisan('orbit:cache:purge', ['--allow-unconfigured' => true])
        ->expectsOutputToContain('Skipping.')
        ->assertSuccessful();
});

it('exits with failure code when the purger fails', function (): void {
    EdgeCache::fake(static fn () => PurgeResult::failed(
        soft: true,
        status: 502,
        error: 'Bad gateway',
    ));

    $this->artisan('orbit:cache:purge')
        ->expectsOutputToContain('Bad gateway')
        ->assertFailed();
});
