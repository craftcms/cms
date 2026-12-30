<?php

declare(strict_types=1);

namespace CraftCms\Cms\Route;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use ReflectionMethod;
use Symfony\Component\HttpFoundation\Response;

/**
 * @since 6.0.0
 */
readonly class ElementRoute
{
    public string $destination;

    public function __construct(string $destination)
    {
        $this->destination = RouteDestination::normalize($destination);

        if (! RouteDestination::isValid($this->destination)) {
            throw new InvalidArgumentException("Invalid element route destination: {$destination}");
        }
    }

    /**
     * @deprecated in 6.0.0. {@see RouteDestination::normalize()} should be used instead.
     */
    public static function normalize(string $destination): string
    {
        return RouteDestination::normalize($destination);
    }

    /**
     * @deprecated in 6.0.0. {@see RouteDestination::isValid()} should be used instead.
     */
    public static function isValid(string $destination): bool
    {
        return RouteDestination::isValid($destination);
    }

    /**
     * @deprecated in 6.0.0. {@see RouteDestination::isRoute()} should be used instead.
     */
    public static function isRoute(string $destination): bool
    {
        return RouteDestination::isRoute($destination);
    }

    private function isController(): bool
    {
        return RouteDestination::isController($this->destination);
    }

    private function action(): string
    {
        return str_contains($this->destination, '@')
            ? $this->destination
            : "{$this->destination}@__invoke";
    }

    public function matches(Route $route): bool
    {
        if (! $this->isController()) {
            return $route->getName() === $this->destination;
        }

        $action = ltrim($route->getActionName(), '\\');

        if (! str_contains($action, '@')) {
            $action .= '@__invoke';
        }

        return strcasecmp($action, $this->action()) === 0;
    }

    public function handle(Request $request, ElementInterface $element): Response
    {
        $router = app(Router::class);

        if (! $this->isController()) {
            if (! $router->getRoutes()->getByName($this->destination)) {
                throw new InvalidArgumentException("Named element route {$this->destination} does not exist.");
            }

            throw new InvalidArgumentException("Named element route {$this->destination} does not match the entry URL. Its URI, domain, and HTTP methods must match the request.");
        }

        $action = $this->action();

        foreach ($router->getRoutes()->getRoutes() as $route) {
            if ($this->matches($route)) {
                throw new InvalidArgumentException("Registered element route action {$action} does not match the entry URL.");
            }
        }

        [$controller, $method] = explode('@', $action, 2);

        if (! class_exists($controller) || ! method_exists($controller, $method) || ! new ReflectionMethod($controller, $method)->isPublic()) {
            throw new InvalidArgumentException("Element route controller action {$action} does not exist or is not public.");
        }

        return new ControllerRoute([$controller, $method])->handle($request, $element);
    }
}
