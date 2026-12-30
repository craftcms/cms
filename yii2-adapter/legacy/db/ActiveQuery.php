<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\db;

use craft\base\RejectsUnsafeConfigKeys;
use Illuminate\Support\Collection;
use yii\db\ActiveQuery as YiiActiveQuery;
use yii\db\ActiveRecord as YiiActiveRecord;
use yii\db\Connection as YiiConnection;

/**
 * Active Query class.
 *
 * @template T of YiiActiveRecord|array = YiiActiveRecord|array<array-key, mixed>
 * @extends YiiActiveQuery<T>
 *
 * @property-read string $alias The table alias for [[modelClass]].
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.5.13
 */
class ActiveQuery extends YiiActiveQuery
{
    use RejectsUnsafeConfigKeys;

    public function __set($name, $value): void
    {
        $this->ensureConfigKeyIsSafe($name);

        parent::__set($name, $value);
    }

    /**
     * Executes the query and returns all results as a collection.
     *
     * @param YiiConnection|null $db The database connection used to generate the SQL statement.
     * If null, the DB connection returned by [[modelClass]] will be used.
     * @return Collection<array-key,T> A collection of the resulting records.
     * @since 4.3.0
     */
    public function collect(?YiiConnection $db = null): Collection
    {
        return Collection::make($this->all($db));
    }

    /**
     * Returns the table alias for [[modelClass]].
     */
    public function getAlias(): string
    {
        [, $alias] = $this->getTableNameAndAlias();
        return $alias;
    }
}
