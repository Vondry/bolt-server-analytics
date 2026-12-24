<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Insight;

use DateTimeImmutable;
use DateTimeZone;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;
use Throwable;
use TomVondracek\RequestAnalytics\Collector\Normalizer;
use TomVondracek\RequestAnalytics\Config\ConfigLoader;
use TomVondracek\RequestAnalytics\Query\DayRange;
use TomVondracek\RequestAnalytics\Report\PageCatalogInterface;
use TomVondracek\RequestAnalytics\SiteTime;

/**
 * Runs the rules, keeps out what a setup insight says cannot be trusted, and
 * ranks the rest: setup first, then by impact × weight (fix 3, grow 2,
 * decide 1).
 *
 * Computed while the backend renders the analytics page,
 * never through a route of its own. The result is cached on the server for
 * the day, keyed by the last complete day they cover, so it is computed again
 * once that day is in (the first rollup after midnight), not after every
 * rollup: the insights never look at today. It holds only the aggregated
 * numbers that are in the database anyway. Insights are not logged.
 *
 * The menu item, on every backend page, only reads how many insights ask for
 * a fix (fixes()). That number is stored when somebody computes them: the
 * analytics page, and every rollup. The menu never does: running out of memory
 * or time cannot be caught, and would take down every backend page.
 */
final readonly class InsightsReport
{
    /**
     * The insights card lists the first few; every card shows its own.
     */
    public const SHOWN = 5;

    private const CACHE_PREFIX = 'request_analytics.insights.';
    private const CACHE_SECONDS = 86_400;
    private const FIXES_KEY = 'request_analytics.insight_fixes_v2';

    /**
     * How long the menu item keeps the number of fixes when nobody renews it.
     */
    private const FIXES_SECONDS = 2 * 86_400;

    /**
     * Changes when an Insight changes shape, so a cached one is not read back.
     */
    private const CACHE_VERSION = 2;

    /**
     * @param iterable<InsightRule> $rules
     */
    public function __construct(
        #[AutowireIterator(InsightRule::TAG)]
        private iterable $rules,
        private InsightData $data,
        private PageCatalogInterface $catalog,
        private ConfigLoader $configLoader,
        private SiteTime $siteTime,
        private CacheInterface $cache,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Every insight that fires, ranked; none when they cannot be computed
     * (no statistics yet, a broken config): the page works without them.
     *
     * @param string $host the host of the request: a Referer from it is this site
     *
     * @return list<Insight>
     */
    public function insights(string $host = ''): array
    {
        return $this->result($host)->insights;
    }

    /**
     * The insights, and whether their absence means "wait" or "all fine".
     * Without either when they cannot be computed (a broken config, a
     * failing rule).
     *
     * @param string $host the host of the request: a Referer from it is this site
     */
    public function result(string $host = ''): InsightsResult
    {
        try {
            $result = $this->compute($host);
        } catch (Throwable $exception) {
            $this->logger->warning('request-analytics: the insights could not be computed: {message}', [
                'message' => $exception->getMessage(),
                'exception' => $exception,
            ]);

            return new InsightsResult([], null);
        }

        // The menu item follows what the page shows.
        $this->remember($result->fixes(), $host);

        return $result;
    }

    /**
     * Computes the insights for the menu item, after a rollup: mostly from the
     * cache, once a day for real. A failure keeps the last number and is not
     * logged; the analytics page logs it.
     *
     * @param string $host the host of the request; from cron there is none, and the last one counts
     */
    public function refresh(string $host = ''): void
    {
        try {
            $host = $host === '' ? $this->remembered()['host'] : $host;
            $this->remember($this->compute($host)->fixes(), $host);
        } catch (Throwable) {
        }
    }

    /**
     * How many insights ask for a fix, for the menu item on every backend
     * page: only the stored number, 0 without one.
     */
    public function fixes(): int
    {
        try {
            return $this->remembered()['fixes'];
        } catch (Throwable) {
            return 0;
        }
    }

    /**
     * @return array{fixes: int, host: string}
     */
    private function remembered(): array
    {
        $remembered = $this->cache->get(self::FIXES_KEY, static function (ItemInterface $item, bool &$save): ?array {
            // Nothing stored: answer, but store nothing.
            $save = false;

            return null;
        });
        $fixes = is_array($remembered) ? $remembered['fixes'] ?? null : null;
        $host = is_array($remembered) ? $remembered['host'] ?? null : null;

        return [
            'fixes' => is_int($fixes) ? $fixes : 0,
            'host' => is_string($host) ? $host : '',
        ];
    }

    private function remember(int $fixes, string $host): void
    {
        try {
            $this->cache->delete(self::FIXES_KEY);
            $this->cache->get(self::FIXES_KEY, static function (ItemInterface $item) use ($fixes, $host): array {
                $item->expiresAfter(self::FIXES_SECONDS);

                return [
                    'fixes' => $fixes,
                    'host' => $host,
                ];
            });
        } catch (Throwable) {
        }
    }

    private function compute(string $host): InsightsResult
    {
        $lastRollupAt = $this->data->lastRollupAt();
        if ($lastRollupAt === null) {
            return new InsightsResult([], InsightsStatus::noStatistics());
        }

        $config = $this->configLoader->load();
        $today = $this->siteTime->now()->format('Y-m-d');
        $lastDay = $this->lastDay($today, $lastRollupAt);
        $ownHosts = self::hosts([$host, ...$config->ownHosts, (string) parse_url((string) $config->aliasTarget, PHP_URL_HOST)]);
        $key = self::CACHE_PREFIX . hash('xxh128', (string) json_encode([self::CACHE_VERSION, $today, $lastDay, $this->data->erased(), $ownHosts, $config->reportThresholdK]));

        /** @var InsightsResult */
        return $this->cache->get($key, function (ItemInterface $item) use ($lastDay, $config, $ownHosts): InsightsResult {
            $item->expiresAfter(self::CACHE_SECONDS);
            $context = new InsightContext($this->data, $this->catalog, $lastDay, $config->reportThresholdK, $ownHosts);

            return new InsightsResult($this->evaluate($context), InsightsStatus::of($context));
        });
    }

    /**
     * Rules that need no trusted data run first; a setup insight among their
     * findings keeps the rules that depend on that data from running. So do
     * days deleted on purpose in the windows of the change rules: their
     * totals are too low, though nothing is wrong.
     *
     * @return list<Insight> ranked
     */
    public function evaluate(InsightContext $context): array
    {
        $insights = [];
        $suppressed = $context->isErasedIn(DayRange::of($context->before->from, $context->recent->to)) ? [InsightContext::DATA_COUNTS] : [];
        $dependent = [];
        foreach ($this->rules as $rule) {
            if ($rule->dependsOn() !== []) {
                $dependent[] = $rule;

                continue;
            }

            foreach ($rule->evaluate($context) as $insight) {
                $insights[] = $insight;
                array_push($suppressed, ...$insight->suppresses);
            }
        }

        foreach ($dependent as $rule) {
            if (array_intersect($rule->dependsOn(), $suppressed) === []) {
                array_push($insights, ...$rule->evaluate($context));
            }
        }

        return self::rank($insights);
    }

    /**
     * @param list<Insight> $insights
     *
     * @return list<Insight>
     */
    public static function rank(array $insights): array
    {
        usort($insights, static fn (Insight $a, Insight $b): int => [$a->kind !== Insight::KIND_SETUP, -$a->score(), $a->id]
            <=> [$b->kind !== Insight::KIND_SETUP, -$b->score(), $b->id]);

        return $insights;
    }

    /**
     * Yesterday, or the day before the last rollup when it has not run since
     * midnight: the counts of that day are not complete yet.
     */
    private function lastDay(string $today, string $lastRollupAt): string
    {
        $zone = $this->siteTime->timezone();
        $yesterday = (new DateTimeImmutable($today, $zone))->modify('-1 day')->format('Y-m-d');

        try {
            $rollup = (new DateTimeImmutable($lastRollupAt, new DateTimeZone('UTC')))->setTimezone($zone);
        } catch (Throwable) {
            return $yesterday;
        }

        return min($yesterday, $rollup->modify('-1 day')->format('Y-m-d'));
    }

    /**
     * @param list<string> $hosts
     *
     * @return list<string> without `www.`, unique, sorted
     */
    private static function hosts(array $hosts): array
    {
        $normalized = array_values(array_unique(array_filter(array_map(Normalizer::host(...), $hosts), static fn (string $host): bool => $host !== '')));
        sort($normalized);

        return $normalized;
    }
}
