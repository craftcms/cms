<?php

/**
 * Creates the “History” volume with nested folders and files for the asset index tests:
 *
 * - red-root.txt
 * - blue-root.txt
 * - Animals
 *   - Cats
 *     - red-cat.txt
 *     - blue-cat.txt
 * - Plants
 *   - red-plant.txt
 *
 * Run it with `craft exec "require '<path>'"`.
 */

use craft\elements\Asset;
use craft\fs\Local;
use craft\helpers\FileHelper;
use craft\models\Volume;
use craft\models\VolumeFolder;

// Files from earlier runs outlive the database restore
$path = Craft::getAlias('@storage/history-volume');
FileHelper::removeDirectory($path);

$fsService = Craft::$app->getFs();
$fs = $fsService->createFilesystem([
    'type' => Local::class,
    'name' => 'History',
    'handle' => 'history',
    'hasUrls' => false,
    'settings' => [
        'path' => $path,
    ],
]);

if (!$fsService->saveFilesystem($fs)) {
    throw new Exception('Couldn’t save the History filesystem.');
}

$volume = new Volume([
    'name' => 'History',
    'handle' => 'history',
    'fsHandle' => 'history',
]);

if (!Craft::$app->getVolumes()->saveVolume($volume)) {
    throw new Exception('Couldn’t save the History volume.');
}

$assetsService = Craft::$app->getAssets();
$rootFolder = $assetsService->getRootFolderByVolumeId($volume->id);

$createFolder = function (string $name, VolumeFolder $parent) use ($assetsService, $volume): VolumeFolder {
    $folder = new VolumeFolder([
        'name' => $name,
        'parentId' => $parent->id,
        'volumeId' => $volume->id,
        'path' => $parent->path . $name . '/',
    ]);
    $assetsService->createFolder($folder);
    return $folder;
};

$createFile = function (string $filename, VolumeFolder $folder): void {
    $tempPath = tempnam(sys_get_temp_dir(), 'asset');
    file_put_contents($tempPath, $filename);

    $asset = new Asset();
    $asset->tempFilePath = $tempPath;
    $asset->setFilename($filename);
    $asset->newFolderId = $folder->id;
    $asset->setVolumeId($folder->volumeId);
    $asset->setScenario(Asset::SCENARIO_CREATE);

    if (!Craft::$app->getElements()->saveElement($asset)) {
        throw new Exception("Couldn’t save $filename: " . implode(' ', $asset->getFirstErrors()));
    }
};

$animals = $createFolder('Animals', $rootFolder);
$cats = $createFolder('Cats', $animals);
$plants = $createFolder('Plants', $rootFolder);

$createFile('red-root.txt', $rootFolder);
$createFile('blue-root.txt', $rootFolder);
$createFile('red-cat.txt', $cats);
$createFile('blue-cat.txt', $cats);
$createFile('red-plant.txt', $plants);
