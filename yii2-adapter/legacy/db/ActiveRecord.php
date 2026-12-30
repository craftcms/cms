<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\db;

use Craft;
use craft\base\RejectsUnsafeConfigKeys;
use craft\events\DefineBehaviorsEvent;
use craft\helpers\DateTimeHelper;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Str;
use DateTime;
use yii\db\ActiveRecord as YiiActiveRecord;
use yii\db\ExpressionInterface;

/**
 * Active Record base class.
 *
 * @property DateTime|string|null $dateCreated Date created
 * @property DateTime|string|null $dateUpdated Date updated
 * @property string $uid UUID
 * @method static ActiveQuery<static> findBySql(string $sql, array $params) See [[\yii\db\ActiveRecord::findBySql()]] for more info.
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
abstract class ActiveRecord extends YiiActiveRecord
{
    use RejectsUnsafeConfigKeys;

    /**
     * @event DefineBehaviorsEvent The event that is triggered when defining the class behaviors
     * @see behaviors()
     * @since 3.4.0
     */
    public const EVENT_DEFINE_BEHAVIORS = 'defineBehaviors';

    /**
     * @return ActiveQuery<static> the newly created [[ActiveQuery]] instance.
     */
    public static function find(): ActiveQuery
    {
        return Craft::createObject(ActiveQuery::class, [static::class]);
    }

    /**
     * @template T of YiiActiveRecord
     *
     * @param class-string<T> $class the class name of the related record.
     * @return ActiveQuery<T> the relational query object.
     */
    public function hasMany($class, $link)
    {
        /** @var ActiveQuery<T> $query */
        $query = parent::hasMany($class, $link);
        return $query;
    }

    /**
     * @template T of YiiActiveRecord
     *
     * @param class-string<T> $class the class name of the related record.
     * @return ActiveQuery<T> the relational query object.
     */
    public function hasOne($class, $link)
    {
        /** @var ActiveQuery<T> $query */
        $query = parent::hasOne($class, $link);
        return $query;
    }

    /**
     * @since 3.4.0
     */
    public function __set($name, $value): void
    {
        $this->ensureConfigKeyIsSafe($name);

        if ($this->hasAttribute($name)) {
            $value = $this->_prepareValue($name, $value);
        }
        parent::__set($name, $value);
    }

    /**
     * @since 3.4.0
     */
    public function behaviors(): array
    {
        // Fire a 'defineBehaviors' event
        if ($this->hasEventHandlers(self::EVENT_DEFINE_BEHAVIORS)) {
            $event = new DefineBehaviorsEvent();
            $this->trigger(self::EVENT_DEFINE_BEHAVIORS, $event);
            return $event->behaviors;
        }

        return [];
    }

    /**
     * @since 3.4.0
     */
    public function setAttribute($name, $value): void
    {
        $value = $this->_prepareValue($name, $value);
        parent::setAttribute($name, $value);
    }

    public function beforeSave($insert): bool
    {
        $this->prepareForDb();
        return parent::beforeSave($insert);
    }

    /**
     * Sets the `dateCreated`, `dateUpdated`, and `uid` attributes on the record.
     *
     * @since 3.1.0
     */
    protected function prepareForDb(): void
    {
        $now = Query::prepareDateForDb(DateTimeHelper::now());

        if ($this->getIsNewRecord()) {
            if ($this->hasAttribute('dateCreated') && !isset($this->dateCreated)) {
                $this->dateCreated = $now;
            }

            if ($this->hasAttribute('dateUpdated') && !isset($this->dateUpdated)) {
                $this->dateUpdated = $now;
            }

            if ($this->hasAttribute('uid') && !isset($this->uid)) {
                $this->uid = Str::uuid()->toString();
            }

            // Unset any empty primary key values
            foreach (static::primaryKey() as $key) {
                if ($this->hasAttribute($key) && empty($this->{$key})) {
                    unset($this->{$key});
                }
            }
        } elseif (
            !empty($this->getDirtyAttributes()) &&
            $this->hasAttribute('dateUpdated')
        ) {
            if (!$this->isAttributeChanged('dateUpdated')) {
                $this->dateUpdated = $now;
            } else {
                $this->markAttributeDirty('dateUpdated');
            }
        }
    }

    /**
     * Prepares a value to be saved to the database.
     *
     * @param string $name The attribute name
     * @param mixed $value The attribute value
     * @return mixed The prepared value
     * @since 3.4.0
     */
    private function _prepareValue(string $name, mixed $value): mixed
    {
        if ($value instanceof ExpressionInterface) {
            return $value;
        }

        $columnType = static::getTableSchema()->getColumn($name)->dbType ?? null;
        return Query::prepareValueForDb($value, $columnType);
    }
}
