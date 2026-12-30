<script setup lang="ts">
  import {computed} from 'vue';
  import {type JobInfo, JobStatus} from '@/modules/queue/types';
  import RetryJobButton from './RetryJobButton.vue';
  import ReleaseJobButton from './ReleaseJobButton.vue';

  const props = defineProps<{job: JobInfo}>();

  const isRetryable = computed(
    () =>
      props.job.status.value === JobStatus.Reserved ||
      props.job.status.value === JobStatus.Failed
  );
</script>

<template>
  <RetryJobButton v-if="isRetryable" :job="job" size="default" />
  <ReleaseJobButton
    v-if="job.status.value !== JobStatus.Done"
    :job="job"
    size="default"
  />
</template>
