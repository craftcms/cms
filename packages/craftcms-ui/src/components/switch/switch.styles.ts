import {css} from 'lit';
export default css`
  :host {
    --_switch-height: var(--c-size-control-sm);
    display: grid;
  }

  :host([size='small']) {
    --_switch-height: var(--c-size-control-xs);
  }

  .form-field__group-two--switch {
    display: flex;
    flex-direction: column;
    align-items: flex-start;
    justify-content: center;
  }

  .input-group {
    display: inline-flex;
    align-items: flex-start;
  }

  ::slotted(label) {
    font-weight: 600;
  }

  .state-label {
    display: block;
    margin-block-start: calc((var(--_switch-height) - 1lh) / 2);
    margin-inline-start: var(--c-spacing-md);
    cursor: pointer;
    user-select: none;
  }

  ::slotted([slot='state-description']) {
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip: rect(0 0 0 0);
    clip-path: inset(50%);
    white-space: nowrap;
  }
`;
