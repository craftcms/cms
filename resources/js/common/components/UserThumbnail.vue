<script setup lang="ts">
  import UserAvatar from '@/common/components/UserAvatar.vue';
  import useCraftData from '@/common/composables/useCraftData';

  /**
   * The current user's thumbnail. It's decorative wherever it's used: the
   * account menu button has its own label, and the menu's first item shows the
   * user's name beside it.
   */
  const {currentUser} = useCraftData();

  const sizeMap = {
    sm: 28,
    md: 40,
  };

  withDefaults(
    defineProps<{
      size?: keyof typeof sizeMap;
    }>(),
    {
      size: 'sm',
    }
  );
</script>

<template>
  <div
    v-if="currentUser?.customThumb && currentUser.thumbHtml"
    v-html="currentUser.thumbHtml"
    class="user-thumbnail--custom"
    :style="{'--size': `${sizeMap[size] / 16}rem`}"
    aria-hidden="true"
  />
  <UserAvatar
    v-else-if="currentUser"
    :avatar="currentUser.avatar"
    :size="sizeMap[size]"
    loading="eager"
    decorative
  />
</template>

<style scoped>
  .user-thumbnail--custom {
    --c-thumbnail-size: 100%;
    --c-thumb-icon-size: 100%;
    inline-size: var(--size);
    block-size: var(--size);
    border-radius: var(--c-radius-full);
    overflow: clip;
  }

  .user-thumbnail--custom :deep(.thumb:not(.icon-thumb) svg) {
    inline-size: 100%;
    block-size: 100%;
  }
</style>
