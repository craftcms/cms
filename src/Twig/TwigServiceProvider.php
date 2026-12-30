<?php

declare(strict_types=1);

namespace CraftCms\Cms\Twig;

use CraftCms\Cms\Deprecator\Deprecator;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Exceptions\Handler;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\ServiceProvider;
use Illuminate\View\ViewException;
use Override;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;
use Twig\Error\RuntimeError;
use Twig\Loader\LoaderInterface;

/**
 * @since 6.0.0
 */
class TwigServiceProvider extends ServiceProvider
{
    #[Override]
    public function register(): void
    {
        $this->app->bind(LoaderInterface::class, TemplateLoader::class);

        $handler = $this->app->make(ExceptionHandler::class);

        if ($handler instanceof Handler) {
            $handler->map(Throwable::class, function (Throwable $e): Throwable {
                $mapper = $this->app->make(TwigExceptionMapper::class);

                // Blade and Twig each wrap exceptions thrown while rendering, once per template, in either order when
                // one renders the other. Access denials, `abort()`, and redirects from either one would otherwise be
                // reported and rendered as 500 errors. Blade already lets HTTP exceptions and responses through on its
                // own, but not once Twig has wrapped them.
                $cause = $e;

                while ($cause instanceof ViewException || $cause instanceof RuntimeError) {
                    $cause = $cause->getPrevious();
                }

                if (
                    $cause instanceof AuthenticationException ||
                    $cause instanceof AuthorizationException ||
                    $cause instanceof HttpExceptionInterface ||
                    $cause instanceof HttpResponseException
                ) {
                    return $mapper->map($cause);
                }

                return $mapper->map($e);
            });
        }
    }

    public function boot(): void
    {
        // Twig reports what will break in Twig 4 with trigger_deprecation(). Log those to the deprecator too.
        $previous = set_error_handler(function (int $level, string $message) use (&$previous): bool {
            if ($level === E_USER_DEPRECATED && str_starts_with($message, 'Since twig/twig ')) {
                $traces = debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT);
                $i = array_find_key($traces, fn (array $trace): bool => $trace['function'] === 'trigger_deprecation');
                app(Deprecator::class)->logTwigDeprecation($message, array_slice($traces, $i ?? 1));
            }

            return $previous !== null && $previous(...func_get_args()) !== false;
        });
    }
}
