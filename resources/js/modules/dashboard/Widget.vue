<script setup lang="ts">
  import {computed, onBeforeUnmount, onMounted, ref} from 'vue';
  import {t} from '@craftcms/ui';
  import {useResizeObserver} from '@vueuse/core';
  import type {DashboardWidget} from './types';
  import {isTintedColor, provideWidgetColor} from './useWidgetColor';
  import {provideWidgetHeader} from './useWidgetHeader';

  const props = defineProps<{
    widget: DashboardWidget;
    ready: boolean;
    /** Whether to outline it, as its row in the widget manager is hovered. */
    highlighted?: boolean;
  }>();

  // The component rendering the widget colors its card with it.
  provideWidgetColor(() => props.widget.color);
  // …and can add buttons to the header drawn above it, or hide its title.
  const header = provideWidgetHeader(`widget-heading-${props.widget.id}`);
  const emit = defineEmits<{
    resize: [];
    /** Show the widget's settings, which are in the dashboard's settings. */
    openSettings: [];
    /** Hide the widget's settings. */
    closeSettings: [];
  }>();

  /**
   * Whether the header leaves out its band: when the widget shows a title of
   * its own, or has no title or settings button to show in it.
   */
  const headerIsBare = computed(
    () =>
      header.ownTitles.value > 0 ||
      !(props.widget.title || props.widget.subtitle || props.widget.hasSettings)
  );

  const container = ref<HTMLElement>();

  useResizeObserver(container, () => emit('resize'));

  onMounted(() => {
    window.dispatchEvent(
      new CustomEvent('craft:widget-mounted', {
        detail: {
          element: container.value!,
          widget: props.widget,
          showSettings: () => emit('openSettings'),
          hideSettings: () => emit('closeSettings'),
        },
      })
    );
  });

  onBeforeUnmount(() => {
    window.dispatchEvent(
      new CustomEvent('craft:widget-unmounting', {
        detail: {element: container.value!},
      })
    );
  });
</script>

<template>
  <div
    :id="`widget${widget.id}`"
    ref="container"
    class="dashboard-widget widget"
    :class="widget.type.toLowerCase()"
    :data-id="widget.id"
    :data-type="widget.type"
    :data-title="widget.title"
    :data-color="isTintedColor(widget.color) ? widget.color : undefined"
    :data-highlighted="highlighted || undefined"
  >
    <!--    <div class="absolute inset-0 bg-overlay/80 z-10 grid place-items-center">-->
    <!--      <div class="grid gap-sm justify-items-center">-->
    <!--        <craft-reorder-button variant="fill"></craft-reorder-button>-->
    <!--        <craft-button type="button" icon="gear">Configure</craft-button>-->
    <!--      </div>-->
    <!--    </div>-->
    <!-- The legacy Craft.Widget API finds the card inside .front. -->
    <div class="front">
      <component
        v-if="ready && widget.id > 0 && widget.component"
        :is="widget.component"
        :id="widget.id"
        :data="widget.data"
        :widget="widget"
        @ready="emit('resize')"
      >
        <template #header>
          <!-- A title row at the top of the card's body, rather than a
             header bar: the widget's title, and its settings button beside
             the title's first line. With neither, it's bare, with no band,
             so buttons the widget adds still have somewhere to go. -->
          <div
            class="widget-header"
            :class="{'widget-header--bare': headerIsBare}"
          >
            <div
              v-if="
                (widget.title || widget.subtitle) && !header.ownTitles.value
              "
              class="widget-heading"
            >
              <h2
                v-if="widget.title"
                :id="`widget-heading-${widget.id}`"
                class="widget-title cp-h3"
              >
                {{ widget.title }}
              </h2>
              <p v-if="widget.subtitle" class="widget-subtitle">
                {{ widget.subtitle }}
              </p>
            </div>
            <div class="widget-header-actions">
              <!-- Buttons the widget adds (see WidgetHeaderActions.vue). -->
              <span
                :ref="
                  (element) =>
                    (header.actionsTarget.value =
                      (element as HTMLElement | null) ?? null)
                "
                class="widget-header-added-actions"
              ></span>
              <craft-button
                v-if="widget.hasSettings"
                class="widget-settings-button"
                type="button"
                icon="gear"
                variant="plain"
                flush="inline-end block"
                :aria-label="t('Widget settings')"
                :aria-describedby="
                  widget.title ? `widget-heading-${widget.id}` : undefined
                "
                @click="emit('openSettings')"
              ></craft-button>
            </div>
          </div>
        </template>
      </component>
    </div>
  </div>
</template>

<style scoped>
  .dashboard-widget {
    position: relative;
    height: auto !important;
  }

  /* Outlined like a Matrix block being edited (see matrix.css), by an overlay
   since the card paints inside its own shadow root. */
  .dashboard-widget::after {
    content: '';
    position: absolute;
    inset: 0;
    z-index: 2;
    border-radius: var(--c-card-radius, var(--c-radius-md));
    pointer-events: none;
    opacity: 0;
  }

  .dashboard-widget[data-highlighted]::after {
    box-shadow:
      0 0 0 1px var(--c-color-accent-border-normal),
      0 0 2px 3px var(--c-color-accent-border-quiet);
    opacity: 1;
  }

  .dashboard-widget[data-highlighted][data-color]::after {
    outline-color: var(--c-color-border-loud);
  }

  /* The title row the widget's component renders at the top of its card's
     body (see the header slot above). */
  /* A header band across the top of the card, with a hairline below. It
     reaches past the card body's padding (see card.styles.ts) to the card's
     edges, and is a header bar's height, 46px, unless the title wraps. */
  .widget-header {
    --_card-padding: clamp(
      var(--c-spacing-lg),
      2cqi + var(--c-spacing-md),
      calc(var(--c-spacing) * 6)
    );
    --_line-size: var(--widget-title-line-size, calc(var(--c-text-md) * 1.25));
    display: flex;
    align-items: flex-start;
    gap: var(--c-spacing-md);
    box-sizing: border-box;
    min-block-size: calc(46rem / 16 + 1px);
    margin-block: calc(var(--_card-padding) * -1) var(--_card-padding);
    margin-inline: calc(var(--_card-padding) * -1);
    padding-block: calc((46rem / 16 - var(--_line-size)) / 2);
    padding-inline: var(--_card-padding);
    border-block-end: 1px solid
      var(--c-color-border-quiet, var(--c-color-neutral-border-quiet));
  }

  .widget-heading {
    flex: 1;
    min-width: 0;
  }

  .widget-title {
    line-height: 1.25;
    overflow-wrap: anywhere;
  }

  .widget-subtitle {
    margin: 0;
    font-size: var(--c-text-sm);
    color: var(--c-text-quiet);
  }

  /* A widget that shows a title of its own (see useWidgetHeader()) leaves
     this one out. Its buttons sit in the card's top corner, inset like the
     card body's content, with no band. */
  .widget-header--bare {
    position: absolute;
    z-index: 1;
    inset-block-start: var(--_card-padding);
    inset-inline-end: var(--_card-padding);
    min-block-size: 0;
    margin: 0;
    padding: 0;
    border: 0;
  }

  .widget-header-added-actions {
    display: contents;
  }

  /* As tall as the title's first line, so the button centers on it however
     many lines the title wraps to. A widget that shows a title of its own
     can set --widget-title-line-size to that title's line height. */
  .widget-header-actions {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-xs);
    flex: none;
    block-size: var(--_line-size);
    margin-inline-start: auto;
  }
</style>
