<script setup lang="ts">
  import {formatDate} from '@craftcms/ui/utilities/format';
  import '@craftcms/ui/components/card/card';
  import {computed, ref} from 'vue';
  import SecurityAdvisoriesBadge from '@/common/components/SecurityAdvisoriesBadge.vue';
  import type {SecurityAdvisory} from '@/common/types';

  const props = defineProps<{
    version: string;
    date?: string | null;
    critical?: boolean;
    notes?: string | null;
    securityAdvisories?: SecurityAdvisory[];
  }>();

  // Releases that patch a critical advisory are treated as critical releases
  const isCritical = computed(
    () =>
      props.critical ||
      !!props.securityAdvisories?.some(
        (advisory) => advisory.severity === 'critical'
      )
  );

  // Determine if release should auto-expand
  const shouldAutoExpand = computed(() => {
    if (isCritical.value) {
      return true;
    }
    if (props.notes && props.notes.includes('<blockquote')) {
      return true;
    }
    return false;
  });

  // Transform release notes - adjust heading levels (h3->h4, h4->h5, h5->h6)
  const transformedNotes = computed(() => {
    if (!props.notes) {
      return '';
    }
    return props.notes.replace(
      /(<\/?h)(3|4|5)\b/g,
      (m, pre, num) => `${pre}${parseInt(num) + 1} class="h${num}"`
    );
  });

  // Whether this release has notes to display
  const hasNotes = computed(() => !!props.notes);

  const expanded = ref(shouldAutoExpand.value);
</script>

<template>
  <craft-card
    class="release"
    :data-color="isCritical ? 'red' : undefined"
    :label="version"
    :heading-level="3"
    :collapsible="hasNotes"
    :collapsed="!hasNotes || !expanded"
    @craft-show.self="expanded = true"
    @craft-hide.self="expanded = false"
  >
    <span v-if="date" slot="subtitle">{{
      formatDate(date, {dateStyle: 'medium'})
    }}</span>
    <SecurityAdvisoriesBadge
      v-if="critical || securityAdvisories?.length"
      slot="badge"
      :version="version"
      :critical="isCritical"
      :advisories="securityAdvisories"
    />
    <div
      v-if="hasNotes"
      class="release-notes prose"
      v-html="transformedNotes"
    ></div>
  </craft-card>
</template>

<style scoped>
  /* Only the header carries a critical release's tint. A tinted card maps
     its neutral colors to its own, so the notes map them back. */
  .release[data-color]::part(body) {
    background-color: var(--c-surface-overlay);
  }

  .release[data-color] .release-notes {
    --c-color-neutral-border-quiet: var(--c-color-slate-border-quiet);
    --c-color-neutral-on-quiet: var(--c-color-slate-on-quiet);
    color: var(--c-color-neutral-on-quiet);
  }

  .release-notes:deep(blockquote) {
    margin-inline-start: 1.5em;
    margin-block: 1em;
  }
</style>
