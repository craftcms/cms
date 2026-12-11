<script setup lang="ts">
  /**
   * A widget's settings, as a slideout panel.
   *
   * Only the chrome: the dashboard teleports the settings into it.
   */
  import {useForm} from '@inertiajs/vue3';
  import {onBeforeUnmount, onMounted, useTemplateRef, watch} from 'vue';
  import CpContainer from '@/common/components/CpContainer.vue';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import {takeWidgetSettingsContext} from './widgetSettingsSlideout';

  const props = defineProps<{
    contextId: string;
  }>();
  const context = takeWidgetSettingsContext(props.contextId);

  const target = useTemplateRef<HTMLElement>('target');

  /** Backs the Save button, and the unsaved-changes prompt. */
  const form = useForm({settings: context.settings()});
  watch(context.settings, (settings) => (form.settings = settings));

  useAppLayout(() => ({
    title: context.title(),
    form,
    defaultFormActions: [],
    onSave: context.save,
  }));

  onMounted(() => context.mount(target.value));
  onBeforeUnmount(() => context.mount(null));
</script>

<template>
  <CpContainer class="py-lg">
    <div ref="target"></div>
  </CpContainer>
</template>
