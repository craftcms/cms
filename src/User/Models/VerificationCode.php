<?php

declare(strict_types=1);

namespace CraftCms\Cms\User\Models;

use Carbon\CarbonInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Enums\VerificationPurpose;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\MassPrunable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Override;

/**
 * An emailed verification code. Only the code’s HMAC is stored.
 *
 * @property int $id
 * @property int $userId
 * @property VerificationPurpose $purpose
 * @property string $codeHash
 * @property string|null $email
 * @property int $attempts
 * @property CarbonInterface $dateExpires
 *
 * @since 6.0.0
 */
class VerificationCode extends BaseModel
{
    use MassPrunable;

    #[Override]
    protected $table = Table::VERIFICATIONCODES;

    #[Override]
    protected $hidden = [
        'codeHash',
    ];

    #[Override]
    protected $casts = [
        'purpose' => VerificationPurpose::class,
        'attempts' => 'int',
        'dateExpires' => 'datetime',
    ];

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class, 'userId');
    }

    /**
     * @return Builder<static>
     */
    public function prunable(): Builder
    {
        return static::query()->where('dateExpires', '<', Query::prepareDateForDb(now()));
    }
}
