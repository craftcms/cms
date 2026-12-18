import {actionClient, isHttpError} from '@craftcms/ui';
import {useDebounceFn} from '@vueuse/core';
import type {InertiaForm} from '@inertiajs/vue3';
import {computed, readonly, ref, shallowRef} from 'vue';
import {UI_REUSE_HEADER} from '@/modules/ui/renderer/uiTree';
import type {UiChangeKind, UiPayload, UiValues} from '@/modules/ui/types';

export type AutosaveStatus = 'idle' | 'saving' | 'saved' | 'failed';

export interface ElementAutosaveOptions {
  /** The `elements/save-draft` endpoint. */
  url: string;
  /** The element class — the shared draft actions resolve the element by type. */
  elementType: string;
  /** The canonical element's id — what the draft is created against. */
  elementId: number | null;
  siteId: number | null;
  /** The provisional draft's id, once one exists. */
  draftId: number | null;
  /**
   * Whether the draft being edited is provisional. Sending `provisional` for a
   * named draft narrows the server's lookup to provisional drafts and it stops
   * resolving, so it's only ever sent when true — or when this request is the
   * one creating the draft, which always creates a provisional one.
   */
  isProvisional: boolean;
  /** Autosave is skipped entirely when this is false (revisions, read-only). */
  enabled: boolean | (() => boolean);
  /**
   * Extra params sent with every save, such as a nested element's owner, which
   * the server needs to resolve it through the owner it's being edited in.
   */
  params?: () => UiValues;
  /**
   * Whether the host shows the whole UI payload of the draft being saved. A
   * save to an existing draft then asks the server for placeholders in place
   * of the nested UIs it didn't change, which the host's renderer fills in
   * from what it shows.
   */
  reuseUi?: () => boolean;
  /** Adapts the editor's form state into the save request. */
  transform?: (data: object) => UiValues;
  /** How long to wait after the last edit before saving, per change kind. */
  debounceMs?: Partial<Record<UiChangeKind, number>>;
  /**
   * Called after each successful save with the element's new last-modified
   * stamps. An autosave moves `dateUpdated`, so whoever is watching for
   * upstream edits has to re-baseline against these or it will report this
   * write as someone else's.
   */
  onSaved?: (
    timestamps: {
      element: number | null;
      canonical: number | null;
    },
    response: UiValues
  ) => void;
}

export interface ElementAutosaveDependencies {
  post: typeof actionClient.post;
}

/**
 * The draft save in flight. Only one runs at a time, and it keeps that slot
 * until its request settles, even when canceled, so the next save can't race
 * it to the server.
 */
interface SaveRequest {
  /** The change generation it carries — all a landing save acknowledges. */
  readonly generation: number;
  /** Aborted by `cancel()`, which also makes its outcome obsolete. */
  readonly controller: AbortController;
  /** Set when another save is asked for meanwhile; it runs once this settles. */
  trailing: boolean;
  /** Settles once this save, and the trailing one behind it, are done. */
  done: Promise<void>;
}

/**
 * Autosaves the editor's unsaved changes into a provisional draft, the way the
 * legacy element editor does.
 *
 * The first save creates the draft; `draftId` then identifies it for every
 * later save and is exposed so the host can submit it alongside the form. The
 * `elementId` of the element the draft is made from is always sent, matching
 * the hidden input the legacy editor posts — the canonical for a draft, the
 * element itself otherwise.
 *
 * Saves are debounced and serialized — a save in flight defers the next one
 * rather than racing it, so a burst of typing collapses into one trailing
 * request per quiet period.
 */
export function useElementAutosave<T extends object>(
  form: InertiaForm<T>,
  options: ElementAutosaveOptions,
  dependencies: ElementAutosaveDependencies = actionClient
) {
  const status = ref<AutosaveStatus>('idle');
  const draftId = ref<number | null>(options.draftId);
  // When it was last saved, such as “at 2:05 PM”, as HTML that marks the time
  // with its own language
  const savedAtHtml = ref<string | null>(null);
  const error = ref<string | null>(null);
  const httpStatus = ref<number | null>(null);
  /** Bumped by every save that lands, for whoever reacts to one. */
  const saves = ref(0);
  /** What the last successful save responded with. */
  const lastResponse = shallowRef<unknown>(null);

  // The three pieces of what a save returned are held in one ref rather than
  // separately, so they can only ever be read as a matched set. The host
  // watches them together and reads them over its page props; updating them
  // one at a time would publish a half-written state — a fresh form beside
  // the previous screen, or worse, `clearSaved()` dropping the form and
  // leaving the screen standing long enough for the host to re-apply the
  // screen it had just dropped.
  const saved = shallowRef<{
    ui: UiPayload | null;
    screen: UiValues | null;
    modified: string[];
  }>({ui: null, screen: null, modified: []});

  const uiPayload = computed(() => saved.value.ui);
  const screenPayload = computed(() => saved.value.screen);
  const modified = computed(() => saved.value.modified);
  const changeGeneration = ref(0);
  const acknowledgedGeneration = ref(0);
  const hasPendingChanges = computed(
    () => acknowledgedGeneration.value < changeGeneration.value
  );

  let current: SaveRequest | null = null;

  function enabled(): boolean {
    return typeof options.enabled === 'function'
      ? options.enabled()
      : options.enabled;
  }

  async function send(request: SaveRequest): Promise<void> {
    status.value = 'saving';
    error.value = null;
    httpStatus.value = null;

    const payload: UiValues = {
      elementType: options.elementType,
      elementId: options.elementId,
      siteId: options.siteId,
      ...options.params?.(),
    };
    Object.assign(payload, options.transform?.(form.data()) ?? form.data());

    // No draft yet means this request creates one; an existing provisional
    // draft is targeted by id and stays provisional.
    if (draftId.value !== null) {
      payload.draftId = draftId.value;
    }

    if (options.isProvisional || draftId.value === null) {
      payload.provisional = 1;
    }

    try {
      // Creating the draft gives its nested elements new owners, which every
      // nested UI shows, so that request asks for all of them.
      const reuse = draftId.value !== null && options.reuseUi?.();
      const {data} = await dependencies.post(options.url, payload, {
        signal: request.controller.signal,
        ...(reuse && {headers: {[UI_REUSE_HEADER]: '1'}}),
      });

      // Canceled with the response already on its way: whatever the host has
      // moved on to, this no longer describes it.
      if (request.controller.signal.aborted) {
        return;
      }

      draftId.value = data.draftId ?? draftId.value;
      savedAtHtml.value = data.timestampHtml ?? null;
      saved.value = {
        // The response carries the field layout as the server now sees it,
        // which is the only place a nested element created by this save (a new
        // Matrix entry or address) can get its own UI payload from.
        ui: data.ui ?? saved.value.ui,
        // …and the rest of the edit screen as a fresh page load would render
        // it. The first save of a canonical element creates a provisional
        // draft, and from that moment the screen around the form is a draft's —
        // the unsaved changes notice, the Discard changes button, the drafts
        // menu.
        screen: data.screen ?? saved.value.screen,
        // The element's whole modified set, not just this request's changes.
        modified: data.modifiedAttributes ?? [],
      };
      status.value = 'saved';
      lastResponse.value = data;
      saves.value++;
      acknowledgedGeneration.value = Math.max(
        acknowledgedGeneration.value,
        request.generation
      );

      options.onSaved?.(
        {
          element: data.updatedTimestamp ?? null,
          canonical: data.canonicalUpdatedTimestamp ?? null,
        },
        data
      );
    } catch (e) {
      // Our own abort, not a failure.
      if (request.controller.signal.aborted) {
        return;
      }

      status.value = 'failed';
      if (isHttpError<{message?: string}>(e)) {
        error.value = e.response?.data?.message ?? null;
        httpStatus.value = e.response?.status ?? null;
      }
    }
  }

  async function save(): Promise<void> {
    // A real submission is authoritative — don't race a draft write against it,
    // and don't autosave the values it just wrote back.
    if (!enabled() || form.processing) {
      return;
    }

    // This save includes the edits that armed the debounce timer.
    armed = false;

    // Coalesce: whoever is already saving will pick up the newer values on its
    // trailing run, so at most one extra request is ever queued.
    if (current) {
      current.trailing = true;

      return current.done;
    }

    const request: SaveRequest = {
      generation: changeGeneration.value,
      controller: new AbortController(),
      trailing: false,
      done: Promise.resolve(),
    };
    current = request;
    request.done = send(request).finally(() => {
      current = null;

      return request.trailing ? save() : undefined;
    });

    return request.done;
  }

  // Driven by the UI renderers' change callbacks rather than a deep watch on
  // the form: the form is created empty and its keys are added dynamically, so
  // watching `form.data()` doesn't reliably track them.
  const delays: Record<UiChangeKind, number> = {
    typing: options.debounceMs?.typing ?? 1000,
    discrete: options.debounceMs?.discrete ?? 100,
  };

  // Re-armed per call, so a pending save always waits out the newest change.
  const delay = ref(delays.discrete);
  // `useDebounceFn` hands back no reference to the timer it arms, so there is
  // nothing to clear when a save is called off mid-debounce. The callback is
  // gated instead: `cancel()` disarms it and the timer fires into a no-op.
  let armed = false;
  const debounced = useDebounceFn(() => {
    if (!armed) {
      return;
    }

    armed = false;
    void save();
  }, delay);

  let suspended = false;

  function schedule(kind: UiChangeKind = 'discrete'): void {
    // A submission in flight is authoritative, and its response re-seeds the
    // renderers with what it saved — the mutations that reconcile emits are the
    // server echoing the save back, not a fresh edit, and they arrive before
    // the visit's own callbacks get a chance to say so. Arming for them would
    // rebuild the very draft an applied save just consumed. Same rule as
    // {@link save}, one step earlier.
    if (suspended || form.processing) {
      return;
    }

    delay.value = delays[kind];
    changeGeneration.value++;
    armed = true;
    void debounced();
  }

  /**
   * Runs `during` without arming autosave. Re-baselining after a save emits
   * mutations of its own, which would otherwise recreate the very draft the
   * save just consumed.
   */
  function suspend(during: () => void): void {
    suspended = true;

    try {
      during();
    } finally {
      // Released on a microtask so synchronously-emitted mutations are covered.
      void Promise.resolve().then(() => (suspended = false));
    }
  }

  function setDraftId(value: number | null): void {
    draftId.value = value;
  }

  /**
   * Drops what the last save returned, so a payload arriving from the server by
   * another route — an Inertia visit — takes over again.
   *
   * One write, so nothing can observe the form gone while the screen is still
   * standing. `draftId` deliberately survives: it's the live pointer, not a
   * stashed payload.
   */
  function clearSaved(): void {
    saved.value = {ui: null, screen: null, modified: []};
  }

  /**
   * Forgets how the last draft save went, so its status stops showing. For
   * when what it reported no longer describes the screen: a submission has
   * taken over, or the draft has been discarded.
   */
  function resetStatus(): void {
    status.value = 'idle';
    savedAtHtml.value = null;
    error.value = null;
    httpStatus.value = null;
  }

  /**
   * Waits for the save already on its way to the server, and calls off the
   * ones queued behind it, for a submission that carries their values anyway.
   * Aborting the request wouldn't stop the server, which would still create or
   * update the draft, after the submission, with the older values. Returns
   * `null` when no save is on its way.
   */
  function settle(): Promise<void> | null {
    armed = false;

    if (!current) {
      return null;
    }

    current.trailing = false;

    return current.done;
  }

  function acknowledgeChanges(): void {
    acknowledgedGeneration.value = changeGeneration.value;
  }

  /**
   * Abandons the in-flight save and any queued follow-up — the one coalesced
   * behind a request already out, and the one a keystroke armed but whose
   * debounce has not run yet. Its response no longer applies, even one already
   * on its way. The baseline only advances on a save that lands, so the edits
   * go out with the next mutation.
   */
  function cancel(): void {
    armed = false;

    if (current) {
      current.trailing = false;
      current.controller.abort();
    }

    if (status.value === 'saving') {
      status.value = 'idle';
    }
  }

  return {
    status: readonly(status),
    draftId: readonly(draftId),
    savedAtHtml: readonly(savedAtHtml),
    error: readonly(error),
    httpStatus: readonly(httpStatus),
    saves: readonly(saves),
    lastResponse,
    modified,
    hasPendingChanges,
    ui: uiPayload,
    screen: screenPayload,
    save,
    schedule,
    settle,
    cancel,
    suspend,
    setDraftId,
    clearSaved,
    resetStatus,
    acknowledgeChanges,
  };
}
