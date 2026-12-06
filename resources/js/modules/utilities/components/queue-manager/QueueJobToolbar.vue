<script setup lang="ts">
  import {router} from '@inertiajs/vue3';
  import {computed} from 'vue';
  import {type JobInfo, JobStatus} from '@/modules/queue/types';
  import RetryJobButton from './RetryJobButton.vue';
  import ReleaseJobButton from './ReleaseJobButton.vue';
  import {show} from '@routes/cp/utilities';

  const props = defineProps<{job: JobInfo}>();

  const isRetryable = computed(
    () =>
      props.job.status.value === JobStatus.Reserved ||
      props.job.status.value === JobStatus.Failed
  );

  /** A released job is gone, so its page goes with it. */
  function released(): void {
    router.visit(show.url({id: 'queue-manager'}));
  }
</script>

<template>
  <RetryJobButton v-if="isRetryable" :job="job" size="default" />
  <ReleaseJobButton
    v-if="job.status.value !== JobStatus.Done"
    :job="job"
    size="default"
    @done="released"
  />
</template>
