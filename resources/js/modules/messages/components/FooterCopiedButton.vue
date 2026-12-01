<script setup lang="ts">
  /**
   * The minimized “copied” card, in the global footer, after a divider: its
   * icon, its message, and which way the card opens. While it's mounted,
   * `<cp-messages>` leaves minimized cards to it, rather than docking them
   * below its stack.
   */
  import {ButtonVariant} from '@craftcms/ui';
  import {computed, onBeforeUnmount, onMounted} from 'vue';
  import {
    footerButton,
    footerDocked,
    minimizedCopy,
  } from '../copied-notification';
  import {messagesElement} from '../notification';

  const chevron = computed(() =>
    messagesElement()?.position.startsWith('start-')
      ? 'chevron-down'
      : 'chevron-up'
  );

  /** The card's message, without its period, as the footer's labels are. */
  const label = computed(
    () => minimizedCopy.value?.message.replace(/\.$/, '') ?? ''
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
      <span class="footer-copied__separator" aria-hidden="true"></span>
      <craft-button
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
        <span class="footer-copied__label">{{ label }}</span>
        <craft-icon slot="suffix" :name="chevron"></craft-icon>
      </craft-button>
    </template>
  </div>
</template>

<style scoped>
  .footer-copied {
    display: flex;
    align-items: center;
    gap: calc(var(--c-spacing-md) - var(--c-spacing-sm));
    flex: none;
    min-inline-size: 0;
    margin-inline-end: auto;
  }

  .footer-copied__separator {
    flex: none;
    inline-size: 1px;
    block-size: 1rem;
    background: var(--c-color-border-quiet);
  }

  .footer-copied__button {
    --c-color-neutral-on-quiet: var(--c-text-quiet);
    max-inline-size: calc(240rem / 16);

    &::part(content) {
      min-inline-size: 0;
    }
  }

  .footer-copied__icon {
    color: var(--c-color-fuchsia-fill-loud);
  }

  .footer-copied__label {
    font-size: var(--c-text-sm);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
</style>
