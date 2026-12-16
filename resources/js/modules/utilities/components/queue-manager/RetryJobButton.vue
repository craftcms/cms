<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import {type JobInfo, JobStatus} from '@/modules/queue/types';
  import {useForm} from '@inertiajs/vue3';
  import {useMessages} from '@/modules/messages/useMessages';
  import {retry} from '@actions/QueueController';

  const props = defineProps<{
    job: JobInfo;
  }>();

  const emit = defineEmits<{
    /** The job was released or retried. */
    done: [];
  }>();

  const messages = useMessages();
  const form = useForm({});

  async function retryJob() {
    if (
      !(await confirmInDialog({
        label: t('Retry job'),
        message: t(
          'Are you sure you want to restart the job “{description}”? Any progress could be lost.',
          {
            description: props.job.description,
          }
        ),
        confirmLabel: t('Retry'),
        variant: 'primary',
      }))
    ) {
      return;
    }

    form.submit(retry({id: props.job.uid}), {
      only: ['contentHtml'],
      preserveScroll: true,
      onSuccess: () => {
        if (props.job.status.value === JobStatus.Reserved) {
          messages.success(t('Job restarted.'));
        } else {
          messages.success(t('Job retried.'));
        }
        emit('done');
      },
      onError: () => {
        messages.error(t('Failed to retry job.'));
      },
    });
  }
</script>

<template>
  <craft-button
    type="button"
    @click="retryJob"
    size="small"
    .loading="form.processing"
    v-bind="$attrs"
  >
    <craft-icon name="arrows-rotate" slot="prefix"></craft-icon>
    {{ t('Retry') }}
  </craft-button>
</template>

<style scoped lang="scss"></style>
