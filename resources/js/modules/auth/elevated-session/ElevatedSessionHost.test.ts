import {createApp, nextTick} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';

const manager = vi.hoisted(() => ({
  state: {
    active: true,
    checking: false,
    loginName: 'admin@example.com',
    alternativeLoginMethods: null,
  },
  cancel: vi.fn(),
  confirm: vi.fn(),
}));

vi.mock('./manager', async () => {
  const {reactive, readonly} = await import('vue');

  return {
    elevatedSessionManager: {
      state: readonly(reactive(manager.state)),
      cancel: manager.cancel,
      confirm: manager.confirm,
    },
  };
});

vi.mock('@/common/components/Modal.vue', () => ({
  default: {
    props: {isActive: Boolean},
    emits: ['close', 'opened'],
    template:
      '<div v-if="isActive"><button class="overlay" @click="$emit(\'close\')">Close</button><slot /></div>',
  },
}));

vi.mock('@/modules/auth/components/login/login-form.js', () => ({}));

// `craft-pane` is a native custom element, so there's nothing to mock: the
// template compiler passes it straight through and its children stay in the
// light DOM where these queries can reach them.

vi.mock('@/common/components/HtmlFragmentRenderer.vue', () => ({
  default: {template: '<div></div>'},
}));

import {ConfigService} from '@craftcms/ui';
import ElevatedSessionHost from './ElevatedSessionHost.vue';

describe('ElevatedSessionHost', () => {
  let app: ReturnType<typeof createApp>;
  let container: HTMLElement;

  async function mount(config: Record<string, unknown>): Promise<void> {
    ConfigService.getInstance().initialize(config);
    container = document.createElement('div');
    document.body.append(container);
    app = createApp(ElevatedSessionHost);
    app.mount(container);
    await nextTick();
  }

  beforeEach(async () => {
    manager.cancel.mockClear();
    manager.confirm.mockClear();
    await mount({
      actionUrl: 'https://example.test/admin/actions',
      baseCpUrl: 'https://example.test/admin',
      useEmailAsUsername: true,
    });
  });

  afterEach(() => {
    app.unmount();
    container.remove();
    ConfigService.resetInstance();
  });

  it('signs in through the control panel login route in the control panel', () => {
    expect(
      container.querySelector('craft-login-form')?.getAttribute('action')
    ).toBe('https://example.test/admin/login');
  });

  // Site pages, such as the front-end two-step verification setup screen, don't
  // send `baseCpUrl`, so they mustn't reveal the control panel's URL.
  it('signs in through the site login action outside the control panel', async () => {
    app.unmount();
    container.remove();
    await mount({
      actionUrl: 'https://example.test/actions',
      useEmailAsUsername: true,
    });

    expect(
      container.querySelector('craft-login-form')?.getAttribute('action')
    ).toBe('https://example.test/actions/users/login');
  });

  it('leaves dialog semantics to the modal it renders in', () => {
    const pane = container.querySelector('craft-pane');
    if (!pane) throw new Error('Expected the elevated-session pane.');

    expect(pane.hasAttribute('role')).toBe(false);
    expect(pane.hasAttribute('aria-modal')).toBe(false);
    expect(pane.querySelector('h1')?.textContent).toContain(
      'Confirm your identity.'
    );
  });

  it('renders the server-selected identity and confirms login success', () => {
    const loginForm = container.querySelector('craft-login-form')!;
    const event = new CustomEvent('craft:login:success', {
      bubbles: true,
      cancelable: true,
    });

    loginForm.dispatchEvent(event);

    expect(loginForm.getAttribute('static-email')).toBe('admin@example.com');
    expect(event.defaultPrevented).toBe(true);
    expect(manager.confirm).toHaveBeenCalledOnce();
  });

  it('cancels when the modal requests dismissal', () => {
    container.querySelector<HTMLButtonElement>('.overlay')!.click();

    expect(manager.cancel).toHaveBeenCalledOnce();
  });
});
