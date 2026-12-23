<script setup lang="ts" generic="Id extends SelectableId = SelectableId">
  // Leaf modules, not the barrel — the barrel boots every `craft-*` element.
  import '@craftcms/ui/components/card/card';
  import '@craftcms/ui/components/reorder-button/reorder-button';
  import {computed} from 'vue';
  import DragShadow from '@/common/components/DragShadow.vue';
  import {
    useReorderableItems,
    type DropState,
  } from '@/common/composables/useReorderableItems';
  import type {
    Selectable,
    SelectableId,
  } from '@/common/composables/useSelectable';

  /**
   * A list of cards that can be selected and reordered.
   *
   * The frame only — the card, its select checkbox, the drag handle and drop
   * shadow, and where actions go. What goes *in* a card is the consumer's:
   * the element index slots in server-rendered HTML, a Matrix field slots in a
   * live nested UI. Everything list-shaped that isn't the frame (empty
   * states, select-all, add buttons, grid sizing) stays with the consumer too.
   */
  const props = withDefaults(
    defineProps<{
      /** Ids in display order. Selection ranges and reordering both walk this. */
      ids: Array<Id>;
      selection: Selectable<Id>;
      selectable?: boolean;
      sortable?: boolean;
      /**
       * Disables selection, sorting and reordering while a request runs,
       * keeping the controls in place so the layout doesn't shift.
       */
      interactionsDisabled?: boolean;
      readOnly?: boolean;
      /**
       * Whether the list runs straight down. A wrapping grid reads left-to-right,
       * so its reorder button says "Move forward"/"Move backward" instead.
       */
      singleColumn?: boolean;
      tag?: string;
      itemTag?: string;
      listClass?: unknown;
      itemClass?: (id: Id, index: number) => unknown;
      itemAttrs?: (
        id: Id,
        index: number
      ) => Record<string, unknown> | undefined;
      cardAttrs?: (
        id: Id,
        index: number
      ) => Record<string, unknown> | undefined;
      /** The select checkbox's accessible label, resolved per item. */
      selectLabel?: (id: Id, index: number) => string | undefined;
    }>(),
    {
      selectable: false,
      sortable: false,
      interactionsDisabled: false,
      readOnly: false,
      singleColumn: false,
      tag: 'ul',
      itemTag: 'li',
      listClass: undefined,
      itemClass: undefined,
      itemAttrs: undefined,
      cardAttrs: undefined,
      selectLabel: undefined,
    }
  );

  const emit = defineEmits<{
    (event: 'reorder', startIndex: number, finishIndex: number): void;
    (event: 'item-click', id: Id, mouseEvent: MouseEvent): void;
    (event: 'item-dblclick', id: Id, mouseEvent: MouseEvent): void;
    (event: 'header-dblclick', id: Id, mouseEvent: MouseEvent): void;
    (event: 'header-mousedown', id: Id, mouseEvent: MouseEvent): void;
    (
      event: 'item-keydown',
      id: Id,
      index: number,
      keyboardEvent: KeyboardEvent
    ): void;
  }>();

  const {setItemRef, setHandleRef, getDragState, getDropState, getRowPosition} =
    useReorderableItems({
      getItemIds: () => props.ids,
      onReorder: (startIndex, finishIndex) =>
        emit('reorder', startIndex, finishIndex),
      enabled: () => props.sortable && !props.interactionsDisabled,
    });

  const reorderOrientation = computed(() =>
    props.singleColumn ? 'vertical' : 'horizontal'
  );

  function overDropState(id: Id): Extract<DropState, {type: 'is-over'}> | null {
    const state = getDropState(id);

    return state.type === 'is-over' ? state : null;
  }

  function move(index: number, delta: number): void {
    const target = index + delta;

    if (target < 0 || target >= props.ids.length) {
      return;
    }

    emit('reorder', index, target);
  }

  /**
   * Passes on a press in a card's header: on what the list put in it, or on
   * the header's own space around that.
   */
  function onHeaderEvent(
    name: 'header-mousedown' | 'header-dblclick',
    id: Id,
    event: MouseEvent
  ): void {
    const card = event.currentTarget as Element;
    const target = event.target;
    const parts = card.querySelectorAll(
      ':scope > :is([slot="label"], [slot="subtitle"], [slot="actions"])'
    );
    const inHeader =
      target instanceof Node && target !== card
        ? [...parts].some((part) => part.contains(target))
        : event
            .composedPath()
            .some(
              (node) =>
                node instanceof Element &&
                node.getAttribute('part')?.split(' ').includes('header')
            );

    if (!inHeader) {
      return;
    }

    if (name === 'header-mousedown') {
      emit('header-mousedown', id, event);
    } else {
      emit('header-dblclick', id, event);
    }
  }

  function onSelectionChange(
    id: Id,
    event: CustomEvent<{selected: boolean; shiftKey: boolean}>
  ): void {
    // Only the item's own card: one nested in its body belongs to another list.
    if (event.target !== event.currentTarget) {
      return;
    }

    props.selection.setChecked(id, event.detail.selected, {
      shiftKey: event.detail.shiftKey,
    });
  }

  /**
   * Space and Enter select; the arrows walk the list, extending the selection
   * when shifted.
   *
   * The consumer hears the key first and can take it — `preventDefault()` on a
   * card that navigates somewhere of its own, say. Only a key pressed on the
   * item itself counts: a card can hold a whole form, and Space in a text field
   * belongs to the field.
   */
  function onItemKeydown(id: Id, index: number, event: KeyboardEvent): void {
    emit('item-keydown', id, index, event);

    if (
      !props.selectable ||
      event.defaultPrevented ||
      event.target !== event.currentTarget ||
      !(event.currentTarget instanceof HTMLElement)
    ) {
      return;
    }

    const target = event.currentTarget;

    switch (event.key) {
      case ' ':
      case 'Enter':
        event.preventDefault();
        if (!props.interactionsDisabled) {
          props.selection.toggle(id);
        }

        return;

      case 'ArrowRight':
      case 'ArrowDown':
        event.preventDefault();
        stepTo(Math.min(index + 1, props.ids.length - 1), target, event);

        return;

      case 'ArrowLeft':
      case 'ArrowUp':
        event.preventDefault();
        stepTo(Math.max(index - 1, 0), target, event);
    }
  }

  function stepTo(
    index: number,
    from: HTMLElement,
    event: KeyboardEvent
  ): void {
    const id = props.ids[index];

    if (event.shiftKey && id !== undefined && !props.interactionsDisabled) {
      props.selection.extendTo(id);
    }

    from.parentElement
      ?.querySelectorAll<HTMLElement>(':scope > [tabindex]')
      ?.[index]?.focus();
  }

  defineExpose({setItemRef, setHandleRef, getDragState, getRowPosition});
</script>

<template>
  <component :is="tag" :class="listClass">
    <component
      :is="itemTag"
      v-for="(id, index) in ids"
      :key="id"
      :ref="(el: unknown) => setItemRef(el as HTMLElement, id)"
      v-bind="itemAttrs?.(id, index)"
      :class="[
        itemClass?.(id, index),
        {
          sel: selection.isSelected(id),
          'is-dragging': getDragState(id).type === 'is-dragging',
          'is-dragging-away':
            getDragState(id).type === 'is-dragging-and-left-self',
        },
      ]"
      :data-selected="selection.isSelected(id) ? '' : undefined"
      :tabindex="selectable ? 0 : undefined"
      @click="emit('item-click', id, $event)"
      @dblclick="emit('item-dblclick', id, $event)"
      @keydown="onItemKeydown(id, index, $event)"
    >
      <DragShadow
        v-if="overDropState(id)?.closestEdge === 'top'"
        class="mb-md"
        :height="overDropState(id)?.draggingRect?.height"
      />

      <craft-card
        v-bind="cardAttrs?.(id, index)"
        .active="selection.isSelected(id)"
        .selectable="selectable"
        .selectLabel="selectLabel?.(id, index) ?? null"
        .selectDisabled="
          readOnly || interactionsDisabled || !selection.canSelect(id)
        "
        @craft-selection-change="onSelectionChange(id, $event)"
        @mousedown="onHeaderEvent('header-mousedown', id, $event)"
        @dblclick="onHeaderEvent('header-dblclick', id, $event)"
      >
        <!-- Slot content carries its own `slot="thumbnail"`, so a consumer can
             render nothing per item rather than an empty region. -->
        <slot name="thumbnail" :id="id" :index="index" />

        <div slot="label" class="flex gap-2 items-start min-w-0">
          <slot name="label" :id="id" :index="index" />
        </div>

        <div v-if="$slots.subtitle" slot="subtitle">
          <slot name="subtitle" :id="id" :index="index" />
        </div>

        <div slot="actions" class="flex items-center" data-card-actions>
          <slot name="actions" :id="id" :index="index" />
          <span
            v-if="sortable"
            :ref="(el: unknown) => setHandleRef(el as HTMLElement, id)"
            class="drag-handle"
            data-drag-handle
          >
            <craft-reorder-button
              class="move-btn"
              .disabled="interactionsDisabled || ids.length < 2"
              :position="getRowPosition(index)"
              :orientation="reorderOrientation"
              @craft-reorder="
                (event: CustomEvent<{direction: 'up' | 'down'}>) => {
                  event.stopPropagation();
                  move(index, event.detail.direction === 'up' ? -1 : 1);
                }
              "
            />
          </span>
        </div>

        <slot :id="id" :index="index" />

        <slot name="footer" :id="id" :index="index" />
      </craft-card>

      <DragShadow
        v-if="overDropState(id)?.closestEdge === 'bottom'"
        class="mt-md"
        :height="overDropState(id)?.draggingRect?.height"
      />
    </component>
  </component>
</template>

<style scoped>
  /* Over a cover image the buttons have a backing of their own, so they need
     room between them that plain ones don't. */
  craft-card[cover-src] [data-card-actions] {
    gap: var(--c-spacing-sm);
  }
</style>
