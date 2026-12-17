# Control Panel UIs

Craft's Control Panel UI system describes a UI once in PHP and renders the resolved payload through either the PHP
renderer or the Inertia/Vue renderer. It does not own validation, authorization, persistence, routes, requests, CSRF, or
save actions. Those remain the host controller's responsibility.

Use this system for Control Panel settings, element-editing interfaces, and utilities. It is not an API for front-end
site forms. The screen's form belongs to the host; a [`Form` Node](#forms-and-buttons) only sends a separate request of
its own.

For row editing, table cell types, and plugin extensions, see [Editable tables](editable-tables.md).

## UI boundaries

A `Ui` contains an ordered tree of `Node` objects. A `Field` Node contains one `Control`. Structural Nodes contain
other Nodes, and a Control may own nested UIs for editors such as Matrix and Content Block.

Resolve a UI with an explicit `UiContext`:

```php
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\UiResolver;

$payload = app(UiResolver::class)->resolve(
    $component->settingsUi($context),
    new UiContext(
        namespace: 'settings',
        values: $submittedValues,
        errors: $errors,
    ),
);
```

The payload contains JSON-safe definitions, canonical values, path-addressed errors, and global errors. It contains no
callbacks, raw HTML, JavaScript, asset metadata, authorization policy, or persistence behavior.

`UiContext` accepts namespaces and Control paths as segment lists or dot strings. Resolution normalizes them to
absolute segment paths. Pathless Nodes need an explicit stable UID; do not derive it from array position or generate it
while rendering.

## Replacement interfaces

### Plugin settings

Plugins override `Plugin::settingsUi()` for their standard settings page:

```php
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\Nodes\Field;

public function settingsUi(UiContext $context = new UiContext): ?Ui
{
    return Ui::make([
        Field::make(
            t('API key', category: 'my-plugin'),
            Text::make('apiKey'),
        ),
    ]);
}
```

Control paths are relative to the settings model. Craft supplies its current values and errors under the `settings`
namespace and renders editable or read-only mode as required. The standard editable page requires a settings model and
a UI. Plugins may still override `getSettingsResponse()` or `getReadOnlySettingsResponse()` to own the complete
response and bypass the standard UI page.

### Component settings

Implement `ConfigurableComponentInterface::settingsUi()` instead of `getSettingsHtml()`:

```php
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\Ui;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\Nodes\Field;

public function settingsUi(UiContext $context = new UiContext): ?Ui
{
    return Ui::make([
        Field::make(
            t('API key', category: 'my-plugin'),
            Text::make('apiKey')->value($this->apiKey),
        ),
    ]);
}
```

Return `null` when the component has no settings. Translate server-authored labels, instructions, options, and errors
before resolution.

To embed a component's settings in a larger UI, wrap its Nodes in a `Scope`:

```php
use CraftCms\Cms\Ui\Nodes\Scope;

$ui->add(
    Scope::make('providerSettings', $provider->settingsUi($context)?->nodes() ?? [])
        ->deltaGroupAtNamespace(),
);
```

`Scope` adds its path to the surrounding namespace for every child Control, including children in Groups and nested
Scopes. Values and errors use those prefixed paths. It adds no markup and does not mutate the component's Nodes.
Paths accept dot strings or segment lists. The optional third argument to `Scope::make()` is a stable UID; otherwise
the path determines it.

Without `deltaGroup()`, each Control keeps its normal change-tracking group. `deltaGroupAtNamespace()` groups changes
under the scope's path, so editing one setting submits the scoped settings together. Other delta group paths are
relative to the scope and must be ancestors of the affected Controls. An enclosing atomic group takes precedence. The
Scope remains part of its containing UI's refresh boundary.

### Field inputs

Implement `FieldInterface::uiControl()` instead of `getInputHtml()`:

```php
use CraftCms\Cms\Field\FieldContext;
use CraftCms\Cms\Ui\Contracts\Control;
use CraftCms\Cms\Ui\Controls\Text;

public function uiControl(FieldContext $context): Control
{
    return Text::make($context->path)
        ->value($context->value)
        ->mode($context->mode);
}
```

The FieldLayout compiler owns the surrounding `Field` Node, its label, instructions, required state, width, conditions,
and layout identity. A field type owns only its editing Control and canonical value shape.

### FieldLayout elements

Implement `FieldLayoutElement::uiNode()` instead of `formHtml()`:

```php
use CraftCms\Cms\FieldLayout\FieldLayoutElementContext;
use CraftCms\Cms\Ui\Contracts\Node;
use CraftCms\Cms\Ui\Nodes\MarkdownContent;

public function uiNode(FieldLayoutElementContext $context): ?Node
{
    return MarkdownContent::make($this->uid, $this->content);
}
```

Return zero or one root Node. It may contain children or a composite Control. The compiler applies the UI context and
mode. Listen for `FieldLayoutUiResolving` to add, remove, or reorder typed Nodes after compilation; do not mutate
rendered HTML or persisted layout data.

### Nested elements

A `NestedElementManager` manages the elements nested in an owner, such as those in Matrix and Addresses fields, a
user's addresses, or a plugin's own nested element type. It builds the shared `NestedElements` Control
(`craft:nested-elements`). It renders the elements as cards or an embedded element index outside the owner's form, and
handles creating, editing in a slideout, reordering, pasting, duplicating, and deleting them, including preparing the
owner's draft first:

```php
use CraftCms\Cms\Ui\Contracts\Control;

public function uiControl(FieldContext $context): Control
{
    return $this->manager()->uiControl($context->path, $context->element, 'cards', [
        'canCreate' => true,
        'sortable' => true,
        'maxElements' => $this->maxItems,
    ]);
}
```

The view mode is `cards`, `cards-grid`, or `index`. The frontend retains the initial index's display settings and
sends them with later requests, including paging and inline saves. Fields and owner elements do not need a
configuration provider. The frontend uses `maxElements` to disable operations when the whole selection will not
fit. The backend resolves the owner and nested element scope on each request and checks the element type's or
field's policies. Authoritative limits belong in those policies and field validation. A posted display setting
cannot bypass them. As in 5.x, duplication can partially succeed if the selection no longer fits when it runs.

Screens that manage an owner's nested elements outside an element editor render `NestedElements.vue` directly with the
Control's props, passing `savedNestedOwner()` as its `owner` so changes apply to the saved owner and the screen
re-renders afterwards (see `pages/users/Addresses.vue`).

Nested element types use the shared Inertia element editor automatically. They supply their field layout and
`sidebarUi()`, and can extend `ElementEditViewModel` through `ElementInterface::editViewModelClass()` when they
need additional payload or a different save action. `ElementEditorPayloadResolving` lets listeners modify the
prepared payload for edit screens and autosave responses. With the Yii adapter installed, existing editor HTML events
and `prepareEditScreen()` customizations are rendered around the native forms.

Buttons at the end of the editor's footer, apart from the save controls, come from `additionalButtonDescriptors()`.
Element types override `defineAdditionalButtonDescriptors()`, and plugins listen for
`ElementAdditionalButtonDescriptorsResolving`. Each item takes the same `behavior` descriptor as an action menu item
(`link`, `download`, `slideout`, `formModal`, …) plus optional `icon` and `variant`, so it runs without submitting the
editor's form. An `event` behavior (`['type' => 'event', 'name' => 'my-plugin:open', 'detail' => […]]`) dispatches a
window event for a plugin's own script, as `event` menu actions do (see
[Server-driven menu actions](server-driven-menu-actions.md)). With the Yii adapter installed, Craft 5 additional
buttons HTML (`getAdditionalButtons()`, `EVENT_DEFINE_ADDITIONAL_BUTTONS`, and `additionalButtonsHtml()` from
`prepareEditScreen()`) renders in the same place:

```php
protected function defineAdditionalButtonDescriptors(): array
{
    return [[
        'label' => t('View report'),
        'icon' => 'chart-line',
        'behavior' => ['type' => 'link', 'href' => $this->getReportUrl(), 'newTab' => true],
    ]];
}
```

### FieldLayout component settings

Field layout components (tabs and layout elements) describe the UI shown in the designer's settings slideout by
implementing `settingsNodes()` instead of `settingsHtml()`:

```php
use CraftCms\Cms\Ui\Controls\Text;
use CraftCms\Cms\Ui\UiContext;
use CraftCms\Cms\Ui\Nodes\Field;

protected function settingsNodes(UiContext $context): array
{
    return [
        Field::make(t('Heading'), Text::make('heading')->value($this->heading)),
    ];
}
```

Return a list of Nodes with paths relative to the component's config, so a Control at `heading` posts back as the
component's `heading` setting. `FieldLayoutComponent::settingsUi()` is `final`: it composes `settingsNodes()` and
`conditionalSettingsNodes()`, separating them with a `Separator` Node when both are present, and returns `null` when
neither produces a Node.

`conditionalSettingsNodes()` supplies the visibility condition builders. Override it to append more condition groups
(this is how `CustomField` adds its editability conditions), and use `conditionGroupNode()` to build a group with the
standard user/element condition pair.

The settings scope is `settings`, and the UI is refreshable. A `discrete` change posts back to
`fields/refresh-layout-component-settings`, which rebuilds the component from the posted values and re-resolves the
UI. Use that instead of client-side scripting when one setting should change another's state. For example, hiding a
field's label disables its label Control on the next refresh.

## Layout

`Group`, `Card`, and `Form` lay out their children with the `HasLayout` concern, and `Ui::gap()` sets the space between a
UI's top-level Nodes:

```php
use CraftCms\Cms\Ui\Enums\Alignment;
use CraftCms\Cms\Ui\Enums\Direction;
use CraftCms\Cms\Ui\Enums\Spacing;

Ui::make([
    Group::make('details', [...])->gap(Spacing::Medium),
    Group::make('buttons', [...])
        ->direction(Direction::Horizontal)
        ->gap(Spacing::Small)
        ->align(Alignment::Center)
        ->wrap(),
])->gap(Spacing::XLarge);
```

Without a layout, children stack vertically with the space between fields (`Spacing::Large`). In a horizontal layout, a
child's `width()` is its share of the row. A labelled `Group` renders its label as a heading, one level
below the labelled `Group` it's in. `fieldset()` makes it a `<fieldset>` with the label as its `<legend>` instead, for
related inputs that answer one question; `asField()` makes them one field.

Nodes that sit among fields, such as `Field`, `Heading`, `Callout`, `MarkdownContent`, and `Group`, implement
`FieldGridItem`, so a run of them is laid out together as fields.

## Forms and buttons

A `Form` Node sends its own request when a `Button::submit()` inside it is pressed, apart from the screen's form. The
request carries the values of the Controls inside the Form, merged with its `params()`, and the errors that come back
show on those Controls:

```php
Form::make('invalidate-tags', [
    Field::make(t('Data Caches'), Choice::make('tags')->multiple()->options($options)),
    Button::make('invalidate-tags-submit', t('Invalidate caches'))->variant('accent')->submit(),
])
    ->action(action([ClearCachesController::class, 'invalidateTags']))
    ->confirm(t('Are you sure?'));
```

`method()` sets the HTTP method (`post` by default). The PHP renderer outputs a `<form>` with the CSRF token and the
params as hidden inputs, so a Form can't sit inside the screen's own form there. Forms aren't supported in slideouts.

Outside a Form, a `Button` goes to its `url()`, opens it in a slideout with `slideout()`, or downloads it with
`download()`; `submit()` makes it submit the screen's form. `variant()` takes a `<craft-button>` variant, such as
`accent`.

## Utilities

A utility can return its content as a UI from `ui()` rather than HTML from `contentHtml()`. When the whole UI submits to
one action, `form()` returns a `UtilityForm`, and the submit button sits in the page footer:

```php
public static function ui(): Ui
{
    return Ui::make([Field::make(t('Find'), Text::make('find'))]);
}

public static function form(): UtilityForm
{
    return UtilityForm::make(action(FindAndReplaceController::class), t('Replace'));
}
```

A utility with several actions leaves `form()` unset and gives each its own `Form` Node instead.

## Custom Nodes and Controls

Use a core Node or Control when one already has the required value shape and behavior. A plugin-specific type is needed
only when both renderers require new semantics.

A custom Node implements `CraftCms\Cms\Ui\Contracts\Node`. A custom Control can extend
`CraftCms\Cms\Ui\Controls\Control`. Each type must provide:

- a stable PHP class identity;
- a unique Vue component registry key;
- JSON-safe type-specific properties;
- a PHP `renderHtml()` implementation; and
- a Vue component with equivalent values, modes, errors, submission, and accessibility behavior.

Container Nodes can extend `CraftCms\Cms\Ui\Nodes\Container`, which provides stable UID storage, ordered children,
fluent and conditional child addition, and the standard no-Control behavior.

### Field actions

A `Field` Node can carry action Nodes in its heading, such as a hide-label toggle, a copy-value button, or a settings
menu. They are rendered into the `actions` slot of `<craft-field>`:

```php
use CraftCms\Cms\Ui\Controls\Checkbox;
use CraftCms\Cms\Ui\Nodes\Action;

Field::make(t('Label'), Text::make('label'))
    ->actions(Action::make(
        Checkbox::make('labelHidden')->label(t('Hide')),
    ));
```

Actions are resolved as ordinary child Nodes, so each one's Control gets its own path, value binding, mode, and error
binding, and posts its value like any other Control. `Action` renders its Control without the surrounding field chrome.

Register the PHP types during plugin boot:

```php
use CraftCms\Cms\Ui\UiControlTypes;
use CraftCms\Cms\Ui\UiNodeTypes;

public function boot(
    UiNodeTypes $nodeTypes,
    UiControlTypes $controlTypes,
): void {
    $nodeTypes->register(Notice::class);
    $controlTypes->register(Slug::class);
}
```

Register the Vue components from the plugin's existing Control Panel asset bundle. Do not introduce a UI-specific
asset loader:

```ts
import {registerComponent} from '@craftcms/cp'

registerComponent('my-plugin:notice', NoticeNode)
registerComponent('my-plugin:slug', SlugControl)
```

`registerComponent()` also accepts lazy component loaders, such as `() => import('./SlugControl.vue')`.

A Control component rendered by the core `Field` Node receives `control`, `value`, `label`, `editable`, `invalid`,
`required`, full `values` and `errors`, touched paths, and the containing scope. Emit `update:value` with the canonical
value and optionally `typing` or `discrete` as the change kind. Only editable Controls may submit a `name` or apply
browser-required constraints. Use `inputName(control.path)` for the ordinary nested request shape. Plugins import
`inputName` and the `UiControlPayload`, `UiNodePayload`, `UiPayload`, `UiValue`, `UiChange` and `UiChangeKind` types
from `@craftcms/cp`; see **Plugins → UI Controls & Modals** in Storybook.

## Observing field values in the Control Panel

On Inertia/Vue pages, Craft dispatches a bubbling, composed `craft:ui-value-change` DOM event when an editable Control's
canonical value changes. Plugin Controls participate by emitting `update:value` as above; a hidden input or composite
Control needs no separate DOM event. Listen on `document` or an ancestor of the mounted UI:

```ts
document.addEventListener('craft:ui-value-change', (event) => {
  const {ui, path, scope, value, kind} = event.detail

  if (!ui.root.closest('[data-my-plugin-settings]')) return
  if (path.length !== 2 || path[0] !== 'settings' || path[1] !== 'apiKey') return

  // `value` is the new canonical value, not the input element's DOM value.
  console.log({value, scope, kind})
})
```

`detail.ui` identifies the mounted renderer; `ui.root` is its DOM anchor, so it can distinguish simultaneous editors.
`path` is the absolute Control path (for example `['settings', 'matrix', 'entries', 'block-a', 'heading']`); `scope` is
the absolute scope containing that Control. `kind` is `typing` or `discrete`. `value` is a snapshot of the changed
Control's canonical value. For composite Controls it may be an object or array, not a string.

For the initial value or to read another path after a change, use `ui.getValue(path)`. Plugin scripts can discover UIs
that have already mounted with `UiValues.active()` from `@craftcms/cp`, which returns the currently mounted renderer
handles. A handle remains valid as its values change, and is removed from `active()` when the renderer unmounts. Reads
return snapshots, not mutable access to renderer state. Batch updates made through the renderer's `setValues()` are
visible in full to every event listener. Initial rendering, unchanged values, server refreshes, and `resetValues()` do
not emit change events. Explicit `setValue()` and `setValues()` calls do, when an editable value _actually_ changes.

This API applies only to Craft 6 UI-rendered fields. Legacy HTML fields and the Yii2 adapter keep their own JavaScript
and DOM contracts. `craft:ui-value-change` is an observation API, not a save hook or authorization boundary.

The test plugin contains complete reference implementations. As core test fixtures, its components import from core
paths, where a plugin would import the same names from `@craftcms/cp`:

- `tests/TestClasses/TestPlugin/src/UI/Nodes/Notice.php`
- `tests/TestClasses/TestPlugin/src/UI/Controls/Slug.php`
- `tests/TestClasses/TestPlugin/resources/js/NoticeNode.vue`
- `tests/TestClasses/TestPlugin/resources/js/SlugControl.vue`
- `tests/TestClasses/TestPlugin/resources/js/register-ui-components.ts`

Resolution rejects unregistered types and non-JSON-safe properties. Either renderer invalidates the complete UI when a
registered component is missing, its loader fails, or rendering throws. Do not catch these failures and submit a partial
UI.

### Copying and pasting field values

Fields whose Control can be both read and written get **Copy value** and **Paste value** actions. A value can only be
pasted into a Control drawn by the same component, in the same value scope (`Control::valueScope()`, which relation
fields set to their field's UID). A Control component can narrow that further, and change how its copied values are
previewed in the "copied" card, which shows their text by default:

```ts
import {UiValues} from '@craftcms/cp'

// Whether `control` takes this copied value, such as one that fits its max length.
UiValues.registerValueAcceptor('my-plugin:slug', (control, {value}) => {
  const {maxLength} = control.props as {maxLength: number}

  return typeof value === 'string' && value.length <= maxLength
})

// A node to show in place of the value's text, or `null` to show the text.
// It's only for looking at: it can't take focus, and screen readers read the text.
UiValues.registerValuePreview('my-plugin:slug', ({value}) => {
  const code = document.createElement('code')
  code.textContent = String(value)
  return code
})
```

The preview gets the copied value, the props its Control named in `valueProps`, and the value as it was put on the
clipboard: `text`, `html` when there was any, and `items` when the value is a list or one of the Control's options. Each
item has a `label`, plus the option's `icon` and `color` when it has them. Controls without a preview of their own show
items (such as selected options) as badges with their icons or colors, and show other values as text. A preview may
return a promise. If it throws or rejects, the card shows the value's text. A preview or text that's too big for the
card runs off its edges and fades out as it reaches them.

## Modes, errors, and refresh

Controls resolve to `editable`, `readOnly`, or `disabled` mode. Read-only and disabled Controls display canonical values
but do not mutate or submit them. Controller authorization is mandatory for initial pages, refreshes, and mutations;
hiding or disabling a Control is not authorization.

Errors use absolute Control paths. The resolver assigns descendant errors to the longest matching Control path; errors
without an owner remain global. Renderers provide the shared label, instructions, required, invalid, feedback, and ARIA
relationships. Custom renderers must preserve these semantics and escape plain-text properties. Render Markdown only
through the documented Markdown types.

Refreshable scopes send a complete snapshot of the scope's current values, without saving them. The client owns unsaved
values, dirty and touched state, focus, and selected tabs. Hidden paths keep their values temporarily but are omitted
from mutations. Changed delta groups submit complete canonical group values, including explicit empty values.

A Control marked `reloadsScreen()` fetches the screen again when its value changes, with the value in the query string
under its path's last segment, rather than refreshing in place. Unsaved changes are discarded after confirming.

Because the client owns unsaved values, no payload arriving from the server clears them. Only the host can, by calling
the renderer's `resetValues()`. Reserve it for when the user has abandoned their edits, such as by discarding a
provisional draft. It seeds the UI again from the payload and leaves it untouched and clean.

## Missing providers

Saved FieldLayout types supplied by an unavailable plugin resolve to visible missing-provider placeholders. They submit
no value, and they preserve the original type and opaque configuration so reinstalling or enabling the provider can
recover the layout and content.

This recovery applies only to saved types that are unavailable. A live but unregistered Node or Control is a programming
error and invalidates the UI.

## Yii2 adapter behavior

Only `craftcms/yii2-adapter` provides legacy HTML compatibility.

Yii-era plugin classes keep their protected `settingsHtml()` hook; the adapter captures it into the plugin's
`settingsUi()`.

Plugins that extend the adapter's Yii-era component, field, or FieldLayout element classes keep their existing
`getSettingsHtml()`, `getInputHtml()`, `getStaticHtml()`, and `formHtml()` overrides. The adapter implements the modern
`settingsUi()`, `uiControl()`, and `uiNode()` contracts with private Legacy HTML islands. Normal PHP method
overriding still allows a plugin to provide a native modern implementation instead.

For direct implementations, use the relevant adapter contract and trait together:

- `LegacySettingsComponent` with `LegacySettingsUi`;
- `LegacyField` with `LegacyFieldControl` and `LegacySettingsUi`; or
- an adapter `FieldLayoutElement`, which already uses `LegacyUiNode`.

The adapter captures legacy HTML once under the host namespace, including registered head and body assets and inline
initializers. It preserves zero, one, or multiple named input roots and maps editable, read-only, static, and disabled
modes to the established hooks. Both renderers consume the same captured fragment. A nullable settings or FieldLayout
hook omits the Node. Field input hooks must return HTML; `null` produces a compatibility error.

Legacy refresh uses the normal UI scope protocol. A selected file input cannot cross the JSON-safe refresh bridge and
produces a targeted error instead of silently dropping the upload. Capture, parsing, mounting, asset, and initializer
failures invalidate the complete UI. Compatibility is runtime-only: it does not rewrite plugin settings, field types,
layout class names, UIDs, or opaque configuration.

## Conformance checklist

Before shipping a plugin UI, verify both renderers where the host supports them:

- canonical values and ordinary nested submission names;
- editable, read-only, and disabled modes;
- root, descendant, and global validation errors;
- labels, instructions, required and invalid state, groups, and error relationships;
- keyboard operation, logical focus order, visible focus, screen-reader output, contrast, forced colors, and 320-pixel
  reflow;
- translated server-authored and renderer-owned text;
- escaping of labels, instructions, values, errors, and type-specific properties;
- refresh reconciliation, stale-response rejection, failure recovery, hidden-value restoration, and delta groups when
  refresh is enabled;
- missing-provider recovery for persisted extension types; and
- loud failure for missing live registrations or renderer exceptions.

Core's reference coverage lives in `tests/Unit/Ui`, `tests/Feature/Ui`,
`resources/js/modules/ui/*.test.ts`, and `yii2-adapter/tests-laravel/Legacy/LegacyHtmlFormTest.php`.
