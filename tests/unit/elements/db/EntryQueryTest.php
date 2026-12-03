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
    public function testStatusMatchesGetStatus(?string $postDate, ?string $expiryDate, string $expected): void
    {
        $id = Entry::find()->title('Theories of life')->one()->id;
        $now = DateTimeImmutable::createFromMutable(DateTimeHelper::now());

        Db::update(Table::ENTRIES, [
            'postDate' => $postDate ? Db::prepareDateForDb($now->modify($postDate)) : null,
            'expiryDate' => $expiryDate ? Db::prepareDateForDb($now->modify($expiryDate)) : null,
        ], ['id' => $id]);

        self::assertSame($expected, Entry::find()->id($id)->status(null)->one()->getStatus(), 'getStatus()');

        foreach ([Entry::STATUS_LIVE, Entry::STATUS_PENDING, Entry::STATUS_EXPIRED] as $status) {
            $matches = $status === $expected;
            self::assertSame($matches, Entry::find()->id($id)->status($status)->exists(), "status('$status')");
            self::assertSame(!$matches, Entry::find()->id($id)->status(['not', $status])->exists(), "status(['not', '$status'])");
        }
    }

    public static function statusMatchesGetStatusDataProvider(): array
    {
        return [
            'future post date, past expiry date' => ['+1 day', '-1 day', Entry::STATUS_PENDING],
            'no post date, past expiry date' => [null, '-1 day', Entry::STATUS_PENDING],
            'no post date, no expiry date' => [null, null, Entry::STATUS_PENDING],
            'future post date, no expiry date' => ['+1 day', null, Entry::STATUS_PENDING],
            'past post date, no expiry date' => ['-2 days', null, Entry::STATUS_LIVE],
            'past post date, future expiry date' => ['-2 days', '+1 day', Entry::STATUS_LIVE],
            'past post date, past expiry date' => ['-2 days', '-1 day', Entry::STATUS_EXPIRED],
        ];
    }
}
