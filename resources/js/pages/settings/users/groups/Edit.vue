<script setup lang="ts">
  import type {UrlMethodPair} from '@inertiajs/core';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import {t} from '@craftcms/ui/utilities/translate';
  import {router} from '@inertiajs/vue3';
  import {computed} from 'vue';
  import type {FormAction} from '@/common/types';
  import UiPage from '@/pages/Ui.vue';
  import type {UiPayload} from '@/modules/ui/types';

  const props = defineProps<{
    ui: UiPayload;
    submit: UrlMethodPair;
    elevatedFields?: string[] | '*';
    deleteAction?: {
      confirm: string;
      label: string;
      url: string;
    };
  }>();

  const formActions = computed<FormAction[]>(() => {
    const deleteAction = props.deleteAction;

    if (!deleteAction) {
      return [];
    }

    return [
      {
        variant: 'danger',
        label: deleteAction.label,
        onClick: async () => {
          if (
            await confirmInDialog({
              label: deleteAction.label,
              message: deleteAction.confirm,
              confirmLabel: t('Delete'),
            })
          ) {
            router.delete(deleteAction.url);
          }
        },
      },
    ];
  });
</script>

<template>
  <UiPage
    :ui="ui"
    :submit="submit"
    :elevated-fields="elevatedFields"
    :form-actions="formActions"
  />
</template>
