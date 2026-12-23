import {css} from 'lit';

export default css`
  :host {
    --_size: var(--size, 24px);
  }

  .wrapper {
    display: inline-flex;
    justify-content: center;
  }

  .wrapper:focus-visible {
    outline: var(--c-focus-outline-width) solid var(--c-color-focus-outline);
    outline-offset: var(--c-focus-outline-offset);
  }

  .hidden {
    display: none;
  }

  @keyframes rotator {
    0% {
      transform: rotate(0);
    }

    100% {
      transform: rotate(1turn);
    }
  }

  .spinner {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    width: var(--_size);
    height: var(--_size);
  }

  .spinner:before {
    display: block;
    content: '';
    font-size: 0;
    animation: rotator 0.7s linear infinite;
    box-sizing: border-box;
    width: 100%;
    height: 100%;
    border-radius: 50%;
    border: var(--c-spinner-stroke-width, 2px) solid transparent;
    border-inline-end-color: currentcolor;
    border-block-end-color: currentcolor;
    opacity: 0.8;
  }

  /* Forced colors would paint the transparent borders too, closing the ring. */
  @media (forced-colors: active) {
    .spinner:before {
      forced-color-adjust: none;
      border-color: Canvas;
      border-inline-end-color: CanvasText;
      border-block-end-color: CanvasText;
      opacity: 1;
    }
  }

  @media (prefers-reduced-motion: reduce) {
    .spinner:before {
      animation: none;
    }
  }
`;
