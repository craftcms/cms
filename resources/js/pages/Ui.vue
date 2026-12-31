<script setup lang="ts">
  import {actionClient, getActionUrl, t} from '@craftcms/ui';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import type {UrlMethodPair} from '@inertiajs/core';
  import {router, useForm, usePage} from '@inertiajs/vue3';
  import {
    computed,
    nextTick,
    provide,
    ref,
    shallowRef,
    toRaw,
    watch,
  } from 'vue';
  import type {
    ActionItem,
    ActionItemButton,
    FormAction,
    FormSubmissionAction,
  } from '@/common/types';
  import {
    useAppLayout,
    type UseAppLayoutOptions,
  } from '@/common/composables/useAppLayout';
  import MetadataDetails from '@/common/components/MetadataDetails.vue';
  import {useSlideout} from '@/common/slideouts';
  import UiRenderer from '@/modules/ui/UiRenderer.vue';
  import {
    UiActiveTab,
    UiBeforeTabShow,
    UiTableFlush,
    unsetValue,
    valueAt,
  } from '@/modules/ui/runtime';
  import type {
    UiChange,
    UiChangeKind,
    UiNodePayload,
    UiPayload,
    UiValue,
    UiValues,
  } from '@/modules/ui/types';
  import {useInertiaUiRenderer} from '@/modules/ui/useInertiaUiRenderer';
  import {useSettingsSave} from '@/modules/settings/composables/useSettingsSave';
  import CpContainer from '@/common/components/CpContainer.vue';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import ErrorSummary from '@/common/form/ErrorSummary.vue';
  import {useIsSlideout} from '@/common/composables/screen';
  import {
    confirmDiscardingChanges,
    confirmTabDiscardingChanges,
    withoutUnsavedChangesGuard,
  } from '@/common/composables/useUnsavedChangesGuard';
  import type {FormSaveOptions} from '@/common/types';

  const props = withDefaults(
    defineProps<{
      ui: UiPayload;
      /** Omit for node-only screens with no form submission. */
      submit?: UrlMethodPair;
      elevatedFields?: string[] | '*';
      refreshUrl?: string;
      formActions?: FormAction[];
      defaultFormActions?: UseAppLayoutOptions['defaultFormActions'];
      /** Server-rendered markup for the details column. */
      metadataHtml?: string;
      /** Controls for the details column, submitted alongside `ui`. */
      sidebarUi?: UiPayload;
      /**
       * Caps and centers the content column. Unset, a page is centered unless
       * it's a lone admin table, which spans the pane. See
       * `ScreenProps.contentMaxWidth`.
       */
      contentMaxWidth?: boolean | string;
      /** Overrides the footer submit button's text. */
      submitButtonLabel?: string;
      /**
       * Puts the fields back to the values the page is sent after a successful
       * submission, rather than keeping what was submitted.
       */
      resetOnSuccess?: boolean;
      /** Heads the summary of a failed submission's errors. */
      errorSummaryTitle?: string;
      /** Whether cmd/ctrl + S submits, which suits saves but not one-off actions. */
      saveShortcut?: boolean;
      formAdditionalButtons?: ActionItemButton[];
      /**
       * Leaves the form actions out of the footer, for a page that renders its
       * own Save button in the `sidebar-actions` slot, which receives them.
       */
      formActionsInSidebar?: boolean;
      /** See `ScreenProps.hideFooter`. */
      hideFooter?: boolean;
    }>(),
    // Without a default, Vue casts an absent boolean prop to `false`, which
    // would read as the page opting out.
    {contentMaxWidth: undefined, saveShortcut: true}
  );
  const emit = defineEmits<{
    (event: 'change', change: UiChange, values: UiPayload['values']): void;
    (event: 'saved'): void;
  }>();
  const page = usePage();
  const shownUi = shownPayload(() => props.ui);
  /** The payload as the form shows it, with its own refreshes, which can add and remove tabs. */
  const renderedUi = shallowRef(shownUi.value);
  watch(shownUi, (ui) => {
    renderedUi.value = ui;
  });
  const shownSidebarUi = shownPayload(() => props.sidebarUi);
  const inertiaForm = useForm({});
  const {
    advanceBaseline,
    errorPath,
    errors,
    onMutation,
    renderer,
    resetValues,
  } = useInertiaUiRenderer(inertiaForm, () => shownUi.value);
  const {
    advanceBaseline: advanceSidebarBaseline,
    errorPath: sidebarErrorPath,
    errors: sidebarErrors,
    onMutation: onSidebarMutation,
    renderer: sidebarRenderer,
    resetValues: resetSidebarValues,
  } = useInertiaUiRenderer(inertiaForm, () => shownSidebarUi.value ?? null);

  /** Where an error's field can be, for the summary to link to it. */
  function errorPaths(key: string): (string[] | null)[] {
    return [errorPath(key), sidebarErrorPath(key)];
  }
  const elevatedBaseline = shallowRef(structuredClone(currentValues()));

  /**
   * Follows the renderer's own refreshes. A field a refresh reveals, such as
   * one shown once a setting is turned on, starts from the value it was
   * rendered with, so it doesn't count as changed until it is.
   */
  function onRenderedPayload(ui: UiPayload): void {
    renderedUi.value = ui;
    const revealed = Object.entries(toRaw(ui.values)).filter(
      ([key]) => !(key in elevatedBaseline.value)
    );

    if (revealed.length > 0) {
      elevatedBaseline.value = {
        ...elevatedBaseline.value,
        ...structuredClone(Object.fromEntries(revealed)),
      };
    }
  }

  const activeTab = ref<string | null>(null);
  provide(UiActiveTab, activeTab);

  /** The nodes with each scope's children in its place, as the tab strip lays them out. */
  function withoutScopes(nodes: UiNodePayload[]): UiNodePayload[] {
    return nodes.flatMap((node) =>
      node.component === 'craft:scope'
        ? withoutScopes(node.children ?? [])
        : [node]
    );
  }

  /** Whether the selected tab has nothing to save, so it hides the footer and the save shortcut. */
  const activeTabHidesFooter = computed(() =>
    withoutScopes(renderedUi.value.nodes).some(
      (node) =>
        node.component === 'craft:tab' &&
        node.uid === activeTab.value &&
        node.props.hideFooter === true
    )
  );

  /**
   * A tab with nothing to save would leave unsaved changes behind, so it asks
   * first. A slideout guards its own changes when it closes, and keeps the
   * payload it opened with after a save, so discarding there would restore
   * values from before that save.
   */
  provide(UiBeforeTabShow, (tab, event) => {
    if (
      props.submit &&
      !isSlideout &&
      inertiaForm.isDirty &&
      tab.props.hideFooter === true &&
      !activeTabHidesFooter.value
    ) {
      confirmTabDiscardingChanges(event, () => {
        resetValues();
        resetSidebarValues();
      });
    }
  });

  // A slideout leaves out the page's own Save menu items, so there the
  // layout's "Save and continue editing" stands in for the page's, and runs
  // the page's Cmd/Ctrl+S action as the shortcut does.
  const isSlideout = useIsSlideout();

  /** The page's action for Cmd/Ctrl+S, or Cmd/Ctrl+Shift+S with `shift`. */
  function shortcutAction(shift: boolean): FormSubmissionAction | undefined {
    return submissionActions.value.find(
      (item) =>
        item.shortcut &&
        !!item.shift === shift &&
        !item.hidden &&
        !item.disabled
    );
  }

  const save = props.submit
    ? useSettingsSave(inertiaForm, () => props.submit!, {
        keyboardShortcutEnabled: () =>
          props.saveShortcut && !activeTabHidesFooter.value,
        onSaveShortcut: (event) => {
          const action = shortcutAction(event.shiftKey);

          if (action) {
            submitAction(action);
          } else if (!event.shiftKey) {
            save?.({redirect: false});
          }
        },
        hasShiftSaveShortcut: () =>
          submissionActions.value.some(
            (item) =>
              item.shortcut && item.shift && !item.hidden && !item.disabled
          ),
        transform: currentValues,
        onSuccess: (data) => {
          // A slideout's save can't receive a file, so the browser fetches it.
          const {downloadUrl} = (data ?? {}) as {downloadUrl?: unknown};
          if (typeof downloadUrl === 'string') {
            window.location.assign(downloadUrl);
          }

          if (props.resetOnSuccess) {
            renderer.value?.resetValues();
            sidebarRenderer.value?.resetValues();
          } else {
            advanceBaseline();
            advanceSidebarBaseline();
          }
          elevatedBaseline.value = structuredClone(currentValues());
          emit('saved');
        },
        passwordConfirmation: {
          required: () => {
            const elevatedFields = props.elevatedFields;

            if (!elevatedFields) {
              return false;
            }

            const values = currentValues();
            const fields =
              elevatedFields === '*'
                ? [
                    ...new Set([
                      ...Object.keys(elevatedBaseline.value),
                      ...Object.keys(values),
                    ]),
                  ]
                : elevatedFields;

            return fields.some(
              (field) =>
                normalize(values[field]) !==
                normalize(elevatedBaseline.value[field])
            );
          },
        },
      }).save
    : undefined;

  function isSubmissionAction(
    action: FormAction
  ): action is FormSubmissionAction {
    return (
      (!action.type || action.type === 'button') &&
      !('href' in action) &&
      (!('shortcut' in action) ||
        typeof action.shortcut === 'boolean' ||
        action.shortcut == null) &&
      !('onClick' in action && action.onClick) &&
      (!('action' in action) ||
        !action.action ||
        typeof action.action === 'string')
    );
  }

  const submissionActions = computed(() =>
    (props.formActions ?? []).filter(isSubmissionAction)
  );
  const translatedFormActions = computed<ActionItem[]>(() =>
    (props.formActions ?? []).map((action) => {
      if (!isSubmissionAction(action)) {
        return action;
      }

      return {
        ...action,
        action: undefined,
        variant: action.variant ?? (action.destructive ? 'danger' : undefined),
        shortcut: action.shortcut
          ? {key: 'S', shift: !!action.shift}
          : undefined,
        onClick: () => submitAction(action),
      };
    })
  );

  async function submitAction(action: FormSubmissionAction): Promise<void> {
    if (
      !save ||
      inertiaForm.processing ||
      action.hidden ||
      action.disabled ||
      (action.confirm &&
        !(await confirmInDialog({
          label: action.label,
          message: action.confirm,
          confirmLabel: action.label,
          variant:
            action.destructive || action.variant === 'danger'
              ? 'danger'
              : 'primary',
        })))
    ) {
      return;
    }

    const url = action.action;
    save({
      action: url
        ? {
            url: getActionUrl(url),
            method: 'post',
          }
        : undefined,
      data: {
        ...action.params,
        ...(action.redirect ? {redirect: action.redirect} : {}),
      },
      preserveScroll: action.retainScroll ?? false,
      // A slideout only offers the Cmd/Ctrl+S action, which continues editing.
      keepOpen:
        isSlideout ||
        (!action.shift &&
          !action.action &&
          (!!action.shortcut ||
            action.label === t('Save and continue editing'))),
    });
  }

  const isBareTable = computed(() => {
    const [node, ...rest] = shownUi.value.nodes;
    return (
      rest.length === 0 &&
      node?.component === 'craft:admin-table' &&
      // Unset means the page decides, which is flush for a lone table.
      (node.props.appearance ?? 'flush') === 'flush'
    );
  });
  const contentSlot = computed(() => (isBareTable.value ? 'full' : 'default'));
  provide(UiTableFlush, isBareTable);

  /** Whether the fields start with a tab strip, spaced from the header like an element editor's. */
  const hasTabs = computed(
    () =>
      renderedUi.value.nodes.filter((node) => node.component === 'craft:tab')
        .length > (renderedUi.value.alwaysShowTabs ? 0 : 1)
  );

  useAppLayout(() => ({
    form: props.submit ? inertiaForm : null,
    defaultFormActions: props.formActionsInSidebar
      ? []
      : !isSlideout &&
          submissionActions.value.some(
            (action) =>
              !action.hidden &&
              ((action.shortcut && !action.shift) ||
                action.label === t('Save and continue editing'))
          )
        ? []
        : props.defaultFormActions,
    formActions: props.formActionsInSidebar ? [] : translatedFormActions.value,
    formAdditionalButtons: props.formAdditionalButtons,
    submitButtonLabel: props.submitButtonLabel,
    hideFooter: props.hideFooter || activeTabHidesFooter.value,
    contentMaxWidth: props.contentMaxWidth ?? !isBareTable.value,
    onSave: isSlideout && save ? saveInSlideout : save,
  }));

  function saveInSlideout(options?: FormSaveOptions): void {
    const action = options?.redirect === false ? shortcutAction(false) : null;

    if (action) {
      submitAction(action);
    } else {
      save?.(options);
    }
  }

  function setValue(
    path: string[],
    value: UiValue,
    kind: UiChangeKind = 'discrete'
  ): void {
    renderer.value?.setValue(path, value, kind);
  }

  function onChange(change: UiChange, values: UiPayload['values']): void {
    emit('change', change, values);

    if (change.reloadsScreen) {
      void reloadScreen(change.path, values);
    }
  }

  const slideout = useSlideout();
  let revertingReload = false;

  /** Fetches the screen again for a changed value. See `Control::reloadsScreen()`. */
  async function reloadScreen(
    path: string[],
    values: UiPayload['values']
  ): Promise<void> {
    if (revertingReload) {
      return;
    }

    const baseline = shownUi.value.values;
    // Everything but the changed control, so unsaved edits to its siblings still prompt.
    const others = (source: UiPayload['values']) => {
      const rest = JSON.parse(JSON.stringify(source ?? {}));
      unsetValue(rest, path);

      return JSON.stringify(rest);
    };

    const sidebarEdited =
      Object.keys(sidebarRenderer.value?.mutation() ?? {}).length > 0;

    if (
      (others(values) !== others(baseline) || sidebarEdited) &&
      !(await confirmDiscardingChanges())
    ) {
      // Next tick, so the control renders the chosen value before it's put back.
      void nextTick(() => {
        revertingReload = true;
        setValue(path, valueAt(baseline, path));
        revertingReload = false;
      });

      return;
    }

    const url = new URL(
      slideout?.instance.href || window.location.href,
      window.location.origin
    );
    url.searchParams.set(path.at(-1)!, String(valueAt(values, path) ?? ''));

    if (slideout) {
      void slideout.reload({href: url.toString()});
    } else {
      // Discarding the other changes was already asked about above.
      withoutUnsavedChangesGuard(() =>
        router.visit(url.toString(), {preserveScroll: true})
      );
    }
  }

  defineExpose({save, setValue, form: inertiaForm});

  async function refresh(
    values: UiPayload['values'],
    scope: string[] = []
  ): Promise<UiPayload> {
    const {data} = await actionClient.post(props.refreshUrl!, {values, scope});

    if (!data.ui) {
      throw new Error('The refresh endpoint did not return a UI payload.');
    }

    return data.ui;
  }

  function currentValues(): UiPayload['values'] {
    return {
      ...toRaw(renderer.value?.currentValues() ?? shownUi.value.values),
      ...toRaw(
        sidebarRenderer.value?.currentValues() ?? shownSidebarUi.value?.values
      ),
    };
  }

  /**
   * The payload to render, which passes over the one a failed save sends
   * back. That page is built from the stored values, while the form keeps the
   * submitted ones, which the nodes on screen were refreshed for as they
   * changed.
   */
  function shownPayload<T extends UiPayload | undefined>(source: () => T) {
    const shown = shallowRef(source());

    watch(source, (payload) => {
      if (Object.keys(page.props.errors ?? {}).length === 0) {
        shown.value = payload;
      }
    });

    return shown;
  }

  function normalize(value: UiValue): string {
    return (
      JSON.stringify(Array.isArray(value) ? [...value].sort() : value) ?? ''
    );
  }
</script>

<template>
  <component :is="submit ? 'form' : 'div'" @submit.prevent="save?.()">
    <!-- The submit button is in the footer, outside the form, so pressing
         Enter in a field needs one here to submit. -->
    <button
      v-if="submit"
      type="submit"
      class="implicit-submitter"
      tabindex="-1"
      aria-hidden="true"
      :disabled="inertiaForm.processing"
    ></button>
    <!-- The shell's own summary can't tell where a key's field is rendered. -->
    <LayoutSlot v-if="submit && inertiaForm.hasErrors" name="error-summary">
      <ErrorSummary
        :errors="inertiaForm.errors"
        :error-paths="errorPaths"
        :title="errorSummaryTitle"
      />
    </LayoutSlot>
    <CpContainer>
      <template #[contentSlot]>
        <div
          :class="
            isBareTable ? undefined : ['pb-lg', hasTabs ? 'pt-md' : 'pt-lg']
          "
        >
          <UiRenderer
            ref="renderer"
            :payload="shownUi"
            :refresh="refreshUrl ? refresh : undefined"
            :errors="errors"
            @update:payload="onRenderedPayload"
            @update:mutation="onMutation"
            @change="onChange"
          >
            <template
              v-for="(_, slotName) in $slots"
              :key="slotName"
              #[slotName]="slotProps"
            >
              <slot :name="slotName" v-bind="slotProps" />
            </template>
          </UiRenderer>
        </div>
      </template>
    </CpContainer>
    <MetadataDetails :html="metadataHtml">
      <template v-if="shownSidebarUi" #default>
        <div>
          <UiRenderer
            ref="sidebarRenderer"
            :payload="shownSidebarUi"
            :errors="sidebarErrors"
            @update:mutation="onSidebarMutation"
          />
        </div>
        <slot
          name="sidebar-actions"
          :form="inertiaForm"
          :form-action-items="translatedFormActions"
        />
      </template>
      <!-- Without sidebar controls, the actions follow the metadata instead. -->
      <template v-else-if="$slots['sidebar-actions']" #actions>
        <slot
          name="sidebar-actions"
          :form="inertiaForm"
          :form-action-items="translatedFormActions"
        />
      </template>
    </MetadataDetails>
  </component>
</template>

<style scoped>
  .implicit-submitter {
    position: absolute;
    inset-block-start: 0;
    inset-inline-start: 0;
    width: 1px;
    height: 1px;
    padding: 0;
    border: 0;
    overflow: hidden;
    clip-path: inset(50%);
    white-space: nowrap;
  }
</style>
