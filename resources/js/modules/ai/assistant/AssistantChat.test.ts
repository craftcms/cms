import {actionClient, ConfigService} from '@craftcms/ui';
import {setImmediate as flushPromises} from 'node:timers/promises';
import {uuid} from '@/common/craft/strings';
import type {ActionMenuItemButton} from '@craftcms/ui/components/action-menu/action-menu.types';
import {
  createApp,
  effectScope,
  nextTick,
  shallowRef,
  type ShallowRef,
} from 'vue';
import {
  afterEach,
  beforeEach,
  describe,
  expect,
  it,
  onTestFinished,
  vi,
} from 'vite-plus/test';
import type {ConnectionAdapter} from '@tanstack/ai-vue';
import {assistantApi} from '@/bootstrap/assistant';
import {broadcast} from '@/common/craft/broadcast';
import {createScreenPanels} from '@/common/composables/screenPanels';
import {useElementPresentations} from '@/modules/elements/element-presentations';
import {AssistantRequestError, registerAssistantScreen} from './assistant';
import {registerAssistantEditor} from './context';
import AssistantChat from './AssistantChat.vue';
import {CUT_OFF} from './chat';

const ENTRY = 'CraftCms\\Cms\\Entry\\Elements\\Entry';

const chat = vi.hoisted(() => ({
  sendMessage: vi.fn(),
  resumeInterruptsUnsafe: vi.fn(),
  interrupts: null as unknown as ShallowRef<unknown[]>,
  messages: null as unknown as ShallowRef<unknown[]>,
  error: null as unknown as ShallowRef<Error | undefined>,
  isHydrating: null as unknown as ShallowRef<boolean>,
  /** Whether the chat is loading stored messages as it mounts. */
  hydratingOnMount: false,
  connection: null as unknown as Extract<ConnectionAdapter, {connect: unknown}>,
}));

vi.mock('@craftcms/ui', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@craftcms/ui')>()),
  getActionUrl: (url: string) => url,
}));

vi.mock('@tanstack/ai-vue', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@tanstack/ai-vue')>()),
  useChat: (options: {connection: ConnectionAdapter}) => ({
    connection: (chat.connection =
      options.connection as typeof chat.connection),
    messages: (chat.messages = shallowRef([])),
    isLoading: shallowRef(false),
    isHydrating: (chat.isHydrating = shallowRef(chat.hydratingOnMount)),
    error: (chat.error = shallowRef(undefined)),
    sendMessage: chat.sendMessage,
    stop: vi.fn(),
    interrupts: (chat.interrupts = shallowRef([])),
    resumeInterruptsUnsafe: chat.resumeInterruptsUnsafe,
  }),
}));

const flush = async () => {
  await flushPromises();
  await nextTick();
};

describe('AssistantChat', () => {
  let container: HTMLElement;
  let app: ReturnType<typeof createApp>;
  const ready = vi.fn();

  beforeEach(async () => {
    window.Craft = {registeredAssetBundles: [], registeredJsFiles: []} as never;
    ConfigService.getInstance().initialize({
      actionUrl: 'https://example.test/admin/actions',
    });
    container = document.createElement('div');
    document.body.append(container);
    app = createApp(AssistantChat, {threadId: uuid(), onReady: ready});
    app.mount(container);
    await flush();
  });

  afterEach(() => {
    app.unmount();
    container.remove();
    ConfigService.resetInstance();
    vi.clearAllMocks();
  });

  async function type(text: string): Promise<HTMLTextAreaElement> {
    const textarea = container.querySelector('textarea')!;
    textarea.value = text;
    textarea.dispatchEvent(new Event('input', {bubbles: true}));
    await flush();

    return textarea;
  }

  function press(
    textarea: HTMLTextAreaElement,
    modifiers: KeyboardEventInit = {}
  ): KeyboardEvent {
    const event = new KeyboardEvent('keydown', {
      key: 'Enter',
      bubbles: true,
      composed: true,
      cancelable: true,
      ...modifiers,
    });
    textarea.dispatchEvent(event);

    return event;
  }

  /**
   * Makes a request for each run, resuming the given interrupts, and returns
   * the bodies sent.
   */
  async function requests(
    resumes: Array<unknown[] | undefined> = [undefined]
  ): Promise<
    Array<{forwardedProps: {context: unknown[]}; resume?: unknown[]}>
  > {
    const fetch = vi.fn(
      async (_input: RequestInfo | URL, _init?: RequestInit) =>
        new Response('', {status: 200})
    );
    vi.stubGlobal('fetch', fetch);

    for (const resume of resumes) {
      const run = chat.connection.connect([], undefined, undefined, {
        threadId: 'thread-1',
        runId: uuid(),
        ...(resume ? {resume} : {}),
      } as never);

      // The empty reply ends the stream early, which doesn’t matter here.
      await (async () => {
        for await (const _ of run);
      })().catch(() => {});
    }

    vi.unstubAllGlobals();

    return fetch.mock.calls.flatMap(([, init]) =>
      typeof init?.body === 'string' ? [JSON.parse(init.body)] : []
    );
  }

  it('says it’s ready straight away for a conversation with no stored messages', () => {
    expect(ready).toHaveBeenCalledOnce();
  });

  /** Mounts the chat again, loading stored messages as it mounts. */
  async function remountLoading(props: {stored?: boolean} = {}) {
    app.unmount();
    ready.mockClear();
    chat.hydratingOnMount = true;
    app = createApp(AssistantChat, {
      threadId: uuid(),
      onReady: ready,
      ...props,
    });
    app.mount(container);
    chat.hydratingOnMount = false;
    await flush();
  }

  it('shows no empty state while a stored conversation’s messages load, and says it’s ready once they’re in', async () => {
    await remountLoading();

    expect(container.querySelector('craft-empty')).toBeNull();
    expect(ready).not.toHaveBeenCalled();

    chat.isHydrating.value = false;
    await flush();

    expect(container.querySelector('craft-empty')).not.toBeNull();
    expect(ready).toHaveBeenCalledOnce();
  });

  it('shows the empty state and says it’s ready straight away for a conversation that isn’t stored, while the server’s checked', async () => {
    await remountLoading({stored: false});

    expect(container.querySelector('craft-empty')).not.toBeNull();
    expect(ready).toHaveBeenCalledOnce();

    chat.isHydrating.value = false;
    await flush();

    expect(ready).toHaveBeenCalledOnce();
  });

  it('sends the message on Enter, and empties the box', async () => {
    const textarea = await type('  How many posts are there?  ');

    press(textarea);
    await flush();

    expect(chat.sendMessage).toHaveBeenCalledWith('How many posts are there?');
    expect(textarea.value).toBe('');
  });

  it('sends a message with its context, which leaves the box, and goes with every request of its turn, including answers to approval requests', async () => {
    const ref = assistantApi.addContext({
      type: 'commerce:order',
      key: 'order-42',
      label: 'Order #42',
      data: () => ({orderId: 42}),
    });
    press(await type('Is it shipped?'));
    await flush();

    expect(chat.sendMessage).toHaveBeenCalledWith(
      `<context>${JSON.stringify([{type: 'commerce:order', ref, label: 'Order #42'}])}</context>\n\nIs it shipped?`
    );
    expect(assistantApi.getContext('order-42')).toBeUndefined();

    const bodies = await requests([
      undefined,
      [{interruptId: 'call_1', status: 'resolved'}],
    ]);

    expect(bodies.map((body) => body.forwardedProps.context)).toEqual([
      [{type: 'commerce:order', ref, orderId: 42}],
      [{type: 'commerce:order', ref, orderId: 42}],
    ]);
    expect(bodies[1]!.resume).toHaveLength(1);
  });

  it('doesn’t send what another conversation’s message was sent with', async () => {
    assistantApi.addContext({
      type: 'commerce:order',
      key: 'order-42',
      label: 'Order #42',
      data: () => ({orderId: 42}),
    });
    press(await type('Is it shipped?'));
    await flush();
    app.unmount();
    app = createApp(AssistantChat, {threadId: uuid()});
    app.mount(container);
    await flush();

    const bodies = await requests([
      [{interruptId: 'call_1', status: 'resolved'}],
    ]);

    expect(bodies[0]!.forwardedProps.context).toEqual([]);
  });

  it('names the open editor’s element in each request, without a chip', async () => {
    const params = {
      elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
      elementId: 42,
      draftId: null,
      siteId: 1,
      ownerId: null,
      fieldId: null,
      canonicalId: 42,
    };
    const close = registerAssistantEditor({
      id: 'page',
      params: () => params,
      label: () => 'Lighthouses',
      scope: () => ['editor'],
      values: () => ({title: 'Lighthouses of Maine'}),
      container: () => null,
    });
    await flush();
    const pointer = {
      ...params,
      type: 'craft:element',
      ref: 'page',
      open: true,
      fields: null,
      namespace: ['editor'],
      values: {title: 'Lighthouses of Maine'},
    };

    expect(container.querySelector('.assistant-chat__chips')).toBeNull();
    expect((await requests())[0]!.forwardedProps.context).toEqual([pointer]);

    close();
  });

  it('names no element while an editor it can’t work with is in front of the open one', async () => {
    onTestFinished(
      registerAssistantEditor({
        id: 'page',
        params: () => ({
          elementType: ENTRY,
          elementId: 42,
          draftId: null,
          siteId: 1,
          ownerId: null,
          fieldId: null,
          canonicalId: 42,
        }),
        label: () => 'Lighthouses',
        scope: () => ['editor'],
        values: () => ({}),
        container: () => null,
      })
    );
    onTestFinished(registerAssistantScreen(() => createScreenPanels(), false));
    await flush();

    expect((await requests())[0]!.forwardedProps.context).toEqual([]);
  });

  it('shows the server’s message when a request fails', async () => {
    chat.error.value = new Error('Stream response body read failed', {
      cause: new AssistantRequestError('The AI assistant is disabled.'),
    });
    await flush();

    expect(container.querySelector('[role=alert]')?.textContent).toContain(
      'The AI assistant is disabled.'
    );
  });

  it('says the reply was cut off when it was', async () => {
    chat.error.value = Object.assign(new Error('The reply was cut off.'), {
      code: CUT_OFF,
    });
    await flush();

    expect(container.querySelector('[role=alert]')?.textContent).toContain(
      'The reply was cut off.'
    );
  });

  it('offers the context plugins can add now in the Add menu, and adds the one chosen', async () => {
    const add = vi.fn();
    assistantApi.registerContextSource({
      id: 'test:order',
      label: () => 'Order #1042',
      add,
    });
    assistantApi.registerContextSource({
      id: 'test:unavailable',
      label: () => 'Nothing to add',
      available: () => false,
      add: vi.fn(),
    });
    await flush();

    const menu = container.querySelector<
      HTMLElement & {actions: () => ActionMenuItemButton[]}
    >('.assistant-chat__toolbar craft-action-menu')!;
    const items = menu.actions();
    items[0]!.onClick!(new Event('click'));

    expect(items.map((item) => item.label)).toEqual(['Order #1042']);
    expect(add).toHaveBeenCalledOnce();
  });

  // Shift + Enter, and Enter on touch screens, which have no Shift + Enter, are
  // left to the textarea.
  it.each([
    ['Shift + Enter', {shiftKey: true}, false, 'First line'],
    ['Enter on a touch screen', {}, true, 'First line'],
    ['Enter after a code fence', {}, false, 'Try:\n```twig'],
    ['Enter in a code block', {}, false, 'Try:\n````\n```\n{{ a }}'],
  ])(
    'starts a new line on %s, rather than sending',
    async (_key, modifiers, touch, value) => {
      vi.stubGlobal('matchMedia', (query: string) => ({
        matches: touch && query === '(pointer: coarse)',
      }));
      const textarea = await type(value);
      textarea.setSelectionRange(textarea.value.length, textarea.value.length);

      const event = press(textarea, modifiers);
      await flush();
      vi.unstubAllGlobals();

      expect(chat.sendMessage).not.toHaveBeenCalled();
      expect(event.defaultPrevented).toBe(false);
      expect(textarea.value).toBe(value);
    }
  );

  it.each([
    ['Ctrl + Enter', {ctrlKey: true}, false, 'First line'],
    ['Command + Enter', {metaKey: true}, false, 'First line'],
    ['Command + Enter on a touch screen', {metaKey: true}, true, 'First line'],
    ['Command + Enter in a code block', {metaKey: true}, false, '```\na'],
    ['Enter after a code block', {}, false, '```\na\n```'],
    ['Enter after inline code', {}, false, '```a``` b'],
  ])('sends the message on %s', async (_key, modifiers, touch, value) => {
    vi.stubGlobal('matchMedia', (query: string) => ({
      matches: touch && query === '(pointer: coarse)',
    }));
    const textarea = await type(value);

    const event = press(textarea, modifiers);
    await flush();
    vi.unstubAllGlobals();

    expect(chat.sendMessage).toHaveBeenCalledWith(value);
    expect(event.defaultPrevented).toBe(true);
  });

  it('sends the message on Enter before a code block', async () => {
    const textarea = await type('Why?\n```\na');
    textarea.setSelectionRange(4, 4);

    press(textarea);
    await flush();

    expect(chat.sendMessage).toHaveBeenCalledWith('Why?\n```\na');
  });

  function approval(id: string): unknown {
    return {
      id,
      interruptId: id,
      reason: 'approval_required',
      message: 'This changes content or settings.',
      metadata: {kind: 'approval', toolName: 'elements_update', input: {id: 1}},
    };
  }

  function button(label: string, index = 0): HTMLElement {
    return [...container.querySelectorAll<HTMLElement>('craft-button')].filter(
      (element) => element.textContent?.trim() === label
    )[index]!;
  }

  it('asks again when the answers to approval requests couldn’t be sent', async () => {
    chat.resumeInterruptsUnsafe.mockResolvedValue(false);
    chat.interrupts.value = [approval('call_1')];
    await flush();

    button('Approve').click();
    await flush();

    expect(button('Approve')).toBeDefined();
  });

  it('waits for an answer to every approval request, then sends them together', async () => {
    chat.interrupts.value = [approval('call_1'), approval('call_2')];
    await flush();

    expect(container.textContent).toContain(
      'Allow the assistant to use elements_update?'
    );

    button('Approve', 0).click();
    await flush();

    expect(chat.resumeInterruptsUnsafe).not.toHaveBeenCalled();

    button('Deny').click();
    await flush();

    expect(chat.resumeInterruptsUnsafe).toHaveBeenCalledWith([
      {interruptId: 'call_1', status: 'resolved', payload: {approved: true}},
      {interruptId: 'call_2', status: 'resolved', payload: {approved: false}},
    ]);
  });

  it('keeps a message sent while an approval is waiting, and says why', async () => {
    chat.interrupts.value = [approval('call_1')];
    await flush();
    const textarea = await type('What sites are there?');

    press(textarea);
    await flush();

    expect(chat.sendMessage).not.toHaveBeenCalled();
    expect(textarea.value).toBe('What sites are there?');
    expect(container.querySelector('[role=alert]')?.textContent).toContain(
      'Approve or reject the assistant’s request'
    );
  });

  it('offers the text expanders that have suggestions on the message box, and lets the chosen one act on it', async () => {
    const select = vi.fn();
    const option = {label: 'Order #42', value: 'Order #42'};
    assistantApi.registerTextExpander({
      id: 'test:orders',
      trigger: '#',
      label: 'Orders',
      options: () => [option],
      select,
    });
    assistantApi.registerTextExpander({
      id: 'test:nothing',
      trigger: '%',
      label: 'Nothing',
      options: () => [],
    });
    await flush();

    const expander = container.querySelector<
      HTMLElement & {triggers: Array<{trigger: string}>}
    >('craft-text-expander')!;
    expander.dispatchEvent(
      new CustomEvent('craft-select', {
        detail: {character: '#', query: '', option},
      })
    );

    expect(expander.triggers.map(({trigger}) => trigger)).toContain('#');
    expect(expander.triggers.map(({trigger}) => trigger)).not.toContain('%');
    expect(select).toHaveBeenCalledWith(option);
  });

  it('highlights what the text expanders inserted behind the message box, until it’s edited', async () => {
    const option = {label: 'Order #42', value: '@Order #42'};
    assistantApi.registerTextExpander({
      id: 'test:mentions',
      trigger: '~',
      label: 'Mentions',
      options: () => [option],
    });
    await flush();

    const textarea = await type('Ship @Order #42 today');
    container.querySelector('craft-text-expander')!.dispatchEvent(
      new CustomEvent('craft-select', {
        detail: {character: '~', query: '', option},
      })
    );
    await flush();

    const layer = () => container.querySelector('.assistant-mentions')!;

    expect(layer().textContent?.replace(/\u200b\s*$/, '')).toBe(
      'Ship @Order #42 today'
    );
    expect(layer().querySelector('mark')?.textContent).toBe('@Order #42');

    textarea.value = 'Ship @Order #4 today';
    textarea.dispatchEvent(new Event('input', {bubbles: true}));
    await flush();

    expect(layer().querySelector('mark')).toBeNull();
  });

  it('shows the elements show_elements returned as chips that link to them, with their actions', async () => {
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'show_elements',
            arguments: '{}',
            state: 'input-complete',
            output: JSON.stringify({
              message: 'Showed 1 element(s).',
              elements: [
                {
                  id: 4,
                  label: 'Lighthouses',
                  cpEditUrl: '/admin/entries/4',
                  actions: [
                    {
                      label: 'View in a new tab',
                      behavior: {type: 'link', href: '/lighthouses'},
                    },
                  ],
                },
              ],
            }),
          },
        ],
      },
    ];
    await flush();

    const link = container.querySelector('craft-chip a');

    expect(container.textContent).toContain('Showed elements');
    expect(link?.textContent).toBe('Lighthouses');
    expect(link?.getAttribute('href')).toBe('/admin/entries/4');
    expect(
      container
        .querySelector('craft-chip craft-action-menu craft-button')
        ?.getAttribute('aria-label')
    ).toBe('Actions for Lighthouses');
    expect(container.textContent).toContain('View in a new tab');
  });

  it('shows the elements show_elements returned as cards, with their actions, when it chose cards', async () => {
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'show_elements',
            arguments: '{}',
            state: 'input-complete',
            output: JSON.stringify({
              view: 'cards',
              elements: [
                {
                  id: 4,
                  label: 'Lighthouses',
                  cardHeaderHtml: '<a href="/admin/entries/4">Lighthouses</a>',
                  actions: [
                    {
                      label: 'View in a new tab',
                      behavior: {type: 'link', href: '/lighthouses'},
                    },
                  ],
                },
              ],
            }),
          },
        ],
      },
    ];
    await flush();

    expect(container.querySelector('craft-chip')).toBeNull();
    expect(container.textContent).toContain('Lighthouses');
    expect(
      container
        .querySelector('craft-action-menu craft-button')
        ?.getAttribute('aria-label')
    ).toBe('Actions for Lighthouses');
  });

  it('redraws the cards show_elements returned when their elements are saved', async () => {
    const post = vi.spyOn(actionClient, 'post').mockResolvedValue({
      data: {
        elements: [
          {
            id: 4,
            siteId: 1,
            label: 'Lighthouses of Maine',
            cardHeaderHtml:
              '<a href="/admin/entries/4">Lighthouses of Maine</a>',
          },
        ],
      },
    } as never);
    onTestFinished(() => post.mockRestore());
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'show_elements',
            arguments: '{}',
            state: 'input-complete',
            output: JSON.stringify({
              view: 'cards',
              elements: [
                {
                  elementType: ENTRY,
                  id: 4,
                  siteId: 1,
                  label: 'Lighthouses',
                  cardHeaderHtml: '<a href="/admin/entries/4">Lighthouses</a>',
                },
              ],
            }),
          },
        ],
      },
    ];
    await flush();

    broadcast({event: 'saveElement', id: 4});
    await vi.waitFor(() =>
      expect(container.textContent).toContain('Lighthouses of Maine')
    );

    expect(post).toHaveBeenCalledWith(
      'relational-fields/structured-elements',
      expect.objectContaining({elementIds: [4], siteId: 1, viewMode: 'cards'})
    );
  });

  it('keeps the chips show_elements returned flat when they’re refetched with structure levels', async () => {
    const post = vi.spyOn(actionClient, 'post').mockResolvedValue({
      data: {
        elements: [
          {id: 4, siteId: 1, label: 'News', level: 1},
          {id: 5, siteId: 1, label: 'Events', level: 2},
        ],
      },
    } as never);
    onTestFinished(() => post.mockRestore());
    const shown = (id: number, label: string) => ({
      elementType: ENTRY,
      id,
      siteId: 1,
      label,
    });
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'show_elements',
            arguments: '{}',
            state: 'input-complete',
            output: JSON.stringify({
              view: 'list',
              elements: [shown(4, 'News'), shown(5, 'Events')],
            }),
          },
        ],
      },
    ];
    await flush();

    broadcast({event: 'saveElement', id: 4});
    broadcast({event: 'saveElement', id: 5});
    await vi.waitFor(() => expect(post).toHaveBeenCalled());
    await flush();

    expect(container.querySelector('.element-chips__children')).toBeNull();
    expect(container.querySelectorAll('craft-chip')).toHaveLength(2);
  });

  it('leaves what a relation field draws for the elements show_elements returned to the field', async () => {
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'show_elements',
            arguments: '{}',
            state: 'input-complete',
            output: JSON.stringify({
              view: 'list',
              elements: [
                {elementType: ENTRY, id: 4, siteId: 1, label: 'Lighthouses'},
              ],
            }),
          },
        ],
      },
    ];
    await flush();

    const scope = effectScope();
    onTestFinished(() => scope.stop());
    const field = scope.run(() =>
      useElementPresentations({elementType: ENTRY, viewMode: 'list'}, [
        {id: 4, siteId: 1},
      ])
    )!;
    field.seed([{id: 4, siteId: 1, label: 'Lighthouses', canEdit: true}], 1);

    expect(field.get(4, 1)?.canEdit).toBe(true);
  });

  it('refetches a chip show_elements returned with a list relation field drawing it the same way', async () => {
    const post = vi.spyOn(actionClient, 'post').mockResolvedValue({
      data: {elements: [{id: 4, siteId: 1, label: 'Lighthouses'}]},
    } as never);
    onTestFinished(() => post.mockRestore());
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'show_elements',
            arguments: '{}',
            state: 'input-complete',
            output: JSON.stringify({
              view: 'list',
              thumbSize: 'sm',
              elements: [
                {elementType: ENTRY, id: 4, siteId: 1, label: 'Lighthouses'},
              ],
            }),
          },
        ],
      },
    ];
    await flush();
    const scope = effectScope();
    onTestFinished(() => scope.stop());
    scope.run(() =>
      useElementPresentations(
        {elementType: ENTRY, viewMode: 'list', thumbSize: 'sm'},
        [{id: 4, siteId: 1}]
      )
    );

    broadcast({event: 'saveElement', id: 4});
    await vi.waitFor(() => expect(post).toHaveBeenCalled());
    await flush();

    expect(post).toHaveBeenCalledOnce();
  });

  async function askQuestion(): Promise<void> {
    const question = (id: string, options: string[]) => ({
      id,
      role: 'assistant',
      parts: [
        {
          type: 'tool-call',
          id: `call_${id}`,
          name: 'ask_user',
          arguments: '{}',
          state: 'input-complete',
          output: JSON.stringify({
            message: 'Asked the user.',
            question: 'Which one?',
            options,
          }),
        },
      ],
    });
    chat.messages.value = [
      question('m1', ['Old', 'Older']),
      {id: 'u1', role: 'user', parts: [{type: 'text', content: 'Old'}]},
      question('m2', ['The page', 'The author']),
    ];
    await flush();
  }

  function submitComposer(): void {
    container
      .querySelector('form')!
      .dispatchEvent(new Event('submit', {cancelable: true}));
  }

  it('offers the answers to the latest question as radios above the message box, and sends the one chosen', async () => {
    await askQuestion();

    const group = container.querySelector('form [role="group"]')!;
    const radios = [
      ...group.querySelectorAll<HTMLInputElement>('input[type="radio"]'),
    ];

    expect(group.textContent).toContain('Which one?');
    expect(
      radios.map((radio) => radio.closest('label')?.textContent?.trim())
    ).toEqual(['The page', 'The author', undefined]);

    submitComposer();
    await flush();

    expect(chat.sendMessage).not.toHaveBeenCalled();

    radios[1]!.click();
    submitComposer();
    await flush();

    expect(chat.sendMessage).toHaveBeenCalledWith('The author');
  });

  it('leaves the open question out of the conversation, as it labels its answers', async () => {
    await askQuestion();

    const thread = container.querySelector('.assistant-chat__thread')!;

    expect(thread.textContent?.match(/Which one\?/g)).toHaveLength(1);
    expect(
      thread.querySelectorAll('.assistant-chat__message')[0]!.textContent
    ).toContain('Which one?');
  });

  it('clears the message box’s placeholder once the question is answered', async () => {
    await askQuestion();
    const textarea = container.querySelector<HTMLTextAreaElement>(
      '.assistant-chat__message-box textarea'
    )!;

    expect(textarea.placeholder).toBe('Type another answer…');

    chat.messages.value = [
      ...chat.messages.value,
      {id: 'u2', role: 'user', parts: [{type: 'text', content: 'The page'}]},
    ];
    await flush();

    expect(textarea.placeholder).toBe('');
  });

  it('chooses the message box as the answer once something is typed in it, and sends that', async () => {
    await askQuestion();
    container
      .querySelector<HTMLInputElement>(
        'form [role="group"] input[type="radio"]'
      )!
      .click();

    await type('Neither');

    expect(
      container.querySelector<HTMLInputElement>(
        'input[type="radio"][aria-label="Another answer"]'
      )!.checked
    ).toBe(true);

    submitComposer();
    await flush();

    expect(chat.sendMessage).toHaveBeenCalledWith('Neither');
  });

  it('shows what a message was sent with on its bubble, apart from its text', async () => {
    chat.messages.value = [
      {
        id: 'm1',
        role: 'user',
        parts: [
          {
            type: 'text',
            content:
              '<context>[{"label":"Order #42","icon":"cart-shopping","status":{"fill":"green","label":"Paid"}}]</context>\n\nIs it **shipped**?',
          },
        ],
      },
    ];
    await flush();

    const bubble = container.querySelector('.assistant-chat__prompt')!;

    expect(bubble.querySelector('craft-chip')?.textContent?.trim()).toBe(
      'Order #42'
    );
    expect(
      bubble.querySelector('craft-chip craft-indicator')?.getAttribute('fill')
    ).toBe('green');
    expect(
      bubble.querySelector('.assistant-chat__prompt-text')?.textContent
    ).toBe('Is it shipped?');
    expect(
      bubble.querySelector('.assistant-chat__prompt-text strong')?.textContent
    ).toBe('shipped');
  });

  it('shows the images Craft made with assets_transform_url inline, and others as links', async () => {
    const url = 'https://example.test/transforms/_800x600/photo.jpg';
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'assets_transform_url',
            arguments: '{"id":1}',
            state: 'input-complete',
            output: JSON.stringify({url}),
          },
          {
            type: 'text',
            content: `![Photo](${url}) ![Other](https://evil.example/x.png?d=1)`,
          },
        ],
      },
    ];
    await flush();

    expect(
      [...container.querySelectorAll('.assistant-chat__markdown img')].map(
        (image) => image.getAttribute('src')
      )
    ).toEqual([url]);
    expect(
      container.querySelector('.assistant-chat__markdown a')?.textContent
    ).toBe('Other');
  });

  it('keeps the approval requests the user answered in the conversation, with their answers', async () => {
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'elements_update',
            arguments: '{"id":1}',
            state: 'complete',
            output: '{}',
            approval: {id: 'call_1', needsApproval: true, approved: true},
          },
          {
            type: 'tool-call',
            id: 'call_2',
            name: 'elements_delete',
            arguments: '{"id":2}',
            state: 'complete',
            output: 'Denied',
            approval: {id: 'call_2', needsApproval: true, approved: false},
          },
        ],
      },
    ];
    await flush();

    const answers = [
      ...container.querySelectorAll('.assistant-approvals__decision'),
    ].map((decision) => decision.textContent?.trim());

    expect(container.textContent).toContain(
      'Allow the assistant to use elements_update?'
    );
    expect(container.textContent).toContain(
      'Allow the assistant to use elements_delete?'
    );
    expect(answers).toEqual(['Approved', 'Denied']);
    expect(container.textContent).not.toContain('Used elements_update');
    expect(container.textContent).not.toContain('Denied elements_delete');
    expect(button('Approve')).toBeUndefined();
  });

  it('keeps an approval request in the conversation once it’s answered', async () => {
    chat.resumeInterruptsUnsafe.mockResolvedValue(true);
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'elements_update',
            arguments: '{"id":1}',
            state: 'approval-requested',
          },
        ],
      },
    ];
    chat.interrupts.value = [approval('call_1')];
    await flush();

    button('Approve').click();
    await flush();
    chat.interrupts.value = [];
    await flush();

    expect(container.textContent).toContain(
      'Allow the assistant to use elements_update?'
    );
    expect(
      container.querySelector('.assistant-approvals__decision')?.textContent
    ).toContain('Approved');
  });

  it('says when a tool call never finished, rather than that it’s still running', async () => {
    chat.messages.value = [
      {
        id: 'm1',
        role: 'assistant',
        parts: [
          {
            type: 'tool-call',
            id: 'call_1',
            name: 'elements_update',
            arguments: '{}',
            state: 'error',
          },
          {
            type: 'tool-call',
            id: 'call_2',
            name: 'show_elements',
            arguments: '{}',
            state: 'error',
            output: 'The tool call failed: Boom',
          },
        ],
      },
    ];
    await flush();

    expect(container.textContent).toContain(
      'Didn’t finish using elements_update'
    );
    expect(container.textContent).toContain(
      'Didn’t finish using show_elements'
    );
    expect(container.textContent).not.toContain('Showed elements');
  });
});
