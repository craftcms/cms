<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\base;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\Entry;
use craft\fields\Entries;
use craft\helpers\Db;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;

/**
 * Unit tests for the base Field class.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 */
class FieldTest extends TestCase
{
    /**
     * @inheritdoc
     */
    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ];
    }

    public function testAfterMergeFromDropsConflictingRelations(): void
    {
        $persistingField = $this->createEntriesField('persistingEntries');
        $outgoingField = $this->createEntriesField('outgoingEntries');

        $entryIds = Entry::find()->limit(4)->ids();
        sort($entryIds);
        [$sourceId, $sharedTargetId, $localizedTargetId, $outgoingOnlyTargetId] = $entryIds;
        $siteId = Craft::$app->getSites()->getPrimarySite()->id;

        $relate = function(Entries $field, int $targetId, ?int $sourceSiteId) use ($sourceId): void {
            Db::insert(Table::RELATIONS, [
                'fieldId' => $field->id,
                'sourceId' => $sourceId,
                'sourceSiteId' => $sourceSiteId,
                'targetId' => $targetId,
                'sortOrder' => 1,
            ]);
        };

        foreach ([$persistingField, $outgoingField] as $field) {
            $relate($field, $sharedTargetId, null);
            $relate($field, $localizedTargetId, $siteId);
        }
        $relate($outgoingField, $outgoingOnlyTargetId, null);

        $persistingField->afterMergeFrom($outgoingField);

        $rows = array_map(fn(array $row): array => [
            (int)$row['fieldId'],
            $row['sourceSiteId'] === null ? null : (int)$row['sourceSiteId'],
            (int)$row['targetId'],
        ], (new Query())
            ->select(['fieldId', 'sourceSiteId', 'targetId'])
            ->from(Table::RELATIONS)
            ->where(['sourceId' => $sourceId])
            ->orderBy(['targetId' => SORT_ASC])
            ->all());

        self::assertSame([
            [$persistingField->id, null, $sharedTargetId],
            [$persistingField->id, $siteId, $localizedTargetId],
            [$persistingField->id, null, $outgoingOnlyTargetId],
        ], $rows);
    }

    private function createEntriesField(string $handle): Entries
    {
        $field = new Entries([
            'name' => $handle,
            'handle' => $handle,
        ]);
        self::assertTrue(Craft::$app->getFields()->saveField($field));

        return $field;
    }
}
