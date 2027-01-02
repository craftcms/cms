<?php

declare(strict_types=1);

use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Assets;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\Field\Entries;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Ui\NodePayload;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;

/** @return array<string, mixed> The resolved `sources` control props. */
function sourcesProps(string $type, array $settings = []): array
{
    $field = Fields::createField(['type' => $type, 'settings' => $settings]);
    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);

    foreach (flattenUiNodes(array_map(fn (NodePayload $node): array => $node->jsonSerialize(), $payload->nodes)) as $node) {
        if (($node['control']['path'] ?? null) === ['settings', 'sources']) {
            return $node['control']['props'];
        }
    }

    throw new RuntimeException('No sources control in the UI.');
}

it('gives the sources field an All option storing a single token', function (string $type): void {
    $props = sourcesProps($type);

    expect($props)->toHaveKey('allLabel')
        ->and($props['allValue'])->toBe(BaseRelationField::ALL_SOURCES)
        ->and($props['allMode'])->toBe('singleValue');
})->with(['assets' => Assets::class, 'entries' => Entries::class]);

it('promotes an element type’s own “All” source to the All checkbox', function (): void {
    $props = sourcesProps(Entries::class);

    // Entries define an `*` source labelled "All entries"; it becomes the All
    // checkbox rather than rendering as a second option beside it.
    expect($props['allLabel'])->toBe('All entries')
        ->and(array_column($props['options'], 'value'))
        ->not->toContain(BaseRelationField::ALL_SOURCES);
});

it('lists a custom source saved without a label', function (): void {
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*'],
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:unlabeled', 'condition' => Entry::createCondition()->getConfig()],
    ]);

    expect(sourcesProps(Entries::class)['options'])
        ->toContain(['label' => '', 'value' => 'custom:unlabeled']);
});

it('falls back to “All” for element types with no such source', function (): void {
    // Assets sources are volumes only — no `*` entry to borrow a label from.
    expect(sourcesProps(Assets::class)['allLabel'])->toBe('All');
});

it('round-trips a field set to all sources', function (string $type): void {
    // The stored value is the token, not an enumeration — so sources added
    // later stay included.
    $field = Fields::createField(['type' => $type, 'settings' => ['sources' => '*']]);

    expect($field->sources)->toBe(BaseRelationField::ALL_SOURCES);

    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);

    expect($payload->values['settings']['sources'])->toBe([BaseRelationField::ALL_SOURCES]);
})->with(['assets' => Assets::class, 'entries' => Entries::class]);

it('leaves single-source fields alone', function (): void {
    $field = Fields::createField(Assets::class);
    $field->allowMultipleSources = false;
    $context = new UiContext(namespace: 'settings');
    $payload = app(UiResolver::class)->resolve($field->settingsUi($context), $context);

    $source = collect(flattenUiNodes(array_map(fn (NodePayload $node): array => $node->jsonSerialize(), $payload->nodes)))
        ->first(fn (array $node): bool => ($node['control']['path'] ?? null) === ['settings', 'source']);

    expect($source)->not->toBeNull()
        ->and($source['control']['props'])->not->toHaveKey('allLabel');
});
