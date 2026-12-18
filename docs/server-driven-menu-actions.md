# Server-Driven Menu Actions

Menu items in Craft's control panel can trigger client-side behavior from a fixed set of actions: HTTP requests,
clipboard writes, file downloads, and custom events. You describe the action in PHP, and the menu item runs it in the
browser without any JavaScript of your own.

---

## Action Primitives

Each menu item button has a single `action` property, set to one of these primitive types:

| Type | What it does |
|---|---|
| `clipboard` | Writes a string to the clipboard |
| `http` | Fires a fetch request (GET/POST/PATCH/DELETE) |
| `event` | Dispatches a `CustomEvent` on `window` |
| `download` | Triggers a file download |

### Primitive shapes

```typescript
type BaseAction =
  | { type: 'clipboard'; value: string }
  | { type: 'http'; method?: 'GET' | 'POST' | 'PATCH' | 'DELETE'; url: string; body?: Record<string, unknown>; confirm?: string }
  | { type: 'event'; name: string; detail?: Record<string, unknown>; confirm?: string }
  | { type: 'download'; url: string; filename?: string }
```

The `confirm` field on `http` and `event` primitives shows a native browser confirmation dialog before the action runs.

---

## Defining Actions in PHP

### On elements

Override `safeActionMenuItems()` or `destructiveActionMenuItems()` on your element class. Items returned from `destructiveActionMenuItems()` get `'destructive' => true` and are placed at the bottom of the menu.

```php
protected function safeActionMenuItems(): array
{
    return [
        ...parent::safeActionMenuItems(),
        [
            'icon'  => 'clipboard',
            'label' => t('Copy handle'),
            'action' => [
                'type'  => 'clipboard',
                'value' => $this->handle,
            ],
            'feedback' => [
                'success' => ['message' => t('Copied!')],
                'error'   => ['message' => t('Copy failed')],
            ],
        ],
    ];
}

protected function destructiveActionMenuItems(): array
{
    return [
        ...parent::destructiveActionMenuItems(),
        [
            'icon'   => 'trash',
            'label'  => t('Delete'),
            'action' => [
                'type'    => 'http',
                'method'  => 'DELETE',
                'url'     => UrlHelper::actionUrl('my-plugin/things/delete', ['id' => $this->id]),
                'confirm' => t('Are you sure you want to delete this?'),
            ],
            'feedback' => [
                'success' => ['message' => t('Deleted')],
                'error'   => ['message' => t('Could not delete')],
            ],
        ],
    ];
}
```

### Menu item properties

| Property      | Type     | Description                                                                                        |
|---------------|----------|----------------------------------------------------------------------------------------------------|
| `label`       | `string` | Required. The item's visible label.                                                                |
| `icon`        | `string` | Optional icon name.                                                                                |
| `action`      | `array`  | A `BaseAction` descriptor (see above). Omit for link-type items.                                   |
| `url`         | `string` | Makes the item a link instead of a button.                                                         |
| `feedback`    | `array`  | Success/error feedback config (see below).                                                         |
| `disabled`    | `bool`   | Disables the item.                                                                                 |
| `destructive` | `bool`   | Styles the item as destructive (danger color). Set for items from `destructiveActionMenuItems()`.  |
| `variant`     | `string` | Color variant: `'danger'`, `'success'`, etc.                                                       |

### Feedback config

```php
'feedback' => [
    'success' => ['message' => 'Saved!'],
    'error'   => ['message' => 'Save failed'],
],
```

Feedback messages temporarily replace the item label. The item returns to idle after `feedbackDuration` (1000ms by default).

> **Note:** For `http` actions, the icon shows a loading spinner while the request is in flight. Other primitives are
> synchronous and go straight to success or error.

---

## For Plugin Authors

### Listening to the `ElementActionMenuItemsResolving` event

Plugins can append items to any element's action menu without subclassing the element:

```php
use CraftCms\Cms\Element\Events\ElementActionMenuItemsResolving;
use CraftCms\Cms\Entry\Elements\Entry;
use Illuminate\Support\Facades\Event;

Event::listen(ElementActionMenuItemsResolving::class, function (ElementActionMenuItemsResolving $event) {
    if (!$event->element instanceof Entry) {
        return;
    }

    $event->items[] = [
        'icon'  => 'arrow-up-right-from-square',
        'label' => 'Open in My Plugin',
        'action' => [
            'type'   => 'event',
            'name'   => 'my-plugin:open-editor',
            'detail' => ['elementId' => $event->element->id],
        ],
        'feedback' => [
            'success' => ['message' => 'Opened'],
        ],
    ];
});
```

### Using `event` as the JS escape hatch

The `event` primitive is the extension point for plugins that need their own client-side behavior. Register a listener with `window.addEventListener` in your plugin's asset bundle, and dispatch its event from the descriptor.

**PHP (descriptor):**

```php
'action' => [
    'type'   => 'event',
    'name'   => 'my-plugin:open-editor',
    'detail' => ['elementId' => $this->id],
],
```

**JavaScript (from your plugin):**

```javascript
window.addEventListener('my-plugin:open-editor', (e) => {
    MyPlugin.openEditor(e.detail.elementId);
});
```

There is no client-side action registry, so adding a new primitive type requires a change to Craft core. Plugins should use the `event` primitive for anything the other primitives don't cover.

---

## Using `craft-action-item` directly

If you render a `craft-action-item` yourself, pass `action` and `feedback` as properties rather than attributes. In a Lit template, that looks like this:

```html
<craft-action-item
  icon="clipboard"
  .action=${{ type: 'clipboard', value: entry.handle }}
  .feedback=${{ success: { message: 'Copied!' } }}
>
  Copy handle
</craft-action-item>
```

The `feedback-duration` attribute (the `feedbackDuration` property, in milliseconds, default `1000`) controls how long
success and error messages stay before the item returns to idle.
