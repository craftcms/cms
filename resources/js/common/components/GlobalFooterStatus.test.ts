import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, nextTick, reactive, type App} from 'vue';
import GlobalFooterStatus from './GlobalFooterStatus.vue';

const state = vi.hoisted(() => ({page: null as any}));

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => state.page,
}));

let app: App | null = null;

afterEach(() => {
  app?.unmount();
  app = null;
  document.body.innerHTML = '';
});

async function mount({
  maintenanceMode = false,
  devMode = false,
  bridged,
}: {
  maintenanceMode?: boolean;
  devMode?: boolean;
  bridged?: 'screen' | 'elementIndex';
} = {}): Promise<HTMLElement> {
  state.page = reactive({
    url: '/admin',
    props: {
      bridged,
      craft: {
        app: {
          version: '6.0.0',
          canaryVersion: '6.1.0-alpha-20261219.2',
          edition: {name: 'Pro', handle: 'pro', value: 2},
          needsAttention: false,
        },
        maintenanceMode,
        devMode,
        general: {notifications: []},
        nav: [],
        navBadges: {},
      },
    },
  });

  const host = document.createElement('div');
  document.body.append(host);
  app = createApp(GlobalFooterStatus);
  app.mount(host);
  await nextTick();

  return host;
}

function badgeTexts(host: HTMLElement): string[] {
  return [...host.querySelectorAll('craft-badge')].map(
    (badge) => badge.textContent?.trim() ?? ''
  );
}

it('leads with “Craft CMS”, its edition, and its version, on the button that opens About Craft CMS', async () => {
  const host = await mount();
  const button = host.querySelector('#about-craft-trigger')!;
  const parts = [...button.children].map((part) => [
    part.className,
    part.textContent?.replace(/\s+/g, ' ').trim(),
  ]);

  expect(parts).toEqual([
    ['about-craft-trigger__name', 'Craft CMS'],
    ['about-craft-trigger__content', expect.stringMatching(/^Pro\b/)],
    ['about-craft-trigger__version', '6.1.0-alpha-20261219.2 (Canary)'],
  ]);
  expect(button.closest('craft-popover')?.getAttribute('placement')).toBe(
    'top-start'
  );
  expect(badgeTexts(host)).toEqual([]);
});

it('shows a badge for each of the system’s states that’s on, most pressing first', async () => {
  const host = await mount({
    maintenanceMode: true,
    devMode: true,
    bridged: 'screen',
  });

  expect(badgeTexts(host)).toEqual([
    'Maintenance Mode',
    'Dev Mode',
    'Bridged screen',
  ]);
});

it('says which bridge drew the screen only in Dev Mode', async () => {
  const host = await mount({bridged: 'elementIndex'});

  expect(badgeTexts(host)).toEqual([]);
});
