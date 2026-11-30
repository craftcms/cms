<script setup lang="ts">
  /**
   * The button that opens Ask AI's popover: labelled in the global footer, and
   * icon-only in the header bar below `lg`, where there's no footer. Only one
   * is rendered at a time, and the popover opens from whichever it is.
   */
  import {ButtonVariant, t} from '@craftcms/ui';
  import {onBeforeUnmount} from 'vue';
  import {commandShortcut} from '@/common/utils/keyShortcuts';
  import {ASSISTANT_TOGGLE_ID, useAssistantPopover} from './assistant';

  defineProps<{
    /** Shows “Ask AI” beside the icon, rather than in a tooltip. */
    labelled?: boolean;
  }>();

  const popover = useAssistantPopover();
  const shortcut = commandShortcut('I');

  function register(element: unknown): void {
    if (element instanceof HTMLElement) {
      popover.anchor.value = element;
    }
  }

  /**
   * Starts loading the chat's code as the pointer or focus reaches the
   * button, so a conversation with nothing to load shows as soon as it opens.
   */
  function preload(): void {
    void import('./AssistantChat.vue');
  }

  onBeforeUnmount(() => {
    if (popover.anchor.value?.isConnected === false) {
      popover.anchor.value = null;
    }
  });
</script>

<template>
  <!-- The popover toggles itself when its anchor is clicked. -->
  <craft-button
    :id="ASSISTANT_TOGGLE_ID"
    :ref="register"
    class="assistant-toggle"
    :class="{'assistant-toggle--labelled': labelled}"
    :icon="labelled ? undefined : ''"
    :variant="ButtonVariant.Plain"
    type="button"
    size="small"
    :aria-keyshortcuts="shortcut"
    @pointerenter.once="preload"
    @focusin.once="preload"
  >
    <craft-icon
      name="sparkles"
      class="assistant-toggle__icon"
      :slot="labelled ? 'prefix' : undefined"
    ></craft-icon>
    <span v-if="labelled" class="assistant-toggle__label">{{
      t('Ask AI')
    }}</span>
  </craft-button>
  <!-- Labels the icon-only button, as the Search button's tooltip does. A
    labelled one's shows just the keys. The keys are left out of the name;
    `aria-keyshortcuts` announces them. -->
  <craft-tooltip
    :for="ASSISTANT_TOGGLE_ID"
    :invoker-relation="labelled ? 'description' : 'label'"
  >
    <div class="flex gap-md items-center">
      <template v-if="!labelled">{{ t('Ask AI') }}</template>
      <craft-shortcut aria-hidden="true">I</craft-shortcut>
    </div>
  </craft-tooltip>
</template>

<style scoped>
  /* Matches the other icons around the content (see cp.css). */
  .assistant-toggle:not(.assistant-toggle--labelled) {
    margin-inline: -5.75px;
  }

  .assistant-toggle__icon {
    --c-icon-size: var(--cp-chrome-icon-size, 1em);
  }

  /* As quiet as Craft's version, across the footer. */
  .assistant-toggle--labelled {
    --c-color-neutral-on-quiet: var(--c-text-quiet);
  }

  .assistant-toggle__label {
    font-size: var(--c-text-sm);
  }
</style>
