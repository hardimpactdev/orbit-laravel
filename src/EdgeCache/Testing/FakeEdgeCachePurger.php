<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Testing;

use Closure;
use HardImpact\Orbit\EdgeCache\Contracts\EdgeCachePurger;
use HardImpact\Orbit\EdgeCache\Contracts\HasEdgeCacheTags;
use HardImpact\Orbit\EdgeCache\PurgeResult;
use HardImpact\Orbit\EdgeCache\TagNormalizer;
use PHPUnit\Framework\Assert;

final class FakeEdgeCachePurger implements EdgeCachePurger
{
    /** @var list<RecordedPurge> */
    private array $recorded = [];

    /**
     * @param  (Closure(RecordedPurge, bool): PurgeResult)|null  $handler
     */
    public function __construct(
        private bool $isConfigured = true,
        private readonly ?Closure $handler = null,
    ) {}

    public function configured(): bool
    {
        return $this->isConfigured;
    }

    public function unconfigured(): self
    {
        $this->isConfigured = false;

        return $this;
    }

    public function purgeSite(bool $soft = true, bool $throw = false): PurgeResult
    {
        $entry = new RecordedPurge(site: true, tags: [], soft: $soft);
        $this->recorded[] = $entry;

        if (! $this->isConfigured) {
            return PurgeResult::skipped(soft: $soft, tags: [], reason: 'Fake edge cache purger is unconfigured.');
        }

        if ($this->handler !== null) {
            return ($this->handler)($entry, $throw);
        }

        return PurgeResult::succeeded(purged: 1, soft: $soft, tags: []);
    }

    /**
     * @param  list<string>  $tags
     */
    public function purgeTags(array $tags, bool $soft = false, bool $throw = false): PurgeResult
    {
        $normalized = TagNormalizer::normalize($tags);
        $entry = new RecordedPurge(site: false, tags: $normalized, soft: $soft);
        $this->recorded[] = $entry;

        if (! $this->isConfigured) {
            return PurgeResult::skipped(soft: $soft, tags: $normalized, reason: 'Fake edge cache purger is unconfigured.');
        }

        if ($this->handler !== null) {
            return ($this->handler)($entry, $throw);
        }

        return PurgeResult::succeeded(purged: count($normalized), soft: $soft, tags: $normalized);
    }

    /**
     * @return list<RecordedPurge>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    public function assertPurgedSite(?bool $soft = null): void
    {
        $matched = array_filter(
            $this->recorded,
            static fn (RecordedPurge $purge): bool => $purge->site && ($soft === null || $purge->soft === $soft),
        );

        Assert::assertNotEmpty(
            $matched,
            $soft === null
                ? 'Expected a full-site edge cache purge, but none was recorded.'
                : sprintf('Expected a %s full-site edge cache purge, but none was recorded.', $soft ? 'soft' : 'hard'),
        );
    }

    /**
     * @param  string|HasEdgeCacheTags|iterable<mixed>  $tags
     */
    public function assertPurgedTags(string|HasEdgeCacheTags|iterable $tags, ?bool $soft = null): void
    {
        $expected = TagNormalizer::normalize($tags);

        $matched = array_filter(
            $this->recorded,
            static function (RecordedPurge $purge) use ($expected, $soft): bool {
                if ($purge->site) {
                    return false;
                }

                if ($soft !== null && $purge->soft !== $soft) {
                    return false;
                }

                return array_diff($expected, $purge->tags) === [];
            },
        );

        Assert::assertNotEmpty(
            $matched,
            sprintf(
                'Expected edge cache purge containing tags [%s]%s, but none matched. Recorded: %s',
                implode(', ', $expected),
                $soft === null ? '' : ($soft ? ' (soft)' : ' (hard)'),
                $this->describeRecorded(),
            ),
        );
    }

    /**
     * @param  string|list<string>  $paths
     */
    public function assertPurgedPaths(string|array $paths, ?bool $soft = null): void
    {
        $pathList = is_string($paths) ? [$paths] : $paths;
        $tags = array_map(TagNormalizer::pathTag(...), $pathList);

        $this->assertPurgedTags($tags, $soft);
    }

    public function assertNothingPurged(): void
    {
        Assert::assertCount(
            0,
            $this->recorded,
            'Expected no edge cache purges, but '.count($this->recorded).' were recorded: '.$this->describeRecorded(),
        );
    }

    public function assertPurgedCount(int $expected): void
    {
        Assert::assertCount(
            $expected,
            $this->recorded,
            "Expected {$expected} edge cache purges, but ".count($this->recorded).' were recorded: '.$this->describeRecorded(),
        );
    }

    private function describeRecorded(): string
    {
        if ($this->recorded === []) {
            return 'none';
        }

        return implode('; ', array_map(
            static fn (RecordedPurge $purge): string => sprintf(
                '%s(%s)',
                $purge->site ? 'site' : 'tags:'.implode(',', $purge->tags),
                $purge->soft ? 'soft' : 'hard',
            ),
            $this->recorded,
        ));
    }
}
