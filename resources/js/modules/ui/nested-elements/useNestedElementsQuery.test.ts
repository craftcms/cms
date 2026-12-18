import {effectScope, nextTick, reactive, ref, shallowRef, type Ref} from 'vue';
import {
  afterEach,
  describe,
  expect,
  it,
  onTestFinished,
  vi,
} from 'vite-plus/test';
import type {
  NestedContentIndexData,
  NestedElementsProps,
} from './nested-elements';
import {useNestedElementsQuery} from './useNestedElementsQuery';

const ui = vi.hoisted(() => ({
  post: vi.fn(),
  request: vi.fn(),
  appendHeadHtml: vi.fn(async () => {}),
  appendBodyHtml: vi.fn(async () => {}),
}));

vi.mock('@craftcms/ui', async (original) => ({
  ...(await original<Record<string, unknown>>()),
  actionClient: {post: ui.post, request: ui.request},
  appendHeadHtml: ui.appendHeadHtml,
  appendBodyHtml: ui.appendBodyHtml,
}));

describe('useNestedElementsQuery', () => {
  afterEach(() => {
    ui.post.mockReset();
    ui.request.mockReset();
    ui.appendHeadHtml.mockClear();
    ui.appendBodyHtml.mockClear();
    localStorage.clear();
    vi.useRealTimers();
    vi.restoreAllMocks();
  });

  function payload(
    overrides: Partial<NestedContentIndexData> = {}
  ): NestedContentIndexData {
    return {
      elementType: 'Entry',
      elementDisplayName: 'Entry',
      elementPluralDisplayName: 'Entries',
      elementLowerDisplayName: 'entry',
      elementPluralLowerDisplayName: 'entries',
      canHaveDrafts: true,
      title: 'Entries',
      page: null,
      selectedSubnavItem: null,
      showSiteMenu: false,
      showStatusMenu: true,
      siteId: 2,
      sites: [],
      crumbs: [],
      structure: null,
      drafts: false,
      trashed: false,
      context: 'embeddedIndex',
      source: {type: 'native', key: '__IMP__', label: 'Entries'},
      sources: [],
      status: '',
      statusOptions: [{label: 'All', value: ''}],
      search: '',
      currentCondition: null,
      viewState: {mode: 'table', showHeaderColumn: true},
      viewModes: [
        {mode: 'cards', title: 'Cards', icon: 'grid'},
        {mode: 'table', title: 'Table', icon: 'table'},
      ],
      tableColumns: [
        {label: 'Title', value: 'title'},
        {label: 'Post date', value: 'postDate'},
        {label: 'Date updated', value: 'dateUpdated'},
      ],
      defaultTableColumns: ['postDate'],
      sort: [{field: 'sortOrder', direction: 'asc'}],
      sortOptions: [
        {label: 'Order', value: 'sortOrder', defaultDir: 'asc'},
        {label: 'Post date', value: 'postDate', defaultDir: 'desc'},
      ],
      data: [
        {
          id: 29,
          label: 'Entry 29',
          siteId: 2,
          editUrl: '/edit/29',
        } as NestedContentIndexData['data'][number],
      ],
      actions: null,
      exporters: [{type: 'Expanded', name: 'Expanded', formattable: true}],
      pagination: {
        total: 1,
        unfilteredTotal: 11,
        per_page: 7,
        current_page: 1,
        last_page: 1,
        next_page_url: null,
        prev_page_url: null,
        from: 1,
        to: 1,
      },
      reorderable: true,
      headHtml: '<style>.nested{}</style>',
      bodyHtml: '<script>window.nested = true;</script>',
      ...overrides,
    } as NestedContentIndexData;
  }

  function setup(
    options: {
      initial?: NestedContentIndexData;
      invalidElementIds?: Ref<Set<number>>;
    } = {}
  ) {
    vi.stubGlobal('Craft', {systemUid: 'test'});
    const initial = options.initial ?? payload();
    const props = reactive({
      viewMode: 'index',
      manager: {
        ownerElementType: 'Entry',
        ownerId: 31,
        ownerSiteId: 2,
        attribute: 'field:articles',
        fieldId: 7,
        elementType: 'Entry',
        canCreate: true,
        canPaste: true,
        sortable: true,
        createAttributes: [{label: 'Article', attributes: {typeId: 9}}],
        pasteableData: {attribute: 'entryTypeId', values: [9]},
      },
      cards: [],
      index: {
        indexSettings: {
          storageKey: 'field:articles',
          showHeaderColumn: true,
          static: false,
        },
        initial,
      },
    }) as unknown as NestedElementsProps;
    const busy = shallowRef(false);
    const error = shallowRef('');
    const onLoaded = vi.fn(async () => {});
    const scope = effectScope();
    onTestFinished(() => scope.stop());
    const state = scope.run(() =>
      useNestedElementsQuery({
        props: () => props,
        invalidElementIds: options.invalidElementIds,
        busy,
        error,
        onLoaded,
        editable: () => true,
      })
    )!;

    return {...state, props, busy, error, onLoaded};
  }

  it('uses the initial payload without requesting when persisted state matches', async () => {
    localStorage.setItem(
      'Craft-test.nestedentries.field:articles',
      JSON.stringify({
        sources: {
          __IMP__: {
            mode: 'table',
            visible: ['postDate'],
            sort: [{field: 'sortOrder', direction: 'asc'}],
          },
        },
      })
    );
    const state = setup();
    await nextTick();

    expect(ui.post).not.toHaveBeenCalled();
    expect(state.elements.value.map(({id}) => id)).toEqual([29]);
    expect(ui.appendHeadHtml).toHaveBeenCalledOnce();
    expect(ui.appendHeadHtml).toHaveBeenCalledWith('<style>.nested{}</style>');
    expect(ui.appendBodyHtml).toHaveBeenCalledOnce();
  });

  it('makes one combined restore request when persisted state differs', async () => {
    localStorage.setItem(
      'Craft-test.nestedentries.field:articles',
      JSON.stringify({
        sources: {
          __IMP__: {
            mode: 'cards',
            visible: ['dateUpdated'],
            sort: [{field: 'postDate', direction: 'desc'}],
          },
        },
      })
    );
    ui.post.mockImplementation(async (_url, body) => ({
      data: payload({
        viewState: {mode: body.viewMode},
        defaultTableColumns: body.columns,
        sort: body.sort,
      }),
    }));

    const state = setup();
    await vi.waitFor(() => expect(state.loading.value).toBe(false));

    expect(ui.post).toHaveBeenCalledOnce();
    expect(ui.post.mock.calls[0]![1]).toEqual({
      ownerElementType: 'Entry',
      ownerId: 31,
      ownerSiteId: 2,
      attribute: 'field:articles',
      elementType: 'Entry',
      context: 'embeddedIndex',
      source: '__IMP__',
      viewMode: 'cards',
      columns: ['dateUpdated'],
      sort: [{field: 'postDate', direction: 'desc'}],
      showInGrid: true,
      sortable: true,
      canPaste: true,
      static: false,
      showHeaderColumn: true,
      per_page: 7,
      allowedViewModes: ['cards', 'table'],
      defaultTableColumns: ['postDate'],
      fieldLayouts: [],
    });
    expect(state.mode.value).toBe('cards');
  });

  it('falls back to the first server-provided mode when a persisted mode is unavailable', async () => {
    localStorage.setItem(
      'Craft-test.nestedentries.field:articles',
      JSON.stringify({sources: {__IMP__: {mode: 'table'}}})
    );
    const initial = payload({
      viewState: {mode: 'cards'},
      viewModes: [{mode: 'cards', title: 'Cards', icon: 'grid'}],
    });

    const state = setup({initial});
    await nextTick();

    expect(state.mode.value).toBe('cards');
    expect(ui.post).not.toHaveBeenCalled();
  });

  it('carries rendered index settings through query and export requests', async () => {
    ui.post.mockResolvedValue({data: payload()});
    const state = setup({
      initial: payload({fieldLayouts: [{tabs: [{name: 'Variant details'}]}]}),
    });

    state.status.value = 'disabled';
    await vi.waitFor(() => expect(ui.post).toHaveBeenCalledOnce());

    expect(ui.post.mock.calls[0]![1]).toEqual({
      ownerElementType: 'Entry',
      ownerId: 31,
      ownerSiteId: 2,
      attribute: 'field:articles',
      elementType: 'Entry',
      context: 'embeddedIndex',
      source: '__IMP__',
      viewMode: 'table',
      columns: ['postDate'],
      sort: [{field: 'sortOrder', direction: 'asc'}],
      status: 'disabled',
      showInGrid: false,
      sortable: true,
      canPaste: true,
      static: false,
      showHeaderColumn: true,
      per_page: 7,
      allowedViewModes: ['cards', 'table'],
      defaultTableColumns: ['postDate'],
      fieldLayouts: [{tabs: [{name: 'Variant details'}]}],
    });
    expect(ui.post.mock.calls[0]![1]).not.toHaveProperty('fieldId');

    state.props.manager!.ownerId = 73;
    await state.load(true);
    expect(ui.post.mock.lastCall![1]).toMatchObject({
      ownerId: 73,
      editable: true,
    });
    expect(ui.post.mock.lastCall![1]).not.toHaveProperty('prevalidate');

    state.props.manager!.prevalidate = true;
    await vi.waitFor(() =>
      expect(ui.post.mock.lastCall![1]).toMatchObject({prevalidate: true})
    );

    ui.request.mockResolvedValue({
      data: new Blob(['{}']),
      headers: {'content-type': 'application/json'},
    });
    await state.model.view.exportElements!('csv', 'Expanded', []);
    expect(ui.request).toHaveBeenCalledWith(
      expect.objectContaining({
        data: expect.objectContaining({
          ownerId: 73,
          per_page: 7,
          allowedViewModes: ['cards', 'table'],
          fieldLayouts: [{tabs: [{name: 'Variant details'}]}],
        }),
      })
    );
  });

  it('hides initial rows while the selected mode awaits matching payload data', async () => {
    const pending = deferred<{data: NestedContentIndexData}>();
    ui.post.mockReturnValue(pending.promise);
    const state = setup();

    state.mode.value = 'cards';
    expect(state.elements.value).toEqual([]);

    pending.resolve({data: payload({viewState: {mode: 'cards'}})});
    await vi.waitFor(() => expect(state.loading.value).toBe(false));
    expect(state.elements.value.map(({id}) => id)).toEqual([29]);
  });

  it('reconciles concurrent sibling refreshes without clearing a later submission', async () => {
    const invalidElementIds = ref(new Set([29, 30, 31]));
    const first = setup({invalidElementIds});
    const second = setup({invalidElementIds});
    const sibling = payload();
    sibling.data[0]!.id = 30;
    const pending = deferred<{data: NestedContentIndexData}>();
    ui.post
      .mockReturnValueOnce(pending.promise)
      .mockResolvedValueOnce({data: sibling});

    const refresh = first.load();
    await second.load();
    expect([...invalidElementIds.value]).toEqual([29, 31]);
    pending.resolve({data: payload()});
    await refresh;
    expect([...invalidElementIds.value]).toEqual([31]);

    ui.post.mockResolvedValueOnce({data: payload()});
    const stale = first.load();
    invalidElementIds.value = new Set([29, 31]);
    await stale;
    expect([...invalidElementIds.value]).toEqual([29, 31]);
  });

  it('keeps new warnings when an earlier refresh finishes loading assets', async () => {
    const invalidElementIds = ref(new Set([29]));
    const state = setup({invalidElementIds});
    const assets = deferred<void>();
    ui.appendHeadHtml.mockClear().mockReturnValueOnce(assets.promise);
    ui.post.mockResolvedValueOnce({data: payload()});
    const earlier = state.load();
    await vi.waitFor(() => expect(ui.appendHeadHtml).toHaveBeenCalledOnce());

    invalidElementIds.value = new Set([29]);
    ui.post.mockResolvedValueOnce({data: payload({data: []})});
    await state.load();
    assets.resolve();
    await earlier;
    expect([...invalidElementIds.value]).toEqual([29]);
  });

  it('surfaces request failures and applies response assets before notifying the owner', async () => {
    ui.post.mockRejectedValueOnce(new Error('Connection lost'));
    const state = setup();

    await state.load();
    expect(state.error.value).toBe('Connection lost');

    ui.appendHeadHtml.mockClear();
    ui.appendBodyHtml.mockClear();
    const headAssets = deferred<void>();
    const bodyAssets = deferred<void>();
    ui.appendHeadHtml.mockReturnValueOnce(headAssets.promise);
    ui.appendBodyHtml.mockReturnValueOnce(bodyAssets.promise);
    ui.post.mockResolvedValueOnce({
      data: payload({
        headHtml: '<style>.loaded{}</style>',
        bodyHtml: '<script>window.loaded = true;</script>',
      }),
    });

    const loaded = state.load();
    await vi.waitFor(() => expect(ui.appendHeadHtml).toHaveBeenCalledOnce());
    expect(ui.appendBodyHtml).not.toHaveBeenCalled();
    expect(state.onLoaded).not.toHaveBeenCalled();

    headAssets.resolve();
    await vi.waitFor(() => expect(ui.appendBodyHtml).toHaveBeenCalledOnce());
    expect(state.onLoaded).not.toHaveBeenCalled();

    bodyAssets.resolve();
    await loaded;

    expect(state.error.value).toBe('');
    expect(ui.appendHeadHtml).toHaveBeenCalledWith('<style>.loaded{}</style>');
    expect(ui.appendBodyHtml).toHaveBeenCalledWith(
      '<script>window.loaded = true;</script>'
    );
    expect(state.onLoaded).toHaveBeenCalledOnce();
  });
});

function deferred<Value>() {
  let resolve!: (value: Value) => void;
  let reject!: (reason?: unknown) => void;
  const promise = new Promise<Value>((success, failure) => {
    resolve = success;
    reject = failure;
  });

  return {promise, resolve, reject};
}
