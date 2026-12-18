<script setup lang="ts">
  /**
   * One open slideout.
   *
   * Provides the slideout shell, so the `AppLayout` the page renders inside
   * resolves to `SlideoutScreen` instead of `PageScreen`, and a scoped props
   * store so `useAppLayout()` configures this panel rather than the base page.
   *
   * The page component is wrapped in `AppLayout` here because
   * `resolveInertiaPage()` returns the bare component — Inertia only attaches
   * the default layout for components it renders itself.
   */
  import {
    computed,
    nextTick,
    onBeforeUnmount,
    onMounted,
    ref,
    useTemplateRef,
    watch,
  } from 'vue';
  import {
    addModalAttributes,
    ESC_KEY,
    releaseFocusWithin,
    trapFocusWithin,
  } from '@craftcms/garnish';
  import {t} from '@craftcms/ui/utilities/translate';
  import {useResizeObserver, useWindowSize} from '@vueuse/core';
  import {
    getActivePreview,
    previewEditorOffset,
  } from '@/modules/elements/live-preview/previews';
  import AppLayout from '@/common/layouts/AppLayout.vue';
  import ResizeHandle from '@/common/components/ResizeHandle.vue';
  import {useResizable} from '@/common/composables/useResizable';
  import {focusDialogStart} from '@/common/utils/dialog-focus';
  import {provideSlideoutScreen} from './screenContext';
  import {
    registerPanel,
    shadeElement,
    uiLayerManager,
    unregisterPanel,
    type StackedPanel,
  } from './panel-stack';
  import {
    closeSlideout,
    notifySlideoutSaved,
    reloadSlideout,
    slideoutLeft,
  } from './store';
  import type {SlideoutInstance} from './types';
  import {slideoutTitleId} from './useSlideout';

  const props = defineProps<{
    instance: SlideoutInstance;
    /** Whether it has closed, and is sliding away before it goes. */
    leaving?: boolean;
  }>();

  const SLIDEOUT_MIN_WIDTH = 400;
  /** Room kept beside a slideout. Mirrored by the panel's stylesheet cap. */
  const SLIDEOUT_MIN_GAP = 80;

  provideSlideoutScreen(() => props.instance, {
    close: (options?: {force?: boolean}) =>
      closeSlideout(props.instance.id, options),
    reload: (options) => reloadSlideout(props.instance.id, options),
    saved: (result) => notifySlideoutSaved(props.instance.id, result),
    get coversPreviewEditor() {
      return previewEditor !== null;
    },
  });

  /**
   * Which edge the panel is anchored to.
   *
   * Mirrors Craft 5: the offset is applied to the side *opposite* the one
   * panels slide in from, so `Craft.slideoutPosition` flips it.
   */
  const positionProp = computed(() =>
    Object.getOwnPropertyDescriptor(window.Craft ?? {}, 'slideoutPosition')
      ?.value === 'start'
      ? 'inset-inline-end'
      : 'inset-inline-start'
  );

  const panelEl = useTemplateRef<HTMLElement>('panel');

  /**
   * The dialog is named by its screen's title (`SlideoutScreen`), once a
   * screen has loaded to supply one.
   */
  const titleId = computed(() => slideoutTitleId(props.instance.containerId));
  const ariaLabelledBy = computed(() =>
    props.instance.component ? titleId.value : undefined
  );

  /**
   * Moves focus from the panel, where it's parked while loading, to the
   * screen's title, or to its first field when the user prefers autofocus.
   */
  function focusScreen(): void {
    const el = panelEl.value;
    if (!el) {
      return;
    }
    focusDialogStart(
      el,
      el.querySelector<HTMLElement>(`[id="${titleId.value}"]`)
    );
  }

  /**
   * Live Preview's editor pane, when this opened during a preview. The panel
   * then covers only that pane, as a sheet sliding up from the bottom, and
   * the shade stops at its edge, leaving the preview visible beside it.
   */
  const activePreview = getActivePreview();
  const previewEditor = activePreview?.editor.value ?? null;
  const previewEditorWidth = ref(previewEditor?.offsetWidth ?? 0);
  const previewEditorStart = ref(
    previewEditor ? previewEditorOffset(previewEditor) : 0
  );

  if (previewEditor) {
    useResizeObserver(previewEditor, () => {
      previewEditorWidth.value = previewEditor.offsetWidth;
      previewEditorStart.value = previewEditorOffset(previewEditor);
    });
  }

  /**
   * Drag-to-resize from the panel's inner edge, as the details column does.
   *
   * The width lands on `--slideout-width`, which the stack offset reads too, so
   * stacked panels keep peeking out correctly. It's shared by every slideout,
   * except one opened with a width of its own, which keeps it to itself.
   */
  const {width: viewportWidth} = useWindowSize();
  const resizer = useResizable({
    target: panelEl,
    edge: () =>
      positionProp.value === 'inset-inline-start'
        ? 'inline-start'
        : 'inline-end',
    minSize: () => Math.min(SLIDEOUT_MIN_WIDTH, slideoutMaxWidth()),
    maxSize: slideoutMaxWidth,
    cssVariable: '--slideout-width',
    storageKey: props.instance.width ? undefined : 'Slideout.width',
  });

  function slideoutMaxWidth(): number {
    // Leave room beside the panel, so the page behind can still be clicked to close it.
    return Math.max(0, viewportWidth.value - SLIDEOUT_MIN_GAP);
  }

  /**
   * Where this panel sits, driven by the shared stack rather than by this
   * component's position in the Vue list — a legacy jQuery slideout can be
   * open at the same time, and only the stack sees both.
   *
   * Starts offscreen so the panel transitions in: {@link registerPanel}
   * forces a reflow before positioning it, so the browser has the `100vw`
   * start value to animate from.
   */
  const offset = ref('100vw');

  /**
   * The stack's view of this panel. Its `position()` mirrors Craft 5's
   * `Slideout.updateStyles()`, where the offset was `45 * ((total - i) /
   * total)vw` for panels 55% wide — `45` being the viewport left over beside
   * one. That's derived from the width here rather than hard-coded, so
   * changing `--slideout-width` keeps the geometry correct.
   *
   * Spreading the stack across the leftover space rather than stepping by a
   * constant means it never runs off the edge however deep it goes; each
   * panel just peeks out a little less.
   *
   * Each step is capped at half the panel's width, though. A panel resized
   * narrow leaves so much space beside it that an even spread would open gaps
   * between the panels, rather than keeping them stacked.
   */
  const stackPanel: StackedPanel = {
    get element() {
      return panelEl.value!;
    },
    position(index: number, total: number) {
      if (previewEditor) {
        // There's no room beside the pane to stagger panels into, so each
        // covers the one before it.
        offset.value = 'var(--slideout-preview-start)';
        return;
      }

      const depth = total - 1 - index;
      const step = `min((100vw - var(--slideout-panel-width)) / ${total}, var(--slideout-panel-width) / 2)`;

      offset.value =
        depth === 0
          ? 'calc(100vw - var(--slideout-panel-width))'
          : `calc(100vw - var(--slideout-panel-width) - ${depth} * ${step})`;
    },
    handleShadeClick() {
      closeSlideout(props.instance.id);
    },
  };

  onMounted(() => {
    // Closed before it was ever shown, so there's nothing to slide away.
    if (props.leaving) {
      released = true;
      slideoutLeft(props.instance.id);
      return;
    }

    if (previewEditor) {
      activePreview!.editorCovers.value++;
    }

    const el = panelEl.value!;

    addModalAttributes(el);
    trapFocusWithin(el);

    // Joining the layer manager rather than listening for Escape on the
    // window is what keeps a Vue panel in the right order against legacy
    // slideouts, modals, and menus: only the topmost layer's shortcuts fire,
    // so one Escape press closes one thing.
    uiLayerManager().addLayer(el);
    uiLayerManager().registerShortcut(ESC_KEY, () => {
      closeSlideout(props.instance.id);
    });

    // Registering hides everything behind this panel from assistive
    // technology, including whatever opened it. Focus has to leave first —
    // browsers refuse `aria-hidden` on a focused element's ancestor — so park
    // it on the panel itself until the screen loads and focus moves inside.
    if (!el.contains(document.activeElement)) {
      el.focus({preventScroll: true});
    }

    // After `addLayer`, which the stack relies on to work out which container
    // to leave visible to assistive technology.
    registerPanel(stackPanel);
    fitShadeToPreviewEditor();

    // A locally-built panel (see `openSlideoutWith`) arrives with its component
    // already set, so the watcher below never fires for it.
    if (props.instance.component) {
      focusScreen();
    }
  });

  function fitShadeToPreviewEditor(): void {
    if (previewEditor) {
      const shade = shadeElement();
      shade.style.insetInlineStart = `${previewEditorStart.value}px`;
      shade.style.width = `${previewEditorWidth.value}px`;
    }
  }

  watch([previewEditorWidth, previewEditorStart], fitShadeToPreviewEditor);

  const panelStyle = computed(() =>
    previewEditor
      ? {
          '--slideout-preview-width': `${previewEditorWidth.value}px`,
          '--slideout-preview-start': `${previewEditorStart.value}px`,
          insetInlineStart: offset.value,
        }
      : {
          ...(props.instance.width
            ? {'--slideout-width': props.instance.width}
            : {}),
          ...resizer.style.value,
          '--slideout-offset': offset.value,
        }
  );

  let released = false;

  /** Takes the panel out of the stack, its layer and its focus trap. */
  function release() {
    if (released) return;
    released = true;

    if (previewEditor) {
      activePreview!.editorCovers.value--;
    }

    const el = panelEl.value!;

    // By element, not the bare pop: with two slideout stacks interleaving,
    // this panel isn't necessarily the topmost layer. Before `unregisterPanel`,
    // which restores the background layers based on what's still open.
    uiLayerManager().removeLayer(el);
    unregisterPanel(stackPanel);
    releaseFocusWithin(el);
  }

  onBeforeUnmount(release);

  // A closed panel goes back the way it came in, then stops being rendered.
  watch(
    () => props.leaving,
    async (leaving) => {
      if (!leaving) return;

      release();
      offset.value = '100vw';
      await nextTick();

      const el = panelEl.value;
      const slides = el?.getAnimations?.().filter((animation) => {
        const effect = animation.effect as KeyframeEffect | null;

        return effect?.target === el && !effect?.pseudoElement;
      });

      await Promise.allSettled(
        (slides ?? []).map((animation) => animation.finished)
      );
      slideoutLeft(props.instance.id);
    }
  );

  // The screen arrives a request after the panel does, so focus can't be
  // placed until there's something in it to focus. After the render, which
  // swaps the spinner for the screen: before it, only the panel is there.
  watch(
    () => props.instance.component,
    async (component) => {
      if (component) {
        await nextTick();
        focusScreen();
      }
    },
    {flush: 'post'}
  );
</script>

<template>
  <!-- `data-slideout-id` is how the store works out which panel something was
    opened from, so it can nest below it rather than replace it.
    `data-focus-scope` keeps a re-rendered menu's focus lookup inside it. -->
  <div
    ref="panel"
    class="slideout-panel"
    :class="{
      'slideout-panel--resizing': resizer.isResizing.value,
      'slideout-panel--leaving': leaving,
      'slideout-panel--in-preview': previewEditor,
      'slideout-panel--start':
        !previewEditor && positionProp === 'inset-inline-end',
    }"
    tabindex="-1"
    :aria-labelledby="ariaLabelledBy"
    :data-slideout-id="instance.id"
    :data-focus-scope="instance.id"
    :style="panelStyle"
    :inert="leaving || undefined"
  >
    <!-- `prevent-autofocus`: it comes first in the panel, and opening the panel
      shouldn't land focus on it instead of the screen's first field. -->
    <ResizeHandle
      v-if="!previewEditor"
      class="slideout-panel__resize-handle prevent-autofocus"
      :class="{
        'slideout-panel__resize-handle--end':
          positionProp === 'inset-inline-end',
      }"
      :resizer="resizer"
      :label="t('Resize slideout')"
    />
    <div v-if="instance.loading" class="slideout-panel__status">
      <craft-spinner></craft-spinner>
    </div>
    <div v-else-if="instance.error" class="slideout-panel__status">
      {{ instance.error }}
    </div>
    <AppLayout v-else-if="instance.component">
      <component :is="instance.component" v-bind="instance.props" />
    </AppLayout>
    <!-- Where `announce()` speaks while this panel is the top modal
      layer; the page's global region sits behind `aria-hidden` by then. -->
    <span
      class="sr-only"
      role="status"
      aria-atomic="false"
      data-slideout-live-region
    ></span>
  </div>
</template>

<style scoped lang="css">
  .slideout-panel {
    /* Change every slideout at once by setting `--slideout-width` on `:root`,
       or one of them with `openSlideout(url, {width: '40rem'})`. Must be a
       length, not a percentage — the stack offset subtracts it from `100vw`.
       Resolved into a local so the fallback lives in exactly one place; the
       offset `calc()` reads this too. */
    /* Capped at the viewport less the gap `SLIDEOUT_MIN_GAP` keeps beside it,
       so a width chosen in a wider window still fits after it shrinks. The
       chosen width itself is kept, and comes back once there's room again. */
    --slideout-panel-width: min(
      var(--slideout-width, 55vw),
      calc(100vw - 80px)
    );

    --slideout-rest: calc(100vw - var(--slideout-panel-width));
    --slideout-direction: 1;

    position: fixed;
    inset-block: 0;
    /* Pinned where a panel comes to rest, and moved to its stack offset
       (`--slideout-offset`) with `translate`, so the slide runs on the
       compositor rather than waiting on layout while the screen renders. */
    inset-inline-start: var(--slideout-rest);
    translate: calc(
        (var(--slideout-offset, var(--slideout-rest)) - var(--slideout-rest)) *
          var(--slideout-direction)
      )
      0;
    width: var(--slideout-panel-width);
    /* Lets the shell lay itself out against the panel's width rather than the
       viewport's — the panel is far narrower, and `--slideout-width` is
       configurable, so a media query would be measuring the wrong thing. */
    container: slideout / inline-size;
    display: flex;
    flex-direction: column;
    background: var(--c-surface-default, #fff);
    box-shadow: var(--c-slideout-shadow);
    overflow: hidden;
    /* Same as the legacy `.slideout-container`. */
    z-index: var(--c-layer-overlay);
    /* Leading corners only — the trailing edge meets the viewport. */
    border-start-start-radius: var(--c-radius-lg, 0.5rem);
    border-end-start-radius: var(--c-radius-lg, 0.5rem);

    /* Without this the outer panel would jump aside rather than visibly slide
       out from behind the new one. */
    @media screen and (prefers-reduced-motion: no-preference) {
      transition: translate var(--ease-out) 200ms;
    }
  }

  .slideout-panel:dir(rtl) {
    --slideout-direction: -1;
  }

  /* Anchored to the start edge when `Craft.slideoutPosition` is `start`. */
  .slideout-panel--start {
    --slideout-direction: -1;
    inset-inline: auto var(--slideout-rest);
  }

  .slideout-panel--start:dir(rtl) {
    --slideout-direction: 1;
  }

  /* Over Live Preview's editor pane, covering it exactly, as a nested view
     sliding in from the end. Stacked panels sit on top of each other. */
  .slideout-panel--in-preview {
    width: var(--slideout-preview-width);
    /* Over the editor's own border, so it carries one of its own. */
    border-inline-start: 1px solid var(--c-color-border-quiet);
    border-radius: 0;
    box-shadow: none;
    translate: none;

    @media screen and (prefers-reduced-motion: no-preference) {
      transition: inset-inline-start linear 200ms;
    }
  }

  @media (width < var(--breakpoint-sm)) {
    .slideout-panel:not(.slideout-panel--in-preview) {
      /* Full-width sheet on small screens, matching the legacy slideout —
         there isn't room to peek, so stacked panels sit on top of each other.
         `!important` over the per-panel width and the anchored side's inset. */
      inset-inline: 0 !important;
      width: auto !important;
      translate: none;
      inset-block-start: 15vh;
      border-start-end-radius: var(--c-radius-lg, 0.5rem);
      border-end-start-radius: 0;
      container-name: slideout;
      container-type: inline-size;
    }
  }

  /* Inside the panel, which clips anything past its edge, with the grip on
     the edge itself and the panel's own rounded corners. */
  /* Focus is only parked on the panel while its screen loads (or when the
     screen has nothing to focus), so there's nothing here to ring. */
  .slideout-panel:focus-visible {
    outline: none;
  }

  .slideout-panel .slideout-panel__resize-handle {
    inset-inline-start: 0;
    transform: none;
    justify-content: flex-start;
    border-radius: 0;
    border-start-start-radius: var(--c-radius-lg, 0.5rem);
    border-end-start-radius: var(--c-radius-lg, 0.5rem);
  }

  .slideout-panel .slideout-panel__resize-handle--end {
    inset-inline: auto 0;
    justify-content: flex-end;
    border-radius: 0;
  }

  /* Out the way it came in, speeding up as it goes. */
  .slideout-panel--leaving {
    transition-timing-function: var(--ease-in);
  }

  /* The offset follows the width, so let it keep up with the pointer. */
  .slideout-panel--resizing {
    transition: none;
  }

  @media (width < var(--breakpoint-sm)) {
    /* A full-width sheet has no width to resize. */
    .slideout-panel {
      --resize-handle-display: none;
    }
  }

  .slideout-panel__status {
    display: flex;
    align-items: center;
    justify-content: center;
    flex: 1;
    padding: var(--c-spacing-xl, 2rem);
  }
</style>
