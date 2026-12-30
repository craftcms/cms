<script setup lang="ts">
  /**
   * A conversation in one of the assistant's popovers, or in Ask AI's panel in
   * an element editor: its title, with the menu that renames or deletes it,
   * above the chat. Ask AI's has the chat history menu in place of the title,
   * which switches conversations. A stored conversation can be minimized to
   * the global footer, and a minimized one's can be closed, which takes it
   * out of the footer. Until its chat has loaded, with the conversation's
   * stored messages, placeholder shapes stand in for it.
   *
   * In a popover, it can be resized by its height from the edge away from the
   * popover's button, up to its conversation's height. The height is
   * remembered for every chat's popover, as the tallest they get: a shorter
   * conversation still shrinks to fit.
   */
  import {
    computed,
    defineAsyncComponent,
    nextTick,
    shallowRef,
    useId,
    useTemplateRef,
    watch,
  } from 'vue';
  import {ButtonVariant, t} from '@craftcms/ui';
  import {useEventListener, useResizeObserver} from '@vueuse/core';
  import PlaceholderShape from '@/common/components/PlaceholderShape.vue';
  import ResizeHandle from '@/common/components/ResizeHandle.vue';
  import {
    useResizable,
    type ResizeDetail,
  } from '@/common/composables/useResizable';
  import {useLocalStorage} from '@/common/composables/useStorage';
  import type AssistantChatComponent from './AssistantChat.vue';
  import AssistantConversationMenu from './AssistantConversationMenu.vue';
  import AssistantHistory from './AssistantHistory.vue';
  import {useConversations} from './history';

  // The chat brings the AI client and the Markdown renderer, so it loads the
  // first time a popover opens rather than with every page.
  const AssistantChat = defineAsyncComponent(
    () => import('./AssistantChat.vue')
  );

  const props = defineProps<{
    threadId: string;
    /** Whether the title is the chat history menu, as it is in Ask AI's. */
    switchable?: boolean;
    /**
     * Where the title and its menu go instead of above the chat, such as a
     * panel's header, which also makes the chat fill the panel.
     */
    headerTarget?: HTMLElement | null;
    /** Whether a stored conversation has a Minimize button. */
    minimizable?: boolean;
    /** Whether it has a Close button, as a popover does. */
    closable?: boolean;
    /**
     * The edge it's resized from, away from its popover's button: `block-start`
     * above a button in the footer, `block-end` below one in the header. Not
     * resizable without one, as in a panel.
     */
    resizeEdge?: 'block-start' | 'block-end';
  }>();

  const emit = defineEmits<{
    /** A conversation was chosen from the chat history menu. */
    select: [threadId: string];
    /** A new conversation was asked for from the chat history menu. */
    new: [];
    /** The conversation was deleted. */
    deleted: [];
    /** The chat has loaded, with the conversation's stored messages. */
    ready: [];
    /** Minimize was pressed. */
    minimize: [];
    /** Close was pressed. */
    close: [];
  }>();

  const chat =
    useTemplateRef<InstanceType<typeof AssistantChatComponent>>('chat');
  const history =
    useTemplateRef<InstanceType<typeof AssistantHistory>>('history');
  const conversations = useConversations();
  const id = useId();

  /** The shortest a resized chat can be, in px. */
  const MIN_HEIGHT = 200;

  const root = useTemplateRef<HTMLElement>('root');
  const frame = useTemplateRef<HTMLElement>('frame');

  /** The height picked, as the tallest any chat's popover gets, in px. */
  const height = useLocalStorage<number | null>('AiAssistant.chatHeight', null);
  /** The tallest the window lets it be, in px. */
  const windowCap = shallowRef(Infinity);
  /** How tall its conversation is, all of it, in px. */
  const contentHeight = shallowRef(Infinity);

  function measure(): void {
    windowCap.value =
      (root.value
        ? parseFloat(getComputedStyle(root.value).maxBlockSize)
        : NaN) || window.innerHeight;
    contentHeight.value = frame.value
      ? Math.round(
          frame.value.getBoundingClientRect().height +
            (chat.value?.overflow() ?? 0)
        )
      : Infinity;
  }

  useResizeObserver(frame, measure);
  // Before the handle acts on a press or a key, as the conversation may have
  // grown since.
  useEventListener(root, ['pointerdown', 'keydown'], measure, {capture: true});

  const maxHeight = computed(() =>
    Math.min(windowCap.value, contentHeight.value)
  );

  const resizer = useResizable({
    target: frame,
    edge: () => props.resizeEdge ?? 'block-start',
    minSize: () => Math.min(MIN_HEIGHT, maxHeight.value),
    maxSize: maxHeight,
    onResize: keepHeight,
    onReset: () => (height.value = null),
  });

  /**
   * Keeps a resized height, unless it would only lower the tallest a chat's
   * popover gets to this conversation's height by pushing past it, which
   * changes nothing here.
   */
  function keepHeight({size, requestedSize}: ResizeDetail): void {
    const current = frame.value
      ? parseFloat(getComputedStyle(frame.value).maxBlockSize)
      : NaN;

    if (
      requestedSize >= contentHeight.value &&
      current >= contentHeight.value
    ) {
      return;
    }

    height.value = size;
  }

  const frameStyle = computed(() =>
    height.value === null
      ? {}
      : {'--assistant-chat-pane-height': `${height.value}px`}
  );

  const conversation = computed(
    () =>
      conversations.conversations.value.find(({id}) => id === props.threadId) ??
      null
  );
  const title = computed(() =>
    props.switchable
      ? (history.value?.title ?? '')
      : (conversation.value?.title ?? t('New chat'))
  );
  const stored = computed(() =>
    props.switchable ? !!history.value?.stored : conversation.value !== null
  );

  // The title shows as soon as the popover does, and a new conversation's
  // comes from its first message.
  watch(history, (component) => void component?.refresh());

  /** Fetches the conversations again, for the title and the footer's chats. */
  async function refresh(): Promise<void> {
    await Promise.all([history.value?.refresh(), conversations.refresh()]);
  }

  /**
   * Shows the conversation's title as it is once a reply has finished. A new
   * conversation's generated title is saved by a queued job, so it's looked
   * for again a few times, until its title changes.
   */
  async function onFinish(first: boolean): Promise<void> {
    await refresh();

    const id = props.threadId;
    const before = title.value;

    for (const delay of first ? [1000, 2000, 4000, 8000] : []) {
      await new Promise((resolve) => setTimeout(resolve, delay));

      if (props.threadId !== id || title.value !== before) {
        return;
      }

      await refresh();
    }
  }

  async function onDeleted(): Promise<void> {
    emit('deleted');
    await refresh();
  }

  /** Whether the chat has loaded, with the conversation's stored messages. */
  const loaded = shallowRef(false);
  /** Whether focus goes to the message box once the chat has loaded. */
  let focusOnLoad = false;

  // Each conversation's chat loads afresh.
  watch(
    () => props.threadId,
    () => (loaded.value = false)
  );

  async function onReady(): Promise<void> {
    loaded.value = true;
    emit('ready');

    if (focusOnLoad) {
      focusOnLoad = false;
      await nextTick();
      chat.value?.focus();
    }
  }

  defineExpose({
    /** Moves focus to the message box, now or once the chat has loaded. */
    focus(): void {
      if (loaded.value && chat.value) {
        chat.value.focus();
      } else {
        focusOnLoad = true;
      }
    },
    /** The message box's own control, once the chat has loaded. */
    focusTarget: (): HTMLElement | null => chat.value?.focusTarget() ?? null,
    refresh,
  });
</script>

<template>
  <div
    ref="root"
    class="assistant-chat-pane"
    :class="{'assistant-chat-pane--in-panel': headerTarget}"
  >
    <ResizeHandle
      v-if="resizeEdge === 'block-start'"
      :resizer="resizer"
      :label="t('Resize chat')"
      :controls="`${id}-frame`"
    />
    <div
      :id="`${id}-frame`"
      ref="frame"
      class="assistant-chat-pane__frame"
      :style="frameStyle"
    >
      <Teleport :to="headerTarget" :disabled="!headerTarget">
        <div
          class="assistant-chat-pane__header"
          :class="{'assistant-chat-pane__header--in-panel': headerTarget}"
        >
          <AssistantHistory
            v-if="switchable"
            ref="history"
            :thread-id="threadId"
            @select="emit('select', $event)"
            @new="emit('new')"
          />
          <p v-else class="assistant-chat-pane__title">{{ title }}</p>
          <div class="assistant-chat-pane__actions">
            <AssistantConversationMenu
              :thread-id="threadId"
              :title="title"
              :stored="stored"
              @renamed="refresh()"
              @deleted="onDeleted"
            />
            <craft-button
              v-if="minimizable && stored"
              type="button"
              size="small"
              icon="minus"
              :variant="ButtonVariant.Plain"
              :id="`${id}-minimize`"
              @click="emit('minimize')"
            ></craft-button>
            <craft-tooltip
              v-if="minimizable && stored"
              :for="`${id}-minimize`"
              invoker-relation="label"
            >
              {{ t('Minimize') }}
            </craft-tooltip>
            <craft-button
              v-if="closable"
              type="button"
              size="small"
              icon="xmark"
              :variant="ButtonVariant.Plain"
              :id="`${id}-close`"
              @click="emit('close')"
            ></craft-button>
            <craft-tooltip
              v-if="closable"
              :for="`${id}-close`"
              invoker-relation="label"
            >
              {{ t('Close') }}
            </craft-tooltip>
          </div>
        </div>
      </Teleport>
      <div
        v-if="!loaded"
        class="assistant-chat-pane__placeholder"
        role="status"
      >
        <span class="sr-only">{{ t('Loading…') }}</span>
        <PlaceholderShape class="assistant-chat-pane__placeholder-prompt" />
        <PlaceholderShape style="inline-size: 90%" />
        <PlaceholderShape style="inline-size: 75%" />
        <PlaceholderShape style="inline-size: 50%" />
        <PlaceholderShape class="assistant-chat-pane__placeholder-composer" />
      </div>
      <AssistantChat
        v-show="loaded"
        ref="chat"
        :key="threadId"
        :thread-id="threadId"
        :stored="conversations.mayBeStored(threadId)"
        @finish="onFinish"
        @ready="onReady"
      />
    </div>
    <ResizeHandle
      v-if="resizeEdge === 'block-end'"
      :resizer="resizer"
      :label="t('Resize chat')"
      :controls="`${id}-frame`"
    />
  </div>
</template>

<style scoped>
  /* As tall as the conversation, up to a cap, and its history scrolls past
     that. The popover is the viewport's height at most, too. */
  .assistant-chat-pane {
    position: relative;
    display: flex;
    flex-direction: column;
    inline-size: min(calc(420rem / 16), calc(100vw - var(--c-spacing-lg) * 2));
    max-block-size: calc(
      100dvh - var(--cp-rail-width, 0px) - var(--c-spacing-lg) * 2
    );
  }

  .assistant-chat-pane__frame {
    display: flex;
    flex: 0 1 auto;
    flex-direction: column;
    min-block-size: 0;
    max-block-size: var(--assistant-chat-pane-height, calc(500rem / 16));
  }

  .assistant-chat-pane--in-panel {
    flex: 1;
    min-block-size: 0;
    inline-size: auto;
    max-block-size: none;
  }

  .assistant-chat-pane--in-panel .assistant-chat-pane__frame {
    flex: 1;
    max-block-size: none;
  }

  .assistant-chat-pane__header {
    display: flex;
    align-items: center;
    gap: var(--c-spacing-sm);
    flex: none;
    padding-block: var(--c-spacing-sm);
    padding-inline: var(--c-spacing-md) var(--c-spacing-sm);
    border-block-end: 1px solid var(--c-color-border-quiet);
  }

  /* Beside the panel's own heading and close button. */
  .assistant-chat-pane__header--in-panel {
    flex: 0 1 auto;
    min-inline-size: 0;
    padding: 0;
    border: none;
  }

  /* At the end, after the title or the chat history menu. */
  .assistant-chat-pane__actions {
    display: flex;
    flex: none;
    align-items: center;
    gap: var(--c-spacing-xs);
    margin-inline-start: auto;
  }

  /* All as wide as each other, the action menu's too, so their icons are
     evenly spaced. */
  .assistant-chat-pane__actions :deep(craft-button) {
    inline-size: var(--c-size-control-sm);
  }

  .assistant-chat-pane__placeholder {
    display: flex;
    flex: 1;
    flex-direction: column;
    gap: var(--c-spacing-md);
    padding: var(--c-spacing-lg);
  }

  .assistant-chat-pane__placeholder-prompt {
    align-self: flex-end;
    inline-size: 60%;
    block-size: calc(32rem / 16);
    margin-block-end: var(--c-spacing-sm);
    border-radius: var(--c-radius-lg);
  }

  .assistant-chat-pane__placeholder-composer {
    block-size: calc(80rem / 16);
    margin-block-start: var(--c-spacing-lg);
    border-radius: var(--c-radius-lg);
  }

  .assistant-chat-pane__title {
    margin: 0;
    min-inline-size: 0;
    overflow: hidden;
    font-weight: 600;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
</style>
