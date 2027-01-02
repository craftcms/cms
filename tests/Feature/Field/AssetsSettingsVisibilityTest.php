<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;

/**
 * Maps every setting in a resolved Assets UI to whether it renders.
 *
 * @param  list<NodePayload>  $nodes
 * @return array<string, bool>
 */
function visibilityByName(array $nodes, bool $inheritedHidden = false): array
{
    $visibility = [];

    foreach ($nodes as $node) {
        $hidden = $inheritedHidden || ($node->props['hidden'] ?? false);

        if ($node->control !== null) {
            $visibility[end($node->control->path)] = ! $hidden;

            continue;
        }

        if ($node->children !== null && $node->children !== []) {
            $visibility = [...$visibility, ...visibilityByName($node->children, $hidden)];
        }
    }

    return $visibility;
}

/** @return array<string, bool> */
function assetsSettingsVisibility(array $settings = []): array
{
    $field = Fields::createField(['type' => Assets::class, 'settings' => $settings]);
    $context = new UiContext(namespace: 'settings');

    return visibilityByName(
        app(UiResolver::class)->resolve($field->settingsUi($context), $context)->nodes,
    );
}

it('shows the unrestricted location settings by default', function (): void {
    $visible = assetsSettingsVisibility();

    expect($visible)
        ->toMatchArray([
            'sources' => true,
            'defaultUploadLocationSource' => true,
            'defaultUploadLocationSubpath' => true,
            'restrictedLocationSource' => false,
            'restrictedLocationSubpath' => false,
            'allowSubfolders' => false,
            'restrictedDefaultUploadSubpath' => false,
        ]);
});

it('swaps to the restricted location settings when restrictLocation is on', function (): void {
    $visible = assetsSettingsVisibility(['restrictLocation' => true]);

    expect($visible)
        ->toMatchArray([
            'restrictedLocationSource' => true,
            'restrictedLocationSubpath' => true,
            'allowSubfolders' => true,
            'sources' => false,
            'defaultUploadLocationSource' => false,
            'defaultUploadLocationSubpath' => false,
        ]);
});

it('only shows the restricted upload subpath once subfolders are allowed', function (): void {
    expect(assetsSettingsVisibility(['restrictLocation' => true])['restrictedDefaultUploadSubpath'])
        ->toBeFalse()
        ->and(assetsSettingsVisibility([
            'restrictLocation' => true,
            'allowSubfolders' => true,
        ])['restrictedDefaultUploadSubpath'])->toBeTrue()
        // Subfolders alone aren't enough — the whole restricted block is hidden.
        ->and(assetsSettingsVisibility(['allowSubfolders' => true])['restrictedDefaultUploadSubpath'])
        ->toBeFalse();
});

it('only shows the search input setting when the field draws from one place', function (): void {
    expect(assetsSettingsVisibility()['showSearchInput'])->toBeFalse()
        ->and(assetsSettingsVisibility(['sources' => '*'])['showSearchInput'])->toBeFalse()
        ->and(assetsSettingsVisibility(['sources' => ['volume:a', 'volume:b']])['showSearchInput'])->toBeFalse()
        ->and(assetsSettingsVisibility(['sources' => ['volume:a']])['showSearchInput'])->toBeTrue()
        ->and(assetsSettingsVisibility(['restrictLocation' => true])['showSearchInput'])->toBeTrue();
});

it('keeps hidden settings in the payload so their values still post', function (): void {
    $field = Fields::createField(['type' => Assets::class, 'settings' => [
        'restrictLocation' => false,
        'restrictedLocationSubpath' => 'kept/while/hidden',
    ]]);
    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);

    expect(assetsSettingsVisibility()['restrictedLocationSubpath'])->toBeFalse()
        ->and($payload->values['settings']['restrictedLocationSubpath'])->toBe('kept/while/hidden');
});
