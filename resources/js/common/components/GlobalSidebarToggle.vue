<script setup lang="ts">
  import {ButtonVariant, t} from '@craftcms/ui';
  import {useGlobalSidebar} from '@/common/composables/useGlobalSidebar';

  /**
   * Collapses and expands the docked global sidebar, from the global footer.
   * Labelled either way, as the footer has the room the collapsed sidebar
   * doesn't. It stays the same element as its label changes, so focus stays
   * on it.
   */
  const {sidebar, collapsed, toggle, icon} = useGlobalSidebar();
</script>

<template>
  <craft-button
    v-if="sidebar.mode === 'docked'"
    id="global-sidebar-toggle"
    type="button"
    size="small"
    :variant="ButtonVariant.Plain"
    flush="inline-start"
    :icon="icon"
    @click="toggle"
  >
    {{ collapsed ? t('Expand') : t('Collapse') }}
  </craft-button>
</template>

<style scoped>
  /* As the sidebar's own icons are. */
  craft-button {
    --c-icon-size: var(--cp-chrome-icon-size);
  }
</style>
