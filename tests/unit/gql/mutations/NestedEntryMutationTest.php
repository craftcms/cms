<?php

declare(strict_types=1);

namespace crafttests\unit\gql\mutations;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Entry as EntryElement;
use craft\helpers\Gql;
use craft\records\Entry;
use craft\test\TestCase;
use crafttests\fixtures\NemFieldLayoutFixture;
use crafttests\fixtures\NemSectionFixture;
use crafttests\fixtures\SitesFixture;
use crafttests\fixtures\UserFixture;

class NestedEntryMutationTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'sites' => ['class' => SitesFixture::class],
            'nemFieldLayout' => ['class' => NemFieldLayoutFixture::class],
            'nemSection' => ['class' => NemSectionFixture::class],
            'users' => ['class' => UserFixture::class],
        ];
    }

    #[DataProvider('invalidOwnerProvider')]
    public function testInvalidOwner(string $mutation, string $message): void
    {
        $result = $this->saveEntry($mutation);

        self::assertFalse(Entry::find()->where(['typeId' => 3001])->exists());
        self::assertSame($message, $result['errors'][0]['message'] ?? null);
    }

    public function testCreatingNestedDraftWithOwner(): void
    {
        $owner = new EntryElement(['sectionId' => 3000, 'typeId' => 3000, 'title' => 'Owner']);
        self::assertTrue(Craft::$app->getElements()->saveElement($owner));
        $result = $this->saveEntry("save_nemMatrixField_nemBlock_Draft(ownerId: $owner->id, asUnpublishedDraft: true)");

        self::assertArrayNotHasKey('errors', $result);
        $id = $result['data']['save_nemMatrixField_nemBlock_Draft']['id'];
        self::assertTrue(EntryElement::find()->id($id)->ownerId($owner->id)->drafts()->status(null)->exists());
    }

    public function testChangingToMissingOwner(): void
    {
        $owner = new EntryElement(['sectionId' => 3000, 'typeId' => 3000, 'title' => 'Owner']);
        $owner->setFieldValue('nemMatrix', ['new1' => ['type' => 'nemBlock', 'fields' => ['nemText' => 'Block']]]);
        self::assertTrue(Craft::$app->getElements()->saveElement($owner));
        $block = $owner->getFieldValue('nemMatrix')->one();
        $result = $this->saveEntry("save_nemMatrixField_nemBlock_Entry(id: $block->id, ownerId: 999999)");

        self::assertSame('No such owner exists', $result['errors'][0]['message'] ?? null);
    }

    private function saveEntry(string $mutation): array
    {
        $gql = Craft::$app->getGql();
        $gql->flushCaches();
        $schema = Gql::createFullAccessSchema();
        $gql->getSchemaDef($schema, true);

        return $gql->executeQuery($schema, "mutation { $mutation { id } }");
    }

    public static function invalidOwnerProvider(): array
    {
        return [
            'unpublished draft' => ['save_nemMatrixField_nemBlock_Draft(asUnpublishedDraft: true)', 'Nested entries require an owner.'],
            'missing owner' => ['save_nemMatrixField_nemBlock_Entry(ownerId: 999999)', 'No such owner exists'],
        ];
    }
}
