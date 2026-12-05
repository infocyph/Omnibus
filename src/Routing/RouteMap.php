<?php

declare(strict_types=1);

namespace Infocyph\Omnibus\Routing;

final class RouteMap
{
    /** @var array<class-string, Route> */
    private array $resolved = [];

    /**
     * @param array<class-string, Route> $routes
     * @throws \InvalidArgumentException
     */
    public function __construct(private array $routes = [], private readonly Route $default = new Route())
    {
        foreach ($routes as $type => $route) {
            self::validateMapping($type, $route);
        }
    }

    /**
     * @throws AmbiguousRoute
     */
    public function for(object $message): Route
    {
        if ($this->routes === []) {
            return $this->default;
        }

        $class = $message::class;
        if (isset($this->resolved[$class])) {
            return $this->resolved[$class];
        }
        if (isset($this->routes[$class])) {
            return $this->resolved[$class] = $this->routes[$class];
        }

        foreach (class_parents($message) as $type) {
            if (isset($this->routes[$type])) {
                return $this->resolved[$class] = $this->routes[$type];
            }
        }

        return $this->resolved[$class] = $this->interfaceRoute($message);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function validateMapping(mixed $type, mixed $route): void
    {
        if (
            !is_string($type)
            || (!class_exists($type) && !interface_exists($type))
            || !$route instanceof Route
        ) {
            throw new \InvalidArgumentException('Route mappings require loadable types and Route values.');
        }
    }

    /** @throws AmbiguousRoute */
    private function interfaceRoute(object $message): Route
    {
        $route = null;
        $interfaces = class_implements($message);
        sort($interfaces);
        foreach ($interfaces as $type) {
            $candidate = $this->routes[$type] ?? null;
            if ($candidate === null) {
                continue;
            }
            if ($route !== null && $candidate != $route) {
                throw new AmbiguousRoute(sprintf(
                    'Multiple mapped interfaces provide conflicting routes for "%s".',
                    $message::class,
                ));
            }
            $route ??= $candidate;
        }

        return $route ?? $this->default;
    }
}
