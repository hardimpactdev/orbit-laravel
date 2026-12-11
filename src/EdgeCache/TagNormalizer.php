<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache;

use HardImpact\Orbit\EdgeCache\Contracts\HasEdgeCacheTags;
use InvalidArgumentException;

final class TagNormalizer
{
    private const int MAX_TAG_LENGTH = 256;

    /**
     * @param  string|HasEdgeCacheTags|iterable<mixed>|null  ...$inputs
     * @return list<string>
     */
    public static function normalize(string|HasEdgeCacheTags|iterable|null ...$inputs): array
    {
        $tags = [];

        foreach ($inputs as $input) {
            self::collect($input, $tags);
        }

        return array_values(array_unique($tags));
    }

    /**
     * Convert a URL or relative path to Orbit Varnish's automatic `path:<path>` xkey tag.
     */
    public static function pathTag(string $path): string
    {
        $trimmed = trim($path);

        if ($trimmed === '' || $trimmed === '/') {
            return 'path:/';
        }

        if (str_starts_with($trimmed, 'http://') || str_starts_with($trimmed, 'https://') || str_starts_with($trimmed, '//')) {
            $parsed = parse_url($trimmed, PHP_URL_PATH);
            $trimmed = is_string($parsed) ? $parsed : '/';
        } else {
            $withoutFragment = explode('#', $trimmed, 2)[0];
            $trimmed = explode('?', $withoutFragment, 2)[0];
        }

        $normalized = '/'.ltrim($trimmed, '/');

        self::assertValidTag("path:{$normalized}");

        return "path:{$normalized}";
    }

    /**
     * Split a raw space-separated `xkey` header value into normalized tags.
     *
     * @return list<string>
     */
    public static function fromHeader(?string $header): array
    {
        if ($header === null || trim($header) === '') {
            return [];
        }

        $parts = preg_split('/\s+/', trim($header));

        if (! is_array($parts)) {
            return [];
        }

        return self::normalize($parts);
    }

    /**
     * @param  list<string>  $tags
     */
    private static function collect(mixed $input, array &$tags): void
    {
        if ($input === null) {
            return;
        }

        if ($input instanceof HasEdgeCacheTags) {
            foreach ($input->edgeCacheTags() as $tag) {
                self::collect($tag, $tags);
            }

            return;
        }

        if (is_iterable($input)) {
            foreach ($input as $item) {
                self::collect($item, $tags);
            }

            return;
        }

        if (! is_string($input)) {
            throw new InvalidArgumentException(sprintf(
                'Edge cache tags must be strings or instances of %s, %s given.',
                HasEdgeCacheTags::class,
                get_debug_type($input),
            ));
        }

        $trimmed = trim($input);

        if ($trimmed === '') {
            return;
        }

        self::assertValidTag($trimmed);

        $tags[] = $trimmed;
    }

    private static function assertValidTag(string $tag): void
    {
        if (strlen($tag) > self::MAX_TAG_LENGTH) {
            throw new InvalidArgumentException("Edge cache tag [{$tag}] exceeds the maximum length of ".self::MAX_TAG_LENGTH.' bytes.');
        }

        if (preg_match('/[\x00-\x20\x7F]/', $tag) === 1) {
            throw new InvalidArgumentException("Edge cache tag [{$tag}] must not contain whitespace or control characters.");
        }
    }
}
