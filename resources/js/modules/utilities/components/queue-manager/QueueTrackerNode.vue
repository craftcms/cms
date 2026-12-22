<script setup lang="ts">
  import {router} from '@inertiajs/vue3';
  import {inject, onMounted, onUnmounted, watch} from 'vue';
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
  let slideoutReloading = false;
  let slideoutReloadQueued = false;

  function reload(): void {
    if (slideout) {
      // Updates can come faster than the panel reloads, and each reload
      // supersedes the last, so they share one reload and one after it.
      if (slideoutReloading) {
        slideoutReloadQueued = true;

        return;
      }

      slideoutReloading = true;
      // A failed reload leaves the panel as it was, for the next update to retry.
      void slideout
        .reload({preserveState: true})
        .catch(() => {})
        .finally(() => {
          slideoutReloading = false;

          if (slideoutReloadQueued) {
            slideoutReloadQueued = false;
            reload();
          }
        });

      return;
    }

    router.reload({only: ['ui', 'title', 'crumbs', 'toolbarHtml']});
  }

  onMounted(() => queue?.addEventListener('job-update', reload));

  /**
   * The tracker stays mounted when only the UI reloads, such as after
   * “Retry all”, so it starts tracking whenever jobs become active.
   */
  watch(
    [
      () => props.node.props.hasReservedJobs,
      () => props.node.props.hasWaitingJobs,
    ],
    async ([hasReservedJobs, hasWaitingJobs]) => {
      if (hasReservedJobs) {
        queue?.startTracking(true);
      } else if (hasWaitingJobs) {
        await queue?.runQueue();
      }
    },
    {immediate: true}
  );

  onUnmounted(() => queue?.removeEventListener('job-update', reload));
</script>

<template>
  <span hidden :data-ui-node="node.uid"></span>
</template>
