<?php

declare(strict_types=1);

namespace CraftCms\Cms\Shared;

use CraftCms\Cms\Shared\Concerns\StoresDatesInUtc;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Traits\Macroable;

/**
 * @since 6.0.0
 */
class BaseModel extends Model
{
    use Macroable {
        __call as macroCall;
        __callStatic as macroCallStatic;
    }
    use StoresDatesInUtc;

    #[\Override]
    protected $guarded = [];

    public const ?string CREATED_AT = 'dateCreated';

    public const ?string UPDATED_AT = 'dateUpdated';

    public const ?string DELETED_AT = 'dateDeleted';

    /**
     * @param  QueryBuilder  $query
     * @return BaseBuilder<*>
     */
    #[\Override]
    public function newEloquentBuilder($query): BaseBuilder
    {
        return new BaseBuilder($query);
    }

    /**
     * @param  list<mixed>  $parameters
     */
    #[\Override]
    public function __call($method, $parameters)
    {
        if (static::hasMacro($method)) {
            return $this->macroCall($method, $parameters);
        }

        return parent::__call($method, $parameters);
    }

    /**
     * @param  list<mixed>  $parameters
     */
    #[\Override]
    public static function __callStatic($method, $parameters)
    {
        if (static::hasMacro($method)) {
            return static::macroCallStatic($method, $parameters);
        }

        return parent::__callStatic($method, $parameters);
    }
}
