<script setup lang="ts">
  import ActivityTimeline from '@/modules/activity/components/ActivityTimeline.vue';

  defineProps<{
    activityTimelineUrl: string;
    elementType: string;
    elementId: number;
    siteId: number | null;
  }>();
</script>

<template>
  <ActivityTimeline
    active
    :url="activityTimelineUrl"
    :element-type="elementType"
    :element-id="elementId"
    :site-id="siteId"
    :day-heading-level="2"
  />
</template>
