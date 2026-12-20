<?php

declare(strict_types=1);

namespace App\Service\Feed;

use App\Entity\MatchSource;
use App\Enum\FeedMatchStatus;
use App\Enum\FeedProvider;
use App\Exception\FeedPayloadInvalid;
use App\Exception\FeedRateLimited;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * FAČR IS (is.fotbal.cz) — the free system of record for every Czech soutěž.
 *
 * `feedRef` is the soutěž detail GUID. Since the redesign of 2026-12-15 the page
 *
 *   /public/souteze/souteze-detail/?req=<GUID>&sport=fotbal
 *
 * splits the season into two tabs, „Program (98)" (next kickoff first) and
 * „Výsledky (142)" (latest first), 50 matches a page. Tabs and pages are ASP.NET
 * postbacks: POST the hidden fields of the last page back with the link's target.
 * No login needed.
 *
 * A whole season is up to eight requests and FAČR answers HTTP 429 when asked too
 * often, so the whole season is read once a day (moved fixtures, corrected results)
 * and every other poll reads the first page of each tab — plus as many pages of
 * results as it takes to reach the oldest match still awaiting one.
 *
 * Each fixture is a `<tr class="utkani-radek">`; cells are found by class, because
 * a competition with video carries an extra column. `zruseno` on the row = a match
 * struck out after a team withdrew. Our externalId is the `zapas=<GUID>` of its links.
 *
 * SCORE-ONLY provider: the zápis o utkání (the one place goal scorers live) is
 * behind the login, so snapshots carry `events: null` and manually entered
 * scorers are never overwritten. See FeedProvider::reportsScorers().
 */
final readonly class FacrMatchDataProvider implements MatchDataProvider
{
    private const string BASE_URL = 'https://is.fotbal.cz/public/souteze/souteze-detail/';

    /** FAČR renders every date in Prague wall-clock time; we store UTC. */
    private const string SOURCE_TIMEZONE = 'Europe/Prague';

    private const int TIMEOUT_SECONDS = 30;

    private const string TAB_PROGRAM = 'MainContent_btnProgram';
    private const string TAB_RESULTS = 'MainContent_btnVysledky';

    /** No soutěž comes near this (50 matches a page); it only stops a pager that never ends. */
    private const int MAX_PAGES = 20;

    public function __construct(
        private HttpClientInterface $httpClient,
        private ClockInterface $clock,
    ) {
    }

    public static function provides(): FeedProvider
    {
        return FeedProvider::Facr;
    }

    public function fetchMatches(MatchSource $source, ?\DateTimeImmutable $awaitingResultSince = null): array
    {
        $competitionGuid = trim((string) $source->feedRef);

        if ('' === $competitionGuid) {
            throw FeedPayloadInvalid::missingFeedRef(self::provides()->label(), 'soutěž detail GUID');
        }

        $wholeSeason = $this->isFirstPollOfTheDay($source);
        $cookies = [];
        $page = $this->request($competitionGuid, null, $cookies);
        $snapshots = [];
        $rowCount = 0;

        foreach ([self::TAB_PROGRAM, self::TAB_RESULTS] as $tab) {
            $link = $page->filterXPath(sprintf('descendant-or-self::a[@id="%s"]', $tab));

            if (0 === $link->count() || 1 !== preg_match('/\((\d+)\)/', $link->text(''), $matches)) {
                // A wrong GUID, or the next redesign: either way „0 matches, all
                // unchanged" would be a lie.
                throw FeedPayloadInvalid::emptyResponse(self::provides()->label(), $competitionGuid);
            }

            $expected = (int) $matches[1];

            if (0 === $expected) {
                continue;
            }

            if (!str_contains((string) $link->attr('class'), 'active')) {
                $page = $this->request($competitionGuid, $page, $cookies, (string) $link->attr('href'));
            }

            $read = 0;

            for ($pageNumber = 1; $pageNumber <= self::MAX_PAGES; ++$pageNumber) {
                $rows = $page->filterXPath('descendant-or-self::tr[contains(concat(" ", @class, " "), " utkani-radek ")]');

                if (0 === $rows->count()) {
                    throw FeedPayloadInvalid::unusableRows(self::provides()->label(), sprintf('%d of %d matches of a tab were readable — has the page changed?', $read, $expected));
                }

                $oldest = null;

                foreach ($rows as $row) {
                    $snapshot = $this->snapshotFromRow($rowCount++, new Crawler($row));
                    ++$read;

                    if (null !== $snapshot) {
                        // Keyed: a match played between two requests moves from one tab to the other.
                        $snapshots[$snapshot->externalId] = $snapshot;
                        $oldest = null === $oldest ? $snapshot->kickoffUtc : min($oldest, $snapshot->kickoffUtc);
                    }
                }

                if ($read >= $expected) {
                    break;
                }

                $owedFurtherBack = self::TAB_RESULTS === $tab
                    && null !== $awaitingResultSince
                    && (null === $oldest || $oldest >= $awaitingResultSince);

                if (!$wholeSeason && !$owedFurtherBack) {
                    break;
                }

                $next = $page->filterXPath(sprintf('descendant-or-self::a[@class="page-link"][normalize-space(.)="%d"]', $pageNumber + 1));

                if (0 === $next->count()) {
                    throw FeedPayloadInvalid::unusableRows(self::provides()->label(), sprintf('page %d is missing, %d of %d matches read — has the page changed?', $pageNumber + 1, $read, $expected));
                }

                $page = $this->request($competitionGuid, $page, $cookies, (string) $next->attr('href'));
            }
        }

        if ([] === $snapshots) {
            throw FeedPayloadInvalid::emptyResponse(self::provides()->label(), $competitionGuid);
        }

        return array_values($snapshots);
    }

    private function isFirstPollOfTheDay(MatchSource $source): bool
    {
        if (null === $source->feedPolledAt) {
            return true;
        }

        $prague = new \DateTimeZone(self::SOURCE_TIMEZONE);

        return $source->feedPolledAt->setTimezone($prague)->format('Y-m-d')
            !== $this->clock->now()->setTimezone($prague)->format('Y-m-d');
    }

    /**
     * The soutěž page, or — with a previous page and one of its links — the tab or
     * page that link leads to.
     *
     * @param array<string, string> $cookies the ASP.NET session, carried from request to request
     */
    private function request(string $competitionGuid, ?Crawler $previous, array &$cookies, string $href = ''): Crawler
    {
        $options = [
            'query' => ['req' => $competitionGuid, 'sport' => 'fotbal'],
            'timeout' => self::TIMEOUT_SECONDS,
            'headers' => ['Accept' => 'text/html'],
        ];

        if (null !== $previous) {
            if (1 !== preg_match("/__doPostBack\('([^']+)'/", $href, $matches)) {
                throw FeedPayloadInvalid::unusableRows(self::provides()->label(), sprintf('link "%s" is not a postback — has the page changed?', $href));
            }

            $fields = ['__EVENTTARGET' => $matches[1], '__EVENTARGUMENT' => ''];

            foreach ($previous->filterXPath('descendant-or-self::input[@type="hidden"]') as $input) {
                if ($input instanceof \DOMElement && '' !== $input->getAttribute('name')) {
                    $fields += [$input->getAttribute('name') => $input->getAttribute('value')];
                }
            }

            $options['body'] = $fields;
            // One reader, one request a second.
            $this->clock->sleep(1);
        }

        if ([] !== $cookies) {
            $options['headers']['Cookie'] = implode('; ', array_map(
                static fn (string $name, string $value): string => $name.'='.$value,
                array_keys($cookies),
                $cookies,
            ));
        }

        try {
            $response = $this->httpClient->request(null === $previous ? 'GET' : 'POST', self::BASE_URL, $options);

            // Intermittent since 2026-12-14, even at two requests an hour.
            if (429 === $response->getStatusCode()) {
                throw FeedRateLimited::by(self::provides()->label());
            }

            foreach ($response->getHeaders()['set-cookie'] ?? [] as $cookie) {
                [$name, $value] = explode('=', explode(';', $cookie, 2)[0], 2) + [1 => ''];
                $cookies[trim($name)] = trim($value);
            }

            return new Crawler($response->getContent());
        } catch (HttpExceptionInterface $e) {
            throw FeedPayloadInvalid::requestFailed(self::provides()->label(), $e->getMessage());
        }
    }

    /** Null for a fixture that has no date yet — the daily read picks it up once it gets one. */
    private function snapshotFromRow(int $index, Crawler $row): ?MatchSnapshot
    {
        $externalId = $this->externalId($row);

        if (null === $externalId) {
            throw FeedPayloadInvalid::invalidRow($index, 'no link carries the zápas GUID');
        }

        if ($this->byClass($row, 'bez-terminu')->count() > 0) {
            return null;
        }

        $teams = $this->byClass($row, 'tym-nazev');
        $homeTeam = $teams->count() > 0 ? $this->text($teams->eq(0)) : '';
        $awayTeam = $teams->count() > 1 ? $this->text($teams->eq(1)) : '';

        if ('' === $homeTeam || '' === $awayTeam) {
            throw FeedPayloadInvalid::invalidRow($index, 'missing home/away team');
        }

        $result = $this->text($this->byClass($row, 'col-vysledek'));
        $zapis = $this->text($this->byClass($row, 'zapis-stav'));
        $isStruckOut = str_contains((string) $row->attr('class'), 'zruseno');
        [$homeScore, $awayScore] = $this->score($this->text($this->byClass($row, 'skore')));
        // The cell's own text only: the poznámka (moved kickoffs, TV) is a child element.
        $venue = trim(implode(' ', $row->filterXPath('descendant-or-self::td[contains(concat(" ", @class, " "), " col-hriste ")]/text()')->extract(['_text'])));

        return new MatchSnapshot(
            externalId: $externalId,
            homeTeamName: $homeTeam,
            awayTeamName: $awayTeam,
            kickoffUtc: $this->kickoff($index, $this->text($this->byClass($row, 'datum'))),
            status: $isStruckOut ? FeedMatchStatus::Cancelled : $this->status($homeScore, $result, $zapis),
            homeScore: $homeScore,
            awayScore: $awayScore,
            // Score-only provider: never claim knowledge of the event sheet.
            events: null,
            venue: '' !== $venue ? $venue : null,
            rawStatus: sprintf('%s | %s%s', $result, $zapis, $isStruckOut ? ' | zrušeno' : ''),
        );
    }

    private function byClass(Crawler $node, string $class): Crawler
    {
        return $node->filterXPath(sprintf('descendant-or-self::*[contains(concat(" ", @class, " "), " %s ")]', $class));
    }

    /**
     * The zápas GUID from any `…?zapas=<GUID>` link in the row's action cell —
     * the same identifier the seed JSONs already store as `externalId`.
     */
    private function externalId(Crawler $row): ?string
    {
        /** @var list<string> $hrefs */
        $hrefs = $row->filterXPath('descendant-or-self::a')->extract(['href']);

        foreach ($hrefs as $href) {
            if (1 === preg_match('/[?&]zapas=([0-9a-f-]{36})/i', $href, $matches)) {
                return strtolower($matches[1]);
            }
        }

        return null;
    }

    /**
     * Derived from the score and the state of the zápis. Any combination we have NOT
     * seen becomes Unknown, so the synchronizer reports it instead of guessing. One
     * such case is known: „Nezahájeno" with a closed zápis — a match that was called
     * off; what becomes of its tips is a human decision.
     */
    private function status(?int $homeScore, string $result, string $zapis): FeedMatchStatus
    {
        return match (true) {
            // „– : –" + „nezahájen" — the ordinary future fixture.
            null === $homeScore && 'nezahájen' === $zapis && 1 === preg_match('/^–\s*:\s*–$/u', $result) => FeedMatchStatus::Scheduled,
            // A score exists: the referee filed the result. „neuzavřen" only
            // means the report is still open for edits — the result is real and
            // a later correction re-evaluates cleanly (FeedSyncResult::corrected).
            null !== $homeScore && in_array($zapis, ['uzavřen', 'neuzavřen'], true) => FeedMatchStatus::Finished,
            default => FeedMatchStatus::Unknown,
        };
    }

    private function kickoff(int $index, string $raw): \DateTimeImmutable
    {
        // „so 30.01.2027 15:00" — day name, date and time are separate elements.
        $dateAndTime = 1 === preg_match('/(\d{2}\.\d{2}\.\d{4})\s*(\d{2}:\d{2})/', $raw, $matches) ? $matches[1].' '.$matches[2] : $raw;

        // The leading „!" resets every field the format does not parse, so the
        // seconds come out 0 instead of inheriting the current wall clock.
        $kickoff = \DateTimeImmutable::createFromFormat(
            '!d.m.Y H:i',
            $dateAndTime,
            new \DateTimeZone(self::SOURCE_TIMEZONE),
        );

        if (false === $kickoff) {
            throw FeedPayloadInvalid::invalidRow($index, sprintf('unparseable kickoff "%s"', $raw));
        }

        return $kickoff->setTimezone(new \DateTimeZone('UTC'));
    }

    /**
     * „4 : 1" → [4, 1]; „– : –" → [null, null]. A penalty shootout sits in its own
     * element (`.penalty`) and is deliberately ignored — see the AET/pens note in
     * .docs/MATCH_DATA_FEEDS.md.
     *
     * @return array{int|null, int|null}
     */
    private function score(string $cell): array
    {
        if (1 !== preg_match('/^(\d+)\s*:\s*(\d+)/', $cell, $matches)) {
            return [null, null];
        }

        return [(int) $matches[1], (int) $matches[2]];
    }

    private function text(Crawler $cell): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $cell->text('')));
    }
}
