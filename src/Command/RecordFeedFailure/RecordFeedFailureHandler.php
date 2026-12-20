<?php

declare(strict_types=1);

namespace App\Command\RecordFeedFailure;

use App\Repository\MatchSourceRepository;
use Psr\Clock\ClockInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RecordFeedFailureHandler
{
    public function __construct(
        private MatchSourceRepository $matchSourceRepository,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(RecordFeedFailureCommand $command): void
    {
        $this->matchSourceRepository
            ->get($command->matchSourceId)
            ->markFeedFailed(\DateTimeImmutable::createFromInterface($this->clock->now()));
    }
}
