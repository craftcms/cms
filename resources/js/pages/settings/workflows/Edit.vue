<script setup lang="ts">
  import {router} from '@inertiajs/vue3';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import {t} from '@craftcms/ui/utilities/translate';
  import type {FormAction} from '@/common/types';
  import type {UiPayload, UiValue} from '@/modules/ui/types';
  import WorkflowStagesInput from '@/modules/workflows/components/WorkflowStagesInput.vue';
  import UiPage from '@/pages/Ui.vue';

  type WorkflowStage = CraftCms.Cms.Workflow.Data.WorkflowStageData;
  type StageType =
    CraftCms.Cms.Http.ViewModels.WorkflowEditViewModel['stageTypes'][number];

  const props = defineProps<{
    ui: CraftCms.Cms.Ui.UiPayload;
    stageTypes: StageType[];
    submit: {
      method: 'patch' | 'post';
      url: string;
    };
    deleteAction: {
      confirm: string;
      label: string;
      url: string;
    } | null;
  }>();
  const uiPayload = props.ui as unknown as UiPayload;
  const formActions: FormAction[] = props.deleteAction
    ? [
        {
          label: props.deleteAction.label,
          variant: 'danger',
          onClick: async () => {
            const {confirm, label, url} = props.deleteAction!;
            if (
              await confirmInDialog({
                label,
                message: confirm,
                confirmLabel: t('Delete'),
              })
            ) {
              router.delete(url);
            }
          },
        },
      ]
    : [];

  function stages(value: UiValue): WorkflowStage[] {
    return Array.isArray(value) ? (value as WorkflowStage[]) : [];
  }
</script>

<template>
  <UiPage :ui="uiPayload" :submit="submit" :form-actions="formActions">
    <template #stages="{value, setValue, editable, errors}">
      <WorkflowStagesInput
        :model-value="stages(value)"
        :stage-types="stageTypes"
        :editable="editable"
        :errors="errors"
        @update:model-value="setValue($event, 'discrete')"
      />
    </template>
  </UiPage>
</template>
