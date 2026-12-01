import {css} from 'lit';

export default css`
  :host {
    display: contents;
    /* Taller than the gap between wrapped lines, so a callout's text doesn't
       crowd its border. */
    --_callout-default-padding-block: calc(var(--c-spacing) * 2.5);
    --_callout-default-inner-padding-inline: var(--c-spacing-sm);
  }

  /* The pill's line height sets its height, so it needs no block padding. */
  :host([inline]) {
    --_callout-default-padding-block: 0;
    --_callout-default-padding-inline: var(--c-spacing-xs);
  }

  .callout {
    --_radius: var(--c-callout-radius, var(--c-radius-md));
    --_callout-padding-block: var(
      --c-callout-padding-block,
      var(--_callout-default-padding-block)
    );
    --_callout-padding-inline: var(
      --c-callout-padding-inline,
      var(--_callout-default-padding-inline, var(--c-spacing-sm))
    );
    display: flex;
    flex-wrap: wrap;
    align-items: start;
    row-gap: var(--c-spacing-sm);
    padding-block: var(--_callout-padding-block);
    padding-inline: var(--_callout-padding-inline);
    --c-callout-border: var(--c-color-border-quiet);
    border: 1px solid var(--c-callout-border);
    background-color: var(--c-callout-background);
    /* The display: contents host cannot take a grid span, so its rendered box does. */
    grid-column: 1 / -1;
  }

  .callout__body {
    display: flex;
    flex: 1 1 0;
    /* The icon sits on the first line of text, whatever its font and size, as
       a slotted heading's can differ from the callout's. */
    align-items: first baseline;
    align-self: center;
    min-inline-size: min(16rem, 100%);
  }

  .callout__text {
    display: grid;
    flex: 1;
    min-width: 0;
  }

  .callout--hide-icon .callout__icon {
    display: none;
  }

  .callout--small {
    font-size: var(--c-text-sm);
    column-gap: var(--c-spacing-xs);
    --_callout-default-inner-padding-inline: var(--c-spacing-xs);

    .callout__body {
      column-gap: var(--c-spacing-xs);
    }
  }

  :host(:not([inline])) .callout--small {
    --_callout-default-padding-block: calc(var(--c-spacing) * 1.5);
  }

  .callout__title,
  .callout__description {
    padding-inline: var(
      --c-callout-text-padding-inline,
      var(--_callout-default-inner-padding-inline)
    );
    --c-link-decoration: underline;
    --c-link-decoration-hover: none;
  }

  .callout__title {
    display: flex;
    font-weight: bold;
  }

  .callout--dismissible {
    flex-wrap: nowrap;
    column-gap: var(--c-spacing-xs);
  }

  .callout__content {
    display: flex;
    flex: 1;
    flex-wrap: wrap;
    align-items: start;
    row-gap: var(--c-spacing-sm);
    min-width: 0;
  }

  /* One line tall, so the button centers on the first line of text however
     tall it is. */
  .callout__dismiss {
    display: flex;
    flex: none;
    align-items: center;
    block-size: 1lh;
  }

  .callout__action {
    flex: 0 1 auto;
    min-width: 0;
    margin-inline-start: auto;
    /* Matches the block padding, so the action sits as far from the end edge
       as from the top and bottom. */
    margin-inline-end: max(
      0px,
      var(--_callout-padding-block) - var(--_callout-padding-inline)
    );
  }

  /* The icon shares a grid cell with a zero-width strut: one line of text in
     the first line's font, which the component copies onto it. The strut gives
     the column a baseline, which lines up with that first line, and the icon
     centers on the strut's line. */
  .callout__icon {
    display: grid;
    place-items: center;
    padding-inline: var(
      --c-callout-icon-padding-inline,
      var(--_callout-default-inner-padding-inline)
    );
  }

  .callout__strut,
  .callout__icon > slot {
    grid-area: 1 / 1;
  }

  .callout__icon > slot {
    display: flex;
  }

  :host([inline]) .callout {
    display: inline-flex;
    row-gap: 0;
    line-height: 1.25rem;
    font-size: 0.9em;
  }

  :host([inline]) .callout__icon {
    padding-inline: 0;
  }

  :host([rounded~='all']) .callout {
    border-radius: var(--_radius);
  }

  :host([rounded~='none']) .callout {
    border-radius: 0;
  }

  :host([rounded~='start']) .callout {
    border-start-start-radius: var(--_radius);
    border-start-end-radius: var(--_radius);
  }

  :host([rounded~='end']) .callout {
    border-end-start-radius: var(--_radius);
    border-end-end-radius: var(--_radius);
  }

  :host([appearance~='solid']) .callout {
    --c-text-link: var(--c-color-on-loud);
    /* Unmuted: blending a loud fill toward the surface would drop its text
       below AA contrast. */
    --c-callout-background: var(--c-color-fill-loud);
    color: var(--c-color-on-loud);
    --c-callout-border: var(--c-color-border-loud);
  }

  :host([appearance~='fill']) .callout {
    --c-text-link: var(--c-color-on-normal);
    /* Borderless, but keeps the default color for content to draw with. */
    border-color: transparent;
    --c-callout-background: color-mix(
      in oklab,
      var(--c-color-fill-normal),
      var(--c-surface-default) var(--c-callout-fill-mute, 0%)
    );
    color: var(--c-color-on-normal);
  }

  :host([appearance~='outline-fill']) .callout {
    --c-text-link: var(--c-color-on-normal);
    --c-callout-background: color-mix(
      in oklab,
      var(--c-color-fill-normal),
      var(--c-surface-default) var(--c-callout-fill-mute, 0%)
    );
    color: var(--c-color-on-normal);
  }

  :host([appearance~='outline']) .callout {
    --c-text-link: var(--c-color-on-quiet);
    /* No fill of its own: the surface stands in as what's behind it. */
    --c-callout-background: var(--c-surface-default);
    background-color: transparent;
    color: var(--c-color-on-quiet);
  }

  :host([appearance~='plain']) .callout {
    --c-text-link: var(--c-color-on-quiet);
    --c-callout-background: var(--c-surface-default);
    background-color: transparent;
    border-color: transparent;
    color: var(--c-color-on-quiet);
  }
`;
