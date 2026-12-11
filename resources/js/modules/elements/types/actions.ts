/**
 * A `BulkActionsBar` menu/status item, as a primitive descriptor rather than a
 * fully-built `ActionItem` — the bar itself fills in the selection (under
 * `idsField`) and any shared `actionContext` before performing, so the
 * request, confirm dialog, spinner, and feedback all come from the built-in
 * `runAction()` primitives rather than bespoke code. Not element-specific:
 * `action.body` is whatever the target endpoint expects, element index or not.
 */
export interface BulkActionItem {
  type?: 'button';
  /** A stable id for singling out specific actions (e.g. matching one across renders). */
  key: string;
  /** The action's trigger/button label. */
  label: string;
  /** Whether the action is destructive (delete-like); drives danger styling. */
  destructive?: boolean;
  /** Color variant (e.g. `'danger'`). */
  variant?: string;
  /** Disabled actions (e.g. interactive ones not yet ported to Vue). */
  disabled?: boolean;
  /** `false` if only performable on a single selected row (mirrors the legacy `bulk: false` trigger setting). Omitted when bulk-capable. */
  bulk?: boolean;
  /** Limits the action to real elements or synthetic asset-folder rows. Meaningless outside an element index. */
  appliesTo?: 'elements' | 'folders';
  /** A colored status dot before the label — `craft-indicator`'s own `fill` values. Only meaningful in a `statuses` list. */
  fill?: string;
  /**
   * An imperative alternative to `action`, for a caller that needs to do more
   * than post-and-refresh (optimistic local removal, say). Takes priority
   * over `action` when both are given.
   */
  onClick?: (event: Event) => void;
  /** The most selected elements the action is performed on within the request. */
  syncLimit?: number;
  /** Whether the action can run from a queue job, for more elements than `syncLimit`. */
  queueable?: boolean;
  /** Row capability that every selected element must expose as truthy. */
  selectionAttribute?: keyof ElementCapabilities;
  /** How many rows must be selected for the action, when it takes an exact number, such as Compare's two. */
  selectionCount?: number;
  /** Whether the selected elements' deletion blockers are shown before the action is performed, as Delete's are. */
  deletionBlockers?: boolean;
  /** The primitive action descriptor. Ignored when `onClick` is set; absent for disabled/placeholder items. */
  action?:
    | {
        type: 'event';
        name: string;
        detail?: UiValues;
      }
    | {
        type: 'http' | 'download';
        method?: 'GET' | 'POST' | 'PATCH' | 'DELETE';
        url: string;
        body?: UiValues;
        confirm?: string;
      }
    | {
        type: 'clipboard';
        value: string;
      };
}

/** A heading over a run of `BulkActionItem`s, for `actions`/`statuses`. */
export interface BulkActionGroup {
  type: 'group';
  heading?: string;
  items: Array<BulkActionItem>;
}

export type BulkAction = BulkActionItem | BulkActionGroup | ActionItemDisplay;
export type BulkActionParams = Record<string, unknown>;

export interface ElementCapabilities {
  copyable: boolean;
  duplicatable: boolean;
  deletable: boolean;
  /** The element can be shown on the Compare screen. */
  comparable?: boolean;
  /** Asset rows: the file can be renamed or moved. Entry rows: the entry can be moved to another section. */
  movable?: boolean;
  /** Asset rows: the file can be replaced with an upload. */
  replaceable?: boolean;
  /** Asset rows: the image can be opened in the image editor. */
  imageEditable?: boolean;
  /** Asset rows: the file has a public URL. */
  hasUrl?: boolean;
}

export function selectionAllows(
  item: BulkActionItem,
  elements: ReadonlyArray<ElementActionSelection>
): boolean {
  const attribute = item.selectionAttribute;

  return (
    !attribute ||
    elements.every((element) => element.capabilities?.[attribute] === true)
  );
}

export interface ElementActionSelection {
  id: string | number;
  capabilities?: Partial<ElementCapabilities>;
  type?: string;
  siteId?: number | null;
  entryTypeId?: number | null;
  ownerId?: number | null;
  fieldId?: number | null;
  draftId?: number | null;
  revisionId?: number | null;
  /** The element's field layout ID, on rows that can be compared. */
  fieldLayoutId?: number | null;
  data?: {entryTypeId?: number | null};
  cardAttributes?: {
    data?: Record<string, unknown>;
  };
}

export type RunBulkAction = (overrides?: BulkActionParams) => Promise<boolean>;

export type PerformBulkAction = (
  item: BulkActionItem,
  run: RunBulkAction
) => Promise<void>;

export interface BulkActionEventDetail {
  elementIds: ReadonlyArray<string | number>;
  elementType: string;
  trigger: HTMLElement;
}
import type {ActionItemDisplay} from '@/common/types';
import type {UiValues} from '@/modules/ui/types';
