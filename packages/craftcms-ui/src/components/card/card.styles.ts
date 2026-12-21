import {css} from 'lit';
import {tintedHost} from '@src/styles/tinted.styles';

export default css`
  :host {
    display: block;
  }

  /* On a tinted card links take the card's text color, and are underlined so
     they still stand apart from it. Neutral cards keep the default link
     styling (black's contents take the dark theme's). */
  ${tintedHost()} {
    --c-text-link: currentColor;
    --c-link-decoration: underline;
    --c-link-decoration-hover: none;
  }

  /* What's in a tinted card takes the card's color rather than gray, as its
     body does: neutral controls and hairlines, the selected tab's indicator,
     form control and checkbox borders, UI text, and input placeholders. */
  ${tintedHost()} ::slotted(*) {
    --c-color-neutral-fill-quiet: var(--_colorable-fill-quiet);
    --c-color-neutral-fill-normal: var(--_colorable-fill-normal);
    --c-color-neutral-fill-loud: var(--_colorable-fill-loud);
    --c-color-neutral-border-quiet: var(--_colorable-border-quiet);
    --c-color-neutral-border-normal: var(--_colorable-border-normal);
    --c-color-neutral-border-loud: var(--_colorable-border-loud);
    --c-color-neutral-on-quiet: var(--_colorable-on-quiet);
    --c-color-neutral-on-normal: var(--_colorable-on-normal);
    --c-color-neutral-on-loud: var(--_colorable-on-loud);
    --c-tab-indicator-fill-active: var(--_colorable-on-quiet);
    --c-form-control-border-color: var(--_colorable-border-normal);
    --c-text-default: var(--_colorable-on-quiet);
    --c-text-quiet: color-mix(
      in oklab,
      var(--_colorable-on-quiet) 75%,
      var(--_colorable-fill-quiet)
    );
    --c-form-control-placeholder: var(--c-text-quiet);
  }

  /* A neutral card re-resolves the tokens a tinted card recolors (see
     tokens.css). The selected tab's indicator has no token of its own to go
     back to, so it's cleared, leaving tabs their default. */
  :host(
    :is(
      [data-color='white'],
      [data-color='gray'],
      [data-color='slate'],
      :not([data-color])
    )
  ) {
    --c-tab-indicator-fill-active: initial;
  }

  /* Selection shows in the header and border; the body stays as it is. */
  :host([active]) .card {
    border-color: var(--c-color-border-loud);

    /* Only the header takes the selected bar; the footer stays as it is. */
    .card__header {
      background-color: var(--c-color-fill-loud);
      border-color: var(--c-color-border-loud);
      color: var(--c-color-on-loud);
      --c-checkbox-border-color: var(--c-color-on-loud);
      /* Plain controls here are pressed over the quiet fill, which would be a
         light patch under the header's light text. */
      --c-color-fill-quiet: var(--c-color-fill-loud);
      --c-color-border-quiet: var(--c-color-border-loud);
      --c-color-on-quiet: var(--c-color-on-loud);
      /* The link color can't contrast with every selected bar, so links take
         the bar's text color, underlined, as they do on a tinted card. */
      --c-text-link: currentColor;
      --c-link-decoration: underline;
      --c-link-decoration-hover: none;
    }
  }

  /* No status color can contrast with both the page and a selected header's
     fill, so status dots there take a ring in the header's text color. Black
     headers keep their surface color, which the dots already contrast with. */
  :host([active]:not([data-color='black'])) .card {
    .card__header {
      --c-status-ring: var(--c-color-on-loud);
    }
  }

  /* A checked header checkbox is filled with the header's text color, with
     the mark cut out in its fill, rather than the accent color, which can
     clash with the card's color or blend into it. */
  :host([data-color]:not([data-color='white'])) .card {
    .card__header,
    .card__footer {
      --c-checkbox-checked-fill: var(--c-color-on-quiet);
      --c-checkbox-checked-mark: var(--c-color-fill-quiet);
    }
  }

  :host([active]) .card {
    .card__header {
      --c-checkbox-checked-fill: var(--c-color-on-loud);
      --c-checkbox-checked-mark: var(--c-color-fill-loud);
    }
  }

  .card {
    color: var(--c-color-on-quiet, var(--c-color-neutral-on-quiet));
    background-color: color-mix(
      var(--c-color-fill-quiet, var(--c-color-neutral-fill-quiet)),
      transparent 70%
    );
    --_frame-border-width: var(--c-card-border-width, 1px);
    --_frame-border-color: var(
      --c-color-border-quiet,
      var(--c-color-neutral-border-quiet)
    );
    --_frame-radius: var(--c-card-radius, var(--c-radius-md));
    --_frame-shadow: var(--c-card-shadow, var(--c-shadow-sm));
    position: relative;
    box-sizing: border-box;
    height: 100%;
    overflow: clip;
    /* Sizes the body's padding to the card. */
    container: card / inline-size;
  }

  /* A card without a color is a white one. */
  :host(:is([data-color='white'], :not([data-color]))) .card {
    --c-color-fill-quiet: var(--c-surface-raised);
    --c-color-fill-loud: var(--c-surface-raised);
    --c-color-border-quiet: var(--c-border-raised);
    --c-color-border-loud: var(--c-border-raised-selected);
    --c-color-on-quiet: var(--c-text-default);
    --c-color-on-loud: var(--c-text-default);
    box-shadow: var(--c-card-shadow, var(--c-shadow-xs));
  }

  /* Selected, its header and border take the neutral selected colors. */
  :host(:is([data-color='white'], :not([data-color]))[active]) .card {
    --c-color-fill-loud: var(--c-card-fill-selected);
    --c-color-border-loud: var(--c-card-border-selected);
    --c-color-on-loud: var(--c-card-text-selected);
  }

  /* Black's quiet fill is dark under light text, so the translucent body would
     let a light page through and wash the text out. It fills the whole card
     instead, selected or not. */
  :host([data-color='black']) .card {
    /* Light lines against the dark fill, in either theme. Black's own quiet
       border is barely lighter than the fill, so it all but disappears. */
    --c-color-border-quiet: color-mix(
      in srgb,
      var(--c-color-black-on-quiet),
      transparent 80%
    );
    background-color: var(--c-color-fill-quiet);
  }

  /* Black's loud fill is the same as its quiet one, so with the body filled
     too, selection shows in the border. */
  :host([data-color='black'][active]) .card {
    border-color: var(--c-color-accent-border-normal);
  }

  /* White fills the whole card, not just the header over a translucent body. */
  :host(:is([data-color='white'], :not([data-color]))) .card {
    background-color: var(--c-color-fill-quiet);
  }

  :host(:is([data-color='white'], :not([data-color]))) .card .card__header,
  :host(:is([data-color='white'], :not([data-color]))) .card .card__footer {
    border-color: var(--c-table-border-color);
  }

  /* Colored cards fill their header and footer with the color's quiet fill.
     White ones have no quiet fill of their own, so they take a neutral one.
     Cover cards back their header for their image. */
  :host(:is([data-color='white'], :not([data-color])):not([active]))
    .card:not(.card--cover)
    .card__header,
  :host(:is([data-color='white'], :not([data-color])))
    .card:not(.card--cover)
    .card__footer {
    background-color: var(--c-card-header-fill-white);
  }

  /* Checkboxes match the header's other controls, which take its text color. */
  .card__header,
  .card__footer {
    --c-checkbox-border-color: var(
      --c-color-on-quiet,
      var(--c-color-neutral-on-quiet)
    );
  }

  /* The header and footer are inset tighter than the body. */
  .card__header,
  .card__footer {
    --_frame-header-inset: var(--c-card-padding-inline, var(--c-spacing-md));
    --_frame-footer-inset-inline: var(
      --c-card-padding-inline,
      var(--c-spacing-md)
    );
    --_frame-footer-inset-block: var(
      --c-card-padding-block,
      var(--c-spacing-sm)
    );
    --_frame-divider-color: var(--c-color-border-quiet);
    font-size: 0.875em;
    background-color: var(--c-color-fill-quiet);
  }

  /* The footer sits inside the card's border, so its corners curve a border's
     width tighter than the card's. */
  .card__footer {
    --_inner-radius: calc(
      var(--c-card-radius, var(--c-radius-md)) - var(--c-card-border-width, 1px)
    );
    border-end-start-radius: var(--_inner-radius);
    border-end-end-radius: var(--_inner-radius);
  }

  /* Collapsed: only the header is left, so it takes the whole card's shape —
     otherwise its bottom border hangs under nothing and its corners stay square. */
  :host([collapsed]) .card-body,
  :host([collapsed]) .card__footer {
    display: none;
  }

  /* With the card's own top and bottom borders, a header bar's height. */
  :host([collapsed]) .card__header {
    min-height: var(
      --c-card-header-min-height,
      calc(var(--c-size-header) - var(--c-card-border-width, 1px) * 2)
    );
    border-block-end-width: 0;
  }

  .card__header {
    min-block-size: var(--c-card-header-min-height, var(--_header-height));
  }

  /* Just tall enough for a small button, which header actions are. */
  :host([size='small']) .card__header {
    --c-size-header: calc(var(--c-size-control-sm) + var(--c-spacing-xs) * 2);
  }

  :host([size='small']) :is(.card__header, .card__footer) {
    font-size: var(--c-text-sm);
  }

  :host([size='small']) .card-body {
    --_body-padding: var(--c-spacing-md);
  }

  /* The checkbox is as far from the header's start as from its top and
     bottom. */
  .card__header--selectable {
    padding-inline-start: calc(
      (var(--_header-height) - 1px - var(--c-checkbox-size)) / 2
    );
  }

  /* The checkbox, or an empty strut without one, comes first, a header
     control's height. The label's first line is centered on it, and the
     actions sit beside it, however far the label wraps. */
  .card__header-row {
    display: flex;
    flex: 1;
    min-width: 0;
    align-items: flex-start;
    gap: var(--c-spacing-md);
  }

  .card__header-row ::slotted(:is([slot='header-content'], [slot='header'])) {
    flex: 1;
    min-width: 0;
  }

  /* Down far enough to center the first line on a header control. Trimmed
     text is as tall as its capitals, so it's centered by those. */
  slot[name='header-content']::slotted(*),
  slot[name='header']::slotted(*),
  .card__subtitle::slotted(*),
  .card__label::slotted(:not(:is(h1, h2, h3, h4, h5, h6, label))) {
    margin-block-start: calc((var(--c-size-control-sm) - 1lh) / 2);
  }

  .card__label-text,
  .card__label::slotted(:is(h1, h2, h3, h4, h5, h6, label)) {
    margin-block-start: calc((var(--c-size-control-sm) - 1cap) / 2);
  }

  /* Takes the room the label leaves, on one line. Mixed from the header's own
     text color, so it stays readable on colored and selected headers. */
  .card__subtitle::slotted(*) {
    flex: 1 1 0;
    min-width: 0;
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
    color: color-mix(in oklab, currentColor 75%, transparent);
  }

  /* A heading label looks like any other. */
  .card__label-text {
    margin-block-end: 0;
    margin-inline: 0;
    font: inherit;
  }

  /* A collapsible card's toggle holds its chevron and label, and is no more
     than a plain label to look at. */
  .card__toggle-heading {
    display: flex;
    min-width: 0;
    margin: 0;
    font: inherit;
  }

  .card__toggle {
    display: flex;
    align-items: flex-start;
    gap: var(--c-spacing-sm);
    min-width: 0;
    padding-block: 0;
    /* Room for the inset focus ring after the label. */
    padding-inline: 0 var(--c-spacing-sm);
    border: 0;
    background: none;
    color: inherit;
    font: inherit;
    text-align: start;
    cursor: pointer;
  }

  /* Drawn inside the toggle: it starts at the card's edge, which would clip a
     ring outside it. */
  .card__toggle:focus-visible {
    outline: var(--c-focus-outline-width, 2px)
      var(--c-focus-outline-style, solid) var(--c-color-focus-outline);
    outline-offset: calc(var(--c-focus-outline-width, 2px) * -1);
    border-radius: var(--c-radius-sm);
  }

  /* The chevron's own box insets it from the card's edge, as the checkbox's
     padding does. */
  .card__header--collapsible {
    padding-inline-start: 0;
  }

  /* A header control's height, like the checkbox, with the icon in the middle.
     It points down while the card is open, and toward the end of the line
     while it's collapsed. */
  .card__chevron {
    display: flex;
    flex: none;
    align-items: center;
    justify-content: center;
    block-size: var(--c-size-control-sm);
    inline-size: var(--c-size-control-sm);
    rotate: 90deg;
    transition: rotate 150ms ease;
  }

  :host([collapsed]) .card__chevron {
    rotate: 0deg;
  }

  :host([collapsed]) .card__chevron:dir(rtl) {
    transform: scaleX(-1);
  }

  @media (prefers-reduced-motion: reduce) {
    .card__chevron {
      transition: none;
    }
  }

  .card__header-row .card__header__suffix {
    min-block-size: var(--c-size-control-sm);
    margin-inline-start: auto;
  }

  .card__select,
  .card__header-strut {
    display: flex;
    align-items: center;
    block-size: var(--c-size-control-sm);
    flex: none;
  }

  .card__header-strut {
    inline-size: 0;
    margin-inline-end: calc(var(--c-spacing-md) * -1);
  }

  .card__select-input {
    margin-block: 0;
  }

  /* On a cover card it's drawn like the header's other controls. */
  .card--cover .card__select-input {
    --c-checkbox-border-color: var(--_cover-ink);
    --c-checkbox-checked-fill: var(--_cover-ink);
    --c-checkbox-checked-mark: var(--_cover-solid);
    box-shadow: 0 0 0 1px var(--_cover-backing, transparent);
  }

  .card--cover:not(.card--cover-bar) .card__select-input {
    backdrop-filter: blur(var(--blur-md, 12px));
  }

  .card--cover .card__select-input:focus-visible {
    outline: var(--c-focus-outline-width) solid var(--_cover-ink-solid);
    outline-offset: var(--c-focus-outline-width);
    box-shadow: 0 0 0 var(--c-focus-outline-width) var(--_cover-solid);
  }

  .card__label-text,
  .card__label::slotted(:is(h1, h2, h3, h4, h5, h6, label)) {
    text-box: trim-both cap alphabetic;
  }

  .card__header__suffix {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-md);
  }

  .card__actions {
    display: flex;
    gap: var(--c-spacing-sm);
  }

  /* The body's padding grows with the card: 16px up to 400px wide, 24px
     from 800px. */
  .card-body {
    --_body-padding: clamp(
      var(--c-spacing-lg),
      2cqi + var(--c-spacing-md),
      calc(var(--c-spacing) * 6)
    );
    --_body-padding-inline: var(--c-card-padding-inline, var(--_body-padding));
    --_body-padding-block: var(--c-card-padding-block, var(--_body-padding));
    /* Fields in the card mark changes along its edge. */
    --c-field-indicator-inset: var(--_body-padding-inline);
    --_frame-body-inset-inline: var(--_body-padding-inline);
    --_frame-body-inset-block: var(--_body-padding-block);
    gap: var(--c-spacing-md);
  }

  .card-body--thumb-start {
    display: grid;
    grid-template-areas: 'thumbnail main';
    grid-template-columns: calc(120rem / 16) minmax(0, 1fr);
  }

  .card-body--thumb-end {
    display: grid;
    grid-template-areas: 'main thumbnail';
    grid-template-columns: minmax(0, 1fr) calc(120rem / 16);
  }

  /* The thumbnail sits closer to the card's edges than the text does. It's
     shifted rather than given inline margins, so it keeps its column's width. */
  .card-body__thumb {
    --_thumb-inset: var(--c-spacing-md);
    --_thumb-shift: calc(var(--_body-padding-inline) - var(--_thumb-inset));
    /* Fit within the thumbnail column, at the image's own proportions. */
    --c-thumbnail-size: calc(120rem / 16);
    --c-thumbnail-height: auto;
    --c-thumbnail-image-radius: var(--c-radius-md);
    position: relative;
    margin-block: calc(var(--_thumb-inset) - var(--_body-padding-block));
  }

  .card-body--thumb-start .card-body__thumb {
    inset-inline-start: calc(var(--_thumb-shift) * -1);
  }

  .card-body--thumb-end .card-body__thumb {
    inset-inline-start: var(--_thumb-shift);
  }

  /* Capped, as a transformed image can round a pixel past the column. */
  slot[name='thumbnail']::slotted(*) {
    max-block-size: calc(120rem / 16);
    border-radius: var(--c-radius-md);
    overflow: clip;
  }

  .card-body__main {
    grid-area: main;
  }

  /* Classes are repeated to outrank the color and selection rules above. */
  :host .card.card--cover.card--cover {
    display: grid;
    grid-template-columns: minmax(0, 1fr);
    grid-template-rows: auto 1fr auto;
    color: var(--_body-ink);
    background-color: var(--c-color-neutral-fill-quiet);
    border: 0;
    isolation: isolate;
  }

  /* The header, body and footer reach the card's edges, under its border, so
     their fills follow its rounded corners. Their content keeps a normal
     card's distance from the edge. */
  .card--cover {
    --_cover-edge: var(--c-card-border-width, 1px);
  }

  /* Makes the card at least 4:3, and lets it grow taller when there's more
     content than that fits. An aspect ratio on the card itself wouldn't, as
     the card clips its overflow. It spans the whole card, under the border. */
  .card--cover::before {
    content: '';
    grid-area: 1 / 1 / -1 / -1;
    aspect-ratio: 4 / 3;
    pointer-events: none;
  }

  /* Rounded themselves, rather than left to the card's clip, which browsers
     don't always apply to a layer with a backdrop filter, such as a header
     bar, or to what's under it. */
  .card--cover .card__header {
    grid-area: 1 / 1;
    border-start-start-radius: var(--c-card-radius, var(--c-radius-md));
    border-start-end-radius: var(--c-card-radius, var(--c-radius-md));
    min-height: calc(
      var(--c-card-header-min-height, var(--_header-height)) +
        var(--_cover-edge)
    );
    padding-block-start: calc(
      (var(--_header-height) - 1px - var(--c-size-control-sm)) / 2 +
        var(--_cover-edge)
    );
    padding-inline: calc(
      var(--c-card-padding-inline, var(--c-spacing-md)) + var(--_cover-edge)
    );
  }

  .card--cover .card-body {
    grid-area: 2 / 1;
    align-self: end;
  }

  .card--cover .card__footer {
    grid-area: 3 / 1;
    padding-inline: calc(
      var(--c-card-padding-inline, var(--c-spacing-md)) + var(--_cover-edge)
    );
    padding-block-end: calc(
      var(--c-card-padding-block, var(--c-spacing-sm)) + var(--_cover-edge)
    );
  }

  .card__cover {
    position: absolute;
    inset: 0;
    z-index: -1;
    width: 100%;
    height: 100%;
    object-fit: cover;
    border-radius: inherit;
  }

  /* In the card's color, as the page's theme has it, like a normal card's
     border. That's the only place the color shows: what's laid over the image
     takes the image's theme. */
  .card--cover::after {
    content: '';
    position: absolute;
    inset: 0;
    z-index: 1;
    border-radius: inherit;
    box-shadow: inset 0 0 0 var(--c-card-border-width, 1px)
      var(--c-color-border-quiet, var(--c-color-neutral-border-quiet));
    pointer-events: none;
  }

  :host([active]) .card.card--cover.card--cover {
    box-shadow: 0 0 0 2px var(--c-color-accent-border-normal);
  }

  :host([active]) .card--cover::after {
    box-shadow: inset 0 0 0 var(--c-card-border-width, 1px)
      var(--c-color-accent-border-normal);
  }

  :host .card.card--cover .card__header.card__header {
    --_cover-ink: var(--_header-ink);
    --_cover-solid: var(--_header-solid);
    --_cover-backing: var(--_header-backing);
    --_cover-backing-hover: var(--_header-backing-hover);
    --_cover-ink-solid: var(--_header-ink-solid);
    color: var(--_header-ink);
    background-color: transparent;
    border-color: transparent;
  }

  :host .card.card--cover-bar .card__header.card__header {
    background-color: var(--_header-fill);
    backdrop-filter: blur(var(--blur-md, 12px));
    border-color: var(--_header-rule);
  }

  :host .card--cover .card-body.card-body {
    --_cover-ink: var(--_body-ink);
    --_cover-solid: var(--_body-solid);
    --_cover-ink-solid: var(--_body-ink-solid);
    --_fade: 4.5rem;
    /* Positioned, without a z-index, so its blur layer sits between the image
       and its scrim, in the card's stacking context. */
    position: relative;
    display: block;
    color: var(--_body-ink);
    padding-inline: calc(var(--_body-padding-inline) + var(--_cover-edge));
    padding-block-start: calc(var(--_body-padding-block) + var(--_fade));
    background: linear-gradient(
      to top,
      rgb(from var(--_body-solid) r g b / var(--_body-scrim))
        calc(100% - var(--_fade)),
      rgb(from var(--_body-solid) r g b / calc(var(--_body-scrim) * 0.7))
        calc(100% - var(--_fade) * 0.7),
      rgb(from var(--_body-solid) r g b / calc(var(--_body-scrim) * 0.4))
        calc(100% - var(--_fade) * 0.45),
      rgb(from var(--_body-solid) r g b / calc(var(--_body-scrim) * 0.15))
        calc(100% - var(--_fade) * 0.2),
      transparent
    );
  }

  /*
  The image blurs in very slightly under the scrim, from halfway down its fade, so
  it's crisp until just above the content, and busy detail doesn't show
  through behind it. A blurred copy faded in with a mask, rather than a blur
  that grows, but it reads the same.
  */
  :host .card--cover .card-body.card-body::before {
    content: '';
    position: absolute;
    inset: 0;
    z-index: -1;
    backdrop-filter: blur(1px);
    mask-image: linear-gradient(
      to top,
      #000 calc(100% - var(--_fade)),
      transparent calc(100% - var(--_fade) * 0.5)
    );
    pointer-events: none;
  }

  :host .card--cover .card-body.card-body:last-child {
    padding-block-end: calc(var(--_body-padding-block) + var(--_cover-edge));
  }

  :host .card--cover .card-body.card-body:last-child::before {
    border-end-start-radius: var(--c-card-radius, var(--c-radius-md));
    border-end-end-radius: var(--c-card-radius, var(--c-radius-md));
  }

  :host .card.card--cover .card__footer.card__footer {
    --_cover-ink: var(--_body-ink);
    --_cover-solid: var(--_body-solid);
    --_cover-ink-solid: var(--_body-ink-solid);
    color: var(--_body-ink);
    background-color: rgb(from var(--_body-solid) r g b / var(--_body-scrim));
    border-color: var(--_body-rule);
  }

  @media (forced-colors: active) {
    :host .card.card--cover.card--cover {
      border: var(--c-card-border-width, 1px) solid CanvasText;
      --_cover-edge: 0px;
    }

    :host([active]) .card.card--cover.card--cover {
      border-color: Highlight;
    }

    :host .card.card--cover .card__header.card__header,
    :host .card--cover .card-body.card-body,
    :host .card.card--cover .card__footer.card__footer {
      background: Canvas;
    }

    :host .card--cover .card-body.card-body::before {
      display: none;
    }
  }

  /* Modified: a bar down the inline-start edge, drawn over the card's border
     so it's flush with the outer edge. On the card itself, as the header can
     be a containing block of its own, such as a cover card's header bar. */
  :host([modified]) .card {
    overflow-clip-margin: border-box;
  }

  :host([modified]) .card::after {
    content: '';
    position: absolute;
    inset: calc(var(--c-card-border-width, 1px) * -1);
    z-index: 1;
    border-radius: inherit;
    border-inline-start: 2px solid var(--c-field-modified-indicator);
    pointer-events: none;
  }

  /* A cover card's border is drawn inside its edge, so the bar already sits on it. */
  :host([modified]) .card.card--cover::after {
    inset: 0;
  }

  @media (forced-colors: active) {
    :host([modified]) .card::after {
      /* The bar is the only visual sign of the status */
      forced-color-adjust: none;
      border-inline-start-color: Highlight;
    }
  }
`;
