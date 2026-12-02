<script setup lang="ts">
  import ActivityTimeline from '@/modules/activity/components/ActivityTimeline.vue';
  import type {ElementEditPayload} from '@/modules/elements/composables/useElementEditor';

  defineProps<{
    payload: ElementEditPayload;
    active: boolean;
    refreshToken: number;
  }>();
</script>

<template>
  <ActivityTimeline
    :active="active"
    :url="payload.activityTimelineUrl!"
    :element-type="payload.elementType"
    :element-id="payload.canonicalId"
    :site-id="payload.siteId"
    :refresh-token="refreshToken"
    in-panel
  />
</template>
