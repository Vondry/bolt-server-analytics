<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests;

use Composer\Semver\Semver;
use FilesystemIterator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * What the Composer package promises to the sites that install it.
 */
final class PackageTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function tooOld(): iterable
    {
        yield 'Twig with CVE-2026-156285 to CVE-2026-156288' => ['twig/twig', '3.32.0', '3.32.1'];
        // Bolt requires Symfony 6.4, but these come with other packages, also in version 7.
        foreach (['symfony/routing', 'symfony/security-core', 'symfony/security-http'] as $package) {
            yield $package . ' 6.4 with the vulnerabilities of December 2026' => [$package, '6.4.52', '6.4.53'];
            yield $package . ' 7 with the vulnerabilities of December 2026' => [$package, '7.4.26', '7.4.27'];
        }
        yield 'DBAL without introspectTableByUnquotedName()' => ['doctrine/dbal', '4.3.4', '4.4.0'];
    }

    #[DataProvider('tooOld')]
    public function testVersionsTheExtensionCannotUseAreNotAllowed(string $package, string $tooOld, string $oldest): void
    {
        $constraint = $this->requirements()[$package] ?? null;

        self::assertIsString($constraint, $package . ' is required.');
        self::assertFalse(Semver::satisfies($tooOld, $constraint));
        self::assertTrue(Semver::satisfies($oldest, $constraint));
    }

    /**
     * A project on `dev-main` counts as the newest version: raised with every minor release.
     */
    public function testBranchAliasIsOfTheNewestVersion(): void
    {
        self::assertSame(1, preg_match('/^## \[(\d+\.\d+)\.\d+\]/m', (string) file_get_contents(dirname(__DIR__) . '/CHANGELOG.md'), $newest));
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true, 16, JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertIsArray($composer['extra'] ?? null);

        self::assertSame([
            'dev-main' => $newest[1] . '.x-dev',
        ], $composer['extra']['branch-alias'] ?? null);
    }

    /**
     * Not left to what Bolt happens to install.
     */
    public function testEveryPackageTheCodeUsesIsRequired(): void
    {
        $packages = [
            'Doctrine\\DBAL\\' => 'doctrine/dbal',
            'Doctrine\\ORM\\' => 'doctrine/orm',
            'Knp\\Menu\\' => 'knplabs/knp-menu',
            'Psr\\Clock\\' => 'psr/clock',
            'Psr\\Log\\' => 'psr/log',
            'Symfony\\Component\\Cache\\' => 'symfony/cache',
            'Symfony\\Component\\Console\\' => 'symfony/console',
            'Symfony\\Component\\DependencyInjection\\' => 'symfony/dependency-injection',
            'Symfony\\Component\\EventDispatcher\\' => 'symfony/event-dispatcher',
            'Symfony\\Component\\HttpFoundation\\' => 'symfony/http-foundation',
            'Symfony\\Component\\HttpKernel\\' => 'symfony/http-kernel',
            'Symfony\\Component\\Intl\\' => 'symfony/intl',
            'Symfony\\Component\\Lock\\' => 'symfony/lock',
            'Symfony\\Component\\Routing\\' => 'symfony/routing',
            'Symfony\\Component\\Security\\Core\\' => 'symfony/security-core',
            'Symfony\\Component\\Security\\Csrf\\' => 'symfony/security-csrf',
            'Symfony\\Component\\Security\\Http\\' => 'symfony/security-http',
            'Symfony\\Component\\String\\' => 'symfony/string',
            'Symfony\\Component\\Yaml\\' => 'symfony/yaml',
            'Twig\\' => 'twig/twig',
        ];
        $code = '';
        /** @var SplFileInfo $file */
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__) . '/src', FilesystemIterator::SKIP_DOTS)) as $file) {
            $code .= file_get_contents($file->getPathname());
        }

        foreach ($packages as $namespace => $package) {
            if (str_contains($code, "\nuse " . $namespace)) {
                self::assertArrayHasKey($package, $this->requirements(), $namespace);
            }
        }
    }

    /**
     * A mistyped privacy setting is reported and ignored: the comment must not promise more.
     */
    public function testConfigFileSaysWhatHappensToAnUnknownKey(): void
    {
        $config = (string) file_get_contents(\dirname(__DIR__) . '/config/config.yaml');

        self::assertStringNotContainsString('An unknown key or a value of the wrong type is an error', $config);
        self::assertMatchesRegularExpression('/unknown key is\s+(# )?reported/', $config);
    }

    /**
     * @return array<mixed>
     */
    private function requirements(): array
    {
        $composer = json_decode((string) file_get_contents(\dirname(__DIR__) . '/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($composer);
        self::assertIsArray($composer['require'] ?? null);

        return $composer['require'];
    }
}
