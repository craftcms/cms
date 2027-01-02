<?php

declare(strict_types=1);

use CraftCms\Cms\Cp\Settings;
use CraftCms\Cms\Support\CmsAssets;
use CraftCms\Cms\Support\File;

use function CraftCms\Cms\t;

beforeEach(fn () => app(Settings::class)->remove('Extend', 'mcp', 'graphql'));

it('adds settings lazily for the current mode', function () {
    $settings = app(Settings::class);
    $resolved = false;
    $settings->registerSetting('Modules', 'normal', function (Settings $settings) use (&$resolved) {
        $resolved = $settings === app(Settings::class);

        return ['label' => 'Normal'];
    });
    $settings->registerReadOnlySetting('Modules', 'readonly', fn (): array => ['label' => 'Readonly']);

    expect($resolved)->toBeFalse()
        ->and($settings->apply([], false))->toBe(['Modules' => ['normal' => ['label' => 'Normal']]])
        ->and($resolved)->toBeTrue()
        ->and($settings->apply([], true))->toBe(['Modules' => ['readonly' => ['label' => 'Readonly']]]);
});

it('preserves section and item registration order', function () {
    $settings = app(Settings::class);
    $settings->registerSetting('Modules', 'first', fn (): array => ['label' => 'First']);
    $settings->registerSetting('Modules', 'second', fn (): array => ['label' => 'Second']);
    $settings->registerSetting('Plugins', 'plugin', fn (): array => ['label' => 'Plugin']);

    expect($settings->apply([], false))->toBe([
        'Modules' => [
            'first' => ['label' => 'First'],
            'second' => ['label' => 'Second'],
        ],
        'Plugins' => ['plugin' => ['label' => 'Plugin']],
    ]);
});

it('rejects duplicate and invalid settings', function () {
    $settings = app(Settings::class);
    $settings->registerSetting('Modules', 'plugin', fn (): array => ['label' => 'Plugin']);

    expect(fn () => $settings->registerSetting('Modules', 'plugin', fn (): array => ['label' => 'Plugin']))
        ->toThrow(InvalidArgumentException::class);

    $settings->registerSetting('Modules', 'invalid', fn (): array => ['label' => null]);

    expect(fn () => $settings->apply([], false))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects settings that overwrite an existing item', function () {
    $settings = app(Settings::class);
    $settings->registerSetting('System', 'general', fn (): array => ['label' => 'General']);

    expect(fn () => $settings->apply(['System' => ['general' => ['label' => 'General']]], false))
        ->toThrow(InvalidArgumentException::class);
});

it('resolves section labels for the current locale', function () {
    $locale = app()->getLocale();
    $settings = app(Settings::class);
    $settings->registerSetting('System', 'plugin', fn (): array => ['label' => 'Plugin']);
    app()->setLocale('fr');

    try {
        expect($settings->apply([], false))->toHaveKey(t('System'));
    } finally {
        app()->setLocale($locale);
    }
});

it('lists sections that plugins register after Craft’s own', function () {
    $settings = app(Settings::class);
    $settings->registerSetting('Modules', 'module', fn (): array => ['label' => 'Module']);

    expect(array_keys($settings->all()))->toBe([t('System'), t('Content'), t('Extend'), 'Modules']);

    $settings->registerSetting('Plugins', 'plugin', fn (): array => ['label' => 'Plugin']);

    expect(array_keys($settings->all()))->toBe([t('System'), t('Content'), t('Extend'), t('Plugins'), 'Modules']);
});

it('draws plain icon names in the light style when Craft ships one', function () {
    $lightIcon = CmsAssets::resourcesPath('icons/light/settings-test-light.svg');
    File::ensureDirectoryExists(dirname($lightIcon));
    File::put($lightIcon, '<svg></svg>');
    $this->beforeApplicationDestroyed(fn () => File::delete($lightIcon));

    $settings = app(Settings::class);
    $settings->registerSetting('Modules', 'light', fn (): array => ['label' => 'Light', 'iconName' => 'settings-test-light']);
    $settings->registerSetting('Modules', 'solid', fn (): array => ['label' => 'Solid', 'iconName' => 'settings-test-solid']);
    $settings->registerSetting('Modules', 'variant', fn (): array => ['label' => 'Variant', 'iconName' => 'solid/settings-test-light']);

    expect(array_column($settings->all()['Modules'], 'iconName'))->toBe([
        'light/settings-test-light',
        'settings-test-solid',
        'solid/settings-test-light',
    ]);
});
