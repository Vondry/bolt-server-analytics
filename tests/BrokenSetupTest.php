<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests;

use Knp\Menu\MenuFactory;
use Knp\Menu\MenuItem;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use TomVondracek\RequestAnalytics\Controller\AnalyticsController;
use TomVondracek\RequestAnalytics\Controller\ApiController;
use TomVondracek\RequestAnalytics\Menu\AnalyticsMenu;
use TomVondracek\RequestAnalytics\Tests\Support\ExtensionContainer;
use TomVondracek\RequestAnalytics\Tests\Support\Project;

/**
 * A wrong config or a database that cannot be opened stops the statistics, and nothing else. The
 * services are built by a container, as in a project: Bolt renders the menu item on every backend
 * page, so an error while it is built takes all of them down, whatever its methods catch.
 */
final class BrokenSetupTest extends TestCase
{
    private Project $project;

    protected function setUp(): void
    {
        $this->project = new Project();
    }

    protected function tearDown(): void
    {
        $this->project->remove();
    }

    /**
     * @return iterable<string, array{string, string|null, int}> the config file, what is said about it
     *     (null: only the log says it), the status of the endpoints
     */
    public static function broken(): iterable
    {
        yield 'value of the wrong type' => ["enabled: 'yes'", '`enabled` must be true or false', 400];
        yield 'no YAML' => ["enabled: [true\nstorage: {", 'Malformed inline YAML', 400];
        yield 'database in the public folder' => ["storage:\n  database: '%kernel.project_dir%/public/ra.db'", 'must not be in the public folder', 400];
        yield 'variable that is not set' => ["storage:\n  database: '%env(RA_TEST_NOT_SET)%'", '"RA_TEST_NOT_SET", which is not set', 400];
        yield "Bolt's own database" => ["storage:\n  database: '%kernel.project_dir%/bolt.db'", "is Bolt's own database", 400];
        yield 'directory that cannot be created' => ["storage:\n  database: /dev/null/statistics/ra.db", null, 500];
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function configs(): iterable
    {
        foreach (self::broken() as $name => [$config]) {
            yield $name => [$config];
        }
    }

    /**
     * What the page itself says: Bolt's database is only compared, and a directory only created, when
     * numbers are read, so there the endpoints say it.
     *
     * @return iterable<string, array{string, string}>
     */
    public static function configErrors(): iterable
    {
        foreach (self::broken() as $name => [$config, $message]) {
            if ($message !== null && ! str_contains($message, "Bolt's own")) {
                yield $name => [$config, $message];
            }
        }
    }

    #[DataProvider('configs')]
    public function testMenuItemStays(string $config): void
    {
        $menu = new MenuItem('root', new MenuFactory());

        $this->container($config)
            ->get(AnalyticsMenu::class)
            ->addItems($menu);

        self::assertSame([AnalyticsMenu::NAME], array_keys($menu->getChildren()));
    }

    #[DataProvider('configs')]
    public function testPageOpens(string $config): void
    {
        self::assertSame(200, $this->page($config)->getStatusCode());
    }

    #[DataProvider('configErrors')]
    public function testPageSaysWhatIsWrong(string $config, string $message): void
    {
        self::assertStringContainsString($message, (string) $this->page($config)->getContent());
    }

    #[DataProvider('broken')]
    public function testEndpointsAnswerWithAnErrorOfTheirOwn(string $config, ?string $message, int $status): void
    {
        $response = $this->container($config)
            ->get(ApiController::class)
            ->trend(ExtensionContainer::fromPage('/trend'));

        self::assertSame($status, $response->getStatusCode());
        $data = json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR);
        self::assertIsArray($data);
        self::assertSame($status === Response::HTTP_BAD_REQUEST ? 'invalid' : 'failed', $data['error'] ?? null);
        self::assertIsString($data['message'] ?? null);
        self::assertStringContainsString($message ?? 'see the log for details', $data['message']);
    }

    /**
     * The container of these tests works: with a valid config the same services do their job.
     */
    public function testWithAValidConfigTheEndpointsAnswer(): void
    {
        $response = $this->container('enabled: true')
            ->get(ApiController::class)
            ->trend(ExtensionContainer::fromPage('/trend'));

        self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
        self::assertFileExists($this->project->dir . '/var/data/request-analytics.db');
    }

    private function page(string $config): Response
    {
        return $this->container($config)
            ->get(AnalyticsController::class)
            ->page(Request::create('/bolt/extension/request-analytics'));
    }

    private function container(string $config): ExtensionContainer
    {
        file_put_contents($this->project->dir . '/config/extensions/tomvondracek-requestanalytics.yaml', $config . "\n");

        return new ExtensionContainer($this->project);
    }
}
