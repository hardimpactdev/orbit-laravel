<?php

declare(strict_types=1);

namespace HardImpact\Orbit\EdgeCache;

final readonly class PurgeResult
{
    /**
     * @param  list<string>  $tags
     */
    public function __construct(
        public bool $ok,
        public bool $skipped,
        public ?int $purged,
        public bool $soft,
        public array $tags = [],
        public ?int $status = null,
        public ?string $error = null,
    ) {}

    /**
     * @param  list<string>  $tags
     */
    public static function succeeded(int $purged, bool $soft, array $tags = [], int $status = 200): self
    {
        return new self(
            ok: true,
            skipped: false,
            purged: $purged,
            soft: $soft,
            tags: $tags,
            status: $status,
        );
    }

    /**
     * @param  list<string>  $tags
     */
    public static function skipped(bool $soft, array $tags = [], ?string $reason = null): self
    {
        return new self(
            ok: false,
            skipped: true,
            purged: null,
            soft: $soft,
            tags: $tags,
            error: $reason,
        );
    }

    /**
     * @param  list<string>  $tags
     */
    public static function failed(bool $soft, array $tags = [], ?int $status = null, ?string $error = null): self
    {
        return new self(
            ok: false,
            skipped: false,
            purged: null,
            soft: $soft,
            tags: $tags,
            status: $status,
            error: $error,
        );
    }

    public function isSitePurge(): bool
    {
        return $this->tags === [];
    }
}
