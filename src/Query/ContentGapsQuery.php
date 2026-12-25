<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Query;

use Doctrine\DBAL\ArrayParameterType;
use TomVondracek\RequestAnalytics\Storage\AnalyticsDatabase;
use TomVondracek\RequestAnalytics\Storage\TableNames;

/**
 * What visitors looked for and did not find: requests for missing pages with
 * the page that linked to them (`ra_not_found`), and site-search terms
 * (`ra_search`).
 */
final readonly class ContentGapsQuery
{
    public function __construct(
        private AnalyticsDatabase $database,
        private TableNames $tables,
    ) {
    }

    /**
     * Missing pages, those with a Referer of this site first, then by requests;
     * at most TopRows::LIMIT.
     *
     * @return list<array{path: string, hits: int, internal: int, external: int, days: int}> requests, those with a
     *     Referer that is a path of this site, or another site, and the days with one of this site
     */
    public function missingPages(DayRange $range): array
    {
        return array_map(static fn (array $row): array => [
            'path' => self::text($row['path'] ?? null),
            'hits' => self::int($row['hits'] ?? null),
            'internal' => self::int($row['internal_hits'] ?? null),
            'external' => self::int($row['external_hits'] ?? null),
            'days' => self::int($row['internal_days'] ?? null),
        ], $this->rows(
            "SELECT path, SUM(hits) AS hits,
                SUM(CASE WHEN ref LIKE '/%%' THEN hits ELSE 0 END) AS internal_hits,
                SUM(CASE WHEN ref <> '' AND ref NOT LIKE '/%%' THEN hits ELSE 0 END) AS external_hits,
                COUNT(DISTINCT CASE WHEN ref LIKE '/%%' THEN day END) AS internal_days
            FROM %s WHERE day >= :from AND day <= :to AND path <> :other GROUP BY path
            ORDER BY MAX(CASE WHEN ref LIKE '/%%' THEN 1 ELSE 0 END) DESC, SUM(hits) DESC, path LIMIT " . TopRows::LIMIT,
            $this->tables->notFound(),
            $range,
            [
                'other' => TopRows::OTHER,
            ],
        ));
    }

    /**
     * Where the requests for the given missing pages came from, the most
     * frequent first; at most TopRows::LIMIT.
     *
     * @param list<string> $paths
     *
     * @return list<array{path: string, ref: string, hits: int}> `ref`: a path of this site, or a host
     */
    public function referers(DayRange $range, array $paths): array
    {
        return $paths === [] ? [] : array_map(static fn (array $row): array => [
            'path' => self::text($row['path'] ?? null),
            'ref' => self::text($row['ref'] ?? null),
            'hits' => self::int($row['hits'] ?? null),
        ], $this->rows(
            "SELECT path, ref, SUM(hits) AS hits FROM %s WHERE day >= :from AND day <= :to AND ref <> '' AND path IN (:values) GROUP BY path, ref ORDER BY SUM(hits) DESC, path, ref LIMIT " . TopRows::LIMIT,
            $this->tables->notFound(),
            $range,
            [
                'values' => $paths,
            ],
        ));
    }

    /**
     * Requests for some missing pages.
     *
     * @param list<string> $paths
     *
     * @return array<string, int> path => requests
     */
    public function requestsFor(DayRange $range, array $paths): array
    {
        return $this->sums($this->tables->notFound(), 'path', $range, $paths);
    }

    /**
     * @return array{hits: int, values: int} requests for missing pages, and how many pages
     */
    public function missingTotals(DayRange $range): array
    {
        return $this->totals($this->tables->notFound(), 'path', $range);
    }

    /**
     * Requests for missing pages: missingTotals() without the pages, which
     * take most of its time to tell apart.
     */
    public function missingRequests(DayRange $range): int
    {
        return self::int($this->rows('SELECT SUM(hits) AS hits FROM %s WHERE day >= :from AND day <= :to', $this->tables->notFound(), $range, [])[0]['hits'] ?? null);
    }

    /**
     * Search terms, most searched first; at most TopRows::LIMIT.
     *
     * @return list<array{term: string, hits: int}>
     */
    public function searches(DayRange $range): array
    {
        return array_map(static fn (array $row): array => [
            'term' => self::text($row['term'] ?? null),
            'hits' => self::int($row['hits'] ?? null),
        ], $this->rows(
            'SELECT term, SUM(hits) AS hits FROM %s WHERE day >= :from AND day <= :to AND term <> :other GROUP BY term ORDER BY SUM(hits) DESC, term LIMIT ' . TopRows::LIMIT,
            $this->tables->search(),
            $range,
            [
                'other' => TopRows::OTHER,
            ],
        ));
    }

    /**
     * Searches for some terms.
     *
     * @param list<string> $terms
     *
     * @return array<string, int> term => searches
     */
    public function searchesFor(DayRange $range, array $terms): array
    {
        return $this->sums($this->tables->search(), 'term', $range, $terms);
    }

    /**
     * @return array{hits: int, values: int} searches, and how many terms
     */
    public function searchTotals(DayRange $range): array
    {
        return $this->totals($this->tables->search(), 'term', $range);
    }

    /**
     * @param 'path'|'term' $column
     * @param list<string> $values
     *
     * @return array<string, int>
     */
    private function sums(string $table, string $column, DayRange $range, array $values): array
    {
        $sums = [];
        foreach ($values === [] ? [] : $this->rows(sprintf('SELECT %1$s AS value, SUM(hits) AS hits FROM %%s WHERE day >= :from AND day <= :to AND %1$s IN (:values) GROUP BY %1$s', $column), $table, $range, [
            'values' => $values,
        ]) as $row) {
            $sums[self::text($row['value'] ?? null)] = self::int($row['hits'] ?? null);
        }

        return $sums;
    }

    /**
     * @param 'path'|'term' $column
     *
     * @return array{hits: int, values: int}
     */
    private function totals(string $table, string $column, DayRange $range): array
    {
        $row = $this->rows(sprintf('SELECT SUM(hits) AS hits, COUNT(DISTINCT CASE WHEN %1$s <> :other THEN %1$s END) AS total FROM %%s WHERE day >= :from AND day <= :to', $column), $table, $range, [
            'other' => TopRows::OTHER,
        ])[0] ?? [];

        return [
            'hits' => self::int($row['hits'] ?? null),
            'values' => self::int($row['total'] ?? null),
        ];
    }

    /**
     * @param array<string, string|list<string>> $parameters
     *
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, string $table, DayRange $range, array $parameters): array
    {
        return $this->database->connection()->fetchAllAssociative(sprintf($sql, $table), [
            'from' => $range->from,
            'to' => $range->to,
        ] + $parameters, isset($parameters['values']) ? [
            'values' => ArrayParameterType::STRING,
        ] : []);
    }

    private static function text(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function int(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }
}
