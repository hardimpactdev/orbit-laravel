<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Console;

use HardImpact\Orbit\EdgeCache\EdgeCacheManager;
use HardImpact\Orbit\EdgeCache\TagNormalizer;
use Illuminate\Console\Command;

final class PurgeEdgeCacheCommand extends Command
{
    protected $signature = 'orbit:cache:purge
        {--tags=* : Specific xkey tags to purge (repeatable or comma-separated)}
        {--paths=* : Specific URL paths to purge (repeatable or comma-separated)}
        {--soft : Perform a soft purge via Varnish grace}
        {--hard : Perform a hard purge (evict immediately)}
        {--allow-unconfigured : Exit 0 when ORBIT_EDGE_CACHE_TOKEN is not configured}';

    protected $description = 'Purge cached responses from Orbit Varnish edge cache';

    public function handle(EdgeCacheManager $edgeCache): int
    {
        $softOption = (bool) $this->option('soft');
        $hardOption = (bool) $this->option('hard');

        if ($softOption && $hardOption) {
            $this->components->error('Cannot combine --soft and --hard.');

            return self::FAILURE;
        }

        $tags = $this->parseListOption('tags');
        $paths = $this->parseListOption('paths');

        $allTags = TagNormalizer::normalize(
            $tags,
            array_map(TagNormalizer::pathTag(...), $paths),
        );

        $isSitePurge = $allTags === [];
        $soft = $isSitePurge ? ! $hardOption : $softOption;

        $result = $isSitePurge
            ? $edgeCache->purgeSite(soft: $soft)
            : $edgeCache->purgeTags($allTags, soft: $soft);

        if ($result->skipped) {
            $message = $result->error ?? 'Orbit edge cache purging is not configured.';

            if ((bool) $this->option('allow-unconfigured')) {
                $this->components->warn("{$message} Skipping.");

                return self::SUCCESS;
            }

            $this->components->error($message);

            return self::FAILURE;
        }

        if (! $result->ok) {
            $this->components->error($result->error ?? 'Orbit edge cache purge failed.');

            return self::FAILURE;
        }

        $mode = $result->soft ? 'Soft-purged' : 'Hard-purged';
        $count = $result->purged ?? 0;
        $scope = $isSitePurge
            ? 'site'
            : implode(', ', $result->tags);

        $this->components->info("{$mode} {$count} cached objects ({$scope}).");

        return self::SUCCESS;
    }

    /**
     * @return list<string>
     */
    private function parseListOption(string $name): array
    {
        $raw = $this->option($name);

        if (! is_array($raw)) {
            return [];
        }

        $items = [];

        foreach ($raw as $entry) {
            if (! is_string($entry)) {
                continue;
            }

            foreach (explode(',', $entry) as $part) {
                $trimmed = trim($part);

                if ($trimmed !== '') {
                    $items[] = $trimmed;
                }
            }
        }

        return $items;
    }
}
