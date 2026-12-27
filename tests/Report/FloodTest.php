<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Report;

use Closure;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use TomVondracek\RequestAnalytics\Collector\Hit;
use TomVondracek\RequestAnalytics\Insight\DatabaseInsightData;
use TomVondracek\RequestAnalytics\Insight\InsightContext;
use TomVondracek\RequestAnalytics\Insight\Rule\BrokenLinkRule;
use TomVondracek\RequestAnalytics\Insight\Rule\DataTrustRule;
use TomVondracek\RequestAnalytics\Insight\Rule\SearchGapRule;
use TomVondracek\RequestAnalytics\Insight\Rule\UnreachedTranslationRule;
use TomVondracek\RequestAnalytics\Insight\Rule\VisitDropRule;
use TomVondracek\RequestAnalytics\Query\BreakdownQuery;
use TomVondracek\RequestAnalytics\Query\ContentGapsQuery;
use TomVondracek\RequestAnalytics\Query\FlowQuery;
use TomVondracek\RequestAnalytics\Query\PagesQuery;
use TomVondracek\RequestAnalytics\Query\SourcesQuery;
use TomVondracek\RequestAnalytics\Query\SummaryQuery;
use TomVondracek\RequestAnalytics\Tests\Support\FakePageCatalog;
use TomVondracek\RequestAnalytics\Tests\Support\Pipeline;

/**
 * Anybody can send any number of made-up paths, Referers, terms and campaigns. The reports and
 * the insights have to stay within PHP's memory whatever the tables hold, and still count right.
 */
final class FloodTest extends TestCase
{
    private const ROWS = 60_000;
    private const FROM = '2026-10-16';
    private const TO = '2026-11-12';

    /**
     * What one report may take; loading all rows takes several times as much.
     */
    private const MEMORY = 16 * 1024 * 1024;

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
     * @return iterable<string, array{Closure(Pipeline): mixed}>
     */
    public static function reports(): iterable
    {
        yield 'broken links' => [
            static fn (Pipeline $pipeline): array => $pipeline->contentGapsReport()->brokenLinks(self::FROM, self::TO, 5),
        ];
        yield 'searches' => [
            static fn (Pipeline $pipeline): array => $pipeline->contentGapsReport()->searches(self::FROM, self::TO, 5),
        ];
        yield 'sources' => [
            static fn (Pipeline $pipeline): array => $pipeline->sourcesReport()->sources(self::FROM, self::TO, 5),
        ];
        yield 'campaigns' => [
            static fn (Pipeline $pipeline): array => $pipeline->sourcesReport()->campaigns('2023-11-13', self::TO, 5),
        ];
        yield 'page flow' => [
            static fn (Pipeline $pipeline): array => $pipeline->pageFlowReport()->flow('/program', self::FROM, self::TO, 5),
        ];
        foreach ([BrokenLinkRule::class, SearchGapRule::class, DataTrustRule::class, VisitDropRule::class, UnreachedTranslationRule::class] as $rule) {
            yield (new ReflectionClass($rule))->getShortName() => [static fn (Pipeline $pipeline): array => (new $rule())->evaluate(self::context($pipeline))];
        }
    }

    /**
     * @param Closure(Pipeline): mixed $report
     */
    #[DataProvider('reports')]
    public function testMemoryDoesNotGrowWithMadeUpValues(Closure $report): void
    {
        $this->flood();

        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $report($this->pipeline);

        self::assertLessThan(self::MEMORY, memory_get_peak_usage() - $before);
    }

    public function testTotalsCountWhatIsNotListed(): void
    {
        $this->flood();
        $this->pipeline->notFound('2026-11-01', '/old-program', 7, '/kapely');
        $this->pipeline->search('2026-11-01', 'vstupenky', 9);
        $this->pipeline->sources('2026-11-01', '/program', 30, 'referral', 'partner.example');

        $broken = $this->pipeline->contentGapsReport()
            ->brokenLinks(self::FROM, self::TO, 5);
        self::assertSame(self::ROWS + 7, $broken['requests']);
        self::assertSame('/old-program', $broken['rows'][0]['path'] ?? null);
        self::assertSame(self::ROWS, $broken['hidden'], 'The made-up pages are counted, not listed.');

        $searches = $this->pipeline->contentGapsReport()
            ->searches(self::FROM, self::TO, 5);
        self::assertSame(self::ROWS + 9, $searches['searches']);
        self::assertSame(['vstupenky'], array_column($searches['rows'], 'term'));
        self::assertSame(self::ROWS, $searches['hidden']);

        $sources = $this->pipeline->sourcesReport()
            ->sources(self::FROM, self::TO, 5);
        self::assertSame(self::ROWS + 30, $sources['visits']);
        self::assertSame([
            ['(other)', self::ROWS],
            ['partner.example', 30],
        ], array_map(static fn (array $row): array => [$row['source'], $row['visits']], $sources['rows']));
    }

    /**
     * A day of a flood must not grow to a million rows before anybody caps it: that takes longer
     * than PHP lets a request run.
     */
    public function testAFloodedDayIsCappedWhileItIsStillCounting(): void
    {
        $connection = $this->pipeline->database->connection;
        $table = $this->pipeline->database->tables->notFound();
        $connection->executeStatement(sprintf("INSERT INTO %s (day, path, ref, hits) WITH RECURSIVE c(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM c WHERE n < %d) SELECT '2026-11-13', '/x-' || n, '', 1 FROM c", $table, self::ROWS));
        $this->pipeline->notFound('2026-11-13', '/old-program', 7, '/kapely');
        $this->pipeline->spoolWriter()
            ->write(new Hit('2026-11-13', 10, Hit::KIND_NOT_FOUND, '/just-now'));

        $this->pipeline->rollupService()
            ->rollup();

        self::assertLessThanOrEqual(5000, $this->pipeline->database->count($table), 'rows of today');
        self::assertSame(self::ROWS + 7 + 1, $connection->fetchOne(sprintf('SELECT SUM(hits) FROM %s', $table)), 'the total is as it was');
        self::assertSame(7, $connection->fetchOne(sprintf("SELECT hits FROM %s WHERE path = '/old-program'", $table)));
    }

    /**
     * Distinct values of one request each, spread over 28 days.
     */
    private function flood(): void
    {
        $connection = $this->pipeline->database->connection;
        $tables = $this->pipeline->database->tables;
        $padding = str_repeat('padding-', 20);
        $day = "date('" . self::FROM . "', '+' || (n % 28) || ' days')";
        $insert = static function (string $table, string $columns, string $values) use ($connection): void {
            $connection->executeStatement(sprintf('INSERT INTO %s (%s, hits) WITH RECURSIVE c(n) AS (SELECT 1 UNION ALL SELECT n + 1 FROM c WHERE n < %d) SELECT %s, 1 FROM c', $table, $columns, self::ROWS, $values));
        };

        $insert($tables->notFound(), 'day, path, ref', "{$day}, '/x-' || n || '-{$padding}', 'host' || n || '.example'");
        $insert($tables->search(), 'day, term', "{$day}, 'term ' || n");
        $insert($tables->sources(), 'day, path, channel, source, campaign', "{$day}, '/p-' || n || '-{$padding}', 'referral', 'site' || n || '.example', 'campaign ' || n");
        $insert($tables->transitions(), 'day, from_path, to_path', "{$day}, '/made-up-' || n || '-{$padding}', CASE WHEN n % 2 = 0 THEN '/program' ELSE '/nl/program' END");
        foreach (['2025-01-01', '2026-10-20'] as $date) {
            $this->pipeline->daily([$date => [100_000, 60_000]]);
        }
        $this->pipeline->locales('2026-10-20', 'nl', 5000, entry: true);
        $this->pipeline->locales('2026-10-20', 'en', 100, entry: true);
        $this->pipeline->pages('2026-10-20', '/program', 100_000);
        $this->pipeline->daily(['2026-10-01' => [900_000, 600_000]]);
    }

    private static function context(Pipeline $pipeline): InsightContext
    {
        $database = $pipeline->analyticsDatabase();
        $tables = $pipeline->database->tables;

        return new InsightContext(new DatabaseInsightData(
            $pipeline->state(),
            new SummaryQuery($database, $tables),
            new SourcesQuery($database, $tables),
            new PagesQuery($database, $tables),
            new BreakdownQuery($database, $tables),
            new FlowQuery($database, $tables),
            new ContentGapsQuery($database, $tables),
        ), new FakePageCatalog('en', ['en', 'nl']), self::TO, 5, ['example.com']);
    }
}
