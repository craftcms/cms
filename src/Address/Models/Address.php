<?php

declare(strict_types=1);

namespace CraftCms\Cms\Address\Models;

use CraftCms\Cms\Database\Factories\AddressFactory;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\User\Models\User;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @since 6.0.0
 */
class Address extends BaseModel
{
    /** @use HasFactory<AddressFactory> */
    use HasFactory;

    #[\Override]
    protected $table = Table::ADDRESSES;

    #[\Override]
    protected function casts(): array
    {
        return [
            'latitude' => 'float',
            'longitude' => 'float',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function primaryOwner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'primaryOwnerId');
    }
}
