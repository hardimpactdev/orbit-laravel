<?php

declare(strict_types=1);

use HardImpact\Orbit\EdgeCache\Presets\PaginationOnly;
use HardImpact\Orbit\EdgeCache\Presets\TrackingParameters;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

return [
    'edge_cache' => [
        /*
         * Master switch for emitting Orbit edge-cache headers from the middleware.
         */
        'enabled' => (bool) env('ORBIT_EDGE_CACHE_ENABLED', true),

        /*
         * Default Varnish TTL in seconds (emitted as Cache-Control s-maxage).
         */
        'ttl' => (int) env('ORBIT_EDGE_CACHE_TTL', 3600),

        /*
         * Optional stale-while-revalidate hint in seconds (0 omits the directive).
         * Orbit's Varnish VCL applies 24h grace on cached responses.
         */
        'stale_while_revalidate' => (int) env('ORBIT_EDGE_CACHE_SWR', 86400),

        /*
         * Emit a weak ETag (W/"<xxh128>") on cacheable 200 GET responses so
         * browser revalidations receive 304 Not Modified straight from Varnish.
         */
        'etag' => (bool) env('ORBIT_EDGE_CACHE_ETAG', true),

        /*
         * Append `Vary: X-Inertia, X-Inertia-Version` on cached responses.
         * When null, Inertia is auto-detected via class_exists().
         */
        'vary_inertia' => null,

        /*
         * HTTP status codes eligible for edge caching by default.
         * Orbit's VCL accepts explicit public caching for 200, 301, 308, and 404.
         */
        'cacheable_statuses' => [200],

        /*
         * Default query-parameter presets active on edge-cached routes.
         * Every query parameter on the request must be approved by at least one
         * active preset for the response to be marked publicly cacheable.
         */
        'query_presets' => [
            PaginationOnly::class,
            TrackingParameters::class,
        ],

        /*
         * Stateful middleware removed automatically by Route::edgeCache().
         */
        'stateless_strip_middleware' => [
            EncryptCookies::class,
            AddQueuedCookiesToResponse::class,
            StartSession::class,
            ShareErrorsFromSession::class,
            PreventRequestForgery::class,
        ],

        /*
         * Authenticated HTTPS purge endpoint (POST /_orbit/edge-cache/purge).
         * When purge.url is null, it defaults to APP_URL + '/_orbit/edge-cache/purge'.
         */
        'purge' => [
            'token' => env('ORBIT_EDGE_CACHE_TOKEN'),
            'url' => env('ORBIT_EDGE_CACHE_PURGE_URL'),
            'timeout' => (int) env('ORBIT_EDGE_CACHE_TIMEOUT', 5),
        ],
    ],
];
