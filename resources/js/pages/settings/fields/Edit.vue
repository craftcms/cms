<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import type {UrlMethodPair} from '@inertiajs/core';
  import {computed, ref} from 'vue';
  import MetadataDetails from '@/common/components/MetadataDetails.vue';
  import type {FormAction, FormSaveOptions} from '@/common/types';
  import {pathsMatch} from '@/modules/ui/runtime';
  import type {UiChange, UiPayload, UiValue} from '@/modules/ui/types';
  import UiPage from '@/pages/Ui.vue';

  const props = defineProps<{
    ui: UiPayload;
    submit: UrlMethodPair;
    refreshUrl: string | null;
    supportedTranslationMethods: Record<string, string[]>;
    /** Field types whose new fields contain sensitive data by default. */
    sensitiveFieldTypes?: string[];
    /** The “Export Method” values each field type offers. */
    supportedExportMasks?: Record<string, string[]>;
    formActions?: FormAction[];
    /** The field's ID and usages, from `CpScreenResponse::metaSidebarHtml()`. */
    details?: string | null;
  }>();

  const uiPage = ref<{
    save(options?: FormSaveOptions): void;
    setValue(path: string[], value: UiValue, kind?: UiChange['kind']): void;
  }>();
  const formActions = computed<FormAction[]>(() => [
    {
      label: t('Save and add another'),
      onClick: () =>
        uiPage.value?.save({data: {addAnother: 1}, preserveState: false}),
    },
    ...(props.formActions ?? []),
  ]);

  function onChange(change: UiChange, values: UiPayload['values']): void {
    if (!pathsMatch(change.path, ['type'])) {
      return;
    }

    const supported =
      props.supportedTranslationMethods[String(values.type)] ?? [];

    if (!supported.includes(String(values.translationMethod))) {
      uiPage.value?.setValue(
        ['translationMethod'],
        supported[0] ?? 'none',
        change.kind
      );
    }

    // Refreshing keeps the value the client holds, so a mask the new type
    // doesn't offer, such as Hash after switching to Number, is reset here.
    const exportMasks = props.supportedExportMasks?.[String(values.type)];

    if (exportMasks && !exportMasks.includes(String(values.exportMask))) {
      uiPage.value?.setValue(
        ['exportMask'],
        exportMasks[0] ?? 'remove',
        change.kind
      );
    }

    // A new field takes its type's default, so choosing Email turns this on.
    if (!values.fieldId) {
      uiPage.value?.setValue(
        ['sensitive'],
        (props.sensitiveFieldTypes ?? []).includes(String(values.type)),
        change.kind
      );
    }
  }
</script>

<template>
  <MetadataDetails :html="details" />

  <UiPage
    ref="uiPage"
    :ui="ui"
    :submit="submit"
    :form-actions="formActions"
    :refresh-url="refreshUrl ?? undefined"
    @change="onChange"
  />
</template>
