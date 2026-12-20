<?php

declare(strict_types=1);

namespace App\Command\RecordFeedFailure;

use Symfony\Component\Uid\Uuid;

/**
 * Remember that fetching a source failed, so the next sync passes wait longer and
 * longer before they ask the provider again.
 */
final readonly class RecordFeedFailureCommand
{
    public function __construct(
        public Uuid $matchSourceId,
    ) {
    }
}
