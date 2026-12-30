<script setup lang="ts">
  import {computed, shallowRef, useTemplateRef} from 'vue';
  import {t} from '@craftcms/ui';
  import {compareElements} from '@/routes/craft/cp/elements';
  import {
    checkDeletionBlockers,
    elementActionRequest,
    runElementAction,
  } from '@/modules/elements/index/element-actions';
  import {selectionAllows} from '@/modules/elements/types/actions';
  import type {
    BulkActionEventDetail,
    BulkActionItem,
    BulkActionParams,
    ElementActionSelection,
    PerformBulkAction,
  } from '@/modules/elements/types/actions';
  import type {ActionItem} from '@/common/types';
  import BulkActionsBarShell from '@/modules/elements/components/BulkActionsBarShell.vue';
  import {useBulkActionSelection} from '@/modules/elements/composables/useBulkActionSelection';
  import {showError} from '@/modules/messages/messages';

  const props = withDefaults(
    defineProps<{
      /** The ids of the elements currently selected in the index. */
      selectedIds: ReadonlyArray<string | number>;
      /**
       * How many elements are selected, when it's more than `selectedIds`
       * holds, such as with every result selected.
       */
      selectedCount?: number;
      /** Whether every element the index lists is selected. */
      selectsAll?: boolean;
      /** Selected row data used by capability checks and client actions. */
      selectedElements?: ReadonlyArray<ElementActionSelection>;
      /** The serialized bulk action descriptors for the active source. */
      actions?: Array<BulkActionItem> | null;
      /** The element type class string, posted to the perform endpoint. */
      elementType: string;
      /** The active source key, posted so the server rebuilds the same query. */
      source?: string | null;
      /** The render context (e.g. `index`), posted to the perform endpoint. */
      context?: string;
      /** Additional request parameters for embedded or specialized indexes. */
      params?: BulkActionParams;
      /** Embedded indexes prepare their owner before executing an action. */
      perform?: PerformBulkAction;
      /**
       * The site the index lists elements in, for selected rows that don't
       * name their own, as only structure view's do.
       */
      siteId?: number | null;
    }>(),
    {
      actions: () => [],
      selectedElements: () => [],
      source: null,
      context: 'index',
      params: () => ({}),
    }
  );

  const emit = defineEmits<{
    /** Emitted after an action succeeds, so the parent can refresh + clear. */
    (e: 'performed'): void;
    /** Emitted to clear the current selection. */
    (e: 'clear'): void;
    /** Client-side action for the selected element. */
    (e: 'edit' | 'view', detail: BulkActionEventDetail): void;
  }>();

  // Set Status gets its own button alongside the menu (it's the most-reached-for
  // action), so it's pulled out of the menu list below.
  const SET_STATUS_KEY = 'CraftCms\\Cms\\Element\\Actions\\SetStatus';

  const bar = useTemplateRef('bar');
  const performing = shallowRef(false);

  const {
    selectedCount: selectedIdCount,
    appliesToSelection,
    onOwnedEvent,
    invokerFor,
  } = useBulkActionSelection({
    selectedIds: () => props.selectedIds,
    root: () => bar.value?.root,
    elementType: () => props.elementType,
    selectedElements: () => props.selectedElements,
  });

  const selectedCount = computed(
    () => props.selectedCount ?? selectedIdCount.value
  );

  /**
   * Whether an action can be performed on the selection. Actions that can't
   * are left out: single-element actions with more than one selected, ones
   * that take another number of elements, too many elements for one that
   * can't run from a queue job, or, with every result selected, a
   * client-side action that needs every selected row loaded or one that
   * shows the selected elements' deletion blockers, as Delete does.
   */
  function availableForSelection(item: BulkActionItem): boolean {
    if (item.bulk === false && selectedCount.value > 1) return false;

    if (
      item.selectionCount !== undefined &&
      selectedCount.value !== item.selectionCount
    )
      return false;

    if (
      item.syncLimit !== undefined &&
      !item.queueable &&
      selectedCount.value > item.syncLimit
    )
      return false;

    return !(
      props.selectsAll &&
      (item.action?.type === 'event' || item.deletionBlockers)
    );
  }

  const COMPARE_EVENT = 'craft:compare-elements';

  /**
   * Whether the selected elements have the same field layout, so the Compare
   * screen can line up their fields. Rows that don't name their layout are
   * taken to.
   */
  const selectionSharesFieldLayout = computed(() => {
    const [from, to] = props.selectedElements.map(
      (element) => element.fieldLayoutId
    );

    return (
      from === undefined || to === undefined || (from !== null && from === to)
    );
  });

  const availableActions = computed(() =>
    (props.actions ?? []).filter(
      (item) =>
        appliesToSelection(item) &&
        availableForSelection(item) &&
        selectionAllows(item, props.selectedElements) &&
        (item.action?.type !== 'event' ||
          item.action.name !== COMPARE_EVENT ||
          selectionSharesFieldLayout.value)
    )
  );

  /**
   * Where Compare goes: the Compare screen with the two selected elements side
   * by side, in the order they were selected, in the sites the index shows
   * them in. Closing it comes back here.
   */
  const compareUrl = computed(() => {
    if (props.selectedIds.length !== 2) {
      return null;
    }

    const [fromId, toId] = props.selectedIds as [
      string | number,
      string | number,
    ];
    const siteId = (id: string | number) =>
      props.selectedElements.find(
        (element) => String(element.id) === String(id)
      )?.siteId ??
      props.siteId ??
      undefined;

    return compareElements.url(
      {fromId, toId},
      {
        query: {
          siteId: siteId(toId),
          fromSiteId: siteId(fromId),
          returnUrl: window.location.href,
        },
      }
    );
  });

  const setStatusAction = computed<BulkActionItem | undefined>(() =>
    availableActions.value.find((item) => item.key === SET_STATUS_KEY)
  );

  const menuItems = computed<Array<BulkActionItem>>(() =>
    availableActions.value.filter((item) => item.key !== SET_STATUS_KEY)
  );

  /**
   * Map the server descriptors to `ActionItem`s for `ActionMenu` /
   * `craft-action-item`. The server bakes the action class + its settings into
   * `action.body`; we merge the live selection (`elementIds`) and index context
   * (`elementType`, `source`, `context`) so the perform endpoint can rebuild the
   * same query the index used. `runAction()` then handles the request, confirm,
   * spinner, and feedback — no bespoke code here.
   *
   * `event` actions run client-side instead: the selection merges into the
   * event detail, and a listener (e.g. `craft:copy-elements`) handles it. The
   * detail's `indexParams` are the ones `http` actions post, so a listener can
   * send its own request to the perform endpoint within the index's scope.
   */
  const menuActions = computed<Array<ActionItem>>(() =>
    menuItems.value.map((item): ActionItem => {
      const variant = item.variant ?? (item.destructive ? 'danger' : undefined);

      // Disabled actions (e.g. Duplicate in a full nested element field)
      // render inert.
      if (item.disabled || !item.action) {
        return {
          type: 'button',
          label: item.label,
          variant,
          disabled: true,
        };
      }

      if (
        item.action.type === 'event' &&
        item.action.name === COMPARE_EVENT &&
        compareUrl.value
      ) {
        return {type: 'link', label: item.label, href: compareUrl.value};
      }

      if (
        item.action.type === 'event' &&
        ['craft:edit-element', 'craft:view-element'].includes(item.action.name)
      ) {
        const type =
          item.action.name === 'craft:edit-element' ? 'edit' : 'view';

        return {
          type: 'button',
          label: item.label,
          variant,
          onClick: (event) => {
            if (!(event.currentTarget instanceof HTMLElement)) {
              return;
            }

            emit(type, {
              elementIds: props.selectedIds,
              elementType: props.elementType,
              trigger: invokerFor(event.currentTarget),
            });
          },
        };
      }

      if (item.action.type === 'event') {
        return {
          type: 'button',
          label: item.label,
          variant,
          action: {
            ...item.action,
            detail: {
              ...item.action.detail,
              elementType: props.elementType,
              elementIds: props.selectedIds,
              indexParams: requestParams(),
            },
          },
        } satisfies ActionItem;
      }

      if (item.action.type === 'http' || item.action.type === 'download') {
        if (!props.perform && !item.deletionBlockers) {
          return {
            type: 'button',
            label: item.label,
            variant,
            action: elementActionRequest(item, requestParams()),
            feedback: {success: {message: t('Done')}},
          } satisfies ActionItem;
        }

        return {
          label: item.label,
          variant,
          onClick: (event) => void performItem(item, event),
        };
      }

      return {
        type: 'button',
        label: item.label,
        variant,
        action: item.action,
        feedback: {success: {message: t('Done')}},
      } satisfies ActionItem;
    })
  );

  function requestParams(overrides: BulkActionParams = {}): BulkActionParams {
    return {
      elementType: props.elementType,
      source: props.source,
      context: props.context,
      elementIds: props.selectedIds,
      ...props.params,
      ...overrides,
    };
  }

  async function execute(
    item: BulkActionItem,
    params: BulkActionParams,
    sourceEvent?: Event
  ): Promise<boolean> {
    performing.value = true;

    try {
      const trigger =
        sourceEvent?.currentTarget instanceof Element
          ? sourceEvent.currentTarget
          : undefined;

      await runElementAction(item, params, {
        trigger,
        sourceEvent,
      });

      if (item.action?.type === 'http') {
        emit('performed');
      }

      return true;
    } catch {
      return false;
    } finally {
      performing.value = false;
    }
  }

  async function performItem(item: BulkActionItem, sourceEvent?: Event) {
    if (performing.value) {
      return;
    }

    // The selection can change while the deletion blockers are shown, so the
    // action is performed on the elements that were checked. An embedded
    // index's overrides name the owner it prepared, which is checked instead.
    const params = requestParams();
    const siteId = props.siteId;
    const run = async (overrides: BulkActionParams = {}) => {
      const request = {...params, ...overrides};
      const checkedItem = await checkDeletionBlockers(item, {
        elementType: request.elementType as string,
        elementIds: request.elementIds as ReadonlyArray<string | number>,
        siteId: siteId ?? request.ownerSiteId,
        ownerId: request.ownerId,
      });

      return checkedItem ? execute(checkedItem, request, sourceEvent) : false;
    };

    if (props.perform) {
      try {
        await props.perform(item, run);
      } catch (cause) {
        showError(
          cause instanceof Error ? cause.message : t('A server error occurred.')
        );
      }

      return;
    }

    await run();
  }

  /**
   * Preview file is single-element, so it previews the one selected asset.
   */
  onOwnedEvent('craft:preview-file', (event) => {
    const [id] = event.detail.elementIds ?? props.selectedIds;

    if (id !== undefined) {
      new Craft.PreviewFileModal(Number(id));
    }
  });

  /**
   * New sibling and new child actions open the new element's edit page, with
   * the selected element as the one to place it by.
   */
  onOwnedEvent('craft:new-element', (event) => {
    const [id] = event.detail.elementIds ?? props.selectedIds;
    const {url, param}: Record<string, unknown> = event.detail;

    if (
      id === undefined ||
      typeof url !== 'string' ||
      typeof param !== 'string'
    ) {
      return;
    }

    const target = new URL(url, window.location.origin);
    target.searchParams.set(param, String(id));
    window.location.assign(target.href);
  });

  function setStatus(status: 'enabled' | 'disabled') {
    const item = setStatusAction.value;
    if (!item?.action || item.action.type !== 'http') {
      return;
    }

    void performItem({
      ...item,
      action: {...item.action, body: {...item.action.body, status}},
    });
  }
</script>

<template>
  <BulkActionsBarShell
    ref="bar"
    :selected-count="selectedCount"
    :actions="menuActions"
    @performed="emit('performed')"
    @clear="emit('clear')"
  >
    <template #status>
      <craft-action-menu
        v-if="setStatusAction"
        .disabled="setStatusAction.disabled || performing"
      >
        <craft-button
          slot="invoker"
          type="button"
          size="small"
          .loading="performing"
        >
          {{ setStatusAction.label }}
          <craft-icon name="chevron-down" slot="suffix"></craft-icon>
        </craft-button>

        <div slot="content">
          <craft-action-item @click="setStatus('enabled')">
            <craft-indicator fill="success"></craft-indicator>
            {{ t('Enabled') }}
          </craft-action-item>
          <craft-action-item @click="setStatus('disabled')">
            <craft-indicator fill="danger"></craft-indicator>
            {{ t('Disabled') }}
          </craft-action-item>
        </div>
      </craft-action-menu>
    </template>

    <template v-if="$slots.center" #center>
      <slot name="center" />
    </template>

    <slot />
  </BulkActionsBarShell>
</template>
