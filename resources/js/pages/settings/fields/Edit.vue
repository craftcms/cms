<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import type {UrlMethodPair} from '@inertiajs/core';
  import {computed, ref} from 'vue';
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
    supportsOptionGroups: Record<string, boolean>;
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

  const optionsPath = ['settings', 'options'];
  let hiddenOptions: UiValue[] | undefined;
  let headings: UiValue[] = [];

  function clearDraft(): void {
    hiddenOptions = undefined;
    headings = [];
  }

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

    const rows = valueAt(values, optionsPath) ?? hiddenOptions;
    if (!Array.isArray(rows) || !rows.every(isRecord)) {
      return;
    }

    const supportsGroups = props.supportsOptionGroups[type];
    if (supportsGroups === undefined) {
      hiddenOptions = rows;
      return;
    }
    hiddenOptions = undefined;

    if (!supportsGroups) {
      if (headings.length) return;

      const options: UiValue[] = [];
      for (const row of rows) {
        if (row.isOptgroup) {
          headings.push(row);
        } else {
          options.push({...row, _draftOptgroup: headings.length});
        }
      }
      if (headings.length) {
        uiPage.value?.setValue(optionsPath, options, change.kind);
      }
    } else if (headings.length) {
      // Only surviving options count toward the original group sizes.
      const groupSizes = Array<number>(headings.length + 1).fill(0);
      for (const row of rows) {
        if (typeof row._draftOptgroup === 'number') {
          groupSizes[row._draftOptgroup]!++;
        }
      }

      const grouped: UiValue[] = [];
      let group = 0;
      for (const {_draftOptgroup, ...option} of rows) {
        while (group < headings.length && groupSizes[group] === 0) {
          grouped.push(headings[group++]);
        }
        grouped.push(option);
        if (typeof _draftOptgroup === 'number') {
          groupSizes[group]!--;
        }
      }
      grouped.push(...headings.slice(group));
      headings = [];
      uiPage.value?.setValue(optionsPath, grouped, change.kind);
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
    @saved="clearDraft"
  />
</template>
