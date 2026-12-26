<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Support;

use Bolt\Configuration\Config;
use Bolt\Twig\ContentExtension;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\PhpFileLoader;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorage;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use TomVondracek\RequestAnalytics\Controller\AnalyticsController;
use TomVondracek\RequestAnalytics\Controller\ApiController;
use TomVondracek\RequestAnalytics\Menu\AnalyticsMenu;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * The extension's services, built by a container as Bolt registers them
 * (autowired, every class of src/), with stand-ins for those of Symfony and
 * Bolt. For what only shows when a container builds them; a test that builds
 * a class by hand never runs its dependencies' constructors.
 */
final readonly class ExtensionContainer
{
    private const ENTRY_POINTS = [AnalyticsMenu::class, AnalyticsController::class, ApiController::class];
    private const CODE_NAMESPACE = 'TomVondracek\\RequestAnalytics\\';

    private ContainerBuilder $container;

    /**
     * Bolt's database is the SQLite file `bolt.db` of the project.
     */
    public function __construct(Project $project)
    {
        $container = new ContainerBuilder();
        foreach ([
            'kernel.project_dir' => $project->dir,
            'kernel.cache_dir' => $project->dir . '/var/cache',
            'kernel.environment' => 'prod',
            'kernel.debug' => false,
            'kernel.default_locale' => 'en',
            'locales_array' => ['en', 'nl'],
            'bolt.backend_url' => '/bolt',
            'bolt.public_folder' => 'public',
        ] as $name => $value) {
            $container->setParameter($name, $value);
        }

        $services = self::outsideServices($project);
        foreach (array_keys($services) as $id) {
            $container->register($id)
                ->setSynthetic(true);
        }

        $src = dirname(__DIR__, 2) . '/src';
        (new PhpFileLoader($container, new FileLocator($src)))->registerClasses(
            (new Definition())->setAutowired(true)->setAutoconfigured(true),
            self::CODE_NAMESPACE,
            $src . '/*',
            $src . '/{Entity,Exception}',
        );
        foreach (self::ENTRY_POINTS as $id) {
            $container->getDefinition($id)
                ->setPublic(true);
        }

        $container->compile(true);
        foreach ($services as $id => $service) {
            $container->set($id, $service);
        }
        $this->container = $container;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $id one of ENTRY_POINTS
     *
     * @return T
     */
    public function get(string $id): object
    {
        $service = $this->container->get($id);

        return $service instanceof $id ? $service : throw new LogicException($id . ' is not in the container.');
    }

    /**
     * A request of the page's scripts.
     */
    public static function fromPage(string $uri): Request
    {
        $request = Request::create($uri);
        $request->headers->set(ApiController::CSRF_HEADER, ApiControllers::TOKEN);

        return $request;
    }

    /**
     * @return array<class-string, object>
     */
    private static function outsideServices(Project $project): array
    {
        $routes = new RouteCollection();
        foreach ((new ReflectionClass(ApiController::class))->getConstants() as $name => $route) {
            if (str_starts_with($name, 'ROUTE_') && is_string($route)) {
                $routes->add($route, new Route('/bolt/extension/request-analytics/api/' . $route));
            }
        }
        $routes->add(AnalyticsController::ROUTE, new Route('/bolt/extension/request-analytics'));

        $requests = new RequestStack();
        $requests->push(Request::create('/bolt/'));

        return [
            ContainerInterface::class => new Container(),
            Config::class => $project->boltConfig(),
            Connection::class => DriverManager::getConnection([
                'driver' => 'pdo_sqlite',
                'path' => $project->dir . '/bolt.db',
            ]),
            EntityManagerInterface::class => (new ReflectionClass(EntityManager::class))->newInstanceWithoutConstructor(),
            ClockInterface::class => $project->clock,
            LoggerInterface::class => new MemoryLogger(),
            UrlGeneratorInterface::class => new UrlGenerator($routes, new RequestContext()),
            RequestStack::class => $requests,
            CsrfTokenManagerInterface::class => ApiControllers::tokens(),
            TranslatorInterface::class => Translations::translator(),
            AuthorizationCheckerInterface::class => new class() implements AuthorizationCheckerInterface {
                public function isGranted(mixed $attribute, mixed $subject = null, mixed ...$rest): bool
                {
                    return true;
                }
            },
            AccessDecisionManagerInterface::class => new class() implements AccessDecisionManagerInterface {
                /**
                 * @param array<array-key, mixed> $attributes
                 */
                public function decide(TokenInterface $token, array $attributes, mixed $object = null, mixed ...$rest): bool
                {
                    return true;
                }
            },
            TokenStorageInterface::class => new TokenStorage(),
            Environment::class => new Environment(new ArrayLoader([
                AnalyticsController::TEMPLATE => '{{ error|raw }}',
            ])),
            ContentExtension::class => (new ReflectionClass(ContentExtension::class))->newInstanceWithoutConstructor(),
            CacheInterface::class => new ArrayAdapter(),
        ];
    }
}
