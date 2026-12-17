<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements\db;

use Craft;
use craft\elements\Entry;
use craft\models\UserGroup;
use craft\test\TestCase;

/**
 * Unit tests for entry queries.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 4.0.0
 */
class EntryQueryTest extends TestCase
{
    public function testAuthorIds(): void
    {
        $query = Entry::find();

        $query->authorId(1);
        $this->assertSame(1, $query->authorId);

        $query->authorId(['and', 1, 2, 3]);
        $this->assertSame(['and', 1, 2, 3], $query->authorId);
    }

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
     * @see https://github.com/craftcms/cms/issues/21742
     */
    public function testNullLanguageIsIgnored(): void
    {
        $query = Entry::find()->siteId(2);

        Craft::configure($query, ['language' => null]);
        self::assertSame(2, $query->siteId);
    }
}
