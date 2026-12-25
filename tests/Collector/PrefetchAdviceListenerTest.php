<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Collector;

use Bolt\Widget\Injector\RequestZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Event\TerminateEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use TomVondracek\RequestAnalytics\Collector\AliasListener;
use TomVondracek\RequestAnalytics\Collector\CollectListener;
use TomVondracek\RequestAnalytics\Collector\PrefetchAdviceListener;
use TomVondracek\RequestAnalytics\Tests\Support\MemoryLogger;
use TomVondracek\RequestAnalytics\Tests\Support\MemoryWriter;
use TomVondracek\RequestAnalytics\Tests\Support\Project;

final class PrefetchAdviceListenerTest extends TestCase
{
    private const URL = 'https://rockfest-kurim.cz/.well-known/traffic-advice';

    private Project $project;

    protected function setUp(): void
    {
        $this->project = new Project();
        $this->project->configure([
            'refuse_google_prefetch' => true,
        ]);
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    public function testListensBeforeRoutingAndTheFirewall(): void
    {
        $listener = (new ReflectionClass(PrefetchAdviceListener::class))->getAttributes(AsEventListener::class)[0]->newInstance();

        self::assertSame(KernelEvents::REQUEST, $listener->event);
        self::assertGreaterThan(32, $listener->priority);
        self::assertLessThan(AliasListener::PRIORITY, $listener->priority, 'an alias host is redirected first');
    }

    /**
     * The answer Google documents for its prefetch proxy.
     */
    public function testRefusesPagesLoadedInAdvance(): void
    {
        $response = $this->handle(Request::create(self::URL));

        self::assertSame(200, $response?->getStatusCode());
        self::assertSame('application/trafficadvice+json', $response->headers->get('Content-Type'));
        self::assertSame([[
            'user_agent' => 'prefetch-proxy',
            'disallow' => true,
        ]], json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR));
        self::assertSame('max-age=86400, public', $response->headers->get('Cache-Control'), 'a change of the option works within a day');
    }

    public function testHeadHasNoBody(): void
    {
        $response = $this->handle(Request::create(self::URL, Request::METHOD_HEAD));

        self::assertSame([200, ''], [$response?->getStatusCode(), $response?->getContent()]);
    }

    /**
     * @param array<string, mixed>|null $config null: a broken one
     */
    #[DataProvider('leftToTheSite')]
    public function testIsLeftToTheSite(?array $config, string $url = self::URL, string $method = Request::METHOD_GET): void
    {
        $this->project->configure($config ?? [
            'refuse_google_prefetch' => 'yes',
        ]);
        $request = Request::create($url, $method);

        self::assertNull($this->handle($request));
        self::assertFalse($request->attributes->has(CollectListener::NOT_COUNTED_ATTRIBUTE));
    }

    /**
     * @return iterable<string, array{0: ?array<string, mixed>, 1?: string, 2?: string}>
     */
    public static function leftToTheSite(): iterable
    {
        $on = [
            'refuse_google_prefetch' => true,
        ];

        yield 'off by default' => [[]];
        yield 'switched off' => [[
            'refuse_google_prefetch' => false,
        ]];
        yield 'extension disabled' => [[
            'enabled' => false,
        ] + $on];
        yield 'broken config: the site keeps working' => [null];
        yield 'another page' => [$on, 'https://rockfest-kurim.cz/'];
        yield 'another file' => [$on, 'https://rockfest-kurim.cz/.well-known/security.txt'];
        yield 'below a language' => [$on, 'https://rockfest-kurim.cz/en/.well-known/traffic-advice'];
        yield 'POST' => [$on, self::URL, Request::METHOD_POST];
    }

    public function testOnlyTheMainRequestIsAnswered(): void
    {
        self::assertNull($this->handle(Request::create(self::URL), HttpKernelInterface::SUB_REQUEST));
    }

    /**
     * Neither the answer nor, with the option off, the 404 page is a visit, a
     * bot or a broken link: Chrome asks on behalf of a visitor.
     */
    public function testTheQuestionIsNeverCounted(): void
    {
        foreach ([[true, 200], [false, 404]] as [$refuse, $status]) {
            $this->project->configure([
                'refuse_google_prefetch' => $refuse,
            ]);
            $request = Request::create(self::URL);
            $request->headers->set('User-Agent', 'Chrome Privacy Preserving Prefetch Proxy');
            RequestZone::setToRequest($request, RequestZone::NOWHERE);
            $response = $this->handle($request) ?? new Response('', Response::HTTP_NOT_FOUND);
            self::assertSame($status, $response->getStatusCode());
            self::assertSame($refuse, $request->attributes->get(CollectListener::NOT_COUNTED_ATTRIBUTE, false), 'an answer is marked, whatever zone and exclude_paths say');

            $writer = new MemoryWriter();
            (new CollectListener($this->project->classifier(), $writer, $this->project->failureReporter(new MemoryLogger())))(
                new TerminateEvent(self::createStub(HttpKernelInterface::class), $request, $response)
            );
            self::assertSame([], $writer->hits);
        }
    }

    private function handle(Request $request, int $type = HttpKernelInterface::MAIN_REQUEST): ?Response
    {
        $event = new RequestEvent(self::createStub(HttpKernelInterface::class), $request, $type);
        (new PrefetchAdviceListener($this->project->withFreshServices()->configLoader()))($event);

        return $event->getResponse();
    }
}
