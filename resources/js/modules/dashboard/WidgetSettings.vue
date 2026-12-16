<script setup lang="ts">
  import {useMessages} from '@/modules/messages/useMessages';
  import {
    computed,
    nextTick,
    onMounted,
    ref,
    shallowRef,
    useId,
    watch,
  } from 'vue';
  import {useHttp} from '@inertiajs/vue3';
  import '@craftcms/ui/components/field-group/field-group';
  import {actionClient, t} from '@craftcms/ui';
  import {
    store,
    update,
    refreshSettings,
  } from '@actions/Dashboard/WidgetsController';
  import UiRenderer from '@/modules/ui/UiRenderer.vue';
  import type {UiPayload} from '@/modules/ui/types';
  import type {DashboardWidget, WidgetPreview} from './types';
  import {loadSettingsUi} from './settingsUi';
  import {firstFocusableWithin} from '@/common/utils/dom';
  import {prefersFieldFocus} from '@/common/utils/dialog-focus';

  const messages = useMessages();

  const props = defineProps<{
    /**
     * The widget, with its settings UI, or without one (`undefined`) to load
     * it, so it reflects the widget's saved settings.
     */
    widget: DashboardWidget;
    /** Sends the settings here, unsaved, rather than saving them. */
    preview?: WidgetPreview;
    /**
     * Whether to focus the first field once the settings show, for users who
     * haven't turned on "Disable autofocus". Otherwise the host focuses the
     * heading.
     */
    autofocus?: boolean;
    /** Shows the settings without letting them be changed or saved. */
    readOnly?: boolean;
    /** Leaves out the Save and Cancel buttons, for a screen that has its own. */
    hideActions?: boolean;
  }>();
  const emit = defineEmits<{
    saved: [widget: DashboardWidget | false];
    cancel: [];
    /** Whether the settings are being saved, during which they stay open. */
    processing: [processing: boolean];
    /** A setting was changed. */
    change: [];
  }>();

  const formId = useId();

  const root = ref<HTMLFormElement>();
  const renderer = ref<InstanceType<typeof UiRenderer>>();
  const form = useHttp<Record<string, never>, {info: DashboardWidget | false}>(
    {}
  ).withAllErrors();
  watch(
    () => form.processing,
    (processing) => emit('processing', processing)
  );

  const loadedSettingsUi = shallowRef<UiPayload | null>();
  const settingsUi = computed(() =>
    props.widget.settingsUi === undefined
      ? loadedSettingsUi.value
      : props.widget.settingsUi
  );

  onMounted(async () => {
    if (props.widget.settingsUi === undefined) {
      try {
        loadedSettingsUi.value = await loadSettingsUi(
          props.preview
            ? {
                type: props.widget.type,
                settings: props.widget.settings,
                forProjectConfig: props.preview.forProjectConfig,
              }
            : {widgetId: props.widget.id},
          `widget${props.widget.id}-settings`
        );
      } catch {
        messages.error(t('Couldn’t load widget settings.'));
        emit('cancel');
        return;
      }
    }

    // Otherwise the heading its host focused keeps focus.
    if (props.autofocus && prefersFieldFocus()) {
      await nextTick();
      focusFirstField();
    }
  });

  /**
   * Focuses the first field's control. Some controls, such as Recent
   * Entries' condition builder, load after the form renders, so this waits
   * for one to show up, unless focus has already gone into the form.
   */
  function focusFirstField() {
    const field = root.value?.querySelector<HTMLElement>('craft-field');
    const target = () =>
      field
        ? firstFocusableWithin(field)
        : root.value && firstFocusableWithin(root.value);
    const focus = (element: HTMLElement) => {
      if (!root.value?.contains(document.activeElement)) element.focus();
    };

    const found = target();
    if (found || !field) {
      if (found) focus(found);
      return;
    }

    const stop = () => {
      observer.disconnect();
      clearTimeout(timeout);
    };
    // Checked a frame later too, as a custom element renders after it's added.
    const check = () =>
      requestAnimationFrame(() => {
        const element = target();
        if (element) {
          stop();
          focus(element);
        }
      });
    const observer = new MutationObserver(check);
    const timeout = setTimeout(stop, 2000);
    observer.observe(field, {childList: true, subtree: true});
  }
  const errors = computed(() =>
    Object.fromEntries(
      Object.entries(form.errors).map(([path, messages]) => [
        path,
        Array.isArray(messages) ? messages : [String(messages)],
      ])
    )
  );
  const uiErrors = computed(() =>
    Object.entries(errors.value).map(([path, messages]) => ({
      path: [...(settingsUi.value?.scope ?? []), ...path.split('.')],
      messages,
    }))
  );

  async function refresh(
    values: UiPayload['values'],
    scope: string[] = []
  ): Promise<UiPayload> {
    const {data} = await actionClient.post(refreshSettings.url(), {
      type: props.widget.type,
      settings: values,
      namespace: scope.join('.'),
      forProjectConfig: props.preview?.forProjectConfig,
    });
    if (!data.ui) {
      throw new Error('The widget did not return a UI payload.');
    }

    return data.ui;
  }

  defineExpose({
    save,
    /** The settings as they stand, serialized, to tell when they've changed. */
    values: () => JSON.stringify(renderer.value?.currentValues() ?? {}),
  });

  async function save() {
    if (form.processing || props.readOnly) return;

    const values = renderer.value?.currentValues() ?? {};
    const namespace = settingsUi.value?.scope[0];

    try {
      const settings = namespace ? values[namespace] : props.widget.settings;
      const data = await form
        .transform(() =>
          props.preview
            ? {...props.preview.params, type: props.widget.type, settings}
            : {type: props.widget.type, widgetId: props.widget.id, settings}
        )
        .submit(
          props.preview
            ? {url: props.preview.url, method: 'post'}
            : props.widget.id < 0
              ? store()
              : update()
        );

      emit('saved', data.info);
      if (!props.preview) messages.success(t('Widget saved.'));
    } catch {
      if (!form.hasErrors) form.setError('widget', t('Couldn’t save widget.'));
    }
  }
</script>

<template>
  <craft-spinner
    v-if="settingsUi === undefined"
    :label="t('Loading')"
  ></craft-spinner>
  <form v-else :id="formId" ref="root" @submit.prevent="save">
    <craft-field-group>
      <UiRenderer
        v-if="settingsUi"
        ref="renderer"
        :payload="settingsUi"
        :read-only="readOnly"
        :refresh="refresh"
        :errors="uiErrors"
        @change="emit('change')"
      />
    </craft-field-group>
    <craft-callout
      v-if="Object.keys(errors).length"
      variant="danger"
      role="alert"
      ><ul>
        <template v-for="(messages, field) in errors" :key="field"
          ><li v-for="(message, index) in messages" :key="index">
            {{ message }}
          </li></template
        >
      </ul></craft-callout
    >
  </form>
  <div
    v-if="settingsUi !== undefined && !readOnly && !hideActions"
    class="widget-settings-footer"
  >
    <craft-button
      type="submit"
      :form="formId"
      variant="primary"
      .loading="form.processing"
      .disabled="form.processing"
      >{{ t('Save') }}</craft-button
    >
    <craft-button
      type="button"
      .disabled="form.processing"
      @click="emit('cancel')"
      >{{ t('Cancel') }}</craft-button
    >
  </div>
</template>

<style scoped>
  .widget-settings-footer {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: var(--c-spacing-sm);
    margin-block-start: var(--c-spacing-lg);
  }
</style>
