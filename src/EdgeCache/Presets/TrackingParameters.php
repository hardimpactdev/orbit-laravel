<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Presets;

use HardImpact\Orbit\EdgeCache\Contracts\QueryPreset;
use Illuminate\Http\Request;

/**
 * Allows the tracking parameters Orbit's Varnish VCL strips before hashing
 * (`utm_*`, `fbclid`, `gclid`, `mc_cid`, `mc_eid`) so direct/local requests
 * match production cacheability behavior.
 */
final readonly class TrackingParameters implements QueryPreset
{
    /** @var list<string> */
    private const array EXACT_KEYS = [
        'fbclid',
        'gclid',
        'mc_cid',
        'mc_eid',
    ];

    public function allows(string $key, mixed $value, Request $request): bool
    {
        if (! is_string($value)) {
            return false;
        }

        if (in_array($key, self::EXACT_KEYS, true)) {
            return true;
        }

        return str_starts_with($key, 'utm_') && strlen($key) > 4;
    }
}
