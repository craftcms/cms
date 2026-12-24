<script setup lang="ts">
  import {actionClient, t} from '@craftcms/ui';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import {router} from '@inertiajs/vue3';
  import type {ColumnDef} from '@tanstack/vue-table';
  import {computed, h, inject, provide, ref, shallowRef} from 'vue';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import CpLink from '@/common/components/CpLink.vue';
  import Date from '@/common/components/Date.vue';
  import LayoutSlot from '@/common/components/LayoutSlot.vue';
  import {
    TableAppearance,
    type ActionItemButton,
    type ActionItemLink,
    type PaginationData,
    type TableAppearanceValue,
  } from '@/common/types';
  import {createCraftColumnHelper} from '@/common/table/createCraftColumnHelper';
  import type {CraftTableFeatures} from '@/common/table/craftTable';
  import AdminTable from '@/modules/admin-table/components/AdminTable.vue';
  import CreateActionButton from '@/modules/admin-table/components/CreateActionButton.vue';
  import DeleteButton from '@/modules/admin-table/components/DeleteButton.vue';
  import type {
    AdminTableHandle,
    AdminTablePage,
    AdminTableRequest,
    AdminTableReorder,
  } from '@/modules/admin-table/types';
  import type {
    BulkAction,
    BulkActionItem,
  } from '@/modules/elements/types/actions';
  import {AdminTableCreateSlideout} from '@/modules/admin-table/create-slideout';
  import {useElementQuickEdit} from '@/modules/elements/composables/useElementQuickEdit';
  import {DeletionBlockersModal} from '@/modules/deletion-blockers-modal/deletion-blockers-modal';
  import UiModal from './UiModal.vue';
  import TableActionButton from './table/TableActionButton.vue';
  import {useInertiaTable} from './useInertiaTable';
  import {useSlideout} from '@/common/slideouts/useSlideout';
  import {UiTableFlush, UiTableRefresh} from './runtime';
  import type {UiValues} from './types';

  import type {
    BulkActionDescriptor,
    BulkActionMenu,
    BulkActionSingle,
    TableActions,
    TableCellValue,
    TableDate,
    TableHtml,
    TableIcon,
    TableLink,
    TableMenu,
    TableModalAction,
    TableNodePayload,
    TableRow,
  } from './table-types';
  import {
    showError,
    showMessagesFromResponse,
    showNotice,
  } from '@/modules/messages/messages';

  const props = defineProps<{
    node: TableNodePayload;
    /** Overrides the node's own appearance. */
    appearance?: TableAppearanceValue;
    /**
     * Replaces the default refresh after the table's rows change, for a
     * table that isn't part of the page's own `ui` (such as one in a slideout).
     */
    onRefresh?: () => void;
  }>();
  /** Whether the create button is in the table's toolbar, rather than the page header or below the table. */
  const createActionInToolbar = computed(
    () => props.node.props.createActionPosition === 'toolbar'
  );
  const pageTableFlush = inject(UiTableFlush, ref(false));
  const onRefresh = props.onRefresh ?? inject(UiTableRefresh, undefined);
  provide(UiTableFlush, ref(false));
  const quickEdit = useElementQuickEdit({refreshResults: refreshTable});
  provide(
    AdminTableCreateSlideout,
    computed(() =>
      props.node.props.createSlideout
        ? {
            width: props.node.props.createSlideoutWidth ?? undefined,
            onSaved: quickEdit.onSaved,
          }
        : null
    )
  );

  /**
   * The prop, then the node's own appearance, then `flush` when the table is
   * all the page has, so it spans the page like an index.
   */
  const appearance = computed<TableAppearanceValue>(
    () =>
      props.appearance ??
      props.node.props.appearance ??
      (pageTableFlush.value ? TableAppearance.Flush : TableAppearance.Plain)
  );

  const slots = defineSlots<{
    /** The page owns submission and refreshing when replacing the deletion dialog. */
    'delete-modal'?(props: {
      row: TableRow;
      label: string;
      close: () => void;
    }): unknown;
    'empty-row'?(): unknown;
  }>();
  const adminTable = ref<AdminTableHandle>();
  const inertia = useInertiaTable(() => props.node);
  const slideout = useSlideout();
  const deletePending = shallowRef(false);
  const deletable = computed(
    () => props.node.props.deletable ?? !!props.node.props.deleteUrl
  );

  // Endpoint preferences are shared across screens that use the same endpoint.
  const storageKey = props.node.props.dataUrl
    ? `adminTable.${new URL(props.node.props.dataUrl, window.location.origin).pathname}`
    : `adminTable.${window.location.pathname}.${props.node.uid}`;

  async function loadRows(
    request: AdminTableRequest,
    signal: AbortSignal
  ): Promise<AdminTablePage<TableRow>> {
    const {data} = await actionClient.post<{
      data: TableRow[];
      pagination: PaginationData;
    }>(
      props.node.props.dataUrl!,
      {
        page: request.page,
        per_page: request.perPage,
        search: request.search,
        status: request.status,
        sort: request.sort,
      },
      {signal}
    );
    return {rows: data.data, pagination: data.pagination};
  }

  function sortValue(row: TableRow, key: string): string | number {
    const value =
      row._sort && key in row._sort
        ? row._sort[key]
        : cellText(row[key] ?? null);
    return typeof value === 'number' ? value : String(value ?? '');
  }

  function cellText(value: TableCellValue): string {
    if (value === null || value === undefined) return '';
    if (typeof value !== 'object') return String(value);
    if (Array.isArray(value)) return value.map((link) => link.label).join(' ');
    if ('date' in value) return value.date;
    if ('actions' in value) return '';
    // `html` cells could hold anything (a working custom element, not just markup) — there's no
    // safe, generic way to reduce that to plain text, so a row relying on one for its primary
    // content needs its own explicit `_search` to stay searchable.
    if ('html' in value) return '';
    return value.label ?? '';
  }

  /** Names the row, as its selection checkbox and delete button do. */
  function rowLabel(row: TableRow): string {
    return (
      cellText(row[props.node.props.columns[0]?.key ?? ''] ?? null) ||
      String(row.id)
    );
  }

  function rowSearchText(row: TableRow): string {
    const text =
      row._search ??
      props.node.props.columns
        .map((column) => cellText(row[column.key] ?? null))
        .join(' ');

    return text.toLowerCase();
  }

  const columnHelper = createCraftColumnHelper<TableRow>();

  const hasCreateAction = computed(
    () =>
      (!!props.node.props.createUrl && !!props.node.props.createLabel) ||
      !!props.node.props.createMenuItems?.length
  );

  function isMenu(
    value:
      | TableLink
      | TableLink[]
      | TableMenu
      | TableIcon
      | TableHtml
      | TableDate
  ): value is TableMenu {
    return !Array.isArray(value) && 'items' in value;
  }

  function isIcon(
    value:
      | TableLink
      | TableLink[]
      | TableMenu
      | TableIcon
      | TableHtml
      | TableDate
  ): value is TableIcon {
    return !Array.isArray(value) && 'icon' in value;
  }

  function isHtml(
    value:
      | TableLink
      | TableLink[]
      | TableMenu
      | TableIcon
      | TableHtml
      | TableDate
  ): value is TableHtml {
    return !Array.isArray(value) && 'html' in value;
  }

  function isBulkActionMenu(
    action: BulkActionDescriptor
  ): action is BulkActionMenu {
    return 'items' in action;
  }

  function renderLink(link: TableLink) {
    if (!link.url) {
      return link.label;
    }

    const url = link.url;

    return h(
      CpLink,
      {
        href: url,
        inertia: !link.slideout,
        ...(link.slideout
          ? {
              'data-cp-url': url,
              'data-editable': '',
              'data-slideout-width': link.slideoutWidth ?? undefined,
              onClick: (event: MouseEvent) =>
                onLinkClick({...link, url}, event),
            }
          : {}),
      },
      () => link.label
    );
  }

  function onLinkClick(
    link: TableLink & {url: string},
    event: MouseEvent
  ): void {
    // A modified click still follows the link, to open the screen in a tab.
    if (
      event.altKey ||
      event.ctrlKey ||
      event.metaKey ||
      event.shiftKey ||
      event.button !== 0
    ) {
      return;
    }

    event.preventDefault();
    const target = event.currentTarget as HTMLElement;
    openLinkSlideout(
      link,
      target
        .closest('craft-action-menu')
        ?.querySelector<HTMLElement>('[slot="invoker"]') ?? target
    );
  }

  function openLinkSlideout(
    link: TableLink & {url: string},
    opener: HTMLElement | null
  ): void {
    quickEdit.openEditor(link.url, opener, {
      width: link.slideoutWidth ?? undefined,
    });
  }

  function renderActions(cell: TableActions) {
    return h(
      'div',
      {class: 'flex flex-nowrap justify-end gap-sm'},
      cell.actions.map((action) =>
        h(TableActionButton, {action, onDone: refreshTable})
      )
    );
  }

  function renderIcon(icon: TableIcon) {
    return h('craft-icon', {
      name: icon.icon,
      label: icon.label,
      'data-color': icon.color,
    });
  }

  function renderHtmlCell(cell: TableHtml) {
    return h('div', {innerHTML: cell.html});
  }

  function isModalAction(
    item: TableLink | TableModalAction
  ): item is TableModalAction {
    return 'modalUrl' in item && 'actionUrl' in item;
  }

  const menuModal = shallowRef<TableModalAction | null>(null);

  function onMenuModalSubmitted(): void {
    menuModal.value = null;
    refreshTable();
  }

  function renderMenu(menu: TableMenu) {
    return h(
      ActionMenu,
      {
        label: menu.label,
        actions: menu.items.map((item): ActionItemButton | ActionItemLink =>
          isModalAction(item)
            ? {
                type: 'button',
                label: item.label,
                onClick: () => {
                  menuModal.value = item;
                },
              }
            : {
                type: 'link',
                href: item.url ?? '#',
                label: item.label,
                onClick:
                  item.slideout && item.url
                    ? (event: Event) =>
                        onLinkClick(
                          {...item, url: item.url!},
                          event as MouseEvent
                        )
                    : undefined,
              }
        ),
      },
      {
        // Without the slot `craft-action-menu` has no invoker, and files the button
        // away with its content.
        //
        // The label reads as plain cell text until its row (`DataTable`'s
        // `cp-table-row`) is hovered or focused, or its menu is open, so a column of
        // these doesn't turn into a column of buttons. Where there's no hover to
        // reveal it, the chevron stays put.
        invoker: ({attributes}: {attributes: Record<string, string>}) =>
          h(
            'craft-button',
            {
              ...attributes,
              type: 'button',
              size: 'small',
              variant: 'plain',
              flush: '',
              class: 'group',
            },
            [
              menu.label,
              h('craft-icon', {
                name: 'chevron-down',
                slot: 'suffix',
                class:
                  'transition-opacity [@media(hover:hover)]:opacity-0 [.cp-table-row:hover_&]:opacity-100 [.cp-table-row:focus-within_&]:opacity-100 group-aria-expanded:opacity-100',
              }),
            ]
          ),
      }
    );
  }

  const columns = computed(() => {
    const cols: ColumnDef<CraftTableFeatures, TableRow, any>[] =
      props.node.props.columns.map((column, columnIndex) =>
        columnHelper.accessor(column.key, {
          header: column.label,
          enableSorting: !!column.sortable,
          meta: {
            trackSize: column.width,
            columnClass: column.thin ? 'thin' : undefined,
            headerSrOnly: column.headerSrOnly,
            wrap: column.wrap,
            cellTag: column.rowHeader ? 'th' : undefined,
          },
          cell: ({getValue, row}) => {
            const value = getValue();
            let rendered;

            if (Array.isArray(value)) {
              rendered = value.flatMap((link, index) => [
                index > 0 ? ', ' : '',
                renderLink(link),
              ]);
            } else if (value !== null && typeof value === 'object') {
              if ('actions' in value) rendered = renderActions(value);
              else if (isMenu(value)) rendered = renderMenu(value);
              else if (isIcon(value)) rendered = renderIcon(value);
              else if (isHtml(value)) rendered = renderHtmlCell(value);
              else if ('date' in value) rendered = h(Date, {value: value.date});
              else rendered = renderLink(value);
            } else {
              rendered = value ?? '';
            }

            const status = row.original._status;
            if (columnIndex === 0 && status) {
              return h('div', {class: 'flex flex-nowrap gap-sm items-center'}, [
                h('craft-indicator', {
                  fill: status.fill,
                  label: status.label ?? undefined,
                  appearance:
                    status.value === 'disabled' ? 'outline' : undefined,
                }),
                rendered,
              ]);
            }

            return rendered;
          },
        })
      );

    if (deletable.value) {
      cols.push(
        columnHelper.actions(
          ({row}) => {
            const actions = [];

            if (
              (row.original._deletable !== false ||
                row.original._deleteDisabledReason) &&
              deleteUrl(row.original)
            ) {
              actions.push(
                h(DeleteButton, {
                  label:
                    row.original._deleteLabel ??
                    t('Delete {name}', {name: rowLabel(row.original)}),
                  disabled: deletePending.value,
                  disabledReason: row.original._deleteDisabledReason,
                  onClick: () => deleteRow(row.original),
                })
              );
            }

            return actions;
          },
          {meta: {trackSize: '60px', columnClass: 'thin'}}
        )
      );
    }

    return cols;
  });

  const hasBulkFooter = computed(
    () =>
      !!props.node.props.bulkDeleteUrl ||
      props.node.props.bulkActions.length > 0 ||
      props.node.props.statusActions.length > 0 ||
      !!props.node.props.moveToPageUrl
  );

  async function reorderRows(move: AdminTableReorder<TableRow>): Promise<void> {
    const ids = move.rows.map((row) => row.id);
    await actionClient.post(
      props.node.props.reorderUrl!,
      move.paginated
        ? {
            id: move.row.id,
            toPosition: (move.page - 1) * move.pageSize + move.finishIndex,
          }
        : {ids}
    );
    // A keyboard move has said where the row went already.
    if (!move.announced) notifyOrderUpdated();
    if (!move.paginated) refreshUi();
  }

  async function moveToPage(
    id: string | number,
    page: number,
    pageSize: number
  ): Promise<void> {
    await actionClient.post(props.node.props.moveToPageUrl!, {
      id,
      page,
      per_page: pageSize,
    });
    notifyOrderUpdated();
  }

  function notifyOrderUpdated(): void {
    showNotice(props.node.props.reorderSuccessMessage ?? t('Order updated.'));
  }

  function onOrderFailed(): void {
    showError(props.node.props.reorderFailMessage ?? t('Couldn’t reorder.'));
  }

  const deletingRow = ref<TableRow | null>(null);

  function deleteUrl(row: TableRow): string | null {
    return row._deleteUrl ?? props.node.props.deleteUrl;
  }

  async function submitDelete(
    url: string,
    data: {id?: string | number; ids?: Array<string | number>}
  ): Promise<boolean> {
    if (deletePending.value) return false;

    deletePending.value = true;

    try {
      const response = await actionClient.delete(url, {data});
      showMessagesFromResponse(response.data);

      return true;
    } catch (error: any) {
      showError(
        error?.response?.data?.message ?? t('A server error occurred.')
      );
      return false;
    } finally {
      deletePending.value = false;
    }
  }

  async function deleteRow(row: TableRow): Promise<void> {
    const url = deleteUrl(row);
    if (
      !url ||
      deletePending.value ||
      row._deletable === false ||
      row._deleteDisabledReason
    )
      return;

    let blockersConfirmed = false;
    const blockerType = props.node.props.deletionBlockerType;
    if (blockerType && row.id !== undefined) {
      const result = await DeletionBlockersModal.confirm(blockerType, row.id);
      if (!result) return;
      blockersConfirmed = result !== true;
    }

    if (slots['delete-modal']) {
      deletingRow.value = row;
      return;
    }

    const message =
      row._deleteConfirmMessage ??
      props.node.props.deleteConfirmMessage ??
      t('Are you sure you want to delete “{name}”?', {name: rowLabel(row)});

    if (
      !blockersConfirmed &&
      !(await confirmInDialog({
        label: t('Delete {name}', {name: rowLabel(row)}),
        message,
        confirmLabel: t('Delete'),
      }))
    ) {
      return;
    }

    if (!(await submitDelete(url, {id: row.id}))) return;

    if (row.id !== undefined) adminTable.value?.removeRows([row.id]);
    refreshTable();
  }

  async function deleteSelected(): Promise<void> {
    const ids = adminTable.value?.selectedIds ?? [];
    const url = props.node.props.bulkDeleteUrl;

    if (!ids.length || !url || deletePending.value) return;

    const message =
      props.node.props.bulkDeleteConfirmMessage ??
      t(
        'Are you sure you want to delete {num, number} {num, plural, =1{item} other{items}}?',
        {num: ids.length}
      );

    if (
      !(await confirmInDialog({
        label: t('Delete items'),
        message,
        confirmLabel: t('Delete'),
      }))
    ) {
      return;
    }

    if (!(await submitDelete(url, {ids}))) return;

    adminTable.value?.removeRows(ids);
    refreshTable();
  }

  // `BulkActionsBar` handles the request, per-row-vs-bulk disabling, and
  // refresh itself once this is declarative — see its own `resolveItem()`.
  function bulkActionToItem(action: BulkActionSingle): BulkActionItem {
    return {
      key: action.url,
      label: action.label,
      bulk: action.allowMultiple === false ? false : undefined,
      fill: action.fill,
      action: {
        type: 'http',
        url: action.url,
        // Server JSON, trusted to be UiValue-shaped at runtime.
        body: action.params as UiValues | undefined,
      },
    };
  }

  const footerActionItems = computed((): Array<BulkAction> => {
    const items: Array<BulkAction> = props.node.props.bulkActions.map(
      (action) =>
        isBulkActionMenu(action)
          ? {
              type: 'group',
              heading: action.label,
              items: action.items.map(bulkActionToItem),
            }
          : bulkActionToItem(action)
    );

    if (props.node.props.bulkDeleteUrl) {
      items.push({
        key: 'delete',
        label: t('Delete'),
        variant: 'danger',
        onClick: deleteSelected,
      });
    }

    return items;
  });

  const statusActionItems = computed((): Array<BulkAction> =>
    props.node.props.statusActions.map(bulkActionToItem)
  );

  function onLoadFailed(): void {
    showError(t('An error occurred.'));
  }

  function refreshUi(): void {
    if (onRefresh) {
      onRefresh();

      return;
    }

    // In a slideout, the table is on the panel's screen, not the page behind.
    if (slideout) {
      void slideout.reload({preserveState: true}).catch(() => {});

      return;
    }

    router.reload({only: ['ui']});
  }

  function refreshTable(): void {
    if (onRefresh) {
      onRefresh();

      return;
    }

    if (!props.node.props.pagination) refreshUi();

    void adminTable.value?.refresh();
  }
</script>

<template>
  <div :data-ui-node="node.uid" @dblclick="quickEdit.onDblClick">
    <LayoutSlot
      v-if="hasCreateAction && node.props.createActionPosition === 'header'"
      name="content-actions"
    >
      <CreateActionButton
        :label="node.props.createLabel"
        :url="node.props.createUrl"
        :menu-items="node.props.createMenuItems"
      />
    </LayoutSlot>

    <AdminTable
      ref="adminTable"
      :appearance="appearance"
      :layout="node.props.layout"
      :spacing="node.props.spacing ?? undefined"
      :rows="node.props.rows"
      :columns="columns"
      :load-rows="
        node.props.pagination
          ? inertia.loadRows
          : node.props.dataUrl
            ? loadRows
            : undefined
      "
      :storage-key="storageKey"
      :pagination="node.props.pagination"
      :request-state="inertia.requestState.value"
      :page-size="node.props.perPage"
      :page-size-options="node.props.perPageOptions"
      :get-row-label="rowLabel"
      :get-search-text="rowSearchText"
      :get-row-status="(row) => row._status?.value"
      :get-sort-value="sortValue"
      :can-select-row="
        (row) => row._deletable !== false && !row._deleteDisabledReason
      "
      :reorderable="!!node.props.reorderUrl"
      :can-reorder-row="(row) => row._reorderable !== false"
      :reorder-rows="node.props.reorderUrl ? reorderRows : undefined"
      :move-to-page="node.props.moveToPageUrl ? moveToPage : undefined"
      :selectable="hasBulkFooter"
      :interactions-disabled="deletePending"
      :show-footer="node.props.showFooter"
      :actions="footerActionItems"
      :statuses="statusActionItems"
      :searchable="node.props.searchable"
      :search-placeholder="node.props.searchPlaceholder"
      :status-filter-options="node.props.statusFilterOptions"
      :columns-toggleable="node.props.columnsToggleable"
      :hidden-columns-by-default="node.props.hiddenColumnsByDefault"
      :empty-message="node.props.emptyMessage"
      :create-label="node.props.createLabel"
      :create-url="createActionInToolbar ? node.props.createUrl : null"
      :create-menu-items="
        createActionInToolbar ? node.props.createMenuItems : null
      "
      ids-field="ids"
      @action-error="onOrderFailed"
      @load-error="onLoadFailed"
      @action-performed="refreshUi"
    >
      <template v-if="$slots['empty-row']" #empty-row>
        <slot name="empty-row" />
      </template>
      <template
        v-if="hasCreateAction && node.props.createActionPosition === 'header'"
        #empty-actions
      >
        <CreateActionButton
          :label="node.props.createLabel"
          :url="node.props.createUrl"
          :menu-items="node.props.createMenuItems"
        />
      </template>
    </AdminTable>
    <div
      v-if="hasCreateAction && node.props.createActionPosition === 'end'"
      class="mt-lg"
    >
      <CreateActionButton
        :label="node.props.createLabel"
        :url="node.props.createUrl"
        :menu-items="node.props.createMenuItems"
        variant="dashed"
      />
    </div>
    <slot
      v-if="deletingRow"
      name="delete-modal"
      :row="deletingRow"
      :label="cellText(deletingRow[node.props.columns[0]?.key ?? ''] ?? null)"
      :close="() => (deletingRow = null)"
    />
    <UiModal
      v-if="menuModal"
      :modal-url="menuModal.modalUrl"
      :action-url="menuModal.actionUrl"
      :params="menuModal.params"
      @close="menuModal = null"
      @submitted="onMenuModalSubmitted"
    />
  </div>
</template>
