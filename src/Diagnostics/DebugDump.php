<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Diagnostics;

use Bolt\Widget\Injector\RequestZone;
use DateTimeImmutable;
use RuntimeException;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use TomVondracek\RequestAnalytics\Collector\ClassificationTrace;
use TomVondracek\RequestAnalytics\Collector\Hit;
use TomVondracek\RequestAnalytics\Collector\Normalizer;
use TomVondracek\RequestAnalytics\Config\ConfigLoader;
use TomVondracek\RequestAnalytics\Config\RequestAnalyticsConfig;
use TomVondracek\RequestAnalytics\SiteTime;
use TomVondracek\RequestAnalytics\Storage\PrivateFiles;

/**
 * The debug dump (`debug.dump`): for finding out why a request is counted
 * the way it is, or not at all. Appends one JSON line per request of the
 * site to `var/log/request-analytics-debug.ndjson`: when, the URL, the
 * status, the headers the extension reads, and what was decided.
 *
 * Holds no secret and nothing the statistics never read:
 * - headers from a fixed list only: never `Cookie` (the admin's session),
 *   `Authorization`, a CSRF token, or an IP address (`X-Forwarded-For`, …);
 *   of `Signature` and `Signature-Input` only that they were sent
 * - in the URL and the Referer, the values of parameters the extension does
 *   not read, path segments and values that are tokens (random strings,
 *   hashes, UUIDs, JWTs), phone numbers and e-mail addresses are masked, by
 *   the rules of the statistics (Normalizer)
 * - of a visitor who sent an opt-out signal (GPC, DNT) only the path, the
 *   signal and the decision
 *
 * Ends by itself: only until `debug.until`, at most MAX_DAYS ahead, and up to
 * `debug.max_mb`. The Analytics page and the dashboard card say that it runs.
 * The file is deleted DELETE_AFTER_DAYS after its last line (by the daily
 * cleanup of the rollup), whether the dump is over or not: a full one would
 * lie there until its end. Owner and group only, never in the public folder.
 *
 * Public: the extension class, which Bolt builds without the container, asks
 * for it for the dashboard card.
 */
#[Autoconfigure(public: true)]
final readonly class DebugDump
{
    public const FILE = 'var/log/request-analytics-debug.ndjson';
    public const DELETE_AFTER_DAYS = 7;

    /**
     * How far ahead `debug.until` may be. A dump until next year is one that
     * nobody remembers.
     */
    public const MAX_DAYS = 31;

    public const MASK = '***';

    /**
     * The headers the extension reads, as they are written.
     */
    private const HEADERS = [
        'User-Agent', 'Accept', 'Accept-Language', 'Referer', 'Cache-Control',
        'Sec-Fetch-Dest', 'Sec-Fetch-Mode', 'Sec-Fetch-Site', 'Sec-Fetch-User',
        'Sec-CH-UA', 'Sec-CH-UA-Mobile', 'Sec-CH-UA-Platform',
        'Sec-Purpose', 'Purpose', 'X-Moz', 'X-Purpose',
        'Sec-GPC', 'DNT', 'Signature-Agent',
    ];

    /**
     * Headers whose value is a secret: only that they were sent.
     */
    private const PRESENCE_ONLY = ['Signature', 'Signature-Input'];

    private const OPT_OUT_HEADERS = ['Sec-GPC', 'DNT'];

    /**
     * Parameters whose value is written, besides those of the config
     * (`search_params`, `aliases.param`): the ones the extension reads. Of any
     * other only the name, so no list of secret names has to be complete.
     */
    private const READABLE = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content', 'utm_id'];

    /**
     * Shorter random strings than those Normalizer::isSensitive() knows, of
     * mixed case with digits: here a wrong guess costs only a name.
     */
    private const SHORT_TOKEN = '~^(?=(?:[^0-9]*[0-9]){2})(?=[^a-z]*[a-z])(?=[^A-Z]*[A-Z])[A-Za-z0-9_-]{16,}$~';

    /**
     * Characters of a value the statistics keep at most: what is longer is
     * written as they keep it.
     */
    private const VALUE_LENGTH = 64;

    private const EMAIL = '/[^\s@\/&=?#]+@[^\s@\/&=?#]+\.[^\s@\/&=?#]+/u';
    private const HEADER_LENGTH = 512;
    private const URL_LENGTH = 2048;

    public function __construct(
        private ConfigLoader $configLoader,
        private SiteTime $siteTime,
        #[Autowire(param: 'kernel.project_dir')]
        private string $projectDir,
    ) {
    }

    /**
     * Whether a request is dumped now: switched on, before `until`, and the
     * file below `max_mb`.
     */
    public function isActive(): bool
    {
        if (! $this->runsUntil() instanceof DateTimeImmutable) {
            return false;
        }

        $config = $this->configLoader->load();
        $file = $this->file();
        clearstatcache(true, $file);
        $size = @filesize($file);

        return $size === false || $size < $config->debugMaxMb * 1024 * 1024;
    }

    /**
     * @param ClassificationTrace $trace why it was not counted
     * @param bool $collected whether the hit went to the statistics
     */
    public function dump(Request $request, Response $response, ?Hit $hit, ClassificationTrace $trace, bool $collected): void
    {
        $config = $this->configLoader->load();
        $readable = [...$config->searchParams, $config->aliasParam];
        $record = [
            'at' => $this->siteTime->now()->format(DATE_ATOM),
            'method' => $request->getMethod(),
            // As the client sent it (getUri() sorts and re-encodes the query).
            'url' => self::url($request->getSchemeAndHttpHost() . ($trace->optOut ? $request->getBaseUrl() . $request->getPathInfo() : $request->getRequestUri()), $readable),
            'status' => $response->getStatusCode(),
            'zone' => RequestZone::getFromRequest($request),
            'headers' => self::headers($request, $trace->optOut, $readable),
            'result' => $hit instanceof Hit ? $hit->kind : 'skipped',
            'collected' => $collected,
            'reason' => $trace->skipped,
            'hit' => $hit?->toRow(),
        ];

        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
        $file = $this->file();
        PrivateFiles::directory(dirname($file));
        $new = ! is_file($file);

        $handle = @fopen($file, 'a');
        if ($handle === false) {
            throw new RuntimeException(sprintf('The debug dump "%s" could not be opened.', $file));
        }

        if ($new) {
            PrivateFiles::restrict($file);
        }

        try {
            if (! flock($handle, LOCK_EX) || fwrite($handle, $line) !== mb_strlen($line, '8bit')) {
                throw new RuntimeException(sprintf('The debug dump "%s" could not be written.', $file));
            }
        } finally {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    /**
     * Deletes the file DELETE_AFTER_DAYS after its last line.
     *
     * @return bool whether it was deleted
     */
    public function cleanUp(): bool
    {
        $file = $this->file();
        clearstatcache(true, $file);
        $modified = @filemtime($file);

        return $modified !== false && time() - $modified >= self::DELETE_AFTER_DAYS * 86_400 && @unlink($file);
    }

    public function file(): string
    {
        return $this->projectDir . '/' . self::FILE;
    }

    /**
     * When the running dump ends, in the site timezone; null when none runs.
     */
    public function runsUntil(): ?DateTimeImmutable
    {
        $until = $this->until($this->configLoader->load());

        return $until instanceof DateTimeImmutable && ! $this->isTooFar($until) && $this->siteTime->now() < $until ? $until : null;
    }

    /**
     * What is wrong with `debug.until`, for the administrator. The dump is
     * off then, and the statistics go on.
     *
     * @return list<string>
     */
    public function warnings(): array
    {
        $until = $this->until($this->configLoader->load());

        return $until instanceof DateTimeImmutable && $this->isTooFar($until)
            ? [sprintf('The Request Analytics `debug.until` must be at most %d days ahead, "%s" given: the debug dump is off. Check config/extensions/%s.yaml.', self::MAX_DAYS, $until->format('Y-m-d H:i'), ConfigLoader::CONFIG_BASENAME)]
            : [];
    }

    /**
     * `debug.until` in the site timezone; null when the dump is off.
     */
    private function until(RequestAnalyticsConfig $config): ?DateTimeImmutable
    {
        if (! $config->debugDump || $config->debugUntil === null) {
            return null;
        }

        $until = str_starts_with($config->debugUntil, '@')
            ? $this->siteTime->at((int) mb_substr($config->debugUntil, 1))
            : DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $config->debugUntil, $this->siteTime->timezone());

        return $until === false ? null : $until;
    }

    private function isTooFar(DateTimeImmutable $until): bool
    {
        return $until > $this->siteTime->now()->modify(sprintf('+%d days', self::MAX_DAYS));
    }

    /**
     * @param list<string> $readable
     *
     * @return array<string, string>
     */
    private static function headers(Request $request, bool $optOut, array $readable): array
    {
        $headers = [];
        foreach ($optOut ? self::OPT_OUT_HEADERS : self::HEADERS as $name) {
            $value = $request->headers->get($name);
            if ($value !== null) {
                $headers[$name] = $name === 'Referer' ? self::url($value, $readable) : mb_substr($value, 0, self::HEADER_LENGTH);
            }
        }

        if (! $optOut) {
            foreach (self::PRESENCE_ONLY as $name) {
                if ($request->headers->has($name)) {
                    $headers[$name] = '(sent)';
                }
            }
        }

        return $headers;
    }

    /**
     * The URL without its secrets: only the values of parameters that are
     * known, and token-like path segments and e-mail addresses masked; no
     * fragment.
     *
     * @param list<string> $readable parameters whose value may be written, besides READABLE
     *
     * @internal public for the tests
     */
    public static function url(string $url, array $readable = []): string
    {
        $parts = parse_url($url);
        if (! is_array($parts)) {
            return self::MASK;
        }

        $result = isset($parts['scheme'], $parts['host']) ? mb_strtolower($parts['scheme']) . '://' . $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '') : '';

        $segments = explode('/', $parts['path'] ?? '');
        foreach ($segments as $index => $segment) {
            if (self::isToken($segment)) {
                $segments[$index] = self::MASK;
            }
        }

        $result .= self::withoutEmails(implode('/', $segments));

        if (isset($parts['query']) && $parts['query'] !== '') {
            $pairs = [];
            foreach (explode('&', $parts['query']) as $pair) {
                $separator = mb_strpos($pair, '=');
                $name = $separator === false ? $pair : mb_substr($pair, 0, $separator);
                $value = $separator === false ? null : mb_substr($pair, $separator + 1);
                $isCampaign = in_array(rawurldecode($name), self::READABLE, true);
                $isReadable = $isCampaign || in_array(rawurldecode($name), $readable, true);
                $pairs[] = (self::isToken($name) ? self::MASK : self::withoutEmails($name)) . match (true) {
                    $value === null => '',
                    ! $isReadable || self::isToken($value) => '=' . self::MASK,
                    default => '=' . self::readable($value, $isCampaign),
                };
            }

            $result .= '?' . implode('&', $pairs);
        }

        return mb_substr($result, 0, self::URL_LENGTH);
    }

    private static function isToken(string $value): bool
    {
        $decoded = rawurldecode($value);

        return Normalizer::isSensitive($decoded) || preg_match(self::SHORT_TOKEN, $decoded) === 1;
    }

    /**
     * A value the extension reads, as it was sent; as the statistics keep it
     * when they remove something (a phone number, an e-mail address, an id) or
     * cut it.
     */
    private static function readable(string $value, bool $isCampaign): string
    {
        $decoded = urldecode($value);
        $kept = $isCampaign ? Normalizer::campaign($decoded) : Normalizer::searchTerm($decoded) ?? '';

        return str_contains($kept, Normalizer::REDACTED) || str_contains($kept, Normalizer::ID) || mb_strlen($decoded) > self::VALUE_LENGTH
            ? str_replace(' ', '+', $kept)
            : self::withoutEmails($value);
    }

    /**
     * E-mail addresses masked, also percent-encoded ones (`jane%40example.com`),
     * however often they were encoded (`jane%2540example.com`). What holds none
     * stays as it was sent.
     */
    private static function withoutEmails(string $value): string
    {
        // `%2540` is `%40` encoded once more: all of them at once, as there can be thousands.
        $once = preg_replace('/%(?:25)+(?=[0-9a-f]{2})/i', '%', $value) ?? $value;
        $decoded = rawurldecode(str_replace('+', ' ', $once));
        if (! str_contains($decoded, '@')) {
            return $value;
        }

        $masked = preg_replace(self::EMAIL, '(redacted)', $decoded) ?? self::MASK;

        return $masked === $decoded ? $value : $masked;
    }
}
