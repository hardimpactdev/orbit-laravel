<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache\Http\Middleware;

use Closure;
use DateInterval;
use HardImpact\Orbit\EdgeCache\Contracts\QueryPreset;
use HardImpact\Orbit\EdgeCache\EdgeCacheContext;
use HardImpact\Orbit\EdgeCache\Http\EdgeCacheRouteOptions;
use HardImpact\Orbit\EdgeCache\TagNormalizer;
use Illuminate\Contracts\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use InvalidArgumentException;
use ReflectionClass;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

final readonly class CacheEdgeResponse
{
    public const string SKIP_HEADER = 'X-Orbit-Edge-Cache-Skip';

    private const string LIVEWIRE_AUTO_INJECT_CLASS = 'Livewire\\Features\\SupportAutoInjectedAssets\\SupportAutoInjectedAssets';

    private const string INERTIA_CLASS = 'Inertia\\Inertia';

    private const string INERTIA_MIDDLEWARE_CLASS = 'Inertia\\Middleware';

    public function __construct(
        private Container $container,
        private EdgeCacheContext $context,
    ) {}

    /**
     * Build a route-cache-safe middleware definition string (`orbit.edge-cache:...`).
     *
     * @param  list<string>|string  $tags
     * @param  list<int>|null  $statuses
     * @param  list<class-string<QueryPreset>>  $presets
     * @param  list<class-string<QueryPreset>>  $withoutPresets
     * @param  list<class-string<QueryPreset>>|null  $onlyPresets
     */
    public static function with(
        int|DateInterval|null $ttl = null,
        int|DateInterval|null $swr = null,
        array|string $tags = [],
        ?array $statuses = null,
        array $presets = [],
        array $withoutPresets = [],
        ?array $onlyPresets = null,
        ?bool $etag = null,
    ): string {
        $options = new EdgeCacheRouteOptions(
            ttl: self::normalizeSeconds($ttl),
            swr: self::normalizeSeconds($swr),
            tags: is_string($tags) ? TagNormalizer::normalize($tags) : TagNormalizer::normalize($tags),
            statuses: $statuses,
            presets: $presets,
            withoutPresets: $withoutPresets,
            onlyPresets: $onlyPresets,
            etag: $etag,
        );

        return $options->toMiddlewareString();
    }

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next, string ...$parameters): Response
    {
        $this->context->enter(EdgeCacheRouteOptions::fromMiddlewareParameters(array_values($parameters)));

        try {
            if (! $request->hasSession()) {
                $this->suppressLivewireAutoInjectedAssets();
            }

            $response = $next($request);

            if (! $request->hasSession()) {
                $this->suppressLivewireAutoInjectedAssets();
            }

            // Stacked orbit.edge-cache middleware: let the outermost instance
            // apply the combined options and tags once.
            if ($this->context->depth() > 1) {
                return $response;
            }

            $options = $this->context->routeOptions();
            $skipReason = $this->skipReason($request, $response, $options);

            if ($skipReason !== null) {
                if (config()->boolean('app.debug', false)) {
                    $response->headers->set(self::SKIP_HEADER, $skipReason);
                }

                return $response;
            }

            $ttl = $this->resolveTtl($options);

            if ($ttl <= 0) {
                if (config()->boolean('app.debug', false)) {
                    $response->headers->set(self::SKIP_HEADER, 'bypass');
                }

                return $response;
            }

            $response->headers->remove(self::SKIP_HEADER);

            $this->applyCacheControl($response, $ttl, $this->resolveSwr($options));
            $this->applyTags($response, $options);
            $this->applyWeakEtag($request, $response, $options);
            $this->applyInertiaVary($response);

            return $response;
        } finally {
            $this->context->leave();
        }
    }

    private function skipReason(Request $request, Response $response, EdgeCacheRouteOptions $options): ?string
    {
        if (! config()->boolean('orbit.edge_cache.enabled', true)) {
            return 'disabled';
        }

        if ($this->context->isBypassed() || $response->headers->hasCacheControlDirective('no-store')) {
            return 'bypass';
        }

        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return 'method';
        }

        if ($request->headers->has('Authorization')) {
            return 'auth';
        }

        if ($request->hasSession() && $request->user() !== null) {
            return 'auth';
        }

        $status = $response->getStatusCode();

        if ($status >= 500 || ! in_array($status, $this->resolveCacheableStatuses($options), true)) {
            return 'status';
        }

        if ($response->headers->has('Set-Cookie') || $response->headers->getCookies() !== []) {
            return 'set-cookie';
        }

        if (! $this->allowsQueryParameters($request, $options)) {
            return 'query';
        }

        return null;
    }

    private function allowsQueryParameters(Request $request, EdgeCacheRouteOptions $options): bool
    {
        /** @var array<string, mixed> $query */
        $query = $request->query();

        if ($query === []) {
            return true;
        }

        $presets = $this->resolveQueryPresets($options);

        if ($presets === []) {
            return false;
        }

        foreach ($query as $key => $value) {
            $allowed = false;

            foreach ($presets as $preset) {
                if ($preset->allows((string) $key, $value, $request)) {
                    $allowed = true;

                    break;
                }
            }

            if (! $allowed) {
                return false;
            }
        }

        return true;
    }

    /**
     * @return list<QueryPreset>
     */
    private function resolveQueryPresets(EdgeCacheRouteOptions $options): array
    {
        $base = $options->onlyPresets;

        if ($base === null) {
            $configured = config('orbit.edge_cache.query_presets', []);
            $base = is_array($configured) ? array_values($configured) : [];
        }

        $resolved = [];

        foreach ([...$base, ...$options->presets] as $entry) {
            if ($entry instanceof QueryPreset) {
                if (! in_array($entry::class, $options->withoutPresets, true)) {
                    $resolved[] = $entry;
                }

                continue;
            }

            if (! is_string($entry) || ! class_exists($entry) || ! is_subclass_of($entry, QueryPreset::class)) {
                throw new InvalidArgumentException(sprintf(
                    'Configured edge cache query preset must implement %s.',
                    QueryPreset::class,
                ));
            }

            if (in_array($entry, $options->withoutPresets, true)) {
                continue;
            }

            /** @var QueryPreset $instance */
            $instance = $this->container->make($entry);
            $resolved[] = $instance;
        }

        return $resolved;
    }

    /**
     * @return list<int>
     */
    private function resolveCacheableStatuses(EdgeCacheRouteOptions $options): array
    {
        if ($this->context->cacheableStatuses() !== null) {
            return $this->context->cacheableStatuses();
        }

        if ($options->statuses !== null) {
            return $options->statuses;
        }

        $configured = config('orbit.edge_cache.cacheable_statuses', [200]);

        if (! is_array($configured)) {
            return [200];
        }

        $statuses = [];

        foreach ($configured as $status) {
            if (is_int($status)) {
                $statuses[] = $status;
            }
        }

        return $statuses !== [] ? array_values(array_unique($statuses)) : [200];
    }

    private function resolveTtl(EdgeCacheRouteOptions $options): int
    {
        if ($this->context->ttl() !== null) {
            return $this->context->ttl();
        }

        if ($options->ttl !== null) {
            return $options->ttl;
        }

        return max(0, config()->integer('orbit.edge_cache.ttl', 3600));
    }

    private function resolveSwr(EdgeCacheRouteOptions $options): int
    {
        if ($this->context->staleWhileRevalidate() !== null) {
            return $this->context->staleWhileRevalidate();
        }

        if ($options->swr !== null) {
            return $options->swr;
        }

        return max(0, config()->integer('orbit.edge_cache.stale_while_revalidate', 86400));
    }

    private function applyCacheControl(Response $response, int $ttl, int $swr): void
    {
        $directives = [
            'public',
            'max-age=0',
            "s-maxage={$ttl}",
        ];

        if ($swr > 0) {
            $directives[] = "stale-while-revalidate={$swr}";
        }

        $response->headers->set('Cache-Control', implode(', ', $directives));
    }

    private function applyTags(Response $response, EdgeCacheRouteOptions $options): void
    {
        $tags = TagNormalizer::normalize(
            TagNormalizer::fromHeader($response->headers->get('xkey')),
            $options->tags,
            $this->context->tags(),
        );

        if ($tags !== []) {
            $response->headers->set('xkey', implode(' ', $tags));
        }
    }

    private function applyWeakEtag(Request $request, Response $response, EdgeCacheRouteOptions $options): void
    {
        $enabled = $this->context->etag()
            ?? $options->etag
            ?? config()->boolean('orbit.edge_cache.etag', true);

        if (! $enabled || ! $request->isMethod('GET') || $response->getStatusCode() !== Response::HTTP_OK) {
            return;
        }

        if ($response->headers->has('ETag') || $response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return;
        }

        $content = $response->getContent();

        if (! is_string($content)) {
            return;
        }

        $response->setEtag(hash('xxh128', $content), weak: true);
    }

    private function applyInertiaVary(Response $response): void
    {
        $configured = config('orbit.edge_cache.vary_inertia');

        $shouldVary = is_bool($configured)
            ? $configured
            : (class_exists(self::INERTIA_CLASS) || class_exists(self::INERTIA_MIDDLEWARE_CLASS));

        if (! $shouldVary) {
            return;
        }

        $vary = array_values(array_unique(array_filter([
            ...$response->getVary(),
            'X-Inertia',
            'X-Inertia-Version',
        ])));

        $response->setVary(implode(', ', $vary));
    }

    private function suppressLivewireAutoInjectedAssets(): void
    {
        $this->resetStaticBoolProperties(self::LIVEWIRE_AUTO_INJECT_CLASS, [
            'hasRenderedAComponentThisRequest',
            'forceAssetInjection',
        ]);
    }

    /**
     * @param  list<string>  $properties
     */
    private function resetStaticBoolProperties(string $class, array $properties): void
    {
        if (! class_exists($class)) {
            return;
        }

        $reflection = new ReflectionClass($class);

        foreach ($properties as $propertyName) {
            if (! $reflection->hasProperty($propertyName)) {
                continue;
            }

            $property = $reflection->getProperty($propertyName);

            if ($property->isStatic() && $property->isPublic()) {
                $property->setValue(null, false);
            }
        }
    }

    private static function normalizeSeconds(int|DateInterval|null $value): ?int
    {
        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            return max(0, $value);
        }

        $now = Carbon::now();

        return max(0, (int) $now->diffInSeconds($now->copy()->add($value)));
    }
}
