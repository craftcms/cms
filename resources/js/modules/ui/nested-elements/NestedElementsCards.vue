<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {onLongPress} from '@vueuse/core';
  import {computed, useTemplateRef} from 'vue';
  import type {Selectable} from '@/common/composables/useSelectable';
  import type {ActionItem} from '@/common/types';
  import {elementTypeName} from '@/common/craft/element-types';
  import ElementCards from '@/modules/elements/components/ElementCards.vue';
  import {
    COPY_ACTION,
    DELETE_ACTION,
    DUPLICATE_ACTION,
  } from '@/modules/elements/index/element-action-identity';
  import type {BulkActionItem} from '@/modules/elements/types/actions';
  import SelectionToolbar from '../element-select/SelectionToolbar.vue';
  import NestedElementsCreateButton from './NestedElementsCreateButton.vue';
  import NestedElementCardActions from './NestedElementCardActions.vue';
  import {
    nestedCreateChoices,
    type NestedElement,
    type NestedElementsManager,
  } from './nested-elements';
  import {
    nestedElementActions,
    useNestedElementActions,
    useNestedElementActionEvents,
  } from './nested-element-actions';
  import type {
    NestedElementOperations,
    NestedElementQuickEdit,
  } from './useNestedElementOperations';

  const props = defineProps<{
    cards: NestedElement[];
    manager: NestedElementsManager | null;
    selection: Selectable<number>;
    singleColumn: boolean;
    editable: boolean;
    operations: NestedElementOperations;
    quickEdit: NestedElementQuickEdit;
    editOpener?: HTMLElement | null;
  }>();
  const container = useTemplateRef<HTMLElement>('container');
  const createChoices = computed(() => nestedCreateChoices(props.manager));
  const reorderable = computed(
    () => props.operations.canReorder.value && !props.operations.busy.value
  );
  /**
   * A field limited to one entry offers no selection, like a relation field
   * limited to one, unless it holds more than that (the limit lowered after
   * entries were added), so the extras can be selected and deleted together.
   */
  const selectable = computed(
    () =>
      props.editable &&
      !(props.manager?.maxElements === 1 && props.cards.length <= 1)
  );

  /**
   * Named like a relation field's selection menu ("Copy selected"): the bar
   * beside them already says what's selected.
   */
  const SELECTION_LABELS: Record<string, () => string> = {
    [COPY_ACTION]: () => t('Copy selected'),
    [DUPLICATE_ACTION]: () => t('Duplicate selected'),
    [DELETE_ACTION]: () => t('Delete selected'),
  };

  /**
   * The selection's element actions (copy, duplicate, delete), as the first
   * selected card's menu offers them for the whole selection. They run through
   * that card's action events, which act on every selected card.
   */
  const selectionActions = computed((): ActionItem[] => {
    const ids = [...props.selection.selectedIds.value];
    const selectedElements = props.cards.filter((card) =>
      ids.includes(card.id)
    );
    const element = selectedElements[0];
    if (!element) {
      return [];
    }

    return nestedElementActions({
      element,
      selectedElements,
      ids,
      index: props.cards.indexOf(element),
      count: props.cards.length,
      editable: props.editable,
      busy: props.operations.busy.value,
      canPaste: false,
      canReorder: false,
      canAdd: props.operations.canAdd,
    }).flatMap((item): ActionItem[] => {
      if (
        !('action' in item) ||
        item.action?.type !== 'event' ||
        item.action.detail?.action !== 'element-action'
      ) {
        return [];
      }

      const key = (item.action.detail.item as BulkActionItem | undefined)?.key;
      const label = key ? SELECTION_LABELS[key]?.() : undefined;

      return [label ? ({...item, label} as ActionItem) : item];
    });
  });

  const elementType = computed(() => props.manager?.elementType ?? '');
  const actions = useNestedElementActions({
    elements: () => props.cards,
    manager: () => props.manager,
    selection: props.selection,
    operations: props.operations,
    busy: props.operations.busy,
  });

  function actionIds(element: NestedElement): number[] {
    return props.selection.isSelected(element.id)
      ? [...props.selection.selectedIds.value]
      : [element.id];
  }

  useNestedElementActionEvents(container, {
    elements: () => props.cards,
    actionIds,
    editable: () => props.editable,
    busy: props.operations.busy,
    handlers: {
      perform: (item, ids, trigger) =>
        void actions.performRow(item, ids, trigger),
      paste: props.operations.paste,
      move: (from, to) => props.operations.reorder(from, to, false),
    },
  });

  onLongPress(container, (event) => {
    if (event.pointerType === 'touch') {
      props.quickEdit.onDblClick(event);
    }
  });
</script>

<template>
  <div>
    <div
      ref="container"
      class="min-w-0 max-w-full"
      :aria-busy="operations.busy.value"
      @mousedown.capture="quickEdit.suppressPrimaryLinkVisit"
      @mouseup.capture="quickEdit.suppressPrimaryLinkVisit"
      @click.capture="quickEdit.onPrimaryLink"
      @dblclick="quickEdit.onDblClick"
    >
      <SelectionToolbar
        v-if="selectable && cards.length"
        :selection="selection"
        :actions="selectionActions"
        :total="cards.length"
        :element-display-name="elementTypeName(elementType) ?? t('element')"
        :element-plural-display-name="
          elementTypeName(elementType, true) ?? t('elements')
        "
        :limit="null"
      />
      <ElementCards
        :data="cards"
        :item-behavior="{
          attrs: (element) => ({
            'data-index-id': element.id,
            'data-nested-id': element.id,
          }),
        }"
        :selection="selection"
        :selectable="selectable"
        :select-all="false"
        :read-only="!editable"
        :placeholder-select-all="!editable"
        :single-column="singleColumn"
        :sortable="reorderable"
        :loading="operations.busy.value && !cards.length"
        :render-server-actions="false"
        @reorder="operations.reorder"
      >
        <template #actions="{element}">
          <NestedElementCardActions
            :element="element as NestedElement"
            :elements="cards"
            :selection="selection"
            :single-column="singleColumn"
            :editable="editable"
            :busy="operations.busy.value"
            :reorderable="reorderable"
            :operations="operations"
            :quick-edit="quickEdit"
            :edit-opener="editOpener"
          />
        </template>
        <template #empty>
          <craft-empty>{{ t('Nothing yet.') }}</craft-empty>
        </template>
      </ElementCards>
    </div>
    <div v-if="editable" class="nested-create">
      <craft-button
        v-if="operations.canPaste.value"
        type="button"
        variant="outline"
        icon="custom-icons/duplicate"
        class="paste-btn"
        .disabled="operations.busy.value || !operations.canAdd(1)"
        @click="operations.paste()"
        >{{ operations.pasteButtonLabel.value }}</craft-button
      >
      <NestedElementsCreateButton
        v-if="manager?.canCreate"
        class="grow basis-full"
        :choices="createChoices"
        :label="manager.createButtonLabel || t('New element')"
        :disabled="operations.busy.value || !operations.canAdd(1)"
        @create="operations.create"
      />
    </div>
  </div>
</template>

<style scoped>
  :deep(.card-grid:not(.card-grid--single)) {
    grid-template-columns: repeat(auto-fill, minmax(min(270px, 100%), 1fr));
  }

  .nested-create {
    display: flex;
    flex-wrap: wrap;
    gap: var(--c-spacing-sm);
    align-items: center;
    margin-block: var(--c-spacing-md);
  }
</style>
