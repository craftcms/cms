/**
 * Opening the fields of an export column's nested elements, such as a Matrix
 * field's entries, in a slideout panel, or the settings a column sets for each
 * field layout it's in.
 *
 * Opened with `openSlideoutWith()`: how the column exports its nested fields
 * is unsaved state of the plan being edited, with no URL to GET. The panel
 * POSTs it to be drawn, and hands it back, as the server stores it, on Apply.
 */
import {actionClient} from '@craftcms/ui';
import type {InertiaPageComponent} from '@/bootstrap/inertia-pages';
import type {UiPayload, UiValues} from '@/modules/ui/types';

export interface NestedColumnsContext {
  payload: UiPayload;
  url: string;
  /** Identifies the column, for the refresh and apply requests. */
  request: UiValues;
  editable: boolean;
  /**
   * The key of the value the apply request returns: `nested` for a column's
   * nested fields, or `layouts` for its settings per field layout.
   */
  result?: 'nested' | 'layouts';
  apply(value: UiValues): void;
}

export interface OpenNestedColumnsOptions extends Omit<
  NestedColumnsContext,
  'payload'
> {
  /** How the column exports its nested fields now. */
  nested?: UiValues;
  title: string;
  opener: HTMLElement | null;
}

const contexts = new Map<string, NestedColumnsContext>();
let nextContextId = 0;

export function takeNestedColumnsContext(id: string): NestedColumnsContext {
  const context = contexts.get(id);
  contexts.delete(id);
  if (!context) {
    throw new Error('Nested export columns context was not found.');
  }
  return context;
}

/**
 * Returns false when the panel was not opened: the user declined to discard
 * unsaved changes in a panel this one would have replaced.
 */
export async function openNestedColumns({
  nested,
  title,
  opener,
  ...context
}: OpenNestedColumnsOptions): Promise<boolean> {
  const [{openSlideoutWith}, {default: NestedColumns}, {data}] =
    await Promise.all([
      import('@/common/slideouts'),
      import('./NestedColumns.vue'),
      actionClient.post<{ui: UiPayload}>(context.url, {
        ...context.request,
        nested,
      }),
    ]);

  const contextId = `export-nested-columns-${++nextContextId}`;
  contexts.set(contextId, {...context, payload: data.ui});

  // SAFETY: The slideout host renders this imported Vue SFC exactly like its
  // Inertia page components; it does not require an Inertia page module.
  const panel = await openSlideoutWith(
    NestedColumns as InertiaPageComponent,
    {contextId, title},
    {opener}
  );

  if (!panel) {
    contexts.delete(contextId);
    return false;
  }

  return true;
}
