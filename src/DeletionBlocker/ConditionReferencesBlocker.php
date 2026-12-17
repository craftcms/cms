<?php

declare(strict_types=1);

namespace CraftCms\Cms\DeletionBlocker;

use CraftCms\Cms\Asset\Data\Volume;
use CraftCms\Cms\Component\ComponentHelper;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionInterface;
use CraftCms\Cms\Element\Contracts\ElementInterface;
use CraftCms\Cms\Element\ElementSources;
use CraftCms\Cms\Entry\Conditions\AuthorGroupConditionRule;
use CraftCms\Cms\Entry\Data\EntryType;
use CraftCms\Cms\Field\BaseRelationField;
use CraftCms\Cms\FieldLayout\FieldLayout;
use CraftCms\Cms\FieldLayout\FieldLayoutComponent;
use CraftCms\Cms\FieldLayout\FieldLayoutElement;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseField;
use CraftCms\Cms\FieldLayout\LayoutElements\BaseUiElement;
use CraftCms\Cms\FieldLayout\LayoutElements\CustomField;
use CraftCms\Cms\ProjectConfig\ProjectConfig;
use CraftCms\Cms\Support\Facades\EntryTypes;
use CraftCms\Cms\Support\Facades\Fields;
use CraftCms\Cms\Support\Facades\Sections;
use CraftCms\Cms\Support\Facades\SiteGroups;
use CraftCms\Cms\Support\Facades\Sites;
use CraftCms\Cms\Support\Facades\UserGroups;
use CraftCms\Cms\Support\Facades\Volumes;
use CraftCms\Cms\Support\Html;
use CraftCms\Cms\Support\Json;
use CraftCms\Cms\Support\Str;
use CraftCms\Cms\User\Conditions\GroupConditionRule;
use CraftCms\Cms\User\Conditions\UserCondition;
use CraftCms\Cms\User\Elements\User;
use ReflectionClass;
use ReflectionMethod;
use Throwable;

use function CraftCms\Cms\t;

/**
 * Lists the conditions that refer to something being deleted, and what each will do once it’s gone: field layout tab
 * and element conditions, relation field selection conditions, and custom element sources. Entry types, volumes, and
 * relation fields whose conditions are listed get an Edit button, which opens them in a slideout and refreshes the
 * blockers once they’re saved.
 *
 * Craft doesn’t remove deleted things from conditions. A rule that only allowed the deleted thing matches nothing when
 * it’s checked against an element, which hides a tab or field from everyone. When it filters a query instead, it’s
 * ignored, so it stops limiting which elements can be selected or which ones a source shows.
 *
 * @since 6.0.0
 */
class ConditionReferencesBlocker extends BaseResolvableDeletionBlocker
{
    /**
     * What each item’s conditions belong to, in the same order as the items.
     *
     * @var list<array{type: string, uid?: string, elementType?: string}|null>
     */
    private array $owners = [];

    /**
     * UIDs of the configuration that exists, apart from the subject.
     *
     * @var array<string, true>
     */
    private array $existingUids;

    /**
     * @param  string  $uid  The UUID of what’s being deleted, which condition rules refer to it by
     * @param  string  $name  Its name
     * @param  int|null  $fieldLayoutId  The ID of its field layout, which is deleted along with it
     * @param  class-string<ElementInterface>|null  $elementType  Only list conditions that check elements of this type,
     *                                                            such as when a field is removed from all of that type’s
     *                                                            field layouts but stays in others
     * @param  array<string, mixed>  $config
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
        return t('{num, number} {num, plural, =1{condition refers} other{conditions refer}} to it.', [
            'num' => count($this->getItems()),
        ]);
    }

    public function getResolutionLabel(): string
    {
        return t('{num, plural, =1{Leave the condition as it is} other{Leave the conditions as they are}}', [
            'num' => count($this->getItems()),
        ]);
    }

    /** @return list<array<string, mixed>> */
    public function getActions(): array
    {
        $this->getItems();
        $actions = [];

        // One button per entry type, volume, or field, even when several of its tabs or fields are listed
        foreach ($this->owners as $owner) {
            $action = $owner ? $this->editAction($owner) : null;
            if ($action !== null) {
                $actions[Json::encode($owner)] = $action;
            }
        }

        return [...array_values($actions), ...parent::getActions()];
    }

    /**
     * Returns the items, each with what its conditions belong to, so they can be fixed somewhere other than the
     * control panel.
     *
     * Each item has the keys {@see getItems()} returns, plus `owner`:
     *
     * - `['type' => 'entryType', 'uid' => …]` or `['type' => 'volume', 'uid' => …]` for a field layout’s conditions
     * - `['type' => 'field', 'uid' => …]` for a relation field’s selection condition
     * - `['type' => 'elementSources', 'elementType' => …]` for a custom source’s condition or user groups
     * - `null` for field layouts that belong to anything else
     *
     * @return list<array{label: string, count: int|null, description: string, owner: array{type: string, uid?: string, elementType?: string}|null}>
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
        return t('{num, plural, =1{The condition will stay as it is after the deletion.} other{The conditions will stay as they are after the deletion.}}', [
            'num' => count($this->getItems()),
        ]);
    }

    protected function defineItems(): array
    {
        $items = [];

        foreach (Fields::getAllLayouts() as $layout) {
            if (
                $layout->id !== $this->fieldLayoutId &&
                ComponentHelper::validateComponentClass($layout->type, ElementInterface::class)
            ) {
                array_push($items, ...$this->layoutItems($layout));
            }
        }

        foreach (Fields::getAllFields(false) as $field) {
            if ($field instanceof BaseRelationField && $field->uid !== $this->uid && $this->checks($field::elementType())) {
                $this->addItem($items, $field->getUiLabel(), $this->describe(
                    $this->conditionConfig(fn (): ?ElementConditionInterface => $field->getSelectionCondition()),
                    'selection',
                    $this->stopsLimiting('selection', $field::elementType()),
                ), ['type' => 'field', 'uid' => $field->uid]);
            }
        }

        $sources = app(ProjectConfig::class)->get(ProjectConfig::PATH_ELEMENT_SOURCES) ?? [];

        foreach ($sources as $elementType => $typeSources) {
            if (! ComponentHelper::validateComponentClass($elementType, ElementInterface::class) || ! $this->checks($elementType)) {
                continue;
            }

            foreach ($typeSources as $source) {
                if (($source['type'] ?? null) !== ElementSources::TYPE_CUSTOM) {
                    continue;
                }

                $condition = $source['condition'] ?? null;
                $descriptions = $this->describe(is_array($condition) ? $condition : null, 'source', $this->stopsLimiting('source', $elementType));
                $userGroups = $source['userGroups'] ?? null;

                if (is_array($userGroups) && in_array($this->uid, $userGroups, true)) {
                    $descriptions[] = $this->remainingValues($userGroups) === []
                        ? t('Only admins will see the source because {name} is its only allowed user group.', ['name' => $this->name])
                        : t('The source will stay visible to its other allowed user groups.');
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
     *
     * @return list<array{label: string, count: int|null, description: string}>
     */
    private function layoutItems(FieldLayout $layout): array
    {
        /** @var class-string<ElementInterface> $elementType */
        $elementType = $layout->type;
        $layoutLabel = $this->layoutLabel($layout);
        $provider = $this->layoutProvider($layout);
        $owner = match (true) {
            $provider instanceof EntryType => ['type' => 'entryType', 'uid' => (string) $provider->uid],
            $provider instanceof Volume => ['type' => 'volume', 'uid' => (string) $provider->uid],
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
     * @param  'tab'|'field'  $context
     * @param  class-string<ElementInterface>  $elementType
     * @return list<string>
     */
    private function describeComponent(FieldLayoutComponent $component, string $context, string $elementType): array
    {
        return [
            ...$this->describe($this->checks(User::class) ? $this->conditionConfig(fn (): ?UserCondition => $component->getUserCondition()) : null, $context, match ($context) {
                'tab' => t('The tab will be hidden from everyone, including admins, because its current user condition only allows {name}.', ['name' => $this->name]),
                default => t('The field will be hidden from everyone, including admins, because its current user condition only allows {name}.', ['name' => $this->name]),
            }),
            ...$this->describe($this->checks($elementType) ? $this->conditionConfig(fn (): ?ElementConditionInterface => $component->getElementCondition()) : null, $context, match ($context) {
                'tab' => t('The tab will always be hidden because its {type} condition only allows {name}.', [
                    'type' => $elementType::lowerDisplayName(),
                    'name' => $this->name,
                ]),
                default => t('The field will always be hidden because its {type} condition only allows {name}.', [
                    'type' => $elementType::lowerDisplayName(),
                    'name' => $this->name,
                ]),
            }),
        ];
    }

    /**
     * Returns a condition’s config, or `null` if it doesn’t have one or can’t be loaded.
     *
     * @param  callable(): (object|null)  $condition
     * @return array<string, mixed>|null
     */
    private function conditionConfig(callable $condition): ?array
    {
        try {
            $condition = $condition();
        } catch (Throwable) {
            // A condition with a rule that’s no longer valid can’t be loaded
            return null;
        }

        return $condition !== null && method_exists($condition, 'getConfig') ? $condition->getConfig() : null;
    }

    /**
     * Describes what each rule of a condition that refers to the subject will do once it’s deleted.
     *
     * @param  array<string, mixed>|null  $condition  The condition’s config
     * @param  'tab'|'field'|'selection'|'source'  $context  What the condition belongs to
     * @param  string  $onlyAllowed  What happens when a rule only allowed the subject
     * @return list<string>
     */
    private function describe(?array $condition, string $context, string $onlyAllowed): array
    {
        $descriptions = [];

        foreach ($this->rules($condition['conditionRules'] ?? []) as [$rule, $inOrGroup]) {
            if (! $this->refersToSubject($rule)) {
                continue;
            }

            $class = $rule['class'] ?? '';
            $class = is_string($class) ? $class : '';

            // Whether a rule in an “any” group matches only matters along with the group’s other rules, and Craft can’t
            // load user group rules, or their conditions, once there are no user groups
            if (
                $inOrGroup ||
                (
                    (is_a($class, GroupConditionRule::class, true) || is_a($class, AuthorGroupConditionRule::class, true)) &&
                    UserGroups::getAllGroups()->pluck('uid')->all() === [$this->uid]
                )
            ) {
                $descriptions[] = $this->checkDescription($context);
            } elseif (($rule['fieldUid'] ?? null) === $this->uid) {
                // Field rules for fields that don’t exist are ignored
                $descriptions[] = match ($context) {
                    'tab' => t('The tab’s condition will ignore {name}, so the tab may be shown more often.', ['name' => $this->name]),
                    'field' => t('The field’s condition will ignore {name}, so the field may be shown more often.', ['name' => $this->name]),
                    'selection' => t('The field’s selection condition will no longer filter by {name}.', ['name' => $this->name]),
                    default => t('The source’s condition will no longer filter by {name}.', ['name' => $this->name]),
                };
            } elseif (is_array($rule['values'] ?? null) && in_array($this->uid, $rule['values'], true)) {
                // Only an “is one of” rule left without values changes what it matches
                $onlyThis = $this->remainingValues($rule['values']) === [];
                $descriptions[] = $onlyThis && ($rule['operator'] ?? 'in') === 'in'
                    ? $onlyAllowed
                    : match ($context) {
                        'tab' => t('The tab’s condition will still list {name}, which will have no effect.', ['name' => $this->name]),
                        'field' => t('The field’s condition will still list {name}, which will have no effect.', ['name' => $this->name]),
                        'selection' => t('The field’s selection condition will still list {name}, which will have no effect.', ['name' => $this->name]),
                        default => t('The source’s condition will still list {name}, which will have no effect.', ['name' => $this->name]),
                    };
            } else {
                $descriptions[] = $this->checkDescription($context);
            }
        }

        return $descriptions;
    }

    /**
     * Returns a condition’s rules, and whether each one is in an “any” group alongside other rules.
     *
     * Condition rules are stored as a group with an `operator` and its `rules`, which can include more groups, or as a
     * plain list of rules.
     *
     * @return list<array{0: array<string, mixed>, 1: bool}>
     */
    private function rules(mixed $group, bool $inOrGroup = false): array
    {
        if (! is_array($group)) {
            return [];
        }

        if (isset($group['rules']) && ! isset($group['class'])) {
            $rules = is_array($group['rules']) ? $group['rules'] : [];
            $inOrGroup = $inOrGroup || (strtolower((string) ($group['operator'] ?? 'and')) === 'or' && count($rules) > 1);
        } else {
            $rules = $group;
        }

        $flattened = [];

        foreach ($rules as $rule) {
            if (! is_array($rule)) {
                continue;
            }

            if (isset($rule['rules']) && ! isset($rule['class'])) {
                array_push($flattened, ...$this->rules($rule, $inOrGroup));
            } else {
                $flattened[] = [$rule, $inOrGroup];
            }
        }

        return $flattened;
    }

    /**
     * @param  'tab'|'field'|'selection'|'source'  $context
     */
    private function checkDescription(string $context): string
    {
        return match ($context) {
            'tab' => t('The tab’s condition refers to {name}. Check how it behaves after the deletion.', ['name' => $this->name]),
            'field' => t('The field’s condition refers to {name}. Check how it behaves after the deletion.', ['name' => $this->name]),
            'selection' => t('The field’s selection condition refers to {name}. Check how it behaves after the deletion.', ['name' => $this->name]),
            default => t('The source’s condition refers to {name}. Check how it behaves after the deletion.', ['name' => $this->name]),
        };
    }

    /**
     * @param  'selection'|'source'  $context
     * @param  class-string<ElementInterface>  $elementType
     */
    private function stopsLimiting(string $context, string $elementType): string
    {
        $params = [
            'type' => $elementType::pluralLowerDisplayName(),
            'name' => $this->name,
        ];

        return match ($context) {
            'selection' => t('The field’s selection condition will no longer limit {type} to {name}.', $params),
            default => t('The source’s condition will no longer limit {type} to {name}.', $params),
        };
    }

    /**
     * Returns the values a rule will still have once the subject is deleted, leaving out UIDs of configuration that
     * was deleted before.
     *
     * @param  array<mixed>  $values
     * @return list<mixed>
     */
    private function remainingValues(array $values): array
    {
        if (! isset($this->existingUids)) {
            $uids = [];
            foreach ([
                Sections::getAllSections(),
                EntryTypes::getAllEntryTypes(),
                Volumes::getAllVolumes(),
                Sites::getAllSites(true),
                SiteGroups::getAllGroups(),
                UserGroups::getAllGroups(),
                Fields::getAllFields(false),
            ] as $models) {
                foreach ($models as $model) {
                    if (isset($model->uid)) {
                        $uids[$model->uid] = true;
                    }
                }
            }
            unset($uids[$this->uid]);
            $this->existingUids = $uids;
        }

        // Values that aren’t UIDs, such as dropdown options, aren’t configuration that can be deleted
        return array_values(array_filter(
            $values,
            fn ($value): bool => ! is_string($value) || ! Str::isUuid($value) || isset($this->existingUids[$value]),
        ));
    }

    /**
     * @param  array<string, mixed>  $rule
     */
    private function refersToSubject(array $rule): bool
    {
        $found = false;
        array_walk_recursive($rule, function ($value) use (&$found): void {
            $found = $found || $value === $this->uid;
        });

        return $found;
    }

    /**
     * @param  list<array{label: string, count: int|null, description: string}>  $items
     * @param  list<string>  $descriptions
     * @param  array{type: string, uid?: string, elementType?: string}|null  $owner  What the condition belongs to, as
     *                                                                               {@see getReferences()} describes it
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
     * @param  class-string<ElementInterface>  $elementType
     */
    private function checks(string $elementType): bool
    {
        return $this->elementType === null || $this->elementType === $elementType;
    }

    /**
     * Returns a button that edits what a condition belongs to in a slideout, and refreshes the blockers once it’s saved.
     *
     * @param  array{type: string, uid?: string, elementType?: string}  $owner
     * @return array<string, mixed>|null
     */
    private function editAction(array $owner): ?array
    {
        $uid = $owner['uid'] ?? null;
        $model = match (true) {
            $uid === null => null,
            $owner['type'] === 'entryType' => EntryTypes::getEntryTypeByUid($uid),
            $owner['type'] === 'volume' => Volumes::getVolumeByUid($uid),
            $owner['type'] === 'field' => Fields::getFieldByUid($uid),
            // Customize Sources can’t be opened in a slideout
            default => null,
        };
        $url = $model?->getCpEditUrl();

        if ($model === null || $url === null) {
            return null;
        }

        return [
            'icon' => 'pencil',
            'label' => t('Edit {name}', ['name' => $model->getUiLabel()]),
            'callback' => Html::jsWithVars(fn ($url): string => <<<JS
Craft.openSlideout($url, {
  onSaved: () => blocker.manager.refresh(),
  onClosed: () => reject(),
});
JS, [$url]),
        ];
    }

    private function elementLabel(FieldLayoutElement $element): string
    {
        if ($element instanceof BaseField) {
            return $element->label() ?? $element->attribute();
        }

        // UI elements, such as headings and tips, name themselves with the label the layout designer shows
        if ($element instanceof BaseUiElement) {
            return (string) new ReflectionMethod($element, 'selectorLabel')->invoke($element);
        }

        return new ReflectionClass($element)->getShortName();
    }
}
