<script setup lang="ts">
  /**
   * The chat history menu in the global footer, as an icon after Ask AI: the
   * same menu as Ask AI's header has, which opens the conversation chosen, or
   * a new one, in Ask AI. The footer centers it on the details rail, under the
   * avatar.
   */
  import {ButtonVariant, t} from '@craftcms/ui';
  import {useMutationObserver} from '@vueuse/core';
  import {onMounted, shallowRef, useTemplateRef} from 'vue';
  import {uuid} from '@/common/craft/strings';
  import AssistantHistory from './AssistantHistory.vue';
  import {useAssistantPopover, useAssistantThread} from './assistant';

  const popover = useAssistantPopover();
  const threadId = useAssistantThread();

  // The menu gives its invoker an id of its own, which the tooltip follows.
  const invoker = useTemplateRef<HTMLElement>('invoker');
  const invokerId = shallowRef<string>();
  useMutationObserver(invoker, () => (invokerId.value = invoker.value?.id), {
    attributeFilter: ['id'],
  });
  onMounted(() => (invokerId.value = invoker.value?.id || undefined));

  /** Opens a conversation in Ask AI. */
  function open(id: string): void {
    threadId.value = id;
    popover.show();
  }
</script>

<template>
  <div class="assistant-history-button">
    <AssistantHistory
      :thread-id="threadId"
      placement="top-end"
      @select="open"
      @new="open(uuid())"
    >
      <template #invoker>
        <craft-button
          ref="invoker"
          slot="invoker"
          type="button"
          size="small"
          icon=""
          :variant="ButtonVariant.Plain"
        >
          <craft-icon
            name="clock-rotate-left"
            class="assistant-history-button__icon"
          ></craft-icon>
        </craft-button>
      </template>
    </AssistantHistory>
    <craft-tooltip v-if="invokerId" :for="invokerId" invoker-relation="label">
      {{ t('Chat history') }}
    </craft-tooltip>
  </div>
</template>

<style scoped>
  /* The footer's end padding centers it under the avatar. */
  .assistant-history-button {
    display: flex;
    flex: none;
  }

  /* As wide as the footer's end padding expects. */
  .assistant-history-button craft-button {
    inline-size: var(--c-size-control-sm);
  }

  .assistant-history-button__icon {
    --c-icon-size: var(--cp-chrome-icon-size, 1em);
    color: var(--c-text-quiet);
  }

  /* Edged as the footer's other popovers are. */
  .assistant-history-button :deep(craft-action-menu::part(popup)) {
    border: none;
    outline: 1px solid transparent;
    box-shadow:
      0 0 0 1px var(--c-color-neutral-border-quiet),
      var(--c-shadow-overlay);
  }
</style>
