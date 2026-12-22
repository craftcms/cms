import '../../css/cp.css';
import {createApp, nextTick, type App} from 'vue';
import {router} from '@inertiajs/vue3';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser/context';
import {createCpComponentRegistry} from '@/bootstrap/components';
import {registerUiComponents} from '@/modules/ui/register';
import type {UiPayload} from '@/modules/ui/types';
import UiPage from './Ui.vue';

const {submit} = vi.hoisted(() => ({submit: vi.fn()}));

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  usePage: () => ({props: {}}),
  setLayoutProps: vi.fn(),
  useForm: () => {
    const form = {
      errors: {},
      hasErrors: false,
      isDirty: false,
      processing: false,
      data: () => ({}),
      defaults: vi.fn(),
      clearErrors: () => form,
      transform: () => form,
      submit,
    };

    return form;
  },
}));

let app: App | undefined;

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
  submit.mockReset();
  vi.restoreAllMocks();
});

const textField = (name: string): UiPayload['nodes'][number] => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
  component: 'craft:field',
  props: {label: name},
  gridItem: true,
  control: {
    type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
    component: 'craft:text',
    props: {},
    path: [name],
    deltaGroup: [name],
    mode: 'editable',
  },
});

// Two fields, since a form with only one submits on Enter without a submit button.
const payload: UiPayload = {
  scope: [],
  refreshable: false,
  nodes: [textField('find'), textField('replace')],
  values: {find: '', replace: ''},
  errors: [],
  globalErrors: [],
};

it('submits once when Enter is pressed in a text field', async () => {
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp(UiPage, {
    ui: payload,
    submit: {method: 'post', url: '/admin/utilities/find-and-replace'},
  });
  const components = createCpComponentRegistry();
  registerUiComponents(components);
  components.install(app);
  app.mount(container);
  await nextTick();

  const input = await vi.waitFor(() => {
    const element = container.querySelector<HTMLInputElement>(
      'input:not([type="hidden"])'
    );
    expect(element).not.toBeNull();

    return element!;
  });

  await userEvent.click(input);
  await userEvent.keyboard('needle{Enter}');

  await vi.waitFor(() => expect(submit).toHaveBeenCalledOnce());
});

it('submits a Form node, not the screen around it, when Enter is pressed in its field', async () => {
  const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp(UiPage, {
    ui: {
      ...payload,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Form',
          component: 'craft:form',
          uid: 'search',
          props: {action: '/admin/search', method: 'post'},
          children: [textField('find'), textField('replace')],
        },
      ],
    },
    submit: {method: 'post', url: '/admin/utilities/find-and-replace'},
  });
  const components = createCpComponentRegistry();
  registerUiComponents(components);
  components.install(app);
  app.mount(container);
  await nextTick();

  const input = await vi.waitFor(() => {
    const element = container.querySelector<HTMLInputElement>(
      'input:not([type="hidden"])'
    );
    expect(element).not.toBeNull();

    return element!;
  });

  await userEvent.click(input);
  await userEvent.keyboard('needle{Enter}');

  await vi.waitFor(() => expect(visit).toHaveBeenCalledOnce());
  expect(visit).toHaveBeenCalledWith(
    '/admin/search',
    expect.objectContaining({method: 'post'})
  );
  expect(submit).not.toHaveBeenCalled();
});
