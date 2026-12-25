<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClassConstant;
use TomVondracek\RequestAnalytics\Collector\UserAgentParser;
use TomVondracek\RequestAnalytics\Insight\InsightFormatter;
use TomVondracek\RequestAnalytics\Report\TrafficReport;

/**
 * What the collector can store has a name on the page: a bot family or a
 * browser that is added to UserAgentParser only would be shown as its key,
 * and the bot as "unknown".
 */
final class LabelsTest extends TestCase
{
    #[DataProvider('botFamilies')]
    public function testBotFamilyHasAPurposeAndAName(string $family): void
    {
        self::assertArrayHasKey($family, self::map(TrafficReport::class, 'CATEGORIES'));
        self::assertMatchesRegularExpression('/\b' . $family . ': /', self::template('_bots'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function botFamilies(): iterable
    {
        foreach (array_keys(self::map(UserAgentParser::class, 'BOT_FAMILIES')) as $family) {
            yield $family => [$family];
        }
    }

    #[DataProvider('browsers')]
    public function testBrowserHasTheSameNameEverywhere(string $browser): void
    {
        $names = self::map(InsightFormatter::class, 'BROWSERS');

        self::assertArrayHasKey($browser, $names);
        self::assertStringContainsString(sprintf("%s: '%s'", $browser, $names[$browser]), self::template('_breakdown'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function browsers(): iterable
    {
        $browsers = [
            ...array_keys(self::map(UserAgentParser::class, 'BROWSERS')),
            ...array_values(self::map(UserAgentParser::class, 'BRANDS')),
        ];
        foreach (array_unique($browsers) as $browser) {
            yield $browser => [$browser];
        }
    }

    /**
     * @param class-string $class
     *
     * @return array<string, string>
     */
    private static function map(string $class, string $constant): array
    {
        $map = [];
        foreach ((array) (new ReflectionClassConstant($class, $constant))->getValue() as $key => $value) {
            self::assertIsString($value);
            $map[(string) $key] = $value;
        }

        return $map;
    }

    private static function template(string $name): string
    {
        return (string) file_get_contents(dirname(__DIR__) . '/templates/page/' . $name . '.html.twig');
    }
}
