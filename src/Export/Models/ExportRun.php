<?php

declare(strict_types=1);

namespace CraftCms\Cms\Export\Models;

use Carbon\CarbonInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Export\Enums\ExportRunStatus;
use CraftCms\Cms\Export\Enums\ExportRunTrigger;
use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\User\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * One export: a run of an export plan, or a large element index export, and the file it wrote.
 *
 * @property int $id
 * @property string $uid
 * @property string|null $planUid
 * @property string|null $planHandle
 * @property string $name
 * @property ExportRunStatus $status
 * @property int $progress
 * @property int|null $total
 * @property int $exported
 * @property int|null $userId
 * @property ExportRunTrigger|null $trigger
 * @property string $format
 * @property string $filename
 * @property string|null $path The finished file's path on the export disk, until it's deleted.
 * @property int|null $size
 * @property string|null $error
 * @property list<string>|null $warnings What the run couldn't export as asked, such as files without public URLs.
 * @property bool $sensitive Whether the file has sensitive data unmasked, which only people who can export sensitive data can download.
 * @property CarbonInterface|null $dateStarted
 * @property CarbonInterface|null $dateFinished
 * @property CarbonInterface $dateCreated
 * @property CarbonInterface $dateUpdated
 *
 * @since 6.0.0
 */
class ExportRun extends BaseModel
{
    #[Override]
    protected $table = Table::EXPORT_RUNS;

    #[Override]
    protected function casts(): array
    {
        return [
            'status' => ExportRunStatus::class,
            'trigger' => ExportRunTrigger::class,
            'warnings' => 'array',
            'sensitive' => 'boolean',
            'dateStarted' => 'datetime',
            'dateFinished' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'userId');
    }
}
