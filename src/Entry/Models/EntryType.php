<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry\Models;

use CraftCms\Cms\Database\Factories\EntryTypeFactory;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\FieldLayout\Models\FieldLayout;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Shared\Concerns\HasUid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property array<string, mixed>|null $schema
 *
 * @since 6.0.0
 */
class EntryType extends BaseModel
{
    /** @use HasFactory<EntryTypeFactory> */
    use HasFactory;

    use HasUid;
    use SoftDeletes;

    #[\Override]
    protected $table = Table::ENTRYTYPES;

    #[\Override]
    protected function casts(): array
    {
        return [
            'hasTitleField' => 'bool',
            'showSlugField' => 'bool',
            'showStatusField' => 'bool',
            'showPostDateField' => 'bool',
            'showExpiryDateField' => 'bool',
            'allowLineBreaksInTitles' => 'bool',
            'schema' => 'json',
        ];
    }

    /**
     * @return BelongsTo<FieldLayout, $this>
     */
    public function fieldLayout(): BelongsTo
    {
        return $this->belongsTo(FieldLayout::class, 'fieldLayoutId');
    }

    /**
     * @return BelongsToMany<Section, $this, Pivot>
     */
    public function sections(): BelongsToMany
    {
        return $this->belongsToMany(Section::class, Table::SECTIONS_ENTRYTYPES, 'typeId', 'sectionId')
            ->withPivot([
                'sortOrder',
                'name',
                'handle',
                'description',
            ]);
    }
}
