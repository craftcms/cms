import {useForm, type InertiaForm} from '@inertiajs/vue3';
import {
  createApp,
  defineComponent,
  nextTick,
  reactive,
  ref,
  type ComputedRef,
  type ShallowRef,
} from 'vue';
import {afterEach, describe, expect, it, vi} from 'vite-plus/test';
import type {UiChangeKind, UiPayload, UiValue, UiValues} from './types';
import {
  useInertiaUiRenderer,
  type UiRendererInstance,
} from './useInertiaUiRenderer';

const payload: UiPayload = {
  scope: ['settings'],
  refreshable: false,
  nodes: [],
  values: {
    settings: {
      editable: 'original',
      readOnly: 'preserved for host logic',
    },
  },
  errors: [],
  globalErrors: [],
};

const rootPayload: UiPayload = {
  ...payload,
  scope: [],
  values: {
    title: 'Original',
    enabled: true,
  },
};

interface TestIntegration {
  advanceBaseline(): void;
  errorPath(key: string): string[] | null;
  errors: ComputedRef<Array<{path: string[]; messages: string[]}>>;
  onMutation(mutation: UiValues): boolean;
  rebase(savedValues: UiValues, kept?: string[][]): void;
  renderer: ShallowRef<{
    advanceBaseline(): void;
    currentValues(): UiValues;
    resetValues(): void;
    setValue(path: string[], value: UiValue, kind?: UiChangeKind): void;
  } | null>;
  values: ShallowRef<UiValues>;
}

type TestSettings = Record<string, string | boolean>;

interface SharedUiValues {
  title?: string;
  fields?: {email: string};
  slug?: string;
  enabled?: boolean;
}

describe('useInertiaUiRenderer', () => {
  let app: ReturnType<typeof createApp>;
  let container: HTMLElement;

  afterEach(() => {
    app?.unmount();
    container?.remove();
  });

  it('keeps full values separate from the submitted mutation', async () => {
    const currentPayload = ref(payload);
    let form!: InertiaForm<{title: string; settings: TestSettings}>;
    let integration!: TestIntegration;
    let currentValues = structuredClone(payload.values);

    mount(() => {
      form = useForm({title: 'Example', settings: {stale: true}});
      integration = useInertiaUiRenderer(form, currentPayload, {
        mutationKey: 'settings',
      });
      integration.renderer.value = {
        advanceBaseline: vi.fn(() => integration.onMutation({})),
        currentValues: () => structuredClone(currentValues),
        resetValues: vi.fn(),
        setValue: vi.fn(),
      };
    });

    expect(form.settings).toEqual({});
    expect(form.isDirty).toBe(false);
    expect(integration.values.value).toEqual(payload.values);

    currentValues = {
      settings: {
        editable: 'changed',
        readOnly: 'preserved for host logic',
      },
    };
    integration.onMutation({settings: {editable: 'changed'}});
    await nextTick();

    expect(form.data().settings).toEqual({editable: 'changed'});
    expect(form.isDirty).toBe(true);
    expect(integration.values.value).toEqual(currentValues);

    integration.onMutation({});
    await nextTick();

    expect(form.data().settings).toEqual({});
    expect(form.isDirty).toBe(false);
  });

  it('takes a payload whose values hold reactive objects, as one merged from Inertia’s props does', async () => {
    const currentPayload = ref<UiPayload>(rootPayload);
    const errors: unknown[] = [];
    let integration!: TestIntegration;

    mount(() => {
      integration = useInertiaUiRenderer(
        useForm({title: 'Example', enabled: true}),
        currentPayload
      );
    }, errors);

    // A plain object over values copied out of reactive props, as merging the
    // deferred tabs into the page's form builds.
    currentPayload.value = {
      ...rootPayload,
      values: {
        title: 'Merged',
        fields: reactive({summary: 'From a deferred tab'}),
      },
    };
    await nextTick();

    expect(errors).toEqual([]);
    expect(integration.values.value).toEqual({
      title: 'Merged',
      fields: {summary: 'From a deferred tab'},
    });
  });

  it('advances the renderer and Inertia baselines together', async () => {
    let form!: InertiaForm<{title: string; settings: TestSettings}>;
    let integration!: TestIntegration;
    const advanceRendererBaseline = vi.fn(() => integration.onMutation({}));

    mount(() => {
      form = useForm({title: 'Original', settings: {}});
      integration = useInertiaUiRenderer(form, payload, {
        mutationKey: 'settings',
      });
      integration.renderer.value = {
        advanceBaseline: advanceRendererBaseline,
        currentValues: () => payload.values,
        resetValues: vi.fn(),
        setValue: vi.fn(),
      };
    });

    form.title = 'Saved';
    integration.onMutation({settings: {editable: 'changed'}});
    await nextTick();
    expect(form.isDirty).toBe(true);

    integration.advanceBaseline();
    await nextTick();

    expect(advanceRendererBaseline).toHaveBeenCalledOnce();
    expect(form.title).toBe('Saved');
    expect(form.settings).toEqual({});
    expect(form.isDirty).toBe(false);

    integration.onMutation({settings: {editable: 'changed again'}});
    await nextTick();
    expect(form.isDirty).toBe(true);
  });

  it('maps only scoped Laravel errors by default', async () => {
    let form!: InertiaForm<{title: string; settings: TestSettings}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm({title: '', settings: {}});
      integration = useInertiaUiRenderer(form, payload, {
        mutationKey: 'settings',
      });
    });

    form.setError({
      title: 'A title is required.',
      'settings.editable': 'The setting is invalid.',
    });
    await nextTick();

    expect(integration.errors.value).toEqual([
      {
        path: ['settings', 'editable'],
        messages: ['The setting is invalid.'],
      },
    ]);
  });

  /**
   * A validator keys an element's field error by its handle, but the control
   * sits under `fields`. The server resolves that when it renders; errors that
   * come back from a save have to be resolved the same way or they match no
   * control and read as global.
   */
  it('resolves an error key onto the control that owns it', async () => {
    const layoutPayload: UiPayload = {
      ...rootPayload,
      nodes: [
        {
          uid: 'n1',
          type: 'field',
          control: {path: ['fields', 'assets']},
        },
      ] as unknown as UiPayload['nodes'],
    };
    let form!: InertiaForm<{title: string; settings: TestSettings}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm({title: '', settings: {}});
      integration = useInertiaUiRenderer(form, layoutPayload, {
        mutationKey: 'settings',
      });
    });

    form.setError({assets: 'Choose a valid asset.'} as never);
    await nextTick();

    expect(integration.errors.value).toEqual([
      {path: ['fields', 'assets'], messages: ['Choose a valid asset.']},
    ]);
    expect(integration.errorPath('assets')).toEqual(['fields', 'assets']);
  });

  it('resolves an error key through structural children and Control-owned UI definitions', async () => {
    const ownerPath = ['settings', 'matrix', 'entries', 'block-a', 'heading'];
    const nestedPayload: UiPayload = {
      ...payload,
      nodes: [
        {
          children: [
            {
              control: {
                path: ['settings', 'matrix'],
                uis: [
                  {
                    nodes: [{children: [{control: {path: ownerPath}}]}],
                  },
                ],
              },
            },
          ],
        },
      ] as unknown as UiPayload['nodes'],
    };
    let form!: InertiaForm<{settings: TestSettings}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm({settings: {}});
      integration = useInertiaUiRenderer(form, nestedPayload, {
        mutationKey: 'settings',
      });
    });

    form.setError({heading: 'A heading is required.'} as never);
    await nextTick();

    expect(integration.errors.value).toEqual([
      {path: ownerPath, messages: ['A heading is required.']},
    ]);
  });

  it('leaves an unowned error key alone, so it stays global', async () => {
    const layoutPayload: UiPayload = {
      ...rootPayload,
      nodes: [
        {
          uid: 'n1',
          type: 'field',
          control: {path: ['fields', 'assets']},
        },
      ] as unknown as UiPayload['nodes'],
    };
    let form!: InertiaForm<{title: string; settings: TestSettings}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm({title: '', settings: {}});
      integration = useInertiaUiRenderer(form, layoutPayload, {
        mutationKey: 'settings',
      });
    });

    form.setError({somethingElse: 'Nothing owns this.'} as never);
    await nextTick();

    expect(integration.errors.value).toEqual([
      {path: ['somethingElse'], messages: ['Nothing owns this.']},
    ]);
  });

  it('supports screen-specific Laravel error paths', async () => {
    let form!: InertiaForm<{name: string; settings: TestSettings}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm({name: '', settings: {}});
      integration = useInertiaUiRenderer(form, payload, {
        mutationKey: 'settings',
        mapErrorPath: (path) =>
          path === 'name' ? null : ['settings', ...path.split('.')],
      });
    });

    Object.assign(form.errors, {
      name: 'A name is required.',
      endpoint: 'The endpoint is invalid.',
    });
    await nextTick();

    expect(integration.errors.value).toEqual([
      {
        path: ['settings', 'endpoint'],
        messages: ['The endpoint is invalid.'],
      },
    ]);
  });

  it('replaces the root Inertia data with the current mutation', async () => {
    let form!: InertiaForm<{title: string; enabled: boolean}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm({title: 'Original', enabled: true});
      integration = useInertiaUiRenderer(form, rootPayload);
      integration.renderer.value = {
        advanceBaseline: vi.fn(() => integration.onMutation({})),
        currentValues: () => rootPayload.values,
        resetValues: vi.fn(),
        setValue: vi.fn(),
      };
    });

    expect('title' in form).toBe(false);
    expect('enabled' in form).toBe(false);
    expect(form.isDirty).toBe(false);

    integration.onMutation({title: 'Changed'});
    await nextTick();

    expect(form.title).toBe('Changed');
    expect('enabled' in form).toBe(false);
    expect(form.isDirty).toBe(true);

    integration.onMutation({introducedByRefresh: 'New value'});
    await nextTick();

    expect('title' in form).toBe(false);
    expect(
      Object.getOwnPropertyDescriptor(form, 'introducedByRefresh')?.value
    ).toBe('New value');
    expect(form.data()).toEqual({
      title: undefined,
      enabled: undefined,
      introducedByRefresh: 'New value',
    });
    expect(form.isDirty).toBe(true);

    integration.onMutation({});
    await nextTick();

    expect('title' in form).toBe(false);
    expect('enabled' in form).toBe(false);
    expect('introducedByRefresh' in form).toBe(false);
    expect(form.isDirty).toBe(false);
  });

  it('submits a value shown in place of the one the server holds, without reading as an edit', async () => {
    const control = (path: string[], initial?: {initialValue: UiValue}) => ({
      control: {path, deltaGroup: path, mode: 'editable', ...initial},
    });
    const seededPayload: UiPayload = {
      ...rootPayload,
      nodes: [
        control(['title']),
        control(['fields', 'ink'], {initialValue: 'gone'}),
      ] as unknown as UiPayload['nodes'],
      values: {title: 'Original', fields: {ink: 'base64:dGVhbA=='}},
    };
    let form!: InertiaForm<{fields?: Record<string, string>; slug?: string}>;
    let integration!: TestIntegration;
    let sidebar!: TestIntegration;

    mount(() => {
      form = useForm<{fields?: Record<string, string>; slug?: string}>({});
      integration = useInertiaUiRenderer(form, seededPayload);
      // A second bridge on the same form leaves the first one's values alone
      sidebar = useInertiaUiRenderer(form, {...rootPayload, values: {}});
    });

    expect(form.data()).toEqual({fields: {ink: 'base64:dGVhbA=='}});
    expect(form.isDirty).toBe(false);

    sidebar.onMutation({slug: 'changed'});
    expect(form.data()).toEqual({
      fields: {ink: 'base64:dGVhbA=='},
      slug: 'changed',
    });
    sidebar.onMutation({});

    // The renderer reporting the same mutation once it mounts isn't an edit
    expect(integration.onMutation({fields: {ink: 'base64:dGVhbA=='}})).toBe(
      false
    );

    // Once edited away from it, going back to the default is an edit too, as
    // an autosave may already have stored the other value.
    expect(integration.onMutation({fields: {ink: 'base64:cmVk'}})).toBe(true);
    expect(integration.onMutation({fields: {ink: 'base64:dGVhbA=='}})).toBe(
      true
    );
    await nextTick();
    expect(form.isDirty).toBe(true);

    expect(
      integration.onMutation({
        title: 'Changed',
        fields: {ink: 'base64:dGVhbA=='},
      })
    ).toBe(true);
  });

  it('takes values shown on a deferred tab in place of the server’s as defaults, not edits', async () => {
    const ink = {
      control: {
        path: ['fields', 'ink'],
        deltaGroup: ['fields', 'ink'],
        mode: 'editable',
        initialValue: null,
      },
    };
    const currentPayload = ref<UiPayload>({...rootPayload, values: {}});
    let form!: InertiaForm<{fields?: Record<string, string>}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm<{fields?: Record<string, string>}>({});
      integration = useInertiaUiRenderer(form, currentPayload);
    });

    currentPayload.value = {
      ...rootPayload,
      nodes: [ink] as unknown as UiPayload['nodes'],
      values: {fields: {ink: 'base64:dGVhbA=='}},
    };
    await nextTick();

    expect(integration.onMutation({fields: {ink: 'base64:dGVhbA=='}})).toBe(
      false
    );
    await nextTick();
    expect(form.data()).toEqual({fields: {ink: 'base64:dGVhbA=='}});
    expect(form.isDirty).toBe(false);

    expect(integration.onMutation({fields: {ink: 'base64:cmVk'}})).toBe(true);
  });

  it('leaves a seeded root delta group out of its change check', async () => {
    const seededPayload: UiPayload = {
      ...rootPayload,
      nodes: [
        {
          control: {
            path: ['ink'],
            deltaGroup: [],
            mode: 'editable',
            initialValue: null,
          },
        },
      ] as unknown as UiPayload['nodes'],
      values: {ink: 'base64:dGVhbA=='},
    };
    let integration!: TestIntegration;

    mount(() => {
      integration = useInertiaUiRenderer(
        useForm<{ink?: string}>({}),
        seededPayload
      );
    });

    expect(integration.onMutation({ink: 'base64:dGVhbA=='})).toBe(false);
    expect(integration.onMutation({ink: 'base64:cmVk'})).toBe(true);
  });

  it('takes defaults in UIs the renderer fills in itself as defaults, not edits', async () => {
    const ink = (initialValue?: null) => ({
      control: {
        path: ['fields', 'ink'],
        deltaGroup: ['fields', 'ink'],
        mode: 'editable',
        ...(initialValue === null ? {initialValue} : {}),
      },
    });
    const placeholder: UiPayload = {
      ...rootPayload,
      nodes: [ink()] as unknown as UiPayload['nodes'],
      values: {},
    };
    const filled: UiPayload = {
      ...rootPayload,
      nodes: [ink(null)] as unknown as UiPayload['nodes'],
      values: {fields: {ink: 'base64:dGVhbA=='}},
    };
    let form!: InertiaForm<{fields?: Record<string, string>}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm<{fields?: Record<string, string>}>({});
      integration = useInertiaUiRenderer(form, placeholder);
      integration.renderer.value = {
        payload: () => filled,
        advanceBaseline: vi.fn(),
        currentValues: () => structuredClone(filled.values),
        resetValues: vi.fn(),
        setValue: vi.fn(),
      } as unknown as UiRendererInstance;
    });

    expect(integration.onMutation({fields: {ink: 'base64:dGVhbA=='}})).toBe(
      false
    );
    await nextTick();
    expect(form.data()).toEqual({fields: {ink: 'base64:dGVhbA=='}});
    expect(form.isDirty).toBe(false);
    expect(integration.onMutation({fields: {ink: 'base64:cmVk'}})).toBe(true);
  });

  it('clears a default once the server holds it, so the form isn’t left dirty', async () => {
    const ink = (initialValue?: null) => ({
      control: {
        path: ['fields', 'ink'],
        deltaGroup: ['fields', 'ink'],
        mode: 'editable',
        ...(initialValue === null ? {initialValue} : {}),
      },
    });
    const values = {fields: {ink: 'base64:dGVhbA=='}};
    const currentPayload = ref<UiPayload>({
      ...rootPayload,
      nodes: [ink(null)] as unknown as UiPayload['nodes'],
      values,
    });
    let form!: InertiaForm<{fields?: Record<string, string>}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm<{fields?: Record<string, string>}>({});
      integration = useInertiaUiRenderer(form, currentPayload);
    });

    // A refresh that doesn't save renders the default it was sent, so it no
    // longer seeds it, though the server still doesn't hold it
    currentPayload.value = {
      ...rootPayload,
      nodes: [ink()] as unknown as UiPayload['nodes'],
      values,
    };
    await nextTick();

    expect(integration.onMutation(structuredClone(values))).toBe(false);
    await nextTick();
    expect(form.data()).toEqual(values);
    expect(form.isDirty).toBe(false);

    // An autosave stored another value
    integration.rebase({fields: {ink: 'base64:cmVk'}});
    integration.onMutation({});
    await nextTick();

    expect(form.data()).toEqual({});
    expect(form.isDirty).toBe(false);
  });

  it('keeps a default in a nested UI a save left alone', async () => {
    type MatrixForm = {
      fields?: {
        matrix: {entries: Record<string, {fields: Record<string, string>}>};
      };
    };
    const group = ['fields', 'matrix'];
    const values = {
      fields: {matrix: {entries: {block1: {fields: {ink: 'base64:dGVhbA=='}}}}},
    };
    const seededPayload: UiPayload = {
      ...rootPayload,
      nodes: [
        {
          control: {
            path: group,
            deltaGroup: group,
            mode: 'editable',
            uis: [
              {
                nodes: [
                  {
                    control: {
                      path: [...group, 'entries', 'block1', 'fields', 'ink'],
                      deltaGroup: group,
                      mode: 'editable',
                      initialValue: null,
                    },
                  },
                ],
              },
            ],
          },
        },
      ] as unknown as UiPayload['nodes'],
      values,
    };
    let form!: InertiaForm<MatrixForm>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm<MatrixForm>({});
      integration = useInertiaUiRenderer(form, seededPayload);
    });

    // An autosave of another field left the block as a placeholder
    integration.rebase(structuredClone(values), [
      [...group, 'entries', 'block1'],
    ]);

    expect(integration.onMutation(structuredClone(values))).toBe(false);
    await nextTick();
    expect(form.isDirty).toBe(false);
  });

  it('takes defaults arriving on a deferred tab as the scoped form’s defaults', async () => {
    const currentPayload = ref<UiPayload>({...payload, values: {}});
    let form!: InertiaForm<{title: string; settings: TestSettings}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm({title: 'Example', settings: {}});
      integration = useInertiaUiRenderer(form, currentPayload, {
        mutationKey: 'settings',
      });
    });

    currentPayload.value = {
      ...payload,
      nodes: [
        {
          control: {
            path: ['settings', 'ink'],
            deltaGroup: ['settings', 'ink'],
            mode: 'editable',
            initialValue: null,
          },
        },
      ] as unknown as UiPayload['nodes'],
      values: {settings: {ink: 'teal'}},
    };
    await nextTick();

    expect(integration.onMutation({settings: {ink: 'teal'}})).toBe(false);
    await nextTick();
    expect(form.settings).toEqual({ink: 'teal'});
    expect(form.isDirty).toBe(false);
  });

  it('maps all Laravel errors for a root form', async () => {
    let form!: InertiaForm<{title: string; enabled: boolean}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm({title: 'Original', enabled: true});
      integration = useInertiaUiRenderer(form, rootPayload);
    });

    form.setError({
      title: 'The title is invalid.',
      enabled: 'The status is invalid.',
    });
    await nextTick();

    expect(integration.errors.value).toEqual([
      {path: ['title'], messages: ['The title is invalid.']},
      {path: ['enabled'], messages: ['The status is invalid.']},
    ]);
  });

  it('advances the Inertia baseline without a mounted renderer', async () => {
    let form!: InertiaForm<{title: string; settings: TestSettings}>;
    let integration!: TestIntegration;

    mount(() => {
      form = useForm({title: 'Original', settings: {}});
      integration = useInertiaUiRenderer(form, payload, {
        mutationKey: 'settings',
      });
    });

    form.title = 'Saved';
    await nextTick();
    expect(form.isDirty).toBe(true);

    integration.advanceBaseline();
    await nextTick();

    expect(form.isDirty).toBe(false);
  });

  it('lets two root-scoped bridges share one form without clobbering each other', async () => {
    const layoutPayload: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [],
      values: {title: 'Original', fields: {email: ''}},
      errors: [],
      globalErrors: [],
    };
    const sidebarPayload: UiPayload = {
      scope: [],
      refreshable: false,
      nodes: [],
      values: {slug: 'original-slug', enabled: true},
      errors: [],
      globalErrors: [],
    };

    let form!: InertiaForm<SharedUiValues>;
    let layout!: TestIntegration;
    let sidebar!: TestIntegration;

    mount(() => {
      form = useForm<SharedUiValues>({});
      layout = useInertiaUiRenderer(form, layoutPayload);
      sidebar = useInertiaUiRenderer(form, sidebarPayload);
    });

    layout.onMutation({title: 'Changed', fields: {email: 'a@b.c'}});
    sidebar.onMutation({slug: 'changed-slug', enabled: false});
    await nextTick();

    expect(form.data()).toEqual({
      title: 'Changed',
      fields: {email: 'a@b.c'},
      slug: 'changed-slug',
      enabled: false,
    });

    layout.onMutation({title: 'Changed again', fields: {email: 'a@b.c'}});
    await nextTick();

    expect(form.data()).toEqual({
      title: 'Changed again',
      fields: {email: 'a@b.c'},
      slug: 'changed-slug',
      enabled: false,
    });

    sidebar.onMutation({slug: 'final-slug', enabled: true});
    await nextTick();

    expect(form.data()).toEqual({
      title: 'Changed again',
      fields: {email: 'a@b.c'},
      slug: 'final-slug',
      enabled: true,
    });
  });

  function mount(setup: () => void, errors?: unknown[]): void {
    container = document.createElement('div');
    document.body.append(container);
    app = createApp(
      defineComponent({
        setup() {
          setup();

          return () => null;
        },
      })
    );
    if (errors) {
      app.config.errorHandler = (error) => void errors.push(error);
    }
    app.mount(container);
  }
});
