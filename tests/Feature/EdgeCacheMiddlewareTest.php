<?php

declare(strict_types=1);

use HardImpact\Orbit\EdgeCache\Http\Middleware\CacheEdgeResponse;
use HardImpact\Orbit\EdgeCache\Presets\NoQueryParameters;
use HardImpact\Orbit\EdgeCache\Presets\PaginationOnly;
use HardImpact\Orbit\Facades\EdgeCache;
use HardImpact\Orbit\Tests\Fixtures\CustomFilterPreset;
use Illuminate\Foundation\Auth\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\StreamedResponse;

it('emits public cache headers and weak ETag on 200 GET responses without cookies or xkey when untagged', function (): void {
    Route::edgeCache()->get('/home', static fn () => response('<h1>Hello Orbit</h1>'));

    $response = $this->get('/home');

    $response->assertOk()
        ->assertEdgeCacheable(3600)
        ->assertHeader('Cache-Control', 'max-age=0, public, s-maxage=3600, stale-while-revalidate=86400')
        ->assertHeader('ETag', 'W/"'.hash('xxh128', '<h1>Hello Orbit</h1>').'"');

    expect($response->headers->has('xkey'))->toBeFalse()
        ->and($response->headers->has(CacheEdgeResponse::SKIP_HEADER))->toBeFalse();
});

it('caches HEAD requests without attaching an empty-body ETag', function (): void {
    Route::edgeCache()->get('/head-check', static fn () => response('body'));

    $response = $this->head('/head-check');

    $response->assertOk()
        ->assertEdgeCacheable(3600);

    expect($response->headers->has('ETag'))->toBeFalse();
});

it('merges tags and overrides across stacked middleware and controller EdgeCache calls', function (): void {
    Route::edgeCache(tags: ['site-shell'], ttl: new DateInterval('PT10M'))->group(function (): void {
        Route::get('/articles/{slug}', function (string $slug) {
            EdgeCache::tag("article:{$slug}");
            EdgeCache::ttl(new DateInterval('PT15M'));

            return response("Article {$slug}");
        })->middleware('orbit.edge-cache:tags=overview:articles|seo,ttl=600');
    });

    $response = $this->get('/articles/varnish');

    $response->assertOk()
        ->assertEdgeCacheable(900)
        ->assertEdgeCacheTags(['site-shell', 'overview:articles', 'seo', 'article:varnish']);
});

it('resets request-scoped EdgeCache context across consecutive requests even after exceptions', function (): void {
    Route::edgeCache()->get('/explode', function (): never {
        EdgeCache::tag('leaked-tag');
        EdgeCache::ttl(42);
        EdgeCache::bypass();

        throw new RuntimeException('boom');
    });

    Route::edgeCache()->get('/clean', static fn () => response('clean'));

    $this->get('/explode')->assertStatus(500);

    $clean = $this->get('/clean');

    $clean->assertOk()
        ->assertEdgeCacheable(3600)
        ->assertMissingEdgeCacheTag('leaked-tag');

    expect($clean->headers->has('xkey'))->toBeFalse();
});

it('applies default, added, excluded, and replaced query-parameter presets', function (): void {
    Route::edgeCache()->get('/articles', static fn () => response('list'));

    Route::edgeCache(presets: [CustomFilterPreset::class])
        ->get('/catalog', static fn () => response('catalog'));

    Route::edgeCache(withoutPresets: [PaginationOnly::class])
        ->get('/landing', static fn () => response('landing'));

    Route::edgeCache(onlyPresets: [NoQueryParameters::class])
        ->get('/strict', static fn () => response('strict'));

    // Default presets allow pagination & Orbit-stripped tracking params, reject unknown params
    $this->get('/articles?page=2&utm_source=hn')->assertOk()->assertEdgeCacheable();
    $this->get('/articles?preview=1')->assertOk()->assertNotEdgeCacheable('query');

    // Added custom preset allows category + sort alongside pagination
    $this->get('/catalog?category=laravel&sort=latest&page=3')->assertOk()->assertEdgeCacheable();
    $this->get('/catalog?category=bad+value!')->assertOk()->assertNotEdgeCacheable('query');

    // Excluding PaginationOnly blocks ?page=2 while still allowing tracking params
    $this->get('/landing?utm_medium=email')->assertOk()->assertEdgeCacheable();
    $this->get('/landing?page=2')->assertOk()->assertNotEdgeCacheable('query');

    // Replacing with NoQueryParameters rejects all query params, caches bare path
    $this->get('/strict')->assertOk()->assertEdgeCacheable();
    $this->get('/strict?utm_source=hn')->assertOk()->assertNotEdgeCacheable('query');
});

it('omits the debug skip header when app.debug is false', function (): void {
    config()->set('app.debug', false);

    Route::edgeCache()->get('/articles', static fn () => response('list'));

    $response = $this->get('/articles?preview=1');

    $response->assertOk()
        ->assertNotEdgeCacheable();

    expect($response->headers->has(CacheEdgeResponse::SKIP_HEADER))->toBeFalse();
});

it('emits accurate debug skip reasons for disabled, bypass, no-store, method, auth, status, and set-cookie', function (): void {
    Route::edgeCache()->get('/ok', static fn () => response('ok'));
    Route::edgeCache()->post('/submit', static fn () => response('posted'));
    Route::edgeCache()->get('/bypassed', function () {
        EdgeCache::bypass();

        return response('bypassed');
    });
    Route::edgeCache()->get('/zero-ttl', function () {
        EdgeCache::ttl(0);

        return response('zero');
    });
    Route::edgeCache()->get('/no-store', static fn () => response('secret')->header('Cache-Control', 'no-store'));
    Route::edgeCache()->get('/missing', static fn () => response('missing', 404));
    Route::edgeCache()->get('/cookie', static fn () => response('cookie')->cookie('custom', 'value'));
    Route::middleware(['web', 'orbit.edge-cache'])->get('/authed', static fn () => response('member'));

    // Disabled globally
    config()->set('orbit.edge_cache.enabled', false);
    $this->get('/ok')->assertOk()->assertNotEdgeCacheable('disabled');
    config()->set('orbit.edge_cache.enabled', true);

    // Non-GET/HEAD method
    $this->post('/submit')->assertOk()->assertNotEdgeCacheable('method');

    // Authorization header
    $this->get('/ok', ['Authorization' => 'Bearer secret'])
        ->assertOk()
        ->assertNotEdgeCacheable('auth');

    // Bypass & no-store & ttl=0
    $this->get('/bypassed')->assertOk()->assertNotEdgeCacheable('bypass');
    $this->get('/zero-ttl')->assertOk()->assertNotEdgeCacheable('bypass');
    $this->get('/no-store')->assertOk()->assertNotEdgeCacheable('bypass');

    // Status 404 skipped by default
    $this->get('/missing')->assertNotFound()->assertNotEdgeCacheable('status');

    // Set-Cookie response skipped
    $this->get('/cookie')->assertOk()->assertNotEdgeCacheable('set-cookie');

    // Authenticated session user
    $user = new class extends User
    {
        protected $guarded = [];
    };
    $user->id = 1;
    $this->actingAs($user)->get('/authed')->assertOk()->assertNotEdgeCacheable('auth');
});

it('supports opt-in caching of 301, 308, and 404 responses while never caching 5xx', function (): void {
    Route::edgeCache(statuses: [200, 301, 308, 404], ttl: 300)->group(function (): void {
        Route::get('/old-slug', static fn () => redirect('/new-slug', 301));
        Route::get('/permanent', static fn () => redirect('/target', 308));
        Route::get('/not-found', static fn () => response('Not found', 404));
        Route::get('/server-error', static fn () => response('Error', 500));
    });

    $redirect301 = $this->get('/old-slug');
    $redirect301->assertStatus(301)->assertEdgeCacheable(300);
    expect($redirect301->headers->has('ETag'))->toBeFalse();

    $this->get('/permanent')->assertStatus(308)->assertEdgeCacheable(300);

    $notFound = $this->get('/not-found');
    $notFound->assertNotFound()->assertEdgeCacheable(300);
    expect($notFound->headers->has('ETag'))->toBeFalse();

    // 5xx is never cacheable even if explicitly listed
    Route::edgeCache(statuses: [200, 500])->get('/broken', static fn () => response('broken', 500));
    $this->get('/broken')->assertStatus(500)->assertNotEdgeCacheable('status');
    $this->get('/server-error')->assertStatus(500)->assertNotEdgeCacheable('status');
});

it('respects ETag opt-out, pre-existing ETags, and skips StreamedResponse', function (): void {
    Route::edgeCache(etag: false)->get('/no-etag', static fn () => response('plain'));
    Route::edgeCache()->get('/custom-etag', static fn () => response('custom')->header('ETag', '"custom-v1"'));
    Route::edgeCache()->get('/streamed', static fn () => new StreamedResponse(static function (): void {
        echo 'chunk';
    }));

    $noEtag = $this->get('/no-etag');
    $noEtag->assertOk()->assertEdgeCacheable();
    expect($noEtag->headers->has('ETag'))->toBeFalse();

    $this->get('/custom-etag')
        ->assertOk()
        ->assertEdgeCacheable()
        ->assertHeader('ETag', '"custom-v1"');

    $streamed = $this->get('/streamed');
    $streamed->assertOk()->assertEdgeCacheable();
    expect($streamed->headers->has('ETag'))->toBeFalse();
});

it('adds Vary: X-Inertia, X-Inertia-Version when Inertia is present or enabled, preserving existing Vary headers', function (): void {
    Route::edgeCache()->get('/page', static fn () => response('<html>page</html>')->header('Vary', 'Accept-Encoding'));

    // Without Inertia installed, Vary stays untouched
    $withoutInertia = $this->get('/page');
    $withoutInertia->assertOk()->assertEdgeCacheable();
    expect((string) $withoutInertia->headers->get('Vary'))
        ->toBe('Accept-Encoding')
        ->not->toContain('X-Inertia');

    // When Inertia is enabled/installed, both Inertia headers are appended uniquely
    config()->set('orbit.edge_cache.vary_inertia', true);

    $withInertia = $this->get('/page');
    $withInertia->assertOk()->assertEdgeCacheable();

    $vary = (string) $withInertia->headers->get('Vary');
    expect($vary)
        ->toContain('Accept-Encoding')
        ->toContain('X-Inertia')
        ->toContain('X-Inertia-Version');
});

it('auto-detects Inertia class presence for Vary headers', function (): void {
    Route::edgeCache()->get('/auto-inertia', static fn () => response('<html>inertia</html>'));

    $script = sprintf(
        'require %s; '
        .'eval("namespace Inertia; class Inertia {}"); '
        .'$app = new \Illuminate\Container\Container; '
        .'$app->instance("config", new \Illuminate\Config\Repository(["orbit" => ["edge_cache" => ["enabled" => true, "ttl" => 60, "stale_while_revalidate" => 0, "etag" => false]]])); '
        .'\Illuminate\Container\Container::setInstance($app); '
        .'$mw = new \HardImpact\Orbit\EdgeCache\Http\Middleware\CacheEdgeResponse($app, new \HardImpact\Orbit\EdgeCache\EdgeCacheContext); '
        .'$res = $mw->handle(\Illuminate\Http\Request::create("/auto-inertia"), fn () => new \Illuminate\Http\Response("ok")); '
        .'echo $res->headers->get("Vary");',
        var_export(dirname(__DIR__, 2).'/vendor/autoload.php', true),
    );

    $output = shell_exec(escapeshellarg(PHP_BINARY).' -r '.escapeshellarg($script));

    expect($output)->toBe('X-Inertia, X-Inertia-Version');
});

it('suppresses Livewire SupportAutoInjectedAssets static flags on stateless requests', function (): void {
    if (! class_exists('Livewire\\Features\\SupportAutoInjectedAssets\\SupportAutoInjectedAssets')) {
        eval('namespace Livewire\\Features\\SupportAutoInjectedAssets; class SupportAutoInjectedAssets { public static bool $hasRenderedAComponentThisRequest = false; public static bool $forceAssetInjection = false; }');
    }

    $livewireClass = 'Livewire\\Features\\SupportAutoInjectedAssets\\SupportAutoInjectedAssets';

    // Simulate leaked worker state from a previous stateful /admin request
    $livewireClass::$hasRenderedAComponentThisRequest = true;
    $livewireClass::$forceAssetInjection = true;

    Route::edgeCache()->get('/stateless', function (Request $request) use ($livewireClass) {
        expect($request->hasSession())->toBeFalse()
            ->and($livewireClass::$hasRenderedAComponentThisRequest)->toBeFalse()
            ->and($livewireClass::$forceAssetInjection)->toBeFalse();

        // Simulate Livewire flipping flags during response rendering
        $livewireClass::$hasRenderedAComponentThisRequest = true;
        $livewireClass::$forceAssetInjection = true;

        return response('<html>ok</html>');
    });

    $this->get('/stateless')->assertOk()->assertEdgeCacheable();

    expect($livewireClass::$hasRenderedAComponentThisRequest)->toBeFalse()
        ->and($livewireClass::$forceAssetInjection)->toBeFalse();
});
