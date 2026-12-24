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
    --_gap: var(--c-checkbox-group-spacing, var(--c-spacing-sm));
    display: grid;
    gap: var(--_gap);
    justify-self: stretch;
  }

  :host([presentation='add-menu']) .items {
    --_gap: var(--c-spacing-xs);
  }

  .row {
    position: relative;
    display: flex;
    align-items: center;
    column-gap: var(--c-spacing-sm);
  }

  .row ::slotted(*) {
    flex: 1;
    min-width: 0;
  }

  .row--dragging {
    opacity: var(--c-drag-source-opacity);
  }

  /* A drop line, as the control panel's \`cp-drop-line\` draws it: a ring at
     its start, sticking out half its width, and the line from there. */
  .row[data-drop]::before,
  .row[data-drop]::after {
    --_terminal: var(--c-drop-line-terminal-size);
    --_offset: calc(var(--_gap) / -2 - var(--_terminal) / 2);
    content: '';
    position: absolute;
    box-sizing: border-box;
    block-size: var(--_terminal);
    border: 0 solid var(--c-drop-line-color);
    pointer-events: none;
  }

  .row[data-drop]::before {
    inset-inline-start: calc(var(--_terminal) / -2);
    inline-size: var(--_terminal);
    border-width: var(--c-drop-line-size);
    border-radius: 50%;
  }

  .row[data-drop]::after {
    inset-inline: calc(var(--_terminal) / 2) 0;
    block-size: calc(var(--_terminal) / 2 + var(--c-drop-line-size) / 2);
    border-block-end-width: var(--c-drop-line-size);
  }

  .row[data-drop='before']::before,
  .row[data-drop='before']::after {
    inset-block-start: var(--_offset);
  }

  .row[data-drop='after']::before {
    inset-block-end: var(--_offset);
  }

  .row[data-drop='after']::after {
    inset-block-end: calc(
      var(--_offset) + var(--_terminal) / 2 - var(--c-drop-line-size) / 2
    );
  }

  @media (forced-colors: active) {
    .row[data-drop]::before,
    .row[data-drop]::after {
      border-color: Highlight;
    }
  }

  .handle {
    flex: none;
    color: var(--c-text-quiet);
  }

  .row__label {
    display: grid;
    min-width: 0;
  }

  .row__info {
    color: var(--c-text-quiet);
    font-size: var(--c-text-sm);
  }

  .remove {
    flex: none;
  }
`;
