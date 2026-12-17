import {setIconResolver} from '@craftcms/ui/utilities/icons';
import {nothing} from 'lit';
import {createApp, nextTick} from 'vue';
import {afterEach, beforeAll, expect, it, vi} from 'vite-plus/test';
import AssistantHistory from './AssistantHistory.vue';
import type {AssistantConversationGroup} from './history';

const groups: AssistantConversationGroup[] = [];

vi.mock('@craftcms/ui', async () => ({
  ...(await vi.importActual('@craftcms/ui')),
  t: (message: string) => message,
}));
vi.mock('./history', async () => ({
  ...(await vi.importActual('./history')),
  fetchConversations: async () => groups,
}));

let unmount = () => {};

beforeAll(() => setIconResolver(() => nothing));

afterEach(() => {
  unmount();
  document.body.innerHTML = '';
  groups.length = 0;
});

it('reads each date heading in the language it’s written in', async () => {
  groups.push(
    {
      heading: 'Today',
      lang: null,
      conversations: [
        {id: 'a', title: 'Draft a post', updatedAt: '2026-11-12T10:00:00Z'},
      ],
    },
    {
      heading: '4 noiembrie 2026',
      lang: 'ro-MD',
      conversations: [
        {id: 'b', title: 'Lighthouses', updatedAt: '2026-11-04T10:00:00Z'},
      ],
    }
  );
  const host = document.createElement('div');
  document.body.append(host);
  const app = createApp(AssistantHistory, {threadId: 'a'});
  const history = app.mount(host) as unknown as {refresh(): Promise<void>};
  unmount = () => app.unmount();

  await history.refresh();
  await nextTick();

  expect(languageOf(host, 'Today')).toBeNull();
  expect(languageOf(host, '4 noiembrie 2026')).toBe('ro-MD');
});

/**
 * The language of the element showing exactly this text, from its own `lang`
 * or an ancestor’s.
 */
function languageOf(root: HTMLElement, text: string): string | null {
  const element = [...root.querySelectorAll('*')].find(
    (candidate) =>
      candidate.children.length === 0 && candidate.textContent?.trim() === text
  );

  if (!element) {
    throw new Error(`Nothing shows “${text}”`);
  }

  return element.closest('[lang]')?.getAttribute('lang') ?? null;
}
