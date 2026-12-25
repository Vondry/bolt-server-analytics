<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Collector;

use Symfony\Component\HttpFoundation\HeaderBag;
use Symfony\Component\HttpFoundation\Request;
use Throwable;
use TomVondracek\RequestAnalytics\Config\ConfigLoader;
use TomVondracek\RequestAnalytics\Config\RequestAnalyticsConfig;
use TomVondracek\RequestAnalytics\SiteTime;

/**
 * Turns a request into the row that is stored for it, or into nothing. Uses
 * only what the browser sends unprompted; raw values (IP, User-Agent, Referer)
 * never leave this class.
 */
final readonly class HitClassifier
{
    /**
     * Chromium has sent `Sec-Fetch-*` since version 80; 90 leaves a margin.
     */
    private const CHROMIUM_WITH_FETCH_METADATA = 90;

    /**
     * The bot family of a client whose headers contradict its User-Agent.
     */
    public const BOT_DISGUISED = 'disguised';

    /**
     * Weak signals that, together, make a client a bot.
     */
    private const DISGUISE_SIGNALS = 2;

    /**
     * The bot family of Chromium run by a script (Puppeteer, Playwright,
     * Selenium): its `Sec-CH-UA` says so, whatever User-Agent it is given.
     */
    public const BOT_HEADLESS = 'headless';

    /**
     * Operator (the host of `Signature-Agent`, or a parent domain of it) =>
     * bot family, for agents that sign their requests (Web Bot Auth) but send
     * a browser's User-Agent. Another operator is a generic bot.
     */
    private const SIGNED_AGENTS = [
        'chatgpt.com' => 'gptbot',
        'openai.com' => 'gptbot',
        'anthropic.com' => 'claudebot',
        'claude.ai' => 'claudebot',
        'claude.com' => 'claudebot',
        'perplexity.ai' => 'perplexitybot',
    ];

    public function __construct(
        private ConfigLoader $configLoader,
        private UserAgentParser $userAgentParser,
        private ChannelResolver $channelResolver,
        private SiteTime $siteTime,
    ) {
    }

    /**
     * A page of the site: a page view, a 404 or a bot request.
     *
     * @param int $status status code of the response
     * @param ClassificationTrace|null $trace told why the request is not counted (debug dump)
     */
    public function classify(Request $request, int $status, ?ClassificationTrace $trace = null): ?Hit
    {
        $config = $this->configLoader->load();
        if (! $this->isCollected($request, $config, $trace)) {
            return null;
        }

        [$day, $hour] = $this->dayAndHour($request);
        $userAgent = $this->userAgentParser->parse((string) $request->headers->get('User-Agent'));

        $bot = $this->bot($request, $userAgent);
        if ($bot !== null) {
            return new Hit($day, $hour, Hit::KIND_BOT, '', bot: $bot);
        }

        if (! self::isPageNavigation($request->headers, $trace)) {
            return null;
        }

        $kind = match (true) {
            $status === 404 => Hit::KIND_NOT_FOUND,
            // 304: the browser revalidated its cached copy and shows it.
            $status >= 200 && $status < 300, $status === 304 => Hit::KIND_PAGEVIEW,
            default => null,
        };
        if ($kind === null) {
            $trace?->skip(ClassificationTrace::STATUS);

            return null;
        }

        if (self::isRestoredTab($request, $userAgent)) {
            $trace?->skip(ClassificationTrace::RESTORED);

            return null;
        }

        $isReload = self::isReload($request->headers);
        if ($isReload && ! $config->countReloads) {
            $trace?->skip(ClassificationTrace::RELOAD);

            return null;
        }

        $path = Normalizer::path($request->getPathInfo(), $config->routeTemplates);
        $optOut = self::isOptOut($request->headers, $config);
        if ($optOut && $config->optOutMode === RequestAnalyticsConfig::OPT_OUT_SKIP) {
            $trace?->skip(ClassificationTrace::OPT_OUT_SKIP);

            return null;
        }

        $via = self::aliasMarker($request, $config);
        $channel = $this->channelResolver->resolve($request, $config, $via !== null);

        if ($optOut) {
            // Whether the page was an entry is about the navigation, not the
            // visitor; without it the entries of the trend would miss these visits.
            return self::minimal($day, $hour, $kind, $path, isEntry: $kind === Hit::KIND_PAGEVIEW && $channel->isEntry());
        }

        if ($kind === Hit::KIND_NOT_FOUND) {
            return new Hit($day, $hour, $kind, $path, ref: $channel->referrer);
        }

        return new Hit(
            $day,
            $hour,
            $kind,
            $path,
            $this->userAgentParser->device($userAgent, $request->headers->get('Sec-CH-UA-Mobile')),
            $this->userAgentParser->browser($userAgent, $request->headers->get('Sec-CH-UA')),
            $this->userAgentParser->os($userAgent, $request->headers->get('Sec-CH-UA-Platform')),
            self::language($request->headers),
            $channel->channel,
            $channel->source,
            $channel->campaign,
            $channel->isEntry(),
            $isReload,
            ref: $channel->channel === Channel::INTERNAL ? $channel->referrer : null,
            via: $via,
            term: self::searchTerm($request, $config),
        );
    }

    /**
     * The redirect from an alias host to the site. The row keeps the channel and
     * source of the hop: it is the first request, so its headers are the
     * reliable ones. Bots and prefetches are redirected without a row.
     */
    public function classifyAliasHop(Request $request, ?ClassificationTrace $trace = null): ?Hit
    {
        $config = $this->configLoader->load();
        if (! $this->isCollected($request, $config, $trace)) {
            return null;
        }

        if (! $this->isVisitorNavigation($request)) {
            $trace?->skip(ClassificationTrace::ALIAS_NOT_VISITOR);

            return null;
        }

        [$day, $hour] = $this->dayAndHour($request);
        $path = Normalizer::path($request->getPathInfo(), $config->routeTemplates);
        $via = mb_substr($request->getHost(), 0, 255);

        if (self::isOptOut($request->headers, $config)) {
            if ($config->optOutMode === RequestAnalyticsConfig::OPT_OUT_SKIP) {
                $trace?->skip(ClassificationTrace::OPT_OUT_SKIP);

                return null;
            }

            return self::minimal($day, $hour, Hit::KIND_ALIAS, $path, via: $via);
        }

        $channel = $this->channelResolver->resolve($request, $config);

        return new Hit($day, $hour, Hit::KIND_ALIAS, $path, channel: $channel->channel, source: $channel->source, campaign: $channel->campaign, via: $via);
    }

    private function isCollected(Request $request, RequestAnalyticsConfig $config, ?ClassificationTrace $trace = null): bool
    {
        $reason = match (true) {
            ! $config->enabled => ClassificationTrace::DISABLED,
            ! $request->isMethod(Request::METHOD_GET) => ClassificationTrace::NOT_GET,
            $config->isExcluded(Normalizer::decodedPath($request->getPathInfo())) => ClassificationTrace::EXCLUDED,
            default => null,
        };
        if ($reason !== null) {
            $trace?->skip($reason);
        }

        return $reason === null;
    }

    /**
     * A person opening a page: no bot, no prefetch, no asset or API call.
     */
    private function isVisitorNavigation(Request $request): bool
    {
        $userAgent = $this->userAgentParser->parse((string) $request->headers->get('User-Agent'));

        return $this->bot($request, $userAgent) === null && self::isPageNavigation($request->headers);
    }

    /**
     * The bot family; null for a browser.
     *
     * Besides the User-Agent: a request signed by its agent (browsers never
     * sign), the brand of a Chromium run by a script, and a request whose
     * headers contradict its User-Agent: a User-Agent is easy to copy, the
     * headers a real browser adds are not.
     *
     * Two kinds of contradiction, and they weigh differently:
     * - Something is there that the claimed browser never sends
     *   (sendsTheImpossible()). That decides alone: proxies and privacy tools
     *   remove headers, they don't add those of another browser.
     * - Something is missing or odd (isDisguised()). Only several of these
     *   together decide, so a real visitor with one odd header is counted.
     *
     * Measured on the requests of two sites in 30 days (6,515, November and
     * December 2026): with these rules 927 of the 1,551 page views counted
     * before turned out to be bots. None of the 84 views whose pictures the
     * client loaded too, as a browser does, was among them.
     *
     * Left out on purpose, because they would turn real visitors into bots on
     * the day a browser changes: an `Accept` of Chrome without `image/apng`
     * (Firefox removed the image types from its own in version 132), and
     * `Sec-Fetch-Site: none` together with a Referer (Chrome sends that for
     * pages apps open, and for Google's results). They found 25 more views.
     */
    private function bot(Request $request, UserAgentInfo $userAgent): ?string
    {
        // A generic bot may still tell more about itself below.
        if ($userAgent->bot !== null && $userAgent->bot !== UserAgentParser::BOT_GENERIC) {
            return $userAgent->bot;
        }

        $signed = self::signedAgent($request->headers);
        if ($signed !== null) {
            return $signed;
        }

        $brands = UserAgentParser::brands($request->headers->get('Sec-CH-UA'));
        if (array_key_exists('headlesschrome', $brands)) {
            return self::BOT_HEADLESS;
        }

        if ($userAgent->bot !== null) {
            return $userAgent->bot;
        }

        return self::sendsTheImpossible($request->headers, $userAgent) || $this->isDisguised($request, $userAgent, $brands)
            ? self::BOT_DISGUISED
            : null;
    }

    /**
     * Something the browser of the User-Agent never sends.
     */
    private static function sendsTheImpossible(HeaderBag $headers, UserAgentInfo $userAgent): bool
    {
        $accept = mb_strtolower((string) $headers->get('Accept'));

        // Signed exchanges are a feature of Chromium that Safari and Firefox
        // never had (MDN, "List of default Accept values"). One scraper,
        // `iPhone OS 13_2_3` with the Accept of Chrome and `zh-CN`, was 813 of
        // the 1,551 page views of the two sites.
        if ($userAgent->neverChromium && str_contains($accept, 'application/signed-exchange')) {
            return true;
        }

        // Browsers open a page with an Accept that names HTML (the Fetch
        // standard gives the value). Scripts that drive a browser set their
        // own, such as `*/*` or `application/json`, for all requests.
        if ($accept !== '' && ! str_contains($accept, 'text/html') && self::isDocument($headers) && $headers->has('Sec-Fetch-Dest')) {
            return true;
        }

        // A browser writes the address of a page with its path, at least
        // `https://www.google.com/`. A Referer `https://www.google.com` was
        // typed by somebody: such requests were 3 of the 24 visits "from
        // Google". Apps do write it by hand (`http://m.facebook.com` of the
        // Facebook app), so their web views are left out, and so is what is
        // no browser we know.
        return ! $userAgent->inApp && $userAgent->browser !== UserAgentParser::OTHER
            && preg_match('~^https?://[^/?#]+$~i', mb_trim((string) $headers->get('Referer'))) === 1;
    }

    /**
     * The family of an agent that signs its requests (HTTP Message
     * Signatures, as Web Bot Auth uses them); null for an unsigned request.
     * Only that a signature is there is used: verifying it would mean
     * fetching the agent's keys, and a request that claims to be signed is
     * no browser either way.
     */
    private static function signedAgent(HeaderBag $headers): ?string
    {
        if (! $headers->has('Signature-Agent') && ! $headers->has('Signature-Input')) {
            return null;
        }

        if (preg_match('~https?://([a-z0-9.-]+)~i', (string) $headers->get('Signature-Agent'), $matches) === 1) {
            $host = mb_strtolower($matches[1]);
            foreach (self::SIGNED_AGENTS as $domain => $family) {
                if ($host === $domain || str_ends_with($host, '.' . $domain)) {
                    return $family;
                }
            }
        }

        return UserAgentParser::BOT_GENERIC;
    }

    /**
     * A client that claims to be a recent browser but does not behave like
     * one.
     *
     * @param array<string, int|null> $brands of `Sec-CH-UA`
     */
    private function isDisguised(Request $request, UserAgentInfo $userAgent, array $brands): bool
    {
        $major = $userAgent->chromiumMajor;
        $headers = $request->headers;
        $missingFetchMetadata = ! $headers->has('Sec-Fetch-Mode');
        $missingLanguage = ! $headers->has('Accept-Language');

        if ($major === null || $major < self::CHROMIUM_WITH_FETCH_METADATA) {
            // Firefox 90+ and Safari 16.4+ have no Client Hints, but send
            // both of these with every page.
            return $userAgent->sendsFetchMetadata && $missingFetchMetadata && $missingLanguage;
        }

        // Chrome on iOS is WebKit with a Chromium name: no Client Hints.
        if (str_contains((string) $headers->get('User-Agent'), 'CriOS/') || $userAgent->os === UserAgentParser::OS_IOS) {
            return $missingFetchMetadata && $missingLanguage;
        }

        // Strong: the browser reports another version than its User-Agent.
        // Every Chromium browser (Chrome, Edge, Opera, Samsung, Brave, …)
        // sends its engine as "Chromium" with the version of "Chrome/" in the
        // User-Agent.
        $engine = $brands['chromium'] ?? null;
        if ($engine !== null && $engine !== $major) {
            return true;
        }

        $platform = UserAgentParser::platform($headers->get('Sec-CH-UA-Platform'));

        return array_sum([
            $missingFetchMetadata,
            $missingLanguage,
            // Client Hints come only over HTTPS (and on localhost); behind a
            // proxy that needs `framework.trusted_proxies` to be known.
            $request->isSecure() && $brands === [],
            // Nothing but the engine: a bare Chromium build, e.g. a headless one.
            array_keys($brands) === ['chromium'],
            $platform !== null && self::contradicts($platform, $userAgent->os),
        ]) >= self::DISGUISE_SIGNALS;
    }

    /**
     * Whether the OS of `Sec-CH-UA-Platform` and the one of the User-Agent
     * cannot both be true. "Request desktop site" on Android sends a Linux
     * User-Agent with the Android platform; that is a real browser.
     */
    private static function contradicts(string $platform, string $userAgentOs): bool
    {
        if ($platform === UserAgentParser::OTHER || $userAgentOs === UserAgentParser::OTHER || $platform === $userAgentOs) {
            return false;
        }

        return ! ($platform === UserAgentParser::OS_ANDROID && $userAgentOs === UserAgentParser::OS_LINUX);
    }

    private static function isPageNavigation(HeaderBag $headers, ?ClassificationTrace $trace = null): bool
    {
        if (self::isPrefetch($headers)) {
            $trace?->skip(ClassificationTrace::PREFETCH);

            return false;
        }

        if (! self::isDocument($headers)) {
            $trace?->skip(ClassificationTrace::NOT_DOCUMENT);

            return false;
        }

        return true;
    }

    private static function isDocument(HeaderBag $headers): bool
    {
        if ($headers->has('Sec-Fetch-Dest')) {
            return $headers->get('Sec-Fetch-Dest') === 'document' && $headers->get('Sec-Fetch-Mode') === 'navigate';
        }

        return str_contains(mb_strtolower((string) $headers->get('Accept')), 'text/html');
    }

    private static function isPrefetch(HeaderBag $headers): bool
    {
        return str_contains(mb_strtolower((string) $headers->get('Sec-Purpose')), 'prefetch')
            || mb_strtolower((string) $headers->get('Purpose')) === 'prefetch'
            || mb_strtolower((string) $headers->get('X-Moz')) === 'prefetch'
            || mb_strtolower((string) $headers->get('X-Purpose')) === 'preview';
    }

    private static function isReload(HeaderBag $headers): bool
    {
        $cacheControl = mb_strtolower((string) $headers->get('Cache-Control'));

        return str_contains($cacheControl, 'max-age=0') || str_contains($cacheControl, 'no-cache');
    }

    /**
     * A tab that iOS had dropped from memory, or Safari kept from its last
     * run, and that is loaded again when the visitor comes back to the
     * browser. Nobody opened the page: like one restored from the
     * back/forward cache, it is no page view.
     *
     * The Referer is still the page of this site the tab was opened from, but
     * `Sec-Fetch-Site` says that no page of this site asked for it. One
     * phone with one forgotten tab made 107 of the 144 views of a page that
     * way, in 24 days, and as many clicks from the homepage to it.
     *
     * Only WebKit is known to do so. The price: in Safari, a click on a link
     * that leads back here through another site (a login, a payment) looks the
     * same and is not counted. A Referer of `http://` is left alone: from
     * there to `https://` is "cross-site" for any click.
     */
    private static function isRestoredTab(Request $request, UserAgentInfo $userAgent): bool
    {
        if ($request->headers->get('Sec-Fetch-Site') !== 'cross-site'
            || ($userAgent->browser !== 'safari' && $userAgent->os !== UserAgentParser::OS_IOS)
        ) {
            return false;
        }

        $referer = parse_url((string) $request->headers->get('Referer'));

        return is_array($referer)
            && mb_strtolower($referer['scheme'] ?? '') === 'https'
            && mb_strtolower($referer['host'] ?? '') === $request->getHost();
    }

    /**
     * Tells the debug dump about an opt-out before anything else is decided:
     * the signal counts for every request, also for one that is not counted.
     * When the config cannot say whether to respect it, it is respected.
     */
    public function markOptOut(Request $request, ClassificationTrace $trace): void
    {
        try {
            $trace->optOut = self::isOptOut($request->headers, $this->configLoader->load());
        } catch (Throwable) {
            $trace->optOut = $request->headers->has('Sec-GPC') || $request->headers->has('DNT');
        }
    }

    private static function isOptOut(HeaderBag $headers, RequestAnalyticsConfig $config): bool
    {
        return ($config->honorGpc && mb_trim((string) $headers->get('Sec-GPC')) === '1')
            || ($config->honorDnt && mb_trim((string) $headers->get('DNT')) === '1');
    }

    /**
     * The row for a visitor who sent an opt-out signal: what was requested and
     * when, nothing about who requested it (language `und`).
     */
    private static function minimal(string $day, int $hour, string $kind, string $path, ?string $via = null, bool $isEntry = false): Hit
    {
        return new Hit(
            $day,
            $hour,
            $kind,
            $path,
            Hit::OPT_OUT,
            Hit::OPT_OUT,
            Hit::OPT_OUT,
            channel: Hit::OPT_OUT,
            source: Hit::OPT_OUT,
            campaign: Hit::OPT_OUT,
            isEntry: $isEntry,
            via: $via,
        );
    }

    /**
     * Base subtag of the first `Accept-Language` entry: `cs-CZ,cs;q=0.9` is `cs`.
     */
    private static function language(HeaderBag $headers): string
    {
        $first = mb_strtolower(mb_trim(explode(',', (string) $headers->get('Accept-Language'))[0]));

        return preg_match('/^([a-z]{2,3})(?:[-_;]|$)/', $first, $matches) === 1 ? $matches[1] : Hit::UNKNOWN_LANGUAGE;
    }

    /**
     * The alias marker of the URL (`?ra_via=…`), if the config lists it.
     */
    private static function aliasMarker(Request $request, RequestAnalyticsConfig $config): ?string
    {
        $marker = $request->query->all()[$config->aliasParam] ?? null;
        if (! is_string($marker)) {
            return null;
        }

        $marker = mb_rtrim(mb_strtolower(mb_trim($marker)), '.');

        return $config->isAliasMarker($marker) ? mb_substr($marker, 0, 255) : null;
    }

    private static function searchTerm(Request $request, RequestAnalyticsConfig $config): ?string
    {
        $query = $request->query->all();
        foreach ($config->searchParams as $parameter) {
            $term = $query[$parameter] ?? null;
            if (is_string($term) && mb_trim($term) !== '') {
                return Normalizer::searchTerm($term);
            }
        }

        return null;
    }

    /**
     * @return array{string, int} day (Y-m-d) and hour (0-23) in the site timezone
     */
    private function dayAndHour(Request $request): array
    {
        $timestamp = $request->server->get('REQUEST_TIME');
        $receivedAt = is_numeric($timestamp) ? $this->siteTime->at((int) $timestamp) : $this->siteTime->now();

        return [$receivedAt->format('Y-m-d'), (int) $receivedAt->format('G')];
    }
}
