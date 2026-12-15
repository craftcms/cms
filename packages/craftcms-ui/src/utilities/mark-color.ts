import {Color, colors} from '@src/constants/colors';
import {variants} from '@src/constants/variants';

/** A mark's color when none is given, the ambient colorable's. */
export const defaultMarkColor = 'var(--c-color-border-normal)';

/**
 * The color for a small mark, such as a status dot or an icon, named by a
 * palette or variant name, or `accent`. Marks take the normal border stop,
 * which keeps 3:1 against the page in every color, where a pale solid
 * wouldn't. White and black keep their fill. Any other value is used as given.
 */
export function markColor(color: string): string {
  if (color === Color.White || color === Color.Black) {
    return `var(--c-color-${color}-fill-loud)`;
  }

  if (
    color === 'accent' ||
    (colors as string[]).includes(color) ||
    (variants as string[]).includes(color)
  ) {
    return `var(--c-color-${color}-border-normal)`;
  }

  return color;
}
