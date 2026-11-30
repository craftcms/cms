import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/popover/popover';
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

it('shows Craft’s whole version in a column as wide as its content, with no badges after it', async () => {
  state.page = reactive({
    url: '/admin',
    props: {
      craft: {
        app: {
          version: '6.0.0-beta.2',
          edition: {name: 'Pro', handle: 'pro', value: 2},
          needsAttention: false,
        },
        maintenanceMode: false,
        devMode: false,
        general: {notifications: []},
        nav: [],
        navBadges: {},
      },
    },
  });
  const host = document.createElement('div');
  host.style.cssText =
    'display: grid; grid-template-columns: max-content; padding-inline: 40px';
  document.body.append(host);
  app = createApp(GlobalFooterStatus);
  app.mount(host);
  await nextTick();
  const version = host.querySelector<HTMLElement>(
    '.about-craft-trigger__version'
  )!;

  await vi.waitFor(() => expect(version.textContent).toContain('6.0.0-beta.2'));
  await vi.waitFor(() => expect(version.clientWidth).toBeGreaterThan(0));

  expect(host.querySelector('craft-badge')).toBeNull();
  expect(version.scrollWidth).toBeLessThanOrEqual(version.clientWidth);
});
