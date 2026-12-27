<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Aggregation;

use Closure;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use TomVondracek\RequestAnalytics\Tests\Support\Pipeline;

#[Group('database')]
final class DailyCapTest extends TestCase
{
    private Pipeline $pipeline;

    protected function setUp(): void
    {
        $this->pipeline = new Pipeline();
        $this->pipeline->analyticsDatabase()
            ->install();
    }

    protected function tearDown(): void
    {
        $this->pipeline->remove();
    }

    /**
     * A flood of made-up missing pages: of a day with more rows than the cap, the values with the
     * most requests stay, and the others are one row.
     */
    public function testDayWithTooManyRowsKeepsTheLargest(): void
    {
        $this->pipeline->notFound('2026-11-12', '/wp-login.php', 40);
        $this->pipeline->notFound('2026-11-12', '/old-program', 5, '/kapely');
        for ($index = 1; $index <= 5; ++$index) {
            $this->pipeline->notFound('2026-11-12', '/random-' . $index, 4);
        }

        $folded = $this->fold(3);

        self::assertSame(4, $folded, 'five rows became one');
        self::assertSame(['(other)', '/old-program', '/wp-login.php'], $this->paths());
    }

    /**
     * Values that arrive more often than the site's own do push them out of the list, but not out
     * of the totals.
     */
    public function testAHeavyFloodCostsNamesNotCounts(): void
    {
        $this->pipeline->notFound('2026-11-12', '/real', 5);
        for ($index = 1; $index <= 10; ++$index) {
            $this->pipeline->notFound('2026-11-12', '/flood-' . $index, 50);
        }

        self::assertSame(10, $this->fold(3));
        self::assertSame(['(other)'], $this->paths());
        self::assertSame(505, $this->pipeline->contentGapsReport()->brokenLinks('2026-11-12', '2026-11-12', 5)['requests']);
    }

    public function testDayWithinTheCapIsLeftAlone(): void
    {
        $this->pipeline->notFound('2026-11-12', '/a', 1);
        $this->pipeline->notFound('2026-11-12', '/b', 1);
        $this->pipeline->notFound('2026-11-12', '/c', 1);

        self::assertSame(0, $this->fold(3));
        self::assertSame(['/a', '/b', '/c'], $this->paths());
    }

    /**
     * Today is still counting (see testADayThatIsStillCountedHasAHigherLimit()); days long before
     * cannot change any more.
     */
    public function testOnlyTheDaysBeforeTodayAreChecked(): void
    {
        foreach (['2026-11-13', '2026-09-01'] as $day) {
            for ($index = 1; $index <= 5; ++$index) {
                $this->pipeline->notFound($day, '/random-' . $index, 1);
            }
        }

        self::assertSame(0, $this->fold(3));
        self::assertCount(10, $this->paths());
    }

    /**
     * Today is only capped once it has far more rows than a day may keep, and so is a day that a
     * backlog still adds to.
     */
    public function testADayThatIsStillCountedHasAHigherLimit(): void
    {
        foreach (['2026-11-13' => 8, '2026-11-12' => 9, '2026-11-10' => 9, '2026-09-01' => 9] as $day => $rows) {
            for ($index = 1; $index <= $rows; ++$index) {
                $this->pipeline->search($day, 'random ' . $index, 1);
            }
        }
        $terms = fn (string $day): int => count(array_filter($this->pipeline->database->rows($this->pipeline->database->tables->search()), static fn (array $row): bool => is_string($row['day']) && str_starts_with($row['day'], $day)));
        $cap = $this->pipeline->dailyCap(3, growingMaxRows: 8);

        self::assertSame(8 + 8, self::runAll($cap->stepsOfGrowingDays('2026-11-13')));
        self::assertSame([8, 1, 1, 9], array_map($terms, ['2026-11-13', '2026-11-12', '2026-11-10', '2026-09-01']), 'today is at the limit, not above it; September cannot change any more');

        $this->pipeline->search('2026-11-13', 'one more', 1);
        self::assertSame(8, self::runAll($cap->stepsOfGrowingDays('2026-11-13')));
        self::assertSame(1, $terms('2026-11-13'));
    }

    /**
     * Capped after every few hits or once at the end: the day has the same total, and the values
     * that come back are still there by name.
     */
    public function testCappingADaySeveralTimesKeepsItsTotals(): void
    {
        $tables = $this->pipeline->database->tables;
        $sum = fn (string $table): mixed => $this->pipeline->database->connection->fetchOne(sprintf("SELECT SUM(hits) FROM %s WHERE day = '2026-11-13'", $table));
        $this->pipeline->sources('2026-11-12', '/program', 50, 'referral', 'partner.example');
        $cap = $this->pipeline->dailyCap(4, growingMaxRows: 6);
        $totals = [
            'referral' => 0,
            'campaign' => 0,
        ];

        for ($round = 1; $round <= 5; ++$round) {
            for ($index = 1; $index <= 7; ++$index) {
                $channel = $index % 2 === 0 ? 'referral' : 'campaign';
                $this->pipeline->sources('2026-11-13', '/made-up-' . $round, $index, $channel, 'made up ' . $round . ' ' . $index);
                $this->pipeline->notFound('2026-11-13', '/random-' . $round . '-' . $index, 2);
                $totals[$channel] += $index;
            }
            if ($round === 3) {
                $this->pipeline->sources('2026-11-13', '/program', 2, 'referral', 'partner.example');
                $totals['referral'] += 2;
            }

            self::assertGreaterThan(0, self::runAll($cap->stepsOfGrowingDays('2026-11-13')));
            self::assertEquals(array_sum($totals), $sum($tables->sources()));
            self::assertEquals(14 * $round, $sum($tables->notFound()));
        }

        $report = $this->pipeline->sourcesReport()
            ->sources('2026-11-13', '2026-11-13', 1);
        self::assertEquals($totals, array_column($report['channels'], 'visits', 'channel'), 'also of each channel');
        self::assertSame(2, array_column($report['rows'], 'visits', 'source')['partner.example'] ?? null);
        self::assertSame(['(other)'], $this->paths());
    }

    public function testEachTableIsCappedOnItsOwn(): void
    {
        for ($index = 1; $index <= 5; ++$index) {
            $this->pipeline->search('2026-11-12', 'term ' . $index, $index);
        }
        $this->pipeline->notFound('2026-11-12', '/a', 1);

        self::assertSame(3, $this->fold(2));
        self::assertSame(['(other)', 'term 5'], array_column($this->pipeline->database->rows($this->pipeline->database->tables->search(), 'term'), 'term'));
        self::assertSame(['/a'], $this->paths());
    }

    /**
     * A year of a permanent flood would be two million missing pages. Once a day is older than any
     * window of the insights, it keeps the few hundred that come back.
     */
    public function testOldDaysKeepFewerMissingPages(): void
    {
        // 90 days before 13 November 2026 is 15 August.
        foreach (['2026-08-15', '2026-08-14', '2026-08-13', '2025-06-01'] as $day) {
            $this->pipeline->notFound($day, '/old-program', 1, '/kapely');
            $this->pipeline->search($day, 'term of ' . $day, 1);
            for ($index = 1; $index <= 9; ++$index) {
                $this->pipeline->notFound($day, '/random-' . $day . '-' . $index, 1);
                $this->pipeline->search($day, 'random ' . $index, 1);
            }
        }

        $cap = $this->pipeline->dailyCap(oldMaxRows: 5);
        self::assertSame(8 + 9 + 9, self::runAll($cap->stepsOfOldDays('2026-11-13')));

        $tables = $this->pipeline->database->tables;
        $rows = [];
        foreach ($this->pipeline->database->rows($tables->notFound()) as $row) {
            self::assertIsString($row['day']);
            self::assertIsString($row['path']);
            $rows[mb_substr($row['day'], 0, 10)][$row['path']] = $row['hits'];
        }
        self::assertEquals(['(other)' => 10], $rows['2025-06-01'], 'one request in 28 days is as rare as any other');
        self::assertEquals(['(other)' => 9, '/old-program' => 1], $rows['2026-08-14'], 'asked for on two days');
        self::assertCount(10, $rows['2026-08-15'], 'not old yet');
        self::assertSame(40, $this->pipeline->database->count($tables->search()), 'only missing pages');
        self::assertSame(0, self::runAll($cap->stepsOfOldDays('2026-11-13')), 'nothing left');
    }

    /**
     * @return int rows that became a part of "other"
     */
    private function fold(int $maxRows): int
    {
        return self::runAll($this->pipeline->dailyCap($maxRows)->steps('2026-11-13'));
    }

    /**
     * @param iterable<Closure(): int> $steps
     */
    private static function runAll(iterable $steps): int
    {
        $folded = 0;
        foreach ($steps as $step) {
            $folded += $step();
        }

        return $folded;
    }

    /**
     * @return list<string>
     */
    private function paths(): array
    {
        $paths = array_values(array_filter(array_column($this->pipeline->database->rows($this->pipeline->database->tables->notFound(), 'path'), 'path'), is_string(...)));
        sort($paths);

        return $paths;
    }

    /**
     * A flood must not cost the site its own small numbers: 3 visits a day are below the
     * threshold on every day, but 87 in the period.
     */
    public function testValuesThatComeBackEveryDaySurviveAFlood(): void
    {
        $days = [];
        for ($index = 0; $index < 29; ++$index) {
            $day = (new DateTimeImmutable('2026-10-15'))->modify(sprintf('+%d days', $index))->format('Y-m-d');
            $flooded = $index % 7 === 0;
            $this->pipeline->sources($day, '/program', 3, 'referral', 'partner.example');
            for ($made = 1; $flooded && $made <= 50; ++$made) {
                $this->pipeline->sources($day, '/', 1, 'campaign', 'x', 'made up ' . $day . ' ' . $made);
            }
            $days[$day] = [3 + ($flooded ? 50 : 0), 3 + ($flooded ? 50 : 0)];
        }
        $this->pipeline->daily($days);

        $this->fold(20);

        $report = $this->pipeline->sourcesReport()
            ->sources('2026-10-15', '2026-11-12', 5);
        $visits = array_column($report['rows'], 'visits', 'source');
        self::assertSame(87, $visits['partner.example'] ?? null);
        self::assertSame(array_sum(array_column($days, 0)), $report['visits'], 'Nothing is lost from the total.');
        $rows = $this->pipeline->database->connection->fetchFirstColumn(sprintf('SELECT COUNT(*) FROM %s GROUP BY day', $this->pipeline->database->tables->sources()));
        self::assertLessThanOrEqual(20, max(0, ...array_map(static fn (mixed $count): int => is_numeric($count) ? (int) $count : 0, $rows)));
    }

    /**
     * Every table keeps its totals, and a second run changes nothing.
     */
    public function testWhatIsRemovedIsCountedAsOther(): void
    {
        for ($index = 1; $index <= 30; ++$index) {
            $this->pipeline->notFound('2026-11-12', '/random-' . $index, 2, '/made-up');
            $this->pipeline->search('2026-11-12', 'random ' . $index, 1);
            $this->pipeline->transitions('2026-11-12', '/random-' . $index, '/program', 1);
            $this->pipeline->pages('2026-11-12', '/random-' . $index, 1, entry: $index % 2 === 0);
        }
        $this->pipeline->notFound('2026-11-12', '/real', 9, 'google.com');
        $tables = $this->pipeline->database->tables;
        $sum = fn (string $table): mixed => $this->pipeline->database->connection->fetchOne(sprintf('SELECT SUM(hits) FROM %s', $table));
        $before = array_map($sum, [$tables->notFound(), $tables->search(), $tables->transitions(), $tables->pages()]);

        for ($run = 0; $run < 2; ++$run) {
            $this->fold(10);

            self::assertEquals($before, array_map($sum, [$tables->notFound(), $tables->search(), $tables->transitions(), $tables->pages()]));
            self::assertSame(['(other)', '/real'], $this->paths());
        }
    }
}
