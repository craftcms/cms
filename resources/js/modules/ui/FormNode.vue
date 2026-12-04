<script setup lang="ts">
  /**
   * Sends its own request rather than the screen's. Renders no `<form>`, since
   * the screen may already be one, and forms can't nest.
   */
  import {router} from '@inertiajs/vue3';
  import {provide, ref} from 'vue';
  import UiLayoutList from './UiLayoutList.vue';
  import {UiFormKey} from './form';
  import type {UiLayout} from './layout';
  import type {UiChange, UiNodePayload, UiPayload} from './types';

  const props = defineProps<{
    node: UiNodePayload<{
      action: string;
      method: 'get' | 'post' | 'put' | 'patch' | 'delete';
      params?: Record<string, unknown>;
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

  function submit(): void {
    const {action, method, params, confirm} = props.node.props;

    if (processing.value || (confirm && !window.confirm(confirm))) {
      return;
    }

    router.visit(action, {
      method,
      data: (params ?? {}) as Record<string, never>,
      preserveScroll: true,
      onStart: () => {
        processing.value = true;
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
    :errors="errors"
    :touched-paths="touchedPaths"
    :scope="scope"
    :refreshable="refreshable"
    @change="emit('change', $event)"
  />
</template>
