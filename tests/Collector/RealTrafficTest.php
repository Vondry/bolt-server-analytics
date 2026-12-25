<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Collector;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use TomVondracek\RequestAnalytics\Collector\Hit;
use TomVondracek\RequestAnalytics\Tests\Support\Project;

/**
 * Requests as they came to two live sites in 30 days (debug dumps of November
 * and December 2026, 6,515 requests), each with what it has to be counted as.
 * The rules of HitClassifier, UserAgentParser and ChannelResolver were chosen
 * on this traffic, so a change of a rule has to get past it.
 *
 * The headers are complete, as they were sent. Only the site, the pages, the
 * click IDs and the model and build numbers of phones are replaced.
 */
final class RealTrafficTest extends TestCase
{
    private const SITE = 'https://rockfest-kurim.cz';
    private const ACCEPT_CHROME = 'text/html,application/xhtml+xml,application/xml;q=0.9,image/jxl,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7';
    private const ACCEPT_CHROME_OLDER = 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.7';
    private const ACCEPT_PLAIN = 'text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8';

    private Project $project;

    protected function setUp(): void
    {
        // The defaults of the extension: no config file.
        $this->project = new Project();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /**
     * @param array<string, string> $headers
     * @param array{string, string, string, string, string, string} $expected device, browser, OS, language, channel, source
     */
    #[DataProvider('visitors')]
    public function testVisitorIsCounted(string $path, array $headers, array $expected): void
    {
        $hit = $this->classify($path, $headers);

        self::assertSame(Hit::KIND_PAGEVIEW, $hit?->kind, (string) $hit?->bot);
        self::assertSame($expected, [$hit->device, $hit->browser, $hit->os, $hit->lang, $hit->channel, $hit->source]);
    }

    /**
     * Most of them loaded the pictures of the page, too.
     *
     * @return iterable<string, array{string, array<string, string>, array{string, string, string, string, string, string}}>
     */
    public static function visitors(): iterable
    {
        yield 'Chrome on Windows, from Google' => ['/program', [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'cs-CZ,cs;q=0.9',
            'Referer' => 'https://www.google.com/',
            'Sec-CH-UA' => '"Chromium";v="158", "Not.A/Brand";v="24", "Google Chrome";v="158"',
            'Sec-CH-UA-Mobile' => '?0',
            'Sec-CH-UA-Platform' => '"Windows"',
        ] + self::navigation('cross-site', '?1'), ['desktop', 'chrome', 'windows', 'cs', 'organic_search', 'google']];

        yield 'Safari on iPhone, from Google' => ['/program', [
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/27.2 Mobile/15E148 Safari/604.1',
            'Accept' => self::ACCEPT_PLAIN,
            'Accept-Language' => 'cs-CZ,cs;q=0.9',
            'Referer' => 'https://www.google.com/',
        ] + self::navigation('cross-site'), ['mobile', 'safari', 'ios', 'cs', 'organic_search', 'google']];

        yield 'Chrome on iPhone, a click on the site' => ['/program', [
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 27_2_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/158.0.8127.86 Mobile/15E148 Safari/604.1',
            'Accept' => self::ACCEPT_PLAIN,
            'Accept-Language' => 'cs-CZ,cs;q=0.9',
            'Referer' => self::SITE . '/',
        ] + self::navigation('same-origin'), ['mobile', 'chrome', 'ios', 'cs', 'internal', '']];

        yield 'Firefox on Linux, address typed' => ['/', [
            'User-Agent' => 'Mozilla/5.0 (X11; Linux x86_64; rv:153.0) Gecko/20100101 Firefox/153.0',
            'Accept' => self::ACCEPT_PLAIN,
            'Accept-Language' => 'en-US,en;q=0.5',
        ] + self::navigation('none', '?1'), ['desktop', 'firefox', 'linux', 'en', 'direct', '']];

        yield 'Opera on macOS, from Google' => ['/', [
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36 OPR/141.0.0.0',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'cs,en;q=0.9,sk;q=0.8,hu;q=0.7,pl;q=0.6',
            'Referer' => 'https://www.google.com/',
            'Sec-CH-UA' => '"Chromium";v="158", "Not.A/Brand";v="24", "Opera";v="141"',
            'Sec-CH-UA-Mobile' => '?0',
            'Sec-CH-UA-Platform' => '"macOS"',
        ] + self::navigation('cross-site', '?1'), ['desktop', 'opera', 'macos', 'cs', 'organic_search', 'google']];

        yield 'Chrome on Android, from an app that sends no Referer' => ['/', [
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Mobile Safari/537.36',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'cs-CZ,cs;q=0.9,en;q=0.8',
            'Sec-CH-UA' => '"Chromium";v="158", "Not.A/Brand";v="24", "Google Chrome";v="158"',
            'Sec-CH-UA-Mobile' => '?1',
            'Sec-CH-UA-Platform' => '"Android"',
        ] + self::navigation('cross-site'), ['mobile', 'chrome', 'android', 'cs', 'unknown', '']];

        yield 'Seznam browser on Android, its own brand last' => ['/', [
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 16; SM-A000B Build/AAAA.000000.000) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/158.0.8127.92 Mobile Safari/537.36 SznProhlizec/21.0.0a',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'cs-CZ,cs;q=0.9,en-US;q=0.8,en;q=0.7',
            'Sec-CH-UA' => '"Chromium";v="158", "Not.A/Brand";v="24", "Android WebView";v="158", "SznProhlizec";v="21.0.0"',
            'Sec-CH-UA-Mobile' => '?1',
            'Sec-CH-UA-Platform' => '"Android"',
        ] + self::navigation('none', '?1'), ['mobile', 'seznam', 'android', 'cs', 'direct', '']];

        yield 'Instagram on iPhone, the link in a profile' => ['/?utm_source=ig&utm_medium=social&utm_content=link_in_bio&fbclid=abc', [
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22H000 Instagram 459.1.0.33.64 (iPhone12,1; iOS 18_7_8; cs_CZ; cs; scale=2.00; 828x1792; IABMV/1; 1000000000) Safari/604.1',
            'Accept' => self::ACCEPT_PLAIN,
            'Accept-Language' => 'cs-CZ,cs;q=0.9',
            'Referer' => 'https://l.instagram.com/',
        ] + self::navigation('cross-site'), ['mobile', 'webview', 'ios', 'cs', 'social', 'instagram']];

        yield 'Instagram on Android, the link in a profile' => ['/?utm_source=ig&utm_medium=social&utm_content=link_in_bio&fbclid=abc', [
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 16; 2300AAA00A Build/AAAA.000000.000; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/159.0.8154.102 Mobile Safari/537.36 Instagram 459.1.0.56.68 Android (36/16; 480dpi; 1220x2712; Xiaomi/Redmi; 2300AAA00A; cs_CZ; 1000000000; IABMV/1)',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'cs-CZ,cs;q=0.9,en-US;q=0.8,en;q=0.7',
            'Referer' => 'https://l.instagram.com/',
            'Sec-CH-UA' => '"Android WebView";v="159", "Not/A)Brand";v="8", "Chromium";v="159"',
            'Sec-CH-UA-Mobile' => '?1',
            'Sec-CH-UA-Platform' => '"Android"',
        ] + self::navigation('cross-site'), ['mobile', 'webview', 'android', 'cs', 'social', 'instagram']];

        yield 'Facebook on Android' => ['/?fbclid=abc', [
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 16; 2300AAA00A Build/AAAA.000000.000) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/158.0.8127.62 Mobile Safari/537.36 [FB_IAB/FB4A;FBAV/588.0.0.42.55;IABMV/1;]',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'cs-CZ,cs;q=0.9,en-US;q=0.8,en;q=0.7',
            'Referer' => 'https://lm.facebook.com/',
            'Sec-CH-UA' => '"Chromium";v="158", "Not.A/Brand";v="24", "Android WebView";v="158"',
            'Sec-CH-UA-Mobile' => '?1',
            'Sec-CH-UA-Platform' => '"Android"',
        ] + self::navigation('cross-site'), ['mobile', 'webview', 'android', 'cs', 'social', 'facebook']];

        // Looks like a forgery in three ways (no browser engine, the Accept
        // of Chromium without its name, a Referer without a path), and is a
        // person: the pictures were loaded, too.
        yield 'Facebook on Android, with only its own part of the User-Agent' => ['/?fbclid=abc', [
            'User-Agent' => '[FBAN/FB4A;FBAV/588.0.0.42.55;FBBV/1000000000;FBDM/{density=3.25,width=1220,height=2712};FBLC/cs_CZ;FBRV/1000000000;FBCR/O2 CZ;FBMF/Xiaomi;FBBD/Xiaomi;FBPN/com.facebook.katana;FBDV/2300AAA00A;FBSV/16;FBBK/1;FBOP/1;FBCA/arm64-v8a:;]',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'cs-CZ',
            'Referer' => 'http://m.facebook.com',
        ] + self::navigation('cross-site'), ['mobile', 'webview', 'android', 'cs', 'social', 'facebook']];

        // The app opens the page itself, and says where from.
        yield 'Facebook on Android, "none" with a Referer' => ['/', [
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 15; 2500AAA0AA Build/AAAA.000000.000) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/159.0.8154.104 Mobile Safari/537.36 [FB_IAB/FB4A;FBAV/591.1.0.61.56;IABMV/1;]',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'cs-CZ,cs;q=0.9,en-US;q=0.8,en;q=0.7',
            'Referer' => 'http://m.facebook.com/',
            'Sec-CH-UA' => '"Android WebView";v="159", "Not/A)Brand";v="8", "Chromium";v="159"',
            'Sec-CH-UA-Mobile' => '?1',
            'Sec-CH-UA-Platform' => '"Android"',
        ] + self::navigation('none', '?1'), ['mobile', 'webview', 'android', 'cs', 'social', 'facebook']];

        yield 'an app on iPhone that does not say its name' => ['/', [
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148',
            'Accept' => self::ACCEPT_PLAIN,
            'Accept-Language' => 'cs-CZ,cs;q=0.9',
        ] + self::navigation('none'), ['mobile', 'webview', 'ios', 'cs', 'direct', '']];

        yield 'a developer, from a site on their machine' => ['/', [
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/158.0.0.0 Safari/537.36',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'cs,en-GB;q=0.9,en;q=0.8',
            'Referer' => 'http://localhost:8000/',
            'Sec-CH-UA' => '"Chromium";v="158", "Not.A/Brand";v="24", "Google Chrome";v="158"',
            'Sec-CH-UA-Mobile' => '?0',
            'Sec-CH-UA-Platform' => '"macOS"',
        ] + self::navigation('cross-site', '?1'), ['desktop', 'chrome', 'macos', 'cs', 'unknown', '']];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('bots')]
    public function testBotIsNoVisitor(array $headers, string $family): void
    {
        $hit = $this->classify('/', $headers);

        self::assertSame([Hit::KIND_BOT, $family], [$hit?->kind, $hit?->bot]);
    }

    /**
     * All but the last four were counted as visitors before.
     *
     * @return iterable<string, array{array<string, string>, string}>
     */
    public static function bots(): iterable
    {
        $scraper = [
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 13_2_3 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/13.0.3 Mobile/15E148 Safari/604.1',
            'Accept' => self::ACCEPT_CHROME_OLDER,
            'Accept-Language' => 'zh-CN,zh;q=0.9,en-US;q=0.8,en;q=0.7',
        ];
        yield 'the scraper that was half of all page views' => [$scraper, 'disguised'];
        yield 'the same, with a made-up Referer' => [$scraper + [
            'Referer' => 'http://www.rockfest-kurim.cz',
            'Cache-Control' => 'no-cache',
        ], 'disguised'];

        yield 'Safari 16.0 with the Accept of Chrome' => [[
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.0 Safari/605.1.15',
            'Accept' => self::ACCEPT_CHROME_OLDER,
            'Accept-Language' => 'en-US,en;q=0.9',
            'Referer' => self::SITE . '/',
        ] + self::navigation('none', '?1'), 'disguised'];

        yield 'Firefox with the Accept of Chrome' => [[
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:135.0) Gecko/20100101 Firefox/135.0',
            'Accept' => self::ACCEPT_CHROME_OLDER,
            'Accept-Language' => 'en-US,en;q=0.9',
            'Referer' => self::SITE . '/',
        ] + self::navigation('none', '?1'), 'disguised'];

        yield 'Chrome that opens a page without accepting HTML' => [[
            'User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36',
            'Accept' => '*/*',
            'Accept-Language' => 'zh-CN,zh;q=0.9,en-US;q=0.8,en;q=0.7',
            'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-CH-UA' => '"A:Brand";v="99", "Google Chrome";v="145" "Chromium";v="145"',
            'Sec-CH-UA-Platform' => '"macOS"',
        ], 'disguised'];

        yield 'Edge with a Google address no browser writes' => [[
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/99.0.4844.51 Safari/537.36 Edg/99.0.1150.30',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/webp,image/apng,*/*;q=0.8,application/signed-exchange;v=b3;q=0.9',
            'Accept-Language' => 'en-US,en;q=0.9',
            'Referer' => 'https://www.google.com',
            'Sec-CH-UA' => '" Not A;Brand";v="99", "Chromium";v="99", "Microsoft Edge";v="99"',
            'Sec-CH-UA-Mobile' => '?0',
            'Sec-CH-UA-Platform' => '"Windows"',
        ] + self::navigation('none', '?1'), 'disguised'];

        yield 'Chrome with an address of the site no browser writes' => [[
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/156.0.0.0 Safari/537.36',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'en-US,en;q=0.9',
            'Referer' => 'https://www.rockfest-kurim.cz',
            'Sec-CH-UA' => '"Not:A-Brand";v="8", "Chromium";v="156", "Google Chrome";v="156"',
            'Sec-CH-UA-Mobile' => '?0',
            'Sec-CH-UA-Platform' => '"Windows"',
        ] + self::navigation('none', '?1'), 'disguised'];

        yield 'a program with the headers of a browser' => [[
            'User-Agent' => 'uk-nhs-data/0.0 (internal fraud-research)',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,*/*;q=0.8',
            'Accept-Language' => 'en-GB,en;q=0.9',
        ] + self::navigation('none'), 'generic'];

        yield 'a library with the headers and Client Hints of Chrome' => [[
            'User-Agent' => 'go-resty/2.15.3 (https://github.com/go-resty/resty)',
            'Accept' => self::ACCEPT_CHROME_OLDER,
            'Accept-Language' => 'zh-CN,zh;q=0.9,en;q=0.8',
            'Referer' => 'https://www.rockfest-kurim.cz/',
            'Cache-Control' => 'no-cache',
            'Sec-CH-UA' => '"Not(A:Brand";v="8", "Chromium";v="144", "Google Chrome";v="144"',
            'Sec-CH-UA-Mobile' => '?0',
            'Sec-CH-UA-Platform' => '"macOS"',
        ] + self::navigation('none', '?1'), 'generic'];

        foreach ([
            'ContactFormFinder/1.0',
            'domain-miner/0.1',
            'Mozilla/5.0 (compatible; site-check/1.0)',
            'Mozilla/5.0 (compatible; gmaps-site-probe/1.0; research)',
        ] as $program) {
            yield $program => [[
                'User-Agent' => $program,
                'Accept' => 'text/html,application/xhtml+xml',
                'Accept-Language' => 'cs,en;q=0.5',
            ], 'generic'];
        }

        // Before, these asked for a page and were counted as nothing at all.
        yield 'a program that asks for anything' => [[
            'User-Agent' => 'Mozilla/5.0 (compatible; Dataprovider.com)',
            'Accept' => '*/*',
            'Accept-Language' => 'en-US,en;q=0.8',
        ], 'generic'];
        yield 'half a User-Agent' => [[
            'User-Agent' => 'Mozilla/5.0',
            'Accept' => '*/*',
        ], 'generic'];

        // Its brand says more than its User-Agent.
        yield 'headless Chrome that calls itself "android"' => [[
            'User-Agent' => 'android',
            'Accept' => self::ACCEPT_CHROME,
            'Accept-Language' => 'zh-CN',
            'Cache-Control' => 'no-cache',
            'Referer' => 'http://m.baidu.com/',
            'Sec-CH-UA' => '"Not:A-Brand";v="8", "Chromium";v="156", "HeadlessChrome";v="156"',
            'Sec-CH-UA-Mobile' => '?1',
            'Sec-CH-UA-Platform' => '"Windows"',
        ] + self::navigation('none', '?1'), 'headless'];

        yield 'the uptime monitor of the hosting' => [[
            'User-Agent' => 'WEDOS OnLine monitoring; https://www.wedos.online/',
            'Accept' => '*/*',
        ], 'wedos'];
    }

    /**
     * One phone, one tab, 107 requests like this in 24 days.
     */
    public function testTabThatThePhoneLoadsAgainIsNoPageView(): void
    {
        $headers = [
            'User-Agent' => 'Mozilla/5.0 (iPhone; CPU iPhone OS 27_2_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/159.0.8154.57 Mobile/15E148 Safari/604.1',
            'Accept' => self::ACCEPT_PLAIN,
            'Accept-Language' => 'cs-CZ,cs;q=0.9',
            'Referer' => self::SITE . '/',
        ];

        self::assertSame('/', $this->classify('/program', $headers + self::navigation('same-origin'))?->ref, 'the click that opened it');
        self::assertNull($this->classify('/program', $headers + self::navigation('cross-site')), 'and each time the tab came back');
    }

    /**
     * A scanner asks for the files of web applications, and follows the
     * language switch of the 404 page: no broken links of the site.
     */
    public function testProbedFilesAreNoBrokenLinks(): void
    {
        $headers = [
            'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/155.0.0.0 Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/avif,image/webp,image/apng,*/*;q=0.8',
            'Accept-Language' => 'en-US,en;q=0.9',
            'Sec-CH-UA' => '"Not(A:Brand";v="99", "Google Chrome";v="155", "Chromium";v="155"',
            'Sec-CH-UA-Mobile' => '?0',
            'Sec-CH-UA-Platform' => '"Windows"',
        ] + self::navigation('same-origin', '?1');

        foreach (['/config.json', '/.vite/manifest.json', '/.well-known/openid-configuration', '/site.webmanifest'] as $file) {
            self::assertNull($this->classify('/en' . $file, $headers + [
                'Referer' => self::SITE . $file,
            ], 404), $file);
        }

        $link = $this->classify('/en/old-page', $headers + [
            'Referer' => self::SITE . '/program',
        ], 404);
        self::assertSame([Hit::KIND_NOT_FOUND, '/en/old-page', '/program'], [$link?->kind, $link?->path, $link?->ref], 'a page is one');
    }

    /**
     * Loaded from Google's results before anybody clicked: not known whether
     * it was ever opened, so not counted (PrefetchAdviceListener can stop it).
     */
    public function testPagesLoadedInAdvanceAreNotCounted(): void
    {
        $headers = [
            'User-Agent' => 'Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/159.0.0.0 Mobile Safari/537.36',
            'Accept' => 'text/html,application/xhtml+xml,application/xml;q=0.9,image/jxl,image/avif,image/webp,image/apng,*/*;q=0.8',
            'Accept-Language' => 'cs-CZ,cs;q=0.9',
            'Referer' => 'https://www.google.com/',
            'Sec-CH-UA' => '"Google Chrome";v="159", "Not/A)Brand";v="8", "Chromium";v="159"',
            'Sec-CH-UA-Mobile' => '?1',
            'Sec-CH-UA-Platform' => '"Android"',
        ] + self::navigation('none');

        foreach (['prefetch;anonymous-client-ip', 'prefetch;prerender'] as $purpose) {
            self::assertNull($this->classify('/', $headers + [
                'Sec-Purpose' => $purpose,
            ]), $purpose);
        }

        // `none` with a Referer is what this Chrome sends: no sign of a bot.
        self::assertSame('google', $this->classify('/', $headers)?->source);
    }

    /**
     * @return array<string, string>
     */
    private static function navigation(string $site, ?string $user = null): array
    {
        return [
            'Sec-Fetch-Dest' => 'document',
            'Sec-Fetch-Mode' => 'navigate',
            'Sec-Fetch-Site' => $site,
        ] + ($user === null ? [] : [
            'Sec-Fetch-User' => $user,
        ]);
    }

    /**
     * @param array<string, string> $headers
     */
    private function classify(string $path, array $headers, int $status = 200): ?Hit
    {
        $request = Request::create(self::SITE . $path);
        // Request::create() adds headers of its own.
        foreach (['User-Agent', 'Accept', 'Accept-Language', 'Accept-Charset'] as $default) {
            $request->headers->remove($default);
        }
        $request->headers->add($headers);

        return $this->project->classifier()
            ->classify($request, $status);
    }
}
