<?php

/**
 * Creates the “History” volume with nested folders for the element index history tests:
 *
 * - Animals
 *   - Cats
 * - Plants
 *
 * Run it with `craft exec "require '<path>'"`.
 */

use craft\fs\Local;
use craft\models\Volume;
use craft\models\VolumeFolder;

$fsService = Craft::$app->getFs();
$fs = $fsService->createFilesystem([
    'type' => Local::class,
    'name' => 'History',
    'handle' => 'history',
    'hasUrls' => false,
    'settings' => [
        'path' => Craft::getAlias('@storage/history-volume'),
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

$animals = $createFolder('Animals', $rootFolder);
$createFolder('Cats', $animals);
$createFolder('Plants', $rootFolder);
