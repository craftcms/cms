<script setup lang="ts">
  import {usePasteElementsShortcut} from '@/modules/elements/composables/usePasteElementsShortcut';
  import '@craftcms/ui/components/chip/chip';
  import {actionClient, t} from '@craftcms/ui';
  import {
    computed,
    defineAsyncComponent,
    nextTick,
    reactive,
    ref,
    useId,
    watch,
  } from 'vue';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import ElementList from '@/modules/elements/components/ElementList.vue';
  import {useElementList} from '@/modules/elements/composables/useElementList';
  import {createElementActionMenu} from '@/modules/elements/composables/useElementActionMenu';
  import type {UiChangeKind, UiControlPayload} from './types';
  import {inputName} from './runtime';
  import {useUiPreview} from './uiPreview';
  import {openElementEditor} from '@/modules/elements/open-element-editor';
  import SelectionToolbar from './element-select/SelectionToolbar.vue';
  import RelationSearch from './element-select/RelationSearch.vue';
  import {chipMenu, selectionMenu} from './element-select/chipMenu';
  import {usePasteableElements} from './element-select/usePasteableElements';
  import {elementFocusTarget} from './element-select/elementFocusTarget';
  import {useElementPresentations} from '@/modules/elements/element-presentations';
  import {useFocusThroughRedraw} from '@/common/composables/useFocusThroughRedraw';
  import type {
    ElementPresentation,
    ElementSelectProps,
  } from './element-select/types';

  // Only Assets fields that allow uploads render it, so it brings Uppy with it
  // on demand.
  const AssetUploadButton = defineAsyncComponent(
    () => import('@/pages/assets/AssetUploadButton.vue')
  );

  const props = defineProps<{
    control: UiControlPayload<ElementSelectProps>;
    value: Array<number | string> | number | string | null | undefined;
    editable: boolean;
  }>();
  const emit = defineEmits<{
    (
      event: 'update:value',
      value: number[] | number | null,
      kind: UiChangeKind
    ): void;
  }>();

  const presentations = reactive(new Map<number, ElementPresentation>());
  const id = useId();
  const providedPresentations = computed(
    () =>
      new Map(
        props.control.props.elements.map((element) => [element.id, element])
      )
  );

  const limit = computed(() => props.control.props.limit);

  /**
   * Uploads come from `AssetSelect`, which is the only Control that sends these
   * props — every other element type omits them entirely.
   */
  const showUpload = computed(
    () => props.editable && props.control.props.canUpload === true
  );
  const uploadKinds = computed(() => {
    const kind = props.control.props.criteria.kind;

    return kind === undefined ? undefined : ([kind].flat() as string[]);
  });

  const ids = computed(() =>
    (Array.isArray(props.value)
      ? props.value
      : // Loose on purpose: absent means the same as empty here — a relation
        // nested in a block the server has just minted resolves its path to
        // undefined for a beat.
        props.value == null || props.value === ''
        ? []
        : [props.value]
    ).map(elementId)
  );

  function updateValue(ids: number[]): void {
    emit(
      'update:value',
      props.control.props.single ? (ids[0] ?? null) : ids,
      'discrete'
    );
  }

  /** `next`, cut down to the field's limit from the start. */
  function withinLimit(next: number[]): number[] {
    return limit.value === null
      ? next
      : next.slice(0, Math.max(limit.value, 1));
  }

  /**
   * A field that maintains hierarchy keeps its elements in structure order,
   * nested by level, as Craft 5's `_elements/structurelist` drew them.
   */
  const maintainHierarchy = computed(
    () => props.control.props.maintainHierarchy === true
  );

  /**
   * One relation can't be reordered, and a read-only field can't be either. A
   * hierarchy's order is the structure's, so it can't be reordered by hand.
   */
  const sortable = computed(
    () => props.editable && ids.value.length > 1 && !maintainHierarchy.value
  );

  /**
   * Whether the field is full. At the limit the add and upload controls come
   * down, single-relation fields included — a full field's selection changes
   * through the chip's Replace action rather than by picking again.
   */
  const atLimit = computed(() => {
    return limit.value !== null && ids.value.length >= limit.value;
  });

  function elementId(value: number | string): number {
    return Number(value);
  }

  /** The site an element is drawn in. */
  function siteOf(id: number): number | string | null | undefined {
    return (
      providedPresentations.value.get(id)?.siteId ??
      presentations.get(id)?.siteId ??
      (props.control.props.criteria.siteId as number | string | null)
    );
  }

  /**
   * Elements drawn through the page's shared cache, so they're refetched when
   * they're saved, here or in another tab. The server's renders seed it; the
   * one the field mounted with only fills gaps, since it may be older.
   */
  const cached = useElementPresentations(
    () => ({
      elementType: props.control.props.elementType,
      viewMode: props.control.props.viewMode,
      thumbSize: props.control.props.thumbSize,
    }),
    () => ids.value.map((id) => ({id, siteId: Number(siteOf(id)) || null}))
  );
  /** Elements fetched since the server last rendered the field. */
  const loaded = new Set<number>();
  /**
   * Elements chosen in the selector modal or found by the search input, which
   * only report their labels, so they're fetched in full, such as with an
   * “Edited” badge.
   */
  const labelOnly = new Set<number>();
  watch(
    () => props.control.props.elements,
    (elements, previous) => {
      loaded.clear();
      cached.seed(elements, props.control.props.criteria.siteId, {
        replace: previous !== undefined,
      });
    },
    {immediate: true}
  );

  function presentation(value: number | string): ElementPresentation {
    const id = elementId(value);

    return (
      cached.get(id, siteOf(id)) ??
      providedPresentations.value.get(id) ??
      presentations.get(id) ?? {id, label: String(id)}
    );
  }

  // ───────────────────────────── selection ─────────────────────────────

  /**
   * Chip selection, with the shift-range and toggle behavior of the element
   * index. Selection is the input to bulk removal: "Remove" on a selected chip
   * removes the whole selection, which is what Craft 5's
   * `defineElementActions` does via `elementSelect.isSelected()`.
   *
   * It's only worth offering when more than one element can be related — a
   * single-relation field has nothing to bulk-act on. A `null` limit is
   * unlimited, so it counts as more than one. A read-only field offers it too:
   * its selection can still be copied, just not removed.
   */
  const selectable = computed(() => limit.value !== 1);

  const viewMode = computed(() => props.control.props.viewMode);

  /**
   * Elements selected without a presentation, such as ones pasted in, which
   * come as IDs alone, are fetched, so they draw as themselves rather than as
   * their IDs. Each is fetched once until the server renders the field again.
   */
  watch(
    ids,
    (current) => {
      // One that leaves loses its cached presentation, so it's fetched again
      // if it comes back.
      loaded.forEach((id) => current.includes(id) || loaded.delete(id));
      const missing = current.filter(
        (id) =>
          !loaded.has(id) &&
          !cached.get(id, siteOf(id)) &&
          // A hierarchy refetches what's chosen itself, in structure order
          ((labelOnly.has(id) && !maintainHierarchy.value) ||
            (!providedPresentations.value.has(id) && !presentations.has(id)))
      );

      if (missing.length) {
        missing.forEach((id) => {
          loaded.add(id);
          labelOnly.delete(id);
        });
        cached
          .load(missing.map((id) => ({id, siteId: Number(siteOf(id)) || null})))
          .catch(() => {});
      }
    },
    {immediate: true}
  );

  /**
   * What the card and thumb bodies draw, in the field's current order.
   *
   * Built from `value` rather than `control.props.elements` for the same reason
   * the chips are: the props list is whatever the server last rendered, so it goes
   * stale the moment something is added or removed client-side, leaving the bodies
   * drawing a different set from the one selection is tracking.
   *
   * Elements picked since the last server render have no card or thumb parts yet
   * (the selector only reports a label), so those come through blank until the
   * next round-trip.
   */
  const listData = computed(() =>
    ids.value.map((selectedValue) => ({
      ...presentation(selectedValue),
      id: elementId(selectedValue),
      ...(maintainHierarchy.value ? {} : {level: undefined}),
    }))
  );

  // Refetched presentations redraw the same elements without losing focus.
  useFocusThroughRedraw(
    () => dropZone.value,
    listData,
    () => ids.value.join()
  );

  const list = useElementList({
    ids,
    viewMode,
    selectable,
  });

  const {selectedIds, isSelected, prune: pruneSelection} = list.selection;

  // ───────────────────────────── reordering ─────────────────────────────

  /**
   * Moves the element at `startIndex` to `finishIndex`. A selected element
   * brings the rest of the selection, which is dragged with it, and they
   * land together in the order they were in. A keyboard Move
   * (`withDraggees` false) moves only the one element, as it previews.
   */
  function reorder(
    startIndex: number,
    finishIndex: number,
    withDraggees = true
  ): void {
    const next = [...ids.value];
    const [moved] = next.splice(startIndex, 1);

    if (moved === undefined) {
      return;
    }

    const group =
      withDraggees && selectedIds.value.length > 1 && isSelected(moved)
        ? ids.value.filter((id) => isSelected(id))
        : [moved];
    let index = finishIndex;

    // Each element pulled out from before the landing point moves it back one.
    for (const id of group) {
      const at = next.indexOf(id);
      if (at === -1) {
        continue;
      }
      next.splice(at, 1);
      if (at < index) {
        index--;
      }
    }

    next.splice(index, 0, ...group);
    updateValue(next);
  }

  // ───────────────────────────── hierarchy ─────────────────────────────

  /**
   * Relates `next`. A hierarchy is then put back in structure order by the
   * server, which fills in missing ancestors and applies the branch limit, as
   * `relational-fields/structured-input-html` does for Craft 5's input. The
   * chips show straight away, and move into place when the server answers,
   * unless the selection has changed again in the meantime.
   */
  async function relate(next: number[], siteId?: number | string | null) {
    updateValue(next);

    if (!maintainHierarchy.value || next.length === 0) {
      return;
    }

    let elements: ElementPresentation[];

    try {
      const {data} = await actionClient.post<{
        elements?: ElementPresentation[];
      }>('relational-fields/structured-elements', {
        elementType: props.control.props.elementType,
        elementIds: next,
        siteId: siteId ?? null,
        branchLimit: props.control.props.branchLimit ?? null,
        viewMode: viewMode.value,
        thumbSize: props.control.props.thumbSize ?? null,
      });
      elements = data.elements ?? [];
    } catch {
      return;
    }

    if (ids.value.join() !== next.join()) {
      return;
    }

    for (const element of elements) {
      presentations.set(element.id, element);
    }

    updateValue(elements.map((element) => element.id));
    // Drawn ahead of what the server rendered, which may be older. Only gaps are
    // filled, as a refetch since the request was sent is newer still.
    cached.seed(elements, siteId ?? props.control.props.criteria.siteId);
  }

  /** `remove`, plus the descendants of each, which can't stay without their ancestor. */
  function withDescendants(remove: Set<number>): Set<number> {
    if (!maintainHierarchy.value) {
      return remove;
    }

    const removing = new Set<number>();
    let branchLevel: number | null = null;

    for (const element of listData.value) {
      const level = element.level ?? 1;

      if (branchLevel !== null && level > branchLevel) {
        removing.add(element.id);
        continue;
      }

      branchLevel = remove.has(element.id) ? level : null;

      if (branchLevel !== null) {
        removing.add(element.id);
      }
    }

    return removing;
  }

  // ───────────────────────────── selection modal ─────────────────────────────

  const addButton = ref<HTMLElement | null>(null);
  /** The pane doubles as the upload drop target, as `$container` does in Craft 5. */
  const dropZone = ref<HTMLElement | null>(null);

  /**
   * Learn an element's label from the modal so a freshly-added chip renders as
   * itself rather than as its ID. `control.props.elements` only refreshes on the
   * next server render.
   */
  function remember(elements: Array<Record<string, unknown>>): number[] {
    return elements.map((element) => {
      const id = Number(element.id);

      presentations.set(id, {
        id,
        label: String(element.label ?? id),
        siteId: (element.siteId as number | null) ?? null,
      });
      labelOnly.add(id);

      return id;
    });
  }

  /**
   * Opens the element selector.
   *
   * `replacing` is the id being replaced — the chip's "Replace" action — in
   * which case the chosen element takes its place instead of being appended.
   *
   * The modal is imported lazily, matching `createElementSelectorModal`'s own
   * reason for being async: a page full of relation fields shouldn't pay for the
   * element index unless someone actually opens one.
   */
  /** The element being edited and its owners, when the field can't relate them. */
  const unrelatable = computed(
    () => props.control.props.disabledElementIds ?? []
  );

  /**
   * A branch limit of one means a new choice replaces the old one, as it does
   * in Craft 5.
   */
  const replacesBranch = computed(
    () => maintainHierarchy.value && props.control.props.branchLimit === 1
  );

  async function openSelector(replacing: number | null = null): Promise<void> {
    const {createElementSelectorModal} =
      await import('@/modules/element-selector-modal/create-element-selector-modal');

    const remaining =
      limit.value === null
        ? null
        : Math.max(
            1,
            limit.value -
              (replacing === null ? ids.value.length : ids.value.length - 1)
          );
    /** The element chosen last, which takes focus once the field is full. */
    let chosenLast: number | undefined;

    const modal = await createElementSelectorModal(
      props.control.props.elementType,
      {
        context: props.control.props.context,
        sources: props.control.props.sources,
        criteria: props.control.props.criteria as Record<string, unknown>,
        condition: props.control.props.selectionCondition,
        ...props.control.props.referenceElement,
        showSiteMenu: props.control.props.showSiteMenu,
        indexSettings: {showFolders: props.control.props.showFolders ?? true},
        defaultSource: props.control.props.defaultSource,
        defaultSourcePath: props.control.props.defaultSourcePath,
        multiSelect: replacing === null && remaining !== 1,
        // Already-related elements can't be picked again — except the one being
        // replaced, which would otherwise disable the obvious no-op choice.
        disabledElementIds: [
          ...ids.value.filter((id) => id !== replacing),
          ...unrelatable.value,
        ],
        modalTitle: props.control.props.selectionLabel,
        selectBtnLabel: props.control.props.selectionLabel,
        // A full field has no Add button: the element chosen last takes focus,
        // else the one being replaced, else the last one. The field itself is
        // the last resort, as it still says which panel a slideout opened from
        // the modal nests in.
        triggerElement: () => {
          const focusId = chosenLast ?? replacing ?? ids.value.at(-1);

          return (
            addButton.value ??
            (focusId === undefined
              ? null
              : elementFocusTarget(dropZone.value, focusId)) ??
            dropZone.value
          );
        },
        onSelect: (elements) => {
          const chosen = remember(
            elements as unknown as Array<Record<string, unknown>>
          );

          if (chosen.length === 0) {
            return;
          }

          const current =
            replacesBranch.value && replacing === null ? [] : ids.value;

          const next = withinLimit(
            replacing === null
              ? [...current, ...chosen]
              : current.flatMap((id) => (id === replacing ? chosen : [id]))
          );
          chosenLast = next.filter((id) => chosen.includes(id)).pop();

          void relate(next, presentation(chosen[0]!).siteId);
        },
      }
    );

    modal.on('close', () => modal.destroy());
    await modal.show();
  }

  // ───────────────────────────── search ─────────────────────────────

  const search = ref<InstanceType<typeof RelationSearch> | null>(null);

  /**
   * The field, if it shows a search input. Previews show in modals, which the
   * slideout a new entry opens in can't open over, so they don't create any.
   */
  const searchField = computed(() => {
    const field = props.control.props;

    return field.search
      ? {
          ...field,
          search: field.search,
          createSection: previewing ? null : field.createSection,
        }
      : null;
  });

  /**
   * Relates an element the search input found or created. Focus stays in the
   * search input, unless the field is now full and it's gone, in which case it
   * moves to the element, as it does for a pasted one.
   */
  async function relateFound(element: ElementPresentation): Promise<void> {
    if (ids.value.includes(element.id)) {
      return;
    }

    presentations.set(element.id, element);
    labelOnly.add(element.id);
    void relate(
      withinLimit([...(replacesBranch.value ? [] : ids.value), element.id]),
      element.siteId
    );
    await nextTick();

    if (search.value?.isConnected()) {
      search.value.focus();

      return;
    }

    elementFocusTarget(dropZone.value, element.id)?.focus();
  }

  // ───────────────────────────── pasting ─────────────────────────────

  const pasteable = usePasteableElements({
    field: () => props.control.props,
    editable: () => props.editable,
    ids,
    atLimit,
    relate: (elements) => {
      for (const element of elements) {
        presentations.set(element.id, element);
      }

      const kept = withinLimit([
        ...ids.value,
        ...elements.map((element) => element.id),
      ]);
      void relate(kept, elements[0]?.siteId);

      return kept;
    },
    container: dropZone,
    fallbackFocus: addButton,
  });

  usePasteElementsShortcut(dropZone, {
    canPaste: () => pasteable.candidates.value.length > 0,
    paste: () => pasteable.paste(),
  });

  // ───────────────────────────── chip actions ─────────────────────────────

  function removeIds(remove: Set<number>): void {
    remove = withDescendants(remove);
    const next = ids.value.filter((id) => !remove.has(id));
    pruneSelection(next);
    updateValue(next);
  }

  /** One dispatcher for every chip's menu, rather than one per element. */
  const toActionItems = createElementActionMenu();

  const menuField = computed(() => ({
    elementType: props.control.props.elementType,
    elementDisplayName: props.control.props.elementDisplayName,
    editable: props.editable,
    toActionItems,
  }));

  const bulkActions = computed(() =>
    selectionMenu(selectedIds.value.map(presentation), menuField.value, () =>
      removeIds(new Set(selectedIds.value))
    )
  );

  const editLabel = computed(() =>
    t('Edit {type}', {type: props.control.props.elementDisplayName})
  );

  /**
   * Previews show in modals, which slideouts can't open over, so their
   * elements can't be edited.
   */
  const previewing = useUiPreview();

  function canEditElement(value: number | string): boolean {
    return !previewing && presentation(value).canEdit === true;
  }

  /**
   * Each chip's menu, built once per render rather than per binding. Cards get
   * a pencil straight to the editor, so their menu leaves the edit item out.
   */
  const chipMenus = computed(
    () =>
      new Map(
        listData.value.map((element) => [
          element.id,
          chipMenu(element, menuField.value, {
            edit:
              list.isCards.value || previewing
                ? undefined
                : {label: editLabel.value, open: () => openEditor(element.id)},
            replace: () => void openSelector(element.id),
            remove: () =>
              removeIds(
                isSelected(element.id)
                  ? new Set(selectedIds.value)
                  : new Set([element.id])
              ),
          }),
        ])
      )
  );

  /**
   * A freshly uploaded asset joins the selection, the way choosing one does.
   *
   * Craft 5 renders the chip server-side and appends it; here the field already
   * knows how to draw a chip from an id and a label, so the upload response's
   * `assetId`/`filename` is all it needs.
   */
  function attachUploaded(asset: {id: number; label: string}): void {
    if (atLimit.value) {
      return;
    }

    presentations.set(asset.id, {id: asset.id, label: asset.label});

    if (ids.value.includes(asset.id)) {
      return;
    }

    const limit = props.control.props.limit;
    const next = [...ids.value, asset.id];

    updateValue(limit === null ? next : next.slice(-Math.max(limit, 1)));
  }

  /** Double-click opens the element's editor slideout, as it does on chips elsewhere. */
  function openEditor(value: number | string): void {
    if (previewing) {
      return;
    }

    void openElementEditor(
      presentation(value),
      props.control.props.elementType,
      {
        // Registering a handler keeps a save from reloading the page behind,
        // which would throw away the owner's unsaved edits.
        onSaved: ({data}) =>
          replaceAsset(data?.replacedAssetId, data?.newAssetId),
      },
      props.control.props.prevalidate ? {prevalidate: 1} : {}
    );
  }

  /** An image saved as a new asset takes the edited asset's place. */
  function replaceAsset(replacedId: unknown, newId: unknown): void {
    const from = Number(replacedId);
    const to = Number(newId);

    if (!from || !to || !ids.value.includes(from)) {
      return;
    }

    presentations.set(to, {...presentation(from), id: to});
    updateValue(ids.value.map((id) => (id === from ? to : id)));
  }
</script>

<template>
  <!-- `ref="dropZone"`: the whole field accepts dropped and pasted files, as
       `$container` does for Craft 5's `AssetSelectInput`. It takes focus on
       click when uploads are allowed, so there's somewhere to paste into. -->
  <div
    ref="dropZone"
    class="w-full"
    :class="{'can-paste': showUpload}"
    :tabindex="showUpload ? -1 : undefined"
  >
    <input
      v-if="editable"
      type="hidden"
      :name="inputName(control.path)"
      value=""
    />
    <component :is="control.props.customElement" :id="id">
      <div class="relative" v-if="ids.length > 0">
        <!--
          A field that can't be selected (a single relation) has no use for
          the selection toolbar.
        -->
        <SelectionToolbar
          v-if="selectable"
          :selection="list.selection"
          :actions="bulkActions"
          :total="ids.length"
          :limit="limit"
          :element-display-name="control.props.elementDisplayName"
          :element-plural-display-name="control.props.elementPluralDisplayName"
        />
        <div class="elements-stage">
          <ElementList
            :data="listData"
            :view-mode="viewMode"
            :thumb-size="control.props.thumbSize ?? undefined"
            :selection="list.selection"
            :selectable="selectable"
            :select-all="false"
            :sortable="sortable"
            drag-selection
            @edit="(element) => openEditor(element.id)"
            @reorder="reorder"
          >
            <template #append="{element}">
              <input
                v-if="editable"
                type="hidden"
                :name="`${inputName(control.path)}${control.props.single ? '' : '[]'}`"
                :value="String(element.id)"
              />
            </template>
            <!--
              Cards get a pencil straight to the editor, so their menu leaves
              the edit item out; a chip keeps it in the menu.
            -->
            <template #actions="{element}">
              <craft-button
                v-if="list.isCards.value && canEditElement(element.id)"
                type="button"
                size="small"
                variant="plain"
                icon="edit"
                :aria-label="editLabel"
                @click="openEditor(element.id)"
              ></craft-button>
              <ActionMenu
                v-if="chipMenus.get(element.id)?.length"
                :actions="chipMenus.get(element.id)!"
                :flush="
                  list.isList.value
                    ? 'inline-start'
                    : list.isThumbs.value
                      ? 'inline-end'
                      : undefined
                "
              />
            </template>
          </ElementList>
        </div>
      </div>

      <div
        v-if="editable && !atLimit"
        class="flex flex-wrap gap-md"
        :class="{'pt-md': ids.length > 0}"
      >
        <craft-button
          ref="addButton"
          type="button"
          variant="dashed"
          icon="plus"
          data-element-select-add=""
          :aria-label="control.props.selectionLabel"
          @click="openSelector()"
        >
          {{ control.props.selectionLabel }}
        </craft-button>

        <RelationSearch
          v-if="searchField"
          ref="search"
          :field="searchField"
          :exclude-ids="[...ids, ...unrelatable]"
          @select="relateFound"
        />

        <AssetUploadButton
          v-if="control.props.canUpload !== undefined"
          variant="dashed"
          :can-upload="control.props.canUpload"
          :params="control.props.uploadParams ?? undefined"
          :allowed-kinds="uploadKinds"
          :drop-zone="dropZone"
          :reload-on-complete="false"
          :disabled="!showUpload"
          @uploaded="attachUploaded"
        />

        <craft-button
          v-if="pasteable.candidates.value.length"
          type="button"
          variant="outline"
          icon="custom-icons/duplicate"
          class="paste-btn"
          data-element-select-paste=""
          @click="pasteable.paste()"
        >
          {{ pasteable.label.value }}
        </craft-button>
      </div>

      <div slot="footer">
        <div class="element-selection-footer"></div>
      </div>
    </component>
  </div>
</template>

<style lang="scss" scoped>
  .can-paste:focus {
    outline: 2px solid var(--c-color-focus-ring);
    outline-offset: var(--c-spacing-xs);
    border-radius: var(--c-radius-sm);
  }

  .element-selection-footer {
    display: flex;
    justify-content: space-between;

    &:not(:empty) {
      margin-block-start: var(--c-spacing-sm);
    }
  }
</style>
