<?php

declare(strict_types=1);

namespace CraftCms\Cms\Entry\Data;

use CraftCms\Cms\Cms;
use CraftCms\Cms\Component\Component;
use CraftCms\Cms\Component\Contracts\Actionable;
use CraftCms\Cms\Component\Contracts\Chippable;
use CraftCms\Cms\Component\Contracts\Colorable;
use CraftCms\Cms\Component\Contracts\CpEditable;
use CraftCms\Cms\Component\Contracts\Describable;
use CraftCms\Cms\Component\Contracts\Iconic;
use CraftCms\Cms\Component\Contracts\Indicative;
use CraftCms\Cms\Cp\Html\ElementHtml;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Entry\Validation\EntryTypeRules;
use CraftCms\Cms\Field\Contracts\ElementContainerFieldInterface;
use CraftCms\Cms\Field\Contracts\FieldInterface;
use CraftCms\Cms\Field\Enums\TranslationMethod;
use CraftCms\Cms\FieldLayout\Concerns\HasFieldLayout;
use CraftCms\Cms\FieldLayout\Contracts\CustomFieldLayoutProviderInterface;
use CraftCms\Cms\Gql\Contracts\GqlInlineFragmentInterface;
use CraftCms\Cms\PageMeta\Data\EntryTypeSchema;
use CraftCms\Cms\Section\Data\Section;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Url;
use CraftCms\RulesetValidation\Attributes\Ruleset;
use Override;
use RuntimeException;
use Stringable;
use Yiisoft\Html\Tag\Ul;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Ruleset(EntryTypeRules::class)]
class EntryType extends Component implements Actionable, Chippable, Colorable, CpEditable, CustomFieldLayoutProviderInterface, Describable, GqlInlineFragmentInterface, Iconic, Indicative, Stringable
{
    use HasFieldLayout;

    public ?int $id = null;

    public ?string $name = null;

    public ?string $handle = null;

    public ?string $description = null;

    public ?string $icon = null;

    public ?Color $color = null;

    public string $uiLabelFormat = '{title}';

    public bool $hasTitleField = true;

    public TranslationMethod $titleTranslationMethod = TranslationMethod::Site;

    public ?string $titleTranslationKeyFormat = null;

    public ?string $titleFormat = null;

    public ?bool $allowLineBreaksInTitles = false;

    public ?bool $showSlugField = true;

    public TranslationMethod $slugTranslationMethod = TranslationMethod::Site;

    public ?string $slugTranslationKeyFormat = null;

    public ?bool $showStatusField = true;

    public ?bool $showPostDateField = true;

    public ?bool $showExpiryDateField = true;

    /**
     * @var array<string, mixed> The JSON-LD settings: the schema.org `type`, the `properties` that map schema.org
     *                           properties to field handles, and whether to publish `authors`
     *
     * @see EntryTypeSchema
     */
    public array $schema = [];

    public ?string $uid = null;

    public bool $validateHandleUniqueness = true;

    public ?string $group = null;

    public ?self $original = null;

    public function __construct(
        array|object $config = [],
    ) {
        $config = (array) $config;

        foreach (['title', 'slug'] as $attribute) {
            if (is_string($config["{$attribute}TranslationMethod"] ?? null)) {
                $config["{$attribute}TranslationMethod"] = TranslationMethod::fromStored(
                    $config["{$attribute}TranslationMethod"],
                    $config["{$attribute}TranslationKeyFormat"] ?? null,
                );
            }
        }

        parent::__construct($config);

        if ($this->titleFormat === '') {
            $this->titleFormat = null;
        }

        if ($this->titleTranslationKeyFormat === '') {
            $this->titleTranslationKeyFormat = null;
        }

        if ($this->slugTranslationKeyFormat === '') {
            $this->slugTranslationKeyFormat = null;
        }
    }

    #[Override]
    public function validationData(): array
    {
        try {
            $fieldLayout = $this->getFieldLayout();
        } catch (RuntimeException) {
            $fieldLayout = null;
        }

        return array_merge(parent::validationData(), [
            'fieldLayout' => $fieldLayout,
        ]);
    }

    public static function get(int|string $id): ?self
    {
        return EntryTypes::getEntryTypeById($id);
    }

    public function getElementType(): string
    {
        return Entry::class;
    }

    public function getUiLabel(): string
    {
        return t($this->name, category: 'site');
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function getIcon(): ?string
    {
        return $this->icon;
    }

    public function getIndicators(): array
    {
        if (! isset($this->original)) {
            return [];
        }

        $indicators = [];

        $attributes = array_values(array_filter([
            $this->name !== $this->original->name ? t('Name') : null,
            $this->handle !== $this->original->handle ? t('Handle') : null,
            $this->description !== $this->original->description ? t('Description') : null,
        ]));

        if ($attributes !== []) {
            array_unshift($indicators, [
                'label' => t('This entry type’s {attributes} {totalAttributes, plural, =1{has} other{have}} been overridden.', [
                    'attributes' => mb_strtolower(collect($attributes)->sentence()),
                    'totalAttributes' => count($attributes),
                ]),
                'icon' => 'pencil',
                'iconColor' => 'teal',
            ]);
        }

        return $indicators;
    }

    public function getColor(): ?Color
    {
        return $this->color;
    }

    public function getActionMenuItems(): array
    {
        if (! $this->id) {
            return [];
        }

        if (! currentUser()?->isAdmin()) {
            return [];
        }

        if (! Cms::config()->allowAdminChanges) {
            return [];
        }

        return [
            [
                'id' => sprintf('action-edit-%s', mt_rand()),
                'icon' => 'gear',
                'label' => t('Entry type settings'),
                'action' => [
                    'type' => 'event',
                    'name' => 'craft:edit-entry-type',
                    'detail' => ['entryTypeId' => $this->id],
                ],
            ],
        ];
    }

    /** @return array<string, int|\Closure> */
    public function getMetadata(): array
    {
        return [
            t('ID') => $this->id,
            t('Used by') => function (): string|Ul {
                $usages = $this->findUsages();
                if ($usages === []) {
                    return Html::tag('i', t('No usages'));
                }

                $elementHtml = app(ElementHtml::class);
                $labels = [];
                $items = array_map(function (Section|ElementContainerFieldInterface $usage) use (&$labels, $elementHtml) {
                    $labels[] = $usage->getUiLabel();

                    return $elementHtml->chipHtml($usage, [
                        'appearance' => 'plain',
                        'autoReload' => false,
                        'hyperlink' => true,
                        'showStatus' => false,
                        // Fields without their own icon show their type's.
                        'attributes' => $usage instanceof FieldInterface && ! $usage instanceof Iconic
                            ? ['icon' => Icons::resolveIconName($usage::icon())]
                            : [],
                    ]);
                }, $usages);

                // sort by label
                array_multisort($labels, SORT_ASC, $items);

                return Html::ul($items, encode: false);
            },
        ];
    }

    /**
     * Use the handle as the string representation.
     */
    public function __toString(): string
    {
        return (string) $this->handle ?: self::class;
    }

    public function getHandle(): ?string
    {
        return $this->handle;
    }

    public function getFieldContext(): string
    {
        return 'global';
    }

    public function getEagerLoadingPrefix(): string
    {
        return $this->handle;
    }

    public function getCpEditUrl(): ?string
    {
        if (! $this->id || ! currentUser()?->isAdmin()) {
            return null;
        }

        return Url::cpUrl("settings/entry-types/$this->id");
    }

    /**
     * Returns the entry type’s config.
     */
    /** @return array<string, mixed> */
    public function getConfig(): array
    {
        $config = [
            'name' => $this->name,
            'handle' => $this->handle,
            'description' => $this->description ?: null,
            'icon' => $this->icon || $this->icon === '0' ? $this->icon : null,
            'color' => $this->color?->value,
            'uiLabelFormat' => $this->uiLabelFormat,
            'hasTitleField' => $this->hasTitleField,
            'titleTranslationMethod' => $this->titleTranslationMethod->value,
            'titleTranslationKeyFormat' => $this->titleTranslationKeyFormat ?: null,
            'titleFormat' => $this->titleFormat ?: null,
            'allowLineBreaksInTitles' => $this->allowLineBreaksInTitles,
            'showSlugField' => $this->showSlugField,
            'slugTranslationMethod' => $this->slugTranslationMethod->value,
            'slugTranslationKeyFormat' => $this->slugTranslationKeyFormat ?: null,
            'showStatusField' => $this->showStatusField,
            'showPostDateField' => $this->showPostDateField,
            'showExpiryDateField' => $this->showExpiryDateField,
        ];

        // Leave the key out when it has the defaults, so existing entry types’ config doesn’t change
        if ($this->schema !== []) {
            $config['schema'] = $this->schema;
        }

        $fieldLayout = $this->getFieldLayout();

        if ($fieldLayoutConfig = $fieldLayout->getConfig()) {
            $config['fieldLayouts'] = [
                $fieldLayout->uid => $fieldLayoutConfig,
            ];
        }

        return $config;
    }

    /**
     * Returns the entry type’s usage info, possibly with name and handle override values.
     */
    /** @return array<string, int|string|null> */
    public function getUsageConfig(): array
    {
        $config = ['uid' => $this->uid];

        if (! isset($this->original)) {
            return $config;
        }

        if ($this->name !== $this->original->name) {
            $config['name'] = $this->name;
        }

        if ($this->handle !== $this->original->handle) {
            $config['handle'] = $this->handle;
        }

        if ($this->description !== $this->original->description) {
            $config['description'] = $this->description;
        }

        if (isset($this->group)) {
            $config['group'] = $this->group;
        }

        return $config;
    }

    /**
     * Returns an array of sections and custom fields that make use of this entry type.
     *
     * @return array<Section|ElementContainerFieldInterface>
     */
    public function findUsages(): array
    {
        if (! isset($this->id)) {
            return [];
        }

        $usages = [];

        // Sections
        foreach (Sections::getAllSections() as $section) {
            foreach ($section->getEntryTypes() as $entryType) {
                if ($entryType->id === $this->id) {
                    $usages[] = $section;
                    break;
                }
            }
        }

        // Fields
        foreach (Fields::getNestedEntryFieldTypes() as $type) {
            /** @var ElementContainerFieldInterface[] $fields */
            $fields = Fields::getFieldsByType($type);
            foreach ($fields as $field) {
                foreach ($field->getFieldLayoutProviders() as $provider) {
                    if ($provider instanceof self && $provider->id === $this->id) {
                        $usages[] = $field;
                    }
                }
            }
        }

        return $usages;
    }
}
