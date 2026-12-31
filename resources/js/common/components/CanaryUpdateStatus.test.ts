import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, h, nextTick, reactive, ref, type App} from 'vue';

/** Craft CMS Canary's update status in the footer and “About Craft CMS”. */

const canary = vi.hoisted(() => ({
  state: null as any,
  started: false,
  findUpdate: vi.fn(),
  installUpdate: vi.fn(),
  // Names the build it compares with, as the real one names its commit
  changesUrl: vi.fn((_version: string): string | null => null),
}));
const post = vi.hoisted(() => vi.fn());
const announce = vi.hoisted(() => vi.fn());

vi.mock('@/common/announcer', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  announce,
}));

vi.mock('@/modules/canary/auto-update', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  get canaryUpdate() {
    return canary.state;
  },
  canaryAutoUpdatesStarted: () => canary.started,
  findUpdate: canary.findUpdate,
  installUpdate: canary.installUpdate,
  changesUrl: canary.changesUrl,
}));
vi.mock('@craftcms/ui', async () => ({
  ...(await vi.importActual<typeof import('@craftcms/ui')>('@craftcms/ui')),
  actionClient: {get: vi.fn(() => new Promise(() => {})), post},
  formattingLocale: () => 'en-US',
}));
vi.mock('@inertiajs/vue3', () => ({router: {reload: vi.fn()}}));
vi.mock('@actions/App/AboutCraftController', () => ({
  default: {url: () => '/actions/app/about-craft'},
}));
vi.mock('@actions/Updates/UpdatesController', () => ({
  check: {url: () => '/updates/check'},
}));
vi.mock('@actions/Utilities/UtilitiesController', () => ({
  show: {url: () => '/utilities/updates'},
}));
vi.mock('@/common/composables/useCraftData', () => ({
  default: () => ({
    app: ref({
      version: '6.0.0',
      canaryVersion: '6.1.0-alpha-20261219.2',
      edition: {name: 'Pro'},
      needsAttention: true,
    }),
  }),
}));

const {default: AboutCraftMenu} = await import('./AboutCraftMenu.vue');
const {default: AboutCraft} = await import('./AboutCraft.vue');

const next = '6.1.0-alpha-20261219.3';
let app: App | undefined;

afterEach(() => {
  app?.unmount();
  document.body.innerHTML = '';
  canary.started = false;
  vi.clearAllMocks();
  canary.changesUrl.mockReset();
  vi.unstubAllGlobals();
});

async function mount(
  current: object,
  component: any,
  props: object = {},
  checks: object = {}
): Promise<HTMLElement> {
  canary.state = reactive({
    current,
    checkedAt: Date.now() / 1000 - 120,
    checkFailed: false,
    available: null,
    ...checks,
  });
  const host = document.createElement('div');
  document.body.append(host);
  app = createApp({render: () => h(component, props)});
  app.mount(host);
  await nextTick();

  return host;
}

const footerButton = (host: HTMLElement) =>
  host.querySelector('#about-craft-trigger')!;

it('shows the dot after the version while there’s no update to show', async () => {
  const host = await mount({status: 'idle'}, AboutCraftMenu, {labelled: true});

  expect(
    footerButton(host).querySelector('.about-craft-trigger__trailing-dot')
  ).not.toBeNull();
  expect(footerButton(host).querySelector('.canary-update-status')).toBeNull();
  expect(announce).not.toHaveBeenCalled();
});

it('shows a spinner in the dot’s place while an update installs, and announces it', async () => {
  const host = await mount(
    {status: 'updating', version: next},
    AboutCraftMenu,
    {labelled: true}
  );
  const button = footerButton(host);

  expect(button.querySelector('.about-craft-trigger__trailing-dot')).toBeNull();
  expect(button.querySelector('.canary-update-status craft-spinner')).not.toBe(
    null
  );
  // Named in the button, and announced from outside it
  expect(button.textContent).toContain(`Updating Craft CMS Canary to ${next}`);
  // Announced as it changes, rather than left in a region to be read again
  canary.state.current = {status: 'updated', version: next};
  await nextTick();
  expect(announce).toHaveBeenCalledWith(
    `Craft CMS Canary was updated to ${next}`
  );
});

it('shows an arrow in a blue circle after an update, or a warning when one failed', async () => {
  let host = await mount({status: 'updated', version: next}, AboutCraftMenu, {
    labelled: true,
  });
  expect(
    footerButton(host)
      .querySelector('.canary-update-status craft-icon')
      ?.getAttribute('name')
  ).toBe('circle-arrow-up');

  app?.unmount();
  document.body.innerHTML = '';
  host = await mount(
    {status: 'failed', version: next, error: 'Oops'},
    AboutCraftMenu,
    {labelled: true}
  );
  expect(
    footerButton(host)
      .querySelector('.canary-update-status craft-icon')
      ?.getAttribute('name')
  ).toBe('triangle-exclamation');
});

it('keeps the header’s edition button as it is', async () => {
  const host = await mount({status: 'updating', version: next}, AboutCraftMenu);

  expect(footerButton(host).querySelector('.canary-update-status')).toBeNull();
  canary.state.current = {status: 'updated', version: next};
  await nextTick();
  expect(announce).not.toHaveBeenCalled();
});

const info = {
  version: '6.1.0-alpha-20261219.2',
  edition: 'Pro',
  trial: null,
  updates: {cached: true, total: 0, dateFetched: new Date().toISOString()},
};

it('shows Canary’s updates in About Craft CMS in place of Craft’s, with a way to check Packagist', async () => {
  canary.started = true;
  canary.findUpdate.mockResolvedValue({version: null, answered: true});
  const host = await mount({status: 'idle'}, AboutCraft, {info});
  const row = host.querySelector('.canary-update-row')!;

  expect(host.querySelector('.about-craft-updates')).toBeNull();
  expect(row.textContent).toContain('Up to date');
  expect(row.textContent).toContain('Checked 2 minutes ago');

  row.querySelector<HTMLElement>('.canary-update-row__check')!.click();
  expect(canary.findUpdate).toHaveBeenCalledWith({refresh: true});
  expect(post).not.toHaveBeenCalled();
});

it('only says a build is available when checking, in every About Craft CMS on the page, and installs it when asked to', async () => {
  canary.started = true;
  // As the real one does, it shares what it found
  canary.findUpdate.mockImplementation(async () => {
    canary.state.available = next;
    return {version: next, answered: true};
  });
  // Such as the dashboard widget's and the footer popover's
  const host = await mount({status: 'idle'}, () =>
    h('div', [h(AboutCraft, {info}), h(AboutCraft, {info})])
  );
  const rows = host.querySelectorAll('.canary-update-row');
  const checked = rows[0]!;
  const other = rows[1]!;

  checked.querySelector<HTMLElement>('.canary-update-row__check')!.click();
  await vi.waitFor(() =>
    expect(checked.textContent).toContain(`${next} is available`)
  );
  expect(other.textContent).toContain(`${next} is available`);
  expect(other.textContent).not.toContain('Up to date');
  expect(checked.querySelector('.canary-update-row__check')).toBeNull();
  expect(canary.installUpdate).not.toHaveBeenCalled();

  other.querySelector<HTMLElement>('.canary-update-row__update')!.click();
  expect(canary.installUpdate).toHaveBeenCalledWith(next);
});

it('labels the check button with a tooltip, and hands its focus to Update when a check finds a build', async () => {
  canary.started = true;
  canary.findUpdate.mockImplementation(async () => {
    // Shared before the check resolves, so the button goes first
    canary.state.available = next;
    await nextTick();
    return {version: next, answered: true};
  });
  const host = await mount({status: 'idle'}, AboutCraft, {info});
  const check = host.querySelector<HTMLElement>('.canary-update-row__check')!;
  const tooltip = host.querySelector('craft-tooltip[invoker-relation="label"]');

  expect(check.getAttribute('aria-label')).toBeNull();
  expect(tooltip?.getAttribute('for')).toBe(check.id);
  expect(tooltip?.textContent).toContain('Check for updates');

  check.focus();
  check.click();

  await vi.waitFor(() =>
    expect(document.activeElement).toBe(
      host.querySelector('.canary-update-row__update')
    )
  );
});

it('doesn’t claim it’s up to date when Packagist didn’t answer', async () => {
  canary.started = true;
  canary.findUpdate.mockResolvedValue({version: null, answered: false});
  let host = await mount({status: 'idle'}, AboutCraft, {info});
  let row = host.querySelector('.canary-update-row')!;

  row.querySelector<HTMLElement>('.canary-update-row__check')!.click();
  await vi.waitFor(() =>
    expect(row.textContent).toContain('Unable to fetch updates at this time.')
  );
  expect(row.textContent).not.toContain('Up to date');
  expect(row.textContent).not.toContain('Checked');

  // Nor when the scheduler's or another tab's check failed
  app?.unmount();
  document.body.innerHTML = '';
  host = await mount({status: 'idle'}, AboutCraft, {info}, {checkFailed: true});
  row = host.querySelector('.canary-update-row')!;
  expect(row.textContent).toContain('Unable to fetch updates at this time.');
  expect(row.textContent).not.toContain('Up to date');

  // Nor before Packagist has answered at all
  app?.unmount();
  document.body.innerHTML = '';
  host = await mount({status: 'idle'}, AboutCraft, {info}, {checkedAt: null});
  row = host.querySelector('.canary-update-row')!;
  expect(row.textContent).toContain('Not checked yet');
  expect(row.textContent).not.toContain('Up to date');
});

it('shows Craft’s own updates without auto-updates', async () => {
  const host = await mount({status: 'idle'}, AboutCraft, {info});

  expect(host.querySelector('.canary-update-row')).toBeNull();
  expect(host.querySelector('.about-craft-updates')).not.toBeNull();
});

it('offers to reload in About Craft CMS after an update', async () => {
  canary.started = true;
  const reload = vi.fn();
  vi.stubGlobal('location', {href: window.location.href, reload});
  const host = await mount({status: 'updated', version: next}, AboutCraft, {
    info,
  });
  const row = host.querySelector('.canary-update-row')!;

  expect(row.textContent).toContain(`Updated to ${next}`);
  expect(row.querySelector('.canary-update-row__check')).toBeNull();
  row.querySelector<HTMLElement>('.canary-update-row__reload')!.click();
  expect(reload).toHaveBeenCalledOnce();
});

it('says why an update failed in About Craft CMS, and can check again, but not while one installs', async () => {
  canary.started = true;
  let host = await mount(
    {
      status: 'failed',
      version: next,
      error: 'Your requirements could not be resolved.',
    },
    AboutCraft,
    {info}
  );
  let row = host.querySelector('.canary-update-row')!;
  expect(row.textContent).toContain('Your requirements could not be resolved.');
  expect(row.querySelector('.canary-update-row__check')).not.toBeNull();

  app?.unmount();
  document.body.innerHTML = '';
  host = await mount({status: 'updating', version: next}, AboutCraft, {info});
  row = host.querySelector('.canary-update-row')!;
  expect(row.textContent).toContain(`Updating to ${next}`);
  expect(row.querySelector('craft-button')).toBeNull();
});

it('links what changed in the build that’s available, or that was just installed, when it can', async () => {
  canary.started = true;
  canary.changesUrl.mockImplementation((version: string) =>
    version === next ? `https://github.com/compare/${version}` : null
  );
  const changes = (host: HTMLElement) =>
    host.querySelector<HTMLAnchorElement>('.canary-update-row__changes');

  let host = await mount(
    {status: 'idle'},
    AboutCraft,
    {info},
    {available: next}
  );
  expect(changes(host)?.href).toBe(`https://github.com/compare/${next}`);
  expect(changes(host)?.textContent).toContain('Compare changes');

  // After it installs, it's the build that was installed, not what's available
  app?.unmount();
  document.body.innerHTML = '';
  host = await mount(
    {status: 'updated', version: next},
    AboutCraft,
    {info},
    {
      available: '6.1.0-alpha-20261219.4',
    }
  );
  expect(changes(host)?.href).toBe(`https://github.com/compare/${next}`);

  // Nor when either version doesn't name its commit
  app?.unmount();
  document.body.innerHTML = '';
  host = await mount(
    {status: 'idle'},
    AboutCraft,
    {info},
    {
      available: '6.1.0-alpha-20261219.4',
    }
  );
  expect(changes(host)).toBeNull();
  expect(host.textContent).toContain('6.1.0-alpha-20261219.4 is available');
});
