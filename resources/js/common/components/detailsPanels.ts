/**
 * A panel of a screen’s details column, and its trigger in the rail. The
 * `ScreenPanel` that added it renders the panel itself.
 */
export interface DetailsPanel {
  id: string;
  label: string;
  /** The heading's id, which names the panel and takes focus when it opens. */
  headingId: string;
  icon: string;
  /** SVG markup shown in place of `icon`, such as a plugin's own icon. */
  iconSvg?: string;
  /** Show the label's first letter instead of the icon. */
  initialIcon?: boolean;
  order?: number;
  /**
   * Whether its tab is pinned to the bottom of the rail, apart from the tabs
   * at the top. Such a panel comes last, by its `order`.
   */
  atRailEnd?: boolean;
  /** The color its tab’s icon takes in place of the rail’s, such as Ask AI’s violet. */
  iconColor?: string;
  /** A status shown in the panel header. */
  statusData?: DetailsPanelStatus | null;
  /** Something in the panel that needs attention, which its trigger marks so it's noticed while the panel is closed. */
  alert?: string | null;
  /**
   * Whether the panel belongs to the shell rather than a page, so it stays
   * from page to page. A page’s details column opens on the page’s own first
   * panel rather than one of these.
   */
  persistent?: boolean;
  /** Left closed when the page opens, so the column only opens on it when asked to. */
  closedByDefault?: boolean;
  /** Whether the panel scrolls its own content, so its body doesn't scroll or keep room for a scrollbar. */
  scrollsItself?: boolean;
  /** What gets focus when the panel is opened from its trigger. Defaults to its heading. */
  initialFocus?: () => HTMLElement | null | undefined;
  /** Left out of the command palette's panels, for a panel it offers its own way into. */
  unlistedInPalette?: boolean;
  /**
   * Leaves the panel out of the rail, for one its page opens and closes. It's
   * never opened by default, and doesn't affect how the next page opens.
   */
  withoutTrigger?: boolean;
}

export interface DetailsPanelStatus {
  label: string;
  indicator: string;
}

/** The details column sliding open or shut. */
export interface DetailsColumnSlide {
  /** Settles once it's done, or cancelled. */
  finished: Promise<void>;
  cancel(): void;
  reverse(): void;
}
