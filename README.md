# Orbit for Laravel (`hardimpactdev/orbit-laravel`)

The Laravel companion package for [Orbit](https://github.com/hardimpactdev/orbit) — starting with first-class support for Orbit's managed Varnish ingress edge cache: stateless routes, composable query-parameter presets, weak `ETag` (`304 Not Modified`), `xkey` surrogate tag invalidation, Artisan purge tooling, and test helpers.

## Requirements

- PHP `^8.5`
- Laravel `^13.0`

## Installation

```bash
composer require hardimpactdev/orbit-laravel
```

Optionally publish the configuration file:

```bash
php artisan vendor:publish --tag=orbit-config
```

## Configuration

Orbit's ingress Varnish automatically handles:
- Deploy and rollback soft-purges over NATS (no env vars required when `edge_cache_purge_on_deploy: true` on the Route).
- Host scoping on every `xkey` tag (`<host>:<tag>`), plus automatic `<host>:path:<normalized-path>` and `<host>:__site` tags.
- Fail-safe cookie handling (requests carrying non-ignored cookies pass safely to origin) and query sorting (`std.querysort`).

To purge tags or paths **from inside your Laravel app** (e.g. on model save or via Artisan), set a single environment variable using the token from `GET /api/v1/routes/{route}/cache/token`:

```dotenv
ORBIT_EDGE_CACHE_TOKEN=your-route-purge-token

# Optional — defaults to "${APP_URL}/_orbit/edge-cache/purge"
# ORBIT_EDGE_CACHE_PURGE_URL=https://example.com/_orbit/edge-cache/purge
```

### Trusted Proxies Reminder

Orbit terminates TLS at Caddy and proxies to your production container over HTTP with `X-Forwarded-Proto` and `X-Forwarded-Host`. Make sure `bootstrap/app.php` trusts proxy headers so generated URLs, redirects, and Inertia URLs stay `https://`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->trustProxies(at: '*');
})
```

## Caching Routes

Cached public routes should be **stateless** — never start a session, emit `Set-Cookie`, or render per-session CSRF tokens. Leaving session middleware out makes accidental `session()` calls fail loudly during development instead of silently bypassing cache in production.

### Option 1: `Route::edgeCache()` inside `routes/web.php`

Strips Laravel's stateful `web` middleware (`EncryptCookies`, `AddQueuedCookiesToResponse`, `StartSession`, `ShareErrorsFromSession`, `PreventRequestForgery`) while keeping `SubstituteBindings`, Inertia, and security headers:

```php
use Illuminate\Support\Facades\Route;

Route::edgeCache(tags: ['site-shell'])->group(function (): void {
    Route::get('/', [HomeController::class, 'show'])->name('home');

    Route::get('/articles', [ArticleController::class, 'index'])
        ->middleware('orbit.edge-cache:tags=overview:articles');

    Route::get('/articles/{article:slug}', [ArticleController::class, 'show']);

    Route::get('/sitemap.xml', [SeoController::class, 'sitemap'])
        ->middleware('orbit.edge-cache:tags=seo');
});

// Or chain onto an individual route:
Route::get('/pricing', PricingController::class)
    ->edgeCache(ttl: 600, tags: ['pricing']);
```

### Option 2: Dedicated stateless `edge-cache` middleware group (`routes/static.php`)

For apps that prefer keeping cached routes in a separate file (`bootstrap/app.php`):

```php
->withRouting(
    web: __DIR__.'/../routes/web.php',
    commands: __DIR__.'/../routes/console.php',
    health: '/up',
    then: function (): void {
        Route::middleware('edge-cache')->group(base_path('routes/static.php'));
    },
)
```

Audit all edge-cached routes at any time:

```bash
php artisan route:list --middleware=orbit.edge-cache
```

## Query-Parameter Presets

Orbit's VCL strips tracking params and sorts query strings, leaving query cacheability to your app. Every query parameter on an incoming request must be approved by at least one active `QueryPreset`, or the middleware skips caching.

Built-in presets:
- `PaginationOnly` — allows `page` matching positive integers (`/^[1-9][0-9]*$/`), enabled by default.
- `TrackingParameters` — allows Orbit-stripped tracking params (`utm_*`, `fbclid`, `gclid`, `mc_cid`, `mc_eid`), enabled by default.
- `NoQueryParameters` — rejects all query parameters (only bare paths cache).
- `AllowQueryParameters` — base class for custom reusable presets.

Create a custom preset:

```php
namespace App\EdgeCache\Presets;

use HardImpact\Orbit\EdgeCache\Presets\AllowQueryParameters;

final class CatalogFilters extends AllowQueryParameters
{
    protected function rules(): array
    {
        return [
            'category' => '/^[a-z0-9-]{1,64}$/i',
            'sort',
        ];
    }
}
```

Compose presets globally in `config/orbit.php` or per route (fully compatible with `php artisan route:cache`):

```php
use App\EdgeCache\Presets\CatalogFilters;
use HardImpact\Orbit\EdgeCache\Presets\NoQueryParameters;
use HardImpact\Orbit\EdgeCache\Presets\PaginationOnly;

Route::edgeCache(presets: [CatalogFilters::class])->get('/catalog', CatalogController::class);
Route::edgeCache(withoutPresets: [PaginationOnly::class])->get('/about', AboutController::class);
Route::edgeCache(onlyPresets: [NoQueryParameters::class])->get('/strict', StrictController::class);
```

## Fluent Controller Helpers & Model Invalidation

Attach tags, override TTL, opt into caching `301`/`308`/`404`, or bypass caching dynamically from controllers:

```php
use HardImpact\Orbit\Facades\EdgeCache;

EdgeCache::tag('overview:articles', "article:{$article->id}");
EdgeCache::ttl(600);
EdgeCache::bypass(); // skip caching for this response
```

Opt-in Eloquent invalidation (waits for `DB::afterCommit()`, fail-open logging on network errors):

```php
use HardImpact\Orbit\EdgeCache\Concerns\PurgesEdgeCache;
use HardImpact\Orbit\EdgeCache\Contracts\HasEdgeCacheTags;
use HardImpact\Orbit\Facades\EdgeCache;
use Illuminate\Database\Eloquent\Model;

final class Article extends Model implements HasEdgeCacheTags
{
    use PurgesEdgeCache;

    public function edgeCacheTags(): array
    {
        return array_values(array_filter([
            EdgeCache::pathTag('/articles/'.$this->slug),
            $this->wasChanged('slug') ? EdgeCache::pathTag('/articles/'.$this->getOriginal('slug')) : null,
            'overview:articles',
            'seo',
        ]));
    }
}
```

Manual purging from PHP:

```php
use HardImpact\Orbit\Facades\EdgeCache;

EdgeCache::purgeSite();                                  // soft purge (default)
EdgeCache::purgeSite(soft: false);                       // hard purge
EdgeCache::purgeTags(['overview:articles', 'seo']);      // hard purge by tag
EdgeCache::purgePaths(['/', '/articles/hello-orbit']);   // hard purge via Varnish's auto path:<path> tag
```

## Artisan Command

```bash
# Soft-purge the entire site (default for full-site purges)
php artisan orbit:cache:purge

# Hard-purge the entire site
php artisan orbit:cache:purge --hard

# Hard-purge specific tags and/or paths
php artisan orbit:cache:purge --tags=overview:articles,seo --paths=/,/articles

# Soft-purge specific tags
php artisan orbit:cache:purge --tags=overview:articles --soft

# Exit 0 in environments without ORBIT_EDGE_CACHE_TOKEN
php artisan orbit:cache:purge --allow-unconfigured
```

> **Why no cache warmer?** Orbit's default model is **lazy on-demand refresh** via soft purge + Varnish `grace` (24h). Visitors receive instant stale responses while Varnish refreshes only pages that actually get traffic, avoiding deploy spikes on ingress.

## Built-in Details

- **Weak `ETag` (`W/"<xxh128>"`):** Enabled by default on cacheable `200` `GET` responses (`'etag' => true`). Because Orbit Varnish delivers `Cache-Control: public, max-age=0, must-revalidate` so purges apply immediately, browsers send `If-None-Match` and Varnish serves `304 Not Modified` (0 body bytes) directly from RAM.
- **Inertia `Vary`:** Automatically appends `Vary: X-Inertia, X-Inertia-Version` when `inertiajs/inertia-laravel` is installed (configurable via `orbit.edge_cache.vary_inertia`).
- **Livewire / Filament worker safety:** Resets `Livewire\Features\SupportAutoInjectedAssets\SupportAutoInjectedAssets` static flags on stateless requests so `/admin` requests on the same FrankenPHP worker never leak `data-csrf` scripts into public cached HTML.
- **Opt-in `301` / `308` / `404` caching:** Defaults strictly to `[200]`. Configure `orbit.edge_cache.cacheable_statuses` or pass `statuses: [200, 301, 308, 404]` per route to cache permanent redirects or stateless 404s in Varnish (`5xx` is never cached).
- **Debug skip header:** When `APP_DEBUG=true`, skipped responses include `X-Orbit-Edge-Cache-Skip` (`disabled`, `bypass`, `method`, `auth`, `status`, `set-cookie`, or `query`). Omitted in production when `APP_DEBUG=false`.

## Stateless Recipes

- **Flash banners on public redirects:** Instead of flashing to the session before redirecting to a cached page, redirect with an explicit allowlisted query parameter (e.g. `/?unsubscribed=1`) via a custom `AllowQueryParameters` preset so both versions cache independently.
- **Intra-request data without sessions:** Use Laravel's `Context` facade (`Context::addHidden(...)`) or `$request->attributes` instead of `session()` for passing data between middleware, controllers, and views.
- **Public forms:** Either keep form pages outside `Route::edgeCache()` (normal stateful `web` routes with CSRF), or replace session-backed CSRF on unauthenticated lead/newsletter forms with a client-side challenge such as Cloudflare Turnstile.
- **First-party cookies:** Because Orbit Varnish passes requests carrying non-ignored cookies straight to origin, store anonymous preferences (like dark-mode `appearance`) in `localStorage` rather than a cookie — or add the cookie name to `varnish_ignore_cookies` in your ingress node settings.

## Testing

```php
use HardImpact\Orbit\Facades\EdgeCache;

it('purges article tags on save', function (): void {
    EdgeCache::fake();

    $article = Article::factory()->create(['slug' => 'hello']);

    EdgeCache::assertPurgedTags(['path:/articles/hello', 'overview:articles', 'seo'], soft: false);
    EdgeCache::assertPurgedCount(1);
});

it('marks public articles cacheable', function (): void {
    $this->get('/articles?page=2')
        ->assertOk()
        ->assertEdgeCacheable(3600)
        ->assertEdgeCacheTags(['site-shell', 'overview:articles']);

    $this->get('/articles?preview=1')
        ->assertOk()
        ->assertNotEdgeCacheable('query');
});
```

## Quality Checks

```bash
composer check # pint --test + phpstan (level 9) + pest
```

## License

MIT — see [LICENSE](LICENSE).
