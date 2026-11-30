import {setIconResolver} from '@craftcms/ui/utilities/icons';
import {nothing} from 'lit';
import {computed, createApp, h, nextTick, ref, type App} from 'vue';
import {afterEach, beforeAll, expect, it, vi} from 'vite-plus/test';
import {page} from 'vite-plus/test/browser/context';
import ScreenPanel from '@/common/components/ScreenPanel.vue';
import {screenPanels} from '@/common/composables/screenPanels';
import {useConversations} from '@/modules/ai/assistant/history';
import PageScreen from './PageScreen.vue';
import '../../../../css/cp.css';

const {Stub, currentUser} = await vi.hoisted(async () => {
  const {h, shallowRef} = await import('vue');

  return {
    Stub: {render: () => h('div')},
    currentUser: shallowRef<{id: number; aiAssistant: boolean} | null>(null),
  };
});

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  Head: Stub,
  usePage: () => ({url: '/admin/dashboard', props: {title: 'Dashboard'}}),
}));
vi.mock('@/common/composables/useCraftData', () => ({
  default: () => ({
    nav: computed(() => []),
    siteCrumb: computed(() => null),
    currentUser: computed(() => currentUser.value),
    app: computed(() => ({version: '6.0.0'})),
    orientation: computed(() => 'ltr'),
  }),
}));
vi.mock('@/common/components/CpSidebar.vue', () => ({default: Stub}));
vi.mock('@/common/components/CpHeaderBar.vue', () => ({default: Stub}));
vi.mock('@/common/components/GlobalFooterStatus.vue', () => ({default: Stub}));
vi.mock('./page/ScreenOverlays.vue', () => ({default: Stub}));
vi.mock('@/modules/ai/assistant/AssistantPopover.vue', () => ({default: Stub}));
vi.mock('@/modules/ai/assistant/AssistantToggle.vue', () => ({default: Stub}));
vi.mock('@/modules/ai/assistant/AssistantMinimizedChats.vue', () => ({
  __esModule: true,
  default: Stub,
}));
// Loaded asynchronously, so its imports could still be loading when the file ends.
vi.mock('@/modules/command-palette/components/CommandPalette.vue', () => ({
  __esModule: true,
  default: Stub,
}));

let app: App | undefined;

beforeAll(() => {
  setIconResolver(() => nothing);
  vi.stubGlobal('Craft', {systemUid: 'test'});
});

afterEach(() => {
  currentUser.value = null;
  useConversations().conversations.value = [];
  screenPanels.unregister('chat');
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
});

it('keeps a panel opened on a narrow page without a details column open', async () => {
  await page.viewport(390, 844);

  const withPanel = ref(false);
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    render: () =>
      h(PageScreen, {title: 'Dashboard'}, () =>
        withPanel.value
          ? h(ScreenPanel, {id: 'chat', label: 'Chat', icon: 'sparkles'}, () =>
              h('p', 'Hello')
            )
          : null
      ),
  });
  app.mount(container);
  await nextTick();

  withPanel.value = true;
  screenPanels.open('chat');

  const panel = () =>
    container.querySelector<HTMLElement>('#details-panel-chat-panel');
  await vi.waitFor(() => expect(panel()?.hidden).toBe(false));
  expect(screenPanels.openPanelId.value).toBe('chat');
});

it('keeps the content footer at the bottom of the pane below short content', async () => {
  await page.viewport(1400, 900);

  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    render: () =>
      h(
        PageScreen,
        {title: 'Settings', contentMaxWidth: '600px'},
        {
          default: () => h('p', 'Short'),
          'content-footer': () => h('button', {type: 'button'}, 'Save'),
        }
      ),
  });
  app.mount(container);

  const main = () => container.querySelector<HTMLElement>('#content-main')!;
  const footer = () =>
    container.querySelector<HTMLElement>('.cp-content__footer')!;
  await vi.waitFor(() => expect(footer().offsetHeight).toBeGreaterThan(0));
  // The main column is the pane's scroller here, as it is from `lg` up.
  expect(getComputedStyle(main()).overflowY).toBe('auto');
  expect(main().scrollHeight).toBe(main().clientHeight);

  expect(footer().getBoundingClientRect().bottom).toBeCloseTo(
    main().getBoundingClientRect().bottom,
    0
  );
  // Still as wide as its constraint, rather than as its text.
  expect(
    container.querySelector('.cp-content-view')!.getBoundingClientRect().width
  ).toBe(600);
});

it('ends the global footer with the chat history menu, once there are chats, centered under the avatar', async () => {
  await page.viewport(1400, 900);
  currentUser.value = {id: 1, aiAssistant: true};

  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({render: () => h(PageScreen, {title: 'Dashboard'})});
  app.mount(container);

  const footer = () =>
    container.querySelector<HTMLElement>('.cp-global-footer')!;
  const button = () =>
    container.querySelector<HTMLElement>(
      '.assistant-history-button craft-button'
    );
  await vi.waitFor(() => expect(footer().offsetHeight).toBeGreaterThan(0));
  expect(button()).toBeNull();

  useConversations().conversations.value = [
    {id: 'a', title: 'Alpha', updatedAt: '2026-11-29T00:00:00Z'},
  ];
  await vi.waitFor(() => expect(button()?.offsetWidth).toBeGreaterThan(0));

  // The avatar centers in a cell as wide as the details rail, 40px, at the
  // header's end.
  const rect = button()!.getBoundingClientRect();
  expect(rect.left + rect.width / 2).toBeCloseTo(window.innerWidth - 20, 0);
});
