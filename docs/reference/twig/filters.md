---
description: Fluidly manipulate and decorate values in your templates.
related:
  - uri: ../../development/templates.md
    label: Introduction to Templating
  - uri: ../../development/twig.md
    label: Using Twig in Craft
---

# Filters

The following [filters](https://twig.symfony.com/doc/3.x/templates.html#filters) are available to Twig templates in Craft.
They are grouped by the extension that provides them.

<!-- more -->

<See path="../../development/templates.md" />

## Array

&rarr; `CraftCms\Cms\Twig\Extensions\ArrayTwigExtension`

Filter | Description
------ | -----------
[column](#column) | Returns the values from a single property or key in an array. (Overrides Twig’s [native `column` filter](https://twig.symfony.com/doc/3.x/filters/column.html))
[contains](#contains) | Returns whether an array contains a nested item with a given key-value pair.
[diff](#diff) | Returns the difference between arrays.
[filter](#filter) | Filters the items in an array.
[firstWhere](#firstwhere) | Get the first item in an array that matches the provided predicate.
[flatten](#flatten) | Recursively flatten a multi-dimensional array into a single level.
[group](#group) | Groups items in an array.
[indexOf](#indexof) | Returns the index of a given value within an array, or the position of a passed-in string within another string.
[intersect](#intersect) | Returns the intersecting items of two arrays.
[map](#map) | Applies an arrow function to the items in an array. (Overrides Twig’s [default `map` filter](https://twig.symfony.com/doc/3.x/filters/map.html))
[merge](#merge) | Merges an array with another one.
[multisort](#multisort) | Sorts an array by one or more keys within its sub-arrays.
[push](#push) | Appends one or more items onto the end of an array.
[reduce](#reduce) | Iteratively reduces a sequence or mapping to a single value. (Overrides Twig’s [native `reduce` filter](https://twig.symfony.com/doc/3.x/filters/reduce.html))
[sort](#sort) | Sorts an array. (Overrides Twig’s [native `reduce` filter](https://twig.symfony.com/doc/3.x/filters/sort.html))
[unique](#unique) | Removes duplicate values from an array.
[unshift](#unshift) | Prepends one or more items to the beginning of an array.
[values](#values) | Returns all the values in an array, resetting its keys.
[where](#where) | Filters an array by key-value pairs.
[without](#without) | Returns an array without the specified element(s).
[withoutKey](#withoutkey) | Returns an array without the specified key.

Twig also includes the [native](#twig-native) `batch`, `first`, `join`, `keys`, `reverse`, `shuffle`, `slice`, and `last` filters.
The [`length`](#length) filter is part of the [core](#core) extension.

::: tip
[Collections](../../development/collections.md) provide another means of working fluidly with arrays.
:::

### `column`

Returns the values from a single property or key in the input array.

```twig
{% set entryIds = entries|column('id') %}
```

An arrow function can be passed instead, if the values that should be returned don’t exist as a property or key on the array elements.

```twig
{% set authorNames = entries|column(e => e.author.fullName) %}
```

This works similarly to Twig’s core [`column`](https://twig.symfony.com/doc/3.x/filters/column.html) filter, except that [Arr::pluck()](yii2:yii\helpers\BaseArrayHelper::getColumn()) is used rather than PHP’s [array_column()](https://secure.php.net/array_column) function.
It also prevents usage of dot-path notation to access nested properties of objects in the array, in [sandbox](../../configure.md#twig-sandbox) mode.

### `contains`

Returns whether the passed-in array contains any nested arrays/objects with a particular key/attribute set to a given value.

```twig
{% set works = entries()
  .section('artwork')
  .all() %}

{# See if any of the artwork has a mature rating #}
{% if works|contains('rating', 'm') %}
  <p class="mature">Some of this artwork is meant for mature viewers.</p>
{% endif %}
```

### `diff`

Returns the difference between arrays, using [array_diff()](https://www.php.net/manual/en/function.array-diff.php).

It will return a new array with any values that were in the initial array, which weren’t present in any of the
arrays passed into the filter.

```twig
{% set arr1 = ['foo', 'bar'] %}
{% set arr2 = ['bar', 'baz'] %}
{% set arr3 = arr1|diff(arr2) %}
{# Result: ['foo'] #}
```

### `filter`

Filters elements of an array.

If nothing is passed to it, any “empty” elements will be removed.

```twig
{% set array = ['foo', '', 'bar', '', 'baz'] %}
{% set filteredArray = array|filter %}
{# Result: ['foo', 'bar', 'baz'] #}
```

When an arrow function is passed, this works identically to Twig’s core [`filter`](https://twig.symfony.com/doc/3.x/filters/filter.html) filter.

```twig
{% set array = ['foo', 'bar', 'baz'] %}
{% set filteredArray = array|filter(v => v[0] == 'b') %}
{# Result: ['bar', 'baz'] #}
```

### `firstWhere`

Searches the incoming array for an item that matches the provided criteria.
The functionality is similar to the [collection](../../development/collections.md) method of the same name.

```twig
{% set mountains = [
  { name: 'Mount Hood', height: 11250, range: 'Cascade' },
  { name: 'Mount Jefferson', height: 10495, range: 'Cascade' },
  { name: 'South Sister', height: 10358, range: 'Cascade' },
  { name: 'North Sister', height: 10085, range: 'Cascade' },
  { name: 'Middle Sister', height: 10052, range: 'Cascade' },
  { name: 'Sacajawea Peak', height: 9843, range: 'Wallowa' },
  { name: 'Steens Mountain', height: 9738, range: null },
  { name: 'Aneroid Mountain', height: 9707, range: 'Wallowa' },
] %}

{% set notInRange = mountains | firstWhere('range', null) %}
{% set tallestUnder10kft = mountains | firstWhere(m => m.height < 10000) %}
{% set tallestSister = mountains | firstWhere(m => m.name contains 'Sister') %}
```

When using a closure, complex comparisons are possible by returning a boolean, which is implicitly checked for “truthiness.”
You can also compute a value in the closure for comparison against an explicitly-passed value.

#### Arguments

`key`
:   A key used to resolve a value from each item in the array, or a closure that returns a value for comparison (or the result of a comparison, if `value` is omitted).

    When using a string, you can target a nested key within each item using “dot notation,” like `author.name`. This is not possible in [sandbox mode](../../configure.md#twig-sandbox).

`value`
:   The fixed value to compare against. Defaults to `true`.

`strict`
:   Whether the comparison should be performed with strict typing. Defaults to `false`.

### `flatten`

Flattens an array into a single level, up to `depth` levels.

```twig
{% set songEmphasis = [
  ['A', 'B', 'C', 'D'],
  ['E', 'F', 'G'],
  ['H', 'I', 'J', 'K', ['L', 'M', 'N', 'O', 'P']],
  ['Q', 'R', 'S'],
  ['T', 'U', 'V'],
  [['W', 'X'], ['Y', 'Z']],
] %}

{% set alphabet = songEmphasis | flatten %}
{# ->  ['A', 'B', 'C', 'D', 'E', ...] #}
```

#### Arguments

:   `depth`
    How many levels to flatten. There is no limit, by default.

### `group`

Groups items in an array by the results of an arrow function.

```twig
{% set allEntries = entries().section('blog').all() %}
{% set allEntriesByYear = allEntries|group(e => e.postDate|date('Y')) %}

{% for year, entriesInYear in allEntriesByYear %}
  <h2>{{ year }}</h2>

  <ul>
    {% for entry in entriesInYear %}
      <li><a href="{{ entry.url }}">{{ entry.title }}</a></li>
    {% endfor %}
  </ul>
{% endfor %}
```

### `indexOf`

Returns the index of a passed-in value within an array, or the position of a passed-in string within another string. (Note that the returned position is 0-indexed.) If no position can be found, `-1` is returned instead.

```twig
{% set colors = ['red', 'green', 'blue'] %}
<p>Green is located at position {{ colors|indexOf('green') + 1 }}.</p>

{% set position = 'team'|indexOf('i') %}
{% if position != -1 %}
  <p>There <em>is</em> an “i” in “team”! It’s at position {{ position + 1 }}.</p>
{% endif %}
```

### `intersect`

Returns an array containing only the values that are also in a passed-in array.

```twig
{% set ownedIngredients = [
  'vodka',
  'gin',
  'triple sec',
  'tonic',
  'grapefruit juice'
] %}

{% set longIslandIcedTeaIngredients = [
  'vodka',
  'tequila',
  'rum',
  'gin',
  'triple sec',
  'sweet and sour mix',
  'Coke'
] %}

{% set ownedLongIslandIcedTeaIngredients =
  ownedIngredients|intersect(longIslandIcedTeaIngredients)
%}
```

### `map`

Twig’s [native](#twig-native) [`map` filter](https://twig.symfony.com/doc/3.x/filters/map.html), but wrapped in sandbox support to prevent abuse of arrow functions.


### `merge`

Merges the passed array with another one.

This has the same behavior as [Twig’s merge filter](https://twig.symfony.com/doc/3.x/filters/merge.html) which uses PHP’s [array_merge()](https://www.php.net/manual/en/function.array-merge.php) under the hood:

```twig
{% set values = [1, 2] %}
{% set values = values|merge(['Lucille', 'Buster']) %}
{# Result: [1, 2, 'Lucille', 'Buster'] #}
```

It also works on hashes, where merging occurs on the keys. A key that doesn’t already exist is added, and a key that does already exist only has its value overridden:

```twig
{% set items = { 'Buster': 'Bluth', 'Lindsay': 'Bluth' } %}
{% set items = items|merge({ 'Tobias': 'Fünke', 'Lindsay': 'Fünke' }) %}
{# Result: { 'Buster': 'Bluth', 'Tobias': 'Fünke', 'Lindsay': 'Fünke' } #}
```

::: tip
If you want to make sure specific values are defined by default in an array, like `'Lindsay': 'Bluth'` below, reverse the elements in the call:

```twig
{% set items = { 'Buster': 'Bluth', 'Lindsay': 'Bluth' } %}
{% set items = { 'Tobias': 'Fünke', 'Lindsay': 'Fünke' }|merge(items) %}
{# Result: { 'Tobias': 'Fünke', 'Lindsay': 'Bluth', 'Buster': 'Bluth' } #}
```
:::

Pass the `recursive` argument to merge nested arrays or hashes using `CraftCms\Cms\Support\Arr::merge()`.

Without `recursive`:

```twig
{% set items = {
  'rebellion': { 'Bespin': 'Calrissian', 'Hoth': 'Organa', 'Crait': 'Organa' },
  'empire': { 'Coruscant': 'Palpatine', 'Endor': 'Palpatine' }
} %}
{% set items = items|merge({
  'rebellion': { 'Endor': 'Solo/Organa' },
  'empire': { 'Bespin': 'Vader', 'Hoth': 'Veers' }
}) %}
{# Result: {
  'rebellion': { 'Endor': 'Solo/Organa' },
  'empire': { 'Bespin': 'Vader', 'Hoth': 'Veers' }
} #}
```

With `recursive`:

```twig{8}
{% set items = {
  'rebellion': { 'Bespin': 'Calrissian', 'Hoth': 'Organa', 'Crait': 'Organa' },
  'empire': { 'Coruscant': 'Palpatine', 'Endor': 'Palpatine' }
} %}
{% set items = items|merge({
  'rebellion': { 'Endor': 'Solo/Organa' },
  'empire': { 'Bespin': 'Vader', 'Hoth': 'Veers' }
}, true) %}
{# Result: {
  'rebellion': {
    'Bespin': 'Calrissian',
    'Hoth': 'Organa',
    'Crait': 'Organa',
    'Endor': 'Solo/Organa'
  },
  'empire': {
    'Coruscant': 'Palpatine',
    'Endor': 'Palpatine',
    'Bespin': 'Vader',
    'Hoth': 'Veers'
  }
} #}
```

### `multisort`

Sorts an array by one or more properties or keys within an array’s values.

To sort by a single property or key, pass its name as a string:

```twig
{% set entries = entries|multisort('title') %}
```

To sort by multiple properties or keys, pass them in as an array. For example, this will sort entries by their post date first, and then by their title:

```twig
{% set entries = entries|multisort(['postDate', 'title']) %}
```

An arrow function can be passed instead, if the values that should be sorted by don’t exist as a property or key on the array elements.

```twig
{% set entries = entries|multisort(e => e.author.fullName) %}
```

The values will be sorted in ascending order by default. You can switch to descending order with the `direction` param:

```twig
{% set entries = entries|multisort('title', direction=SORT_DESC) %}
```

You can also customize which sorting behavior is used, with the `sortFlag` param. For example, to sort items numerically, use `SORT_NUMERIC`:

```twig
{% set entries = entries|multisort('id', sortFlag=SORT_NUMERIC) %}
```

See PHP’s [sort()](https://www.php.net/manual/en/function.sort.php) documentation for the available sort flags.

When sorting by multiple properties or keys, you must set the `direction` and `sortFlag` params to arrays as well.

```twig
{% set entries = entries|multisort([
  'postDate',
  'title',
], sortFlag=[SORT_NATURAL, SORT_FLAG_CASE]) %}
```

### `push`

Appends one or more items onto the end of an array, and returns the new array.

```twig
{% set array1 = ['foo'] %}
{% set array2 = array1|push('bar', 'baz') %}
{# Result: ['foo', 'bar', 'baz'] #}
```

### `reduce`

Twig’s [native](#twig-native) [`reduce` filter](https://twig.symfony.com/doc/3.x/filters/reduce.html), but wrapped in sandbox support to prevent abuse of arrow functions.

### `sort`

Twig’s [native](#twig-native) [`sort` filter](https://twig.symfony.com/doc/3.x/filters/sort.html), but wrapped in sandbox support to prevent abuse of arrow functions.

### `unique`

Runs an array through [array_unique()](http://php.net/manual/en/function.array-unique.php).

```twig
{% set array = ['Larry', 'Darryl', 'Darryl'] %}
{{ array|unique }}
{# Result: ['Larry', 'Darryl'] #}
```

### `unshift`

Prepends one or more items to the beginning of an array, and returns the new array.

```twig
{% set array1 = ['foo'] %}
{% set array2 = array1|unshift('bar', 'baz') %}
{# Result: ['bar', 'baz', 'foo'] #}
```

### `values`

Returns an array of all the values in a given array, but without any custom keys.

```twig
{% set arr1 = {foo: 'Foo', bar: 'Bar'} %}
{% set arr2 = arr1|values %}
{# arr2 = ['Foo', 'Bar'] #}
```

### `where`

Runs an array through the corresponding [Collection](../../development/collections.md) method.

```twig
{% set array = { 'foo': 'bar', 'bar': 'baz', 'bat': 'bar' } %}
{{ array|where(v => v == 'bar') }}
{# Result: { 'foo': 'bar', 'bat': 'bar' } #}
```

You may pass the same arguments as the [`firstWhere` filter](#firstwhere), plus `keepKeys = false` to return only the values.

### `without`

Returns an array without the specified item(s).

```twig
{% set entries = entries().section('articles').limit(3).all() %}
{% set firstEntry = entries|first %}
{% set remainingEntries = entries|without(firstEntry) %}
```

### `withoutKey`

Returns an array without one or more specified keys.

The key can be a single key as a string:

```twig
{% set array = {
  foo: 'foo',
  bar: 'bar',
  baz: 'baz'
} %}
{% set filtered = array|withoutKey('baz') %}
{# Result: { 'foo': 'foo', 'bar: 'bar' } #}
```

You can also pass multiple keys in an array:

```twig
{% set array = {
  foo: 'foo',
  bar: 'bar',
  baz: 'baz'
} %}
{% set filtered = array|withoutKey(['bar', 'baz']) %}
{# Result: { 'foo': 'foo' } #}
```

## Core

&rarr; `CraftCms\Cms\Twig\Extensions\CoreTwigExtension`

Filter | Description
------ | -----------
[address](#address) | Formats an address.
[base64_decode](#base64-decode) | Decodes a base64 string.
[base64_encode](#base64-encode) | Encodes a string as base64.
[boolean](#boolean) | Coerces the passed value to a boolean.
[currency](#currency) | Formats a number as currency.
[default](#default) | Returns the value or a default value if empty. (Overrides Twig’s [native `default` filter](https://twig.symfony.com/doc/3.x/filters/default.html))
[filesize](#filesize) | Formats a number of bytes into something else.
[float](#float) | Coerces the passed value to a float.
[integer](#integer) | Coerces the passed value to an integer.
[json_decode](#json_decode) | JSON-decodes a value.
[json_encode](#json_encode) | JSON-encodes a value.
[length](#length) | Returns the length of a string or array, or the count of a query. (Overrides Twig’s [native `length` filter](https://twig.symfony.com/doc/3.x/filters/length.html))
[literal](#literal) | Escapes an untrusted string for use with element query params.
[money](#money) | Outputs a value from a Money object.
[number](#number) | Formats a number.
[percentage](#percentage) | Formats a percentage.
[string](#string) | Coerces the passed value to a string.
[translate](#translate-or-t) | Translates a message.

### `address`

Applies formatting to an [Address](../element-types/addresses.md#address-formatter).

```twig
{% set myAddress = currentUser.getAddresses()|first %}
{{ myAddress|address }}
{# Output:
  <p translate="no">
  <span class="address-line1">1234 Balboa Towers Circle</span><br>
  <span class="locality">Los Angeles</span>, <span class="administrative-area">CA</span> <span class="postal-code">92662</span><br>
  <span class="country">United States</span>
  </p>
#}
```

This calls `CraftCms\Cms\Address\Addresses::formatAddress()`, so you can optionally provide an array of `options` and even [your own `formatter`](../element-types/addresses.md#customizing-the-formatter).

### `base64_decode`

Decodes a base64-encoded string. The encoded value can come from anywhere, as base64 is widely supported and its input and output is consistent across implementations.

```twig
{{ 'Q3JhZnQgQ01T' | base64_decode }}
{# -> Craft CMS #}
```

::: tip
JavaScript uses the [`btoa()`](https://developer.mozilla.org/en-US/docs/Web/API/btoa) function to encode values as base64, and [`atob()`](https://developer.mozilla.org/en-US/docs/Web/API/atob) to decode them.
:::

### `base64_encode`

Encodes a value as base64. Base64 can be useful for making unpredictable strings or data URL-safe.

```twig
{{ 'Craft CMS' | base64_encode }}
{# -> Q3JhZnQgQ01T #}
```

If you intend to use the value in a style sheet or URI, consider the [`dataUrl()` function](functions.md#dataurl), instead.

::: danger
Encoding is _not_ the same as encryption! The result may appear random, but is completely reversible. Read more about the principles and applications of [base64](https://en.wikipedia.org/wiki/Base64) if you are unsure whether it is appropriate!
:::

### `boolean`

Coerces the passed value to a boolean using PHP’s [`boolval()`](https://www.php.net/manual/en/function.boolval.php) function. Useful when dealing with stronger typing in PHP 8 and Twig 3.x.


### `currency`

Formats a number with a given currency according to the user’s preferred language.

```twig
{{ 1000000|currency('USD') }}
{# Output: $1,000,000.00 #}
```

You can pass `stripZeros=true` to remove any fraction digits if the value to be formatted has no minor value (e.g. cents):

```twig
{{ 1000000|currency('USD', stripZeros=true) }}
{# Output: $1,000,000 #}
```

If the passed-in value isn’t a valid number it will be returned verbatim:

```twig
{{ 'oh hai'|currency('USD') }}
{# Output: oh hai #}
```

::: warning
[Money](../field-types/money.md) field values should be formatted with the [`money`](#money) filter.
:::

### `default`

Twig’s [native](#twig-native) [`default` filter](https://twig.symfony.com/doc/3.x/filters/default.html), but guarded against `IteratorAggregate` objects that appear “empty” to Twig’s implementation.

### `filesize`

Formats a number of bytes into something nicer.

```twig
{{ asset.size }}
{# Output: 1944685 #}
{{ asset.size|filesize }}
{# Output: 1.945 MB #}
```

If the passed-in value isn’t a valid number it will be returned verbatim:

```twig
{{ 'oh hai'|filesize }}
{# Output: oh hai #}
```

### `float`

Coerces the passed value to a float using PHP’s [`floatval()`](https://www.php.net/manual/en/function.floatval.php) function. Useful when dealing with stronger typing in PHP 8 and Twig 3.x.

### `integer`

Coerces the passed value to a integer using PHP’s [`intval()`](https://www.php.net/manual/en/function.intval.php) function. Useful when dealing with stronger typing in PHP 8 and Twig 3.x.


### `json_encode`

Returns the JSON representation of a value.

This works similarly to Twig’s core [`json_encode`](https://twig.symfony.com/doc/3.x/filters/json_encode.html) filter, except that the `options` argument will default to `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_QUOT` if the response content type is either `text/html` or `application/xhtml+xml`.

### `json_decode`

JSON-decodes a string into an array  by passing it through <yii2:yii\helpers\Json::decode()>.

```twig
{% set arr = '[1, 2, 3]'|json_decode %}
```

### `length`

Returns the length of a string or array, or a query’s result [count](../../development/element-queries.md#count).

If used on anything besides a query, Twig’s built-in [length](https://twig.symfony.com/doc/3.x/filters/length.html) filter logic will be used.

### `literal`

Runs a string through `CraftCms\Cms\Support\Query::escapeParam()` to escape commas, asterisks, and leading operators (such as `not`, `and`, and `or`) so they’re not treated as special characters in query params.

```twig
{% set titleParam = Request.query('title') %}
{% set entry = entries()
  .title(titleParam|literal)
  .one() %}
```

### `money`

Outputs a value from a Money object.

```twig
{{ myMoneyField|money }}
{# Output: $123.00 #}
```

An optional **formatLocale** argument can be provided if you don’t want to use the default formatter’s locale:

```twig
{{ myMoneyField|money('de') }}
{# Output: 123,00 $ #}
```

### `number`

Formats a number according to the user’s preferred language.

For example, comma group symbols are added by default in English:

```twig
{{ 1000000|number }}
{# Output: 1,000,000 #}
```

The value is passed to `CraftCms\Cms\Translation\Formatter::asDecimal()`, with four optional arguments:

- **decimals** – number of digits that should appear after the decimal point (defaults to `null`)
- **options** – key-value array of [number formatter options](https://www.php.net/manual/en/class.numberformatter.php#intl.numberformatter-constants.unumberformatattribute) (ignored if PHP intl extension is not installed)
- **textOptions** – This argument has no effect and has been deprecated.
- **locale** – the locale the number should be formatted for (defaults to the current application locale)

```twig
{{ 1000000|number(2) }}
{# Output: 1,000,000.00 #}

{{ 1000000|number(null, { (constant('NumberFormatter::GROUPING_SIZE')): 4 }) }}
{# Output: 100,0000 #}

{{ (-5)|number(null, {}, { (constant('NumberFormatter::NEGATIVE_PREFIX')): '☹' }) }}
{# Output: ☹5 #}
```

If the passed-in value isn’t a valid number it will be returned verbatim:

```twig
{{ 'oh hai'|number }}
{# Output: oh hai #}
```

### `percentage`

Formats a percentage according to the user’s preferred language.

```twig
{{ 0.85|percentage }}
{# Output: 85% #}
```

If the passed-in value isn’t a valid number it will be returned verbatim:

```twig
{{ 'oh hai'|percentage }}
{# Output: oh hai #}
```

### `string`

Coerces the passed value to a string using PHP’s [`strval()`](https://www.php.net/manual/en/function.strval.php) function. Useful when dealing with stronger typing in PHP 8 and Twig 3.x.

### `translate` or `t`

Translates a message with the global `t()` helper.

```twig
{{ 'Hello world'|t('myCategory') }}
```

If no category is specified, it will default to `site`.

```twig
{{ 'Hello world'|t }}
```

::: tip
See [Static Message Translations](../../system/sites.md#static-message-translations) for a full explanation on how this works.
:::

## Date

&rarr; `CraftCms\Cms\Twig\Extensions\DateTwigExtension`

Filter | Description
------ | -----------
[atom](#atom) | Converts a date to an ISO-8601 timestamp.
[date](#date) | Formats a date. (Overrides Twig’s [native `date` filter](https://twig.symfony.com/doc/3.x/filters/date.html))
[datetime](#datetime) | Formats a date with its time.
[duration](#duration) | Builds a human-readable duration expression.
[httpdate](#httpdate) | Converts a date to the HTTP format.
[rss](#rss) | Converts a date to RSS date format.
[time](#time) | Formats a time.
[timestamp](#timestamp) | Formats a human-readable timestamp.

Twig also includes the [native](#twig-native) `date_modify` filter.

### `atom`

Converts a date to an ISO-8601 timestamp (e.g. `2038-01-19T03:14:07+00:00`), which should be used for Atom feeds, among other things.

```twig
{{ entry.postDate|atom }}
```

Pass `false` to prevent the date from being converted to the system’s timezone:

```twig
{{ entry.customDateFieldWithTimezone|atom(false) }}
```

### `date`

Formats a timestamp or [DateTime](http://php.net/manual/en/class.datetime.php) object.

```twig
{{ entry.postDate|date }}
{# Output: Jan 19, 2038 #}
```

#### Arguments

`format`

:   You can customize how the date is presented by passing a [custom date format](https://www.php.net/manual/en/datetime.format.php), just like Twig’s core [`date`](https://twig.symfony.com/doc/3.x/filters/date.html) filter:

    ```twig
    {{ now|date('n/d/Y') }}
    {# Output: 1/19/2038 #}
    ```

    Craft also provides some special format keywords that will output locale-specific date formats:

    | Format               | Example                   |
    | -------------------- | ------------------------- |
    | `short`              | 1/19/2038                 |
    | `medium` _(default)_ | Jan 19, 2038              |
    | `long`               | January 19, 2038          |
    | `full`               | Tuesday, January 19, 2038 |

    ```twig
    {{ entry.postDate|date('short') }}
    {# Output: 1/19/2038 #}
    ```

`locale`

:   The current application locale will be used by default. If you want to format the date for a different locale, use the `locale` argument:

    ```twig
    {{ entry.postDate|date('short', locale='en-GB') }}
    {# Output: 19/1/2038 #}
    ```

`timezone`

:   You can customize the timezone the time is output in, using the `timezone` param:

    ```twig
    {{ entry.postDate|date('Y-m-d H:i', timezone='UTC') }}
    {# Output: 2038-01-19 03:14 #}
    ```

    Pass `false` to prevent the date from being converted to the system’s timezone:

    ```twig
    {{ entry.customDateFieldWithTimezone|date('Y-m-d H:i', timezone=false) }}
    {# Output: 2038-01-18 19:14 #}
    ```

::: tip
Applying the filter to a `null` value uses the current date. If this is the desired behavior, consider explicitly passing the [`now` variable](global-variables.md#now): `now|date`.
:::

### `datetime`

Formats a timestamp or [DateTime](http://php.net/manual/en/class.datetime.php) object, including the time of day.

```twig
{{ entry.postDate|datetime }}
{# Output: Jan 19, 2038, 5:00:00 PM #}
```

#### Arguments

`format`
:   Craft provides some special format keywords that will output locale-specific date and time formats:

    ```twig
    {{ entry.postDate|datetime('short') }}
    {# Output: 1/19/2038, 5:00 PM #}
    ```

    Possible `format` values (in addition to any valid [PHP date format](https://www.php.net/manual/en/datetime.format.php)) are:

    | Format               | Example                                     |
    | -------------------- | ------------------------------------------- |
    | `short`              | 1/19/2038, 3:14 AM                          |
    | `medium` _(default)_ | Jan 19, 2038, 3:14:07 AM                    |
    | `long`               | January 19, 2038 at 3:14:07 AM UTC          |
    | `full`               | Tuesday, January 19, 2038 at 3:14:07 AM UTC |

`locale`

:   The current application locale will be used by default. If you want to format the date and time for a different locale, use the `locale` argument:

    ```twig
    {{ entry.postDate|datetime('short', locale='en-GB') }}
    {# Output: 19/01/2038, 3:14 #}
    ```

`timezone`

:   You can customize the timezone the time is output in, using the `timezone` param:

    ```twig
    {{ entry.postDate|datetime('short', timezone='UTC') }}
    {# Output: 1/19/2038, 3:14 AM #}
    ```

    Pass `false` to prevent the date from being converted to the system’s timezone:

    ```twig
    {{ entry.customDateFieldWithTimezone|date('short', timezone=false) }}
    {# Output: 1/18/2038, 7:14 PM #}
    ```

`withTimeZone`

:   Include the time zone in the rendered date using the `withTimeZone` param:

    ```twig
    {{ entry.postDate|datetime('short', timezone='UTC', withTimeZone=true) }}
    {# Output: 1/19/2038, 3:14 AM UTC #}
    ```

::: tip
Applying the filter to a `null` value uses the current date. If this is the desired behavior, consider explicitly passing the [`now` variable](global-variables.md#now): `now|date`.
:::

### `duration`

Runs a [DateInterval](http://php.net/manual/en/class.dateinterval.php) object or integer (number of seconds) through `CraftCms\Cms\Support\DateTimeHelper::humanDuration()` to output human-friendly duration text.

```twig
<p>Posted {{ entry.postDate.diff(now)|duration(false) }} ago.</p>
```

### `httpdate`

Converts a date to the HTTP format, used by [RFC 7231](https://tools.ietf.org/html/rfc7231#section-7.1.1.1)-compliant HTTP headers like `Expires`.

```twig
{% header "Expires: " ~ expiry|httpdate %}
{# Output: Expires: Thu, 08 Apr 2021 13:00:00 GMT #}
```

#### Arguments

`timezone`
:   You can use the `timezone` param to specify the date’s timezone for conversion to GMT:

    ```twig
    {% header 'Expires: ' ~ expiry|httpdate('CET') %}
    {# Result: Expires: Thu, 08 Apr 2021 21:00:00 GMT #}
    ```

    Pass `false` to use the date’s existing timezone as the basis (prior to conversion to GMT).


### `rss`

Outputs a date in the format required for RSS feeds (`D, d M Y H:i:s O`).

```twig
{{ entry.postDate|rss }}
{# Expires: Wed, 31 May 2023 12:23:09 -0700 #}
```

#### Arguments

`timezone`

:   You can use the `timezone` param to specify the date’s timezone for conversion to GMT:

    ```twig
    {% header 'Expires: ' ~ expiry|httpdate('CET') %}
    {# Expires: Thu, 08 Apr 2021 21:00:00 +0000 #}
    ```

    Pass `false` to use the date’s existing timezone as the basis (prior to conversion to GMT).

### `time`

Outputs the time of day for a timestamp or [DateTime](http://php.net/manual/en/class.datetime.php) object.

```twig
{{ entry.postDate|time }}
{# Output: 3:14:07 AM #}
```

Craft provides some special format keywords that will output locale-specific time formats:

```twig
{{ entry.postDate|time('short') }}
{# Output: 3:14 AM #}
```

Possible `format` values are:

| Format               | Example        |
| -------------------- |----------------|
| `short`              | 3:14 AM        |
| `medium` _(default)_ | 3:14:07 AM     |
| `long`               | 3:14:07 AM UTC |

The current application locale will be used by default. If you want to format the date and time for a different locale, use the `locale` argument:

```twig
{{ entry.postDate|time('short', locale='en-GB') }}
{# Output: 17:00 #}
```

You can customize the timezone the time is output in, using the `timezone` param:

```twig
{{ entry.postDate|time('short', timezone='UTC') }}
{# Output: 12:00 AM #}
```

The timezone can be included in the rendered time by passing a `withTimeZone` param:

```twig
{{ entry.postDate|time('short', timezone='UTC', withTimeZone=true) }}
{# Output: 12:00 AM UTC #}
```

### `timestamp`

Outputs a date with `CraftCms\Cms\Translation\Formatter::asTimestamp()`, using plain-language relative terms when possible.
Dates with the same day return only the time, using the provided `format` (or `today` if the passed value only included date information); dates from the previous 24-hour window return `yesterday`; dates within the last week return the day’s name (like `Wednesday`).
Anything longer ago than that is handed off to `CraftCms\Cms\Translation\Formatter::asDate()` using the provided `format`.

```twig
{{ now|timestamp }}
{# Output: 16:25 #}

{{ now|date_modify('-1 day')|timestamp }}
{# Output: Yesterday #}

{{ now|date_modify('-4 days')|timestamp }}
{# Output: Friday #}

{{ now|date_modify('-2 months')|timestamp(withPreposition=true) }}
{# Output: 'on March 29, 2023' #}
```

#### Arguments

`format`
:   Any date formatting string, or a special value compatible with `CraftCms\Cms\Translation\Formatter::asTimestamp()`.
    The default format depends on the current [system locale](../../system/sites.md#language).

`withPreposition`

:   Pass `true` to include `at` or `on` prepositions when outputting the timestamp (when appropriate). These values are localized based on the current site’s language. Defaults to `false`.

## HTML

&rarr; `CraftCms\Cms\Twig\Extensions\HtmlTwigExtension`

Filter | Description
------ | -----------
[append](#append) | Appends HTML to the end of another element.
[attr](#attr) | Modifies an HTML tag’s attributes.
[explodeClass](#explodeclass) | Converts a `class` attribute value into an array of class names.
[explodeStyle](#explodestyle) | Converts a `style` attribute value into an array of property name/value pairs.
[id](#id) | Normalizes an element ID into only alphanumeric characters, underscores, and dashes.
[markdown](#markdown-or-md) or [md](#markdown-or-md) | Processes a string as Markdown.
[markdownUrl](#markdownurl) | Returns the Markdown version of a page’s URL.
[namespace](#namespace-or-ns) or [ns](#namespace-or-ns) | Namespaces input names and other HTML attributes, as well as CSS selectors.
[namespaceAttributes](#namespaceattributes) | Namespaces `id` and other HTML attributes, as well as CSS selectors.
[namespaceInputId](#namespaceinputid) | Namespaces an element ID.
[namespaceInputName](#namespaceinputname) | Namespaces an input name.
[parseAttr](#parseAttr) | Parses an HTML tag to find its attributes.
[parseRefs](#parserefs) | Parses a string for reference tags.
[prepend](#prepend) | Prepends HTML to the beginning of another element.
[removeClass](#removeclass) | Removes a class (or classes) from the given HTML tag.
[sanitize](#sanitize) | Sanitizes an HTML string using a predefined ruleset.

### `append`

Appends HTML to the end of another element.

```twig
{{ '<div><p>Lorem</p></div>'|append('<p>Ipsum</p>') }}
{# Output: <div><p>Lorem</p><p>Ipsum</p></div> #}
```

If you only want to append a new element if one of the same type doesn’t already exist, pass `'keep'` as a second argument.

```twig
{{ '<div><p>Lorem</p></div>'|append('<p>Ipsum</p>', 'keep') }}
{# Output: <div><p>Lorem</p></div> #}
```

If you want to replace an existing element of the same type, pass `'replace'` as a second argument.

```twig
{{ '<div><p>Lorem</p></div>'|append('<p>Ipsum</p>', 'replace') }}
{# Output: <div><p>Ipsum</p></div> #}
```

### `attr`

Modifies an HTML tag’s attributes, using the same attribute definitions supported by using <yii2:yii\helpers\BaseHtml::renderTagAttributes()>.

```twig
{% set tag = '<div>' %}
{{ tag|attr({
  class: 'foo'
}) }}
{# Output: <div class="foo"> #}
```

Only the first tag will be modified, and any HTML comments or doctype declarations before it will be ignored.

```twig
{% set svg %}
  <?xml version="1.0" encoding="utf-8"?>
  <svg>...</svg>
{% endset %}
{{ svg|attr({
  class: 'icon'
}) }}
{# Output:
  <?xml version="1.0" encoding="utf-8"?>
  <svg class="icon">...</svg> #}
```

Attributes can be removed by setting them to `false`.

```twig
{% set tag = '<input type="text" disabled>' %}
{{ tag|attr({
    disabled: false
}) }}
{# Output: <input type="text"> #}
```

`class` and `style` attributes will be combined with the element’s existing attributes, if set.

```twig
{% set tag = '<div class="foo" style="color: black;">' %}
{{ tag|attr({
  class: 'bar',
  style: {background: 'red'}
}) }}
{# Output: <div class="foo bar" style="color: black; background: red;"> #}
```

All other attributes will replace the existing attribute values.

```twig
{% set tag = '<input type="text">' %}
{{ tag|attr({
  type: 'email'
}) }}
{# Output: <input type="email"> #}
```

If you want to completely replace a `class` or `style` attribute, remove it first, then set the new value:

```twig
{% set tag = '<div class="foo">' %}
{{ tag|attr({class: false})|attr({class: 'bar'}) }}
{# Output: <div class="bar"> #}
```

::: tip
Attribute values are HTML-encoded automatically:
```twig
{% set tag = '<input type="text">' %}
{{ tag|attr({
  type: 'submit',
  value: 'Register & Subscribe →'
}) }}
{# Output: <input type="submit" value="Register &amp; Subscribe →"> #}
```
:::

### `explodeClass`

Converts a `class` attribute value into an array of class names.

If an array is passed in, it will be returned as-is.

```twig
{% set classNames = 'foo bar baz'|explodeClass %}
{# Result: ['foo', 'bar', 'baz'] #}
```

### `explodeStyle`

Converts a `style` attribute value into an array of property name/value pairs.

If an array is passed in, it will be returned as-is.

```twig
{% set styles = 'font-weight: bold; color: red;'|explodeStyle %}
{# Result: {'font-weight': 'bold', 'color': 'red'} #}
```

### `id`

Formats a string into something that will work well as an HTML input `id`, using `CraftCms\Cms\Support\Html::id()`.

```twig
{% set name = 'input[name]' %}
<input type="text" name="{{ name }}" id="{{ name|id }}">
```

### `markdown` or `md`

Processes a string with [Markdown](https://daringfireball.net/projects/markdown/).

```twig
{% set content %}
# Everything You Need to Know About Computer Keyboards

The only *real* computer keyboard ever made was famously
the [Apple Extended Keyboard II] [1].

    [1]: https://www.flickr.com/photos/gruber/sets/72157604797968156/
{% endset %}

{{ content|markdown }}
```

This filter supports two arguments:
- `flavor` — Choose the “flavor” of Markdown the parser will use. Must be one of:
  - `'original'` (Default)
  - `'gfm'`([GitHub-Flavored Markdown](https://docs.github.com/en/get-started/writing-on-github/getting-started-with-writing-and-formatting-on-github/basic-writing-and-formatting-syntax))
  - `'gfm-comment'` (GitHub-Flavored Markdown with newlines converted to `<br>`s)
  - `'extra'` ([Markdown Extra](https://michelf.ca/projects/php-markdown/extra/))
  - `'pre-escape'` (Same as `'original'` but forces the `encode` argument to `true`)
- `inlineOnly` — Determines whether to only parse inline elements, omitting any `<p>` tags (defaults to `false`)
- `encode` — Equivalent to pre-processing the input string with Twig’s [`escape` or `e` filter](https://twig.symfony.com/doc/3.x/filters/escape.html), i.e: `{{ content|e|md }}`. _Only the `original` and `pre-escape` flavors are allowed when encoding is enabled._

::: danger
**Do not output user-submitted content with this filter.** The resulting markup is “trusted” by the Twig environment (as though it were output with the `|raw` filter), and can result in [XSS vulnerabilities](https://owasp.org/www-community/attacks/xss/).

To protect your site or app, first pass the text through the [`escape` or `e` filter](https://twig.symfony.com/doc/3.x/filters/escape.html), or set the `escape` argument to `true`.
:::

### `markdownUrl`

Returns the URL that serves a page as [Markdown](../../development/markdown-responses.md), with `.md` appended to its path. A site’s base URL gets `index.md` instead.

```twig
{{ entry.url|markdownUrl }}
{# Output: https://example.com/blog/my-post.md #}
```

The filter returns `null` when Markdown responses or their `.md` URLs are turned off.

### `namespace` or `ns`

The `|namespace` filter can be used to namespace input names and other HTML attributes, as well as CSS selectors.

For example, this:

```twig
{% set html %}
<style>
  .text { font-size: larger; }
  #title { font-weight: bold; }
</style>
<input class="text" id="title" name="title" type="text">
{% endset %}
{{ html|namespace('foo') }}
```

would become this:

```html
<style>
  .text { font-size: larger; }
  #foo-title { font-weight: bold; }
</style>
<input class="text" id="foo-title" name="foo[title]" type="text">
```

Notice how the `#title` CSS selector became `#foo-title`, the `id` attribute changed from `title` to `foo-title`, and the `name` attribute changed from `title` to `foo[title]`.

If you want class names to get namespaced as well, pass `withClasses=true`. That will affect both class CSS selectors and `class` attributes:

```twig
{{ html|namespace('foo', withClasses=true) }}
```

That would result in:

```html{2,5}
<style>
  .foo-text { font-size: larger; }
  #foo-title { font-weight: bold; }
</style>
<input class="foo-text" id="foo-title" name="foo[title]" type="text">
```

### `namespaceAttributes`

The `|namespaceAttributes` filter can be used to namespace `id` and other HTML attributes, as well as CSS selectors.

It’s identical to the [namespace](#namespace) filter, except that inputs’ `name` attributes won’t be modified.

For example, this:

```twig
{% set html %}
<style>
  .text { font-size: larger; }
  #title { font-weight: bold; }
</style>
<input class="text" id="title" name="title" type="text">
{% endset %}
{{ html|namespaceAttributes('foo') }}
```

would become this:

```html
<style>
  .text { font-size: larger; }
  #foo-title { font-weight: bold; }
</style>
<input class="text" id="foo-title" name="title" type="text">
```

Notice how the `#title` CSS selector became `#foo-title`, the `id` attribute changed from `title` to `foo-title`, but the `name` attribute wasn’t changed.

If you want class names to get namespaced as well, pass `withClasses=true`. That will affect both class CSS selectors and `class` attributes:

```twig
{{ html|namespaceAttributes('foo', withClasses=true) }}
```

That would result in:

```html{2,5}
<style>
  .foo-text { font-size: larger; }
  #foo-title { font-weight: bold; }
</style>
<input class="foo-text" id="foo-title" name="title" type="text">
```

### `namespaceInputId`

Namepaces an element ID.

For example, this:

```twig
{{ 'bar'|namespaceInputId('foo') }}
```

would output:

```html
foo-bar
```

::: tip
If this is used within a [namespace](tags.md#namespace) tag, the namespace applied by the tag will be used by default.
:::

### `namespaceInputName`

Namepaces an input name.

For example, this:

```twig
{{ 'bar'|namespaceInputName('foo') }}
```

would output:

```html
foo[bar]
```

::: tip
If this is used within a [namespace](tags.md#namespace) tag, the namespace applied by the tag will be used by default.
:::

### `parseAttr`

Parses an HTML tag to find its attributes.

```twig
{% set content %}
  <a class="text-xl pt-0" href="/foo.pdf" download>Save File</p>
{% endset %}

{{ content|parseAttr }}
{# Result: ["class" => ["text-xl", "pt-0"], "href" => "/foo.pdf", "download" => true] #}
```

### `parseRefs`

Parses a string for [reference tags](../../system/reference-tags.md).

```twig
{% set content %}
  {entry:blog/hello-world:link} was my first blog post. Pretty geeky, huh?
{% endset %}

{{ content|parseRefs|raw }}
```

### `prepend`

Prepends HTML to the beginning of another element.

```twig
{{ '<div><p>Ipsum</p></div>'|prepend('<p>Lorem</p>') }}
{# Output: <div><p>Lorem</p><p>Ipsum</p></div> #}
```

If you only want to append a new element if one of the same type doesn’t already exist, pass `'keep'` as a second argument.

```twig
{{ '<div><p>Ipsum</p></div>'|prepend('<p>Lorem</p>', 'keep') }}
{# Output: <div><p>Ipsum</p></div> #}
```

If you want to replace an existing element of the same type, pass `'replace'` as a second argument.

```twig
{{ '<div><p>Ipsum</p></div>'|prepend('<p>Lorem</p>', 'replace') }}
{# Output: <div><p>Lorem</p></div> #}
```

### `removeClass`

Removes a class (or classes) from the given HTML tag.

```twig
{% set markup = '<p class="apple orange banana">A classy bit of text.</p>' %}
{{ markup|removeClass('orange') }}
{# Result: <p class="apple banana">A classy bit of text.</p> #}
```

```twig
{% set markup = '<p class="apple orange banana">A classy bit of text.</p>' %}
{{ markup|removeClass(['orange', 'banana']) }}
{# Result: <p class="apple">A classy bit of text.</p> #}
```

### `sanitize`

<Todo notes="HTMLPurifier replacement fallout!" />

## Text

&rarr; `CraftCms\Cms\Twig\Extensions\TextTwigExtension`

Filter | Description
------ | -----------
[ascii](#ascii) | Converts a string to ASCII characters.
[camel](#camel) | Formats a string into camelCase.
[capitalize](#capitalize) | Capitalizes the first character of a string.
[encenc](#encenc) | Encrypts and base64-encodes a string.
[hash](#hash) | Prefixes a string with a keyed-hash message authentication code (HMAC).
[kebab](#kebab) | Formats a string into “kebab-case”.
[lcfirst](#lcfirst) | Lowercases the first character of a string.
[lower](#lower) | Lowercases a string. (Overrides Twig’s [native `lower` filter](https://twig.symfony.com/doc/3.x/filters/lower.html))
[pascal](#pascal) | Formats a string into “PascalCase”.
[replace](#replace) | Replaces parts of a string with other things.
[snake](#snake) | Formats a string into “snake_case”.
[title](#title) | Formats a string into “Title Case”. (Overrides Twig’s [native `title` filter](https://twig.symfony.com/doc/3.x/filters/title.html))
[truncate](#truncate) | Truncates a string to a given length, while ensuring that it does not split words.
[upper](#upper) | Formats a string into “UPPER CASE”. (Overrides Twig’s [native `upper` filter](https://twig.symfony.com/doc/3.x/filters/upper.html))
[widont](#widont) | Inserts a non-breaking space between the last two words of a string.


### `ascii`

Converts a string to ASCII characters.

```twig
{{ 'über'|ascii }}
{# Output: uber #}
```

By default, the current site’s language will be used when choosing ASCII character mappings. You can override that by passing in a different locale ID.

```twig
{{ 'über'|ascii('de') }}
{# Output: ueber #}
```

### `camel`

Returns a string formatted in “camelCase”.

```twig
{{ 'foo bar'|camel }}
{# Output: fooBar #}
```

### `capitalize`

Uppercases the first character of a string, and lowercases the rest.

```twig
{{ 'hello WORLD'|capitalize }}
{# Output: Hello world #}
```

Casing follows the rules of the current application language. You can pass a different `language` <Since ver="5.12.0" feature="The language argument for case-changing filters" />:

```twig
{{ 'istanbul'|capitalize('tr') }}
{# Output: İstanbul #}
```

### `encenc`

Encrypts and base64-encodes a string.

```twig
{{ 'secure-string'|encenc }}
```


### `hash`

Encrypts the passed string.
The default behavior uses Laravel’s built-in encryption service.

This is primarily intended to pass data in plain view (i.e. via front-end forms) that must not be tampered with.

```twig
{{ hiddenInput('foo', 'secret value'|hash) }}
{# -> <input type="hidden" name="foo" value="eyJpdiI6IjVwWHh1d1hXdkE4UHBJMVg0ZHZ6emc9PSIsInZhbHVlIjoieXVTK2FuMmFMMWl6ODhKenh1VE9LVHM4VjVIbUhFVjJMcjRhSUowLzNlcz0iLCJtYWMiOiIzZmFjZWJkMGMwODYzOTc5NWFkOWE2NzhmMDRhNjE0YTdkMDdiNDg1MjgxNjUyNTA0MmMxMzQ0YWQ1ZWMzM2M5IiwidGFnIjoiIn0="> #}
```

In a plugin, you can validate the value via `Crypt::decrypt()`:

```php
$foo = Request::input('foo');
Crypt::decrypt($foo);

if ($foo !== false) {
    // $foo was not tampered with!
}
```

Craft adds the `getSigned()` method to Laravel’s request object, so the above can be simplified to:

```php
public function actionSubmitData(Request $request)
{
    $token = $request->getSigned('referralToken');

    if (! $token) {
      // ...
    }

    // $token is a decrypted, unserialized value.
}
```

A missing `referralToken` param is considered valid, so we check the return value before proceeding.
If a value _is_ present but fails to decrypt, the application throws an exception.

::: warning
Generating an HMAC uses your `APP_KEY`, by default.
If this setting changes between generating and validating a hash, it may fail!

You can rotate old keys into `APP_PREVIOUS_KEYS`, separated by commas, to ensure hashed data in-flight can still be decrypted.
:::

Attempting to validate a hash from a non-default algorithm will always fail.
Hashes from other algorithms can be checked by re-computing the them from your trusted data:

```twig
{% if Request.query('contentChecksum') != entry.myTextContentField|hash('md5') %}
  The content of this page has changed since the link was shared.
{% endif %}
```

#### Arguments

`algo` <Since ver="5.9.0" feature="Arbitrary data-hashing algorithms in Twig" />
:   The hashing algorithm to use.
    Check the output of the `hash_algos()` function on your system for a complete list of supported algorithms.

    ```twig
    {{ 'My string'|hash('sha256') }}
    {# -> 3f9a07d83c604dba400d13df4d34566b78338804f0b3181d4e02089fe4daa7b0 #}

    {{ 'My string'|hash('md5') }}
    {# -> a537d002d4b595d99b7a2a9db4dfa2ff #}
    ```


### `kebab`

Returns a string formatted in “kebab-case”.

::: tip
That’s a reference to [shish kebabs](https://en.wikipedia.org/wiki/Kebab#Shish) for those of you that don’t get the analogy.
:::

```twig
{{ 'foo bar?'|kebab }}
{# Output: foo-bar #}
```

### `lcfirst`

Lowercases the first character of a string.

```twig
{{ 'Foobar'|lcfirst }}
{# Output: foobar #}
```

### `lower`

Lowercases a string.

```twig
{{ 'Hello World'|lower }}
{# Output: hello world #}
```

Casing follows the rules of the current application language. You can pass a different `language` <Since ver="5.12.0" feature="The language argument for case-changing filters" />:

```twig
{{ 'IŞIK'|lower('tr') }}
{# Output: ışık #}
```

### `pascal`

Returns a string formatted in “PascalCase” (AKA “UpperCamelCase”).

```twig
{{ 'foo bar'|pascal }}
{# Output: FooBar #}
```

### `replace`

Match and replace parts of a string.

When a mapping array is passed, this works identically to Twig’s core [`replace`](https://twig.symfony.com/doc/3.x/filters/replace.html) filter:

```twig
{% set str = 'Hello, FIRST LAST' %}

{{ str|replace({
  FIRST: currentUser.firstName,
  LAST:  currentUser.lastName
}) }}
```

To replace one string at a time, pass the string you want to replace as the first argument, and the replacement as the second argument:

```twig
{% set str = 'Hello, NAME' %}

{{ str|replace('NAME', currentUser.name) }}
```

You can also use a regular expression to search for matches by starting and ending the replacement string’s value with forward slashes:

```twig
{{ tag.title|lower|replace('/[^\\w]+/', '-') }}
```

When passing an array, its keys can be regular expressions:

```twig
{{ tag.title|lower|replace({
  '/^the\\s/': '',
  '/[^\\w]+/': '-',
}) }}
```

To treat patterns as literal strings (when using positional arguments _or_ a map), pass `false` to the `regex` argument:

```twig{4}
{{ tag.title|lower|replace({
  '/you/i': 'y’all',
  '/-_-/': '(^_^)',
}, regex=false) }}
```

### `snake`

Returns a string formatted in “snake_case”.

```twig
{{ 'foo bar'|snake }}
{# Output: foo_bar #}
```

### `title`

Formats a string into “Title Case”, by uppercasing the first character of each word.

```twig
{{ 'the quick brown fox'|title }}
{# Output: The Quick Brown Fox #}
```

Casing follows the rules of the current application language. You can pass a different `language` <Since ver="5.12.0" feature="The language argument for case-changing filters" />:

```twig
{{ entry.title|title(currentSite.language) }}
```

### `truncate`

Truncates a string to a given length, while ensuring that it does not split words.

```twig
{{ 'Hello world'|truncate(10) }}
{# Output: Hello… #}
```

An ellipsis (`…`) will be appended to the string if it needs to be truncated, by default. You can customize what gets appended by passing a second argument. (Note that a longer appended string could result in more of the original string getting truncated.)

```twig
{{ 'Hello world'|truncate(10, '...') }}
{# Output: Hello... #}

{{ 'Hello world'|truncate(10, '') }}
{# Output: Hello #}
```

If the truncated string cuts down to less than a single word, that first word will be split by default.

```twig
{{ 'Hello world'|truncate(2) }}
{# Output: H… #}
```

If you’d prefer to have the entire word removed, set the `splitSingleWord` argument to `false`. 

```twig
{{ 'Hello world'|truncate(2, splitSingleWord=false) }}
{# Output: … #}
```

### `upper`

Formats a string into “UPPER CASE”.

```twig
{{ 'Hello World'|upper }}
{# Output: HELLO WORLD #}
```

Casing follows the rules of the current application language. You can pass a different `language` <Since ver="5.12.0" feature="The language argument for case-changing filters" />:

```twig
{{ 'istanbul'|upper('tr') }}
{# Output: İSTANBUL #}
```

### `widont`

Inserts a non-breaking space between the last two words of a string.

This can be useful to prevent typographic [widows and orphans](https://en.wikipedia.org/wiki/Widows_and_orphans).

```twig
{% set content %}
  Don’t leave any word stranded on its own line.
{% endset %}

{{ content|widont }}
{# Output: Don’t leave any word stranded on its own&nbsp;line. #}
```

## Twig Native

These filters ship with Twig 3.x, and are not overridden by Craft.

Filter | Description
------ | -----------
[abs](https://twig.symfony.com/doc/3.x/filters/abs.html) | Returns the absolute value of a number.
[batch](https://twig.symfony.com/doc/3.x/filters/batch.html) | Batches items in an array.
[convert_encoding](https://twig.symfony.com/doc/3.x/filters/convert_encoding.html) | Converts a string from one encoding to another.
[date_modify](https://twig.symfony.com/doc/3.x/filters/date_modify.html) | Modifies a date.
[escape](https://twig.symfony.com/doc/3.x/filters/escape.html) | Escapes a string.
[first](https://twig.symfony.com/doc/3.x/filters/first.html) | Returns the first character/item of a string/array.
[format](https://twig.symfony.com/doc/3.x/filters/format.html) | Formats a string by replacing placeholders.
[invoke](https://twig.symfony.com/doc/3.x/filters/invoke.html) | Calls a function, passing through any arguments.
[join](https://twig.symfony.com/doc/3.x/filters/join.html) | Concatenates multiple strings into one.
[keys](https://twig.symfony.com/doc/3.x/filters/keys.html) | Returns the keys of an array.
[last](https://twig.symfony.com/doc/3.x/filters/last.html) | Returns the last character/item of a string/array.
[nl2br](https://twig.symfony.com/doc/3.x/filters/nl2br.html) | Replaces newlines with `<br>` tags.
[number_format](https://twig.symfony.com/doc/3.x/filters/number_format.html) | Formats numbers.
[raw](https://twig.symfony.com/doc/3.x/filters/raw.html) | Marks as value as safe for the current escaping strategy.
[reverse](https://twig.symfony.com/doc/3.x/filters/reverse.html) | Reverses a string or array.
[round](https://twig.symfony.com/doc/3.x/filters/round.html) | Rounds a number.
[slice](https://twig.symfony.com/doc/3.x/filters/slice.html) | Extracts a slice of a string or array.
[spaceless](https://twig.symfony.com/doc/3.x/filters/spaceless.html) | Removes whitespace between HTML tags.
[split](https://twig.symfony.com/doc/3.x/filters/split.html) | Splits a string by a delimiter.
[striptags](https://twig.symfony.com/doc/3.x/filters/striptags.html) | Strips SGML/XML tags from a string.
[trim](https://twig.symfony.com/doc/3.x/filters/trim.html) | Strips whitespace from the beginning and end of a string.
[url_encode](https://twig.symfony.com/doc/3.x/filters/url_encode.html) | Percent-encodes a string as a URL segment or an array as a query string.
