# `craft-callout` accessibility

**Not for:**

- A message the person must acknowledge or answer before continuing. Use `craft-dialog` instead.

## Requirements

### Semantics

- [ ] The callout sets no role and no live region, so a callout present when the page loads isn't announced as an alert. Per WCAG 4.1.3 (Status Messages). Not yet verified.
- [ ] A callout inserted after load is announced. Per WCAG 4.1.3 (Status Messages). Known gap: the component has no option to make itself a `status` or `alert` region.
- [x] The default icon renders as a `craft-icon` with no `label`, so it's `aria-hidden` and adds nothing to what the text says. Per WCAG 1.1.1 (Non-text Content). Verified by `falls back to the variant's icon` in `callout.test.ts` and `is aria-hidden without a label` in `icon.test.ts`.
- [ ] The variant isn't exposed to assistive technology: the icon that marks it is hidden, and no text names it. Per WCAG 1.3.1 (Info and Relationships). Known gap.
- [x] The title is bold text, not a heading, so a callout adds no level to the page outline. Per WCAG 1.3.1 (Info and Relationships). Verified by `shows its title as bold text, not a heading` in `callout.browser.test.ts`.
- [x] The title text is set with `label`, not the global `title` attribute, so browsers show no native tooltip and expose no description that repeats the visible title. Per WCAG 4.1.2 (Name, Role, Value). Verified by `shows its label as the title, with no native tooltip to repeat it` in `callout.browser.test.ts`.

### Visual

- [x] Links in the title and body take the callout's text color, so they're underlined until hovered. Per WCAG 1.4.1 (Use of Color). Verified by `gives links its text color and an underline until hovered, in every appearance` in `callout-link.browser.test.ts`.
- [x] Links in the `action` slot keep their own styling, so button-styled links aren't underlined. Verified by `leaves links in the action slot to their own styling` in `callout-link.browser.test.ts`.
- [ ] Each non-`neutral` variant supplies a distinct icon shape, so the variant isn't conveyed by color alone. Per WCAG 1.4.1 (Use of Color). `falls back to the variant's icon` and `re-resolves the icon when the variant changes` in `callout.test.ts` cover `warning` and `success` only. Not yet verified for `info` and `danger`.
- [ ] Text and links meet 4.5:1 against the callout background for every variant and appearance, in the light and dark themes. Per WCAG 1.4.3 (Contrast (Minimum)). Not yet verified.
- [ ] In forced-colors mode, the box edge and the icon stay visible. Not yet verified. The `fill` and `plain` appearances have a transparent border, so their box may disappear.

### Reflow and zoom

- [ ] The icon, title, body and action stay readable without horizontal scrolling at a 320px viewport and at 200% zoom. Per WCAG 1.4.10 (Reflow) and 1.4.4 (Resize Text). Not yet verified at 320px or at 200% zoom. The action moves below the body when they don't both fit, as `puts its action below its body when they don’t both fit` in `callout.browser.test.ts` shows.
- [x] A callout with a `width-*` class takes the grid span its host gets, so in a field group it shares a row only where the group's width rules give it part of one, and takes a full row where they don't, as at narrow widths. Without a width class it always takes a full row. Per WCAG 1.4.10 (Reflow). Verified by `takes the span its host gets from its width class, at its own height` and `keeps a full row without a width class, at its own height` in `callout.browser.test.ts`.

## Depends on usage

- 4.1.3 (Status Messages): announce a callout that appears in response to something the person did. See [Accessibility](./Callout.mdx#accessibility).
- 1.4.1 (Use of Color): say in the text what a `variant` means. See [Accessibility](./Callout.mdx#accessibility).
- 1.1.1 (Non-text Content): label slotted `icon` artwork that says something the text doesn't. See [Accessibility](./Callout.mdx#accessibility).
- 1.3.1 (Info and Relationships): slot a real heading into `title` when the callout starts a section. See [Accessibility](./Callout.mdx#accessibility).
