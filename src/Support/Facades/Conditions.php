<?php

declare(strict_types=1);

namespace CraftCms\Cms\Support\Facades;

use Illuminate\Support\Facades\Facade;
use Override;

/**
 * @method static array validate(\CraftCms\Cms\Condition\Contracts\ConditionInterface $condition)
 * @method static \CraftCms\Cms\Condition\Contracts\ConditionInterface createCondition(array|string $config)
 * @method static array configForRequest(\CraftCms\Cms\Condition\Contracts\ConditionInterface $condition)
 * @method static \CraftCms\Cms\Condition\Contracts\ConditionInterface createConditionFromRequest(array|string $config)
 * @method static void requireNoElementIdTemplates(\CraftCms\Cms\Condition\Contracts\ConditionInterface $condition)
 * @method static \CraftCms\Cms\Condition\Contracts\ConditionRuleInterface createConditionRule(array|string $config)
 *
 * @see \CraftCms\Cms\Condition\Conditions
 */
class Conditions extends Facade
{
    #[Override]
    protected static function getFacadeAccessor(): string
    {
        return \CraftCms\Cms\Condition\Conditions::class;
    }
}
