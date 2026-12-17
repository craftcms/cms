<?php

declare(strict_types=1);

namespace CraftCms\Cms\Route;

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\View\PageLifecycle;
use Illuminate\Container\Container;
use Illuminate\Http\Request;
use Illuminate\Routing\Contracts\ControllerDispatcher;
use Illuminate\Routing\Router;
use InvalidArgumentException;
use ReflectionMethod;
use ReflectionParameter;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * @since 6.0.0
 */
class ControllerRoute
{
    /**
     * Create a new controller route.
     *
     * The action should match Laravel's route action value, such as an
     * invokable controller class or [Controller::class, 'method'].
     * Params are added as route parameters before handling.
     *
     * @param  class-string|array{class-string, string}  $action
     * @param  array<string, mixed>  $params
     */
    public function __construct(
        public array|string $action,
        public array $params = [],
    ) {}

    public function handle(Request $request, ElementInterface $element): Response
    {
        $route = $request->route();

        if (! $route) {
            throw new InvalidArgumentException('Controller site routes require a routed HTTP request.');
        }

        [$controller, $method] = match (true) {
            is_string($this->action) => [app(Container::class)->make($this->action), '__invoke'],
            is_array($this->action) && count($this->action) === 2 && is_string($this->action[0]) && is_string($this->action[1]) => [
                app(Container::class)->make($this->action[0]),
                $this->action[1],
            ],
            default => throw new InvalidArgumentException('Controller site routes must use an invokable controller or [controller, method].'),
        };

        MatchedElement::set($element, $this);

        $parameters = method_exists($controller, $method)
            ? new ReflectionMethod($controller, $method)->getParameters()
            : [];
        if (! array_any($parameters, fn (ReflectionParameter $parameter): bool => $parameter->getAttributes(CurrentElement::class) !== [])) {
            $route->setParameter('element', $element);
        }

        foreach ($this->params as $name => $value) {
            $route->setParameter($name, $value);
        }

        // Views returned by the controller render while Laravel turns them into a response, so doing that inside
        // the page lifecycle fills in their @craftHead, @craftBeginBody, and @craftEndBody placeholders.
        $response = null;
        $content = app(PageLifecycle::class)->wrap(function () use ($request, $route, $controller, $method, &$response): string {
            $response = Router::toResponse(
                $request,
                app(ControllerDispatcher::class)->dispatch($route, $controller, $method),
            );

            return $response instanceof StreamedResponse || $response instanceof BinaryFileResponse
                ? ''
                : (string) $response->getContent();
        });

        // A Twig view ended with `{% exit %}`, so the page lifecycle returned what it had rendered so far.
        if ($response === null) {
            return response($content);
        }

        if (! $response instanceof StreamedResponse && ! $response instanceof BinaryFileResponse && $content !== $response->getContent()) {
            $response->setContent($content);
        }

        return $response;
    }
}
