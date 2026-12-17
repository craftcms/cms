<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {confirmInDialog} from '@craftcms/ui/utilities/confirm-dialog';
  import {type JobInfo} from '@/modules/queue/types';
  import {useForm} from '@inertiajs/vue3';
  import {useMessages} from '@/modules/messages/useMessages';
  import {cancel} from '@actions/QueueController';

  const props = defineProps<{
    job: JobInfo;
  }>();

  const emit = defineEmits<{
    /** The job was released or retried. */
    done: [];
  }>();

  const messages = useMessages();
  const form = useForm({});

  async function releaseJob() {
    if (
      !(await confirmInDialog({
        label: t('Release job'),
        message: t(
          'Are you sure you want to release the job “{description}”?',
          {
            description: props.job.description,
          }
        ),
        confirmLabel: t('Release'),
      }))
    ) {
      return;
    }

    form.submit(cancel({id: props.job.uid}), {
      only: ['contentHtml'],
      preserveScroll: true,
      onSuccess: () => {
        messages.success(t('Job released.'));
        emit('done');
      },
      onError: () => {
        messages.error(t('Failed to release job.'));
      },
    });
  }
</script>

<template>
  <craft-button
    type="button"
    @click="releaseJob"
    size="small"
    .loading="form.processing"
    v-bind="$attrs"
  >
    <craft-icon name="xmark" slot="prefix"></craft-icon>
    {{ t('Release') }}
  </craft-button>
</template>

<style scoped lang="scss"></style>
