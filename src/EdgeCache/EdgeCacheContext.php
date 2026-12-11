<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache;

use HardImpact\Orbit\EdgeCache\Contracts\HasEdgeCacheTags;
use HardImpact\Orbit\EdgeCache\Http\EdgeCacheRouteOptions;

/**
 * Request-scoped edge-cache state. Automatically cleared when the outermost
 * edge-cache middleware exits so long-lived FrankenPHP workers never leak state.
 */
final class EdgeCacheContext
{
    private int $depth = 0;

    private EdgeCacheRouteOptions $routeOptions;

    /** @var list<string> */
    private array $tags = [];

    private ?int $ttl = null;

    private ?int $staleWhileRevalidate = null;

    /** @var list<int>|null */
    private ?array $statuses = null;

    private ?bool $etag = null;

    private bool $bypassed = false;

    public function __construct()
    {
        $this->routeOptions = new EdgeCacheRouteOptions;
    }

    public function enter(EdgeCacheRouteOptions $options): void
    {
        if ($this->depth === 0) {
            $this->routeOptions = $options;
        } else {
            $this->routeOptions = $this->routeOptions->merge($options);
        }

        $this->depth++;
    }

    public function leave(): void
    {
        if ($this->depth > 0) {
            $this->depth--;
        }

        if ($this->depth === 0) {
            $this->reset();
        }
    }

    public function depth(): int
    {
        return $this->depth;
    }

    public function routeOptions(): EdgeCacheRouteOptions
    {
        return $this->routeOptions;
    }

    /**
     * @param  string|HasEdgeCacheTags|iterable<mixed>|null  ...$tags
     */
    public function addTags(string|HasEdgeCacheTags|iterable|null ...$tags): void
    {
        $this->tags = TagNormalizer::normalize($this->tags, ...$tags);
    }

    /**
     * @return list<string>
     */
    public function tags(): array
    {
        return $this->tags;
    }

    public function setTtl(int $seconds): void
    {
        $this->ttl = max(0, $seconds);
    }

    public function ttl(): ?int
    {
        return $this->ttl;
    }

    public function setStaleWhileRevalidate(int $seconds): void
    {
        $this->staleWhileRevalidate = max(0, $seconds);
    }

    public function staleWhileRevalidate(): ?int
    {
        return $this->staleWhileRevalidate;
    }

    /**
     * @param  list<int>  $statuses
     */
    public function setCacheableStatuses(array $statuses): void
    {
        $this->statuses = array_values(array_unique($statuses));
    }

    /**
     * @return list<int>|null
     */
    public function cacheableStatuses(): ?array
    {
        return $this->statuses;
    }

    public function setEtag(bool $enabled): void
    {
        $this->etag = $enabled;
    }

    public function etag(): ?bool
    {
        return $this->etag;
    }

    public function bypass(bool $bypass = true): void
    {
        $this->bypassed = $bypass;
    }

    public function isBypassed(): bool
    {
        return $this->bypassed;
    }

    public function reset(): void
    {
        $this->depth = 0;
        $this->routeOptions = new EdgeCacheRouteOptions;
        $this->tags = [];
        $this->ttl = null;
        $this->staleWhileRevalidate = null;
        $this->statuses = null;
        $this->etag = null;
        $this->bypassed = false;
    }
}
