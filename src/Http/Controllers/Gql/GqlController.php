<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\Controllers\Gql;

use CraftCms\Cms\Gql\Settings as GqlSettings;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
abstract readonly class GqlController
{
    protected function ensureGqlEnabled(): void
    {
        abort_unless(app(GqlSettings::class)->enabled, 404, t('Page not found.'));
    }
}
