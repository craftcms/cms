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
    <!-- While its popover waits for the chat to load. -->
    <craft-spinner
      v-if="popover.loading.value"
      class="assistant-toggle__icon"
      :slot="labelled ? 'prefix' : undefined"
      :label="t('Loading…')"
    ></craft-spinner>
    <craft-icon
      v-else
      name="sparkles"
      class="assistant-toggle__icon"
      :slot="labelled ? 'prefix' : undefined"
    ></craft-icon>
    <template v-if="labelled">{{ t('Ask AI') }}</template>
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

  /* Louder than the footer's minimized chats beside it. */
  .assistant-toggle--labelled .assistant-toggle__icon {
    color: var(--c-color-violet-fill-loud);
  }

  /* In the icon's box, as wide as an icon is, so the button keeps its width,
     with the circle centered in it rather than on a line of text. */
  craft-spinner.assistant-toggle__icon {
    --size: var(--c-icon-size);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    inline-size: calc(var(--c-icon-size) * 1.25);
    block-size: var(--c-icon-size);
  }
</style>
