<?php

declare(strict_types=1);

use CraftCms\Cms\Dashboard\DashboardCustomizer;
use CraftCms\Cms\Dashboard\Widgets\CraftSupport;
use CraftCms\Cms\Dashboard\Widgets\Feed;
use CraftCms\Cms\Dashboard\Widgets\QuickPost;
use CraftCms\Cms\Dashboard\Widgets\RecentEntries;

beforeEach(function () {
    $this->customizer = new DashboardCustomizer;
    $this->defaults = [
        'recent-entries' => ['type' => RecentEntries::class, 'settings' => ['limit' => 10, 'condition' => ['rules' => ['a', 'b']]]],
        'craft-support' => ['type' => CraftSupport::class],
        'craft-news' => ['type' => Feed::class, 'settings' => ['url' => 'https://craftcms.com/news.rss', 'title' => 'Craft News', 'limit' => 5]],
    ];
});

/** The resolved widgets as the builder would post them back, edited by `$edit`. */
function editedWidgets(array $resolved, ?Closure $edit = null): array
{
    $widgets = [];

    foreach ($resolved as $key => $widget) {
        $widgets[] = ['key' => $key, ...$widget];
    }

    return $edit ? $edit($widgets) : $widgets;
}

function visibleKeys(array $resolved): array
{
    return array_keys(array_filter($resolved, fn (array $widget) => ! $widget['hidden']));
}

it('saves nothing when nothing was edited', function () {
    $resolved = $this->customizer->resolve($this->defaults);

    expect($this->customizer->diff($resolved, editedWidgets($resolved)))->toBe([]);
});

it('keeps a reordered dashboard’s order, with widgets added to the defaults later after it', function () {
    $diff = $this->customizer->diff(
        $this->customizer->resolve($this->defaults),
        editedWidgets($this->customizer->resolve($this->defaults), fn (array $widgets) => [$widgets[2], $widgets[0], $widgets[1]]),
    );

    expect($diff)->toBe(['order' => ['craft-news', 'recent-entries', 'craft-support']]);

    $later = ['about-craft' => ['type' => 'AboutCraft'], ...$this->defaults];

    expect(visibleKeys($this->customizer->resolve($later, $diff)))
        ->toBe(['craft-news', 'recent-entries', 'craft-support', 'about-craft']);
});

it('keeps a removed widget hidden when the defaults change it', function () {
    $resolved = $this->customizer->resolve($this->defaults);
    $diff = $this->customizer->diff($resolved, editedWidgets($resolved, function (array $widgets) {
        $widgets[1]['hidden'] = true;

        return $widgets;
    }));

    expect($diff)->toBe(['widgets' => ['craft-support' => ['hidden' => true]]]);

    $this->defaults['craft-support']['colspan'] = 2;

    expect(visibleKeys($this->customizer->resolve($this->defaults, $diff)))->toBe(['recent-entries', 'craft-news']);
});

it('saves only the settings that changed, so the defaults’ other settings still come through', function () {
    $resolved = $this->customizer->resolve($this->defaults);
    $diff = $this->customizer->diff($resolved, editedWidgets($resolved, function (array $widgets) {
        $widgets[2]['settings']['limit'] = 3;
        $widgets[0]['settings']['condition'] = ['rules' => ['c']];

        return $widgets;
    }));

    expect($diff)->toBe(['widgets' => [
        'recent-entries' => ['settings' => ['condition' => ['rules' => ['c']]]],
        'craft-news' => ['settings' => ['limit' => 3]],
    ]]);

    $this->defaults['craft-news']['settings']['title'] = 'Craft CMS News';
    $this->defaults['recent-entries']['settings']['condition'] = ['rules' => ['a', 'b', 'd']];
    $resolved = $this->customizer->resolve($this->defaults, $diff);

    expect($resolved['craft-news']['settings'])->toBe(['url' => 'https://craftcms.com/news.rss', 'title' => 'Craft CMS News', 'limit' => 3])
        ->and($resolved['recent-entries']['settings']['condition'])->toBe(['rules' => ['c']]);
});

it('lets a user group’s dashboard undo what the default dashboard changes', function () {
    $default = ['widgets' => ['craft-support' => ['hidden' => true], 'craft-news' => ['colspan' => 2]]];
    $inherited = $this->customizer->resolve($this->defaults, $default);

    $group = $this->customizer->diff($inherited, editedWidgets($inherited, function (array $widgets) {
        $widgets[1]['hidden'] = false;

        return $widgets;
    }));

    expect($group)->toBe(['widgets' => ['craft-support' => ['hidden' => false]]]);

    $resolved = $this->customizer->resolve($this->defaults, $default, $group);

    expect(visibleKeys($resolved))->toBe(['recent-entries', 'craft-support', 'craft-news'])
        ->and($resolved['craft-news']['colspan'])->toBe(2);
});

it('follows the default dashboard’s order for widgets a user group’s order leaves out', function () {
    $default = ['order' => ['craft-news', 'recent-entries', 'craft-support']];
    $group = ['order' => ['craft-support', 'recent-entries']];

    expect(visibleKeys($this->customizer->resolve($this->defaults, $default, $group)))
        ->toBe(['craft-support', 'recent-entries', 'craft-news']);
});

it('saves added widgets whole, and their place in the order', function () {
    $resolved = $this->customizer->resolve($this->defaults);
    $diff = $this->customizer->diff($resolved, editedWidgets($resolved, fn (array $widgets) => [
        ...$widgets,
        ['key' => 'w-7f3a2c', 'type' => QuickPost::class, 'settings' => ['sectionUid' => 'uid-1'], 'colspan' => null, 'color' => null],
    ]));

    expect($diff)->toBe([
        'order' => ['recent-entries', 'craft-support', 'craft-news', 'w-7f3a2c'],
        'widgets' => ['w-7f3a2c' => ['type' => QuickPost::class, 'settings' => ['sectionUid' => 'uid-1'], 'color' => null]],
    ]);

    $projectConfigOrder = ['order' => $diff['order'], 'widgets' => ['w-other' => ['type' => Feed::class], ...$diff['widgets']]];

    expect(visibleKeys($this->customizer->resolve($this->defaults, $projectConfigOrder)))
        ->toBe(['recent-entries', 'craft-support', 'craft-news', 'w-7f3a2c', 'w-other']);
});

it('skips and prunes widgets that are gone, and ignores keys the builder can’t add', function () {
    $diff = ['widgets' => ['craft-gone' => ['hidden' => true], 'craft-news' => ['colspan' => 2]]];
    $resolved = $this->customizer->resolve($this->defaults, $diff);

    expect(array_keys($resolved))->toBe(['recent-entries', 'craft-support', 'craft-news']);

    $saved = $this->customizer->diff(
        $this->customizer->resolve($this->defaults),
        editedWidgets($resolved, fn (array $widgets) => [...$widgets, ['key' => 'craft-gone', 'type' => Feed::class]]),
    );

    expect($saved)->toBe(['widgets' => ['craft-news' => ['colspan' => 2]]]);
});
