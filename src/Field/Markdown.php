<?php

declare(strict_types=1);

namespace CraftCms\Cms\Field;

use Closure;
use CraftCms\Cms\Cp\RequestedSite;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Entry\Elements\Entry;
use CraftCms\Cms\Field\Concerns\MasksText;
use CraftCms\Cms\Field\Concerns\ProvidesAssetSettings;
use CraftCms\Cms\Field\Concerns\ProvidesLinkField;
use CraftCms\Cms\Field\Concerns\TracksReferences;
use CraftCms\Cms\Field\Conditions\TextFieldConditionRule;
use CraftCms\Cms\Field\Contracts\InlineEditableFieldInterface;
use CraftCms\Cms\Field\Contracts\InputSchemaFieldInterface;
use CraftCms\Cms\Field\Contracts\MaskableFieldInterface;
use CraftCms\Cms\Field\Contracts\MergeableFieldInterface;
use CraftCms\Cms\Field\Contracts\SortableFieldInterface;
use CraftCms\Cms\Field\Contracts\TracksReferencesFieldInterface;
use CraftCms\Cms\Field\Data\MarkdownData;
use CraftCms\Cms\Gql\GqlHelper;
use CraftCms\Cms\Markdown\Markdown as MarkdownService;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\HtmlSanitizers;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Markdown as MarkdownControl;
use CraftCms\Cms\Ui\Controls\Number;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Nodes\Field as UiField;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use GraphQL\Type\Definition\ResolveInfo;
use GraphQL\Type\Definition\Type;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;
use Override;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
class Markdown extends Field implements InlineEditableFieldInterface, InputSchemaFieldInterface, MaskableFieldInterface, MergeableFieldInterface, SortableFieldInterface, TracksReferencesFieldInterface
{
    use MasksText {
        maskLimit as private textMaskLimit;
    }
    use ProvidesAssetSettings;
    use ProvidesLinkField;
    use TracksReferences;

    public const string TOOLBAR_BOLD = 'bold';

    public const string TOOLBAR_ITALIC = 'italic';

    public const string TOOLBAR_STRIKETHROUGH = 'strikethrough';

    public const string TOOLBAR_HEADING_1 = 'h1';

    public const string TOOLBAR_HEADING_2 = 'h2';

    public const string TOOLBAR_HEADING_3 = 'h3';

    public const string TOOLBAR_HEADING_4 = 'h4';

    public const string TOOLBAR_HEADING_5 = 'h5';

    public const string TOOLBAR_HEADING_6 = 'h6';

    public const string TOOLBAR_QUOTE = 'quote';

    public const string TOOLBAR_CODE = 'code';

    public const string TOOLBAR_UNORDERED_LIST = 'unordered-list';

    public const string TOOLBAR_ORDERED_LIST = 'ordered-list';

    public const string TOOLBAR_CHECK_LIST = 'check-list';

    public const string TOOLBAR_LINK = 'link';

    public const string TOOLBAR_ASSET = 'asset';

    public const string TOOLBAR_PREVIEW = 'preview';

    public const string TOOLBAR_GUIDE = 'guide';

    public const array DEFAULT_TOOLBAR_BUTTONS = [
        self::TOOLBAR_BOLD,
        self::TOOLBAR_ITALIC,
        self::TOOLBAR_CODE,
        self::TOOLBAR_UNORDERED_LIST,
        self::TOOLBAR_ORDERED_LIST,
        self::TOOLBAR_LINK,
        self::TOOLBAR_ASSET,
        self::TOOLBAR_PREVIEW,
    ];

    public const array DEFAULT_LINK_TYPES = [
        'entry',
        'url',
    ];

    public const array SUPPORTED_LINK_ADVANCED_FIELDS = [
        'urlSuffix',
        'title',
    ];

    public string $flavor = MarkdownService::FLAVOR_GFM;

    public bool $encode = false;

    public bool $inlineOnly = false;

    public bool $showToolbar = true;

    public bool $showStats = false;

    public bool $sanitizeHtml = true;

    public ?string $htmlSanitizer = null;

    /**
     * The maximum number of bytes of rendered HTML the HTML sanitizer reads, or `null` to use the sanitizer’s own limit.
     */
    public ?int $htmlSanitizerInputLimit = null;

    /** @var list<string> */
    public array $toolbarButtons = self::DEFAULT_TOOLBAR_BUTTONS;

    /** @var list<string> */
    public array $linkSettingsTypes = self::DEFAULT_LINK_TYPES;

    /** @var array<string, array<string, mixed>> */
    public array $linkSettingsTypeSettings = [];

    public bool $linkSettingsShowLabelField = false;

    /** @var list<string> */
    public array $linkSettingsAdvancedFields = [];

    public ?string $placeholder = null;

    public int $initialRows = 8;

    public ?int $charLimit = null;

    public ?int $byteLimit = null;

    /** @param array<string, mixed> $config */
    public function __construct(array $config = [])
    {
        if (isset($config['limitUnit'], $config['fieldLimit'])) {
            if ($config['limitUnit'] === 'chars') {
                $config['charLimit'] = (int) $config['fieldLimit'] ?: null;
            } else {
                $config['byteLimit'] = (int) $config['fieldLimit'] ?: null;
            }
        }

        if (array_key_exists('toolbarButtons', $config)) {
            $config['toolbarButtons'] = match (true) {
                $config['toolbarButtons'] === null,
                $config['toolbarButtons'] === '' => [],
                is_array($config['toolbarButtons']) => $config['toolbarButtons'],
                default => [$config['toolbarButtons']],
            };
        }

        $config = $this->prepareLinkSettingsConfig($config);
        $config = $this->prepareAssetSettingsConfig($config);

        if (($config['htmlSanitizer'] ?? null) === '') {
            $config['htmlSanitizer'] = null;
        }

        if (array_key_exists('htmlSanitizerInputLimit', $config)) {
            $config['htmlSanitizerInputLimit'] = (int) $config['htmlSanitizerInputLimit'] ?: null;
        }

        unset(
            $config['limitUnit'],
            $config['fieldLimit'],
            $config['maxLengthUnit'],
            $config['columnType'],
        );

        parent::__construct($config);

        if (isset($this->placeholder)) {
            $this->placeholder = Str::shortcodesToEmoji($this->placeholder);
        }

        $this->addDefaultAssetSelectionCondition($config);
    }

    #[Override]
    public static function displayName(): string
    {
        return t('Markdown');
    }

    #[Override]
    public static function icon(): string
    {
        return 'markdown';
    }

    #[Override]
    public static function phpType(): string
    {
        return sprintf('\\%s|null', MarkdownData::class);
    }

    #[Override]
    public function uiControl(FieldContext $context): Control
    {
        return MarkdownControl::make($context->path)
            ->rows($this->initialRows)
            ->placeholder($this->placeholder === null ? null : t($this->placeholder, category: 'site'))
            ->maxLength($this->charLimit)
            ->toolbarButtons($this->toolbarButtons)
            ->showToolbar($this->showToolbar)
            ->showStats($this->showStats)
            ->types($this->linkPickerConfig())
            ->showLabelField($this->linkSettingsShowLabelField)
            ->advancedFields($this->linkSettingsAdvancedFields)
            ->assetSources($this->assetSourceKeys())
            ->assetCondition($this->getAssetSelectionCondition())
            ->assetReferenceElement($context->element)
            // Let the selection condition determine whether they can view unpermitted files
            ->assetAnyUploader()
            ->uploadFolderId($this->uploadFolderId())
            ->uploadSiteId($context->element->siteId ?? app(RequestedSite::class)->get()->id ?? Sites::getCurrentSite()->id)
            ->fieldId($this->id)
            ->value($context->value instanceof MarkdownData ? $context->value->getRaw() : $context->value);
    }

    #[Override]
    public function settingsUi(UiContext $context = new UiContext): Ui
    {
        $htmlSanitizerMissing = $this->htmlSanitizer !== null && ! HtmlSanitizers::has($this->htmlSanitizer);

        return Ui::make([
            UiField::make(t('Markdown Flavor'))
                ->instructions(t('The Markdown flavor that should be used when rendering this field.'))
                ->control(Choice::make('flavor')->options(self::flavorOptions())->value($this->flavor)),
            UiField::make(t('Inline Only'))
                ->instructions(t('Whether the field should only render inline Markdown, without wrapping paragraphs.'))
                ->control(Lightswitch::make('inlineOnly')->value($this->inlineOnly)),
            UiField::make(t('Show Toolbar'))
                ->instructions(t('Whether the editor toolbar should be visible.'))
                ->control(Lightswitch::make('showToolbar')->value($this->showToolbar)),
            UiField::make(t('Toolbar Buttons'))
                ->instructions(t('Choose which buttons should be available in the editor toolbar.'))
                ->control(Choice::make('toolbarButtons')
                    ->multiple()
                    ->options(array_map(fn (array $option): array => Arr::only($option, ['label', 'value']), self::toolbarButtonOptions()))
                    ->value($this->toolbarButtons)),
            UiField::make(t('Show Stats'))
                ->instructions(t('Whether the editor should show character, word, and line counts.'))
                ->control(Lightswitch::make('showStats')->value($this->showStats)),
            UiField::make(t('Placeholder Text'))
                ->instructions(t('The text that will be shown if the field doesn’t have a value.'))
                ->control(Text::make('placeholder')->value($this->placeholder)),
            UiField::make(t('Initial Rows'))
                ->control(Number::make('initialRows')->min(1)->value($this->initialRows)),
        ])->addGroup(t('Field Limit'), fn (Group $group): Group => $group
            ->instructions(t('The maximum number of characters or bytes the field is allowed to have.'))
            ->asField()
            ->add(
                UiField::make(t('Maximum'))
                    ->control(Number::make('fieldLimit')
                        ->min(1)
                        ->size(3)
                        ->deltaGroupAtNamespace()
                        ->value($this->charLimit ?? $this->byteLimit)),
                UiField::make(t('Unit'))
                    ->control(Choice::make('limitUnit')
                        ->deltaGroupAtNamespace()
                        ->options([
                            ['label' => t('Characters'), 'value' => 'chars'],
                            ['label' => t('Bytes'), 'value' => 'bytes'],
                        ])
                        ->value($this->byteLimit ? 'bytes' : 'chars')),
            ), 'markdown-field-limit')
            ->addGroup(t('Links'), fn (Group $group): Group => $group
                ->collapsible()
                ->add(...$this->linkSettingsNodes()), 'markdown-link-settings')
            ->addGroup(t('Assets'), fn (Group $group): Group => $group
                ->collapsible()
                ->add(...$this->assetSettingsNodes()), 'markdown-asset-settings')
            ->addGroup(t('Advanced'), fn (Group $group): Group => $group
                ->collapsible()
                ->add(
                    UiField::make(t('Encode HTML'))
                        ->instructions(t('Whether HTML should be encoded before rendering the Markdown.'))
                        ->warning(t('Enabling this will enforce the Original Markdown flavor.'))
                        ->control(Lightswitch::make('encode')->value($this->encode)),
                    UiField::make(t('Sanitize HTML'))
                        ->instructions(t('Removes any potentially-malicious code on save, by running the submitted data through an HTML sanitizer.'))
                        ->warning(t('Disable this at your own risk!'))
                        ->control(Lightswitch::make('sanitizeHtml')->value($this->sanitizeHtml)),
                    UiField::make(t('HTML Sanitizer'))
                        ->warning($htmlSanitizerMissing
                            ? t('The “{name}” HTML sanitizer isn’t registered anymore, so the default sanitizer is used instead.', ['name' => $this->htmlSanitizer])
                            : null)
                        ->control(Choice::make('htmlSanitizer')
                            ->options($this->htmlSanitizerOptions()->all())
                            ->value($htmlSanitizerMissing ? 'default' : ($this->htmlSanitizer ?? 'default'))),
                    UiField::make(t('HTML Sanitizer Input Limit'))
                        ->instructions(t('The maximum number of bytes of rendered HTML the sanitizer reads. Values that render to more can’t be saved. Leave blank to use the sanitizer’s own limit, which is 20,000 bytes by default.'))
                        ->warning(t('Higher limits take more time and memory to sanitize each value.'))
                        ->control(Number::make('htmlSanitizerInputLimit')->min(1)->size(7)->value($this->htmlSanitizerInputLimit)),
                ), 'markdown-advanced-settings');
    }

    /** @return list<array{label: string, value: string, icon: string}> */
    public static function toolbarButtonOptions(): array
    {
        return [
            ['label' => t('Bold'), 'value' => self::TOOLBAR_BOLD, 'icon' => 'bold'],
            ['label' => t('Italic'), 'value' => self::TOOLBAR_ITALIC, 'icon' => 'italic'],
            ['label' => t('Strikethrough'), 'value' => self::TOOLBAR_STRIKETHROUGH, 'icon' => 'strikethrough'],
            ['label' => t('Code'), 'value' => self::TOOLBAR_CODE, 'icon' => 'code'],
            ['label' => t('Heading 1'), 'value' => self::TOOLBAR_HEADING_1, 'icon' => 'h1'],
            ['label' => t('Heading 2'), 'value' => self::TOOLBAR_HEADING_2, 'icon' => 'h2'],
            ['label' => t('Heading 3'), 'value' => self::TOOLBAR_HEADING_3, 'icon' => 'h3'],
            ['label' => t('Heading 4'), 'value' => self::TOOLBAR_HEADING_4, 'icon' => 'h4'],
            ['label' => t('Heading 5'), 'value' => self::TOOLBAR_HEADING_5, 'icon' => 'h5'],
            ['label' => t('Heading 6'), 'value' => self::TOOLBAR_HEADING_6, 'icon' => 'h6'],
            ['label' => t('Quote'), 'value' => self::TOOLBAR_QUOTE, 'icon' => 'quotes-left'],
            ['label' => t('Bulleted List'), 'value' => self::TOOLBAR_UNORDERED_LIST, 'icon' => 'list-ul'],
            ['label' => t('Numbered List'), 'value' => self::TOOLBAR_ORDERED_LIST, 'icon' => 'list-ol'],
            ['label' => t('Check List'), 'value' => self::TOOLBAR_CHECK_LIST, 'icon' => 'list-check'],
            ['label' => t('Link'), 'value' => self::TOOLBAR_LINK, 'icon' => 'link'],
            ['label' => t('Asset'), 'value' => self::TOOLBAR_ASSET, 'icon' => 'paperclip'],
            ['label' => t('Preview'), 'value' => self::TOOLBAR_PREVIEW, 'icon' => 'eye'],
            ['label' => t('Markdown Guide'), 'value' => self::TOOLBAR_GUIDE, 'icon' => 'circle-question'],
        ];
    }

    /** @return list<array{label: string, value: string}> */
    public static function flavorOptions(): array
    {
        $labels = [
            MarkdownService::FLAVOR_ORIGINAL => t('Original'),
            MarkdownService::FLAVOR_GFM => t('GitHub-Flavored Markdown'),
            MarkdownService::FLAVOR_GFM_COMMENT => t('GitHub-Flavored Markdown Comment'),
            MarkdownService::FLAVOR_EXTRA => t('Markdown Extra'),
        ];

        return collect(app(MarkdownService::class)->flavors())
            ->reject(fn (string $flavor): bool => $flavor === MarkdownService::FLAVOR_PRE_ENCODED)
            ->map(fn (string $flavor): array => [
                'label' => $labels[$flavor] ?? $flavor,
                'value' => $flavor,
            ])
            ->values()
            ->all();
    }

    #[Override]
    public function getSettings(): array
    {
        $settings = parent::getSettings();
        if (isset($settings['placeholder']) && ! DB::supportsMb4()) {
            $settings['placeholder'] = Str::emojiToShortcodes($settings['placeholder']);
        }

        return [...$settings, ...$this->assetSelectionConditionSettings()];
    }

    #[Override]
    public function getRules(): array
    {
        return array_merge(parent::getRules(), [
            'flavor' => ['required', Rule::in(Arr::pluck(self::flavorOptions(), 'value'))],
            'encode' => ['boolean'],
            'inlineOnly' => ['boolean'],
            'showToolbar' => ['boolean'],
            'showStats' => ['boolean'],
            'sanitizeHtml' => ['boolean'],
            'htmlSanitizer' => [
                'nullable',
                function ($attribute, mixed $value, Closure $fail): void {
                    if (! $this->sanitizeHtml || $value === null || in_array($value, $this->htmlSanitizerOptions()->pluck('value')->all(), true)) {
                        return;
                    }

                    $fail(t('Invalid HTML sanitizer.'));
                },
            ],
            'toolbarButtons' => [
                'array',
                function ($attribute, mixed $value, Closure $fail): void {
                    foreach ($value as $button) {
                        if (! is_string($button) || ! in_array($button, Arr::pluck(self::toolbarButtonOptions(), 'value'), true)) {
                            $fail(t('Invalid toolbar button.'));

                            return;
                        }
                    }
                },
            ],
            'initialRows' => ['nullable', 'integer', 'min:1'],
            'charLimit' => ['nullable', 'integer', 'min:1'],
            'byteLimit' => ['nullable', 'integer', 'min:1'],
            'htmlSanitizerInputLimit' => ['nullable', 'integer', 'min:1'],
        ], $this->assetSettingsRules(), $this->linkSettingsRules());
    }

    #[Override]
    public function attributeLabels(): array
    {
        return [
            ...parent::attributeLabels(),
            ...$this->linkSettingsAttributeLabels(),
        ];
    }

    #[Override]
    public function afterValidate(?Validator $validator = null): void
    {
        parent::afterValidate($validator);

        $this->moveLinkSettingsErrorsToFormPaths($validator);
    }

    protected function linkSettingsNamespace(): ?string
    {
        return 'linkSettings';
    }

    /** @return list<string> */
    protected function supportedLinkAdvancedFields(): array
    {
        return self::SUPPORTED_LINK_ADVANCED_FIELDS;
    }

    /** @return Collection<int, array{label: string, value: string}> */
    private function htmlSanitizerOptions(): Collection
    {
        return collect(HtmlSanitizers::names())
            ->map(fn (string $name): array => [
                'label' => $name === 'default' ? t('Default') : $name,
                'value' => $name,
            ])
            ->values();
    }

    #[Override]
    public function normalizeValue(mixed $value, ?ElementInterface $element): ?MarkdownData
    {
        return $this->normalizeMarkdownValue($value, false);
    }

    #[Override]
    public function normalizeValueFromRequest(mixed $value, ?ElementInterface $element): ?MarkdownData
    {
        return $this->normalizeMarkdownValue($value, true);
    }

    /** @return list<Closure> */
    #[Override]
    public function getElementRules(ElementInterface $element): array
    {
        return [
            function ($attribute, mixed $value, Closure $fail): void {
                $value = $this->rawValue($value);

                if ($value === null) {
                    return;
                }

                if ($this->byteLimit && mb_strlen($value, '8bit') > $this->byteLimit) {
                    $fail(t('{attribute} should contain at most {max, number} {max, plural, one{character} other{characters}}.', [
                        'attribute' => ':attribute',
                        'max' => $this->byteLimit,
                    ]));

                    return;
                }

                if ($this->charLimit && mb_strlen($value) > $this->charLimit) {
                    $fail(t('{attribute} should contain at most {max, number} {max, plural, one{character} other{characters}}.', [
                        'attribute' => ':attribute',
                        'max' => $this->charLimit,
                    ]));

                    return;
                }

                if ($this->markdownData($value)->exceedsHtmlSanitizerInputLimit()) {
                    $fail(t('{attribute} is too long to display in full. Shorten it, or ask an administrator to raise the field’s HTML sanitizer input limit.', [
                        'attribute' => ':attribute',
                    ]));
                }
            },
        ];
    }

    /**
     * Also keeps redacted and hashed values short enough that their rendered HTML fits the HTML sanitizer’s input
     * limit, which the field validates.
     */
    protected function maskLimit(): int
    {
        // Redacted and hashed values are ASCII without Markdown syntax, so every character renders as one.
        $limit = min($this->textMaskLimit() ?? 64, 64);

        while ($limit > 0 && $this->markdownData(str_repeat('X', $limit))->exceedsHtmlSanitizerInputLimit()) {
            $limit--;
        }

        return $limit;
    }

    #[Override]
    public function serializeValue(mixed $value, ?ElementInterface $element): ?string
    {
        $value = $this->rawValue($value);

        if ($value === null) {
            return null;
        }

        $value = Str::escapeShortcodes($value);

        if (! DB::supportsMb4()) {
            return Str::emojiToShortcodes($value);
        }

        return $value;
    }

    #[Override]
    public function isValueEmpty(mixed $value, ElementInterface $element): bool
    {
        return $this->rawValue($value) === null;
    }

    #[Override]
    protected function searchKeywords(mixed $value, ElementInterface $element): string
    {
        return $this->rawValue($value) ?? '';
    }

    public function getElementConditionRuleType(): string
    {
        return TextFieldConditionRule::class;
    }

    #[Override]
    public function getPreviewHtml(mixed $value, ElementInterface $element): string
    {
        $raw = $this->rawValue($value);
        $html = $raw === null ? '' : $this->markdownData($raw)->getHtml();

        return Html::tag('div', $html, [
            'class' => 'markdown-field-preview',
        ]);
    }

    #[Override]
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (! $value) {
            $value = '**Markdown**';
        }

        return $this->getPreviewHtml($value, $element ?? new Entry);
    }

    /**
     * @return array{
     *     name: string,
     *     type: Type,
     *     args: array{raw: array{name: string, type: Type, defaultValue: bool, description: string}},
     *     resolve: Closure(mixed, array{raw?: bool}, mixed, ResolveInfo): mixed,
     * }
     */
    #[Override]
    public function getContentGqlType(): array
    {
        return [
            'name' => $this->handle,
            'type' => Type::string(),
            'args' => [
                'raw' => [
                    'name' => 'raw',
                    'type' => Type::boolean(),
                    'defaultValue' => false,
                    'description' => 'Whether to return the stored Markdown instead of rendered HTML.',
                ],
            ],
            'resolve' => function (mixed $source, array $arguments, mixed $context, ResolveInfo $resolveInfo): mixed {
                $fieldName = GqlHelper::getFieldNameWithAlias($resolveInfo, $source, $context);
                $value = null;

                if (is_object($source) && method_exists($source, 'getFieldValue')) {
                    $value = $source->getFieldValue($fieldName);
                } elseif (is_array($source)) {
                    $value = $source[$fieldName] ?? null;
                }

                $raw = $this->rawValue($value);
                $resolved = ($arguments['raw'] ?? false) || $raw === null
                    ? $raw
                    : $this->markdownData($raw)->getHtml();

                return GqlHelper::applyDirectives($source, $resolveInfo, $resolved);
            },
        ];
    }

    private function normalizeMarkdownValue(mixed $value, bool $fromRequest): ?MarkdownData
    {
        if ($value instanceof MarkdownData) {
            return $this->markdownData($value->getRaw());
        }

        if ($value === null) {
            return null;
        }

        if (! $fromRequest) {
            $value = Str::unescapeShortcodes(Str::shortcodesToEmoji((string) $value));
        }

        $value = Str::convertLineBreaks((string) $value);

        if (trim($value) === '') {
            return null;
        }

        return $this->markdownData($value);
    }

    private function markdownData(string $value): MarkdownData
    {
        return new MarkdownData(
            $value,
            $this->encode ? MarkdownService::FLAVOR_PRE_ENCODED : $this->flavor,
            encode: $this->encode,
            inlineOnly: $this->inlineOnly,
            sanitizeHtml: $this->sanitizeHtml,
            htmlSanitizer: $this->htmlSanitizer,
            htmlSanitizerInputLimit: $this->htmlSanitizerInputLimit,
        );
    }

    private function rawValue(mixed $value): ?string
    {
        if ($value instanceof MarkdownData) {
            return $value->getRaw();
        }

        if ($value === null || $value === '') {
            return null;
        }

        return (string) $value;
    }

    /**
     * The values are Markdown, which the schema says, so AI clients don’t write HTML.
     *
     * @return array<string, mixed>
     */
    public function getInputSchema(): array
    {
        return [
            'type' => 'string',
            'contentMediaType' => 'text/markdown',
            'description' => 'Markdown, such as **bold**, _italic_, [links](https://example.com), and lists. Not HTML.',
        ];
    }
}
