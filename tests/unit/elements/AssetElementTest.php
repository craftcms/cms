<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\elements;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\base\Fs;
use craft\elements\Asset;
use craft\elements\db\EagerLoadPlan;
use craft\elements\User;
use craft\fs\Local;
use craft\fs\Temp;
use craft\imagetransforms\ImageTransformer;
use craft\models\ImageTransform;
use craft\models\Volume;
use craft\models\VolumeFolder;
use craft\test\TestCase;
use UnitTester;

/**
 * Unit tests for the User Element
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @author Global Network Group | Giel Tettelaar <giel@yellowflash.net>
 * @since 3.5
 */
class AssetElementTest extends TestCase
{
    protected UnitTester $tester;

    public function testTransformWithOverrideParameters(): void
    {

        // Set up asset to have an URL and a mock transform
        $asset = $this->make(Asset::class, [
            'getVolume' => $this->make(Volume::class, [
                'getFs' => $this->make(Fs::class, [
                    'hasUrls' => true,
                ]),
                'getTransformFs' => $this->make(Fs::class, [
                    'hasUrls' => true,
                ]),
            ]),
            'folderId' => 2,
            'filename' => 'foo.jpg',
        ]);
        $this->tester->mockCraftMethods('imageTransforms', [
            'getTransformByHandle' => $this->make(ImageTransform::class, [
                'width' => 400,
                'height' => 200,
                'getImageTransformer' => $this->make(ImageTransformer::class, [
                    'getTransformUrl' => fn (Asset $asset, ImageTransform $transform): string => 'w=' . $transform->width . '&h=' . $transform->height,
                ]),
            ]),
        ]);

        $previousValue = Craft::$app->getConfig()->getGeneral()->generateTransformsBeforePageLoad;
        Craft::$app->getConfig()->getGeneral()->generateTransformsBeforePageLoad = true;
        $url = $asset->getUrl(['transform' => 'mockedTransform', 'width' => 200]);

        self::assertSame('w=200&h=200', $url);

        Craft::$app->getConfig()->getGeneral()->generateTransformsBeforePageLoad = $previousValue;
    }

    /**
     * `uploader` is a magic property that resolves to `getUploader()`. Since eager-loading the
     * `uploader` handle bypasses the generic `Element::$_eagerLoadedElements` array (see
     * `Asset::setEagerLoadedElements()`), property access should always match `getUploader()`,
     * whether or not the uploader has been eager-loaded.
     */
    public function testUploaderPropertyMatchesGetter(): void
    {
        // No uploader set at all
        $asset = new Asset(['id' => 1]);
        self::assertNull($asset->getUploader());
        self::assertSame($asset->getUploader(), $asset->uploader);

        // Uploader set directly, not via eager-loading
        $uploader = new User(['id' => 100]);
        $asset->setUploader($uploader);
        self::assertSame($uploader, $asset->getUploader());
        self::assertSame($asset->getUploader(), $asset->uploader);

        // Uploader eager-loaded
        $asset2 = new Asset(['id' => 2]);
        $plan = new EagerLoadPlan(['handle' => 'uploader']);
        $asset2->setEagerLoadedElements('uploader', [$uploader], $plan);
        self::assertSame($uploader, $asset2->getUploader());
        self::assertSame($asset2->getUploader(), $asset2->uploader);

        // No uploader eager-loaded (empty result)
        $asset3 = new Asset(['id' => 3]);
        $asset3->setEagerLoadedElements('uploader', [], $plan);
        self::assertNull($asset3->getUploader());
        self::assertSame($asset3->getUploader(), $asset3->uploader);
    }

    public function testSetAttributesFromRequestIgnoresFilename(): void
    {
        $asset = new Asset(['filename' => 'Test.txt']);
        $asset->setScenario(Asset::SCENARIO_LIVE);
        $asset->setAttributesFromRequest([
            'filename' => 'Test.php',
            'newFilename' => 'Test-Renamed.txt',
            'alt' => 'Alt text',
        ]);

        self::assertSame('Test.txt', $asset->getFilename());
        self::assertSame('Test-Renamed.txt', $asset->newFilename);
        self::assertSame('Alt text', $asset->alt);
    }

    public function testSetAttributesFromRequestIgnoresFolderAndVolume(): void
    {
        $asset = new Asset(['filename' => 'Test.txt', 'volumeId' => 1, 'folderId' => 1]);
        $asset->setScenario(Asset::SCENARIO_LIVE);
        $asset->setAttributesFromRequest([
            'folderId' => 2,
            'volumeId' => 2,
            'alt' => 'Alt text',
        ]);

        self::assertSame(1, $asset->folderId);
        self::assertSame(1, $asset->getVolumeId());
        self::assertSame('Alt text', $asset->alt);
    }

    /**
     * @see https://github.com/craftcms/cms/issues/19950
     */
    #[DataProvider('renameKeepsExtensionDataProvider')]
    public function testRenameKeepsExtension(string $expected, string $filename, string $newFilename): void
    {
        $this->tester->mockCraftMethods('assets', [
            'getFolderById' => $this->make(VolumeFolder::class, [
                'getVolume' => $this->make(Volume::class, [
                    'getFs' => $this->make(Local::class),
                ]),
            ]),
        ]);

        $asset = $this->make(Asset::class, [
            'getFieldLayout' => null,
            'id' => 1,
            'folderId' => 2,
            'filename' => $filename,
        ]);
        $asset->newFilename = $newFilename;

        self::assertTrue($asset->beforeSave(false));
        self::assertSame("{folder:2}$expected", $asset->newLocation);
    }

    /**
     * @param string[] $permissions
     * @param int|false|null $tamperedVolumeId The volume ID to set after the asset is loaded, or `false` to leave it
     */
    #[DataProvider('canSaveDataProvider')]
    public function testCanSave(
        bool $expected,
        ?int $volumeId,
        int $folderId,
        ?string $newLocation,
        array $permissions,
        ?int $tamperedFolderId = null,
        ?int $newFolderId = null,
        int|false|null $tamperedVolumeId = false,
    ): void {
        $volumes = [
            1 => $this->make(Volume::class, ['id' => 1, 'uid' => 'volume-a', 'getFs' => $this->make(Local::class)]),
            2 => $this->make(Volume::class, ['id' => 2, 'uid' => 'volume-b', 'getFs' => $this->make(Local::class)]),
            // A real volume that shares the temporary upload filesystem
            3 => $this->make(Volume::class, ['id' => 3, 'uid' => 'volume-c', 'getFs' => $this->make(Temp::class)]),
        ];
        $this->tester->mockCraftMethods('volumes', [
            'getVolumeById' => fn (int $id) => $volumes[$id] ?? null,
        ]);

        $folders = [
            10 => new VolumeFolder(['id' => 10, 'volumeId' => 1, 'path' => '']),
            11 => new VolumeFolder(['id' => 11, 'volumeId' => 1, 'path' => 'sub/']),
            20 => new VolumeFolder(['id' => 20, 'volumeId' => 2, 'path' => '']),
            50 => new VolumeFolder(['id' => 50, 'volumeId' => 3, 'path' => '']),
            30 => new VolumeFolder(['id' => 30, 'volumeId' => null, 'path' => 'user_5/']),
            40 => new VolumeFolder(['id' => 40, 'volumeId' => null, 'path' => 'user_6/']),
        ];
        $this->tester->mockCraftMethods('assets', [
            'getFolderById' => fn (int $id): ?VolumeFolder => $folders[$id] ?? null,
            'getUserTemporaryUploadFolder' => $folders[30],
        ]);

        $user = $this->make(User::class, [
            'id' => 5,
            'admin' => false,
            'can' => fn (string $permission): bool => in_array($permission, $permissions, true),
        ]);

        $asset = new Asset([
            'id' => 100,
            'volumeId' => $volumeId,
            'folderId' => $folderId,
            'uploaderId' => 5,
            'filename' => 'foo.txt',
        ]);
        $asset->newLocation = $newLocation;
        $asset->newFolderId = $newFolderId;

        if ($tamperedFolderId !== null) {
            $asset->folderId = $tamperedFolderId;
        }

        if ($tamperedVolumeId !== false) {
            $asset->setVolumeId($tamperedVolumeId);
        }

        self::assertSame($expected, $asset->canSave($user));
    }

    public static function canSaveDataProvider(): array
    {
        return [
            'own temp upload' => [true, null, 30, null, []],
            'own temp upload, renamed' => [true, null, 30, '{folder:30}bar.txt', []],
            'own temp upload, moved to a volume without permission' => [false, null, 30, '{folder:20}foo.txt', []],
            'own temp upload, moved to a volume with permission' => [true, null, 30, '{folder:20}foo.txt', ['saveAssets:volume-b']],
            'own temp upload, moved to another user’s temp folder' => [false, null, 30, '{folder:40}foo.txt', []],
            'own temp upload, invalid location' => [false, null, 30, 'foo.txt', []],
            'own asset, no permission' => [false, 1, 10, null, []],
            'own asset' => [true, 1, 10, null, ['saveAssets:volume-a']],
            'own asset, moved within its volume' => [true, 1, 10, '{folder:11}foo.txt', ['saveAssets:volume-a']],
            'own asset, moved to another volume without permission' => [false, 1, 10, '{folder:20}foo.txt', ['saveAssets:volume-a']],
            'own asset, moved to another volume with permission' => [true, 1, 10, '{folder:20}foo.txt', ['saveAssets:volume-a', 'saveAssets:volume-b']],
            'own asset, moved to own temp folder' => [true, 1, 10, '{folder:30}foo.txt', ['saveAssets:volume-a']],
            'own asset, folder changed to another volume without permission' => [false, 1, 10, null, ['saveAssets:volume-a'], 20],
            'own temp upload, folder changed to a volume without permission' => [false, null, 30, null, [], 20],
            'own temp upload, folder changed to another user’s temp folder' => [false, null, 30, null, [], 40],
            'own temp upload, folder and location changed to another user’s temp folder' => [false, null, 30, '{folder:40}foo.txt', [], 40],
            'own temp upload, new folder ID in a volume without permission' => [false, null, 30, null, [], null, 20],
            'own temp upload, new folder ID with permission' => [true, null, 30, null, ['saveAssets:volume-b'], null, 20],
            'own temp upload, permitted location but new folder ID without permission' => [false, null, 30, '{folder:20}foo.txt', ['saveAssets:volume-b'], null, 10],
            'own asset, permitted location but new folder ID without permission' => [false, 1, 10, '{folder:11}foo.txt', ['saveAssets:volume-a'], null, 20],
            'own asset in a volume sharing the temporary upload filesystem, no permission' => [false, 3, 50, null, []],
            'own asset in a volume sharing the temporary upload filesystem' => [true, 3, 50, null, ['saveAssets:volume-c']],
            'own temp upload, volume changed to one sharing the temporary upload filesystem' => [false, null, 30, '{folder:50}foo.txt', [], null, null, 3],
            'own asset, volume changed to a permitted one' => [false, 1, 10, null, ['saveAssets:volume-b'], null, null, 2],
            'own asset, volume changed to the temporary volume' => [false, 1, 10, null, [], null, null, null],
            'own asset, moved to another volume with its volume ID' => [true, 1, 10, null, ['saveAssets:volume-a', 'saveAssets:volume-b'], null, 20, 2],
        ];
    }

    public static function renameKeepsExtensionDataProvider(): array
    {
        return [
            ['Test-Renamed.pdf', 'Test.pdf', 'Test-Renamed'],
            ['Test-Renamed.pdf', 'Test.pdf', 'Test-Renamed.'],
            ['Test-Renamed.PDF', 'Test.PDF', 'Test-Renamed'],
            ['Test-Renamed.txt', 'Test.pdf', 'Test-Renamed.txt'],
            ['Test-Renamed', 'Test', 'Test-Renamed'],
        ];
    }
}
