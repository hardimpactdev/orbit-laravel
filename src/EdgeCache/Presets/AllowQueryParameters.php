<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Presets;

use Closure;
use HardImpact\Orbit\EdgeCache\Contracts\QueryPreset;
use Illuminate\Http\Request;

/**
 * Reusable query-parameter allowlist preset. Can be instantiated inline or
 * subclassed by overriding {@see rules()} for route-cacheable preset classes.
 */
class AllowQueryParameters implements QueryPreset
{
    /**
     * @param  array<int|string, string|Closure(mixed, Request): bool>  $rules
     */
    public function __construct(
        private readonly array $rules = [],
    ) {}

    /**
     * Override in subclasses to define allowed query parameters.
     *
     * Examples:
     *   ['category', 'sort']                               // any non-empty scalar string
     *   ['category' => '/^[a-z0-9-]{1,64}$/i']             // regex validation
     *   ['page' => fn (mixed $v): bool => ctype_digit($v)] // custom predicate
     *
     * @return array<int|string, string|Closure(mixed, Request): bool>
     */
    protected function rules(): array
    {
        return $this->rules;
    }

    public function allows(string $key, mixed $value, Request $request): bool
    {
        foreach ($this->rules() as $ruleKey => $validator) {
            if (is_int($ruleKey)) {
                if (is_string($validator) && $validator === $key) {
                    return is_string($value) && $value !== '';
                }

                continue;
            }

            if ($ruleKey !== $key) {
                continue;
            }

            if ($validator instanceof Closure) {
                return $validator($value, $request);
            }

            return is_string($value) && preg_match($validator, $value) === 1;
        }

        return false;
    }
}
