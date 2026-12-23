import {css} from 'lit';

/**
 * The heights of controls that can share a row, for components to read. Each
 * is a multiple of `--c-form-control-height` when that's set, and is otherwise the
 * size's own `--c-size-control-*` token.
 */
export const controlHeightStyles = css`
  :host {
    --_control-md: var(--c-form-control-height, var(--c-size-control-md));
    /* These are invalid without a control height, which leaves the tokens. */
    --_scaled-control-xs: calc(var(--c-form-control-height) * 0.5);
    --_scaled-control-sm: calc(var(--c-form-control-height) * 0.75);
    --_scaled-control-lg: calc(var(--c-form-control-height) * 1.375);
    --_control-xs: var(--_scaled-control-xs, var(--c-size-control-xs));
    --_control-sm: var(--_scaled-control-sm, var(--c-size-control-sm));
    --_control-lg: var(--_scaled-control-lg, var(--c-size-control-lg));
  }
`;
