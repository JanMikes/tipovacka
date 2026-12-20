<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Feed;

use App\Entity\MatchSource;
use App\Enum\FeedMatchStatus;
use App\Enum\FeedProvider;
use App\Exception\FeedPayloadInvalid;
use App\Exception\FeedRateLimited;
use App\Service\Feed\FacrMatchDataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * Locks the shape of the FAČR soutěž page we scrape. `payload/facr-*.html` are real
 * responses fetched 2026-12-20, cut down to a few rows (Chance Liga, ČPP 6. liga sk. B).
 * If IS FAČR changes its pages again, refresh these files first.
 */
final class FacrMatchDataProviderTest extends TestCase
{
    private const string NOW = '2026-12-20 12:00:00 UTC';

    /** @var list<array{method: string, body: array<string, string>, cookie: string}> */
    private array $requests = [];

    public function testReadsBothTabsIntoSnapshots(): void
    {
        $snapshots = $this->fetch([$this->program(), $this->results()]);

        self::assertCount(5, $snapshots);

        $upcoming = $snapshots[0];
        self::assertSame('c839f76e-cfcc-4076-83bd-cb3c19cf12e5', $upcoming->externalId);
        self::assertSame('Fotbalový klub Pardubice a.s.', $upcoming->homeTeamName, 'the club number is not part of the name');
        self::assertSame('SK Sigma Olomouc, a.s.', $upcoming->awayTeamName);
        // 30.01.2027 15:00 Prague (CET, +01:00) is 14:00 UTC.
        self::assertSame('2027-01-30 14:00:00', $upcoming->kickoffUtc->format('Y-m-d H:i:s'));
        self::assertSame(FeedMatchStatus::Scheduled, $upcoming->status);
        self::assertNull($upcoming->homeScore);
        self::assertSame('Stadion A.Košťála, Pardubice', $upcoming->venue);

        $played = $snapshots[2];
        self::assertSame('f64922a5-a7f0-42db-ac7b-7cb2f64f8ecb', $played->externalId);
        self::assertSame(FeedMatchStatus::Finished, $played->status);
        self::assertSame([0, 6], [$played->homeScore, $played->awayScore]);
        self::assertNull($played->events, 'FAČR is score-only — a null sheet must never wipe manual scorers');
    }

    public function testACalledOffMatchIsNeverGuessed(): void
    {
        $calledOff = $this->fetch([$this->program(), $this->results()])[3];

        self::assertSame(FeedMatchStatus::Unknown, $calledOff->status);
        self::assertSame('Nezahájeno | uzavřen', $calledOff->rawStatus);
    }

    public function testTheNoteIsNotPartOfTheVenue(): void
    {
        self::assertSame('Libhošť - tráva', $this->fetch([$this->program(), $this->results()])[4]->venue);
    }

    public function testAnOpenReportWithAScoreIsFinished(): void
    {
        $results = str_replace('>uzavřen<', '>neuzavřen<', $this->results());

        self::assertSame(FeedMatchStatus::Finished, $this->fetch([$this->program(), $results])[2]->status);
    }

    public function testAStruckOutMatchIsReportedAsCancelled(): void
    {
        $program = $this->replaceFirst("class='utkani-radek'", "class='utkani-radek zruseno'", $this->program());

        self::assertSame(FeedMatchStatus::Cancelled, $this->fetch([$program, $this->results()])[0]->status);
    }

    public function testAMatchWithoutADateIsSkipped(): void
    {
        $program = $this->replaceFirst('class="datum"', 'class="datum bez-terminu"', $this->program());

        self::assertCount(4, $this->fetch([$program, $this->results()]));
    }

    public function testTabsArePostbacksCarryingTheFormStateAndTheSession(): void
    {
        $this->fetch([$this->program(), $this->results()]);

        self::assertSame(['GET', 'POST'], array_column($this->requests, 'method'));
        self::assertSame('ctl00$MainContent$btnVysledky', $this->requests[1]['body']['__EVENTTARGET']);
        self::assertSame('state-facr-2026-12-20-program', $this->requests[1]['body']['__VIEWSTATE']);
        self::assertSame('ASP.NET_SessionId=abc', $this->requests[1]['cookie']);
    }

    public function testTheFirstPollOfTheDayReadsEveryPage(): void
    {
        $source = $this->source('2026-12-19 22:59:00 UTC'); // 23:59 in Prague, the day before

        $snapshots = $this->fetch([$this->program(4), $this->results(4), $this->resultsPage2(4)], $source);

        self::assertCount(6, $snapshots);
        self::assertSame('ctl00$MainContent$rptStranky$ctl01$ctl00', $this->requests[2]['body']['__EVENTTARGET']);
    }

    public function testLaterPollsReadOnlyTheFirstPageOfEachTab(): void
    {
        self::assertCount(5, $this->fetch([$this->program(4), $this->results(4)], $this->source('2026-12-20 11:00:00 UTC')));
        self::assertCount(2, $this->requests);
    }

    public function testLaterPollsGoBackToTheOldestMatchStillAwaitingItsResult(): void
    {
        $source = $this->source('2026-12-20 11:00:00 UTC');

        // The oldest result on page 1 is of 31. 10.
        $this->fetch([$this->program(4), $this->results(4)], $source, new \DateTimeImmutable('2026-11-07 13:00:00 UTC'));
        self::assertCount(2, $this->requests, 'page 1 reaches far enough');

        $this->fetch([$this->program(4), $this->results(4), $this->resultsPage2(4)], $source, new \DateTimeImmutable('2026-10-20 13:00:00 UTC'));
        self::assertCount(3, $this->requests);
    }

    public function testAnEmptyTabIsNotRequested(): void
    {
        $program = $this->program(0);

        self::assertCount(2, $this->fetch([$program]));
    }

    public function testTooManyRequestsIsARateLimitNotABrokenFeed(): void
    {
        $this->expectException(FeedRateLimited::class);

        $this->fetch([new MockResponse('', ['http_code' => 429])]);
    }

    public function testPageWithoutFixturesFailsLoudly(): void
    {
        $this->expectException(FeedPayloadInvalid::class);

        $this->fetch(['<html><body><p>Soutěž nenalezena</p></body></html>']);
    }

    public function testATabThatPromisesMatchesButShowsNoneFailsLoudly(): void
    {
        $this->expectExceptionMessage('0 of 2 matches');
        $this->expectException(FeedPayloadInvalid::class);

        $this->fetch([str_replace('utkani-radek', 'zapas-radek', $this->program())]);
    }

    public function testAMissingPageFailsLoudly(): void
    {
        $this->expectException(FeedPayloadInvalid::class);

        $this->fetch([str_replace('class="page-link"', 'class="strana"', str_replace('Program (2)', 'Program (98)', $this->program()))]);
    }

    public function testMissingFeedRefFailsBeforeAnyRequest(): void
    {
        $this->expectException(FeedPayloadInvalid::class);

        $this->fetch([], FeedSourceFactory::create(FeedProvider::Facr, ' '));
    }

    /**
     * @param list<string|MockResponse> $pages
     *
     * @return list<\App\Service\Feed\MatchSnapshot>
     */
    private function fetch(array $pages, ?MatchSource $source = null, ?\DateTimeImmutable $awaitingResultSince = null): array
    {
        $this->requests = [];
        $client = new MockHttpClient(function (string $method, string $url, array $options) use (&$pages): MockResponse {
            parse_str(is_string($options['body'] ?? null) ? $options['body'] : '', $body);
            /** @var array<string, string> $body */
            $cookie = $options['normalized_headers']['cookie'][0] ?? '';
            $this->requests[] = ['method' => $method, 'body' => $body, 'cookie' => str_replace('Cookie: ', '', $cookie)];
            $page = array_shift($pages);
            self::assertNotNull($page, 'one request too many: '.$url);

            return $page instanceof MockResponse ? $page : new MockResponse($page, ['response_headers' => [
                'content-type' => 'text/html; charset=utf-8',
                'set-cookie' => 'ASP.NET_SessionId=abc; path=/; HttpOnly',
            ]]);
        });

        $snapshots = new FacrMatchDataProvider($client, new MockClock(self::NOW))
            ->fetchMatches($source ?? FeedSourceFactory::create(FeedProvider::Facr, 'guid-1'), $awaitingResultSince);
        self::assertSame([], $pages, 'a page was never requested');

        return $snapshots;
    }

    private function source(string $polledAt): MatchSource
    {
        $source = FeedSourceFactory::create(FeedProvider::Facr, 'guid-1');
        $source->markFeedPolled(new \DateTimeImmutable($polledAt));

        return $source;
    }

    /** The default tab; the counters are set to the rows the trimmed file really has. */
    private function program(int $results = 3): string
    {
        return str_replace(['Program (98)', 'Výsledky (142)'], ['Program (2)', sprintf('Výsledky (%d)', $results)], $this->payload('program'));
    }

    private function results(int $total = 3): string
    {
        return str_replace('Výsledky (92)', sprintf('Výsledky (%d)', $total), $this->payload('results'));
    }

    private function resultsPage2(int $total): string
    {
        return str_replace('Výsledky (142)', sprintf('Výsledky (%d)', $total), $this->payload('results-page-2'));
    }

    private function payload(string $name): string
    {
        $html = file_get_contents(sprintf('%s/payload/facr-2026-12-20-%s.html', __DIR__, $name));
        self::assertIsString($html);

        return $html;
    }

    private function replaceFirst(string $search, string $replace, string $subject): string
    {
        $position = strpos($subject, $search);
        self::assertNotFalse($position);

        return substr_replace($subject, $replace, $position, strlen($search));
    }
}
