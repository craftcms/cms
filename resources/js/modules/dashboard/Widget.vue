<script setup lang="ts">
  import {
    computed,
    onBeforeUnmount,
    onMounted,
    ref,
    resolveComponent,
    shallowRef,
  } from 'vue';
  import {t} from '@craftcms/ui';
  import {useResizeObserver} from '@vueuse/core';
  import type {DashboardWidget} from './types';
  import {provideWidgetColor} from './useWidgetColor';
  import {provideWidgetHeader} from './useWidgetHeader';
  import {declaredProps} from './declaredProps';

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

  /**
   * The props the widget's component declares, once it's loaded, so it's only
   * given those of `id`, `data`, and `widget`. The rest would land on its card
   * as attributes. Null when they can't be known, and it's given all three.
   */
  const propNames = shallowRef<ReadonlySet<string> | null>();
  if (props.widget.component) {
    const names = declaredProps(resolveComponent(props.widget.component));
    if (names instanceof Promise) {
      void names.then((loaded) => (propNames.value = loaded));
    } else {
      propNames.value = names;
    }
  }
  const componentProps = computed(() => {
    const offered: Record<string, unknown> = {
      id: props.widget.id,
      data: props.widget.data,
      widget: props.widget,
    };
    const names = propNames.value;

    return names
      ? Object.fromEntries(
          Object.entries(offered).filter(([name]) => names.has(name))
        )
      : offered;
  });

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
    :data-highlighted="highlighted || undefined"
  >
    <!-- The legacy Craft.Widget API finds the card inside .front. -->
    <div class="front">
      <component
        v-if="
          ready && widget.id > 0 && widget.component && propNames !== undefined
        "
        :is="widget.component"
        v-bind="componentProps"
        @ready="emit('resize')"
      >
        <template #header>
          <!-- The card's header: the widget's title, and its settings button.
               When the widget shows a title of its own, or has no title or
               settings, the buttons sit in the card's top corner instead,
               with no header, so buttons the widget adds still have somewhere
               to go. -->
          <template v-if="!header.ownTitles.value">
            <!-- Wrapped as the legacy widget API expects to find it. -->
            <div v-if="widget.title" slot="label" class="widget-heading">
              <h2
                :id="`widget-heading-${widget.id}`"
                class="widget-title cp-h3"
              >
                {{ widget.title }}
              </h2>
            </div>
            <span v-if="widget.subtitle" slot="subtitle">{{
              widget.subtitle
            }}</span>
          </template>
          <div
            :slot="headerIsBare ? undefined : 'actions'"
            class="widget-header-actions"
            :class="{'widget-header-actions--bare': headerIsBare}"
          >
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
              size="small"
              :flush="headerIsBare ? 'inline-end block' : undefined"
              :aria-label="t('Widget settings')"
              :aria-describedby="
                widget.title ? `widget-heading-${widget.id}` : undefined
              "
              @click="emit('openSettings')"
            ></craft-button>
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

  /* An overlay, since the card paints inside its own shadow root. */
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

  .widget-heading {
    min-width: 0;
    margin-block-start: 0;
  }

  /* Centered on the header's buttons, as card.styles.ts centers a heading
     label, which its wrapper keeps it from doing itself. */
  .widget-title {
    margin-block: calc((var(--c-size-control-sm) - 1cap) / 2) 0;
    text-box: trim-both cap alphabetic;
    margin-inline: 0;
    overflow-wrap: anywhere;
  }

  .widget-header-actions {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-xs);
  }

  .widget-header-added-actions {
    display: contents;
  }

  /* A widget that shows a title of its own (see useWidgetHeader()), or has
     no title or settings, has no header. Its buttons sit in the card's top
     corner, inset like the card body's content, as tall as the title's first
     line, so they center on it however many lines it wraps to. A widget
     that shows a title of its own can set --widget-title-line-size to that
     title's line height. */
  .widget-header-actions--bare {
    --_card-padding: clamp(
      var(--c-spacing-lg),
      2cqi + var(--c-spacing-md),
      calc(var(--c-spacing) * 6)
    );
    position: absolute;
    z-index: 1;
    inset-block-start: var(--_card-padding);
    inset-inline-end: var(--_card-padding);
    block-size: var(--widget-title-line-size, calc(var(--c-text-md) * 1.25));
  }
</style>
