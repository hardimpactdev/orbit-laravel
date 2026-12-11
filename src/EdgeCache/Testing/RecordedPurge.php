<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Testing;

final readonly class RecordedPurge
{
    /**
     * @param  list<string>  $tags
     */
    public function __construct(
        public bool $site,
        public array $tags,
        public bool $soft,
    ) {}
}
