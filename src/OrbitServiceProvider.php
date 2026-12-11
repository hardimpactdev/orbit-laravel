<?php

declare(strict_types=1);

namespace HardImpact\Orbit;

use DateInterval;
use HardImpact\Orbit\EdgeCache\Console\PurgeEdgeCacheCommand;
use HardImpact\Orbit\EdgeCache\Contracts\EdgeCachePurger;
use HardImpact\Orbit\EdgeCache\Contracts\QueryPreset;
use HardImpact\Orbit\EdgeCache\EdgeCacheContext;
use HardImpact\Orbit\EdgeCache\EdgeCacheManager;
use HardImpact\Orbit\EdgeCache\Http\Middleware\CacheEdgeResponse;
use HardImpact\Orbit\EdgeCache\TagNormalizer;
use HardImpact\Orbit\EdgeCache\VarnishEdgeCachePurger;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Illuminate\Routing\RouteRegistrar;
use Illuminate\Support\ServiceProvider;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Assert;
use Symfony\Component\HttpFoundation\Response;

final class OrbitServiceProvider extends ServiceProvider
{
    public const string MIDDLEWARE_ALIAS = 'orbit.edge-cache';

    public const string MIDDLEWARE_GROUP = 'edge-cache';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/orbit.php', 'orbit');

        $this->app->scoped(EdgeCacheContext::class);
        $this->app->bind(EdgeCachePurger::class, VarnishEdgeCachePurger::class);
        $this->app->singleton(EdgeCacheManager::class);
    }

    public function boot(): void
    {
        $this->publishes([
            __DIR__.'/../config/orbit.php' => config_path('orbit.php'),
        ], 'orbit-config');

        $this->registerMiddleware();
        $this->registerRouteMacros();
        $this->registerTestResponseMacros();

        if ($this->app->runningInConsole()) {
            $this->commands([
                PurgeEdgeCacheCommand::class,
            ]);
        }
    }

    private function registerMiddleware(): void
    {
        /** @var Router $router */
        $router = $this->app->make('router');

        $router->aliasMiddleware(self::MIDDLEWARE_ALIAS, CacheEdgeResponse::class);

        if (! $router->hasMiddlewareGroup(self::MIDDLEWARE_GROUP)) {
            $router->middlewareGroup(self::MIDDLEWARE_GROUP, [
                SubstituteBindings::class,
                CacheEdgeResponse::class,
            ]);
        }
    }

    private function registerRouteMacros(): void
    {
        Router::macro('edgeCache', function (
            int|DateInterval|null $ttl = null,
            int|DateInterval|null $swr = null,
            array|string $tags = [],
            ?array $statuses = null,
            array $presets = [],
            array $withoutPresets = [],
            ?array $onlyPresets = null,
            ?bool $etag = null,
        ): RouteRegistrar {
            /** @var Router $this */
            /** @var list<string>|string $tags */
            /** @var list<int>|null $statuses */
            /** @var list<class-string<QueryPreset>> $presets */
            /** @var list<class-string<QueryPreset>> $withoutPresets */
            /** @var list<class-string<QueryPreset>>|null $onlyPresets */
            $middleware = CacheEdgeResponse::with(
                ttl: $ttl,
                swr: $swr,
                tags: $tags,
                statuses: $statuses,
                presets: $presets,
                withoutPresets: $withoutPresets,
                onlyPresets: $onlyPresets,
                etag: $etag,
            );

            $strip = config('orbit.edge_cache.stateless_strip_middleware', []);
            $stripList = is_array($strip) ? array_values(array_filter($strip, is_string(...))) : [];

            $registrar = $this->middleware([$middleware]);

            if ($stripList !== []) {
                $registrar->withoutMiddleware($stripList);
            }

            return $registrar;
        });

        Route::macro('edgeCache', function (
            int|DateInterval|null $ttl = null,
            int|DateInterval|null $swr = null,
            array|string $tags = [],
            ?array $statuses = null,
            array $presets = [],
            array $withoutPresets = [],
            ?array $onlyPresets = null,
            ?bool $etag = null,
        ): Route {
            /** @var Route $this */
            /** @var list<string>|string $tags */
            /** @var list<int>|null $statuses */
            /** @var list<class-string<QueryPreset>> $presets */
            /** @var list<class-string<QueryPreset>> $withoutPresets */
            /** @var list<class-string<QueryPreset>>|null $onlyPresets */
            $middleware = CacheEdgeResponse::with(
                ttl: $ttl,
                swr: $swr,
                tags: $tags,
                statuses: $statuses,
                presets: $presets,
                withoutPresets: $withoutPresets,
                onlyPresets: $onlyPresets,
                etag: $etag,
            );

            $strip = config('orbit.edge_cache.stateless_strip_middleware', []);
            $stripList = is_array($strip) ? array_values(array_filter($strip, is_string(...))) : [];

            $this->middleware([$middleware]);

            if ($stripList !== []) {
                $this->withoutMiddleware($stripList);
            }

            return $this;
        });
    }

    private function registerTestResponseMacros(): void
    {
        if (! class_exists(TestResponse::class) || ! class_exists(Assert::class)) {
            return;
        }

        TestResponse::macro('assertEdgeCacheable', function (?int $ttl = null): TestResponse {
            /** @var TestResponse<Response> $this */
            $cacheControl = (string) $this->headers->get('Cache-Control', '');

            Assert::assertStringContainsString('public', $cacheControl, "Expected public Cache-Control header, got [{$cacheControl}].");
            Assert::assertStringContainsString('max-age=0', $cacheControl, "Expected max-age=0 in Cache-Control header, got [{$cacheControl}].");

            if ($ttl !== null) {
                Assert::assertStringContainsString("s-maxage={$ttl}", $cacheControl, "Expected s-maxage={$ttl} in Cache-Control header, got [{$cacheControl}].");
            } else {
                Assert::assertMatchesRegularExpression('/\bs-maxage=[1-9][0-9]*\b/', $cacheControl, "Expected positive s-maxage in Cache-Control header, got [{$cacheControl}].");
            }

            Assert::assertFalse($this->headers->has('Set-Cookie'), 'Expected edge-cacheable response to emit no Set-Cookie header.');
            Assert::assertEmpty($this->headers->getCookies(), 'Expected edge-cacheable response to carry no cookies.');

            return $this;
        });

        TestResponse::macro('assertNotEdgeCacheable', function (?string $reason = null): TestResponse {
            /** @var TestResponse<Response> $this */
            $cacheControl = (string) $this->headers->get('Cache-Control', '');

            Assert::assertStringNotContainsString('s-maxage=', $cacheControl, "Expected response not to be edge-cacheable, got Cache-Control [{$cacheControl}].");
            Assert::assertFalse($this->headers->has('xkey'), 'Expected non-edge-cacheable response not to emit xkey header.');

            if ($reason !== null) {
                Assert::assertSame(
                    $reason,
                    $this->headers->get(CacheEdgeResponse::SKIP_HEADER),
                    sprintf('Expected %s header to equal [%s].', CacheEdgeResponse::SKIP_HEADER, $reason),
                );
            }

            return $this;
        });

        TestResponse::macro('assertEdgeCacheTags', function (array|string $tags): TestResponse {
            /** @var TestResponse<Response> $this */
            $actual = TagNormalizer::fromHeader($this->headers->get('xkey'));
            $expected = TagNormalizer::normalize($tags);

            foreach ($expected as $tag) {
                Assert::assertContains(
                    $tag,
                    $actual,
                    sprintf('Expected xkey header [%s] to contain tag [%s].', implode(' ', $actual), $tag),
                );
            }

            return $this;
        });

        TestResponse::macro('assertMissingEdgeCacheTag', function (string $tag): TestResponse {
            /** @var TestResponse<Response> $this */
            $actual = TagNormalizer::fromHeader($this->headers->get('xkey'));

            Assert::assertNotContains(
                $tag,
                $actual,
                sprintf('Expected xkey header [%s] not to contain tag [%s].', implode(' ', $actual), $tag),
            );

            return $this;
        });
    }
}
