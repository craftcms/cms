<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\Field;
use craft\controllers\ElementsController;
use craft\db\Query;
use craft\db\Table;
use craft\elements\actions\DeleteForSite;
use craft\elements\Asset;
use craft\elements\User;
use craft\enums\PropagationMethod;
use craft\events\ConfigEvent;
use craft\helpers\ArrayHelper;
use craft\helpers\ElementHelper;
use craft\models\Site;
use craft\models\Volume;
use craft\queue\jobs\PropagateElements;
use craft\queue\jobs\ResaveElements;
use craft\queue\QueueInterface;
use craft\test\TestCase;
use crafttests\fixtures\AssetFixture;
use crafttests\fixtures\SitesFixture;
use ReflectionMethod;
use UnitTester;
use yii\web\BadRequestHttpException;

/**
 * Unit tests for volume propagation methods
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.12.0
 */
class AssetPropagationTest extends TestCase
{
    protected UnitTester $tester;

    private Volume $volume;

    private Volume $customVolume;

    public function _fixtures(): array
    {
        return [
            'sites' => [
                'class' => SitesFixture::class,
            ],
            'assets' => [
                'class' => AssetFixture::class,
            ],
        ];
    }

    protected function _before(): void
    {
        parent::_before();
        $this->volume = Craft::$app->getVolumes()->getVolumeByHandle('testVolume1');
        $this->customVolume = Craft::$app->getVolumes()->getVolumeByHandle('testVolume4');
    }

    protected function _after(): void
    {
        $this->volume->propagationMethod = PropagationMethod::All;
        $this->volume->altTranslationMethod = Field::TRANSLATION_METHOD_NONE;
        $this->volume->altTranslationKeyFormat = null;
        $this->customVolume->propagationMethod = PropagationMethod::All;
        parent::_after();
    }

    public function testVolumeConfig(): void
    {
        self::assertSame('all', $this->volume->getConfig()['propagationMethod']);

        // New volumes should default to custom propagation, but the temporary volume should save to all sites
        self::assertSame(PropagationMethod::Custom, (new Volume())->propagationMethod);
        self::assertSame(PropagationMethod::All, Craft::$app->getVolumes()->getTemporaryVolume()->propagationMethod);

        // Project config stores the enum value as a string, which the model typecasts when loaded.
        $config = ['propagationMethod' => 'custom'];
        $volume = new Volume($config);
        self::assertSame(PropagationMethod::Custom, $volume->propagationMethod);
        self::assertSame('custom', $volume->getConfig()['propagationMethod']);
    }

    public function testUnsupportedPropagationMethods(): void
    {
        foreach ([PropagationMethod::None, PropagationMethod::SiteGroup, PropagationMethod::Language] as $propagationMethod) {
            $volume = new Volume(['propagationMethod' => $propagationMethod]);
            $volume->validate(['propagationMethod']);
            self::assertTrue($volume->hasErrors('propagationMethod'), "{$propagationMethod->value} should be invalid");
        }

        foreach ([PropagationMethod::All, PropagationMethod::Custom] as $propagationMethod) {
            $volume = new Volume(['propagationMethod' => $propagationMethod]);
            $volume->validate(['propagationMethod']);
            self::assertFalse($volume->hasErrors('propagationMethod'), "{$propagationMethod->value} should be valid");
        }
    }

    public function testAllPropagation(): void
    {
        $asset = $this->createAsset(1000);

        self::assertEqualsCanonicalizing(Craft::$app->getSites()->getAllSiteIds(), $this->siteIdsForAsset($asset));
    }

    public function testCustomPropagation(): void
    {
        $this->volume->propagationMethod = PropagationMethod::Custom;
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;

        // New assets should only be saved to the site they were created in
        $asset = $this->createAsset(1000);
        self::assertSame([1000], $this->siteIdsForAsset($asset));

        // Assets should still be found by ID from other sites
        $fetchedAsset = Craft::$app->getAssets()->getAssetById($asset->id);
        self::assertNotNull($fetchedAsset);
        self::assertSame(1000, $fetchedAsset->siteId);
        self::assertNull(Craft::$app->getAssets()->getAssetById($asset->id, $primarySiteId));

        // Assets can be added to other sites
        $asset = $fetchedAsset;
        $asset->setEnabledForSite([1000 => true, 1001 => true]);
        self::assertTrue(Craft::$app->getElements()->saveElement($asset), json_encode($asset->getErrors()));
        self::assertEqualsCanonicalizing([1000, 1001], $this->siteIdsForAsset($asset));

        // Switching back to “all” should propagate assets to the rest of the sites when they're resaved
        $this->volume->propagationMethod = PropagationMethod::All;
        $asset = Craft::$app->getAssets()->getAssetById($asset->id);
        self::assertTrue(Craft::$app->getElements()->saveElement($asset), json_encode($asset->getErrors()));
        self::assertEqualsCanonicalizing(Craft::$app->getSites()->getAllSiteIds(), $this->siteIdsForAsset($asset));
    }

    public function testNewSitePropagation(): void
    {
        $this->customVolume->propagationMethod = PropagationMethod::Custom;
        $sitesService = Craft::$app->getSites();
        $primarySiteId = $sitesService->getPrimarySite()->id;

        $allAsset = $this->createAsset($primarySiteId);
        $customAsset = $this->createAsset($primarySiteId, $this->customVolume);
        self::assertSame([$primarySiteId], $this->siteIdsForAsset($customAsset));

        $site = new Site([
            'groupId' => $sitesService->getPrimarySite()->groupId,
            'name' => 'New site',
            'handle' => 'newSite',
            'language' => 'en-US',
        ]);
        self::assertTrue($sitesService->saveSite($site), json_encode($site->getErrors()));

        // Only assets in volumes that propagate to all sites should be queried by the propagation job
        $job = $this->propagateElementsJob(Asset::class, $site->id);
        self::assertInstanceOf(PropagateElements::class, $job);
        $query = Asset::find();
        Craft::configure($query, $job->criteria);
        $assetIds = $query->ids();
        self::assertContains($allAsset->id, $assetIds);
        self::assertNotContains($customAsset->id, $assetIds);

        $queue = Craft::$app->getQueue();
        if (!$queue instanceof QueueInterface) {
            self::fail('The queue doesn’t implement ' . QueueInterface::class);
        }
        $queue->run();

        self::assertContains($site->id, $this->siteIdsForAsset($allAsset));
        self::assertSame([$primarySiteId], $this->siteIdsForAsset($customAsset));
    }

    /**
     * @param int[] $changedSiteIds The sites that should get the new alternative text after it’s changed for site 1001
     * @see https://github.com/craftcms/cms/issues/22427
     */
    #[DataProvider('altTranslationMethodProvider')]
    public function testAltTextIsCopiedToNewSites(string $translationMethod, ?string $translationKeyFormat, array $changedSiteIds): void
    {
        $this->volume->propagationMethod = PropagationMethod::Custom;
        $this->volume->altTranslationMethod = $translationMethod;
        $this->volume->altTranslationKeyFormat = $translationKeyFormat;
        $asset = $this->createAsset(1000);
        $this->saveAsset($asset->id, 1000, ['alt' => 'Alt text']);

        $this->addToSites($asset->id, 1000, [1001, 1002]);
        $altTexts = [1000 => 'Alt text', 1001 => 'Alt text', 1002 => 'Alt text'];
        self::assertSame($altTexts, $this->altTexts($asset->id));

        // Saving something else for one of the new sites shouldn’t affect it
        $this->saveAsset($asset->id, 1001, ['title' => 'New title']);
        self::assertSame($altTexts, $this->altTexts($asset->id));

        // From here on, the translation method should be respected
        $this->saveAsset($asset->id, 1001, ['alt' => 'New alt text']);
        self::assertSame(array_replace($altTexts, array_fill_keys($changedSiteIds, 'New alt text')), $this->altTexts($asset->id));
    }

    public static function altTranslationMethodProvider(): array
    {
        return [
            'none' => [Field::TRANSLATION_METHOD_NONE, null, [1000, 1001, 1002]],
            'site' => [Field::TRANSLATION_METHOD_SITE, null, [1001]],
            'site group' => [Field::TRANSLATION_METHOD_SITE_GROUP, null, [1000, 1001, 1002]],
            'language' => [Field::TRANSLATION_METHOD_LANGUAGE, null, [1001, 1002]],
            'custom' => [Field::TRANSLATION_METHOD_CUSTOM, '{site.handle}', [1001]],
        ];
    }

    /**
     * Alternative text should only be copied to sites the asset is new for, not when it’s filled in later.
     *
     * @see https://github.com/craftcms/cms/issues/19052
     */
    public function testFirstAltTextRespectsTranslationMethod(): void
    {
        $this->volume->propagationMethod = PropagationMethod::Custom;
        $this->volume->altTranslationMethod = Field::TRANSLATION_METHOD_LANGUAGE;
        $asset = $this->createAsset(1000);

        $this->addToSites($asset->id, 1000, [1001, 1002]);
        self::assertSame([1000 => null, 1001 => null, 1002 => null], $this->altTexts($asset->id));

        $this->saveAsset($asset->id, 1001, ['alt' => 'Alt text']);
        self::assertSame([1000 => null, 1001 => 'Alt text', 1002 => 'Alt text'], $this->altTexts($asset->id));
    }

    public function testAltTextAfterChangingPropagationMethod(): void
    {
        $this->volume->propagationMethod = PropagationMethod::Custom;
        $asset = $this->createAsset(1000);
        $this->saveAsset($asset->id, 1000, ['alt' => 'Alt text']);

        // Changing the propagation method to “all” resaves the assets
        $this->volume->propagationMethod = PropagationMethod::All;
        Craft::$app->getElements()->resaveElements(Asset::find()->id($asset->id)->siteId(1000)->status(null));
        self::assertSame(
            array_fill_keys(Craft::$app->getSites()->getAllSiteIds(), 'Alt text'),
            $this->altTexts($asset->id),
        );

        // New sites are handled by propagateElements()
        $siteId = $this->createSite(1)->id;
        Craft::$app->getElements()->propagateElements(Asset::find()->id($asset->id)->siteId(1000)->status(null), $siteId);
        self::assertSame('Alt text', $this->altTexts($asset->id)[$siteId]);
    }

    public function testDuplicatedAssetKeepsAltTexts(): void
    {
        $this->volume->propagationMethod = PropagationMethod::Custom;
        $this->volume->altTranslationMethod = Field::TRANSLATION_METHOD_SITE;
        $asset = $this->createAsset(1000);
        $this->addToSites($asset->id, 1000, [1001]);
        $this->saveAsset($asset->id, 1000, ['alt' => 'Alt text 1']);
        $this->saveAsset($asset->id, 1001, ['alt' => 'Alt text 2']);

        $asset = Craft::$app->getAssets()->getAssetById($asset->id, 1000);
        $duplicate = Craft::$app->getElements()->duplicateElement($asset);
        self::assertSame([1000 => 'Alt text 1', 1001 => 'Alt text 2'], $this->altTexts($duplicate->id));
    }

    /**
     * Applying volume config saved before the propagation method setting existed shouldn’t change the
     * method set by m261022_000000_volume_propagation_method, or queue any propagation.
     */
    #[DataProvider('legacyVolumeConfigProvider')]
    public function testLegacyVolumeConfig(bool $multiSite, string $propagationMethod): void
    {
        $primarySiteId = Craft::$app->getSites()->getPrimarySite()->id;
        $otherSiteIds = (new Query())->select(['id'])->from(Table::SITES)->where(['dateDeleted' => null])->andWhere(['not', ['id' => $primarySiteId]])->column();
        if (!$multiSite) {
            Craft::$app->getDb()->createCommand()->update(Table::SITES, ['dateDeleted' => '2026-01-01 00:00:00'], ['id' => $otherSiteIds], [], false)->execute();
        }

        try {
            Craft::$app->getDb()->createCommand()->update(Table::VOLUMES, ['propagationMethod' => $propagationMethod], ['id' => $this->volume->id], [], false)->execute();
            $config = $this->volume->getConfig();
            unset($config['propagationMethod']);
            $config['name'] = 'Renamed volume';

            Craft::$app->getVolumes()->handleChangedVolume(new ConfigEvent([
                'tokenMatches' => [$this->volume->uid],
                'newValue' => $config,
            ]));

            self::assertSame($propagationMethod, (new Query())->select(['propagationMethod'])->from(Table::VOLUMES)->where(['id' => $this->volume->id])->scalar());
            self::assertFalse($this->hasQueuedJob(ResaveElements::class), 'No assets were queued to be resaved.');
        } finally {
            if (!$multiSite) {
                Craft::$app->getDb()->createCommand()->update(Table::SITES, ['dateDeleted' => null], ['id' => $otherSiteIds], [], false)->execute();
            }
        }
    }

    public static function legacyVolumeConfigProvider(): array
    {
        return [
            'single site' => [false, PropagationMethod::Custom->value],
            'multi-site' => [true, PropagationMethod::All->value],
        ];
    }

    public function testDeleteForSite(): void
    {
        $this->volume->propagationMethod = PropagationMethod::Custom;
        $elementsService = Craft::$app->getElements();
        $admin = User::findOne(1);
        self::assertNotNull($admin);

        $asset = $this->createAsset(1000);
        $asset = Craft::$app->getAssets()->getAssetById($asset->id, 1000);
        $asset->setEnabledForSite([1000 => true, 1001 => true]);
        self::assertTrue($elementsService->saveElement($asset), json_encode($asset->getErrors()));
        self::assertEqualsCanonicalizing([1000, 1001], $this->siteIdsForAsset($asset));

        $site2Asset = Craft::$app->getAssets()->getAssetById($asset->id, 1001);
        $site2Asset->alt = 'Site 2 alt text';
        self::assertTrue($elementsService->saveElement($site2Asset), json_encode($site2Asset->getErrors()));
        self::assertTrue((new Query())->from(Table::ASSETS_SITES)->where(['assetId' => $asset->id, 'siteId' => 1001])->exists());

        // Users need to be able to delete the asset
        self::assertTrue($elementsService->canDeleteForSite($site2Asset, $admin));
        self::assertFalse($elementsService->canDeleteForSite($site2Asset, new User()));

        $elementsService->deleteElementForSite($site2Asset);
        self::assertSame([1000], $this->siteIdsForAsset($asset));
        self::assertFalse((new Query())->from(Table::ASSETS_SITES)->where(['assetId' => $asset->id, 'siteId' => 1001])->exists());

        // The UI shouldn't offer to delete assets for the only site they exist in
        $site1Asset = Craft::$app->getAssets()->getAssetById($asset->id, 1000);
        self::assertFalse(ElementHelper::isMultiSite($site1Asset));

        // ...but if it happens anyway, they should be soft-deleted, like a normal asset deletion
        self::assertTrue($elementsService->canDeleteForSite($site1Asset, $admin));
        self::assertFalse($elementsService->canDeleteForSite($site1Asset, new User()));
        $elementsService->deleteElementForSite($site1Asset);
        self::assertSame([], $this->siteIdsForAsset($asset));
        $trashedAsset = Asset::find()->id($asset->id)->siteId(1000)->trashed()->one();
        self::assertNotNull($trashedAsset);
        self::assertNotNull($trashedAsset->dateDeleted);

        // Assets in volumes that propagate to all sites can't be deleted for a site
        $this->volume->propagationMethod = PropagationMethod::All;
        $allAsset = $this->createAsset(1000);
        self::assertFalse($elementsService->canDeleteForSite($allAsset, $admin));
    }

    public function testSitesField(): void
    {
        $sitesFieldHtml = new ReflectionMethod(Asset::class, 'sitesFieldHtml');
        Craft::$app->getUser()->setIdentity(User::findOne(1));

        // Assets in volumes that propagate to all sites should list all of the sites
        $allAsset = Craft::$app->getAssets()->getAssetById($this->createAsset(1000)->id, 1000);
        $html = $sitesFieldHtml->invoke($allAsset);
        self::assertStringContainsString('element-sites-pane', (string) $html);
        self::assertStringContainsString('site-1001-field', (string) $html);
        self::assertStringNotContainsString('lightswitch', (string) $html);

        // Assets that can be added to other sites should list the sites they're saved in
        $this->volume->propagationMethod = PropagationMethod::Custom;
        $asset = Craft::$app->getAssets()->getAssetById($this->createAsset(1000)->id, 1000);
        $html = $sitesFieldHtml->invoke($asset);
        self::assertStringContainsString('element-sites-pane', (string) $html);
        self::assertStringContainsString('site-1000-field', (string) $html);
        self::assertStringNotContainsString('site-1001-field', (string) $html);
        self::assertStringContainsString('site-1000-field sel', (string) $html);
        self::assertStringNotContainsString('element-sites-toggle', (string) $html);
        self::assertStringNotContainsString('class="status', (string) $html);

        // Sites other than the current one should link to the asset in that site
        $asset->setEnabledForSite([1000 => true, 1001 => true]);
        self::assertTrue(Craft::$app->getElements()->saveElement($asset), json_encode($asset->getErrors()));
        $html = $sitesFieldHtml->invoke(Craft::$app->getAssets()->getAssetById($asset->id, 1000));
        self::assertStringContainsString('site-1001-field', (string) $html);
        self::assertStringContainsString('site=testSite2', (string) $html);
        self::assertStringNotContainsString('site=testSite1', (string) $html);

        // A single other site shouldn't be within a disclosure
        self::assertStringNotContainsString('element-sites-toggle', (string) $html);
        self::assertStringNotContainsString('field hidden"', (string) $html);

        // The pane should still be shown once the asset has been saved to all sites
        $asset = Craft::$app->getAssets()->getAssetById($asset->id, 1000);
        $asset->setEnabledForSite(array_fill_keys(Craft::$app->getSites()->getAllSiteIds(), true));
        self::assertTrue(Craft::$app->getElements()->saveElement($asset), json_encode($asset->getErrors()));
        self::assertEqualsCanonicalizing(Craft::$app->getSites()->getAllSiteIds(), $this->siteIdsForAsset($asset));
        $html = $sitesFieldHtml->invoke(Craft::$app->getAssets()->getAssetById($asset->id, 1000));
        self::assertStringContainsString('element-sites-pane', (string) $html);
        self::assertStringContainsString('site=testSite3', (string) $html);

        // 10 or fewer sites shouldn't be within a disclosure
        self::assertStringNotContainsString('element-sites-toggle', (string) $html);
        self::assertStringNotContainsString('field hidden"', (string) $html);
    }

    public function testSitesFieldCollapsesOtherSitesWhenThereAreMoreThanTen(): void
    {
        $sitesFieldHtml = new ReflectionMethod(Asset::class, 'sitesFieldHtml');
        Craft::$app->getUser()->setIdentity(User::findOne(1));
        $sitesService = Craft::$app->getSites();
        $this->volume->propagationMethod = PropagationMethod::Custom;
        $asset = Craft::$app->getAssets()->getAssetById($this->createAsset(1000)->id, 1000);

        // Bring the total number of sites up to 10
        $newSiteIds = [];
        while (count($sitesService->getAllSiteIds()) < 10) {
            $newSiteIds[] = $this->createSite(count($newSiteIds) + 1)->id;
        }

        $saveToAllSites = function () use (&$asset): void {
            $asset->setEnabledForSite(array_fill_keys(Craft::$app->getSites()->getAllSiteIds(), true));
            self::assertTrue(Craft::$app->getElements()->saveElement($asset), json_encode($asset->getErrors()));
            $asset = Craft::$app->getAssets()->getAssetById($asset->id, 1000);
        };

        // 10 sites should all be listed
        $saveToAllSites();
        $html = $sitesFieldHtml->invoke($asset);
        foreach ($sitesService->getAllSiteIds() as $siteId) {
            self::assertStringContainsString("site-$siteId-field", (string) $html);
        }
        self::assertStringNotContainsString('element-sites-toggle', (string) $html);
        self::assertStringNotContainsString('field hidden"', (string) $html);

        // 11 sites should list the other 10 within a disclosure, after the current site
        $newSiteIds[] = $this->createSite(count($newSiteIds) + 1)->id;
        $saveToAllSites();
        $html = $sitesFieldHtml->invoke($asset);
        self::assertStringContainsString('>10 other sites</button>', (string) $html);
        self::assertStringNotContainsString('site-1000-field sel hidden', (string) $html);
        foreach (ArrayHelper::withoutValue($sitesService->getAllSiteIds(), 1000) as $siteId) {
            self::assertStringContainsString("site-$siteId-field hidden", (string) $html);
        }
        self::assertLessThan(strpos($html, 'element-sites-toggle'), strpos($html, 'site-1000-field sel'));
    }

    public function testDeleteForSiteRequiresAnotherSite(): void
    {
        $this->volume->propagationMethod = PropagationMethod::Custom;
        Craft::$app->getUser()->setIdentity(User::findOne(1));
        $originalRequestMethod = $_SERVER['REQUEST_METHOD'] ?? null;
        $_SERVER['REQUEST_METHOD'] = 'POST';
        $request = Craft::$app->getRequest();
        $request->getHeaders()->set('Accept', 'application/json');
        $deleteForSite = function (Asset $asset, int $siteId) use ($request) {
            $request->setBodyParams(['elementId' => $asset->id, 'siteId' => $siteId]);
            $controller = new ElementsController('elements', Craft::$app);
            $controller->enableCsrfValidation = false;
            return $controller->runAction('delete-for-site');
        };

        try {
            $asset = $this->createAsset(1000);

            // The element action should skip it
            (new DeleteForSite(['elementType' => Asset::class]))->performAction(Asset::find()->id($asset->id)->siteId(1000));
            self::assertSame([1000], $this->siteIdsForAsset($asset));

            // ...and the controller should reject it
            try {
                $deleteForSite($asset, 1000);
                self::fail('Deleting an asset for the only site it exists in should be rejected.');
            } catch (BadRequestHttpException $e) {
                self::assertStringContainsString('only site', $e->getMessage());
            }
            self::assertSame([1000], $this->siteIdsForAsset($asset));

            // Once it exists in another site, it can be deleted for either one
            $asset = Craft::$app->getAssets()->getAssetById($asset->id, 1000);
            $asset->setEnabledForSite([1000 => true, 1001 => true]);
            self::assertFalse(ElementHelper::isMultiSite($asset), 'Unsaved site statuses shouldn’t count.');
            self::assertTrue(Craft::$app->getElements()->saveElement($asset), json_encode($asset->getErrors()));
            self::assertTrue(ElementHelper::isMultiSite($asset));
            $deleteForSite($asset, 1001);
            self::assertSame([1000], $this->siteIdsForAsset($asset));
        } finally {
            if ($originalRequestMethod === null) {
                unset($_SERVER['REQUEST_METHOD']);
            } else {
                $_SERVER['REQUEST_METHOD'] = $originalRequestMethod;
            }
        }
    }

    public function testDeleteForSiteAction(): void
    {
        Craft::$app->getUser()->setIdentity(User::findOne(1));
        $source = "volume:{$this->volume->uid}";

        self::assertNotContains(DeleteForSite::class, $this->actionTypes($source));

        $this->volume->propagationMethod = PropagationMethod::Custom;
        self::assertContains(DeleteForSite::class, $this->actionTypes($source));
    }

    private function actionTypes(string $source): array
    {
        return array_map(fn ($action) => is_array($action) ? $action['type'] : (is_string($action) ? $action : $action::class), Asset::actions($source));
    }

    private function propagateElementsJob(string $elementType, int $siteId): ?PropagateElements
    {
        $jobs = (new Query())
            ->select(['job'])
            ->from(Table::QUEUE)
            ->column();

        foreach ($jobs as $job) {
            $job = Craft::$app->getQueue()->serializer->unserialize(is_resource($job) ? stream_get_contents($job) : $job);
            if ($job instanceof PropagateElements && $job->elementType === $elementType && $job->siteId === [$siteId]) {
                return $job;
            }
        }

        return null;
    }

    private function hasQueuedJob(string $class): bool
    {
        foreach ((new Query())->select(['job'])->from(Table::QUEUE)->column() as $job) {
            if (Craft::$app->getQueue()->serializer->unserialize(is_resource($job) ? stream_get_contents($job) : $job) instanceof $class) {
                return true;
            }
        }

        return false;
    }

    private function createSite(int $num): Site
    {
        $sitesService = Craft::$app->getSites();
        $site = new Site([
            'groupId' => $sitesService->getPrimarySite()->groupId,
            'name' => "Extra site $num",
            'handle' => "extraSite$num",
            'language' => 'en-US',
        ]);
        self::assertTrue($sitesService->saveSite($site), json_encode($site->getErrors()));
        return $site;
    }

    private function createAsset(int $siteId, ?Volume $volume = null): Asset
    {
        $volume ??= $this->volume;
        $tempPath = Craft::$app->getPath()->getTempPath() . '/' . uniqid('asset-propagation-') . '.png';
        copy(Craft::$app->getPath()->getTestsPath() . '/_craft/assets/shinybrad.png', $tempPath);

        $asset = new Asset();
        $asset->tempFilePath = $tempPath;
        $asset->setFilename(basename($tempPath));
        $asset->newFolderId = Craft::$app->getAssets()->getRootFolderByVolumeId($volume->id)->id;
        $asset->setVolumeId($volume->id);
        $asset->siteId = $siteId;
        $asset->avoidFilenameConflicts = true;
        $asset->setScenario(Asset::SCENARIO_CREATE);

        self::assertTrue(Craft::$app->getElements()->saveElement($asset), implode(', ', $asset->getFirstErrors()));

        return $asset;
    }

    private function saveAsset(int $assetId, int $siteId, array $attributes): void
    {
        $asset = Craft::$app->getAssets()->getAssetById($assetId, $siteId);
        self::assertInstanceOf(Asset::class, $asset);
        Craft::configure($asset, $attributes);
        self::assertTrue(Craft::$app->getElements()->saveElement($asset), implode(', ', $asset->getFirstErrors()));
    }

    /**
     * @param int[] $newSiteIds
     */
    private function addToSites(int $assetId, int $siteId, array $newSiteIds): void
    {
        $asset = Craft::$app->getAssets()->getAssetById($assetId, $siteId);
        self::assertInstanceOf(Asset::class, $asset);
        $asset->setEnabledForSite(array_fill_keys([$siteId, ...$newSiteIds], true));
        self::assertTrue(Craft::$app->getElements()->saveElement($asset), implode(', ', $asset->getFirstErrors()));
    }

    /**
     * @return array<int,string|null>
     */
    private function altTexts(int $assetId): array
    {
        return Asset::find()
            ->id($assetId)
            ->site('*')
            ->status(null)
            ->orderBy(['elements_sites.siteId' => SORT_ASC])
            ->collect()
            ->mapWithKeys(fn (Asset $asset): array => [$asset->siteId => $asset->alt])
            ->all();
    }

    private function siteIdsForAsset(Asset $asset): array
    {
        return Asset::find()
            ->id($asset->id)
            ->site('*')
            ->select('elements_sites.siteId')
            ->column();
    }
}
