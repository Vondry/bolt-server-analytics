<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Security;

use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use SplFileInfo;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Exception\SuspiciousOperationException;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\EventListener\ValidateRequestListener;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\KernelEvents;
use TomVondracek\RequestAnalytics\Collector\AliasListener;
use TomVondracek\RequestAnalytics\Tests\Support\MemoryLogger;
use TomVondracek\RequestAnalytics\Tests\Support\Project;

/**
 * Symfony refuses a request with an untrusted or malformed `Host` (`framework.trusted_hosts`) in a
 * listener of its own. Request::getHost() throws only once in a request: whoever asks first and
 * catches it lets the request through.
 */
final class HostCheckTest extends TestCase
{
    private Project $project;
    private MemoryLogger $logger;

    protected function setUp(): void
    {
        $this->project = new Project();
        $this->logger = new MemoryLogger();
    }

    protected function tearDown(): void
    {
        Request::setTrustedHosts([]);
        $this->project->remove();
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function hosts(): iterable
    {
        yield 'untrusted' => ['evil.example'];
        yield 'malformed' => ['a!b.example'];
    }

    #[DataProvider('hosts')]
    public function testSymfonyRefusesTheRequest(string $host): void
    {
        Request::setTrustedHosts(['^rockfest-kurim\.cz$']);
        $request = Request::create('https://rockfest-kurim.cz/');
        $request->headers->set('Host', $host);

        $dispatcher = new EventDispatcher();
        // The worst order: listeners come before subscribers of the same priority in the container.
        $dispatcher->addListener(KernelEvents::REQUEST, new AliasListener($this->project->configLoader(), $this->project->failureReporter($this->logger)), AliasListener::PRIORITY);
        $dispatcher->addSubscriber(new ValidateRequestListener());

        try {
            $dispatcher->dispatch(new RequestEvent(self::createStub(HttpKernelInterface::class), $request, HttpKernelInterface::MAIN_REQUEST), KernelEvents::REQUEST);
            self::fail('The request was let through.');
        } catch (SuspiciousOperationException) {
            self::assertSame([], $this->logger->records, 'Symfony logs it, the extension has nothing to add.');
        }
    }

    /**
     * Also a listener that is added later.
     */
    public function testNoListenerRunsBeforeTheCheck(): void
    {
        $priorities = [];
        $src = dirname(__DIR__, 2) . '/src';
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS)) as $file) {
            $class = 'TomVondracek\\RequestAnalytics\\' . str_replace('/', '\\', mb_substr($file->getPathname(), mb_strlen($src) + 1, -4));
            foreach (class_exists($class) ? (new ReflectionClass($class))->getAttributes(AsEventListener::class) : [] as $attribute) {
                $listener = $attribute->newInstance();
                if ($listener->event === KernelEvents::REQUEST) {
                    $priorities[$class] = $listener->priority;
                }
            }
        }

        self::assertCount(3, $priorities);
        $dispatcher = new EventDispatcher();
        $dispatcher->addSubscriber(new ValidateRequestListener());
        $listeners = $dispatcher->getListeners(KernelEvents::REQUEST);
        self::assertCount(1, $listeners);
        // As the dispatcher holds it: it does not find a listener by a closure of the same method.
        $check = $dispatcher->getListenerPriority(KernelEvents::REQUEST, $listeners[0]);
        self::assertNotNull($check);
        foreach ($priorities as $class => $priority) {
            self::assertLessThan($check, $priority, $class);
        }
    }
}
