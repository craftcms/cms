import {afterEach, describe, expect, it, vi} from 'vite-plus/test';
import {createApp, h, nextTick, type App} from 'vue';
import {createCpComponentRegistry} from '@/bootstrap/components';
import {SlideoutControllerKey} from '@/common/slideouts/types';
import {registerUiComponents} from './register';
import type {UiNodePayload, UiValues} from './types';
import UiRenderer from './UiRenderer.vue';

const {visit, request, showMessagesFromResponse} = vi.hoisted(() => ({
  visit: vi.fn(),
  request: vi.fn(),
  showMessagesFromResponse: vi.fn(),
}));

vi.mock('@inertiajs/vue3', async () => ({
  ...(await vi.importActual('@inertiajs/vue3')),
  router: {visit},
}));

vi.mock('@craftcms/ui/utilities/api/http', async () => ({
  ...(await vi.importActual('@craftcms/ui/utilities/api/http')),
  http: {request},
}));

const confirmInDialog = vi.hoisted(() => vi.fn());
vi.mock('@craftcms/ui/utilities/confirm-dialog', async () => ({
  ...(await vi.importActual('@craftcms/ui/utilities/confirm-dialog')),
  confirmInDialog,
}));

vi.mock('@/modules/messages', async () => ({
  ...(await vi.importActual('@/modules/messages')),
  showMessagesFromResponse,
}));

let app: App | undefined;

afterEach(() => {
  app?.unmount();
  app = undefined;
  document.body.innerHTML = '';
  visit.mockReset();
  request.mockReset();
  showMessagesFromResponse.mockReset();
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
  values: UiValues = {},
  slideout?: object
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
  if (slideout) {
    app.provide(SlideoutControllerKey, slideout as any);
  }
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
    })
  );
  expect(buttonIn(container, 'go').getAttribute('type')).toBe('button');
});

it('stays mounted only when the response is for the same screen', async () => {
  const container = await mount([form({}, [button('go')])]);

  buttonIn(container, 'go').click();
  const {preserveState} = visit.mock.calls[0]![1];

  expect(preserveState({url: location.pathname})).toBe(true);
  expect(preserveState({url: '/admin/elsewhere'})).toBe(false);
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
  confirmInDialog.mockResolvedValue(false);
  const container = await mount([form({confirm: 'Sure?'}, [button('go')])]);

  buttonIn(container, 'go').click();
  await vi.waitFor(() =>
    expect(confirmInDialog).toHaveBeenCalledWith(
      expect.objectContaining({message: 'Sure?'})
    )
  );
  await nextTick();
  expect(visit).not.toHaveBeenCalled();

  confirmInDialog.mockResolvedValue(true);
  buttonIn(container, 'go').click();
  await vi.waitFor(() => expect(visit).toHaveBeenCalledOnce());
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
  await vi.waitFor(() =>
    expect(
      container
        .querySelector('[aria-invalid="true"]')
        ?.contains(document.activeElement)
    ).toBe(true)
  );

  options.onStart();
  await nextTick();
  expect(container.textContent).not.toContain('Inside is invalid.');
});

describe('in a slideout', () => {
  const slideout = () => ({
    instance: {containerId: 'slideout-1'},
    reload: vi.fn().mockResolvedValue(undefined),
  });

  it('sends its request directly, then reloads the slideout', async () => {
    const panel = slideout();
    request.mockResolvedValue({data: {message: 'Done.'}});
    const container = await mount(
      [form({params: {force: 1}}, [textField('inside'), button('go')])],
      {inside: 'in'},
      panel
    );

    buttonIn(container, 'go').click();
    await vi.waitFor(() => expect(panel.reload).toHaveBeenCalled());

    expect(visit).not.toHaveBeenCalled();
    expect(request).toHaveBeenCalledWith({
      url: '/admin/rebuild',
      method: 'post',
      data: {inside: 'in', force: 1},
      headers: {'X-Craft-Container-Id': 'slideout-1'},
    });
    expect(showMessagesFromResponse).toHaveBeenCalledWith({message: 'Done.'});
    expect(panel.reload).toHaveBeenCalledWith({
      href: undefined,
      preserveState: true,
    });
  });

  it('visits the screen a navigating form responds with, closing the slideout', async () => {
    const panel = {...slideout(), close: vi.fn()};
    const container = await mount(
      [form({navigates: true, params: {force: 1}}, [button('go')])],
      {},
      panel
    );

    buttonIn(container, 'go').click();

    expect(request).not.toHaveBeenCalled();
    expect(panel.close).toHaveBeenCalledWith({force: true});
    expect(visit).toHaveBeenCalledWith(
      '/admin/rebuild',
      expect.objectContaining({method: 'post', data: {force: 1}})
    );
  });

  it('sends the browser to fetch a file the response points to', async () => {
    const panel = slideout();
    const assign = vi
      .spyOn(window.location, 'assign')
      .mockImplementation(() => {});
    request.mockResolvedValue({
      data: {message: 'Backup created.', downloadUrl: '/admin/backup?token=a'},
    });
    const container = await mount([form({}, [button('go')])], {}, panel);

    buttonIn(container, 'go').click();
    await vi.waitFor(() => expect(panel.reload).toHaveBeenCalled());

    expect(assign).toHaveBeenCalledWith('/admin/backup?token=a');
  });

  it('shows the errors it gets back on its controls', async () => {
    const panel = slideout();
    request.mockRejectedValue({
      isHttpError: true,
      response: {status: 400, data: {errors: {inside: ['Inside is invalid.']}}},
    });
    const container = await mount(
      [form({}, [textField('inside'), button('go')])],
      {},
      panel
    );

    buttonIn(container, 'go').click();
    await vi.waitFor(() =>
      expect(container.textContent).toContain('Inside is invalid.')
    );
    expect(panel.reload).not.toHaveBeenCalled();
    expect(buttonIn(container, 'go').loading).toBe(false);
  });

  it('reloads the slideout at its action with its values when it gets', async () => {
    const panel = slideout();
    const container = await mount(
      [form({method: 'get'}, [textField('inside'), button('go')])],
      {inside: 'in'},
      panel
    );

    buttonIn(container, 'go').click();
    await vi.waitFor(() => expect(panel.reload).toHaveBeenCalled());

    expect(request).not.toHaveBeenCalled();
    expect(panel.reload).toHaveBeenCalledWith({
      href: '/admin/rebuild?inside=in',
      preserveState: true,
    });
  });
});
