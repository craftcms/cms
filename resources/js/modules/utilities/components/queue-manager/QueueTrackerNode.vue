<script setup lang="ts">
  import {router} from '@inertiajs/vue3';
  import {inject, onMounted, onUnmounted} from 'vue';
  import {Queue} from '@/common/types/keys';
  import type {UiNodePayload} from '@/modules/ui/types';

  defineOptions({inheritAttrs: false});

  const props = defineProps<{
    node: UiNodePayload<{hasReservedJobs: boolean; hasWaitingJobs: boolean}>;
  }>();

  const queue = inject(Queue);

  /** Brings the screen up to date, including the job page's title and toolbar. */
  function reload(): void {
    router.reload({only: ['ui', 'title', 'crumbs', 'toolbarHtml']});
  }

  onMounted(async () => {
    queue?.addEventListener('job-update', reload);

    if (props.node.props.hasReservedJobs) {
      queue?.startTracking(true);
    } else if (props.node.props.hasWaitingJobs) {
      await queue?.runQueue();
    }
  });

  onUnmounted(() => queue?.removeEventListener('job-update', reload));
</script>

<template>
  <span hidden :data-ui-node="node.uid"></span>
</template>
