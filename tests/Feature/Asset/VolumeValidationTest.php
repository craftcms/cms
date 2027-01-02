<?php

declare(strict_types=1);

use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Asset\Elements\Asset;
use CraftCms\Cms\Cms;
use CraftCms\Cms\Cp\FieldLayoutDesigner\FieldLayoutDesigner;
use CraftCms\Cms\Database\Table;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\Support\Facades\InputNamespace;
use Illuminate\Support\Facades\DB;
use Symfony\Component\DomCrawler\Crawler;

beforeEach(function (): void {
    Cms::config()->assets->tempUploadDisk = null;
    putenv('CRAFT_TEST_VOLUME_SUBPATH');
});

it('validates id and fieldLayoutId integer attributes', function (): void {
    $volume = new Volume([
        'id' => 5,
        'fieldLayoutId' => 2,
    ]);

    expect($volume->validate(['id', 'fieldLayoutId']))->toBeTrue()
        ->and($volume->errors()->isEmpty())->toBeTrue();

    $nullable = new Volume;

    expect($nullable->validate(['id', 'fieldLayoutId']))->toBeTrue()
        ->and($nullable->errors()->isEmpty())->toBeTrue();
});

it('trims and validates required and unique names', function (): void {
    insertVolumeValidationRow([
        'name' => 'Existing Name',
        'handle' => 'existingNameHandle',
    ]);

    $duplicate = new Volume([
        'name' => '  Existing Name  ',
    ]);

    expect($duplicate->validate(['name']))->toBeFalse()
        ->and($duplicate->name)->toBe('Existing Name')
        ->and($duplicate->errors()->has('name'))->toBeTrue();

    $required = new Volume([
        'name' => '   ',
    ]);

    expect($required->validate(['name']))->toBeFalse()
        ->and($required->name)->toBe('')
        ->and($required->errors()->has('name'))->toBeTrue();
});

it('trims and validates handles for required format reserved words and uniqueness', function (): void {
    insertVolumeValidationRow([
        'name' => 'Existing Handle Name',
        'handle' => 'existingHandle',
    ]);

    $duplicate = new Volume([
        'handle' => '  existingHandle  ',
    ]);

    expect($duplicate->validate(['handle']))->toBeFalse()
        ->and($duplicate->handle)->toBe('existingHandle')
        ->and($duplicate->errors()->has('handle'))->toBeTrue();

    $reserved = new Volume([
        'handle' => 'temp',
    ]);

    expect($reserved->validate(['handle']))->toBeFalse()
        ->and($reserved->errors()->has('handle'))->toBeTrue();

    $invalidFormat = new Volume([
        'handle' => 'bad-handle',
    ]);

    expect($invalidFormat->validate(['handle']))->toBeFalse()
        ->and($invalidFormat->errors()->has('handle'))->toBeTrue();

    $required = new Volume([
        'handle' => '   ',
    ]);

    expect($required->validate(['handle']))->toBeFalse()
        ->and($required->handle)->toBe('')
        ->and($required->errors()->has('handle'))->toBeTrue();
});

it('allows duplicate name and handle values from soft deleted volumes', function (): void {
    insertVolumeValidationRow([
        'name' => 'Soft Deleted Name',
        'handle' => 'softDeletedHandle',
        'dateDeleted' => now(),
    ]);

    $name = new Volume([
        'name' => 'Soft Deleted Name',
    ]);

    expect($name->validate(['name']))->toBeTrue()
        ->and($name->errors()->has('name'))->toBeFalse();

    $handle = new Volume([
        'handle' => 'softDeletedHandle',
    ]);

    expect($handle->validate(['handle']))->toBeTrue()
        ->and($handle->errors()->has('handle'))->toBeFalse();
});

it('validates the disk for required invalid references and internal disks', function (): void {
    $required = new Volume;

    expect($required->validate(['disk']))->toBeFalse()
        ->and($required->errors()->has('disk'))->toBeTrue();

    $invalid = new Volume([
        'disk' => 'missing-filesystem',
    ]);

    expect($invalid->validate(['disk']))->toBeFalse()
        ->and($invalid->errors()->has('disk'))->toBeTrue();

    config()->set('filesystems.disks.validation-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/volume-validation/validation-disk'),
    ]);

    $valid = new Volume([
        'disk' => 'validation-disk',
    ]);

    expect($valid->validate(['disk']))->toBeTrue()
        ->and($valid->errors()->has('disk'))->toBeFalse();

    config()->set('filesystems.disks.craft-tmp', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/volume-validation/craft-tmp'),
    ]);

    $internal = new Volume([
        'disk' => 'craft-tmp',
    ]);

    expect($internal->validate(['disk']))->toBeFalse()
        ->and($internal->errors()->has('disk'))->toBeTrue();
});

it('rejects the temp upload filesystem target for the disk', function (): void {
    config()->set('filesystems.disks.temp-reserved', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/volume-validation/temp-reserved'),
    ]);
    Cms::config()->assets->tempUploadDisk = 'temp-reserved';

    $volumeFs = new Volume([
        'disk' => 'temp-reserved',
    ]);

    expect($volumeFs->validate(['disk']))->toBeFalse()
        ->and($volumeFs->errors()->has('disk'))->toBeTrue();
});

it('requires subpath for shared filesystems and rejects overlapping roots', function (): void {
    config()->set('filesystems.disks.shared-validation-disk', [
        'driver' => 'local',
        'root' => storage_path('framework/testing/volume-validation/shared-validation-disk'),
    ]);

    insertVolumeValidationRow([
        'name' => 'Existing Shared',
        'handle' => 'existingShared',
        'disk' => 'shared-validation-disk',
        'subpath' => 'foo/bar',
    ]);

    $missingSubpath = new Volume([
        'name' => 'Missing Subpath',
        'handle' => 'missingSubpath',
        'disk' => 'shared-validation-disk',
    ]);

    expect($missingSubpath->validate(['subpath']))->toBeFalse()
        ->and($missingSubpath->errors()->has('subpath'))->toBeTrue();

    $missingEnvironmentSubpath = new Volume([
        'name' => 'Missing Environment Subpath',
        'handle' => 'missingEnvironmentSubpath',
        'disk' => 'shared-validation-disk',
        'subpath' => '$CRAFT_TEST_VOLUME_SUBPATH',
    ]);

    expect($missingEnvironmentSubpath->validate(['subpath']))->toBeFalse()
        ->and($missingEnvironmentSubpath->errors()->has('subpath'))->toBeTrue();

    $overlap = new Volume([
        'name' => 'Overlap',
        'handle' => 'overlap',
        'disk' => 'shared-validation-disk',
        'subpath' => 'foo',
    ]);

    expect($overlap->validate(['subpath']))->toBeFalse()
        ->and($overlap->errors()->has('subpath'))->toBeTrue();

    $valid = new Volume([
        'name' => 'Non Overlap',
        'handle' => 'nonOverlap',
        'disk' => 'shared-validation-disk',
        'subpath' => 'baz/qux',
    ]);

    expect($valid->validate(['subpath']))->toBeTrue()
        ->and($valid->errors()->has('subpath'))->toBeFalse();
});

it('propagates invalid field layout errors to fieldLayout prefixed keys', function (?string $namespace, array $path): void {
    $volume = new Volume([
        'name' => 'Layout Volume',
        'handle' => 'layoutVolume',
    ]);

    $fieldLayout = new FieldLayout([
        'type' => Asset::class,
    ]);
    $fieldLayout->setGeneratedFields([
        [
            'name' => 'Reserved',
            'handle' => 'alt',
            'template' => '{{ object.id }}',
        ],
    ]);

    $volume->setFieldLayout($fieldLayout);

    expect($volume->validate(['fieldLayout']))->toBeFalse()
        ->and($volume->errors()->has('fieldLayout.customFields'))->toBeTrue();

    $html = InputNamespace::with($namespace, fn () => app(FieldLayoutDesigner::class)->generatedFieldsTableHtml($fieldLayout));
    $payload = json_decode(new Crawler($html)->filter('craft-generated-fields-table')->attr('data-payload'), true, flags: JSON_THROW_ON_ERROR);
    expect($payload['errors'])->toContain([
        'path' => [...$path, 'generatedFields', '0', 'handle'],
        'messages' => $fieldLayout->errors()->get('generatedFields.'.$fieldLayout->getGeneratedFields()[0]['uid'].'.handle'),
    ])
        ->and($fieldLayout->getConfig()['generatedFields'][0]['handle'])->toBe('alt');
})->with([
    'without a namespace' => [null, []],
    'with a nested namespace' => ['settings[layout]', ['settings', 'layout']],
]);

function insertVolumeValidationRow(array $overrides = []): void
{
    static $counter = 1;

    DB::table(Table::VOLUMES)->insert(array_merge([
        'name' => "Volume {$counter}",
        'handle' => "volume{$counter}",
        'disk' => 'default-validation-disk',
        'subpath' => null,
        'titleTranslationMethod' => 'site',
        'titleTranslationKeyFormat' => null,
        'altTranslationMethod' => 'none',
        'altTranslationKeyFormat' => null,
        'sortOrder' => $counter,
        'dateCreated' => now(),
        'dateUpdated' => now(),
        'dateDeleted' => null,
        'uid' => sprintf('00000000-0000-4000-8000-%012d', $counter),
    ], $overrides));

    $counter++;
}
