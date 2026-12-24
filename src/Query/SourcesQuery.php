<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Query;

use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use TomVondracek\RequestAnalytics\Storage\AnalyticsDatabase;
use TomVondracek\RequestAnalytics\Storage\TableNames;

/**
 * Where visits came from, for a range of days: `ra_sources` (channel, source,
 * campaign and landing page of every visit) and `ra_aliases` (visits that
 * came through a domain alias or a marker such as a QR code).
 *
 * Grouped rows only; SourcesReport shapes them.
 */
final readonly class SourcesQuery
{
    public function __construct(
        #[Autowire(expression: AnalyticsDatabase::CONNECTION)]
        private Connection $connection,
        private TableNames $tables,
    ) {
    }

    /**
     * The largest groups, and the visits of the others per channel as source
     * TopRows::OTHER with an empty path: the sum of a channel is always right.
     *
     * @return list<array{channel: string, source: string, path: string, visits: int}>
     */
    public function sources(DayRange $range): array
    {
        $rows = array_map(static fn (array $row): array => [
            'channel' => self::text($row['channel'] ?? null),
            'source' => self::text($row['source'] ?? null),
            'path' => self::text($row['path'] ?? null),
            'visits' => self::int($row['visits'] ?? null),
        ], $this->rows('SELECT channel, source, path, SUM(hits) AS visits FROM %s WHERE day >= :from AND day <= :to GROUP BY channel, source, path ORDER BY SUM(hits) DESC, channel, source, path LIMIT ' . TopRows::LIMIT, $this->tables->sources(), $range));

        foreach ($this->rest($rows, 'channel', $this->tables->sources(), $range) as $channel => $visits) {
            $rows[] = [
                'channel' => (string) $channel,
                'source' => TopRows::OTHER,
                'path' => '',
                'visits' => $visits,
            ];
        }

        return $rows;
    }

    /**
     * The campaigns with the most visits.
     *
     * @return array<string, int> campaign => visits
     */
    public function topCampaigns(DayRange $range, int $limit): array
    {
        $campaigns = [];
        foreach ($this->rows("SELECT campaign, SUM(hits) AS visits FROM %s WHERE day >= :from AND day <= :to AND campaign <> '' GROUP BY campaign ORDER BY SUM(hits) DESC, campaign LIMIT " . $limit, $this->tables->sources(), $range) as $row) {
            $campaigns[self::text($row['campaign'] ?? null)] = self::int($row['visits'] ?? null);
        }

        return $campaigns;
    }

    /**
     * Visits of some campaigns per day; read one by one, there can be many.
     *
     * @param list<string> $campaigns
     *
     * @return iterable<array{campaign: string, day: string, visits: int}>
     */
    public function campaignDays(DayRange $range, array $campaigns): iterable
    {
        if ($campaigns === []) {
            return;
        }

        $rows = $this->connection->iterateAssociative(
            sprintf('SELECT campaign, day, SUM(hits) AS visits FROM %s WHERE day >= :from AND day <= :to AND campaign IN (:campaigns) GROUP BY campaign, day', $this->tables->sources()),
            ...self::campaignParameters($range, $campaigns)
        );
        foreach ($rows as $row) {
            yield [
                'campaign' => self::text($row['campaign'] ?? null),
                'day' => mb_substr(self::text($row['day'] ?? null), 0, 10),
                'visits' => self::int($row['visits'] ?? null),
            ];
        }
    }

    /**
     * Channel, source and landing page of some campaigns; at most
     * TopRows::LIMIT.
     *
     * @param list<string> $campaigns
     *
     * @return list<array{campaign: string, channel: string, source: string, path: string, visits: int}>
     */
    public function campaignOrigins(DayRange $range, array $campaigns): array
    {
        return $campaigns === [] ? [] : array_map(static fn (array $row): array => [
            'campaign' => self::text($row['campaign'] ?? null),
            'channel' => self::text($row['channel'] ?? null),
            'source' => self::text($row['source'] ?? null),
            'path' => self::text($row['path'] ?? null),
            'visits' => self::int($row['visits'] ?? null),
        ], $this->connection->fetchAllAssociative(
            sprintf('SELECT campaign, channel, source, path, SUM(hits) AS visits FROM %s WHERE day >= :from AND day <= :to AND campaign IN (:campaigns) GROUP BY campaign, channel, source, path ORDER BY SUM(hits) DESC, campaign, channel, source, path LIMIT %d', $this->tables->sources(), TopRows::LIMIT),
            ...self::campaignParameters($range, $campaigns)
        ));
    }

    /**
     * The largest groups, and the visits of the others per alias as channel
     * TopRows::OTHER.
     *
     * @return list<array{via: string, channel: string, source: string, path: string, visits: int}>
     */
    public function aliases(DayRange $range): array
    {
        $rows = array_map(static fn (array $row): array => [
            'via' => self::text($row['via'] ?? null),
            'channel' => self::text($row['channel'] ?? null),
            'source' => self::text($row['source'] ?? null),
            'path' => self::text($row['path'] ?? null),
            'visits' => self::int($row['visits'] ?? null),
        ], $this->rows('SELECT via, channel, source, path, SUM(hits) AS visits FROM %s WHERE day >= :from AND day <= :to GROUP BY via, channel, source, path ORDER BY SUM(hits) DESC, via, channel, source, path LIMIT ' . TopRows::LIMIT, $this->tables->aliases(), $range));

        foreach ($this->rest($rows, 'via', $this->tables->aliases(), $range) as $via => $visits) {
            $rows[] = [
                'via' => (string) $via,
                'channel' => TopRows::OTHER,
                'source' => '',
                'path' => '',
                'visits' => $visits,
            ];
        }

        return $rows;
    }

    /**
     * How many campaigns and aliases the range has, for the tabs.
     *
     * @return array{campaigns: int, aliases: int}
     */
    public function counts(DayRange $range): array
    {
        $parameters = [
            'from' => $range->from,
            'to' => $range->to,
        ];

        return [
            'campaigns' => self::int($this->connection->fetchOne(sprintf("SELECT COUNT(DISTINCT campaign) FROM %s WHERE day >= :from AND day <= :to AND campaign <> ''", $this->tables->sources()), $parameters)),
            'aliases' => self::int($this->connection->fetchOne(sprintf('SELECT COUNT(DISTINCT via) FROM %s WHERE day >= :from AND day <= :to', $this->tables->aliases()), $parameters)),
        ];
    }

    /**
     * The visits that are not in $rows because of the limit, by $column: a
     * value of the extension or its configuration, so there are few.
     *
     * @param list<array{channel: string, via?: string, visits: int}> $rows
     * @param 'channel'|'via' $column
     *
     * @return array<string, int>
     */
    private function rest(array $rows, string $column, string $table, DayRange $range): array
    {
        if (count($rows) < TopRows::LIMIT) {
            return [];
        }

        $rest = [];
        foreach ($this->rows(sprintf('SELECT %1$s AS name, SUM(hits) AS visits FROM %%s WHERE day >= :from AND day <= :to GROUP BY %1$s', $column), $table, $range) as $row) {
            $rest[self::text($row['name'] ?? null)] = self::int($row['visits'] ?? null);
        }

        foreach ($rows as $row) {
            $name = $row[$column] ?? '';
            $rest[$name] = ($rest[$name] ?? 0) - $row['visits'];
        }

        return array_filter($rest, static fn (int $visits): bool => $visits > 0);
    }

    /**
     * @param list<string> $campaigns
     *
     * @return array{array<string, string|list<string>>, array<string, ArrayParameterType>}
     */
    private static function campaignParameters(DayRange $range, array $campaigns): array
    {
        return [[
            'from' => $range->from,
            'to' => $range->to,
            'campaigns' => $campaigns,
        ], [
            'campaigns' => ArrayParameterType::STRING,
        ]];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, string $table, DayRange $range): array
    {
        return $this->connection->fetchAllAssociative(sprintf($sql, $table), [
            'from' => $range->from,
            'to' => $range->to,
        ]);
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
