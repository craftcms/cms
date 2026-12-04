import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/popover/popover';
import {actionClient} from '@craftcms/ui';
import type {LitElement} from 'lit';
import {detectPlatform} from '@tanstack/hotkeys';
import {
  createApp,
  defineComponent,
  h,
  nextTick,
  onBeforeUnmount,
  onMounted,
  provide,
  useTemplateRef,
} from 'vue';
import {
  afterEach,
  beforeEach,
  expect,
  it,
  onTestFinished,
  vi,
} from 'vite-plus/test';
import DetailsPanels from '@/common/components/DetailsPanels.vue';
import ScreenPanel from '@/common/components/ScreenPanel.vue';
import {
  ScreenPanelsKey,
  createScreenPanels,
} from '@/common/composables/screenPanels';
import {prefixedKey} from '@/common/composables/useStorage';
import {registerShortcut} from '@/common/shortcuts';
import AssistantPopover from './AssistantPopover.vue';
import AssistantMinimizedChats from './AssistantMinimizedChats.vue';
import AssistantToggle from './AssistantToggle.vue';
import {
  registerAssistantScreen,
  useAssistantPopover,
  useAssistantThread,
  useMinimizedChats,
} from './assistant';
import {useConversations} from './history';

vi.mock('@craftcms/ui', async () => ({
  ...(await vi.importActual('@craftcms/ui')),
  t: (message: string) => message,
}));
vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => ({props: {craft: {currentUser: {id: 1}}}}),
}));

/** Whether Ask AI's conversation is stored, as its chat history menu says. */
const history = vi.hoisted(() => ({stored: false}));

const chat = vi.hoisted(() => ({
  italic: () => {},
  /** Resolves once the chat's stored messages are in. */
  loaded: Promise.resolve(),
  /** How tall its conversation is, in px, or its own height without one. */
  height: null as number | null,
}));

// The pane loads the chat on demand, and Vue's async loader only unwraps
// `default` from what it can tell is a module.
vi.mock('./AssistantChat.vue', () => ({
  __esModule: true,
  default: defineComponent({
    props: {threadId: String},
    emits: ['ready'],
    setup: (props, {expose, emit}) => {
      const input = useTemplateRef<HTMLTextAreaElement>('input');
      const history = useTemplateRef<HTMLElement>('history');
      expose({
        focus: () => input.value?.focus(),
        focusTarget: () => input.value,
        overflow: () =>
          history.value
            ? history.value.scrollHeight - history.value.clientHeight
            : 0,
      });

      onMounted(async () => {
        await chat.loaded;
        emit('ready');
      });

      // The message box's Markdown field has an italic command on the same keys.
      onMounted(() => {
        const {unregister} = registerShortcut('Mod+I', () => chat.italic(), {
          target: input.value!,
          stopPropagation: true,
        });
        onBeforeUnmount(unregister);
      });

      return () =>
        h(
          'div',
          {
            class: 'chat',
            'data-thread': props.threadId,
            style: {
              display: 'flex',
              flexDirection: 'column',
              flex: 1,
              minBlockSize: 0,
            },
          },
          [
            h(
              'div',
              {ref: 'history', style: {overflowY: 'auto', minBlockSize: 0}},
              chat.height === null
                ? []
                : [h('div', {style: {blockSize: `${chat.height}px`}})]
            ),
            h('div', {class: 'assistant-chat__message-box'}, [
              h('textarea', {ref: 'input'}),
            ]),
          ]
        );
    },
  }),
}));
vi.mock('./AssistantHistory.vue', () => ({
  default: defineComponent({
    setup: (_, {expose}) => {
      expose({
        refresh: () => {},
        title: history.stored ? 'Current chat' : 'New chat',
        stored: history.stored,
      });

      return () => h('div', {class: 'history-menu'});
    },
  }),
}));
vi.mock('./AssistantConversationMenu.vue', () => ({
  default: defineComponent({render: () => h('div')}),
}));

const CHAT_HEIGHT_KEY = prefixedKey('AiAssistant.chatHeight');

function conversation(id: string, title: string) {
  return {id, title, updatedAt: '2026-11-29T00:00:00Z'};
}

let unmount = () => {};

beforeEach(() => {
  // Latest first, as the server lists them.
  vi.spyOn(actionClient, 'get').mockResolvedValue({
    data: {
      groups: [
        {
          heading: 'Today',
          conversations: [
            conversation('current', 'Current chat'),
            conversation('a', 'Alpha'),
            conversation('b', 'Bravo'),
            conversation('c', 'Charlie'),
            conversation('d', 'Delta'),
          ],
        },
      ],
    },
  } as never);
  useAssistantThread().value = 'current';
  // Oldest first.
  useMinimizedChats().ids.value = ['c', 'b', 'a'];
});

afterEach(() => {
  unmount();
  useAssistantPopover().openId.value = null;
  useConversations().conversations.value = [];
  useConversations().loaded.value = false;
  useMinimizedChats().ids.value = [];
  history.stored = false;
  document.body.innerHTML = '';
  chat.italic = () => {};
  chat.loaded = Promise.resolve();
  chat.height = null;
  localStorage.removeItem(CHAT_HEIGHT_KEY);
  vi.restoreAllMocks();
});

/** Mounts the global footer's minimized chats and Ask AI, and Ask AI's popover. */
async function mount(): Promise<void> {
  const host = document.createElement('div');
  document.body.append(host);
  const app = createApp({
    render: () => [
      h('div', {class: 'cp-global-footer'}, [
        h(AssistantMinimizedChats),
        h(AssistantToggle, {labelled: true}),
      ]),
      h(AssistantPopover),
    ],
  });
  app.mount(host);
  unmount = () => app.unmount();
  await vi.waitFor(() =>
    expect(
      document.querySelectorAll('.assistant-minimized-chats > li')
    ).toHaveLength(3)
  );
}

function askAiButton(): HTMLElement {
  return document.getElementById('cp-assistant-toggle')!;
}

function askAiPopover(): HTMLElement & {open: boolean; placement: string} {
  return document.querySelector('.assistant-popover')!;
}

function messageBox(within: Element): HTMLTextAreaElement | null {
  return within.querySelector('.assistant-chat__message-box textarea');
}

function pressModI(): void {
  document.activeElement?.dispatchEvent(
    new KeyboardEvent('keydown', {
      key: 'i',
      code: 'KeyI',
      [detectPlatform() === 'mac' ? 'metaKey' : 'ctrlKey']: true,
      bubbles: true,
      cancelable: true,
    })
  );
}

it('opens Ask AI above its button in the footer, with focus in its message box', async () => {
  await mount();

  askAiButton().click();

  await vi.waitFor(() => {
    expect(askAiPopover().open).toBe(true);
    expect(document.activeElement).toBe(messageBox(askAiPopover()));
  });
  expect(askAiPopover().placement).toBe('top-end');
  // With the chat history menu, which switches conversations.
  expect(askAiPopover().querySelector('.history-menu')).not.toBeNull();
});

/** Holds the chat's stored messages back until the returned function is called. */
function holdChat(): () => void {
  let release = () => {};
  chat.loaded = new Promise((resolve) => (release = resolve));

  return release;
}

it('opens Ask AI’s popover straight away, with placeholder shapes until its chat has loaded', async () => {
  await mount();
  const release = holdChat();

  askAiButton().click();

  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));
  const placeholder = askAiPopover().querySelector(
    '.assistant-chat-pane__placeholder'
  );
  expect(placeholder?.getAttribute('role')).toBe('status');
  await vi.waitFor(() => expect(messageBox(askAiPopover())).not.toBeNull());
  expect(messageBox(askAiPopover())!.checkVisibility()).toBe(false);
  expect(askAiButton().querySelector('craft-spinner')).toBeNull();

  release();

  await vi.waitFor(() =>
    expect(document.activeElement).toBe(messageBox(askAiPopover()))
  );
  expect(
    askAiPopover().querySelector('.assistant-chat-pane__placeholder')
  ).toBeNull();
});

it('closes Ask AI with Cmd+I straight after Cmd+I opened it, sending focus back', async () => {
  await mount();
  chat.italic = vi.fn();
  const field = document.createElement('input');
  document.body.append(field);
  field.focus();

  pressModI();
  await vi.waitFor(() =>
    expect(document.activeElement).toBe(messageBox(askAiPopover()))
  );

  pressModI();
  await nextTick();

  expect(useAssistantPopover().isOpen.value).toBe(false);
  expect(document.activeElement).toBe(field);
  expect(chat.italic).not.toHaveBeenCalled();
});

it('keeps an Escape keydown in an open chat from reaching the page', async () => {
  await mount();
  askAiButton().click();
  await vi.waitFor(() =>
    expect(document.activeElement).toBe(messageBox(askAiPopover()))
  );
  // A slideout behind the chat closes on Escape's keydown at the body.
  const pageEscape = vi.fn();
  document.body.addEventListener('keydown', pageEscape);
  onTestFinished(() =>
    document.body.removeEventListener('keydown', pageEscape)
  );

  document.activeElement!.dispatchEvent(
    new KeyboardEvent('keydown', {
      key: 'Escape',
      bubbles: true,
      cancelable: true,
    })
  );
  document.activeElement!.dispatchEvent(
    new KeyboardEvent('keyup', {key: 'Escape', bubbles: true, cancelable: true})
  );

  await vi.waitFor(() => expect(askAiPopover().open).toBe(false));
  expect(pageEscape).not.toHaveBeenCalled();
});

it('keeps a chat open while a modal dialog is, such as the element picker it opened', async () => {
  await mount();
  askAiButton().click();
  await vi.waitFor(() =>
    expect(document.activeElement).toBe(messageBox(askAiPopover()))
  );

  const dialog = document.createElement('dialog');
  const button = document.createElement('button');
  dialog.append(button);
  document.body.append(dialog);
  dialog.showModal();
  button.focus();
  button.click();
  await new Promise((resolve) => setTimeout(resolve, 50));

  expect(askAiPopover().open).toBe(true);
  dialog.close();
});

it('offers the minimized conversations, the latest minimized beside Ask AI', async () => {
  await mount();

  expect(
    [...document.querySelectorAll('.assistant-minimized-chats > li')].map(
      (item) => item.textContent?.trim()
    )
  ).toEqual(['Charlie', 'Bravo', 'Alpha']);
});

it('opens a minimized conversation in its own popover, without the chat history menu', async () => {
  await mount();
  const button = [
    ...document.querySelectorAll<HTMLElement>(
      '.assistant-minimized-chats__button'
    ),
  ].find((candidate) => candidate.textContent?.includes('Bravo'))!;

  button.click();

  const popover = button.closest('craft-popover') as HTMLElement & {
    open: boolean;
  };
  await vi.waitFor(() => {
    expect(popover.open).toBe(true);
    expect(document.activeElement).toBe(messageBox(popover));
  });
  expect(popover.querySelector('.chat')?.getAttribute('data-thread')).toBe('b');
  expect(popover.querySelector('.history-menu')).toBeNull();
  expect(
    popover.querySelector('.assistant-chat-pane__title')?.textContent
  ).toBe('Bravo');
  // One chat's popover at a time.
  expect(askAiPopover().open).toBe(false);
});

/** A button in a chat's header, by its tooltip. */
function headerButton(within: Element, label: string): HTMLElement | null {
  const tooltip = [
    ...within.querySelectorAll('.assistant-chat-pane__actions craft-tooltip'),
  ].find((candidate) => candidate.textContent?.trim() === label);

  return tooltip ? document.getElementById(tooltip.getAttribute('for')!) : null;
}

/** Opens a minimized conversation's popover from its footer button. */
async function openMinimized(title: string) {
  const button = [
    ...document.querySelectorAll<HTMLElement>(
      '.assistant-minimized-chats__button'
    ),
  ].find((candidate) => candidate.textContent?.includes(title))!;
  const popover = button.closest('craft-popover') as HTMLElement & {
    open: boolean;
  };
  button.click();
  await vi.waitFor(() => expect(popover.open).toBe(true));

  return {button, popover};
}

function footerTitles(): (string | undefined)[] {
  return [
    ...document.querySelectorAll('.assistant-minimized-chats__title'),
  ].map((title) => title.textContent?.trim());
}

it('minimizes Ask AI’s conversation to the footer, and starts a new one', async () => {
  history.stored = true;
  await mount();
  askAiButton().click();
  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));

  headerButton(askAiPopover(), 'Minimize')!.click();

  await vi.waitFor(() => expect(askAiPopover().open).toBe(false));
  expect(useMinimizedChats().ids.value).toEqual(['c', 'b', 'a', 'current']);
  await vi.waitFor(() =>
    expect(footerTitles()).toEqual([
      'Charlie',
      'Bravo',
      'Alpha',
      'Current chat',
    ])
  );
  expect(useAssistantThread().value).not.toBe('current');
  // The Minimize button went with the conversation.
  expect(document.activeElement).toBe(askAiButton());
});

it('closes Ask AI’s popover with its Close button, sending focus back where it was', async () => {
  await mount();
  const field = document.createElement('input');
  document.body.append(field);
  field.focus();
  pressModI();
  await vi.waitFor(() =>
    expect(document.activeElement).toBe(messageBox(askAiPopover()))
  );

  headerButton(askAiPopover(), 'Close')!.click();

  await vi.waitFor(() => expect(askAiPopover().open).toBe(false));
  await vi.waitFor(() => expect(document.activeElement).toBe(field));
  expect(useAssistantPopover().isOpen.value).toBe(false);
});

it('leaves a conversation that isn’t stored without a Minimize button', async () => {
  await mount();
  askAiButton().click();
  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));
  await vi.waitFor(() =>
    expect(headerButton(askAiPopover(), 'Close')).not.toBeNull()
  );

  expect(headerButton(askAiPopover(), 'Minimize')).toBeNull();
});

it('hides a minimized conversation with Minimize, and takes it out of the footer with Close', async () => {
  await mount();
  const {button, popover} = await openMinimized('Bravo');

  headerButton(popover, 'Minimize')!.click();
  await vi.waitFor(() => expect(popover.open).toBe(false));
  expect(footerTitles()).toEqual(['Charlie', 'Bravo', 'Alpha']);

  button.click();
  await vi.waitFor(() => expect(popover.open).toBe(true));
  headerButton(popover, 'Close')!.click();

  await vi.waitFor(() => expect(footerTitles()).toEqual(['Charlie', 'Alpha']));
  expect(useMinimizedChats().ids.value).toEqual(['c', 'a']);
  await vi.waitFor(() => expect(document.activeElement).toBe(askAiButton()));
});

it('takes a minimized conversation out of the footer once it’s opened in Ask AI', async () => {
  await mount();

  useAssistantThread().value = 'b';

  await vi.waitFor(() => expect(footerTitles()).toEqual(['Charlie', 'Alpha']));
  expect(useMinimizedChats().ids.value).toEqual(['c', 'a']);
});

it('forgets minimized conversations that no longer exist', async () => {
  useMinimizedChats().ids.value = ['gone', 'a'];
  const host = document.createElement('div');
  document.body.append(host);
  const app = createApp({render: () => h(AssistantMinimizedChats)});
  app.mount(host);
  unmount = () => app.unmount();
  void useConversations().refresh();

  await vi.waitFor(() => expect(useMinimizedChats().ids.value).toEqual(['a']));
  expect(footerTitles()).toEqual(['Alpha']);
});

it('opens a minimized conversation’s popover straight away, with placeholder shapes until its chat has loaded', async () => {
  await mount();
  const release = holdChat();
  const button = document.querySelector<HTMLElement>(
    '.assistant-minimized-chats__button'
  )!;
  const popover = button.closest('craft-popover') as HTMLElement & {
    open: boolean;
  };
  expect(button.querySelector('craft-icon, craft-spinner')).toBeNull();

  button.click();

  await vi.waitFor(() => expect(popover.open).toBe(true));
  const placeholder = popover.querySelector(
    '.assistant-chat-pane__placeholder'
  );
  expect(placeholder?.getAttribute('role')).toBe('status');
  expect(placeholder?.textContent).toContain('Loading…');
  expect(placeholder?.querySelectorAll('.placeholder-shape').length).toBe(5);
  await vi.waitFor(() => expect(messageBox(popover)).not.toBeNull());
  expect(messageBox(popover)!.checkVisibility()).toBe(false);
  expect(button.querySelector('craft-spinner')).toBeNull();

  release();

  await vi.waitFor(() =>
    expect(document.activeElement).toBe(messageBox(popover))
  );
  expect(popover.querySelector('.assistant-chat-pane__placeholder')).toBeNull();
});

it('shows every minimized conversation, scrolling them beside Ask AI when there isn’t room, faded at an edge with more past it', async () => {
  await mount();
  useMinimizedChats().ids.value = ['d', 'c', 'b', 'a'];
  const footer = document.querySelector<HTMLElement>('.cp-global-footer')!;
  footer.style.display = 'flex';
  footer.style.width = '1200px';
  const list = document.querySelector<HTMLElement>(
    '.assistant-minimized-chats'
  )!;
  await vi.waitFor(() =>
    expect(footerTitles()).toEqual(['Delta', 'Charlie', 'Bravo', 'Alpha'])
  );
  const maskAt = (edge: 'start' | 'end') =>
    getComputedStyle(list).getPropertyValue(`--_fade-${edge}`).trim();
  expect(list.scrollWidth).toBe(list.clientWidth);
  await vi.waitFor(() =>
    expect([maskAt('start'), maskAt('end')]).toEqual(['0px', '0px'])
  );

  const latest = () => [...list.children].at(-1)!.getBoundingClientRect();
  const width = latest().width;
  footer.style.width = `${askAiButton().getBoundingClientRect().width + width * 1.5}px`;

  await vi.waitFor(() =>
    expect(list.scrollWidth).toBeGreaterThan(list.clientWidth)
  );
  list.lastElementChild!.scrollIntoView({block: 'nearest', inline: 'end'});
  await vi.waitFor(() => {
    expect(maskAt('start')).not.toBe('0px');
    expect(maskAt('end')).toBe('0px');
  });
  expect(latest().right).toBeLessThanOrEqual(
    list.getBoundingClientRect().right
  );
  expect(getComputedStyle(list).maskImage).not.toContain('100% - 4px');

  list.scrollLeft = 0;
  await vi.waitFor(() => {
    expect(maskAt('start')).toBe('0px');
    expect(maskAt('end')).not.toBe('0px');
  });
  expect(getComputedStyle(list).maskImage).toMatch(
    /rgba\(0, 0, 0, 0\) calc\(100% - 4px\)\)$/
  );

  list.dispatchEvent(
    new WheelEvent('wheel', {deltaY: 40, bubbles: true, cancelable: true})
  );
  expect(list.scrollLeft).toBeGreaterThan(0);
});

it('keeps the latest minimized conversation in view beside Ask AI as the footer narrows', async () => {
  await mount();
  const footer = document.querySelector<HTMLElement>('.cp-global-footer')!;
  footer.style.display = 'flex';
  footer.style.width = '1200px';
  const list = document.querySelector<HTMLElement>(
    '.assistant-minimized-chats'
  )!;
  const latest = () => list.lastElementChild!.getBoundingClientRect();
  await vi.waitFor(() => expect(list.scrollWidth).toBe(list.clientWidth));

  footer.style.width = `${askAiButton().getBoundingClientRect().width + latest().width * 1.5}px`;

  await vi.waitFor(() =>
    expect(list.scrollWidth).toBeGreaterThan(list.clientWidth)
  );
  await vi.waitFor(() =>
    expect(latest().right).toBeLessThanOrEqual(
      list.getBoundingClientRect().right + 1
    )
  );
  expect(list.scrollLeft).toBeGreaterThan(0);
});

it('scrolls a conversation minimized while the footer’s full into view beside Ask AI', async () => {
  history.stored = true;
  await mount();
  const footer = document.querySelector<HTMLElement>('.cp-global-footer')!;
  footer.style.display = 'flex';
  const list = document.querySelector<HTMLElement>(
    '.assistant-minimized-chats'
  )!;
  const width = [...list.children].at(-1)!.getBoundingClientRect().width;
  footer.style.width = `${askAiButton().getBoundingClientRect().width + width * 1.5}px`;
  await vi.waitFor(() =>
    expect(list.scrollWidth).toBeGreaterThan(list.clientWidth)
  );
  list.scrollLeft = 0;
  askAiButton().click();
  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));

  headerButton(askAiPopover(), 'Minimize')!.click();

  await vi.waitFor(() => expect(footerTitles().at(-1)).toBe('Current chat'));
  await vi.waitFor(() =>
    expect(
      [...list.children].at(-1)!.getBoundingClientRect().right
    ).toBeLessThanOrEqual(list.getBoundingClientRect().right + 1)
  );
  expect(list.scrollLeft).toBeGreaterThan(0);
});

/**
 * Opens an element editor's screen, with panels of its own if `withPanel`,
 * as a slideout does, or as a page does if `onPage`.
 */
async function openEditor({
  withPanel,
  onPage = false,
}: {
  withPanel: boolean;
  onPage?: boolean;
}) {
  const registry = createScreenPanels();
  const host = document.createElement('div');
  host.className = 'editor';
  document.body.append(host);
  const editor = createApp(
    defineComponent({
      setup() {
        provide(ScreenPanelsKey, registry);
        onBeforeUnmount(
          registerAssistantScreen(
            () => registry,
            true,
            () => !onPage
          )
        );

        return () => [
          h(DetailsPanels, {registry, idPrefix: 'editor'}),
          withPanel
            ? h(ScreenPanel, {id: 'info', label: 'Info', icon: 'info'}, () =>
                h('p', 'Info')
              )
            : null,
        ];
      },
    })
  );
  editor.mount(host);
  onTestFinished(() => editor.unmount());

  return {registry, close: () => editor.unmount()};
}

function askAiTab(): HTMLElement | null {
  return document.querySelector('.editor #editor-ai-assistant');
}

/** The footer along the bottom of the window, as it is in the control panel. */
function pinFooter(): void {
  chat.height ??= 1000;
  Object.assign(
    document.querySelector<HTMLElement>('.cp-global-footer')!.style,
    {position: 'fixed', insetInline: '0', insetBlockEnd: '0'}
  );
}

function chatPane(popover: Element): HTMLElement {
  return popover.querySelector('.assistant-chat-pane')!;
}

function resizeHandle(popover: Element): HTMLElement {
  return popover.querySelector('.resize-handle')!;
}

/**
 * Drags a resize handle by `dy` px, down for a positive one, after the pixel
 * it takes to start dragging.
 */
async function dragHandle(handle: HTMLElement, dy: number): Promise<void> {
  const rect = handle.getBoundingClientRect();
  const clientX = rect.left + rect.width / 2;
  const startY = rect.top + rect.height / 2 + Math.sign(dy);
  const pointer = {bubbles: true, pointerId: 1, isPrimary: true, clientX};

  handle.dispatchEvent(
    new PointerEvent('pointerdown', {
      ...pointer,
      button: 0,
      clientY: startY - Math.sign(dy),
    })
  );
  for (const step of [0, 0.25, 0.5, 0.75, 1]) {
    document.dispatchEvent(
      new PointerEvent('pointermove', {...pointer, clientY: startY + dy * step})
    );
    await new Promise(requestAnimationFrame);
  }
  document.dispatchEvent(
    new PointerEvent('pointerup', {...pointer, clientY: startY + dy})
  );
  handle.dispatchEvent(new MouseEvent('click', {bubbles: true}));
}

function paneHeight(popover: Element): number {
  return Math.round(chatPane(popover).getBoundingClientRect().height);
}

it('leaves Ask AI below the header bar’s button without a Minimize button, resized from its bottom edge', async () => {
  history.stored = true;
  const host = document.createElement('div');
  document.body.append(host);
  const app = createApp({
    render: () => [
      h('header', {class: 'cp-header-bar'}, [h(AssistantToggle)]),
      h(AssistantPopover),
    ],
  });
  app.mount(host);
  unmount = () => app.unmount();
  await nextTick();
  await (askAiPopover() as unknown as LitElement).updateComplete;

  askAiButton().click();
  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));
  await vi.waitFor(() =>
    expect(
      askAiPopover().querySelector('.assistant-chat-pane__actions')
    ).not.toBeNull()
  );

  expect(askAiPopover().placement).toBe('bottom-end');
  expect(headerButton(askAiPopover(), 'Minimize')).toBeNull();
  expect(resizeHandle(askAiPopover()).classList).toContain(
    'resize-handle--block-end'
  );
});

it('resizes a chat’s popover from its top edge, and remembers the height for every chat’s popover', async () => {
  await mount();
  pinFooter();
  askAiButton().click();
  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));
  await vi.waitFor(() => expect(paneHeight(askAiPopover())).toBe(500));
  const bottom = chatPane(askAiPopover()).getBoundingClientRect().bottom;

  await dragHandle(resizeHandle(askAiPopover()), -100);

  await vi.waitFor(() => expect(paneHeight(askAiPopover())).toBe(600));
  expect(chatPane(askAiPopover()).getBoundingClientRect().bottom).toBe(bottom);
  expect(localStorage.getItem(CHAT_HEIGHT_KEY)).toBe('600');

  const {popover} = await openMinimized('Alpha');

  await vi.waitFor(() => expect(paneHeight(popover)).toBe(600));
});

it('resizes a chat’s popover from the keyboard, as a splitter named for the chat', async () => {
  await mount();
  pinFooter();
  askAiButton().click();
  await vi.waitFor(() => expect(paneHeight(askAiPopover())).toBe(500));
  const handle = resizeHandle(askAiPopover());
  expect(handle.getAttribute('role')).toBe('separator');
  expect(handle.getAttribute('aria-orientation')).toBe('horizontal');
  expect(handle.getAttribute('aria-label')).toBe('Resize chat');
  handle.focus();
  const press = (key: string, shiftKey = false) =>
    handle.dispatchEvent(
      new KeyboardEvent('keydown', {key, shiftKey, bubbles: true})
    );

  press('ArrowUp');
  await vi.waitFor(() => expect(paneHeight(askAiPopover())).toBe(516));
  expect(handle.getAttribute('aria-valuenow')).toBe('516');

  press('ArrowDown', true);
  await vi.waitFor(() => expect(paneHeight(askAiPopover())).toBe(452));

  press('Enter');
  await vi.waitFor(() => expect(paneHeight(askAiPopover())).toBe(500));
  expect(localStorage.getItem(CHAT_HEIGHT_KEY)).toBeNull();
});

it('stops resizing a chat’s popover at its conversation’s height, keeping the remembered height', async () => {
  localStorage.setItem(CHAT_HEIGHT_KEY, '600');
  chat.height = 300;
  await mount();
  pinFooter();
  askAiButton().click();
  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));
  await vi.waitFor(() =>
    expect(paneHeight(askAiPopover())).toBeGreaterThan(300)
  );
  const fitted = paneHeight(askAiPopover());
  expect(fitted).toBeLessThan(600);
  const handle = resizeHandle(askAiPopover());

  await dragHandle(handle, -150);
  await new Promise(requestAnimationFrame);

  expect(paneHeight(askAiPopover())).toBe(fitted);
  expect(handle.getAttribute('aria-valuemax')).toBe(String(fitted));
  expect(localStorage.getItem(CHAT_HEIGHT_KEY)).toBe('600');

  await dragHandle(handle, 100);

  await vi.waitFor(() => expect(paneHeight(askAiPopover())).toBe(fitted - 100));
  expect(localStorage.getItem(CHAT_HEIGHT_KEY)).toBe(String(fitted - 100));
});

it('leaves Ask AI’s panel in an editor without a resize handle or Close button', async () => {
  await mount();
  const editor = await openEditor({withPanel: true});
  await vi.waitFor(() => expect(askAiTab()).not.toBeNull());
  pressModI();
  await vi.waitFor(() =>
    expect(editor.registry.openPanelId.value).toBe('ai-assistant')
  );
  await vi.waitFor(() =>
    expect(
      document.querySelector('.editor .assistant-chat-pane')
    ).not.toBeNull()
  );

  expect(document.querySelector('.editor .resize-handle')).toBeNull();
  expect(headerButton(document.querySelector('.editor')!, 'Close')).toBeNull();
});

it('makes Ask AI a panel of an open editor, its tab pinned to the bottom of the rail', async () => {
  await mount();
  const {registry} = await openEditor({withPanel: true});
  await vi.waitFor(() => expect(askAiTab()).not.toBeNull());

  const tabs = [...document.querySelectorAll('.editor craft-disclosure')];
  expect(tabs.at(-1)?.contains(askAiTab())).toBe(true);
  expect(tabs.at(-1)?.classList).toContain('details-panels__tab--end');

  pressModI();

  await vi.waitFor(() => {
    expect(registry.openPanelId.value).toBe('ai-assistant');
    expect(document.activeElement).toBe(
      messageBox(document.querySelector('.editor')!)
    );
  });
  expect(askAiPopover().open).toBe(false);
  // The chat history menu is in the panel's header.
  expect(
    document.querySelector(
      '.editor .assistant-popover__panel-header .history-menu'
    )
  ).not.toBeNull();
});

it('leaves Ask AI’s panel in an editor without a Minimize button', async () => {
  history.stored = true;
  await mount();
  const editor = await openEditor({withPanel: true});
  await vi.waitFor(() => expect(askAiTab()).not.toBeNull());
  pressModI();
  await vi.waitFor(() =>
    expect(editor.registry.openPanelId.value).toBe('ai-assistant')
  );
  const panelHeader = document.querySelector(
    '.editor .assistant-popover__panel-header'
  )!;
  await vi.waitFor(() =>
    expect(
      panelHeader.querySelector('.assistant-chat-pane__actions')
    ).not.toBeNull()
  );

  expect(headerButton(panelHeader, 'Minimize')).toBeNull();

  // The same conversation has one in the page's popover.
  editor.close();
  await nextTick();
  askAiButton().click();
  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));
  expect(headerButton(askAiPopover(), 'Minimize')).not.toBeNull();
});

it('keeps one chat as it moves from an editor’s panel to the page’s popover', async () => {
  await mount();
  const editor = await openEditor({withPanel: true});
  await vi.waitFor(() => expect(askAiTab()).not.toBeNull());
  pressModI();
  await vi.waitFor(() =>
    expect(messageBox(document.querySelector('.editor')!)).not.toBeNull()
  );
  messageBox(document.querySelector('.editor')!)!.value = 'Half a thought';

  editor.close();
  await nextTick();
  askAiButton().click();

  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));
  expect(messageBox(askAiPopover())?.value).toBe('Half a thought');
});

it('leaves Ask AI a popover for an editor without panels of its own, rather than bring out a rail for it', async () => {
  await mount();
  await openEditor({withPanel: false});
  await nextTick();

  pressModI();

  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));
  expect(askAiTab()).toBeNull();
});

it('leaves Ask AI in the footer’s popover for an editor on a page, which has a details column of its own', async () => {
  await mount();
  await openEditor({withPanel: true, onPage: true});
  await vi.waitFor(() =>
    expect(document.querySelector('.editor craft-disclosure')).not.toBeNull()
  );

  pressModI();

  await vi.waitFor(() => expect(askAiPopover().open).toBe(true));
  expect(askAiTab()).toBeNull();
});
