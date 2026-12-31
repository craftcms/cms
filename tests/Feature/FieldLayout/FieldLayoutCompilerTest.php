<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Drafts;
use CraftCms\Cms\Entry\Models\Entry;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\Field\MissingField;
use CraftCms\Cms\Field\Models\Field as FieldModel;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\FieldLayout\Enums\TabType;
use CraftCms\Cms\FieldLayout\Events\FieldLayoutComponentShowInFormResolving;
use CraftCms\Cms\FieldLayout\Events\FieldLayoutUiResolving;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutCompiler;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\FieldLayout\LayoutElements\Heading;
use CraftCms\Cms\FieldLayout\LayoutElements\HorizontalRule;
use CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroup;
use CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroupEnd;
use CraftCms\Cms\FieldLayout\LayoutElements\LineBreak;
use CraftCms\Cms\FieldLayout\LayoutElements\Markdown;
use CraftCms\Cms\FieldLayout\LayoutElements\Tip;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\Plugin\Plugins;
use CraftCms\Cms\ProjectConfig\ProjectConfigHelper;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Ui\Controls\Missing as MissingControl;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Callout;
use CraftCms\Cms\Ui\Nodes\Heading as HeadingNode;
use CraftCms\Cms\Ui\Nodes\LineBreak as LineBreakNode;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;
use CraftCms\Cms\Ui\Nodes\Missing as MissingNode;
use CraftCms\Cms\Ui\Nodes\Separator;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiHtmlRenderer;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Event;
use Symfony\Component\DomCrawler\Crawler;

use function CraftCms\Cms\cp_url;
use function Pest\Laravel\actingAs;

function persistedEntryLayout(): FieldLayoutModel
{
    $layout = FieldLayout::make(CraftCms\Cms\Entry\Elements\Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(
            new EntryTitleField([
                'uid' => 'field-title',
                'label' => 'Headline',
                'instructions' => 'Keep it short.',
                'instructionsPosition' => 'after',
                'tip' => 'Use sentence case.',
                'warning' => 'This appears publicly.',
                'required' => true,
                'readonly' => true,
                'width' => 50,
            ]),
            new Markdown([
                'uid' => 'content-note',
                'content' => "<script>alert(1)</script>\n\n**Editorial note**",
                'displayInPane' => false,
                'width' => 50,
            ]),
        ))
        ->tab('Hidden', fn (FieldLayoutTab $tab) => $tab->add(
            new Markdown([
                'uid' => 'hidden-note',
                'content' => 'Hidden',
            ]),
        ));

    $config = $layout->getConfig();
    $config['tabs'][0]['uid'] = 'tab-content';
    $config['tabs'][1]['uid'] = 'tab-hidden';

    return FieldLayoutModel::factory()->create([
        'type' => CraftCms\Cms\Entry\Elements\Entry::class,
        'config' => $config,
    ]);
}

it('compiles persisted entry layout intent into a UI payload', function () {
    $layoutModel = persistedEntryLayout();
    $entry = Entry::factory()
        ->withFieldLayout($layoutModel)
        ->createElement(['title' => 'Persisted title']);

    Event::listen(FieldLayoutComponentShowInFormResolving::class, function (FieldLayoutComponentShowInFormResolving $event) {
        if ($event->fieldLayoutComponent->uid === 'hidden-note') {
            $event->showInForm = false;
            $event->handled = true;
        }
    });

    $payload = app(FieldLayoutCompiler::class)->compile(
        $entry->getFieldLayout(),
        $entry,
        new UiContext(errors: ['title' => ['Title is invalid.']]),
    );
    $contentNode = $payload->nodes[0]->children[1];
    $content = new Crawler($contentNode->props['html']);

    expect($payload->nodes)->toHaveCount(1)
        ->and($payload->nodes[0]->uid)->toBe('tab-content')
        ->and($payload->nodes[0]->props)->toBe(['label' => 'Content'])
        ->and($payload->nodes[0]->children)->toHaveCount(2)
        ->and($payload->nodes[0]->children[0]->props)->toMatchArray([
            'label' => 'Headline',
            'instructions' => 'Keep it short.',
            'instructionsPosition' => 'after',
            'tip' => 'Use sentence case.',
            'warning' => 'This appears publicly.',
            'required' => true,
            'layoutUid' => 'field-title',
            'icon' => 'heading',
            'width' => 50,
        ])
        ->and($payload->nodes[0]->children[0]->control?->path)->toBe(['title'])
        ->and($payload->nodes[0]->children[0]->control?->mode)->toBe(ControlMode::ReadOnly)
        ->and($contentNode->type)->toBe(MarkdownContent::class)
        ->and($contentNode->uid)->toBe('content-note')
        ->and($contentNode->props)->toMatchArray([
            'displayInPane' => false,
            'width' => 50,
        ])
        ->and($content->filter('script'))->toHaveCount(0)
        ->and($content->text())->not->toContain('alert(1)')
        ->and($content->filter('strong')->text())->toBe('Editorial note')
        ->and($payload->values)->toBe(['title' => 'Persisted title'])
        ->and($payload->errors)->toBe([[
            'path' => ['title'],
            'messages' => ['Title is invalid.'],
        ]]);

    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $field = $crawler->filter('craft-field[data-layout-element="field-title"]');

    expect($crawler->filter('section[data-ui-tab="tab-content"]'))->toHaveCount(1)
        ->and($field)->toHaveCount(1)
        ->and($field->attr('class'))->toContain('width-50')
        ->and($field->attr('instructions-position'))->toBe('after')
        ->and($field->text())->toContain('Use sentence case.')
        ->and($field->text())->toContain('This appears publicly.')
        ->and($crawler->filter('[data-ui-node="content-note"] strong')->text())->toBe('Editorial note');
});

it('allows the UI-stage event to replace typed nodes without changing persisted intent', function () {
    $layoutModel = persistedEntryLayout();
    $layout = app(Fields::class)->getLayoutById($layoutModel->id);
    $config = $layoutModel->config;

    Event::listen(FieldLayoutUiResolving::class, function (FieldLayoutUiResolving $event) {
        $nodes = $event->ui->nodes();
        $event->ui = Ui::make([
            $nodes[1],
            MarkdownContent::make('injected-note', 'Injected'),
        ]);
    });

    $payload = app(FieldLayoutCompiler::class)->compile($layout, context: new UiContext);

    expect(array_column($payload->nodes, 'uid'))->toBe(['tab-hidden', 'injected-note'])
        ->and($layoutModel->fresh()->config)->toEqual($config);
});

it('compiles custom fields and shared semantic layout content', function () {
    $field = new PlainText([
        'name' => 'Body',
        'handle' => 'body',
        'uid' => 'field-body',
        'multiline' => true,
        'initialRows' => 6,
    ]);
    $customField = new class($field, ['uid' => 'layout-body', 'width' => 50]) extends CustomField
    {
        public function editable(?ElementInterface $element): bool
        {
            return false;
        }
    };
    $layout = FieldLayout::make(CraftCms\Cms\Entry\Elements\Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(
            $customField,
            new Heading(['uid' => 'heading', 'heading' => 'Details']),
            new HorizontalRule(['uid' => 'separator']),
            new LineBreak(['uid' => 'break']),
            new Tip(['uid' => 'warning', 'tip' => '**Careful**', 'style' => Tip::STYLE_WARNING]),
        ));
    $layout->getTabs()[0]->uid = 'tab-content';

    $payload = app(FieldLayoutCompiler::class)->compile($layout);
    $children = $payload->nodes[0]->children;
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($children)->toHaveCount(5)
        ->and($children[0]->control?->component)->toBe('craft:textarea')
        ->and($children[0]->control?->path)->toBe(['fields', 'body'])
        ->and($children[0]->control?->mode)->toBe(ControlMode::ReadOnly)
        ->and($children[0]->props)->toMatchArray(['layoutUid' => 'layout-body', 'width' => 50, 'icon' => 'i-cursor'])
        ->and(array_column(array_slice($children, 1), 'type'))->toBe([
            HeadingNode::class,
            Separator::class,
            LineBreakNode::class,
            Callout::class,
        ])
        ->and($children[4]->props)->toMatchArray([
            'variant' => 'warning',
            'dismissible' => false,
        ])
        ->and($crawler->filter('[data-ui-node="heading"] h2')->text())->toBe('Details')
        ->and($crawler->filter('hr[data-ui-node="separator"]'))->toHaveCount(1)
        ->and($crawler->filter('.line-break[data-ui-node="break"]'))->toHaveCount(1)
        ->and($crawler->filter('craft-callout[data-ui-node="warning"]')->text())->toContain('Careful');
});

it('puts what follows a collapsible heading into a group, up to the next heading or horizontal rule', function () {
    $tip = fn (string $uid) => new Tip(['uid' => $uid, 'tip' => $uid]);
    $layout = FieldLayout::make(CraftCms\Cms\Entry\Elements\Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(
            $tip('before'),
            new Heading(['uid' => 'closed', 'heading' => 'Shipping', 'collapsible' => 'closed']),
            $tip('in-closed'),
            new LineBreak(['uid' => 'break']),
            $tip('also-in-closed'),
            new Heading(['uid' => 'open', 'heading' => 'Story', 'collapsible' => 'open']),
            $tip('in-open'),
            new HorizontalRule(['uid' => 'hidden-rule']),
            $tip('after-hidden-rule'),
            new HorizontalRule(['uid' => 'rule']),
            $tip('after-rule'),
            new Heading(['uid' => 'empty', 'heading' => 'Empty', 'collapsible' => 'closed']),
            new Heading(['uid' => 'plain', 'heading' => 'Details']),
            $tip('after-plain'),
            new Heading(['uid' => 'last', 'heading' => 'Last', 'collapsible' => 'closed']),
        ));
    $layout->getTabs()[0]->uid = 'tab-content';
    // A section ends at a horizontal rule even when the rule is hidden.
    Event::listen(FieldLayoutComponentShowInFormResolving::class, function (FieldLayoutComponentShowInFormResolving $event) {
        if ($event->fieldLayoutComponent->uid === 'hidden-rule') {
            $event->showInForm = false;
            $event->handled = true;
        }
    });

    $payload = app(FieldLayoutCompiler::class)->compile($layout);
    $children = $payload->nodes[0]->children;
    $uids = fn (array $nodes): array => array_column($nodes, 'uid');

    expect($uids($children))->toBe(['before', 'closed', 'open', 'after-hidden-rule', 'rule', 'after-rule', 'plain', 'after-plain'])
        ->and($uids($children[1]->children))->toBe(['in-closed', 'break', 'also-in-closed'])
        ->and($children[1]->props)->toBe(['label' => 'Shipping', 'collapsible' => true, 'heading' => true, 'width' => 100])
        ->and($uids($children[2]->children))->toBe(['in-open'])
        ->and($children[2]->props)->toMatchArray(['label' => 'Story', 'expanded' => true])
        ->and($children[6]->type)->toBe(HeadingNode::class);

    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    expect($crawler->filter('craft-disclosure[data-ui-node="closed"][heading-level="2"][searchable]:not([open])'))->toHaveCount(1)
        ->and($crawler->filter('craft-disclosure[data-ui-node="open"][open]'))->toHaveCount(1);
});

it('renders a collapsible section open when a field in it has an error', function () {
    $layout = FieldLayout::make(CraftCms\Cms\Entry\Elements\Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(
            new Heading(['uid' => 'section', 'heading' => 'Shipping', 'collapsible' => 'closed']),
            new CustomField(new PlainText(['name' => 'Body', 'handle' => 'body', 'uid' => 'field-body']), ['uid' => 'layout-body']),
        ));

    $payload = app(FieldLayoutCompiler::class)->compile($layout, context: new UiContext(errors: ['body' => ['Nope.']]));
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($crawler->filter('craft-disclosure[data-ui-node="section"][open]'))->toHaveCount(1);
});

it('puts what follows a layout group into it, inside the section it comes under', function () {
    $tip = fn (string $uid) => new Tip(['uid' => $uid, 'tip' => $uid]);
    $group = fn (string $uid, array $config = []) => new LayoutGroup(['uid' => $uid, ...$config]);
    $layout = FieldLayout::make(CraftCms\Cms\Entry\Elements\Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(
            $group('first', ['label' => 'First', 'width' => 50]),
            $tip('in-first'),
            $group('second', ['viewMode' => 'grouped', 'width' => 50]),
            $tip('in-second'),
            new LineBreak(['uid' => 'break']),
            $tip('also-in-second'),
            new Heading(['uid' => 'section', 'heading' => 'Energy', 'collapsible' => 'closed']),
            $group('solar', ['label' => 'Solar']),
            $tip('in-solar'),
            $group('battery'),
            $tip('in-battery'),
            new Heading(['uid' => 'plain', 'heading' => 'Details']),
            $group('under-heading', ['label' => 'Under heading', 'viewMode' => 'pane']),
            $tip('in-under-heading'),
            new HorizontalRule(['uid' => 'rule']),
            $tip('after-rule'),
            $group('advanced', ['collapsible' => 'closed']),
            $tip('in-advanced'),
            $group('open-box', ['label' => 'Box', 'viewMode' => 'grouped', 'collapsible' => 'open']),
            $tip('in-open-box'),
            $group('unlabelled', ['label' => 'Unlabelled', 'hideLabel' => true]),
            $tip('in-unlabelled'),
            $group('empty'),
        ));

    $payload = app(FieldLayoutCompiler::class)->compile($layout);
    $tree = function (array $nodes) use (&$tree): array {
        $uids = [];

        foreach ($nodes as $node) {
            $uids[$node->uid] = $tree($node->children ?? []);
        }

        return $uids;
    };
    $children = collect($payload->nodes)->keyBy('uid');

    expect($tree($payload->nodes))->toBe([
        'first' => ['in-first' => []],
        'second' => ['in-second' => [], 'break' => [], 'also-in-second' => []],
        'section' => ['solar' => ['in-solar' => []], 'battery' => ['in-battery' => []]],
        'plain' => [],
        'under-heading' => ['in-under-heading' => []],
        'rule' => [],
        'after-rule' => [],
        'advanced' => ['in-advanced' => []],
        'open-box' => ['in-open-box' => []],
        'unlabelled' => ['in-unlabelled' => []],
    ])
        ->and($children['first']->props)->toBe(['label' => 'First', 'viewMode' => 'inline', 'width' => 50])
        ->and($children['second']->props)->toBe(['label' => null, 'viewMode' => 'grouped', 'width' => 50])
        ->and($children['advanced']->props)->toMatchArray(['label' => 'Advanced', 'collapsible' => true, 'viewMode' => 'inline', 'width' => 100])
        ->and($children['open-box']->props)->toMatchArray(['label' => 'Box', 'collapsible' => true, 'expanded' => true, 'viewMode' => 'grouped']);

    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $level = fn (string $uid) => $crawler->filter("[data-ui-node=\"$uid\"] > .group-label")->nodeName();
    $first = $crawler->filter('[data-ui-node="first"]');
    expect($level('first'))->toBe('h2')
        ->and($level('solar'))->toBe('h3')
        ->and($level('under-heading'))->toBe('h3')
        ->and($crawler->filter('[data-ui-node="unlabelled"]')->attr('aria-label'))->toBe('Unlabelled')
        ->and($crawler->filter('[data-ui-node="unlabelled"] .group-label')->count())->toBe(0)
        ->and($first->attr('role'))->toBe('group')
        ->and($first->attr('aria-labelledby'))->toBe($first->filter('.group-label')->attr('id'))
        ->and($crawler->filter('[data-ui-node="second"]')->attr('role'))->toBeNull();
});

it('ends a layout group at what would end it, even when that is hidden', function (string $class) {
    Event::listen(function (FieldLayoutComponentShowInFormResolving $event): void {
        if ($event->fieldLayoutComponent->uid === 'hidden') {
            $event->showInForm = false;
        }
    });
    $layout = FieldLayout::make(CraftCms\Cms\Entry\Elements\Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(
            new LayoutGroup(['uid' => 'shown']),
            new Tip(['uid' => 'in-shown', 'tip' => 'Tip']),
            new $class(['uid' => 'hidden']),
            new Tip(['uid' => 'after-hidden', 'tip' => 'Tip']),
        ));

    $children = app(FieldLayoutCompiler::class)->compile($layout)->nodes;

    expect(array_column($children, 'uid'))->toBe(['shown', 'after-hidden']);
})->with([LayoutGroup::class, LayoutGroupEnd::class, Heading::class, HorizontalRule::class]);

it('preserves missing persisted UI providers without submitting their values', function () {
    $missingNodeType = 'Acme\\Forms\\MissingLayoutElement';
    $missingControlType = 'Acme\\Forms\\MissingField';
    actingAs(User::find()->one());
    app()->instance(Plugins::class, Mockery::mock(Plugins::class, function ($plugins) use ($missingNodeType, $missingControlType) {
        $plugins->shouldReceive('getPluginHandleByClass')->andReturn(null)->byDefault();
        $plugins->shouldReceive('getPluginHandleByClass')->with($missingNodeType)->andReturnUsing(
            fn () => class_exists($missingNodeType, false) ? null : 'missing-node-plugin',
        );
        $plugins->shouldReceive('getPluginHandleByClass')->with($missingControlType)->andReturnUsing(
            fn () => class_exists($missingControlType, false) ? null : 'missing-control-plugin',
        );
        $plugins->shouldReceive('getPluginInfo')->with('missing-node-plugin')->andReturn([
            'isInstalled' => true,
            'name' => 'Missing Node Plugin',
        ]);
        $plugins->shouldReceive('getPluginInfo')->with('missing-control-plugin')->andReturn([
            'isInstalled' => false,
            'name' => 'Missing Control Plugin',
        ]);
        $plugins->shouldReceive('getPluginIconSvg')->andReturn('<svg></svg>');
    }));
    $layout = FieldLayout::make(CraftCms\Cms\Entry\Elements\Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(
            new Markdown(['uid' => 'missing-node', 'content' => 'Temporary']),
        ));
    $layout->getTabs()[0]->uid = 'tab-content';
    $config = $layout->getConfig();
    $config['tabs'][0]['elements'][0] = $missingNodeConfig = [
        'type' => $missingNodeType,
        'uid' => 'missing-node',
        'width' => 50,
        'content' => 'Restored node content',
        'displayInPane' => false,
    ];
    $layout = FieldLayout::createFromConfig($config);
    $field = app(Fields::class)->createField([
        'type' => $missingControlType,
        'name' => 'Unavailable field',
        'handle' => 'unavailable',
        'uid' => 'missing-field',
        'settings' => ['placeholder' => 'Restored placeholder'],
    ]);
    $missingControl = CustomField::make($field);
    $missingControl->uid = 'missing-control';
    $layout->getTabs()[0]->add($missingControl);

    $payload = app(FieldLayoutCompiler::class)->compile(
        $layout,
        context: new UiContext(values: ['fields' => ['unavailable' => 'Original content']]),
    );
    $children = $payload->nodes[0]->children;
    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));
    $twigPlaceholder = new Crawler($field->getPlaceholderHtml());

    expect($field)->toBeInstanceOf(MissingField::class)
        ->and($children[0]->type)->toBe(MissingNode::class)
        ->and($children[0]->props['provider'])->toBe($missingNodeType)
        ->and($children[0]->props['pluginName'])->toBe('Missing Node Plugin')
        ->and($children[0]->props['action'])->toBe([
            'label' => 'Enable',
            'url' => cp_url('settings/plugins/missing-node-plugin/enable'),
            'method' => 'post',
        ])
        ->and($children[1]->control?->type)->toBe(MissingControl::class)
        ->and($children[1]->control?->props['provider'])->toBe($missingControlType)
        ->and($children[1]->control?->props['pluginName'])->toBe('Missing Control Plugin')
        ->and($children[1]->control?->props['action'])->toBe([
            'label' => 'Install',
            'url' => cp_url('settings/plugins/missing-control-plugin/install'),
            'method' => 'post',
        ])
        ->and($crawler->filter('input, select, textarea'))->toHaveCount(0)
        ->and($crawler->filter('craft-missing-component')->eq(0)->attr('error'))->toContain($missingNodeType)
        ->and($crawler->filter('craft-missing-component')->eq(1)->attr('error'))->toContain($missingControlType)
        ->and($crawler->filter('button[formaction="'.cp_url('settings/plugins/missing-node-plugin/enable').'"]'))->toHaveCount(1)
        ->and($crawler->filter('button[formaction="'.cp_url('settings/plugins/missing-control-plugin/install').'"]'))->toHaveCount(1)
        ->and($crawler->filter('button[form]'))->toHaveCount(0)
        ->and($twigPlaceholder->filter('craft-missing-component')->attr('error'))->toContain($missingControlType)
        ->and($twigPlaceholder->filter('button[formaction="'.cp_url('settings/plugins/missing-control-plugin/install').'"]'))->toHaveCount(1)
        ->and($layout->getConfig()['tabs'][0]['elements'][0])->toBe($missingNodeConfig)
        ->and($fieldConfig = ProjectConfigHelper::unpackAssociativeArrays(app(Fields::class)->createFieldConfig($field)))->toMatchArray([
            'type' => $missingControlType,
            'settings' => ['placeholder' => 'Restored placeholder'],
        ]);

    class_alias(Markdown::class, $missingNodeType);
    class_alias(PlainText::class, $missingControlType);
    $recoveredLayout = FieldLayout::createFromConfig($config);
    $recoveredField = app(Fields::class)->createField($fieldConfig + ['uid' => 'missing-field']);
    $recoveredControl = CustomField::make($recoveredField);
    $recoveredControl->uid = 'missing-control';
    $recoveredLayout->getTabs()[0]->add($recoveredControl);
    $recovered = app(FieldLayoutCompiler::class)->compile(
        $recoveredLayout,
        context: new UiContext(values: ['fields' => ['unavailable' => 'Original content']]),
    );
    $recoveredCrawler = new Crawler(app(UiHtmlRenderer::class)->render($recovered));

    expect($recovered->nodes[0]->children[0]->type)->toBe(MarkdownContent::class)
        ->and($recovered->nodes[0]->children[1]->control?->component)->toBe('craft:text')
        ->and($recovered->values)->toBe(['fields' => ['unavailable' => 'Original content']])
        ->and($recoveredCrawler->filter('input[name="fields[unavailable]"]'))->toHaveCount(1);
});

it('carries per-field change-tracking status into the payload when compiling a draft', function () {
    actingAs(User::findOne());

    $field = FieldModel::factory()->create([
        'handle' => 'body',
        'type' => PlainText::class,
    ]);

    // Full-width uids on purpose: change tracking stores `layoutElementUid` in
    // a `char(36)` column, and Postgres blank-pads a shorter value back out to
    // 36 characters on read, so it stops matching the layout element it names.
    // Real uids are UUIDs, so fixtures have to be the same width to be honest.
    $entryModel = Entry::factory()
        ->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
            new EntryTitleField(['uid' => '5c2e4c8a-9f3d-4f1a-9f5a-1b1e6f0d7a01']),
            new CustomField(config: [
                'uid' => '5c2e4c8a-9f3d-4f1a-9f5a-1b1e6f0d7a02',
                'fieldUid' => $field->uid,
            ]),
        ]))
        ->create();

    $canonical = entryQuery()->id($entryModel->id)->one();
    $canonical->title = 'Canonical title';
    $canonical->setFieldValue('body', 'Canonical body');
    Elements::saveElement($canonical);

    $draft = app(Drafts::class)->createDraft($canonical, User::findOne()->id);
    $draft->title = 'Draft title';
    $draft->setDirtyAttributes(['title']);
    $draft->setFieldValue('body', 'Draft body');
    $draft->setDirtyFields(['body']);
    Elements::saveElement($draft);

    $draft = entryQuery()->id($draft->id)->drafts()->one();

    $canonicalPayload = app(FieldLayoutCompiler::class)->compile(
        $canonical->getFieldLayout(),
        $canonical,
    );
    $payload = app(FieldLayoutCompiler::class)->compile($draft->getFieldLayout(), $draft);

    $props = collect($payload->nodes[0]->children)
        ->keyBy(fn ($node) => implode('.', $node->control?->path ?? []))
        ->map(fn ($node) => $node->props);

    expect($draft->getModifiedAttributes())->toContain('title')
        ->and($draft->getModifiedFields())->toContain('body')
        ->and($props['title']['status'])->toBe('modified')
        ->and($props['title']['statusLabel'])->toBe('This field has been modified.')
        ->and($props['fields.body']['status'])->toBe('modified')
        ->and($props['fields.body']['statusLabel'])->toBe('This field has been modified.');

    // The canonical element never reports a status.
    expect(collect($canonicalPayload->nodes[0]->children)->pluck('props')->pluck('status')->filter())
        ->toBeEmpty();

    $crawler = new Crawler(app(UiHtmlRenderer::class)->render($payload));

    expect($crawler->filter('craft-field[status="modified"]'))->toHaveCount(2)
        ->and($crawler->filter('craft-field[status="modified"]')->eq(0)->attr('status-label'))
        ->toBe('This field has been modified.');
});

it('reports outdated status for fields changed on the canonical element since the draft was created', function () {
    actingAs(User::findOne());

    $field = FieldModel::factory()->create([
        'handle' => 'body',
        'type' => PlainText::class,
    ]);

    // Full-width uids on purpose: change tracking stores `layoutElementUid` in
    // a `char(36)` column, and Postgres blank-pads a shorter value back out to
    // 36 characters on read, so it stops matching the layout element it names.
    // Real uids are UUIDs, so fixtures have to be the same width to be honest.
    $entryModel = Entry::factory()
        ->withFieldLayout(FieldLayoutModel::factory()->withContentTab([
            new EntryTitleField(['uid' => '5c2e4c8a-9f3d-4f1a-9f5a-1b1e6f0d7a01']),
            new CustomField(config: [
                'uid' => '5c2e4c8a-9f3d-4f1a-9f5a-1b1e6f0d7a02',
                'fieldUid' => $field->uid,
            ]),
        ]))
        ->create();

    $canonical = entryQuery()->id($entryModel->id)->one();
    $canonical->title = 'Canonical title';
    $canonical->setFieldValue('body', 'Canonical body');
    Elements::saveElement($canonical);

    $draft = app(Drafts::class)->createDraft($canonical, User::findOne()->id);

    // The canonical element moves on after the draft was created.
    $canonical = entryQuery()->id($entryModel->id)->one();
    $canonical->title = 'Newer canonical title';
    $canonical->setDirtyAttributes(['title']);
    $canonical->setFieldValue('body', 'Newer canonical body');
    $canonical->setDirtyFields(['body']);
    Elements::saveElement($canonical);

    $draft = entryQuery()->id($draft->id)->drafts()->one();

    $payload = app(FieldLayoutCompiler::class)->compile($draft->getFieldLayout(), $draft);
    $props = collect($payload->nodes[0]->children)
        ->keyBy(fn ($node) => implode('.', $node->control?->path ?? []))
        ->map(fn ($node) => $node->props);

    expect($draft->getOutdatedAttributes())->toContain('title')
        ->and($draft->getOutdatedFields())->toContain('body')
        ->and($props['title']['status'])->toBe('outdated')
        ->and($props['title']['statusLabel'])->toBe('This field was updated in the Current revision.')
        ->and($props['fields.body']['status'])->toBe('outdated');
});

it('gives tabs their icons, in the designer and on edit forms', function () {
    $layout = FieldLayout::make(CraftCms\Cms\Entry\Elements\Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(new EntryTitleField))
        ->tab('Meta', fn (FieldLayoutTab $tab) => $tab->add(new Heading(['uid' => 'meta-heading', 'heading' => 'Meta'])));
    [$content, $meta] = $layout->getTabs();
    $content->uid = 'tab-content';
    $content->icon = 'newspaper';
    $meta->uid = 'tab-meta';

    $payload = app(FieldLayoutCompiler::class)->compile($layout);
    $tabMenu = app(UiHtmlRenderer::class)->tabMenu($payload);

    expect($content->getConfig())->toMatchArray(['icon' => 'newspaper'])
        ->and($content->labelHtml())->toContain('<craft-icon')->toContain('name="newspaper"')
        ->and($meta->labelHtml())->not->toContain('<craft-icon')
        ->and($payload->nodes[0]->props)->toMatchArray(['label' => 'Content', 'icon' => 'newspaper'])
        ->and($payload->nodes[1]->props)->not->toHaveKey('icon')
        ->and(array_column($tabMenu, 'icon'))->toBe(['newspaper']);
});

it('flags sidebar tabs for edit forms', function () {
    $layout = FieldLayout::make(CraftCms\Cms\Entry\Elements\Entry::class)
        ->tab('Content', fn (FieldLayoutTab $tab) => $tab->add(new EntryTitleField))
        ->tab('Meta', fn (FieldLayoutTab $tab) => $tab->add(new Heading(['uid' => 'meta-heading', 'heading' => 'Meta'])));
    [$content, $meta] = $layout->getTabs();
    $content->uid = 'tab-content';
    $meta->uid = 'tab-meta';
    $meta->type = TabType::Sidebar;

    $payload = app(FieldLayoutCompiler::class)->compile($layout);

    expect($payload->nodes[0]->props)->not->toHaveKey('sidebar')
        ->and($payload->nodes[1]->props)->toMatchArray(['label' => 'Meta', 'sidebar' => true]);
});
