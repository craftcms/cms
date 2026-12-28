<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements\conditions;

use Craft;
use craft\db\Query;
use craft\db\Table;
use craft\elements\conditions\NotRelatedToConditionRule;
use craft\elements\conditions\RelatedToConditionRule;
use craft\elements\Entry;
use craft\helpers\Db;
use craft\helpers\StringHelper;
use craft\test\TestCase;
use crafttests\fixtures\EntryFixture;

/**
 * Tests that the Related To condition rules match elements the same way they filter queries.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.6
 */
class RelatedToConditionRuleTest extends TestCase
{
    public function _fixtures(): array
    {
        return [
            'entries' => [
                'class' => EntryFixture::class,
            ],
        ];
    }

    public function testRelatedToIgnoresRelationsFromOtherSites(): void
    {
        [$source, $target] = $this->createRelationInOtherSiteOnly();
        $rule = new RelatedToConditionRule(['elementIds' => [$target->id]]);

        self::assertNotContains($source->id, $this->idsMatchingRule($rule, $source->siteId));
        self::assertFalse($rule->matchElement($source));
    }

    public function testNotRelatedToIgnoresRelationsFromOtherSites(): void
    {
        [$source, $target] = $this->createRelationInOtherSiteOnly();
        $rule = new NotRelatedToConditionRule(['elementIds' => [$target->id]]);

        self::assertContains($source->id, $this->idsMatchingRule($rule, $source->siteId));
        self::assertTrue($rule->matchElement($source));
    }

    /**
     * Relates one entry to another in a second site only, and returns both entries in the primary site.
     *
     * @return Entry[]
     */
    private function createRelationInOtherSiteOnly(): array
    {
        [$source, $target] = Entry::find()->sectionId(1000)->status(null)->limit(2)->all();
        $otherSiteId = Craft::$app->getSites()->getSiteByHandle('testSite1')->id;

        $siteRow = (new Query())
            ->from(Table::ELEMENTS_SITES)
            ->where(['elementId' => $source->id, 'siteId' => $source->siteId])
            ->one();
        unset($siteRow['id']);
        Db::insert(Table::ELEMENTS_SITES, [
            'siteId' => $otherSiteId,
            'uid' => StringHelper::UUID(),
        ] + $siteRow);

        Db::insert(Table::RELATIONS, [
            'fieldId' => (new Query())->select('id')->from(Table::FIELDS)->scalar(),
            'sourceId' => $source->id,
            'sourceSiteId' => $otherSiteId,
            'targetId' => $target->id,
            'sortOrder' => 1,
        ]);

        return [$source, $target];
    }

    /**
     * @return int[]
     */
    private function idsMatchingRule(RelatedToConditionRule $rule, int $siteId): array
    {
        $query = Entry::find()->siteId($siteId)->status(null);
        $rule->modifyQuery($query);

        return $query->ids();
    }
}
