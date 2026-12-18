import {css} from 'lit';
import {
  baseFieldStyles,
  baseFormControlStyles,
  baseInputWrapperStyles,
  baseComboboxStyles,
} from '../../styles/form.styles';

export default css`
  ${baseFieldStyles}

  :host {
    width: 100%;
  }

  ::slotted(.form-control) {
    ${baseComboboxStyles}
    box-sizing: border-box;
  }

  /* The dropdown sets the field's width as an inline min-width, which wins over this cap on wider fields */
  #overlay-content-node-wrapper {
    max-inline-size: min(calc(360rem / 16), calc(100vw - var(--c-spacing-lg)));
    border: 1px solid var(--c-form-control-border-color);
    border-radius: var(--c-radius-md);
    background-color: var(--c-surface-overlay);
    box-shadow: var(--c-shadow-overlay);
  }

  /* Lion gives the listbox a white background, which the overlay's own surface has to show through. */
  ::slotted([slot='listbox']) {
    background: transparent;
    display: grid;
    max-block-size: calc(200rem / 16);
    overflow: auto;
    grid-template-columns: minmax(0, 1fr);
    gap: var(--c-spacing-xs);
    padding: var(--c-spacing-sm);
  }

  .input-group__input {
    ${baseInputWrapperStyles}
  }

  :host([monospace]) .input-group__input {
    font-family: var(--c-font-mono);
    font-size: 0.9em;
  }

  .input-group__container {
    border: 0;
  }

  /*
    The chevron's padding fills the end of the field beside the clear button, so
    the whole area is a target for opening the list. It focuses the textbox, so
    it shows the textbox's cursor.
  */
  .indicator {
    position: absolute;
    inset-block: 0;
    inset-inline-end: 0;
    width: 1em;
    height: auto;
    padding-inline: calc(var(--c-input-spacing-inline) * 0.5)
      var(--c-input-spacing-inline);
  }

  :host([multiple]) .indicator {
    padding-inline-end: calc(
      var(--c-input-spacing-inline) - var(--c-spacing-xs) -
        var(--_input-border-width)
    );
  }

  :host([multiple]) .clear {
    inset-inline-end: calc(
      var(--c-input-spacing-inline) * 1.5 + 1em - var(--c-spacing-xs) -
        var(--_input-border-width)
    );
  }

  :host(:not([disabled], [readonly])) .indicator {
    cursor: text;
  }

  .clear {
    position: absolute;
    inset-block-start: 50%;
    inset-inline-end: calc(var(--c-input-spacing-inline) * 1.5 + 1em);
    transform: translateY(-50%);
  }

  .suffix {
    position: absolute;
    inset-block-start: 50%;
    inset-inline-end: calc(var(--c-input-spacing-inline) * 1.5 + 1em);
    transform: translateY(-50%);
    display: flex;
    align-items: center;
    /* clicks reach the textbox beneath */
    pointer-events: none;
  }

  :host(:not([has-suffix])) .suffix {
    display: none;
  }

  :host([has-clear-button]) .suffix {
    inset-inline-end: calc(
      var(--c-input-spacing-inline) * 1.5 + 1em + var(--c-size-control-sm)
    );
  }

  :host([has-suffix]:not([multiple])) ::slotted(.form-control) {
    padding-inline-end: calc(
      var(--c-input-spacing-inline) * 1.5 + 1em + var(--_suffix-size, 0px) +
        var(--c-spacing-sm)
    );
  }

  :host([has-suffix][has-clear-button]:not([multiple]))
    ::slotted(.form-control) {
    padding-inline-end: calc(
      var(--c-input-spacing-inline) * 1.5 + 1em + var(--c-size-control-sm) +
        var(--_suffix-size, 0px) + var(--c-spacing-sm)
    );
  }

  .prefix {
    position: absolute;
    inset-block-start: 50%;
    inset-inline-start: var(--c-input-spacing-inline);
    transform: translateY(-50%);
    pointer-events: none;
  }

  .prefix--indicator {
    display: flex;
  }

  :host([has-clear-button]:not([multiple])) ::slotted(.form-control) {
    padding-inline-end: calc(
      var(--c-input-spacing-inline) * 1.5 + 1em + var(--c-size-control-sm)
    );
  }

  :host([has-prefix-icon]) ::slotted(.form-control) {
    padding-inline-start: calc(var(--c-input-spacing-inline) * 1.5 + 1em);
  }

  :host([multiple]) .input-group__input {
    ${baseFormControlStyles}
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--c-spacing-xs);
    padding: var(--c-spacing-xs);
  }

  :host([multiple]) .input-group__input:has(.combobox__textbox:focus-within) {
    outline: var(--c-focus-outline-width) var(--c-focus-outline-style)
      var(--c-color-focus-outline);
    outline-offset: var(--c-focus-outline-offset);
  }

  /* The textbox is the .form-control here, so it carries the ring itself */
  :host(:not([multiple])) ::slotted(.form-control:focus-within) {
    outline: var(--c-focus-outline-width) var(--c-focus-outline-style)
      var(--c-color-focus-outline);
    outline-offset: var(--c-focus-outline-offset);
  }

  :host([multiple][invalid]) .input-group__input {
    border-color: var(--c-color-danger-border-loud);
  }

  .combobox__textbox {
    position: relative;
    flex: 1;
    min-width: 0;
  }

  :host([multiple]) {
    --_textbox-min-width: 3rem;
  }

  :host([multiple][clearable]) {
    --_textbox-min-width: calc(3rem + var(--c-size-control-sm));
  }

  :host([multiple]) .combobox__textbox {
    min-width: var(--_textbox-min-width);
  }

  @supports (field-sizing: content) {
    :host([multiple]) .combobox__textbox {
      min-width: auto;
    }

    :host([multiple]) ::slotted(.form-control) {
      field-sizing: content;
      min-width: var(--_textbox-min-width);
    }
  }

  :host([multiple]) ::slotted(.form-control) {
    height: calc(
      var(--c-input-height, var(--c-size-control-md)) - 2 *
        (var(--c-spacing-xs) + var(--_input-border-width))
    );
    min-height: 0;
    padding-inline-start: 0;
    border: 0;
    background: transparent;
    box-shadow: none;
    /* Important so the page's global focus ring can't ring the textbox inside the field's */
    outline: none !important;
  }

  ::slotted([slot='selection']) {
    display: contents;
    list-style: none;
  }

  .combobox__footer {
    padding-inline: var(--c-spacing-md);
    padding-block: var(--c-spacing-sm);
    font-size: 0.85em;
    color: var(--c-text-quiet);
    border-block-start: 1px solid var(--c-color-neutral-border-quiet);
  }
`;
