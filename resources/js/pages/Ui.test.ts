import {
  createApp,
  defineComponent,
  h,
  inject,
  nextTick,
  onMounted,
  reactive,
  shallowRef,
  type ComponentPublicInstance,
} from 'vue';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {router} from '@inertiajs/vue3';
import type {
  UiChange,
  UiNodePayload,
  UiPayload,
  UiValue,
} from '@/modules/ui/types';
import {provideLayoutSlotRegistry} from '@/common/composables/layoutSlots';
import {ScreenContextKey} from '@/common/composables/screen';
import {SlideoutControllerKey} from '@/common/slideouts/types';
import {http} from '@craftcms/ui/utilities/api/http';
import LayoutSlotOutlet from '@/common/components/LayoutSlotOutlet.vue';
import ErrorSummary from '@/common/form/ErrorSummary.vue';
import {UiActiveTab} from '@/modules/ui/runtime';
import UiPage from './Ui.vue';

const state = vi.hoisted<{
  layout: ReturnType<typeof vi.fn>;
  post: ReturnType<typeof vi.fn>;
  refresh?: (
    values: UiPayload['values'],
    scope: string[]
  ) => Promise<UiPayload>;
  submit: ReturnType<
    typeof vi.fn<
      (action: FormSubmitAction, values: UiPayload['values']) => void
    >
  >;
  setValue: ReturnType<typeof vi.fn>;
  resetValues: ReturnType<typeof vi.fn>;
  page: {props: {errors?: Record<string, string>}};
  formErrors: Record<string, string>;
  change?: (change: UiChange, values: UiPayload['values']) => void;
  currentValues: UiPayload['values'];
  sidebarMutation: UiPayload['values'];
  confirmElevation: ReturnType<typeof vi.fn>;
  activeTab?: {value: string | null} | null;
  /** Reports a payload the renderer refreshed on its own, as `UiRenderer` does. */
  updatePayload?: (payload: UiPayload) => void;
}>(() => ({
  layout: vi.fn(),
  post: vi.fn(),
  refresh: undefined,
  submit: vi.fn(),
  setValue: vi.fn(),
  resetValues: vi.fn(),
  page: {props: {}},
  formErrors: {},
  change: undefined,
  currentValues: {siteId: 42, name: 'Changed', live: '1'},
  sidebarMutation: {},
  confirmElevation: vi.fn(),
}));

interface FormSubmitAction {
  method: 'get' | 'post' | 'put' | 'patch' | 'delete';
  url: string;
}

type UiPageExposed = ComponentPublicInstance & {
  setValue(path: string[], value: UiValue, kind?: UiChange['kind']): void;
};

vi.mock('@craftcms/ui', async (importOriginal) => ({
  ...(await importOriginal()),
  actionClient: {post: state.post},
  getActionUrl: (path: string) => `/actions/${path}`,
}));

vi.mock('@inertiajs/vue3', () => ({
  router: {on: () => () => {}, visit: vi.fn()},
  usePage: () => state.page,
  setLayoutProps: state.layout,
  useForm: () => {
    let transform = (data: UiPayload['values']) => data;
    const ui = {
      errors: state.formErrors,
      hasErrors: Object.keys(state.formErrors).length > 0,
      isDirty: false,
      name: undefined,
      data: () => (ui.name === undefined ? {} : {name: ui.name}),
      defaults: vi.fn(),
      clearErrors: vi.fn(),
      transform: vi.fn((callback: typeof transform) => {
        transform = callback;
        return ui;
      }),
      submit: vi.fn(
        (action: FormSubmitAction, options: {onSuccess?: () => void}) => {
          state.submit(action, transform(ui.data()));
          options.onSuccess?.();
        }
      ),
    };
    ui.clearErrors.mockImplementation(() => ui);

    return ui;
  },
}));

const confirmInDialog = vi.hoisted(() => vi.fn());
vi.mock('@craftcms/ui/utilities/confirm-dialog', () => ({confirmInDialog}));

vi.mock('@/modules/auth/elevated-session', () => ({
  elevatedSessionManager: {require: state.confirmElevation},
}));

vi.mock('@/modules/ui/UiRenderer.vue', () => ({
  default: defineComponent({
    props: ['payload', 'refresh'],
    emits: ['change', 'update:mutation', 'update:payload'],
    setup: (props, {emit, expose, slots}) => {
      state.refresh = props.refresh;
      state.activeTab = inject(UiActiveTab, null);
      // The sidebar's renderer mounts second and has no change listener.
      state.change ??= (change, values) => emit('change', change, values);
      state.updatePayload = (payload) => emit('update:payload', payload);
      expose({
        advanceBaseline: vi.fn(),
        currentValues: () => structuredClone(state.currentValues),
        mutation: () => structuredClone(state.sidebarMutation),
        setValue: state.setValue,
        resetValues: state.resetValues,
      });
      onMounted(() => emit('update:mutation', {name: 'Changed'}));

      return () =>
        h(
          'div',
          {'data-values': JSON.stringify(props.payload.values)},
          slots.name?.({value: 'Original'})
        );
    },
  }),
}));

const payload: UiPayload = {
  scope: [],
  refreshable: false,
  nodes: [],
  values: {name: 'Original', live: '1'},
  errors: [],
  globalErrors: [],
};

let app: ReturnType<typeof createApp>;
let container: HTMLElement;

beforeEach(() => {
  state.layout.mockClear();
  state.post.mockReset();
  state.refresh = undefined;
  state.change = undefined;
  state.setValue.mockReset();
  state.resetValues.mockReset();
  state.page = {props: {}};
  state.formErrors = {};
  state.submit.mockClear();
  state.confirmElevation.mockReset();
  state.currentValues = {siteId: 42, name: 'Changed', live: '1'};
  state.sidebarMutation = {};
  container = document.createElement('div');
  document.body.append(container);
});

afterEach(() => {
  app.unmount();
  container.remove();
});

it('submits complete current values after a partial mutation', async () => {
  app = createApp(UiPage, {
    ui: payload,
    submit: {method: 'post', url: '/settings/general'},
  });
  app.mount(container);
  await nextTick();

  expect(container.querySelector('form')).not.toBeNull();

  const layoutCall = state.layout.mock.calls[0];
  if (!layoutCall) throw new Error('Expected the layout registration.');
  layoutCall[0].onSave({redirect: false});

  expect(state.submit).toHaveBeenCalledWith(
    {method: 'post', url: '/settings/general'},
    expect.objectContaining({siteId: 42, name: 'Changed', live: '1'})
  );
});

it('puts the fields back after a successful submission only when asked to', async () => {
  for (const resetOnSuccess of [false, true]) {
    // unmounting unsets the previous page's layout props, so it goes first
    app?.unmount();
    state.resetValues.mockClear();
    state.layout.mockClear();
    app = createApp(UiPage, {
      ui: payload,
      submit: {method: 'post', url: '/utilities/find-and-replace'},
      resetOnSuccess,
    });
    app.mount(container);
    await nextTick();

    state.layout.mock.calls[0]![0].onSave();

    expect(state.resetValues).toHaveBeenCalledTimes(resetOnSuccess ? 1 : 0);
  }
});

it('renders as a plain element with no save flow when there is nothing to submit to', async () => {
  app = createApp(UiPage, {ui: payload});
  app.mount(container);
  await nextTick();

  const layoutCall = state.layout.mock.calls[0];
  if (!layoutCall) throw new Error('Expected the layout registration.');
  expect(layoutCall[0].onSave).toBeUndefined();

  expect(container.querySelector('form')).toBeNull();
});

it('passes screen layout options through to the app layout', () => {
  app = createApp(UiPage, {
    ui: payload,
    submit: {method: 'post', url: '/settings/users'},
    defaultFormActions: [],
  });
  app.mount(container);

  expect(state.layout).toHaveBeenCalledWith(
    expect.objectContaining({defaultFormActions: []})
  );
});

it('hides the footer and the save shortcut while a tab with nothing to save is selected', async () => {
  const tab = (uid: string, hideFooter?: boolean) => ({
    type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
    component: 'craft:tab',
    props: hideFooter ? {label: uid, hideFooter} : {label: uid},
    uid,
    children: [],
  });
  app = createApp(UiPage, {
    // Tabs in a scope join the tab strip around it
    ui: {
      ...payload,
      nodes: [
        tab('settings'),
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Scope',
          component: 'craft:scope',
          props: {},
          children: [tab('listing', true)],
        },
      ],
    },
    submit: {method: 'post', url: '/settings/graphql'},
  });
  app.mount(container);
  const hideFooter = () => state.layout.mock.lastCall?.[0].hideFooter;
  const pressSave = () =>
    document.dispatchEvent(
      new KeyboardEvent('keydown', {key: 's', ctrlKey: true, bubbles: true})
    );

  expect(hideFooter()).toBe(false);

  state.activeTab!.value = 'listing';
  await nextTick();
  expect(hideFooter()).toBe(true);
  pressSave();
  expect(state.submit).not.toHaveBeenCalled();

  state.activeTab!.value = 'settings';
  await nextTick();
  expect(hideFooter()).toBe(false);
});

it('hides the footer for a tab that a refresh adds', async () => {
  const tab = (uid: string, hideFooter?: boolean): UiNodePayload => ({
    type: 'CraftCms\\Cms\\Ui\\Nodes\\Tab',
    component: 'craft:tab',
    props: hideFooter ? {label: uid, hideFooter} : {label: uid},
    uid,
    children: [],
  });
  app = createApp(UiPage, {
    ui: {...payload, nodes: [tab('settings')]},
    submit: {method: 'post', url: '/settings/graphql'},
  });
  app.mount(container);

  // Such as turning the GraphQL API on, which adds its Schemas tab
  state.updatePayload!({
    ...payload,
    nodes: [tab('settings'), tab('listing', true)],
  });
  state.activeTab!.value = 'listing';
  await nextTick();

  expect(state.layout.mock.lastCall?.[0].hideFooter).toBe(true);
});

it('keeps the save shortcut when the page hides the footer', async () => {
  app = createApp(UiPage, {
    ui: payload,
    submit: {method: 'post', url: '/settings/graphql'},
    hideFooter: true,
  });
  app.mount(container);

  document.dispatchEvent(
    new KeyboardEvent('keydown', {key: 's', ctrlKey: true, bubbles: true})
  );
  await nextTick();

  expect(state.layout.mock.lastCall?.[0].hideFooter).toBe(true);
  expect(state.submit).toHaveBeenCalled();
});

it.each([
  ['page', []],
  ['slideout', undefined],
] as const)(
  'leaves the layout’s “Save and continue editing” out when the page supplies its own, except in a slideout (%s)',
  (mode, defaultFormActions) => {
    app = createApp(UiPage, {
      ui: payload,
      submit: {method: 'post', url: '/settings/assets/volumes'},
      formActions: [{label: 'Save and continue editing', shortcut: true}],
    });
    app.provide(ScreenContextKey, {mode});
    app.mount(container);

    expect(state.layout).toHaveBeenCalledWith(
      expect.objectContaining({defaultFormActions})
    );
  }
);

it('runs the page’s Cmd/Ctrl+S action for “Save and continue editing” in a slideout', async () => {
  confirmInDialog.mockResolvedValue(true);
  app = createApp(UiPage, {
    ui: payload,
    submit: {method: 'post', url: '/settings/assets/volumes'},
    formActions: [
      {
        label: 'Save and continue editing',
        shortcut: true,
        action: 'plugin/save-volume',
        params: {extra: 'yes'},
        confirm: 'Are you sure?',
      },
    ],
  });
  app.provide(ScreenContextKey, {mode: 'slideout'});
  app.mount(container);
  await nextTick();

  const layoutCall = state.layout.mock.calls.at(-1);
  if (!layoutCall) throw new Error('Expected the layout registration.');
  layoutCall[0].onSave({redirect: false});

  expect(confirmInDialog).toHaveBeenCalledWith({
    label: 'Save and continue editing',
    message: 'Are you sure?',
    confirmLabel: 'Save and continue editing',
    variant: 'primary',
  });
  await vi.waitFor(() =>
    expect(state.submit).toHaveBeenCalledWith(
      expect.objectContaining({
        url: '/actions/plugin/save-volume',
      }),
      expect.anything()
    )
  );
});

it('downloads the file a slideout save sends back', async () => {
  const assign = vi.fn();
  vi.stubGlobal('location', {...window.location, assign});
  const request = vi.spyOn(http, 'request').mockResolvedValue({
    data: {message: 'Backup created.', downloadUrl: '/admin/backup?token=a'},
  } as any);
  app = createApp(UiPage, {
    ui: payload,
    submit: {method: 'post', url: '/utilities/db-backup'},
  });
  app.provide(ScreenContextKey, {mode: 'slideout'});
  app.provide(SlideoutControllerKey, {
    instance: {containerId: 'slideout-1'},
    close: vi.fn(),
    reload: vi.fn().mockResolvedValue(undefined),
    saved: vi.fn(() => true),
  } as any);
  app.mount(container);
  await nextTick();

  state.layout.mock.calls.at(-1)![0].onSave();
  await vi.waitFor(() => expect(request).toHaveBeenCalled());
  await vi.waitFor(() =>
    expect(assign).toHaveBeenCalledWith('/admin/backup?token=a')
  );

  request.mockRestore();
  vi.unstubAllGlobals();
});

it('asks before a nested reload control discards unsaved edits to its siblings', async () => {
  confirmInDialog.mockReset().mockResolvedValue(false);
  const reload = vi.fn().mockResolvedValue(undefined);
  app = createApp(UiPage, {
    ui: {...payload, values: {settings: {language: 'en', subject: 'Hi'}}},
  });
  app.provide(SlideoutControllerKey, {
    instance: {containerId: 'slideout-1', href: '/admin/messages/edit'},
    close: vi.fn(),
    reload,
    saved: vi.fn(() => true),
  } as any);
  app.mount(container);
  await nextTick();

  state.change!(
    {kind: 'discrete', path: ['settings', 'language'], reloadsScreen: true},
    {settings: {language: 'fr', subject: 'Edited'}}
  );

  await vi.waitFor(() => expect(confirmInDialog).toHaveBeenCalledOnce());
  await nextTick();
  expect(reload).not.toHaveBeenCalled();
});

it('asks before a reload control discards unsaved sidebar edits', async () => {
  confirmInDialog.mockReset().mockResolvedValue(false);
  const visit = vi.mocked(router.visit);
  visit.mockClear();
  state.sidebarMutation = {enabled: false};
  app = createApp(UiPage, {
    ui: {...payload, values: {language: 'en'}},
    sidebarUi: {...payload, values: {enabled: true}},
  });
  app.mount(container);
  await nextTick();

  state.change!(
    {kind: 'discrete', path: ['language'], reloadsScreen: true},
    {language: 'fr'}
  );

  await vi.waitFor(() => expect(confirmInDialog).toHaveBeenCalledOnce());
  await nextTick();
  expect(visit).not.toHaveBeenCalled();
});

it.each([
  ['centers a form page', {}, [], true],
  [
    'leaves a lone admin table full width',
    {},
    [{type: 'table', component: 'craft:admin-table', props: {}}],
    false,
  ],
  ['lets the page opt out', {contentMaxWidth: false}, [], false],
])('%s', async (_name, extraProps, nodes: UiPayload['nodes'], constrained) => {
  app = createApp(UiPage, {ui: {...payload, nodes}, ...extraProps});
  app.mount(container);
  await nextTick();

  expect(state.layout.mock.lastCall?.[0]).toHaveProperty(
    'contentMaxWidth',
    constrained
  );
});

it('accepts reactive Inertia ui values', () => {
  app = createApp(UiPage, {
    ui: reactive(payload),
    submit: {method: 'post', url: '/settings/users/groups'},
    elevatedFields: ['permissions'],
  });

  expect(() => app.mount(container)).not.toThrow();
});

it('confirms elevated field changes once per saved baseline', async () => {
  state.currentValues = {
    siteId: 42,
    name: 'Changed',
    live: '1',
    permissions: ['accessCp'],
  };
  state.confirmElevation.mockResolvedValue(true);
  app = createApp(UiPage, {
    ui: {...payload, values: {...payload.values, permissions: []}},
    submit: {method: 'post', url: '/settings/users/groups'},
    elevatedFields: ['permissions'],
  });
  app.mount(container);
  await nextTick();

  const layoutCall = state.layout.mock.calls[0];
  if (!layoutCall) throw new Error('Expected the layout registration.');
  layoutCall[0].onSave();
  await vi.waitFor(() => expect(state.submit).toHaveBeenCalledTimes(1));

  layoutCall[0].onSave();

  expect(state.confirmElevation).toHaveBeenCalledTimes(1);
  expect(state.submit).toHaveBeenCalledTimes(2);
});

it('doesn’t confirm an elevated field that a refresh reveals unchanged', async () => {
  // Such as the public schema's scope, shown once the GraphQL API is turned on
  state.currentValues = {...payload.values, permissions: ['accessCp']};
  app = createApp(UiPage, {
    ui: payload,
    submit: {method: 'post', url: '/settings/graphql'},
    elevatedFields: ['permissions'],
  });
  app.mount(container);
  await nextTick();

  state.updatePayload!({
    ...payload,
    values: {...payload.values, permissions: ['accessCp']},
  });
  await nextTick();
  state.layout.mock.lastCall?.[0].onSave();

  await vi.waitFor(() => expect(state.submit).toHaveBeenCalledTimes(1));
  expect(state.confirmElevation).not.toHaveBeenCalled();
});

it('refreshes the ui through the configured endpoint', async () => {
  const refreshed = {...payload, values: {name: 'Changed', live: '1'}};
  state.post.mockResolvedValueOnce({data: {ui: refreshed}});
  app = createApp(UiPage, {
    ui: payload,
    submit: {method: 'post', url: '/settings/sites'},
    refreshUrl: '/settings/sites/ui',
  });
  app.mount(container);
  await nextTick();

  if (!state.refresh) throw new Error('Expected the ui refresh callback.');
  const result = await state.refresh({hasUrls: true}, []);

  expect(state.post).toHaveBeenCalledWith('/settings/sites/ui', {
    values: {hasUrls: true},
    scope: [],
  });
  expect(result).toBe(refreshed);
});

it('keeps the payloads it shows when a page comes back with validation errors', async () => {
  const pageProps = reactive({
    ui: {...payload, values: {name: 'Original', hasUrls: false}},
    sidebarUi: {...payload, values: {enabled: true}},
    submit: {method: 'post' as const, url: '/settings/sites'},
    refreshUrl: '/settings/sites/ui',
  });
  app = createApp({render: () => h(UiPage, pageProps)});
  app.mount(container);
  await nextTick();

  const shownValues = () =>
    [...container.querySelectorAll('[data-values]')].map((element) =>
      JSON.parse(element.getAttribute('data-values')!)
    );

  state.page.props.errors = {name: 'Name cannot be blank.'};
  pageProps.ui = {...payload, values: {name: 'Stored', hasUrls: false}};
  pageProps.sidebarUi = {...payload, values: {enabled: false}};
  await nextTick();

  expect(shownValues()).toEqual([
    {name: 'Original', hasUrls: false},
    {enabled: true},
  ]);

  state.page.props.errors = {};
  pageProps.ui = {...payload, values: {name: 'Saved', hasUrls: true}};
  pageProps.sidebarUi = {...payload, values: {enabled: false}};
  await nextTick();

  expect(shownValues()).toEqual([
    {name: 'Saved', hasUrls: true},
    {enabled: false},
  ]);
});

it('forwards control changes and external value updates', async () => {
  const onChange = vi.fn();
  const page = shallowRef<UiPageExposed | null>(null);
  app = createApp({
    setup: () => () =>
      h(UiPage, {
        ref: page,
        ui: payload,
        submit: {method: 'post', url: '/settings/sites'},
        onChange,
      }),
  });
  app.mount(container);
  await nextTick();
  if (!page.value) throw new Error('Expected UiPage to mount.');

  const change: UiChange = {kind: 'typing', path: ['name']};
  if (!state.change)
    throw new Error('Expected the UiRenderer change callback.');
  state.change(change, {name: 'My Site'});
  page.value.setValue(['baseUrl'], '$MY_SITE_URL', 'typing');

  expect(onChange).toHaveBeenCalledWith(change, {name: 'My Site'});
  expect(state.setValue).toHaveBeenCalledWith(
    ['baseUrl'],
    '$MY_SITE_URL',
    'typing'
  );
});

it('forwards path-keyed control slots to the UI renderer', async () => {
  app = createApp({
    setup: () => () =>
      h(
        UiPage,
        {
          ui: payload,
          submit: {method: 'post', url: '/settings/sites'},
        },
        {
          name: ({value}: {value: string}) =>
            h('span', {'data-name-override': ''}, value),
        }
      ),
  });
  app.mount(container);
  await nextTick();

  expect(container.querySelector('[data-name-override]')?.textContent).toBe(
    'Original'
  );
});

it('links an error to its field where the payload scopes it', async () => {
  const field = document.createElement('craft-field');
  field.id = 'ui-settings-name';
  document.body.append(field);
  state.formErrors = {name: '*Name* cannot be blank.'};
  app = createApp(
    defineComponent({
      setup: () => {
        provideLayoutSlotRegistry();

        return () =>
          h('div', [
            // Falls back to the shell's own summary, as PageScreen does.
            h(LayoutSlotOutlet, {name: 'error-summary'}, () =>
              h(ErrorSummary, {errors: state.formErrors})
            ),
            h(UiPage, {
              ui: {
                ...payload,
                scope: ['settings'],
                nodes: [
                  {type: 'field', control: {path: ['settings', 'name']}},
                ] as unknown as UiPayload['nodes'],
              },
              submit: {method: 'post', url: '/settings/general'},
            }),
          ]);
      },
    })
  );
  app.mount(container);
  await nextTick();
  await nextTick();

  const link = container.querySelector<HTMLAnchorElement>(
    'craft-callout[variant="danger"] a'
  );
  const items = container.querySelectorAll(
    'craft-callout[variant="danger"] li'
  );
  expect(items).toHaveLength(1);
  expect(link?.getAttribute('href')).toBe('#ui-settings-name');
  expect(link?.textContent?.trim()).toBe('Name cannot be blank.');
  field.remove();
});
