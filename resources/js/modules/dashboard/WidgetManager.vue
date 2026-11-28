<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import type CraftSlidePickerButton from '@craftcms/ui/components/slide-picker-button/slide-picker-button';
  import '@craftcms/ui/components/slide-picker-button/slide-picker-button';
  import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';
  import {computed} from 'vue';
  import DropIndicator from '@/common/components/DropIndicator.vue';
  import type CraftSelectColor from '@craftcms/ui/components/select-color/select-color';
  import {useReorderableItems} from '@/common/composables/useReorderableItems';
  import type {DashboardWidget} from './types';
  import {widgetName} from './widgetName';

  const props = defineProps<{
    widgets: DashboardWidget[];
    columns: number;
    busy: boolean;
    /** The colors a widget can have. */
    colors: CraftCms.Cms.Shared.Enums.Color[];
    /** Whether to offer putting the dashboard back to the one the user inherits. */
    resettable?: boolean;
    /**
     * The dashboard's tabs, which each widget can be moved between, and the
     * tab each widget is on, by widget ID. Only offered with two or more.
     */
    tabs?: {key: string; name: string}[];
    widgetTabs?: Record<number, string>;
  }>();

  /** The color select's value for "No color". */
  const NO_COLOR = '__blank__';

  const opened = defineModel<boolean>('opened', {default: false});

  const emit = defineEmits<{
    remove: [widget: DashboardWidget];
    resize: [widget: DashboardWidget, colspan: number];
    recolor: [
      widget: DashboardWidget,
      color: CraftCms.Cms.Shared.Enums.Color | null,
    ];
    reorder: [from: number, to: number];
    /** Move a widget to another of the dashboard's tabs. */
    move: [widget: DashboardWidget, tab: string];
    /** Put the dashboard back to the one the user inherits. */
    reset: [];
  }>();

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

  const {setItemRef, setHandleRef, getDragState, getDropIndex, getRowPosition} =
    useReorderableItems({
      getItemIds: () => props.widgets.map((widget) => widget.id),
      enabled: () => !props.busy,
      onReorder: (from, to) => emit('reorder', from, to),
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
    const gap = getDropIndex();
    const from = draggingIndex.value;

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
  <craft-popover
    placement="bottom-end"
    .open="opened"
    @craft-show.self="opened = true"
    @craft-hide.self="opened = false"
  >
    <craft-button
      slot="invoker"
      type="button"
      icon="gear"
      :aria-label="t('Settings')"
      :aria-expanded="opened"
    ></craft-button>
    <div
      slot="content-body"
      role="region"
      aria-labelledby="widget-settings-heading"
    >
      <h2 id="widget-settings-heading" class="cp-h4 mb-md">
        {{ t('Widget Settings') }}
      </h2>
      <craft-empty
        v-if="!widgets.length"
        :label="t('You don’t have any widgets yet.')"
      ></craft-empty>
      <ul v-else class="m-0 p-0 grid gap-sm">
        <li
          v-for="(widget, index) in widgets"
          :key="widget.id"
          :ref="(el) => setItemRef(el, widget.id)"
          class="widget-manager__item relative flex flex-wrap items-center gap-sm px-sm py-md rounded bg-(--c-color-fill-quiet)"
          :class="{'widget-manager__item--dragging': isDragging(widget)}"
        >
          <craft-reorder-button
            :ref="
              (el: Parameters<typeof setHandleRef>[0]) =>
                setHandleRef(el, widget.id)
            "
            :label="`${t('Reorder')} ${widgetName(widget)}`"
            :position="getRowPosition(index)"
            @craft-reorder="
              emit(
                'reorder',
                index,
                index + ($event.detail.direction === 'up' ? -1 : 1)
              )
            "
          ></craft-reorder-button>
          <span :id="`widget-label-${widget.id}`" class="flex-1">{{
            widgetName(widget)
          }}</span>
          <div class="flex items-center gap-3">
            <craft-select
              v-if="tabs && tabs.length > 1"
              class="widget-manager__tab"
              :label="`${t('Tab')} ${widgetName(widget)}`"
              label-sr-only
              small
            >
              <select
                slot="input"
                :disabled="busy"
                :value="widgetTabs?.[widget.id]"
                @change="
                  emit(
                    'move',
                    widget,
                    ($event.target as HTMLSelectElement).value
                  )
                "
              >
                <option v-for="tab in tabs" :key="tab.key" :value="tab.key">
                  {{ tab.name }}
                </option>
              </select>
            </craft-select>
            <craft-select-color
              class="me-[calc((1rem-var(--c-size-control-sm))/2)]"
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
              flush="inline"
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
            <craft-button
              :id="`widget-delete-${widget.id}`"
              type="button"
              size="small"
              variant="danger-plain"
              flush="inline-start"
              icon
              :aria-labelledby="`widget-delete-${widget.id} widget-label-${widget.id}`"
              .disabled="busy"
              @click="emit('remove', widget)"
            >
              <craft-icon name="trash" :label="t('Delete')"></craft-icon>
            </craft-button>
          </div>
          <DropIndicator
            contained
            class="widget-manager__drop-indicator"
            :edge="dropEdge(index)"
          />
        </li>
      </ul>
      <craft-button
        v-if="resettable !== false"
        type="button"
        size="small"
        class="mt-md"
        .disabled="busy"
        @click="emit('reset')"
        >{{ t('Reset to default') }}</craft-button
      >
    </div>
  </craft-popover>
</template>

<style scoped>
  /* The widget being dragged stays where it was, faded, so you can see where
     it came from while the line shows where it's going. */
  /* Sized like the row's label, and kept narrow so long tab names don't
     crowd out the widget's name. */
  .widget-manager__tab {
    max-inline-size: 10rem;
    font-size: var(--c-text-sm);
  }

  .widget-manager__item--dragging {
    opacity: 0.4;
  }

  /* Centered in the gap between rows rather than on a row's own edge. Scoped
     under the item to outrank DropIndicator's contained offsets. */
  .widget-manager__item .widget-manager__drop-indicator.drop-indicator--top {
    inset-block-start: calc(var(--c-spacing-sm) / -2 - 1px);
  }

  .widget-manager__item .widget-manager__drop-indicator.drop-indicator--bottom {
    inset-block-end: calc(var(--c-spacing-sm) / -2 - 1px);
  }
</style>

<style scoped>
  craft-popover::part(popup) {
    width: min(26rem, calc(100vw - 2rem));
    max-width: none;
    max-height: min(36rem, calc(100dvh - 8rem));
  }
</style>
