import '@craftcms/ui/components/action-item/action-item';
import '@craftcms/ui/components/action-menu/action-menu';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/tooltip/tooltip';
import {actionClient} from '@craftcms/ui';
import {createApp, h} from 'vue';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import AssistantHistoryButton from './AssistantHistoryButton.vue';
import {ASK_AI, useAssistantPopover, useAssistantThread} from './assistant';

vi.mock('@craftcms/ui', async () => ({
  ...(await vi.importActual('@craftcms/ui')),
  t: (message: string) => message,
}));
vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => ({props: {craft: {currentUser: {id: 1}}}}),
}));

let unmount = () => {};

beforeEach(() => {
  vi.spyOn(actionClient, 'get').mockResolvedValue({
    data: {
      groups: [
        {
          heading: 'Today',
          conversations: [
            {
              id: 'current',
              title: 'Current chat',
              updatedAt: '2026-11-29T00:00:00Z',
            },
            {id: 'a', title: 'Alpha', updatedAt: '2026-11-29T00:00:00Z'},
          ],
        },
      ],
    },
  } as never);
  useAssistantThread().value = 'current';
});

afterEach(() => {
  unmount();
  useAssistantPopover().openId.value = null;
  document.body.innerHTML = '';
  vi.restoreAllMocks();
});

async function mount(): Promise<HTMLElement> {
  const host = document.createElement('div');
  document.body.append(host);
  const app = createApp({render: () => h(AssistantHistoryButton)});
  app.mount(host);
  unmount = () => app.unmount();

  const button = host.querySelector<HTMLElement>('craft-button')!;
  await vi.waitFor(() => expect(button.id).not.toBe(''));

  return button;
}

/** Opens the menu from its button, and finds an item in it by its text. */
async function item(button: HTMLElement, text: string): Promise<HTMLElement> {
  button.click();

  return vi.waitFor(() => {
    const found = [
      ...document.querySelectorAll<HTMLElement>('craft-action-item'),
    ].find((element) => element.textContent?.trim().startsWith(text));
    expect(found).toBeDefined();

    return found!;
  });
}

it('names its icon-only button with its tooltip', async () => {
  const button = await mount();

  await vi.waitFor(() =>
    expect(document.querySelector('craft-tooltip')?.getAttribute('for')).toBe(
      button.id
    )
  );
});

it('opens the conversation chosen from its menu in Ask AI', async () => {
  const button = await mount();

  (await item(button, 'Alpha')).click();

  await vi.waitFor(() => {
    expect(useAssistantThread().value).toBe('a');
    expect(useAssistantPopover().openId.value).toBe(ASK_AI);
  });
});

it('opens a new conversation in Ask AI from its menu', async () => {
  const button = await mount();

  (await item(button, 'New chat')).click();

  await vi.waitFor(() =>
    expect(useAssistantPopover().openId.value).toBe(ASK_AI)
  );
  expect(useAssistantThread().value).not.toBe('current');
  expect(useAssistantThread().value).not.toBe('a');
});
