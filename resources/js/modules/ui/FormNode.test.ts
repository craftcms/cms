import {afterEach, expect, it, vi} from 'vite-plus/test';
import {createApp, h, nextTick, type App} from 'vue';
import {createCpComponentRegistry} from '@/bootstrap/components';
import {registerUiComponents} from './register';
import type {UiNodePayload} from './types';
import UiRenderer from './UiRenderer.vue';

const {visit} = vi.hoisted(() => ({visit: vi.fn()}));

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  router: {visit},
}));

let app: App | undefined;

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
  visit.mockReset();
  vi.unstubAllGlobals();
});

const button = (uid: string, submit = true): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Button',
  component: 'craft:button',
  uid,
  props: {
    label: uid,
    icon: null,
    iconOnly: false,
    url: null,
    slideout: false,
    submit,
  },
});

const form = (
  props: Record<string, unknown>,
  children: UiNodePayload[]
): UiNodePayload => ({
  type: 'CraftCms\\Cms\\Ui\\Nodes\\Form',
  component: 'craft:form',
  uid: 'rebuild',
  props: {action: '/admin/rebuild', method: 'post', ...props},
  children,
});

const textField = (name: string): UiNodePayload => ({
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

async function mount(
  nodes: UiNodePayload[],
  values: Record<string, unknown> = {}
): Promise<HTMLElement> {
  vi.stubGlobal(
    'fetch',
    vi.fn().mockResolvedValue(new Response('<svg></svg>'))
  );
  const container = document.createElement('div');
  document.body.append(container);
  app = createApp({
    render: () =>
      h(UiRenderer, {
        payload: {
          scope: [],
          refreshable: false,
          nodes,
          values,
          errors: [],
          globalErrors: [],
        },
      }),
  });
  const components = createCpComponentRegistry();
  registerUiComponents(components);
  components.install(app);
  app.mount(container);
  await nextTick();

  return container;
}

const buttonIn = (container: HTMLElement, uid: string) =>
  container.querySelector<HTMLElement & {loading: boolean}>(
    `craft-button[data-ui-node="${uid}"]`
  )!;

it('sends its request when a submit button in it is pressed', async () => {
  const container = await mount([
    form({params: {force: 1}}, [button('go'), button('other', false)]),
  ]);

  buttonIn(container, 'other').click();
  expect(visit).not.toHaveBeenCalled();

  buttonIn(container, 'go').click();
  expect(visit).toHaveBeenCalledWith(
    '/admin/rebuild',
    expect.objectContaining({
      method: 'post',
      data: {force: 1},
      preserveState: 'errors',
    })
  );
  expect(buttonIn(container, 'go').getAttribute('type')).toBe('button');
});

it('shows its submit buttons loading while the request runs', async () => {
  const container = await mount([form({}, [button('go')])]);

  buttonIn(container, 'go').click();
  const options = visit.mock.calls[0]![1];

  options.onStart();
  await nextTick();
  expect(buttonIn(container, 'go').loading).toBe(true);

  buttonIn(container, 'go').click();
  expect(visit).toHaveBeenCalledOnce();

  options.onFinish();
  await nextTick();
  expect(buttonIn(container, 'go').loading).toBe(false);
});

it('sends nothing unless its confirmation is accepted', async () => {
  const confirm = vi.fn().mockReturnValue(false);
  vi.stubGlobal('confirm', confirm);
  const container = await mount([form({confirm: 'Sure?'}, [button('go')])]);

  buttonIn(container, 'go').click();
  expect(confirm).toHaveBeenCalledWith('Sure?');
  expect(visit).not.toHaveBeenCalled();

  confirm.mockReturnValue(true);
  buttonIn(container, 'go').click();
  expect(visit).toHaveBeenCalledOnce();
});

it('leaves a submit button outside a form to submit the screen', async () => {
  const container = await mount([button('save')]);

  expect(buttonIn(container, 'save').getAttribute('type')).toBe('submit');
});

it('sends the values of the controls inside it, and shows its errors on them', async () => {
  const container = await mount(
    [
      form({params: {force: 1}}, [textField('inside'), button('go')]),
      textField('outside'),
    ],
    {inside: 'in', outside: 'out'}
  );

  buttonIn(container, 'go').click();
  const [, options] = visit.mock.calls[0]!;
  expect(options.data).toEqual({inside: 'in', force: 1});

  options.onError({inside: 'Inside is invalid.'});
  await nextTick();
  expect(container.textContent).toContain('Inside is invalid.');

  options.onStart();
  await nextTick();
  expect(container.textContent).not.toContain('Inside is invalid.');
});
