<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Contracts;

interface HasEdgeCacheTags
{
    /**
     * Return the xkey tags associated with this model/resource.
     *
     * @return list<string>
     */
    public function edgeCacheTags(): array;
}
