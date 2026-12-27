import {createApp, h, nextTick, type App} from 'vue';
import {afterEach, expect, it, vi} from 'vite-plus/test';

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => ({props: {messages: []}}),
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
});

it('opens the reset password form when the server asks for it', async () => {
  root = document.createElement('div');
  document.body.append(root);
  app = createApp({
    render: () => h(Login, {action: '/login', showResetPasswordForm: true}),
  });
  app.mount(root);
  await nextTick();

  const form = root.querySelector('craft-login-form') as any;
  await form.updateComplete;

  expect(
    form.shadowRoot.querySelector('craft-login-reset-password')
  ).not.toBeNull();
});
