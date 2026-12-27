<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Diagnostics;

use Bolt\Widget\Injector\RequestZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use TomVondracek\RequestAnalytics\Collector\ClassificationTrace;
use TomVondracek\RequestAnalytics\Collector\CollectListener;
use TomVondracek\RequestAnalytics\Diagnostics\DebugDump;
use TomVondracek\RequestAnalytics\Tests\Support\MemoryLogger;
use TomVondracek\RequestAnalytics\Tests\Support\MemoryWriter;
use TomVondracek\RequestAnalytics\Tests\Support\Project;
use TomVondracek\RequestAnalytics\Tests\Support\Requests;

final class DebugDumpTest extends TestCase
{
    private const SITE = 'https://rockfest-kurim.cz';

    private Project $project;
    private MemoryWriter $writer;
    private MemoryLogger $logger;

    protected function setUp(): void
    {
        $this->project = new Project();
        $this->writer = new MemoryWriter();
        $this->logger = new MemoryLogger();
        $this->dumpOn();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testOffByDefault(): void
    {
        $this->project->configure([]);

        $this->terminate(Requests::browser(self::SITE . '/program'));

        self::assertCount(1, $this->writer->hits, 'collected as always');
        self::assertFileDoesNotExist($this->dump()->file());
    }

    public function testPageViewIsDumpedWithWhatWasDecided(): void
    {
        $this->terminate(Requests::browser(self::SITE . '/program?utm_source=seznam&utm_medium=cpc&utm_campaign=RTG+%7c+BNR'));

        $record = $this->record();
        self::assertSame('2026-11-13T10:52:00+01:00', $record['at'], 'in the site timezone');
        self::assertSame(['GET', 'https://rockfest-kurim.cz/program?utm_source=seznam&utm_medium=cpc&utm_campaign=RTG+%7c+BNR', 200, 'frontend'], [$record['method'], $record['url'], $record['status'], $record['zone']]);
        self::assertSame(['pageview', true, null], [$record['result'], $record['collected'], $record['reason']]);
        self::assertSame(Requests::CHROME, $this->field('headers', 'User-Agent'));
        self::assertSame('paid_search', $this->field('hit', 'channel'));
        self::assertSame('rtg bnr', $this->field('hit', 'campaign'));
        self::assertSame(0o660, fileperms($this->dump()->file()) & 0o777, 'owner and group only');
    }

    /**
     * Never a session, a secret or an IP address, whatever the request sends.
     */
    public function testNoSecretsAndNoIpAddresses(): void
    {
        $request = Requests::browser(self::SITE . '/unsubscribe/aB3dE5fG7hJ9kL1mN3pQ?token=s3cr3t-T0ken-value&password=hunter2&api_key=k3y&utm_source=newsletter&email=jane.doe%40example.com&page=2', [
            'Cookie' => 'bolt_session=SESSION-SECRET-123',
            'Authorization' => 'Bearer BEARER-SECRET-456',
            'X-CSRF-Token' => 'CSRF-SECRET-789',
            'X-Forwarded-For' => '203.0.113.7',
            'X-Real-IP' => '203.0.113.8',
            'CF-Connecting-IP' => '203.0.113.9',
            'Signature-Input' => 'sig1=("@authority");keyid="SIGNATURE-KEY-ID"',
            'Signature' => 'sig1=:SIGNATURE-VALUE:',
            'Referer' => 'https://mail.example.com/reset/5d41402abc4b2a76b9719d911017c592?code=REFERER-CODE&to=jane%40example.com',
        ]);
        $request->server->set('REMOTE_ADDR', '203.0.113.10');

        $this->terminate($request);

        $content = (string) file_get_contents($this->dump()->file());
        foreach (['SESSION-SECRET', 'BEARER-SECRET', 'CSRF-SECRET', '203.0.113', 'SIGNATURE-KEY-ID', 'SIGNATURE-VALUE', 's3cr3t', 'hunter2', 'k3y', 'jane', 'aB3dE5fG7hJ9kL1mN3pQ', '5d41402abc4b2a76b9719d911017c592', 'REFERER-CODE'] as $secret) {
            self::assertStringNotContainsString($secret, $content, $secret);
        }

        $record = $this->record();
        self::assertSame('https://rockfest-kurim.cz/unsubscribe/***?token=***&password=***&api_key=***&utm_source=newsletter&email=***&page=***', $record['url']);
        self::assertSame('https://mail.example.com/reset/***?code=***&to=***', $this->field('headers', 'Referer'));
        self::assertSame(['(sent)', '(sent)'], [$this->field('headers', 'Signature-Input'), $this->field('headers', 'Signature')]);
        self::assertArrayNotHasKey('Cookie', $this->section('headers'));
        self::assertArrayNotHasKey('X-Forwarded-For', $this->section('headers'));
    }

    /**
     * Of a visitor who opted out only the path, the signal and the decision.
     */
    public function testOptOutKeepsOnlyThePathAndTheSignal(): void
    {
        $this->terminate(Requests::browser(self::SITE . '/program?utm_source=newsletter', [
            'Sec-GPC' => '1',
        ]));

        $record = $this->record();
        self::assertSame('https://rockfest-kurim.cz/program', $record['url']);
        self::assertSame([
            'Sec-GPC' => '1',
        ], $this->section('headers'));
        self::assertSame('(opt_out)', $this->field('hit', 'device'));
    }

    /**
     * @return iterable<string, array{Request, int, string}>
     */
    public static function skipped(): iterable
    {
        yield 'prefetch' => [Requests::browser(self::SITE . '/program', [
            'Sec-Purpose' => 'prefetch;prerender',
        ]), 200, ClassificationTrace::PREFETCH];
        yield 'excluded path' => [Requests::browser(self::SITE . '/files/poster.pdf.php'), 200, ClassificationTrace::EXCLUDED];
        yield 'not a page' => [Requests::browser(self::SITE . '/program', [
            'Sec-Fetch-Dest' => 'empty',
            'Sec-Fetch-Mode' => 'cors',
        ]), 200, ClassificationTrace::NOT_DOCUMENT];
        yield 'redirect' => [Requests::browser(self::SITE . '/old'), 301, ClassificationTrace::STATUS];
        yield 'tab loaded again' => [Requests::browser(self::SITE . '/program', [
            'User-Agent' => Requests::SAFARI_IPHONE,
            'Referer' => self::SITE . '/',
            'Sec-Fetch-Site' => 'cross-site',
        ]), 200, ClassificationTrace::RESTORED];
        yield 'POST' => [Requests::browser(self::SITE . '/contact', [], Request::METHOD_POST), 200, ClassificationTrace::NOT_GET];
    }

    #[DataProvider('skipped')]
    public function testSaysWhyARequestWasNotCounted(Request $request, int $status, string $reason): void
    {
        $this->project->configure([
            'exclude_paths' => ['^/files/'],
            'debug' => [
                'dump' => true,
                'until' => '2026-11-13 12:00',
            ],
        ]);

        $this->terminate($request, $status);

        self::assertSame(['skipped', false, $reason], [$this->record()['result'], $this->record()['collected'], $this->record()['reason']]);
        self::assertSame([], $this->writer->hits);
    }

    public function testBotIsDumpedAsABot(): void
    {
        $this->terminate(Requests::browser(self::SITE . '/program', [
            'User-Agent' => 'curl/8.7.1',
        ]));

        self::assertSame(['bot', 'curl'], [$this->record()['result'], $this->field('hit', 'bot')]);
    }

    /**
     * While the site is developed nothing is collected; the dump says what
     * would have been.
     */
    public function testInDevelopmentSaysWhatWouldHaveBeenCollected(): void
    {
        $this->terminate(Requests::browser(self::SITE . '/program'), environment: 'dev');

        self::assertSame([], $this->writer->hits);
        self::assertSame(['pageview', false, ClassificationTrace::DEVELOPMENT], [$this->record()['result'], $this->record()['collected'], $this->record()['reason']]);
    }

    public function testInDevelopmentWithoutTheDumpNothingHappens(): void
    {
        $this->project->configure([]);

        $this->terminate(Requests::browser(self::SITE . '/program'), environment: 'dev');

        self::assertSame([], $this->writer->hits);
        self::assertFileDoesNotExist($this->dump()->file());
    }

    /**
     * The admin's own requests, and the rollup URL with its token, are
     * never dumped.
     */
    public function testNotTheBackendNorTheRollupUrl(): void
    {
        $this->terminate(Requests::browser(self::SITE . '/bolt/edit/12'));
        $backend = Requests::browser(self::SITE . '/extension-page');
        RequestZone::setToRequest($backend, RequestZone::BACKEND);
        $this->terminate($backend);
        $rollup = Requests::browser(self::SITE . '/_request-analytics/rollup?token=abc');
        $rollup->attributes->set(CollectListener::NOT_COUNTED_ATTRIBUTE, true);
        $this->terminate($rollup);

        self::assertFileDoesNotExist($this->dump()->file());
    }

    public function testEndsAtUntil(): void
    {
        $this->project->clock->modify('+2 hours');

        $this->terminate(Requests::browser(self::SITE . '/program'));

        self::assertCount(1, $this->writer->hits);
        self::assertFileDoesNotExist($this->dump()->file());
    }

    public function testStopsAtMaxMb(): void
    {
        $this->project->configure([
            'debug' => [
                'dump' => true,
                'until' => '2026-11-13 12:00',
                'max_mb' => 1,
            ],
        ]);
        $file = $this->dump()->file();
        mkdir(dirname($file), 0o777, true);
        file_put_contents($file, str_repeat('x', 1024 * 1024));

        $this->terminate(Requests::browser(self::SITE . '/program'));

        self::assertSame(1024 * 1024, filesize($file));
        self::assertCount(1, $this->writer->hits, 'collected as always');
    }

    /**
     * A dump that cannot be written is logged; the visit is collected all the same.
     */
    public function testFailureOfTheDumpNeverStopsTheCollection(): void
    {
        mkdir($this->dump()->file(), 0o777, true);

        $this->terminate(Requests::browser(self::SITE . '/program'));

        self::assertCount(1, $this->writer->hits);
        self::assertCount(1, $this->logger->records);
        self::assertStringContainsString('debug dump', $this->logger->records[0]['message']);
    }

    public function testFileIsDeletedSomeDaysAfterTheDumpEnded(): void
    {
        $file = $this->dump()->file();
        mkdir(dirname($file), 0o777, true);
        file_put_contents($file, "{}\n");

        touch($file, time() - 86_400);
        self::assertFalse($this->dump()->cleanUp(), 'a day old');

        touch($file, time() - 8 * 86_400);
        self::assertTrue($this->dump()->cleanUp(), 'also while the dump is on: a full file is not written any more');
        self::assertFileDoesNotExist($file);
        self::assertFalse($this->dump()->cleanUp(), 'nothing left');
    }

    /**
     * A dump until next year is one that nobody remembers. The statistics go on without it.
     */
    public function testUntilIsAtMostAMonthAhead(): void
    {
        // The project's clock says 13 November 2026, 10:52 in Prague.
        $this->dumpUntil('2026-12-14 10:52');
        self::assertSame('2026-12-14 10:52', $this->dump()->runsUntil()?->format('Y-m-d H:i'));
        self::assertSame([], $this->dump()->warnings());

        $this->dumpUntil('2026-12-15 10:52');
        self::assertNull($this->dump()->runsUntil());
        self::assertSame(['The Request Analytics `debug.until` must be at most 31 days ahead, "2026-12-15 10:52" given: the debug dump is off. Check config/extensions/tomvondracek-requestanalytics.yaml.'], $this->dump()->warnings());

        $this->terminate(Requests::browser(self::SITE . '/program'));
        self::assertCount(1, $this->writer->hits, 'collected as always');
        self::assertFileDoesNotExist($this->dump()->file());
    }

    public function testNothingToTellWithoutADump(): void
    {
        $this->project->configure([]);
        self::assertNull($this->dump()->runsUntil());
        self::assertSame([], $this->dump()->warnings());

        $this->dumpUntil('2026-11-13 09:00');
        self::assertNull($this->dump()->runsUntil(), 'over');
        self::assertSame([], $this->dump()->warnings());
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function urls(): iterable
    {
        yield 'plain' => ['https://example.com/program?utm_source=seznam', 'https://example.com/program?utm_source=seznam'];
        yield 'numeric ids stay' => ['https://example.com/product/12345', 'https://example.com/product/12345'];
        yield 'slug stays' => ['https://example.com/rock-fest-2026-program', 'https://example.com/rock-fest-2026-program'];
        yield 'uuid' => ['https://example.com/confirm/550e8400-e29b-41d4-a716-446655440000', 'https://example.com/confirm/***'];
        yield 'jwt' => ['https://example.com/login/eyJhbGciOi.eyJzdWIiOiIx.SflKxwRJSM', 'https://example.com/login/***'];
        yield 'secret words' => ['https://example.com/?access_token=a&reset-code=b&sid=c&keyword=rock', 'https://example.com/?access_token=***&reset-code=***&sid=***&keyword=***'];
        yield 'e-mail in the path' => ['https://example.com/u/jane%40example.com', 'https://example.com/u/(redacted)'];
        yield 'e-mail in the path, encoded twice' => ['https://example.com/u/jane%2540example.com/x', 'https://example.com/u/(redacted)/x'];
        yield 'e-mail in the values that are read, encoded more often' => ['https://example.com/?q=jane%2540example.com&utm_campaign=jane%25252540example.com&utm_content=spring+jane%2540example.com', 'https://example.com/?q=(redacted)&utm_campaign=(redacted)&utm_content=spring+(redacted)'];
        yield 'e-mail as the name, encoded twice' => ['https://example.com/?jane%2540example.com', 'https://example.com/?(redacted)'];
        yield 'token behind the name of a campaign' => ['https://example.com/?utm_campaign=spring_9k3j2h4g5f6d7s8a9q0w1e2r3t', 'https://example.com/?utm_campaign=spring_:id'];
        yield 'encoded at sign without a domain stays' => ['https://example.com/sleva/50%2540vikend?utm_campaign=50%2540vikend', 'https://example.com/sleva/50%2540vikend?utm_campaign=50%2540vikend'];
        yield 'names in one word' => ['https://example.com/cb?accessToken=abc&resetToken=x&sessionId=1234&jwt=eyJhbGciOi', 'https://example.com/cb?accessToken=***&resetToken=***&sessionId=***&jwt=***'];
        yield 'any other name' => ['https://example.com/?x=eyJhbGciOi.eyJzdWIiOiIx.SflKxwRJSM&invite=1&q=rock', 'https://example.com/?x=***&invite=***&q=rock'];
        yield 'token in a value that is read' => ['https://example.com/?utm_campaign=aB3dE5fG7hJ9kL1mN3pQ&q=jane%40example.com', 'https://example.com/?utm_campaign=***&q=(redacted)'];
        yield 'token of lowercase letters' => ['https://example.com/reset/9k3j2h4g5f6d7s8a9q0w1e2r3t', 'https://example.com/reset/***'];
        yield 'phone numbers in the path' => ['https://example.com/a/+420777123456/777-123-456/777%20123%20456/777123456', 'https://example.com/a/***/***/***/***'];
        yield 'phone number in a search' => ['https://example.com/?q=777123456+jan', 'https://example.com/?q=(redacted)+jan'];
        yield 'phone number far behind in a search' => ['https://example.com/?q=' . str_repeat('ab+', 30) . '777123456', 'https://example.com/?q=' . mb_substr(str_repeat('ab+', 30), 0, 64)];
        yield 'phone number and hash in a campaign' => ['https://example.com/?utm_campaign=jan-777123456&utm_content=uid-5d41402abc4b2a76b9719d911017c592', 'https://example.com/?utm_campaign=jan-(redacted)&utm_content=uid-:id'];
        yield 'date and case of a campaign stay' => ['https://example.com/?utm_campaign=Sale-2026-11-13&utm_source=IG', 'https://example.com/?utm_campaign=Sale-2026-11-13&utm_source=IG'];
        yield 'token as the name' => ['https://example.com/?aB3dE5fG7hJ9kL1mN3pQ', 'https://example.com/?***'];
        yield 'no fragment' => ['https://example.com/a#secret', 'https://example.com/a'];
        yield 'relative' => ['/a?token=x', '/a?token=***'];
    }

    #[DataProvider('urls')]
    public function testUrlWithoutSecrets(string $url, string $expected): void
    {
        self::assertSame($expected, DebugDump::url($url, ['q', 'ra_via']));
    }

    private function dumpOn(): void
    {
        // In Prague; the project's clock says 10:52 there.
        $this->dumpUntil('2026-11-13 12:00');
    }

    private function dumpUntil(string $until): void
    {
        $this->project->configure([
            'debug' => [
                'dump' => true,
                'until' => $until,
            ],
        ]);
    }

    private function dump(): DebugDump
    {
        return new DebugDump($this->project->configLoader(), $this->project->siteTime(), $this->project->dir);
    }

    private function terminate(Request $request, int $status = 200, string $environment = 'prod'): void
    {
        if (! $request->attributes->has('zone')) {
            RequestZone::setToRequest($request, RequestZone::FRONTEND);
        }

        $listener = new CollectListener($this->project->classifier(), $this->writer, $this->project->failureReporter($this->logger), '/bolt', $environment, false, $this->dump());
        $listener(new TerminateEvent(self::createStub(HttpKernelInterface::class), $request, new Response('', $status)));
    }

    /**
     * @return array<array-key, mixed> the last line of the dump
     */
    private function record(): array
    {
        $lines = file($this->dump()->file(), FILE_IGNORE_NEW_LINES);
        self::assertIsArray($lines);
        $record = json_decode((string) end($lines), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($record);

        return $record;
    }

    /**
     * @return array<array-key, mixed> `headers` or `hit` of the last line
     */
    private function section(string $name): array
    {
        $section = $this->record()[$name] ?? null;
        self::assertIsArray($section, $name);

        return $section;
    }

    private function field(string $section, string $key): mixed
    {
        return $this->section($section)[$key] ?? null;
    }

    /**
     * The signal counts for every request of the visitor, also for one that is not a page view.
     */
    #[DataProvider('skipped')]
    #[DataProvider('neverClassified')]
    public function testOptOutIsRespectedWhateverTheRequest(Request $request, int $status, string $reason = ''): void
    {
        $this->project->configure([
            'exclude_paths' => ['^/files/'],
            'debug' => [
                'dump' => true,
                'until' => '2026-11-13 12:00',
            ],
        ]);
        $request->headers->set('DNT', '1');
        $request->headers->set('Referer', 'https://rockfest-kurim.cz/clinic/therapy');
        $request->server->set('REQUEST_URI', $request->getPathInfo() . '?q=depression');
        $request->query->set('q', 'depression');

        $this->terminate($request, $status);

        self::assertSame(['DNT' => '1'], $this->section('headers'));
        self::assertStringNotContainsString('depression', (string) file_get_contents($this->dump()->file()));
        self::assertStringNotContainsString('therapy', (string) file_get_contents($this->dump()->file()));
    }

    /**
     * @return iterable<string, array{Request, int}>
     */
    public static function neverClassified(): iterable
    {
        yield 'bot' => [Requests::browser(self::SITE . '/program', [
            'User-Agent' => Requests::GOOGLEBOT,
        ]), 200];
        $async = Requests::browser(self::SITE . '/program');
        RequestZone::setToRequest($async, RequestZone::ASYNC);
        yield 'not a frontend page' => [$async, 200];
    }
}
