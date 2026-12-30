# Element Types

::: warning
This page is under development!
:::

Custom element type APIs have changed a bit in Craft 6.x, but retain basically the same functionality.

<!-- more -->

One way to get started with element types is using the new [eloquent elements](#eloquent-elements) adapter layer.

## Eloquent Elements

Craft provides a quick way to get existing [Eloquent](laravel:eloquent) models wired up as elements.

Create a new class extending `CraftCms\Cms\Element\Eloquent\EloquentElement`…

```php
namespace App\Client\Elements;

use App\Client\Models\Client as ClientModel;

class Client extends EloquentElement
{
    public static function modelClass(): string
    {
        return ClientModel::class;
    }

    // ...
}
```

…and add it to the eloquent element types [registry](registries.md):

```php
use App\Client\Elements\Client;
use CraftCms\Cms\Element\Eloquent\EloquentElements;

public function boot(EloquentElements $eloquentElements): void
{
    $eloquentElements->register(Client::class);
}
```

Craft takes care of adding it to the main element types registry.

You are primarily responsible for these details:

- Which eloquent model the element should act as a proxy for (see `modelClass()` in the stub, above);
- How the elements’ [field layout](#programmatic-field-layouts) is defined (this is technically optional, but strongly recommended);

Your element type automatically gets a suite of management routes in the control panel, a nav item, standard view and edit permissions, a relational field type, and a query factory attached to the `craft` variable.
Names and labels for these features are mostly based on the underlying model’s class name, but you can customize it via these methods:

- `refHandle()` — A handle-like string used as the basis for many other automatically-generated values.
- `displayName()` and `pluralDisplayName()` — Human-facing string describing the element type (singular and plural).
- `cpIndexUri()` — The base path for control panel routes.
- `cpNavItem()` and `cpNavIcon()` — Customize the default control panel nav item.
- `permissionNamespace()` and `permissionGroup()` — The prefix for permissions, and a factory for the registered permissions.

Most usages are satisfied by implementing `refHandle()`, `displayName()`, and `pluralDisplayName()`; Craft can reliably figure out the rest.

### Programmatic Field Layouts

Built-in and custom element types typically have a way to manage their field layout via the control panel.
You are not required to provide this to Eloquent elements; instead, you may define the layout programmatically—essentially skipping the storage and project config serialization steps for one that is built in-memory.

```php

```

The default implementation of `defineFieldLayout()` inspects the underlying model’s “attributes” and adds a generic `CraftCms\Cms\FieldLayout\LayoutElements\TextField` for each one.

::: tip
Eloquent elements _do_ check the `fieldlayouts` table, by default.
If they discover a field layout with a `type` corresponding to the element class (i.e. `App\Client\Elements\Client` in our example), it’ll be loaded instead of the one returned from `defineFieldLayout()`.
To override this behavior, implement `resolveFieldLayout()`:

```php
public static resolveFieldLayout(): FieldLayout
{
    return self::definedFieldLayout(static::class);
}
```

It _is_ important that you use `definedFieldLayout()` (as the base implementation does), so that the field layout elements you return from `defineFieldLayout()` are given stable identifiers.
:::

### Synchronization

Craft uses a “join table” to connect eloquent elements and models.
After creating an eloquent element class, run the `craft:eloquent-elements:sync {type}` command to populate the Craft-specific rows, where `type` is the element type’s `refHandle` (computed from its model’s class name).
New models (whether created by the Laravel app or in Craft) are automatically kept in sync, thereafter.

## Edit Screens

…

### Field Layouts

The form presented to a user is determined primarily by the element’s `getFieldLayout()` method.
You can resolve the field layout in whatever way you want—by default, Craft checks the element’s `fieldLayoutId` attribute, and attempts to load it from the database.
This makes it possible to track multiple field layout definitions in project config, and synchronize them to a stable database representation.

If you only need one field layout, you can look it up by `type`:

```php
use CraftCms\Cms\Field\Fields;

public function getFieldLayout(): ?FieldLayout
{
    return app(Fields::class)->getLayoutByType(self::class);
}
```

In this case, you must provide some way for an administrator to create and update the field layout.

&rarr; 5.x includes instructions for this; the process is the same, but APIs have been relocated.
Controller &rarr; Assemble from POST &rarr; Save to PC; handle PC events on the other side.

## Indexes

…

## Queries

…

## Conditions

Craft uses _conditions_ throughout the control panel, in two main ways:

- **Matching** — Define requirements that a single element is tested against, like field layout elements or tabs.
- **Queries** — Build set of criteria that affect an element query, like filters applied to an element index.

Both systems involve a root condition, specific to an element type, inheriting from `CraftCms\Cms\Element\Conditions\ElementCondition`.
Its main responsibility is to provide a list of relevant _rules_:

```php
class ProductCondition extends ElementCondition
{
    #[Override]
    protected function selectableConditionRules(): array
    {
        return array_merge(parent::selectableConditionRules(), [
            PriceConditionRule::class,
            VendorConditionRule::class,
            // ...
        ]);
    }
}
```

Within a condition, zero or more [rules](#rules) establish the actual criteria.

::: tip
An empty set is typically treated as permissive rather than exclusive.
Take the **Visibility Conditions** on field layout elements, for example: Craft assumes the field will be visible in all circumstances, until at least one rule is added.
:::

### Rules

A single class can implement interfaces to support both use cases:

```php
use CraftCms\Cms\Condition\BaseConditionRule;
use CraftCms\Cms\Element\Conditions\Contracts\ElementConditionRuleInterface;
use CraftCms\Cms\Element\Conditions\Contracts\ElementQueryConditionRuleInterface;

class DistanceConditionRule extends BaseConditionRule implements ElementConditionRuleInterface, ElementQueryConditionRuleInterface
{
    public float $lat;
    public float $lng;
    public float $radius;
    public RadiusUnit $radiusUnit = RadiusUnit::Kilometers;

    public function getLabel(): string
    {
        return t('Within distance', category: 'my-plugin');
    }

    public function modifyQuery(Builder $query, ElementQueryInterface $elementQuery): void
    {
        // ...
    }

    public function matchElement(ElementInterface $element): bool
    {
        // ...
    }
}
```

We provide a number of starting points for common value types, like `CraftCms\Cms\Condition\BaseTextConditionRule`, `BaseDateRangeConditionRule`, or `BaseElementSelectConditionRule`.
Each comes with a default set of appropriate operators that are exposed in the rule’s UI, like “starts with,” “contains,” or “between.”

## Actions

…

### Index/Bulk Actions

&rarr; Actions for element index pages that can operate on one or more elements of this type.

### Targeted Actions

&rarr; Adding items to action <Icon kind="ellipses" /> menus.
