# `craft-button` accessibility

Follows the WAI-ARIA APG [Button](https://www.w3.org/WAI/ARIA/apg/patterns/button/) pattern, including toggle buttons when `toggle` is set. With `href`, it's a link instead.

**Not for:**

- An on/off setting that takes effect straight away. Use `craft-switch`.
- Choosing one value from a set. Use `craft-radio-group`.
- Switching between views where one is always showing. Use `craft-tabs`.

## Requirements

### Semantics

- [x] Without `href`, the host is `role="button"` in the Tab order, and `type` defaults to `button`, so it submits a form only when `type="submit"` is set. Per WCAG 4.1.2 (Name, Role, Value). Verified by `is a button and a tab stop when there is no href` and `honors an explicit type="submit"` in `button.test.ts`, and the `in a form` tests in `button.browser.test.ts`.
- [x] With `href`, the button renders a real `<a href>` and the host gets `role="presentation"`, so it's announced as a link, not a button. Per WCAG 4.1.2 (Name, Role, Value). Verified by `renders a real anchor wrapping the content when href is set` and `is a presentation host and not a tab stop in link mode` in `button.test.ts`.
- [x] Adding or removing `href` at runtime switches the host between link and button semantics, and restores an explicit `type="submit"`. Per WCAG 4.1.2 (Name, Role, Value). Verified by `re-syncs host state when href is added after connect`, `restores button semantics when href is removed at runtime` and `restores an explicit type="submit" when href is removed` in `button.test.ts`.
- [x] With `toggle`, `aria-pressed` follows `active`. The button never changes `active` itself; it fires a cancelable `craft-toggle`. Per WCAG 4.1.2 (Name, Role, Value). Verified by `derives aria-pressed from active` and `reports the state being asked for without changing active itself` in `button.test.ts`.
- [x] Without `toggle`, the button leaves an `aria-pressed` set by its owner alone, such as the one `craft-button-group` sets. Per WCAG 4.1.2 (Name, Role, Value). Verified by `leaves aria-pressed alone on a button that is not a toggle` in `button.test.ts`.
- [x] A disabled button is exposed as disabled with `aria-disabled="true"`. With `href`, it renders no anchor and stays a button. Per WCAG 4.1.2 (Name, Role, Value). Verified by `treats disabled+href as an inert button, not a link` and `can remain focusable when disabled` in `button.test.ts`.
- [x] A button with no accessible name is flagged with the `a11y-error` outline once it's visible. A labeled button or link isn't flagged, and a button hidden on first render isn't judged until it's shown. Per WCAG 4.1.2 (Name, Role, Value). Verified by `flags an accessible-name error for a nameless button` and `does not flag an accessible-name error for a labeled link` in `button.test.ts`, and `flags an unnamed button that is visible from the start`, `still flags an unnamed button once it is shown` and `does not flag a labeled button that was hidden when it first rendered` in `button.browser.test.ts`.
- [x] With `href`, the host's `aria-label` names the inner `<a>`, and follows it when it changes. A link to another host keeps saying it opens in a new window, as its description. Per WCAG 4.1.2 (Name, Role, Value). Verified by `names an icon-only link with the host’s aria-label` and `describes a labeled link to another host as opening in a new window` in `button.test.ts`.
- [x] A link to another host with no `target` opens in a new tab with `rel="noopener"`, and says it opens in a new window in hidden text. A `target` of its own is kept, without the text. Per WCAG 3.2.5 (Change on Request). Verified by `opens a link to another host in a new tab and says so` and `keeps its own target for a link to another host` in `button.test.ts`.
- [ ] The `icon` attribute renders a decorative icon, hidden from assistive technology, so it adds nothing to the name. Per WCAG 1.1.1 (Non-text Content). Not yet verified.

### Keyboard and focus

- [x] With `href` set, the button is a single tab stop: Tab moves focus to its inner `<a>`, and the next Tab moves past it. The host gets no `tabindex`, because a negative `tabindex` on a shadow host drops the anchor from the Tab order. Per WCAG 2.1.1 (Keyboard) and 2.4.3 (Focus Order). Verified by `is a single tab stop on its anchor` in `button.browser.test.ts` and `is a presentation host and not a tab stop in link mode` in `button.test.ts`.
- [x] A disabled button leaves the Tab order, with or without `href`, unless `focusable-when-disabled` keeps it there. Per WCAG 2.4.3 (Focus Order). Verified by `leaves a disabled non-link button non-focusable (tabIndex -1)`, `keeps disabled+href non-focusable (tabIndex -1)` and `can remain focusable when disabled` in `button.test.ts`.
- [x] A disabled button kept focusable with `focusable-when-disabled` stays reachable by the pointer, so a tooltip can say why it's disabled, and still ignores clicks. Per WCAG 2.1.1 (Keyboard) and 1.4.13 (Content on Hover or Focus). Verified by `keeps a focusable disabled button hoverable without letting clicks through` in `button.browser.test.ts`.
- [x] Enter and Space activate a button, and Space doesn't scroll the page. Enter activates a link, which is a native `<a href>`. Per WCAG 2.1.1 (Keyboard). Verified by the `keyboard` tests in `button.browser.test.ts`.
- [ ] A keyboard-focused button shows a `:focus-visible` outline, colored with `--c-color-focus-outline`, at 3:1 against the surface in the light and dark themes. Per WCAG 2.4.7 (Focus Visible) and 1.4.11 (Non-text Contrast). Not yet verified.
- [x] While loading, focus stays on the button and its own outline shows: the spinner never takes focus, even from a click on it. Per WCAG 2.4.7 (Focus Visible). Verified by `keeps focus and its focus ring on the button when it is clicked` in `button.browser.test.ts`.
- [x] The outline is offset from the button, or drawn just inside the edge of a plain button, which has no fill or border of its own to set it off from. Verified by `draws plain buttons’ focus rings just inside their edges, and others’ outside them` in `button.browser.test.ts`.

### Status

- [x] Turning `loading` on puts "Loading" in the button's own `role="status"` live region, and it stays there for as long as loading lasts, so a slow request is announced and the button never loses its name. The string is translated. Per WCAG 4.1.3 (Status Messages). Verified by `keeps the loading announcement for as long as loading lasts` in `button.test.ts`.
- [x] "Loading" is cleared as soon as loading ends. The live region sits inside the button, so a leftover "Loading" would stay in its accessible name in some browsers. Per WCAG 4.1.2 (Name, Role, Value). Verified by `clears the loading announcement when loading ends` in `button.test.ts`.
- [x] While loading, the label is hidden with `opacity`, not `visibility`, so it stays in the accessibility tree. Per WCAG 4.1.2 (Name, Role, Value). Verified by `keeps the label in the accessibility tree while loading` in `button.browser.test.ts`.

### Visual

- [x] A disabled button is muted to 50% opacity rather than recolored, so it keeps its variant's colors. Disabled controls are exempt from WCAG 1.4.3 (Contrast (Minimum)), and the state is conveyed by `disabled` or `aria-disabled`, not by the dimming alone. Per WCAG 1.4.1 (Use of Color). Verified by `mutes a disabled button` and `keeps the variant’s own fill rather than repainting it` in `button.browser.test.ts`.
- [ ] The `link` variant isn't marked by color alone among other text. Per WCAG 1.4.1 (Use of Color). Known gap: it's underlined only when `--c-link-decoration` asks, as the user's underline-links preference does, like the CP's other links. `is underlined when the link decoration asks for it` in `button.browser.test.ts` covers that case.
- [x] The `link` variant keeps the link color while it's hovered or pressed, behind a tint of that color, so its label doesn't change color under the pointer. Per WCAG 1.4.3 (Contrast (Minimum)). Verified by `keeps the link color while hovered, behind a lighter tint of it`, `keeps the link color while pressed, behind a tint of it` and `keeps the link color and its tint while pressed under the pointer` in `button.browser.test.ts`.
- [x] A plain button keeps its own text color when it's pressed or its popover is open, behind a tint of that color rather than the loud fill, so its icon or label doesn't change color under the pointer. A selected one, such as in a button group, keeps the loud fill. Per WCAG 1.4.3 (Contrast (Minimum)) and 1.4.11 (Non-text Contrast). Verified by `is tinted with its own color while pressed, keeping its color, with no border`, `stays tinted while pressed under the pointer`, `is tinted as much while its popover is open`, `keeps the surrounding text color while pressed, with inherit` and `keeps the loud fill while selected, as in a button group` in `button.browser.test.ts`.
- [ ] Variant text and borders meet 4.5:1 and 3:1 in every state, in the light and dark themes. Per WCAG 1.4.3 (Contrast (Minimum)) and 1.4.11 (Non-text Contrast). Not yet verified.
- [ ] In forced colors mode, the button's boundary, focus outline and `active` state stay visible. Not yet verified.

### Target size

- [x] `size="xsmall"` draws below 24px but keeps a `--c-size-touch-target-sm` (24×24) hit area, even on the `plain` variant, which otherwise switches the sizer off. Per WCAG 2.5.8 (Target Size (Minimum)). Verified by `draws smaller than the minimum target size` and `still answers a click across the full target area` in `button.browser.test.ts`. The expanded area overlaps whatever sits within 12px of the button's center.
- [x] A link button's click area defaults to 44px wide, can be narrowed from an ancestor, and keeps the 24px touch target at `size="xsmall"`. Per WCAG 2.5.8 (Target Size (Minimum)). Verified by `defaults to a 44px click area`, `takes its click area from an ancestor` and `keeps the smaller touch target for extra-small links` in `button.browser.test.ts`.

## Depends on usage

- 4.1.2 (Name, Role, Value): name an icon-only button with `aria-label`, or a `label` on its icon. See [Accessibility](./Button.mdx#accessibility).
- 1.1.1 (Non-text Content): slot a labeled icon, or add `sr-only` text, when the icon means something the label doesn't. See [Accessibility](./Button.mdx#accessibility).
- 1.4.1 (Use of Color): say what a `danger` button does in its label, not only with its color. See [Accessibility](./Button.mdx#accessibility).
- 2.5.8 (Target Size (Minimum)): use `xsmall` only where nothing else can come within 12px of its center, since its hit area spills past the visible box. Beside another target, use `small` or larger. See [Accessibility](./Button.mdx#accessibility).
- 2.5.8 (Target Size (Minimum)): set `flush` only on a side with no other target beside it. It pulls the button outward by its padding, over whatever sits on that side, which leaves both buttons under 24×24 of their own.
- 4.1.2 (Name, Role, Value): use `href` for anything that goes to a URL, not a click handler. See [Accessibility](./Button.mdx#accessibility).
