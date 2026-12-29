<script setup lang="ts">
  import {
    computed,
    nextTick,
    onErrorCaptured,
    onBeforeUnmount,
    onMounted,
    provide,
    ref,
    shallowRef,
    useSlots,
    watch,
  } from 'vue';
  import {useEventListener} from '@vueuse/core';
  import UiNodeList from './UiNodeList.vue';
  import {layoutClasses, layoutStyle} from './layout';
  import {canonical, pathsMatch, valueAt, visitControls} from './runtime';
  import {useUiValueGroup} from './uiValueGroup';
  import type {SidebarTabOutlets} from './sidebarTabs';
  import {
    registerUiValueSource,
    type UiValueChangeDetail,
    type UiValueSource,
  } from './ui-values';
  import type {
    UiChange,
    UiChangeKind,
    UiControlPayload,
    UiNodeListLayout,
    UiNodePayload,
    UiPayload,
    UiValue,
    UiValues,
    NestedUiPayload,
  } from './types';
  import {UiRendererKey} from './renderer/context';
  import {
    controlForSnapshot,
    readControlValue,
    type UiValueSnapshot,
  } from './valueAccess';
  import {UiFieldOutletsKey, type UiFieldOutlets} from './fieldOutlets';
  import {createOutletRegistry, UiOutletsKey} from './outlets';
  import {captureControlFocus} from './renderer/controlFocus';
  import {
    cloneRaw,
    disabledNodes,
    isWithin,
    readOnlyNodes,
    reusedScopes,
    shareEqual,
    sharePayload,
    withReusedUis,
    withControl,
    withNestedUi,
    withUis,
  } from './renderer/uiTree';
  import {useClearedErrors} from './renderer/useClearedErrors';
  import {stripEmphasis} from '@/common/utils/emphasis';
  import {useUiRefresh} from './renderer/useUiRefresh';
  import {useUiValues} from './renderer/useUiValues';

  const props = defineProps<{
    payload: UiPayload;
    disabled?: boolean;
    /**
     * Shows every editable control read-only, and takes no changes: for a
     * form that can be edited, but not yet.
     */
    readOnly?: boolean;
    refresh?: (
      values: UiPayload['values'],
      scope?: string[]
    ) => Promise<UiPayload>;
    errors?: UiPayload['errors'];
    /** Delta groups the server reports as modified, as dotted paths. */
    modified?: string[];
    /** Where sidebar tabs render. Without it, they're shown as ordinary tabs. */
    sidebarTabOutlets?: SidebarTabOutlets;
    /** Where the tab strip renders, rather than above the fields. */
    tabsOutlet?: HTMLElement | null;
    /** Where each field renders, by layout UID, rather than in its place in the form. */
    fieldOutlets?: UiFieldOutlets;
    /** How the top-level nodes are laid out. See {@link UiNodeListLayout}. */
    layout?: UiNodeListLayout;
  }>();
  const emit = defineEmits<{
    (
      event: 'update:mutation',
      mutation: UiPayload['values'],
      kind: UiChangeKind
    ): void;
    (event: 'change', change: UiChange, values: UiPayload['values']): void;
    (event: 'update:payload', payload: UiPayload): void;
  }>();
  const slots = useSlots();
  const payload = shallowRef(props.payload);
  /** A stacked list lays its nodes out in a column, `lg` apart unless the Ui says otherwise. */
  const stacked = computed(() => (props.layout ?? 'stack') === 'stack');
  const nodes = computed<UiNodePayload[]>((previous) =>
    props.disabled || props.readOnly
      ? // Copied for each payload, so only sharing keeps what didn't change.
        shareEqual(
          previous,
          props.disabled
            ? disabledNodes(payload.value.nodes)
            : readOnlyNodes(payload.value.nodes)
        )
      : payload.value.nodes
  );
  /** Whether the form takes no changes for now. */
  const locked = computed(() => Boolean(props.disabled || props.readOnly));

  const root = ref<HTMLElement>();
  let uiValueSource: UiValueSource | undefined;
  let unregisterUiValueSource: (() => void) | undefined;
  const renderError = ref<string>();
  const hostForm = computed(() => root.value?.closest('form'));
  const observedValues = new Map<string, string>();
  const nativeSubmitting = ref(false);
  const submitting = ref(false);
  let submittedValues: UiValues | undefined;
  /**
   * The payload that arrived while a submission was out, with the values the
   * form held just before it did. That's the submission's response, so once it
   * succeeds the values it rendered are the ones saved.
   */
  let submissionResponse: {payload: UiPayload; held: UiValues} | undefined;
  /**
   * What a successful submission sent and held, kept while its response still
   * holds tabs back: their fields are settled as they arrive.
   */
  let deferredSettlement: {submitted: UiValues; held: UiValues} | undefined;

  const valueState = useUiValues(props.payload);
  const {values, touchedPaths} = valueState;
  const unregisterValueSource = useUiValueGroup()?.register(values);
  const refresher = useUiRefresh({
    refresh: () => props.refresh,
    disabled: () => locked.value,
    snapshot: (scope) => valueState.snapshot(scope),
    fingerprint: valueState.groupCanonical,
    apply: reconcile,
  });
  refresher.seed(
    props.payload.scope,
    canonical(valueAt(values, props.payload.scope))
  );
  rememberObservedValues(props.payload.nodes);

  const errorState = useClearedErrors(
    () => props.errors ?? payload.value.errors
  );
  const {effectiveErrors} = errorState;

  provide(UiOutletsKey, createOutletRegistry());
  // A form nested in this one places its own fields, if anything does.
  provide(
    UiFieldOutletsKey,
    props.fieldOutlets ? (layoutUid) => props.fieldOutlets?.(layoutUid) : null
  );
  provide(UiRendererKey, {
    fail: invalidate,
    setValue: valueState.write,
    synchronizeStructure,
    registerBehavior: valueState.registerBehavior,
    clearChildErrors: errorState.clearChildren,
    childErrorsCleared: errorState.childrenCleared,
    overrides: slots,
    pending: computed(() =>
      Boolean(
        locked.value ||
        nativeSubmitting.value ||
        submitting.value ||
        refresher.refreshingFields.size
      )
    ),
    modifiedGroups: computed(() => new Set(props.modified ?? [])),
    changedPaths: valueState.changedPaths,
    refreshingFields: computed(() => refresher.refreshingFields),
  });

  useEventListener(hostForm, 'submit', (event) => {
    nativeSubmitting.value = true;
    queueMicrotask(() => {
      if (event.defaultPrevented) nativeSubmitting.value = false;
    });
    if (renderError.value) {
      event.preventDefault();
    }
  });

  onErrorCaptured((error) => {
    invalidate(error instanceof Error ? error.message : String(error));

    return false;
  });

  watch(
    () => props.payload,
    (refreshed) => {
      if (submitting.value) {
        submissionResponse = {
          payload: refreshed,
          held: valueState.snapshot(),
        };
      }

      reconcile(refreshed);

      // The host's payload was rendered from the values it carries, which
      // aren't necessarily the ones this form holds.
      refresher.seed(
        refreshed.scope,
        valueState.groupCanonical(
          valueAt(refreshed.values, refreshed.scope),
          refreshed.scope
        )
      );
    }
  );

  watch(
    () => props.errors,
    () => errorState.restore(),
    {flush: 'sync'}
  );

  watch(locked, () => emitMutation());
  onMounted(() => {
    uiValueSource = {
      root: root.value!,
      getValue: (path) => cloneRaw(valueAt(currentValues(), [...path])),
    };
    unregisterUiValueSource = registerUiValueSource(uiValueSource);
    // A host can hand over placeholders nothing could fill, such as ones it
    // received while it was detached.
    fillReused();
  });
  onBeforeUnmount(() => {
    unregisterValueSource?.();
    unregisterUiValueSource?.();
  });

  function onControlChange(change: UiChange): void {
    recordChange(change);
    publishValueChange(change);
    emit('change', change, currentValues());
  }

  function publishValueChange(change: UiChange): void {
    const key = JSON.stringify(change.path);
    const value = valueAt(values, change.path);
    const next = canonical(value);

    if (observedValues.get(key) === next) {
      return;
    }

    observedValues.set(key, next);

    const scope = change.scope ?? payload.value.scope;

    if (
      locked.value ||
      valueState.controlAt(change.path)?.mode !== 'editable' ||
      !uiValueSource
    ) {
      return;
    }

    uiValueSource.root.dispatchEvent(
      new CustomEvent<UiValueChangeDetail>('craft:ui-value-change', {
        bubbles: true,
        composed: true,
        detail: {
          ui: uiValueSource,
          path: [...change.path],
          scope: [...scope],
          value: cloneRaw(value),
          kind: change.kind,
        },
      })
    );
  }

  function recordChange(change: UiChange): void {
    if (change.control && pathsMatch(change.control.path, change.path)) {
      payload.value = withControl(payload.value, change.path, change.control);
      valueState.rememberControls(payload.value.nodes);
      emit('update:payload', payload.value);
    }

    valueState.recordEdit(change.path);
    emitMutation(change.kind);

    if (change.refreshable) {
      refresher.schedule(
        change.scope ?? payload.value.scope,
        change.path,
        change.kind
      );
    }
  }

  function reconcile(
    received: UiPayload,
    scope: string[] = payload.value.scope
  ): void {
    // Fills in placeholders before anything reads the payload, so adopting it
    // keeps the values the server left out with them.
    const refreshed = withReusedUis(payload.value, received);
    const unfilled = reusedScopes(payload.value.nodes);

    if (!pathsMatch(refreshed.scope, scope)) {
      throw new Error(
        `Refreshed UI scope [${refreshed.scope.join('.')}] does not match [${scope.join('.')}].`
      );
    }

    if (!props.errors) {
      errorState.restore(scope);
    }
    renderError.value = undefined;
    const restoreFocus = captureControlFocus();

    const filled = filledTabs(payload.value.nodes, refreshed.nodes);
    valueState.adoptDeferred(filled, refreshed.values);
    // A placeholder's values are what the server holds, like a deferred tab's.
    for (const reused of unfilled) {
      if (isWithin(reused, scope)) {
        valueState.adoptBaseline(reused, refreshed.values, refreshed.nodes);
      }
    }
    valueState.adopt(refreshed);

    // Settled before the mutation below, which would otherwise report the
    // replaced identities in the tabs' fields as an edit, and autosave them.
    if (deferredSettlement && filled.length) {
      valueState.settle(
        {...refreshed, nodes: filled},
        deferredSettlement.submitted,
        deferredSettlement.held,
        true
      );
    }

    const next = pathsMatch(scope, payload.value.scope)
      ? refreshed
      : withNestedUi(payload.value, scope, refreshed);
    payload.value = sharePayload(payload.value, next);

    if (
      deferredSettlement &&
      !payload.value.nodes.some((node) => node.props.deferred)
    ) {
      deferredSettlement = undefined;
    }

    emit('update:payload', payload.value);
    emitMutation();
    resetObservedValues(payload.value.nodes);
    fillReused();

    if (restoreFocus) {
      nextTick(restoreFocus);
    }
  }

  /**
   * Asks for the whole UI again when it has placeholders this form couldn't
   * fill. The host sends that request without asking for placeholders, as the
   * payload it's for doesn't pass `canReuseUis()`.
   */
  function fillReused(): void {
    if (reusedScopes(payload.value.nodes).length) {
      refresher.fill(payload.value.scope);
    }
  }

  /** The tabs in `refreshed` that are filled in for ones `current` deferred. */
  function filledTabs(
    current: UiNodePayload[],
    refreshed: UiNodePayload[]
  ): UiNodePayload[] {
    const deferred = new Set(
      current.filter((node) => node.props.deferred).map((node) => node.uid)
    );

    return refreshed.filter(
      (node) => deferred.has(node.uid) && !node.props.deferred
    );
  }

  /**
   * Throws away the unsaved values and seeds the UI again from `source` —
   * the payload the props already carry, unless one is passed.
   *
   * The mirror image of {@link reconcile}, which merges a refreshed payload
   * *under* what the client is holding because the client owns unsaved values.
   * That contract describes a refresh; it stops applying the moment the user
   * asks for those values to be thrown away — discarding a provisional draft,
   * say — and only the host knows that has happened, so it has to say so.
   *
   * Leaves the UI exactly as mounting it would have: nothing touched,
   * nothing dirty, no refresh in flight.
   */
  function resetValues(source: UiPayload = props.payload): void {
    renderError.value = undefined;
    refresher.cancel();
    refresher.seed(
      source.scope,
      canonical(valueAt(source.values, source.scope))
    );
    nativeSubmitting.value = false;
    submitting.value = false;
    submittedValues = undefined;
    submissionResponse = undefined;
    deferredSettlement = undefined;
    errorState.restore();
    valueState.reset(source);
    payload.value = source;
    resetObservedValues(source.nodes);
    emit('update:payload', payload.value);
    emitMutation();
  }

  function mutation(includeGroups: string[][] = []): UiPayload['values'] {
    return valueState.mutation(nodes.value, includeGroups);
  }

  function currentValues(): UiPayload['values'] {
    return valueState.currentValues(payload.value.nodes);
  }

  function emitMutation(kind: UiChangeKind = 'discrete'): void {
    emit('update:mutation', mutation(), kind);
  }

  function invalidate(message: string): void {
    renderError.value ??= message;
  }

  function advanceBaseline(): void {
    const submitted = submittedValues ?? valueState.snapshot();

    if (submissionResponse) {
      valueState.settle(
        submissionResponse.payload,
        submitted,
        submissionResponse.held
      );
      resetObservedValues(payload.value.nodes);

      // A successful save takes over from any earlier one still waiting on
      // its deferred tabs: its response holds back the same tabs, or none.
      deferredSettlement = payload.value.nodes.some(
        (node) => node.props.deferred
      )
        ? {submitted, held: submissionResponse.held}
        : undefined;
    } else {
      valueState.rebase(submitted);
    }

    submittedValues = undefined;
    submissionResponse = undefined;
    emitMutation();
  }

  /**
   * Takes `source` as the values the server now holds, leaving the values the
   * client is holding as they are.
   *
   * For a save that didn't go through a submission — an autosave — whose
   * response is the only record of what it wrote. A value edited back to what
   * it was before that save then still differs from the baseline and goes out
   * with the next one, and edits made while it was in flight stay unsaved.
   */
  function rebase(source: UiPayload['values'], kept?: string[][]): void {
    valueState.rebase(source, kept);
    emitMutation();
  }

  /** Sets a control's value from outside it, redefining the control along with it when given one. */
  function setValue(
    path: string[],
    value: UiValue,
    kind: UiChange['kind'] = 'discrete',
    control?: UiControlPayload<object>
  ): void {
    valueState.write(path, value);
    const change: UiChange = control ? {kind, path, control} : {kind, path};
    recordChange(change);
    publishValueChange(change);
  }

  type OwnedControl = {
    control: UiControlPayload;
    scope: string[];
    refreshable: boolean;
  };

  /**
   * The control at a path, as the form has it now, with the scope and
   * refreshability of the UI it's in.
   */
  function controlAt(path: string[]): OwnedControl | undefined {
    const find = (
      nodes: UiNodePayload[],
      scope: string[],
      refreshable: boolean
    ): OwnedControl | undefined => {
      for (const node of nodes) {
        if (node.control) {
          if (pathsMatch(node.control.path, path)) {
            return {control: node.control, scope, refreshable};
          }

          for (const ui of node.control.uis ?? []) {
            const found = find(ui.nodes, ui.scope, ui.refreshable);

            if (found) {
              return found;
            }
          }
        }

        const found = node.children
          ? find(node.children, scope, refreshable)
          : undefined;

        if (found) {
          return found;
        }
      }

      return undefined;
    };

    return find(
      payload.value.nodes,
      payload.value.scope,
      payload.value.refreshable
    );
  }

  /**
   * The value of the control at a path as it stands, with the props it draws
   * it with, or `null` when there's no control there that says it can be read.
   */
  function readValue(path: string[]): UiValueSnapshot | null {
    const control = controlAt(path)?.control;

    return control ? readControlValue(control, currentValues()) : null;
  }

  /**
   * Gives the control at a path a value read from elsewhere, as if it were
   * entered there, and reports whether there was a control there that says it
   * can take one.
   */
  function writeValue(path: string[], snapshot: UiValueSnapshot): boolean {
    const found = controlAt(path);

    if (!found?.control.writable) {
      return false;
    }

    valueState.write(path, cloneRaw(snapshot.value));
    const change: UiChange = {
      kind: 'discrete',
      path,
      control: controlForSnapshot(found.control, snapshot),
      scope: found.scope,
      refreshable: found.refreshable && Boolean(found.control.reactive),
    };
    recordChange(change);
    publishValueChange(change);

    return true;
  }

  /**
   * Sets several values at once. When any of them is refreshable, the layout
   * refreshes once, with all of the values, for the last refreshable one.
   */
  function setValues(
    changes: {path: string[]; value: UiValue; refreshable?: boolean}[]
  ): void {
    const refreshing = [...changes]
      .reverse()
      .find((change) => change.refreshable);

    for (const change of changes) {
      valueState.write(change.path, change.value);
    }

    for (const change of changes) {
      if (change !== refreshing) {
        recordChange({kind: 'discrete', path: change.path});
      }
    }

    if (refreshing) {
      recordChange({
        kind: 'discrete',
        path: refreshing.path,
        refreshable: true,
      });
    }

    for (const change of changes) {
      publishValueChange({kind: 'discrete', path: change.path});
    }
  }

  function setSubmitting(value: boolean): void {
    // What an earlier save still has to settle stays until a later one
    // succeeds: this one can fail, or be called off.
    if (value && !submitting.value) {
      submittedValues = valueState.snapshot();
    }
    if (!value) submissionResponse = undefined;
    submitting.value = value;
  }

  function synchronizeStructure(
    control: Pick<UiControlPayload, 'path'>,
    uis: NestedUiPayload[]
  ): void {
    if (!valueState.restructured(control.path, uis)) {
      return;
    }

    for (const key of observedValues.keys()) {
      const path: string[] = JSON.parse(key);

      if (path.length > control.path.length && isWithin(path, control.path)) {
        observedValues.delete(key);
      }
    }

    payload.value = withUis(payload.value, control.path, uis);
    valueState.rememberControls(payload.value.nodes);
    rememberObservedValues(payload.value.nodes);
  }

  defineExpose({
    /** The payload as the form shows it, with its own refreshes applied. */
    payload: () => payload.value,
    advanceBaseline,
    rebase,
    setSubmitting,
    currentValues,
    mutation,
    resetValues,
    setValue,
    setValues,
    readValue,
    writeValue,
    canSubmit: () => !renderError.value,
  });

  function rememberObservedValues(nodes: UiNodePayload[]): void {
    visitControls(nodes, (control) => {
      const key = JSON.stringify(control.path);

      if (!observedValues.has(key)) {
        observedValues.set(key, canonical(valueAt(values, control.path)));
      }
    });
  }

  function resetObservedValues(nodes: UiNodePayload[]): void {
    observedValues.clear();
    rememberObservedValues(nodes);
  }
</script>

<template>
  <!-- UI Renderer -->
  <span ref="root" hidden></span>
  <p v-if="renderError" role="alert">{{ renderError }}</p>
  <template v-else>
    <ul v-if="payload.globalErrors.length" class="error-list" role="alert">
      <li v-for="error in payload.globalErrors" :key="error">
        {{ stripEmphasis(error) }}
      </li>
    </ul>
    <UiNodeList
      :nodes="nodes"
      :values="values"
      :errors="effectiveErrors"
      :touched-paths="touchedPaths"
      :scope="payload.scope"
      :refreshable="payload.refreshable"
      :sidebar-tab-outlets="sidebarTabOutlets"
      :tabs-outlet="tabsOutlet"
      :always-show-tabs="payload.alwaysShowTabs"
      :layout="layout"
      :class="stacked ? layoutClasses({direction: 'vertical'}) : undefined"
      :style="stacked ? layoutStyle({gap: payload.gap}) : undefined"
      @change="onControlChange"
    />
  </template>
</template>
