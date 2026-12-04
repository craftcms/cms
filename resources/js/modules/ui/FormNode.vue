<script setup lang="ts">
  /**
   * Sends its own request rather than the screen's, with the values of the
   * controls inside it, and shows the errors it gets back on them. Renders no
   * `<form>`, since the screen may already be one, and forms can't nest.
   */
  import {router} from '@inertiajs/vue3';
  import {computed, provide, ref} from 'vue';
  import {setValue, valueAt, visitControls} from './runtime';
  import UiLayoutList from './UiLayoutList.vue';
  import {UiFormKey} from './form';
  import type {UiLayout} from './layout';
  import type {
    UiChange,
    UiNodePayload,
    UiPayload,
    UiProperties,
    UiValues,
  } from './types';

  const props = defineProps<{
    node: UiNodePayload<{
      action: string;
      method: 'get' | 'post' | 'put' | 'patch' | 'delete';
      params?: UiProperties;
      confirm?: string;
      layout?: UiLayout;
    }>;
    values: UiPayload['values'];
    errors: UiPayload['errors'];
    touchedPaths: Set<string>;
    scope: string[];
    refreshable: boolean;
  }>();
  const emit = defineEmits<{
    (event: 'change', change: UiChange): void;
  }>();

  const processing = ref(false);
  const requestErrors = ref<UiPayload['errors']>([]);
  const shownErrors = computed(() => [...props.errors, ...requestErrors.value]);

  /** The values of the controls inside the form, at their paths. */
  function controlValues(): UiValues {
    const data: UiValues = {};

    visitControls(props.node.children ?? [], (control) => {
      setValue(data, control.path, valueAt(props.values, control.path));
    });

    return data;
  }

  function submit(): void {
    const {action, method, params, confirm} = props.node.props;

    if (processing.value || (confirm && !window.confirm(confirm))) {
      return;
    }

    router.visit(action, {
      method,
      data: {...controlValues(), ...params} as Record<string, never>,
      preserveScroll: true,
      // A failed request leaves the screen as it was, to show its errors.
      preserveState: 'errors',
      onStart: () => {
        processing.value = true;
        requestErrors.value = [];
      },
      onError: (messages) => {
        requestErrors.value = Object.entries(messages).map(
          ([key, message]) => ({path: key.split('.'), messages: [message]})
        );
      },
      onFinish: () => {
        processing.value = false;
      },
    });
  }

  provide(UiFormKey, {processing, submit});
</script>

<template>
  <UiLayoutList
    :layout="node.props.layout ?? {direction: 'vertical'}"
    :data-ui-node="node.uid"
    :nodes="node.children ?? []"
    :values="values"
    :errors="shownErrors"
    :touched-paths="touchedPaths"
    :scope="scope"
    :refreshable="refreshable"
    @change="emit('change', $event)"
  />
</template>
