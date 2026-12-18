<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field\Models;

use CraftCms\Cms\Database\Factories\FieldFactory;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Shared\Concerns\HasUid;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @since 6.0.0
 */
class Field extends BaseModel
{
    /** @use HasFactory<FieldFactory> */
    use HasFactory;

    use HasUid;
    use SoftDeletes;

    #[\Override]
    protected $table = Table::FIELDS;

    private ?string $oldHandle = null;

    #[\Override]
    protected function casts(): array
    {
        return [
            'settings' => 'json',
            'searchable' => 'boolean',
            'sanitizable' => 'boolean',
        ];
    }

    #[\Override]
    protected static function booted(): void
    {
        self::retrieved(function (self $field): void {
            $field->storeOldData();
        });
    }

    public function storeOldData(): void
    {
        $this->oldHandle = $this->handle;
    }

    public function getOldHandle(): ?string
    {
        return $this->oldHandle;
    }
}
