import type {Luminance} from '@craftcms/ui/components/card/cover';

/** An image to compare, with the details to compare it by. */
export interface ComparedImage {
  /** Unique among the images compared with the first one. */
  key: string | number;
  /** Names the image: its menu item, its link and its column. */
  title: string;
  /**
   * Its alternative text, as its author wrote it. Without it, the image has
   * none: its column's header already names it, and text made up from its
   * title or filename wouldn't say what it shows (ATAG B.2.3.2).
   */
  alt?: string | null;
  /**
   * Whether it doesn't look like a copy of the first image, which is told to
   * screen readers only. `null` or missing when it isn't known, as for the
   * first image itself.
   */
  looksDifferent?: boolean | null;
  /** Its preview, or `null` when there's none to show. */
  src: string | null;
  /** A page about it, which its column's header links to, in a new window. */
  url?: string | null;
  /**
   * How light its regions are, as an asset's `analysis.colors.luminance`
   * holds them, which picks the slider's divider's tone. `null` or missing
   * when it isn't known, which draws it for dark images.
   */
  luminance?: Luminance | null;
  /** Its details' values, by key. One that's missing or `null` is left blank, and isn't compared. */
  details: Record<string, string | null | undefined>;
}

/** A detail to compare images by, in its own row. */
export interface ComparedDetail {
  key: string;
  label: string;
  /**
   * Whether the row is marked when the two values differ. Off for details
   * that tell copies apart without making them different, such as when
   * each was uploaded.
   */
  compared?: boolean;
  /**
   * Whether its values are written from the formatting locale's patterns, such
   * as dates, so they're marked with its language when it isn't the control
   * panel's and they contain words.
   */
  formatted?: boolean;
}

export type ImageComparisonView = 'sideBySide' | 'slider';
