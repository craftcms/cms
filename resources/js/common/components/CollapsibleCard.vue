<script setup lang="ts">
  /**
   * A card the user opens and collapses from its heading. Whether it’s open is
   * the parent’s, so each use decides how it starts.
   *
   * `badge` and `actions` go in the card’s header, and the default slot is its
   * body, which stays in the document while it’s collapsed.
   */
  import {useId} from 'vue';
  import type {CardAppearance} from '@craftcms/ui/components/card/card';

  const {
    headingLevel = 3,
    size = 'medium',
    appearance = 'default',
  } = defineProps<{
    label: string;
    /**
     * The heading’s id, which the parent’s buttons can be labelled by. The
     * toggle’s is the same, ending in `-toggle`, for the parent to focus it.
     */
    headingId: string;
    headingLevel?: 2 | 3 | 4 | 5 | 6;
    /** `small` has less padding, for narrow places. */
    size?: 'small' | 'medium';
    /** The card’s visual style. */
    appearance?: CardAppearance;
    /** An icon before the heading. */
    icon?: string;
  }>();

  const expanded = defineModel<boolean>('expanded', {required: true});

  const bodyId = useId();
</script>

<template>
  <section :aria-labelledby="headingId">
    <craft-card
      :padding="size === 'small' ? 'md' : undefined"
      :collapsed="!expanded"
      :appearance="appearance"
    >
      <div slot="label" class="flex items-center gap-md">
        <craft-button
          :id="`${headingId}-toggle`"
          type="button"
          size="small"
          variant="plain"
          :icon="expanded ? 'chevron-down' : 'chevron-right'"
          :aria-controls="bodyId"
          :aria-expanded="expanded"
          :aria-labelledby="headingId"
          @click="expanded = !expanded"
        ></craft-button>
        <craft-icon v-if="icon" :name="icon"></craft-icon>
        <component :is="`h${headingLevel}`" :id="headingId" class="cp-h4">
          {{ label }}
        </component>
      </div>
      <span v-if="$slots.badge" slot="badge" class="contents">
        <slot name="badge"></slot>
      </span>
      <span v-if="$slots.actions" slot="actions" class="contents">
        <slot name="actions"></slot>
      </span>
      <div :id="bodyId" class="collapsible-card__body">
        <slot></slot>
      </div>
    </craft-card>
  </section>
</template>

<style scoped>
  .collapsible-card__body {
    display: flex;
    flex-direction: column;
    gap: var(--c-spacing-sm);
  }
</style>
