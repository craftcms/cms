<script setup lang="ts">
  import {t, type ReorderMove} from '@craftcms/ui';
  import type CraftSlidePickerButton from '@craftcms/ui/components/slide-picker-button/slide-picker-button';
  import '@craftcms/ui/components/slide-picker-button/slide-picker-button';
  import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';
  import {computed, onBeforeUnmount} from 'vue';
  import {composedContains} from '@craftcms/ui/utilities/focus-out';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import DropIndicator from '@/common/components/DropIndicator.vue';
  import type CraftSelectColor from '@craftcms/ui/components/select-color/select-color';
  import {useReorderableItems} from '@/common/composables/useReorderableItems';
  import {
    headingTag,
    useSectionHeadingLevel,
  } from '@/common/composables/useHeadingLevel';
  import type {DashboardWidget} from './types';
  import {widgetName} from './widgetName';

  const props = withDefaults(
    defineProps<{
      widgets: DashboardWidget[];
      columns: number;
      busy: boolean;
      /** The colors a widget can have. */
      colors: CraftCms.Cms.Shared.Enums.Color[];
      /** Shown when there are no widgets. */
      emptyLabel?: string;
      /** Other tabs a widget can be moved to, as its handle's "Move to" items. */
      moves?: ReorderMove[];
    }>(),
    {
      emptyLabel: () => t('You don’t have any widgets yet.'),
      moves: () => [],
    }
  );

  // Each widget's name is a heading under whatever introduces the list, such
  // as its tab's name.
  const nameTag = headingTag(useSectionHeadingLevel());

  // The row under the pointer wins over the one with focus, as it's the one
  // being looked at.
  let hovered: DashboardWidget | null = null;
  let focused: DashboardWidget | null = null;
  let highlighted: DashboardWidget | null = null;

  function updateHighlight(): void {
    const widget = hovered ?? focused;
    if (widget !== highlighted) {
      highlighted = widget;
      emit('highlight', widget);
    }
  }

  function hover(widget: DashboardWidget | null): void {
    hovered = widget;
    updateHighlight();
  }

  function onRowFocusin(widget: DashboardWidget): void {
    focused = widget;
    updateHighlight();
  }

  // Moving between a row's own controls, or into a menu inside it, keeps it.
  function onRowFocusout(event: FocusEvent): void {
    const row = event.currentTarget as HTMLElement;
    const next = event.relatedTarget as Node | null;
    if (!next || !composedContains(row, next)) {
      focused = null;
      updateHighlight();
    }
  }

  // A row that goes away under the pointer or with focus gets no mouseleave
  // or focusout.
  onBeforeUnmount(() => {
    hovered = focused = null;
    updateHighlight();
  });

  /** The color select's value for "No color". */
  const NO_COLOR = '__blank__';

  const emit = defineEmits<{
    remove: [widget: DashboardWidget];
    resize: [widget: DashboardWidget, colspan: number];
    recolor: [
      widget: DashboardWidget,
      color: CraftCms.Cms.Shared.Enums.Color | null,
    ];
    reorder: [from: number, to: number];
    /** Move a widget to another of the dashboard's tabs, by its `moves` value. */
    move: [widget: DashboardWidget, tab: string];
    /** Show a widget's settings, in place of the list. */
    editSettings: [widget: DashboardWidget];
    /** A widget from another tab was dropped into the list, at `index`. */
    dropIn: [id: number, index: number];
    /** The widget whose row is hovered, to point it out on the dashboard. */
    highlight: [widget: DashboardWidget | null];
  }>();

  /** A widget's menu, at the end of its row. */
  function widgetActions(widget: DashboardWidget) {
    return [
      ...(widget.hasSettings
        ? [
            {
              label: t('Edit'),
              icon: 'pencil',
              onClick: () => emit('editSettings', widget),
            },
          ]
        : []),
      {
        label: t('Remove widget'),
        icon: 'trash',
        variant: 'danger',
        disabled: props.busy,
        onClick: () => emit('remove', widget),
      },
    ];
  }

  /**
   * Shows a widget's settings when its row is double-clicked, like fields in
   * field layout designers. Double-clicks on the row's controls are theirs.
   */
  function openSettings(widget: DashboardWidget, event: MouseEvent) {
    const target = event.target as Element;
    if (
      !widget.hasSettings ||
      target.closest('craft-reorder-button, .widget-manager__controls')
    ) {
      return;
    }

    emit('editSettings', widget);
  }

  function recolor(widget: DashboardWidget, event: Event) {
    const value = String((event.target as CraftSelectColor).value ?? '');
    emit(
      'recolor',
      widget,
      value === NO_COLOR || value === ''
        ? null
        : (value as CraftCms.Cms.Shared.Enums.Color)
    );
  }

  const {
    setItemRef,
    setHandleRef,
    getDragState,
    getDropIndex,
    getDropIntoId,
    getDropIntoEdge,
    getRowPosition,
  } = useReorderableItems({
    getItemIds: () => props.widgets.map((widget) => widget.id),
    enabled: () => !props.busy,
    onReorder: (from, to) => emit('reorder', from, to),
    // Other tabs' lists, and the tabs themselves (see `DashboardSettings`),
    // take a widget dropped into them.
    type: 'dashboard-widget',
    dropInto: {
      accepts: ({type, id}) =>
        type === 'dashboard-widget' &&
        !props.busy &&
        !props.widgets.some((widget) => widget.id === id),
      onDrop: (targetId, {id}, edge) => {
        const index = props.widgets.findIndex(({id}) => id === targetId);
        emit('dropIn', Number(id), index + (edge === 'bottom' ? 1 : 0));
      },
    },
  });

  function isDragging(widget: DashboardWidget): boolean {
    return getDragState(widget.id).type !== 'idle';
  }

  const draggingIndex = computed(() => props.widgets.findIndex(isDragging));

  /**
   * Which edge of this row carries the drop line, if any. Every gap is drawn
   * by the row below it, and the gap after the last row by that row's bottom,
   * so the line between two rows has one owner.
   */
  function dropEdge(index: number): Edge | null {
    // A widget from another tab goes beside the row it's over, in the gap
    // that edge borders, drawn as it would be for one of this tab's own.
    const into = props.widgets.findIndex(({id}) => id === getDropIntoId());
    const gap =
      into === -1
        ? getDropIndex()
        : into + (getDropIntoEdge() === 'bottom' ? 1 : 0);
    const from = into === -1 ? draggingIndex.value : -1;

    // Nowhere new: the widget would land back where it is.
    if (gap === null || (from !== -1 && (gap === from || gap === from + 1))) {
      return null;
    }

    if (gap === index) return 'top';
    if (gap === index + 1 && index === props.widgets.length - 1) {
      return 'bottom';
    }

    return null;
  }
</script>

<template>
  <div>
    <craft-empty v-if="!widgets.length" :label="emptyLabel"></craft-empty>
    <ul v-else class="m-0 p-0 grid gap-sm">
      <li
        v-for="(widget, index) in widgets"
        :key="widget.id"
        :ref="(el) => setItemRef(el, widget.id)"
        :data-widget-id="widget.id"
        class="widget-manager__item fld-element fld-field"
        :class="{'widget-manager__item--dragging': isDragging(widget)}"
        @dblclick="openSettings(widget, $event)"
        @mouseenter="hover(widget)"
        @mouseleave="hover(null)"
        @focusin="onRowFocusin(widget)"
        @focusout="onRowFocusout"
      >
        <div class="field-name widget-manager__name">
          <div class="fld-element-label">
            <component
              :is="nameTag"
              :id="`widget-label-${widget.id}`"
              class="widget-manager__label"
            >
              {{ widgetName(widget) }}
            </component>
          </div>
          <div
            v-if="widget.title && widget.title !== widget.name"
            class="fld-attribute"
          >
            <div class="text-xs smalltext">{{ widget.name }}</div>
          </div>
        </div>
        <craft-reorder-button
          class="widget-manager__handle"
          :ref="
            (el: Parameters<typeof setHandleRef>[0]) =>
              setHandleRef(el, widget.id)
          "
          :label="`${t('Reorder')} ${widgetName(widget)}`"
          :position="getRowPosition(index)"
          flush="inline-start"
          .moves="moves"
          .disabled="busy"
          @craft-move="emit('move', widget, $event.detail.value)"
          @craft-reorder="
            emit(
              'reorder',
              index,
              index + ($event.detail.direction === 'up' ? -1 : 1)
            )
          "
        ></craft-reorder-button>
        <div class="widget-manager__controls flex items-center gap-sm">
          <craft-select-color
            .colors="colors"
            swatch-only
            small
            allow-transparent
            :blank-label="t('No color')"
            .value="widget.color ?? NO_COLOR"
            .disabled="busy"
            :label="`${t('Color')} ${widgetName(widget)}`"
            label-sr-only
            @change="recolor(widget, $event)"
          ></craft-select-color>
          <craft-slide-picker-button
            :min="1"
            :max="Math.min(columns, widget.maxColspan)"
            :step="1"
            .value="Math.min(widget.colspan, columns)"
            .disabled="busy"
            :slider-label="t('Columns')"
            :item-label="widgetName(widget)"
            .valueLabel="
              (num: number) =>
                t('{num, number} {num, plural, =1{column} other{columns}}', {
                  num,
                })
            "
            @change="
              emit(
                'resize',
                widget,
                ($event.target as CraftSlidePickerButton).value
              )
            "
          ></craft-slide-picker-button>
          <ActionMenu
            :data-widget-actions="widget.id"
            :label="`${t('Actions')} ${widgetName(widget)}`"
            :actions="widgetActions(widget)"
            :flush="false"
            lazy
          />
        </div>
        <DropIndicator
          contained
          class="widget-manager__drop-indicator"
          :edge="dropEdge(index)"
        />
      </li>
    </ul>
  </div>
</template>

<style scoped>
  /* As `.fld-element-label h4`, at whichever level the name's heading is,
     and at the row's size, which some levels' own styles would change. */
  .widget-manager__label {
    margin: 0;
    font-size: inherit;
    font-weight: normal;
    color: var(--c-text-default);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  /* The handle follows the name in the DOM, so moving by headings lands
     before it rather than skipping it, and is drawn at the start of the row
     as before. */
  .widget-manager__handle {
    order: -1;
  }

  /* Only the handle drags, unlike the field layout designer elements these
     are styled after. */
  .widget-manager__item.fld-element {
    cursor: auto;
  }

  /* The controls are spaced by their gap alone. Field layout elements give
     the width picker an end margin of its own, which would leave a wider gap
     before the actions button than between the others. */
  .widget-manager__controls craft-slide-picker-button {
    margin-inline-end: 0;
  }

  .widget-manager__name {
    flex: 1;
    min-inline-size: 0;
  }

  /* The widget being dragged stays where it was, faded, so you can see where
     it came from while the line shows where it's going. */
  .widget-manager__item--dragging {
    opacity: 0.4;
  }

  /* Centered in the gap between rows rather than on a row's own edge: half
     the gap, half the 2px line, and the row's 1px border, since offsets start
     inside it. Scoped under the item to outrank DropIndicator's contained
     offsets. */
  .widget-manager__item .widget-manager__drop-indicator.drop-indicator--top {
    inset-block-start: calc(var(--c-spacing-sm) / -2 - 2px);
  }

  .widget-manager__item .widget-manager__drop-indicator.drop-indicator--bottom {
    inset-block-end: calc(var(--c-spacing-sm) / -2 - 2px);
  }
</style>
