<?php

namespace crafttests\unit\mcp;

use Craft;
use craft\base\ElementInterface;
use craft\elements\Entry;
use craft\elements\User;
use craft\mcp\ElementLifecycle;
use craft\mcp\elements\adapters\EntryAdapter;
use craft\mcp\elements\BaseElementAdapter;
use craft\mcp\serializers\ElementSerializer;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;
use Mcp\Server\Exception\ToolCallException;

class EntryAdapterTest extends TestCase
{
    public function _fixtures(): array
    {
        return ['entries' => ['class' => EntryFixture::class]];
    }

    public function testCreateAndUpdateAcceptDateStrings(): void
    {
        $adapter = $this->adapter();
        $admin = User::find()->admin()->one();

        $result = $adapter->create([
            'sectionId' => 1011,
            'title' => 'MCP dates',
            'postDate' => '2026-01-15T10:00:00+02:00',
            'expiryDate' => '2027-01-15T00:00:00Z',
        ], [], $admin);

        $entry = Entry::find()->id($result['element']['id'])->status(null)->one();
        self::assertSame(strtotime('2026-01-15T08:00:00Z'), $entry->postDate->getTimestamp());
        self::assertSame(strtotime('2027-01-15T00:00:00Z'), $entry->expiryDate->getTimestamp());

        $adapter->update($entry, ['expiryDate' => null], [], $admin);

        self::assertNull(Entry::find()->id($entry->id)->status(null)->one()->expiryDate);
    }

    public function testRejectsInvalidDates(): void
    {
        $this->expectException(ToolCallException::class);
        $this->expectExceptionMessage('Invalid postDate value.');

        $this->adapter()->create([
            'sectionId' => 1011,
            'postDate' => 'not-a-date',
        ], [], User::find()->admin()->one());
    }

    public function testAdaptersForTypesWithDraftsSaveDrafts(): void
    {
        $container = Craft::$app->get('mcp')->getCapabilityContainer();
        // A plugin adapter that relies on BaseElementAdapter for drafts.
        $adapter = new class($container->get(ElementSerializer::class), $container->get(ElementLifecycle::class)) extends BaseElementAdapter {
            public static function handle(): string
            {
                return 'test-entries';
            }

            public static function elementType(): string
            {
                return Entry::class;
            }

            protected function createAttributesSchema(): array
            {
                return ['type' => 'object'];
            }

            protected function updateAttributesSchema(): array
            {
                return ['type' => 'object'];
            }

            // Adapters written before 5.13 copied these private helpers from EntryAdapter.
            public function legacySave(ElementInterface $draft, User $actor): array
            {
                $this->saveDraft($draft, $actor);

                return $this->draftResult($draft, '');
            }

            private function saveDraft(ElementInterface $draft, User $actor): void
            {
            }

            private function draftResult(ElementInterface $draft, string $summary): array
            {
                return [];
            }
        };
        $admin = User::find()->admin()->one();

        $created = $adapter->createUnpublishedDraft(['sectionId' => 1011, 'typeId' => 1011, 'title' => 'MCP draft'], [], $admin, 'First draft');
        self::assertTrue($created['savedAsDraft']);
        self::assertStringStartsWith('The entry was saved as an unpublished draft', $created['instructions']);

        $draft = $adapter->find($created['element']['id'], null, null);
        self::assertNotNull($draft);
        self::assertTrue($draft->getIsUnpublishedDraft());

        $updated = $adapter->update($draft, ['title' => 'MCP draft 2'], [], $admin);
        self::assertTrue($updated['savedAsDraft']);
        self::assertSame($draft->id, $updated['element']['id']);
        self::assertSame('MCP draft 2', Entry::find()->id($draft->id)->drafts()->status(null)->one()->title);
        self::assertSame(1, (int)Entry::find()->draftOf(false)->title('MCP draft*')->status(null)->count());
    }

    public function testCreatingLiveEntriesRequiresSavePermission(): void
    {
        // Section 1000 has a unique UID. Sections 1006 and 1011 share one in the fixtures, which registers their
        // permissions twice and makes saveUserPermissions() insert duplicate rows.
        $adapter = $this->adapter();
        $sectionUid = Craft::$app->getEntries()->getSectionById(1000)->uid;
        $siteUid = Craft::$app->getSites()->getPrimarySite()->uid;
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;
        $user = new User(['username' => 'mcp-drafter', 'email' => 'mcp-drafter@example.com', 'active' => true]);
        self::assertTrue(Craft::$app->getElements()->saveElement($user, false));
        $permissions = Craft::$app->getUserPermissions();

        try {
            $permissions->saveUserPermissions($user->id, ["editSite:$siteUid", "viewEntries:$sectionUid", "createEntries:$sectionUid"]);
            $user = User::find()->id($user->id)->status(null)->one();

            try {
                $adapter->create(['sectionId' => 1000, 'siteId' => $siteId, 'title' => 'MCP live'], [], $user);
                self::fail('Users without saveEntries must not create live entries.');
            } catch (ToolCallException $exception) {
                self::assertStringContainsString('asUnpublishedDraft', $exception->getMessage());
            }

            self::assertNull(Entry::find()->sectionId(1000)->title('MCP live')->status(null)->one());

            // Creating an unpublished draft still works with createEntries alone
            $result = $adapter->createUnpublishedDraft(['sectionId' => 1000, 'siteId' => $siteId, 'title' => 'MCP draft'], [], $user);
            $draft = Entry::find()->id($result['element']['id'])->drafts()->status(null)->one();
            self::assertNotNull($draft);
            self::assertTrue($draft->getIsUnpublishedDraft());

            // With saveEntries, the user can create live entries that they author
            $permissions->saveUserPermissions($user->id, ["editSite:$siteUid", "viewEntries:$sectionUid", "createEntries:$sectionUid", "saveEntries:$sectionUid"]);
            $user = User::find()->id($user->id)->status(null)->one();
            $result = $adapter->create(['sectionId' => 1000, 'siteId' => $siteId, 'title' => 'MCP live'], [
                'plainTextField' => 'MCP content',
                'appointments' => [['col1' => 'MCP appointment', 'col2' => '2019-06-25T07:00:00Z', 'col3' => 7, 'col4' => true]],
            ], $user);
            $entry = Entry::find()->id($result['element']['id'])->status(null)->one();
            self::assertNotNull($entry);
            self::assertFalse($entry->getIsDraft());

            // ...but not entries authored by someone else without savePeerEntries
            $admin = User::find()->admin()->one();
            $permissions->saveUserPermissions($user->id, ["editSite:$siteUid", "viewEntries:$sectionUid", "createEntries:$sectionUid", "saveEntries:$sectionUid", "viewPeerEntries:$sectionUid", "changeAuthorForPeerEntries:$sectionUid"]);
            $user = User::find()->id($user->id)->status(null)->one();
            $this->expectException(ToolCallException::class);
            $this->expectExceptionMessage('not authorized to create live entries');
            $adapter->create(['sectionId' => 1000, 'siteId' => $siteId, 'title' => 'MCP peer', 'authorId' => $admin->id], [], $user);
        } finally {
            Craft::$app->getElements()->deleteElement($user, true);
        }
    }

    private function adapter(): EntryAdapter
    {
        return Craft::$app->get('mcp')->getCapabilityContainer()->get(EntryAdapter::class);
    }
}
