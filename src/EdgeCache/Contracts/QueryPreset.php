<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Contracts;

use Illuminate\Http\Request;

interface QueryPreset
{
    /**
     * Determine whether a single query parameter key/value pair may be cached.
     */
    public function allows(string $key, mixed $value, Request $request): bool;
}
