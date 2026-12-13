<script setup lang="ts">
  import {t} from '@craftcms/ui/utilities/translate';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import {useMessages} from '@/modules/messages/useMessages';
  import {useForm} from '@inertiajs/vue3';
  import {
    cancelAll,
    retryAll as retryAllAction,
  } from '@actions/QueueController';

  withDefaults(defineProps<{hasJobs?: boolean}>(), {hasJobs: false});

  const messages = useMessages();
  const retryAllForm = useForm({});
  const releaseAllForm = useForm({});

  function retryAll() {
    retryAllForm.submit(retryAllAction(), {
      only: ['contentHtml'],
      preserveScroll: true,
      onSuccess: () => {
        messages.success(t('Retrying all failed jobs.'));
      },
      onError: () => {
        messages.error(t('Failed to retry all jobs.'));
      },
    });
  }

  async function releaseAll() {
    if (
      !(await confirmInDialog({
        label: t('Release all jobs'),
        message: t('Are you sure you want to release all jobs in the queue?'),
        confirmLabel: t('Release'),
      }))
    ) {
      return;
    }

    releaseAllForm.submit(cancelAll(), {
      only: ['contentHtml'],
      preserveScroll: true,
      onSuccess: () => {
        messages.success(t('All jobs released.'));
      },
      onError: () => {
        messages.error(t('Failed to release all jobs.'));
      },
    });
  }
</script>

<template>
  <template v-if="hasJobs">
    <craft-button
      type="button"
      @click="retryAll"
      .loading="retryAllForm.processing"
    >
      <craft-icon name="arrows-rotate" slot="prefix"></craft-icon>
      {{ t('Retry all failed jobs') }}
    </craft-button>
    <craft-button
      type="button"
      @click="releaseAll"
      .loading="releaseAllForm.processing"
    >
      <craft-icon name="xmark" slot="prefix"></craft-icon>
      {{ t('Release all jobs') }}
    </craft-button>
  </template>
</template>

<style scoped lang="scss"></style>
