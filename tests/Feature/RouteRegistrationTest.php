<?php

declare(strict_types=1);

use HardImpact\Orbit\Tests\Fixtures\FakeArticle;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

it('strips stateful web middleware with Route::edgeCache() while keeping SubstituteBindings', function (): void {
    $article = FakeArticle::query()->create([
        'slug' => 'hello-orbit',
        'title' => 'Hello Orbit',
    ]);

    Route::middleware('web')->group(function (): void {
        Route::edgeCache(tags: ['site-shell'])->group(function (): void {
            Route::get('/articles/{article:slug}', function (Request $request, FakeArticle $article) {
                expect($request->hasSession())->toBeFalse();

                return response($article->title);
            });

            Route::get('/accidentally-touches-session', function (Request $request) {
                return response((string) $request->session()->get('flash'));
            });
        });

        Route::get('/stateful', function (Request $request) {
            expect($request->hasSession())->toBeTrue();

            return response('stateful');
        });
    });

    $this->get('/articles/'.$article->slug)
        ->assertOk()
        ->assertSee('Hello Orbit')
        ->assertEdgeCacheable(3600)
        ->assertEdgeCacheTags('site-shell');

    // Referencing session() on a stateless cached route fails loudly in dev
    $this->withoutExceptionHandling();
    expect(fn () => $this->get('/accidentally-touches-session'))
        ->toThrow(RuntimeException::class, 'Session store not set on request.');
    $this->withExceptionHandling();

    // Non-cached web routes keep their session untouched
    $this->get('/stateful')->assertOk()->assertSee('stateful');
});

it('supports chaining ->edgeCache() directly onto an individual route', function (): void {
    Route::middleware('web')->group(function (): void {
        Route::get('/solo', function (Request $request) {
            expect($request->hasSession())->toBeFalse();

            return response('solo');
        })->edgeCache(ttl: 300, tags: ['solo']);
    });

    $this->get('/solo')
        ->assertOk()
        ->assertEdgeCacheable(300)
        ->assertEdgeCacheTags('solo');
});

it('provides a dedicated stateless edge-cache middleware group for separate static route files', function (): void {
    $article = FakeArticle::query()->create([
        'slug' => 'static-group',
        'title' => 'Static Group',
    ]);

    Route::middleware('edge-cache')->group(function (): void {
        Route::get('/static/{article:slug}', function (Request $request, FakeArticle $article) {
            expect($request->hasSession())->toBeFalse();

            return response($article->title);
        })->middleware('orbit.edge-cache:tags=static-pages,ttl=120');
    });

    $this->get('/static/'.$article->slug)
        ->assertOk()
        ->assertSee('Static Group')
        ->assertEdgeCacheable(120)
        ->assertEdgeCacheTags('static-pages');
});

it('emits plain serializable middleware strings compatible with route caching', function (): void {
    $route = Route::edgeCache(ttl: 600, tags: ['marketing', 'seo'])
        ->get('/pricing', static fn () => response('pricing'));

    $middleware = $route->gatherMiddleware();

    expect($middleware)->toContain('orbit.edge-cache:ttl=600,tags=marketing|seo');

    foreach ($middleware as $entry) {
        expect($entry)->toBeString();
    }
});
