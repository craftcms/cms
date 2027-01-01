import {createApp, defineComponent, h, nextTick} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {
  AssetSelectorController,
  ElementSelectorController,
  type AssetSelectorOptions,
  type ElementInfo,
} from '@craftcms/ui';
import {prefixedKey} from '@/common/composables/useStorage';
import {writeModalIndexLook} from './modalIndexLook';

/**
 * The real index pulls the whole element-index component tree and its
 * composables; this stub stands in for it so the test is about the wiring —
 * controller to chrome, index to controller — and nothing else.
 *
 * It keeps the real component's contract: emits `selection-change` / `choose`,
 * exposes `clearSelection`, takes `disabled-element-ids`.
 */
const stub = vi.hoisted(() => ({
  clearSelection: vi.fn(),
  refresh: vi.fn(),
  selectElements: vi.fn(),
  lastProps: null as Record<string, any> | null,
  emit: null as ((event: string, payload?: unknown) => void) | null,
}));

/** Keep this suite focused on the selector’s upload-button contract. */
const upload = vi.hoisted(() => ({
  lastProps: null as Record<string, any> | null,
  emit: null as ((event: string, payload?: unknown) => void) | null,
}));

vi.mock('@/pages/assets/AssetUploadButton.vue', async () => {
  const {defineComponent: define, h: create} = await import('vue');

  return {
    default: define({
      name: 'AssetUploadButtonStub',
      props: ['canUpload', 'folderId', 'allowedKinds', 'reloadOnComplete'],
      emits: ['uploaded'],
      setup(props, {emit}) {
        upload.emit = emit as (event: string, payload?: unknown) => void;

        // Read inside render so each re-render republishes the current props.
        return () => {
          upload.lastProps = props as Record<string, any>;
          return create('div', {class: 'upload-stub'});
        };
      },
    }),
  };
});

const menu = vi.hoisted(() => ({
  actions: null as any[] | null,
}));

vi.mock('@/common/components/ActionMenu.vue', async () => {
  const {defineComponent: define, h: create} = await import('vue');

  return {
    default: define({
      name: 'ActionMenuStub',
      props: ['actions', 'label'],
      setup(props) {
        // Read inside render so each re-render republishes the current list.
        return () => {
          menu.actions = props.actions as any[];
          return create('div', {class: 'action-menu-stub'});
        };
      },
    }),
  };
});

const creation = vi.hoisted(() => ({
  post: vi.fn(),
  openSlideout: vi.fn(),
  showError: vi.fn(),
}));

vi.mock('@/modules/messages/messages', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@/modules/messages/messages')>()),
  showError: creation.showError,
}));

vi.mock('@craftcms/ui', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@craftcms/ui')>()),
  actionClient: {post: creation.post},
}));

vi.mock('@/common/slideouts', () => ({openSlideout: creation.openSlideout}));

vi.mock('./ElementPicker.vue', async () => {
  const {defineComponent: define, h: create} = await import('vue');

  return {
    default: define({
      name: 'ElementPickerStub',
      props: [
        'action',
        'initial',
        'params',
        'disabledElementIds',
        'multiSelect',
      ],
      emits: [
        'selection-change',
        'choose',
        'source-change',
        'sources-change',
        'site-change',
      ],
      setup(props, {emit, expose}) {
        stub.lastProps = props as Record<string, any>;
        stub.emit = emit as (event: string, payload?: unknown) => void;
        expose({
          clearSelection: stub.clearSelection,
          refresh: stub.refresh,
          selectElements: stub.selectElements,
        });
        return () => create('div', {class: 'index-stub'});
      },
    }),
  };
});

function element(id: number): ElementInfo {
  return {
    id,
    siteId: 1,
    label: `Element ${id}`,
    status: null,
    url: null,
    hasThumb: false,
  };
}

function controller(options = {}) {
  return new ElementSelectorController({
    elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
    modalTitle: 'Choose an entry',
    hideOnSelect: false,
    loadIndexBody: async () => ({props: {total: 2}}),
    ...options,
  });
}

async function mountModal(
  instance: ElementSelectorController,
  presentation: {
    returnFocus?: () => HTMLElement | null;
    onHandoff?: (settled: Promise<void>) => void;
  } = {}
) {
  const {default: ElementSelectorModal} =
    await import('./ElementSelectorModal.vue');

  const app = createApp(
    defineComponent({
      setup: () => () =>
        h(ElementSelectorModal, {controller: instance, ...presentation}),
    })
  );
  app.config.compilerOptions.isCustomElement = (tag: string) =>
    tag.includes('-');

  const host = document.createElement('div');
  document.body.append(host);
  app.mount(host);
  await nextTick();

  return {
    host,
    unmount: () => app.unmount(),
    modal: () =>
      host.querySelector('craft-element-selector-modal') as HTMLElement & {
        controller: ElementSelectorController | null;
      },
  };
}

beforeEach(() => {
  document.body.innerHTML = '';
  stub.clearSelection.mockClear();
  stub.refresh.mockClear();
  stub.selectElements.mockClear();
  stub.lastProps = null;
  stub.emit = null;
  menu.actions = null;
  upload.lastProps = null;
  upload.emit = null;
});

afterEach(() => {
  document.body.innerHTML = '';
});

describe('ElementSelectorModal', () => {
  it('hands the controller to the web component as a property', async () => {
    const instance = controller();
    const {modal, unmount} = await mountModal(instance);

    expect(modal().controller).toBe(instance);
    unmount();
  });

  it('holds the index back until the body has loaded', async () => {
    const instance = controller();
    const {host, unmount} = await mountModal(instance);

    expect(host.querySelector('.index-stub')).toBeNull();

    await instance.open();
    await nextTick();

    expect(host.querySelector('.index-stub')).not.toBeNull();
    unmount();
  });

  it('draws placeholders the way the last modal drew its index until the body has loaded', async () => {
    localStorage.setItem(
      prefixedKey('elementindex.CraftCms\\Cms\\Entry\\Elements\\Entry.modal'),
      JSON.stringify({mode: 'thumbs'})
    );
    writeModalIndexLook('CraftCms\\Cms\\Entry\\Elements\\Entry', {
      mode: 'cards',
      thumbSize: 'lg',
      cardThumbs: null,
    });
    const instance = controller({context: 'field'});
    const {host, unmount} = await mountModal(instance);

    const placeholder = host.querySelector('[slot="loading"]');
    expect(placeholder?.querySelector('.card-grid')).not.toBeNull();
    expect(placeholder?.querySelector('.thumbsview')).toBeNull();

    await instance.open();
    await nextTick();

    expect(host.querySelector('[slot="loading"]')).toBeNull();
    localStorage.clear();
    unmount();
  });

  it('passes the action, payload and params to the index', async () => {
    const instance = controller();
    const {unmount} = await mountModal(instance);

    await instance.open();
    await nextTick();

    expect(stub.lastProps!.action).toBe('element-selector-modals/body');
    expect(stub.lastProps!.initial).toEqual({total: 2});
    expect(stub.lastProps!.params).toMatchObject({
      context: 'modal',
      elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
    });
    unmount();
  });

  it('passes the controller’s multiSelect to the index', async () => {
    const single = controller();
    const {unmount} = await mountModal(single);
    await single.open();
    await nextTick();
    expect(stub.lastProps!.multiSelect).toBe(false);
    unmount();

    const multi = controller({multiSelect: true});
    const mounted = await mountModal(multi);
    await multi.open();
    await nextTick();
    expect(stub.lastProps!.multiSelect).toBe(true);
    mounted.unmount();
  });

  it('routes the index’s selection into the controller', async () => {
    const instance = controller();
    const {unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();

    stub.emit!('selection-change', [element(1)]);
    await nextTick();

    expect(instance.state.selection.map((e) => e.id)).toEqual([1]);
    expect(instance.state.canSubmit).toBe(true);
    unmount();
  });

  it('routes a double-click choose into a submit', async () => {
    const onSelect = vi.fn();
    const instance = controller({onSelect});
    const {unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();

    stub.emit!('selection-change', [element(1)]);
    await nextTick();
    stub.emit!('choose');
    await nextTick();

    expect(onSelect).toHaveBeenCalledTimes(1);
    unmount();
  });

  it('republishes disabled ids to the index reactively', async () => {
    // The bug this whole seam exists to fix: the old modal passed these once by
    // value and the index never saw an update.
    const instance = controller({disabledElementIds: [1]});
    const {unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();

    expect(stub.lastProps!.disabledElementIds).toEqual([1]);

    instance.setDisabledElementIds([2, 3]);
    await nextTick();

    expect(stub.lastProps!.disabledElementIds).toEqual([2, 3]);
    unmount();
  });

  it('registers the index so the controller can clear it', async () => {
    const instance = controller({disableElementsOnSelect: true});
    const {unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();

    stub.emit!('selection-change', [element(1)]);
    await nextTick();
    await instance.submit();

    expect(stub.clearSelection).toHaveBeenCalled();
    expect(instance.state.disabledElementIds).toEqual([1]);
    unmount();
  });

  it('lets plugins refresh the index and select an element they created', async () => {
    const instance = controller();
    const {modal, unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();

    let refreshed = false;
    let complete!: () => void;
    const completed = new Promise<void>((resolve) => {
      complete = resolve;
    });
    stub.refresh.mockImplementationOnce(() =>
      completed.then(() => {
        refreshed = true;
      })
    );

    const index = modal().controller!.index!;
    let refreshFinished = false;
    const refreshing = index.refresh!().then(() => {
      refreshFinished = true;
    });
    await nextTick();
    expect(refreshFinished).toBe(false);
    expect(refreshed).toBe(false);
    complete();
    await refreshing;
    expect(refreshFinished).toBe(true);
    expect(refreshed).toBe(true);

    index.selectElements!([7]);
    expect(stub.selectElements).toHaveBeenCalledWith([7]);
    unmount();
  });

  it('detaches the index on unmount', async () => {
    const instance = controller();
    const {unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();
    expect(instance.index).not.toBeNull();

    unmount();

    expect(instance.index).toBeNull();
  });
});

describe('the transform menu', () => {
  function assetController(
    transforms: {handle: string; name: string}[],
    options: Partial<AssetSelectorOptions> = {}
  ) {
    return new AssetSelectorController({
      elementType: 'CraftCms\\Cms\\Asset\\Elements\\Asset',
      transforms,
      hideOnSelect: false,
      loadIndexBody: async () => ({props: {}}),
      fetchTransformUrl: async (id, handle) => `/t/${handle}/${id}.jpg`,
      ...options,
    });
  }

  it('is absent for a controller with no transforms', async () => {
    const {host, unmount} = await mountModal(controller());

    expect(host.querySelector('.action-menu-stub')).toBeNull();
    unmount();
  });

  it('is absent for an asset controller that was given none', async () => {
    const {host, unmount} = await mountModal(assetController([]));

    expect(host.querySelector('.action-menu-stub')).toBeNull();
    unmount();
  });

  it('offers one item per transform', async () => {
    const instance = assetController([
      {handle: 'thumb', name: 'Thumbnail'},
      {handle: 'large', name: 'Large'},
    ]);
    const {host, unmount} = await mountModal(instance);

    expect(host.querySelector('.action-menu-stub')).not.toBeNull();
    expect(menu.actions!.map((a) => a.label)).toEqual(['Thumbnail', 'Large']);
    unmount();
  });

  it('disables the items until something is selected', async () => {
    // The invoker is frozen under `v-once`, so this is where reactivity has to
    // land — a `disabled` on the invoker would never update.
    const instance = assetController([{handle: 'thumb', name: 'Thumbnail'}]);
    const {unmount} = await mountModal(instance);

    expect(menu.actions!.every((a) => a.disabled)).toBe(true);

    instance.setSelection([element(1)]);
    await nextTick();

    expect(menu.actions!.every((a) => a.disabled)).toBe(false);
    unmount();
  });

  it('submits with the chosen transform applied', async () => {
    const onSelect = vi.fn();
    const instance = assetController([{handle: 'thumb', name: 'Thumbnail'}], {
      onSelect,
    });
    const {unmount} = await mountModal(instance);

    instance.setSelection([element(1)]);
    await nextTick();
    await menu.actions![0]!.onClick();

    expect(onSelect).toHaveBeenCalledTimes(1);
    expect(onSelect.mock.calls[0]![1]).toEqual({transform: 'thumb'});
    expect(onSelect.mock.calls[0]![0][0].url).toBe('/t/thumb/1.jpg');
    unmount();
  });
});

describe('the upload button', () => {
  const uploadable = {
    'can-upload': true,
    'folder-id': 7,
  };

  /** Mount with the index showing, which is when a source exists at all. */
  async function open(options = {}) {
    const instance = controller(options);
    const mounted = await mountModal(instance);

    await instance.open();
    await nextTick();

    return mounted;
  }

  /** Publish a source the way the index does when one is shown. */
  async function showSource(data?: Record<string, unknown>) {
    stub.emit!(
      'source-change',
      data ? {type: 'native', key: 'volume:1', label: 'Uploads', data} : null
    );
    await nextTick();
  }

  it('stays away until a source says files can go there', async () => {
    const {host, unmount} = await open();

    // An entry source carries no upload keys at all.
    await showSource({});
    expect(host.querySelector('.upload-stub')).toBeNull();

    unmount();
  });

  it('stays away when the folder refuses uploads', async () => {
    const {host, unmount} = await open();

    await showSource({...uploadable, 'can-upload': false});
    expect(host.querySelector('.upload-stub')).toBeNull();

    unmount();
  });

  /**
   * A volume whose filesystem is missing reports `can-upload` without the
   * things an uploader is built from, and the button can't target anything.
   */
  it('stays away when the folder is unusable', async () => {
    const {host, unmount} = await open();

    await showSource({'can-upload': true});
    expect(host.querySelector('.upload-stub')).toBeNull();

    unmount();
  });

  it('targets the folder on screen', async () => {
    const {host, unmount} = await open({criteria: {kind: 'image'}});

    await showSource(uploadable);

    expect(host.querySelector('.upload-stub')).not.toBeNull();
    expect(upload.lastProps).toMatchObject({
      canUpload: true,
      folderId: 7,
      allowedKinds: ['image'],
      // There is no page behind a modal to reload.
      reloadOnComplete: false,
    });

    unmount();
  });

  it('sits in the footer, not in the index', async () => {
    const {host, unmount} = await open();

    await showSource(uploadable);

    expect(
      host.querySelector('.upload-stub')?.closest('[slot="secondary-actions"]')
    ).not.toBeNull();

    unmount();
  });

  it('retargets when the index moves to another folder', async () => {
    const {host, unmount} = await open();

    await showSource(uploadable);
    await showSource({...uploadable, 'folder-id': 12});

    expect(upload.lastProps).toMatchObject({folderId: 12});

    // …and leaves when the next source can't take uploads.
    await showSource({});
    expect(host.querySelector('.upload-stub')).toBeNull();

    unmount();
  });

  it('refreshes the index once an upload lands', async () => {
    const {unmount} = await open();

    await showSource(uploadable);
    upload.emit!('uploaded', {id: 3, label: 'photo.jpg'});
    await vi.waitFor(() =>
      expect(stub.selectElements).toHaveBeenCalledWith([3])
    );

    expect(stub.refresh).toHaveBeenCalled();
    unmount();
  });
});

describe('the new entry button', () => {
  const source = {
    type: 'native',
    key: 'section:abc',
    label: 'Authors',
    data: {handle: 'authors'},
  };

  beforeEach(() => {
    creation.post.mockReset();
    creation.openSlideout.mockReset().mockResolvedValue({id: 'slideout-1'});
    creation.showError.mockReset();
    window.Craft = {
      creatableSections: [
        {
          id: 4,
          uid: 'abc',
          handle: 'authors',
          name: 'Authors',
          type: 'channel',
          sites: [2],
          canSave: true,
          entryTypes: [
            {
              uid: 'type-a',
              id: 8,
              handle: 'author',
              name: 'Author',
              icon: null,
            },
          ],
          entryTypeIdsBySite: {2: [8]},
        },
      ],
    };
  });

  afterEach(() => {
    delete window.Craft;
  });

  it('creates an entry in the section on screen and chooses it once it’s saved', async () => {
    const onSelect = vi.fn();
    const instance = controller({onSelect});
    const {host, unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();

    stub.emit!('sources-change', [source]);
    stub.emit!('source-change', source);
    stub.emit!('site-change', 2);
    await nextTick();

    const button = host.querySelector<HTMLElement>(
      '[slot="secondary-actions"] craft-button'
    );
    expect(button?.textContent?.trim()).toBe('New Authors entry');

    creation.post.mockResolvedValue({
      data: {entry: {id: 21, draftId: 5, title: null}},
    });
    button!.click();
    await vi.waitFor(() => expect(creation.openSlideout).toHaveBeenCalled());

    expect(creation.post.mock.calls[0]![1]).toEqual({
      siteId: 2,
      section: 'authors',
      type: 'author',
    });
    expect(instance.state.open).toBe(false);

    const [url, options] = creation.openSlideout.mock.calls[0]!;
    expect(new URL(url, 'https://x').searchParams.get('draftId')).toBe('5');

    options.onSaved({draft: true});
    options.onSaved({});
    options.onSaved({data: {element: {id: 21, dateDeleted: '2026-11-13'}}});
    expect(onSelect).not.toHaveBeenCalled();

    // "Save as a new entry" saves another entry than the draft
    options.onSaved({data: {element: {id: 34, title: 'Jane Austen'}}});
    expect(onSelect).toHaveBeenCalledWith(
      [expect.objectContaining({id: 34, siteId: 2, label: 'Jane Austen'})],
      {}
    );

    options.onSaved({data: {element: {id: 34, title: 'Jane Austen'}}});
    expect(onSelect).toHaveBeenCalledTimes(1);

    // Without an `onHandoff`, as relation fields open it
    expect(() => options.onClosed()).not.toThrow();

    unmount();
  });

  const rules = 'CraftCms\\Cms\\Entry\\Conditions\\';
  const viewableRule = {class: `${rules}ViewableConditionRule`, value: true};
  const condition = (rulesInGroup: object[], operator = 'and') => ({
    class: `${rules}EntryCondition`,
    conditionRules: {operator, rules: rulesInGroup},
  });

  async function openWith(options: object) {
    const instance = controller(options);
    const mounted = await mountModal(instance);
    await instance.open();
    await nextTick();

    stub.emit!('sources-change', [source]);
    stub.emit!('source-change', source);
    stub.emit!('site-change', 2);
    await nextTick();

    return {instance, ...mounted};
  }

  it.each([
    ['shows', 'only asks that entries be viewable', [viewableRule], true],
    [
      'stays away',
      'has a rule that depends on more than the section and entry type',
      [viewableRule, {class: `${rules}SlugConditionRule`, value: 'x'}],
      false,
    ],
    [
      'stays away',
      'asks for entries that aren’t viewable',
      [{...viewableRule, value: false}],
      false,
    ],
    [
      'shows',
      'only asks that entries be savable',
      [{class: `${rules}SavableConditionRule`, value: true}],
      true,
    ],
    [
      'stays away',
      'asks for entries that aren’t savable',
      [{class: `${rules}SavableConditionRule`, value: false}],
      false,
    ],
    [
      'shows',
      'allows the section’s type',
      [
        {
          class: `${rules}SectionTypeConditionRule`,
          operator: 'in',
          values: ['channel'],
        },
      ],
      true,
    ],
    [
      'stays away',
      'excludes the section',
      [
        {
          class: `${rules}SectionConditionRule`,
          operator: 'ni',
          values: ['abc'],
        },
      ],
      false,
    ],
  ])(
    '%s when the field’s selection condition %s',
    async (_verb, _case, conditionRules, shown) => {
      const {host, unmount} = await openWith({
        condition: condition(conditionRules),
      });

      expect(
        host.querySelector('[slot="secondary-actions"] craft-button') !== null
      ).toBe(shown);

      unmount();
    }
  );

  it.each([
    [
      'shows for',
      'an “or” group where one branch allows the section',
      condition(
        [
          {
            class: `${rules}SectionConditionRule`,
            operator: 'in',
            values: ['x'],
          },
          {
            class: `${rules}SectionTypeConditionRule`,
            operator: 'in',
            values: ['channel'],
          },
        ],
        'or'
      ),
      true,
    ],
    [
      'stays away for',
      'a nested group with a rule that depends on more',
      condition([
        viewableRule,
        {
          operator: 'or',
          rules: [{class: `${rules}SlugConditionRule`, value: 'x'}],
        },
      ]),
      false,
    ],
    [
      'shows for',
      'a condition given as a plain list of rules',
      {class: `${rules}EntryCondition`, conditionRules: [viewableRule]},
      true,
    ],
  ])('%s %s', async (_verb, _case, selectionCondition, shown) => {
    const {host, unmount} = await openWith({condition: selectionCondition});

    expect(
      host.querySelector('[slot="secondary-actions"] craft-button') !== null
    ).toBe(shown);

    unmount();
  });

  it('stays away when the user can’t save the section’s entries', async () => {
    window.Craft!.creatableSections[0].canSave = false;

    const {host, unmount} = await openWith({});

    expect(
      host.querySelector('[slot="secondary-actions"] craft-button')
    ).toBeNull();

    unmount();
  });

  it('stays away on a section the user can’t save entries in, even when another one can', async () => {
    const authors = window.Craft!.creatableSections[0];
    authors.canSave = false;
    window.Craft!.creatableSections.push({
      ...authors,
      id: 5,
      uid: 'def',
      handle: 'books',
      name: 'Books',
      canSave: true,
    });
    const books = {
      type: 'native',
      key: 'section:def',
      label: 'Books',
      data: {handle: 'books'},
    };

    const instance = controller();
    const {host, unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();

    stub.emit!('sources-change', [source, books]);
    stub.emit!('source-change', source);
    stub.emit!('site-change', 2);
    await nextTick();

    expect(
      host.querySelector('[slot="secondary-actions"] craft-button')
    ).toBeNull();

    stub.emit!('source-change', books);
    await nextTick();

    expect(
      host
        .querySelector('[slot="secondary-actions"] craft-button')
        ?.textContent?.trim()
    ).toBe('New Books entry');

    unmount();
  });

  it('offers only the entry types the selection condition allows', async () => {
    window.Craft!.creatableSections[0].entryTypes.push({
      uid: 'type-b',
      id: 9,
      handle: 'editor',
      name: 'Editor',
      icon: null,
    });
    window.Craft!.creatableSections[0].entryTypeIdsBySite[2].push(9);

    const {host, unmount} = await openWith({
      condition: condition([
        {
          class: `${rules}TypeConditionRule`,
          operator: 'in',
          values: ['type-b'],
        },
      ]),
    });

    creation.post.mockResolvedValue({data: {entry: {id: 21, draftId: 5}}});
    host
      .querySelector<HTMLElement>('[slot="secondary-actions"] craft-button')!
      .click();
    await vi.waitFor(() => expect(creation.openSlideout).toHaveBeenCalled());

    expect(creation.post.mock.calls[0]![1]).toMatchObject({type: 'editor'});

    unmount();
  });

  it('chooses the saved entry only once it meets the selection condition', async () => {
    const onSelect = vi.fn();
    const selectionCondition = condition([
      {class: `${rules}TypeConditionRule`, operator: 'in', values: ['type-a']},
    ]);
    const {host, unmount} = await openWith({
      onSelect,
      condition: selectionCondition,
      referenceElementId: 7,
    });

    creation.post.mockResolvedValueOnce({
      data: {entry: {id: 21, draftId: 5}},
    });
    host
      .querySelector<HTMLElement>('[slot="secondary-actions"] craft-button')!
      .click();
    await vi.waitFor(() => expect(creation.openSlideout).toHaveBeenCalled());
    const [, options] = creation.openSlideout.mock.calls[0]!;

    creation.post.mockResolvedValueOnce({data: {matches: false}});
    options.onSaved({data: {element: {id: 21, title: 'Jane Austen'}}});
    await vi.waitFor(() => expect(creation.showError).toHaveBeenCalled());

    expect(creation.post.mock.calls[1]![1]).toMatchObject({
      elementId: 21,
      siteId: 2,
      selectionCondition,
      referenceElementId: 7,
    });
    expect(creation.showError).toHaveBeenCalledWith(
      '“Jane Austen” was saved, but it can’t be selected here.'
    );
    expect(onSelect).not.toHaveBeenCalled();

    creation.post.mockResolvedValueOnce({data: {matches: true}});
    options.onSaved({data: {element: {id: 21, title: 'Jane Austen'}}});
    await vi.waitFor(() => expect(onSelect).toHaveBeenCalled());

    expect(onSelect).toHaveBeenCalledWith(
      [expect.objectContaining({id: 21, siteId: 2})],
      {}
    );

    unmount();
  });

  it('returns focus to what the field offers once the slideout closes', async () => {
    const addButton = document.createElement('button');
    let focusTarget = addButton;
    const instance = controller();
    const {host, unmount} = await mountModal(instance, {
      returnFocus: () => focusTarget,
    });
    await instance.open();
    await nextTick();

    stub.emit!('sources-change', [source]);
    stub.emit!('source-change', source);
    stub.emit!('site-change', 2);
    await nextTick();

    creation.post.mockResolvedValue({data: {entry: {id: 21, draftId: 5}}});
    host
      .querySelector<HTMLElement>('[slot="secondary-actions"] craft-button')!
      .click();
    await vi.waitFor(() => expect(creation.openSlideout).toHaveBeenCalled());

    const [, options] = creation.openSlideout.mock.calls[0]!;
    expect(options.opener).toBe(addButton);

    // Relating the entry filled the field, taking its Add button away
    const chip = document.createElement('button');
    focusTarget = chip;
    expect(options.returnFocus()).toBe(chip);

    unmount();
  });

  it('reports a failed choose and tries again on the next save', async () => {
    const onSelect = vi
      .fn()
      .mockRejectedValueOnce(new Error('render failed'))
      .mockResolvedValue(undefined);
    const instance = controller({onSelect});
    const {host, unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();

    stub.emit!('sources-change', [source]);
    stub.emit!('source-change', source);
    stub.emit!('site-change', 2);
    await nextTick();

    creation.post.mockResolvedValue({data: {entry: {id: 21, draftId: 5}}});
    host
      .querySelector<HTMLElement>('[slot="secondary-actions"] craft-button')!
      .click();
    await vi.waitFor(() => expect(creation.openSlideout).toHaveBeenCalled());
    const [, options] = creation.openSlideout.mock.calls[0]!;

    options.onSaved({data: {element: {id: 21, title: 'Jane Austen'}}});
    await vi.waitFor(() =>
      expect(creation.showError).toHaveBeenCalledWith(
        'Couldn’t select “Jane Austen”.'
      )
    );

    options.onSaved({data: {element: {id: 21, title: 'Jane Austen'}}});
    expect(onSelect).toHaveBeenCalledTimes(2);

    unmount();
  });

  it('tells the opener when it has handed off to the slideout', async () => {
    const handoffs: Array<Promise<void>> = [];
    const instance = controller();
    const {host, unmount} = await mountModal(instance, {
      onHandoff: (settled) => handoffs.push(settled),
    });
    await instance.open();
    await nextTick();

    stub.emit!('sources-change', [source]);
    stub.emit!('source-change', source);
    stub.emit!('site-change', 2);
    await nextTick();

    let closedWhenHandedOff: boolean | null = null;
    instance.on('close', () => {
      closedWhenHandedOff = handoffs.length === 1;
    });
    creation.post.mockResolvedValue({data: {entry: {id: 21, draftId: 5}}});
    host
      .querySelector<HTMLElement>('[slot="secondary-actions"] craft-button')!
      .click();
    await vi.waitFor(() => expect(creation.openSlideout).toHaveBeenCalled());

    // Told before the modal closes, as that's when openers resume
    expect(closedWhenHandedOff).toBe(true);

    let settled = false;
    void handoffs[0]!.then(() => {
      settled = true;
    });
    const [, options] = creation.openSlideout.mock.calls[0]!;
    options.onSaved({data: {element: {id: 21, title: 'Jane Austen'}}});
    await Promise.resolve();
    expect(settled).toBe(false);

    options.onClosed();
    await vi.waitFor(() => expect(settled).toBe(true));

    unmount();
  });

  it('reports a creation error in its own modal when another has been opened', async () => {
    // Each modal is its own Vue app, as `createElementSelectorModal` mounts
    // them, and the one shown last registers its message outlet last
    async function showModal() {
      const instance = controller();
      const modal = await mountModal(instance);
      await instance.open();
      await nextTick();
      stub.emit!('sources-change', [source]);
      stub.emit!('source-change', source);
      stub.emit!('site-change', 2);
      await nextTick();

      return modal;
    }

    const firstModal = await showModal();
    const secondModal = await showModal();

    creation.post.mockRejectedValue({
      response: {data: {message: 'The section is full.'}},
    });
    firstModal.host
      .querySelector<HTMLElement>('[slot="secondary-actions"] craft-button')!
      .click();

    await vi.waitFor(() =>
      expect(
        firstModal.host
          .querySelector('[slot="secondary-actions"] [role="alert"]')
          ?.textContent?.trim()
      ).toBe('The section is full.')
    );

    secondModal.unmount();
    firstModal.unmount();
  });

  it('keeps the selector open and reports the error when creating fails', async () => {
    const instance = controller();
    const {host, unmount} = await mountModal(instance);
    await instance.open();
    await nextTick();

    stub.emit!('sources-change', [source]);
    stub.emit!('source-change', source);
    stub.emit!('site-change', 2);
    await nextTick();

    creation.post.mockRejectedValue({
      response: {data: {message: 'The section is full.'}},
    });
    host
      .querySelector<HTMLElement>('[slot="secondary-actions"] craft-button')!
      .click();
    // In the modal: the page's messages are behind its dialog, out of reach
    await vi.waitFor(() =>
      expect(
        host
          .querySelector('[slot="secondary-actions"] [role="alert"]')
          ?.textContent?.trim()
      ).toBe('The section is full.')
    );
    expect(creation.showError).not.toHaveBeenCalled();

    expect(instance.state.open).toBe(true);
    expect(instance.state.busy).toBe(false);
    expect(creation.openSlideout).not.toHaveBeenCalled();

    unmount();
  });
});
