---
description: Craft’s powerful content features are driven by custom fields.
related:
  - uri: elements.md
    label: Learn about Elements
sidebarDepth: 2
---

# Custom Fields

On their own, [elements](elements.md) only provide a scaffold for your content—most of the content itself will be stored in *fields*.

<!-- more -->

Fields are managed in <Journey path="Settings, Fields" />, or created on-the-fly from a [field layout](#field-layouts) designer.
Field layouts and [conditions](#conditions) determine where and when your fields should appear for content authors.

## Field Types

Choosing a field type determines what the field’s input UI is going to look like, how it stores data, how you’ll use that data in [templates](../development/templates.md), and the way you [query](../development/element-queries.md) against that data.

<See path="../reference/field-types/" />

## Field Settings

<BrowserShot
  url="https://my-project.tld/admin/settings/fields/new"
  :link="false"
  :max-height="500"
  caption="Creating a field in the Craft control panel.">
<img src="../images/fields-new.png" alt="Editing a field in the Craft control panel">
</BrowserShot>

Most field types share these core settings:

Name
:   The user-facing label for the field. This should identify the field reasonably well among other fields, and be descriptive enough for authors. _You can override this in a field layout._

Handle
:   A developer-facing identifier for the field, used to access or query by its value from code. Every field must have a unique handle. _You can override this in a field layout._

Default Instructions
:   Text displayed to authors in the field layout. Basic Markdown formatting is supported. _You can override this in a field layout._

Default Tip
:   A tip displayed below the field’s input, wherever it’s used. _You can override this in a field layout._

Default Warning
:   A warning displayed below the field’s input, wherever it’s used. _You can override this in a field layout._

Translation Method
:   How Craft handles the field’s value for elements that exist in multiple [sites](sites.md). See [Translation Methods](#translation-methods) below for more information.

::: tip
A field’s _name_, _handle_, _instructions_, _tip_, and _warning_ can be overridden when adding it to a [layout](#field-layouts). Some field types’ default values can be overridden, too.

[Multi-instance](#multi-instance-fields) fields are distinguished by those overridden names and handles; every field in a layout must have a unique handle.
:::

### Handles

Craft will auto-generate a **Handle** as you enter a **Name**, but you can adjust it however you see fit.

::: warning
Some handles are reserved so that custom fields don’t collide with native element attributes.
:::

Handles are used to access field data, from code:

```twig
<div class="summary">
  {# Display a plain text field: #}
  <p>{{ entry.summaryShort }}</p>
</div>
```

They’re also how you [query by a field’s value](../development/element-queries.md#querying-with-custom-fields):

```twig
{# Filter by the value of a lightswitch field: #}
{% set featuredPosts = craft.entries()
  .isFeatured(true)
  .all() %}
```

Refer to each field type’s documentation for information about what kinds of data it returns, and how to use it in your templates!

### Translation Methods

If you’re running a multi-site Craft installation, most of your fields will have a **Translation Method** setting.

Fields can have the following translation method:

- **Not translatable** – The field will have the same value across all sites.
- **Translate for each site** – The field can have a different value for each site.
- **Translate for each site group** – The field can have a different value for each site group.
- **Translate for each language** – The field can have a different value for each unique language associated with your sites.
- **Custom…** – The field can have different values based on a custom differentiator.

If you choose **Custom…**, a **Translation Key Format** setting will appear below, where you can define an [object template](object-templates.md) that determines how Craft copies the field’s value to other sites.
When an element that uses the field is saved, Craft renders this template for each site the element exists in, and copies the value to any that produce the same key.

For example, if a field’s translation key format were `{site.handle[0:2]}`, then new field values would be copied over to any other sites where the first two characters of the site handle matches the first two characters of the original site’s handle.
Looking at this from the opposite direction: any site that produces a _unique_ translation key for a field will have its value isolated from other sites.

If the translation key format returns an empty string (`''`), the field will not appear as translatable, and its value will not be copied to any other sites.
A key format of `{section.handle == 'blog' ? site.handle : ''}`, for example, would display its field as translatable per-site from _only_ the `blog` section—in all other contexts, it would not be translatable.

::: tip
Keep in mind that fields can be attached to multiple element types.
Accessing invalid properties of the current element (like `section` on an [asset](../reference/element-types/assets.md)) may cause the key to end up blank (and therefore not translated).
:::

## Field Layouts

Everything in Craft that has content associated with it will expose a configurable _field layout_, to which you can add your fields:

- **[Entries](../reference/element-types/entries.md)** use the field layout defined by their entry type in <Journey path="Settings, Entry Types, *Entry Type, Field Layout" />.
- **[Assets](../reference/element-types/assets.md)** use the field layout defined by their asset volume in <Journey path="Settings, Volumes, *Asset Volume, Field Layout" />.
- **[Users](../reference/element-types/users.md)** share a single field layout defined in <Journey path="Settings, Users, User Fields" />.
- **[Addresses](../reference/element-types/addresses.md)** also share a field layout, which can be found alongside **Users** in <Journey path="Settings, Users, Address Fields" />.

The field layout editor works roughly the same way, regardless of which element type you’re configuring:

![Screenshot of an entry’s field layout editor, with a Content tab containing three fields and a sidebar menu with “Fields” and “UI Elements” items that can be placed in the field layout](../images/field-layout-designer.png)

::: tip
Fields and other element-specific attributes can also be added to [element cards](elements.md#chips-cards) using the [card designer](#card-designer).
:::

### Tabs

Every layout starts with a _Content_ tab.
Add more tabs with the **New Tab** button, or update an existing tab by clicking its action button (<icon kind="ellipses" />) and selecting **Settings**.
Drag and drop those tabs into whatever order you prefer—the first tab is selected by default when editing an entry.

::: tip
When editing an element, if its field layout has only one tab (or only one tab is visible due to applied conditions), the fields within it will be displayed _without_ the tab or tab bar. Its name will not be visible until there are at least two tabs.
:::

A tab’s settings include its name and optional conditions that determine when it will be displayed for editors:

<BrowserShot
  url="https://my-project.tld/admin/settings/entry-types/42"
  :link="false"
  caption="Updating a tab’s settings in the field layout designer.">
<img src="../images/field-layout-tab-settings.png" alt="Screenshot of field layout editor with “Content” tab settings open in a slideout: Name, Current User Condition, and Entry Condition">
</BrowserShot>

- **Name** – the label displayed for the tab when it’s visible in the editor.
- **Current User Condition** – optional rules for determining which users should see the tab in the editor. (When the tab is not displayed, its fields are hidden regardless of their individual conditions.)
- **Element Condition** – optional rules (based on the current element) that determine when the tab and its fields should be displayed in the editor.

#### Sidebar Tabs

In addition to **Content Tabs** that target the element’s main editor, you can add **Sidebar tabs** that supplement the default **Info**, **Activity**, and **Versions** panes in the **Details** toolbar.
This location is best suited for non-content fields, custom settings, or other metadata.

Keep in mind that the editing experience will always be confined to a single, narrow column: you cannot customize the “width” of items in sidebar tabs, and the interface for some fields (like the toolbar in a Markdown field, or fields in a Matrix field’s nested entry) may become cramped or difficult to use.

### Field Layout Elements

Add fields to any tab using the **+ Add** button, then dragging them into the desired order.
Most layouts include at least a **Title** field by default—even if it’s marked as _hidden_.
To remove a field, select **Remove** from its action <Icon kind="ellipses" /> menu.
Some field layout elements are designated as _mandatory_ by an element type, meaning they cannot be removed from its field layout.

::: warning
Take care when removing a field from a layout: Craft stores field content using each instance’s UID.
_Re-adding a field (whether or not it uses the same handle) will give it a new UID, meaning it will no longer be associated with existing content!_
By relegating these changes to a development environment, your live data is typically insulated from major loss—if you do mistakenly remove a field, you can always roll back the corresponding [project config](project-config.md) changes via git before deploying.

Moving field layout elements between tabs (and across the content-sidebar divider), however, is nondestructive.
:::

By default, each field will be displayed at the full width (100%) of its tab.
Use the field width control on any element in a **Content** tab to adjust this in increments of 25%.
Fields can appear side-by-side as long as the user’s browser window is wide enough.
On narrow screens, fields may be shown at full width, even if they are configured differently.

Click the action button (<icon kind="ellipses" />) next to a field and select **Settings** to open a slideout with its _instance_ settings:

<BrowserShot
  url="https://my-project.tld/admin/settings/entry-types/42"
  :link="false"
  caption="Customizing a field instance within a field layout.">
<img src="../images/field-layout-instance-settings.png" alt="Screenshot of field layout editor with “Summary” field instance settings open in a slideout: Required, Label, Instructions, Current User Condition, and Entry Condition">
</BrowserShot>

Field instance settings let you control how and when they’re displayed:

- **Label** – Override the field’s default label, or hide it entirely.
- **Handle** – Override the field’s handle.
- **Instructions** – Override the field’s default instructions.
- **Tip** + **Warning** – Override the field’s default tip or warning. Leave these blank to use the global field’s **Default Tip** and **Default Warning**, which are shown as placeholders.
- **Default Value** – Choose a different default option for [Dropdown](../reference/field-types/dropdown.md), [Radio Buttons](../reference/field-types/radio-buttons.md), and [Button Group](../reference/field-types/button-group.md) fields. It’s preselected for new elements that use this layout. Choose **Use field default** to use the global field’s default option, which is also used if the chosen option is removed from the field.
- **Visibility Conditions** – Add element and/or user [conditions](#conditions) to control when the field will appear in the form. (Hidden fields are implicitly read-only.)
- **Editability Conditions** – Add element and/or user [conditions](#conditions) to control when the field will be editable.

Mark a field as **Required** directly from the layout element’s action menu.
When a field is marked as **Required**, the element only validates when a value is present in the field.
This may have different effects on different field types.

::: tip
Only one field can be used as an element’s thumbnail at a time.
:::

Some field layout elements’ settings are bubbled up to the layout designer as _indicators_, beside the field’s name:

- An _asterisk_ (<icon kind="asterisk" />) means the field is **Required**.
- A _diamond_ means that it has been assigned one or more user or element [condition rules](#conditions).
- A _pencil_ icon indicates that the field contains overridden settings.

You can also edit the original field’s configuration using the action <Icon kind="ellipses" /> menu on its chip at the top of the instance settings slideout.

#### Multi-Instance Fields

Most fields can be added to a single layout multiple times.
Craft will automatically assign a new handle to fields that are used more than once in a layout.
To customize a field’s handle for a given layout, click its action button (<Icon kind="ellipses" />) and select **Settings**, then look for the **Handle** field.

Multi-instance fields behave as though they were entirely different fields, in almost every situation: templates, element queries, condition builders, search, and so on.
The field layout will retain a reference to the underlying field, so any settings updated for the base field will be reflected on each instance.
For example, a [plain text](../reference/field-types/plain-text.md) field named “Attribution” could be used two (or more) times in a single entry type’s field layout: once for an article “Byline,” then again as “Photo Credit.” In a template, you would use those fields exactly like any other field:

```twig{7,12}
{% set image = entry.image.one() %}

<article>
  {% if image %}
    <figure>
      {{ image.getImg() }}
      <figcaption>{{ entry.photoCredit }}</figcaption>
    </figure>
  {% endif %}

  <h2>{{ entry.title }}</h2>
  <address rel="author">{{ entry.byline }}</address>

  {# ... #}
</article>
```

This example uses the same “Attribution” field as `photoCredit` _and_ `byline`, each storing its own content.
You can target one instance of a field with [element queries](../development/element-queries.md), just as you’d expect:

```twig{4}
{% set postsMissingImageAttribution = entries()
  .section('blog')
  .image(':notempty:')
  .photoCredit(':empty:')
  .count() %}
```

Conversely, adding one field to multiple different layouts (using the same handle—either its original handle, or by renaming each of them the same way) allows you to query across all instances.
Craft quietly reconciles those field handles and builds the query appropriately:

```twig
{% set products = entries()
  .section('products')
  .manufacturer('ACME%')
  .all() %}
{# -> Products made by ACME Labs and ACME Inc. across multiple product “types” with similar field layouts #}
```

This example assumes you have multiple [entry types](../reference/element-types/entries.md#entry-types) in a “Products” section, each using a centrally-defined, generic “Product Detail” text field—one instance of which per layout using the name “Manufacturer” and handle `manufacturer`.

### Appearance <Badge label="New" />

The field layout designer is often paired with a second **Appearance** tab.
This is where you control how elements that use the field layout are represented as [chips and cards](elements.md#chips-cards).
You will see some combination of these features, depending on what the element type supports:

- **Color** — Choose a tint for chips and cards that use this layout.
- **Icon** — Choose an icon to represent the content.
- **Card Attributes** — Pick attributes and fields that you want to be visible on element cards.
- **Thumb Sources** — Choose the fields that can contribute a [thumbnail](#thumbnails). Craft will use the first field with a value.
- **Thumb Style** — Choose whether image thumbnails should sit beside the card’s content (_Normal_), cover the whole card (_Cover_), or cover it only when the source is a good fit (_Auto_). Craft picks a light or dark text color based on the qualities of the asset.
- **Thumb Alignment** — When the **Thumb Style** is set to _Normal_, you can also choose how the thumbnail is positioned within a card.

Whenever you change an appearance setting, Craft refreshes the chip and card previews.
While many fields can generate placeholder values that respect their settings (like the minimum and maximum value of a [number](../reference/field-types/number.md) field, or the label of an actual option in a [dropdown](../reference/field-types/dropdown.md) field), fields with arbitrary values fall back to simple placeholders, and may not reflect how real content will look.
Always check your card design against actual elements!

#### Thumbnails

An element’s thumbnail can come from a variety of sources, including an internal implementation, native properties, or a custom field.

- Asset elements provide their own thumbnails, by default. If the asset is not transformable as an image, Craft renders a generic SVG “file” icon with the file’s extension.
- Entries can use a custom field value, or their entry type’s icon. There is no default presentation.
- Other element types can choose any custom field that are capable of providing an image-like source:
  - [Assets](../reference/field-types/assets.md) fields yield the first related asset;
  - [Icon](../reference/field-types/icon.md) fields render the selected icon;
  - Relational fields inherit the first attached element’s thumbnail.

Craft tries each thumbnail source in the order they’re selected, so a list of elements may include thumbnails from different fields or attributes.
If you would prefer to omit thumbnails when the primary source is empty, do not select additional fallback sources.

### Conditions

Any fields (or [tabs](#tabs)) that have a _condition_ configured will display an orange rhombus.

<img src="../images/field-layout-conditional.png" alt="A field layout element with conditions applied">

Conditions determine when (and to whom) a field or tab is [displayed](#visibility-conditions) and [editable](#editability-conditions).
You can create sophisticated editorial processes by exposing parts of the authoring interface only when specific criteria are met.

::: warning
Conditions are not intended as complete substitute for [permissions](user-management.md#permissions)!
It’s still important to configure sensible base permissions for your editors.

However, Craft only populates fields that are visible _and_ editable to a given user, regardless of context; as a result, your [front-end forms](../development/forms.md) are automatically protected against clever manipulation of POST values.
:::

#### Visibility Conditions

Two conditions are available to determine when a field (or tab) is visible within a field layout, and whether it will be validated:

- **Current User Condition** — Evaluated against the user that is currently editing the element.
- **<Placeholder help="One of Craft’s built-in or plugin-provided element type names.">Element Type</Placeholder> Condition** — Evaluated against the element being edited. Available rules depend on the element type, its configuration (i.e. entry type or asset volume), and the field layout.

As you edit an element, the visibility of conditional fields is determined while [auto-saving](drafts-revisions.md#auto-saving).
Take care when designing a field layout to avoid major visual shifts as fields are shown or hidden. Only visible fields are validated.

#### Editability Conditions

![A field layout element with conditions applied](../images/field-layout-read-only.png)

User and element conditions completely hide field layout elements when their criteria are not met.
If you would prefer to make a field read-only or “static” in some situations (so that authors can still reference its value), you can move conditions into the **Editability Conditions**.

To be editable, a field must also be [visible](#visibility-conditions).

::: warning
It’s possible to short-circuit validation with editability conditions!
Fields marked as **Required** will prevent authors from applying a draft, even if they aren’t able to provide a value.
:::

### UI Elements

Switch to the **UI Elements** tab in the **New field** popover to add special field layout elements:

- **Heading** — Create a label that splits up form inputs, within a tab.
- **Tip** + **Warning** — Display a Markdown message with the corresponding urgency. Enable the **Can be dismissed?** setting to allow authors to hide a message in the current browser (using the `localStorage` API).
- **Template** — Render a Twig template from your [`templates/` directory](directory-structure.md#templates). The template will receive the element being edited under an `element` variable.
- **Horizontal Rule** — A thin divider line. Subsequent fields will start in a new row.
- **Line Break** — An invisible element that ensures the next field is rendered in a new row.
- **Markdown** — Renders a multi-line Markdown snippet. HTML is encoded prior to parsing as Markdown; if you want to add arbitrary HTML, use the **Template** UI element.

In addition to their own options (accessible via their <Icon kind="ellipses" /> action menu), most field layout UI elements share regular fields’ [condition](#conditions) settings.

## Generated Fields

In addition to the native attributes and custom fields added to an element’s field layout, you can add any number of [**Generated Fields**](elements.md#generated-fields) that expose pre-computed values on the associated elements.
