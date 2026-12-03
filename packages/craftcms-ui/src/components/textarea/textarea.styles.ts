import {css} from 'lit';
import {baseFormControlStyles} from '@src/styles/form.styles';

export default css`
  :host([monospace]) ::slotted([slot='input']) {
    font-family: var(--c-font-mono, monospace) !important;
    font-size: var(--c-text-sm);
  }

  ::slotted(label) {
    font-weight: var(--font-weight-semibold, 600);
  }

  ::slotted([slot='input']) {
    ${baseFormControlStyles}
    padding-block: var(--_spacing-block);
    line-height: var(--leading-normal);
    resize: vertical;
  }

  :host {
    --_spacing-block: var(--c-textarea-spacing-block, var(--c-spacing-md));
  }

  @supports (field-sizing: content) {
    /* Matches the selector that makes the textarea content-box. */
    .input-group__container > .input-group__input ::slotted([slot='input']) {
      box-sizing: border-box;
      --_block-offset: calc(
        2 * (var(--_spacing-block, 0px) + var(--_input-border-width, 0px))
      );
      field-sizing: content;
      min-block-size: calc(var(--_rows) * 1lh + var(--_block-offset));
      max-block-size: calc(var(--_max-rows) * 1lh + var(--_block-offset));
      /* Scrolls once it stops growing, even where the page hides overflow. */
      overflow-y: auto !important;
    }
  }

  .input-group__container
    > .input-group__input:has(> .chars-left)
    ::slotted([slot='input']) {
    --_chars-left-room: calc(1lh + var(--c-spacing-sm));
    --_block-offset: calc(
      2 * (var(--_spacing-block, 0px) + var(--_input-border-width, 0px)) +
        var(--_chars-left-room)
    );
    padding-block-end: calc(var(--_spacing-block) + var(--_chars-left-room));
    padding-inline-end: var(--c-input-spacing-inline);
  }

  .input-group__input > .chars-left {
    --_chars-left-inset: calc(
      var(--c-input-spacing-inline) + var(--c-form-control-border-width)
    );
    inset-block-end: var(--_chars-left-inset);
    inset-inline-end: var(--_chars-left-inset);
    block-size: auto;
    line-height: 1;
  }

  @supports (text-box: trim-both cap alphabetic) {
    .input-group__container
      > .input-group__input:has(> .chars-left)
      ::slotted([slot='input']) {
      --_chars-left-room: calc(1cap + var(--c-spacing-sm));
    }

    .input-group__input > .chars-left > [aria-hidden] {
      text-box: trim-both cap alphabetic;
    }
  }
`;
