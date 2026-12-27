<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Collector;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use TomVondracek\RequestAnalytics\Collector\UserAgentParser;
use TomVondracek\RequestAnalytics\Tests\Support\Requests;

final class UserAgentParserTest extends TestCase
{
    private UserAgentParser $parser;

    protected function setUp(): void
    {
        $this->parser = new UserAgentParser();
    }

    #[DataProvider('browsers')]
    public function testBrowsers(string $userAgent, string $device, string $browser, string $os): void
    {
        $info = $this->parser->parse($userAgent);

        self::assertSame([$device, $browser, $os, null], [$info->device, $info->browser, $info->os, $info->bot]);
    }

    /**
     * @return iterable<string, array{string, string, string, string}>
     */
    public static function browsers(): iterable
    {
        yield 'Chrome on Windows' => [Requests::CHROME, 'desktop', 'chrome', 'windows'];
        yield 'Safari on iPhone' => [Requests::SAFARI_IPHONE, 'mobile', 'safari', 'ios'];
        yield 'Firefox on Linux' => [Requests::FIREFOX_LINUX, 'desktop', 'firefox', 'linux'];
        yield 'Edge on Windows' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 Edg/130.0.0.0', 'desktop', 'edge', 'windows'];
        yield 'Safari on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Safari/605.1.15', 'desktop', 'safari', 'macos'];
        yield 'Chrome on Android phone' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36', 'mobile', 'chrome', 'android'];
        yield 'Chrome on Android tablet' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36', 'tablet', 'chrome', 'android'];
        yield 'Safari on iPad' => ['Mozilla/5.0 (iPad; CPU OS 17_5 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.5 Mobile/15E148 Safari/604.1', 'tablet', 'safari', 'ios'];
        yield 'Chrome on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/130.0.6723.90 Mobile/15E148 Safari/604.1', 'mobile', 'chrome', 'ios'];
        yield 'Firefox on Android' => ['Mozilla/5.0 (Android 14; Mobile; rv:132.0) Gecko/132.0 Firefox/132.0', 'mobile', 'firefox', 'android'];
        yield 'Samsung Internet' => ['Mozilla/5.0 (Linux; Android 10; K) AppleWebKit/537.36 (KHTML, like Gecko) SamsungBrowser/26.0 Chrome/122.0.0.0 Mobile Safari/537.36', 'mobile', 'samsung', 'android'];
        yield 'Opera' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/129.0.0.0 Safari/537.36 OPR/115.0.0.0', 'desktop', 'opera', 'windows'];
        yield 'Yandex' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 YaBrowser/24.10.0.0 Safari/537.36', 'desktop', 'yandex', 'windows'];
        yield 'Chrome OS' => ['Mozilla/5.0 (X11; CrOS x86_64 14541.0.0) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36', 'desktop', 'chrome', 'chromeos'];
        yield 'Smart TV' => ['Mozilla/5.0 (SMART-TV; Linux; Tizen 7.0) AppleWebKit/537.36 (KHTML, like Gecko) 94.0.4606.31/7.0 TV Safari/537.36', 'tv', 'other', 'linux'];
        yield 'Seznam on Android' => ['Mozilla/5.0 (Linux; Android 16; SM-A000B Build/AAAA.000000.000) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/159.0.8154.60 Mobile Safari/537.36 SznProhlizec/21.0.0a', 'mobile', 'seznam', 'android'];
        yield 'an app on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148', 'mobile', 'webview', 'ios'];
        yield 'an app on iPad' => ['Mozilla/5.0 (iPad; CPU OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148', 'tablet', 'webview', 'ios'];
        yield 'the Google app on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) GSA/340.0.692929618 Mobile/15E148 Safari/604.1', 'mobile', 'webview', 'ios'];
        // Not "Mobi" of the operator (`FBCR/T-Mobile`): with another one the phone was a desktop.
        yield 'Facebook on Android, its own part only' => ['[FBAN/FB4A;FBAV/588.0.0.42.55;FBLC/cs_CZ;FBCR/O2 CZ;FBMF/Xiaomi;FBSV/16;]', 'mobile', 'webview', 'android'];
        yield 'Facebook on iPhone, its own part only' => ['[FBAN/FBIOS;FBAV/588.0.0.42.55;FBLC/cs_CZ;FBCR/O2 CZ;FBSV/18.7;]', 'mobile', 'webview', 'ios'];
        yield 'Internet Explorer 10' => ['Mozilla/5.0 (compatible; MSIE 10.0; Windows NT 6.2; Trident/6.0)', 'desktop', 'other', 'windows'];
        yield 'Konqueror' => ['Mozilla/5.0 (compatible; Konqueror/4.5; Linux) KHTML/4.5.4 (like Gecko)', 'desktop', 'other', 'linux'];
        yield 'Opera Mini' => ['Opera/9.80 (Android; Opera Mini/36.2/119.132; U; en) Presto/2.12.423 Version/12.16', 'tablet', 'opera', 'android'];
        yield 'Pale Moon' => ['Mozilla/5.0 (X11; Linux x86_64; rv:102.0) Goanna/20240312 PaleMoon/33.0.2', 'desktop', 'other', 'linux'];
        yield 'text browser' => ['Lynx/2.9.0', 'desktop', 'other', 'other'];
        yield 'w3m' => ['w3m/0.5.3+git20230121', 'desktop', 'other', 'other'];
        yield 'ELinks' => ['ELinks/0.13.GIT (textmode; Linux 5.4 x86_64; 80x24-2)', 'desktop', 'other', 'linux'];
    }

    #[DataProvider('bots')]
    public function testBots(string $userAgent, string $family): void
    {
        self::assertSame($family, $this->parser->parse($userAgent)->bot);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function bots(): iterable
    {
        yield 'empty' => ['', 'generic'];
        yield 'blank' => ['  ', 'generic'];
        yield 'Googlebot' => [Requests::GOOGLEBOT, 'googlebot'];
        yield 'Googlebot smartphone' => ['Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36 (compatible; Googlebot/2.1; +http://www.google.com/bot.html)', 'googlebot'];
        yield 'Bingbot' => ['Mozilla/5.0 (compatible; bingbot/2.0; +http://www.bing.com/bingbot.htm)', 'bingbot'];
        yield 'SeznamBot' => ['Mozilla/5.0 (compatible; SeznamBot/4.0; +http://napoveda.seznam.cz/seznambot-intro/)', 'seznambot'];
        yield 'Applebot' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_5) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/13.1.1 Safari/605.1.15 (Applebot/0.1; +http://www.apple.com/go/applebot)', 'applebot'];
        yield 'Ahrefs' => ['Mozilla/5.0 (compatible; AhrefsBot/7.0; +http://ahrefs.com/robot/)', 'ahrefs'];
        yield 'Semrush' => ['Mozilla/5.0 (compatible; SemrushBot/7~bl; +http://www.semrush.com/bot.html)', 'semrush'];
        yield 'SeznamBot, current' => ['Mozilla/5.0 (compatible; SeznamBot/4.0; +https://o-seznam.cz/napoveda/vyhledavani/en/seznambot-crawler/)', 'seznambot'];
        yield 'Seznam homepage crawler' => ['SeznamHomepageCrawler/v1.0.6', 'seznambot'];
        yield 'Bing AdIdxBot' => ['Mozilla/5.0 (compatible; adidxbot/2.0; +http://www.bing.com/bingbot.htm)', 'bingbot'];
        yield 'Microsoft preview' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Safari/537.36 Edg/130.0.0.0 MicrosoftPreview/2.0 +https://aka.ms/MicrosoftPreview', 'bingbot'];
        yield 'DuckDuckBot' => ['DuckDuckBot/1.1; (+http://duckduckgo.com/duckduckbot.html)', 'duckduckbot'];
        yield 'DuckAssistBot' => ['DuckAssistBot/1.2; (+http://duckduckgo.com/duckassistbot.html)', 'duckduckbot'];
        yield 'Yandex robot without "bot" in its name' => ['Mozilla/5.0 (compatible; YandexMetrika/2.0; +http://yandex.com/bots)', 'yandexbot'];
        yield 'Baidu renderer' => ['Mozilla/5.0 (compatible; Baiduspider-render/2.0; +http://www.baidu.com/search/spider.html)', 'baiduspider'];
        yield 'Qwant' => ['Mozilla/5.0 (compatible; Qwantbot/1.0_800166; +https://help.qwant.com/bot/)', 'qwant'];
        yield 'Mojeek' => ['Mozilla/5.0 (compatible; MojeekBot/0.11; +https://www.mojeek.com/bot.html)', 'mojeek'];
        yield 'Kagi' => ['Mozilla/5.0 (compatible; Kagibot/1.0; +https://kagi.com/bot)', 'kagi'];
        yield 'Yahoo Slurp' => ['Mozilla/5.0 (compatible; Yahoo! Slurp; http://help.yahoo.com/help/us/ysearch/slurp)', 'yahoo'];
        yield 'Naver Yeti' => ['Mozilla/5.0 (compatible; Yeti/1.1; +http://naver.me/bot)', 'naver'];
        yield 'Coc Coc' => ['Mozilla/5.0 (compatible; coccocbot-web/1.0; +http://help.coccoc.com/searchengine)', 'coccoc'];
        yield 'Seekport' => ['Mozilla/5.0 (compatible; SeekportBot; +https://bot.seekport.com)', 'seekport'];
        yield 'Sogou' => ['Sogou web spider/4.0(+http://www.sogou.com/docs/help/webmasters.htm#07)', 'sogou'];
        yield '360 Search' => ['Mozilla/5.0 (Windows NT 6.1) AppleWebKit/537.1 (KHTML, like Gecko) Chrome/21.0.1180.89 Safari/537.1; 360Spider', 'qihoo'];
        yield 'AhrefsSiteAudit' => ['Mozilla/5.0 (compatible; AhrefsSiteAudit/6.1; +http://ahrefs.com/robot/site-audit)', 'ahrefs'];
        yield 'Semrush site audit' => ['Mozilla/5.0 (compatible; SiteAuditBot/1.1; +https://siteauditbot.com)', 'semrush'];
        yield 'Semrush SplitSignal' => ['Mozilla/5.0 (compatible; SplitSignalBot/1.0)', 'semrush'];
        yield 'Moz rogerbot' => ['rogerbot/1.0 (http://moz.com/help/pro/what-is-rogerbot-, rogerbot-crawler+partager@moz.com)', 'dotbot'];
        yield 'Majestic' => ['Mozilla/5.0 (compatible; MJ12bot/v1.4.8; http://mj12bot.com/)', 'mj12bot'];
        yield 'Screaming Frog' => ['Screaming Frog SEO Spider/20.4', 'screamingfrog'];
        yield 'Sitebulb' => ['Mozilla/5.0 (Linux; Android 6.0.1; Nexus 5X Build/MMB29P) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/126.0.6439.0 Mobile Safari/537.36 +https://sitebulb.com', 'sitebulb'];
        yield 'BLEXBot' => ['Mozilla/5.0 (compatible; BLEXBot/1.0; +http://webmeup-crawler.com/)', 'blexbot'];
        yield 'Serpstat' => ['serpstatbot/2.1 (advanced backlink tracking bot; https://serpstatbot.com/; abuse@serpstatbot.com)', 'serpstat'];
        yield 'DataForSEO' => ['Mozilla/5.0 (compatible; DataForSeoBot; +https://dataforseo.com/dataforseo-bot)', 'dataforseo'];
        yield 'Babbar' => ['Mozilla/5.0 (compatible; Barkrowler/0.9; +https://babbar.tech/crawler)', 'barkrowler'];
        yield 'SE Ranking' => ['Mozilla/5.0 (compatible; SERankingBacklinksBot/1.0; +https://seranking.com/backlinks-crawler)', 'seranking'];
        yield 'Oncrawl' => ['Mozilla/5.0 (compatible; OnCrawl/1.0; +http://www.oncrawl.com)', 'oncrawl'];
        yield 'Common Crawl is not Oncrawl' => ['CCBot/2.0 (https://commoncrawl.org/faq/)', 'ccbot'];

        // Bots that copy another bot's robots.txt rules name it; that is not the bot.
        yield 'like Googlebot' => ['FreshRSS/1.24 (Linux; https://freshrss.org) like Googlebot', 'generic'];
        yield 'compatible with Googlebot' => ['SentiBot www.sentibot.eu (compatible with Googlebot)', 'generic'];
        yield 'like Feedfetcher' => ['Feedly/1.0 (+http://www.feedly.com/fetcher.html; like FeedFetcher-Google)', 'generic'];
        yield 'following Mediapartners' => ['Mozilla/5.0 (compatible; MSIE or Firefox mutant; not on Windows server;) Daumoa/4.0 (Following Mediapartners-Google)', 'daum'];
        yield 'Telegram, like Twitter' => ['TelegramBot (like TwitterBot)', 'telegrambot'];

        yield 'Facebook' => ['facebookexternalhit/1.1 (+http://www.facebook.com/externalhit_uatext.php)', 'facebook'];
        yield 'Meta AI crawler' => ['meta-externalagent/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)', 'facebook'];

        // AI operators, one family each, whatever the agent does for them.
        yield 'GPTBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; GPTBot/1.4; +https://openai.com/gptbot', 'gptbot'];
        yield 'OAI-SearchBot' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Safari/537.36; compatible; OAI-SearchBot/1.4; +https://openai.com/searchbot', 'gptbot'];
        yield 'ChatGPT-User' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; ChatGPT-User/1.0; +https://openai.com/bot', 'gptbot'];
        yield 'OAI-AdsBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko); compatible; OAI-AdsBot/1.0; +https://openai.com/adsbot', 'gptbot'];
        yield 'ClaudeBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; ClaudeBot/1.0; +claudebot@anthropic.com)', 'claudebot'];
        yield 'Claude-SearchBot' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Claude-SearchBot/1.0; +Claude-SearchBot@anthropic.com)', 'claudebot'];
        yield 'Claude-User' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Claude-User/1.0; +Claude-User@anthropic.com)', 'claudebot'];
        yield 'Claude-Agent' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko; compatible; Claude-Agent/1.0) Chrome/154.0.0.0 Safari/537.36', 'claudebot'];
        yield 'PerplexityBot' => ['Mozilla/5.0 (compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)', 'perplexitybot'];
        yield 'Perplexity-User' => ['Mozilla/5.0 (compatible; Perplexity-User/1.0; +https://perplexity.ai/perplexity-user)', 'perplexitybot'];
        yield 'Google-Agent' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/138.0.0.0 Safari/537.36 (compatible; Google-Agent; +https://developers.google.com/crawling/docs/crawlers-fetchers/google-agent)', 'gemini'];
        yield 'Gemini Notebook' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36 (compatible; Google-GeminiNotebook; +https://developers.google.com/crawling/docs/crawlers-fetchers/google-gemininotebook)', 'gemini'];
        yield 'NotebookLM' => ['Google-NotebookLM', 'gemini'];
        yield 'Vertex AI Agents' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Google-CloudVertexBot; +https://cloud.google.com/enterprise-search) Chrome/138.0.0.0 Safari/537.36', 'gemini'];
        yield 'MistralAI-User' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; MistralAI-User/1.0; +https://docs.mistral.ai/robots)', 'mistral'];

        // Google fetchers that do not call themselves bots.
        yield 'GoogleOther' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GoogleOther) Chrome/138.0.0.0 Safari/537.36', 'googlebot'];
        yield 'Google Read Aloud' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/137.0.0.0 Safari/537.36 (compatible; Google-Read-Aloud; +https://support.google.com/webmasters/answer/1061943)', 'googlebot'];
        yield 'Google-Safety' => ['Google-Safety', 'googlebot'];
        yield 'Google Messages' => ['GoogleMessages', 'googlebot'];

        yield 'headless Chrome' => ['Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 (KHTML, like Gecko) HeadlessChrome/130.0.0.0 Safari/537.36', 'headless'];
        yield 'Lighthouse' => ['Mozilla/5.0 (Linux; Android 11; moto g power) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0.0.0 Mobile Safari/537.36 Chrome-Lighthouse', 'lighthouse'];
        yield 'curl' => ['curl/8.7.1', 'curl'];
        yield 'python-requests' => ['python-requests/2.32.3', 'python'];
        yield 'Python urllib' => ['Python-urllib/3.12', 'python'];
        yield 'aiohttp' => ['Python/3.12 aiohttp/3.9.5', 'python'];
        yield 'httpx' => ['python-httpx/0.27.0', 'python'];
        yield 'PycURL' => ['PycURL/7.45.2 libcurl/8.5.0', 'python'];
        yield 'Scrapy' => ['Scrapy/2.11.2 (+https://scrapy.org)', 'python'];
        yield 'Perl' => ['libwww-perl/6.72', 'perl'];
        yield 'Go' => ['Go-http-client/2.0', 'go'];
        yield 'Node undici' => ['undici', 'node'];
        yield 'unknown crawler' => ['SomeCrawler/1.0', 'generic'];
        yield 'uptime monitor' => ['Site24x7 monitor', 'generic'];
        yield 'Nutch' => ['Apache Nutch/1.20', 'generic'];
        yield 'WEDOS OnLine' => ['WEDOS OnLine monitoring; https://www.wedos.online/', 'wedos'];
        yield 'Meta search index' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/145.0.0.0 Safari/537.36 (compatible; meta-webindexer/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler))', 'facebook'];
        yield 'Meta ads' => ['meta-externalads/1.1 (+https://developers.facebook.com/docs/sharing/webmasters/crawler)', 'facebook'];

        // No word of a bot, but no browser either.
        yield 'a program with a name' => ['ContactFormFinder/1.0', 'generic'];
        yield 'a program with a comment' => ['sber_uctu/0.1 (sber verejne zverejnenych bankovnich uctu)', 'generic'];
        yield 'compatible, without a URL' => ['Mozilla/5.0 (compatible; Qvmlxtrw/1.0)', 'generic'];
        yield 'compatible, with the engine of a browser' => ['Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; Acme/1.0) Chrome/130.0.0.0 Safari/537.36', 'generic'];
        yield 'a system without a browser' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64)', 'generic'];
        yield 'a Chrome without its engine' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) Chrome/120.0.0.0 Safari/537.36', 'generic'];
        yield 'only "Mozilla/5.0"' => ['Mozilla/5.0', 'generic'];
        yield 'one word' => ['android', 'generic'];
        yield 'contact URL' => ['Mozilla/5.0 (compatible; Acme/1.0; +https://acme.example/about)', 'generic'];
    }

    /**
     * Families are checked without the generic pattern, so their tokens must
     * not match what real people's browsers send.
     */
    #[DataProvider('peopleNamedLikeBots')]
    public function testBrowsersThatMentionAnOperatorAreNotBots(string $userAgent): void
    {
        self::assertNull($this->parser->parse($userAgent)->bot);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function peopleNamedLikeBots(): iterable
    {
        yield 'Pinterest app' => ['Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/130.0.0.0 Mobile Safari/537.36 [Pinterest/Android]'];
        yield 'Google app' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) GSA/340.0.692929618 Mobile/15E148 Safari/604.1'];
        yield 'Sogou mobile browser' => ['Mozilla/5.0 (Linux; Android 12; V2134A) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/89.0.4389.72 Mobile Safari/537.36 SogouMobileBrowser/12.6.5'];
        yield 'Coc Coc browser' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) coc_coc_browser/130.0.264 Chrome/124.0.6367.264 Safari/537.36'];
        yield 'Daum app' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148 DaumApps/8.4.0 DaumDevice/mobile'];
        yield 'Yandex Browser' => ['Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/128.0.0.0 YaBrowser/24.10.0.0 Safari/537.36'];
        yield 'Facebook app' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22B83 [FBAN/FBIOS;FBAV/490.0.0.40.107;FBBV/123]'];
        // "bot" of the generic pattern, but a brand of phones.
        yield 'Cubot phone' => ['Mozilla/5.0 (Linux; Android 10; CUBOT_X30) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Mobile Safari/537.36'];
        yield 'Cubot KingKong' => ['Mozilla/5.0 (Linux; Android 13; KINGKONG 9 Build/TP1A.220624.014; Cubot) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0.0.0 Mobile Safari/537.36'];
    }

    /**
     * Firefox from 90 and Safari from 16.4 send `Sec-Fetch-*` with every page.
     */
    #[DataProvider('fetchMetadata')]
    public function testWhetherTheBrowserSendsFetchMetadata(string $userAgent, bool $expected): void
    {
        self::assertSame($expected, $this->parser->parse($userAgent)->sendsFetchMetadata);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function fetchMetadata(): iterable
    {
        yield 'Firefox 132' => [Requests::FIREFOX_LINUX, true];
        yield 'Firefox 89' => [str_replace(['rv:132.0', 'Firefox/132.0'], ['rv:89.0', 'Firefox/89.0'], Requests::FIREFOX_LINUX), false];
        yield 'Firefox on Android' => ['Mozilla/5.0 (Android 14; Mobile; rv:132.0) Gecko/132.0 Firefox/132.0', true];
        yield 'Firefox on iOS (WebKit)' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/132.0 Mobile/15E148 Safari/605.1.15', false];
        yield 'Safari 18.1 on iPhone' => [Requests::SAFARI_IPHONE, true];
        yield 'Safari 16.4 on macOS' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.4 Safari/605.1.15', true];
        yield 'Safari 16.3' => ['Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/16.3 Safari/605.1.15', false];
        yield 'an app\'s web view on iOS' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22B83 [FBAN/FBIOS;FBAV/490.0.0.40.107;FBBV/123]', false];
        yield 'Chrome (checked by its Client Hints)' => [Requests::CHROME, false];
        yield 'Android WebView' => ['Mozilla/5.0 (Linux; Android 13; Pixel 7; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/115.0.5790.166 Mobile Safari/537.36', false];
    }

    /**
     * Who can be held to what only Chromium sends, and who may write headers
     * by hand.
     */
    #[DataProvider('engines')]
    public function testWhatTheBrowserIsBuiltOn(string $userAgent, bool $neverChromium, bool $inApp): void
    {
        $info = $this->parser->parse($userAgent);

        self::assertSame([$neverChromium, $inApp], [$info->neverChromium, $info->inApp]);
    }

    /**
     * @return iterable<string, array{string, bool, bool}>
     */
    public static function engines(): iterable
    {
        yield 'Safari' => [Requests::SAFARI_IPHONE, true, false];
        yield 'Firefox' => [Requests::FIREFOX_LINUX, true, false];
        yield 'Chrome' => [Requests::CHROME, false, false];
        // In the EU, Apple allows them an engine of their own.
        yield 'Chrome on iOS' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/130.0.6723.90 Mobile/15E148 Safari/604.1', false, false];
        yield 'Firefox on iOS' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) FxiOS/132.0 Mobile/15E148 Safari/605.1.15', false, false];
        yield 'Edge on iOS' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 EdgiOS/130.0.2849.80 Mobile/15E148 Safari/604.1', false, false];
        yield 'an app on iOS' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/15E148', false, true];
        yield 'an app on Android' => ['Mozilla/5.0 (Linux; Android 13; Pixel 7; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/115.0.5790.166 Mobile Safari/537.36', false, true];
        yield 'an app on Android without "wv"' => ['Mozilla/5.0 (Linux; Android 15; Pixel 7) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/159.0.8154.104 Mobile Safari/537.36', false, true];
        yield 'Facebook alone' => ['[FBAN/FB4A;FBAV/588.0.0.42.55;]', false, true];
    }

    public function testChromiumMajorVersion(): void
    {
        self::assertSame(130, $this->parser->parse(Requests::CHROME)->chromiumMajor);
        self::assertNull($this->parser->parse(Requests::FIREFOX_LINUX)->chromiumMajor);
        self::assertNull($this->parser->parse(Requests::SAFARI_IPHONE)->chromiumMajor);
    }

    public function testClassificationIsMemoised(): void
    {
        self::assertSame($this->parser->parse(Requests::CHROME), $this->parser->parse(Requests::CHROME));
    }

    public function testMemoStaysBounded(): void
    {
        $first = $this->parser->parse('Agent/0');
        for ($index = 1; $index <= 300; ++$index) {
            $this->parser->parse('Agent/' . $index);
        }

        self::assertNotSame($first, $this->parser->parse('Agent/0'));
        self::assertEquals($first, $this->parser->parse('Agent/0'));
    }

    /**
     * The patterns take longer the longer the header is, with the square of it, and the memo keeps
     * it: neither may depend on what somebody sends.
     */
    public function testOnlyTheBeginningOfAnEndlessUserAgentIsRead(): void
    {
        $endless = Requests::CHROME . ' ' . str_repeat('x', 100_000);

        $info = $this->parser->parse($endless . ' Googlebot/2.1');

        self::assertSame(['chrome', 'windows', null], [$info->browser, $info->os, $info->bot], 'what is far behind is not read');
        self::assertSame($info, $this->parser->parse($endless . ' Bingbot/2.0'), 'and not kept: both are one entry of the memo');
    }

    /**
     * The longest browsers there are: apps with a web view name themselves at the end.
     */
    #[DataProvider('longBrowsers')]
    public function testLongUserAgentsOfAppsAreReadToTheEnd(string $userAgent, string $marker): void
    {
        self::assertGreaterThan(300, mb_strlen($userAgent));
        $info = $this->parser->parse($userAgent);
        self::assertSame([true, null], [$info->inApp, $info->bot]);

        // Something in front of it as long as everything an app says about itself.
        $longer = str_replace($marker, str_repeat('Feature/1.0 ', 75) . $marker, $userAgent);
        self::assertGreaterThan(1200, mb_strlen($longer));
        self::assertEquals($info, $this->parser->parse($longer), $marker . ' still counts');
        self::assertSame('googlebot', $this->parser->parse($longer . ' Googlebot/2.1')->bot);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function longBrowsers(): iterable
    {
        yield 'Facebook on Android' => ['Mozilla/5.0 (Linux; Android 15; SM-S928B Build/AP3A.240905.015.A2; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36 [FB_IAB/FB4A;FBAV/540.0.0.48.148;IABMV/1;FBLC/cs_CZ;FBCR/O2 CZ;FBMF/samsung;FBBD/samsung;FBDV/SM-S928B;FBSV/15;FBCA/arm64-v8a:;FBDM/{density=3.0,width=1080,height=2214};FBPN/com.facebook.katana;]', '[FB_IAB/'];
        yield 'Facebook on iPhone' => ['Mozilla/5.0 (iPhone; CPU iPhone OS 18_7 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Mobile/22H20 [FBAN/FBIOS;FBAV/540.0.0.41.66;FBBV/780000000;FBDV/iPhone17,2;FBMD/iPhone;FBSN/iOS;FBSV/18.7.2;FBSS/3;FBCR/;FBID/phone;FBLC/cs_CZ;FBOP/5;FBRV/780000000;IABMV/1;FBNV/5;FBSC/dark;FBDM/{density=3.0,width=1320,height=2868}]', '[FBAN/'];
        yield 'Instagram on Android' => ['Mozilla/5.0 (Linux; Android 16; Pixel 9 Pro XL Build/BP2A.250605.031.A2; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/143.0.7499.34 Mobile Safari/537.36 Instagram 410.0.0.50.71 Android (36/16; 480dpi; 1344x2992; Google/google; Pixel 9 Pro XL; komodo; komodo; cs_CZ; 847000000; IABMV/1) NV/5 (FastDC; hermes)', 'Instagram '];
        yield 'WeChat on Android' => ['Mozilla/5.0 (Linux; Android 14; 23127PN0CC Build/UKQ1.230804.001; wv) AppleWebKit/537.36 (KHTML, like Gecko) Version/4.0 Chrome/126.0.6478.188 Mobile Safari/537.36 XWEB/1260183 MMWEBSDK/20240802 MMWEBID/4021 MicroMessenger/8.0.53.2740(0x28003533) WeChat/arm64 Weixin NetType/WIFI Language/zh_CN ABI/arm64 miniProgram/wx0123456789abcdef', 'MicroMessenger/'];
    }

    public function testMobileClientHintWinsOverTheUserAgent(): void
    {
        $desktop = $this->parser->parse(Requests::CHROME);

        self::assertSame('mobile', $this->parser->device($desktop, '?1'));
        self::assertSame('desktop', $this->parser->device($desktop, '?0'));
        self::assertSame('desktop', $this->parser->device($desktop, null));
    }

    #[DataProvider('brands')]
    public function testBrowserFromClientHints(?string $secChUa, string $expected): void
    {
        self::assertSame($expected, $this->parser->browser($this->parser->parse(Requests::CHROME), $secChUa));
    }

    /**
     * @return iterable<string, array{?string, string}>
     */
    public static function brands(): iterable
    {
        yield 'no header' => [null, 'chrome'];
        yield 'empty header' => ['', 'chrome'];
        yield 'Chrome' => ['"Chromium";v="130", "Google Chrome";v="130", "Not?A_Brand";v="99"', 'chrome'];
        yield 'Edge, GREASE first' => ['"Not/A)Brand";v="8", "Chromium";v="130", "Microsoft Edge";v="130"', 'edge'];
        yield 'Brave' => ['"Brave";v="130", "Chromium";v="130", "Not_A Brand";v="24"', 'brave'];
        yield 'Chromium only' => ['"Chromium";v="130", "Not A;Brand";v="99"', 'chromium'];
        yield 'GREASE with escapes' => ['"Not\\"A\\\\Brand";v="8", "Opera";v="115", "Chromium";v="130"', 'opera'];
        yield 'web view of an app' => ['"Android WebView";v="159", "Not/A)Brand";v="8", "Chromium";v="159"', 'webview'];
        yield 'web view, engine first' => ['"Chromium";v="158", "Not.A/Brand";v="24", "Android WebView";v="158"', 'webview'];
        yield 'browser built on the web view, named last' => ['"Android WebView";v="159", "Not/A)Brand";v="8", "Chromium";v="159", "SznProhlizec";v="21.0.0"', 'seznam'];
        yield 'browser built on the web view, named first' => ['"SznProhlizec";v="21.0.0", "Chromium";v="158", "Not.A/Brand";v="24", "Android WebView";v="158"', 'seznam'];
        yield 'unknown brand built on the web view' => ['"Android WebView";v="159", "Some New Browser";v="1", "Chromium";v="159"', 'other'];
        yield 'unknown brand' => ['"Chromium";v="130", "Some New Browser";v="1"', 'other'];
        yield 'only GREASE' => ['"Not A;Brand";v="99"', 'chrome'];
    }

    public function testOsFromClientHints(): void
    {
        $info = $this->parser->parse(Requests::CHROME);

        self::assertSame('windows', $this->parser->os($info, null));
        self::assertSame('macos', $this->parser->os($info, '"macOS"'));
        self::assertSame('chromeos', $this->parser->os($info, '"Chrome OS"'));
        self::assertSame('other', $this->parser->os($info, '"Fuchsia"'));
        self::assertSame('windows', $this->parser->os($info, '"Unknown"'));
        self::assertSame('windows', $this->parser->os($info, '""'));
    }
}
