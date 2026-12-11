<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache;

use Closure;
use DateInterval;
use HardImpact\Orbit\EdgeCache\Contracts\EdgeCachePurger;
use HardImpact\Orbit\EdgeCache\Contracts\HasEdgeCacheTags;
use HardImpact\Orbit\EdgeCache\Testing\FakeEdgeCachePurger;
use HardImpact\Orbit\EdgeCache\Testing\RecordedPurge;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Carbon;
use LogicException;

final class EdgeCacheManager
{
    public function __construct(
        private readonly Container $container,
    ) {}

    /**
     * Attach one or more xkey tags to the current response.
     *
     * @param  string|HasEdgeCacheTags|iterable<mixed>|null  ...$tags
     */
    public function tag(string|HasEdgeCacheTags|iterable|null ...$tags): void
    {
        $this->context()->addTags(...$tags);
    }

    /**
     * Override the Varnish s-maxage TTL for the current response.
     */
    public function ttl(int|DateInterval $ttl): void
    {
        $this->context()->setTtl($this->toSeconds($ttl));
    }

    /**
     * Override the stale-while-revalidate hint for the current response.
     */
    public function staleWhileRevalidate(int|DateInterval $seconds): void
    {
        $this->context()->setStaleWhileRevalidate($this->toSeconds($seconds));
    }

    /**
     * Override eligible HTTP status codes for the current response (e.g. [200, 301, 404]).
     *
     * @param  list<int>  $statuses
     */
    public function cacheableStatuses(array $statuses): void
    {
        $this->context()->setCacheableStatuses($statuses);
    }

    /**
     * Enable or disable weak ETag generation for the current response.
     */
    public function etag(bool $enabled = true): void
    {
        $this->context()->setEtag($enabled);
    }

    /**
     * Prevent the current response from being marked publicly edge-cacheable.
     */
    public function bypass(bool $bypass = true): void
    {
        $this->context()->bypass($bypass);
    }

    /**
     * Return Orbit Varnish's canonical `path:<path>` xkey tag for a path or URL.
     */
    public function pathTag(string $path): string
    {
        return TagNormalizer::pathTag($path);
    }

    public function configured(): bool
    {
        return $this->purger()->configured();
    }

    public function purgeSite(bool $soft = true, bool $throw = false): PurgeResult
    {
        return $this->purger()->purgeSite(soft: $soft, throw: $throw);
    }

    /**
     * @param  string|HasEdgeCacheTags|iterable<mixed>  $tags
     */
    public function purgeTags(string|HasEdgeCacheTags|iterable $tags, bool $soft = false, bool $throw = false): PurgeResult
    {
        return $this->purger()->purgeTags(
            tags: TagNormalizer::normalize($tags),
            soft: $soft,
            throw: $throw,
        );
    }

    /**
     * @param  string|list<string>  $paths
     */
    public function purgePaths(string|array $paths, bool $soft = false, bool $throw = false): PurgeResult
    {
        $pathList = is_string($paths) ? [$paths] : $paths;
        $tags = array_map(TagNormalizer::pathTag(...), $pathList);

        return $this->purger()->purgeTags(
            tags: TagNormalizer::normalize($tags),
            soft: $soft,
            throw: $throw,
        );
    }

    /**
     * Replace the purger with an in-memory fake for tests.
     *
     * @param  (Closure(RecordedPurge, bool): PurgeResult)|null  $handler
     */
    public function fake(?Closure $handler = null): FakeEdgeCachePurger
    {
        $fake = new FakeEdgeCachePurger(handler: $handler);
        $this->container->instance(EdgeCachePurger::class, $fake);

        return $fake;
    }

    public function assertPurgedSite(?bool $soft = null): void
    {
        $this->fakePurger()->assertPurgedSite($soft);
    }

    /**
     * @param  string|HasEdgeCacheTags|iterable<mixed>  $tags
     */
    public function assertPurgedTags(string|HasEdgeCacheTags|iterable $tags, ?bool $soft = null): void
    {
        $this->fakePurger()->assertPurgedTags($tags, $soft);
    }

    /**
     * @param  string|list<string>  $paths
     */
    public function assertPurgedPaths(string|array $paths, ?bool $soft = null): void
    {
        $this->fakePurger()->assertPurgedPaths($paths, $soft);
    }

    public function assertNothingPurged(): void
    {
        $this->fakePurger()->assertNothingPurged();
    }

    public function assertPurgedCount(int $expected): void
    {
        $this->fakePurger()->assertPurgedCount($expected);
    }

    /**
     * @return list<RecordedPurge>
     */
    public function recordedPurges(): array
    {
        return $this->fakePurger()->recorded();
    }

    private function context(): EdgeCacheContext
    {
        /** @var EdgeCacheContext $context */
        $context = $this->container->make(EdgeCacheContext::class);

        return $context;
    }

    private function purger(): EdgeCachePurger
    {
        /** @var EdgeCachePurger $purger */
        $purger = $this->container->make(EdgeCachePurger::class);

        return $purger;
    }

    private function fakePurger(): FakeEdgeCachePurger
    {
        $purger = $this->purger();

        if (! $purger instanceof FakeEdgeCachePurger) {
            throw new LogicException('EdgeCache::fake() must be called before making edge cache purge assertions.');
        }

        return $purger;
    }

    private function toSeconds(int|DateInterval $value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }

        $now = Carbon::now();

        return max(0, (int) $now->diffInSeconds($now->copy()->add($value)));
    }
}
