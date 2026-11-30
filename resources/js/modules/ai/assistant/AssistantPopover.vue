<script setup lang="ts">
  /**
   * Ask AI, mounted once in the page shell: the current conversation, with the
   * chat history menu that switches conversations. On a page, it's in a
   * popover that opens from the Ask AI button. While an element editor is
   * open, such as in a slideout or Live Preview, it's a panel of the editor's
   * details column instead, its tab pinned to the bottom of the rail, as long
   * as the editor has panels of its own to show the rail for.
   *
   * There's one chat, which moves between them, and it stays mounted once
   * it's opened, so a reply on its way carries on while it's closed. The
   * popover waits for the chat to load, its conversation's messages and all,
   * before it opens, with a spinner on its button meanwhile.
   *
   * Minimizing its conversation, from the footer's popover, moves it to the
   * global footer, and Ask AI starts a new one. The header bar's popover,
   * below `lg`, and its panel in an editor have no Minimize. A minimized conversation that's opened in Ask AI again,
   * such as from the chat history menu, leaves the footer, so each
   * conversation is in one place.
   */
  import {t} from '@craftcms/ui';
  import {uuid} from '@/common/craft/strings';
  import {useShortcut} from '@/common/shortcuts';
  import {firstFocusableWithin} from '@/common/utils/dom';
  import {registerActions} from '@/modules/command-palette/registry';
  import {isModifierKey, matchesKeyboardEvent} from '@tanstack/hotkeys';
  import {useEventListener} from '@vueuse/core';
  import {
    computed,
    nextTick,
    onBeforeUnmount,
    shallowRef,
    useTemplateRef,
    watch,
    watchEffect,
  } from 'vue';
  import ScreenPanel from '@/common/components/ScreenPanel.vue';
  import AssistantChatPane from './AssistantChatPane.vue';
  import {
    ASK_AI,
    ASSISTANT_PANEL_ID,
    assistantEditorPanels,
    holdOpenForDialog,
    keepEscapeInside,
    useAssistantPopover,
    useAssistantThread,
    useMinimizedChats,
  } from './assistant';
  import {useCrafty} from './crafty';
  import {useConversations} from './history';

  const popover = useAssistantPopover();
  const threadId = useAssistantThread();
  const conversations = useConversations();
  const minimized = useMinimizedChats();
  const pane = useTemplateRef<InstanceType<typeof AssistantChatPane>>('pane');
  const popoverBody = useTemplateRef<HTMLElement>('popoverBody');
  const panelBody = useTemplateRef<HTMLElement>('panelBody');
  const panelHeader = useTemplateRef<HTMLElement>('panelHeader');

  // The footer's minimized chats' titles.
  void conversations.refresh();

  /**
   * Whether it opens from the global footer's button, from `lg` up, rather
   * than the header bar's below that, where there's no footer to minimize
   * a conversation to.
   */
  const inFooter = computed(
    () => !!popover.anchor.value?.closest('.cp-global-footer')
  );

  /** Above the footer's button, and below the header bar's. */
  const placement = computed(() => (inFooter.value ? 'top-end' : 'bottom-end'));

  /**
   * The editor whose column Ask AI is a panel of: the latest open one, once
   * it has panels of its own, so Ask AI never brings out a rail by itself.
   */
  const panelScreen = computed(() => {
    const screen = assistantEditorPanels.value;

    return screen?.panels.value.some(({id}) => id !== ASSISTANT_PANEL_ID)
      ? screen
      : null;
  });
  const inPanel = computed(() => panelScreen.value !== null);
  /** Whether Ask AI's panel is the one open in the editor's column. */
  const panelOpen = computed(
    () => panelScreen.value?.openPanelId.value === ASSISTANT_PANEL_ID
  );

  /**
   * Whether opening should move focus to the message box. Crafty opens the
   * chat while someone's typing, and leaves focus where it is.
   */
  let focusOnShow = true;

  /** Moves focus to the message box, once the chat has loaded. */
  async function focusChat(): Promise<void> {
    if (!focusOnShow) {
      focusOnShow = true;
      return;
    }

    await nextTick();
    pane.value?.focus();
  }

  /**
   * Where focus was when it opened from the keyboard shortcut, the command
   * palette or a page, rather than from its button, such as a field in a
   * slideout, which is where it goes back to when it closes.
   */
  let returnTo: HTMLElement | null = null;

  /** Whether it's been opened, which keeps the chat mounted from then on. */
  const started = shallowRef(false);

  /** Whether the chat has loaded, with its conversation's messages. */
  const ready = shallowRef(false);
  watch(threadId, () => (ready.value = false));

  /**
   * Whether the chat can show without waiting: it has loaded, or its
   * conversation has no stored messages to wait for, so it shows the empty
   * state.
   */
  const canShow = computed(
    () => ready.value || !conversations.mayBeStored(threadId.value)
  );

  /**
   * Whether the popover shows: once Ask AI is open and the chat can show.
   * Switching conversations while it's open keeps it open.
   */
  const showing = shallowRef(false);
  watch(
    [() => popover.isOpen.value && !inPanel.value, canShow],
    ([wanted, isReady]) => {
      if (!wanted) {
        showing.value = false;
      } else if (isReady && !showing.value) {
        showing.value = true;
        void focusChat();
      }
    }
  );
  watchEffect(() => {
    popover.loading.value =
      popover.isOpen.value && !inPanel.value && !showing.value;
  });
  watch(
    popover.isOpen,
    (isOpen) => {
      started.value ||= isOpen;

      // In an editor, open or close its panel to match.
      const screen = panelScreen.value;
      if (screen && isOpen !== panelOpen.value) {
        if (isOpen) {
          screen.open(ASSISTANT_PANEL_ID, {withFocus: false});
        } else {
          screen.close(ASSISTANT_PANEL_ID, {returnFocus: false});
        }
      }

      if (isOpen) {
        const active = document.activeElement;
        returnTo =
          active instanceof HTMLElement &&
          active !== document.body &&
          active !== popover.anchor.value
            ? active
            : null;

        // The popover's waits for it to show.
        if (inPanel.value) {
          void focusChat();
        }
      }
    },
    {immediate: true}
  );

  // Opening the panel from its tab opens Ask AI, and closing it closes it.
  watch(panelOpen, (open) => {
    if (open) {
      popover.show();
    } else if (inPanel.value && popover.isOpen.value) {
      popover.openId.value = null;
    }
  });

  // Ask AI doesn't follow from a page into an editor that opens, or back out
  // of one that closes, which would open it where nobody asked for it.
  watch(panelScreen, (screen, previous) => {
    if (screen !== previous && popover.isOpen.value && !panelOpen.value) {
      popover.openId.value = null;
    }
  });

  /** Once it's closed, focus the popover sent to its button goes back instead. */
  function onAfterHide(): void {
    const target = returnTo;
    returnTo = null;

    if (
      target?.isConnected &&
      document.activeElement === popover.anchor.value
    ) {
      target.focus();
    }
  }

  // Ask AI's conversation is never minimized too.
  watch(threadId, (id) => minimized.remove(id), {immediate: true});

  /** Moves the conversation to the footer, closes, and starts a new one. */
  function minimize(): void {
    minimized.minimize(threadId.value);
    void conversations.refresh();

    // The Minimize button goes with the conversation, so focus goes to Ask
    // AI's button, and once the popover's hidden, on to where it was before
    // Ask AI opened.
    popover.anchor.value?.focus();
    popover.openId.value = null;
    threadId.value = uuid();
  }

  /** Switches to a conversation, or a new one, and moves focus to its message box. */
  async function switchTo(id: string): Promise<void> {
    threadId.value = id;
    await nextTick();
    void focusChat();
    void conversations.refresh();
  }

  useCrafty(async (id) => {
    threadId.value = id;
    focusOnShow = popover.isOpen.value;
    popover.show();
    await nextTick();
    await pane.value?.refresh();
  });

  // The palette's way in, wherever the button is.
  onBeforeUnmount(
    registerActions(() => [
      {
        id: 'ask-ai',
        label: t('Ask AI'),
        icon: 'sparkles',
        keywords: 'assistant chat',
        shortcut: 'Mod+I',
        run: popover.show,
      },
    ]).unregister
  );

  /** The chat's message box, wherever it is. */
  function messageBox(): HTMLElement | null {
    const root = pane.value?.$el as Element | undefined;

    return (
      root?.querySelector?.<HTMLElement>('.assistant-chat__message-box') ?? null
    );
  }

  /**
   * Where Cmd+I last sent focus, to the message box, with its selection then,
   * and where focus was before, until the user types, clicks, or moves focus.
   * `pending` while the message box is on its way, such as when the chat
   * first loads.
   */
  let arrival: {
    input: HTMLElement | 'pending';
    selection?: string;
    returnTo: Element | null;
  } | null = null;

  /** The text cursor or selection in a text control, to tell whether it moved. */
  function selectionOf(target: Element | null): string {
    return target instanceof HTMLTextAreaElement ||
      target instanceof HTMLInputElement
      ? `${target.selectionStart}:${target.selectionEnd}`
      : '';
  }

  /**
   * Cmd+I (Ctrl+I elsewhere) opens Ask AI and moves focus to its message box.
   * A focused editor that has a use for the keys — a rich text field's italic
   * command — handles them first and cancels them, so they're left alone
   * then, as they are in the message box itself.
   */
  useShortcut(
    'Mod+I',
    () => {
      arrival = {input: 'pending', returnTo: document.activeElement};

      if (popover.isOpen.value) {
        // An open popover doesn't move focus again when it's shown.
        const box = messageBox();
        if (box && !box.contains(document.activeElement)) {
          firstFocusableWithin(box)?.focus();
        }
      } else {
        popover.show();
      }
    },
    {description: () => t('Ask AI'), ignoreInputs: false}
  );

  useEventListener(document, 'focusin', (event) => {
    if (!arrival) {
      return;
    }

    if (arrival.input !== 'pending') {
      if (event.target !== arrival.input) {
        arrival = null;
      }
    } else if (
      event.target instanceof HTMLElement &&
      event.target.closest('.assistant-chat__message-box')
    ) {
      arrival.input = event.target;
      arrival.selection = selectionOf(event.target);
    }
  });

  for (const type of ['pointerdown', 'input'] as const) {
    useEventListener(window, type, () => (arrival = null), {capture: true});
  }

  /**
   * Pressing Cmd+I again, straight after it moved focus to the message box,
   * closes Ask AI and sends focus back where it was, ahead of the message
   * box's italic command. Once the user types or moves the cursor, the keys
   * are the italic command again.
   */
  useEventListener(
    window,
    'keydown',
    (event: KeyboardEvent) => {
      if (!arrival || isModifierKey(event.key)) {
        return;
      }

      const {input, selection, returnTo} = arrival;
      arrival = null;

      if (
        input !== document.activeElement ||
        selection !== selectionOf(input) ||
        !matchesKeyboardEvent(event, 'Mod+I')
      ) {
        return;
      }

      event.preventDefault();
      event.stopImmediatePropagation();

      // Back where it was, or else to the button, as the popover would.
      const target =
        returnTo instanceof HTMLElement &&
        returnTo !== document.body &&
        returnTo.isConnected
          ? returnTo
          : popover.anchor.value;

      target?.focus();
      popover.openId.value = null;
    },
    {capture: true}
  );

  /**
   * Its button opens Ask AI, which opens the popover once the chat has
   * loaded, or calls that off while it's still loading.
   */
  function onBeforeShow(event: Event): void {
    if (showing.value) {
      return;
    }

    event.preventDefault();
    popover.toggle();
  }

  function onShow(): void {
    popover.openId.value = ASK_AI;
  }

  function onHide(): void {
    if (popover.isOpen.value && !inPanel.value) {
      popover.openId.value = null;
    }
  }
</script>

<template>
  <craft-popover
    class="assistant-popover"
    :anchor="popover.anchor.value ?? undefined"
    :open="showing"
    :placement="placement"
    @craft-before-show.self="onBeforeShow"
    @craft-before-hide.self="holdOpenForDialog"
    @keydown="keepEscapeInside"
    @craft-show.self="onShow"
    @craft-hide.self="onHide"
    @craft-after-hide.self="onAfterHide"
  >
    <div ref="popoverBody" slot="content"></div>
  </craft-popover>
  <!-- Out of every rail while no editor's open, keeping its place for the
    chat. -->
  <ScreenPanel
    :id="ASSISTANT_PANEL_ID"
    :screen="panelScreen"
    :label="t('Ask AI')"
    icon="sparkles"
    icon-color="var(--c-color-violet-fill-loud)"
    :order="Infinity"
    at-rail-end
    scrolls-itself
    unlisted-in-palette
    :initial-focus="() => pane?.focusTarget()"
  >
    <div ref="panelBody" class="assistant-popover__panel-body"></div>
    <template #header-actions>
      <div ref="panelHeader" class="assistant-popover__panel-header"></div>
    </template>
  </ScreenPanel>
  <Teleport v-if="started" :to="inPanel ? panelBody : popoverBody" defer>
    <AssistantChatPane
      ref="pane"
      :thread-id="threadId"
      switchable
      :minimizable="inFooter && !inPanel"
      :resize-edge="
        inPanel ? undefined : inFooter ? 'block-start' : 'block-end'
      "
      :header-target="inPanel ? panelHeader : null"
      @select="switchTo"
      @new="switchTo(uuid())"
      @deleted="switchTo(uuid())"
      @ready="ready = true"
      @minimize="minimize"
    />
  </Teleport>
</template>

<style scoped>
  .assistant-popover__panel-body {
    display: flex;
    flex: 1;
    flex-direction: column;
    min-block-size: 0;
  }

  .assistant-popover__panel-header {
    display: flex;
    align-items: center;
    min-inline-size: 0;
  }

  .assistant-popover::part(popup) {
    /* As wide as the chat, and the chat's composer fades into its color. */
    max-inline-size: none;
    padding: 0;
    --cp-details-bg: var(--c-surface-overlay);
    /* Edged like the content pane, with a ring rather than a border. The
       outline shows in forced colors, which drop the shadow. */
    border: none;
    outline: 1px solid transparent;
    box-shadow:
      0 0 0 1px var(--c-color-neutral-border-quiet),
      var(--c-shadow-overlay);
  }
</style>
