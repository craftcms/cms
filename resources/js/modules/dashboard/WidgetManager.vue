<script setup lang="ts">
  import {t, type ReorderMove} from '@craftcms/ui';
  import type CraftSlidePickerButton from '@craftcms/ui/components/slide-picker-button/slide-picker-button';
  import '@craftcms/ui/components/slide-picker-button/slide-picker-button';
  import {onBeforeUnmount} from 'vue';
  import {composedContains} from '@craftcms/ui/utilities/focus-out';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import DragList from '@/common/components/DragList.vue';
  import type {UseDragAndDropOptions} from '@/common/composables/useDragAndDrop';
  import type CraftSelectColor from '@craftcms/ui/components/select-color/select-color';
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

  // Other tabs' lists, and the tabs themselves (see `DashboardSettings`),
  // take a widget dropped into them, beside the row it's dropped on.
  const dropInto: UseDragAndDropOptions['dropInto'] = {
    accepts: ({type, id}) =>
      type === 'dashboard-widget' &&
      !props.busy &&
      !props.widgets.some((widget) => widget.id === id),
    onDrop: (targetId, {id}, edge) => {
      const index = props.widgets.findIndex(({id}) => id === targetId);
      emit('dropIn', Number(id), index + (edge === 'bottom' ? 1 : 0));
    },
  };

  /** A row's own attributes and listeners. */
  function rowAttrs(widget: DashboardWidget) {
    return {
      'data-widget-id': widget.id,
      onDblclick: (event: MouseEvent) => openSettings(widget, event),
      onMouseenter: () => hover(widget),
      onMouseleave: () => hover(null),
      onFocusin: () => onRowFocusin(widget),
      onFocusout: onRowFocusout,
    };
  }
</script>

<template>
  <div>
    <craft-empty v-if="!widgets.length" :label="emptyLabel"></craft-empty>
    <DragList
      v-else
      class="grid gap-sm"
      :items="widgets"
      :item-key="(widget) => widget.id"
      :item-label="widgetName"
      :item-class="() => 'widget-manager__item fld-element fld-field'"
      :item-attrs="rowAttrs"
      :enabled="!busy"
      type="dashboard-widget"
      :drop-into="dropInto"
      drop-beside
      @reorder="(from, to) => emit('reorder', from, to)"
    >
      <template #item="{item: widget, index, setHandleRef, position}">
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
          :ref="setHandleRef"
          :label="`${t('Reorder')} ${widgetName(widget)}`"
          :position="position"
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
      </template>
    </DragList>
  </div>
</template>

<style scoped>
  .widget-manager__label {
    margin: 0;
    font-size: inherit;
    font-weight: normal;
    color: var(--c-text-default);
    white-space: nowrap;
    overflow: hidden;
    text-overflow: ellipsis;
  }

  /* Drawn first, though it follows the name in the DOM so heading navigation reaches it. */
  .widget-manager__handle {
    order: -1;
  }

  /* Only the handle drags, unlike the field layout designer elements these
     are styled after. */
  :deep(.widget-manager__item.fld-element) {
    cursor: auto;
  }

  /* Cancels the field layout picker margin, so only the gap spaces the controls. */
  .widget-manager__controls craft-slide-picker-button {
    margin-inline-end: 0;
  }

  .widget-manager__name {
    flex: 1;
    min-inline-size: 0;
  }

  /* Centered in the gap between rows, past the row's 1px border, since
     offsets start inside it. */
  :deep(.widget-manager__item > .drop-indicator) {
    --_offset: calc(
      var(--cp-drop-gap) / -2 - var(--c-drop-line-terminal-size) / 2 - 1px
    );
  }
</style>
