<script setup lang="ts">
  import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    resolveComponent,
    shallowRef,
    watch,
  } from 'vue';
  import {t} from '@craftcms/ui';
  import {useResizeObserver} from '@vueuse/core';
  import {useMessages} from '@/modules/messages/useMessages';
  import type {UiPayload} from '@/modules/ui/types';
  import WidgetSettings from './WidgetSettings.vue';
  import type {DashboardWidget} from './types';
  import {loadSettingsUi} from './settingsUi';
  import {provideWidgetColor} from './useWidgetColor';
  import {provideWidgetHeader} from './useWidgetHeader';
  import {declaredProps} from './declaredProps';

  const props = defineProps<{widget: DashboardWidget; ready: boolean}>();

  // The component rendering the widget, and its settings face below, color
  // their cards with it.
  provideWidgetColor(() => props.widget.color);
  // …and can add buttons to the header drawn above them, or hide its title.
  const header = provideWidgetHeader(`widget-heading-${props.widget.id}`);
  const emit = defineEmits<{
    saved: [widget: DashboardWidget | false];
    cancel: [];
    resize: [];
    /** Its settings opened or closed. A reload waits for them to close. */
    settings: [open: boolean];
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

  const settings = ref(props.widget.id < 0);
  const container = ref<HTMLElement>();
  const front = ref<HTMLElement>();
  /**
   * The widget's height when its settings opened. Its settings face is at
   * least as tall, so widgets below it don't move when they're shorter.
   */
  const frontHeight = shallowRef<number>();

  useResizeObserver(container, () => emit('resize'));
  const settingsButton = ref<HTMLElement>();
  const settingsSending = shallowRef(false);
  let savedWidget: DashboardWidget | false | undefined;

  const messages = useMessages();

  // A saved widget's settings UI is loaded each time they open, so it
  // reflects its saved settings. A new widget comes with its own.
  const loadedSettingsUi = shallowRef<UiPayload | null>(null);
  const settingsLoading = shallowRef(false);
  const settingsWidget = computed<DashboardWidget>(() => ({
    ...props.widget,
    settingsUi: props.widget.settingsUi ?? loadedSettingsUi.value,
  }));

  async function openSettings() {
    if (settingsLoading.value || settings.value) return;

    settingsLoading.value = true;

    try {
      loadedSettingsUi.value = await loadSettingsUi(
        {widgetId: props.widget.id},
        `widget${props.widget.id}-settings`
      );
      frontHeight.value = front.value?.offsetHeight;
      settings.value = true;
    } catch {
      messages.error(t('Couldn’t load widget settings.'));
    } finally {
      settingsLoading.value = false;
    }
  }

  onMounted(() => {
    window.dispatchEvent(
      new CustomEvent('craft:widget-mounted', {
        detail: {
          element: container.value!,
          widget: props.widget,
          showSettings: openSettings,
          hideSettings: closeSettings,
        },
      })
    );
  });

  // Loading settings counts as open, so a reload doesn't remount the widget
  // and lose them before they show.
  watch(
    () => settings.value || settingsLoading.value,
    (open) => emit('settings', open),
    {immediate: true}
  );

  onBeforeUnmount(() => {
    emit('settings', false);
    window.dispatchEvent(
      new CustomEvent('craft:widget-unmounting', {
        detail: {element: container.value!},
      })
    );
  });

  async function closeSettings() {
    if (settingsSending.value) return;

    if (props.widget.id < 0) {
      emit('cancel');
      return;
    }

    settings.value = false;
    await nextTick();
    settingsButton.value?.focus();
    emit('resize');
  }

  watch(settings, async () => {
    await nextTick();
    emit('resize');

    if (settings.value) {
      container.value
        ?.querySelector<HTMLElement>(
          'form craft-input, form craft-select, form input, form textarea, form button'
        )
        ?.focus();
    }
  });

  function saved(widget: DashboardWidget | false) {
    savedWidget = widget;
    settings.value = false;
  }

  function finishSettingsLeave() {
    if (savedWidget === undefined) return;

    emit('saved', savedWidget);
    savedWidget = undefined;
  }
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
  >
    <Transition name="widget-front">
      <div v-show="!settings" ref="front" class="front" :inert="settings">
        <component
          v-if="
            ready &&
            widget.id > 0 &&
            widget.component &&
            propNames !== undefined
          "
          :is="widget.component"
          v-bind="componentProps"
          @ready="emit('resize')"
        >
          <template #header>
            <!-- The card's header: the widget's title, and its settings
                 button. When the widget shows a title of its own, or has no
                 title or settings, the buttons sit in the card's top corner
                 instead, with no header, so buttons the widget adds still
                 have somewhere to go. -->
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
                ref="settingsButton"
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
                .loading="settingsLoading"
                @click="openSettings"
              ></craft-button>
            </div>
          </template>
        </component>
      </div>
    </Transition>
    <Transition
      name="widget-back"
      @after-leave="finishSettingsLeave"
      @before-leave="(element) => element.setAttribute('inert', '')"
    >
      <div
        v-if="settings"
        class="settings-face"
        :style="{minBlockSize: frontHeight ? `${frontHeight}px` : undefined}"
      >
        <craft-card :data-color="widget.color ?? undefined">
          <h2 slot="label" class="widget-title cp-h3">
            {{ t('{type} Settings', {type: widget.name}) }}
          </h2>
          <craft-button
            v-if="settingsWidget.settingsUi"
            slot="actions"
            type="button"
            icon="xmark-large"
            variant="plain"
            size="small"
            :aria-label="t('Cancel')"
            .disabled="settingsSending"
            @click="closeSettings"
          ></craft-button>
          <!-- Puts its Save and Cancel buttons in the card's footer. -->
          <WidgetSettings
            v-model:sending="settingsSending"
            :widget="settingsWidget"
            @saved="saved"
            @cancel="closeSettings"
          />
        </craft-card>
      </div>
    </Transition>
  </div>
</template>

<style scoped>
  .dashboard-widget {
    position: relative;
    perspective: 1000px;
    height: auto !important;
  }

  .dashboard-widget > .front,
  .dashboard-widget > .settings-face {
    backface-visibility: hidden;
    transform: rotateY(0deg);
    transition: transform 600ms ease;
  }

  .dashboard-widget > .widget-front-enter-from,
  .dashboard-widget > .widget-front-leave-to {
    transform: rotateY(180deg);
  }

  .dashboard-widget > .widget-back-enter-from,
  .dashboard-widget > .widget-back-leave-to {
    transform: rotateY(-180deg);
  }

  .widget-front-leave-active,
  .widget-back-leave-active {
    position: absolute;
    inset-block-start: 0;
    inset-inline-start: 0;
    width: 100%;
    pointer-events: none;
  }

  @media (prefers-reduced-motion: reduce) {
    .dashboard-widget > .front,
    .dashboard-widget > .settings-face {
      transition: none;
    }
  }
  craft-card {
    display: block;
    position: relative;
  }

  /* At least as tall as the widget's front (see frontHeight), with the
     form's body taking the height its fields don't, so the footer sits at
     the bottom. */
  .settings-face {
    display: grid;
  }

  .settings-face > craft-card::part(base) {
    display: flex;
    flex-direction: column;
    block-size: 100%;
  }

  .settings-face > craft-card::part(body) {
    flex: 1;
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

  /* Widget settings are spaced like other compact forms, not like the
     full-page forms the dashboard's content pane is otherwise set up for. */
  .settings-face > craft-card {
    --c-field-group-gap: initial;
  }
</style>
