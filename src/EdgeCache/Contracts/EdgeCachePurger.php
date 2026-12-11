<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Contracts;

use HardImpact\Orbit\EdgeCache\PurgeResult;

interface EdgeCachePurger
{
    public function configured(): bool;

    public function purgeSite(bool $soft = true, bool $throw = false): PurgeResult;

    /**
     * @param  list<string>  $tags
     */
    public function purgeTags(array $tags, bool $soft = false, bool $throw = false): PurgeResult;
}
