<?php

declare(strict_types=1);

namespace CraftCms\Cms\Blade\Directives;

use CraftCms\Cms\Support\Template;
use Illuminate\View\Compilers\BladeCompiler;

/**
 * @since 6.0.0
 */
class PaginationDirective
{
    public static function register(BladeCompiler $blade): void
    {
        $blade->directive('craftPaginate', fn (string $expression): string => sprintf('<?php [$paginate, $paginatedItems] = \%s::paginateQuery(%s); ?>', Template::class, $expression));
    }
}
