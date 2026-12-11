<script setup lang="ts">
  /**
   * The conversations minimized to the global footer, as buttons beside Ask
   * AI, the latest minimized beside it. Each opens its conversation in a
   * popover of its own, without the chat history menu, whose Minimize hides
   * it again and whose Close takes it out of the footer. Its chat stays
   * mounted once it's opened, so a reply on its way carries on while it's
   * hidden. The first time, the popover opens straight away, with placeholder
   * shapes until the chat has loaded.
   *
   * They all show. When there isn't room for them beside Ask AI, they scroll
   * sideways, the latest in view to start with, and fade out at an edge with
   * more of them past it.
   */
  import {ButtonVariant} from '@craftcms/ui';
  import {useEventListener, useResizeObserver, useScroll} from '@vueuse/core';
  import {computed, nextTick, reactive, useTemplateRef, watch} from 'vue';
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
  const {arrivedState, measure} = useScroll(list);

  // Which edges have more past them changes with the list's room and its
  // conversations, not only as it scrolls. One that was scrolled to its end,
  // or had room for them all, keeps the latest in view as it narrows.
  useResizeObserver(list, () => {
    const atEnd = arrivedState.right;
    measure();

    if (atEnd && !arrivedState.right) {
      showLatest();
    }
  });
  watch(chats, () => nextTick(measure), {flush: 'post'});

  /** How far the list fades out at an edge with more of it past that edge. */
  const FADE = 'calc(24rem / 16)';

  // useScroll's left and right are the start and end, in either direction.
  // Past the end, where the list runs under Ask AI's padding, it fades out
  // as far short of Ask AI's sparkle as it does of what's before it.
  const fades = computed(() => ({
    '--_fade-start': arrivedState.left ? '0px' : FADE,
    '--_fade-end': arrivedState.right ? '0px' : FADE,
    '--_fade-end-gap': arrivedState.right ? '0px' : 'var(--_room)',
  }));

  /** Brings the latest, beside Ask AI, into view. */
  function showLatest(): void {
    list.value?.lastElementChild?.scrollIntoView({
      block: 'nearest',
      inline: 'end',
    });
  }

  // One minimized while the footer's full comes into view beside Ask AI.
  watch(
    () => chats.value.length,
    async (count, previous) => {
      if (count > (previous ?? 0)) {
        await nextTick();
        showLatest();
      }
    },
    {immediate: true, flush: 'post'}
  );

  // A mouse wheel, which scrolls up and down, scrolls them sideways.
  useEventListener(
    list,
    'wheel',
    (event: WheelEvent) => {
      const element = list.value;

      if (
        element &&
        element.scrollWidth > element.clientWidth &&
        Math.abs(event.deltaY) > Math.abs(event.deltaX)
      ) {
        event.preventDefault();
        element.scrollLeft += event.deltaY;
      }
    },
    {passive: false}
  );

  /** The conversations that have been opened, whose chats stay mounted. */
  const started = reactive(new Set<string>());
  /** Each opened conversation's pane, by its id. */
  const panes = new Map<string, InstanceType<typeof AssistantChatPane>>();

  function setPane(id: string, pane: unknown): void {
    if (pane) {
      panes.set(id, pane as InstanceType<typeof AssistantChatPane>);
    } else {
      panes.delete(id);
    }
  }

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
  <ul ref="list" class="assistant-minimized-chats" :style="fades">
    <li v-for="conversation in chats" :key="conversation.id">
      <craft-popover
        class="assistant-minimized-chats__popover"
        placement="top-end"
        :open="popover.openId.value === conversation.id"
        @craft-before-show.self="started.add(conversation.id)"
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
            @minimize="onHide(conversation.id)"
            @close="close(conversation.id)"
          />
        </div>
      </craft-popover>
    </li>
  </ul>
</template>

<style scoped>
  /* Takes the room beside Ask AI, which its buttons fill from the end, and
     scrolls past it. The padding, which the margin takes back, keeps focus
     rings clear of the scroll's clipping. */
  .assistant-minimized-chats {
    --_room: calc(4rem / 16);
    display: flex;
    flex: 1 1 auto;
    align-items: center;
    min-inline-size: 0;
    margin: calc(var(--_room) * -1);
    padding: var(--_room);
    scroll-padding-inline: var(--_room);
    overflow-x: auto;
    overscroll-behavior-x: contain;
    scrollbar-width: none;
    list-style: none;
    mask-image: linear-gradient(
      var(--_fade-direction, to right),
      transparent,
      #000 var(--_fade-start, 0px),
      #000 calc(100% - var(--_fade-end-gap, 0px) - var(--_fade-end, 0px)),
      transparent calc(100% - var(--_fade-end-gap, 0px))
    );
  }

  .assistant-minimized-chats:dir(rtl) {
    --_fade-direction: to left;
  }

  .assistant-minimized-chats li {
    flex: none;
  }

  .assistant-minimized-chats li:first-child {
    margin-inline-start: auto;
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

  /* As quiet as Craft's version, across the footer. */
  .assistant-minimized-chats__button {
    --c-color-neutral-on-quiet: var(--c-text-quiet);
    max-inline-size: calc(200rem / 16);

    &::part(content) {
      min-inline-size: 0;
    }
  }

  .assistant-minimized-chats__title {
    font-size: var(--c-text-sm);
    overflow: hidden;
    text-overflow: ellipsis;
    white-space: nowrap;
  }
</style>
