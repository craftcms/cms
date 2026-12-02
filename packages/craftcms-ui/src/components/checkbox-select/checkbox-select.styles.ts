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
    font-weight: bold;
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

  .row[data-drop]::before {
    --_offset: calc(var(--_gap) / -2 - var(--c-drop-line-size) / 2);
    content: '';
    position: absolute;
    inset-inline: 0;
    border-block-start: var(--c-drop-line-size) solid var(--c-drop-line-color);
    pointer-events: none;
  }

  .row[data-drop='before']::before {
    inset-block-start: var(--_offset);
  }

  .row[data-drop='after']::before {
    inset-block-end: var(--_offset);
  }

  @media (forced-colors: active) {
    .row[data-drop]::before {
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
