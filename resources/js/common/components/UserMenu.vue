<script setup lang="ts">
  import {t} from '@craftcms/ui';
  import {logout} from '@routes/cp';
  import PermissionsController from '@actions/Users/PermissionsController';
  import PreferencesController from '@actions/Users/PreferencesController';
  import UsersController from '@actions/Users/UsersController';
  import useCraftData from '@/common/composables/useCraftData';
  import {computed, useTemplateRef} from 'vue';
  import ActionMenu from '@/common/components/ActionMenu.vue';
  import type {ActionItem} from '@/common/types';
  import CurrentUser from '@/common/components/CurrentUser.vue';
  import UserThumbnail from '@/common/components/UserThumbnail.vue';
  import PasswordController from '@actions/Users/PasswordController';
  import PersonalAccessTokensController from '@actions/Users/PersonalAccessTokensController';

  const {csrfTokenName, csrfTokenValue, currentUser} = useCraftData();
  const logoutForm = useTemplateRef('logoutForm');

  const menuItems = computed((): ActionItem[] => {
    return [
      {
        type: 'display' as const,
        is: CurrentUser,
      },
      {type: 'hr' as const},
      {
        href: UsersController.edit['/{cpTrigger?}/myaccount']().url,
        label: t('Profile'),
      },
      ...(currentUser.value?.showPermissions
        ? [
            {
              href: PermissionsController.index[
                '/{cpTrigger?}/myaccount/permissions'
              ]().url,
              label: t('Permissions'),
            },
          ]
        : []),
      {
        href: PreferencesController.index().url,
        label: t('Preferences'),
      },
      {
        href: PasswordController.index().url,
        label: t('Password & Verification'),
      },
      ...(currentUser.value?.showTokens
        ? [
            {
              href: PersonalAccessTokensController.index().url,
              label: t('Tokens'),
            },
          ]
        : []),
      {type: 'hr'},
      {
        type: 'button',
        variant: 'danger',
        label: t('Sign out'),
        onClick: () => logoutForm.value?.requestSubmit(),
      },
    ];
  });
</script>

<template>
  <div class="user-menu">
    <form :action="logout().url" method="post" ref="logoutForm">
      <input
        v-if="csrfTokenName && csrfTokenValue"
        type="hidden"
        :name="csrfTokenName"
        :value="csrfTokenValue"
      />
    </form>
    <ActionMenu :actions="menuItems" :label="currentUser!.username">
      <template #invoker>
        <craft-button
          slot="invoker"
          type="button"
          aria-label="User menu"
          variant="none"
          class="user-menu__button"
        >
          <UserThumbnail />
        </craft-button>
      </template>
    </ActionMenu>
  </div>
</template>

<style scoped>
  /* Edged like the content pane, with a ring rather than a border, as the
     header's other popovers are. The outline shows in forced colors, which
     drop the shadow. */
  .user-menu :deep(craft-action-menu::part(popup)) {
    border: none;
    outline: 1px solid transparent;
    box-shadow:
      0 0 0 1px var(--c-color-neutral-border-quiet),
      var(--c-shadow-overlay);
  }

  .user-menu__button {
    --c-button-radius: var(--c-radius-full);
  }

  /* Pressed, the button takes the loud fill, so the initials take the text
     color that goes with it. */
  .user-menu__button[active] :deep(.user-thumbnail--custom) {
    --c-text-default: var(--c-color-on-loud);
  }
</style>
