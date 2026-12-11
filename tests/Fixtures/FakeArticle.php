<?php

declare(strict_types=1);

namespace HardImpact\Orbit\Tests\Fixtures;

use HardImpact\Orbit\EdgeCache\Concerns\PurgesEdgeCache;
use HardImpact\Orbit\EdgeCache\Contracts\HasEdgeCacheTags;
use HardImpact\Orbit\Facades\EdgeCache;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $slug
 * @property string $title
 */
final class FakeArticle extends Model implements HasEdgeCacheTags
{
    use PurgesEdgeCache;

    protected $table = 'fake_articles';

    protected $guarded = [];

    public function edgeCacheTags(): array
    {
        $tags = [
            EdgeCache::pathTag('/articles/'.$this->slug),
            'overview:articles',
            'seo',
        ];

        $originalSlug = $this->getOriginal('slug');

        if (is_string($originalSlug) && $originalSlug !== '' && $originalSlug !== $this->slug) {
            $tags[] = EdgeCache::pathTag('/articles/'.$originalSlug);
        }

        return $tags;
    }
}
