# `craft-icon-text` accessibility

## Requirements

### Visual

- [x] Long words break rather than running out of the box, so the text reflows at narrow widths. Per WCAG 1.4.10 (Reflow). Verified by `keeps the icon’s size and the text inside the box` in `icon-text.browser.test.ts`.
- [x] The icon stays on the text's first line at any text size and line height. Per WCAG 1.4.12 (Text Spacing). Verified by `stays centered in a font of %s` in `icon-text.browser.test.ts`.

## Depends on usage

- 1.1.1 (Non-text Content): label an icon that says something the text doesn't. See [Accessibility](./IconText.mdx#accessibility).
