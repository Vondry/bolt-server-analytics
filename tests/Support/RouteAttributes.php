<?php

declare(strict_types=1);

namespace TomVondracek\RequestAnalytics\Tests\Support;

use ReflectionClass;
use ReflectionMethod;
use Symfony\Component\Routing\Attribute\Route;

/**
 * What a `#[Route]` says, read from the source: the attribute's own properties are private in
 * Symfony 6.4, and its getters are deprecated in Symfony 7.4.
 */
final class RouteAttributes
{
    /**
     * @param ReflectionClass<covariant object>|ReflectionMethod $controller
     *
     * @return array{path: mixed, name: mixed, methods: mixed}
     */
    public static function of(ReflectionClass|ReflectionMethod $controller): array
    {
        $arguments = $controller->getAttributes(Route::class)[0]->getArguments();

        return [
            'path' => $arguments[0] ?? $arguments['path'] ?? null,
            'name' => $arguments['name'] ?? null,
            'methods' => $arguments['methods'] ?? [],
        ];
    }
}
