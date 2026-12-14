<?php

declare(strict_types=1);

namespace App\Exception;

/**
 * The provider refused this fetch with HTTP 429. Transient by nature: the source
 * stays due, so the next pass simply asks again — FeedSyncRunner fails the pass
 * only once the refusals have lasted.
 */
final class FeedRateLimited extends \RuntimeException
{
    public static function by(string $provider): self
    {
        return new self(sprintf('%s is rate limiting us (HTTP 429).', $provider));
    }
}
