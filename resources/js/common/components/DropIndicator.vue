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
      'cp-drop-line',
      edge === 'top' || edge === 'bottom'
        ? 'cp-drop-line--horizontal'
        : 'cp-drop-line--vertical',
      'drop-indicator',
      `drop-indicator--${edge}`,
      {'drop-indicator--contained': contained},
    ]"
    :style="inset ? {'--_inset': inset} : undefined"
  />
</template>

<style scoped>
  /* The line's look is `cp-drop-line`'s. Its ring sticks out half its width
     before the item, and is centered on the gap. */
  .drop-indicator {
    --_terminal: var(--c-drop-line-terminal-size);
    --_offset: calc(var(--cp-drop-gap, 0px) / -2 - var(--_terminal) / 2);
  }

  .drop-indicator--top,
  .drop-indicator--bottom {
    inset-inline-start: calc(var(--_inset, 0px) - var(--_terminal) / 2);
    width: 2000px;
  }

  .drop-indicator--left,
  .drop-indicator--right {
    inset-block: calc(var(--_terminal) / -2) 0;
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
</style>
