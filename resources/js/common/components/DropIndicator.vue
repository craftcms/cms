<script setup lang="ts">
  import type {Edge} from '@atlaskit/pragmatic-drag-and-drop-hitbox/types';

  defineProps<{
    edge?: Edge | null;
    contained?: boolean;
    inline?: boolean;
    visible?: boolean;
  }>();
</script>

<template>
  <div
    v-if="edge || inline"
    :class="{
      'drop-indicator': true,
      'drop-indicator--contained': contained,
      'drop-indicator--top': edge === 'top',
      'drop-indicator--bottom': edge === 'bottom',
      'drop-indicator--left': edge === 'left',
      'drop-indicator--right': edge === 'right',
      'drop-indicator--horizontal': !edge || ['top', 'bottom'].includes(edge),
      'drop-indicator--vertical': edge && ['left', 'right'].includes(edge),
      'drop-indicator--inline': inline,
      'drop-indicator--active': visible,
    }"
  />
</template>

<style scoped lang="scss">
  .drop-indicator {
    position: absolute;
    inset-inline-start: 0;
    width: 2000px; // Large enough to span any table
    height: calc(2rem / 16);
    background-color: var(--c-color-accent-fill-loud, #2563eb);
    pointer-events: none;
    z-index: 10;
  }

  .drop-indicator--contained {
    width: 100%;
  }

  .drop-indicator--inline {
    position: relative;
    inset-block: auto;
    background-color: transparent;
  }

  .drop-indicator--active {
    background-color: var(--c-color-accent-fill-loud, #2563eb);
  }

  /* Forced colors turns a background into the page's own color, which would
     leave the line white on white, showing only where it cuts through a
     border. Draw it in the system's highlight color instead. */
  @media (forced-colors: active) {
    .drop-indicator {
      forced-color-adjust: none;
      background-color: Highlight;
    }

    .drop-indicator--inline {
      background-color: transparent;
    }

    .drop-indicator--active {
      background-color: Highlight;
    }
  }

  .drop-indicator--top {
    inset-block-start: -1px; // Account for border-collapse in tables

    &.drop-indicator--contained {
      inset-block-start: 0;
    }
  }

  .drop-indicator--bottom {
    inset-block-end: -1px; // Account for border-collapse in tables

    &.drop-indicator--contained {
      inset-block-end: 0;
    }
  }
</style>
