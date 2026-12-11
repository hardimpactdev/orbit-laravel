<?php

declare(strict_types=1);

namespace HardImpact\Orbit\Facades;

use Closure;
use DateInterval;
use HardImpact\Orbit\EdgeCache\Contracts\HasEdgeCacheTags;
use HardImpact\Orbit\EdgeCache\EdgeCacheManager;
use HardImpact\Orbit\EdgeCache\PurgeResult;
use HardImpact\Orbit\EdgeCache\Testing\FakeEdgeCachePurger;
use HardImpact\Orbit\EdgeCache\Testing\RecordedPurge;
use Illuminate\Support\Facades\Facade;

/**
 * @method static void tag(string|HasEdgeCacheTags|iterable<mixed>|null ...$tags)
 * @method static void ttl(int|DateInterval $ttl)
 * @method static void staleWhileRevalidate(int|DateInterval $seconds)
 * @method static void cacheableStatuses(list<int> $statuses)
 * @method static void etag(bool $enabled = true)
 * @method static void bypass(bool $bypass = true)
 * @method static string pathTag(string $path)
 * @method static bool configured()
 * @method static PurgeResult purgeSite(bool $soft = true, bool $throw = false)
 * @method static PurgeResult purgeTags(string|HasEdgeCacheTags|iterable<mixed> $tags, bool $soft = false, bool $throw = false)
 * @method static PurgeResult purgePaths(string|list<string> $paths, bool $soft = false, bool $throw = false)
 * @method static FakeEdgeCachePurger fake(?Closure $handler = null)
 * @method static void assertPurgedSite(?bool $soft = null)
 * @method static void assertPurgedTags(string|HasEdgeCacheTags|iterable<mixed> $tags, ?bool $soft = null)
 * @method static void assertPurgedPaths(string|list<string> $paths, ?bool $soft = null)
 * @method static void assertNothingPurged()
 * @method static void assertPurgedCount(int $expected)
 * @method static list<RecordedPurge> recordedPurges()
 *
 * @see EdgeCacheManager
 */
final class EdgeCache extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return EdgeCacheManager::class;
    }
}
