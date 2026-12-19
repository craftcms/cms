<script setup lang="ts">
  /**
   * When an event happened: its time, with the full date as a tooltip. Either
   * can be in another language than the control panel's, so each is marked
   * with its own.
   */
  import {interfaceLanguage} from '@craftcms/ui';
  import type {ActivityEvent} from '@/modules/activity/composables/useActivityTimeline';

  defineProps<{
    event: Pick<ActivityEvent, 'occurredAt' | 'formattedOccurredAt'>;
  }>();
</script>

<template>
  <time
    :datetime="event.occurredAt"
    :title="event.formattedOccurredAt.full"
    :lang="event.formattedOccurredAt.fullLang ?? undefined"
  >
    <span :lang="event.formattedOccurredAt.timeLang ?? interfaceLanguage()">{{
      event.formattedOccurredAt.time
    }}</span>
  </time>
</template>
