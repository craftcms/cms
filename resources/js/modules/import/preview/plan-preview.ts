/**
 * What running an import plan would do, step by step, without saving anything.
 * The server is posted the step as the form has it, so the preview follows
 * unsaved changes.
 */
import {actionClient, Color, t, type ColorValue} from '@craftcms/ui';
import {
  previewItem as previewItemAction,
  previewStep as previewStepAction,
} from '@actions/Import/ImportPlansController';
import type {
  CompareRow,
  CompareSide,
  CompareSidePayload,
} from '@/modules/elements/compareLayout';
import type {ImportStep} from '@/modules/import/mapping/types';

export type PreviewResult = 'new' | 'update' | 'unchanged' | 'skip' | 'problem';

/** A button at the end of an item's row. */
export interface ItemAction {
  icon: string;
  /** What it says to its tooltip. */
  tooltip: string;
  /** What it says to screen readers, naming the item. */
  label: string;
  onClick: () => void;
  /** Whether it's busy getting what it shows. */
  loading?: boolean;
}

/** An item as a table of results lists it. */
export interface ItemResultRow {
  result: PreviewResult;
  title: string | null;
  /** The values it was matched on, by match key. */
  match: Record<string, string>;
  /** What kept it from importing, listed under its title. */
  problems?: string[];
}

export interface PreviewItem {
  /** The item's position in the step's data. */
  index: number;
  result: PreviewResult;
  title: string | null;
  /** The values it was matched on, by destination handle. */
  match: Record<string, string>;
  errors: string[];
}

export interface StepPreview {
  /** Why the step can't be previewed, if it can't. */
  error: string | null;
  /** How many of the step's items were previewed, from the first. */
  total?: number;
  /** How many of the step's items pass its row filter, which can be more than were previewed. */
  itemCount?: number;
  /** How many of the step's items its row filter skips, which aren't previewed. */
  filtered?: number;
  /** How many items are still being previewed; asking again previews more of them. */
  pending?: number;
  /** How many items have each result. */
  counts?: Record<PreviewResult, number>;
  /** The listed page's index, of the items with the result asked for, which is the last page when one past it was asked for. */
  page?: number;
  pageSize?: number;
  /** How many of the items paged through would change their elements, which are the ones with something to compare. */
  previewable?: number;
  /** How many of those come before the listed page. */
  previewableBefore?: number;
  matchColumns?: Array<{key: string; label: string}>;
  items?: PreviewItem[];
}

export interface ItemComparison {
  from: CompareSidePayload;
  to: CompareSidePayload;
  rows: CompareRow[];
  badged: Record<CompareSide, boolean>;
  /** The edit page of the element the item matches. */
  editUrl: string | null;
}

export interface ItemPreview {
  error: string | null;
  result?: PreviewResult;
  title?: string | null;
  errors?: string[];
  /** Labels of the properties that save the element whenever the item fills them. */
  alwaysSaved?: string[];
  comparison?: ItemComparison | null;
}

/**
 * Fetches a page of a step's preview: the page asked for, or, given
 * `previewableIndex`, the one with that item among those with something to
 * compare.
 */
export async function fetchStepPreview(
  step: ImportStep,
  page = 0,
  result: PreviewResult | null = null,
  previewableIndex: number | null = null
): Promise<StepPreview> {
  const {data} = await actionClient.post(previewStepAction().url, {
    step,
    page,
    result,
    previewableIndex,
  });

  return data as StepPreview;
}

export async function fetchItemPreview(
  step: ImportStep,
  index: number
): Promise<ItemPreview> {
  const {data} = await actionClient.post(previewItemAction().url, {
    step,
    index,
  });

  return data as ItemPreview;
}

export const resultLabels: Record<PreviewResult, string> = {
  new: t('New'),
  update: t('Update'),
  unchanged: t('No changes'),
  skip: t('Skip'),
  problem: t('Error'),
};

export const resultFills: Record<PreviewResult, ColorValue> = {
  new: Color.Success,
  update: Color.Accent,
  unchanged: Color.Gray,
  skip: Color.Gray,
  problem: Color.Danger,
};
