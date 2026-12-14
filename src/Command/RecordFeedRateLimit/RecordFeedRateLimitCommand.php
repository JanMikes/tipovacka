<?php

declare(strict_types=1);

namespace App\Command\RecordFeedRateLimit;

use Symfony\Component\Uid\Uuid;

/**
 * Remember that a source's provider answered „too many requests", so the next
 * sync passes can tell a single refusal from a lasting one.
 */
final readonly class RecordFeedRateLimitCommand
{
    public function __construct(
        public Uuid $matchSourceId,
    ) {
    }
}
