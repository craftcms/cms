<script setup lang="ts">
  /**
   * The draggable divider for a {@link useResizable} column or box.
   *
   * Renders the WAI-ARIA window splitter: a focusable `separator` reporting the
   * size through `aria-valuenow`/`valuemin`/`valuemax`, driven by arrow keys
   * along its axis (Shift for a bigger step), Home/End for the bounds, and
   * Enter to return to the default size — the keyboard counterpart to
   * double-clicking.
   *
   * Positioning is the caller's job, and it needs a positioned ancestor. On an
   * inline edge, the handle stretches the block axis, centered on the inline
   * offset the caller gives it. On a block edge, it stretches the inline axis
   * and sits inside that edge, its grip line along it, so it fits within a box
   * that clips its overflow, such as a popover.
   */
  import type {UseResizableReturn} from '@/common/composables/useResizable';

  const props = defineProps<{
    /** The resizer this handle drives. Must be a stable object. */
    resizer: UseResizableReturn;
    /** Accessible name, e.g. "Resize details sidebar". */
    label: string;
    /** `id` of the element being resized. */
    controls?: string;
  }>();

  // Pulled out so the template gets automatic ref unwrapping.
  const {
    isResizing,
    edge,
    axis,
    valueNow,
    minSize,
    maxSize,
    setHandle,
    onKeydown,
    reset,
  } = props.resizer;
</script>

<template>
  <div
    :ref="(el) => setHandle(el as HTMLElement | null)"
    class="resize-handle"
    :class="[`resize-handle--${edge}`, {'resize-handle--active': isResizing}]"
    role="separator"
    tabindex="0"
    :aria-orientation="axis === 'block' ? 'horizontal' : 'vertical'"
    :aria-label="label"
    :aria-controls="controls"
    :aria-valuenow="valueNow"
    :aria-valuemin="minSize"
    :aria-valuemax="maxSize"
    @keydown="onKeydown"
    @dblclick="reset"
  >
    <span class="resize-handle__grip" aria-hidden="true"></span>
  </div>
</template>

<style scoped lang="css">
  .resize-handle {
    position: absolute;
    z-index: 10;
    inset-block: 0;
    inline-size: calc(12rem / 16);
    /* Set --resize-handle-display: none from the caller to drop the handle in
       layouts that have no track to resize, without a specificity fight
       between this scoped style and the caller's. */
    display: var(--resize-handle-display, flex);
    align-items: stretch;
    justify-content: center;
    cursor: col-resize;
    /* Let the pointer, not the browser's scroll gesture, drive touch drags. */
    touch-action: none;
    border-radius: var(--c-radius-sm);
    transform: translateX(-50%);
  }

  .resize-handle--block-start,
  .resize-handle--block-end {
    inset-block: auto;
    inset-inline: 0;
    inline-size: auto;
    block-size: calc(8rem / 16);
    flex-direction: column;
    cursor: row-resize;
    transform: none;
  }

  .resize-handle--block-start {
    inset-block-start: 0;
    justify-content: flex-start;
  }

  .resize-handle--block-end {
    inset-block-end: 0;
    justify-content: flex-end;
  }

  .resize-handle:focus-visible {
    outline: 2px solid var(--c-color-accent-border-loud);
    outline-offset: -2px;
  }

  .resize-handle__grip {
    inline-size: 2px;
    border-radius: 1px;
    background-color: transparent;
    transition: background-color 100ms ease-in-out;
  }

  .resize-handle:hover .resize-handle__grip,
  .resize-handle:focus-visible .resize-handle__grip {
    background-color: var(--c-color-accent-border-normal);
  }

  .resize-handle--block-start .resize-handle__grip,
  .resize-handle--block-end .resize-handle__grip {
    inline-size: auto;
    block-size: 2px;
  }

  .resize-handle--active .resize-handle__grip {
    background-color: var(--c-color-accent-border-loud);
  }

  @media (prefers-reduced-motion: reduce) {
    .resize-handle__grip {
      transition: none;
    }
  }
</style>
