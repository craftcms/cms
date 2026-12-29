<script setup lang="ts">
  /**
   * The details column beside the content: the screen's panels, with what the
   * page put in `content-details` as a panel of its own. Even alone, it's a
   * panel, so a page too narrow to seat the column beside the content folds
   * it to the rail rather than laying it over the content with no way to
   * close it.
   *
   * Its root is the element the shell measures to size the pane, and it
   * exposes the resizable column inside it, so the shell reads both through a
   * template ref.
   */
  import {t} from '@craftcms/ui/utilities/translate';
  import {nextTick, ref, useTemplateRef} from 'vue';
  import DetailsPanels from '@/common/components/DetailsPanels.vue';
  import LayoutSlotOutlet from '@/common/components/LayoutSlotOutlet.vue';
  import ScreenPanel from '@/common/components/ScreenPanel.vue';
  import type {DetailsColumnSlide} from '@/common/components/detailsPanels';
  import {
    DETAILS_PANEL_ID,
    type ScreenPanels,
  } from '@/common/composables/screenPanels';
  import type {UseResizableReturn} from '@/common/composables/useResizable';
  import ContentDetails from './ContentDetails.vue';

  defineProps<{
    panels: ScreenPanels;
    resizer: UseResizableReturn;
    /** Whether the page filled `content-details`. */
    hasDetailsContent: boolean;
    /** Pairs `#details` with `.details` for the legacy element editor. */
    legacyIds?: boolean;
  }>();

  defineSlots<{
    /** The page's `content-details`. */
    details(): unknown;
  }>();

  const column = useTemplateRef<{$el: HTMLElement}>('column');
  const aside = useTemplateRef<HTMLElement>('aside');
  /** The column's width while it slides, which it keeps throughout. */
  const slideWidth = ref<number | null>(null);
  let current: DetailsColumnSlide | null = null;

  defineExpose({
    /** The resizable column, which the shell's resizer measures. */
    column: (): HTMLElement | undefined => column.value?.$el,
  });

  /**
   * Slides the column in or out, as though it were behind the content. The
   * content takes its new width once, up front, and the column's edge moves
   * across the pane, which holds still, rather than the content being laid
   * out again on every frame.
   */
  function slide(direction: 'in' | 'out'): DetailsColumnSlide | null {
    current?.cancel();

    const element = aside.value;
    const layout = element?.parentElement;
    const pane = element?.firstElementChild;

    if (
      !element ||
      !layout ||
      !pane ||
      matchMedia('(prefers-reduced-motion: reduce)').matches
    ) {
      return null;
    }

    // The nav, the content and this column, in pixels.
    const tracks = getComputedStyle(layout).gridTemplateColumns.split(' ');
    const [nav, main, details] = tracks.map(parseFloat);

    if (tracks.length !== 3 || !details) return null;

    // The track's width, not the column's: a dragged width can leave the
    // column capped narrower than its track, and held at the track's start.
    const width = details;
    slideWidth.value = width;
    const sign = getComputedStyle(element).direction === 'rtl' ? -1 : 1;
    /** From `away` pixels sliding in, or to them sliding out. */
    const moves = (away: number) => ({
      transform:
        direction === 'in'
          ? [`translateX(${away}px)`, 'none']
          : ['none', `translateX(${away}px)`],
    });
    const timing: KeyframeAnimationOptions = {
      duration: 150,
      easing: direction === 'in' ? 'ease-out' : 'ease-in',
      // Shut, it stays shut until the column folds.
      fill: direction === 'in' ? 'none' : 'forwards',
    };
    const clip = {overflowX: ['clip', 'clip']};
    const animations = [
      // The column's edge, and the pane the other way, so the pane holds still.
      // In pixels, as the pane is narrower by the column's border, and the
      // column may be narrower than its track.
      element.animate(moves(width * sign), timing),
      pane.animate(moves(-width * sign), timing),
      // Clipped, so the column past the far edge can't scroll the panel.
      // Sliding out, the content takes the column's share at once, under it.
      layout.animate(
        direction === 'in'
          ? clip
          : {
              ...clip,
              gridTemplateColumns: Array(2).fill(
                `${nav}px ${main! + details}px 0px`
              ),
            },
        timing
      ),
    ];
    const finished = Promise.all(animations.map((a) => a.finished)).then(
      () => {},
      () => {}
    );

    const handle: DetailsColumnSlide = {
      finished,
      cancel() {
        animations.forEach((animation) => animation.cancel());

        if (current === handle) {
          current = null;
          slideWidth.value = null;
        }
      },
      reverse() {
        // Back open, the content gives the column its share again at once.
        (animations[2]!.effect as KeyframeEffect).setKeyframes(clip);
        animations.forEach((animation) => animation.reverse());
        void Promise.all(animations.map((a) => a.finished)).then(
          handle.cancel,
          () => {}
        );
      },
    };
    current = handle;

    if (direction === 'in') {
      void finished.then(handle.cancel);
    }

    return handle;
  }

  /** Once the column has opened, so it's laid out to slide in. */
  function reveal() {
    void nextTick(() => slide('in'));
  }

  const conceal = () => slide('out');
</script>

<template>
  <aside
    ref="aside"
    :id="legacyIds ? 'details' : undefined"
    class="cp-content__details"
    :class="{'cp-content__details--sliding': slideWidth !== null}"
    :style="
      slideWidth !== null
        ? {'--cp-details-slide-width': `${slideWidth}px`}
        : undefined
    "
  >
    <div class="cp-content__details-pane" :class="{details: legacyIds}">
      <ContentDetails ref="column" :resizer="resizer">
        <DetailsPanels
          v-if="panels.panels.value.length > 0"
          :registry="panels"
          sync-location-hash
          :reveal="reveal"
          :conceal="conceal"
        />
      </ContentDetails>
      <ScreenPanel
        v-if="hasDetailsContent"
        :id="DETAILS_PANEL_ID"
        :label="t('Details')"
        icon="circle-info"
      >
        <LayoutSlotOutlet name="content-details">
          <slot name="details"></slot>
        </LayoutSlotOutlet>
      </ScreenPanel>
    </div>
  </aside>
</template>

<style scoped lang="css">
  /* Runs from wherever the pane starts to the viewport's bottom, stopping
     short only once the page's end brings the panel's own bottom into view. */
  .cp-content__details-pane {
    position: sticky;
    inset-block-start: var(--cp-visible-viewport-top, 0px);
    height: calc(
      var(--cp-visible-viewport-height, 100dvh) -
        var(--cp-debug-bar-height, 0px) - var(--cp-details-offset, 0px) -
        var(--cp-details-end-gap, 0px)
    );

    /* The panel's columns scroll on their own, so the pane just fills its own.
       Still positioned, so the edge shadow below stays on the pane. */
    @media (width >= var(--breakpoint-lg)) {
      position: relative;
      height: 100%;
    }
  }

  /* Over the panels, so a composer's opaque fade can't cover the edge. */
  .cp-content__details-pane::after {
    content: '';
    position: absolute;
    inset: 0;
    z-index: 2;
    pointer-events: none;
    box-shadow: var(--cp-details-edge-shadow, none);
  }

  /* The column keeps its place while it slides, measured from the track's far
     edge so it holds even once the track is gone, and clips the pane its edge
     moves across. */
  .cp-content__details--sliding {
    overflow: clip;
    inline-size: var(--cp-details-slide-width);
    margin-inline-start: calc(100% - var(--cp-details-slide-width));
  }
</style>
