<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\records;

use Craft;
use craft\db\ActiveRecord;
use craft\db\StructuredElementQuery;
use craft\db\Table;
use creocoder\nestedsets\NestedSetsBehavior;
use yii\db\ActiveQueryInterface;

/**
 * Class StructureElement record.
 *
 * @property int $id ID
 * @property int $structureId Structure ID
 * @property int $elementId Element ID
 * @property int $root Root
 * @property int $lft Lft
 * @property int $rgt Rgt
 * @property int $level Level
 * @property Structure $structure Structure
 * @property Element $element Element
 * @mixin NestedSetsBehavior
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 3.0.0
 */
class StructureElement extends ActiveRecord
{
    public function rules(): array
    {
        return [
            [['root', 'lft', 'rgt'], 'number', 'min' => 0, 'max' => 4294967295, 'integerOnly' => true],
            [['level'], 'number', 'min' => 0, 'max' => 65535, 'integerOnly' => true],
            [['structureId'], 'unique', 'targetAttribute' => ['structureId', 'elementId']],
        ];
    }

    public static function tableName(): string
    {
        return Table::STRUCTUREELEMENTS;
    }

    /**
     * @return StructuredElementQuery<static>
     */
    public static function find(): StructuredElementQuery
    {
        return Craft::createObject(StructuredElementQuery::class, [static::class]);
    }

    /**
     * Returns the structure element’s structure.
     *
     * @return ActiveQueryInterface The relational query object.
     */
    public function getStructure(): ActiveQueryInterface
    {
        return $this->hasOne(Structure::class, ['id' => 'structureId']);
    }

    /**
     * Returns the structure element’s element.
     *
     * @return ActiveQueryInterface The relational query object.
     */
    public function getElement(): ActiveQueryInterface
    {
        return $this->hasOne(Element::class, ['id' => 'elementId']);
    }


    public function behaviors(): array
    {
        $behaviors = parent::behaviors();
        $behaviors['tree'] = [
            'class' => NestedSetsBehavior::class,
            'treeAttribute' => 'root',
            'leftAttribute' => 'lft',
            'rightAttribute' => 'rgt',
            'depthAttribute' => 'level',
        ];
        return $behaviors;
    }

    /**
     * Reloads the record with a locking read, so its position is current even if another transaction has changed the
     * structure since the active transaction’s snapshot was created.
     *
     * The nested sets behavior calls this for the target element before calculating the new positions.
     */
    public function refresh(): bool
    {
        $record = Craft::$app->getDb()->usePrimary(function (): ?static {
            $command = static::find()->where($this->getPrimaryKey(true))->createCommand();
            return static::findBySql("{$command->getSql()} FOR UPDATE", $command->params)->noCache()->one();
        });

        return $this->refreshInternal($record);
    }

    public function transactions(): array
    {
        return [
            self::SCENARIO_DEFAULT => self::OP_ALL,
        ];
    }
}
