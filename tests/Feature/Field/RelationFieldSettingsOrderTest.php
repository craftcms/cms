<?php

declare(strict_types=1);

use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;

/**
 * Flattens a resolved settings UI to the setting names in render order.
 * Group children are prefixed with the group's UID so nesting stays visible.
 *
 * @param  list<NodePayload>  $nodes
 * @return list<string>
 */
function settingNames(array $nodes, string $prefix = ''): array
{
    $names = [];

    foreach ($nodes as $node) {
        if ($node->control !== null) {
            $names[] = $prefix.end($node->control->path);

            continue;
        }

        $uid = $node->uid ?? 'node';

        if ($node->children === null || $node->children === []) {
            $names[] = $prefix.$uid;

            continue;
        }

        $names = [...$names, ...settingNames($node->children, "$prefix$uid/")];
    }

    return $names;
}

/** @return list<string> */
function settingsUiOrder(string $type): array
{
    $context = new UiContext(namespace: 'settings');

    return settingNames(
        app(UiResolver::class)->resolve(Fields::createField($type)->settingsUi($context), $context)->nodes,
    );
}

it('orders the Assets field settings the way Craft 5 did', function (): void {
    // Mirrors `_components/fieldtypes/Assets/settings.twig` in Craft 5.
    expect(settingsUiOrder(Assets::class))->toBe([
        'restrictLocation',
        // Composed onto one row under an “Asset Location” label. The prefix is
        // this test's tree notation — the setting names themselves are
        // unchanged, since Group children resolve at the parent namespace.
        'asset-location-settings/restricted-location/restrictedLocationSource',
        'asset-location-settings/restricted-location/restrictedLocationSubpath',
        'asset-location-settings/allowSubfolders',
        'asset-location-settings/asset-subfolder-settings/restrictedDefaultUploadSubpath',
        'asset-location-settings/sources',
        'asset-location-settings/default-upload-location/defaultUploadLocationSource',
        'asset-location-settings/default-upload-location/defaultUploadLocationSubpath',
        'asset-location-separator',
        'selectionCondition',
        'showUnpermittedVolumes',
        'allowUploads',
        'minRelations',
        'maxRelations',
        'defaultPlacement',
        'viewMode',
        'relation-thumb-size-settings/list',
        'selectionLabel',
        'asset-search-settings/showSearchInput',
        'validateRelatedElements',
        'preview-mode-separator',
        'previewMode',
        'relation-advanced-settings/allowSelfRelations',
    ]);
});

it('omits Maintain hierarchy and Branch Limit from the Assets field', function (): void {
    // Craft 5 never rendered the `maintainHierarchy` block for Assets, and kept
    // Branch Limit permanently hidden as a result.
    expect(settingsUiOrder(Assets::class))
        ->not->toContain('maintainHierarchy')
        ->not->toContain('branchLimit');
});

it('leaves the shared relation field settings order untouched', function (): void {
    // Entries still appends its own settings after the base UI (and so after
    // the Advanced group) — the same drift Assets had. Recorded as-is so this
    // refactor is provably order-neutral for every other relation field.
    expect(settingsUiOrder(Entries::class))->toBe([
        'sources',
        'selectionCondition',
        'maintainHierarchy',
        'minRelations',
        'maxRelations',
        'branchLimit',
        'defaultPlacement',
        'viewMode',
        'relation-thumb-size-settings/list',
        'selectionLabel',
        'showSearchInput',
        'validateRelatedElements',
        'relation-advanced-settings/allowSelfRelations',
        'showUnpermittedSections',
    ]);
});
