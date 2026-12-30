import {css, type CSSResult} from 'lit';

/**
 * The outline and fill of a slide picker's track, the element around its
 * segments. Two boxes the size of the track draw them: `::before` the filled
 * run and `::after` the rest, each clipped to its own part, which ends or
 * starts `--_split` from the track's inline start. Their rounded edges have
 * the same geometry, so they land on the same device pixels at any zoom or
 * display scaling. They're clipped only where they meet: at the other sides the
 * clip is a pixel out, as it isn't rounded to device pixels like the outline is,
 * and would shave it. Style each box's `border-color` and `background-color`.
 */
export function segmentTrackStyles(track: CSSResult): CSSResult {
  return css`
    ${track} {
      position: relative;
      isolation: isolate;
    }

    ${track}::before, ${track}::after {
      content: '';
      position: absolute;
      inset: 0;
      z-index: -1;
      box-sizing: border-box;
      border: 1px solid;
      border-radius: var(--c-radius-sm);
    }

    ${track}::before {
      clip-path: inset(-1px calc(100% - var(--_split)) -1px -1px);
    }

    ${track}::after {
      clip-path: inset(-1px -1px -1px var(--_split));
    }

    :host(:dir(rtl)) ${track}::before {
      clip-path: inset(-1px -1px -1px calc(100% - var(--_split)));
    }

    :host(:dir(rtl)) ${track}::after {
      clip-path: inset(-1px var(--_split) -1px -1px);
    }
  `;
}

/**
 * The line between two segments, for a segment's `::after`. It's drawn in
 * `--_divider` over the segment's last pixel, inside the track's outline.
 *
 * It's a border because browsers round a border's width down to whole device
 * pixels, so at any zoom or display scaling all the lines are as thick as the
 * outline. A 1px wide box has each edge rounded on its own, which makes some a
 * device pixel thicker than others.
 */
export const segmentDividerStyles = css`
  content: '';
  position: absolute;
  inset-block: 1px;
  inset-inline-end: 0;
  border-inline-end: 1px solid var(--_divider);
`;
