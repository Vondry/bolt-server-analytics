<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Aggregation;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use TomVondracek\RequestAnalytics\Insight\InsightContext;
use TomVondracek\RequestAnalytics\Query\TopRows;
use TomVondracek\RequestAnalytics\Storage\AnalyticsDatabase;
use TomVondracek\RequestAnalytics\Storage\TableNames;

/**
 * Keeps a flood of made-up values from filling the database. The paths,
 * Referers, search terms and campaigns of the aggregate tables come from
 * visitors, and anybody can send a million different ones a day (random
 * missing pages, Referers of the site with random paths, random terms). Each
 * would be a row of its own, kept for `retention_months`.
 *
 * So of a day with more than MAX_ROWS rows, a table keeps the values with the
 * most hits, counted over WINDOW_DAYS: a value of the site that comes back
 * every day stays, also when it is small on each. The others are added up in
 * one row named TopRows::OTHER (one for each channel), so every total stays
 * as it was. A real site gets nowhere near that many different values a day.
 * The daily totals (`ra_daily`) hold no values.
 *
 * Runs once a day with the retention cleanup, on the days before today that
 * a backlog of the spool can still reach: a table and day at a time, so the
 * cleanup can stop in between.
 *
 * A day that is still being counted (today, or one of a backlog) is only
 * capped from GROWING_MAX_ROWS rows on, after every chunk of the rollup. A step
 * rewrites a whole day in one transaction, so a day must not grow until that
 * takes longer than PHP lets a request run: 0.5 s with 100 000 rows, but 8 s
 * with a million. Values that come later add to the "other" rows with the next
 * step; the totals are the same however many steps there were.
 *
 * Missing pages are what a flood leaves most of, and an old one that was asked
 * for once tells nothing any more. So once a day is older than any window of
 * the insights, it keeps only OLD_MAX_ROWS of them: else a year of a permanent
 * flood is two million rows, and the card about it takes seconds.
 */
final readonly class DailyCap
{
    /**
     * Rows of a day in one table.
     */
    public const MAX_ROWS = 5000;

    /**
     * Rows of a day in one table from which on it is capped although it is
     * still being counted: ten times MAX_ROWS, more than a busy site has, so
     * there "(other)" never shows before the day is over.
     */
    public const GROWING_MAX_ROWS = 50_000;

    /**
     * Missing pages of a day once it is older than OLD_AFTER_DAYS.
     */
    public const OLD_MAX_ROWS = 500;

    /**
     * The longest window of the insights.
     */
    private const OLD_AFTER_DAYS = InsightContext::STRUCTURAL_DAYS;

    /**
     * Days before today that are checked: longer than a backlog of the spool
     * usually is (a visit starts a rollup every hour).
     */
    private const DAYS_CHECKED = 40;

    /**
     * Days up to the one that is capped over which the hits of a value count.
     */
    private const WINDOW_DAYS = 28;

    public function __construct(
        private AnalyticsDatabase $database,
        private TableNames $tables,
        private int $maxRows = self::MAX_ROWS,
        private int $oldMaxRows = self::OLD_MAX_ROWS,
        private int $growingMaxRows = self::GROWING_MAX_ROWS,
    ) {
    }

    /**
     * What is to be done for the days before today, one table and day each. A
     * step runs in a transaction of its own; one that ran has nothing left to
     * do the next time.
     *
     * @param string $today Y-m-d, site timezone; today itself is not checked
     *
     * @return iterable<Closure(): int> each gives the number of rows that became a part of "other"
     */
    public function steps(string $today): iterable
    {
        foreach ($this->tables() as $table => [$columns, $other]) {
            yield from $this->stepsOf($table, $columns, $other, $this->maxRows, self::daysBefore($today, self::DAYS_CHECKED), $today);
        }
    }

    /**
     * The same for the days that are still being counted, today too: only those
     * with more than GROWING_MAX_ROWS rows.
     *
     * @return iterable<Closure(): int>
     */
    public function stepsOfGrowingDays(string $today): iterable
    {
        foreach ($this->tables() as $table => [$columns, $other]) {
            yield from $this->stepsOf($table, $columns, $other, $this->maxRows, self::daysBefore($today, self::DAYS_CHECKED), '9999-12-31', $this->growingMaxRows);
        }
    }

    /**
     * The same for the missing pages of days older than OLD_AFTER_DAYS.
     *
     * @return iterable<Closure(): int>
     */
    public function stepsOfOldDays(string $today): iterable
    {
        $table = $this->tables->notFound();
        [$columns, $other] = $this->tables()[$table];

        yield from $this->stepsOf($table, $columns, $other, $this->oldMaxRows, '1000-01-01', self::daysBefore($today, self::OLD_AFTER_DAYS));
    }

    /**
     * The newest first: the hits of a value are counted over the days before,
     * which must not have lost it yet.
     *
     * @param non-empty-list<string> $columns
     * @param array<string, string> $other
     * @param int $maxRows what a day is capped to
     * @param string $from first day
     * @param string $until the day after the last
     * @param int|null $moreThan only days with more rows; null = $maxRows
     *
     * @return iterable<Closure(): int>
     */
    private function stepsOf(string $table, array $columns, array $other, int $maxRows, string $from, string $until, ?int $moreThan = null): iterable
    {
        // The table names and the limit are the extension's own.
        $days = $this->database->connection()->fetchFirstColumn(sprintf('SELECT day FROM %s WHERE day >= :from AND day < :until GROUP BY day HAVING COUNT(*) > %d ORDER BY day DESC', $table, $moreThan ?? $maxRows), [
            'from' => $from,
            'until' => $until,
        ]);

        foreach ($days as $day) {
            if (is_string($day)) {
                // Y-m-d; MySQL may add a time to a DATE in some drivers.
                yield fn (): int => $this->fold($table, $columns, $other, mb_substr($day, 0, 10), $maxRows);
            }
        }
    }

    /**
     * Rewrites a day: the rows that stay, and one "other" row for each value
     * of the columns that "other" keeps. (Deleting the rest in place needs a
     * subquery on the same table, which MySQL refuses.)
     *
     * @param non-empty-list<string> $columns
     * @param array<string, string> $other
     */
    private function fold(string $table, array $columns, array $other, string $day, int $maxRows): int
    {
        $before = $this->count($table, $day);
        if ($before <= $maxRows) {
            // Another server was here first.
            return 0;
        }

        $kept = $this->kept($table, $columns, $other, $day, $maxRows);
        $keep = array_values(array_diff($columns, array_keys($other)));

        $rest = [];
        foreach ($this->database->connection()->fetchAllAssociative(sprintf('SELECT %s, SUM(hits) AS hits FROM %s WHERE day = :day%s', self::list([...$keep, "'' AS none"]), $table, $keep === [] ? '' : ' GROUP BY ' . self::list($keep)), [
            'day' => $day,
        ]) as $row) {
            unset($row['none']);
            $rest[self::key($row, $keep)] = $row;
        }

        foreach ($kept as $row) {
            $key = self::key($row, $keep);
            if (isset($rest[$key])) {
                $rest[$key]['hits'] = self::int($rest[$key]['hits'] ?? null) - self::int($row['hits'] ?? null);
            }
        }

        $this->database->connection()->executeStatement(sprintf('DELETE FROM %s WHERE day = :day', $table), [
            'day' => $day,
        ]);
        $rows = $kept;
        foreach ($rest as $row) {
            if (self::int($row['hits'] ?? null) > 0) {
                $rows[] = $other + $row;
            }
        }

        foreach ($rows as $row) {
            $values = [
                'day' => $day,
                'hits' => self::int($row['hits'] ?? null),
            ];
            foreach ($columns as $column) {
                $values[$column] = $column === 'is_entry' ? self::int($row[$column] ?? null) === 1 : $row[$column] ?? '';
            }
            $this->database->connection()->insert($table, $values, [
                'is_entry' => ParameterType::BOOLEAN,
            ]);
        }

        return $before - count($rows);
    }

    /**
     * The rows of a day whose values have more hits in the window than the
     * first one that is too many. Of values that are all as rare, none is
     * better than another: a flood of values sent once goes as a whole.
     *
     * @param list<string> $columns
     * @param array<string, string> $other
     *
     * @return list<array<string, mixed>>
     */
    private function kept(string $table, array $columns, array $other, string $day, int $maxRows): array
    {
        // An "other" row of an earlier run is added up again.
        $marker = array_search(TopRows::OTHER, $other, true);
        // Room for the "other" rows, of which there are as many as channels at most.
        $limit = max(1, $maxRows - ($other === [] ? 0 : $this->others($table, array_diff($columns, array_keys($other)), $day)));

        // One pass over the window: a flooded day has hundreds of thousands of rows.
        $ranked = $this->database->connection()->fetchAllAssociative(sprintf(
            'SELECT %1$s, SUM(CASE WHEN day = :day THEN hits ELSE 0 END) AS day_hits, SUM(hits) AS total FROM %2$s WHERE day >= :from AND day <= :day AND %3$s <> :other GROUP BY %1$s HAVING SUM(CASE WHEN day = :day THEN 1 ELSE 0 END) > 0 ORDER BY SUM(hits) DESC LIMIT %4$d',
            self::list($columns),
            $table,
            $marker === false ? $columns[0] : $marker,
            $limit + 1,
        ), [
            'from' => self::daysBefore($day, self::WINDOW_DAYS - 1),
            'day' => $day,
            'other' => TopRows::OTHER,
        ]);
        $tooMany = self::int($ranked[$limit]['total'] ?? null);

        $kept = [];
        foreach ($ranked as $row) {
            if (self::int($row['total'] ?? null) > $tooMany) {
                $row['hits'] = $row['day_hits'];
                unset($row['day_hits'], $row['total']);
                $kept[] = $row;
            }
        }

        return $kept;
    }

    /**
     * How many "other" rows a day can get.
     *
     * @param array<int, string> $keep
     */
    private function others(string $table, array $keep, string $day): int
    {
        return $keep === [] ? 1 : self::int($this->database->connection()->fetchOne(sprintf('SELECT COUNT(*) FROM (SELECT DISTINCT %s FROM %s WHERE day = :day) o', self::list($keep), $table), [
            'day' => $day,
        ]));
    }

    private function count(string $table, string $day): int
    {
        return self::int($this->database->connection()->fetchOne(sprintf('SELECT COUNT(*) FROM %s WHERE day = :day', $table), [
            'day' => $day,
        ]));
    }

    /**
     * The aggregate tables keyed by values a visitor sends: their columns, and
     * the values of an "other" row. The columns that are not among those keep
     * theirs.
     *
     * @return array<string, array{non-empty-list<string>, array<string, string>}>
     */
    private function tables(): array
    {
        return [
            $this->tables->pages() => [['path', 'is_entry'], [
                'path' => TopRows::OTHER,
            ]],
            $this->tables->sources() => [['path', 'channel', 'source', 'campaign'], [
                'path' => '',
                'source' => TopRows::OTHER,
                'campaign' => '',
            ]],
            $this->tables->transitions() => [['from_path', 'to_path'], [
                'from_path' => TopRows::OTHER,
                'to_path' => TopRows::OTHER,
            ]],
            $this->tables->search() => [['term'], [
                'term' => TopRows::OTHER,
            ]],
            $this->tables->aliases() => [['via', 'path', 'channel', 'source'], [
                'path' => '',
                'source' => TopRows::OTHER,
            ]],
            $this->tables->notFound() => [['path', 'ref'], [
                'path' => TopRows::OTHER,
                'ref' => '',
            ]],
        ];
    }

    private static function daysBefore(string $day, int $days): string
    {
        return (new DateTimeImmutable($day, new DateTimeZone('UTC')))
            ->modify(sprintf('-%d days', $days))
            ->format('Y-m-d');
    }

    /**
     * @param array<array-key, string> $columns
     */
    private static function list(array $columns): string
    {
        return implode(', ', $columns);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<string> $columns
     */
    private static function key(array $row, array $columns): string
    {
        return implode("\0", array_map(static fn (string $column): string => is_scalar($row[$column] ?? null) ? (string) $row[$column] : '', $columns));
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) || is_bool($value) ? (int) $value : 0;
    }
}
