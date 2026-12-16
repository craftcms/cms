<script setup lang="ts">
  /**
   * A card summarizing one item in a list of settings, such as a notification
   * or a system message: its title, an optional badge beside it, and a line
   * about it in a filled header with the item's actions, then a short summary
   * below.
   */
  withDefaults(
    defineProps<{
      /** The heading's id, so controls in the actions can be labelled by it. */
      headingId?: string;
      headingLevel?: number;
    }>(),
    {headingId: undefined, headingLevel: 2}
  );

  defineSlots<{
    title: () => any;
    /** Sits beside the title, outside the heading, so it doesn't change the names of controls labelled by it. */
    badge?: () => any;
    subtitle?: () => any;
    actions?: () => any;
    default?: () => any;
  }>();
</script>

<template>
  <craft-card class="summary-card">
    <div slot="label" class="summary-card__label">
      <div class="flex flex-wrap items-center gap-sm">
        <component
          :is="`h${headingLevel}`"
          :id="headingId"
          class="summary-card__title"
        >
          <slot name="title" />
        </component>
        <slot name="badge" />
      </div>
      <div v-if="$slots.subtitle" class="summary-card__subtitle">
        <slot name="subtitle" />
      </div>
    </div>
    <div slot="actions" class="flex items-center gap-sm">
      <slot name="actions" />
    </div>
    <slot />
  </craft-card>
</template>

<style scoped>
  .summary-card {
    --c-card-padding-block: calc(var(--c-spacing-md) * 1.5);
    --c-card-padding-inline: var(--c-spacing-lg);
  }

  .summary-card::part(header) {
    align-items: flex-start;
    background-color: var(--c-surface-sunken);
    padding-block: var(--c-spacing-md);
  }

  .summary-card__label {
    display: grid;
    gap: var(--c-spacing-xs);
    min-width: 0;
  }

  .summary-card__title {
    margin: 0;
    font-size: var(--c-text-md);
    font-weight: 600;
  }

  .summary-card__subtitle {
    color: var(--c-text-quiet);
    font-size: var(--c-text-sm);
  }
</style>
