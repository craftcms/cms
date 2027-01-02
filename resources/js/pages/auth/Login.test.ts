import {createApp, h, nextTick, type App} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';

const pageProps: {messages: object[]} = {messages: []};
vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => ({props: pageProps}),
}));
const announce = vi.fn();
vi.mock('@/common/composables/useAnnouncer', () => ({
  useAnnouncer: () => ({announce}),
}));
vi.mock('@/common/composables/useCraftData', () => ({
  default: () => ({general: {useEmailAsUsername: false}}),
}));
vi.mock('@/common/layouts/AuthBase.vue', () => ({
  default: {
    render(this: any) {
      return h('div', this.$slots.default?.());
    },
  },
}));

const {default: Login} = await import('./Login.vue');
let app: App;
let root: HTMLElement;

afterEach(() => {
  app?.unmount();
  root?.remove();
  pageProps.messages = [];
  announce.mockClear();
});

function mount(props: Record<string, unknown>) {
  root = document.createElement('div');
  document.body.append(root);
  app = createApp({render: () => h(Login, {action: '/login', ...props})});
  app.mount(root);
}

it('opens the reset password form when the server asks for it', async () => {
  mount({showResetPasswordForm: true});
  await nextTick();

  const form = root.querySelector('craft-login-form') as any;
  await form.updateComplete;

  expect(
    form.shadowRoot.querySelector('craft-login-reset-password')
  ).not.toBeNull();
});

it('leaves out the password form when passwords aren’t a login method', async () => {
  pageProps.messages = [
    {type: 'error', target: 'login', message: 'No account matches.'},
  ];
  mount({
    loginMethods: ['oauth'],
    oauthLoginButtons: ['<a href="/oauth/google/redirect">Google</a>'],
  });
  await nextTick();

  const form = root.querySelector('craft-login-form') as any;
  await form.updateComplete;

  expect(form.shadowRoot.querySelector('form')).toBeNull();
  expect(root.querySelector('a[href="/oauth/google/redirect"]')).not.toBeNull();
  expect(form.shadowRoot.querySelector('craft-callout')?.textContent).toContain(
    'No account matches.'
  );
  expect(announce).toHaveBeenCalledWith('No account matches.');
});

it('shows the password form when passwords are a login method', async () => {
  mount({loginMethods: ['password', 'oauth']});
  await nextTick();

  const form = root.querySelector('craft-login-form') as any;
  await form.updateComplete;

  expect(form.shadowRoot.querySelector('form')).not.toBeNull();
  expect(announce).not.toHaveBeenCalled();
});
