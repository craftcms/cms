import {computed, type ComputedRef, shallowReactive, toValue, watch} from 'vue';
import type {MaybeRefOrGetter} from 'vue';

/**
 * Updates a table's rows from what its row actions return, so an action
 * changes its row in place instead of reloading the page.
 *
 * The endpoint returns the updated row in its JSON alongside its message,
 * such as `asSuccess($message, ['widget' => $info])`. Pass the table's
 * `craft-state-change` events to `handleStateChange`, and each successful
 * `http` action's row replaces the fields it returns on the row with the same
 * key. Render the table from `rows`. Pair it with `RowActionMenu`, which
 * shows a spinner in the row while the request runs.
 *
 * `source` is the rows as the server last sent them, such as a page prop.
 * When it changes, the server's rows are newer than any update, so the
 * updates are dropped.
 */
export function useRowActionUpdates<TRow extends object>(
  source: MaybeRefOrGetter<TRow[]>,
  options: {
    /** The row's key, such as its handle. */
    key: (row: TRow) => PropertyKey;
    /** The updated row in a successful action's response, if it has one. */
    fromResponse: (data: Record<string, unknown>) => TRow | null | undefined;
  }
): {
  rows: ComputedRef<TRow[]>;
  handleStateChange: (event: Event) => void;
} {
  const updates = shallowReactive(new Map<PropertyKey, TRow>());

  watch(
    () => toValue(source),
    () => updates.clear()
  );

  const rows = computed(() =>
    toValue(source).map((row) => {
      const update = updates.get(options.key(row));
      return update ? {...row, ...update} : row;
    })
  );

  function handleStateChange(event: Event): void {
    const {state, actionType, data} = (event as CustomEvent).detail ?? {};

    if (state !== 'success' || actionType !== 'http' || !data) {
      return;
    }

    const row = options.fromResponse(data);

    if (row) {
      updates.set(options.key(row), row);
    }
  }

  return {rows, handleStateChange};
}
