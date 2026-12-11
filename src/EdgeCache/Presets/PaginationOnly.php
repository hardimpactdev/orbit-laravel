<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Presets;

use HardImpact\Orbit\EdgeCache\Contracts\QueryPreset;
use Illuminate\Http\Request;

final readonly class PaginationOnly implements QueryPreset
{
    public function __construct(
        private string $parameter = 'page',
        private ?int $maxPage = null,
    ) {}

    public function allows(string $key, mixed $value, Request $request): bool
    {
        if ($key !== $this->parameter || ! is_string($value)) {
            return false;
        }

        if (preg_match('/^[1-9][0-9]*$/', $value) !== 1) {
            return false;
        }

        if ($this->maxPage !== null && (int) $value > $this->maxPage) {
            return false;
        }

        return true;
    }
}
