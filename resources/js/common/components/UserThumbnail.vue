<script setup lang="ts">
  import useCraftData from '@/common/composables/useCraftData';
  import {usePhotoColors} from '@/common/composables/usePhotoColors';

  /**
   * The current user's thumbnail. It's decorative wherever it's used: the
   * account menu button has its own label, and the menu's first item shows the
   * user's name beside it.
   */
  const {currentUser} = useCraftData();
  const photoColors = usePhotoColors();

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
    class="user-thumbnail user-thumbnail--custom"
    :style="{'--size': `${sizeMap[size] / 16}rem`}"
    aria-hidden="true"
  />
  <craft-avatar
    v-else-if="currentUser"
    class="user-thumbnail"
    :style="photoColors"
    :label="currentUser.name ?? currentUser.username"
    :src="currentUser.avatar?.src"
    :srcset="currentUser.avatar?.srcset"
    :animated="currentUser.avatar?.animated || undefined"
    :size="sizeMap[size]"
    loading="eager"
    decorative
  ></craft-avatar>
</template>

<style scoped>
  .user-thumbnail {
    --c-avatar-color-start: var(--photo-color-start);
    --c-avatar-color-end: var(--photo-color-end);
  }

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
