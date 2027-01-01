---
related:
  - uri: range.md
    label: Range fields
  - uri: money.md
    label: Money fields
---


# Number Fields

Number fields give you a [number input](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input/number) that accepts a numeric value with specific bounds and granularity.

<!-- more -->

![Screenshot of a number field interface in the Craft control panel](../../images/fields-number-ui.png)

## Settings

<BrowserShot
  url="https://my-craft-project.ddev.site/admin/settings/fields/new"
  :link="false"
  :max-height="500"
  caption="Adding a new number field via the control panel.">
  <img src="../../images/fields-number-settings.png" alt="Number field settings screen in the Craft control panel">
</BrowserShot>

Number fields have the following settings:

- **Min Value** — The lowest number that may be entered in the field
- **Max Value** — The highest number that may be entered in the field.
- **Step Size** — The permitted granularity, mapped to the [`step`](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input/number#step) attribute of the resulting input.
- **Decimal Points** — The maximum number of decimal points that may be entered in the field.
- **Size** — The input’s [`size` attribute](https://developer.mozilla.org/en-US/docs/Web/HTML/Element/input#size).
- **Default Value** — The default value that should be applied for new elements.
- **Prefix Text** — Text that should be displayed before the input.
- **Suffix Text** — Text that should be displayed after the input. Hidden while **Show Unit** is enabled.
- **Preview Format** — How field values will be formatted within element indexes.
- **Show Unit** — Whether authors should choose a unit along with the number. See [Units](#units).

### Units <Since ver="5.13.0" feature="Number field units" />

Enable **Show Unit** to store a unit with each number. Then choose a **Unit Type**, and which of its units authors can choose from:

| Unit Type | Units
| - | -
| Distance | `millimeter`, `centimeter`, `meter`, `kilometer`, `inch`, `foot`, `yard`, `mile`
| Duration | `millisecond`, `second`, `minute`, `hour`, `day`, `week`, `month`, `year`
| File Size | `byte`, `kilobyte`, `megabyte`, `gigabyte`, `terabyte`
| Weight | `milligram`, `gram`, `kilogram`, `ounce`, `pound`

All of the type’s units are selected by default. Drag them to change their order: the first one is selected for new values, and for values saved before the field showed a unit.

When more than one unit is selected, authors choose one from a menu beside the number. A single unit is shown after the input, in place of the suffix text.

Values can only be saved with one of the selected units, whether they come from the control panel, GraphQL, or a front-end form. When you deselect a unit, values that already have it keep it until someone chooses another unit.

Units are identified by their [CLDR](https://cldr.unicode.org/) names, which JavaScript’s [`Intl.NumberFormat`](https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Intl/NumberFormat/NumberFormat#unit) also accepts. Their labels and names are translated for each locale.

When GraphQL is enabled, the **GraphQL Mode** setting determines whether the field’s [GraphQL](#graphql) values include the unit. New fields default to **Full data**; existing fields default to **Number only**, so existing queries continue to work.

## Development

### Querying Elements with Number Fields

When [querying for elements](../../development/element-queries.md) that have a Number field, you can filter the results based on the Number field data using a query param named after your field’s handle.

Possible values include:

| Value | Fetches elements…
| - | -
| `100` | with a value of 100.
| `'>= 100'` | with a value of at least 100.
| `['and', '>= 100', '<= 1000']` | with a value between 100 and 1,000.

::: code
```twig
{# Fetch entries with a Number field set to at least 100 #}
{% set entries = craft.entries()
  .myFieldHandle('>= 100')
  .all() %}
```
```php
// Fetch entries with a Number field set to at least 100
$entries = \craft\elements\Entry::find()
    ->myFieldHandle('>= 100')
    ->all();
```
:::

### Working with Number Field Data

If you have an element with a number field in your template, you can access its value using using the field’s handle:

::: code
```twig
{% set value = entry.myFieldHandle %}
```
```php
$value = $entry->myFieldHandle;
```
:::

That will give you the number value for the field, or `null` if there is no value.

When the field [shows a unit](#units), you get a `NumberData` object instead, with the number and its unit:

::: code
```twig
{% if entry.myFieldHandle %}
  {# Output the number and unit, formatted for the current locale (e.g. `1,234.5 km`): #}
  {{ entry.myFieldHandle }}

  {# Output a fixed number of decimal places (e.g. `1,234.50 km`): #}
  {{ entry.myFieldHandle.format(2) }}

  {# The number: #}
  {{ entry.myFieldHandle.value }}

  {# The unit’s CLDR name (e.g. `kilometer`), short label (e.g. `km`), and name (e.g. `Kilometer`): #}
  {{ entry.myFieldHandle.unit }}
  {{ entry.myFieldHandle.unitLabel }}
  {{ entry.myFieldHandle.unitName }}
{% endif %}
```
```php
if ($entry->myFieldHandle) {
    echo $entry->myFieldHandle; // 1,234.5 km
    echo $entry->myFieldHandle->format(2); // 1,234.50 km
    echo $entry->myFieldHandle->value; // 1234.5
    echo $entry->myFieldHandle->unit; // kilometer
    echo $entry->myFieldHandle->getUnitLabel(); // km
    echo $entry->myFieldHandle->getUnitName(); // Kilometer
}
```
:::

Use `value` with the filters below, since they expect a number.

To format the number with proper thousands separators (e.g. `,`), use the [number](../twig/filters.md#number) filter:

::: code
```twig
{{ entry.myFieldHandle|number }}
```
```php
\Craft::$app->getFormatter()->asDecimal($entry->myFieldHandle);
```
:::

If the number will always be an integer, pass `decimals=0` to format the number without any decimals.

::: code
```twig
{{ entry.myFieldHandle|number(decimals=0) }}
```
```php
\Craft::$app->getFormatter()->asDecimal($entry->myFieldHandle, 0);
```
:::


### GraphQL

Number fields return their number. When the field [shows a unit](#units) and its **GraphQL Mode** is **Full data**, it returns an object instead, with `value`, `unit`, `unitLabel`, `unitName`, `unitType`, and `formatted` fields. `formatted` takes an optional `decimals` argument.

```gql
query Trails {
  entries(section: "trails") {
    title
    ... on trail_Entry {
      length {
        value
        unit
        formatted(decimals: 1)
      }
    }
  }
}
```

Mutations take a `NumberDataInput` object for these fields, with a `value` and a `unit`. Without a `unit`, the field’s first unit is used.

### Saving Number Fields

If you have an element form, such as an [entry form](kb:entry-form), that needs to contain a number field, you can use this template as a starting point:

```twig
{# Load the base field definition: #}
{% set field = craft.app.fields.getFieldByHandle('myFieldHandle') %}

{# Resolve a current or default value: #}
{% set value = entry is defined
  ? entry.myFieldHandle
  : field.defaultValue %}

{# Build the input: #}
<input
  type="number"
  name="fields[myFieldHandle]"
  min="{{ field.min }}"
  max="{{ field.max }}"
  step="{{ field.step }}"
  value="{{ value }}">
```

When the field [shows a unit](#units), post the number as `value` and the unit as `unit`:

```twig
<input
  type="number"
  name="fields[myFieldHandle][value]"
  min="{{ field.min }}"
  max="{{ field.max }}"
  step="{{ field.step }}"
  value="{{ value.value ?? value }}">

<select name="fields[myFieldHandle][unit]">
  {% for unit in field.units %}
    {{ tag('option', {
      value: unit,
      text: unit,
      selected: (value.unit ?? null) == unit,
    }) }}
  {% endfor %}
</select>
```
