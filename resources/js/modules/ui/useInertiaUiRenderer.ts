import type {InertiaForm} from '@inertiajs/vue3';
import {computed, shallowRef, toValue, watch, type MaybeRefOrGetter} from 'vue';
import type {UiChangeKind, UiPayload, UiValue} from './types';
import type {UiValueSnapshot} from './valueAccess';
import {
  isRecord,
  pathsMatch,
  setValue,
  unsetValue,
  valueAt,
  visitControls,
} from './runtime';
import {initialValueOf, useUiValues} from './renderer/useUiValues';
import {cloneRaw, isWithin} from './renderer/uiTree';

export interface UiRendererInstance {
  /** The payload as the form shows it, with its own refreshes applied. */
  payload?(): UiPayload;
  advanceBaseline(): void;
  rebase?(values: UiPayload['values'], kept?: string[][]): void;
  setSubmitting?(submitting: boolean): void;
  currentValues(): UiPayload['values'];
  mutation(includeGroups?: string[][]): UiPayload['values'];
  resetValues(): void;
  setValue(path: string[], value: UiValue, kind?: UiChangeKind): void;
  setValues(
    changes: {path: string[]; value: UiValue; refreshable?: boolean}[]
  ): void;
  /** The value of the control at a path, when it says it can be read. */
  readValue(path: string[]): UiValueSnapshot | null;
  /** Gives the control at a path a value read from elsewhere, when it says it can take one. */
  writeValue(path: string[], snapshot: UiValueSnapshot): boolean;
}

interface Options<T extends object, Key extends Extract<keyof T, string>> {
  mutationKey?: Key;
  mapErrorPath?: (path: string) => string[] | null;
}

/** The root keys each form's bridges have written. */
const claimedKeys = new WeakMap<object, Set<string>>();

/**
 * Bridges a UiRenderer island into an Inertia form. The Inertia field always
 * contains the editable mutation; `values` contains the full current values.
 */
export function useInertiaUiRenderer<
  T extends object,
  Key extends Extract<keyof T, string> = Extract<keyof T, string>,
>(
  form: InertiaForm<T>,
  payload: MaybeRefOrGetter<UiPayload | null>,
  {mutationKey, mapErrorPath}: Options<T, Key> = {}
) {
  const renderer = shallowRef<UiRendererInstance | null>(null);
  const values = shallowRef(clone(toValue(payload)?.values ?? {}));
  const formData: T = form;
  // Another bridge on the same form may already have written its own keys,
  // such as the values a payload starts out with.
  const claimed = claimedKeys.get(form) ?? new Set<string>();
  claimedKeys.set(form, claimed);
  const rootKeys = new Set(
    Object.keys(form.data()).filter((key) => !claimed.has(key))
  );

  /**
   * The values a payload starts out with, by delta group: the values its
   * controls show in place of the ones the server holds, which the next save
   * submits whether or not they're edited. See `Control::initialValue()`.
   */
  function seedsOf(current: UiPayload | null | undefined): Seeds {
    const seeds: Seeds = new Map();
    let seeded = false;

    if (current) {
      visitControls(current.nodes, (control) => {
        seeded ||= initialValueOf(control) !== undefined;
      });
    }

    if (!seeded) {
      return seeds;
    }

    const mutation = useUiValues(current!).mutation(current!.nodes);

    visitControls(current!.nodes, (control) => {
      const group = control.deltaGroup;
      const value = valueAt(mutation, group);

      if (value !== undefined) {
        seeds.set(JSON.stringify(group), {group, value});
      }
    });

    return seeds;
  }

  /**
   * The edits in the mutation last applied to the form, serialized, leaving
   * out the values the payload starts out with.
   */
  let appliedMutation = '{}';
  /** The values the payload starts out with, as {@link seedsOf}. */
  let seeds: Seeds = new Map();
  /** The payload {@link seeds} were last read from. */
  let seededFrom: UiPayload | null | undefined;
  /**
   * The delta groups no longer seeded, as JSON paths: those a save stored, or
   * an author edited away from their seed.
   */
  const droppedGroups = new Set<string>();

  // Held as the form's defaults, so it's submitted without reading as an edit.
  seedMutation();

  watch(
    () => toValue(payload),
    (currentPayload) => {
      values.value = clone(currentPayload?.values ?? {});
      adoptSeed(currentPayload);
    }
  );

  watch(
    () => [form.processing, renderer.value] as const,
    ([processing]) => {
      renderer.value?.setSubmitting?.(processing);
    },
    {flush: 'sync', immediate: true}
  );

  /** The path of the control a server error key belongs to. */
  function errorPath(key: string): string[] | null {
    return mapErrorPath
      ? mapErrorPath(key)
      : defaultErrorPath(key, toValue(payload));
  }

  const errors = computed(() =>
    Object.entries(form.errors).flatMap(([path, message]) => {
      const mappedPath = errorPath(path);

      return mappedPath
        ? [{path: mappedPath, messages: [String(message)]}]
        : [];
    })
  );

  /**
   * Applies the renderer's mutation to the Inertia form, and reports whether it
   * carried a change.
   *
   * The mutation *is* the difference against the values the server sent, so an
   * empty one means the screen matches the server — a control announcing itself
   * as it's populated, say, rather than an edit. One identical to the last is
   * no edit either: a layout refresh re-emits the unsaved values it was asked
   * to render. Callers that act on changes (autosave) read that from here
   * rather than deciding for themselves, and `form.isDirty` says the same thing
   * a tick later for callers that can wait.
   */
  function onMutation(mutation: UiPayload['values']): boolean {
    // The renderer fills in some UIs itself, such as reused Matrix blocks,
    // and their defaults aren't edits either.
    adoptSeed(shownPayload());
    const edits = withoutSeed(mutation);
    const serialized = JSON.stringify(edits);
    const repeated = serialized === appliedMutation;
    appliedMutation = serialized;
    replaceMutation(mutation);
    values.value = renderer.value?.currentValues() ?? values.value;

    return !repeated && Object.keys(edits).length > 0;
  }

  /**
   * `mutation`, without the groups still holding the values they started with.
   *
   * A group edited to another value stops being seeded, so it's no longer a
   * form default, and editing it back is an edit too: an autosave may already
   * have stored the other value.
   */
  function withoutSeed(mutation: UiPayload['values']): UiPayload['values'] {
    let result = clone(mutation);
    const kept: Seeds = new Map();

    for (const [key, seed] of seeds) {
      const {group, value: seeded} = seed;
      const value = valueAt(result, group);

      if (
        value !== undefined &&
        JSON.stringify(value) !== JSON.stringify(seeded)
      ) {
        droppedGroups.add(key);

        continue;
      }

      kept.set(key, seed);

      if (value === undefined) {
        continue;
      }

      // A group at the root is the whole mutation.
      if (!group.length) {
        result = {};

        continue;
      }

      unsetValue(result, group);

      // Drop the records the group leaves empty.
      for (let depth = group.length - 1; depth > 0; depth--) {
        const parent = valueAt(result, group.slice(0, depth));

        if (isRecord(parent) && !Object.keys(parent).length) {
          unsetValue(result, group.slice(0, depth));
        }
      }
    }

    if (kept.size !== seeds.size) {
      applySeeds(kept);
    }

    return result;
  }

  /** The payload as the renderer shows it, with its own refreshes applied. */
  function shownPayload(): UiPayload | null | undefined {
    return renderer.value?.payload?.() ?? toValue(payload);
  }

  /**
   * Takes the values a payload newly starts out with, such as those of a
   * deferred tab, as the form's defaults, so they're submitted without
   * reading as edits.
   *
   * The values seeded before stay until a save settles them. A refresh that
   * doesn't save renders the values it was sent, defaults included, so it no
   * longer says which of them the server doesn't hold.
   */
  function adoptSeed(current: UiPayload | null | undefined): void {
    if (current === seededFrom) {
      return;
    }

    seededFrom = current;
    const next = seedsOf(current);

    for (const [key, seed] of seeds) {
      if (!next.has(key)) {
        next.set(key, seed);
      }
    }

    for (const key of droppedGroups) {
      next.delete(key);
    }

    applySeeds(next);
  }

  /**
   * Stops seeding the groups a save stored: those `savedValues` holds a value
   * for, unless they overlap the scopes in `kept`, which the save left alone,
   * such as a Matrix field's group holding a block left as a placeholder. A
   * save that submitted the whole form settles every group.
   */
  function settleSeeds(
    savedValues?: UiPayload['values'],
    kept: string[][] = []
  ): void {
    const next: Seeds = new Map();

    for (const [key, seed] of seeds) {
      if (
        savedValues === undefined ||
        (valueAt(savedValues, seed.group) !== undefined &&
          !kept.some(
            (scope) =>
              isWithin(seed.group, scope) || isWithin(scope, seed.group)
          ))
      ) {
        droppedGroups.add(key);
      } else {
        next.set(key, seed);
      }
    }

    applySeeds(next);
  }

  /** Takes `next` as the seeds, and the form's defaults with them. */
  function applySeeds(next: Seeds): void {
    const previous = treeOf(seeds);
    const tree = treeOf(next);
    seeds = next;
    const changed = [
      ...new Set([...Object.keys(previous), ...Object.keys(tree)]),
    ].filter(
      (key) => JSON.stringify(tree[key]) !== JSON.stringify(previous[key])
    );

    if (!changed.length) {
      return;
    }

    if (mutationKey !== undefined) {
      if (changed.includes(mutationKey)) {
        form.defaults({
          [mutationKey]: clone(tree[mutationKey] ?? {}),
        } as unknown as Partial<T>);
      }

      return;
    }

    for (const key of changed) {
      rootKeys.add(key);
      claimed.add(key);
    }

    form.defaults(
      Object.fromEntries(
        changed.map((key) => [
          key,
          tree[key] === undefined ? undefined : clone(tree[key]),
        ])
      ) as Partial<T>
    );
  }

  function replaceMutation(mutation: UiPayload['values']): void {
    if (mutationKey !== undefined) {
      Object.assign(formData, {
        [mutationKey]: clone(mutation[mutationKey] ?? {}),
      });

      return;
    }

    for (const key of rootKeys) {
      Reflect.deleteProperty(formData, key);
    }

    for (const [key, value] of Object.entries(mutation)) {
      if (!rootKeys.has(key)) {
        form.defaults({...form.data(), [key]: undefined});
        rootKeys.add(key);
        claimed.add(key);
      }

      Object.assign(formData, {[key]: clone(value)});
    }
  }

  function advanceBaseline(): void {
    if (!toValue(payload)) return;

    settleSeeds();

    if (!renderer.value) {
      form.defaults();
      return;
    }

    if (mutationKey !== undefined) {
      form.defaults({...form.data(), [mutationKey]: {}});
    } else {
      form.defaults(
        Object.fromEntries(
          [...rootKeys].map((key) => [key, undefined])
        ) as Partial<T>
      );
    }
    renderer.value?.advanceBaseline();
  }

  /**
   * Takes the values a save without a submission wrote as the baseline, so the
   * form holds only what differs from them. The renderer reports the new
   * mutation itself.
   */
  function rebase(savedValues: UiPayload['values'], kept?: string[][]): void {
    settleSeeds(savedValues, kept);
    renderer.value?.rebase?.(savedValues, kept);
  }

  /**
   * Throws away the unsaved values and takes the currently loaded payload as
   * the new baseline, leaving the Inertia form clean.
   *
   * Only for the case where the user has explicitly abandoned their edits —
   * discarding a provisional draft. An ordinary refresh must keep them.
   */
  function resetValues(): void {
    renderer.value?.resetValues();
    // The renderer's reset emits a mutation of its own, but the bridge has to
    // hold up on its own when nothing is mounted to emit one.
    seedMutation();
    values.value = clone(toValue(payload)?.values ?? {});
  }

  function seedMutation(): void {
    seededFrom = toValue(payload);
    seeds = seedsOf(seededFrom);
    droppedGroups.clear();
    replaceMutation(treeOf(seeds));
    appliedMutation = '{}';
    form.defaults();
  }

  return {
    advanceBaseline,
    errorPath,
    errors,
    onMutation,
    rebase,
    renderer,
    resetValues,
    values,
  };
}

/**
 * Resolves a server error key onto the control that owns it.
 *
 * The key is whatever the validator used — a field handle, say — while a
 * control's path is where it actually sits in the form, which can be deeper: a
 * field layout nests its custom fields under `fields`. The server resolves this
 * when it renders (walking up from the error path to the owning control), but
 * errors that come back from a save arrive as raw validator keys and need the
 * same treatment, or they match no control and read as global.
 *
 * Resolved against the payload's real control paths rather than by assuming a
 * prefix, so nesting the runtime doesn't know about still lands.
 */
function defaultErrorPath(
  path: string,
  payload: UiPayload | null | undefined
): string[] | null {
  const segments = path.split('.');
  const scope = payload?.scope ?? [];
  const withinScope = scope.every(
    (segment, index) => segments[index] === segment
  );
  const paths: string[][] = [];
  visitControls(payload?.nodes ?? [], (control) => paths.push(control.path));

  if (
    withinScope &&
    paths.some((candidate) => pathsMatch(candidate, segments))
  ) {
    return segments;
  }

  // Nothing owns the key as sent, so look for the control it names — the
  // shortest path ending in those segments, to avoid reaching past a nearer
  // owner into something nested.
  const owners = paths
    .filter(
      (candidate) =>
        candidate.length > segments.length &&
        scope.every((segment, index) => candidate[index] === segment) &&
        pathsMatch(candidate.slice(-segments.length), segments)
    )
    .sort((a, b) => a.length - b.length);

  if (owners.length > 0) {
    return owners[0]!;
  }

  // Unowned keys stay as they are, so they surface as global errors rather
  // than being dropped.
  return withinScope ? segments : null;
}

/** Seeded values, by their delta groups' JSON paths. */
type Seeds = Map<string, {group: string[]; value: UiValue}>;

/** The values `seeds` hold, in one tree. */
function treeOf(seeds: Seeds): UiPayload['values'] {
  let tree: UiPayload['values'] = {};

  for (const {group, value} of seeds.values()) {
    if (group.length) {
      setValue(tree, group, clone(value));
    } else if (isRecord(value)) {
      tree = {...tree, ...clone(value)};
    }
  }

  return tree;
}

/**
 * A copy with no Vue proxies anywhere in it, not just at the top: a payload
 * merged from Inertia's props, as the editor's deferred tabs are, holds
 * reactive objects further down, which `structuredClone()` can't copy.
 */
function clone<T extends UiValue>(value: T): T {
  return cloneRaw(value);
}
