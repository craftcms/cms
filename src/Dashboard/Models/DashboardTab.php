<?php

declare(strict_types=1);

namespace CraftCms\Cms\Dashboard\Models;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\BaseModel;

/**
 * A user's change to one of their dashboard's tabs, or a tab of their own.
 *
 * @since 6.0.0
 */
class DashboardTab extends BaseModel
{
    #[\Override]
    protected $table = Table::DASHBOARD_TABS;

    #[\Override]
    protected $casts = [
        'sortOrder' => 'integer',
        'hidden' => 'boolean',
        'dateCreated' => 'immutable_datetime',
        'dateUpdated' => 'immutable_datetime',
    ];
}
