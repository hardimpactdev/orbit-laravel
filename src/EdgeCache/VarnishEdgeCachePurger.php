<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache;

use HardImpact\Orbit\EdgeCache\Contracts\EdgeCachePurger;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Uri;
use RuntimeException;
use Throwable;

final readonly class VarnishEdgeCachePurger implements EdgeCachePurger
{
    public const string PURGE_PATH = '/_orbit/edge-cache/purge';

    public const string TOKEN_HEADER = 'X-Orbit-Cache-Purge-Token';

    public const string KEYS_HEADER = 'X-Purge-Keys';

    public const string SOFT_HEADER = 'X-Purge-Soft';

    public const int MAX_KEYS_PER_REQUEST = 100;

    public function configured(): bool
    {
        return $this->purgeUrl() !== null && $this->purgeToken() !== null;
    }

    public function purgeUrl(): ?string
    {
        $configured = config('orbit.edge_cache.purge.url');

        if (is_string($configured) && trim($configured) !== '') {
            return trim($configured);
        }

        $appUrl = config('app.url');

        if (! is_string($appUrl) || trim($appUrl) === '') {
            return null;
        }

        $trimmed = rtrim(trim($appUrl), '/');
        $uri = Uri::of($trimmed);

        if ($uri->scheme() === null || $uri->host() === null) {
            return null;
        }

        return $trimmed.self::PURGE_PATH;
    }

    public function purgeToken(): ?string
    {
        $token = config('orbit.edge_cache.purge.token');

        if (! is_string($token) || trim($token) === '') {
            return null;
        }

        return trim($token);
    }

    public function purgeSite(bool $soft = true, bool $throw = false): PurgeResult
    {
        return $this->sendPurge([], $soft, $throw);
    }

    /**
     * @param  list<string>  $tags
     */
    public function purgeTags(array $tags, bool $soft = false, bool $throw = false): PurgeResult
    {
        $normalized = TagNormalizer::normalize($tags);

        if ($normalized === []) {
            return PurgeResult::succeeded(purged: 0, soft: $soft, tags: []);
        }

        if (! $this->configured()) {
            return PurgeResult::skipped(
                soft: $soft,
                tags: $normalized,
                reason: 'Orbit edge cache purging is not configured (set ORBIT_EDGE_CACHE_TOKEN).',
            );
        }

        $totalPurged = 0;
        $lastStatus = 200;

        foreach (array_chunk($normalized, self::MAX_KEYS_PER_REQUEST) as $chunk) {
            $result = $this->sendPurge($chunk, $soft, $throw);

            if (! $result->ok) {
                return PurgeResult::failed(
                    soft: $soft,
                    tags: $normalized,
                    status: $result->status,
                    error: $result->error,
                );
            }

            $totalPurged += $result->purged ?? 0;
            $lastStatus = $result->status ?? $lastStatus;
        }

        return PurgeResult::succeeded(
            purged: $totalPurged,
            soft: $soft,
            tags: $normalized,
            status: $lastStatus,
        );
    }

    /**
     * @param  list<string>  $keys
     */
    private function sendPurge(array $keys, bool $soft, bool $throw): PurgeResult
    {
        $url = $this->purgeUrl();
        $token = $this->purgeToken();

        if ($url === null || $token === null) {
            return PurgeResult::skipped(
                soft: $soft,
                tags: $keys,
                reason: 'Orbit edge cache purging is not configured (set ORBIT_EDGE_CACHE_TOKEN).',
            );
        }

        $timeout = max(1, config()->integer('orbit.edge_cache.purge.timeout', 5));

        $headers = [
            self::TOKEN_HEADER => $token,
        ];

        if ($keys !== []) {
            $headers[self::KEYS_HEADER] = implode(' ', $keys);
        }

        if ($soft) {
            $headers[self::SOFT_HEADER] = '1';
        }

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders($headers)
                ->post($url);

            if (! $response->successful()) {
                $message = $this->errorMessageForResponse($response, $url);

                if ($throw) {
                    throw new RuntimeException($message);
                }

                Log::warning('Orbit edge cache purge returned an unsuccessful status.', [
                    'url' => $url,
                    'status' => $response->status(),
                    'tags' => $keys,
                    'soft' => $soft,
                ]);

                return PurgeResult::failed(
                    soft: $soft,
                    tags: $keys,
                    status: $response->status(),
                    error: $message,
                );
            }

            return PurgeResult::succeeded(
                purged: $this->extractPurgedCount($response),
                soft: $soft,
                tags: $keys,
                status: $response->status(),
            );
        } catch (Throwable $exception) {
            if ($throw) {
                throw $exception;
            }

            Log::warning('Orbit edge cache purge failed.', [
                'url' => $url,
                'error' => $exception->getMessage(),
                'tags' => $keys,
                'soft' => $soft,
            ]);

            return PurgeResult::failed(
                soft: $soft,
                tags: $keys,
                error: $exception->getMessage(),
            );
        }
    }

    private function extractPurgedCount(Response $response): int
    {
        $purged = $response->json('purged');

        if (is_int($purged)) {
            return $purged;
        }

        if (is_string($purged) && ctype_digit($purged)) {
            return (int) $purged;
        }

        $message = $response->json('message');

        if (is_string($message) && preg_match('/(\d+)/', $message, $matches) === 1) {
            return (int) $matches[1];
        }

        return 0;
    }

    private function errorMessageForResponse(Response $response, string $url): string
    {
        $status = $response->status();

        if ($status === 404) {
            return "Orbit edge cache purge returned HTTP 404 from [{$url}]. Verify edge caching is enabled on the Route, the purge URL is correct, and ORBIT_EDGE_CACHE_TOKEN matches the Route token.";
        }

        $body = trim($response->body());
        $suffix = $body !== '' ? ": {$body}" : '';

        return "Orbit edge cache purge returned HTTP {$status} from [{$url}]{$suffix}";
    }
}
