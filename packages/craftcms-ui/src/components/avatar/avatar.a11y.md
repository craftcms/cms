# `craft-avatar` accessibility

**Not for:**

- An asset's or an object's artwork that shouldn't be cropped to a circle. Use `craft-thumbnail`.

## Requirements

### Semantics

- [x] An avatar with a `label` is a named image: its SVG has `role="img"` and a `<title>` holding the label, so it's announced as the person's name rather than as its initials, which are presentational children of the image. Per WCAG 1.1.1 (Non-text Content) and 4.1.2 (Name, Role, Value). Verified by `becomes a named image once it has a label` in `avatar.test.ts`.
- [x] An avatar without a `label` is `aria-hidden`, with no role and no `<title>`, so its question-mark fallback isn't announced as an unnamed image. Per WCAG 1.1.1 (Non-text Content). Verified by `is hidden from assistive technology without a label` in `avatar.test.ts`.
- [x] An avatar with an image takes its `label` as the image's alt text, and shows the image in place of the initials, so the person is announced once. Per WCAG 1.1.1 (Non-text Content). Verified by `shows its image named by its label instead of the initials` in `avatar.test.ts`.
- [x] An image without a `label` has empty alt text, so it's skipped rather than announced by its file name. Per WCAG 1.1.1 (Non-text Content). Verified by `gives an unlabeled image empty alt text` in `avatar.test.ts`.
- [x] A `decorative` avatar is hidden from assistive technology, with no role, no `<title>`, and empty alt text on its image, so a name shown next to it isn't announced twice. Per WCAG 1.1.1 (Non-text Content). Verified by `hides a decorative avatar from assistive technology but keeps its initials` in `avatar.test.ts`.
- [x] An image that fails to load is replaced by the initials, which keep the label as their name. Per WCAG 1.1.1 (Non-text Content). Verified by `falls back to the initials when its image fails to load` in `avatar.test.ts`.

### Visual

- [x] An animated image shows only its first frame, so nothing moves without a way to stop it. Per WCAG 2.2.2 (Pause, Stop, Hide). Verified by `shows only the first frame of an animated image, still cropped to the circle` in `avatar.browser.test.ts`.

- [x] The initials reach 4.5:1 against the disc in the light and dark themes. Per WCAG 1.4.3 (Contrast (Minimum)). Verified by `draws its initials at 4.5:1 against both ends of the disc in the %s theme` in `avatar.browser.test.ts`.
- [ ] In forced colors mode, the disc keeps a visible edge and the initials stay visible. Not yet verified.
- [x] Initials for a label of many words stay inside the disc: only the first and last words give an initial. Verified by `draws at most two initials, which stay inside the disc` in `avatar.browser.test.ts`.

## Depends on usage

- 1.1.1 (Non-text Content): set `label`, and set `decorative` when the same name is shown next to the avatar. See [Accessibility](./Avatar.mdx#accessibility).
- 1.4.3 (Contrast (Minimum)): check custom gradient colors and the text color keep the initials at 4.5:1. See [Accessibility](./Avatar.mdx#accessibility).
