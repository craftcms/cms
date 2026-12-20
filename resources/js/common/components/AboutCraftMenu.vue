<script setup lang="ts">
  /**
   * Craft's edition badge, which opens the “About Craft CMS” view in a
   * popover. Its trials and updates are fetched each time it opens. A dot
   * marks it while there are updates or trials to act on.
   *
   * `labelled`, as in the global footer, it reads “Craft CMS”, the edition
   * badge, and the Craft CMS Canary version, and opens upward. After the
   * version comes Canary's update status, if there's one to show, in place of
   * the dot.
   */
  import {t} from '@craftcms/ui';
  import {computed, watch} from 'vue';
  import {announce} from '@/common/announcer';
  import AboutCraft from '@/common/components/AboutCraft.vue';
  import CanaryUpdateStatus from '@/common/components/CanaryUpdateStatus.vue';
  import EditionBadge from '@/common/components/EditionBadge.vue';
  import useAboutCraftInfo from '@/common/composables/useAboutCraftInfo';
  import useCraftData from '@/common/composables/useCraftData';
  import {
    canaryUpdate,
    describeCanaryUpdate,
  } from '@/modules/canary/auto-update';

  const props = defineProps<{
    labelled?: boolean;
  }>();

  const {app} = useCraftData();
  const {info, load} = useAboutCraftInfo();

  /** Whether Canary's update status takes the dot's place. */
  const showsCanaryUpdate = computed(
    () => props.labelled && canaryUpdate.current.status !== 'idle'
  );

  // Announced as it changes, then cleared, so it isn't read again later. The
  // status button's name still says it.
  watch(
    () => describeCanaryUpdate(canaryUpdate.current),
    (message) => {
      if (props.labelled) {
        announce(message);
      }
    }
  );
</script>

<template>
  <craft-popover
    :placement="props.labelled ? 'top-start' : 'bottom-end'"
    .distance="4"
    @craft-show.self="load"
  >
    <!-- Named by “Craft CMS”, if it's labelled, the badge, “Pro edition”,
      the version, and the dot's text, if it has one; the tooltip says what
      it opens -->
    <craft-button
      slot="invoker"
      id="about-craft-trigger"
      class="about-craft-trigger"
      :class="{'about-craft-trigger--labelled': props.labelled}"
      type="button"
      size="small"
      variant="plain"
    >
      <span v-if="props.labelled" class="about-craft-trigger__name"
        >Craft CMS</span
      >{{ props.labelled ? ' ' : '' }}
      <span class="about-craft-trigger__content">
        <EditionBadge
          :edition="info.edition"
          class="about-craft-trigger__badge"
          :class="{
            'about-craft-trigger__badge--indicated':
              app.needsAttention && !props.labelled,
          }"
        />
        <craft-badge-indicator
          v-if="app.needsAttention && !props.labelled"
          class="about-craft-trigger__dot"
          :alt-text="t('Needs attention')"
        ></craft-badge-indicator>
      </span>
      <template v-if="props.labelled">
        {{
          ' '
        }}<!-- “Canary” is the product's name, so it isn't translated --><span
          class="about-craft-trigger__version"
          >{{ app.canaryVersion }} (<span lang="en">Canary</span>)</span
        >
      </template>
      <CanaryUpdateStatus v-if="showsCanaryUpdate" />
      <!-- After the version, rather than on the badge's corner. -->
      <craft-badge-indicator
        v-else-if="app.needsAttention && props.labelled"
        class="about-craft-trigger__trailing-dot"
        :alt-text="t('Needs attention')"
      ></craft-badge-indicator>
    </craft-button>
    <div slot="content" class="about-craft-menu">
      <AboutCraft :info="info" />
    </div>
  </craft-popover>
  <craft-tooltip for="about-craft-trigger" invoker-relation="description">
    {{ t('About Craft CMS') }}
  </craft-tooltip>
</template>

<style scoped>
  .about-craft-trigger {
    --c-color-neutral-on-quiet: var(--cp-chrome-text-color);
    padding-inline: 2px;
    margin-inline: -3px;
  }

  /* Pulled out by its padding and border, so its text lines up with the
     breadcrumbs above, and as much wider than its room as it's pulled out,
     or its text is cut short. */
  .about-craft-trigger--labelled {
    --_pull: calc(var(--c-spacing-sm) + 1px);
    --c-color-neutral-on-quiet: var(--c-text-quiet);
    padding-inline: 0;
    margin-inline: calc(var(--_pull) * -1) 0;
    max-inline-size: calc(100% + var(--_pull));

    &::part(content) {
      gap: var(--c-spacing-sm);
      min-inline-size: 0;
    }
  }

  .about-craft-trigger__name,
  .about-craft-trigger__version {
    font-size: var(--c-text-sm);
    font-weight: normal;
    white-space: nowrap;
  }

  .about-craft-trigger__version {
    overflow: hidden;
    text-overflow: ellipsis;
  }

  .about-craft-trigger__badge {
    color: var(--c-text-quiet);
  }

  /* In the label's own color, as it changes with the button's state. */
  .about-craft-trigger--labelled .about-craft-trigger__badge {
    color: inherit;
  }

  .about-craft-trigger__trailing-dot {
    flex: none;
    align-self: center;
  }

  .about-craft-trigger__content {
    position: relative;
    display: inline-flex;
    flex: none;
  }

  /* Mirrors badgeIndicatorCutoutStyles, which a scoped style can't import. */
  .about-craft-trigger__badge--indicated {
    --c-badge-indicator-cutout-x: calc(100% - 2px);
    --c-badge-indicator-cutout-y: 2px;
    mask-image: radial-gradient(
      circle at var(--c-badge-indicator-cutout-x)
        var(--c-badge-indicator-cutout-y),
      transparent 6px,
      #000 6.5px
    );

    &:dir(rtl) {
      --c-badge-indicator-cutout-x: 2px;
    }
  }

  .about-craft-trigger__dot {
    position: absolute;
    inset-block-start: -2px;
    inset-inline-end: -2px;
  }

  craft-popover::part(popup) {
    width: min(24rem, calc(100vw - 2rem));
    max-width: none;
    /* Edged like the content pane, with a ring rather than a border. The
       outline shows in forced colors, which drop the shadow. */
    border: none;
    outline: 1px solid transparent;
    box-shadow:
      0 0 0 1px var(--c-color-neutral-border-quiet),
      var(--c-shadow-overlay);
  }

  .about-craft-menu {
    --about-craft-bleed: var(--c-spacing-lg);
    padding: var(--c-spacing-lg);
  }
</style>
