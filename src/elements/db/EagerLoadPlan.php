<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\elements\db;

use Closure;
use yii\base\BaseObject;

/**
 * Class EagerLoadPlan
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.5.0
 */
class EagerLoadPlan extends BaseObject
{
    /**
     * @var string|null The eager-loading handle
     */
    public ?string $handle = null;

    /**
     * @var string|null The eager-loading alias
     */
    public ?string $alias = null;

    /**
     * @var array The criteria that should be applied when eager-loading these elements
     */
    public array $criteria = [];

    /**
     * @var bool Whether to eager-load the matching elements
     * @since 3.5.12
     */
    public bool $all = false;

    /**
     * @var bool Whether to eager-load the count of the matching elements
     */
    public bool $count = false;

    /**
     * @var Closure|null A PHP callable whose return value determines whether to apply eager-loaded elements to the given element.
     *
     * The signature of the callable should be `function (\craft\base\ElementInterface $element): bool`, where `$element` refers to the element
     * the eager-loaded elements are about to be applied to. The callable should return a boolean value.
     *
     * @since 3.5.12
     */
    public ?Closure $when = null;

    /**
     * @var EagerLoadPlan[] Nested eager-loading plans to apply to the eager-loaded elements.
     */
    public array $nested = [];

    /**
     * @var bool Whether the elements are being eager-loaded lazily.
     * @since 5.0.0
     */
    public bool $lazy = false;

    /**
     * @var int[]|null Restricts the site(s) elements get eager-loaded from.
     *
     * If `criteria['siteId']` is also specified, the actual sites will be the intersection of
     * this property and the criteria.
     *
     * @since 5.11.2
     */
    public ?array $siteIds = null;

    /**
     * @var Closure|null Applies constraints after mapping criteria have been configured.
     * @since 5.12.0
     */
    public ?Closure $configureQuery = null;
}
