import {css} from 'lit';
import visuallyHiddenStyles from '@src/styles/visually-hidden.styles.js';

export default css`
  ${visuallyHiddenStyles}

  :host {
    display: block;
  }

  :host([hidden]) {
    display: none;
  }

  .label {
    margin-block-end: var(--c-spacing-sm);
    font-weight: 600;
  }

  .group {
    display: grid;
    justify-items: start;
    gap: var(--c-checkbox-group-spacing, var(--c-spacing-sm));
  }

  ::slotted(.all) {
    font-weight: bold;
  }

  .items {
    display: grid;
    gap: var(--c-checkbox-group-spacing, var(--c-spacing-sm));
    justify-self: stretch;
  }

  :host([presentation='add-menu']) .items {
    gap: var(--c-spacing-xs);
  }

  /* Buttons center on the option's first line, whose height is --_line. */
  .row {
    --_line: 1lh;
    position: relative;
    display: flex;
    align-items: start;
    column-gap: var(--c-spacing-sm);
  }

  .row ::slotted(*) {
    flex: 1;
    min-width: 0;
  }

  .row--dragging {
    opacity: 0.4;
  }

  .row[data-drop]::before {
    content: '';
    position: absolute;
    inset-inline: 0;
    border-block-start: calc(2rem / 16) solid
      var(--c-color-accent-fill-loud, #2563eb);
    pointer-events: none;
  }

  .row[data-drop='before']::before {
    inset-block-start: calc(var(--c-spacing-xs) * -1);
  }

  .row[data-drop='after']::before {
    inset-block-end: calc(var(--c-spacing-xs) * -1);
  }

  /* Rows here are as tall as their buttons. */
  :host([presentation='add-menu']) .row {
    --_line: var(--c-size-control-sm);
  }

  .handle {
    display: flex;
    flex: none;
    align-items: center;
    block-size: var(--_line);
    color: var(--c-text-quiet);
  }

  .row__label {
    min-width: 0;
    /* Whole pixels, since text would snap to one and its icons wouldn't. */
    padding-block: round(down, (var(--_line) - 1lh) / 2, 1px)
      round(up, (var(--_line) - 1lh) / 2, 1px);
  }

  /* Inline, so the buttons can be positioned at the end of its last line. */
  .row__heading {
    position: relative;
  }

  /*
   * The name reserves its buttons' space, and they're positioned there, so they
   * can't wrap away from its last word or make the line taller.
   */
  .row__name:has(+ .row__actions) {
    padding-inline-end: calc(var(--c-spacing) * 7);
  }

  .row__name:has(+ .row__actions > craft-info-icon + .remove) {
    padding-inline-end: calc(var(--c-spacing) * 13);
  }

  .row__actions {
    position: absolute;
    inset-block-end: 0;
    inset-inline-end: 0;
    display: flex;
    align-items: center;
    transform: translateY(calc((1lh - 1em) / 2));
  }

  .row__help-text {
    color: var(--c-text-quiet);
    font-size: var(--c-text-sm);
  }

  /*
   * The X is narrower than the info icon, so it's shifted to leave the same
   * space before it: after the name, or after an info icon.
   */
  .remove {
    position: relative;
    inset-inline-end: 2px;
    flex: none;
  }

  craft-info-icon + .remove {
    inset-inline-end: 4px;
  }

  /* Where they overlap, the info icon is pressed; Remove makes up for it here. */
  .row__actions > craft-info-icon {
    z-index: 1;
  }

  craft-info-icon + .remove::after {
    content: '';
    position: absolute;
    inset-block: 0;
    inset-inline-start: 100%;
    inline-size: 5px;
  }
`;
