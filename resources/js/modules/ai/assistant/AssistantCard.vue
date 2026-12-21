<script setup lang="ts">
  /**
   * A card in the AI assistant’s chat, such as a proposed change or an approval
   * request, which the user opens and collapses from its heading. Whether it’s
   * open is the parent’s, so each kind of card decides how it starts.
   *
   * `badge` and `actions` go in the card’s header, and the default slot is its
   * body.
   */
  defineProps<{
    label: string;
    /**
     * The label's id, which the parent's buttons can be labelled by. The
     * card's is the same, ending in `-toggle`; focusing it focuses the toggle.
     */
    headingId: string;
  }>();

  const expanded = defineModel<boolean>('expanded', {required: true});
</script>

<template>
  <article :aria-labelledby="headingId">
    <craft-card
      :id="`${headingId}-toggle`"
      padding="md"
      collapsible
      :heading-level="3"
      :collapsed="!expanded"
      @craft-show="expanded = true"
      @craft-hide="expanded = false"
    >
      <span :id="headingId" slot="label" class="assistant-card__label">{{
        label
      }}</span>
      <span v-if="$slots.badge" slot="badge" class="contents">
        <slot name="badge"></slot>
      </span>
      <span v-if="$slots.actions" slot="actions" class="contents">
        <slot name="actions"></slot>
      </span>
      <div class="assistant-card__body">
        <slot></slot>
      </div>
    </craft-card>
  </article>
</template>

<style scoped>
  .assistant-card__label {
    font-size: var(--c-text-sm);
    font-weight: 600;
    overflow-wrap: anywhere;
  }

  .assistant-card__body {
    display: flex;
    flex-direction: column;
    gap: var(--c-spacing-sm);
  }
</style>
