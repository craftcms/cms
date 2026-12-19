<script setup lang="ts">
  /**
   * The global footer's account of the system: Craft's version and edition,
   * which open the “About Craft CMS” view, followed by a badge for each
   * system-wide state that's on, which the header bar shows instead below
   * `lg`, where there's no footer.
   */
  import {t} from '@craftcms/ui';
  import {usePage} from '@inertiajs/vue3';
  import {computed} from 'vue';
  import AboutCraftMenu from '@/common/components/AboutCraftMenu.vue';
  import type {CraftData} from '@/common/composables/useCraftData';

  const page = usePage<{
    craft: CraftData;
    bridged?: 'screen' | 'elementIndex';
  }>();

  interface StatusBadge {
    id: string;
    label: string;
    icon: string;
    fill: string;
    /** A background in its color, for the modes that change how Craft runs. */
    filled?: boolean;
  }

  /** Most pressing first. */
  const badges = computed<StatusBadge[]>(() => {
    const {craft, bridged} = page.props;
    const list: StatusBadge[] = [];

    if (craft.maintenanceMode) {
      list.push({
        id: 'maintenance',
        label: t('Maintenance Mode'),
        icon: 'person-digging',
        fill: 'yellow',
        filled: true,
      });
    }

    if (craft.devMode) {
      list.push({
        id: 'dev-mode',
        label: t('Dev Mode'),
        icon: 'code',
        fill: 'yellow',
        filled: true,
      });

      // Which bridge drew this screen. Only the two bridged pages set it.
      if (bridged) {
        list.push({
          id: 'bridged',
          label:
            bridged === 'screen' ? t('Bridged screen') : t('Bridged index'),
          icon: 'bridge',
          fill: 'gray',
        });
      }
    }

    return list;
  });
</script>

<template>
  <div class="global-footer-status">
    <AboutCraftMenu labelled />
    <span
      v-if="badges.length"
      class="global-footer-status__separator"
      aria-hidden="true"
    ></span>
    <ul v-if="badges.length" class="global-footer-status__badges">
      <li v-for="badge in badges" :key="badge.id">
        <craft-badge
          class="global-footer-status__badge"
          :class="{'global-footer-status__badge--filled': badge.filled}"
          :data-status="badge.id"
          :fill="badge.fill"
          size="small"
        >
          <craft-icon :name="badge.icon" slot="prefix"></craft-icon>
          {{ badge.label }}
        </craft-badge>
      </li>
    </ul>
  </div>
</template>

<style scoped>
  .global-footer-status {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-md);
    min-inline-size: 0;
  }

  /* As the global footer's after the sidebar toggle. As far from the edition
     badge, past the button's padding and border, as from the badges after it. */
  .global-footer-status__separator {
    flex: none;
    inline-size: 1px;
    margin-inline-start: calc((var(--c-spacing-sm) + 1px) * -1);
    block-size: 1rem;
    background: var(--c-color-border-quiet);
  }

  .global-footer-status__badges {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-sm);
    min-inline-size: 0;
    margin: 0;
    padding: 0;
    list-style: none;

    /* Flex, so each badge is centered in the row. Inline, it would sit on
       the line's baseline, half a pixel below the center. */
    > li {
      display: flex;
    }
  }

  /* As tall as the edition badge beside them, with text as large, the same
     corners, and their text as far from their edges. */
  .global-footer-status__badge {
    --c-size-control-xs: 18px;
    --c-text-xs: 10px;

    &:not(.global-footer-status__badge--filled) {
      --c-color-fill-quiet: transparent;
      --c-color-border-quiet: color-mix(
        in srgb,
        var(--c-color-border-normal) 70%,
        transparent
      );
    }

    &::part(badge) {
      border-radius: var(--c-radius-sm);
      padding-inline: 4.25px 5px;
      white-space: nowrap;
    }
  }
</style>
