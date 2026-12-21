<?php
/**
 * @link https://craftcms.com/
 * @copyright Copyright (c) Pixel & Tonic, Inc.
 * @license https://craftcms.github.io/license/
 */

namespace craft\elements\deletionblockers;

use Craft;
use craft\base\ElementInterface;
use craft\base\FieldLayoutComponent;
use craft\base\FieldLayoutElement;
use craft\elements\conditions\entries\AuthorGroupConditionRule;
use craft\elements\conditions\SiteConditionRule;
use craft\elements\conditions\SiteGroupConditionRule;
use craft\elements\conditions\users\AffiliatedSiteConditionRule;
use craft\elements\conditions\users\GroupConditionRule;
use craft\elements\User;
use craft\fieldlayoutelements\BaseField;
use craft\fieldlayoutelements\CustomField;
use craft\fields\BaseRelationField;
use craft\helpers\Component as ComponentHelper;
use craft\helpers\Html;
use craft\helpers\StringHelper;
use craft\models\EntryType;
use craft\models\FieldLayout;
use craft\models\Volume;
use craft\services\ElementSources;
use craft\services\ProjectConfig;
use ReflectionClass;
use ReflectionMethod;

/**
 * ConditionReferencesBlocker lists the conditions that refer to something being deleted, and what each will do once
 * it’s gone: field layout tab and element conditions, relation field selection conditions, and custom element sources.
 * Entry types, volumes, and relation fields whose conditions are listed get an Edit button, which opens them in a
 * slideout and refreshes the blockers once they’re saved.
 *
 * Craft doesn’t remove deleted things from conditions. A rule that only allowed the deleted thing matches nothing when
 * it’s checked against an element, which hides a tab or field from everyone. When it filters a query instead, it’s
 * ignored, so it stops limiting which elements can be selected or which ones a source shows.
 *
 * @author Pixel & Tonic, Inc. <support@pixelandtonic.com>
 * @since 5.13.0
 */
class ConditionReferencesBlocker extends BaseResolvableDeletionBlocker
{
    /**
     * @var array<int, array{type: string, uid?: string, elementType?: string}|null> What each item’s conditions belong
     * to, in the same order as the items
     */
    private array $owners = [];

    /**
     * @var array<string, true> UIDs of the configuration that exists, apart from the subject
     */
    private array $existingUids;

    /**
     * Constructor
     *
     * @param string $uid The UUID of what’s being deleted, which condition rules refer to it by
     * @param string $name Its name
     * @param int|null $fieldLayoutId The ID of its field layout, which is deleted along with it
     * @param class-string<ElementInterface>|null $elementType Only list conditions that check elements of this type,
     * such as when a field is removed from all of that type’s field layouts but stays in others
     */
    public function __construct(
        protected readonly string $uid,
        protected readonly string $name,
        protected readonly ?int $fieldLayoutId = null,
        protected readonly ?string $elementType = null,
        array $config = [],
    ) {
        parent::__construct($config);
    }

    public function getKey(): string
    {
        return 'conditions';
    }

    public function getSummary(): string
    {
        return Craft::t('app', '{num, number} {num, plural, =1{condition refers} other{conditions refer}} to it.', [
            'num' => count($this->getItems()),
        ]);
    }

    public function getResolutionLabel(): string
    {
        return Craft::t('app', '{num, plural, =1{Leave the condition as it is} other{Leave the conditions as they are}}', [
            'num' => count($this->getItems()),
        ]);
    }

    public function getActions(): array
    {
        $this->getItems();
        $actions = [];

        // One button per entry type, volume, or field, even when several of its tabs or fields are listed
        foreach ($this->owners as $owner) {
            $action = $owner ? $this->editAction($owner) : null;
            if ($action !== null) {
                $actions[json_encode($owner)] = $action;
            }
        }

        return [...array_values($actions), ...parent::getActions()];
    }

    /**
     * Returns the items, each with what its conditions belong to, so they can be fixed somewhere other than the
     * control panel.
     *
     * Each item has the keys [[getItems()]] returns, plus `owner`:
     *
     * - `['type' => 'entryType', 'uid' => …]` or `['type' => 'volume', 'uid' => …]` for a field layout’s conditions
     * - `['type' => 'field', 'uid' => …]` for a relation field’s selection condition
     * - `['type' => 'elementSources', 'elementType' => …]` for a custom source’s condition or user groups
     * - `null` for field layouts that belong to anything else
     *
     * @return array{label: string, count: int|null, description: string, owner: array|null}[]
     */
    public function getReferences(): array
    {
        $references = [];

        foreach ($this->getItems() as $i => $item) {
            $references[] = $item + ['owner' => $this->owners[$i]];
        }

        return $references;
    }

    protected function getResolvedMessage(): string
    {
        return Craft::t('app', '{num, plural, =1{The condition will stay as it is after the deletion.} other{The conditions will stay as they are after the deletion.}}', [
            'num' => count($this->getItems()),
        ]);
    }

    protected function defineItems(): array
    {
        $items = [];

        foreach (Craft::$app->getFields()->getAllLayouts() as $layout) {
            if (
                $layout->id !== $this->fieldLayoutId &&
                ComponentHelper::validateComponentClass($layout->type, ElementInterface::class)
            ) {
                array_push($items, ...$this->layoutItems($layout));
            }
        }

        foreach (Craft::$app->getFields()->getAllFields(false) as $field) {
            if ($field instanceof BaseRelationField && $field->uid !== $this->uid && $this->checks($field::elementType())) {
                /** @var class-string<ElementInterface> $elementType */
                $elementType = $field::elementType();
                $this->addItem($items, $field->getUiLabel(), $this->describe(
                    $field->getSelectionCondition()?->getConfig(),
                    'selection',
                    $this->stopsLimiting('selection', $elementType),
                ), ['type' => 'field', 'uid' => $field->uid]);
            }
        }

        $sources = Craft::$app->getProjectConfig()->get(ProjectConfig::PATH_ELEMENT_SOURCES) ?? [];

        foreach ($sources as $elementType => $typeSources) {
            if (!ComponentHelper::validateComponentClass($elementType, ElementInterface::class) || !$this->checks($elementType)) {
                continue;
            }

            foreach ($typeSources as $source) {
                if (($source['type'] ?? null) !== ElementSources::TYPE_CUSTOM) {
                    continue;
                }

                $descriptions = $this->describe($source['condition'] ?? null, 'source', $this->stopsLimiting('source', $elementType));
                $userGroups = $source['userGroups'] ?? null;

                if (is_array($userGroups) && in_array($this->uid, $userGroups, true)) {
                    $descriptions[] = $this->remainingValues($userGroups) === []
                        ? Craft::t('app', 'Only admins will see the source because {name} is its only allowed user group.', ['name' => $this->name])
                        : Craft::t('app', 'The source will stay visible to its other allowed user groups.');
                }

                $this->addItem($items, sprintf('%s › %s', $elementType::pluralDisplayName(), $source['label'] ?? ''), $descriptions, [
                    'type' => 'elementSources',
                    'elementType' => $elementType,
                ]);
            }
        }

        return $items;
    }

    /**
     * Returns the items for the tabs and elements of a field layout whose conditions refer to the subject.
     */
    private function layoutItems(FieldLayout $layout): array
    {
        /** @var class-string<ElementInterface> $elementType */
        $elementType = $layout->type;
        $layoutLabel = $this->layoutLabel($layout);
        $owner = match (true) {
            ($provider = $this->layoutProvider($layout)) instanceof EntryType => ['type' => 'entryType', 'uid' => $provider->uid],
            $provider instanceof Volume => ['type' => 'volume', 'uid' => $provider->uid],
            default => null,
        };
        $items = [];

        foreach ($layout->getTabs() as $tab) {
            $this->addItem($items, "$layoutLabel › $tab->name", $this->describeComponent($tab, 'tab', $elementType), $owner);

            foreach ($tab->getElements() as $element) {
                // A deleted field’s layout element goes away with it
                if ($element instanceof CustomField && $element->getFieldUid() === $this->uid) {
                    continue;
                }

                $this->addItem(
                    $items,
                    "$layoutLabel › $tab->name › {$this->elementLabel($element)}",
                    $this->describeComponent($element, 'field', $elementType),
                    $owner,
                );
            }
        }

        return $items;
    }

    /**
     * Describes what a layout tab’s or element’s user and element conditions will do once the subject is deleted.
     *
     * @param 'tab'|'field' $context
     * @param class-string<ElementInterface> $elementType
     * @return string[]
     */
    private function describeComponent(FieldLayoutComponent $component, string $context, string $elementType): array
    {
        return [
            ...$this->describe($this->checks(User::class) ? $component->getUserCondition()?->getConfig() : null, $context, Craft::t('app', '{context, select, tab{The tab will be hidden from everyone, including admins, because its current user condition only allows {name}.} other{The field will be hidden from everyone, including admins, because its current user condition only allows {name}.}}', [
                'context' => $context,
                'name' => $this->name,
            ])),
            ...$this->describe($this->checks($elementType) ? $component->getElementCondition()?->getConfig() : null, $context, Craft::t('app', '{context, select, tab{The tab will always be hidden because its {type} condition only allows {name}.} other{The field will always be hidden because its {type} condition only allows {name}.}}', [
                'context' => $context,
                'type' => $elementType::lowerDisplayName(),
                'name' => $this->name,
            ])),
        ];
    }

    /**
     * Describes what each rule of a condition that refers to the subject will do once it’s deleted.
     *
     * @param array|null $condition The condition’s config
     * @param 'tab'|'field'|'selection'|'source' $context What the condition belongs to
     * @param string $onlyAllowed What happens when a rule only allowed the subject
     * @return string[]
     */
    private function describe(?array $condition, string $context, string $onlyAllowed): array
    {
        $descriptions = [];

        foreach ($condition['conditionRules'] ?? [] as $rule) {
            if (!is_array($rule)) {
                continue;
            }

            $class = $rule['class'] ?? '';

            if (!$this->refersToSubject($rule)) {
                continue;
            }

            if (
                ($rule['fieldUid'] ?? null) === $this->uid ||
                // Rules for user groups can’t be used once there are none, so Craft drops them
                (
                    (is_a($class, GroupConditionRule::class, true) || is_a($class, AuthorGroupConditionRule::class, true)) &&
                    array_column(Craft::$app->getUserGroups()->getAllGroups(), 'uid') === [$this->uid]
                ) ||
                // Site group rules can only be used while there’s more than one site group
                (is_a($class, SiteGroupConditionRule::class, true) && count(Craft::$app->getSites()->getAllGroups()) === 2)
            ) {
                // Field rules for fields that don’t exist are ignored
                $descriptions[] = Craft::t('app', '{context, select, tab{The tab’s condition will ignore {name}, so the tab may be shown more often.} field{The field’s condition will ignore {name}, so the field may be shown more often.} selection{The field’s selection condition will no longer filter by {name}.} other{The source’s condition will no longer filter by {name}.}}', [
                    'context' => $context,
                    'name' => $this->name,
                ]);
            } elseif (
                is_array($rule['values'] ?? null) &&
                in_array($this->uid, $rule['values'], true) &&
                // Site rules throw an error when they filter by a site that doesn’t exist
                !is_a($class, SiteConditionRule::class, true) &&
                !is_a($class, AffiliatedSiteConditionRule::class, true)
            ) {
                // Only an “is one of” rule left without values changes what it matches
                $onlyThis = $this->remainingValues($rule['values']) === [];
                $descriptions[] = $onlyThis && ($rule['operator'] ?? 'in') === 'in'
                    ? $onlyAllowed
                    : Craft::t('app', '{context, select, tab{The tab’s condition will still list {name}, which will have no effect.} field{The field’s condition will still list {name}, which will have no effect.} selection{The field’s selection condition will still list {name}, which will have no effect.} other{The source’s condition will still list {name}, which will have no effect.}}', [
                        'context' => $context,
                        'name' => $this->name,
                    ]);
            } else {
                $descriptions[] = Craft::t('app', '{context, select, tab{The tab’s condition refers to {name}. Check how it behaves after the deletion.} field{The field’s condition refers to {name}. Check how it behaves after the deletion.} selection{The field’s selection condition refers to {name}. Check how it behaves after the deletion.} other{The source’s condition refers to {name}. Check how it behaves after the deletion.}}', [
                    'context' => $context,
                    'name' => $this->name,
                ]);
            }
        }

        return $descriptions;
    }

    /**
     * @param 'selection'|'source' $context
     * @param class-string<ElementInterface> $elementType
     */
    private function stopsLimiting(string $context, string $elementType): string
    {
        return Craft::t('app', '{context, select, selection{The field’s selection condition will no longer limit {type} to {name}.} other{The source’s condition will no longer limit {type} to {name}.}}', [
            'context' => $context,
            'type' => $elementType::pluralLowerDisplayName(),
            'name' => $this->name,
        ]);
    }

    /**
     * Returns the values a rule will still have once the subject is deleted, leaving out UIDs of configuration that
     * was deleted before.
     */
    private function remainingValues(array $values): array
    {
        if (!isset($this->existingUids)) {
            $uids = [];
            foreach ([
                Craft::$app->getEntries()->getAllSections(),
                Craft::$app->getEntries()->getAllEntryTypes(),
                Craft::$app->getVolumes()->getAllVolumes(),
                Craft::$app->getSites()->getAllSites(true),
                Craft::$app->getSites()->getAllGroups(),
                Craft::$app->getUserGroups()->getAllGroups(),
                Craft::$app->getCategories()->getAllGroups(),
                Craft::$app->getTags()->getAllTagGroups(),
                Craft::$app->getFields()->getAllFields(false),
            ] as $models) {
                foreach ($models as $model) {
                    $uids[$model->uid] = true;
                }
            }
            unset($uids[$this->uid]);
            $this->existingUids = $uids;
        }

        // Values that aren’t UIDs, such as dropdown options, aren’t configuration that can be deleted
        return array_values(array_filter(
            $values,
            fn ($value): bool => !is_string($value) || !StringHelper::isUUID($value) || isset($this->existingUids[$value]),
        ));
    }

    private function refersToSubject(array $rule): bool
    {
        $found = false;
        array_walk_recursive($rule, function ($value) use (&$found): void {
            $found = $found || $value === $this->uid;
        });

        return $found;
    }

    /**
     * @param string[] $descriptions
     * @param array|null $owner What the condition belongs to, as [[getReferences()]] describes it
     */
    private function addItem(array &$items, string $label, array $descriptions, ?array $owner = null): void
    {
        if ($descriptions === []) {
            return;
        }

        $items[] = [
            'label' => $label,
            'count' => null,
            'description' => implode(' ', array_unique($descriptions)),
        ];
        $this->owners[] = $owner;
    }

    /**
     * Returns whether conditions that check elements of the given type should be listed.
     *
     * @param class-string<ElementInterface> $elementType
     */
    private function checks(string $elementType): bool
    {
        return $this->elementType === null || $this->elementType === $elementType;
    }

    /**
     * Returns a button that edits what a condition belongs to in a slideout, and refreshes the blockers once it’s saved.
     * @param array<string, mixed> $owner
     */
    private function editAction(array $owner): ?array
    {
        [$action, $params, $model] = match ($owner['type']) {
            'entryType' => ['entry-types/edit', 'entryTypeId', Craft::$app->getEntries()->getEntryTypeByUid($owner['uid'])],
            'volume' => ['volumes/edit-volume', 'volumeId', Craft::$app->getVolumes()->getVolumeByUid($owner['uid'])],
            'field' => ['fields/edit-field', 'fieldId', Craft::$app->getFields()->getFieldByUid($owner['uid'])],
            // Customize Sources can’t be opened in a slideout
            default => [null, null, null],
        };

        if ($model === null) {
            return null;
        }

        $name = $model->getUiLabel();
        $params = [$params => $model->id];

        return [
            'icon' => 'pencil',
            'label' => Craft::t('app', 'Edit {name}', ['name' => $name]),
            'callback' => Html::jsWithVars(fn ($action, $params): string => <<<JS
const slideout = new Craft.CpScreenSlideout($action, {params: $params});
slideout.on('submit', () => blocker.manager.refresh());
slideout.on('close', () => reject());
JS, [$action, $params]),
        ];
    }

    private function elementLabel(FieldLayoutElement $element): string
    {
        if ($element instanceof BaseField) {
            return $element->label() ?? $element->attribute();
        }

        // UI elements, such as headings and tips, name themselves with the label the layout designer shows
        if (method_exists($element, 'selectorLabel')) {
            return (string)(new ReflectionMethod($element, 'selectorLabel'))->invoke($element);
        }

        return (new ReflectionClass($element))->getShortName();
    }
}
