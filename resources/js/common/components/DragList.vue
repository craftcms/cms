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
  import {
    useDragAndDrop,
    type UseDragAndDropOptions,
  } from '@/common/composables/useDragAndDrop';
  import type {ReorderPosition} from '@craftcms/ui';
  import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';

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
      /**
       * How many items move together starting at `index`, such as a heading
       * and the items under it. Defaults to 1.
       */
      span?: (index: number) => number;
      /**
       * The items a drag of `item` carries along with it, such as the rest of
       * a selection it's part of. They leave the list with it while it's
       * dragged in shadow mode, and their copies follow it as a stack.
       * `reorder` still reports the grabbed item, so the consumer moves the
       * rest.
       */
      draggees?: (item: T) => T[];
      /** The opacity of the dragged items' copies. Defaults to `--c-drag-helper-opacity`. */
      helperOpacity?: number;
      /** The item's name, for keyboard move announcements. */
      itemLabel?: (item: T) => string | undefined;
      /** See `useDragAndDrop()`. */
      type?: string;
      /**
       * See `useDragAndDrop()`. The item under another list's drag gets
       * `cp-drop-target`.
       */
      dropInto?: UseDragAndDropOptions['dropInto'];
      /**
       * Another list's item dropped onto an item goes beside it, on the edge
       * `dropInto`'s `onDrop` gets, so the list draws the line in that gap
       * rather than marking the item.
       */
      dropBeside?: boolean;
    }>(),
    {
      orientation: 'vertical',
      indicator: 'line',
      enabled: true,
      tag: 'ul',
      itemTag: 'li',
      itemClass: undefined,
      itemAttrs: undefined,
      span: undefined,
      draggees: undefined,
      helperOpacity: undefined,
      itemLabel: undefined,
      type: undefined,
      dropInto: undefined,
      dropBeside: false,
    }
  );

  const emit = defineEmits<{
    /**
     * The items starting at `startIndex` (see `span`) moved, so that the
     * first of them now sits at `finishIndex`. `withDraggees` is false for a
     * keyboard Move, which previews and moves only the item, not the
     * `draggees` a pointer drag carries.
     */
    (
      event: 'reorder',
      startIndex: number,
      finishIndex: number,
      withDraggees: boolean
    ): void;
  }>();

  defineSlots<{
    item(props: {
      item: T;
      index: number;
      setHandleRef: (el: Element | ComponentPublicInstance | null) => void;
      dragging: boolean;
      position: ReorderPosition;
      orientation: 'vertical' | 'horizontal';
      /**
       * Moves the item (and those it carries, see `span`) into a gap, counted
       * from 0 (before the first item). For keyboard moves.
       */
      moveTo: (gap: number) => void;
    }): unknown;
  }>();

  const keys = computed(() => props.items.map(props.itemKey));

  const {
    setItemRef,
    setHandleRef,
    getDragState,
    getDraggingIndex,
    getDropIndex,
    getDropIntoId,
    getDropIntoEdge,
    startKeyboardMove,
    isKeyboardMove,
  } = useDragAndDrop({
    getItemIds: () => keys.value,
    getDraggeeIds: (key) => draggeeKeys(key),
    helperOpacity: props.helperOpacity,
    // Where a single item would land, as the gap a whole span drops into.
    onReorder: (from, to) => moveTo(from, to > from ? to + 1 : to),
    enabled: () => props.enabled,
    type: props.type,
    dropInto: props.dropInto,
    axis: () => (props.orientation === 'vertical' ? 'vertical' : 'horizontal'),
  });

  /** The keys of the items a drag of the item `key` carries. */
  function draggeeKeys(key: Key): Key[] {
    const item = props.items.find((other) => props.itemKey(other) === key);

    return item === undefined || !props.draggees
      ? []
      : props.draggees(item).map(props.itemKey);
  }

  const reorderOrientation = computed(() =>
    props.orientation === 'vertical' ? 'vertical' : 'horizontal'
  );

  const root = ref<HTMLElement | null>(null);

  function spanOf(index: number): number {
    return Math.max(1, props.span?.(index) ?? 1);
  }

  /**
   * Moves the items starting at `from` into `gap`. A gap inside or at either
   * end of the items being moved leaves them where they are.
   */
  function moveTo(from: number, gap: number, withDraggees = true): void {
    const span = spanOf(from);

    if (
      gap < 0 ||
      gap > props.items.length ||
      (gap >= from && gap <= from + span)
    ) {
      return;
    }

    emit('reorder', from, gap > from ? gap - span : gap, withDraggees);
  }

  /** The item's place in the list, counting the items it carries. */
  function getPosition(index: number): ReorderPosition {
    const first = index === 0;
    const last = index + spanOf(index) >= props.items.length;

    if (first && last) {
      return 'only';
    }

    if (first) {
      return 'first';
    }

    return last ? 'last' : 'middle';
  }

  const draggingIndex = computed(getDraggingIndex);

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
      return besideGap.value;
    }

    const index = getDropIndex();

    // The gaps either side of the dragged items all leave them where they are.
    const unmoved =
      index === null || (index >= from && index <= from + spanOf(from));

    // A keyboard move leaves the item in its slot, so the shadow only shows
    // once it's going somewhere new.
    if (props.indicator === 'shadow' && !isKeyboardMove()) {
      // Until it's over somewhere new, the shadow holds the item's own slot.
      return unmoved ? from : index;
    }

    return unmoved ? null : index;
  });

  /**
   * The gap another list's item would land in (`dropBeside`): before the
   * item it's over, or after it.
   */
  const besideGap = computed(() => {
    const index = props.dropBeside
      ? keys.value.indexOf(getDropIntoId() as Key)
      : -1;

    if (index === -1) {
      return null;
    }

    const edge = getDropIntoEdge();
    const after = edge === 'bottom' || edge === (isRtl() ? 'left' : 'right');

    return index + (after ? 1 : 0);
  });

  /** Where the shadow goes: before the item at this index, or at the end. */
  const shadowIndex = computed(() =>
    props.indicator === 'shadow' && draggingIndex.value !== -1
      ? gap.value
      : null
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
    if (gap.value === null || !root.value) {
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
    if (
      gap.value === null ||
      (props.indicator !== 'line' && draggingIndex.value !== -1)
    ) {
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

  /**
   * The keys a pointer drag carries along with the grabbed item. A keyboard
   * move takes the item alone.
   */
  const carriedKeys = computed(() => {
    const key = keys.value[draggingIndex.value];

    return key === undefined || isKeyboardMove()
      ? new Set<Key>()
      : new Set(draggeeKeys(key));
  });

  /**
   * Whether the item is being dragged: on its own, with the one above it
   * (`span`), or along with the grabbed one (`draggees`).
   */
  function isDragging(index: number): boolean {
    const from = draggingIndex.value;

    return (
      from !== -1 &&
      ((index >= from && index < from + spanOf(from)) ||
        carriedKeys.value.has(keys.value[index]!))
    );
  }

  /**
   * Taken out of the list while it's dragged in shadow mode. A keyboard move
   * keeps it in place, faded, since hiding it would take focus from its
   * reorder button.
   */
  function isLifted(index: number): boolean {
    return (
      isDragging(index) && props.indicator === 'shadow' && !isKeyboardMove()
    );
  }

  /** Each item's own reorder button, which its Move starts from. */
  const reorderButtons = new Map<Key, CraftReorderButton>();

  /** Registers the handle, and offers Move on the reorder button it holds. */
  function registerHandle(
    el: Element | ComponentPublicInstance | null,
    key: Key
  ): void {
    setHandleRef(el, key);

    const element = el instanceof Element ? el : (el?.$el as Element | null);
    const button =
      element?.localName === 'craft-reorder-button'
        ? element
        : element?.querySelector('craft-reorder-button');

    if (button) {
      (button as CraftReorderButton).moveMode = true;
      reorderButtons.set(key, button as CraftReorderButton);
    } else {
      reorderButtons.delete(key);
    }
  }

  function onMoveStart(event: Event, item: T, index: number): void {
    const button = event.target as CraftReorderButton;

    // A list nested in the item, such as a Matrix field in a block, moves
    // its own items.
    if (button !== reorderButtons.get(props.itemKey(item))) {
      return;
    }

    event.stopPropagation();
    const element = event.currentTarget as HTMLElement;

    startKeyboardMove({
      index,
      button,
      span: spanOf(index),
      label:
        props.itemLabel?.(item) ?? element.innerText.split('\n')[0]!.trim(),
      onCommit: (gap) => moveTo(index, gap, false),
    });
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
        class="cp-drag-shadow"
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
        @craft-reorder-start="(event: Event) => onMoveStart(event, item, index)"
        :class="[
          'cp-drag-list__item',
          itemClass?.(item, index),
          {
            'cp-drag-source': isDragging(index) && !isLifted(index),
            'cp-drag-lifted': isLifted(index),
            'cp-drop-target': !dropBeside && getDropIntoId() === itemKey(item),
          },
        ]"
      >
        <slot
          name="item"
          :item="item"
          :index="index"
          :set-handle-ref="
            (el: Element | ComponentPublicInstance | null) =>
              registerHandle(el, itemKey(item))
          "
          :dragging="isDragging(index)"
          :position="getPosition(index)"
          :orientation="reorderOrientation"
          :move-to="(gap: number) => moveTo(index, gap)"
        />
        <DropIndicator contained :edge="lineEdge(index)" />
      </component>
    </template>
    <component
      :is="itemTag"
      v-if="shadowIndex !== null && shadowIndex === items.length"
      class="cp-drag-shadow"
      :style="shadowStyle"
      aria-hidden="true"
    />
  </component>
</template>

<style scoped>
  /* No weight, so the list's own class can set its margins. */
  :where(.cp-drag-list) {
    margin: 0;
    padding: 0;
    list-style: none;
  }

  .cp-drag-list__item {
    position: relative;
  }
</style>
