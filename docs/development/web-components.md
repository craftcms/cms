---
description: Use Craft’s own buttons, callouts, form controls, and other web components in your site’s templates, and match them to your brand.
---

# Web Components

Craft’s control panel is built from web components, such as `<craft-button>` and `<craft-callout>`. Your site’s templates can use them, too.

## Loading Components

Call [registerWebComponents()](../reference/twig/functions.md#registerwebcomponents) in Twig, or `@craftRegisterWebComponents` in Blade. The scripts and styles go out with [head()](../reference/twig/functions.md#head) or `@craftHead`, or at the end of a site template that has no `<head>`.

::: code
```twig Twig
{% do registerWebComponents() %}

<craft-callout variant="info">Your order has shipped.</craft-callout>
```
```blade Blade
@craftRegisterWebComponents

<craft-callout variant="info">Your order has shipped.</craft-callout>
```
:::

Each component loads when its tag is on the page, including tags your own JavaScript adds later. Tags inside another element’s shadow root aren’t noticed, so list those.

To load only certain components, list their tag names. They load whether or not the page uses them, and nothing else does:

::: code
```twig Twig
{% do registerWebComponents(['craft-button', 'craft-callout']) %}
```
```blade Blade
@craftRegisterWebComponents(['craft-button', 'craft-callout'])
```
:::

Lists from several calls are combined. If any call has no list, components load on demand.

A few components only make sense in the control panel, and aren’t available: `<craft-element-selector-modal>`, `<craft-missing-component>`, and `<craft-permission-tree>`. The browser console says so if you list one.

## Theming

Set CSS custom properties to change how the components look. They reach inside a component, so you never need to target its internals.

### Brand Color

`--c-brand` is the quickest way to match your site. Craft works out the accent colors from it: primary buttons and their hover and pressed states, checked checkboxes, selected items, and accent text and borders.

```css
:root {
  --c-brand: #7c3aed;
}
```

It can be any opaque color. Text on it is black or white, whichever is easier to read, and accent text is darkened or lightened to stay readable in both the light and dark themes. The brand color itself isn’t changed, so checked checkboxes and switches can be hard to see if it’s close to the page’s background. Use one with a contrast ratio of at least 3:1 against it, and set a lighter one for the dark theme if you need to:

```css
[data-theme='dark'] {
  --c-brand: #a78bfa;
}
```

### Tokens

These set one part of the theme for every component:

Property | Sets
-------- | ----
`--c-brand` | Accent colors, all at once
`--c-color-accent-fill-loud`, `--c-color-accent-on-loud` | A primary button’s color, and its text
`--c-color-accent-fill-loud-hover`, `--c-color-accent-fill-loud-active` | A primary button’s color while hovered and pressed
`--c-surface-default`, `--c-surface-raised`, `--c-surface-overlay` | Backgrounds of the page, cards, and menus and dialogs
`--c-text-default`, `--c-text-quiet`, `--c-text-link` | Text and link colors
`--c-color-focus-outline`, `--c-focus-outline-width`, `--c-focus-outline-offset` | The keyboard focus ring
`--c-form-control-border-color`, `--c-form-control-radius`, `--c-form-control-spacing-inline` | Buttons’ and inputs’ borders, corners, and padding
`--c-choice-size` | Checkboxes’ and radio buttons’ size
`--c-radius-sm`, `--c-radius-md`, `--c-radius-lg` | Corners
`--c-spacing` | The unit that all spacing is a multiple of (`0.25rem`)

Only `--c-brand` picks readable text for you. When you set other colors, check that text has a contrast ratio of at least 4.5:1, and focus rings and input borders 3:1.

::: warning
Properties starting with `--c-theme-` are Craft’s internal palette, and may change at any time.
:::

### Component Properties

Components also have properties of their own, such as `--c-button-radius` or `--c-card-padding-block`. Set them on the component or on anything around it:

```css
.hero {
  --c-button-radius: 999px;
  --c-button-height: 3rem;
  --c-button-spacing-inline: 1.5rem;
}
```

`--c-button-height` and `--c-button-spacing-inline` set the height and inline padding of a default-size button. The other sizes scale with them, and so do the sizes of anything using `--c-form-control-height`:

`size` | Height | Inline padding
------ | ------ | --------------
`xsmall` | 0.5× | 0.25×
`small` | 0.75× | 0.5×
`medium` (default) | 1× | 1×
`large` | 1.375× | 2×

In the example above, a small button is `2.25rem` tall, and a large one is `4.125rem`. Keep `--c-button-height` at `2rem` or more if you use small buttons, so they’re at least 24 pixels tall and easy to tap.

### Lining Up Controls

Buttons, inputs, selects, chips, and radio button groups of the same size are the same height, so they line up when they’re next to each other. (Small chips are the exception: they’re as tall as a default-size button, unless they’re `plain`.) Set `--c-form-control-height` to resize them all together, on `:root` or on anything around them:

```css
.toolbar {
  --c-form-control-height: 2.5rem;
}
```

Set `--c-button-height` or `--c-input-height` only when you want buttons or inputs to be a different height from everything else. `--c-input-height` sets the same height for every input size.

Checkboxes and radio buttons have their own `--c-choice-size`, and don’t change with `--c-form-control-height`. Neither do switches, badges, or card headers.

Use these rather than `padding` and `border` on the component itself, which Craft keeps your site’s CSS reset from removing.

### Dark Theme

Add `data-theme="dark"` to `<html>` or any other element to give the components in it the dark theme.

### Theming Part of a Page

Component properties work on any element. Tokens and `--c-brand` are worked out where the theme is declared, so give the element a `data-theme` as well:

```twig
<section class="promo" data-theme="light">
  <craft-button variant="primary">Shop now</craft-button>
</section>
```

```css
.promo {
  --c-brand: #be185d;
}
```

For the same reason, tokens you set on `:root` don’t reach a `data-theme` element inside the page, though `--c-brand` does. Set them on both:

```css
:root,
[data-theme] {
  --c-radius-md: 0;
}
```

### Tailwind and Cascade Layers

Craft’s theme is in a cascade layer called `craft-ui`, so any unlayered rule overrides it. If you set the properties inside a layer of your own, put `craft-ui` before it, ahead of your other CSS:

```css
@layer craft-ui, theme, base, components, utilities;
```

Craft’s style sheet doesn’t change your site’s own styles, or your Tailwind theme.
