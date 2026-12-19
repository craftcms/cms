import {createApp, h, nextTick, reactive} from 'vue';
import {
  afterEach,
  beforeEach,
  expect,
  it,
  vi,
  type MockInstance,
} from 'vite-plus/test';
import {router} from '@inertiajs/vue3';
import {install} from '@actions/PluginsController';
import RemoveController from '@actions/PluginStore/RemoveController';
import {useAnnouncer} from '@/common/composables/useAnnouncer';
import {createPlugin} from '../fixtures/plugins';
import PluginsList from './PluginsList.vue';

vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({props: pageProps}),
}));

const pageProps = reactive({
  readOnly: false,
  craft: {general: {allowUpdates: true}},
});

let app: ReturnType<typeof createApp>;
let container: HTMLElement;
let visit: MockInstance<typeof router.visit>;

async function settle() {
  await nextTick();
  for (const element of container.querySelectorAll('*')) {
    if ('updateComplete' in element) {
      await element.updateComplete;
    }
  }
  await nextTick();
}

function pluginInfo(installed: string[] = []) {
  return Object.fromEntries(
    ['alpha', 'beta'].map((handle) => [
      handle,
      createPlugin({
        handle,
        name: handle,
        packageName: `craftcms/${handle}`,
        isInstalled: installed.includes(handle),
        isEnabled: installed.includes(handle),
      }),
    ])
  );
}

let props: {
  pluginInfo: ReturnType<typeof pluginInfo>;
  licenseInfo: Record<string, Record<string, unknown>>;
};

async function mount() {
  props = reactive({pluginInfo: pluginInfo(), licenseInfo: {}});
  container = document.createElement('div');
  document.body.append(container);
  app = createApp({render: () => h(PluginsList, props as never)});
  app.mount(container);
  await settle();
}

function installItem(handle = 'alpha') {
  return [...container.querySelectorAll('craft-action-item')].find((item) => {
    const action = item.action;
    return (
      action &&
      typeof action === 'object' &&
      action.type === 'http' &&
      action.url === install({handle}).url
    );
  })!;
}

async function state(handle: string, state: string, message?: string) {
  installItem(handle).dispatchEvent(
    new CustomEvent('craft-state-change', {
      bubbles: true,
      composed: true,
      detail: {state, actionType: 'http', message},
    })
  );
  await settle();
}

function messages() {
  return [...container.querySelectorAll('[role="region"]')].map(
    (element) => element.textContent
  );
}

beforeEach(() => {
  pageProps.craft.general.allowUpdates = true;
  vi.stubGlobal(
    'fetch',
    vi.fn(
      async () => new Response('<svg xmlns="http://www.w3.org/2000/svg"></svg>')
    )
  );
  visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
  useAnnouncer().announcement.value = null;
});

afterEach(() => {
  app?.unmount();
  container?.remove();
  vi.clearAllTimers();
  vi.useRealTimers();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

it('shows complete, safe, accessible diagnostics after the real install menu closes', async () => {
  await mount();
  const item = installItem();
  const menu = item.closest('craft-action-menu')!;
  menu.querySelector('craft-button')!.click();
  await settle();
  expect(menu.open).toBe(true);
  let resolveRequest!: (response: Response) => void;
  const request = new Promise<Response>((resolve) => {
    resolveRequest = resolve;
  });
  vi.stubGlobal(
    'fetch',
    vi.fn(() => request)
  );
  item.shadowRoot!.querySelector('button')!.click();
  await settle();
  expect(menu.open).toBe(false);
  const message =
    '<img src=x onerror=alert(1)>\n\n' +
    'x'.repeat(2000) +
    '\nline'.repeat(10000);
  resolveRequest(new Response(JSON.stringify({message}), {status: 500}));
  await vi.waitFor(() => expect(messages()).toEqual([message]));
  const region = container.querySelector('[role="region"]')!;
  expect(region.querySelector('img')).toBeNull();
  expect(region.getAttribute('tabindex')).toBe('0');
  expect(region.getAttribute('aria-label')).toBe('An error occurred.');
  expect(useAnnouncer().announcement.value).toBe(
    'An error occurred. <img src=x onerror=alert(1)>'
  );
  expect(visit).not.toHaveBeenCalled();
});

it('keeps accumulated failures through idle and timeouts until another action starts', async () => {
  await mount();
  vi.useFakeTimers();
  await state('alpha', 'error', 'First');
  await state('beta', 'error', 'Other');
  await state('alpha', 'error', 'Latest');
  await state('alpha', 'idle');
  await vi.advanceTimersByTimeAsync(6000);
  expect(messages()).toEqual(['First', 'Other', 'Latest']);
  expect(visit).not.toHaveBeenCalled();
  await state('beta', 'loading');
  expect(messages()).toEqual([]);
  await state('beta', 'error', 'New failure');
  expect(messages()).toEqual(['New failure']);
});

it('swaps the row’s menu for a spinner during a request, then updates the row from the response', async () => {
  await mount();
  const item = installItem();
  const menu = item.closest('craft-action-menu')!;
  const cell = item.closest('.row-action-menu')!;
  let resolveRequest!: (response: Response) => void;
  vi.stubGlobal(
    'fetch',
    vi.fn(
      () =>
        new Promise<Response>((resolve) => {
          resolveRequest = resolve;
        })
    )
  );

  item.shadowRoot!.querySelector('button')!.click();
  await settle();

  expect(cell.querySelector('craft-spinner')).not.toBeNull();
  expect(getComputedStyle(menu).visibility).toBe('hidden');
  expect(container.querySelectorAll('craft-spinner')).toHaveLength(1);
  expect(cell.querySelector('craft-spinner')!.label).toBe(
    'Running “Install” for alpha'
  );

  resolveRequest(
    new Response(
      JSON.stringify({
        plugin: createPlugin({
          handle: 'alpha',
          name: 'alpha',
          packageName: 'craftcms/alpha',
          isInstalled: true,
          isEnabled: true,
        }),
      })
    )
  );
  await vi.waitFor(() =>
    expect(container.querySelector('craft-spinner')).toBeNull()
  );
  await settle();

  expect(getComputedStyle(menu).visibility).not.toBe('hidden');
  const labels = [...menu.querySelectorAll('craft-action-item')].map((item) =>
    item.textContent?.trim()
  );
  expect(labels).toContain('Uninstall');
  expect(labels).not.toContain('Install');
  expect(installItem('beta')).toBeDefined();
  expect(visit).not.toHaveBeenCalled();
});

it('layers license details over page rows and an action’s update over both, until the server sends newer rows', async () => {
  await mount();
  const labels = (handle = 'alpha') =>
    [...container.querySelectorAll('craft-action-item')]
      .filter((item) =>
        item.closest('tr, [role="row"]')?.textContent?.includes(handle)
      )
      .map((item) => item.textContent?.trim());
  installItem().dispatchEvent(
    new CustomEvent('craft-state-change', {
      bubbles: true,
      composed: true,
      detail: {
        state: 'success',
        actionType: 'http',
        data: {
          plugin: {
            ...pluginInfo(['alpha']).alpha,
            isComposerInstalled: undefined,
          },
        },
      },
    })
  );
  await settle();
  expect(labels()).toContain('Uninstall');

  props.licenseInfo = {
    alpha: {
      isInstalled: false,
      isEnabled: false,
      isComposerInstalled: true,
      licenseKey: 'KEY',
    },
    beta: {isInstalled: true, isEnabled: true, licenseKey: 'KEY'},
  };
  await settle();
  expect(labels()).toContain('Uninstall');
  expect(labels('beta')).toContain('Uninstall');

  container.querySelector('craft-action-item')!.dispatchEvent(
    new CustomEvent('craft-state-change', {
      bubbles: true,
      composed: true,
      detail: {
        state: 'success',
        actionType: 'http',
        data: {plugin: {...pluginInfo(['alpha']).alpha, isEnabled: false}},
      },
    })
  );
  await settle();
  const alphaRow = [...container.querySelectorAll('tr, [role="row"]')].find(
    (row) => row.textContent?.includes('alpha')
  );
  expect(alphaRow?.textContent).toContain('Disabled');

  props.pluginInfo = pluginInfo();
  await settle();
  expect(labels()).toContain('Install');
  expect(labels()).not.toContain('Uninstall');
});

it('finishes a request even when the row changes while it runs', async () => {
  await mount();
  const item = installItem();
  let resolveRequest!: (response: Response) => void;
  vi.stubGlobal(
    'fetch',
    vi.fn(
      () =>
        new Promise<Response>((resolve) => {
          resolveRequest = resolve;
        })
    )
  );
  item.shadowRoot!.querySelector('button')!.click();
  await settle();
  expect(container.querySelector('craft-spinner')).not.toBeNull();

  props.licenseInfo = {
    alpha: {isInstalled: true, isEnabled: true, licenseKey: 'KEY'},
  };
  await settle();
  resolveRequest(
    new Response(JSON.stringify({plugin: pluginInfo(['alpha']).alpha}))
  );

  await vi.waitFor(() =>
    expect(container.querySelector('craft-spinner')).toBeNull()
  );
});

it('uses a fallback when an error has no message', async () => {
  await mount();
  await state('alpha', 'error');
  expect(messages()).toEqual(['Request failed']);
  expect(useAnnouncer().announcement.value).toBe(
    'An error occurred. Request failed'
  );
});

it('does not steal focus on failure', async () => {
  await mount();
  const invoker = installItem('beta')
    .closest('craft-action-menu')!
    .querySelector('craft-button')!;
  invoker.focus();
  await state('alpha', 'error', 'Details');
  expect(document.activeElement).toBe(invoker);
});

it('posts one removal for the chosen plugin and stops listening once unmounted', async () => {
  const post = vi.spyOn(router, 'post').mockImplementation(() => {});
  await mount();
  window.dispatchEvent(
    new CustomEvent('action:remove-plugin', {
      detail: {packageName: 'craftcms/beta'},
    })
  );
  expect(post).toHaveBeenCalledExactlyOnceWith(RemoveController.index(), {
    packageName: 'craftcms/beta',
  });
  app.unmount();
  window.dispatchEvent(
    new CustomEvent('action:remove-plugin', {
      detail: {packageName: 'craftcms/beta'},
    })
  );
  expect(post).toHaveBeenCalledOnce();
});

it('disables package removal but keeps downloaded plugins installable without Composer', async () => {
  pageProps.craft.general.allowUpdates = false;
  await mount();

  const removeItems = [
    ...container.querySelectorAll('craft-action-item'),
  ].filter((item) => item.textContent?.includes('Remove'));
  expect(removeItems).toHaveLength(2);
  expect(removeItems.every((item) => item.disabled)).toBe(true);
  expect(installItem().disabled).toBe(false);
});
