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

  const page = usePage();
  const optionsPath = ['settings', 'options'];
  let hiddenOptions: UiValue[] | undefined;
  let headings: UiValue[] = [];
  watch(
    () => props.ui,
    () => {
      if (Object.keys(page.props.errors ?? {}).length === 0) {
        hiddenOptions = undefined;
        headings = [];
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

    const original = valueAt(props.ui.values, optionsPath);
    const restoringGroups =
      type === props.ui.values.type &&
      Array.isArray(original) &&
      original.some((row) => isRecord(row) && row.isOptgroup);

    if (!supportsGroups && !restoringGroups) {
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
      // Deletions shrink each group, but reordering options can move them across headings.
      const groupSizes = Array<number>(headings.length + 1).fill(0);
      const options: UiValue[] = [];
      for (const {_draftOptgroup, ...option} of rows) {
        const index =
          typeof _draftOptgroup === 'number' ? _draftOptgroup : headings.length;
        groupSizes[index]!++;
        options.push(option);
      }

      const grouped: UiValue[] = [];
      let offset = 0;
      for (const [index, heading] of headings.entries()) {
        const end = offset + groupSizes[index]!;
        grouped.push(...options.slice(offset, end), heading);
        offset = end;
      }
      grouped.push(...options.slice(offset));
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
  />
</template>
