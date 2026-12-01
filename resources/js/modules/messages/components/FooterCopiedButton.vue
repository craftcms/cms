<script setup lang="ts">
  /**
   * The minimized “copied” card, in the global footer: its icon, how many
   * things are copied past one, and which way the card opens. Its tooltip,
   * the card's message, labels it. While it's mounted, `<cp-messages>` leaves
   * minimized cards to it, rather than docking them below its stack.
   */
  import {ButtonVariant} from '@craftcms/ui';
  import {computed, onBeforeUnmount, onMounted} from 'vue';
  import {
    footerButton,
    footerDocked,
    minimizedCopy,
  } from '../copied-notification';
  import {messagesElement} from '../notification';

  const id = 'footer-copied-button';

  const chevron = computed(() =>
    messagesElement()?.position.startsWith('start-')
      ? 'chevron-down'
      : 'chevron-up'
  );

  function setButton(element: unknown): void {
    footerButton.value = element instanceof HTMLElement ? element : null;
  }

  onMounted(() => {
    footerDocked.value = true;
    messagesElement()?.toggleAttribute('data-footer-dock', true);
  });

  onBeforeUnmount(() => {
    footerDocked.value = false;
    messagesElement()?.removeAttribute('data-footer-dock');
  });
</script>

<template>
  <div class="footer-copied">
    <template v-if="minimizedCopy">
      <craft-button
        :id="id"
        :ref="setButton"
        class="footer-copied__button"
        type="button"
        size="small"
        :variant="ButtonVariant.Plain"
        @click="minimizedCopy.card.setMinimized(false)"
      >
        <craft-icon
          slot="prefix"
          name="custom-icons/clone-dashed"
          class="footer-copied__icon"
        ></craft-icon>
        <span v-if="minimizedCopy.count > 1" class="footer-copied__count">{{
          minimizedCopy.count
        }}</span>
        <craft-icon slot="suffix" :name="chevron"></craft-icon>
      </craft-button>
      <craft-tooltip :for="id" invoker-relation="label">{{
        minimizedCopy.message
      }}</craft-tooltip>
    </template>
  </div>
</template>

<style scoped>
  .footer-copied {
    display: flex;
    align-items: center;
    flex: none;
    margin-inline-end: auto;
  }

  .footer-copied__icon {
    color: var(--c-color-fuchsia-fill-loud);
  }

  .footer-copied__count {
    padding-inline: calc(var(--c-spacing) * 1.5);
    border-radius: var(--c-radius-full);
    background-color: var(--c-color-fuchsia-fill-loud);
    color: var(--c-color-fuchsia-on-loud);
    font-size: var(--c-text-sm);
    font-weight: var(--font-weight-bold);
    line-height: calc(18rem / 16);
  }
</style>
