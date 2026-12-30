<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\db;

use creocoder\nestedsets\NestedSetsQueryBehavior;
use yii\db\ActiveRecord as YiiActiveRecord;

/**
 * @template T of YiiActiveRecord|array = YiiActiveRecord|array<array-key, mixed>
 * @extends ActiveQuery<T>
 *
 * @mixin NestedSetsQueryBehavior
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class StructuredElementQuery extends ActiveQuery
{
    public function behaviors(): array
    {
        return [
            NestedSetsQueryBehavior::class,
        ];
    }
}
