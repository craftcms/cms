<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\services;

use Codeception\Attribute\DataProvider;
use Codeception\Test\Unit;
use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\elements\User;
use craft\fields\Matrix;
use craft\fields\PlainText;
use craft\helpers\ArrayHelper;
use craft\helpers\Db;
use craft\records\User as UserRecord;
use craft\services\Gc;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use crafttests\fixtures\EntryTypeFixture;
use crafttests\fixtures\EntryWithMatrixFixture;
use crafttests\fixtures\SectionsFixture;
use crafttests\fixtures\SessionsFixture;
use crafttests\fixtures\UserFixture;
use crafttests\fixtures\VolumesFixture;
use DateInterval;
use DateTime;
use DateTimeZone;
use Exception;
use yii\base\InvalidArgumentException;

/**
 * Unit tests for the garbage collector service.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.2
 */
class GcTest extends TestCase
{
    protected Gc $gc;

    public function _fixtures(): array
    {
        return [
            'sessions' => [
                'class' => SessionsFixture::class,
            ],
            'entry-types' => [
                'class' => EntryTypeFixture::class,
            ],
            'entries' => [
                'class' => EntryFixture::class,
            ],
            'entries-with-matrix' => [
                'class' => EntryWithMatrixFixture::class,
            ],
            'users' => [
                'class' => UserFixture::class,
            ],
            'sections' => [
                'class' => SectionsFixture::class,
            ],
            'volumes' => [
                'class' => VolumesFixture::class,
            ],
        ];
    }

    public function testRunForDeletedEntriesWithDefaultDuration(): void
    {
        $this->_doEntryTest(1, [
            'Deleted 40 days ago',
        ]);
    }

    public function testRunForDeletedEntriesWithCustomDuration(): void
    {
        // 5 Days
        Craft::$app->getConfig()->getGeneral()->softDeleteDuration = 432000;

        $this->_doEntryTest(2, [
            'Deleted 40 days ago',
            'Deleted 25 days ago',
        ]);
    }

    public function testRunDeleteAllTrashed(): void
    {
        $this->gc->deleteAllTrashed = true;

        $this->_doEntryTest(3, [
            'Deleted 40 days ago',
            'Deleted 25 days ago',
            'Deleted today',
        ]);
    }

    #[DataProvider('gcDataProvider')]
    public function testGc(int $remainingCount, string $leftoverId, string $table, array $ids): void
    {
        $this->gc->run(true);

        $items = (new Query())
            ->from([$table])
            ->where(['id' => $ids])
            ->all();

        self::assertCount($remainingCount, $items);
        self::assertSame((string)ArrayHelper::firstValue($items)['id'], $leftoverId);
    }

    public function testRunForExpiringUsers(): void
    {
        // 2 days
        Craft::$app->getConfig()->getGeneral()->purgePendingUsersDuration = 60 * 60 * 24 * 2;

        $count = User::find()
            ->username(['user1', 'user2', 'user3', 'user4'])
            ->status(null)
            ->count();

        // Make sure all 4 users are in there
        self::assertEquals(4, $count);

        // Create them with 3 days
        $this->_createExpiringPendingUsers();

        $this->gc->run(true);

        $count = User::find()
            ->username(['user1', 'user2', 'user3', 'user4'])
            ->status(null)
            ->count();

        // Should only be 2 users now
        self::assertEquals(2, $count);
    }

    public function testRunDeletesStaleOAuthData(): void
    {
        $userId = (int)(new Query())->select('id')->from(Table::USERS)->scalar();
        $date = fn (string $time): ?string => Db::prepareDateForDb(new DateTime($time));

        // id => [provider, revoked, created, last authorized]
        $clients = [
            'active' => [null, false, '3 days ago', '2 days ago'],
            'authorized' => [null, false, '3 days ago', '2 days ago'],
            'authorized-same-second' => [null, false, '2 days ago', '2 days ago'],
            'new' => [null, false, '1 hour ago', null],
            'unauthorized' => [null, false, '2 days ago', null],
            'revoked' => [null, true, '3 days ago', '2 days ago'],
            'revoked-live' => [null, true, '3 days ago', '2 days ago'],
            'personal' => ['craft', false, '2 days ago', '2 days ago'],
        ];
        foreach ($clients as $id => [$provider, $revoked, $created, $updated]) {
            Db::insert(Table::OAUTH_CLIENTS, [
                'id' => $id,
                'name' => $id,
                'provider' => $provider,
                'redirect_uris' => '[]',
                'grant_types' => '[]',
                'revoked' => $revoked,
                'created_at' => $date($created),
                'updated_at' => $updated ? $date($updated) : null,
            ]);
        }

        // id => [client, revoked, expires]
        $authCodes = [
            'code-expired' => ['active', false, '1 minute ago'],
            'code-revoked' => ['active', true, '+5 minutes'],
            'code-live' => ['active', false, '+5 minutes'],
        ];
        foreach ($authCodes as $id => [$client, $revoked, $expires]) {
            Db::insert(Table::OAUTH_AUTH_CODES, [
                'id' => $id,
                'user_id' => $userId,
                'client_id' => $client,
                'revoked' => $revoked,
                'expires_at' => $date($expires),
            ]);
        }

        // id => [client, revoked, expires, refresh token: [revoked, expires]]
        $accessTokens = [
            'access-expired' => ['active', false, '1 hour ago', null],
            'access-expired-refreshable' => ['active', false, '1 hour ago', [false, '+29 days']],
            'access-expired-refresh-expired' => ['active', false, '31 days ago', [false, '1 day ago']],
            'access-rotated' => ['active', true, '+30 minutes', [true, '+29 days']],
            'access-live' => ['active', false, '+30 minutes', null],
            'access-revoked-client' => ['revoked-live', false, '+30 minutes', null],
        ];
        foreach ($accessTokens as $id => [$client, $revoked, $expires, $refresh]) {
            Db::insert(Table::OAUTH_ACCESS_TOKENS, [
                'id' => $id,
                'user_id' => $userId,
                'client_id' => $client,
                'revoked' => $revoked,
                'created_at' => $date('2 days ago'),
                'updated_at' => $date('2 days ago'),
                'expires_at' => $date($expires),
            ]);
            if ($refresh) {
                Db::insert(Table::OAUTH_REFRESH_TOKENS, [
                    'id' => "$id-refresh",
                    'access_token_id' => $id,
                    'revoked' => $refresh[0],
                    'expires_at' => $date($refresh[1]),
                ]);
            }
        }

        $this->gc->run(true);

        // PostgreSQL pads fixed-length IDs with spaces
        $remaining = fn (string $table, array $ids): array => array_map(rtrim(...), (new Query())->select('id')->from($table)->where(['id' => $ids])->orderBy('id')->column());

        self::assertSame(['code-live'], $remaining(Table::OAUTH_AUTH_CODES, array_keys($authCodes)));
        self::assertSame(
            ['access-expired-refreshable', 'access-live', 'access-revoked-client'],
            $remaining(Table::OAUTH_ACCESS_TOKENS, array_keys($accessTokens)),
        );
        self::assertSame(
            ['access-expired-refreshable-refresh'],
            $remaining(Table::OAUTH_REFRESH_TOKENS, array_map(fn ($id): string => "$id-refresh", array_keys($accessTokens))),
        );
        self::assertSame(
            ['active', 'authorized', 'authorized-same-second', 'new', 'personal', 'revoked-live'],
            $remaining(Table::OAUTH_CLIENTS, array_keys($clients)),
        );
    }

    /**
     * Deleting orphaned FK rows must apply the foreign key actions of the tables that reference them.
     *
     * @see https://github.com/craftcms/cms/issues/20885
     */
    public function testDeletingOrphanedFkRowsAppliesForeignKeyActions(): void
    {
        $db = Craft::$app->getDb();
        Db::insert(Table::DRAFTS, ['name' => 'Orphaned draft']);
        $draftId = (int)$db->getLastInsertID(Table::DRAFTS);
        Db::insert(Table::ELEMENTS, ['type' => self::class, 'draftId' => $draftId]);
        $draftElementId = (int)$db->getLastInsertID(Table::ELEMENTS);
        Db::insert(Table::ELEMENTS, ['type' => self::class, 'canonicalId' => $draftElementId]);
        $derivativeElementId = (int)$db->getLastInsertID(Table::ELEMENTS);

        // orphan the draft element
        $db->createCommand()->checkIntegrity(false)->execute();
        Db::delete(Table::DRAFTS, ['id' => $draftId]);
        $db->createCommand()->checkIntegrity(true)->execute();

        $this->gc->run(true);

        self::assertFalse((new Query())->from(Table::ELEMENTS)->where(['id' => $draftElementId])->exists());
        self::assertNull((new Query())
            ->select('canonicalId')
            ->from(Table::ELEMENTS)
            ->where(['id' => $derivativeElementId])
            ->scalar());
    }

    public function testHardDeletesOnlyTrashedStructuresWithoutRevisions(): void
    {
        $db = Craft::$app->getDb();
        Db::insert(Table::ELEMENTS, ['type' => self::class]);
        $revisedElementId = (int)$db->getLastInsertID(Table::ELEMENTS);
        Db::insert(Table::ELEMENTS, ['type' => self::class]);
        $unrevisedElementId = (int)$db->getLastInsertID(Table::ELEMENTS);
        Db::insert(Table::REVISIONS, ['canonicalId' => $revisedElementId, 'num' => 1]);
        $revisionId = (int)$db->getLastInsertID(Table::REVISIONS);
        Db::insert(Table::ELEMENTS, ['type' => self::class, 'canonicalId' => $revisedElementId, 'revisionId' => $revisionId]);

        $createStructure = function (int ...$elementIds) use ($db): int {
            Db::insert(Table::STRUCTURES, ['dateDeleted' => Db::prepareDateForDb(new DateTime('-40 days'))]);
            $structureId = (int)$db->getLastInsertID(Table::STRUCTURES);

            foreach ([null, ...$elementIds] as $elementId) {
                Db::insert(Table::STRUCTUREELEMENTS, [
                    'structureId' => $structureId,
                    'elementId' => $elementId,
                    'lft' => 0,
                    'rgt' => 0,
                    'level' => 0,
                ]);
            }

            return $structureId;
        };

        $empty = $createStructure();
        $unrevised = $createStructure($unrevisedElementId);
        $mixed = $createStructure($revisedElementId, $unrevisedElementId);
        $revised = $createStructure($revisedElementId);

        $this->gc->run(true);

        $remaining = (new Query())
            ->select('id')
            ->from(Table::STRUCTURES)
            ->where(['id' => [$empty, $unrevised, $mixed, $revised]])
            ->column();

        self::assertEqualsCanonicalizing([$mixed, $revised], array_map(intval(...), $remaining));
    }

    public function testHardDeletesTrashedSectionEntriesWithRevisions(): void
    {
        $elementsService = Craft::$app->getElements();
        $revisionsService = Craft::$app->getRevisions();

        $sectionEntry = Entry::find()->title('Theories of life')->one();
        $revisionId = $revisionsService->createRevision($sectionEntry, force: true);

        $owner = Entry::find()->title('Matrix with relational field')->one();
        $revisionsService->createRevision($owner, force: true);
        $nestedEntry = Entry::find()->ownerId($owner->id)->status(null)->one();

        foreach ([$sectionEntry, $nestedEntry] as $entry) {
            self::assertTrue($elementsService->deleteElement($entry));
        }

        Db::update(Table::ELEMENTS, [
            'dateDeleted' => Db::prepareDateForDb(new DateTime('40 days ago')),
        ], ['id' => [$sectionEntry->id, $nestedEntry->id]]);

        $this->gc->hardDeleteElements();

        $exists = fn (int $id) => (new Query())->from(Table::ELEMENTS)->where(['id' => $id])->exists();
        self::assertFalse($exists($sectionEntry->id));
        self::assertFalse($exists($revisionId));
        self::assertTrue($exists($nestedEntry->id));
    }

    /**
     * Nested entries are orphaned once their field is changed to a type that can't own them, but not when the
     * field's type class is missing, such as when its plugin is uninstalled.
     *
     * @see https://github.com/craftcms/cms/issues/4736
     */
    #[DataProvider('nestedEntriesFieldTypeDataProvider')]
    public function testDeletesNestedEntriesOfFieldsThatCanNoLongerOwnThem(string $fieldType, bool $expectDeleted): void
    {
        $owner = Entry::find()->title('Matrix with relational field')->one();
        $nestedEntryIds = Entry::find()->ownerId($owner->id)->status(null)->ids();
        self::assertNotEmpty($nestedEntryIds);
        $fieldId = Entry::find()->id($nestedEntryIds[0])->status(null)->one()->fieldId;

        Db::update(Table::FIELDS, ['type' => $fieldType], ['id' => $fieldId]);

        $this->gc->run(true);

        $remaining = (new Query())->from(Table::ELEMENTS)->where(['id' => $nestedEntryIds])->count();
        self::assertSame($expectDeleted ? 0 : count($nestedEntryIds), (int)$remaining);
        self::assertTrue((new Query())->from(Table::ELEMENTS)->where(['id' => $owner->id])->exists());
    }

    public static function nestedEntriesFieldTypeDataProvider(): array
    {
        return [
            'changed to Plain Text' => [PlainText::class, true],
            'still Matrix' => [Matrix::class, false],
            'missing field type' => ['some\\uninstalled\\plugin\\Field', false],
        ];
    }

    /**
     * @todo Other GC tables
     */
    public static function gcDataProvider(): array
    {
        return [
            [1, '1005', Table::SESSIONS, ['1003', '1004', '1005']],
            [1, '1000', Table::SECTIONS, ['1000', '1001', '1002']],
            [1, '1000', Table::ENTRYTYPES, ['1000', '1001', '1002']],
            [1, '1000', Table::VOLUMES, ['1000', '1001', '1002']],
        ];
    }

    protected function _before(): void
    {
        parent::_before();

        $this->gc = Craft::$app->getGc();
    }

    /**
     * Helper method to check entries are removed. You can pass $expectedRemove
     * to indicate how many entries should be deleted and a $notAllowedTitles to
     * indicate what titles are not allowed to be present.
     * @param string[] $notAllowedTitles
     */
    private function _doEntryTest(int $expectedRemoval, array $notAllowedTitles = []): void
    {
        $totalEntries = Entry::find()->trashed()->count();
        $this->gc->run(true);
        /** @var Entry[] $entries */
        $entries = Entry::find()
            ->trashed()
            ->asArray()
            ->all();

        self::assertCount($totalEntries - $expectedRemoval, $entries);

        // Check any non allowed titles. Fail if an entry exists with a title that isn't allowed.
        foreach ($notAllowedTitles as $notAllowedTitle) {
            $doesEntryExistWithThisTitle = ArrayHelper::where($entries, 'title', $notAllowedTitle);
            if ($doesEntryExistWithThisTitle !== []) {
                self::fail("Entries were deleted but an entry with title ($notAllowedTitle) still exists");
            }
        }
    }

    /**
     * @throws Exception
     */
    private function _createExpiringPendingUsers(): void
    {
        $date = (new DateTime('now', new DateTimeZone('UTC')))->sub(new DateInterval('P3D'))->format('Y-m-d H:i:s');

        /** @var UserRecord[] $userRecords */
        $userRecords = UserRecord::find()
            ->where(['username' => ['user1', 'user2']])
            ->all();

        foreach ($userRecords as $userRecord) {
            $userRecord->verificationCodeIssuedDate = $date;
            $userRecord->pending = true;

            if (!$userRecord->save()) {
                throw new InvalidArgumentException('Unable to update user');
            }
        }
    }
}
