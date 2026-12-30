# `craft-info-icon` accessibility

Follows the toggletip pattern described in Heydon Pickering's [Tooltips & Toggletips](https://inclusive-components.design/tooltips-toggletips/). There's no APG toggletip pattern. A button press shows short, non-interactive help text, which stays open until it's dismissed, and announces it from a status region. The bubble is a `craft-tooltip` with `trigger="manual"` and `invoker-relation="none"`, opened by the info icon; see `tooltip.a11y.md` for its visual requirements.

**Not for:**

- Content with links, buttons, form controls or anything else focusable. Use `craft-popover`.
- A hint that should appear on hover or keyboard focus, without a press. Use `craft-tooltip`.
- Information someone needs before acting. Use visible help text, such as `craft-field`'s instructions.

## Requirements

### Semantics

- [x] The trigger is a button (`craft-button`, `type="button"`) holding only the icon. Per WCAG 4.1.2 (Name, Role, Value). Verified by `renders a button carrying the icon` in `info-icon.test.ts`.
- [x] The button's accessible name comes from the icon's `label`, which defaults to a translated "More Info" and can be replaced with `label`. Per WCAG 4.1.2 (Name, Role, Value) and 1.1.1 (Non-text Content). Verified by `names the icon-only button` and `takes a label of its own` in `info-icon.test.ts`.
- [x] The bubble neither names nor describes the button, and isn't a `tooltip`, so a screen reader doesn't read the text before it's asked for. The button has no `aria-expanded`: a press shows the text, it doesn't switch it on and off. Per the toggletip pattern. Verified by `announces its text from a status region when pressed, rather than describing its button` and `keeps its own name, with no description, while open` in `info-icon.browser.test.ts`.
- [x] Each press announces the bubble's text from a status region that's in the page from the first render: the region is emptied, then filled about 100 ms later, so a second press announces it again. The region is cleared when the bubble closes and 5 seconds after it's filled, so browsing past it later doesn't find a stale copy. Per WCAG 4.1.3 (Status Messages). Verified by `announces its text from a status region when pressed, rather than describing its button`, `announces its text again when pressed while open, and stays open` `clears its status region and keeps focus on its button when Escape closes it` and `clears its status region a while after announcing, and stays open` in `info-icon.browser.test.ts`.
- [x] `disabled` stops the bubble opening, and the button is exposed as disabled and leaves the Tab order, as any disabled `craft-button` does. Per WCAG 4.1.2 (Name, Role, Value). Verified by `exposes its button as disabled, and doesn’t open, when disabled` in `info-icon.browser.test.ts`.

### Keyboard and pointer

- [x] Space and Enter on the button open the bubble, and pressing it again while open keeps it open. Per WCAG 2.1.1 (Keyboard). Verified by `announces its text from a status region when pressed, rather than describing its button` and `announces its text again when pressed while open, and stays open` in `info-icon.browser.test.ts`.
- [x] The bubble opens only on a press, never on hover or focus, so WCAG 1.4.13 (Content on Hover or Focus) doesn't apply. `trigger="manual"` removes the tooltip's hover and focus interaction. Verified by `opens only on a press, never on hover or keyboard focus` in `info-icon.browser.test.ts`.
- [x] Escape closes the bubble while focus is on the button, and focus stays there. Per WCAG 2.1.1 (Keyboard). Verified by `clears its status region and keeps focus on its button when Escape closes it` in `info-icon.browser.test.ts`.
- [x] A click outside the button and bubble closes it, and a click inside the bubble doesn't. Per WCAG 2.4.11 (Focus Not Obscured (Minimum)). Verified by `hides its tooltip on a click outside it, but not on one inside it` in `info-icon.browser.test.ts`.
- [x] Moving focus to another control closes the bubble, so it doesn't cover the next focused control. Per WCAG 2.4.11 (Focus Not Obscured (Minimum)). Verified by `closes when focus moves to another control` in `info-icon.browser.test.ts`.
- [x] Opening one info icon closes any other that's open. Per WCAG 2.4.11 (Focus Not Obscured (Minimum)). Verified by `closes any other info icon when it opens` in `info-icon.browser.test.ts`, which opens the second from code: a press on it already closes the first as a click outside or a focus move.
- [x] Opening and closing the bubble doesn't move focus. Per WCAG 3.2.1 (On Focus). Verified by `leaves focus on its button when a press opens it` and `clears its status region and keeps focus on its button when Escape closes it` in `info-icon.browser.test.ts`.

### Visual

- [x] The button is a 24×24 CSS px box, all of which opens the bubble, while the icon keeps its own size. Per WCAG 2.5.8 (Target Size (Minimum)). Verified by `gives the button a target of at least 24×24 CSS px, all of which opens it` in `info-icon.browser.test.ts`.
- [x] The button shows a focus indicator at 3:1 against its surroundings, in the light and dark themes. Per WCAG 2.4.7 (Focus Visible) and 1.4.11 (Non-text Contrast). Verified on the default, sunken, page and details surfaces, where a field's label can sit, by `rings its keyboard-focused button at 3:1 on %s` in `info-icon.browser.test.ts`.
- [x] The icon reaches 3:1 against the surface it sits on, in the light and dark themes. Per WCAG 1.4.11 (Non-text Contrast). Verified on the default, sunken, page and details surfaces, in the surrounding text's default color, by `draws its icon at 3:1 on %s` in `info-icon.browser.test.ts`.
- [x] In forced-colors mode, the icon and focus indicator stay visible. Verified under emulation by `keeps its icon and focus ring visible in forced colors mode` in `info-icon.browser.test.ts`.

## Depends on usage

- 2.4.6 (Headings and Labels): set `label` to name what the icon explains, such as "More info about propagation", when a page holds more than one. See [Accessibility](./InfoIcon.mdx#accessibility).
- 1.3.1 (Info and Relationships): put only plain text in the default slot. See [Accessibility](./InfoIcon.mdx#accessibility).
