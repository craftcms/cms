<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import type {UrlMethodPair} from '@inertiajs/core';
  import {usePage} from '@inertiajs/vue3';
  import {computed, ref, watch} from 'vue';
  import MetadataDetails from '@/common/components/MetadataDetails.vue';
  import type {FormAction, FormSaveOptions} from '@/common/types';
  import {isRecord, pathsMatch, valueAt} from '@/modules/ui/runtime';
  import type {UiChange, UiPayload, UiValue} from '@/modules/ui/types';
  import UiPage from '@/pages/Ui.vue';

  const props = defineProps<{
    ui: UiPayload;
    submit: UrlMethodPair;
    refreshUrl: string | null;
    supportedTranslationMethods: Record<string, string[]>;
    ungroupedOptionTypes: string[];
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

  const page = usePage();
  const groupHeadings = new Map<number, UiValue>();
  watch(
    () => props.ui,
    () => {
      if (Object.keys(page.props.errors ?? {}).length === 0) {
        groupHeadings.clear();
      }
    }
  );

  function onChange(change: UiChange, values: UiPayload['values']): void {
    if (!pathsMatch(change.path, ['type'])) {
      return;
    }

    const type = String(values.type);
    const supported = props.supportedTranslationMethods[type] ?? [];

    if (!supported.includes(String(values.translationMethod))) {
      uiPage.value?.setValue(
        ['translationMethod'],
        supported[0] ?? 'none',
        change.kind
      );
    }

    const path = ['settings', 'options'];
    const rows = valueAt(values, path);
    if (!Array.isArray(rows)) {
      return;
    }

    if (props.ungroupedOptionTypes.includes(type)) {
      const options = rows.filter((row, index) => {
        if (isRecord(row) && row.isOptgroup) {
          groupHeadings.set(index, row);
          return false;
        }
        return true;
      });
      if (options.length !== rows.length) {
        uiPage.value?.setValue(path, options, change.kind);
      }
    } else if (groupHeadings.size) {
      const grouped = [...rows];
      for (const [index, heading] of groupHeadings) {
        grouped.splice(index, 0, heading);
      }
      groupHeadings.clear();
      uiPage.value?.setValue(path, grouped, change.kind);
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
