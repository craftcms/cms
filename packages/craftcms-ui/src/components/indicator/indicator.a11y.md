# `craft-indicator` accessibility

## Requirements

### Semantics

- [x] A dot with a `label` is a named image (`role="img"`, with the label as its `aria-label`), and a dot without one exposes no role or name, so it isn't announced as an unnamed image. Per WCAG 1.1.1 (Non-text Content) and 4.1.2 (Name, Role, Value). Verified by `is not an image without a label` and `becomes a named image once it has a label` in `indicator.test.ts`.

### Visual

- [x] Every palette and variant fill and `accent`, drawn `solid` (the default), reaches 3:1 against the default surface, the sunken surface and the selected-row surface (`--c-color-accent-fill-quiet`), in the light and dark themes. Per WCAG 1.4.11 (Non-text Contrast). Verified by the `draws every solid fill at 3:1 against …` cases in `indicator.browser.test.ts`.
- [x] A `white` or `black` dot, which would otherwise disappear against a surface of its own color, defaults to `outline-fill`, and its ring reaches 3:1 against the dot: dark around white, white around black. In the dark theme, white is a shade of gray, so a white dot is solid, like a gray one, and reaches 3:1 against the surface. Per WCAG 1.4.11 (Non-text Contrast). Verified by `defaults a %s fill to the %s appearance` and `marks a black fill so its outline can be white` in `indicator.test.ts`, and by `rings a %s dot at 3:1 against its own fill` and `draws a white dot solid, like a gray one, in the dark theme` in `indicator.browser.test.ts`.
- [x] An `outline` dot is a hollow ring in the fill color, and the ring reaches 3:1 against the same surfaces as a solid dot. Filled and hollow dots differ in shape as well as color. Per WCAG 1.4.11 (Non-text Contrast) and 1.4.1 (Use of Color). Verified by the `draws every hollow ring at 3:1 against …` cases in `indicator.browser.test.ts`.
- [x] With the "Use shapes to represent statuses" preference on (`use-shapes` on `<body>`), a dot is drawn in its `shape`, so statuses differ by shape as well as color. With it off, every dot is a circle. Per WCAG 1.4.1 (Use of Color). Verified by `draws a %s with the use-shapes preference on` and `draws a %s dot as a circle with the use-shapes preference off` in `indicator.browser.test.ts`.
- [x] In forced-colors mode, the dot keeps a visible edge: every dot draws as a `CanvasText` outline over `Canvas`, including a `solid` dot, whose border is otherwise `transparent`. Per WCAG 1.4.11 (Non-text Contrast). Verified by `keeps a solid %s dot outlined along every edge` in `indicator.browser.test.ts`, and for clipped shapes by `keeps the %s shape outlined along every edge` in `status.browser.test.ts`.
- [x] A solid dot on a highlighted `craft-option`, whose `--c-color-neutral-fill-loud` fill every solid dot falls to about 1:1 against, stays visible: the option sets `--c-indicator-ring` to its text color, which rings the dot at 3:1 against the fill. Per WCAG 1.4.11 (Non-text Contrast). Verified by `keeps a chip’s label and status dot visible on a highlighted option, in the %s theme` in `option.browser.test.ts`.
- [ ] A dot on other loud surfaces stays visible. Per WCAG 1.4.11 (Non-text Contrast). Known gap: elsewhere on a loud fill, a solid dot can still fall to about 1:1 unless its container sets `--c-indicator-ring`.

## Depends on usage

- 1.4.1 (Use of Color): pair a meaningful dot with visible text, or vary `appearance`. See [Accessibility](./Indicator.mdx#accessibility).
- 4.1.2 (Name, Role, Value): set `label` when the dot is the only cue for a status. See [Accessibility](./Indicator.mdx#accessibility).
- 1.4.11 (Non-text Contrast): check a custom `fill` color reaches 3:1 against its surface. See [Accessibility](./Indicator.mdx#accessibility).
