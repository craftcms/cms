<script setup lang="ts" generic="T">
  /**
   * A list whose items can be dragged into a new order.
   *
   * The list owns each item's element and shows where the dragged item will
   * land, so every list does it the same way:
   *
   * - `shadow`: the dragged item leaves its slot, and a placeholder its size
   *   takes the slot it would land in, spaced by the list's own `gap`.
   * - `line`: the dragged item stays in place, faded, and a line is drawn in
   *   the middle of the gap it would land in.
   *
   * The consumer renders each item's content through the `item` slot, and
   * puts `setHandleRef` on its drag handle (usually a `craft-reorder-button`,
   * which takes the slot's `position` and `orientation`).
   */
  import {computed, ref, type ComponentPublicInstance} from 'vue';
  import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';
  import DropIndicator from '@/common/components/DropIndicator.vue';
  import {useReorderableItems} from '@/common/composables/useReorderableItems';
  import type {ReorderPosition} from '@craftcms/ui';

  type Key = string | number;

  const props = withDefaults(
    defineProps<{
      items: T[];
      itemKey: (item: T) => Key;
      /**
       * How the items are laid out: `vertical` stacks them, `horizontal` puts
       * them in a row, and `grid` wraps them across rows. Both of the last
       * two read left to right (right to left in RTL).
       */
      orientation?: 'vertical' | 'horizontal' | 'grid';
      indicator?: 'line' | 'shadow';
      enabled?: boolean;
      tag?: string;
      itemTag?: string;
      itemClass?: (item: T, index: number) => unknown;
      /** Attributes and listeners (`onClick`, say) for each item's element. */
      itemAttrs?: (
        item: T,
        index: number
      ) => Record<string, unknown> | undefined;
    }>(),
    {
      orientation: 'vertical',
      indicator: 'line',
      enabled: true,
      tag: 'ul',
      itemTag: 'li',
      itemClass: undefined,
      itemAttrs: undefined,
    }
  );

  const emit = defineEmits<{
    (event: 'reorder', startIndex: number, finishIndex: number): void;
  }>();

  defineSlots<{
    item(props: {
      item: T;
      index: number;
      setHandleRef: (el: Element | ComponentPublicInstance | null) => void;
      dragging: boolean;
      position: ReorderPosition;
      orientation: 'vertical' | 'horizontal';
    }): unknown;
  }>();

  const keys = computed(() => props.items.map(props.itemKey));

  const {setItemRef, setHandleRef, getDragState, getDropIndex, getRowPosition} =
    useReorderableItems({
      getItemIds: () => keys.value,
      onReorder: (startIndex, finishIndex) =>
        emit('reorder', startIndex, finishIndex),
      enabled: () => props.enabled,
      axis: props.orientation === 'vertical' ? 'vertical' : 'horizontal',
    });

  const reorderOrientation = computed(() =>
    props.orientation === 'vertical' ? 'vertical' : 'horizontal'
  );

  const root = ref<HTMLElement | null>(null);

  const draggingIndex = computed(() =>
    keys.value.findIndex((key) => getDragState(key).type !== 'idle')
  );

  const draggingRect = computed(() => {
    const key = keys.value[draggingIndex.value];
    const state = key === undefined ? null : getDragState(key);

    return state && state.type !== 'idle' ? state.rect : null;
  });

  /**
   * The gap the dragged item would land in, counted from 0 (before the first
   * item), or null when there's nothing to show.
   */
  const gap = computed(() => {
    const from = draggingIndex.value;

    if (from === -1) {
      return null;
    }

    const index = getDropIndex();

    // The gaps either side of the dragged item both leave it where it is.
    const unmoved = index === null || index === from || index === from + 1;

    if (props.indicator === 'shadow') {
      // Until it's over somewhere new, the shadow holds the item's own slot.
      return unmoved ? from : index;
    }

    return unmoved ? null : index;
  });

  /** Where the shadow goes: before the item at this index, or at the end. */
  const shadowIndex = computed(() =>
    props.indicator === 'shadow' ? gap.value : null
  );

  /** The dragged item's size. A grid cell is already as wide as an item. */
  const shadowStyle = computed(() =>
    draggingRect.value
      ? {
          inlineSize:
            props.orientation === 'grid'
              ? undefined
              : `${draggingRect.value.width}px`,
          blockSize: `${draggingRect.value.height}px`,
        }
      : undefined
  );

  /**
   * The list's own gap, which the drop line centers itself in. Read while a
   * drag is under way, so the list's CSS stays the one place that sets it.
   */
  const dropGapStyle = computed(() => {
    if (draggingIndex.value === -1 || !root.value) {
      return undefined;
    }

    const style = getComputedStyle(root.value);
    const value =
      props.orientation === 'vertical' ? style.rowGap : style.columnGap;

    return {'--cp-drop-gap': value === 'normal' ? '0px' : value};
  });

  function isRtl(): boolean {
    return !!root.value && getComputedStyle(root.value).direction === 'rtl';
  }

  /**
   * Which edge of this item carries the drop line, if any. Every gap is drawn
   * by the item after it, and the gap after the last item by that item, so
   * each gap has one owner.
   */
  function lineEdge(index: number): Edge | null {
    if (props.indicator !== 'line' || gap.value === null) {
      return null;
    }

    const isStart = gap.value === index;
    const isEnd =
      gap.value === props.items.length && index === props.items.length - 1;

    if (!isStart && !isEnd) {
      return null;
    }

    if (props.orientation === 'vertical') {
      return isStart ? 'top' : 'bottom';
    }

    // DropIndicator's left and right are physical.
    return isStart !== isRtl() ? 'left' : 'right';
  }

  function isDragging(index: number): boolean {
    return draggingIndex.value === index;
  }

  defineExpose({getDragState});
</script>

<template>
  <component
    :is="tag"
    ref="root"
    :class="['cp-drag-list', `cp-drag-list--${orientation}`]"
    :style="dropGapStyle"
  >
    <template v-for="(item, index) in items" :key="itemKey(item)">
      <component
        :is="itemTag"
        v-if="shadowIndex === index"
        class="cp-drag-list__shadow"
        :style="shadowStyle"
        aria-hidden="true"
      />
      <component
        :is="itemTag"
        :ref="
          (el: Element | ComponentPublicInstance | null) =>
            setItemRef(el, itemKey(item))
        "
        v-bind="itemAttrs?.(item, index)"
        :class="[
          'cp-drag-list__item',
          itemClass?.(item, index),
          {
            'cp-drag-source': isDragging(index) && indicator === 'line',
            'cp-drag-list__item--lifted':
              isDragging(index) && indicator === 'shadow',
          },
        ]"
      >
        <slot
          name="item"
          :item="item"
          :index="index"
          :set-handle-ref="
            (el: Element | ComponentPublicInstance | null) =>
              setHandleRef(el, itemKey(item))
          "
          :dragging="isDragging(index)"
          :position="getRowPosition(index)"
          :orientation="reorderOrientation"
        />
        <DropIndicator contained :edge="lineEdge(index)" />
      </component>
    </template>
    <component
      :is="itemTag"
      v-if="shadowIndex !== null && shadowIndex === items.length"
      class="cp-drag-list__shadow"
      :style="shadowStyle"
      aria-hidden="true"
    />
  </component>
</template>

<style scoped>
  .cp-drag-list {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .cp-drag-list__item {
    position: relative;
  }

  /* Taken out of the list for the drag, so the shadow can take its place.
     It's still in the document, which the drag needs. Specific enough to
     beat a consumer's own `display` for its items. */
  .cp-drag-list > .cp-drag-list__item--lifted {
    display: none;
  }

  .cp-drag-list__shadow {
    max-inline-size: 100%;
    box-sizing: border-box;
    border: 1px dashed var(--c-drop-shadow-border-color);
    border-radius: var(--c-drop-shadow-radius);
    background-color: var(--c-drop-shadow-fill);
    pointer-events: none;
  }
</style>
