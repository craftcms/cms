<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Models;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Shared\Concerns\HasUid;
use Illuminate\Database\Eloquent\SoftDeletes;
use Override;

/**
 * @property string $name
 * @property string $handle
 * @property string|null $description
 * @property string $format
 * @property array<string, mixed>|null $formatSettings
 * @property list<array<string, mixed>> $steps
 *
 * @since 6.0.0
 */
class ExportPlan extends BaseModel
{
    use HasUid;
    use SoftDeletes;

    #[Override]
    protected $table = Table::EXPORT_PLANS;

    #[Override]
    protected function casts(): array
    {
        return [
            'formatSettings' => 'json',
            'steps' => 'json',
        ];
    }
}
