<?php

declare(strict_types=1);

namespace CraftCms\Cms\Blade\Directives;

use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\Deprecator;
use CraftCms\Cms\Support\Facades\ResponseHeaders;
use CraftCms\Cms\Support\Flash;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\Twig\Exceptions\TemplateExitException;
use DateTimeInterface;
use Illuminate\View\Compilers\BladeCompiler;

/**
 * @since 6.0.0
 */
class ResponseDirective
{
    public static function register(BladeCompiler $blade): void
    {
        $blade->directive('craftRedirect', fn (string $expression): string => sprintf('<?php %s::redirect(%s); ?>', self::class, $expression));
        $blade->directive('craftHeader', fn (string $expression): string => sprintf('<?php %s::header(%s); ?>', self::class, $expression));
        $blade->directive('craftExpires', fn (string $expression): string => sprintf('<?php %s::expires(%s); ?>', self::class, $expression));
        $blade->directive('craftExit', fn (string $expression = ''): string => sprintf('<?php %s::templateExit(%s); ?>', self::class, $expression));
    }

    public static function redirect(string $path, int $status = 302, ?string $notice = null, ?string $error = null): void
    {
        if ($error !== null) {
            Flash::error($error);
        }

        if ($notice !== null) {
            Flash::notice($notice);
        }

        redirect(Url::url($path), $status)->throwResponse();
    }

    public static function header(string $header): void
    {
        $parts = array_map(trim(...), explode(':', $header, 2));

        ResponseHeaders::set($parts[0], $parts[1] ?? '');
    }

    /**
     * @deprecated in 6.0.0. Use {@see ResponseHeaders::cacheControl()} instead.
     */
    public static function expires(DateTimeInterface|string|int|null $expiration = null, ?string $unit = null): void
    {
        Deprecator::log('blade:craftExpires', 'The `@craftExpires` directive is deprecated. Use `ResponseHeaders::cacheControl()->setPublic()->setMaxAge($seconds)` to cache the response or `ResponseHeaders::cacheControl()->setPrivate()->setNoStore()` to prevent caching.');

        if (is_int($expiration)) {
            $duration = $unit === null
                ? $expiration
                : (int) now()->diffInSeconds(now()->add($expiration, $unit));
        } elseif ($expiration !== null) {
            $duration = DateTimeHelper::toDateTime($expiration)->getTimestamp() - now()->getTimestamp();
        } else {
            $duration = 0;
        }

        ResponseHeaders::setCache($duration);
    }

    public static function templateExit(?int $status = null, ?string $message = null): void
    {
        if ($status !== null) {
            abort($status, $message ?? '');
        }

        throw new TemplateExitException;
    }
}
