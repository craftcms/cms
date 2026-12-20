<script setup lang="ts">
  /**
   * Craft CMS Canary's update status, after the version in the global
   * footer's “About Craft CMS” button: a spinner while an update installs,
   * then an arrow in a blue circle until the tab reloads, or a warning if the
   * update failed. The button's view says more.
   *
   * @internal
   */
  import {computed} from 'vue';
  import {
    canaryUpdate,
    describeCanaryUpdate,
  } from '@/modules/canary/auto-update';

  const current = computed(() => canaryUpdate.current);
</script>

<template>
  <span
    v-if="current.status !== 'idle'"
    class="canary-update-status"
    :data-status="current.status"
  >
    <craft-spinner
      v-if="current.status === 'updating'"
      class="canary-update-status__spinner"
    ></craft-spinner>
    <craft-icon
      v-else-if="current.status === 'updated'"
      class="canary-update-status__icon canary-update-status__icon--updated"
      name="circle-arrow-up"
    ></craft-icon>
    <craft-icon
      v-else
      class="canary-update-status__icon canary-update-status__icon--failed"
      name="triangle-exclamation"
    ></craft-icon>
    <!-- Part of the button's name -->
    <span class="sr-only">{{ describeCanaryUpdate(current) }}</span>
  </span>
</template>

<style scoped>
  /* As tall as the footer's badges, such as Dev Mode */
  .canary-update-status {
    --_status-size: 18px;
    display: flex;
    flex: none;
    align-items: center;
    block-size: var(--_status-size);
  }

  .canary-update-status__spinner {
    --size: var(--_status-size);
    display: flex;
  }

  .canary-update-status__icon {
    font-size: var(--_status-size);
  }

  .canary-update-status__icon--updated {
    color: var(--c-color-blue-fill-loud);
  }

  .canary-update-status__icon--failed {
    color: var(--c-color-red-fill-loud);
  }
</style>
