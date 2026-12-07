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
use craft\helpers\Db;
use craft\models\EntryType;
use craft\models\Section;
use craft\models\Section_SiteSettings;
use craft\models\Site;
use craft\queue\QueueInterface;
use craft\test\TestCase;
use crafttests\fixtures\SitesFixture;
use UnitTester;

/**
 * Unit tests for the security service
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 4.9.0
 */
class SitesTest extends TestCase
{
    /**
     * @var UnitTester
     */
    protected UnitTester $tester;

    /**
     * @return array
     */
    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
        ];
    }

    /**
     * @dataProvider getSitesByGroupIdDataProvider
     * @param int $expectedCount
     * @param int $groupId
     */
    public function testGetSitesByGroupId(int $expectedCount, int $groupId): void
    {
        $sites = Craft::$app->getSites()->getSitesByGroupId($groupId);
        self::assertCount($expectedCount, $sites);
    }

    public function getSitesByGroupIdDataProvider(): array
    {
        return [
            [4, 1],
            [0, 9999],
        ];
    }

    /**
     *
     */
    public function testGetTotalSites(): void
    {
        self::assertEquals(4, Craft::$app->getSites()->getTotalSites());
    }

    /**
     *
     */
    public function testGetTotalEditableSites(): void
    {
        $userSession = Craft::$app->getUser();
        $sitesService = Craft::$app->getSites();
        $originalUser = $userSession->getIdentity(false);

        $userSession->setIdentity(null);
        $sitesService->refreshSites();
        self::assertEquals(0, Craft::$app->getSites()->getTotalEditableSites());

        $admin = User::find()->admin()->one();
        $userSession->setIdentity($admin);
        $sitesService->refreshSites();
        self::assertEquals(4, Craft::$app->getSites()->getTotalEditableSites());

        $userSession->setIdentity($originalUser);
        $sitesService->refreshSites();
    }

    /**
     * @dataProvider getSiteByIdDataProvider
     * @param bool $expectedNotEmpty
     * @param int $id
     */
    public function testGetSiteById(bool $expectedNotEmpty, int $id): void
    {
        $sites = Craft::$app->getSites()->getSiteById($id);
        self::assertEquals($expectedNotEmpty, !empty($sites));
    }

    /**
     * @return array
     */
    public function getSiteByIdDataProvider(): array
    {
        return [
            [true, 1000],
            [true, 1001],
            [true, 1002],
            [false, 999999],
        ];
    }

    /**
     * @dataProvider getSiteByHandleDataProvider
     * @param bool $expectedNotEmpty
     * @param string $handle
     */
    public function testGetSiteByHandle(bool $expectedNotEmpty, string $handle): void
    {
        $sites = Craft::$app->getSites()->getSiteByHandle($handle);
        self::assertEquals($expectedNotEmpty, !empty($sites));
    }

    /**
     * @return array
     */
    public function getSiteByHandleDataProvider(): array
    {
        return [
            [true, 'testSite1'],
            [true, 'testSite2'],
            [true, 'testSite3'],
            [false, 'fakeSiteHandle'],
        ];
    }

    /**
     * @dataProvider getSitesByLanguageDataProvider
     * @param int $expectedCount
     * @param string $language
     */
    public function testGetSitesByLanguage(int $expectedCount, string $language): void
    {
        $sites = Craft::$app->getSites()->getSitesByLanguage($language);
        self::assertCount($expectedCount, $sites);
    }

    /**
     * @return array
     */
    public function getSitesByLanguageDataProvider(): array
    {
        return [
            [2, 'en-US'],
            [2, 'nl'],
            [0, 'en-us'],
            [0, 'en'],
        ];
    }

    public function testDeleteSiteMovesSearchIndexOfTransferredEntries(): void
    {
        $sitesService = Craft::$app->getSites();
        $entriesService = Craft::$app->getEntries();
        $primarySiteId = $sitesService->getPrimarySite()->id;

        $site = new Site([
            'groupId' => $sitesService->getPrimarySite()->groupId,
            'name' => 'Site to delete',
            'handle' => 'siteToDelete',
            'language' => 'en-US',
            'hasUrls' => false,
        ]);
        self::assertTrue($sitesService->saveSite($site));

        $entryType = new EntryType(['name' => 'Transfer', 'handle' => 'transfer']);
        self::assertTrue($entriesService->saveEntryType($entryType));

        $section = new Section([
            'name' => 'Transfer',
            'handle' => 'transfer',
            'type' => Section::TYPE_CHANNEL,
        ]);
        $section->setEntryTypes([$entryType]);
        $section->setSiteSettings([
            new Section_SiteSettings(['siteId' => $site->id, 'hasUrls' => false]),
        ]);
        self::assertTrue($entriesService->saveSection($section));

        $entry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $entryType->id,
            'siteId' => $site->id,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($entry));

        $nestedEntry = new Entry([
            'sectionId' => $section->id,
            'typeId' => $entryType->id,
            'siteId' => $site->id,
        ]);
        self::assertTrue(Craft::$app->getElements()->saveElement($nestedEntry));
        Db::update(Table::ENTRIES, ['sectionId' => null, 'primaryOwnerId' => $entry->id], ['id' => $nestedEntry->id]);
        Db::delete(Table::SEARCHINDEX, ['elementId' => [$entry->id, $nestedEntry->id]]);

        foreach ([
            [$entry->id, $site->id, ' orchard '],
            [$nestedEntry->id, $primarySiteId, ' stale '],
            [$nestedEntry->id, $site->id, ' pear '],
        ] as [$elementId, $siteId, $keywords]) {
            Db::insert(Table::SEARCHINDEX, [
                'elementId' => $elementId,
                'attribute' => 'title',
                'fieldId' => 0,
                'siteId' => $siteId,
                'keywords' => $keywords,
                ...(Craft::$app->getDb()->getIsPgsql() ? ['keywords_vector' => $keywords] : []),
            ]);
        }

        Db::insert(Table::SEARCHINDEXQUEUE, ['elementId' => $entry->id, 'siteId' => $site->id]);
        $jobId = (int)Craft::$app->getDb()->getLastInsertID(Table::SEARCHINDEXQUEUE);

        self::assertTrue($sitesService->deleteSite($site, $primarySiteId));

        self::assertSame(0, (int)(new Query())->from(Table::SEARCHINDEX)->where(['siteId' => $site->id])->count());
        foreach ([[$entry->id, ' orchard '], [$nestedEntry->id, ' pear ']] as [$elementId, $keywords]) {
            self::assertSame(
                [$primarySiteId => $keywords],
                (new Query())
                    ->select(['keywords', 'siteId'])
                    ->from(Table::SEARCHINDEX)
                    ->where(['elementId' => $elementId])
                    ->indexBy('siteId')
                    ->column(),
            );
        }
        self::assertSame(
            $primarySiteId,
            (int)(new Query())->select('siteId')->from(Table::SEARCHINDEXQUEUE)->where(['id' => $jobId])->scalar(),
        );

        $queue = Craft::$app->getQueue();
        if (!$queue instanceof QueueInterface) {
            self::fail('The queue doesn’t implement ' . QueueInterface::class);
        }
        $queue->run();

        self::assertFalse((new Query())->from(Table::SEARCHINDEXQUEUE)->where(['id' => $jobId])->exists());
    }
}
