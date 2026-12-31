<?php

declare(strict_types=1);

namespace CraftCms\Cms\Http\ViewModels;

use CraftCms\Cms\Cp\Html\ContentHtml;
use CraftCms\Cms\Cp\SelectOptions;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Experiment\Experiments;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\Field\Markdown as MarkdownField;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutElement;
use CraftCms\Cms\FieldLayout\LayoutElements\Entries\EntryTitleField;
use CraftCms\Cms\Http\Controllers\Settings\EntryTypesController;
use CraftCms\Cms\JsonLd\Vocabulary;
use CraftCms\Cms\PageMeta\Data\EntryTypeSchema;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\ColorSelect;
use CraftCms\Cms\Ui\Controls\Combobox;
use CraftCms\Cms\Ui\Controls\FieldLayoutDesigner;
use CraftCms\Cms\Ui\Controls\Handle;
use CraftCms\Cms\Ui\Controls\IconPicker;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Markdown as MarkdownControl;
use CraftCms\Cms\Ui\Controls\Table;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\HiddenField;
use CraftCms\Cms\Ui\Nodes\Outlet;
use CraftCms\Cms\Ui\Nodes\Tab;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiPayload;
use CraftCms\Cms\Ui\UiResolver;
use Illuminate\Support\Collection;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class EntryTypeEditViewModel extends ViewModel
{
    /**
     * Schema types to list first in the Schema Type menu, each with the properties to list first in the Properties
     * table. A type also gets the properties of any type here it’s a subtype of, so `BlogPosting` lists `Article`’s.
     *
     * @var array<string, list<string>>
     */
    private const array COMMON_SCHEMA_TYPES = [
        'Article' => ['keywords', 'articleSection', 'author'],
        'BlogPosting' => [],
        'NewsArticle' => [],
        'TechArticle' => [],
        'WebPage' => [],
        'AboutPage' => [],
        'CollectionPage' => [],
        'ContactPage' => [],
        'FAQPage' => [],
        'Event' => ['startDate', 'endDate', 'location'],
        'Product' => ['brand', 'offers'],
        'Recipe' => ['recipeIngredient', 'recipeInstructions'],
    ];

    /**
     * Properties every type lists first. An empty mapping starts with a row for each, so admins only have to pick
     * fields. Saving drops rows without a field.
     *
     * @var list<string>
     */
    private const array DEFAULT_SCHEMA_PROPERTIES = ['description', 'image'];

    /** @param array<string, mixed>|null $values */
    public function __construct(
        private readonly EntryType $entryType,
        private readonly bool $brandNew,
        private readonly bool $readOnly = false,
        private readonly ?array $values = null,
    ) {}

    public function ui(): UiPayload
    {
        $values = $this->values ?? $this->initialValues();
        $handle = Handle::make('handle');
        $objectTemplateTriggers = SelectOptions::getObjectTemplateTextExpanderTriggers(
            Entry::class,
            [$this->entryType->getFieldLayout()],
        );
        $objectTemplateTip = SelectOptions::getObjectTemplateTip();

        if ($this->brandNew && empty($values['handle'])) {
            $handle->source('name');
        }

        $settings = Tab::make('settings', t('Settings'), [
            Field::make(t('Name'), Text::make('name')->autofocus())
                ->instructions(t('What this entry type will be called in the control panel.'))
                ->required(),
            Field::make(t('Handle'), $handle)
                ->instructions(t('How you’ll refer to this entry type in the templates.'))
                ->required(),
            Field::make(t('Description'), MarkdownControl::make('description')->toolbarButtons(MarkdownField::DEFAULT_TOOLBAR_BUTTONS)->rows(1)),
            Field::make(t('UI Label Format'), Text::make('uiLabelFormat')
                ->monospace()
                ->textExpanderTriggers($objectTemplateTriggers))
                ->instructions(t('How {type} of this type should be labeled in the control panel.', ['type' => Entry::pluralLowerDisplayName()]))
                ->tip($objectTemplateTip),
        ]);

        if (Sites::isMultiSite()) {
            $settings->add(
                Field::make(
                    t('Title Translation Method'),
                    Choice::make('titleTranslationMethod')->options(TranslationMethod::asOptions())->reactive(),
                )->instructions(t('How should the title be translated?')),
            );

            if (($values['titleTranslationMethod'] ?? null) === TranslationMethod::Custom->value) {
                $settings->add(Group::make('entry-type-title-translation-settings', [
                    Field::make(
                        t('Title Translation Key Format'),
                        Text::make('titleTranslationKeyFormat')
                            ->monospace()
                            ->textExpanderTriggers($objectTemplateTriggers),
                    )->tip($objectTemplateTip),
                ])->dependsOn('titleTranslationMethod'));
            }
        }

        $settings->add(
            Field::make(t('Default Title Format'), Text::make('titleFormat')
                ->monospace()
                ->textExpanderTriggers($objectTemplateTriggers))
                ->instructions(t('The format that {type} titles should take when generated.', ['type' => Entry::lowerDisplayName()]))
                ->tip($objectTemplateTip),
            Field::make(t('Allow line breaks in titles'), Lightswitch::make('allowLineBreaksInTitles')),
            Field::make(t('Show the Slug field'), Lightswitch::make('showSlugField')->reactive()),
        );

        if (Sites::isMultiSite() && ($values['showSlugField'] ?? false)) {
            $slugSettings = [
                Field::make(
                    t('Slug Translation Method'),
                    Choice::make('slugTranslationMethod')->options(TranslationMethod::asOptions())->reactive(),
                )->instructions(t('How should slugs be translated?')),
            ];

            if (($values['slugTranslationMethod'] ?? null) === TranslationMethod::Custom->value) {
                $slugSettings[] = Group::make('entry-type-slug-translation-settings', [
                    Field::make(
                        t('Slug Translation Key Format'),
                        Text::make('slugTranslationKeyFormat')
                            ->monospace()
                            ->textExpanderTriggers($objectTemplateTriggers),
                    )->tip($objectTemplateTip),
                ])->dependsOn('slugTranslationMethod');
            }

            $settings->add(Group::make('entry-type-slug-settings', $slugSettings)
                ->dependsOn('showSlugField'));
        }

        $settings->add(
            Field::make(t('Show the Status field'), Lightswitch::make('showStatusField')),
            Field::make(t('Show the Post Date field'), Lightswitch::make('showPostDateField')),
            Field::make(t('Show the Expiry Date field'), Lightswitch::make('showExpiryDateField')),
        );

        $ui = Ui::make([
            HiddenField::make('entryTypeId'),
            $settings,
            Tab::make('content', t('Content'), [
                Field::make(null, FieldLayoutDesigner::make('fieldLayout')
                    ->elementType(Entry::class)
                    ->withGeneratedFields()
                    ->withCardViewDesigner()
                    ->cardViewDesignerOutlet('entry-type.card-view-designer')),
            ]),
            Tab::make('appearance', t('Appearance'), [
                // Shown beside the card preview, in the card view designer’s
                // settings, since they appear on cards too.
                Group::make('display-settings', [
                    Field::make(t('Color'), ColorSelect::make('color')
                        ->allowTransparent()
                        ->blankLabel(t('No color'))
                        // The component's own palette is wider than the Color enum.
                        ->colors(array_column(Color::cases(), 'value'))),
                    Field::make(t('Icon'), IconPicker::make('icon')->sets('*')),
                ])->outlet('field-layout-designer.appearance'),
                Outlet::make('card-view-designer', 'entry-type.card-view-designer'),
            ]),
            ...(app(Experiments::class)->isInstalled('structuredData') ? [$this->structuredDataTab($values)] : []),
        ]);

        return app(UiResolver::class)->resolve($ui, new UiContext(
            values: $values,
            mode: $this->readOnly ? ControlMode::ReadOnly : ControlMode::Editable,
            refreshable: ! $this->readOnly,
        ));
    }

    /** @return array{method: 'post', url: string} */
    public function submit(): array
    {
        return [
            'method' => 'post',
            'url' => action([EntryTypesController::class, 'store']),
        ];
    }

    public function refreshUrl(): ?string
    {
        return $this->readOnly
            ? null
            : action([EntryTypesController::class, 'renderUi']);
    }

    public function brandNew(): bool
    {
        return $this->brandNew;
    }

    public function lowerTypeName(): string
    {
        return Entry::lowerDisplayName();
    }

    public function metadataHtml(): ?string
    {
        return $this->entryType->id
            ? app(ContentHtml::class)->metadataHtml($this->entryType->getMetadata())
            : null;
    }

    /**
     * Returns the Structured Data tab, which sets how entries of this type appear in JSON-LD.
     *
     * @param  array<string, mixed>  $values
     */
    private function structuredDataTab(array $values): Tab
    {
        $vocabulary = app(Vocabulary::class);
        $schemaType = Arr::get($values, 'schema.type');
        $schemaType = is_string($schemaType) && $vocabulary->hasType($schemaType) ? $schemaType : EntryTypeSchema::DEFAULT_TYPE;
        $options = fn (iterable $names) => collect($names)
            ->unique()
            ->map(fn (string $name): array => ['label' => $name, 'value' => $name])
            ->values()
            ->all();

        $properties = collect(self::DEFAULT_SCHEMA_PROPERTIES)
            ->merge(collect(self::COMMON_SCHEMA_TYPES)
                ->filter(fn (array $properties, string $type) => $vocabulary->isA($schemaType, $type))
                ->flatten())
            ->merge($vocabulary->properties($schemaType))
            ->unique();
        $rows = Arr::get($values, 'schema.properties');
        $mapped = collect(is_array($rows) ? $rows : [])->map(fn (array $row) => $row['property'] ?? '');
        $propertyControl = fn (Collection $exclude): Combobox => Combobox::make('property')
            ->showAllOnEmpty()
            ->options($options($properties->diff($exclude)));

        // Each row lists the properties other rows haven’t mapped yet
        $cellOptions = $mapped
            ->map(fn (string $property): array => ['property' => ['control' => $propertyControl($mapped->diff([$property]))]])
            ->all();

        $fieldOptions = collect(self::fieldLayout($values, $this->entryType)->getCustomFields())
            ->map(fn ($field): array => ['label' => sprintf('%s (%s)', $field->name, $field->handle), 'value' => $field->handle])
            ->all();

        return Tab::make('structured-data', t('Structured Data'), [
            Field::make(t('Schema Type'), Combobox::make(['schema', 'type'])
                ->clearable()
                ->showAllOnEmpty()
                ->placeholder(EntryTypeSchema::DEFAULT_TYPE)
                ->options($options([...array_keys(self::COMMON_SCHEMA_TYPES), ...$vocabulary->types()]))
                ->reactive())
                ->instructions(t('The {url} type that describes {type} of this type. Choose `WebPage` to describe them only as pages.', [
                    'url' => '[schema.org](https://schema.org/docs/full.html)',
                    'type' => Entry::pluralLowerDisplayName(),
                ])),
            Field::make(t('Properties'), Table::make(['schema', 'properties'])
                ->columns([
                    'property' => ['heading' => t('Property'), 'width' => '50%', 'control' => $propertyControl($mapped)],
                    'field' => ['heading' => t('Field'), 'width' => '50%', 'control' => Choice::make('field')->options($fieldOptions)],
                ])
                ->cellOptions($cellOptions)
                ->addRowLabel(t('Add a property'))
                ->allowAdd()
                ->allowDelete()
                ->allowReorder()
                ->reactive())
                ->instructions(t('Map fields to the type’s schema.org properties, such as `description` or `recipeIngredient`. To map a field you just added to the layout, save the entry type first.')),
            // Only articles list their authors
            ...($vocabulary->isA($schemaType, 'Article') ? [
                Field::make(t('Publish author names'), Lightswitch::make(['schema', 'authors']))
                    ->instructions(t('List the authors who have a full name. Craft never publishes usernames.')),
            ] : []),
        ]);
    }

    /**
     * Returns the field layout from the form’s values. When the form refreshes, that’s the only layout it has.
     *
     * @param  array<string, mixed>  $values
     */
    private static function fieldLayout(array $values, EntryType $entryType): FieldLayout
    {
        return is_array($values['fieldLayout'] ?? null)
            ? FieldLayout::createFromConfig(Arr::except($values['fieldLayout'], ['id', 'uid']))
            : $entryType->getFieldLayout();
    }

    /**
     * @return array{type: string, properties: list<array{property: string, field: string}>, authors: bool}
     */
    private function schemaValues(EntryTypeSchema $schema): array
    {
        return [
            'type' => $schema->type !== EntryTypeSchema::DEFAULT_TYPE ? $schema->type : '',
            'properties' => $schema->properties !== []
                ? array_map(
                    fn (string $property, string $field): array => ['property' => $property, 'field' => $field],
                    array_keys($schema->properties),
                    $schema->properties,
                )
                : array_map(fn (string $property): array => ['property' => $property, 'field' => ''], self::DEFAULT_SCHEMA_PROPERTIES),
            'authors' => $schema->authors,
        ];
    }

    /** @return array<string, mixed> */
    private function initialValues(): array
    {
        $fieldLayout = $this->entryType->getFieldLayout();

        if ($this->entryType->hasTitleField && ! $fieldLayout->isFieldIncluded('title')) {
            $fieldLayout->prependElements([new EntryTitleField]);
        } elseif (! $this->entryType->hasTitleField) {
            foreach ($fieldLayout->getTabs() as $tab) {
                $tab->setElements(array_values(array_filter(
                    $tab->getElements(),
                    fn (FieldLayoutElement $element): bool => ! $element instanceof EntryTitleField,
                )));
            }
        }

        return [
            'entryTypeId' => $this->entryType->id,
            'name' => $this->entryType->name ?? '',
            'handle' => $this->entryType->handle ?? '',
            'description' => $this->entryType->description ?? '',
            'icon' => $this->entryType->icon ?? '',
            'color' => $this->entryType->color->value ?? '',
            'uiLabelFormat' => $this->entryType->uiLabelFormat,
            'titleTranslationMethod' => $this->entryType->titleTranslationMethod->value,
            'titleTranslationKeyFormat' => $this->entryType->titleTranslationKeyFormat ?? '',
            'titleFormat' => $this->entryType->titleFormat ?? '',
            'allowLineBreaksInTitles' => (bool) $this->entryType->allowLineBreaksInTitles,
            'showSlugField' => (bool) $this->entryType->showSlugField,
            'slugTranslationMethod' => $this->entryType->slugTranslationMethod->value,
            'slugTranslationKeyFormat' => $this->entryType->slugTranslationKeyFormat ?? '',
            'showStatusField' => (bool) $this->entryType->showStatusField,
            'showPostDateField' => (bool) $this->entryType->showPostDateField,
            'showExpiryDateField' => (bool) $this->entryType->showExpiryDateField,
            'schema' => $this->schemaValues(EntryTypeSchema::forEntryType($this->entryType)),
            'fieldLayout' => [
                'id' => $fieldLayout->id,
                'uid' => $fieldLayout->uid,
                ...($fieldLayout->getConfig() ?? []),
            ],
        ];
    }
}
