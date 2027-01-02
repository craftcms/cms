<?php

declare(strict_types=1);

use CraftCms\Cms\Element\Conditions\ElementCondition;
use CraftCms\Cms\Element\Conditions\TitleConditionRule;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Element;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Element\Events\ElementFieldLayoutsResolving;
use CraftCms\Cms\Element\Events\ElementSourceSortOptionsResolving;
use CraftCms\Cms\Element\Events\ElementSourceTableAttributesResolving;
use CraftCms\Cms\Entry\Conditions\EntryCondition;
use CraftCms\Cms\Entry\Conditions\SectionConditionRule;
use CraftCms\Cms\Entry\Conditions\TypeConditionRule;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Models\Entry as EntryModel;
use CraftCms\Cms\Entry\Models\EntryType;
use CraftCms\Cms\Field\Models\Field;
use CraftCms\Cms\Field\Money;
use CraftCms\Cms\Field\Number;
use CraftCms\Cms\Field\PlainText;
use CraftCms\Cms\Field\Range;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\Models\FieldLayout as FieldLayoutModel;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Section\Enums\SectionType;
use CraftCms\Cms\Section\Models\Section;
use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\Sections as SectionsFacade;
use CraftCms\Cms\User\Conditions\EmailConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;
use Tpetry\QueryExpressions\Function\Conditional\Coalesce;
use Yiisoft\Translator\CategorySource;
use Yiisoft\Translator\InMemoryMessageSource;
use Yiisoft\Translator\IntlMessageFormatter;

use function CraftCms\Cms\t;
use function Pest\Laravel\actingAs;

beforeEach(function (): void {
    $this->elementSources = app(ElementSources::class);
});

it('can filter out extra headings from a collection of sources', function (): void {
    expect(ElementSources::filterExtraHeadings([
        ['type' => ElementSources::TYPE_NATIVE, 'title' => 'Source 1'],
        ['type' => ElementSources::TYPE_HEADING, 'title' => 'Heading 1'],
        ['type' => ElementSources::TYPE_NATIVE, 'title' => 'Source 2'],
        ['type' => ElementSources::TYPE_HEADING, 'title' => 'Heading 2'],
        ['type' => ElementSources::TYPE_HEADING, 'title' => 'Heading 3'],
    ])->all())->toBe([
        ['type' => ElementSources::TYPE_NATIVE, 'title' => 'Source 1'],
        ['type' => ElementSources::TYPE_HEADING, 'title' => 'Heading 1'],
        ['type' => ElementSources::TYPE_NATIVE, 'title' => 'Source 2'],
    ]);
});

it('can get sources', function (): void {
    expect($this->elementSources->getSources(Entry::class)->count())->toBe(1);
});

it('can check if a source exists', function (): void {
    expect($this->elementSources->sourceExists(Entry::class, '*'))->toBeTrue();
    expect($this->elementSources->sourceExists(Entry::class, 'foo'))->toBeFalse();
});

it('can find nested source configs by key path', function (): void {
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        [
            'type' => ElementSources::TYPE_NATIVE,
            'key' => '*',
        ],
        [
            'type' => ElementSources::TYPE_CUSTOM,
            'key' => 'custom:parent',
            'label' => 'Parent',
            'nested' => [
                [
                    'key' => 'custom:child',
                    'label' => 'Child',
                ],
            ],
        ],
    ]);

    expect($this->elementSources->findSource(Entry::class, 'custom:parent/custom:child'))->toBe([
        'key' => 'custom:child',
        'label' => 'Child',
        'type' => ElementSources::TYPE_CUSTOM,
        'keyPath' => 'custom:parent/custom:child',
    ]);
});

it('puts sources that aren’t saved on the first page with an enabled source', function (): void {
    $channel = Section::factory()->create(['type' => SectionType::Channel]);
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        ['type' => ElementSources::TYPE_HEADING, 'heading' => 'Archive', 'page' => 'Archive'],
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:archive', 'label' => 'Archive', 'page' => 'Archive', 'disabled' => true],
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'page' => 'Entries'],
    ]);

    expect($this->elementSources->findSource(Entry::class, "section:$channel->uid")['page'] ?? null)->toBe('Entries')
        ->and($this->elementSources->findSource(Entry::class, 'custom:archive'))->toBeNull()
        ->and($this->elementSources->findSource(Entry::class, 'custom:archive', withDisabled: true)['page'])->toBe('Archive');
});

it('limits sources to their page when the first source is disabled', function (): void {
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        ['type' => ElementSources::TYPE_NATIVE, 'key' => '*', 'page' => 'News', 'disabled' => true],
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:news', 'label' => 'News', 'page' => 'News'],
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:events', 'label' => 'Events', 'page' => 'Events'],
    ]);

    expect($this->elementSources->getSources(Entry::class, page: 'Events')->pluck('key')->all())->toBe(['custom:events'])
        ->and($this->elementSources->getSources(Entry::class, page: 'News')->pluck('key')->all())->toBe(['custom:news']);
});

it('can get source sort options', function (): void {
    TestElementSourceSortOptionsElement::$requestedSources = [];
    $expressionA = new stdClass;
    $expressionB = new stdClass;

    Event::listen(ElementSourceSortOptionsResolving::class, function (ElementSourceSortOptionsResolving $event) use ($expressionA, $expressionB): void {
        $event->sortOptions = collect(match ($event->source) {
            '__IMP__' => [
                [
                    'label' => 'Important',
                    'attribute' => 'important',
                    'orderBy' => 'important',
                    'defaultDir' => 'desc',
                ],
            ],
            'regular' => [
                [
                    'label' => 'Title',
                    'attribute' => 'title',
                    'orderBy' => 'title',
                    'defaultDir' => 'asc',
                ],
                [
                    'label' => 'First duplicate',
                    'attribute' => 'duplicate',
                    'orderBy' => 'firstColumn',
                    'defaultDir' => 'asc',
                ],
                [
                    'label' => 'Second duplicate',
                    'attribute' => 'duplicate',
                    'orderBy' => 'secondColumn',
                    'defaultDir' => 'desc',
                ],
                [
                    'label' => 'First expression duplicate',
                    'attribute' => 'expressionDuplicate',
                    'orderBy' => $expressionA,
                    'defaultDir' => 'asc',
                ],
                [
                    'label' => 'Second expression duplicate',
                    'attribute' => 'expressionDuplicate',
                    'orderBy' => $expressionB,
                    'defaultDir' => 'desc',
                ],
            ],
        });
    });

    expect($this->elementSources->getSourceSortOptions(TestElementSourceSortOptionsElement::class, '__IMP__')->all())
        ->toBe([
            'important' => [
                'label' => 'Important',
                'attribute' => 'important',
                'orderBy' => 'important',
                'defaultDir' => 'desc',
            ],
        ])
        ->and(TestElementSourceSortOptionsElement::$requestedSources)->toBe([null]);

    $sortOptions = $this->elementSources
        ->getSourceSortOptions(TestElementSourceSortOptionsElement::class, 'regular');

    expect(TestElementSourceSortOptionsElement::$requestedSources)->toBe([null, 'regular'])
        ->and($sortOptions->get('title'))->toBe([
            'label' => 'Title',
            'attribute' => 'title',
            'orderBy' => 'title',
            'defaultDir' => 'asc',
        ])
        ->and($sortOptions->get('duplicate')['orderBy'])->toBeInstanceOf(Coalesce::class)
        ->and($sortOptions->get('expressionDuplicate'))->toBe([
            'label' => 'First expression duplicate',
            'attribute' => 'expressionDuplicate',
            'orderBy' => $expressionA,
            'defaultDir' => 'asc',
        ]);
});

it('can generate a page name id', function (): void {
    expect($this->elementSources->pageNameId('foo'))->toBe('foo');
    expect($this->elementSources->pageNameId('Another page'))->toBe('anotherpage');
});

it('generates a page slug with the same name id as the page name', function (string $name, string $slug): void {
    expect($this->elementSources->pageSlug($name))->toBe($slug)
        ->and($this->elementSources->pageNameId($slug))->toBe($this->elementSources->pageNameId($name));
})->with([
    'plain' => ['Blog', 'blog'],
    'spaces and punctuation' => ['News & Events', 'news-events'],
    'apostrophe' => ['Don’t Miss', 'dont-miss'],
    'non-Latin' => ['Αναρτήσεις', 'αναρτήσεις'],
    'accented' => ['Événements', 'événements'],
    'combining mark' => ["Cafe\u{0301}s", "cafe\u{0301}s"],
    'at sign' => ['Q @ A', 'q-a'],
]);

class TestElementSourceSortOptionsElement extends Element
{
    public static array $requestedSources = [];

    #[Override]
    public static function displayName(): string
    {
        return 'Test Element';
    }

    #[Override]
    public static function pluralDisplayName(): string
    {
        return 'Test Elements';
    }

    #[Override]
    protected static function defineFieldLayouts(?string $source): array
    {
        self::$requestedSources[] = $source;

        return [new FieldLayout([
            'type' => static::class,
        ])];
    }

    #[Override]
    public function getCanonical(bool $anySite = false): ElementInterface
    {
        return $this;
    }
}

it('rejects invalid custom source conditions before writing project config', function (): void {
    $condition = new ElementCondition(Entry::class);
    $condition->addConditionRule($condition->createConditionRule([
        'class' => TitleConditionRule::class,
        'operator' => 'invalid',
    ]));
    $path = sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class);
    $original = app(ProjectConfig::class)->get($path);

    expect(fn () => $this->elementSources->saveSources(Entry::class, [
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:test', 'condition' => $condition],
    ]))->toThrow(ValidationException::class);
    expect(app(ProjectConfig::class)->get($path))->toBe($original);
});

it('limits a custom source’s field layouts to the ones its section or entry type rule allows', function (string $ruleClass): void {
    $includedType = EntryType::factory()->withFieldLayout()->create();
    $otherType = EntryType::factory()->withFieldLayout()->create();
    $includedSection = Section::factory()->withEntryTypes($includedType)->create();
    Section::factory()->withEntryTypes($otherType)->create();

    $condition = new EntryCondition(Entry::class);
    $condition->addConditionRule($condition->createConditionRule([
        'class' => $ruleClass,
        'values' => [$ruleClass === SectionConditionRule::class ? $includedSection->uid : $includedType->uid],
    ]));
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:limited', 'condition' => $condition->getConfig()],
    ]);

    expect($this->elementSources->getFieldLayoutsForSource(Entry::class, 'custom:limited')->pluck('id')->all())
        ->toBe([$includedType->fieldLayoutId]);
})->with([
    'section rule' => SectionConditionRule::class,
    'entry type rule' => TypeConditionRule::class,
]);

it('limits a custom source’s field layouts to the ones all of its section and entry type rules allow', function (bool $typeRule): void {
    $includedType = EntryType::factory()->withFieldLayout()->create();
    $excludedType = EntryType::factory()->withFieldLayout()->create();
    $otherType = EntryType::factory()->withFieldLayout()->create();
    $includedSection = Section::factory()->withEntryTypes($includedType, $excludedType)->create();
    $otherSection = Section::factory()->withEntryTypes($otherType)->create();

    $condition = new EntryCondition(Entry::class);
    $condition->addConditionRule($condition->createConditionRule([
        'class' => SectionConditionRule::class,
        'values' => [$includedSection->uid],
    ]));
    $condition->addConditionRule($condition->createConditionRule($typeRule ? [
        'class' => TypeConditionRule::class,
        'values' => [$includedType->uid, $otherType->uid],
    ] : [
        'class' => SectionConditionRule::class,
        'values' => [$includedSection->uid, $otherSection->uid],
    ]));
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:limited', 'condition' => $condition->getConfig()],
    ]);

    expect($this->elementSources->getFieldLayoutsForSource(Entry::class, 'custom:limited')->pluck('id')->sort()->values()->all())
        ->toBe($typeRule ? [$includedType->fieldLayoutId] : [$includedType->fieldLayoutId, $excludedType->fieldLayoutId]);
})->with([
    'section and entry type rules' => true,
    'two section rules' => false,
]);

it('offers no field layouts to a custom source whose rule excludes every section or entry type', function (string $ruleClass): void {
    $entryType = EntryType::factory()->withFieldLayout()->create();
    Section::factory()->withEntryTypes($entryType)->create();
    // Saving an entry type through its service clears the memoized layouts; the factory doesn't
    Fields::invalidateCaches();

    $condition = new EntryCondition(Entry::class);
    $condition->addConditionRule($condition->createConditionRule([
        'class' => $ruleClass,
        'operator' => 'ni',
        'values' => $ruleClass === SectionConditionRule::class
            ? SectionsFacade::getAllSections()->pluck('uid')->all()
            : EntryTypes::getAllEntryTypes()->pluck('uid')->all(),
    ]));
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:none', 'condition' => $condition->getConfig()],
    ]);

    expect($this->elementSources->getFieldLayoutsForSource(Entry::class, 'custom:none')->all())->toBe([]);
})->with([
    'section rule' => SectionConditionRule::class,
    'entry type rule' => TypeConditionRule::class,
]);

it('keeps the field layouts of every branch of an “or” group in a custom source', function (): void {
    $includedType = EntryType::factory()->withFieldLayout()->create();
    $siblingType = EntryType::factory()->withFieldLayout()->create();
    $otherType = EntryType::factory()->withFieldLayout()->create();
    $includedSection = Section::factory()->withEntryTypes($includedType, $siblingType)->create();
    Section::factory()->withEntryTypes($otherType)->create();

    $condition = new EntryCondition(Entry::class);
    $condition->setConditionRules([
        'operator' => 'and',
        'rules' => [
            ['class' => SectionConditionRule::class, 'values' => [$includedSection->uid]],
            ['operator' => 'or', 'rules' => [
                ['class' => TypeConditionRule::class, 'values' => [$includedType->uid]],
                ['class' => TypeConditionRule::class, 'values' => [$otherType->uid]],
            ]],
        ],
    ]);
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:nested', 'condition' => $condition->getConfig()],
    ]);

    expect($this->elementSources->getFieldLayoutsForSource(Entry::class, 'custom:nested')->pluck('id')->sort()->values()->all())
        ->toBe([$includedType->fieldLayoutId, $siblingType->fieldLayoutId]);

    $condition->setConditionRules([
        'operator' => 'or',
        'rules' => [
            ['class' => TypeConditionRule::class, 'values' => [$includedType->uid]],
            ['class' => TypeConditionRule::class, 'values' => [$otherType->uid]],
        ],
    ]);
    app(ProjectConfig::class)->set(sprintf('%s.%s', ProjectConfig::PATH_ELEMENT_SOURCES, Entry::class), [
        ['type' => ElementSources::TYPE_CUSTOM, 'key' => 'custom:either', 'condition' => $condition->getConfig()],
    ]);

    expect($this->elementSources->getFieldLayoutsForSource(Entry::class, 'custom:either')->pluck('id')->all())
        ->toContain($includedType->fieldLayoutId, $siblingType->fieldLayoutId, $otherType->fieldLayoutId);
});

it('rebuilds source columns after forgetting the source', function (): void {
    $sources = app(ElementSources::class);
    $layout = FieldLayout::make(Entry::class);
    Event::listen(ElementFieldLayoutsResolving::class, function (ElementFieldLayoutsResolving $event) use ($layout): void {
        $event->fieldLayouts = [$layout];
    });

    expect($sources->getSourceTableAttributes(Entry::class, '*'))->toBeEmpty();

    $layout->generatedFields([['uid' => 'label', 'name' => 'Label', 'handle' => 'label', 'template' => '{title}']]);
    $sources->forgetSources(Entry::class);

    expect($sources->getSourceTableAttributes(Entry::class, '*')->all())
        ->toHaveKey('generatedField:label');
});

it('lets listeners change source columns independently on each lookup', function (): void {
    Event::listen(ElementSourceTableAttributesResolving::class, function (ElementSourceTableAttributesResolving $event): void {
        $event->attributes->put('summary', ['label' => 'Summary']);
    });

    $columns = fn () => app(ElementSources::class)->getSourceTableAttributes(Entry::class, '*');
    expect($columns()->has('summary'))->toBeTrue();
    Event::forget(ElementSourceTableAttributesResolving::class);
    expect($columns()->has('summary'))->toBeFalse();
});

it('hides a source column as soon as the user stops matching its condition', function (): void {
    $user = User::findOne();
    $user->admin = false;
    actingAs($user);

    $field = new PlainText(['uid' => 'notes', 'handle' => 'notes', 'name' => 'Notes']);
    $element = CustomField::make($field)->userCondition([
        'class' => UserCondition::class,
        'conditionRules' => [['class' => EmailConditionRule::class, 'operator' => '=', 'value' => $user->email]],
    ]);
    $layout = FieldLayout::make(Entry::class)->tab('Content', fn (FieldLayoutTab $tab) => $tab->add($element));
    Event::listen(ElementFieldLayoutsResolving::class, function (ElementFieldLayoutsResolving $event) use ($layout): void {
        $event->fieldLayouts = [$layout];
    });

    $columns = fn () => app(ElementSources::class)->getSourceTableAttributes(Entry::class, '*');
    expect($columns()->has('field:notes'))->toBeTrue();
    $user->email = 'different@example.test';
    expect($columns()->has('field:notes'))->toBeFalse();
});

it('offers named generated fields as table columns', function (): void {
    $layout = FieldLayout::createFromConfig(['type' => Entry::class])->generatedFields([
        ['uid' => 'generated-named', 'name' => 'Status label', 'handle' => 'statusLabel', 'template' => '{title|upper}'],
        ['uid' => 'generated-unnamed', 'name' => '', 'handle' => 'unnamed', 'template' => '{title}'],
    ]);

    $attributes = $this->elementSources->getTableAttributes(
        Entry::class,
        'section:any',
        ['generatedField:generated-named', 'generatedField:generated-unnamed'],
        [$layout],
    );

    expect($attributes->all())->toBe([
        ['title', ['label' => 'Entry']],
        ['generatedField:generated-named', ['label' => 'Status label']],
    ]);
});

it('aligns field columns to the end for quantities', function (): void {
    $fields = collect([
        'plainText' => [PlainText::class, []],
        'quantity' => [Number::class, []],
        'code' => [Number::class, ['previewFormat' => Number::FORMAT_NONE]],
        'price' => [Money::class, []],
        'rating' => [Range::class, []],
    ])->map(function (array $config, string $handle) {
        [$type, $settings] = $config;
        $field = Fields::createField([
            'type' => $type,
            'name' => $handle,
            'handle' => $handle,
            'settings' => $settings,
        ]);
        expect(Fields::saveField($field))->toBeTrue();

        return $field;
    });

    $layout = FieldLayout::createFromConfig([
        'type' => Entry::class,
        'tabs' => [[
            'name' => 'Content',
            'elements' => $fields
                ->map(fn ($field) => ['type' => CustomField::class, 'fieldUid' => $field->uid])
                ->values()
                ->all(),
        ]],
    ]);

    $attributes = $this->elementSources->getTableAttributesForFieldLayouts([$layout]);

    expect($fields->map(fn ($field) => $attributes["field:$field->uid"]['align'])->all())->toBe([
        'plainText' => 'start',
        'quantity' => 'end',
        'code' => 'start',
        'price' => 'end',
        'rating' => 'end',
    ]);
});

it('sorts by a field placed in several field layouts using each layout’s value', function (): void {
    $field = Field::factory()->create(['handle' => 'sortText', 'type' => PlainText::class]);
    Fields::refreshFields();
    $firstType = EntryType::factory()->withField($field)->create();
    $secondType = EntryType::factory()->withField($field)->create();
    $section = Section::factory()->withEntryTypes($firstType, $secondType)->create(['type' => SectionType::Channel]);

    $ids = collect(['a' => $firstType, 'c' => $secondType, 'b' => $firstType])
        ->map(function (EntryType $type, string $text) use ($section) {
            $entry = EntryModel::factory()->forSection($section)->forEntryType($type)->createElement();
            $entry->setFieldValue('sortText', $text);
            expect(Elements::saveElement($entry))->toBeTrue();

            return $entry->id;
        });

    $orderBy = $this->elementSources
        ->getSourceSortOptions(Entry::class, "section:$section->uid")
        ->get("field:$field->uid")['orderBy'];

    expect(Entry::find()->id($ids->all())->orderBy($orderBy)->ids())
        ->toBe([$ids['a'], $ids['b'], $ids['c']]);
});

it('offers one column for a renamed field instance placed in several field layouts', function (): void {
    $field = Field::factory()->create(['handle' => 'plainText', 'name' => 'Plain Text', 'type' => PlainText::class]);
    Fields::refreshFields();

    $layouts = collect([
        ['Plain Text 2', true],
        ['Plain Text 2', true],
        ['Other Text', false],
    ])->map(fn (array $config) => FieldLayoutModel::factory()->withContentTab([
        ...($config[1] ? [new CustomField(config: ['fieldUid' => $field->uid])] : []),
        new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'plainText2', 'label' => $config[0]]),
    ])->create())->map(fn (FieldLayoutModel $layout) => Fields::getLayoutById($layout->id));

    $attributes = $this->elementSources->getTableAttributesForFieldLayouts($layouts);

    expect($attributes->pluck('label')->all())->toEqualCanonicalizing(['Plain Text', 'Plain Text 2', 'Other Text']);
});

it('keeps renamed field instances apart when their labels translate to the same text', function (): void {
    $field = Field::factory()->create(['handle' => 'plainText', 'name' => 'Plain Text', 'type' => PlainText::class]);
    Fields::refreshFields();
    $messages = new InMemoryMessageSource;
    $messages->write('site', 'de', ['Headline' => 'Titel', 'Title' => 'Titel']);
    I18N::addCategorySources(new CategorySource('site', $messages, new IntlMessageFormatter));
    app()->setLocale('de');

    $layouts = collect(['Headline', 'Title'])
        ->map(fn (string $label) => FieldLayoutModel::factory()->withContentTab([
            new CustomField(config: ['fieldUid' => $field->uid, 'handle' => 'plainText2', 'label' => $label]),
        ])->create())
        ->map(fn (FieldLayoutModel $layout) => Fields::getLayoutById($layout->id));

    expect(t('Headline', category: 'site'))->toBe('Titel')
        ->and($this->elementSources->getTableAttributesForFieldLayouts($layouts)->pluck('label')->all())->toBe(['Titel', 'Titel']);
});
