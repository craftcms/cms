<script setup lang="ts">
  import {router} from '@inertiajs/vue3';
  import {inject, onMounted, onUnmounted} from 'vue';
  import {useSlideout} from '@/common/slideouts/useSlideout';
  import {Queue} from '@/common/types/keys';
  import type {UiNodePayload} from '@/modules/ui/types';

  defineOptions({inheritAttrs: false});

  const props = defineProps<{
    node: UiNodePayload<{hasReservedJobs: boolean; hasWaitingJobs: boolean}>;
  }>();

  const queue = inject(Queue);
  const slideout = useSlideout();

  /**
   * Brings the screen up to date, including the job page's title and toolbar.
   * In a slideout, that's the panel's screen, not the page behind it.
   */
  function reload(): void {
    if (slideout) {
      // A failed reload leaves the panel as it was, for the next update to retry.
      slideout.reload({preserveState: true}).catch(() => {});

      return;
    }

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
