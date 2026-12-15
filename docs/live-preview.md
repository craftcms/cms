# Live Preview

Live Preview shows the element editor beside the element's front end, and
reloads the front end as edits are autosaved. Each full-page element editor has
its own preview, and plugins can work with it through the `@craftcms/cp`
import-map module:

```ts
import {
  getActivePreview,
  onPreviewEvent,
  refreshPreviews,
} from '@craftcms/cp';

// After changing something the previewed page shows, outside its editor:
refreshPreviews();

// Every preview on the page, including ones added later:
const stop = onPreviewEvent('after-update-iframe', ({target, iframe}, preview) => {
  console.log(`Loading ${target.label}`, iframe);
});
```

Leave `vue` and `@craftcms/cp` out of the plugin's bundle so it shares the
control panel's copies, and with them the page's list of previews.

Code that can't import `@craftcms/cp`, such as the legacy bundles, can
dispatch a `craft:refresh-previews` event on `window` to do the same as
`refreshPreviews()`.

## API

| Export | What it does |
| --- | --- |
| `getActivePreview()` | The open preview, or `null`. |
| `getPreviews()` | Every preview on the page, open or not. |
| `refreshPreviews()` | Reloads each open preview whose target auto-refreshes. |
| `onPreviewEvent(event, listener)` | Listens to an event from every preview. The listener gets the payload and the preview. Returns a function that stops listening. |
| `watchPreviews(callback)` | Calls `callback` for each preview, now and as they're added. Whatever it returns runs when that preview goes away. |

A preview (`LivePreviewController`) has reactive state (`isOpen`, `targets`,
`activeIndex`, `activeTarget`, `device`, `orientation`, `iframe`, `editor`),
methods (`open()`, `close()`, `refresh({resetScroll, reload})`,
`switchTarget(index)`), and `on(event, listener)` for its own events.
By default, `refresh()` only reloads the frame when the target auto-refreshes.
Pass `reload: true` to force a reload, or `reload: false` to keep the current
frame.

### Events

| Event | When | Payload |
| --- | --- | --- |
| `before-open` | Opening starts | – |
| `open` | The preview is shown | – |
| `before-close` | Closing starts | – |
| `close` | The preview is hidden | – |
| `switch-target` | Another target was chosen | `{target}` |
| `before-update-iframe` | Each time the frame might reload | `{target, resetScroll, refresh}` |
| `after-update-iframe` | A new frame was added, before it loads | `{target, iframe}` |
| `after-save-draft` | The editor autosaved a draft | `{data}` (the save's response) |
| `drag` | The divider moved | – |

## Standalone preview

`preview/{id}` opens an element straight into Live Preview, with no editor
behind it to close back to. Pass `siteId`, `draftId` or `revisionId` to choose
what's shown, and a signed `returnUrl` to choose where Craft goes after saving
(the element's post-edit URL by default).

## `Craft.Preview`

With the Yii2 adapter, Craft 5's `Craft.Preview` is a shim over the above:

- One instance mirrors each preview on the page. `Craft.Preview.getActive()`,
  `Craft.Preview.instances` and `Craft.Preview.refresh()` work as before.
- Events keep Craft 5's camelCase names (`beforeOpen` for `before-open`, and
  so on) and payloads: `previewTarget` for `target`,
  `$iframe` (jQuery) for `iframe`, `response.data` for `data`. `open` and
  `close` are followed by `slideIn` and `slideOut`. Listeners added with
  `.on()` or `Garnish.on(Craft.Preview, …)` are still called.
- `isActive`, `isVisible`, `activeTarget`, `url`, `$iframe`, `$editorContainer`,
  `editorWidth`, `editorWidthInPx`, `currentDeviceType` and `deviceOrientation`
  are read from the preview. `open()`, `close()`,
  `updateIframe(resetScroll, refresh)`, `switchTarget()`, `switchDeviceType()`
  and `switchOrientation()` drive it.
- `elementEditor` is `null`, because the element editor is a Vue component.
- `new Craft.Preview(settings)` no longer builds a preview. It warns, and
  `open()` goes to the element's standalone preview page.

Without the adapter, `Craft.Preview` doesn't exist. The classic
`Craft.LivePreview`, which Craft itself hasn't used since 3.2, has been removed.
