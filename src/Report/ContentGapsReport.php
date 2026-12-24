<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Report;

use TomVondracek\RequestAnalytics\Collector\Normalizer;
use TomVondracek\RequestAnalytics\Query\ContentGapsQuery;
use TomVondracek\RequestAnalytics\Query\DayRange;
use TomVondracek\RequestAnalytics\Query\TopRows;

/**
 * Broken links and site search: what visitors wanted and did not find.
 *
 * - A missing page with a Referer of this site is listed whatever its count:
 *   most likely the site's own markup links to it, and the fix is to change
 *   that link. (The Referer comes from the client, so a single request proves
 *   nothing; BrokenLinkRule asks for more.) One known only from other sites or typed in is listed
 *   from `report_threshold_k` requests on, since a typed address can hold
 *   anything; the rest is a count.
 * - Search terms are stored redacted; terms below the threshold are a count.
 *
 * @phpstan-type BrokenLink array{path: string, hits: int, previous: ?int, internal: list<array{page: string, title: ?string, hits: int}>, external: list<array{host: string, hits: int}>, typed: int}
 */
final readonly class ContentGapsReport
{
    public const PER_PAGE = 20;
    public const OTHER = TopRows::OTHER;

    public function __construct(
        private ContentGapsQuery $query,
        private PageCatalogInterface $catalog,
        private SummaryReport $summary,
    ) {
    }

    /**
     * Missing pages, those with a link on this site first, then by requests.
     *
     * @return array{from: string, to: string, previousFrom: ?string, previousTo: ?string, requests: int, previousRequests: ?int, page: int, pages: int, perPage: int, total: int, hidden: int, max: int, rows: list<BrokenLink>}
     */
    public function brokenLinks(string $from, string $to, int $threshold, int $page = 1, ?string $compareFrom = null, ?string $compareTo = null, bool $compare = true): array
    {
        [$range, $previous] = $this->summary->ranges($from, $to, $compareFrom, $compareTo, $compare);

        // Those with a link of the site itself first: it can be fixed right away.
        $listed = array_values(array_filter($this->query->missingPages($range), static fn (array $row): bool => $row['internal'] > 0 || $row['hits'] >= $threshold));
        $totals = $this->query->missingTotals($range);

        $pages = max(1, (int) ceil(count($listed) / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $shown = array_slice($listed, ($page - 1) * self::PER_PAGE, self::PER_PAGE);
        $paths = array_column($shown, 'path');

        $referers = [];
        foreach ($this->query->referers($range, $paths) as $row) {
            $referers[$row['path']][str_starts_with($row['ref'], '/') ? 'internal' : 'external'][$row['ref']] = $row['hits'];
        }

        $before = $previous instanceof DayRange ? $this->query->requestsFor($previous, $paths) : [];
        $titles = $this->catalog->pages();
        $rows = array_map(static fn (array $row): array => [
            'path' => $row['path'],
            'hits' => $row['hits'],
            'previous' => $previous instanceof DayRange ? self::before($before[$row['path']] ?? 0, $threshold) : null,
            'internal' => self::pagesOf($referers[$row['path']]['internal'] ?? [], $titles),
            'external' => self::hostsOf($referers[$row['path']]['external'] ?? [], $row['external'], $threshold),
            'typed' => $row['hits'] - $row['internal'] - $row['external'],
        ], $shown);

        return [
            'from' => $range->from,
            'to' => $range->to,
            'previousFrom' => $previous?->from,
            'previousTo' => $previous?->to,
            'requests' => $totals['hits'],
            'previousRequests' => $previous instanceof DayRange ? $this->query->missingTotals($previous)['hits'] : null,
            'page' => $page,
            'pages' => $pages,
            'perPage' => self::PER_PAGE,
            'total' => count($listed),
            'hidden' => $totals['values'] - count($listed),
            'max' => $listed === [] ? 0 : max(array_column($listed, 'hits')),
            'rows' => $rows,
        ];
    }

    /**
     * Search terms, most searched first.
     *
     * @return array{from: string, to: string, previousFrom: ?string, previousTo: ?string, searches: int, page: int, pages: int, perPage: int, total: int, hidden: int, max: int, rows: list<array{term: string, searches: int, previous: ?int, redacted: bool}>}
     */
    public function searches(string $from, string $to, int $threshold, int $page = 1, ?string $compareFrom = null, ?string $compareTo = null, bool $compare = true): array
    {
        [$range, $previous] = $this->summary->ranges($from, $to, $compareFrom, $compareTo, $compare);

        $listed = array_values(array_filter($this->query->searches($range), static fn (array $row): bool => $row['hits'] >= $threshold));
        $totals = $this->query->searchTotals($range);

        $pages = max(1, (int) ceil(count($listed) / self::PER_PAGE));
        $page = min(max(1, $page), $pages);
        $shown = array_slice($listed, ($page - 1) * self::PER_PAGE, self::PER_PAGE);

        $before = $previous instanceof DayRange ? $this->query->searchesFor($previous, array_column($shown, 'term')) : [];

        return [
            'from' => $range->from,
            'to' => $range->to,
            'previousFrom' => $previous?->from,
            'previousTo' => $previous?->to,
            'searches' => $totals['hits'],
            'page' => $page,
            'pages' => $pages,
            'perPage' => self::PER_PAGE,
            'total' => count($listed),
            'hidden' => $totals['values'] - count($listed),
            'max' => $listed === [] ? 0 : max(array_column($listed, 'hits')),
            'rows' => array_map(static fn (array $row): array => [
                'term' => $row['term'],
                'searches' => $row['hits'],
                'previous' => $previous instanceof DayRange ? self::before($before[$row['term']] ?? 0, $threshold) : null,
                'redacted' => str_contains($row['term'], Normalizer::REDACTED),
            ], $shown),
        ];
    }

    /**
     * A count of the period compared with. One below the threshold was too small to be named
     * then, and its change would tell it: the value is new.
     */
    private static function before(int $hits, int $threshold): int
    {
        return $hits >= $threshold ? $hits : 0;
    }

    /**
     * @param array<string, int> $pages path => requests
     * @param array<string, string> $titles
     *
     * @return list<array{page: string, title: ?string, hits: int}>
     */
    private static function pagesOf(array $pages, array $titles): array
    {
        arsort($pages);
        $list = [];
        foreach ($pages as $page => $hits) {
            $list[] = [
                'page' => (string) $page,
                'title' => $titles[$page] ?? null,
                'hits' => $hits,
            ];
        }

        return $list;
    }

    /**
     * @param array<string, int> $hosts host => requests
     * @param int $total requests from all other sites, also those not among $hosts
     *
     * @return list<array{host: string, hits: int}>
     */
    private static function hostsOf(array $hosts, int $total, int $threshold): array
    {
        arsort($hosts);
        $list = [];
        $other = $total;
        foreach ($hosts as $host => $hits) {
            if ($hits < $threshold) {
                continue;
            }

            $other -= $hits;
            $list[] = [
                'host' => (string) $host,
                'hits' => $hits,
            ];
        }

        if ($other > 0) {
            $list[] = [
                'host' => self::OTHER,
                'hits' => $other,
            ];
        }

        return $list;
    }
}
