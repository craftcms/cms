<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\User;
use craft\helpers\Db;
use craft\models\Structure;
use craft\test\TestCase;
use PDO;
use yii\db\Expression;

/**
 * Unit tests for the Structures service.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.9
 */
class StructuresTest extends TestCase
{
    /**
     * Elements must be placed based on the structure’s current positions, even if another request changed them after
     * the active transaction’s snapshot was created.
     */
    #[DataProvider('concurrentChangeDataProvider')]
    public function testAppendAfterConcurrentChange(bool $isExisting): void
    {
        $db = Craft::$app->getDb();
        $structuresService = Craft::$app->getStructures();

        // The other request needs to see the structure, so don’t create it within the test’s own transaction
        $db->getTransaction()?->rollBack();

        $structure = new Structure();
        self::assertTrue($structuresService->saveStructure($structure));

        try {
            // structureelements.elementId doesn’t have a foreign key, so these don’t need to exist
            [$a, $b, $c, $d] = array_map(fn (int $id): User => new User(['id' => $id]), [1001, 1002, 1003, 1004]);

            $structuresService->appendToRoot($structure->id, $a);
            $structuresService->appendToRoot($structure->id, $b);
            if ($isExisting) {
                $structuresService->appendToRoot($structure->id, $c);
            }

            $transaction = $db->beginTransaction();

            // MySQL creates the transaction’s snapshot on its first read
            self::assertCount($isExisting ? 4 : 3, $this->_positions($structure->id));

            // Meanwhile, another request adds D to A
            $otherRequest = new PDO($db->dsn, $db->username, $db->password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            foreach (['lft', 'rgt'] as $column) {
                $otherRequest->exec($db->createCommand()->update(
                    Table::STRUCTUREELEMENTS,
                    [$column => new Expression("[[$column]] + 2")],
                    ['and', ['structureId' => $structure->id], ['>=', $column, 3]],
                )->getRawSql());
            }
            $otherRequest->exec($db->createCommand()->insert(Table::STRUCTUREELEMENTS, [
                'structureId' => $structure->id,
                'elementId' => $d->id,
                'root' => $a->root,
                'lft' => 3,
                'rgt' => 4,
                'level' => 2,
            ])->getRawSql());

            $structuresService->append($structure->id, $c, $b);
            $transaction->commit();

            self::assertSame([
                '' => [1, 10, 0],
                $a->id => [2, 5, 1],
                $d->id => [3, 4, 2],
                $b->id => [6, 9, 1],
                $c->id => [7, 8, 2],
            ], $this->_positions($structure->id));
        } finally {
            $db->getTransaction()?->rollBack();
            Db::delete(Table::STRUCTURES, ['id' => $structure->id]);
        }
    }

    public static function concurrentChangeDataProvider(): array
    {
        return [
            'new element' => [false],
            'existing element' => [true],
        ];
    }

    /**
     * @return array<int|string, int[]> The `lft`, `rgt`, and `level` values, indexed by element ID
     */
    private function _positions(int $structureId): array
    {
        $rows = (new Query())
            ->select(['elementId', 'lft', 'rgt', 'level'])
            ->from(Table::STRUCTUREELEMENTS)
            ->where(['structureId' => $structureId])
            ->orderBy(['lft' => SORT_ASC])
            ->all();

        $positions = [];
        foreach ($rows as $row) {
            $positions[$row['elementId'] ?? ''] = array_map(intval(...), [$row['lft'], $row['rgt'], $row['level']]);
        }
        return $positions;
    }
}
