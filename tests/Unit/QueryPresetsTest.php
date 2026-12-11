<?php

declare(strict_types=1);

use HardImpact\Orbit\EdgeCache\Presets\AllowQueryParameters;
use HardImpact\Orbit\EdgeCache\Presets\NoQueryParameters;
use HardImpact\Orbit\EdgeCache\Presets\PaginationOnly;
use HardImpact\Orbit\EdgeCache\Presets\TrackingParameters;
use HardImpact\Orbit\Tests\Fixtures\CustomFilterPreset;
use Illuminate\Http\Request;

it('rejects every query parameter with NoQueryParameters', function (): void {
    $preset = new NoQueryParameters;
    $request = Request::create('/articles?page=2');

    expect($preset->allows('page', '2', $request))->toBeFalse()
        ->and($preset->allows('utm_source', 'hn', $request))->toBeFalse();
});

it('allows only valid positive integer page values with PaginationOnly', function (): void {
    $preset = new PaginationOnly;
    $bounded = new PaginationOnly(maxPage: 50);
    $request = Request::create('/articles');

    expect($preset->allows('page', '1', $request))->toBeTrue()
        ->and($preset->allows('page', '42', $request))->toBeTrue()
        ->and($preset->allows('page', '0', $request))->toBeFalse()
        ->and($preset->allows('page', '01', $request))->toBeFalse()
        ->and($preset->allows('page', '-2', $request))->toBeFalse()
        ->and($preset->allows('page', 'two', $request))->toBeFalse()
        ->and($preset->allows('page', ['2'], $request))->toBeFalse()
        ->and($preset->allows('other', '2', $request))->toBeFalse()
        ->and($bounded->allows('page', '50', $request))->toBeTrue()
        ->and($bounded->allows('page', '51', $request))->toBeFalse();
});

it('allows Orbit stripped tracking parameters with TrackingParameters', function (): void {
    $preset = new TrackingParameters;
    $request = Request::create('/');

    expect($preset->allows('utm_source', 'newsletter', $request))->toBeTrue()
        ->and($preset->allows('utm_campaign', 'launch', $request))->toBeTrue()
        ->and($preset->allows('fbclid', 'abc123', $request))->toBeTrue()
        ->and($preset->allows('gclid', 'xyz789', $request))->toBeTrue()
        ->and($preset->allows('mc_cid', '111', $request))->toBeTrue()
        ->and($preset->allows('mc_eid', '222', $request))->toBeTrue()
        ->and($preset->allows('utm_', 'empty-suffix', $request))->toBeFalse()
        ->and($preset->allows('fbclid', ['array'], $request))->toBeFalse()
        ->and($preset->allows('preview', '1', $request))->toBeFalse();
});

it('validates custom query parameter rules via AllowQueryParameters and subclasses', function (): void {
    $inline = new AllowQueryParameters([
        'tag',
        'year' => '/^20[0-9]{2}$/',
        'featured' => static fn (mixed $value): bool => $value === '1',
    ]);
    $request = Request::create('/articles');

    expect($inline->allows('tag', 'laravel', $request))->toBeTrue()
        ->and($inline->allows('tag', '', $request))->toBeFalse()
        ->and($inline->allows('tag', ['laravel'], $request))->toBeFalse()
        ->and($inline->allows('year', '2026', $request))->toBeTrue()
        ->and($inline->allows('year', '1999', $request))->toBeFalse()
        ->and($inline->allows('featured', '1', $request))->toBeTrue()
        ->and($inline->allows('featured', '0', $request))->toBeFalse()
        ->and($inline->allows('unknown', '1', $request))->toBeFalse();

    $custom = new CustomFilterPreset;

    expect($custom->allows('category', 'nieuws-2026', $request))->toBeTrue()
        ->and($custom->allows('category', 'bad value!', $request))->toBeFalse()
        ->and($custom->allows('sort', 'latest', $request))->toBeTrue()
        ->and($custom->allows('preview', '1', $request))->toBeFalse();
});
