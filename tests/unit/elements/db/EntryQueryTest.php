<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements\db;

use craft\db\Table;
use craft\elements\Entry;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\models\UserGroup;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use DateTimeImmutable;

/**
 * Unit tests for entry queries.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 4.0.0
 */
class EntryQueryTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ];
    }

    /**
     * @return void
     */
    public function testAuthorIds(): void
    {
        $query = Entry::find();

        $query->authorId(1);
        $this->assertSame(1, $query->authorId);

        $query->authorId(['and', 1, 2, 3]);
        $this->assertSame(['and', 1, 2, 3], $query->authorId);
    }

    /**
     * @return void
     */
    public function testAuthorGroup(): void
    {
        $query = Entry::find();

        $group1 = new UserGroup(['id' => 1, 'handle' => 'foo']);
        $group2 = new UserGroup(['id' => 2, 'handle' => 'bar']);
        $group3 = new UserGroup(['id' => 3, 'handle' => 'baz']);

        $query->authorGroup($group1);
        self::assertSame([1], $query->authorGroupId);

        $query->authorGroup([$group1, $group2, $group3]);
        self::assertSame([1, 2, 3], $query->authorGroupId);
    }

    /**
     * @dataProvider statusMatchesGetStatusDataProvider
     */
    public function testStatusMatchesGetStatus(?string $postDate): void
    {
        $id = Entry::find()->title('Theories of life')->one()->id;
        $now = DateTimeImmutable::createFromMutable(DateTimeHelper::now());

        Db::update(Table::ENTRIES, [
            'postDate' => $postDate ? Db::prepareDateForDb($now->modify($postDate)) : null,
            'expiryDate' => Db::prepareDateForDb($now->modify('-1 day')),
        ], ['id' => $id]);

        $statuses = array_values(array_filter(
            [Entry::STATUS_LIVE, Entry::STATUS_PENDING, Entry::STATUS_EXPIRED],
            fn(string $status) => Entry::find()->id($id)->status($status)->exists(),
        ));

        self::assertSame(Entry::STATUS_PENDING, Entry::find()->id($id)->status(null)->one()->getStatus());
        self::assertSame([Entry::STATUS_PENDING], $statuses);
    }

    public static function statusMatchesGetStatusDataProvider(): array
    {
        return [
            'future post date' => ['+1 day'],
            'no post date' => [null],
        ];
    }
}
