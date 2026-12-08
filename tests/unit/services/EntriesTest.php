<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\queue\Queue;
use craft\services\Entries;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use crafttests\fixtures\UserFixture;
use RuntimeException;
use UnitTester;

/**
 * Unit tests for the Entries service.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class EntriesTest extends TestCase
{
    protected UnitTester $tester;

    protected Entries $entries;

    protected Entry $entryA;

    protected Entry $entryB;

    protected User $userA;

    protected User $userB;

    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
            'users' => [
                'class' => UserFixture::class,
            ],
        ];
    }

    /**
     * @throws \Throwable
     */
    public function testReassignEntries(): void
    {
        $count = $this->entries->reassignEntries($this->userA->id, $this->userB->id);
        self::assertSame(1, $count);

        /** @var Entry $reassignedEntry */
        $reassignedEntry = Entry::find()->id($this->entryA->id)->one();
        self::assertSame($this->userB->id, $reassignedEntry->getAuthorId());

        // The entry that already belonged to the new author should be untouched.
        /** @var Entry $untouchedEntry */
        $untouchedEntry = Entry::find()->id($this->entryB->id)->one();
        self::assertSame($this->userB->id, $untouchedEntry->getAuthorId());
    }

    /**
     * @throws \Throwable
     */
    public function testSaveAuthorsAvoidsDeletingMissingRows(): void
    {
        $entry = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Save Authors Test',
            'authorId' => $this->userA->id,
        ]);

        $commands = $this->_captureAuthorWriteCommands(fn() => $this->tester->saveElement($entry));
        $entryId = $entry->id;
        self::assertNotNull($entryId);

        self::assertSame(['INSERT'], $commands);
        self::assertSame([
            [$this->userA->id, 1],
        ], $this->_savedAuthors($entryId));

        $entry->authorId = $this->userB->id;
        $commands = $this->_captureAuthorWriteCommands(fn() => $this->tester->saveElement($entry));

        self::assertSame(['DELETE', 'INSERT'], $commands);
        self::assertSame([
            [$this->userB->id, 1],
        ], $this->_savedAuthors($entryId));

        $section = $entry->getSection();
        self::assertNotNull($section);
        $oldMinAuthors = $section->minAuthors;
        $section->minAuthors = 0;
        $authorlessEntry = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Save Without Authors Test',
            'authorIds' => [],
        ]);

        try {
            $commands = $this->_captureAuthorWriteCommands(fn() => $this->tester->saveElement($authorlessEntry));
        } finally {
            $section->minAuthors = $oldMinAuthors;
        }
        $authorlessEntryId = $authorlessEntry->id;
        self::assertNotNull($authorlessEntryId);

        self::assertSame([], $commands);
        self::assertSame([], $this->_savedAuthors($authorlessEntryId));
    }

    /**
     * @throws \Throwable
     */
    public function testRevisionsRecordOnlyChangedEntryAttributes(): void
    {
        $revisionAttributes = fn(Entry $entry): array => (new Query())
            ->select(['c.attribute'])
            ->from(['c' => Table::CHANGEDATTRIBUTES])
            ->innerJoin(['e' => Table::ELEMENTS], '[[e.id]] = [[c.elementId]]')
            ->where(['e.canonicalId' => $entry->id])
            ->andWhere(['not', ['e.revisionId' => null]])
            ->column();

        $entry = new Entry([
            'sectionId' => 1004,
            'typeId' => 1004,
            'title' => 'Revision Changes Test',
            'authorId' => $this->userA->id,
        ]);
        $this->tester->saveElement($entry);

        // A new record’s columns, such as `id`, `sectionId` and `status`, are all dirty, but nobody changed them
        self::assertSame([], $revisionAttributes($entry));

        // Revisions are only created when the entry’s `dateUpdated` second has changed
        sleep(1);

        // Moving the post date into the future also changes the stored status, which isn’t an attribute
        $entry = Entry::find()->id($entry->id)->status(null)->one();
        $entry->postDate = (new \DateTime())->modify('+1 week');
        $this->tester->saveElement($entry);

        self::assertSame(['postDate'], $revisionAttributes($entry));
    }

    /**
     * @throws \Throwable
     */
    public function testChangedAuthorsAreOnlyRecordedOnTheSaveThatChangesThem(): void
    {
        /** @var Entry $entry */
        $entry = Entry::find()->id($this->entryA->id)->one();
        $authorsChanged = fn() => (new Query())
            ->from(Table::CHANGEDATTRIBUTES)
            ->where(['elementId' => $entry->id, 'attribute' => 'authorIds'])
            ->exists();

        $entry->setAuthorIds([$this->userB->id]);
        $this->tester->saveElement($entry);
        self::assertTrue($authorsChanged());

        Craft::$app->getDb()->createCommand()
            ->delete(Table::CHANGEDATTRIBUTES, ['elementId' => $entry->id])
            ->execute();
        $this->tester->saveElement($entry);
        self::assertFalse($authorsChanged());

        $entry->setAuthorIds([$this->userA->id]);
        $this->tester->saveElement($entry);
        self::assertTrue($authorsChanged());
    }

    /**
     * @throws \Throwable
     */
    public function testMoveEntryOutOfStructureUpdatesChildUris(): void
    {
        $entryType = $this->entries->getEntryTypeById(1000);
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $structureSection = $this->_makeSection('moveStructure', Section::TYPE_STRUCTURE, $entryType, $siteId, "{parent.uri ?? 'pages'}/{slug}");
        $channel = $this->_makeSection('moveChannel', Section::TYPE_CHANNEL, $entryType, $siteId);

        try {
            $parent = new Entry([
                'sectionId' => $structureSection->id,
                'typeId' => $entryType->id,
                'title' => 'Parent',
                'slug' => 'parent',
            ]);
            $this->tester->saveElement($parent);

            $child = new Entry([
                'sectionId' => $structureSection->id,
                'typeId' => $entryType->id,
                'title' => 'Child',
                'slug' => 'child',
            ]);
            $child->setParentId($parent->id);
            $this->tester->saveElement($child);

            $childUri = fn() => (new Query())
                ->select('uri')
                ->from(Table::ELEMENTS_SITES)
                ->where(['elementId' => $child->id, 'siteId' => $siteId])
                ->scalar();

            $this->_runQueue();
            self::assertSame('pages/parent/child', $childUri());

            $this->entries->moveEntryToSection(Entry::find()->id($parent->id)->one(), $channel);
            $this->_runQueue();

            /** @var Entry $movedChild */
            $movedChild = Entry::find()->id($child->id)->one();
            self::assertSame(1, $movedChild->level);
            self::assertSame('pages/child', $childUri());
        } finally {
            $this->entries->deleteSection($structureSection);
            $this->entries->deleteSection($channel);
        }
    }

    private function _runQueue(): void
    {
        /** @var Queue $queue */
        $queue = Craft::$app->getQueue();
        $queue->run();
    }

    private function _makeSection(string $handle, string $type, EntryType $entryType, int $siteId, ?string $uriFormat = null): Section
    {
        $section = new Section([
            'name' => $handle,
            'handle' => $handle,
            'type' => $type,
        ]);
        $section->setEntryTypes([$entryType]);
        $section->setSiteSettings([
            new Section_SiteSettings([
                'siteId' => $siteId,
                'hasUrls' => $uriFormat !== null,
                'uriFormat' => $uriFormat,
            ]),
        ]);

        if (!$this->entries->saveSection($section)) {
            throw new RuntimeException("Could not save section \"$handle\".");
        }

        return $section;
    }

    /**
     * @param callable(): mixed $callback
     * @return string[]
     */
    private function _captureAuthorWriteCommands(callable $callback): array
    {
        $db = Craft::$app->getDb();
        $oldCommandClass = $db->commandClass;
        $db->commandClass = RecordingCommand::class;
        RecordingCommand::startRecording();

        try {
            $callback();
        } finally {
            $db->commandClass = $oldCommandClass;
        }

        $commands = [];

        foreach (RecordingCommand::stopRecording() as $sql) {
            $sql = ltrim($sql);
            if (
                str_contains($sql, 'entries_authors') &&
                preg_match('/^(DELETE|INSERT)\b/i', $sql, $matches)
            ) {
                $commands[] = strtoupper($matches[1]);
            }
        }

        return $commands;
    }

    /**
     * @return int[][]
     */
    private function _savedAuthors(int $entryId): array
    {
        $rows = (new Query())
            ->select(['authorId', 'sortOrder'])
            ->from(Table::ENTRIES_AUTHORS)
            ->where(['entryId' => $entryId])
            ->orderBy(['sortOrder' => SORT_ASC])
            ->all();

        return array_map(
            fn(array $row) => [(int)$row['authorId'], (int)$row['sortOrder']],
            $rows,
        );
    }

    /**
     * @inheritdoc
     */
    protected function _before(): void
    {
        parent::_before();

        $this->entries = Craft::$app->getEntries();

        $this->userA = User::find()->username('user2')->one();
        $this->userB = User::find()->username('user3')->one();

        $this->entryA = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Reassign Entries Test A',
            'authorId' => $this->userA->id,
        ]);
        $this->tester->saveElement($this->entryA);

        $this->entryB = new Entry([
            'sectionId' => 1000,
            'typeId' => 1000,
            'title' => 'Reassign Entries Test B',
            'authorId' => $this->userB->id,
        ]);
        $this->tester->saveElement($this->entryB);
    }

    /**
     * @inheritdoc
     */
    protected function _after(): void
    {
        $this->tester->deleteElement($this->entryA);
        $this->tester->deleteElement($this->entryB);

        parent::_after();
    }
}
