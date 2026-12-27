<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\db;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\records\Session;
use craft\test\TestCase;
use UnitTester;

/**
 * Unit tests for Query
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.7
 */
class QueryTest extends TestCase
{
    protected UnitTester $tester;

    /**
     * @param array<string, mixed> $queryParams
     */
    #[DataProvider('offsetExistsDataProvider')]
    public function testOffsetExists(bool $expected, int $n, array $queryParams = []): void
    {
        $query = $this->createQuery($queryParams);

        self::assertSame($expected, isset($query[$n]));
        self::assertSame($queryParams['offset'] ?? null, $query->offset);
        self::assertSame($queryParams['limit'] ?? null, $query->limit);
    }

    public static function offsetExistsDataProvider(): array
    {
        return [
            'first row' => [true, 0],
            'last row' => [true, 2],
            'past the last row' => [false, 3],
            'out of range' => [false, 999],
            'negative' => [false, -1],
            'last row with offset' => [true, 1, ['offset' => 1]],
            'past the last row with offset' => [false, 2, ['offset' => 1]],
            'last row with limit' => [true, 1, ['limit' => 2]],
            'past the limit' => [false, 2, ['limit' => 2]],
            'last row with offset and limit' => [true, 0, ['offset' => 2, 'limit' => 1]],
            'past the limit with offset' => [false, 1, ['offset' => 1, 'limit' => 1]],
        ];
    }

    public function testOffsetGetOutOfRange(): void
    {
        $query = $this->createQuery();

        self::assertNotNull($query[0] ?? null);
        self::assertNull($query[999] ?? null);
    }

    protected function _after(): void
    {
        Craft::$app->getDb()->createCommand()
            ->truncateTable(Table::SESSIONS)
            ->execute();

        parent::_after();
    }

    /**
     * @return Query<array-key, array<string, mixed>>
     */
    private function createQuery(array $queryParams = []): Query
    {
        $this->tester->haveMultiple(Session::class, 3);

        $query = (new Query())->from(Table::SESSIONS);
        foreach ($queryParams as $key => $value) {
            $query->$key = $value;
        }

        return $query;
    }
}
