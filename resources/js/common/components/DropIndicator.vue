<script setup lang="ts">
  /**
   * The line showing where a dragged item will land: centered in the gap on
   * the given edge of the item it's drawn in. Set `--cp-drop-gap` on the list
   * to the space between its items, so the line sits in the middle of it.
   */
  import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';

  defineProps<{
    edge?: Edge | null;
    /**
     * Spans the item it's drawn in. Otherwise it overflows to span a table
     * row from the one cell it's drawn in.
     */
    contained?: boolean;
    /**
     * How far the line starts from the item's start edge, such as the level
     * a dragged tree item would land at.
     */
    inset?: string;
  }>();
</script>

<template>
  <div
    v-if="edge"
    :class="[
      'drop-indicator',
      `drop-indicator--${edge}`,
      {'drop-indicator--contained': contained},
    ]"
    :style="inset ? {'--_inset': inset} : undefined"
  />
</template>

<style scoped>
  .drop-indicator {
    --_offset: calc(var(--cp-drop-gap, 0px) / -2 - var(--c-drop-line-size) / 2);
    position: absolute;
    border: 0 solid var(--c-drop-line-color);
    pointer-events: none;
    z-index: 10;
  }

  .drop-indicator--top,
  .drop-indicator--bottom {
    inset-inline-start: var(--_inset, 0);
    width: 2000px;
    border-block-start-width: var(--c-drop-line-size);
  }

  .drop-indicator--left,
  .drop-indicator--right {
    inset-block: 0;
    border-inline-start-width: var(--c-drop-line-size);
  }

  :is(.drop-indicator--top, .drop-indicator--bottom).drop-indicator--contained {
    width: auto;
    inset-inline-end: 0;
  }

  .drop-indicator--top {
    inset-block-start: var(--_offset);
  }

  .drop-indicator--bottom {
    inset-block-end: var(--_offset);
  }

  .drop-indicator--left:dir(ltr),
  .drop-indicator--right:dir(rtl) {
    inset-inline-start: var(--_offset);
  }

  .drop-indicator--right:dir(ltr),
  .drop-indicator--left:dir(rtl) {
    inset-inline-end: var(--_offset);
  }

  /* Forced colors would paint the line in the page color, so draw it in Highlight. */
  @media (forced-colors: active) {
    .drop-indicator {
      border-color: Highlight;
    }
  }
</style>
