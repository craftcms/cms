<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\db\Table;
use craft\enums\CmsEdition;
use craft\helpers\Db;
use craft\models\UserGroup;
use craft\services\UserGroups;
use craft\test\TestCase;
use crafttests\fixtures\UserGroupsFixture;
use yii\base\Event;

/**
 * Unit tests for the User Groups service
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class UserGroupsTest extends TestCase
{
    private UserGroups $userGroups;

    private CmsEdition $originalEdition;

    public function _fixtures(): array
    {
        return [
            'user-groups' => [
                'class' => UserGroupsFixture::class,
            ],
        ];
    }

    public function testGetAllGroupsOnlyQueriesOnce(): void
    {
        $this->userGroups->reset();

        $db = Craft::$app->getDb();
        $oldCommandClass = $db->commandClass;
        $db->commandClass = RecordingCommand::class;
        RecordingCommand::startRecording();

        try {
            self::assertSame(['group1', 'group2', 'group3'], $this->_handles());
            self::assertSame(['group1', 'group2', 'group3'], $this->_handles());
        } finally {
            $db->commandClass = $oldCommandClass;
        }

        self::assertCount(1, RecordingCommand::stopRecordingStatements());
    }

    public function testGetAllGroupsReflectsChanges(): void
    {
        self::assertSame(['group1', 'group2', 'group3'], $this->_handles());

        // Event handlers should already see the change
        $handlesDuringEvent = [];
        $handler = function () use (&$handlesDuringEvent): void {
            $handlesDuringEvent[] = $this->_handles();
        };
        Event::on(UserGroups::class, UserGroups::EVENT_AFTER_SAVE_USER_GROUP, $handler);
        Event::on(UserGroups::class, UserGroups::EVENT_AFTER_DELETE_USER_GROUP, $handler);

        try {
            $group = new UserGroup(['name' => 'Group 0', 'handle' => 'group0']);
            self::assertTrue($this->userGroups->saveGroup($group));
            self::assertSame(['group0', 'group1', 'group2', 'group3'], $this->_handles());

            $group->handle = 'renamed';
            self::assertTrue($this->userGroups->saveGroup($group));
            self::assertSame(['renamed', 'group1', 'group2', 'group3'], $this->_handles());

            self::assertTrue($this->userGroups->deleteGroup($group));
            self::assertSame(['group1', 'group2', 'group3'], $this->_handles());
        } finally {
            Event::off(UserGroups::class, UserGroups::EVENT_AFTER_SAVE_USER_GROUP, $handler);
            Event::off(UserGroups::class, UserGroups::EVENT_AFTER_DELETE_USER_GROUP, $handler);
        }

        self::assertSame([
            ['group0', 'group1', 'group2', 'group3'],
            ['renamed', 'group1', 'group2', 'group3'],
            ['group1', 'group2', 'group3'],
            // The project config can process a change more than once
        ], array_values(array_unique($handlesDuringEvent, SORT_REGULAR)));
    }

    public function testReset(): void
    {
        self::assertSame(['group1', 'group2', 'group3'], $this->_handles());

        // Change a group like another process would
        Db::update(Table::USERGROUPS, ['handle' => 'changed'], ['handle' => 'group1']);
        self::assertSame(['group1', 'group2', 'group3'], $this->_handles());

        $this->userGroups->reset();
        self::assertSame(['changed', 'group2', 'group3'], $this->_handles());
    }

    protected function _before(): void
    {
        parent::_before();
        $this->originalEdition = Craft::$app->edition;
        Craft::$app->edition = CmsEdition::Pro;
        $this->userGroups = Craft::$app->getUserGroups();
    }

    protected function _after(): void
    {
        Craft::$app->edition = $this->originalEdition;
        parent::_after();
    }

    /**
     * @return string[]
     * @phpstan-impure
     */
    private function _handles(): array
    {
        return array_map(fn (UserGroup $group): ?string => $group->handle, $this->userGroups->getAllGroups());
    }
}
