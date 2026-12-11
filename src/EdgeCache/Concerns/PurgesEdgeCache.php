<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Concerns;

use HardImpact\Orbit\EdgeCache\Contracts\HasEdgeCacheTags;
use HardImpact\Orbit\Facades\EdgeCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;

/**
 * Automatically purges the model's edge cache tags after it is saved or deleted,
 * waiting for any wrapping database transaction to commit first.
 *
 * @phpstan-require-extends Model
 *
 * @phpstan-require-implements HasEdgeCacheTags
 */
trait PurgesEdgeCache
{
    public static function bootPurgesEdgeCache(): void
    {
        static::saved(static function (self $model): void {
            $model->dispatchEdgeCachePurge();
        });

        static::deleted(static function (self $model): void {
            $model->dispatchEdgeCachePurge();
        });
    }

    protected function edgeCachePurgeSoft(): bool
    {
        return false;
    }

    private function dispatchEdgeCachePurge(): void
    {
        $tags = $this->edgeCacheTags();

        if ($tags === []) {
            return;
        }

        $soft = $this->edgeCachePurgeSoft();

        DB::afterCommit(static function () use ($tags, $soft): void {
            EdgeCache::purgeTags($tags, soft: $soft);
        });
    }
}
