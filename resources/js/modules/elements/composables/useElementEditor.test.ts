import {setImmediate as flushPromises} from 'node:timers/promises';
import {
  createApp,
  defineComponent,
  h,
  nextTick,
  provide,
  reactive,
  shallowReactive,
} from 'vue';
import {router} from '@inertiajs/vue3';
import jquery from 'jquery';
import {defineEntryFieldLayoutUiHost} from '@/modules/ui/entry-field-layout-ui-host';
import {HttpError, http} from '@craftcms/ui/utilities/api/http';
import {
  afterEach,
  beforeEach,
  describe,
  expect,
  it,
  onTestFinished,
  vi,
} from 'vite-plus/test';
import {
  ScreenPagePropsKey,
  type ScreenPageProps,
} from '@/common/composables/screen';
import {SlideoutControllerKey} from '@/common/slideouts/types';
import {createCpComponentRegistry} from '@/bootstrap/components';
import UiRenderer from '@/modules/ui/UiRenderer.vue';
import {registerUiComponents} from '@/modules/ui/register';
import {
  nestedBlockHeading,
  nestedBlocksPayload,
} from '@/modules/ui/nested-blocks.test-support';
import {reusedScopes} from '@/modules/ui/renderer/uiTree';
import {visitControls} from '@/modules/ui/runtime';
import type {UiPayload} from '@/modules/ui/types';
import {useElementEditor, type ElementEditPayload} from './useElementEditor';

const messages = vi.hoisted(() => ({
  showError: vi.fn(),
  showNotice: vi.fn(),
  showSuccess: vi.fn(),
}));
const broadcasts = vi.hoisted(() => ({
  handlers: new Map<string, Set<(message: any) => void>>(),
}));
vi.mock('@/common/craft/broadcast', () => ({
  onBroadcast: (event: string, handler: (message: any) => void) => {
    const handlers = broadcasts.handlers.get(event) ?? new Set();
    handlers.add(handler);
    broadcasts.handlers.set(event, handlers);
    return () => handlers.delete(handler);
  },
}));
const refreshPreviews = vi.hoisted(() => vi.fn());
vi.mock('@/modules/elements/live-preview/previews', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  refreshPreviews,
}));

/** A broadcast from another control panel tab. */
function fromOtherTab(message: Record<string, unknown>): void {
  broadcasts.handlers.get(message.event as string)?.forEach((h) => h(message));
}

vi.mock('@/modules/messages/messages', async (importOriginal) => ({
  ...(await importOriginal<object>()),
  ...messages,
}));
beforeEach(() => {
  Object.values(messages).forEach((fn) => fn.mockReset());
});

const {postSpy} = vi.hoisted(() => ({postSpy: vi.fn()}));

function deferred<T>() {
  let resolve!: (value: T) => void;
  const promise = new Promise<T>((resolvePromise) => {
    resolve = resolvePromise;
  });

  return {promise, resolve};
}

// Only the action client is stubbed; `t()` and the rest of the package are the
// real thing, the way the composable sees them at runtime.
vi.mock('@craftcms/ui', async (importOriginal) => ({
  ...(await importOriginal<Record<string, unknown>>()),
  actionClient: {post: postSpy},
}));

// `usePage()` reads a store Inertia only fills once its own `App` component has
// mounted, and saving reads `redirectUrl` off it. The screen's own props come
// through `ScreenPagePropsKey` either way — see `useScreenPageProps()` — so
// this only stands in for the shared page, and `router` stays the real one so
// the visits can be spied on.
vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal<Record<string, unknown>>()),
  usePage: () => ({props: {}}),
}));

/** Enough of the shared payload for the composable to boot. */
function payload(
  overrides: Partial<ElementEditPayload> = {}
): Partial<ElementEditPayload> {
  return {
    elementId: 12,
    canonicalId: 12,
    elementType: 'craft\\elements\\Entry',
    siteId: 1,
    fieldLayoutId: undefined,
    title: undefined,
    docTitle: undefined,
    crumbs: undefined,
    readOnly: undefined,
    draftId: null,
    draftIsSaved: true,
    isProvisionalDraft: false,
    canAutosave: false,
    ui: null,
    sidebarUi: null,
    metadataHtml: undefined,
    statusLabelHtml: undefined,
    saveUrl: '/actions/entries/save-entry',
    applyDraftUrl: '/actions/elements/apply-draft',
    autosaveUrl: '/actions/elements/save-draft',
    discardDraftUrl: '/actions/elements/delete-draft',
    notice: undefined,
    mergeNotice: undefined,
    canDiscardDraft: undefined,
    activityUrl: null,
    activityTimelineUrl: undefined,
    activityPageUrl: undefined,
    updatedTimestamps: {element: 1, canonical: 1},
    editorActions: {
      primary: {
        label: 'Save',
        actionUrl: null,
        params: {},
        redirect: null,
        panelId: null,
      },
      menu: [],
      buttons: [],
    },
    actionMenu: [],
    previewTargets: [],
    elementDisplayName: undefined,
    contextMenu: undefined,
    workflow: {
      current: null,
      draftReviews: [],
    },
    release: null,
    releaseOptions: [],
    canCreateRelease: false,
    canAddToRelease: false,
    releaseTimeZone: 'UTC',
    ...overrides,
  };
}

/** Only what the composable reaches for. */
function slideoutController() {
  return {
    instance: reactive({
      id: 'slideout-1',
      containerId: 'container-1',
      closing: false,
    }),
    close: vi.fn(),
    reload: vi.fn().mockResolvedValue(undefined),
    saved: vi.fn().mockReturnValue(false),
  };
}

describe('useElementEditor', () => {
  let app: ReturnType<typeof createApp> | undefined;
  let container: HTMLElement | undefined;
  const attachInternals = Object.getOwnPropertyDescriptor(
    HTMLElement.prototype,
    'attachInternals'
  );

  beforeEach(() => {
    // The form-associated Controls need it to upgrade at all.
    Object.defineProperty(HTMLElement.prototype, 'attachInternals', {
      configurable: true,
      value: () => ({setFormValue: vi.fn()}),
    });
    postSpy.mockReset();
    postSpy.mockResolvedValue({data: {draftId: 7}});
  });

  afterEach(() => {
    app?.unmount();
    container?.remove();

    if (attachInternals) {
      Object.defineProperty(
        HTMLElement.prototype,
        'attachInternals',
        attachInternals
      );
    } else {
      delete (HTMLElement.prototype as Partial<HTMLElement>).attachInternals;
    }
  });

  /**
   * Mount the composable under a shell that provides the screen's own props,
   * the way `SlideoutPanel` does — and, in a panel, the slideout controller.
   *
   * The props are read through a holder so a test can swap them for a new
   * object, which is what an Inertia visit or a panel reload does.
   */
  function mount(
    screenProps: Partial<ElementEditPayload>,
    slideout: ReturnType<typeof slideoutController> | null = null,
    options: Parameters<typeof useElementEditor>[0] = {},
    components = createCpComponentRegistry()
  ) {
    // Reactive, the way both real sources are: Inertia's `usePage()` exposes
    // `props` as a computed, and the slideout store's panels are `reactive()`.
    const page = shallowReactive({props: screenProps});
    let editor!: ReturnType<typeof useElementEditor>;

    // The real field layout, wired the way `ElementEditor` wires it — the
    // renderer is what holds the unsaved values, so a screen with a `ui`
    // payload can only be reasoned about with one mounted.
    const Editor = defineComponent({
      setup() {
        editor = useElementEditor({root: () => container, ...options});

        return () =>
          h('form', [
            editor.uiPayload.value
              ? h(UiRenderer, {
                  ref: editor.renderer as any,
                  payload: editor.uiPayload.value,
                  errors: editor.errors.value,
                  refresh: editor.uiPayload.value.refreshable
                    ? editor.refreshLayout
                    : undefined,
                  'onUpdate:mutation': editor.onMutation,
                })
              : null,
            editor.sidebarPayload.value
              ? h(UiRenderer, {
                  ref: editor.sidebarRenderer as any,
                  payload: editor.sidebarPayload.value,
                  errors: editor.sidebarErrors.value,
                  'onUpdate:mutation': editor.onSidebarMutation,
                })
              : null,
          ]);
      },
    });

    const Shell = defineComponent({
      setup() {
        provide(ScreenPagePropsKey, () => {
          const props: ScreenPageProps = {};
          Object.assign(props, page.props);
          return props;
        });

        if (slideout) {
          provide(SlideoutControllerKey, slideout as any);
        }

        return () => h(Editor);
      },
    });

    container = document.createElement('div');
    document.body.append(container);
    app = createApp(Shell);
    registerUiComponents(components);
    components.install(app);
    app.mount(container);

    return {editor, page};
  }

  it.each(['ctrlKey'] as const)(
    'only submits %s+S while the element is editable',
    async (modifier) => {
      const {page} = mount(payload({readOnly: true}));
      const save = interceptSave();
      onTestFinished(save.restore);
      await nextTick();

      const shortcut = () => {
        const event = new KeyboardEvent('keydown', {
          key: 's',
          [modifier]: true,
          cancelable: true,
        });
        document.dispatchEvent(event);
        expect(event.defaultPrevented).toBe(true);
      };

      shortcut();
      expect(save.calls()).toBe(0);

      page.props = payload({readOnly: false});
      await nextTick();

      shortcut();
      expect(save.calls()).toBe(1);
      expect(save.last().url).toBe('/actions/entries/save-entry');

      page.props = payload({readOnly: true});
      await nextTick();

      shortcut();
      expect(save.calls()).toBe(1);
    }
  );

  it('only submits Cmd+S on a draft in review once editing it is started', async () => {
    const {editor} = mount(
      payload({
        workflow: {
          current: {
            status: 'pending',
          } as CraftCms.Cms.Workflow.Data.WorkflowReviewData,
          draftReviews: [],
        },
      })
    );
    const save = interceptSave();
    onTestFinished(save.restore);
    const shortcut = () =>
      document.dispatchEvent(
        new KeyboardEvent('keydown', {key: 's', ctrlKey: true})
      );

    shortcut();
    expect(save.calls()).toBe(0);

    editor.startEditingDraft();
    await nextTick();
    shortcut();
    expect(save.calls()).toBe(1);
  });

  it('prepares an unchanged nested owner with the enclosing editable Matrix values', async () => {
    vi.stubGlobal('Craft', {
      systemUid: 'test',
      cp: {},
    });
    onTestFinished(() => {
      vi.unstubAllGlobals();
    });
    const outer = ['fields', 'outer'];
    const scope = [...outer, 'entries', 'owner-block'];
    const inner = [...scope, 'fields', 'inner'];
    const text = (
      path: string[],
      mode: 'editable' | 'readOnly' | 'disabled' = 'editable'
    ) => ({
      type: 'Field',
      component: 'craft:field',
      props: {label: path.at(-1)!},
      control: {
        type: 'Text',
        component: 'craft:text',
        props: {},
        path,
        mode,
        deltaGroup: outer,
        reactive: false,
      },
    });
    const ui: UiPayload = {
      scope: [],
      refreshable: true,
      errors: [],
      globalErrors: [],
      values: {
        fields: {
          unrelated: 'Unchanged unrelated value',
          outer: {
            entries: {
              'owner-block': {
                type: 'text',
                title: 'Unchanged block title',
                fields: {
                  protected: 'Read-only value',
                  disabled: 'Disabled value',
                  inner: {entries: {}, sortOrder: []},
                },
              },
            },
            sortOrder: ['owner-block'],
          },
        },
      },
      nodes: [
        {
          type: 'Field',
          component: 'craft:field',
          props: {label: 'Outer'},
          control: {
            type: 'NestedElementBlocks',
            component: 'craft:nested-element-blocks',
            mode: 'editable',
            path: outer,
            deltaGroup: outer,
            nestsUis: true,
            props: {
              entryTypes: [{value: 'text', label: 'Text'}],
              addLabel: 'Add',
              minEntries: 0,
            },
            uis: [
              {
                scope,
                refreshable: true,
                nodes: [
                  text([...scope, 'title']),
                  text([...scope, 'fields', 'protected'], 'readOnly'),
                  text([...scope, 'fields', 'disabled'], 'disabled'),
                  {
                    type: 'Field',
                    component: 'craft:field',
                    props: {label: 'Inner'},
                    control: {
                      type: 'NestedElementBlocks',
                      component: 'craft:nested-element-blocks',
                      mode: 'editable',
                      path: inner,
                      deltaGroup: outer,
                      nestsUis: true,
                      props: {
                        entryTypes: [{value: 'text', label: 'Text'}],
                        addLabel: 'Add',
                        minEntries: 0,
                        create: {
                          fieldId: 9,
                          ownerId: 73,
                          ownerElementType: 'Entry',
                          ownerHasDrafts: true,
                          siteId: 1,
                          entryTypeIds: {text: 4},
                        },
                      },
                      uis: [],
                    },
                  },
                ],
              },
            ],
          },
        },
        {
          type: 'Field',
          component: 'craft:field',
          props: {label: 'Unrelated'},
          control: {
            type: 'Text',
            component: 'craft:text',
            props: {},
            path: ['fields', 'unrelated'],
            deltaGroup: ['fields', 'unrelated'],
            mode: 'editable',
            reactive: false,
          },
        },
      ],
    };
    postSpy.mockResolvedValueOnce({
      data: {draftId: 7, draftElementIds: {73: 173, 12: 112}},
    });
    const {editor, page} = mount(payload({canAutosave: true, ui}));
    await nextTick();
    const prepared = await editor.nestedOwnerEditor.prepare(inner);

    const submitted = postSpy.mock.calls[0]![1];
    expect(submitted.fields).toEqual({
      outer: {
        entries: {
          'owner-block': {
            type: 'text',
            title: 'Unchanged block title',
            fields: {inner: {entries: {}, sortOrder: []}},
          },
        },
        sortOrder: ['owner-block'],
      },
    });
    expect(editor.renderer.value!.currentValues()).toEqual(ui.values);
    expect(editor.form.isDirty).toBe(false);
    expect(prepared).toMatchObject({
      ownerId: 173,
      ownerIsDerivative: true,
      ownerIsInDerivativeTree: true,
    });

    postSpy.mockResolvedValueOnce({data: {draftId: 7}});
    expect(await editor.nestedOwnerEditor.prepare(inner)).toMatchObject({
      ownerId: 173,
    });
    expect(editor.nestedOwnerEditor.resolveElementId!(12)).toBe(112);

    page.props = payload({canAutosave: true, ui});
    await nextTick();
    expect(editor.nestedOwnerEditor.resolveElementId!(12)).toBe(12);
  });

  it.each([false, true])(
    'creates and discards plugin blocks through the native editor while retaining the wrapper, flat=%s',
    async (flat) => {
      vi.stubGlobal('$', jquery);
      vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ok: false}));
      vi.stubGlobal('Craft', {
        systemUid: 'test',
        cp: {},
      });
      const components = createCpComponentRegistry();
      registerUiComponents(components);
      defineEntryFieldLayoutUiHost(components);
      vi.stubGlobal('Cp', {$components: components});
      // A fresh copy of the legacy script, registering into these components.
      // Only that module: resetting them all would hand the lazily loaded
      // controls a second copy of the renderer they render inside.
      await import(
        /* @vite-ignore */ `../../../../../packages/craftcms-legacy/cpcompat/src/legacy-html-control.js?flat=${flat}`
      );
      onTestFinished(() => {
        vi.unstubAllGlobals();
      });
      const path = ['fields', 'blocks'];
      const native: UiPayload = {
        scope: [],
        refreshable: true,
        errors: [],
        globalErrors: [],
        values: {fields: {blocks: {entries: {}, sortOrder: []}}},
        nodes: [
          {
            type: 'Field',
            component: 'craft:field',
            props: {label: 'Blocks'},
            control: {
              type: 'NestedElementBlocks',
              component: 'craft:nested-element-blocks',
              path,
              deltaGroup: path,
              mode: 'editable',
              nestsUis: true,
              uis: [],
              props: {
                entryTypes: [{value: 'text', label: 'Text'}],
                addLabel: 'Add',
                minEntries: 0,
                create: {
                  fieldId: 9,
                  ownerId: 73,
                  ownerElementType: 'Entry',
                  ownerHasDrafts: true,
                  siteId: 1,
                  entryTypeIds: {text: 4},
                },
              },
            },
          },
        ],
      };
      const captured = (ownerId: number): UiPayload => {
        const inner = structuredClone(native);
        Object.assign(inner.nodes[0]!.control!.props.create!, {
          ownerId,
          ownerIsDerivative: ownerId !== 73,
        });
        const host = document.createElement('craft-entry-field-layout-ui');
        host.dataset.fieldPath = JSON.stringify(path);
        host.dataset.payload = JSON.stringify(inner);
        host.innerHTML =
          '<input type="hidden" name="fields[blocks]" disabled data-ui-field-name>';
        return {
          ...inner,
          values: {
            fields: {
              blocks: flat
                ? {'fields[blocks]': '', 'fields[blocks][extra]': 'Initial'}
                : {entries: {}, sortOrder: [], extra: 'Initial'},
            },
          },
          nodes: [
            {
              type: 'Field',
              component: 'craft:field',
              props: {label: 'Plugin'},
              control: {
                type: 'LegacyHtmlControl',
                component: 'craft-legacy:html',
                mode: 'editable',
                path,
                deltaGroup: path,
                props: {
                  expandValues: true,
                  fragment: {
                    html:
                      '<button type="button" data-plugin>Plugin command</button><input name="fields[blocks][extra]" value="Initial">' +
                      host.outerHTML,
                    headHtml: '',
                    bodyHtml: '',
                  },
                },
              },
            },
          ],
        };
      };
      const {editor} = mount(
        payload({canAutosave: true, ui: captured(73)}),
        null,
        {},
        components
      );
      const legacy = container!.querySelector(
        'craft-legacy-html-control'
      ) as HTMLElement & {ready: Promise<void>};
      await legacy.ready;
      await vi.dynamicImportSettled();
      await nextTick();
      const host = container!.querySelector('craft-entry-field-layout-ui')!;
      const input = container!.querySelector<HTMLInputElement>(
        'input[name="fields[blocks][extra]"]'
      )!;
      input.value = 'Unsaved plugin value';
      input.dispatchEvent(new Event('change', {bubbles: true}));
      await nextTick();
      postSpy.mockImplementation(async (url: string) =>
        url.includes('save-draft')
          ? {
              data: {
                draftId: 7,
                draftElementIds: {73: 173},
                ui: captured(173),
                screen: {draftId: 7},
              },
            }
          : {
              data: {
                uid: 'created',
                type: 'text',
                block: {actions: []},
                values: {
                  fields: {
                    blocks: {entries: {created: {title: 'Server default'}}},
                  },
                },
                ui: {
                  scope: [...path, 'entries', 'created'],
                  refreshable: true,
                  nodes: [
                    {
                      type: 'Field',
                      component: 'craft:field',
                      props: {label: 'Title'},
                      control: {
                        type: 'Text',
                        component: 'craft:text',
                        props: {},
                        mode: 'editable',
                        path: [...path, 'entries', 'created', 'title'],
                        deltaGroup: path,
                        reactive: false,
                      },
                    },
                  ],
                },
              },
            }
      );
      window.dispatchEvent(
        new CustomEvent('craft:matrix-block-action', {
          detail: {
            action: 'add',
            entryType: 'text',
            trigger: host.querySelector('[data-matrix-field]'),
          },
        })
      );
      await vi.waitFor(() =>
        expect(container!.querySelectorAll('[data-matrix-block]')).toHaveLength(
          1
        )
      );
      expect(
        postSpy.mock.calls.find(([url]) => !url.includes('save-draft'))![1]
      ).toMatchObject({ownerId: 173});
      expect(container!.querySelector('[data-plugin]')?.textContent).toBe(
        'Plugin command'
      );
      expect(
        container!.querySelector<HTMLInputElement>(
          'input[name="fields[blocks][extra]"]'
        )!.value
      ).toBe('Unsaved plugin value');
      await nextTick();
      await nextTick();
      expect(editor.renderer.value!.currentValues().fields).toMatchObject({
        blocks: {
          extra: 'Unsaved plugin value',
          entries: {created: {title: 'Server default'}},
        },
      });
      const reload = vi.spyOn(router, 'reload').mockImplementation(() => {});
      postSpy.mockResolvedValue({data: {}});
      await editor.discardDraft();
      await nextTick();
      expect(container!.querySelectorAll('[data-matrix-block]')).toHaveLength(
        0
      );
      expect(
        container!.querySelector<HTMLInputElement>(
          'input[name="fields[blocks][extra]"]'
        )!.value
      ).toBe('Initial');
      expect(editor.form.isDirty).toBe(false);
      reload.mockRestore();
    }
  );

  it('updates the editor payload from a details tab', () => {
    const {editor} = mount(payload({title: 'Original title'}));

    editor.updatePayload((current) => ({
      title: `${current.title} updated`,
    }));

    expect(editor.props.title).toBe('Original title updated');
    expect(editor.activityTimelineVersion.value).toBe(1);
  });

  it('supplies an empty workflow payload when a visit omits workflow data', () => {
    const {editor} = mount(payload({workflow: undefined as never}));

    expect(editor.props.workflow).toEqual({
      convertedToDraft: false,
      current: null,
      draftReviews: [],
    });
  });

  it.each(['pending', 'approved'] as const)(
    'locks a %s workflow review until editing is explicitly started',
    async (status) => {
      const {editor} = mount(
        payload({
          workflow: {
            current: {
              status,
            } as CraftCms.Cms.Workflow.Data.WorkflowReviewData,
            draftReviews: [],
          },
        })
      );

      expect(editor.workflowReviewLocked.value).toBe(true);

      editor.startEditingDraft();
      await nextTick();

      expect(editor.workflowReviewLocked.value).toBe(false);
    }
  );

  it('stays unlocked when saving the edits reopens an approved draft', async () => {
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        screen: {
          draftId: 7,
          workflow: {
            current: {
              status: 'pending',
            } as CraftCms.Cms.Workflow.Data.WorkflowReviewData,
            draftReviews: [],
          },
        },
      },
    });
    const {editor} = mount(
      payload({
        canAutosave: true,
        draftId: 7,
        workflow: {
          current: {
            status: 'approved',
          } as CraftCms.Cms.Workflow.Data.WorkflowReviewData,
          draftReviews: [],
        },
      })
    );

    editor.startEditingDraft();
    await editor.autosave.save();
    await nextTick();

    expect(editor.props.workflow.current?.status).toBe('pending');
    expect(editor.workflowReviewLocked.value).toBe(false);
  });

  it.each([
    ['draft', false],
    ['scheduled', true],
  ] as const)(
    'autosaves a %s release draft (locked until Start editing: %s) without a visit',
    async (status, locked) => {
      vi.useFakeTimers();
      onTestFinished(() => {
        vi.useRealTimers();
      });
      const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
      onTestFinished(() => visit.mockRestore());
      const release = {
        id: 4,
        name: 'Campaign',
        status,
        targetDate: null,
        canManage: true,
        draftId: 7,
        siteId: 1,
        blockers: [],
      };
      const screen = payload({
        draftId: 7,
        canAutosave: true,
        readOnly: false,
        release,
        ui: fieldLayout('Original'),
      });
      const {editor, page} = mount(screen);
      expect(editor.releaseDraftLocked.value).toBe(locked);

      if (locked) {
        await typeTitle('Locked edit');
        await vi.advanceTimersByTimeAsync(1000);
        expect(postSpy).not.toHaveBeenCalled();

        editor.startEditingDraft();
        await nextTick();
      }

      await typeTitle('Updated release content');
      await vi.advanceTimersByTimeAsync(1000);
      expect(postSpy).toHaveBeenCalledTimes(1);
      expect(postSpy.mock.calls[0]![1]).toMatchObject({
        draftId: 7,
        title: 'Updated release content',
      });
      expect(editor.props.release?.id).toBe(release.id);

      page.props = {...screen, release: {...release}};
      await nextTick();
      await typeTitle('Further release content');
      await vi.advanceTimersByTimeAsync(1000);
      expect(postSpy).toHaveBeenCalledTimes(2);

      page.props = {
        ...screen,
        draftId: 8,
        release: {...release, id: 5, draftId: 8},
      };
      await nextTick();
      expect(editor.releaseDraftLocked.value).toBe(locked);
      await typeTitle('New release draft');
      await vi.advanceTimersByTimeAsync(1000);
      expect(postSpy).toHaveBeenCalledTimes(locked ? 2 : 3);
      expect(visit).not.toHaveBeenCalled();
    }
  );

  it('leaves a draft already blocking its scheduled release unlocked, even once it stops blocking', async () => {
    const release = {
      id: 4,
      name: 'Campaign',
      status: 'scheduled',
      targetDate: null,
      canManage: true,
      draftId: 7,
      siteId: 1,
      blockers: ['The title field is required.'],
    } as const;
    const screen = payload({
      draftId: 7,
      canAutosave: true,
      readOnly: false,
      release: {...release, blockers: [...release.blockers]},
      ui: fieldLayout('Original'),
    });
    const {editor, page} = mount(screen);
    expect(editor.releaseDraftLocked.value).toBe(false);

    page.props = {...screen, release: {...release, blockers: []}};
    await nextTick();
    expect(editor.releaseDraftLocked.value).toBe(false);

    page.props = {
      ...screen,
      draftId: 8,
      release: {...release, id: 5, draftId: 8, blockers: []},
    };
    await nextTick();
    expect(editor.releaseDraftLocked.value).toBe(true);
  });

  it.each([
    ['pending', false, false],
    ['pending', true, true],
    ['approved', false, true],
  ] as const)(
    'locks a %s workflow review for a reviewer of its current stage (approved: %s): %s',
    (status, hasApproved, locked) => {
      const {editor} = mount(
        payload({
          workflow: {
            current: {
              status,
              isReviewer: true,
              hasApproved,
            } as CraftCms.Cms.Workflow.Data.WorkflowReviewData,
            draftReviews: [],
          },
        })
      );

      expect(editor.workflowReviewLocked.value).toBe(locked);
    }
  );

  it.each(['failed', 'invalidated'] as const)(
    'keeps a %s workflow draft editable',
    (status) => {
      const {editor} = mount(
        payload({
          workflow: {
            current: {
              status,
            } as CraftCms.Cms.Workflow.Data.WorkflowReviewData,
            draftReviews: [],
          },
        })
      );

      expect(editor.workflowReviewLocked.value).toBe(false);
    }
  );

  /** A one-field layout, the smallest thing that can hold an unsaved value. */
  function fieldLayout(title: string): UiPayload {
    return {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'Title', instructions: null, required: false},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Text',
            component: 'craft:text',
            props: {inputType: 'text'},
            path: ['title'],
            mode: 'editable',
            deltaGroup: ['title'],
            uis: [],
          },
        },
      ],
      values: {title},
      errors: [],
      globalErrors: [],
    };
  }

  function sidebarUi(slug: string, autoGenerate = true): UiPayload {
    return {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'Slug', instructions: null, required: false},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\Slug',
            component: 'craft:slug',
            props: {
              source: ['title'],
              ...(autoGenerate ? {} : {autoGenerate: false}),
            },
            path: ['slug'],
            mode: 'editable',
            deltaGroup: ['slug'],
            uis: [],
          },
        },
      ],
      values: {slug},
      errors: [],
      globalErrors: [],
    };
  }

  function cardsLayout(): UiPayload {
    return {
      scope: [],
      refreshable: false,
      nodes: [
        {
          type: 'CraftCms\\Cms\\Ui\\Nodes\\Field',
          component: 'craft:field',
          props: {label: 'Cards', instructions: null, required: false},
          control: {
            type: 'CraftCms\\Cms\\Ui\\Controls\\NestedElements',
            component: 'craft:nested-elements',
            props: {
              viewMode: 'cards',
              manager: null,
              cards: [],
              unavailableMessage: null,
            },
            path: ['fields', 'matrixField'],
            mode: 'editable',
            deltaGroup: ['fields', 'matrixField'],
            uis: [],
            omitNullValue: true,
          },
        },
      ],
      values: {fields: {matrixField: null}},
      errors: [],
      globalErrors: [],
    };
  }

  /** The rendered Title input. */
  function titleInput(): HTMLInputElement {
    return container!.querySelector<HTMLInputElement>('input[name="title"]')!;
  }

  /** Types into the Title field the way a user would. */
  async function typeTitle(value: string): Promise<void> {
    // The Controls are custom elements; they render their input on the tick
    // after the UI does.
    await nextTick();
    titleInput().value = value;
    titleInput().dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();
  }

  /** Types into the Slug field the way a user would. */
  async function typeSlug(value: string): Promise<void> {
    await nextTick();
    const slugInput =
      container!.querySelector<HTMLInputElement>('input[name="slug"]')!;
    slugInput.value = value;
    slugInput.dispatchEvent(new Event('input', {bubbles: true}));
    slugInput.dispatchEvent(new Event('change', {bubbles: true}));
    await nextTick();
  }

  it('does not write a pending draft after the editor is removed', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });
    mount(payload({canAutosave: true, ui: fieldLayout('Original')}));

    await typeTitle('Unsaved edit');
    app!.unmount();
    app = undefined;
    await vi.advanceTimersByTimeAsync(2000);

    expect(postSpy).not.toHaveBeenCalled();
  });

  it('aborts an in-flight draft request when the editor is removed', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });
    let requestSignal: AbortSignal | undefined;
    postSpy.mockImplementationOnce(
      (_url: string, _data: unknown, {signal}: {signal: AbortSignal}) => {
        requestSignal = signal;

        return new Promise((_resolve, reject) => {
          signal.addEventListener('abort', () => {
            reject(new DOMException('Aborted', 'AbortError'));
          });
        });
      }
    );
    mount(payload({canAutosave: true, ui: fieldLayout('Original')}));

    await typeTitle('Unsaved edit');
    await vi.advanceTimersByTimeAsync(1000);
    expect(requestSignal?.aborted).toBe(false);

    app!.unmount();
    app = undefined;
    await nextTick();

    expect(requestSignal?.aborted).toBe(true);
  });

  it('saves a draft once when the layout refresh for the same edit lands first', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });
    const reactiveLayout = (title: string): UiPayload => {
      const layout = fieldLayout(title);
      layout.nodes[0]!.control!.reactive = true;

      return {...layout, refreshable: true};
    };
    const savedDraft = deferred<{data: Record<string, unknown>}>();
    postSpy.mockImplementation((url: string) =>
      url.includes('save-draft')
        ? savedDraft.promise
        : Promise.resolve({data: {ui: reactiveLayout('Edited')}})
    );
    mount(
      payload({
        canAutosave: true,
        draftId: 7,
        isProvisionalDraft: true,
        ui: reactiveLayout('Original'),
      })
    );

    await typeTitle('Edited');
    // Both wait out the same pause in typing; the refresh answers first, and
    // the renderer re-applies the edit it was asked to render.
    await vi.advanceTimersByTimeAsync(1000);
    await vi.advanceTimersByTimeAsync(500);
    savedDraft.resolve({data: {draftId: 7, ui: reactiveLayout('Edited')}});
    await vi.advanceTimersByTimeAsync(2000);

    const saves = postSpy.mock.calls.filter(([url]) =>
      String(url).includes('save-draft')
    );
    expect(saves).toHaveLength(1);
    expect(saves[0]?.[1]).toMatchObject({title: 'Edited'});
  });

  it('generates an empty entry slug from its title until the slug is edited', async () => {
    vi.stubGlobal('Craft', {
      ...(globalThis as any).Craft,
      allowUppercaseInSlug: false,
      limitAutoSlugsToAscii: true,
      slugWordSeparator: '-',
    });
    mount(
      payload({
        ui: fieldLayout(''),
        sidebarUi: sidebarUi(''),
      })
    );

    await typeTitle('First Title');

    const slugInput =
      container!.querySelector<HTMLInputElement>('input[name="slug"]')!;
    expect(slugInput.value).toBe('first-title');

    slugInput.value = 'custom-slug';
    slugInput.dispatchEvent(new Event('input', {bubbles: true}));
    slugInput.dispatchEvent(new Event('change', {bubbles: true}));
    await typeTitle('Second Title');

    expect(slugInput.value).toBe('custom-slug');
  });

  it('continues generating the slug after autosave returns an established slug', async () => {
    vi.useFakeTimers();
    vi.stubGlobal('Craft', {
      ...(globalThis as any).Craft,
      allowUppercaseInSlug: false,
      limitAutoSlugsToAscii: true,
      slugWordSeparator: '-',
    });
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        ui: fieldLayout('First'),
        screen: {sidebarUi: sidebarUi('first')},
      },
    });
    mount(
      payload({
        canAutosave: true,
        ui: fieldLayout(''),
        sidebarUi: sidebarUi(''),
      })
    );

    await typeTitle('First');
    await vi.advanceTimersByTimeAsync(1000);
    await nextTick();

    expect(postSpy).toHaveBeenCalledTimes(1);

    await typeTitle('First Article');

    const slugInput =
      container!.querySelector<HTMLInputElement>('input[name="slug"]')!;
    expect(slugInput.value).toBe('first-article');

    vi.useRealTimers();
  });

  it('autosaves a value edited back to what the page loaded with', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });
    let saved = {title: 'Van Gogh', slug: 'van-gogh'};
    postSpy.mockImplementation(
      async (_url: string, data: {title?: string; slug?: string}) => {
        saved = {
          title: data.title ?? saved.title,
          slug: data.slug ?? saved.slug,
        };

        return {
          data: {
            draftId: 7,
            ui: fieldLayout(saved.title),
            screen: {sidebarUi: sidebarUi(saved.slug, false)},
          },
        };
      }
    );
    mount(
      payload({
        canAutosave: true,
        ui: fieldLayout('Van Gogh'),
        sidebarUi: sidebarUi('van-gogh', false),
      })
    );
    const lastSent = () => postSpy.mock.calls.at(-1)![1];

    await typeSlug('van-gogh-test');
    await vi.advanceTimersByTimeAsync(1000);
    await typeSlug('van-gogh');
    await vi.advanceTimersByTimeAsync(1000);

    expect(postSpy).toHaveBeenCalledTimes(2);
    expect(lastSent()).toMatchObject({slug: 'van-gogh'});

    await typeTitle('Van Gogh!');
    await vi.advanceTimersByTimeAsync(1000);
    await typeTitle('Van Gogh');
    await vi.advanceTimersByTimeAsync(1000);

    expect(postSpy).toHaveBeenCalledTimes(4);
    expect(lastSent()).toMatchObject({title: 'Van Gogh'});
    expect(saved).toEqual({title: 'Van Gogh', slug: 'van-gogh'});
  });

  it('autosaves a nested entry duplicated for an owner’s draft as itself, not its canonical', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });
    postSpy.mockResolvedValue({data: {draftId: 7}});
    mount(
      payload({
        elementId: 604,
        canonicalId: 272,
        canAutosave: true,
        ui: fieldLayout('Nested'),
      }),
      null,
      {
        saveData: () => ({
          elementType: 'craft\\elements\\Entry',
          elementId: 604,
          siteId: 1,
        }),
      }
    );

    await typeTitle('Nested!');
    await vi.advanceTimersByTimeAsync(1000);

    expect(postSpy).toHaveBeenCalledTimes(1);
    const [url, sent] = postSpy.mock.calls[0]!;
    expect(url).toBe('/actions/elements/save-draft');
    expect(sent).toMatchObject({elementId: 604, provisional: 1});
    expect(sent).not.toHaveProperty('draftId');
  });

  it('refreshes the field layout without autosaving and preserves unsaved values', async () => {
    const {editor} = mount(
      payload({
        canAutosave: false,
        ui: fieldLayout('Original title'),
      })
    );

    await typeTitle('Edited title');
    postSpy.mockResolvedValue({
      data: {ui: fieldLayout('Server title')},
    });

    await editor.refreshUi();

    expect(postSpy).toHaveBeenCalledOnce();
    expect(postSpy.mock.calls[0]?.[0]).toContain(
      '/elements/update-field-layout'
    );
    expect(postSpy.mock.calls[0]?.[1]).toMatchObject({
      elementType: 'craft\\elements\\Entry',
      elementId: 12,
      draftId: null,
      siteId: 1,
      title: 'Edited title',
    });
    expect(postSpy.mock.calls[0]?.[1]).not.toHaveProperty('canonicalId');
    expect(titleInput().value).toBe('Edited title');
  });

  it('doesn’t report its own nested changes as someone else’s edit', async () => {
    let serverStamp = 1;
    postSpy.mockImplementation(async (url: string) =>
      url.includes('update-field-layout')
        ? {
            data: {
              ui: fieldLayout('Original title'),
              updatedTimestamp: serverStamp,
              canonicalUpdatedTimestamp: 1,
            },
          }
        : {
            data: {
              activity: [],
              updatedTimestamp: serverStamp,
              canonicalUpdatedTimestamp: 1,
            },
          }
    );
    const {editor} = mount(
      payload({
        activityUrl: '/actions/elements/recent-activity',
        updatedTimestamps: {element: 1, canonical: 1},
        ui: fieldLayout('Original title'),
      })
    );
    await editor.activity.poll();

    // Saving a nested element into the element bumps its `dateUpdated`.
    serverStamp = 2;
    await editor.nestedOwnerEditor.refresh!();
    await editor.activity.poll();

    expect(editor.activity.isStale.value).toBe(false);

    // Something that changes it afterwards is still someone else's edit,
    // even when it redraws the nested element it saved.
    serverStamp = 3;
    await editor.nestedOwnerEditor.refresh!({changedElsewhere: true});
    await editor.activity.poll();

    expect(editor.activity.isStale.value).toBe(true);
  });

  it('refreshes once for nested fields that hear of the same saves elsewhere', async () => {
    postSpy.mockImplementation(async () => ({
      data: {ui: fieldLayout('Original title')},
    }));
    const {editor} = mount(payload({ui: fieldLayout('Original title')}));
    postSpy.mockClear();

    // The fields hear of the saves in one task, as `onElementChanged()` hands
    // them over, and each asks for a refresh from a microtask of its own.
    const fieldHears = () =>
      new Promise<void>((resolve) =>
        queueMicrotask(
          () =>
            void editor.nestedOwnerEditor.refresh!({
              changedElsewhere: true,
            }).then(resolve)
        )
      );
    await Promise.all([fieldHears(), fieldHears()]);

    expect(
      postSpy.mock.calls.filter(([url]) =>
        String(url).includes('update-field-layout')
      )
    ).toHaveLength(1);
  });

  it('doesn’t report a discarded draft as someone else’s edit', async () => {
    // The provisional draft and the canonical element have different
    // `dateUpdated`s, and polls report whichever one they're asked about.
    postSpy.mockImplementation(async (_url: string, data: any) => ({
      data: {
        activity: [],
        updatedTimestamp: data?.draftId ? 2 : 1,
        canonicalUpdatedTimestamp: 1,
      },
    }));
    const screen = payload({
      activityUrl: '/actions/elements/recent-activity',
      draftId: 9,
      isProvisionalDraft: true,
      updatedTimestamps: {element: 2, canonical: 1},
    });
    const {editor, page} = mount(screen);
    // The reload lands on the canonical element.
    const reload = vi
      .spyOn(router, 'reload')
      .mockImplementation((options?: any) => {
        page.props = {
          ...screen,
          draftId: null,
          isProvisionalDraft: false,
          updatedTimestamps: {element: 1, canonical: 1},
        };
        options?.onFinish?.();
      });
    await editor.activity.poll();

    await editor.discardDraft();
    await editor.activity.poll();

    expect(editor.activity.isStale.value).toBe(false);
    reload.mockRestore();
  });

  it('refreshes previews once the draft is discarded', async () => {
    postSpy.mockResolvedValue({data: {}});
    const {editor} = mount(payload({draftId: 9, isProvisionalDraft: true}));
    const reload = vi.spyOn(router, 'reload').mockImplementation(() => {});
    refreshPreviews.mockClear();

    await editor.discardDraft();

    expect(refreshPreviews).toHaveBeenCalledOnce();
    reload.mockRestore();
  });

  it('omits presentation-only null controls when refreshing an untouched UI', async () => {
    const ui = cardsLayout();
    const {editor} = mount(payload({canAutosave: false, ui}));
    await nextTick();
    postSpy.mockResolvedValue({data: {ui}});

    await editor.refreshUi();

    expect(postSpy).toHaveBeenCalledOnce();
    expect(postSpy.mock.calls[0]?.[1]).not.toHaveProperty('fields');
  });

  it('keeps the latest field-layout refresh when responses arrive out of order', async () => {
    const first = deferred<{data: {ui: UiPayload}}>();
    const second = deferred<{data: {ui: UiPayload}}>();
    postSpy
      .mockImplementationOnce(() => first.promise)
      .mockImplementationOnce(() => second.promise);
    const {editor} = mount(
      payload({canAutosave: false, ui: fieldLayout('Original title')})
    );

    const firstRefresh = editor.refreshUi();
    const secondRefresh = editor.refreshUi();
    second.resolve({data: {ui: fieldLayout('Latest title')}});
    await secondRefresh;
    await nextTick();

    first.resolve({data: {ui: fieldLayout('Stale title')}});
    await firstRefresh;
    await nextTick();

    expect(editor.uiPayload.value?.values).toEqual({title: 'Latest title'});
  });

  it('refreshes the layout for a reactive control and returns its payload', async () => {
    const {editor} = mount(
      payload({canAutosave: false, ui: fieldLayout('Original title')})
    );
    postSpy.mockResolvedValue({data: {ui: fieldLayout('Server title')}});

    const refreshed = await editor.refreshLayout({}, []);

    expect(postSpy.mock.calls[0]?.[0]).toContain(
      '/elements/update-field-layout'
    );
    expect(refreshed.values).toEqual({title: 'Server title'});
    expect(editor.uiPayload.value?.values).toEqual({title: 'Server title'});
  });

  it('leaves the layout to the renderer when refreshing a nested scope', async () => {
    const {editor} = mount(
      payload({canAutosave: false, ui: fieldLayout('Original title')})
    );
    const nested = {...fieldLayout('Nested title'), scope: ['fields']};
    postSpy.mockResolvedValue({data: {ui: nested}});

    const refreshed = await editor.refreshLayout({}, ['fields']);

    expect(postSpy.mock.calls[0]?.[2]?.headers).toMatchObject({
      'X-Craft-Ui-Scope': JSON.stringify(['fields']),
    });
    expect(refreshed).toEqual(nested);
    expect(editor.uiPayload.value?.values).toEqual({
      title: 'Original title',
    });
  });

  it('rejects a layout refresh that a newer one superseded', async () => {
    const first = deferred<{data: {ui: UiPayload}}>();
    postSpy
      .mockImplementationOnce(() => first.promise)
      .mockResolvedValueOnce({data: {ui: fieldLayout('Latest title')}});
    const {editor} = mount(
      payload({canAutosave: false, ui: fieldLayout('Original title')})
    );

    const stale = editor.refreshLayout({}, []);
    await editor.refreshLayout({}, []);
    first.resolve({data: {ui: fieldLayout('Stale title')}});

    await expect(stale).rejects.toThrow();
    expect(editor.uiPayload.value?.values).toEqual({title: 'Latest title'});
  });

  it('applies refreshes of sibling scopes, whichever answers first', async () => {
    const first = deferred<{data: {ui: UiPayload}}>();
    const a = {...fieldLayout('A'), scope: ['fields', 'a']};
    const b = {...fieldLayout('B'), scope: ['fields', 'b']};
    postSpy
      .mockImplementationOnce(() => first.promise)
      .mockResolvedValueOnce({data: {ui: b}});
    const {editor} = mount(
      payload({canAutosave: false, ui: fieldLayout('Original title')})
    );

    const refreshA = editor.refreshLayout({}, ['fields', 'a']);
    await editor.refreshLayout({}, ['fields', 'b']);
    first.resolve({data: {ui: a}});

    await expect(refreshA).resolves.toEqual(a);
  });

  it('ignores a refresh that predates an authoritative page payload', async () => {
    const refresh = deferred<{data: {ui: UiPayload}}>();
    postSpy.mockImplementationOnce(() => refresh.promise);
    const {editor, page} = mount(
      payload({canAutosave: false, ui: fieldLayout('Original title')})
    );

    const pendingRefresh = editor.refreshUi();
    page.props = payload({
      canAutosave: false,
      ui: fieldLayout('Saved title'),
    });
    await nextTick();

    refresh.resolve({data: {ui: fieldLayout('Stale title')}});
    await pendingRefresh;
    await nextTick();

    expect(editor.uiPayload.value?.values).toEqual({title: 'Saved title'});
  });

  it('leaves the layout to the renderer when a refresh lands during a save', async () => {
    const {editor} = mount(
      payload({canAutosave: false, ui: fieldLayout('Original title')})
    );
    const save = interceptSave();
    editor.save();
    postSpy.mockResolvedValue({data: {ui: fieldLayout('Unsaved title')}});

    const refreshed = await editor.refreshLayout({}, []);
    await nextTick();

    expect(refreshed.values).toEqual({title: 'Unsaved title'});
    expect(editor.uiPayload.value?.values).toEqual({
      title: 'Original title',
    });

    save.restore();
  });

  it('shows the errors the page loaded with until a save supersedes them', async () => {
    const loaded = {
      ...fieldLayout('Untitled'),
      errors: [{path: ['title'], messages: ['Title cannot be blank.']}],
    };
    // A draft is validated for less than a save, so its layout has none.
    postSpy.mockResolvedValue({
      data: {draftId: 7, ui: fieldLayout('Untitled')},
    });
    const {editor, page} = mount(payload({canAutosave: true, ui: loaded}));

    await editor.autosave.save();
    await nextTick();
    expect(editor.uiPayload.value?.errors).toEqual([]);
    expect(editor.fieldErrors.value).toEqual(loaded.errors);

    // A save that hasn't answered, as one the network dropped never does.
    const save = interceptSave();
    editor.save();
    await nextTick();
    expect(editor.fieldErrors.value).toEqual(loaded.errors);

    // One that went through and kept the panel open on what it loaded.
    await save.last().options.onSuccess({props: page.props});
    await nextTick();
    expect(editor.fieldErrors.value).toEqual([]);

    page.props = payload({canAutosave: true, ui: loaded});
    await nextTick();
    expect(editor.fieldErrors.value).toEqual(loaded.errors);

    save.restore();
  });

  it('keeps a failed save’s errors over the page’s once the next save clears them', async () => {
    const loaded = {
      ...fieldLayout('Untitled'),
      errors: [{path: ['title'], messages: ['Title cannot be blank.']}],
    };
    const {editor, page} = mount(payload({canAutosave: false, ui: loaded}));
    const save = interceptSave();

    editor.save();
    // A slideout keeps the payload it loaded when a save fails.
    await save.fail(page, page.props, {title: 'Title is too long.'});
    // The next save starts by clearing them, as `useSettingsSave()` does.
    editor.form.clearErrors();
    await nextTick();

    expect(editor.fieldErrors.value).toEqual([]);

    save.restore();
  });

  it('keeps showing the page’s errors after a draft save, which doesn’t validate them', async () => {
    const loaded = {
      ...fieldLayout('Untitled'),
      errors: [{path: ['title'], messages: ['Title cannot be blank.']}],
    };
    const {editor, page} = mount(payload({canAutosave: false, ui: loaded}));
    const save = interceptSave();

    editor.submitAction({
      label: 'Save draft',
      actionUrl: '/actions/elements/save-draft',
      params: {},
      redirect: null,
    } as any);
    await save.last().options.onSuccess({props: page.props});
    await nextTick();

    expect(editor.fieldErrors.value).toEqual(loaded.errors);

    save.restore();
  });

  it('keeps a failed save’s answer over the page’s errors through a draft save', async () => {
    const loaded = {
      ...fieldLayout('Untitled'),
      errors: [{path: ['title'], messages: ['Title cannot be blank.']}],
    };
    const {editor, page} = mount(payload({canAutosave: false, ui: loaded}));
    const save = interceptSave();

    editor.save();
    await save.fail(page, page.props, {title: 'Title is too long.'});

    editor.submitAction({
      label: 'Save draft',
      actionUrl: '/actions/elements/save-draft',
      params: {},
      redirect: null,
    } as any);
    editor.form.clearErrors();
    await save.last().options.onSuccess({props: page.props});
    await nextTick();

    expect(editor.fieldErrors.value).toEqual([]);

    save.restore();
  });

  it('keeps showing the page’s errors when a save fails without validation errors', async () => {
    const loaded = {
      ...fieldLayout('Untitled'),
      errors: [{path: ['title'], messages: ['Title cannot be blank.']}],
    };
    const {editor} = mount(payload({canAutosave: false, ui: loaded}));
    const save = interceptSave();

    editor.save();
    // As a slideout's save reports a 403 or 500: no validation errors.
    await save.last().options.onError({});
    await nextTick();

    expect(editor.fieldErrors.value).toEqual(loaded.errors);

    save.restore();
  });

  it('keeps the page’s errors on fields a failed draft save didn’t check', async () => {
    const layout = fieldLayout('Untitled');
    const title = layout.nodes[0]!;
    const slug = {
      ...title,
      control: {...title.control!, path: ['slug'], deltaGroup: ['slug']},
    };
    const loaded = {
      ...layout,
      nodes: [...layout.nodes, slug],
      values: {title: 'Untitled', slug: ''},
      errors: [{path: ['slug'], messages: ['Slug cannot be blank.']}],
    };
    const {editor, page} = mount(payload({canAutosave: false, ui: loaded}));
    const save = interceptSave();

    editor.submitAction({
      label: 'Save draft',
      actionUrl: '/actions/elements/save-draft',
      params: {},
      redirect: null,
    } as any);
    await save.fail(page, page.props, {title: 'Title is too long.'});

    expect(editor.fieldErrors.value).toEqual([
      {path: ['title'], messages: ['Title is too long.']},
      {path: ['slug'], messages: ['Slug cannot be blank.']},
    ]);

    save.restore();
  });

  it('adds none of the page’s errors to a failed draft save after a failed live save', async () => {
    const loaded = {
      ...fieldLayout('Untitled'),
      errors: [{path: ['title'], messages: ['Title cannot be blank.']}],
    };
    const {editor, page} = mount(payload({canAutosave: false, ui: loaded}));
    const save = interceptSave();

    editor.save();
    await save.fail(page, page.props, {title: 'Title is too long.'});
    editor.form.clearErrors();

    editor.submitAction({
      label: 'Save draft',
      actionUrl: '/actions/elements/save-draft',
      params: {},
      redirect: null,
    } as any);
    // On a field other than the one the page's error is on.
    await save.fail(page, page.props, {notes: 'Notes are too long.'});

    expect(editor.fieldErrors.value).toEqual([
      {path: ['notes'], messages: ['Notes are too long.']},
    ]);

    save.restore();
  });

  it('reloads the owner when another tab reorders the same draft, but not an unrelated draft', async () => {
    const slideout = slideoutController();
    mount(payload({draftId: 7}), slideout);
    await nextTick();

    for (const data of [
      {canonicalId: 12, draftId: 8},
      {canonicalId: 13, draftId: 7},
    ]) {
      fromOtherTab({event: 'reorderNestedElements', ...data});
    }
    expect(slideout.reload).not.toHaveBeenCalled();

    fromOtherTab({event: 'reorderNestedElements', canonicalId: 12, draftId: 7});
    expect(slideout.reload).toHaveBeenCalledOnce();
    vi.unstubAllGlobals();
  });

  it('defers a matching reorder reload while a slideout has unsaved changes', async () => {
    const slideout = slideoutController();
    const {editor} = mount(
      payload({
        canAutosave: false,
        draftId: 7,
        ui: fieldLayout('Original title'),
      }),
      slideout
    );
    await typeTitle('Unsaved title');

    fromOtherTab({event: 'reorderNestedElements', canonicalId: 12, draftId: 7});
    await nextTick();

    expect(slideout.reload).not.toHaveBeenCalled();
    expect(editor.form.isDirty).toBe(true);
    expect(titleInput().value).toBe('Unsaved title');
    vi.unstubAllGlobals();
  });

  it('defers a matching reorder reload until the latest autosave is acknowledged', async () => {
    const slideout = slideoutController();
    const {editor} = mount(
      payload({
        canAutosave: true,
        draftId: 7,
        ui: fieldLayout('Original title'),
      }),
      slideout
    );

    await typeTitle('First saved title');
    await editor.autosave.save();
    await typeTitle('Pending title');

    fromOtherTab({event: 'reorderNestedElements', canonicalId: 12, draftId: 7});
    await nextTick();

    expect(editor.autosave.status.value).toBe('saved');
    expect(editor.autosave.hasPendingChanges.value).toBe(true);
    expect(slideout.reload).not.toHaveBeenCalled();
    expect(titleInput().value).toBe('Pending title');

    await editor.autosave.save();
    await nextTick();

    expect(editor.autosave.hasPendingChanges.value).toBe(false);
    expect(slideout.reload).toHaveBeenCalledOnce();
    vi.unstubAllGlobals();
  });

  it('stops autosaving while its panel is closing, and saves what changed if it stays open', async () => {
    const slideout = slideoutController();
    postSpy.mockResolvedValue({
      data: {draftId: 7, ui: fieldLayout('Closing title')},
    });
    const {editor} = mount(
      payload({canAutosave: true, draftId: 7, ui: fieldLayout('Original')}),
      slideout
    );

    slideout.instance.closing = true;
    await typeTitle('Closing title');
    await editor.autosave.save();
    expect(postSpy).not.toHaveBeenCalled();

    slideout.instance.closing = false;
    await vi.waitFor(() => expect(postSpy).toHaveBeenCalledOnce());
    expect(postSpy.mock.lastCall![1]).toMatchObject({title: 'Closing title'});
    vi.unstubAllGlobals();
  });

  it('reads the panel’s own props inside a slideout, not the page behind it', () => {
    const {editor} = mount(
      payload({elementId: 99, canonicalId: 99}),
      slideoutController()
    );

    expect(editor.props.elementId).toBe(99);
    expect(editor.props.saveUrl).toBe('/actions/entries/save-entry');
  });

  // Autosaving a canonical element creates a provisional draft, and from that
  // point the screen belongs to the draft. Page props are only replaced by a
  // visit, so what the save returns is read over the top of them.
  it('applies the screen payload an autosave returned, without a visit', async () => {
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        elementId: 44,
        screen: {
          elementId: 44,
          draftId: 7,
          isProvisionalDraft: true,
          canDiscardDraft: true,
          notice: 'Showing your unsaved changes.',
          editorActions: {
            primary: {
              label: 'Save',
              actionUrl: null,
              params: {},
              redirect: null,
              panelId: null,
            },
            menu: [],
            buttons: [],
          },
        },
      },
    });

    const {editor} = mount(payload({canAutosave: true}));

    expect(editor.props.notice).toBeUndefined();

    await editor.autosave.save();
    await nextTick();

    expect(editor.props.notice).toBe('Showing your unsaved changes.');
    expect(editor.props.canDiscardDraft).toBe(true);
    expect(editor.props.isProvisionalDraft).toBe(true);
    expect(editor.props.elementId).toBe(44);
    // Untouched keys still read from the page's own props.
    expect(editor.props.saveUrl).toBe('/actions/entries/save-entry');
  });

  it('keeps the layouts’ nodes when an update leaves them as they were', async () => {
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        ui: fieldLayout('Van Gogh'),
        screen: {sidebarUi: sidebarUi('van-gogh', false)},
      },
    });
    const {editor} = mount(
      payload({
        canAutosave: true,
        ui: fieldLayout('Van Gogh'),
        sidebarUi: sidebarUi('van-gogh', false),
      })
    );
    const layout = editor.uiPayload.value!;
    const sidebar = editor.sidebarPayload.value!;

    // Changes the screen that holds the layout, but not the layout.
    editor.updatePayload({title: 'Renamed'});
    await nextTick();

    expect(editor.uiPayload.value).toBe(layout);

    // A fresh copy of the same layouts.
    await editor.autosave.save();
    await nextTick();

    expect(editor.uiPayload.value!.nodes).toBe(layout.nodes);
    expect(editor.sidebarPayload.value!.nodes).toBe(sidebar.nodes);
  });

  it('keeps the nested UIs an autosave or refresh didn’t change', async () => {
    const heading = (uid: string) => nestedBlockHeading(container!, uid)!;
    const editB = async (value: string) => {
      // The Controls render their inputs on a later tick than the UI.
      await vi.waitFor(() => expect(heading('b')).not.toBeNull());
      heading('b').value = value;
      heading('b').dispatchEvent(new Event('input', {bubbles: true}));
      await nextTick();
      await editor.autosave.save();
      await nextTick();
    };
    const {editor} = mount(
      payload({canAutosave: true, ui: nestedBlocksPayload({a: 'A', b: 'B'})})
    );

    // The save creating the draft gets every nested UI.
    postSpy.mockResolvedValueOnce({
      data: {draftId: 7, ui: nestedBlocksPayload({a: 'A', b: 'B2'})},
    });
    await editB('B2');
    postSpy.mockResolvedValueOnce({
      data: {draftId: 7, ui: nestedBlocksPayload({a: 'A', b: 'B3'}, ['a'])},
    });
    await editB('B3');
    postSpy.mockResolvedValueOnce({
      data: {draftId: 7, ui: nestedBlocksPayload({a: 'A', b: 'B4'}, ['a'])},
    });
    await editB('B4');

    expect(
      postSpy.mock.calls.map((call) => call[2]?.headers?.['X-Craft-Ui-Reuse'])
    ).toEqual([undefined, '1', '1']);
    // Block a's heading is what the draft holds, so it isn't posted again.
    expect(
      Object.keys(postSpy.mock.calls[2]?.[1]?.fields?.blocks?.entries ?? {})
    ).toEqual(['b']);

    // The draft already holds every value, so the refresh posts none.
    postSpy.mockResolvedValueOnce({
      data: {ui: nestedBlocksPayload({a: 'A', b: 'B4'}, ['a', 'b'])},
    });
    await editor.refreshLayout({});
    await nextTick();

    expect(postSpy.mock.calls[3]?.[1]?.fields).toBeUndefined();
    expect(postSpy.mock.calls[3]?.[2]?.headers?.['X-Craft-Ui-Reuse']).toBe('1');
    expect([heading('a').value, heading('b').value]).toEqual(['A', 'B4']);
    expect(reusedScopes(editor.uiPayload.value!.nodes)).toEqual([]);

    // A nested element saved from its own editor can change a block's cards
    // without changing its values.
    postSpy.mockResolvedValueOnce({
      data: {ui: nestedBlocksPayload({a: 'A', b: 'B4'})},
    });
    await editor.nestedOwnerEditor.refresh!();

    expect(postSpy.mock.calls[4]?.[2]?.headers?.['X-Craft-Ui-Reuse']).toBe(
      undefined
    );
  });

  it('asks an autosave for every nested UI while one is still a placeholder', async () => {
    const editB = async (value: string) => {
      await vi.waitFor(() =>
        expect(nestedBlockHeading(container!, 'b')).not.toBeNull()
      );
      const heading = nestedBlockHeading(container!, 'b')!;
      heading.value = value;
      heading.dispatchEvent(new Event('input', {bubbles: true}));
      await nextTick();
      await editor.autosave.save();
      await nextTick();
    };
    const {editor} = mount(
      payload({
        canAutosave: true,
        ui: nestedBlocksPayload({a: 'A', b: 'B'}, ['a']),
      })
    );

    postSpy.mockResolvedValue({
      data: {draftId: 7, ui: nestedBlocksPayload({a: 'A', b: 'B2'}, ['a'])},
    });
    await editB('B2');
    await editB('B3');

    const saves = postSpy.mock.calls.filter(
      ([url]) => !String(url).includes('update-field-layout')
    );
    expect(saves).toHaveLength(2);
    expect(saves[1]?.[2]?.headers?.['X-Craft-Ui-Reuse']).toBeUndefined();
  });

  it('saves a block edited back to a value a refresh rendered but an autosave left out', async () => {
    const heading = (uid: string) => nestedBlockHeading(container!, uid)!;
    const type = async (uid: string, value: string) => {
      await vi.waitFor(() => expect(heading(uid)).not.toBeNull());
      heading(uid).value = value;
      heading(uid).dispatchEvent(new Event('input', {bubbles: true}));
      await nextTick();
    };
    const {editor} = mount(
      payload({canAutosave: true, ui: nestedBlocksPayload({a: 'A', b: 'B'})})
    );

    // A refresh renders block a's unsaved value, which is then undone.
    await type('a', 'A2');
    postSpy.mockResolvedValueOnce({
      data: {ui: nestedBlocksPayload({a: 'A2', b: 'B'})},
    });
    await editor.refreshLayout({});
    await type('a', 'A');

    await type('b', 'B2');
    postSpy.mockResolvedValueOnce({
      data: {draftId: 7, ui: nestedBlocksPayload({a: 'A', b: 'B2'}, ['a'])},
    });
    await editor.autosave.save();
    await nextTick();

    await type('a', 'A2');
    postSpy.mockResolvedValueOnce({
      data: {draftId: 7, ui: nestedBlocksPayload({a: 'A2', b: 'B2'}, ['b'])},
    });
    await editor.autosave.save();

    expect(
      Object.keys(postSpy.mock.lastCall?.[1]?.fields?.blocks?.entries ?? {})
    ).toEqual(['a']);
  });

  it('keeps a block as its own refresh last rendered it when an autosave leaves it out', async () => {
    const heading = (uid: string) => nestedBlockHeading(container!, uid)!;
    const label = () =>
      heading('a').closest('craft-field')?.querySelector('[slot="label"]')
        ?.textContent;
    const type = async (uid: string, value: string) => {
      await vi.waitFor(() => expect(heading(uid)).not.toBeNull());
      heading(uid).value = value;
      heading(uid).dispatchEvent(new Event('input', {bubbles: true}));
      await nextTick();
      editor.autosave.cancel();
    };
    // Block a's heading is labeled after its value, and re-renders its block
    // as soon as it changes.
    const layout = (
      headings: Record<string, string>,
      reused: string[] = []
    ) => {
      const ui = {...nestedBlocksPayload(headings, reused), refreshable: true};
      const a = ui.nodes[0]!.control!.uis![0]!;

      if (!a.reused) {
        const field = a.nodes[0]!;
        field.props.label = `Heading ${headings.a}`;
        field.control!.props.inputType = 'search';
        Object.assign(field.control!, {reactive: true});
      }

      return ui;
    };
    const blockA = (headings: Record<string, string>) => {
      const ui = layout(headings);
      const a = ui.nodes[0]!.control!.uis![0]!;

      return {...ui, scope: a.scope, nodes: a.nodes};
    };
    const {editor} = mount(
      payload({canAutosave: true, draftId: 7, ui: layout({a: 'A', b: 'B'})})
    );

    postSpy.mockResolvedValueOnce({data: {ui: blockA({a: 'A2', b: 'B'})}});
    await type('a', 'A2');
    await vi.waitFor(() => expect(label()).toBe('Heading A2'));

    // A refresh of the whole layout renders the unsaved heading as well.
    postSpy.mockResolvedValueOnce({data: {ui: layout({a: 'A2', b: 'B'})}});
    await editor.refreshLayout({});

    postSpy.mockResolvedValueOnce({data: {ui: blockA({a: 'A', b: 'B'})}});
    await type('a', 'A');
    await vi.waitFor(() => expect(label()).toBe('Heading A'));

    await type('b', 'B2');
    postSpy.mockResolvedValueOnce({
      data: {draftId: 7, ui: layout({a: 'A', b: 'B2'}, ['a'])},
    });
    await editor.autosave.save();
    await nextTick();

    expect(label()).toBe('Heading A');
  });

  it('fetches the nested UIs a save reuses again while they were being fetched', async () => {
    const heading = (uid: string) => nestedBlockHeading(container!, uid);
    // The field as it is once it has become read-only.
    const readOnly = (reused: string[] = []) => {
      const ui = {
        ...nestedBlocksPayload({a: 'A', b: 'B2'}, reused),
        refreshable: true,
      };
      visitControls(ui.nodes, (control) =>
        Object.assign(control, {mode: 'readOnly'})
      );

      return ui;
    };
    const {editor} = mount(
      payload({
        canAutosave: true,
        draftId: 7,
        ui: {...nestedBlocksPayload({a: 'A', b: 'B'}), refreshable: true},
      })
    );
    await vi.waitFor(() => expect(heading('b')).not.toBeNull());

    const save = deferred<{data: object}>();
    postSpy.mockImplementationOnce(() => save.promise);
    heading('b')!.value = 'B2';
    heading('b')!.dispatchEvent(new Event('input', {bubbles: true}));
    await nextTick();
    const saving = editor.autosave.save();

    // A refresh answers first. The blocks it reuses are shown as editable, so
    // the renderer asks for them, and the save answers before the server does.
    const fetching = deferred<{data: object}>();
    postSpy
      .mockResolvedValueOnce({data: {ui: readOnly(['a', 'b'])}})
      .mockImplementation(() => fetching.promise);
    await editor.refreshLayout({}).catch(() => {});
    save.resolve({data: {draftId: 7, ui: readOnly(['a', 'b'])}});
    await saving;
    postSpy.mockResolvedValue({data: {ui: readOnly()}});
    fetching.resolve({data: {ui: readOnly()}});

    // A read-only input has no name to find it by.
    const input = (uid: string) =>
      container!.querySelector<HTMLInputElement>(
        `#ui-fields-blocks-entries-${uid}-fields-heading input`
      );
    await vi.waitFor(() => expect(input('a')?.readOnly).toBe(true));
    expect(input('b')?.readOnly).toBe(true);
  });

  it('applies a block’s own refresh when a save that left the block out answers first', async () => {
    const heading = (uid: string) => nestedBlockHeading(container!, uid)!;
    const label = () =>
      heading('a').closest('craft-field')?.querySelector('[slot="label"]')
        ?.textContent;
    const type = async (uid: string, value: string) => {
      await vi.waitFor(() => expect(heading(uid)).not.toBeNull());
      heading(uid).value = value;
      heading(uid).dispatchEvent(new Event('input', {bubbles: true}));
      await nextTick();
    };
    // Block a's heading is labeled after its value, and re-renders its block
    // as soon as it changes.
    const layout = (
      headings: Record<string, string>,
      reused: string[] = []
    ) => {
      const ui = {...nestedBlocksPayload(headings, reused), refreshable: true};
      const a = ui.nodes[0]!.control!.uis![0]!;

      if (!a.reused) {
        const field = a.nodes[0]!;
        field.props.label = `Heading ${headings.a}`;
        field.control!.props.inputType = 'search';
        Object.assign(field.control!, {reactive: true});
      }

      return ui;
    };
    const blockA = (value: string) => {
      const ui = layout({a: value, b: 'B2'});
      const a = ui.nodes[0]!.control!.uis![0]!;

      return {...ui, scope: a.scope, nodes: a.nodes};
    };
    const save = deferred<{data: object}>();
    const refresh = deferred<{data: object}>();
    const saved = {
      data: {draftId: 7, ui: layout({a: 'A', b: 'B2'}, ['a'])},
    };
    let saves = 0;
    let refreshes = 0;
    postSpy.mockImplementation(async (url: string) => {
      if (url.includes('update-field-layout')) {
        return ++refreshes === 1 ? {data: {ui: blockA('A2')}} : refresh.promise;
      }

      return ++saves === 1 ? save.promise : saved;
    });
    const {editor} = mount(
      payload({canAutosave: true, draftId: 7, ui: layout({a: 'A', b: 'B'})})
    );

    await type('b', 'B2');
    const saving = editor.autosave.save();

    await type('a', 'A2');
    await vi.waitFor(() => expect(label()).toBe('Heading A2'));

    await type('a', 'A');
    save.resolve(saved);
    await saving;
    refresh.resolve({data: {ui: blockA('A')}});

    await vi.waitFor(() => expect(label()).toBe('Heading A'));
  });

  it('drops the autosaved screen once a visit brings a newer payload', async () => {
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        screen: {notice: 'Showing your unsaved changes.', draftId: 7},
      },
    });

    const {editor, page} = mount(payload({canAutosave: true}));

    await editor.autosave.save();
    await nextTick();

    expect(editor.props.notice).toBe('Showing your unsaved changes.');

    // Discarding the draft reloads the screen; the server's view of it wins.
    page.props = payload({canAutosave: true, notice: null});
    await nextTick();

    expect(editor.props.notice).toBeNull();
    expect(editor.autosave.screen.value).toBeNull();
  });

  /**
   * The reload that follows a discard is a round trip, and the overlay would go
   * on shadowing the page props until it lands — leaving the notice describing
   * a draft the user just deleted.
   */
  it('drops the autosaved screen as soon as the draft is discarded', async () => {
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        screen: {
          draftId: 7,
          isProvisionalDraft: true,
          canDiscardDraft: true,
          notice: 'Showing your unsaved changes.',
        },
      },
    });

    const {editor} = mount(payload({canAutosave: true}));

    await editor.autosave.save();
    await nextTick();
    expect(editor.props.notice).toBe('Showing your unsaved changes.');

    const reload = vi.spyOn(router, 'reload').mockImplementation(() => {});

    // Resolves the delete, but nothing replaces the page props — the reload it
    // triggers is still in flight.
    postSpy.mockResolvedValue({data: {}});
    await editor.discardDraft();
    await nextTick();

    expect(editor.props.notice).toBeUndefined();
    expect(editor.props.canDiscardDraft).toBeUndefined();
    expect(editor.autosave.screen.value).toBeNull();
    // The draft it named is gone, so the next save must not target it.
    expect(editor.autosave.draftId.value).toBeNull();
    expect(reload).toHaveBeenCalled();

    reload.mockRestore();
  });

  /**
   * The banner going away isn't the whole of a discard: the values the user
   * threw away live in the renderer, which a reload deliberately merges *under*
   * rather than over — so without an explicit reset they survive it, the form
   * stays dirty, and the next autosave builds the draft again.
   */
  it('reverts the fields and leaves the form clean when the draft is discarded', async () => {
    vi.useFakeTimers();

    const {editor, page} = mount(
      payload({canAutosave: true, ui: fieldLayout('Canonical title')})
    );

    await typeTitle('Edited title');
    expect(editor.form.isDirty).toBe(true);

    // The autosave the edit armed creates the provisional draft, and answers
    // with the screen — and the field layout — as the draft's.
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        ui: fieldLayout('Edited title'),
        screen: {
          draftId: 7,
          isProvisionalDraft: true,
          canDiscardDraft: true,
          notice: 'Showing your unsaved changes.',
        },
      },
    });
    await vi.advanceTimersByTimeAsync(2000);
    await nextTick();

    expect(postSpy).toHaveBeenCalledTimes(1);
    expect(editor.props.notice).toBe('Showing your unsaved changes.');
    expect(titleInput().value).toBe('Edited title');

    postSpy.mockResolvedValue({data: {}});
    const reload = vi
      .spyOn(router, 'reload')
      .mockImplementation((options: any) => {
        // What the visit does: a fresh canonical payload, then the callbacks.
        page.props = payload({
          canAutosave: true,
          ui: fieldLayout('Canonical title'),
        });
        void nextTick().then(() => options?.onFinish?.());
      });

    await editor.discardDraft();
    await nextTick();

    expect(reload).toHaveBeenCalled();
    expect(titleInput().value).toBe('Canonical title');
    expect(editor.values.value).toEqual({title: 'Canonical title'});
    expect(editor.form.data()).toEqual({});
    expect(editor.form.isDirty).toBe(false);
    expect(editor.props.notice).toBeUndefined();

    // …and nothing left armed to build the draft straight back.
    await vi.advanceTimersByTimeAsync(5000);
    expect(postSpy).toHaveBeenCalledTimes(2);

    reload.mockRestore();
    vi.useRealTimers();
  });

  /**
   * A panel reloads itself rather than visiting: the store swaps the panel's
   * props, so nothing about the Inertia page changes. (The store also drops the
   * screen for a spinner while it loads, which remounts the editor on top of
   * this — but the revert is what puts the fields back the moment the draft is
   * deleted, rather than a round trip later.)
   */
  it('reverts the fields when the draft is discarded inside a slideout', async () => {
    vi.useFakeTimers();

    const slideout = slideoutController();
    let page!: {props: Record<string, unknown>};
    const mounted = mount(
      payload({canAutosave: true, ui: fieldLayout('Canonical title')}),
      slideout
    );
    const editor = mounted.editor;
    page = mounted.page;

    slideout.reload.mockImplementation(async () => {
      page.props = payload({
        canAutosave: true,
        ui: fieldLayout('Canonical title'),
      });
      await nextTick();
    });

    await typeTitle('Edited title');

    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        ui: fieldLayout('Edited title'),
        screen: {draftId: 7, notice: 'Showing your unsaved changes.'},
      },
    });
    await vi.advanceTimersByTimeAsync(2000);
    await nextTick();

    expect(titleInput().value).toBe('Edited title');
    slideout.saved.mockClear();

    postSpy.mockResolvedValue({data: {}});
    await editor.discardDraft();
    await nextTick();

    // The opener refreshes what it shows of the draft, like its “Edited” badge.
    expect(slideout.saved).toHaveBeenCalledWith({draft: true, data: {}});
    // The panel reloads itself: an Inertia visit would reload the page behind.
    expect(slideout.reload).toHaveBeenCalled();
    expect(titleInput().value).toBe('Canonical title');
    expect(editor.form.isDirty).toBe(false);

    await vi.advanceTimersByTimeAsync(5000);
    expect(postSpy).toHaveBeenCalledTimes(2);

    vi.useRealTimers();
  });

  /**
   * A screen that *loaded* as a provisional draft has nothing canonical to
   * revert to until the reload lands, so the revert has to run again then.
   */
  it('takes the canonical values from the reload a discard triggers', async () => {
    vi.useFakeTimers();

    const {editor, page} = mount(
      payload({
        canAutosave: true,
        draftId: 7,
        isProvisionalDraft: true,
        ui: fieldLayout('Draft title'),
      })
    );

    await typeTitle('Edited title');

    let finish: (() => void) | undefined;
    const reload = vi
      .spyOn(router, 'reload')
      .mockImplementation((options: any) => {
        finish = () => {
          page.props = payload({
            canAutosave: true,
            ui: fieldLayout('Canonical title'),
          });
          void nextTick().then(() => options?.onFinish?.());
        };
      });

    postSpy.mockResolvedValue({data: {}});
    await editor.discardDraft();
    await nextTick();

    // The first revert can only reach the payload the screen loaded with.
    expect(titleInput().value).toBe('Draft title');

    finish!();
    await vi.advanceTimersByTimeAsync(0);
    await nextTick();

    expect(titleInput().value).toBe('Canonical title');
    expect(editor.form.isDirty).toBe(false);

    await vi.advanceTimersByTimeAsync(5000);
    // The discard's own request, and nothing after it.
    expect(postSpy).toHaveBeenCalledTimes(1);

    reload.mockRestore();
    vi.useRealTimers();
  });

  /**
   * A save is an Inertia visit, so it goes out through `router.post()`. This
   * stands in for the whole round trip: the request is captured for the test to
   * assert on, and `land()` replays what Inertia does with the response — swap
   * the page props, then run the visit's callbacks.
   */
  function interceptSave() {
    const post = vi
      .spyOn(router, 'post')
      .mockImplementation((_url, _data, options?: any) => {
        // Inertia raises the form's `processing` flag for the length of the
        // visit, and the composable reads it.
        options?.onStart?.({});

        return undefined as any;
      });

    return {
      restore: () => post.mockRestore(),
      /** The request the last save sent. */
      last() {
        const [url, data, options] = post.mock.calls.at(-1) as [
          string,
          Record<string, any>,
          Record<string, any>,
        ];

        return {url, data, options};
      },
      calls: () => post.mock.calls.length,
      /**
       * The response landing, in Inertia's order: the page props are swapped —
       * which re-seeds the renderers, and they reconcile before any callback
       * runs — then the visit's own callbacks, and `processing` drops last.
       */
      async land(page: {props: Record<string, unknown>}, props: any) {
        const {options} = this.last();
        page.props = props;
        await nextTick();
        await options.onSuccess({props});
        options.onFinish?.({});
        await nextTick();
      },
      /**
       * A response that failed validation, landing in Inertia's order: the
       * errors are set straight after the page, before Vue flushes.
       */
      async fail(
        page: {props: Record<string, unknown>},
        props: any,
        errors: Record<string, string>
      ) {
        const {options} = this.last();
        page.props = props;
        await options.onError(errors);
        await nextTick();
        options.onFinish?.({});
        await nextTick();
      },
    };
  }

  /**
   * A provisional draft with a Title cleared and autosaved, then a Save the
   * server rejects. It writes the draft anyway, moving its `dateUpdated`.
   */
  async function failSaveOfAutosavedDraft() {
    vi.useFakeTimers();
    postSpy.mockImplementation(async (url: string) =>
      url.includes('recent-activity')
        ? {
            data: {
              activity: [],
              updatedTimestamp: 3,
              canonicalUpdatedTimestamp: 1,
            },
          }
        : {
            data: {
              draftId: 9,
              timestamp: 'at 5:13 AM',
              updatedTimestamp: 2,
              canonicalUpdatedTimestamp: 1,
            },
          }
    );
    const screen = payload({
      activityUrl: '/actions/elements/recent-activity',
      canAutosave: true,
      draftId: 9,
      isProvisionalDraft: true,
      updatedTimestamps: {element: 2, canonical: 1},
      ui: fieldLayout('Title'),
    });
    const mounted = mount(screen);

    await typeTitle('');
    await vi.advanceTimersByTimeAsync(2000);
    await nextTick();
    expect(mounted.editor.autosave.status.value).toBe('saved');

    const save = interceptSave();
    mounted.editor.save();
    await save.fail(
      mounted.page,
      {...screen, updatedTimestamps: {element: 3, canonical: 1}},
      {title: 'Title cannot be blank.'}
    );
    save.restore();
    vi.useRealTimers();

    return mounted;
  }

  it('reports neither its own write nor the last autosave once a save fails', async () => {
    const {editor} = await failSaveOfAutosavedDraft();

    await editor.activity.poll();

    expect(editor.form.errors).toEqual({title: 'Title cannot be blank.'});
    expect(editor.activity.isStale.value).toBe(false);
    expect(editor.autosave.status.value).toBe('idle');
  });

  it('clears a failed save’s errors when the draft is discarded', async () => {
    const {editor, page} = await failSaveOfAutosavedDraft();
    const reload = vi
      .spyOn(router, 'reload')
      .mockImplementation((options?: any) => {
        page.props = payload({ui: fieldLayout('Title')});
        options?.onFinish?.();
      });

    await editor.discardDraft();

    expect(editor.form.hasErrors).toBe(false);
    expect(editor.autosave.status.value).toBe('idle');
    reload.mockRestore();
  });

  it('saves without error when the response redirects to another screen', async () => {
    const {editor, page} = mount(
      payload({activityUrl: '/actions/elements/recent-activity'})
    );
    const save = interceptSave();

    editor.save();

    // Save redirects to the entries index, whose props carry no edit payload.
    await expect(
      save.land(page, {title: 'Entries', elementType: 'craft\\elements\\Entry'})
    ).resolves.toBeUndefined();
    save.restore();
  });

  it('saves a newer mutation before attaching after an earlier autosave', async () => {
    vi.useFakeTimers();
    postSpy.mockResolvedValue({data: {draftId: 9}});

    const {editor, page} = mount(
      payload({
        canAutosave: true,
        draftId: 9,
        ui: fieldLayout('Original title'),
      })
    );

    await typeTitle('Autosaved title');
    await vi.advanceTimersByTimeAsync(2000);
    await nextTick();

    expect(postSpy).toHaveBeenCalledTimes(1);
    expect(editor.autosave.hasPendingChanges.value).toBe(false);

    await typeTitle('Latest title');

    const save = interceptSave();
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});

    editor.addToRelease({
      id: 4,
      name: 'Launch',
      status: 'draft',
      targetDate: null,
    });

    expect(save.last().url).toBe('/actions/elements/save-draft');
    expect(save.last().data).toMatchObject({
      draftId: 9,
      title: 'Latest title',
    });
    expect(visit).not.toHaveBeenCalled();

    await save.land(
      page,
      payload({
        canAutosave: true,
        draftId: 9,
        ui: fieldLayout('Latest title'),
      })
    );

    expect(visit).toHaveBeenCalledWith(
      expect.objectContaining({
        url: '/admin/releases/4/drafts',
        method: 'post',
      }),
      expect.objectContaining({data: {draftId: 9, siteId: 1}})
    );

    visit.mockRestore();
    save.restore();
    vi.useRealTimers();
  });

  it('attaches a draft from a slideout without navigating the page behind it', async () => {
    const slideout = slideoutController();
    const {editor} = mount(
      payload({
        draftId: 9,
        ui: fieldLayout('Approved title'),
        workflow: {
          current: {
            status: 'approved',
          } as CraftCms.Cms.Workflow.Data.WorkflowReviewData,
          draftReviews: [],
        },
      }),
      slideout
    );
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
    onTestFinished(() => visit.mockRestore());
    postSpy.mockResolvedValueOnce({
      data: {
        message: 'Draft added to “Launch”.',
        redirect: '/admin/content/entries/news/12?draftId=9',
      },
    });

    editor.addToRelease({
      id: 4,
      name: 'Launch',
      status: 'draft',
      targetDate: null,
    });

    await vi.waitFor(() => expect(slideout.reload).toHaveBeenCalledOnce());
    expect(visit).not.toHaveBeenCalled();
    expect(postSpy).toHaveBeenCalledWith('/admin/releases/4/drafts', {
      draftId: 9,
      siteId: 1,
    });
    expect((slideout.instance as {href?: string}).href).toBe(
      '/admin/content/entries/news/12?draftId=9'
    );
  });

  it('attaches a truly clean approved draft without saving it again', () => {
    const {editor} = mount(
      payload({
        draftId: 9,
        ui: fieldLayout('Approved title'),
        workflow: {
          current: {
            status: 'approved',
          } as CraftCms.Cms.Workflow.Data.WorkflowReviewData,
          draftReviews: [],
        },
      })
    );
    const save = interceptSave();
    const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});

    editor.addToRelease({
      id: 4,
      name: 'Launch',
      status: 'draft',
      targetDate: null,
    });

    expect(save.calls()).toBe(0);
    expect(visit).toHaveBeenCalledWith(
      expect.objectContaining({
        url: '/admin/releases/4/drafts',
        method: 'post',
      }),
      expect.objectContaining({data: {draftId: 9, siteId: 1}})
    );

    visit.mockRestore();
    save.restore();
  });

  it.each([
    {draftId: 9, savedDraftId: 9, params: {draftId: 9}},
    {draftId: null, savedDraftId: 10, params: {dropProvisional: 1}},
  ])(
    'persists an unsaved draft before attaching it (draft: $draftId)',
    async ({draftId, savedDraftId, params}) => {
      const {editor, page} = mount(
        payload({
          draftId,
          draftIsSaved: false,
          ui: fieldLayout('New draft'),
        })
      );
      const save = interceptSave();
      const visit = vi.spyOn(router, 'visit').mockImplementation(() => {});
      onTestFinished(() => {
        visit.mockRestore();
        save.restore();
      });

      editor.addToRelease({
        id: 4,
        name: 'Launch',
        status: 'draft',
        targetDate: null,
      });

      expect(save.last().url).toBe('/actions/elements/save-draft');
      expect(save.last().data).toMatchObject(params);
      expect(visit).not.toHaveBeenCalled();

      await save.land(
        page,
        payload({
          draftId: savedDraftId,
          draftIsSaved: true,
          ui: fieldLayout('New draft'),
        })
      );

      expect(visit).toHaveBeenCalledWith(
        expect.objectContaining({
          url: '/admin/releases/4/drafts',
          method: 'post',
        }),
        expect.objectContaining({data: {draftId: savedDraftId, siteId: 1}})
      );
    }
  );

  /**
   * Applying the provisional draft consumes it, so the screen is a plain
   * canonical element again. The notice, the Discard changes button and the
   * draft the next save would target all belong to the draft that just went
   * away — and nothing arrives to say so except the response itself.
   */
  it('drops the provisional draft state once a save applies it', async () => {
    vi.useFakeTimers();

    const {editor, page} = mount(
      payload({canAutosave: true, ui: fieldLayout('Canonical title')})
    );

    await typeTitle('Edited title');

    // The autosave the edit armed creates the provisional draft, and answers
    // with both halves of the screen — which is what a save then has to clear.
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        ui: fieldLayout('Edited title'),
        screen: {
          draftId: 7,
          isProvisionalDraft: true,
          canDiscardDraft: true,
          notice: 'Showing your unsaved changes.',
        },
      },
    });
    await vi.advanceTimersByTimeAsync(2000);
    await nextTick();

    expect(editor.props.notice).toBe('Showing your unsaved changes.');

    const save = interceptSave();

    editor.save();

    // The draft holds the newer values, so the Save button applies it.
    expect(save.last().url).toBe('/actions/elements/apply-draft');
    expect(save.last().data).toMatchObject({draftId: 7, provisional: 1});

    // The server answers with the canonical element: no draft, no notice.
    await save.land(
      page,
      payload({canAutosave: true, ui: fieldLayout('Edited title')})
    );

    expect(editor.props.notice).toBeUndefined();
    expect(editor.props.canDiscardDraft).toBeUndefined();
    expect(editor.autosave.screen.value).toBeNull();
    // The draft it named has been applied and deleted; a save that still
    // pointed at it would post to a draft that no longer exists.
    expect(editor.autosave.draftId.value).toBeNull();

    // Re-seeding the renderers from the response emits mutations of its own,
    // and autosaving for those would build the draft — and the notice — straight
    // back a second and a half later.
    await vi.advanceTimersByTimeAsync(5000);
    expect(postSpy).toHaveBeenCalledTimes(1);
    expect(editor.props.notice).toBeUndefined();

    // …so the next save is an ordinary save of the canonical element.
    editor.save();

    expect(save.last().url).toBe('/actions/entries/save-entry');
    expect(save.last().data).not.toHaveProperty('draftId');
    expect(save.last().data).not.toHaveProperty('provisional');

    save.restore();
    vi.useRealTimers();
  });

  it('waits for a draft write already on its way, and applies the draft it creates', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });

    const {editor} = mount(
      payload({canAutosave: true, ui: fieldLayout('Canonical title')})
    );
    const response = deferred<{data: Record<string, unknown>}>();
    let requestSignal: AbortSignal | undefined;
    postSpy.mockImplementationOnce(
      (_url: string, _data: unknown, {signal}: {signal: AbortSignal}) => {
        requestSignal = signal;

        return response.promise;
      }
    );

    await typeTitle('First edit');
    await vi.advanceTimersByTimeAsync(2000);
    expect(postSpy).toHaveBeenCalledTimes(1);
    await typeTitle('Second edit');

    const save = interceptSave();
    onTestFinished(() => save.restore());
    editor.save();

    expect(save.calls()).toBe(0);
    expect(requestSignal?.aborted).toBe(false);

    response.resolve({data: {draftId: 7}});
    await vi.advanceTimersByTimeAsync(0);

    expect(save.calls()).toBe(1);
    expect(save.last().url).toBe('/actions/elements/apply-draft');
    expect(save.last().data).toMatchObject({draftId: 7, provisional: 1});
    expect(JSON.stringify(save.last().data)).toContain('Second edit');
    // The edit made while the draft write was out goes with the submission,
    // not with a draft write of its own.
    await vi.advanceTimersByTimeAsync(5000);
    expect(postSpy).toHaveBeenCalledTimes(1);
  });

  /**
   * Saving before the debounce has run leaves a save armed against the draft
   * the submission is about to consume. It describes values this save is
   * writing anyway, so it's called off rather than allowed to rebuild the draft
   * once the visit releases the form.
   */
  it('calls off the autosave the last keystroke armed', async () => {
    vi.useFakeTimers();

    const {editor, page} = mount(
      payload({canAutosave: true, ui: fieldLayout('Canonical title')})
    );

    await typeTitle('Edited title');

    // Straight to Save, well inside the debounce.
    const save = interceptSave();

    editor.save();

    // No draft yet, so this is an ordinary save of the canonical element.
    expect(save.last().url).toBe('/actions/entries/save-entry');

    await save.land(
      page,
      payload({canAutosave: true, ui: fieldLayout('Edited title')})
    );
    await vi.advanceTimersByTimeAsync(5000);

    expect(postSpy).not.toHaveBeenCalled();
    expect(editor.props.notice).toBeUndefined();

    save.restore();
    vi.useRealTimers();
  });

  it('holds a save, and the action it was for, until beforeSave settles the edits still on the autosave debounce', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });

    // The way the Compare screen waits for its other side to settle its edits.
    let allow!: (proceed: boolean) => void;
    const {editor} = mount(
      payload({canAutosave: true, ui: fieldLayout('Canonical title')}),
      null,
      {
        beforeSave: () =>
          new Promise<boolean>((resolve) => {
            allow = resolve;
          }),
      }
    );
    const save = interceptSave();
    onTestFinished(save.restore);

    await typeTitle('Edited title');
    editor.submitAction({
      label: 'Save and add another',
      actionUrl: '/actions/entries/save-and-add-another',
      params: {addAnother: 1},
      redirect: null,
    });
    await nextTick();

    expect(save.calls()).toBe(0);
    expect(await editor.settleChanges()).toBe(true);
    expect(postSpy).toHaveBeenCalledOnce();
    expect(postSpy.mock.calls[0]![1]).toMatchObject({title: 'Edited title'});

    allow(true);
    await vi.advanceTimersByTimeAsync(0);

    expect(save.calls()).toBe(1);
    expect(save.last().url).toBe('/actions/entries/save-and-add-another');
    expect(save.last().data).toMatchObject({addAnother: 1});
  });

  it('submits once when saved again while beforeSave still waits', async () => {
    let allow!: (proceed: boolean) => void;
    const beforeSave = vi.fn(
      () =>
        new Promise<boolean>((resolve) => {
          allow = resolve;
        })
    );
    const {editor} = mount(payload({}), null, {beforeSave});
    const save = interceptSave();
    onTestFinished(save.restore);

    editor.save();
    editor.save();
    allow(true);
    await flushPromises();

    expect(beforeSave).toHaveBeenCalledOnce();
    expect(save.calls()).toBe(1);
  });

  it('drops a save still waiting on beforeSave once the editor is removed', async () => {
    let allow!: (proceed: boolean) => void;
    const {editor} = mount(payload({}), null, {
      beforeSave: () =>
        new Promise<boolean>((resolve) => {
          allow = resolve;
        }),
    });
    const save = interceptSave();
    onTestFinished(save.restore);

    editor.save();
    app!.unmount();
    app = undefined;
    allow(true);
    await flushPromises();

    expect(save.calls()).toBe(0);
  });

  it('doesn’t report its edits settled while one made during their autosave is still pending', async () => {
    vi.useFakeTimers();
    onTestFinished(() => {
      vi.useRealTimers();
    });

    let respond!: () => void;
    postSpy.mockImplementationOnce(
      () =>
        new Promise((resolve) => {
          respond = () => resolve({data: {draftId: 7}});
        })
    );
    const {editor} = mount(
      payload({canAutosave: true, ui: fieldLayout('Canonical title')})
    );

    await typeTitle('Edited title');
    const settled = editor.settleChanges();
    await typeTitle('Edited title again');
    respond();

    expect(await settled).toBe(false);
  });

  it('doesn’t report its edits settled while its own save is still submitting', async () => {
    const {editor} = mount(payload({}));
    const save = interceptSave();
    onTestFinished(save.restore);

    // Another submission now would cancel this one before its result lands.
    editor.save();

    expect(await editor.settleChanges()).toBe(false);
  });

  it('starts a workflow draft when Save beats the autosave debounce', async () => {
    vi.useFakeTimers();

    const {editor} = mount(
      payload({
        canAutosave: true,
        ui: fieldLayout('Canonical title'),
        workflow: {
          current: null,
          draftReviews: [],
        },
        editorActions: {
          primary: {
            label: 'Save',
            actionUrl: '/actions/elements/save-draft',
            params: {
              elementType: 'craft\\elements\\Entry',
              elementId: 12,
              siteId: 1,
              dropProvisional: 1,
              workflowSave: 1,
            },
            redirect: null,
            panelId: null,
          },
          menu: [],
          buttons: [],
        },
      })
    );

    await typeTitle('Edited title');

    const save = interceptSave();
    editor.save();

    expect(save.last().url).toBe('/actions/elements/save-draft');
    expect(save.last().data).toMatchObject({
      elementType: 'craft\\elements\\Entry',
      elementId: 12,
      siteId: 1,
      dropProvisional: 1,
      workflowSave: 1,
    });
    expect(save.last().data).not.toHaveProperty('draftId');

    await vi.advanceTimersByTimeAsync(5000);
    expect(postSpy).not.toHaveBeenCalled();

    save.restore();
    vi.useRealTimers();
  });

  it('saves a workflow draft with Cmd+S when the primary button opens its review tab', () => {
    mount(
      payload({
        draftId: 9,
        editorActions: {
          primary: {
            label: 'Request review',
            actionUrl: '/actions/elements/save-draft',
            params: {
              elementType: 'craft\\elements\\Entry',
              elementId: 12,
              siteId: 1,
              dropProvisional: 1,
              workflowSave: 1,
            },
            redirect: null,
            panelId: 'workflow',
          },
          menu: [],
          buttons: [],
        },
      })
    );
    const save = interceptSave();

    document.dispatchEvent(
      new KeyboardEvent('keydown', {key: 's', ctrlKey: true})
    );

    expect(save.last().url).toBe('/actions/elements/save-draft');
    expect(save.last().data).toMatchObject({
      draftId: 9,
      dropProvisional: 1,
      workflowSave: 1,
    });

    save.restore();
  });

  it('submits the Save menu’s Shift shortcut action with Cmd+Shift+S', async () => {
    mount(
      payload({
        editorActions: {
          primary: {
            label: 'Save',
            actionUrl: null,
            params: {},
            redirect: null,
            panelId: null,
          },
          menu: [
            {
              label: 'Save and continue editing',
              actionUrl: null,
              params: {},
              redirect: 'continue',
              shortcut: true,
            },
            {
              label: 'Save and add another',
              actionUrl: null,
              params: {addAnother: 1},
              redirect: null,
              shortcut: true,
              shift: true,
            },
          ],
          buttons: [],
        },
      })
    );
    const save = interceptSave();
    onTestFinished(save.restore);

    document.dispatchEvent(
      new KeyboardEvent('keydown', {key: 'S', ctrlKey: true, shiftKey: true})
    );

    expect(save.calls()).toBe(1);
    expect(save.last().data).toMatchObject({addAnother: 1});

    await nextTick();
    document.dispatchEvent(
      new KeyboardEvent('keydown', {key: 's', ctrlKey: true})
    );

    expect(save.calls()).toBe(2);
    expect(save.last().data).not.toHaveProperty('addAnother');
  });

  /** Same for "Save and continue editing", which stays on the screen. */
  it('drops the provisional draft state when saving without redirecting', async () => {
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        ui: fieldLayout('Edited title'),
        screen: {
          draftId: 7,
          isProvisionalDraft: true,
          canDiscardDraft: true,
          notice: 'Showing your unsaved changes.',
        },
      },
    });

    const {editor, page} = mount(
      payload({canAutosave: true, ui: fieldLayout('Canonical title')})
    );

    await editor.autosave.save();
    await nextTick();
    expect(editor.props.notice).toBe('Showing your unsaved changes.');

    const save = interceptSave();

    editor.save({redirect: false});
    await save.land(
      page,
      payload({canAutosave: true, ui: fieldLayout('Edited title')})
    );

    expect(editor.props.notice).toBeUndefined();
    expect(editor.autosave.draftId.value).toBeNull();

    save.restore();
  });

  /**
   * "Create a draft" deliberately makes a *named* draft and lands on it, so the
   * screen is more of a draft afterwards, not less — the pointer has to follow
   * the server rather than being cleared because a save succeeded.
   */
  it('follows the server onto the workflow draft an alternate action created', async () => {
    postSpy.mockResolvedValue({
      data: {
        draftId: 7,
        ui: fieldLayout('Edited title'),
        screen: {
          draftId: 7,
          isProvisionalDraft: true,
          canDiscardDraft: true,
          notice: 'Showing your unsaved changes.',
        },
      },
    });

    const {editor, page} = mount(
      payload({canAutosave: true, ui: fieldLayout('Canonical title')})
    );

    await editor.autosave.save();
    await nextTick();

    const save = interceptSave();

    editor.submitAction({
      label: 'Create a draft',
      actionUrl: '/actions/elements/save-draft',
      params: {dropProvisional: 1},
      redirect: 'encrypted',
    });

    expect(save.last().url).toBe('/actions/elements/save-draft');
    expect(save.last().data).toMatchObject({dropProvisional: 1});

    // The action redirects to the draft it just created.
    await save.land(
      page,
      payload({
        canAutosave: true,
        draftId: 9,
        isProvisionalDraft: false,
        ui: fieldLayout('Edited title'),
        workflow: {
          current: {} as CraftCms.Cms.Workflow.Data.WorkflowReviewData,
          draftReviews: [],
        },
        editorActions: {
          primary: {
            label: 'Save draft',
            actionUrl: '/actions/elements/save-draft',
            params: {
              elementType: 'craft\\elements\\Entry',
              elementId: 12,
              siteId: 1,
              dropProvisional: 1,
              workflowSave: 1,
            },
            redirect: null,
            panelId: null,
          },
          menu: [],
          buttons: [],
        },
      })
    );

    expect(editor.autosave.draftId.value).toBe(9);

    // From here ordinary saves preserve the named draft for review rather than
    // applying it to the canonical element.
    editor.save();

    expect(save.last().url).toBe('/actions/elements/save-draft');
    expect(save.last().data).toMatchObject({draftId: 9, dropProvisional: 1});
    expect(save.last().data).not.toHaveProperty('provisional');

    save.restore();
  });

  it('submits an approved draft action without resaving form values', async () => {
    const {editor} = mount(
      payload({
        draftId: 9,
        ui: fieldLayout('Reviewed title'),
      })
    );
    const save = interceptSave();

    await typeTitle('Unapproved browser value');
    editor.submitAction({
      label: 'Apply approved draft',
      actionUrl: '/actions/elements/apply-draft',
      params: {
        workflowRunId: 4,
        workflowCurrentStage: 1,
      },
      redirect: null,
      includeFormData: false,
    });

    expect(save.last().url).toBe('/actions/elements/apply-draft');
    expect(save.last().data).toEqual({
      elementType: 'craft\\elements\\Entry',
      elementId: 12,
      draftId: 9,
      siteId: 1,
      workflowRunId: 4,
      workflowCurrentStage: 1,
    });

    save.restore();
  });

  it('leaves the base page’s navigation to itself inside a slideout', () => {
    const on = vi.spyOn(router, 'on');

    mount(payload(), slideoutController());

    // The panel's unsaved changes are the slideout store's to guard, and a
    // guard here would also fire on the reload that follows saving from it.
    expect(on).not.toHaveBeenCalledWith('before', expect.anything());

    on.mockRestore();
  });

  it('guards navigation away from a full page', () => {
    const on = vi.spyOn(router, 'on');

    mount(payload());

    expect(on).toHaveBeenCalledWith('before', expect.anything());

    on.mockRestore();
  });

  it('autosaves on a difference from the server, not on being told of a change', () => {
    const {editor} = mount(payload({canAutosave: true}));
    const schedule = vi.spyOn(editor.autosave, 'schedule');

    // The renderers hand over the difference against the server's values, so an
    // empty one means a control announced itself without changing anything —
    // populating a field on load, say. That must not create a draft.
    editor.onMutation({});
    editor.onSidebarMutation({});

    expect(schedule).not.toHaveBeenCalled();

    editor.onMutation({fields: {money: {value: '12', locale: 'en-US'}}});

    expect(schedule).toHaveBeenCalledTimes(1);

    editor.onSidebarMutation({slug: 'changed'});

    expect(schedule).toHaveBeenCalledTimes(2);
  });

  describe('nested elements in a slideout', () => {
    const nestedContext = {fieldId: 3, ownerId: 40};

    afterEach(() => {
      vi.restoreAllMocks();
      vi.unstubAllGlobals();
    });

    function stubSaveRequest(response: () => Promise<unknown>) {
      return vi.spyOn(http, 'request').mockImplementation(response as never);
    }

    /** A panel whose opener registered `onSaved`, as every opener here does. */
    function handledSlideout() {
      const slideout = slideoutController();
      slideout.saved.mockReturnValue(true);

      return slideout;
    }

    it('sends the owner it was opened through with every draft save', async () => {
      const {editor} = mount(
        payload({canAutosave: true, nestedContext, fresh: true}),
        slideoutController()
      );

      await editor.autosave.save();

      expect(postSpy.mock.calls[0]![1]).toMatchObject({
        fieldId: 3,
        ownerId: 40,
        fresh: 1,
      });
    });

    it('reports autosaved drafts to the opener', async () => {
      const slideout = slideoutController();
      const {editor} = mount(payload({canAutosave: true}), slideout);

      await editor.autosave.save();

      expect(slideout.saved).toHaveBeenCalledWith({
        draft: true,
        data: {draftId: 7},
      });
    });

    it('saves into the owner draft the opener prepares, then closes', async () => {
      const slideout = handledSlideout();
      const prepareNestedOwner = vi.fn().mockResolvedValue(73);
      Object.assign(slideout.instance, {prepareNestedOwner});
      const request = stubSaveRequest(() =>
        Promise.resolve({data: {element: {id: 12}}})
      );
      const {editor} = mount(
        payload({
          canAutosave: true,
          nestedContext,
          saveForDerivativeUrl:
            '/actions/elements/save-nested-element-for-derivative',
        }),
        slideout
      );

      editor.save({redirect: false});

      await vi.waitFor(() => expect(request).toHaveBeenCalledOnce());
      expect(prepareNestedOwner).toHaveBeenCalledOnce();
      // The nested element has no draft yet, so one is made to move.
      expect(postSpy).toHaveBeenCalledOnce();
      expect(request.mock.calls[0]![0]).toMatchObject({
        url: '/actions/elements/save-nested-element-for-derivative',
        data: expect.objectContaining({
          newOwnerId: 73,
          draftId: 7,
          fieldId: 3,
          ownerId: 40,
        }),
      });
      await vi.waitFor(() =>
        expect(slideout.close).toHaveBeenCalledWith({force: true})
      );
    });

    it('saves normally when the opener has no owner draft to save into', async () => {
      const slideout = handledSlideout();
      Object.assign(slideout.instance, {
        prepareNestedOwner: vi.fn().mockResolvedValue(undefined),
      });
      const request = stubSaveRequest(() => Promise.resolve({data: {}}));
      const {editor} = mount(payload({nestedContext}), slideout);

      editor.save();

      await vi.waitFor(() => expect(request).toHaveBeenCalledOnce());
      expect(request.mock.calls[0]![0]).toMatchObject({
        url: '/actions/entries/save-entry',
        data: expect.not.objectContaining({newOwnerId: expect.anything()}),
      });
    });

    it('saves draft-less elements in place when the opener prepares an owner draft', async () => {
      const slideout = handledSlideout();
      const prepareNestedOwner = vi.fn().mockResolvedValue(73);
      Object.assign(slideout.instance, {prepareNestedOwner});
      const request = stubSaveRequest(() => Promise.resolve({data: {}}));
      const {editor} = mount(
        payload({
          canAutosave: false,
          nestedContext,
          saveForDerivativeUrl:
            '/actions/elements/save-nested-element-for-derivative',
        }),
        slideout
      );

      editor.save();

      await vi.waitFor(() => expect(request).toHaveBeenCalledOnce());
      expect(prepareNestedOwner).toHaveBeenCalledOnce();
      expect(postSpy).not.toHaveBeenCalled();
      expect(request.mock.calls[0]![0]).toMatchObject({
        url: '/actions/entries/save-entry',
        data: expect.not.objectContaining({newOwnerId: expect.anything()}),
      });
    });

    it('announces invalid nested elements when a save fails', async () => {
      vi.stubGlobal('Craft', {cp: {}});
      const root = document.createElement('div');
      document.body.append(root);
      const listener = vi.fn();
      root.addEventListener('craft:nested-validation', listener);
      // A plain stand-in rather than a spy: a spy tracks the rejected promise
      // it returns, and reports that as unhandled.
      const request = http.request;
      http.request = (() =>
        Promise.reject(
          new HttpError('Bad Request', 'ERR_BAD_REQUEST', {headers: {}}, {
            status: 400,
            data: {
              message: 'Couldn’t save entry.',
              errors: {title: ['Title cannot be blank.']},
              invalidNestedElementIds: [5],
            },
          } as never)
        )) as never;
      onTestFinished(() => {
        http.request = request;
      });
      const {editor} = mount(payload(), handledSlideout(), {
        root: () => root,
      });

      editor.save();

      await vi.waitFor(() => expect(listener).toHaveBeenCalledOnce());
      expect((listener.mock.calls[0]![0] as CustomEvent).detail).toEqual({
        ids: [5],
      });
      expect(messages.showError).toHaveBeenCalledWith('Couldn’t save entry.');
      root.remove();
    });

    /**
     * Applying the provisional draft deletes it, so a panel opened for just
     * the draft would reload a draft that no longer exists. Saving it as a
     * draft instead keeps the panel on that draft, not the canonical element.
     */
    it.each([
      {
        saved: {id: 12},
        query: {elementType: 'Entry', siteId: '2', elementId: '12'},
      },
      {
        saved: {id: 30, canonicalId: 12, draftId: 9, isProvisionalDraft: false},
        query: {
          elementType: 'Entry',
          siteId: '2',
          elementId: '12',
          draftId: '9',
        },
      },
    ])(
      'reloads a kept-open panel as what its draft was saved as (%o)',
      async ({saved, query}) => {
        stubSaveRequest(() => Promise.resolve({data: {element: saved}}));
        const slideout = handledSlideout();
        const instance = Object.assign(slideout.instance, {
          href: 'https://example.test/actions/elements/edit?elementType=Entry&draftId=7&provisional=1&siteId=2',
        });
        const {editor} = mount(
          payload({draftId: 7, isProvisionalDraft: true}),
          slideout
        );

        editor.save({redirect: false});

        await vi.waitFor(() => expect(slideout.reload).toHaveBeenCalled());
        expect(slideout.reload).toHaveBeenCalledWith({preserveState: true});
        expect(Object.fromEntries(new URL(instance.href).searchParams)).toEqual(
          query
        );
      }
    );

    /**
     * Saving an element under a workflow makes a draft of it. Left on the
     * element, the panel would make another draft with every save.
     */
    it('reloads a kept-open panel as the draft its save made', async () => {
      stubSaveRequest(() =>
        Promise.resolve({
          data: {
            element: {
              id: 30,
              canonicalId: 12,
              draftId: 9,
              isProvisionalDraft: false,
            },
          },
        })
      );
      const slideout = handledSlideout();
      const instance = Object.assign(slideout.instance, {
        href: 'https://example.test/admin/content/entries/news/12?siteId=2',
      });
      const {editor} = mount(payload(), slideout);

      editor.save({redirect: false});

      await vi.waitFor(() => expect(slideout.reload).toHaveBeenCalled());
      expect(Object.fromEntries(new URL(instance.href).searchParams)).toEqual({
        siteId: '2',
        elementId: '12',
        draftId: '9',
      });
    });

    it('keeps a panel on the draft it saved without reloading it', async () => {
      stubSaveRequest(() =>
        Promise.resolve({
          data: {
            element: {
              id: 30,
              canonicalId: 12,
              draftId: 9,
              isProvisionalDraft: false,
            },
          },
        })
      );
      const slideout = handledSlideout();
      const href =
        'https://example.test/admin/content/entries/news/12?draftId=9';
      Object.assign(slideout.instance, {href});
      const {editor} = mount(payload({elementId: 30, draftId: 9}), slideout);

      editor.save({redirect: false});

      await vi.waitFor(() => expect(slideout.saved).toHaveBeenCalled());
      expect(slideout.reload).not.toHaveBeenCalled();
      expect(slideout.instance).toHaveProperty('href', href);
    });

    it('refreshes previews after a finished save', async () => {
      stubSaveRequest(() =>
        Promise.resolve({
          data: {message: 'Entry saved.', element: {id: 12}},
        })
      );
      const {editor} = mount(payload(), handledSlideout());

      editor.save();

      await vi.waitFor(() => expect(messages.showSuccess).toHaveBeenCalled());
      expect(messages.showSuccess.mock.calls[0]![0]).toBe('Entry saved.');
      expect(refreshPreviews).toHaveBeenCalled();
    });
  });
});
