<script setup lang="ts">
  /**
   * The fields of an export column's nested elements, or the settings it sets
   * for each field layout it's in, as a slideout panel.
   *
   * Opened with `openSlideoutWith()`. See `nested-columns-slideout.ts` for why.
   */
  import {useTemplateRef} from 'vue';
  import {useForm} from '@inertiajs/vue3';
  import {actionClient, t} from '@craftcms/ui';
  import CpContainer from '@/common/components/CpContainer.vue';
  import {useAppLayout} from '@/common/composables/useAppLayout';
  import {useSlideout} from '@/common/slideouts';
  import UiRenderer from '@/modules/ui/UiRenderer.vue';
  import {canonical} from '@/modules/ui/runtime';
  import type {UiPayload, UiValues} from '@/modules/ui/types';
  import {takeNestedColumnsContext} from './nested-columns-slideout';

  const props = defineProps<{
    contextId: string;
    title: string;
  }>();
  const context = takeNestedColumnsContext(props.contextId);

  const slideout = useSlideout();
  const payload = context.payload;
  const renderer = useTemplateRef<{currentValues(): UiValues}>('renderer');

  /** Backs the Apply button, and the unsaved-changes prompt. */
  const form = useForm({values: canonical(context.payload.values)});

  useAppLayout(() => ({
    title: props.title,
    form,
    submitButtonLabel: t('Apply'),
    // fields that can only be looked at have nothing to apply
    saveDisabled: !context.editable,
    defaultFormActions: [],
    onSave: apply,
  }));

  function onChange(): void {
    form.values = canonical(renderer.value?.currentValues() ?? {});
  }

  async function refresh(values: UiValues): Promise<UiPayload> {
    const {data} = await actionClient.post<{ui: UiPayload}>(context.url, {
      ...context.request,
      values,
    });

    return data.ui;
  }

  async function apply(): Promise<void> {
    const {data} = await actionClient.post<Record<string, UiValues>>(
      context.url,
      {
        ...context.request,
        values: renderer.value?.currentValues() ?? {},
        apply: true,
      }
    );

    context.apply(data[context.result ?? 'nested'] ?? {});
    form.defaults();

    // Before close(): closing drops the panel from the store, and its handler
    // with it.
    slideout?.saved();
    slideout?.close({force: true});
  }
</script>

<template>
  <CpContainer>
    <div class="py-lg">
      <UiRenderer
        ref="renderer"
        :payload="payload"
        :refresh="payload.refreshable ? refresh : undefined"
        @change="onChange"
      />
    </div>
  </CpContainer>
</template>
