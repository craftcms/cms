import {createApp, effectScope, h, nextTick, type App} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import type {ContentIndexData} from '@/modules/elements/index/composables/useContentIndexData';
import ElementIndex from '@/modules/elements/index/components/ElementIndex.vue';
import {indexData} from '@/modules/elements/index/fixtures/indexData';
import {prefixedKey} from '@/common/composables/useStorage';
import {useModalElementIndex} from './useModalElementIndex';

const post = vi.hoisted(() => vi.fn());

vi.mock('@craftcms/ui', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@craftcms/ui')>()),
  actionClient: {post},
}));
vi.mock('@/modules/elements/index/components/ElementIndexToolbar.vue', () => ({
  default: {render: () => null},
}));
vi.mock('@inertiajs/vue3', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@inertiajs/vue3')>()),
  usePage: () => ({props: {readOnly: false}}),
}));

const volume = {type: 'native', key: 'volume:abc', label: 'Uploads'};
const otherVolume = {type: 'native', key: 'volume:def', label: 'Documents'};

function assetsData(overrides: Partial<ContentIndexData> = {}) {
  return indexData(undefined, {
    elementType: 'Asset',
    source: volume,
    sources: [volume, otherVolume],
    data: [
      {id: 'folder:7', label: 'Photos', isFolder: true, folderId: 7},
      {id: 12, label: 'cat.jpg'},
    ],
    ...overrides,
  } as Partial<ContentIndexData>);
}

let scope: ReturnType<typeof effectScope>;

function mountIndex(
  initial = assetsData(),
  params: Record<string, unknown> = {elementType: 'Asset'}
) {
  scope = effectScope();

  return scope.run(() =>
    useModalElementIndex({
      action: 'element-selector-modals/body',
      initial,
      params,
    })
  )!;
}

/** The query of the latest index request. */
function lastQuery(): Record<string, unknown> {
  return post.mock.lastCall?.[1] as Record<string, unknown>;
}

function folderRow(index: ReturnType<typeof mountIndex>) {
  return index.view.elementIndex.data[0]!;
}

function click(target: Element, init: MouseEventInit = {}) {
  const event = new MouseEvent('click', {
    bubbles: true,
    cancelable: true,
    ...init,
  });
  Object.defineProperty(event, 'target', {value: target});

  return event;
}

/** Double-clicks `target` inside `item`, returning what `onDblClick` said. */
function dblClick(
  index: ReturnType<typeof mountIndex>,
  row: (typeof index.view.elementIndex.data)[number],
  target?: HTMLElement
) {
  const item = document.createElement('li');
  item.append(target ?? document.createElement('span'));
  let handled: boolean | undefined;
  let prevented = false;
  item.addEventListener(
    'dblclick',
    (event) => {
      handled = index.itemBehavior.onDblClick?.(row, event as MouseEvent);
      prevented = event.defaultPrevented;
    },
    {once: true}
  );
  item.firstElementChild!.dispatchEvent(
    new MouseEvent('dblclick', {bubbles: true, cancelable: true})
  );

  return {handled, prevented};
}

beforeEach(() => {
  vi.stubGlobal('Craft', {systemUid: 'test'});
  post.mockResolvedValue({data: {props: assetsData()}});
});

afterEach(() => {
  scope?.stop();
  post.mockReset();
  vi.unstubAllGlobals();
});

it('marks folder rows, so a double-click on one isn’t taken as a choice', () => {
  const index = mountIndex();

  expect(index.itemBehavior.attrs?.(folderRow(index))).toEqual({
    'data-is-folder': '',
  });
  expect(
    index.itemBehavior.attrs?.(index.view.elementIndex.data[1]!)
  ).toBeUndefined();
});

describe('opening a folder', () => {
  // Only its title link opens it. Folders can't be selected either, so a click
  // anywhere else on the row does nothing.
  it('ignores a click elsewhere on its row', () => {
    const index = mountIndex();

    const handled = index.itemBehavior.onClick?.(
      folderRow(index),
      click(document.createElement('td'))
    );

    expect(handled).toBe(true);
    expect(post).not.toHaveBeenCalled();
  });

  it('opens it in place when its title link is clicked', () => {
    const index = mountIndex();
    const link = document.createElement('a');
    link.setAttribute('data-folder-link', '');
    const event = click(link);

    index.itemBehavior.onClick?.(folderRow(index), event);

    expect(event.defaultPrevented).toBe(true);
    expect(lastQuery()).toMatchObject({folderId: 7});
  });

  it('leaves a modified click on its title link to the browser', () => {
    const index = mountIndex();
    const link = document.createElement('a');
    link.setAttribute('data-folder-link', '');
    const event = click(link, {metaKey: true});

    const handled = index.itemBehavior.onClick?.(folderRow(index), event);

    expect(handled).toBe(true);
    expect(event.defaultPrevented).toBe(false);
    expect(post).not.toHaveBeenCalled();
  });

  it('opens it with Enter', () => {
    const index = mountIndex();
    const event = new KeyboardEvent('keydown', {
      key: 'Enter',
      cancelable: true,
    });

    const handled = index.itemBehavior.onKeydown?.(folderRow(index), event);

    expect(handled).toBe(true);
    expect(event.defaultPrevented).toBe(true);
    expect(lastQuery()).toMatchObject({folderId: 7});
  });

  it('neither opens nor selects it with Space', () => {
    const index = mountIndex();
    const event = new KeyboardEvent('keydown', {key: ' ', cancelable: true});

    const handled = index.itemBehavior.onKeydown?.(folderRow(index), event);

    expect(handled).toBe(true);
    expect(post).not.toHaveBeenCalled();
  });

  it('clears the selection made in the listing it leaves', () => {
    const index = mountIndex();
    index.view.table.getRowModel().rows[1]!.toggleSelected(true);

    index.openFolder(7);

    expect(index.view.selection.selectedIds.value).toEqual([]);
  });

  it('leaves clicks on assets to the selection', () => {
    const index = mountIndex();

    expect(
      index.itemBehavior.onClick?.(
        index.view.elementIndex.data[1]!,
        click(document.createElement('td'))
      )
    ).toBe(false);
    expect(post).not.toHaveBeenCalled();
  });
});

describe('double-clicking', () => {
  it('selects an asset and lets the double-click through, to choose it', () => {
    const index = mountIndex();

    expect(dblClick(index, index.view.elementIndex.data[1]!)).toEqual({
      handled: false,
      prevented: false,
    });
    expect(index.view.selection.selectedIds.value).toEqual([12]);
  });

  it('keeps an asset its clicks already selected', () => {
    const index = mountIndex();
    index.view.table.getRowModel().rows[1]!.toggleSelected(true);

    dblClick(index, index.view.elementIndex.data[1]!);

    expect(index.view.selection.selectedIds.value).toEqual([12]);
  });

  it('opens a folder instead of choosing it', () => {
    const index = mountIndex();

    expect(dblClick(index, folderRow(index))).toEqual({
      handled: true,
      prevented: true,
    });
    expect(lastQuery()).toMatchObject({folderId: 7});
  });

  it('chooses nothing from a disabled asset', () => {
    scope = effectScope();
    const index = scope.run(() =>
      useModalElementIndex({
        action: 'element-selector-modals/body',
        initial: assetsData(),
        params: {elementType: 'Asset'},
        disabledElementIds: () => [12],
      })
    )!;

    expect(dblClick(index, index.view.elementIndex.data[1]!).handled).toBe(
      true
    );
    expect(index.view.selection.selectedIds.value).toEqual([]);
  });

  it('selects nothing when read-only', () => {
    scope = effectScope();
    const index = scope.run(() =>
      useModalElementIndex({
        action: 'element-selector-modals/body',
        initial: assetsData(),
        params: {elementType: 'Asset'},
        readOnly: true,
      })
    )!;

    expect(dblClick(index, index.view.elementIndex.data[1]!).handled).toBe(
      true
    );
    expect(index.view.selection.selectedIds.value).toEqual([]);
  });

  it('saves its view settings under the storage key it is given', () => {
    localStorage.clear();
    scope = effectScope();
    scope.run(() =>
      useModalElementIndex({
        action: 'element-selector-modals/body',
        initial: assetsData(),
        params: {elementType: 'Asset'},
        storageKey: 'commerce-user-completed-orders',
      })
    );

    expect(
      localStorage.getItem(prefixedKey('commerce-user-completed-orders'))
    ).not.toBeNull();
  });

  it('reports a failed request to onError', async () => {
    const onError = vi.fn();
    const failure = new Error('offline');
    post.mockRejectedValueOnce(failure);
    scope = effectScope();
    const index = scope.run(() =>
      useModalElementIndex({
        action: 'element-selector-modals/body',
        initial: assetsData(),
        params: {elementType: 'Asset'},
        onError,
      })
    )!;

    await index.visitor.visit({});

    expect(onError).toHaveBeenCalledWith(failure);
  });

  it('chooses nothing from a control inside an asset', () => {
    const index = mountIndex();

    expect(
      dblClick(
        index,
        index.view.elementIndex.data[1]!,
        document.createElement('button')
      ).handled
    ).toBe(true);
    expect(index.view.selection.selectedIds.value).toEqual([]);
  });
});

describe('switching sources', () => {
  it('pages the new source by its own total', async () => {
    const pagination = (total: number) => ({
      total,
      per_page: 50,
      current_page: 1,
      last_page: Math.ceil(total / 50),
      next_page_url: null,
      prev_page_url: null,
      from: 1,
      to: Math.min(total, 50),
    });
    const index = mountIndex(
      assetsData({pagination: pagination(58)} as Partial<ContentIndexData>)
    );
    expect(index.view.table.getPageCount()).toBe(2);

    post.mockResolvedValue({
      data: {
        props: assetsData({
          source: otherVolume,
          pagination: pagination(6),
        } as Partial<ContentIndexData>),
      },
    });
    index.changeSource(otherVolume.key);
    await vi.waitFor(() =>
      expect(index.view.elementIndex.source?.key).toBe(otherVolume.key)
    );

    expect(index.view.table.getPageCount()).toBe(1);
  });

  it('marks the chosen source active before its listing loads', async () => {
    const index = mountIndex();
    post.mockReturnValue(new Promise(() => {}));

    index.changeSource(otherVolume.key);

    expect(index.activeSourceKey.value).toBe(otherVolume.key);
    expect(index.view.elementIndex.source?.key).toBe(volume.key);
  });
});

describe('leaving a folder', () => {
  async function openPhotos(index: ReturnType<typeof mountIndex>) {
    index.openFolder(7);
    await nextTick();
    await Promise.resolve();
  }

  it('drops the folder when switching to another volume', async () => {
    const index = mountIndex();
    await openPhotos(index);

    index.changeSource(otherVolume.key);

    expect(lastQuery()).toMatchObject({source: otherVolume.key});
    expect(lastQuery()).not.toHaveProperty('folderId');
  });

  // Such as an Assets field's upload location within its volume.
  it('goes back to the volume’s root from the folder the modal opened in', async () => {
    // Requested by its path, which the sidebar lists by the source's own key
    const index = mountIndex(assetsData(), {
      elementType: 'Asset',
      source: `volume:xyz/${volume.key}`,
      folderId: 5,
    });

    expect(index.activeSourceKey.value).toBe(volume.key);

    // Any request made before leaving it, such as reaching into subfolders
    index.setIncludeSubfolders(true);
    expect(lastQuery()).toMatchObject({
      source: `volume:xyz/${volume.key}`,
      folderId: 5,
    });

    index.changeSource(volume.key);
    expect(lastQuery()).toMatchObject({source: volume.key});
    expect(lastQuery()).not.toHaveProperty('folderId');
  });

  it('goes back to the volume’s root when its source is chosen again', async () => {
    const index = mountIndex();
    await openPhotos(index);
    post.mockClear();

    index.changeSource(volume.key);

    expect(lastQuery()).toMatchObject({source: volume.key});
    expect(lastQuery()).not.toHaveProperty('folderId');
  });
});

describe('picking folders', () => {
  function mountFolderPicker(disabledFolderIds: number[] = []) {
    scope = effectScope();

    return scope.run(() =>
      useModalElementIndex({
        action: 'element-selector-modals/body',
        initial: assetsData({
          data: [
            {id: 'folder:7', label: 'Photos', isFolder: true, folderId: 7},
            {id: 'folder:8', label: 'Video', isFolder: true, folderId: 8},
          ],
        } as Partial<ContentIndexData>),
        params: {elementType: 'Asset'},
        selectFolders: true,
        disabledFolderIds: () => disabledFolderIds,
      })
    )!;
  }

  it('makes folders selectable, bar the disabled ones, and hands back their folder ids', async () => {
    const index = mountFolderPicker([8]);
    const [photos, video] = index.view.table.getRowModel().rows;

    expect(photos!.getCanSelect()).toBe(true);
    expect(video!.getCanSelect()).toBe(false);

    photos!.toggleSelected(true);
    await nextTick();

    expect(index.selectedElements.value).toEqual([
      expect.objectContaining({id: 7, folderId: 7}),
    ]);
  });

  it('selects one folder at a time', async () => {
    const index = mountFolderPicker();
    const [photos, video] = index.view.table.getRowModel().rows;

    photos!.toggleSelected(true);
    video!.toggleSelected(true);
    await nextTick();

    expect(index.selectedElements.value.map(({folderId}) => folderId)).toEqual([
      8,
    ]);
  });

  it('leaves a click elsewhere on a folder row to the selection', () => {
    const index = mountFolderPicker();
    const row = document.createElement('div');

    expect(index.itemBehavior.onClick?.(folderRow(index), click(row))).toBe(
      false
    );
  });

  it('still opens a folder from its title link', () => {
    const index = mountFolderPicker();
    const link = document.createElement('a');
    link.setAttribute('data-folder-link', '');

    expect(index.itemBehavior.onClick?.(folderRow(index), click(link))).toBe(
      true
    );
    expect(lastQuery()).toMatchObject({folderId: 7});
  });
});

describe('searching subfolders', () => {
  const searching = {
    search: 'cat',
    canSearchSubfolders: true,
  } as Partial<ContentIndexData>;

  it('is offered when the server says a search or filters can reach subfolders', () => {
    expect(mountIndex().canSearchSubfolders.value).toBe(false);
    scope.stop();
    expect(
      mountIndex(assetsData({search: 'cat'})).canSearchSubfolders.value
    ).toBe(false);
    scope.stop();
    expect(mountIndex(assetsData(searching)).canSearchSubfolders.value).toBe(
      true
    );
    scope.stop();
    // Filters, without a search
    expect(
      mountIndex(
        assetsData({canSearchSubfolders: true} as Partial<ContentIndexData>)
      ).canSearchSubfolders.value
    ).toBe(true);
  });

  it('asks for subfolders’ assets, and stops asking once it’s turned off', async () => {
    const index = mountIndex(assetsData(searching));

    index.setIncludeSubfolders(true);
    await vi.waitFor(() =>
      expect(lastQuery()).toMatchObject({search: 'cat', includeSubfolders: 1})
    );

    index.setIncludeSubfolders(false);
    await vi.waitFor(() => expect(post).toHaveBeenCalledTimes(2));
    expect(lastQuery()).not.toHaveProperty('includeSubfolders');
  });
});

describe('structure sources', () => {
  let app: App | undefined;
  let host: HTMLElement | undefined;

  afterEach(() => {
    app?.unmount();
    host?.remove();
    localStorage.clear();
  });

  it('nests children under their parent', async () => {
    vi.stubGlobal(
      'fetch',
      vi.fn(async () => new Response('<svg></svg>'))
    );
    const section = {
      type: 'native',
      key: 'section:abc',
      label: 'Pages',
      structureId: 1,
    };
    const initial = indexData(undefined, {
      source: section,
      sources: [section],
      sites: [],
      actions: [],
      viewState: {mode: 'structure'},
      viewModes: [
        {mode: 'structure', title: 'Structure', icon: 'structure'},
        {mode: 'table', title: 'Table', icon: 'table'},
      ],
      structure: {id: 1, editable: false, maxLevels: null},
      data: [
        {id: 1, label: 'About', title: 'About', level: 1, hasDescendants: true},
        {id: 2, label: 'Team', title: 'Team', level: 2, hasDescendants: false},
      ],
    } as Partial<ContentIndexData>);
    post.mockResolvedValue({data: {props: initial}});
    host = document.createElement('div');
    document.body.append(host);
    app = createApp({
      setup() {
        const index = useModalElementIndex({
          action: 'element-selector-modals/body',
          initial,
          params: {elementType: 'Entry'},
        });
        return () =>
          h(ElementIndex, {view: index.view, itemBehavior: index.itemBehavior});
      },
    });
    app.mount(host);
    await nextTick();

    const rows = host.querySelectorAll<HTMLElement>('tr.cp-table-row');
    expect(rows[0]!.style.getPropertyValue('--structure-level')).toBe('1');
    expect(rows[1]!.style.getPropertyValue('--structure-level')).toBe('2');
    expect(rows[0]!.querySelector('.cp-table-structure-toggle')).not.toBeNull();
  });

  // https://github.com/craftcms/cms/issues/1847
  describe('with a branch limit', () => {
    const tree = [
      ['Food', 1],
      ['Fruit', 2],
      ['Apple', 3],
      ['Gala', 4],
      ['Fuji', 4],
      ['Banana', 3],
      ['Cavendish', 4],
      ['Veg', 2],
      ['Drinks', 1],
      ['Tea', 2],
    ] as const;

    /** The tree's rows, with the structure bounds the server sends. */
    const rows = (() => {
      let bound = 0;
      const out = tree.map(([label, level], i) => ({
        id: i + 1,
        label,
        title: label,
        level,
        lft: 0,
        rgt: 0,
        hasDescendants: (tree[i + 1]?.[1] ?? 0) > level,
      }));
      const open: typeof out = [];

      for (const row of out) {
        while (open.length && open.at(-1)!.level >= row.level) {
          open.pop()!.rgt = ++bound;
        }
        row.lft = ++bound;
        open.push(row);
      }
      while (open.length) {
        open.pop()!.rgt = ++bound;
      }

      return out;
    })();

    function mountTree(
      branchLimit: number | null,
      {
        branchElementIds = () => [],
        disabledElementIds = () => [],
        selectAncestors = false,
        multiSelect,
        mode = 'structure',
        hidden = [],
        bounds = true,
      }: {
        branchElementIds?: () => number[];
        disabledElementIds?: () => number[];
        selectAncestors?: boolean;
        multiSelect?: boolean;
        mode?: string;
        /** Whether rows carry their structure bounds. */
        bounds?: boolean;
        /** Rows a selectable-entries condition leaves out. */
        hidden?: string[];
      } = {}
    ) {
      const section = {
        type: 'native',
        key: 'section:abc',
        label: 'Topics',
        structureId: 1,
      };
      scope = effectScope();
      const index = scope.run(() =>
        useModalElementIndex({
          action: 'element-selector-modals/body',
          initial: indexData(undefined, {
            source: section,
            sources: [section],
            viewState: {mode},
            viewModes: [
              {mode: 'structure', title: 'Structure', icon: 'structure'},
              {mode: 'table', title: 'Table', icon: 'table'},
            ],
            structure: {id: 1, editable: false, maxLevels: null},
            data: rows
              .filter(({label}) => !hidden.includes(label))
              .map(({lft, rgt, ...row}) => (bounds ? {...row, lft, rgt} : row)),
          } as Partial<ContentIndexData>),
          params: {elementType: 'Entry'},
          branchLimit: () => branchLimit,
          branchElementIds,
          disabledElementIds,
          selectAncestors: () => selectAncestors,
          multiSelect,
        })
      )!;

      const row = (label: string) =>
        index.view.table
          .getRowModel()
          .rows.find(({original}) => original.label === label)!;

      return {
        index,
        /** Checks or unchecks a row as clicking it would. */
        toggle: async (label: string, checked: boolean, shiftKey = false) => {
          index.view.selection.selectRow(row(label), {checked, shiftKey});
          await nextTick();
          await nextTick();
        },
        /** The rows that can't be selected right now. */
        disabled: () =>
          index.view.table
            .getRowModel()
            .rows.filter((r) => !r.getCanSelect())
            .map(({original}) => original.label),
        selected: () =>
          index.selectedElements.value.map(({id}) => tree[id - 1]![0]).sort(),
        /** The rows marked to fade, as they can't be chosen. */
        faded: () =>
          index.view.elementIndex.data
            .filter(
              (r) => index.itemBehavior.attrs?.(r)?.['data-unselectable'] === ''
            )
            .map(({label}) => label),
      };
    }

    it.each([
      ['their structure bounds', true],
      ['their levels alone', false],
    ])(
      'keeps rows along the selected branch selectable, at every level, going by %s',
      async (_, bounds) => {
        const {toggle, disabled} = mountTree(1, {bounds});
        expect(disabled()).toEqual([]);

        // A level-2 choice: both level-3 children stay open, other branches close
        await toggle('Fruit', true);
        expect(disabled()).toEqual(['Veg', 'Drinks', 'Tea']);

        // A level-3 choice: its sibling's branch closes, its level-4 children stay open
        await toggle('Apple', true);
        expect(disabled()).toEqual([
          'Banana',
          'Cavendish',
          'Veg',
          'Drinks',
          'Tea',
        ]);

        await toggle('Gala', true);
        expect(disabled()).toEqual([
          'Fuji',
          'Banana',
          'Cavendish',
          'Veg',
          'Drinks',
          'Tea',
        ]);

        // Unchecking gives back each earlier state
        await toggle('Gala', false);
        expect(disabled()).toEqual([
          'Banana',
          'Cavendish',
          'Veg',
          'Drinks',
          'Tea',
        ]);
        await toggle('Apple', false);
        expect(disabled()).toEqual(['Veg', 'Drinks', 'Tea']);
        await toggle('Fruit', false);
        expect(disabled()).toEqual([]);
      }
    );

    it('keeps other branches selectable until the limit is reached', async () => {
      const {toggle, disabled} = mountTree(2);

      await toggle('Apple', true);
      expect(disabled()).toEqual([]);

      await toggle('Drinks', true);
      expect(disabled()).toEqual(['Banana', 'Cavendish', 'Veg']);
    });

    it('counts related elements toward the limit', async () => {
      let related = [4];
      const {toggle, disabled} = mountTree(2, {
        branchElementIds: () => related,
      });

      await toggle('Banana', true);
      expect(disabled()).toContain('Drinks');
      expect(disabled()).not.toContain('Cavendish');

      // Read afresh, as a reused modal's relations change
      related = [];
      await toggle('Banana', false);
      await toggle('Banana', true);
      expect(disabled()).not.toContain('Drinks');
    });

    it('keeps related elements’ branches when trimming a select-all', async () => {
      // Tea's branch is taken, so the select-all keeps one more: Food's
      const {index, selected} = mountTree(2, {branchElementIds: () => [10]});

      index.view.table.toggleAllRowsSelected(true);
      await nextTick();
      await nextTick();

      expect(selected()).toEqual(['Apple', 'Food', 'Fruit', 'Gala']);
    });

    it('tells branches apart when a condition hides the row between them', async () => {
      // Without Banana, Cavendish follows Apple one level down, but it's in Banana's branch
      const {toggle, disabled} = mountTree(1, {hidden: ['Banana']});

      await toggle('Apple', true);
      expect(disabled()).toContain('Cavendish');
      expect(disabled()).not.toContain('Gala');
    });

    it('trims a select-all to the branches that fit, as the field would', async () => {
      const {index, selected} = mountTree(1);

      index.view.table.toggleAllRowsSelected(true);
      await nextTick();
      await nextTick();

      expect(selected()).toEqual(['Apple', 'Food', 'Fruit', 'Gala']);
    });

    it('fades the rows that can’t be chosen', async () => {
      const {toggle, faded} = mountTree(1, {disabledElementIds: () => [10]});
      expect(faded()).toEqual(['Tea']);

      await toggle('Fruit', true);
      expect(faded()).toEqual(['Veg', 'Drinks', 'Tea']);
    });

    describe('selecting ancestors', () => {
      it('selects a row’s ancestors with it', async () => {
        const {toggle, selected} = mountTree(null, {selectAncestors: true});

        await toggle('Gala', true);
        expect(selected()).toEqual(['Apple', 'Food', 'Fruit', 'Gala']);

        // A second branch brings only the ancestors it doesn't share
        await toggle('Cavendish', true);
        expect(selected()).toEqual([
          'Apple',
          'Banana',
          'Cavendish',
          'Food',
          'Fruit',
          'Gala',
        ]);
      });

      it('deselects a row’s descendants with it, which would bring it back', async () => {
        const {toggle, selected} = mountTree(null, {selectAncestors: true});

        await toggle('Gala', true);
        await toggle('Tea', true);
        await toggle('Fruit', false);
        expect(selected()).toEqual(['Drinks', 'Food', 'Tea']);
      });

      it('goes by structure bounds when a condition hides the row between branches', async () => {
        // Without Banana, Cavendish follows Apple one level down, but it's in Banana's branch
        const {toggle, selected} = mountTree(null, {
          selectAncestors: true,
          hidden: ['Banana'],
        });

        await toggle('Cavendish', true);
        expect(selected()).toEqual(['Cavendish', 'Food', 'Fruit']);

        await toggle('Apple', true);
        await toggle('Apple', false);
        expect(selected()).toEqual(['Cavendish', 'Food', 'Fruit']);
      });

      it('goes by levels without structure bounds', async () => {
        const {toggle, selected} = mountTree(null, {
          selectAncestors: true,
          bounds: false,
        });

        await toggle('Gala', true);
        expect(selected()).toEqual(['Apple', 'Food', 'Fruit', 'Gala']);
        await toggle('Fruit', false);
        expect(selected()).toEqual(['Food']);
      });

      it('keeps the ancestors a Shift-click range leaves out', async () => {
        const {toggle, selected} = mountTree(null, {selectAncestors: true});

        await toggle('Apple', true);
        await toggle('Fuji', true, true);
        expect(selected()).toEqual(['Apple', 'Food', 'Fruit', 'Fuji', 'Gala']);
      });

      it('keeps the selection when a Shift-click range narrows it', async () => {
        const {toggle, selected} = mountTree(null, {selectAncestors: true});

        await toggle('Gala', true);
        await toggle('Apple', true, true);
        expect(selected()).toEqual(['Apple', 'Food', 'Fruit', 'Gala']);
      });

      it('leaves an ancestor that’s already related alone', async () => {
        const {toggle, selected} = mountTree(null, {
          selectAncestors: true,
          disabledElementIds: () => [1],
        });

        await toggle('Apple', true);
        expect(selected()).toEqual(['Apple', 'Fruit']);
      });

      it('keeps within the branch limit', async () => {
        const {toggle, selected, disabled} = mountTree(1, {
          selectAncestors: true,
        });

        await toggle('Gala', true);
        expect(selected()).toEqual(['Apple', 'Food', 'Fruit', 'Gala']);
        expect(disabled()).toEqual([
          'Fuji',
          'Banana',
          'Cavendish',
          'Veg',
          'Drinks',
          'Tea',
        ]);
      });

      it('isn’t done unless asked', async () => {
        const {toggle, selected} = mountTree(null);

        await toggle('Gala', true);
        expect(selected()).toEqual(['Gala']);
      });
    });

    it('selects one row at a time when it can’t select more', async () => {
      // A replacement, say, with room for two branches
      const {toggle, selected} = mountTree(2, {multiSelect: false});

      await toggle('Gala', true);
      await toggle('Fuji', true);
      expect(selected()).toEqual(['Fuji']);
    });

    it('lets a single choice move to another branch, since it replaces the last', async () => {
      const {toggle, disabled, selected} = mountTree(1, {multiSelect: false});

      await toggle('Gala', true);
      expect(disabled()).toEqual([]);

      await toggle('Tea', true);
      expect(selected()).toEqual(['Tea']);
    });

    it('leaves a flat listing alone, which can’t show which rows share a branch', async () => {
      const {toggle, disabled} = mountTree(1, {mode: 'table'});

      await toggle('Fruit', true);
      expect(disabled()).toEqual([]);
    });
  });
});
