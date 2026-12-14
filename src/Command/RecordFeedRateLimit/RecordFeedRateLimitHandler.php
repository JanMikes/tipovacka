<?php

declare(strict_types=1);

namespace App\Command\RecordFeedRateLimit;

use App\Repository\MatchSourceRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RecordFeedRateLimitHandler
{
    public function __construct(
        private MatchSourceRepository $matchSourceRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordFeedRateLimitCommand $command): void
    {
        $this->matchSourceRepository
            ->get($command->matchSourceId)
            ->markFeedRateLimited(\DateTimeImmutable::createFromInterface($this->clock->now()));
    }
}
