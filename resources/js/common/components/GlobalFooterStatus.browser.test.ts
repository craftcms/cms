import '../../../css/cp.css';
import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/popover/popover';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, nextTick, reactive, type App} from 'vue';
import GlobalFooterStatus from './GlobalFooterStatus.vue';

const state = vi.hoisted(() => ({
  page: null as any,
  canary: {current: {status: 'idle'}} as any,
}));

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => state.page,
}));
vi.mock('@/modules/canary/auto-update', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  get canaryUpdate() {
    return state.canary;
  },
}));

let app: App | null = null;

afterEach(() => {
  app?.unmount();
  app = null;
  document.body.innerHTML = '';
  state.canary.current = {status: 'idle'};
});

/** Mounts the status in a column as wide as its content, as the footer's is. */
async function mount(
  devMode: boolean,
  needsAttention = false
): Promise<HTMLElement> {
  state.page = reactive({
    url: '/admin',
    props: {
      craft: {
        app: {
          version: '6.0.0-beta.2',
          canaryVersion: '6.0.0-beta.2-20261219.2',
          edition: {name: 'Pro', handle: 'pro', value: 2},
          needsAttention,
        },
        maintenanceMode: false,
        devMode,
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

  return host;
}

it('shows Craft’s whole version in a column as wide as its content, with no badges after it', async () => {
  const host = await mount(false);
  const version = host.querySelector<HTMLElement>(
    '.about-craft-trigger__version'
  )!;

  await vi.waitFor(() => expect(version.textContent).toContain('6.0.0-beta.2'));
  await vi.waitFor(() => expect(version.clientWidth).toBeGreaterThan(0));

  expect(host.querySelector('craft-badge')).toBeNull();
  expect(host.querySelector('.global-footer-status__separator')).toBeNull();
  expect(version.scrollWidth).toBeLessThanOrEqual(version.clientWidth);
});

it('puts a hairline between the version and the badges after it, as far from each', async () => {
  const host = await mount(true);
  const badge = () =>
    host.querySelector<HTMLElement>('.global-footer-status__badge');
  await vi.waitFor(() => expect(badge()?.offsetWidth).toBeGreaterThan(0));
  const separator = host.querySelector<HTMLElement>(
    '.global-footer-status__separator'
  )!;
  const version = host
    .querySelector('.about-craft-trigger__version')!
    .getBoundingClientRect();
  const line = separator.getBoundingClientRect();

  expect(separator.getAttribute('aria-hidden')).toBe('true');
  expect(line.width).toBe(1);
  expect(line.left - version.right).toBeGreaterThan(0);
  expect(line.left - version.right).toBeCloseTo(
    badge()!.getBoundingClientRect().left - line.right,
    0
  );
});

it('reads “Craft CMS”, the edition, and the version, then the dot that marks something to act on, centered beside it', async () => {
  const host = await mount(false, true);
  const button = host.querySelector<HTMLElement>('#about-craft-trigger')!;
  const dot = () =>
    host.querySelector<HTMLElement>('.about-craft-trigger__trailing-dot');
  await vi.waitFor(() => expect(dot()?.offsetWidth).toBeGreaterThan(0));
  const version = host
    .querySelector('.about-craft-trigger__version')!
    .getBoundingClientRect();
  const mark = dot()!.getBoundingClientRect();
  const middle = (rect: DOMRect) => rect.top + rect.height / 2;

  expect(button.textContent!.replace(/\s+/g, ' ').trim()).toMatch(
    /^Craft CMS Pro .* 6\.0\.0-beta\.2-20261219\.2 \(Canary\)$/
  );
  expect(button.lastElementChild).toBe(dot());
  expect(mark.left).toBeGreaterThan(version.right);
  expect(middle(mark)).toBeCloseTo(middle(version), 0);
  expect(host.querySelector('.about-craft-trigger__dot')).toBeNull();
  expect(
    getComputedStyle(host.querySelector('.about-craft-trigger__badge')!)
      .maskImage
  ).toBe('none');
});

it('shows a Canary update’s spinner as tall as the badges, and centered with them', async () => {
  state.canary.current = {
    status: 'updating',
    version: '6.0.0-beta.2-20261220.1',
  };
  const host = await mount(true);
  const spinner = () =>
    host.querySelector<HTMLElement>('.canary-update-status craft-spinner');
  const badge = () => host.querySelector<HTMLElement>('craft-badge');
  await vi.waitFor(() => expect(spinner()?.offsetWidth).toBeGreaterThan(0));
  await vi.waitFor(() => expect(badge()?.offsetWidth).toBeGreaterThan(0));
  const mark = spinner()!.getBoundingClientRect();
  const pill = badge()!.getBoundingClientRect();

  expect(pill.height).toBeGreaterThan(10);
  expect(mark.height).toBeCloseTo(pill.height, 0);
  expect(mark.width).toBeCloseTo(pill.height, 0);
  expect(mark.top).toBeCloseTo(pill.top, 0);
});
