<script setup lang="ts">
  import {usePhotoColors} from '@/common/composables/usePhotoColors';
  import type {UserAvatarData} from '@/common/types';

  /**
   * A user's `<craft-avatar>`: their thumbnail's image cropped to a circle, or
   * their initials in their own gradient, from what `User::getAvatar()`
   * returns. Without a `size`, it fills the `--size` its parent sets.
   */
  const props = withDefaults(
    defineProps<{
      avatar: UserAvatarData;
      size?: number;
      decorative?: boolean;
      loading?: 'lazy' | 'eager';
    }>(),
    {
      size: undefined,
      decorative: false,
      loading: 'lazy',
    }
  );

  const photoColors = usePhotoColors(() => props.avatar.photoColors);
</script>

<template>
  <craft-avatar
    class="user-avatar"
    :style="photoColors"
    :label="avatar.name"
    :src="avatar.src ?? undefined"
    :srcset="avatar.srcset ?? undefined"
    :size="size"
    :loading="loading"
    .animated="avatar.animated"
    .decorative="decorative"
  ></craft-avatar>
</template>

<style scoped>
  .user-avatar {
    --c-avatar-color-start: var(--photo-color-start);
    --c-avatar-color-end: var(--photo-color-end);
  }
</style>
