<script setup lang="ts">
  /**
   * Compares an image with another, or with each of several in turn, chosen
   * from a menu in place of the second one's heading. Side by side, each image is centered in a box the same size as
   * the other's, above a row for each detail, which is filled across both
   * sides where they differ. With the slider, the two are stacked in one
   * larger box, and a divider between them slides to show more of either.
   */
  import {t} from '@craftcms/ui';
  import {luminanceTheme} from '@craftcms/ui/components/card/cover';
  import {computed, reactive, shallowRef, useId, watch} from 'vue';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import type {
    ComparedDetail,
    ComparedImage,
    ImageComparisonView,
  } from '@/common/components/imageComparison';
  import type {ActionItems} from '@/common/types';

  const props = withDefaults(
    defineProps<{
      from: ComparedImage;
      /** The images to compare it with. With more than one, a menu switches between them. */
      to: ComparedImage[];
      fromLabel: string;
      toLabel: string;
      details: ComparedDetail[];
      /**
       * Whether the column headings are only for screen readers, for a host
       * that already shows which side is which, such as the Compare screen.
       * Hidden, they have no menu or links.
       */
      hideHeadings?: boolean;
    }>(),
    {hideHeadings: false}
  );

  /** The index of the image in `to` being shown. */
  const selected = defineModel<number>('selected', {default: 0});
  /** The view, which `ImageComparisonViews` switches, once `slidable` is true. */
  const view = defineModel<ImageComparisonView>('view', {
    default: 'sideBySide',
  });

  const id = useId();
  const image = computed(() => props.to[selected.value] ?? props.to[0]!);

  /** The previews that couldn't be shown, by key, `from` included. */
  const failed = reactive(new Set<string | number>());

  function src(compared: ComparedImage): string | null {
    return failed.has(compared.key) ? null : compared.src;
  }

  /**
   * Whether the slider can be offered, which takes a preview of every image.
   * Exposed for the host, which shows the views' buttons when it's true.
   */
  const slidable = computed(
    () =>
      Boolean(src(props.from)) &&
      props.to.every((compared) => Boolean(src(compared)))
  );

  const shownView = computed<ImageComparisonView>(() =>
    slidable.value ? view.value : 'sideBySide'
  );

  /**
   * The first image's proportions, once its preview loads, which the other
   * images are fitted to, so the first fills its box and copies of it do too.
   */
  const ratio = shallowRef(3 / 2);
  const aspectRatio = computed(() => String(ratio.value));

  function measure(event: Event): void {
    const image = event.target as HTMLImageElement;
    if (image.naturalWidth && image.naturalHeight) {
      ratio.value = image.naturalWidth / image.naturalHeight;
    }
  }

  /**
   * Whether the slider's divider and its button are drawn for light images,
   * dark on light-theme styling: when both images are light throughout, by
   * the same rule as a cover card's ink. Otherwise, or when either image's
   * luminance isn't known, they're drawn for dark ones.
   */
  const lightImages = computed(() =>
    [props.from, image.value].every(
      (compared) =>
        compared.luminance && luminanceTheme(compared.luminance) === 'light'
    )
  );

  /**
   * How far the slider's divider is across the box, from the inline start, as
   * a percentage: how much of `from` shows, with `to` in the rest.
   */
  const position = shallowRef(50);

  function value(compared: ComparedImage, detail: ComparedDetail) {
    return compared.details[detail.key] ?? null;
  }

  function differs(compared: ComparedImage, detail: ComparedDetail): boolean {
    const a = value(props.from, detail);
    const b = value(compared, detail);

    return detail.compared !== false && a !== null && b !== null && a !== b;
  }

  /**
   * What a detail's Different cell says to screen readers: "Yes" or "No",
   * or nothing when it isn't compared, or either side has no value.
   */
  function difference(compared: ComparedImage, detail: ComparedDetail) {
    if (
      detail.compared === false ||
      value(props.from, detail) === null ||
      value(compared, detail) === null
    ) {
      return '';
    }

    return differs(compared, detail) ? t('Yes') : t('No');
  }

  /**
   * What the Preview row's Different cell says: whether the images don't
   * look like copies, or nothing when that isn't known.
   */
  const looksDifferent = computed(() =>
    image.value.looksDifferent === true
      ? t('Yes')
      : image.value.looksDifferent === false
        ? t('No')
        : ''
  );

  /** The images to compare with, to choose from, when there's more than one. */
  const choices = computed<ActionItems>(() =>
    props.to.map((compared, index) => ({
      label: compared.title,
      selected: index === selected.value,
      onClick: () => (selected.value = index),
    }))
  );

  const headerId = (part: string) => `${id}-${part}`;

  function shown(side: 'from' | 'to'): ComparedImage {
    return side === 'from' ? props.from : image.value;
  }

  defineExpose({slidable});
</script>

<template>
  <div class="image-comparison" data-image-comparison>
    <table
      class="image-comparison__table"
      :class="{'image-comparison__table--hidden-headings': hideHeadings}"
    >
      <caption class="sr-only">
        {{
          t('{from} compared with {to}', {
            from: from.title,
            to: image.title,
          })
        }}
      </caption>
      <!-- Each row starts with what it is and whether the two differ, which
           only screen readers get: sighted users see each value's label
           above it, and the rows that differ filled. -->
      <colgroup>
        <col class="image-comparison__hidden-col" />
        <col class="image-comparison__hidden-col" />
        <col />
        <col />
      </colgroup>
      <thead>
        <tr>
          <th scope="col" class="image-comparison__hidden-cell">
            <span class="sr-only">{{ t('Property name') }}</span>
          </th>
          <th scope="col" class="image-comparison__hidden-cell">
            <span class="sr-only">{{ t('Different') }}</span>
          </th>
          <th
            v-for="side in ['from', 'to'] as const"
            :key="side"
            class="image-comparison__side"
            :data-side="side"
            scope="col"
          >
            <span v-if="hideHeadings" class="sr-only">{{
              side === 'from' ? fromLabel : toLabel
            }}</span>
            <div v-else class="image-comparison__heading">
              <!-- Keyed on the image, as the menu renders its button once. -->
              <ActionMenu
                v-if="side === 'to' && to.length > 1"
                :key="image.key"
                :label="toLabel"
                :actions="choices"
              >
                <template #invoker>
                  <craft-button
                    slot="invoker"
                    class="image-comparison__choose"
                    type="button"
                    variant="plain"
                    size="small"
                    flush="inline-start"
                  >
                    {{ image.title }}
                    <span class="sr-only">{{ t('Choose an image') }}</span>
                    <craft-icon slot="suffix" name="chevron-down"></craft-icon>
                  </craft-button>
                </template>
              </ActionMenu>
              <span v-else>{{ side === 'from' ? fromLabel : toLabel }}</span>
              <template v-if="shown(side).url">
                <!-- A link's name goes on the host, which passes it to the
                     link in its shadow root. -->
                <craft-button
                  :id="headerId(`${side}-link`)"
                  :key="shown(side).key"
                  class="image-comparison__link"
                  :href="shown(side).url"
                  target="_blank"
                  rel="noopener"
                  variant="plain"
                  size="small"
                  flush="inline-end"
                  icon="arrow-up-right-from-square"
                  :aria-label="
                    t('{title} (opens in a new window)', {
                      title: shown(side).title,
                    })
                  "
                ></craft-button>
                <craft-tooltip
                  :key="`${shown(side).key}-tooltip`"
                  :for="headerId(`${side}-link`)"
                  >{{ shown(side).title }}</craft-tooltip
                >
              </template>
            </div>
          </th>
        </tr>
      </thead>
      <tbody>
        <tr class="image-comparison__images">
          <th scope="row" class="image-comparison__hidden-cell">
            <span class="sr-only">{{ t('Preview') }}</span>
          </th>
          <!-- Whether they look like copies, which only screen readers are
               told: anyone who sees the images can tell. -->
          <td class="image-comparison__hidden-cell">
            <span v-if="looksDifferent" class="sr-only">{{
              looksDifferent
            }}</span>
          </td>
          <td
            v-if="shownView === 'slider'"
            colspan="2"
            class="image-comparison__slider-cell"
          >
            <div
              class="image-comparison__slider"
              :class="{'image-comparison__slider--light': lightImages}"
              :style="{'--position': `${position}%`, '--ratio': ratio}"
            >
              <img
                class="image-comparison__slider-image"
                :src="src(image)!"
                :alt="image.alt ?? ''"
                @error="failed.add(image.key)"
              />
              <img
                class="image-comparison__slider-image image-comparison__slider-image--from"
                :src="src(from)!"
                :alt="from.alt ?? ''"
                @load="measure"
                @error="failed.add(from.key)"
              />
              <span
                class="image-comparison__slider-tag image-comparison__slider-tag--from"
                aria-hidden="true"
                >{{ fromLabel }}</span
              >
              <span
                class="image-comparison__slider-tag image-comparison__slider-tag--to"
                aria-hidden="true"
                >{{ toLabel }}</span
              >
              <input
                v-model.number="position"
                class="image-comparison__slider-input"
                type="range"
                min="0"
                max="100"
                :aria-label="
                  t('Divider between {from} and {to}', {
                    from: fromLabel,
                    to: toLabel,
                  })
                "
                :aria-valuetext="
                  t('{fromPercent}% {from}, {toPercent}% {to}', {
                    fromPercent: position,
                    from: fromLabel,
                    toPercent: 100 - position,
                    to: toLabel,
                  })
                "
              />
              <!-- Only shows where the range input above is; it's never focused itself. -->
              <span
                class="image-comparison__slider-handle"
                aria-hidden="true"
                inert
              >
                <craft-button
                  :data-theme="lightImages ? 'light' : 'dark'"
                  :aria-label="t('Divider')"
                  type="button"
                  variant="outline"
                  size="xsmall"
                  icon="arrows-left-right"
                ></craft-button>
              </span>
            </div>
          </td>
          <template v-else>
            <td
              v-for="side in [from, image]"
              :key="side === from ? 'from' : 'to'"
              class="image-comparison__side"
              :data-side="side === from ? 'from' : 'to'"
            >
              <div class="image-comparison__preview" :style="{aspectRatio}">
                <img
                  v-if="src(side)"
                  :src="src(side)!"
                  :alt="side.alt ?? ''"
                  @load="side === from && measure($event)"
                  @error="failed.add(side.key)"
                />
                <span v-else>{{ t('Preview not available.') }}</span>
              </div>
            </td>
          </template>
        </tr>
        <tr
          v-for="detail in details"
          :key="detail.key"
          class="image-comparison__detail"
          :class="{'cp-compare-changed': differs(image, detail)}"
        >
          <th scope="row" class="image-comparison__hidden-cell">
            <span class="sr-only">{{ detail.label }}</span>
          </th>
          <td class="image-comparison__hidden-cell">
            <span v-if="difference(image, detail)" class="sr-only">{{
              difference(image, detail)
            }}</span>
          </td>
          <td
            v-for="side in ['from', 'to'] as const"
            :key="side"
            class="image-comparison__side"
            :data-side="side"
          >
            <!-- The label above each side's value, as the Compare screen
                 shows it. The row header names it for screen readers. -->
            <span class="image-comparison__label" aria-hidden="true">
              {{ detail.label }}
              <span
                v-if="differs(image, detail)"
                class="image-comparison__badge"
                >{{ t('Different') }}</span
              >
            </span>
            {{ value(side === 'from' ? from : image, detail) }}
          </td>
        </tr>
      </tbody>
    </table>
  </div>
</template>

<style scoped>
  .image-comparison {
    --_bleed: var(--image-comparison-bleed, 0px);
    --_gutter: var(--image-comparison-gutter, var(--c-spacing-lg));
    /* The tallest an image gets, however wide the box is. */
    --_preview-size: 24rem;
    --_slider-size: min(70vh, 40rem);

    container: image-comparison / inline-size;
    display: flex;
    flex-direction: column;
    gap: var(--c-spacing-md);
    overflow-wrap: anywhere;
  }

  /* Bled to the top and bottom as well, to a bleeding host's header and footer borders. */
  .image-comparison__table {
    inline-size: calc(100% + var(--_bleed) * 2);
    margin-block: calc(var(--_bleed) * -1);
    margin-inline: calc(var(--_bleed) * -1);
    border-collapse: separate;
    border-spacing: 0;
    table-layout: fixed;
  }

  .image-comparison__table :is(th, td) {
    padding-inline: var(--_gutter);
    vertical-align: top;
    text-align: start;
  }

  /* Rendered, so they stay cells of the table, but no wider than nothing. */
  .image-comparison__hidden-col {
    inline-size: 0;
  }

  /* Their text is `sr-only`, so it takes no height either. */
  .image-comparison__table .image-comparison__hidden-cell {
    position: relative;
    inline-size: 0;
    padding: 0;
    border: 0;
  }

  .image-comparison__table [data-side='from'] {
    padding-inline-start: max(var(--_bleed), var(--c-spacing-xs));
  }

  .image-comparison__table [data-side='to'] {
    padding-inline-end: max(var(--_bleed), var(--c-spacing-xs));
    border-inline-start: 1px solid var(--cp-compare-hairline);
  }

  .image-comparison__table thead .image-comparison__side {
    padding-block: var(--c-spacing-sm);
    border-block-end: 1px solid var(--c-color-neutral-border-quiet);
    background: var(--c-surface-raised);
    font-weight: 600;
  }

  /* Takes no room, but stays in the table, which its cells are named by. */
  .image-comparison__table--hidden-headings thead .image-comparison__side {
    padding-block: 0;
    border-block-end: 0;
  }

  .image-comparison__table th craft-action-menu {
    max-width: 100%;
  }

  .image-comparison__choose {
    --c-button-width: 0;

    max-width: 100%;
  }

  .image-comparison__choose::part(content) {
    min-width: 0;
  }

  .image-comparison__choose::part(label) {
    overflow: hidden;
    text-overflow: ellipsis;
    unicode-bidi: plaintext;
  }

  .image-comparison__table .image-comparison__images > .image-comparison__side,
  .image-comparison__table tr > .image-comparison__slider-cell {
    padding-block: 0 var(--c-spacing-lg);
    padding-inline: 0;
  }

  .image-comparison__table
    .image-comparison__images
    > .image-comparison__side[data-side='from'] {
    border-inline-end: 1px solid transparent;
  }

  .image-comparison__heading {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-sm);
    /* As tall as the buttons that some headings have, so all line up. */
    min-block-size: var(--c-size-control-sm);
  }

  .image-comparison__link {
    flex: none;
    margin-inline-start: auto;
  }

  .image-comparison__preview {
    display: flex;
    align-items: center;
    justify-content: center;
    max-block-size: var(--_preview-size);
    /* Narrower than its column once it's as tall as it gets. */
    margin-inline: auto;
    color: var(--c-text-quiet);
    overflow: hidden;
    text-align: center;
  }

  .image-comparison__preview img {
    inline-size: 100%;
    block-size: 100%;
    object-fit: contain;
  }

  .image-comparison__detail > .image-comparison__side {
    padding-block: var(--c-spacing-sm);
  }

  .image-comparison__label {
    display: block;
    font-size: var(--c-text-sm);
    font-weight: var(--font-weight-medium);
  }

  /* Styled like the badge on a changed field's label, which `craft-field` draws. */
  .image-comparison__badge {
    margin-inline-start: var(--c-spacing-xs);
    padding-block: 0;
    padding-inline: 0.25em;
    border: 1px solid var(--c-color-violet-border-quiet);
    border-radius: var(--c-radius-sm, 3px);
    background-color: var(--c-color-violet-fill-quiet);
    color: var(--c-color-violet-on-quiet);
    font-size: calc(11rem / 16);
    font-weight: normal;
    line-height: 1.45;
  }

  .image-comparison__table tr > .image-comparison__slider-cell {
    border-inline-start: 0;
  }

  /* As wide as the image is at the tallest it gets, so the divider never
     slides over empty space beside it. */
  .image-comparison__slider {
    position: relative;
    max-inline-size: calc(var(--_slider-size) * var(--ratio));
    margin-inline: auto;
    aspect-ratio: var(--ratio);
    overflow: hidden;
  }

  .image-comparison__slider-image {
    position: absolute;
    inset: 0;
    inline-size: 100%;
    block-size: 100%;
    object-fit: contain;
  }

  .image-comparison__slider-image--from {
    clip-path: inset(0 calc(100% - var(--position)) 0 0);
  }

  :dir(rtl) .image-comparison__slider-image--from {
    clip-path: inset(0 0 0 calc(100% - var(--position)));
  }

  .image-comparison__slider-tag {
    position: absolute;
    inset-block-start: var(--c-spacing-sm);
    padding-block: var(--c-spacing-2xs, 2px);
    padding-inline: var(--c-spacing-sm);
    border-radius: var(--c-radius-sm);
    background: var(--c-color-neutral-fill-loud);
    color: var(--c-color-neutral-on-loud);
    font-size: var(--c-text-base);
    font-weight: 600;
    pointer-events: none;
    /* Each keeps to its own half, a gap apart, so long names never run into
       each other; the column headers above show them in full. */
    max-inline-size: calc(50% - var(--c-spacing-sm) * 1.5);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  .image-comparison__slider-tag--from {
    inset-inline-start: var(--c-spacing-sm);
  }

  .image-comparison__slider-tag--to {
    inset-inline-end: var(--c-spacing-sm);
  }

  .image-comparison__slider-handle {
    position: absolute;
    inset-block: 0;
    inset-inline-start: var(--position);
    display: flex;
    align-items: center;
    justify-content: center;
    translate: -50% 0;
    pointer-events: none;
    /* The focus ring's two tones, pure white and black as on cover cards,
       so one of them reaches 4.58:1 against any pixel of the image, in
       either theme. There's no pure black token. They're declared here, not
       on the themed button, so its theme can't change them. The inner one
       is the opposite of the handle's fill, so focus reads as a ring rather
       than the handle growing: white around the dark handle, black around
       the light one. */
    --_focus-ring-outer: #000;
    --_focus-ring-inner: #fff;
  }

  .image-comparison__slider--light .image-comparison__slider-handle {
    --_focus-ring-outer: #fff;
    --_focus-ring-inner: #000;
  }

  :dir(rtl) .image-comparison__slider-handle {
    translate: 50% 0;
  }

  /* The divider and its button's border are light on dark images, and dark
     on light ones, which `lightImages` picks. At 72%, the dark ink stands
     out by at least 3:1 from anything with a relative luminance of 0.14 or
     more, which covers nearly all of a light image, and the light ink from
     anything up to 0.2. Images with both light and dark parts get the light
     ink, which can fall short over their light parts. */
  .image-comparison__slider {
    --_divider: rgb(255 255 255 / 0.72);
  }

  .image-comparison__slider--light {
    --_divider: rgb(0 0 0 / 0.72);
  }

  .image-comparison__slider-handle::before {
    content: '';
    position: absolute;
    inset-block: 0;
    inset-inline-start: 50%;
    inline-size: 1px;
    background: var(--_divider);
  }

  .image-comparison__slider-handle craft-button {
    --c-form-control-border-color: var(--_divider);

    position: relative;
    border-radius: var(--c-radius-md);
    background-color: var(--c-surface-default);
  }

  .image-comparison__slider-input:focus-visible
    + .image-comparison__slider-handle
    craft-button {
    /* Two rings that touch: the outline one width out, and a shadow filling
       the gap between it and the handle. */
    outline: var(--c-focus-outline-width) solid var(--_focus-ring-outer);
    outline-offset: var(--c-focus-outline-width);
    box-shadow: 0 0 0 var(--c-focus-outline-width) var(--_focus-ring-inner);
  }

  .image-comparison__slider-input {
    position: absolute;
    inset: 0;
    inline-size: 100%;
    block-size: 100%;
    margin: 0;
    opacity: 0;
    cursor: ew-resize;
  }

  @media (forced-colors: active) {
    /* As compare.css marks changed rows: a bar at the start of each side, in
       place of the hairline between them. */
    .image-comparison__table .cp-compare-changed > .image-comparison__side {
      border-inline-start: 4px solid Highlight;
    }

    .image-comparison__slider-handle::before {
      background: CanvasText;
    }

    .image-comparison__slider-tag {
      border: 1px solid CanvasText;
    }

    .image-comparison__slider-input:focus-visible
      + .image-comparison__slider-handle
      craft-button {
      outline-color: Highlight;
    }
  }

  @container image-comparison (width < 30rem) {
    .image-comparison > * {
      --_gutter: var(--c-spacing-sm);
      --_preview-size: 14rem;
      --_slider-size: min(60vh, 40rem);
    }
  }
</style>
