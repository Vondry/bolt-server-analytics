<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Collector;

/**
 * Device class, browser family, OS family and bot family of a request. Every
 * value comes from a fixed list, so the stored dimensions stay small.
 *
 * The classification of a User-Agent string is memoised in the process only.
 * It takes some 15 µs; a shared cache (APCu) would save little, and anybody
 * could fill it with made-up User-Agents, pushing out the caches of the site
 * and of other sites on the server.
 *
 * Only the first MAX_LENGTH bytes are read. The time some patterns take grows
 * with the square of the length, and a server may let a header of many
 * kilobytes through.
 */
final class UserAgentParser
{
    public const DEVICE_DESKTOP = 'desktop';
    public const DEVICE_MOBILE = 'mobile';
    public const DEVICE_TABLET = 'tablet';
    public const DEVICE_TV = 'tv';
    public const OTHER = 'other';
    public const OS_ANDROID = 'android';
    public const OS_IOS = 'ios';
    public const OS_LINUX = 'linux';
    public const BOT_GENERIC = 'generic';
    public const BROWSER_WEBVIEW = 'webview';

    /**
     * Words of a User-Agent that admits to being automated, for the bots no
     * family names. A contact URL (`+http…`) is one: browsers never send it.
     * Not "bot" in "Cubot", a brand of phones.
     */
    private const BOT_PATTERN = '~(?<!cu)bot|crawl|spider|slurp|fetch|scan|scrape|monitor|preview|headless|lighthouse|pagespeed|curl|wget|python-requests|httpclient|go-http-client|java/|axios|node-fetch|okhttp|facebookexternalhit|nutch|heritrix|\+https?://~i';

    /**
     * Case-insensitive alternatives, checked in this order before the pattern
     * above; the first match names the family. Many agents do not call
     * themselves bots (`Claude-User`, `Perplexity-User`, `Google-Agent`,
     * `Scrapy`), so a family stands on its own. Its tokens must never appear
     * in a browser's User-Agent.
     *
     * The AI families are one per operator, whatever the agent does for it
     * (training crawler, search index, fetch on a user's question, hosted
     * browser). Google's AI agents are kept apart from Googlebot, which is a
     * search engine.
     */
    private const BOT_FAMILIES = [
        // Search engines.
        'googlebot' => 'googlebot[/-]|google-inspectiontool|googleother|adsbot-google|mediapartners-google|storebot-google|apis-google|google-safety|google-read-aloud|google-site-verification|google-cws|feedfetcher-google|googleproducer|googlemessages|google-pinpoint|google-ads-conversions',
        'bingbot' => 'bingbot|bingpreview|microsoftpreview|msnbot|adidxbot',
        'seznambot' => 'seznambot|seznamhomepagecrawler|seznam screenshot-generator|sklikbot',
        'applebot' => 'applebot',
        'duckduckbot' => 'duckduckbot|duckassistbot',
        // Every Yandex robot links to yandex.com/bots; YaBrowser does not.
        'yandexbot' => 'yandex\w*bot|yandex\.(?:com|ru)/bots|yadirectfetcher',
        'baiduspider' => 'baiduspider',
        'petalbot' => 'petalbot',
        'qwant' => 'qwantbot|qwantify',
        'mojeek' => 'mojeekbot',
        'kagi' => 'kagibot',
        'yahoo' => 'yahoo! slurp|y!j-',
        'naver' => 'yeti/\d|naverbot',
        'daum' => 'daumoa|daum/\d',
        'coccoc' => 'coccocbot|coccoc/\d',
        'seekport' => 'seekportbot|seekport crawler',
        'mailru' => 'mail\.ru_bot',
        // Not "sogou": the Sogou mobile browser says so too.
        'sogou' => 'sogou[\w ]*spider',
        'qihoo' => '360spider|haosouspider',
        'yisou' => 'yisouspider',

        // SEO tools.
        'ahrefs' => 'ahrefs',
        'semrush' => 'semrush|siteauditbot|splitsignalbot|rytebot',
        'mj12bot' => 'mj12bot',
        'dotbot' => 'dotbot|rogerbot',
        'screamingfrog' => 'screaming frog seo spider',
        'sitebulb' => 'sitebulb',
        'blexbot' => 'blexbot',
        'serpstat' => 'serpstatbot',
        'dataforseo' => 'dataforseobot',
        'barkrowler' => 'barkrowler',
        'seranking' => 'serankingbacklinksbot',
        'sistrix' => 'sistrix',
        'seobility' => 'seobilitybot',
        'xovi' => 'xovibot|xovionpagecrawler',
        'oncrawl' => 'oncrawl',
        'megaindex' => 'megaindex',
        'siteimprove' => 'siteimprove',
        'contentking' => 'contentkingapp',

        // AI operators.
        'gemini' => 'google-agent|googleagent-|google-gemininotebook|google-notebooklm|google-cloudvertexbot',
        'gptbot' => 'gptbot|chatgpt-user|oai-searchbot|oai-adsbot',
        'claudebot' => 'claudebot|claude-user|claude-searchbot|claude-agent|claude-web|anthropic-ai',
        'perplexitybot' => 'perplexitybot|perplexity-user',
        'mistral' => 'mistralai-user',
        'bytespider' => 'bytespider',
        'amazonbot' => 'amazonbot',
        'ccbot' => 'ccbot',

        // Link previews, monitoring, scripts.
        'facebook' => 'facebookexternalhit|facebookbot|meta-(?:externalagent|externalads|externalfetcher|webindexer)',
        'twitterbot' => 'twitterbot',
        'linkedinbot' => 'linkedinbot',
        'pinterestbot' => 'pinterestbot|pinterest/0\.',
        'slackbot' => 'slackbot|slack-imgproxy',
        'telegrambot' => 'telegrambot',
        'discordbot' => 'discordbot',
        'uptimerobot' => 'uptimerobot',
        // An uptime monitor of a Czech hosting: a check about every half hour
        // is two of three bot requests of a small site, so not "unknown".
        'wedos' => 'wedos online',
        'lighthouse' => 'lighthouse|pagespeed',
        'headless' => 'headless',
        'curl' => '^curl/',
        'wget' => '^wget/',
        'python' => 'python-requests|python-urllib|python-httpx|aiohttp|httpx|pycurl|scrapy',
        'perl' => 'libwww-perl|lwp::',
        'go' => 'go-http-client',
        'java' => 'java/|okhttp|apache-httpclient',
        'node' => 'axios|node-fetch|undici',
    ];

    /**
     * A family's token starts a word ("commoncrawl.org" is not Oncrawl).
     * After these words it is a bot copying another one's
     * rules ("like Googlebot", "compatible with Googlebot", "Following
     * Mediapartners-Google", "Fake-Googlebot", "TelegramBot (like
     * TwitterBot)"), not that bot.
     */
    private const IMITATION = '(?<!like |with |following |fake-|like a )';

    /**
     * Every browser names its engine. A User-Agent without one is a program,
     * whatever it calls itself: a list of words (BOT_PATTERN) never knows the
     * next `ContactFormFinder/1.0`, `domain-miner/0.1` or `Acme site-check`.
     * On two sites in 30 days, such programs were counted as 52 page views,
     * and none of them loaded a picture of the page.
     */
    private const ENGINE_PATTERN = '~AppleWebKit/|Gecko/|KHTML/|Trident/|MSIE |Presto/|Goanna/|Servo/|Ladybird/~';

    /**
     * `(compatible; Name/1.0)` is how robots introduce themselves. Of the
     * browsers only Internet Explorer and Konqueror did so.
     */
    private const COMPATIBLE_PATTERN = '~compatible;(?!.*(?:MSIE |Konqueror/))~i';

    /**
     * Browsers that name no engine: text browsers and other small ones, and
     * the Facebook app, which at times sends only its own part.
     */
    private const ENGINELESS_BROWSER_PATTERN = '~^(?:Lynx|w3m|E?Links|Dillo|NetSurf)\b|^\[FB(?:AN|_IAB)/~';

    /**
     * The web view of an app on Android (`; wv`, or `Version/4.0` in front of
     * Chrome), and the apps of Meta on any system.
     */
    private const IN_APP_PATTERN = '~; wv\)|Version/4\.0 Chrome/|FBA[NV]/|FB_IAB/|Instagram ~';

    /**
     * The web view of an app on iOS: WebKit without the `Version/` of Safari.
     * Chrome, Firefox and Edge on iOS are found by their names before. So is
     * the Facebook app that names no engine.
     */
    private const WEB_VIEW_PATTERN = '~^(?=.*(?:iPhone|iPad|iPod))(?=.*AppleWebKit/)(?!.*Version/)|^\[FB(?:AN|_IAB)/~';

    private const DEVICE_TV_PATTERN = '~SmartTV|SMART-TV|Tizen|Web0S|AppleTV|CrKey|BRAVIA|HbbTV~i';
    private const DEVICE_TABLET_PATTERN = '~iPad|Tablet|PlayBook|Silk|(Android(?!.*Mobile))~i';
    private const DEVICE_MOBILE_PATTERN = '~Mobi|iPhone|iPod|Android.*Mobile|Windows Phone|FB4A|FBIOS~i';

    /**
     * Checked in this order.
     */
    private const BROWSERS = [
        'edge' => '~Edg/|EdgA/|EdgiOS/~',
        'opera' => '~OPR/|Opera~',
        'samsung' => '~SamsungBrowser/~',
        'yandex' => '~YaBrowser/~',
        'seznam' => '~SznProhlizec/~',
        'firefox' => '~Firefox/|FxiOS/~',
        'chrome' => '~CriOS/|Chrome/~',
        'safari' => '~Version/.*Safari/~',
    ];

    /**
     * Checked in this order. `FB4A` and `FBIOS`: the Facebook app for Android
     * and iOS, when it sends only its own part of the User-Agent.
     */
    private const OPERATING_SYSTEMS = [
        'windows' => '~Windows~',
        'android' => '~Android|FB4A~',
        'ios' => '~iPhone|iPad|iPod|FBIOS~',
        'macos' => '~Mac OS X|Macintosh~',
        'chromeos' => '~CrOS~',
        'linux' => '~Linux~',
    ];

    /**
     * Brands of `Sec-CH-UA`, lowercase.
     */
    private const BRANDS = [
        'google chrome' => 'chrome',
        'microsoft edge' => 'edge',
        'opera' => 'opera',
        'opera gx' => 'opera',
        'samsung internet' => 'samsung',
        'yandex' => 'yandex',
        'yabrowser' => 'yandex',
        'sznprohlizec' => 'seznam',
        'brave' => 'brave',
        'vivaldi' => 'vivaldi',
        'duckduckgo' => 'duckduckgo',
        self::BRAND_WEBVIEW => self::BROWSER_WEBVIEW,
        self::BRAND_ENGINE => 'chromium',
    ];

    /**
     * Brands that say what a browser is built on. A browser with a name of
     * its own sends them too.
     */
    private const BRAND_ENGINE = 'chromium';

    private const BRAND_WEBVIEW = 'android webview';

    /**
     * Values of `Sec-CH-UA-Platform`, lowercase.
     */
    private const PLATFORMS = [
        'windows' => 'windows',
        'android' => 'android',
        'ios' => 'ios',
        'macos' => 'macos',
        'chrome os' => 'chromeos',
        'chromium os' => 'chromeos',
        'linux' => 'linux',
    ];

    /**
     * The first versions of Firefox and Safari that send `Sec-Fetch-*` (over
     * HTTPS) with every page they open; Safari as major * 100 + minor.
     */
    private const FIREFOX_WITH_FETCH_METADATA = 90;

    private const SAFARI_WITH_FETCH_METADATA = 1604;
    private const MEMO_SIZE = 256;

    /**
     * Bytes of a User-Agent that are read and kept. Browsers send 100 to 300;
     * apps with a web view (Facebook, Instagram, WeChat) name themselves at the
     * end of some 500, rarely more.
     */
    private const MAX_LENGTH = 2048;

    /** @var array<string, UserAgentInfo> */
    private array $memo = [];

    /**
     * Classification of the User-Agent string alone.
     */
    public function parse(string $userAgent): UserAgentInfo
    {
        $userAgent = mb_substr($userAgent, 0, self::MAX_LENGTH, '8bit');
        if (isset($this->memo[$userAgent])) {
            return $this->memo[$userAgent];
        }

        if (count($this->memo) >= self::MEMO_SIZE) {
            $this->memo = [];
        }

        return $this->memo[$userAgent] = self::classify($userAgent);
    }

    /**
     * `Sec-CH-UA-Mobile: ?1` wins over the User-Agent string.
     */
    public function device(UserAgentInfo $info, ?string $secChUaMobile): string
    {
        return $secChUaMobile !== null && mb_trim($secChUaMobile) === '?1' ? self::DEVICE_MOBILE : $info->device;
    }

    /**
     * The most specific brand of `Sec-CH-UA`; the User-Agent string without
     * the header. Browsers send their brands in random order: the one of
     * Seznam sends `"Android WebView", "Chromium", "SznProhlizec"`, so the
     * first brand would make it a web view on one day and Seznam on another.
     */
    public function browser(UserAgentInfo $info, ?string $secChUa): string
    {
        $brands = array_keys(self::brands($secChUa));
        if ($brands === []) {
            return $info->browser;
        }

        $brand = array_values(array_diff($brands, [self::BRAND_ENGINE, self::BRAND_WEBVIEW]))[0]
            ?? (in_array(self::BRAND_WEBVIEW, $brands, true) ? self::BRAND_WEBVIEW : self::BRAND_ENGINE);

        return self::BRANDS[$brand] ?? self::OTHER;
    }

    /**
     * The brands of `Sec-CH-UA` with their major version, lowercase, in the
     * order sent, without GREASE entries (`"Not_A Brand"`, `"Not)A;Brand"`, …:
     * fake brands browsers add on purpose). Empty without the header.
     *
     * @return array<string, int|null> brand => major version
     */
    public static function brands(?string $secChUa): array
    {
        if ($secChUa === null || preg_match_all('~"((?:[^"\\\\]|\\\\.)*)"\s*;\s*v="?(\d*)~', $secChUa, $matches, PREG_SET_ORDER) < 1) {
            return [];
        }

        $brands = [];
        foreach ($matches as [, $brand, $version]) {
            $brand = mb_strtolower(mb_trim(stripslashes($brand)));
            if ($brand === '' || preg_match('~not.?a.?brand~', $brand) === 1) {
                continue;
            }

            $brands[$brand] ??= $version === '' ? null : (int) $version;
        }

        return $brands;
    }

    /**
     * The OS family of `Sec-CH-UA-Platform`; null without the header or with
     * an empty or "Unknown" one.
     */
    public static function platform(?string $secChUaPlatform): ?string
    {
        if ($secChUaPlatform === null) {
            return null;
        }

        $platform = mb_strtolower(mb_trim($secChUaPlatform, " \t\""));
        if ($platform === '' || $platform === 'unknown') {
            return null;
        }

        return self::PLATFORMS[$platform] ?? self::OTHER;
    }

    /**
     * `Sec-CH-UA-Platform` wins over the User-Agent string.
     */
    public function os(UserAgentInfo $info, ?string $secChUaPlatform): string
    {
        return self::platform($secChUaPlatform) ?? $info->os;
    }

    private static function classify(string $userAgent): UserAgentInfo
    {
        $browser = self::first(self::BROWSERS, $userAgent)
            ?? (preg_match(self::WEB_VIEW_PATTERN, $userAgent) === 1 ? self::BROWSER_WEBVIEW : self::OTHER);
        $chromiumMajor = preg_match('~(?:Chrome|CriOS)/(\d+)~', $userAgent, $matches) === 1 ? (int) $matches[1] : null;

        return new UserAgentInfo(
            self::deviceOf($userAgent),
            $browser,
            self::first(self::OPERATING_SYSTEMS, $userAgent) ?? self::OTHER,
            self::botOf($userAgent),
            $chromiumMajor,
            self::sendsFetchMetadata($browser, $userAgent),
            // Not Firefox on iOS: Apple allows other engines there in the EU.
            $chromiumMajor === null && ($browser === 'safari' || ($browser === 'firefox' && ! str_contains($userAgent, 'FxiOS/'))),
            $browser === self::BROWSER_WEBVIEW || preg_match(self::IN_APP_PATTERN, $userAgent) === 1,
        );
    }

    /**
     * Whether the string claims a Firefox or Safari that sends `Sec-Fetch-*`
     * and `Accept-Language` with every page it opens. Not Firefox on iOS
     * (`FxiOS`, WebKit) or an app's web view (no `Version/`).
     */
    private static function sendsFetchMetadata(string $browser, string $userAgent): bool
    {
        return match ($browser) {
            'firefox' => preg_match('~Firefox/(\d+)~', $userAgent, $matches) === 1
                && (int) $matches[1] >= self::FIREFOX_WITH_FETCH_METADATA,
            'safari' => preg_match('~Version/(\d+)\.(\d+)~', $userAgent, $matches) === 1
                && (int) $matches[1] * 100 + (int) $matches[2] >= self::SAFARI_WITH_FETCH_METADATA,
            default => false,
        };
    }

    private static function botOf(string $userAgent): ?string
    {
        if (mb_trim($userAgent) === '') {
            return self::BOT_GENERIC;
        }

        foreach (self::BOT_FAMILIES as $family => $tokens) {
            if (preg_match('~' . self::IMITATION . '\\b(?:' . $tokens . ')~i', $userAgent) === 1) {
                return $family;
            }
        }

        return preg_match(self::BOT_PATTERN, $userAgent) === 1 || ! self::isBrowser($userAgent) ? self::BOT_GENERIC : null;
    }

    /**
     * Whether the string has the form of a browser's.
     */
    private static function isBrowser(string $userAgent): bool
    {
        return preg_match(self::ENGINELESS_BROWSER_PATTERN, $userAgent) === 1
            || (preg_match(self::ENGINE_PATTERN, $userAgent) === 1 && preg_match(self::COMPATIBLE_PATTERN, $userAgent) !== 1);
    }

    private static function deviceOf(string $userAgent): string
    {
        return match (true) {
            preg_match(self::DEVICE_TV_PATTERN, $userAgent) === 1 => self::DEVICE_TV,
            preg_match(self::DEVICE_TABLET_PATTERN, $userAgent) === 1 => self::DEVICE_TABLET,
            preg_match(self::DEVICE_MOBILE_PATTERN, $userAgent) === 1 => self::DEVICE_MOBILE,
            default => self::DEVICE_DESKTOP,
        };
    }

    /**
     * @param array<string, string> $patterns name => regular expression
     */
    private static function first(array $patterns, string $userAgent): ?string
    {
        foreach ($patterns as $name => $pattern) {
            if (preg_match($pattern, $userAgent) === 1) {
                return $name;
            }
        }

        return null;
    }
}
