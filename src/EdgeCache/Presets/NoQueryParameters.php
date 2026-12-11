<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Presets;

use HardImpact\Orbit\EdgeCache\Contracts\QueryPreset;
use Illuminate\Http\Request;

final readonly class NoQueryParameters implements QueryPreset
{
    public function allows(string $key, mixed $value, Request $request): bool
    {
        return false;
    }
}
