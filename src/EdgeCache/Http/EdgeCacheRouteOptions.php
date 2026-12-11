<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Http;

use HardImpact\Orbit\EdgeCache\Contracts\QueryPreset;
use HardImpact\Orbit\EdgeCache\TagNormalizer;
use InvalidArgumentException;

final readonly class EdgeCacheRouteOptions
{
    /**
     * @param  list<string>  $tags
     * @param  list<int>|null  $statuses
     * @param  list<class-string<QueryPreset>>  $presets
     * @param  list<class-string<QueryPreset>>  $withoutPresets
     * @param  list<class-string<QueryPreset>>|null  $onlyPresets
     */
    public function __construct(
        public ?int $ttl = null,
        public ?int $swr = null,
        public array $tags = [],
        public ?array $statuses = null,
        public array $presets = [],
        public array $withoutPresets = [],
        public ?array $onlyPresets = null,
        public ?bool $etag = null,
    ) {}

    /**
     * Parse Laravel middleware parameters passed to `orbit.edge-cache:...`.
     *
     * Supported syntax (comma-separated arguments):
     *   ttl=600 | 600
     *   swr=86400
     *   tags=articles|seo | tag=articles | articles
     *   statuses=200|301|308|404 | status=404
     *   presets=ClassA|ClassB
     *   without=ClassA|ClassB
     *   only=ClassA|ClassB (or `only=` for empty)
     *   etag=true|false
     *
     * @param  list<string>  $parameters
     */
    public static function fromMiddlewareParameters(array $parameters): self
    {
        $ttl = null;
        $swr = null;
        $tags = [];
        $statuses = null;
        $presets = [];
        $withoutPresets = [];
        $onlyPresets = null;
        $etag = null;

        foreach ($parameters as $raw) {
            $arg = trim($raw);

            if ($arg === '') {
                continue;
            }

            if (ctype_digit($arg)) {
                $ttl = (int) $arg;

                continue;
            }

            if (! str_contains($arg, '=')) {
                $tags = [...$tags, ...self::splitPipe($arg)];

                continue;
            }

            [$key, $value] = explode('=', $arg, 2);
            $key = strtolower(trim($key));
            $value = trim($value);

            match ($key) {
                'ttl' => $ttl = self::parseNonNegativeInt($value, 'ttl'),
                'swr', 'stale-while-revalidate' => $swr = self::parseNonNegativeInt($value, 'swr'),
                'tag', 'tags' => $tags = [...$tags, ...self::splitPipe($value)],
                'status', 'statuses' => $statuses = self::parseStatuses($value),
                'preset', 'presets' => $presets = [...$presets, ...self::parsePresetClasses($value)],
                'without', 'without-presets' => $withoutPresets = [...$withoutPresets, ...self::parsePresetClasses($value)],
                'only', 'only-presets' => $onlyPresets = $value === '' ? [] : self::parsePresetClasses($value),
                'etag' => $etag = self::parseBool($value, 'etag'),
                default => throw new InvalidArgumentException("Unknown orbit.edge-cache middleware option [{$key}]."),
            };
        }

        return new self(
            ttl: $ttl,
            swr: $swr,
            tags: TagNormalizer::normalize($tags),
            statuses: $statuses,
            presets: array_values(array_unique($presets)),
            withoutPresets: array_values(array_unique($withoutPresets)),
            onlyPresets: $onlyPresets !== null ? array_values(array_unique($onlyPresets)) : null,
            etag: $etag,
        );
    }

    public function merge(self $inner): self
    {
        if ($inner->onlyPresets !== null) {
            return new self(
                ttl: $inner->ttl ?? $this->ttl,
                swr: $inner->swr ?? $this->swr,
                tags: TagNormalizer::normalize($this->tags, $inner->tags),
                statuses: $inner->statuses ?? $this->statuses,
                presets: $inner->presets,
                withoutPresets: $inner->withoutPresets,
                onlyPresets: $inner->onlyPresets,
                etag: $inner->etag ?? $this->etag,
            );
        }

        $mergedPresets = array_values(array_diff(
            array_unique([...$this->presets, ...$inner->presets]),
            $inner->withoutPresets,
        ));

        $mergedWithout = array_values(array_diff(
            array_unique([...$this->withoutPresets, ...$inner->withoutPresets]),
            $inner->presets,
        ));

        return new self(
            ttl: $inner->ttl ?? $this->ttl,
            swr: $inner->swr ?? $this->swr,
            tags: TagNormalizer::normalize($this->tags, $inner->tags),
            statuses: $inner->statuses ?? $this->statuses,
            presets: $mergedPresets,
            withoutPresets: $mergedWithout,
            onlyPresets: $this->onlyPresets,
            etag: $inner->etag ?? $this->etag,
        );
    }

    /**
     * Encode options into a route-cache-safe middleware string (`orbit.edge-cache:...`).
     */
    public function toMiddlewareString(string $alias = 'orbit.edge-cache'): string
    {
        $parts = [];

        if ($this->ttl !== null) {
            $parts[] = "ttl={$this->ttl}";
        }

        if ($this->swr !== null) {
            $parts[] = "swr={$this->swr}";
        }

        if ($this->tags !== []) {
            $parts[] = 'tags='.implode('|', TagNormalizer::normalize($this->tags));
        }

        if ($this->statuses !== null && $this->statuses !== []) {
            $parts[] = 'statuses='.implode('|', $this->statuses);
        }

        if ($this->onlyPresets !== null) {
            $parts[] = 'only='.implode('|', $this->onlyPresets);
        }

        if ($this->presets !== []) {
            $parts[] = 'presets='.implode('|', $this->presets);
        }

        if ($this->withoutPresets !== []) {
            $parts[] = 'without='.implode('|', $this->withoutPresets);
        }

        if ($this->etag !== null) {
            $parts[] = 'etag='.($this->etag ? 'true' : 'false');
        }

        if ($parts === []) {
            return $alias;
        }

        return $alias.':'.implode(',', $parts);
    }

    /**
     * @return list<string>
     */
    private static function splitPipe(string $value): array
    {
        if ($value === '') {
            return [];
        }

        return array_values(array_filter(
            array_map(trim(...), explode('|', $value)),
            static fn (string $item): bool => $item !== '',
        ));
    }

    private static function parseNonNegativeInt(string $value, string $option): int
    {
        if ($value === '' || ! ctype_digit($value)) {
            throw new InvalidArgumentException("The orbit.edge-cache [{$option}] option must be a non-negative integer, [{$value}] given.");
        }

        return (int) $value;
    }

    private static function parseBool(string $value, string $option): bool
    {
        return match (strtolower($value)) {
            '1', 'true', 'yes', 'on' => true,
            '0', 'false', 'no', 'off' => false,
            default => throw new InvalidArgumentException("The orbit.edge-cache [{$option}] option must be a boolean, [{$value}] given."),
        };
    }

    /**
     * @return list<int>
     */
    private static function parseStatuses(string $value): array
    {
        $statuses = [];

        foreach (self::splitPipe($value) as $item) {
            if (! ctype_digit($item)) {
                throw new InvalidArgumentException("Invalid HTTP status [{$item}] in orbit.edge-cache middleware.");
            }

            $statuses[] = (int) $item;
        }

        return array_values(array_unique($statuses));
    }

    /**
     * @return list<class-string<QueryPreset>>
     */
    private static function parsePresetClasses(string $value): array
    {
        $classes = [];

        foreach (self::splitPipe($value) as $class) {
            if (! class_exists($class) || ! is_subclass_of($class, QueryPreset::class)) {
                throw new InvalidArgumentException("Edge cache query preset [{$class}] must implement ".QueryPreset::class.'.');
            }

            $classes[] = $class;
        }

        return $classes;
    }
}
