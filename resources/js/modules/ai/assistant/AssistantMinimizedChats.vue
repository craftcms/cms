<script setup lang="ts">
  /**
   * The conversations minimized to the global footer, as buttons beside Ask
   * AI, the latest minimized beside it. Each opens its conversation in a
   * popover of its own, without the chat history menu, whose Minimize hides
   * it again and whose Close takes it out of the footer. Its chat stays
   * mounted once it's opened, so a reply on its way carries on while it's
   * hidden. The first time, the popover waits for the chat to load, with a
   * spinner in place of the button's sparkle meanwhile.
   *
   * As many as fit beside Ask AI show, and the rest are left out until
   * there's room for them. They're still in the chat history menu.
   */
  import {ButtonVariant} from '@craftcms/ui';
  import {t} from '@craftcms/ui';
  import {useResizeObserver} from '@vueuse/core';
  import {
    computed,
    nextTick,
    reactive,
    shallowRef,
    useTemplateRef,
    watch,
  } from 'vue';
  import AssistantChatPane from './AssistantChatPane.vue';
  import {
    holdOpenForDialog,
    keepEscapeInside,
    useAssistantPopover,
    useMinimizedChats,
  } from './assistant';
  import {useConversations} from './history';

  const popover = useAssistantPopover();
  const minimized = useMinimizedChats();
  const conversations = useConversations();

  /** Oldest first, so the latest is beside Ask AI. */
  const chats = computed(() =>
    minimized.ids.value.flatMap(
      (id) =>
        conversations.conversations.value.find((item) => item.id === id) ?? []
    )
  );

  // One deleted elsewhere, such as in another tab, leaves the footer.
  watch(
    [conversations.loaded, conversations.conversations],
    ([loaded, all]) => {
      if (loaded) {
        minimized.keepOnly(all.map(({id}) => id));
      }
    },
    {immediate: true}
  );

  const list = useTemplateRef<HTMLElement>('list');
  /** Each conversation's item, by its id, to measure. */
  const items = reactive(new Map<string, HTMLElement>());

  function setItem(id: string, element: unknown): void {
    if (element instanceof HTMLElement) {
      items.set(id, element);
    } else {
      items.delete(id);
    }
  }

  /** How many of the latest minimized conversations fit beside Ask AI. */
  const fitting = shallowRef(Infinity);

  /**
   * Counts the conversations that fit in the list's room, the latest first.
   * Those that don't are still measured, as they keep their size while
   * they're left out.
   */
  function measure(): void {
    const element = list.value;

    if (!element) {
      return;
    }

    const room = element.clientWidth;
    const gap = parseFloat(getComputedStyle(element).columnGap) || 0;
    let used = 0;
    let count = 0;

    for (const {id} of [...chats.value].reverse()) {
      const width = items.get(id)?.offsetWidth ?? 0;
      const next = used + (count ? gap : 0) + width;

      if (next > room) {
        break;
      }

      used = next;
      count++;
    }

    fitting.value = count;
  }

  useResizeObserver(
    () => [list.value, ...items.values()].filter((e) => e !== null),
    measure
  );
  watch(chats, () => nextTick(measure));

  /**
   * Whether a conversation's button is left out for lack of room. One whose
   * popover is open, or about to be, stays.
   */
  function leftOut(id: string, index: number): boolean {
    return (
      index < chats.value.length - fitting.value &&
      popover.openId.value !== id &&
      pending.value !== id
    );
  }

  /** The conversations that have been opened, whose chats stay mounted. */
  const started = reactive(new Set<string>());
  /** The conversations whose chats have loaded. */
  const ready = reactive(new Set<string>());
  /** The conversation waiting for its chat to load before its popover opens. */
  const pending = shallowRef<string | null>(null);
  /** Each opened conversation's pane, by its id. */
  const panes = new Map<string, InstanceType<typeof AssistantChatPane>>();

  function setPane(id: string, pane: unknown): void {
    if (pane) {
      panes.set(id, pane as InstanceType<typeof AssistantChatPane>);
    } else {
      panes.delete(id);
    }
  }

  /** Loads a conversation's chat before its popover opens, the first time. */
  function onBeforeShow(id: string, event: Event): void {
    if (ready.has(id)) {
      return;
    }

    event.preventDefault();
    started.add(id);
    pending.value = id;
  }

  function onReady(id: string): void {
    ready.add(id);

    if (pending.value === id) {
      pending.value = null;
      popover.openId.value = id;
    }
  }

  // Another popover opening first, such as Ask AI's, calls the wait off.
  watch(popover.openId, (id) => {
    if (id !== null) {
      pending.value = null;
    }
  });

  /** Opens a conversation's popover, which moves focus to its message box. */
  async function onShow(id: string): Promise<void> {
    popover.openId.value = id;
    started.add(id);
    await nextTick();
    panes.get(id)?.focus();
  }

  function onHide(id: string): void {
    if (popover.openId.value === id) {
      popover.openId.value = null;
    }
  }

  /** Its button goes, so its popover closes first. */
  function forget(id: string): void {
    onHide(id);
    started.delete(id);
    ready.delete(id);
  }

  /**
   * Takes a conversation out of the footer, and focus goes to Ask AI's
   * button, once its own button, where its popover would send it, has gone.
   */
  async function close(id: string): Promise<void> {
    forget(id);
    minimized.remove(id);
    await nextTick();
    popover.anchor.value?.focus();
  }

  function onDeleted(id: string): void {
    forget(id);
    minimized.remove(id);
  }
</script>

<template>
  <ul ref="list" class="assistant-minimized-chats">
    <li
      v-for="(conversation, index) in chats"
      :key="conversation.id"
      :ref="(element) => setItem(conversation.id, element)"
      :class="{
        'assistant-minimized-chats__item--left-out': leftOut(
          conversation.id,
          index
        ),
      }"
    >
      <craft-popover
        class="assistant-minimized-chats__popover"
        placement="top-end"
        :open="popover.openId.value === conversation.id"
        @craft-before-show.self="onBeforeShow(conversation.id, $event)"
        @craft-before-hide.self="holdOpenForDialog"
        @keydown="keepEscapeInside"
        @craft-show.self="onShow(conversation.id)"
        @craft-hide.self="onHide(conversation.id)"
      >
        <craft-button
          slot="invoker"
          type="button"
          size="small"
          :variant="ButtonVariant.Plain"
          class="assistant-minimized-chats__button"
        >
          <craft-spinner
            v-if="pending === conversation.id"
            slot="prefix"
            class="assistant-minimized-chats__icon"
            :label="t('Loading…')"
          ></craft-spinner>
          <craft-icon
            v-else
            slot="prefix"
            name="sparkles"
            class="assistant-minimized-chats__icon"
          ></craft-icon>
          <span class="assistant-minimized-chats__title">{{
            conversation.title
          }}</span>
        </craft-button>
        <div slot="content">
          <AssistantChatPane
            v-if="started.has(conversation.id)"
            :ref="(pane) => setPane(conversation.id, pane)"
            :thread-id="conversation.id"
            minimizable
            closable
            resize-edge="block-start"
            @deleted="onDeleted(conversation.id)"
            @ready="onReady(conversation.id)"
            @minimize="onHide(conversation.id)"
            @close="close(conversation.id)"
          />
        </div>
      </craft-popover>
    </li>
  </ul>
</template>

<style scoped>
  /* Takes the room beside Ask AI, which its buttons fill from the end. */
  .assistant-minimized-chats {
    position: relative;
    display: flex;
    flex: 1 1 auto;
    align-items: center;
    justify-content: flex-end;
    min-inline-size: 0;
    margin: 0;
    padding: 0;
    list-style: none;
  }

  /* Each at its own width, which is what's measured. */
  .assistant-minimized-chats li {
    flex: none;
  }

  /* Out of the way and out of reach, but still measured. */
  .assistant-minimized-chats__item--left-out {
    position: absolute;
    inset-inline-end: 0;
    visibility: hidden;
  }

  .assistant-minimized-chats__popover::part(popup) {
    /* As wide as the chat, and the chat's composer fades into its color. */
    max-inline-size: none;
    padding: 0;
    --cp-details-bg: var(--c-surface-overlay);
    /* As Ask AI's popover is edged. */
    border: none;
    outline: 1px solid transparent;
    box-shadow:
      0 0 0 1px var(--c-color-neutral-border-quiet),
      var(--c-shadow-overlay);
  }

  .assistant-minimized-chats__button {
    max-inline-size: calc(200rem / 16);
    color: var(--cp-chrome-text-color);

    &::part(content) {
      min-inline-size: 0;
    }
  }

  /* Quieter than Ask AI's, beside them. */
  .assistant-minimized-chats__icon {
    --c-icon-size: var(--cp-chrome-icon-size, 1em);
    color: var(--c-text-quiet);
  }

  .assistant-minimized-chats__title {
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }

  /* In the icon's box, as wide as an icon is, so the button keeps its width,
     with the circle centered in it rather than on a line of text. */
  craft-spinner.assistant-minimized-chats__icon {
    --size: var(--c-icon-size);
    display: inline-flex;
    align-items: center;
    justify-content: center;
    inline-size: calc(var(--c-icon-size) * 1.25);
    block-size: var(--c-icon-size);
  }
</style>
