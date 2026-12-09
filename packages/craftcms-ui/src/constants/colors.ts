import {paletteColors, semanticColors} from './colors.data';

type PaletteColor = (typeof paletteColors)[number];

/**
 * Named color map (label → palette color), combining the raw palette and
 * semantic meanings from the shared {@link ./colors.data} source.
 */
type NamedColors = {
  readonly [K in PaletteColor as Capitalize<K>]: K;
} & {
  readonly [
    K in keyof typeof semanticColors as Capitalize<K>
  ]: (typeof semanticColors)[K];
} & StatusColors;

/** Status names mapped to palette colors. Status dots take `statusFill()` instead. */
type StatusColors = {
  /** @deprecated Use `statusFill('pending')`. */
  readonly Pending: 'sky';
  /** @deprecated Use `statusFill('off')`. */
  readonly Off: 'red';
  /** @deprecated Use `statusFill('suspended')`. */
  readonly Suspended: 'red';
  /** @deprecated Use `statusFill('expired')`. */
  readonly Expired: 'red';
  /** @deprecated Use `statusFill('disabled')`. */
  readonly Disabled: 'gray';
  /** @deprecated Use `statusFill('inactive')`. */
  readonly Inactive: 'gray';
  /** @deprecated Use `statusFill('on')`. */
  readonly On: 'teal';
};

const statusColors: StatusColors = {
  Pending: 'sky',
  Off: 'red',
  Suspended: 'red',
  Expired: 'red',
  Disabled: 'gray',
  Inactive: 'gray',
  On: 'teal',
};

const capitalize = (value: string): string =>
  value.charAt(0).toUpperCase() + value.slice(1);

export const Color = {
  ...Object.fromEntries(
    paletteColors.map((color) => [capitalize(color), color])
  ),
  ...Object.fromEntries(
    Object.entries(semanticColors).map(([name, color]) => [
      capitalize(name),
      color,
    ])
  ),
  ...statusColors,
} as NamedColors;

/** All valid color values (the palette). */
export const colors: PaletteColor[] = [...paletteColors];

export type ColorKey = keyof NamedColors;
export type ColorValue = PaletteColor;
