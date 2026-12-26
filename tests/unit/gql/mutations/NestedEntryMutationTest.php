<?php

declare(strict_types=1);

namespace crafttests\unit\gql\mutations;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\helpers\Gql;
use craft\records\Entry;
use craft\test\TestCase;
use crafttests\fixtures\NemFieldLayoutFixture;
use crafttests\fixtures\NemSectionFixture;
use crafttests\fixtures\SitesFixture;

class NestedEntryMutationTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'sites' => ['class' => SitesFixture::class],
            'nemFieldLayout' => ['class' => NemFieldLayoutFixture::class],
            'nemSection' => ['class' => NemSectionFixture::class],
        ];
    }

    #[DataProvider('invalidOwnerProvider')]
    public function testInvalidOwner(string $mutation, string $message): void
    {
        $gql = Craft::$app->getGql();
        $gql->flushCaches();
        $schema = Gql::createFullAccessSchema();
        $gql->getSchemaDef($schema, true);
        $result = $gql->executeQuery($schema, "mutation { $mutation { id } }");

        self::assertFalse(Entry::find()->where(['typeId' => 3001])->exists());
        self::assertSame($message, $result['errors'][0]['message'] ?? null);
    }

    public static function invalidOwnerProvider(): array
    {
        return [
            'unpublished draft' => ['save_nemMatrixField_nemBlock_Draft(asUnpublishedDraft: true)', 'Nested entries require an owner.'],
            'missing owner' => ['save_nemMatrixField_nemBlock_Entry(ownerId: 999999)', 'No such owner exists'],
        ];
    }
}
