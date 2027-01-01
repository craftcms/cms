import {css, unsafeCSS} from 'lit';
import {
  segmentDividerStyles,
  segmentTrackStyles,
} from '../slide-picker/segment-track.styles.js';

export default css`
  :host {
    display: inline-flex;
  }

  :host([hidden]) {
    display: none;
  }

  ${segmentTrackStyles(unsafeCSS('.segments'))}

  .segments {
    --_pitch: calc(9rem / 16);
    --_split: calc(
      min(var(--_filled), 1) * 1px + var(--_filled) * var(--_pitch)
    );
    display: inline-flex;
    pointer-events: none;
  }

  .segments::before {
    border-color: var(--c-color-neutral-border-loud);
    background-color: var(
      --c-slide-picker-segment-active-fill,
      color-mix(
        in oklab,
        var(--c-color-neutral-fill-loud),
        var(--c-color-neutral-fill-normal) 70%
      )
    );
  }

  .segments::after {
    border-color: var(--_empty-outline, var(--c-color-neutral-border-normal));
    background-color: var(
      --c-slide-picker-segment-fill,
      var(--c-color-neutral-fill-quiet)
    );
  }

  .segment {
    position: relative;
    inline-size: var(--_pitch);
    block-size: 1rem;
  }

  .segment:first-child {
    inline-size: calc(var(--_pitch) + 1px);
  }

  .segment:not(:last-child)::after {
    --_divider: var(--_empty-divider, var(--c-color-neutral-border-quiet));
    ${segmentDividerStyles}
  }

  .segment.is-active:not(:last-child)::after {
    --_divider: var(--c-color-neutral-border-quiet);
  }

  /* It's the color of the outline around the filled run, so it runs over it.
     Inside it, rounding to device pixels can leave a gap between them. */
  .segment.is-last-active:not(:last-child)::after {
    --_divider: var(--c-color-neutral-border-loud);
    inset-block: 0;
  }

  craft-popover::part(popup) {
    min-width: 0;
  }

  .content {
    display: grid;
    justify-items: center;
    gap: var(--c-spacing-xs);
    inline-size: min-content;
  }

  /* The empty segments' lines tell thirds from quarters, so they're darker. */
  .has-choices {
    --_empty-outline: var(--c-color-neutral-border-loud);
    --_empty-divider: var(--c-color-neutral-border-normal);
  }

  /* As wide on the button as four segments, however many there are. */
  .has-choices .segments {
    --_pitch: calc(36rem / 16 / var(--_count));
  }

  /* A row of pictures is wider than other popovers are allowed to be. */
  .has-choices::part(popup) {
    max-width: calc(100vw - 1rem);
  }

  /* Cards overlap by a pixel. In a window too narrow for a row, they wrap. */
  .has-choices .content {
    --_card: calc(66rem / 16);
    inline-size: min(
      (var(--_card) - 1px) * var(--_choices) + 1px,
      100vw - 4rem
    );
  }

  craft-radio-group {
    --c-radio-card-min-size: var(--_card);
    --c-radio-card-max-size: var(--_card);
    inline-size: 100%;
  }

  craft-radio {
    --_padding: calc(8rem / 16);
  }

  /* What choice-inputs.css does for a card's input on a page, which doesn't
     reach in here. The card draws the focus ring. */
  craft-radio > input {
    position: absolute;
    inset: 0;
    inline-size: 100%;
    block-size: 100%;
    margin: 0;
    opacity: 0;
    cursor: pointer;
  }

  craft-radio > input:is(:checked, :disabled) {
    cursor: default;
  }

  craft-radio > [slot='icon'] {
    display: flex;
  }

  .has-choices craft-radio .segments {
    --_pitch: calc((48rem / 16 - 1px) / var(--_count));
  }

  /* As tall as the slide picker's segments below. */
  craft-radio .segment {
    block-size: calc(32rem / 16 + 2px);
  }

  craft-radio[checked] {
    --_empty-outline: var(--c-color-accent-border-loud);
  }

  craft-radio[checked] .segments::before {
    border-color: var(--c-color-accent-border-loud);
    background-color: var(
      --c-slide-picker-segment-active-fill,
      var(--c-color-accent-fill-loud)
    );
  }

  craft-radio[checked] .segment.is-active:not(:last-child)::after {
    --_divider: var(--c-color-accent-fill-quiet);
  }

  craft-radio[checked] .segment.is-last-active:not(:last-child)::after {
    --_divider: var(--c-color-accent-border-loud);
  }

  craft-slide-picker {
    --c-slide-picker-segment-width: calc(40rem / 16);
    --c-slide-picker-segment-height: calc(32rem / 16);
  }

  .label {
    font-size: var(--c-text-base);
    text-align: center;
    overflow-wrap: break-word;
    text-box: trim-end cap alphabetic;
  }

  @supports not (text-box: trim-end cap alphabetic) {
    .label {
      margin-block-end: calc((1em - 1lh) / 2);
    }
  }

  @media (forced-colors: active) {
    .segments::before,
    craft-radio[checked] .segments::before {
      border-color: Highlight;
      background-color: Highlight;
    }

    .segments::after {
      border-color: ButtonBorder;
      background-color: Canvas;
    }

    /* Forced colors would recolor the dividers to vanish on Highlight. */
    .segment:not(:last-child)::after {
      forced-color-adjust: none;
      --_divider: ButtonBorder;
    }

    .segment.is-active:not(:last-child)::after,
    craft-radio[checked] .segment.is-active:not(:last-child)::after {
      --_divider: Canvas;
    }

    .segment.is-last-active:not(:last-child)::after,
    craft-radio[checked] .segment.is-last-active:not(:last-child)::after {
      --_divider: Highlight;
    }
  }
`;
