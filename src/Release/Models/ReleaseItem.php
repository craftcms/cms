<?php

declare(strict_types=1);

namespace CraftCms\Cms\Release\Models;

use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\BaseModel;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $releaseId
 * @property int|null $draftId
 * @property int $canonicalId
 * @property int|null $publishedElementId
 * @property Carbon|null $publishedAt
 * @property Carbon $dateCreated
 * @property Carbon $dateUpdated
 *
 * @since 6.0.0
 */
class ReleaseItem extends BaseModel
{
    #[\Override]
    protected $table = Table::RELEASE_ITEMS;

    #[\Override]
    protected static function booted(): void
    {
        // Drafts’ releases depend on their items
        self::saved(fn () => Release::invalidateCaches());
        self::deleted(fn () => Release::invalidateCaches());
    }

    /** @return BelongsTo<Release, $this> */
    public function release(): BelongsTo
    {
        return $this->belongsTo(Release::class, 'releaseId');
    }

    #[\Override]
    protected function casts(): array
    {
        return [
            'releaseId' => 'integer',
            'draftId' => 'integer',
            'canonicalId' => 'integer',
            'publishedElementId' => 'integer',
            'publishedAt' => 'datetime',
        ];
    }
}
