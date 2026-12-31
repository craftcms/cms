<?php

declare(strict_types=1);

namespace CraftCms\Cms\Cp\FieldLayoutDesigner;

use CraftCms\Cms\Cp\SelectOptions;
use CraftCms\Cms\Field\Exceptions\FieldNotFoundException;
use CraftCms\Cms\Field\Fields;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutElement;
use CraftCms\Cms\FieldLayout\FieldLayoutTab;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\FieldLayout\LayoutElements\Heading;
use CraftCms\Cms\FieldLayout\LayoutElements\HorizontalRule;
use CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroup;
use CraftCms\Cms\FieldLayout\LayoutElements\LayoutGroupEnd;
use CraftCms\Cms\Support\Arr;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Facades\InputNamespace;
use CraftCms\Cms\Support\Facades\Markdown;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json as JsonHelper;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\Ui\Controls\Table;
use CraftCms\Cms\Ui\Enums\ControlMode;
use CraftCms\Cms\Ui\Nodes\Field;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;
use Illuminate\Container\Attributes\Singleton;
use Illuminate\Support\Collection;

use function CraftCms\Cms\t;

/**
 * @since 6.0.0
 */
#[Singleton]
class FieldLayoutDesigner
{
    /** @param array<string, mixed> $config */
    public function html(FieldLayout $fieldLayout, array $config = []): string
    {
        $config += [
            'id' => 'fld'.mt_rand(),
            'customizableTabs' => true,
            'customizableUi' => true,
            'disabled' => false,
        ];

        $tabs = array_values($fieldLayout->getTabs());

        if (! $config['customizableTabs']) {
            $tab = array_shift($tabs) ?? new FieldLayoutTab([
                'uid' => Str::uuid()->toString(),
                'layout' => $fieldLayout,
            ]);
            $tab->name = $config['pretendTabName'] ?? FieldLayout::defaultTabName();

            // Any extra tabs?
            if ($tabs !== []) {
                $elements = $tab->getElements();
                foreach ($tabs as $extraTab) {
                    array_push($elements, ...$extraTab->getElements());
                }
                $tab->setElements($elements);
            }

            $tabs = [$tab];
        }

        // Make sure all tabs and their elements have UUIDs
        // (We do this here instead of from FieldLayoutComponent::init() because the we don't want field layout forms to
        // get the impression that tabs/elements have persisting UUIDs if they don't.)
        foreach ($tabs as $tab) {
            $tab->uid ??= Str::uuid()->toString();

            $layoutElements = [];

            foreach ($this->withLayoutGroupEnds($tab->getElements()) as $layoutElement) {
                // If this is a custom field, make sure the field still exists
                if ($layoutElement instanceof CustomField) {
                    try {
                        $layoutElement->getField();
                    } catch (FieldNotFoundException) {
                        continue;
                    }
                }

                $layoutElement->uid ??= Str::uuid()->toString();

                $layoutElements[] = $layoutElement;
            }

            $tab->setElements($layoutElements);
        }

        $settings = [
            'elementType' => $fieldLayout->type,
            'customizableTabs' => $config['customizableTabs'],
            'customizableUi' => $config['customizableUi'],
            'withCardViewDesigner' => $config['withCardViewDesigner'] ?? false,
            'cardViewDesignerOutlet' => $config['cardViewDesignerOutlet'] ?? null,
            'alwaysShowThumbAlignmentBtns' => $fieldLayout->type::hasThumbs(),
            'readOnly' => $config['disabled'],
        ];

        $availableCustomFields = $fieldLayout->getAvailableCustomFields();
        $availableNativeFields = $fieldLayout->getAvailableNativeFields();
        $availableUiElements = $fieldLayout->getAvailableUiElements();

        // Make sure everything has the field layout set properly
        foreach ($availableCustomFields as $groupFields) {
            $this->setLayoutOnElements($groupFields, $fieldLayout);
        }
        $this->setLayoutOnElements($availableNativeFields, $fieldLayout);
        $this->setLayoutOnElements($availableUiElements, $fieldLayout);

        $fieldLayoutConfig = [
            'uid' => $fieldLayout->uid,
            ...(array) $fieldLayout->getConfig(),
        ];

        // Default `dateAdded` to a minute ago for each element, so there's no chance that an element that predated 5.3
        // would get the same timestamp as a newly-added element, if the layout was saved within a minute of being
        // edited, after updating to Craft 5.3+.
        if (isset($fieldLayoutConfig['tabs'])) {
            foreach ($fieldLayoutConfig['tabs'] as &$tabConfig) {
                foreach ($tabConfig['elements'] as &$elementConfig) {
                    $elementConfig['dateAdded'] ??= DateTimeHelper::toIso8601(now()->subMinute());
                }
            }
        }

        if ($fieldLayout->id) {
            $fieldLayoutConfig['id'] = $fieldLayout->id;
        }

        // The element type deliberately stays out of the config input. That
        // input carries the control's *value*, and the form's value has no
        // `type` — so writing one here makes the value the control reads back
        // differ from the value the form holds, on the very first read. The
        // form then treats an unedited layout as changed and re-renders the
        // control, throwing away the designer's DOM along with any open HUD or
        // menu. Consumers get the type from `$settings['elementType']`, and
        // every path that rebuilds a layout from this config assigns `type`
        // itself (see `Ui\Controls\FieldLayoutDesigner::designerHtml()`).

        return view('c::forms.fld.designer', [
            'designer' => $this,
            'id' => $config['id'],
            'settings' => $settings,
            'fieldLayoutConfig' => $fieldLayoutConfig,
            'fieldLayout' => $fieldLayout,
            'tabs' => $tabs,
            'customizableTabs' => $config['customizableTabs'],
            'customizableUi' => $config['customizableUi'],
            'disabled' => $config['disabled'],
            'availableNativeFields' => $availableNativeFields,
            'availableCustomFields' => $availableCustomFields,
            'availableUiElements' => $availableUiElements,
        ])->render();
    }

    /** @param array<string, mixed> $config */
    public function fieldHtml(FieldLayout $fieldLayout, array $config = []): string
    {
        $config += [
            'withGeneratedFields' => false,
            'withCardViewDesigner' => false,
            'cardViewDesignerOutlet' => null,
            'disabled' => false,
        ];

        return view('c::forms.fld.field', [
            'designer' => $this,
            'cardDesigner' => app(CardDesigner::class),
            'fieldLayout' => $fieldLayout,
            'config' => $config,
            'withGeneratedFields' => $config['withGeneratedFields'],
            'withCardViewDesigner' => $config['withCardViewDesigner'],
            'cardViewDesignerOutlet' => $config['cardViewDesignerOutlet'],
            'disabled' => $config['disabled'],
        ])->render();
    }

    /** @param array<string, mixed> $attributes */
    public function layoutElementSelectorHtml(
        FieldLayoutElement $element,
        bool $forLibrary = false,
        array $attributes = [],
    ): string {
        // ignore invalid custom fields
        if ($element instanceof CustomField) {
            try {
                $element->getField();
            } catch (FieldNotFoundException) {
                return '';
            }
        }

        // The designer nests a group's elements up to here, then removes it.
        if ($element instanceof LayoutGroupEnd) {
            return Html::tag('template', '', ['class' => 'fld-group-end', 'data' => ['uid' => $element->uid]]);
        }

        if ($element instanceof BaseField) {
            $attributes = Arr::merge($attributes, [
                'data' => [
                    'keywords' => $forLibrary ? implode(' ', array_map(mb_strtolower(...), $element->keywords())) : false,
                ],
            ]);
        }

        if ($element instanceof CustomField) {
            $originalField = app(Fields::class)->getFieldByUid($element->getFieldUid());
            if ($originalField) {
                $attributes['data']['default-handle'] = $originalField->handle;
            }
        }

        $attributes = Arr::merge($attributes, [
            'class' => array_filter([
                'fld-element',
                $forLibrary ? 'unused' : null,
            ]),
            'data' => [
                'uid' => ! $forLibrary ? $element->uid : false,
                'config' => $forLibrary ? ['type' => $element::class] + $element->toArray() : false,
                'ui-label' => $forLibrary && $element instanceof CustomField ? $element->getField()->getUiLabel() : false,
                'is-multi-instance' => $element->isMultiInstance(),
                'has-custom-width' => $element->hasCustomWidth(),
                'has-settings' => $element->hasSettings(),
                // The designer keeps these out of layout groups, which they would end.
                'ends-group' => $element instanceof Heading || $element instanceof HorizontalRule || $element instanceof LayoutGroup,
            ],
        ]);

        return Html::modifyTagAttributes($element->selectorHtml(), $attributes);
    }

    /** @param array<string, mixed> $config */
    public function generatedFieldsTableHtml(FieldLayout $fieldLayout, array $config = []): string
    {
        $config += [
            'id' => sprintf('generated-fields-table-%s', mt_rand()),
            'disabled' => false,
        ];

        $name = 'generatedFields';

        $cols = [
            'name' => [
                'heading' => t('Name'),
                'type' => 'singleline',
                'width' => '15%',
            ],
            'handle' => [
                'heading' => t('Handle'),
                'type' => 'singleline',
                'code' => true,
                'width' => '15%',
                'autopopulate' => 'name',
            ],
            'template' => [
                'heading' => t('Template'),
                'type' => 'multiline',
                'code' => true,
                'infoHtml' => Markdown::parseParagraph(SelectOptions::getObjectTemplateTip()),
                'textExpanderTriggers' => SelectOptions::getObjectTemplateTextExpanderTriggers(
                    $fieldLayout->type,
                    [$fieldLayout],
                ),
            ],
            'uid' => ['type' => 'hidden'],
        ];

        $fields = $fieldLayout->getGeneratedFields();
        $errors = [];

        foreach ($fields as $index => $field) {
            $messages = $fieldLayout->errors()->get("generatedFields.{$field['uid']}.handle");
            if ($messages !== []) {
                $errors["generatedFields.{$index}.handle"] = $messages;
            }
        }

        $namespace = explode('[', str_replace(']', '', InputNamespace::namespaceInputName($name)));
        array_pop($namespace);

        $payload = app(UiResolver::class)->resolve(
            Ui::make([
                Field::make(control: Table::make($name)
                    ->columns($cols)
                    ->value($fields)
                    ->includeRowId('uid')
                    ->allowAdd()
                    ->allowReorder()
                    ->allowDelete()
                    ->addRowLabel(t('Add a field'))),
            ]),
            new UiContext(
                namespace: $namespace,
                errors: $errors,
                mode: $config['disabled'] ? ControlMode::Disabled : ControlMode::Editable,
            ),
        );

        return Html::tag('craft-generated-fields-table', '', [
            'id' => InputNamespace::namespaceId($config['id']),
            'data-payload' => JsonHelper::encode($payload),
        ]);
    }

    /**
     * Gives each layout group an end element, so the designer can show which elements it holds.
     *
     * A group without one ends where the field layout form ends it: at the next group, heading, or horizontal rule.
     *
     * @param  FieldLayoutElement[]  $elements
     * @return list<FieldLayoutElement>
     */
    private function withLayoutGroupEnds(array $elements): array
    {
        $result = [];
        $inGroup = false;

        foreach ($elements as $element) {
            if ($element instanceof LayoutGroupEnd) {
                // Drop any that no group needs.
                if ($inGroup) {
                    $result[] = $element;
                    $inGroup = false;
                }

                continue;
            }

            if ($inGroup && ($element instanceof LayoutGroup || $element instanceof Heading || $element instanceof HorizontalRule)) {
                $result[] = LayoutGroupEnd::make();
                $inGroup = false;
            }

            $result[] = $element;
            $inGroup = $inGroup || $element instanceof LayoutGroup;
        }

        if ($inGroup) {
            $result[] = LayoutGroupEnd::make();
        }

        return $result;
    }

    /**
     * @param  FieldLayoutElement[]  $elements
     */
    private function setLayoutOnElements(array $elements, FieldLayout $fieldLayout): void
    {
        foreach ($elements as $element) {
            $element->setLayout($fieldLayout);
        }
    }

    public function fldTabHtml(FieldLayoutTab $tab, bool $customizable, bool $disabled): string
    {
        return view('c::forms.fld.tab', [
            'designer' => $this,
            'tab' => $tab,
            'customizable' => $customizable,
            'disabled' => $disabled,
        ])->render();
    }

    /**
     * @param  BaseField[]  $groupFields
     */
    public function fldFieldSelectorsHtml(string $groupName, array $groupFields, FieldLayout $fieldLayout): string
    {
        $showGroup = Collection::make($groupFields)->contains(
            fn (BaseField $field): bool => $this->showFldFieldSelector($fieldLayout, $field),
        );

        return
            Html::beginTag('div', [
                'class' => array_filter([
                    'fld-field-group',
                    $showGroup ? null : 'hidden',
                ]),
                'data' => ['name' => mb_strtolower($groupName)],
            ]).
            Html::tag('h3', Html::encode($groupName), ['class' => 'cp-h6']).
            implode('', array_map(fn (BaseField $field): string => $this->layoutElementSelectorHtml($field, true, [
                'class' => array_filter([
                    ! $this->showFldFieldSelector($fieldLayout, $field) ? 'hidden' : null,
                ]),
            ]), $groupFields)).
            Html::endTag('div'); // .fld-field-group
    }

    private function showFldFieldSelector(FieldLayout $fieldLayout, BaseField $field): bool
    {
        $attribute = $field->attribute();
        $uid = $field instanceof CustomField ? $field->getField()->uid : null;
        if ($field->isMultiInstance()) {
            return true;
        }

        return ! $fieldLayout->isFieldIncluded(function (BaseField $field) use ($attribute, $uid): bool {
            if ($field instanceof CustomField) {
                return $field->getFieldUid() === $uid;
            }

            return $field->attribute() === $attribute;
        });
    }

    public function showFldUiElementSelector(FieldLayout $fieldLayout, FieldLayoutElement $uiElement): bool
    {
        if ($uiElement->isMultiInstance()) {
            return true;
        }

        return ! $fieldLayout->isUiElementIncluded(
            fn (FieldLayoutElement $element): bool => $uiElement::class === $element::class
        );
    }
}
