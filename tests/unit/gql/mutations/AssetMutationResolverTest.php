<?php

/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace crafttests\unit\gql\mutations;

use Codeception\Attribute\DataProvider;
use Craft;
use craft\elements\Asset as AssetElement;
use craft\gql\resolvers\mutations\Asset;
use craft\models\Volume as VolumeModel;
use craft\models\VolumeFolder;
use craft\records\Volume;
use craft\services\Assets;
use craft\services\Elements;
use craft\services\Volumes;
use craft\test\TestCase;
use GraphQL\Error\ClientAware;
use GraphQL\Type\Definition\ResolveInfo;
use Throwable;

class AssetMutationResolverTest extends TestCase
{
    /**
     * Test whether various argument combos set the correct scenario on the element.
     *
     * @throws Throwable
     */
    #[DataProvider('variousExceptionsProvider')]
    public function testVariousExceptions(array $arguments, string $exception): void
    {
        $resolver = $this->make(Asset::class, [
            'requireSchemaAction' => null,
            'saveElement' => new Asset(),
            'recursivelyNormalizeArgumentValues' => $arguments,
        ]);
        $resolver->setResolutionData('volume', new Volume(['id' => 1]));

        $folder = new VolumeFolder(['id' => 1, 'volumeId' => 1]);
        Craft::$app->set('assets', $this->make(Assets::class, [
            'getRootFolderByVolumeId' => $folder,
            'getFolderById' => $folder,
        ]));


        $this->expectExceptionMessage($exception);
        $resolver->saveAsset(null, $arguments, null, $this->make(ResolveInfo::class));
    }

    /**
     * Test that saving an asset with another volume’s mutation moves it to that volume’s root folder.
     */
    #[DataProvider('anotherVolumesMutationProvider')]
    public function testSavingAssetWithAnotherVolumesMutationMovesIt(array $arguments): void
    {
        $asset = new AssetElement(['id' => 5, 'volumeId' => 2, 'folderId' => 2, 'filename' => 'document.txt']);

        Craft::$app->set('elements', $this->make(Elements::class, [
            'getElementById' => $asset,
        ]));
        Craft::$app->set('volumes', $this->make(Volumes::class, [
            'getVolumeById' => new VolumeModel(['id' => 2, 'uid' => 'volume-2']),
        ]));
        Craft::$app->set('assets', $this->make(Assets::class, [
            'getRootFolderByVolumeId' => new VolumeFolder(['id' => 1, 'volumeId' => 1]),
        ]));

        $resolver = $this->make(Asset::class, [
            'requireSchemaAction' => null,
            'requireUserAuthorization' => null,
            'recursivelyNormalizeArgumentValues' => fn (ResolveInfo $resolveInfo, array $arguments): array => $arguments,
            'saveElement' => fn (AssetElement $element): AssetElement => $element,
        ]);
        $resolver->setResolutionData('volume', new Volume(['id' => 1, 'uid' => 'volume-1']));

        $resolver->saveAsset(null, $arguments, null, $this->make(ResolveInfo::class));

        self::assertSame(1, $asset->getVolumeId());
        self::assertSame(1, $asset->newFolderId);
        self::assertSame('Moved', $asset->title);
    }

    public static function anotherVolumesMutationProvider(): array
    {
        return [
            'without newFolderId' => [['id' => 5, 'title' => 'Moved']],
            'with a null newFolderId' => [['id' => 5, 'title' => 'Moved', 'newFolderId' => null]],
        ];
    }

    /**
     * Test that a disallowed extension produces an error that GraphQL shows to clients outside devMode.
     */
    #[DataProvider('disallowedExtensionProvider')]
    public function testDisallowedExtensionIsClientSafe(array $file): void
    {
        $resolver = $this->make(Asset::class, [
            'requireSchemaAction' => null,
        ]);
        $resolver->setResolutionData('volume', new Volume(['id' => 1]));

        $folder = new VolumeFolder(['id' => 1, 'volumeId' => 1]);
        Craft::$app->set('assets', $this->make(Assets::class, [
            'getRootFolderByVolumeId' => $folder,
            'getFolderById' => $folder,
        ]));

        try {
            $resolver->saveAsset(null, ['_file' => $file], null, $this->make(ResolveInfo::class));
            $this->fail('No exception was thrown.');
        } catch (ClientAware $e) {
            self::assertTrue($e->isClientSafe());
            self::assertSame('“exe” is not an allowed file extension.', $e->getMessage());
        }
    }

    public static function disallowedExtensionProvider(): array
    {
        return [
            'file data' => [['fileData' => 'data:text/plain;base64,SGVsbG8=', 'filename' => 'fake.exe']],
            'url' => [['url' => 'http://files.example.test/fake.exe']],
        ];
    }

    public static function variousExceptionsProvider(): array
    {
        return [
            [['filename' => 'fake.jpg'], 'Impossible to create an asset without providing a file'],
            [['filename' => 'fake.jpg', '_file' => ['fileData' => 'this is not real base64 data']], 'Invalid file data provided'],
        ];
    }
}
