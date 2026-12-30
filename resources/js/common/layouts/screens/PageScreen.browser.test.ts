import {setIconResolver} from '@craftcms/ui/utilities/icons';
import {nothing} from 'lit';
import {computed, createApp, h, nextTick, ref, type App} from 'vue';
import {afterEach, beforeAll, expect, it, vi} from 'vite-plus/test';
import {page} from 'vite-plus/test/browser/context';
import ScreenPanel from '@/common/components/ScreenPanel.vue';
import {screenPanels} from '@/common/composables/screenPanels';
import {useGlobalSidebar} from '@/common/composables/useGlobalSidebar';
import {useConversations} from '@/modules/ai/assistant/history';
import PageScreen from './PageScreen.vue';
import '../../../../css/cp.css';

const {Stub, HeaderBar, currentUser} = await vi.hoisted(async () => {
  const {h, shallowRef} = await import('vue');

  return {
    Stub: {render: () => h('div')},
    // Its breadcrumbs start well in, past the sidebar's width.
    HeaderBar: {
      emits: ['crumbs-start'],
      mounted(this: {$emit: (event: string, value: number) => void}) {
        this.$emit('crumbs-start', 400);
      },
      render: () => h('div'),
    },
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
vi.mock('@/common/components/CpHeaderBar.vue', () => ({default: HeaderBar}));
vi.mock('@/common/components/GlobalFooterStatus.vue', () => ({
  default: {render: () => h('div', {class: 'footer-status'}, 'Craft CMS')},
}));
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

it('folds a narrow page’s details to a button in the rail rather than laying them over the content', async () => {
  await page.viewport(700, 900);

  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    render: () =>
      h(
        PageScreen,
        {title: 'Test'},
        {
          default: () => [
            h('p', 'The content of the screen. '.repeat(40)),
            h('input', {type: 'text', class: 'text'}),
          ],
          'content-details': () => h('p', {class: 'meta'}, 'Side panel'),
        }
      ),
  });
  app.mount(container);

  const input = container.querySelector<HTMLInputElement>('input.text')!;
  const trigger = () =>
    container.querySelector<HTMLButtonElement>(
      'button[aria-controls="details-panel-details-panel"]'
    );
  const details = () =>
    container.querySelector<HTMLElement>('#details-panel-details-panel');
  await vi.waitFor(() =>
    expect(container.querySelector('.meta')).not.toBeNull()
  );

  // Nothing lies over the content, and the details wait behind a button.
  const box = input.getBoundingClientRect();
  expect(
    document.elementFromPoint(box.x + box.width / 2, box.y + box.height / 2)
  ).toBe(input);
  expect(details()!.checkVisibility()).toBe(false);

  trigger()!.click();
  await vi.waitFor(() => expect(details()!.checkVisibility()).toBe(true));
  expect(details()!.textContent).toContain('Side panel');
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

it('makes the global footer as tall as the header bar, with a hairline as far from the sidebar toggle’s label as from Craft’s version, whether the sidebar is collapsed or not', async () => {
  await page.viewport(1400, 900);
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({render: () => h(PageScreen, {title: 'Dashboard'})});
  app.mount(container);
  const footer = () =>
    container.querySelector<HTMLElement>('.cp-global-footer')!;
  const status = () => container.querySelector<HTMLElement>('.footer-status')!;
  await vi.waitFor(() => expect(status().offsetWidth).toBeGreaterThan(0));
  const separator = container.querySelector<HTMLElement>(
    '.cp-global-footer__separator'
  )!;
  /** The space either side of the hairline, from the toggle's label to the version. */
  const spaces = (): [number, number] => {
    const label = document.createRange();
    label.selectNodeContents(
      container.querySelector('.cp-global-footer__start > :first-child')!
    );
    const line = separator.getBoundingClientRect();

    return [
      line.left - label.getBoundingClientRect().right,
      status().getBoundingClientRect().left - line.right,
    ];
  };
  const sidebar = useGlobalSidebar();
  expect(sidebar.collapsed.value).toBe(false);

  expect(footer().getBoundingClientRect().height).toBe(40);
  expect(separator.getAttribute('aria-hidden')).toBe('true');
  expect(separator.getBoundingClientRect().width).toBe(1);
  const [before, after] = spaces();
  expect(after).toBe(parseFloat(getComputedStyle(footer()).columnGap));
  expect(before).toBeCloseTo(after, 0);

  sidebar.toggle();
  await vi.waitFor(() => expect(sidebar.collapsed.value).toBe(true));
  await nextTick();

  expect(spaces()[0]).toBeCloseTo(before, 0);
  expect(spaces()[1]).toBeCloseTo(after, 0);
  sidebar.toggle();
});

it.each([
  ['as wide as its track', null],
  // As a width dragged beside the secondary nav can leave it.
  ['capped narrower than its track', '250px'],
])(
  'resizes the content once, without a scrollbar, as the details column slides shut and open behind it, %s',
  async (_, cap) => {
    // A width where the column's last frame overshot the panel by a pixel.
    await page.viewport(1519, 900);

    const container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      render: () =>
        h(
          PageScreen,
          {title: 'Test'},
          {
            default: () => h('p', 'The content of the screen. '.repeat(40)),
            'content-details': () => h('p', {class: 'meta'}, 'Side panel'),
          }
        ),
    });
    app.mount(container);

    const main = container.querySelector<HTMLElement>('#content-main')!;
    const panel = container.querySelector<HTMLElement>('.cp-body__panel')!;
    const trigger = () =>
      container.querySelector<HTMLButtonElement>(
        'button[aria-controls="details-panel-details-panel"]'
      )!;
    const details = () =>
      container.querySelector<HTMLElement>('#details-panel-details-panel')!;
    await vi.waitFor(() => expect(details().checkVisibility()).toBe(true));

    if (cap) {
      const layout = container.querySelector<HTMLElement>('.cp-content')!;
      layout.style.setProperty('--cp-content-details-max', cap);
      await vi.waitFor(() =>
        expect(
          container
            .querySelector('.cp-content__details')!
            .getBoundingClientRect().width
        ).toBe(parseFloat(cap))
      );
    }

    const open = main.getBoundingClientRect().width;
    const pane = () =>
      container.querySelector<HTMLElement>('.cp-content__details-pane')!;
    const paneStart = pane().getBoundingClientRect().left;

    /**
     * The content's widths after clicking the trigger, whether the panel
     * scrolled sideways, and how far the pane moved while it slid, until `done`.
     */
    async function toggle(done: () => boolean) {
      const widths: number[] = [];
      let paneMoved = 0;
      let overflowed = false;
      const observer = new ResizeObserver(([entry]) => {
        widths.push(Math.round(entry!.borderBoxSize[0]!.inlineSize));
      });
      observer.observe(main);
      // The observer's first report is the width it starts at.
      await vi.waitFor(() => expect(widths).toHaveLength(1));
      trigger().click();
      await new Promise<void>((resolve) => {
        const frame = () => {
          overflowed ||= panel.scrollWidth > panel.clientWidth;
          // The slide's animations, not the scrollers' scroll-driven fades.
          const sliding = document
            .getAnimations()
            .some((animation) => !(animation instanceof CSSAnimation));

          if (sliding) {
            paneMoved = Math.max(
              paneMoved,
              Math.abs(pane().getBoundingClientRect().left - paneStart)
            );
          }

          if (done() && !sliding) {
            resolve();
          } else {
            requestAnimationFrame(frame);
          }
        };
        requestAnimationFrame(frame);
      });
      observer.disconnect();

      return {widths: widths.slice(1), overflowed, paneMoved};
    }

    const shut = await toggle(() => !details().checkVisibility());
    expect(shut.overflowed).toBe(false);
    expect(shut.widths).toHaveLength(1);
    expect(shut.widths[0]).toBeGreaterThan(open);
    // The content's edge moves across the pane, which holds still behind it.
    expect(shut.paneMoved).toBeLessThan(1);

    const opened = await toggle(() => details().checkVisibility());
    expect(opened.overflowed).toBe(false);
    expect(opened.widths).toEqual([Math.round(open)]);
    expect(opened.paneMoved).toBeLessThan(1);
  }
);
