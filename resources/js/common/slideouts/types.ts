import type {InjectionKey} from 'vue';
import type {InertiaPageComponent} from '@/bootstrap/inertia-pages';
import type {ScreenPageProps} from '@/common/composables/screen';

export interface SlideoutInstance {
  id: string;
  /** Overrides `--slideout-width` for this panel. Any CSS length. */
  width: string | null;
  /**
   * Sent as `X-Craft-Container-Id`. The server namespaces the screen's inputs
   * against it, so two slideouts of the same screen don't collide.
   */
  containerId: string;
  href: string;
  component: InertiaPageComponent | null;
  props: ScreenPageProps;
  loading: boolean;
  error: string | null;
  /** Refocused when the panel closes, unless {@link returnFocus} says otherwise. */
  opener: HTMLElement | null;
  /** See {@link OpenSlideoutOptions.returnFocus}. */
  returnFocus?: SlideoutReturnFocus;
  /** See {@link OpenSlideoutOptions.onSaved}. */
  onSaved: ((result: SlideoutSaveResult) => void) | null;
  /** See {@link OpenSlideoutOptions.onClosed}. */
  onClosed: (() => void) | null;
  /** See {@link OpenSlideoutOptions.confirmClose}. */
  confirmClose?: () => boolean;
  /** See {@link OpenSlideoutOptions.beforeClose}. */
  beforeClose?: () => Promise<boolean | void>;
  /** Whether the panel is waiting on its `beforeClose` to close. */
  closing?: boolean;
  /** Derivative owner for a nested element being edited within its owner's draft. */
  nestedOwnerId?: number;
  /** Called immediately before saving, never just for opening the editor. */
  prepareNestedOwner?: () => Promise<number | undefined>;
}

export interface SlideoutReloadOptions {
  /**
   * Keep the screen mounted, with the state it holds, and only replace its
   * props. A failed load then rejects, leaving the screen as it was.
   */
  preserveState?: boolean;
  /** Fetches this screen instead, from now on. */
  href?: string;
}

export interface SlideoutSaveResult {
  /** Whatever the controller returned for the saved record, if anything. */
  data?: ScreenPageProps;
  /**
   * True for an autosaved draft rather than a finished save.
   *
   * The panel stays open and keeps saving as the user types, so an opener that
   * refreshes on this should debounce and must not treat it as "done".
   */
  draft?: boolean;
}

export type SlideoutReturnFocus = (
  opener: HTMLElement | null
) => HTMLElement | null | undefined;

export interface OpenSlideoutOptions {
  /** Save this nested element into the specified derivative owner, never its canonical owner. */
  nestedOwnerId?: number;
  prepareNestedOwner?: () => Promise<number | undefined>;
  /** Element to refocus on close. Defaults to whatever had focus at open time. */
  opener?: HTMLElement | null;
  /**
   * Decides where focus goes when the panel closes, called with the opener.
   *
   * Only needed for a target other than the opener. When it's unset or returns
   * nothing that can take focus, focus goes to the opener, then to the button
   * of the menu the opener sat in once that has closed, then to the panel the
   * opener was in.
   */
  returnFocus?: SlideoutReturnFocus;
  /**
   * Width for this panel, as any CSS length (`'40rem'`, `'70vw'`, …).
   *
   * Defaults to `--slideout-width`, which can be set globally on `:root` to
   * change every slideout at once.
   */
  width?: string;
  /**
   * Called when the screen saves, before the panel closes.
   *
   * Registering one also takes over refreshing: without it a save reloads the
   * whole page behind the panel, which is the only thing a slideout opened
   * from an arbitrary place can safely do. Openers that know what changed
   * should say so here and refresh just that.
   */
  onSaved?: (result: SlideoutSaveResult) => void;
  /** Called once the panel is gone, however it was closed. */
  onClosed?: () => void;
  /**
   * Whether closing the panel should ask first, even though its screen has no
   * unsaved changes. For openers that discard something when it closes.
   */
  confirmClose?: () => boolean;
  /**
   * Called when the user closes the panel, after any prompt and before it
   * closes. The panel stays open while it runs, and stays open if it resolves
   * with false. Forced closes skip it.
   */
  beforeClose?: () => Promise<boolean | void>;
}

export interface SlideoutController {
  readonly instance: SlideoutInstance;
  /**
   * Close the panel. Prompts when there are unsaved changes; pass
   * `{force: true}` for a close that follows a successful save.
   */
  close(options?: {force?: boolean}): void;
  /**
   * Fetch the panel's screen again. Pass `{preserveState: true}` to keep the
   * screen mounted and hand it the new props, as an Inertia visit that
   * preserves state does, rather than showing a spinner in its place.
   */
  reload(options?: SlideoutReloadOptions): Promise<void>;
  /**
   * Report a successful save to whoever opened the panel.
   *
   * Returns `false` when nobody was listening, which is the caller's cue to
   * fall back to reloading the page behind.
   *
   * Call this *before* {@link close} — closing drops the panel from the store,
   * and its handler with it.
   */
  saved(result?: SlideoutSaveResult): boolean;
  /**
   * Whether the panel covers a preview's editor, as a view nested in it: it
   * goes back to the editor rather than closing.
   */
  readonly coversPreviewEditor?: boolean;
  /**
   * Whether the screen's footer offers only workflow actions, leaving out its
   * saves and Cancel, as where its drafts are autosaved and applied elsewhere.
   */
  readonly workflowActionsOnly?: boolean;
  /**
   * Whether the screen is docked in place, as beside a preview, rather than
   * in a panel. Its notices then sit above its footer, as Live Preview's do.
   */
  readonly docked?: boolean;
}

export const SlideoutControllerKey: InjectionKey<SlideoutController> =
  Symbol('slideoutController');
