<?php

declare(strict_types=1);

namespace HardImpact\Orbit\Tests\Fixtures;

use HardImpact\Orbit\EdgeCache\Presets\AllowQueryParameters;

final class CustomFilterPreset extends AllowQueryParameters
{
    protected function rules(): array
    {
        return [
            'category' => '/^[a-z0-9-]{1,64}$/i',
            'sort',
        ];
    }
}
