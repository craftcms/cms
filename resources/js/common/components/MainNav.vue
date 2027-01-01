<script setup lang="ts">
  import useCraftData from '@/common/composables/useCraftData';
  import ActionList from '@/common/components/ActionList.vue';
  import {navItemActions} from '@/common/composables/navActions';
  import {
    withNavBadges,
    withNavSelection,
  } from '@/common/composables/navSelection';
  import {computed} from 'vue';
  import {usePage} from '@inertiajs/vue3';
  import {useSourceBadges} from '@/common/composables/useSourceBadges';
  import {useNavBadges} from '@/common/composables/useNavBadges';
  import {usePendingVisitUrl} from '@/common/composables/usePendingVisitUrl';

  const page = usePage<{
    queue: {
      enabled: boolean;
      displayedJob: any;
      hasReservedJobs: boolean;
      hasWaitingJobs: boolean;
    };
  }>();

  const {nav: sharedNav} = useCraftData();
  const navBadges = useNavBadges();
  const sourceBadges = useSourceBadges();
  const pendingUrl = usePendingVisitUrl();

  // The tree arrives once and then stays put, so neither the trail nor the
  // badge counts are in it — both are decided per page, here.
  // Server shape in, descriptors out: the trail and the badges are decided
  // against the nav's own fields, then the whole tree becomes the same
  // descriptors a menu would draw.
  // The trail moves to the page being visited as soon as the visit starts, so
  // the item clicked is selected without waiting for the server.
  const nav = computed(() =>
    navItemActions(
      withNavBadges(
        withNavSelection(sharedNav.value, pendingUrl.value ?? page.url),
        {
          ...navBadges.value,
          ...sourceBadges.value,
        }
      )
    )
  );

  // `ActionList` draws the levels. Under `trail` the branch you're in expands
  // in place and everything else opens in a flyout on hover; `inline` makes
  // every branch expandable instead, for a floating sidebar, where a flyout
  // would open off the edge of a screen the drawer already covers.
  const {iconOnly = false, mode = 'trail'} = defineProps<{
    iconOnly?: boolean;
    mode?: 'trail' | 'flyout' | 'inline';
  }>();
  const queue = computed(() => page.props.queue);

  // Collapsed to a rail there's no room to name a group, so its items join the
  // rail directly rather than sitting under a heading that wraps them.
  const actions = computed(() =>
    iconOnly
      ? nav.value.flatMap((action) =>
          action.type === 'group' ? action.items : [action]
        )
      : nav.value
  );
</script>

<template>
  <craft-nav-list>
    <ActionList
      :actions="actions"
      as="craft-nav-item"
      :icon-only="iconOnly"
      :mode="mode"
    />
    <cp-queue-indicator
      :displayedJob.prop="queue.displayedJob"
      :hasReservedJobs.prop="queue.hasReservedJobs"
      :hasWaitingJobs.prop="queue.hasWaitingJobs"
      :iconOnly.prop="iconOnly"
    ></cp-queue-indicator>
  </craft-nav-list>
</template>

<style scoped>
  :deep(craft-nav-item::part(toggle-icon)) {
    color: color-mix(in srgb, currentcolor 75%, transparent);
  }
</style>
