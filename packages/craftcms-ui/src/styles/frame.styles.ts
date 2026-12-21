import {css} from 'lit';

/**
 * The frame `craft-card` and `craft-pane` share: the border, corners and
 * shadow, a header bar, a body, and a footer, each with its own inset.
 *
 * It sets their shape, not their paint. Each component declares the private
 * vars below on its `.frame` element, from its own public custom properties,
 * and keeps its colors and backgrounds in its own stylesheet, which comes
 * after this one so it can still override any of these rules.
 *
 * - `--_frame-border-width`, `--_frame-border-style`, `--_frame-border-color`
 * - `--_frame-radius`, `--_frame-shadow`
 * - `--_frame-divider-color`: the lines between the header, body, and footer
 * - `--_frame-header-inset`: the header's inline padding
 * - `--_frame-header-inset-block`: the header's block padding; by default,
 *   enough to make it a header bar's height around a small button
 * - `--_frame-body-inset-inline`, `--_frame-body-inset-block`
 * - `--_frame-footer-inset-inline`, `--_frame-footer-inset-block`
 */
export default css`
  .frame {
    border-width: var(--_frame-border-width, 1px);
    border-style: var(--_frame-border-style, solid);
    border-color: var(--_frame-border-color, transparent);
    border-radius: var(--_frame-radius, var(--c-radius-md));
    box-shadow: var(--_frame-shadow, none);
  }

  /* Room for a small button, like other header bars, so a header is the same
     height with or without actions. With the frame's top border and the
     header's own bottom border, it's a header bar's height. */
  .frame__header {
    --_header-height: calc(
      var(--c-size-header) - var(--_frame-border-width, 1px)
    );
    display: flex;
    justify-content: space-between;
    align-items: center;
    box-sizing: border-box;
    min-block-size: var(--_header-height);
    padding-inline: var(--_frame-header-inset);
    padding-block: var(
      --_frame-header-inset-block,
      max(
        0px,
        calc((var(--_header-height) - 1px - var(--c-size-control-sm)) / 2)
      )
    );
    border-block-end: 1px solid var(--_frame-divider-color);
  }

  .frame__body {
    padding-inline: var(--_frame-body-inset-inline);
    padding-block: var(--_frame-body-inset-block);
  }

  .frame__footer {
    padding-inline: var(--_frame-footer-inset-inline);
    padding-block: var(--_frame-footer-inset-block);
    border-block-start: 1px solid var(--_frame-divider-color);
  }
`;
