<?php

declare(strict_types=1);

use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Field\Conditions\TextFieldConditionRule;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutComponent;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\FieldLayout\LayoutElements\Heading;
use CraftCms\Cms\FieldLayout\LayoutElements\HorizontalRule;
use CraftCms\Cms\FieldLayout\LayoutElements\LineBreak;
use CraftCms\Cms\FieldLayout\LayoutElements\Markdown;
use CraftCms\Cms\FieldLayout\LayoutElements\Template;
use CraftCms\Cms\FieldLayout\LayoutElements\Tip;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\Ui\UiResolver;

function settingsContext(): UiContext
{
    return new UiContext(namespace: 'settings', refreshable: true);
}

function attachedTo(FieldLayoutComponent $component): FieldLayoutComponent
{
    $layout = new FieldLayout;
    $layout->type = Entry::class;
    $component->setLayout($layout);
    $component->elementType = Entry::class;

    return $component;
}

it('resolves, encodes and renders settings for every layout component', function (FieldLayoutComponent $component) {
    $context = settingsContext();
    $ui = $component->settingsUi($context);

    expect($ui)->not->toBeNull();

    $payload = app(UiResolver::class)->resolve($ui, $context);

    expect($payload->scope)->toBe(['settings'])
        ->and(Json::encode($payload))->toBeString()
        ->and(app(UiHtmlRenderer::class)->render($payload))->toBeString()->not->toBe('');
})->with([
    'tab' => fn (): FieldLayoutComponent => attachedTo(new FieldLayoutTab(['name' => 'Content', 'uid' => 'tab-uid'])),
    'heading' => fn (): FieldLayoutComponent => attachedTo(new Heading(['heading' => 'Hi', 'uid' => 'heading-uid'])),
    'markdown' => fn (): FieldLayoutComponent => attachedTo(new Markdown(['content' => '# Hi', 'uid' => 'md-uid'])),
    'tip' => fn (): FieldLayoutComponent => attachedTo(new Tip(['tip' => 'Careful.', 'uid' => 'tip-uid'])),
    'template' => fn (): FieldLayoutComponent => attachedTo(new Template(['template' => '_foo', 'uid' => 'tpl-uid'])),
    'horizontal rule' => fn (): FieldLayoutComponent => attachedTo(new HorizontalRule(['uid' => 'hr-uid'])),
    'line break' => fn (): FieldLayoutComponent => attachedTo(new LineBreak(['uid' => 'br-uid'])),
]);

it('edits settings that are rendered as Markdown with Markdown controls', function (FieldLayoutComponent $component, array $names) {
    $context = settingsContext();
    $components = [];
    $collect = function (array $nodes) use (&$collect, &$components): void {
        foreach ($nodes as $node) {
            if ($node->control !== null) {
                $components[end($node->control->path)] = $node->control->component;
            }
            $collect($node->children ?? []);
        }
    };
    $collect(app(UiResolver::class)->resolve($component->settingsUi($context), $context)->nodes);

    foreach ($names as $name) {
        expect($components[$name] ?? null)->toBe('craft:markdown', $name);
    }
})->with([
    'field' => fn (): array => [attachedTo(new EntryTitleField(['uid' => 'title-uid'])), ['instructions', 'tip', 'warning']],
    'markdown' => fn (): array => [attachedTo(new Markdown(['content' => '# Hi', 'uid' => 'md-uid'])), ['content']],
    'tip' => fn (): array => [attachedTo(new Tip(['tip' => 'Careful.', 'uid' => 'tip-uid'])), ['tip']],
]);

it('separates settings from conditions, and omits the separator when there are no settings', function () {
    $withSettings = attachedTo(new Heading(['heading' => 'Hi', 'uid' => 'heading-uid']));
    $conditionsOnly = attachedTo(new HorizontalRule(['uid' => 'hr-uid']));

    $withSettingsNodes = app(UiResolver::class)
        ->resolve($withSettings->settingsUi(settingsContext()), settingsContext())
        ->nodes;
    $conditionsOnlyNodes = app(UiResolver::class)
        ->resolve($conditionsOnly->settingsUi(settingsContext()), settingsContext())
        ->nodes;

    $separators = fn (array $nodes): array => array_values(array_filter(
        $nodes,
        fn ($node): bool => $node->component === 'craft:separator',
    ));

    expect($separators($withSettingsNodes))->toHaveCount(1)
        ->and($separators($conditionsOnlyNodes))->toHaveCount(0)
        ->and($conditionsOnlyNodes[0]->uid)->toBe('visibility-conditions');
});

it('treats a classless condition config as no condition', function () {
    // ConditionBuilder Controls post `[]` for an empty condition, and
    // getElementCondition() merges `fieldLayouts` into it before normalizing.
    $component = attachedTo(new Heading(['heading' => 'Hi', 'uid' => 'heading-uid']));
    $component->setUserCondition([]);
    $component->setElementCondition([]);

    expect($component->getUserCondition())->toBeNull()
        ->and($component->getElementCondition())->toBeNull();

    $payload = app(UiResolver::class)->resolve(
        $component->settingsUi(settingsContext()),
        settingsContext(),
    );

    expect($payload->nodes)->not->toBeEmpty();
});

it('reopens a saved visibility condition after its last field was deleted', function () {
    $uid = (string) Str::uuid();
    $component = attachedTo(new HorizontalRule(['uid' => 'hr-uid']));
    $component->setElementCondition([
        'class' => EntryCondition::class,
        'elementType' => Entry::class,
        'conditionRules' => [[
            'uid' => $uid,
            'class' => TextFieldConditionRule::class,
            'fieldUid' => (string) Str::uuid(),
        ]],
    ]);

    $payload = app(UiResolver::class)->resolve($component->settingsUi(settingsContext()), settingsContext());
    $builder = $payload->nodes[0]->children[1]->control->props['builder'];

    expect($builder['rules'][$uid]['label'])->toBe('Missing');

    $entry = EntryModel::factory()->createElement();
    expect($component->showInForm($entry))->toBeTrue();
    expect($component->showInForm($entry))->toBeTrue();
});

it('builds visibility condition controls at the expected paths', function () {
    $component = attachedTo(new Heading(['heading' => 'Hi', 'uid' => 'heading-uid']));
    $payload = app(UiResolver::class)->resolve(
        $component->settingsUi(settingsContext()),
        settingsContext(),
    );

    $group = collect($payload->nodes)->firstWhere('uid', 'visibility-conditions');
    $paths = collect($group->children)->map(fn ($child) => $child->control->path)->all();

    expect($paths)->toBe([
        ['settings', 'userCondition'],
        ['settings', 'elementCondition'],
    ]);
});

it('marks the hide-label action as reactive independently of the label', function () {
    $context = settingsContext();
    $component = attachedTo(new EntryTitleField(['uid' => 'title-field']));
    $payload = app(UiResolver::class)->resolve($component->settingsUi($context), $context);
    $label = $payload->nodes[0];

    expect($label->control->reactive)->toBeTrue()
        ->and($label->children[0]->control->reactive)->toBeTrue();
});

it('offers every built-in UI element in the field layout designer', function () {
    $layout = new FieldLayout;
    $layout->type = Entry::class;

    $classes = array_map(get_class(...), $layout->getAvailableUiElements());

    expect($classes)->toBe([
        Heading::class,
        Tip::class,
        Tip::class,
        Markdown::class,
        Template::class,
        HorizontalRule::class,
        LineBreak::class,
    ]);
});
