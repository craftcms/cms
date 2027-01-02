<?php

declare(strict_types=1);

use CraftCms\Cms\ProjectConfig\ProjectConfig as ProjectConfigService;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use CraftCms\Cms\Utility\Utilities\ProjectConfig;

function projectConfigUi(): array
{
    return app(UiResolver::class)->resolve(ProjectConfig::ui(), new UiContext)->jsonSerialize();
}

/** @return list<string> */
function uidsIn(array $nodes): array
{
    return array_merge(...array_map(
        fn (array $node): array => [$node['uid'] ?? '', ...uidsIn($node['children'] ?? [])],
        $nodes,
    ));
}

it('offers to reapply everything when nothing is pending', function (): void {
    app(ProjectConfigService::class)->regenerateExternalConfig();

    $uids = uidsIn(projectConfigUi()['nodes']);

    expect(array_column(projectConfigUi()['nodes'], 'uid'))->toBe(['changes', 'rebuild', 'loaded'])
        ->and($uids)->toContain('changes-none', 'reapply', 'rebuild-form', 'download')
        ->not->toContain('changes-diff');
});

it('leaves out rebuilding when the config is read-only', function (): void {
    app(ProjectConfigService::class)->readOnly = true;

    expect(array_column(projectConfigUi()['nodes'], 'uid'))->toBe(['changes', 'loaded']);
});

it('shows the loaded config as YAML to highlight', function (): void {
    $loaded = collect(uidsIn(projectConfigUi()['nodes']));
    $config = collect(projectConfigUi()['nodes'][2]['children'])->firstWhere('uid', 'loaded-config');

    expect($loaded)->toContain('loaded-config')
        ->and($config['props']['html'])->toContain('<code class="language-yaml">')
        ->and($config['props']['inert'])->toBeFalse();
});
