<?php

declare(strict_types=1);

namespace CraftCms\Cms\Shared\Models;

use Carbon\CarbonInterface;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\Shared\BaseModel;
use CraftCms\Cms\Shared\Concerns\HasUid;
use Illuminate\Support\Facades\Context;
use PDOException;

/**
 * @property CarbonInterface|null $schedulerLastRanAt
 * @property string|null $migrationsHash A hash of the Craft migrations that were on the file system when they last ran
 * @property string|null $newestMigration The newest Craft migration that was on the file system when they last ran
 *
 * @since 6.0.0
 */
class Info extends BaseModel
{
    use HasUid;

    #[\Override]
    protected $table = Table::INFO;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    #[\Override]
    protected $attributes = [
        'configVersion' => '000000000000',
    ];

    #[\Override]
    protected function casts(): array
    {
        return [
            'schedulerLastRanAt' => 'datetime',
        ];
    }

    #[\Override]
    protected static function booted(): void
    {
        self::saved(function ($model): void {
            Context::addHidden('craft.info', $model);
        });
    }

    public static function fetch(bool $throwException = false): self
    {
        if (Context::hasHidden('craft.info')) {
            return Context::getHidden('craft.info');
        }

        try {
            $info = self::find(1);
        } catch (PDOException $e) {
            if ($throwException) {
                throw $e;
            }

            $info = new self;

            Context::addHidden('craft.info', $info);

            return $info;
        }

        if (! $info) {
            $tableName = Table::INFO;
            abort(500, "The $tableName table is missing its row");
        }

        Context::addHidden('craft.info', $info);

        return $info;
    }
}
