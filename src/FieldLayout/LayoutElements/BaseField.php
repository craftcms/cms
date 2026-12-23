<?php

declare(strict_types=1);

namespace CraftCms\Cms\FieldLayout\LayoutElements;

use CraftCms\Cms\Ai\Tasks\Assistant;
use CraftCms\Cms\Cp\Icons;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\Contracts\NestedElementInterface;
use CraftCms\Cms\Element\Data\Thumb;
use CraftCms\Cms\Element\ElementAttributeRenderer;
use CraftCms\Cms\Element\Enums\AttributeStatus;
use CraftCms\Cms\Element\FieldChangeComparisons;
use CraftCms\Cms\Export\Enums\ExportMask;
use CraftCms\Cms\Field\Field as FieldType;
use CraftCms\Cms\Field\Icon;
use CraftCms\Cms\Field\Markdown as MarkdownField;
use CraftCms\Cms\FieldLayout\Events\FieldLayoutComponentActionMenuItemsResolving;
use CraftCms\Cms\FieldLayout\Events\FieldLayoutElementControlResolving;
use CraftCms\Cms\FieldLayout\FieldLayoutElement;
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\Image\Enums\ImageTransformMode;
use CraftCms\Cms\Shared\Enums\Color;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\Facades\Ai;
use CraftCms\Cms\Support\Facades\I18N;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Facades\Security;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Contracts\ReadableValueControl;
use CraftCms\Cms\Ui\Contracts\WritableValueControl;
use CraftCms\Cms\Ui\Controls\Checkbox;
use CraftCms\Cms\Ui\Controls\Choice;
use CraftCms\Cms\Ui\Controls\Lightswitch;
use CraftCms\Cms\Ui\Controls\Markdown as MarkdownControl;
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Enums\ChoicePresentation;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Action;
use CraftCms\Cms\Ui\Nodes\ActionMenu;
use CraftCms\Cms\Ui\Nodes\CopyAttribute;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Nodes\Group;
use CraftCms\Cms\Ui\Nodes\Separator;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use InvalidArgumentException;
use Override;

use function CraftCms\Cms\currentUser;
use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
abstract class BaseField extends FieldLayoutElement
{
    /**
     * @var string|null The field’s label
     */
    public ?string $label = null;

    /**
     * @var string|null The field’s instructions
     */
    public ?string $instructions = null;

    /**
     * @var string Whether the instructions should be displayed before or after the input.
     */
    public string $instructionsPosition = 'before';

    /**
     * @var string|null The field’s tip text
     */
    public ?string $tip = null;

    /**
     * @var string|null The field’s warning text
     */
    public ?string $warning = null;

    /**
     * @var bool Whether the field is required.
     */
    public bool $required = false;

    /**
     * @var bool|null Whether the field holds sensitive data in this layout, or `null` to follow
     *                {@see sensitiveByDefault()}. Layouts store it only when it differs from the default.
     *
     * `craft:db:scrub` removes the values of custom fields marked sensitive, and exports mask them.
     */
    public ?bool $sensitive = null;

    /**
     * @var string|null What exports write in place of the field’s values in this layout, when it’s sensitive. One of
     *                  the values from {@see exportMasks()}, or `null` to follow {@see exportMaskByDefault()}.
     */
    public ?string $exportMask = null;

    public function __construct($config = [])
    {
        if (Arr::pull($config, 'labelHidden')) {
            $config['label'] = '__blank__';
        }

        parent::__construct($config);
    }

    #[Override]
    public function fields(): array
    {
        $fields = parent::fields();

        if ($this->sensitive === null || $this->sensitive === $this->sensitiveByDefault()) {
            unset($fields['sensitive']);
        }

        if ($this->exportMask === null || $this->exportMask === $this->exportMaskByDefault()) {
            unset($fields['exportMask']);
        }

        return $fields;
    }

    /**
     * Returns whether the field holds sensitive data in this layout.
     */
    public function isSensitive(): bool
    {
        return $this->sensitive ?? $this->sensitiveByDefault();
    }

    /**
     * Returns whether the field holds sensitive data unless the layout says otherwise.
     */
    public function sensitiveByDefault(): bool
    {
        return false;
    }

    /**
     * Returns what exports can write in place of the field’s values in this layout, when it’s sensitive, in the shape
     * of {@see FieldType::exportMasks()}.
     *
     * Native fields offer Remove. Those whose {@see redactValue()} and {@see hashValue()} return values that pass the
     * field’s validation also offer {@see redactAndHashExportMasks()}.
     *
     * @return list<array{label: string, info: string, value: string}>
     */
    public function exportMasks(): array
    {
        return FieldType::exportMasks();
    }

    /**
     * Returns what exports write in place of the field’s values unless the layout says otherwise.
     */
    public function exportMaskByDefault(): string
    {
        return FieldType::EXPORT_MASK_REMOVE;
    }

    /**
     * Returns what exports write in place of the field’s values in this layout, when it’s sensitive.
     *
     * The layout’s choice is ignored once the field no longer offers it, such as after its field type changes.
     */
    public function exportMask(): string
    {
        if ($this->exportMask !== null && in_array($this->exportMask, array_column($this->exportMasks(), 'value'), true)) {
            return $this->exportMask;
        }

        return $this->exportMaskByDefault();
    }

    /**
     * Returns the Redact and Hash export masks, for native fields that offer them.
     *
     * @return list<array{label: string, info: string, value: string}>
     */
    protected function redactAndHashExportMasks(): array
    {
        return [
            ['label' => t('Redact'), 'info' => t('Replace with <code>[REDACTED]</code>.'), 'value' => FieldType::EXPORT_MASK_REDACT],
            ['label' => t('Hash'), 'info' => t('Replace with a SHA-256 hash of the value.'), 'value' => FieldType::EXPORT_MASK_HASH],
        ];
    }

    /**
     * Returns what exports replace one of the field’s values with when they redact it, for native fields that offer
     * Redact. Empty values are returned unchanged.
     *
     * The value must pass the field’s validation, so a redacted export can be imported again.
     */
    public function redactValue(mixed $value, ?ElementInterface $element): mixed
    {
        return in_array($value, [null, ''], true) ? $value : ExportMask::REDACTED;
    }

    /**
     * Returns what exports replace one of the field’s values with when they hash it, for native fields that offer
     * Hash. Empty values are returned unchanged. The same value hashes the same way every time, so hashed rows can
     * still be matched up.
     *
     * The value must pass the field’s validation, so a hashed export can be imported again.
     */
    public function hashValue(mixed $value, ?ElementInterface $element): mixed
    {
        return in_array($value, [null, ''], true) ? $value : Security::exportHash($value);
    }

    /**
     * Returns the element attribute this field is for.
     */
    abstract public function attribute(): string;

    /**
     * Returns the key for this field.
     */
    public function key(): string
    {
        $uid = $this->uid ?? '{uid}';

        return "layoutElement:$uid";
    }

    /**
     * Returns whether the attribute should be shown for admin users with “Show field handles in edit forms” enabled.
     */
    public function showAttribute(): bool
    {
        return false;
    }

    /**
     * Returns the field’s value.
     */
    protected function value(?ElementInterface $element = null): mixed
    {
        return $element->{$this->attribute()} ?? null;
    }

    /**
     * Returns the field’s validation errors.
     *
     * @return string[]
     */
    protected function fieldErrors(?ElementInterface $element = null): array
    {
        if (! $element) {
            return [];
        }

        return $element->errors()->get($this->attribute());
    }

    /**
     * Returns whether the field *must* be present within the layout.
     */
    public function mandatory(): bool
    {
        return false;
    }

    /**
     * Returns whether the field can optionally be marked as required.
     */
    public function requirable(): bool
    {
        return false;
    }

    /**
     * Returns whether the field can be chosen as elements’ thumbnail provider.
     */
    public function thumbable(): bool
    {
        return false;
    }

    /**
     * Returns whether the field can be included in element cards.
     */
    public function previewable(): bool
    {
        return false;
    }

    /**
     * Returns the card preview options supplied by this field.
     *
     * @return list<array{label: string, value: string}>|null
     */
    public function getPreviewOptions(): ?array
    {
        if (! $this->previewable()) {
            return null;
        }

        return [
            [
                'label' => $this->selectorLabel() ?? $this->attribute(),
                'value' => 'layoutElement:{uid}',
            ],
        ];
    }

    /**
     * Returns the card thumbnail options supplied by this field.
     *
     * @return list<array{label: string, value: string}>|null
     */
    public function getThumbOptions(): ?array
    {
        if (! $this->thumbable()) {
            return null;
        }

        return [
            [
                'label' => $this->selectorLabel() ?? $this->attribute(),
                'value' => 'layoutElement:{uid}',
            ],
        ];
    }

    public function selectorHtml(): string
    {
        return Html::tag('div', $this->selectorInnerHtml(), $this->selectorAttributes());
    }

    /**
     * Returns the selector’s inner HTML.
     */
    protected function selectorInnerHtml(): string
    {
        $innerHtml = '';

        $label = $this->selectorLabel();
        $icon = $this->selectorIcon();

        // $indicatorHtml = implode('', array_map(fn (array $indicator) => Html::tag('craft-icon', Icons::svg($indicator['icon'], altText: $indicator['label']), [
        //     'class' => ['cp-icon', 'w-[0.75em]', 'text-fill-normal'],
        //     'data-color' => $indicator['iconColor'] ?? null,
        //     'title' => $indicator['label'],
        // ]), $this->selectorIndicators()));

        $indicatorHtml = implode('', array_map(fn (array $indicator): string => Html::tag('craft-icon', '', [
            'name' => $indicator['icon'],
            'label' => $indicator['label'],
            'data-color' => $indicator['iconColor'] ?? null,
        ]), $this->selectorIndicators()));

        // Indicators sit beside the label, or on their own row when there isn't one.
        if ($indicatorHtml) {
            $indicatorHtml = Html::tag('div', $indicatorHtml, [
                'class' => ['fld-field-indicators', 'flex', 'flex-nowrap', 'shrink-0', 'gap-1'],
            ]);
        }

        if ($label !== null) {
            $label = Html::encode($label);
            $innerHtml .= Html::tag('div',
                Html::tag('h4', $label, [
                    'title' => $label,
                ]).$indicatorHtml, [
                    'class' => 'fld-element-label',
                ]);
            $indicatorHtml = '';
        }

        $innerHtml .=
            Html::beginTag('div', [
                'class' => 'fld-attribute',
            ]).
            Html::tag('div', $this->attribute(), [
                'class' => ['text-xs', 'font-light', 'font-mono', 'fld-attribute-label'],
                'title' => $this->attribute(),
            ]).
            Html::endTag('div'); // .fld-attribute

        $innerHtml .= $indicatorHtml;

        $html = Html::tag('div', $innerHtml, [
            'class' => ['field-name'],
        ]);

        if ($icon) {
            return Html::tag('div', Icons::svg($icon), [
                'class' => ['fld-element-icon'],
            ]).$html;
        }

        return $html;
    }

    /**
     * Returns HTML attributes that should be added to the selector container.
     *
     * @return array{class: string, data: array{attribute: string, mandatory: bool, requirable: bool, thumbable: bool, preview-options: list<array{label: string, value: string}>|null, thumb-options: list<array{label: string, value: string}>|null}}
     */
    protected function selectorAttributes(): array
    {
        return [
            'class' => 'fld-field',
            'data' => [
                'attribute' => $this->attribute(),
                'mandatory' => $this->mandatory(),
                'requirable' => $this->requirable(),
                'thumbable' => $this->thumbable(),
                'preview-options' => $this->getPreviewOptions(),
                'thumb-options' => $this->getThumbOptions(),
            ],
        ];
    }

    /**
     * Returns the selector label.
     */
    protected function selectorLabel(): ?string
    {
        return $this->showLabel() ? $this->label() : null;
    }

    /**
     * Returns the selector’s SVG icon.
     *
     * The returned icon can be a system icon’s name (e.g. `'whiskey-glass-ice'`),
     * the path to an SVG file, or raw SVG markup.
     *
     * System icons can be found in `src/icons/solid/`.
     */
    protected function selectorIcon(): ?string
    {
        return null;
    }

    /**
     * The field's icon in edit forms: its selector icon, when that's a system
     * icon's name rather than an SVG file or markup. Native fields, which have
     * no field type to take one from, name their own.
     */
    protected function uiIcon(): ?string
    {
        $icon = $this->selectorIcon();

        return $icon !== null && preg_match('/^[\w\-\/]+$/', $icon) ? $icon : null;
    }

    /**
     * Returns the indicators that should be shown within the selector.
     *
     * @return list<array{label: string, icon: string, iconColor: string}>
     */
    protected function selectorIndicators(): array
    {
        $indicators = [];

        if ($this->requirable() && $this->required) {
            $indicators[] = [
                'label' => t('This field is required'),
                'icon' => 'asterisk',
                'iconColor' => 'rose',
            ];
        }

        if ($this->isSensitive()) {
            $indicators[] = [
                'label' => t('This field contains sensitive data'),
                'icon' => 'user-shield',
                'iconColor' => 'violet',
            ];
        }

        if (isset($this->tip)) {
            $indicators[] = [
                'label' => t('This field has a tip'),
                'icon' => 'lightbulb',
                'iconColor' => 'sky',
            ];
        }

        if (isset($this->warning)) {
            $indicators[] = [
                'label' => t('This field has a warning'),
                'icon' => 'circle-exclamation',
                'iconColor' => 'amber',
            ];
        }

        if ($this->hasConditions()) {
            $indicators[] = [
                'label' => t('This field is conditional'),
                'icon' => 'diamond',
                'iconColor' => 'orange',
            ];
        }

        return $indicators;
    }

    #[Override]
    public function hasCustomWidth(): bool
    {
        return true;
    }

    #[Override]
    public function hasSettings(): bool
    {
        return true;
    }

    #[Override]
    protected function settingsNodes(UiContext $context): array
    {
        return [
            $this->labelSettingsNode($context),
            ...$this->instructionsSettingsNodes($context),
            ...$this->noticeSettingsNodes($context),
            ...$this->privacySettingsNodes($context),
        ];
    }

    /**
     * The Privacy settings, mirroring the field’s own: the sensitive switch, and the Export Method while the field is
     * sensitive in this layout. When there’s nothing else to choose, the switch’s tip says exports remove the values.
     *
     * @return list<Node>
     */
    protected function privacySettingsNodes(UiContext $context): array
    {
        $masks = $this->exportMasks();
        $removeOnly = count($masks) === 1;
        $nodes = [
            Field::make(t('This field contains sensitive data'), Lightswitch::make('sensitive')
                ->value($this->isSensitive())
                ->reactive())
                ->instructions(t('Personal or confidential data (e.g. phone numbers, birthdates, or API keys).'))
                ->tip($removeOnly ? $this->removeOnlyExportText() : null),
        ];

        if ($this->isSensitive() && ! $removeOnly) {
            $values = array_column($masks, 'value');
            $default = $masks[array_search($this->exportMaskByDefault(), $values, true) ?: 0];

            $nodes[] = Group::make('export-mask-settings', [Field::make(t('Export Method'), Choice::make('exportMask')
                ->options([
                    [
                        'label' => t('Default ({mask})', ['mask' => $default['label']]),
                        'info' => $this->defaultExportMaskInfo() ?? $default['info'],
                        'value' => '',
                    ],
                    ...$masks,
                ])
                ->presentation(ChoicePresentation::Radios)
                ->value(in_array($this->exportMask, $values, true) ? $this->exportMask : ''))
                ->instructions(t('How should this field’s values be exported?'))])
                ->dependsOn('sensitive');
        }

        return [
            Separator::make('privacy-settings-separator'),
            Group::make('privacy-settings', $nodes)->label(t('Privacy')),
        ];
    }

    /**
     * Describes the Export Method’s “Default” option, or `null` to describe the default mask.
     */
    protected function defaultExportMaskInfo(): ?string
    {
        return null;
    }

    /**
     * Explains why exports can only remove the field’s values.
     */
    protected function removeOnlyExportText(): string
    {
        return t('When this field is sensitive, exports remove its values.');
    }

    /**
     * The Label field, with the “Hide” toggle in its actions slot. Hiding the
     * label disables the text input, mirroring the value the layout stores.
     */
    protected function labelSettingsNode(UiContext $context): Field
    {
        $labelHidden = ! $this->showLabel();

        return Field::make(t('Label'), Text::make('label')
            ->value($labelHidden ? null : $this->label)
            ->placeholder($this->defaultLabel())
            ->mode($labelHidden ? ControlMode::Disabled : ControlMode::Editable)
            ->reactive())
            ->actions(Action::make(
                Checkbox::make('labelHidden')->label(t('Hide'))->value($labelHidden)->reactive(),
            ));
    }

    /** @return list<Node> */
    protected function instructionsSettingsNodes(UiContext $context): array
    {
        return [
            Field::make(t('Instructions'), MarkdownControl::make('instructions')
                ->toolbarButtons(MarkdownField::DEFAULT_TOOLBAR_BUTTONS)
                ->rows(1)
                ->value($this->instructions)
                ->placeholder($this->defaultInstructions())),
            Field::make(t('Instructions Position'), Choice::make('instructionsPosition')
                ->options([
                    ['label' => t('Before the input'), 'value' => 'before'],
                    ['label' => t('After the input'), 'value' => 'after'],
                ])
                ->value($this->instructionsPosition)),
        ];
    }

    /** @return list<Node> */
    protected function noticeSettingsNodes(UiContext $context): array
    {
        return [
            Field::make(t('Tip'), MarkdownControl::make('tip')
                ->toolbarButtons(MarkdownField::DEFAULT_TOOLBAR_BUTTONS)
                ->rows(1)
                ->value($this->tip)
                ->placeholder($this->defaultTip())),
            Field::make(t('Warning'), MarkdownControl::make('warning')
                ->toolbarButtons(MarkdownField::DEFAULT_TOOLBAR_BUTTONS)
                ->rows(1)
                ->value($this->warning)
                ->placeholder($this->defaultWarning())),
        ];
    }

    #[Override]
    public function uiNode(FieldLayoutElementContext $context): ?Node
    {
        $control = $this->uiControl($context);

        if ($control === null) {
            event($event = new FieldLayoutElementControlResolving($this, $context));

            if ($event->node !== null) {
                return $event->node;
            }

            $control = $event->control;

            if ($control === null) {
                return null;
            }
        }

        if ($context->mode !== ControlMode::Editable) {
            $control->mode($context->mode);
        }

        $control->reactive();

        $static = $context->mode !== ControlMode::Editable || $context->ui->mode !== ControlMode::Editable;
        $status = $this->showStatus() ? $this->statusClass($context->element, $static) : null;

        return Field::make(
            $this->showLabel() ? $this->label() : null,
            $control,
        )
            ->fieldset($this->useFieldset())
            ->showStatus($this->showStatus())
            ->orientation($this->orientation($context->element, $static))
            ->translatable(
                $context->element !== null && Sites::isMultiSite() && $this->translatable($context->element, $static),
                $context->element !== null ? $this->translationDescription($context->element, $static) : null,
            )
            ->instructions($this->instructionsText($context->element, $static))
            ->instructionsPosition($this->instructionsPosition)
            ->tip($this->tipText($context->element, $static))
            ->warning($this->warningText($context->element, $static))
            ->required(! $static && $this->required)
            ->status(
                $status,
                $status !== null
                    ? ($this->statusLabel($context->element, $static) ?? ucfirst($status))
                    : null,
            )
            ->layoutUid($this->uid)
            ->icon($this->uiIcon())
            ->width($this->width)
            ->actions(...$this->uiActionNodes($context, $control));
    }

    /**
     * The nodes rendered into the field heading's `actions` slot: the field's
     * “⋮” action menu, and — for admins with the “Show field handles in edit
     * forms” preference — the copyable handle chip.
     *
     * The action menu is left out when the field has no visible label or
     * instructions, since there's no heading for it to belong to.
     *
     * @return list<Node>
     */
    protected function uiActionNodes(FieldLayoutElementContext $context, Control $control): array
    {
        $nodes = [];
        $uidPrefix = $this->uiActionsUid($control);

        $items = $this->hasVisibleHeading($context) ? $this->resolveActionMenuItems($context, $control) : [];
        if ($items !== []) {
            $nodes[] = ActionMenu::make("$uidPrefix:menu", $items)
                ->label(t('Field actions'));
        }

        if ($this->showAttribute() && $this->showFieldHandles()) {
            $nodes[] = CopyAttribute::make("$uidPrefix:handle", $this->attribute());
        }

        return $nodes;
    }

    /**
     * Returns whether the field shows a label or instructions above its input.
     */
    private function hasVisibleHeading(FieldLayoutElementContext $context): bool
    {
        if ($this->showLabel() && filled($this->label())) {
            return true;
        }

        $static = $context->mode !== ControlMode::Editable || $context->ui->mode !== ControlMode::Editable;

        return filled($this->instructionsText($context->element, $static));
    }

    /**
     * Collects the field's action menu items, giving plugins a chance to amend
     * them.
     *
     * @param  Control|null  $control  The field's control, which decides whether its value can be copied and pasted
     * @return list<array<string, mixed>>
     */
    protected function resolveActionMenuItems(FieldLayoutElementContext $context, ?Control $control = null): array
    {
        event($event = new FieldLayoutComponentActionMenuItemsResolving(
            fieldLayoutComponent: $this,
            items: $this->actionMenuItemsForContext($context),
            element: $context->element,
            mode: $context->mode,
        ));

        $coreActions = array_values(array_filter([
            $this->compareChangesAction($context),
            ...$this->valueClipboardActions($context, $control),
            $this->aiAssistantAction($context),
        ]));

        if ($coreActions === []) {
            return $event->items;
        }

        return [
            ...$coreActions,
            ...($event->items === [] ? [] : [['type' => 'hr']]),
            ...$event->items,
        ];
    }

    /**
     * Returns the “Copy value” and “Paste value” actions, for a field whose control can be both read and written.
     *
     * “Paste value” is only offered on an editable field, and stays hidden until the clipboard holds a value the
     * field’s control takes, which only the browser knows — see `FieldNode.vue`.
     *
     * @return list<array<string, mixed>>
     */
    private function valueClipboardActions(FieldLayoutElementContext $context, ?Control $control): array
    {
        if (! $control instanceof ReadableValueControl || ! $control instanceof WritableValueControl) {
            return [];
        }

        $actions = [[
            'icon' => 'clone-dashed',
            'color' => Color::Fuchsia,
            'label' => t('Copy value'),
            'action' => [
                'type' => 'event',
                'name' => 'craft:copy-field-value',
            ],
        ]];

        if ($context->mode === ControlMode::Editable && $context->ui->mode === ControlMode::Editable) {
            $actions[] = [
                'icon' => 'duplicate',
                'color' => Color::Fuchsia,
                'label' => t('Paste value'),
                'action' => [
                    'type' => 'event',
                    'name' => 'craft:paste-field-value',
                ],
                'hidden' => true,
            ];
        }

        return $actions;
    }

    /**
     * Returns an action that adds the field to the AI assistant’s context, for users who can use it.
     *
     * @return array<string, mixed>|null
     */
    private function aiAssistantAction(FieldLayoutElementContext $context): ?array
    {
        if (
            ! $this->uid ||
            ! $context->element?->id ||
            $context->element->getIsRevision() ||
            ! Assistant::isAvailable()
        ) {
            return null;
        }

        return [
            'icon' => 'sparkles',
            'label' => t('Add to AI chat'),
            'action' => [
                'type' => 'event',
                'name' => 'craft:add-to-ai-assistant',
            ],
        ];
    }

    /**
     * Returns an action that compares the field’s value on a draft, revision, or nested element with the value it
     * was based on, for fields marked as modified. Outdated fields aren’t compared: the revision before the current
     * element changed them can’t be told reliably from when the change was recorded.
     *
     * @return array<string, mixed>|null
     */
    private function compareChangesAction(FieldLayoutElementContext $context): ?array
    {
        $element = $context->element;

        if (
            ! $this->uid ||
            $element === null ||
            ! $this->showStatus() ||
            ! FieldChangeComparisons::isComparable($element)
        ) {
            return null;
        }

        $static = $context->mode !== ControlMode::Editable || $context->ui->mode !== ControlMode::Editable;
        if ($this->statusClass($element, $static) !== AttributeStatus::Modified->value) {
            return null;
        }

        return [
            'icon' => 'code-compare',
            'color' => '--c-field-modified-indicator',
            'label' => t('Compare changes'),
            'action' => [
                'type' => 'event',
                'name' => 'craft:compare-field-changes',
                'detail' => [
                    'elementType' => $element::class,
                    'elementId' => $element->id,
                    'siteId' => $element->siteId,
                    'ownerId' => $element instanceof NestedElementInterface ? $element->getOwnerId() : null,
                    'fieldId' => $element instanceof NestedElementInterface ? $element->getField()?->id : null,
                    'layoutElementUid' => $this->uid,
                    'label' => $this->showLabel() ? $this->label() : null,
                ],
            ],
        ];
    }

    /** @return list<array<string, mixed>> */
    protected function actionMenuItemsForContext(FieldLayoutElementContext $context): array
    {
        return $this->actionMenuItems(
            $context->element,
            $context->mode !== ControlMode::Editable,
        );
    }

    /**
     * A stable, UI-unique key for a field's action nodes.
     *
     * Derived from the control's path rather than the layout element's UID:
     * the UID is nullable (fluently-built layouts and the card view designer
     * produce UID-less elements), and one layout element can emit several
     * Fields (see {@see Addresses\LatLongField::uiNode()}). Control paths are
     * already unique within a UI namespace — {@see UiResolver}
     * rejects duplicates — and control-less nodes are scoped by that same
     * namespace.
     */
    protected function uiActionsUid(Control $control): string
    {
        $path = $control->path();

        return 'field-actions:'.(is_array($path) ? implode('.', $path) : $path);
    }

    /** Whether the current user has opted into seeing field handles on edit forms. */
    protected function showFieldHandles(): bool
    {
        $user = currentUser();

        return $user?->isAdmin() && $user->getPreference('showFieldHandles');
    }

    protected function uiControl(FieldLayoutElementContext $context): ?Control
    {
        return null;
    }

    /**
     * Returns the HTML for an element’s thumbnail.
     *
     * @param  ElementInterface  $element  The element the field is associated with
     * @param  int  $size  The maximum width and height the thumbnail should have.
     * @param  ImageTransformMode  $mode  How the image should fit within the thumbnail bounds.
     */
    public function thumbHtml(ElementInterface $element, int $size, ImageTransformMode $mode = ImageTransformMode::Fit): ?string
    {
        return null;
    }

    /**
     * Returns the thumbnail the field provides for an element, if it has one.
     *
     * Fields that provide thumbnails should override this, so it can be known without rendering one.
     *
     * @param  ElementInterface  $element  The element the field is associated with
     */
    public function thumb(ElementInterface $element): ?Thumb
    {
        if ($this->thumbHtml($element, 120) === null) {
            return null;
        }

        return new Thumb(fn (int $size, ImageTransformMode $mode): ?string => $this->thumbHtml($element, $size, $mode));
    }

    /**
     * Returns the field’s preview HTMl.
     *
     * @param  ElementInterface  $element  The element the form is being rendered for
     */
    public function previewHtml(ElementInterface $element): string
    {
        $attribute = $this->attribute();

        return app(ElementAttributeRenderer::class)->attributeHtml($element->$attribute);
    }

    /**
     * Returns the search keywords for this layout element.
     *
     * @return string[]
     */
    public function keywords(): array
    {
        return array_filter([
            $this->label(),
            $this->defaultLabel(),
            $this->attribute(),
        ]);
    }

    /**
     * Returns whether the element’s form HTML should use a `<fieldset>` + `<legend>` instead of a `<div>` + `<label>`.
     */
    protected function useFieldset(): bool
    {
        return false;
    }

    /**
     * Returns the `id` of the input.
     */
    protected function id(): string
    {
        return $this->attribute();
    }

    /**
     * Returns the `id` of the field label.
     */
    protected function labelId(): string
    {
        return sprintf('%s-label', $this->id());
    }

    /**
     * Returns the `id` of the field instructions.
     */
    protected function instructionsId(): string
    {
        return sprintf('%s-instructions', $this->id());
    }

    /**
     * Returns the `id` of the field tip.
     */
    protected function tipId(): string
    {
        return sprintf('%s-tip', $this->id());
    }

    /**
     * Returns the `id` of the field warning.
     */
    protected function warningId(): string
    {
        return sprintf('%s-warning', $this->id());
    }

    /**
     * Returns the `id` of the field errors.
     */
    protected function errorsId(): string
    {
        return sprintf('%s-errors', $this->id());
    }

    /**
     * Returns the `id` if the field status message.
     */
    protected function statusId(): string
    {
        return sprintf('%s-status', $this->id());
    }

    /**
     * Returns the `aria-describedby` attribute value that should be set on the focusable input(s).
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     *
     * @see inputHtml()
     */
    protected function describedBy(?ElementInterface $element = null, bool $static = false): ?string
    {
        $ids = array_filter([
            (! $static && $this->fieldErrors($element)) ? $this->errorsId() : null,
            $this->statusClass($element, $static) ? $this->statusId() : null,
            $this->instructionsText($element, $static) ? $this->instructionsId() : null,
            $this->tipText($element, $static) ? $this->tipId() : null,
            $this->warningText($element, $static) ? $this->warningId() : null,
        ]);

        return $ids ? implode(' ', $ids) : null;
    }

    /** @return array{class?: list<string>, data: array{base-input-name: string, error-key: string}} */
    #[Override]
    protected function containerAttributes(?ElementInterface $element = null, bool $static = false): array
    {
        return Arr::merge(parent::containerAttributes($element, $static), [
            'data' => [
                'base-input-name' => InputNamespace::namespaceInputName($this->baseInputName()),
                'error-key' => $this->errorKey(),
            ],
        ]);
    }

    /**
     * Returns the base input name for the field (sans namespace).
     */
    protected function baseInputName(): string
    {
        return $this->attribute();
    }

    /**
     * Returns the error key this field should be associated with.
     */
    protected function errorKey(): string
    {
        return $this->attribute();
    }

    /**
     * Returns input container HTML attributes.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     * @return array<string, scalar|array<array-key, scalar|null>|null>
     */
    protected function inputContainerAttributes(?ElementInterface $element = null, bool $static = false): array
    {
        return [];
    }

    /**
     * Returns label HTML attributes.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     * @return array<string, scalar|array<array-key, scalar|null>|null>
     */
    protected function labelAttributes(?ElementInterface $element = null, bool $static = false): array
    {
        return [];
    }

    /**
     * Returns or sets the field’s label.
     */
    public function label(?string $label = null): static|string|null
    {
        if (func_num_args() !== 0) {
            $this->label = $label;

            return $this;
        }

        if (isset($this->label) && $this->label !== '' && $this->label !== '__blank__') {
            return t($this->label, category: 'site');
        }

        return $this->defaultLabel();
    }

    public function instructions(?string $instructions): static
    {
        $this->instructions = $instructions;

        return $this;
    }

    public function instructionsPosition(string $position): static
    {
        if (! in_array($position, ['before', 'after'], true)) {
            throw new InvalidArgumentException("Invalid instructions position: $position");
        }

        $this->instructionsPosition = $position;

        return $this;
    }

    public function tip(?string $tip): static
    {
        $this->tip = $tip;

        return $this;
    }

    public function warning(?string $warning): static
    {
        $this->warning = $warning;

        return $this;
    }

    public function required(bool $required = true): static
    {
        $this->required = $required;

        return $this;
    }

    public function labelHidden(bool $labelHidden = true): static
    {
        return $this->label($labelHidden ? '__blank__' : null);
    }

    /**
     * Returns the field’s default label, which will be used if [[label]] is null.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function defaultLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        return null;
    }

    /**
     * Returns whether the label should be shown in form inputs.
     */
    protected function showLabel(): bool
    {
        return $this->label !== '__blank__';
    }

    /**
     * Returns whether the field should show a status indicator when modified.
     */
    protected function showStatus(): bool
    {
        return true;
    }

    /**
     * Returns the field’s status class.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function statusClass(?ElementInterface $element = null, bool $static = false): ?string
    {
        if ($element && ($status = $element->getAttributeStatus($this->attribute()))) {
            return Str::toString($status[0]);
        }

        return null;
    }

    /**
     * Returns the field’s status label.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function statusLabel(?ElementInterface $element = null, bool $static = false): ?string
    {
        if ($element && ($status = $element->getAttributeStatus($this->attribute()))) {
            return $status[1];
        }

        return null;
    }

    /**
     * Returns the field’s instructions.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function instructionsText(?ElementInterface $element = null, bool $static = false): ?string
    {
        return $this->instructions ? t($this->instructions, category: 'site') : $this->defaultInstructions($element, $static);
    }

    /**
     * Returns the field’s default instructions, which will be used if [[instructions]] is null.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function defaultInstructions(?ElementInterface $element = null, bool $static = false): ?string
    {
        return null;
    }

    /**
     * Returns the field’s input HTML.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    /**
     * Returns the field’s tip text.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function tipText(?ElementInterface $element = null, bool $static = false): ?string
    {
        return $this->tip ? t($this->tip, category: 'site') : $this->defaultTip($element, $static);
    }

    /**
     * Returns the field’s default tip text, which will be used if [[tip]] is null.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function defaultTip(?ElementInterface $element = null, bool $static = false): ?string
    {
        return null;
    }

    /**
     * Returns the field’s warning text.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function warningText(?ElementInterface $element = null, bool $static = false): ?string
    {
        return $this->warning ? t($this->warning, category: 'site') : $this->defaultWarning($element, $static);
    }

    /**
     * Returns the field’s default warning text, which will be used if [[warning]] is null.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function defaultWarning(?ElementInterface $element = null, bool $static = false): ?string
    {
        return null;
    }

    /**
     * Returns the field’s orientation (`ltr` or `rtl`).
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function orientation(?ElementInterface $element = null, bool $static = false): string
    {
        // If there’s only one site, go with its language
        if (! Sites::isMultiSite()) {
            // Only one site so use its language
            $locale = Sites::getPrimarySite()->getLocale();
        } elseif (! $element || ! $this->translatable($element, $static)) {
            // Not translatable, so use the user’s language
            $locale = I18N::getLocale();
        } else {
            // Use the site’s language
            $locale = $element->getSite()->getLocale();
        }

        return $locale->getOrientation();
    }

    /**
     * Returns whether the field is translatable.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function translatable(?ElementInterface $element = null, bool $static = false): bool
    {
        return false;
    }

    /**
     * Returns the descriptive text for how this field is translatable.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     */
    protected function translationDescription(?ElementInterface $element = null, bool $static = false): ?string
    {
        return null;
    }

    /**
     * Returns any action menu items that should be shown for the field.
     *
     * See [[\CraftCms\Cms\Cp\Html\MenuHtml::disclosureMenu()]] for documentation on supported item properties.
     *
     * @param  ElementInterface|null  $element  The element the form is being rendered for
     * @param  bool  $static  Whether the form should be static (non-interactive)
     * @return list<array<string, mixed>>
     */
    protected function actionMenuItems(?ElementInterface $element = null, bool $static = false): array
    {
        return [];
    }

    /**
     * Returns a “Copy field handle” action menu item definition for [[actionMenuItems()]].
     *
     * @param  array{id?: string, icon?: string, label?: string, promptLabel?: string, attribute?: string}  $config
     * @return array{id: string, icon: string, label: string}
     */
    protected function copyAttributeAction(array $config = []): array
    {
        $config += [
            'id' => sprintf('action-copy-handle-%s', mt_rand()),
            'icon' => 'clone-dashed',
            'label' => t('Copy attribute name'),
            'promptLabel' => t('Attribute Name'),
            'attribute' => $this->attribute(),
        ];

        return [
            // The `action-copy-` prefix is load-bearing: `ElementHtml` marks it
            // `data-copy-action` when the menu is shown on a chip.
            'id' => $config['id'],
            'icon' => $config['icon'],
            'label' => $config['label'],
            // Declarative rather than registered JS, which would never reach an
            // Inertia-rendered page. `craft:copy-text-prompt` is handled by the
            // slideout module's window listener, which shows the same
            // copy-to-clipboard dialog the legacy handler did.
            'action' => [
                'type' => 'event',
                'name' => 'craft:copy-text-prompt',
                'detail' => [
                    'label' => $config['promptLabel'],
                    'value' => $config['attribute'],
                ],
            ],
        ];
    }

    /**
     * Return the HTML that should be shown for the native field in the card preview.
     * It can be used outside an element context, e.g. in a card view designer.
     */
    public function previewPlaceholderHtml(mixed $value, ?ElementInterface $element): string
    {
        if (! $this->previewable()) {
            return '';
        }

        if ($value !== null) {
            return $value;
        }

        if ($element !== null) {
            return $element->{$this->attribute()};
        }

        return $this->label();
    }
}
