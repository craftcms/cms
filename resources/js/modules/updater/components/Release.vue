<script setup lang="ts">
  import {Disclosure, DisclosureButton, DisclosurePanel} from '@headlessui/vue';
  import {computed} from 'vue';
  import CraftDate from '@/common/components/Date.vue';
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
</script>

<template>
  <Disclosure :default-open="shouldAutoExpand" v-slot="{open}">
    <div class="release" :class="{'release--critical': isCritical}">
      <div class="release-header">
        <!-- Clickable header when notes exist -->
        <DisclosureButton v-if="hasNotes" class="release-trigger">
          <craft-icon
            :name="open ? 'chevron-down' : 'chevron-right'"
          ></craft-icon>
          <div class="release-info">
            <strong class="release-version">{{ version }}</strong>
            <CraftDate
              v-if="date"
              class="release-date"
              :value="date"
              :options="{dateStyle: 'medium'}"
            />
          </div>
        </DisclosureButton>

        <!-- Static header when no notes -->
        <div v-else class="release-header-static">
          <div class="release-info">
            <strong class="release-version">{{ version }}</strong>
            <CraftDate
              v-if="date"
              class="release-date"
              :value="date"
              :options="{dateStyle: 'medium'}"
            />
          </div>
        </div>

        <div
          v-if="critical || securityAdvisories?.length"
          class="release-security"
        >
          <SecurityAdvisoriesBadge
            :version="version"
            :critical="isCritical"
            :advisories="securityAdvisories"
          />
        </div>
      </div>

      <!-- Release notes panel -->
      <DisclosurePanel
        v-if="hasNotes"
        class="release-notes prose"
        v-html="transformedNotes"
      ></DisclosurePanel>
    </div>
  </Disclosure>
</template>

<style scoped lang="scss">
  .release {
    --_border-color: var(--c-color-neutral-border-quiet);
    --_bg-color: var(--c-color-neutral-fill-quiet);

    background-color: var(--_bg-color);
    border: 1px solid var(--_border-color);
    color: var(--c-color-neutral-on-quiet);
    border-radius: var(--c-radius-md);
    overflow: hidden;
  }

  .release--critical {
    --_border-color: var(--c-color-danger-border-quiet);
    --_bg-color: var(--c-color-danger-fill-quiet);
  }

  .release-header {
    display: flex;
    align-items: center;

    &:has(.release-trigger:hover) {
      background-color: var(--c-color-neutral-fill-normal);
    }
  }

  .release-trigger,
  .release-header-static {
    display: grid;
    grid-template-columns: 1.5rem 1fr;
    align-items: center;
    flex: 1;
    min-width: 0;
    text-align: start;
    background-color: transparent;
    padding-inline: var(--c-spacing-md) var(--c-spacing-lg);
    padding-block: var(--c-spacing-md);
    border: none;
    cursor: pointer;
  }

  .release-header-static {
    grid-template-columns: 1fr;
    cursor: default;
  }

  .release-security {
    padding-inline-end: var(--c-spacing-md);
  }

  .release-info {
    display: flex;
    gap: var(--c-spacing-sm);
    align-items: baseline;
  }

  .release-version {
    font-size: 1.1em;
  }

  .release-date {
    color: var(--c-text-quiet);
    font-size: 0.875em;
  }

  .release-notes {
    padding: var(--c-spacing-md);
    border-block-start: 1px solid var(--_border-color);
    background-color: var(--c-surface-overlay);
  }

  .release-notes:deep(blockquote) {
    margin-inline-start: 1.5em;
    margin-block: 1em;
  }
</style>
