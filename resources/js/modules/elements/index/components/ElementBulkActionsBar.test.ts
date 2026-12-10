import {createApp, h, nextTick, reactive, type App} from 'vue';
import {afterEach, beforeEach, describe, expect, it, vi} from 'vite-plus/test';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import type {BulkActionItem} from '@/modules/elements/types/actions';

const messages = vi.hoisted(() => ({
  showError: vi.fn(),
  showNotice: vi.fn(),
  showSuccess: vi.fn(),
}));
vi.mock('@/modules/messages/messages', () => messages);

const actions = vi.hoisted(() => ({
  run: vi.fn(async (..._args: unknown[]) => {}),
}));
vi.mock('@craftcms/ui/actions.mjs', () => ({runAction: actions.run}));
const copyElements = vi.hoisted(() => vi.fn());
vi.mock('@/modules/elements/clipboard', () => ({copyElements}));

const BulkActionsBar = (await import('./ElementBulkActionsBar.vue')).default;
const apps: App[] = [];
const containers: HTMLElement[] = [];

beforeEach(() => {
  vi.stubGlobal('Craft', {siteId: 1});
  vi.stubGlobal(
    'fetch',
    vi.fn(async () => new Response('<svg></svg>'))
  );
});

afterEach(() => {
  apps.splice(0).forEach((app) => app.unmount());
  containers.splice(0).forEach((container) => container.remove());
  actions.run.mockClear();
  copyElements.mockClear();
  Object.values(messages).forEach((mock) => mock.mockClear());
  document.querySelector('.element-deletion-modal')?.remove();
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
});

function mount(
  action: BulkActionItem,
  listeners: Record<string, (...args: any[]) => void> = {},
  props: Record<string, unknown> = {}
) {
  const container = document.createElement('div');
  document.body.append(container);
  const app = createApp({
    render: () =>
      h(BulkActionsBar, {
        selectedIds: [11],
        actions: [action],
        elementType: 'Entry',
        source: '*',
        context: 'index',
        ...listeners,
        ...props,
      }),
  });
  app.config.compilerOptions.isCustomElement = (tag) => tag.includes('-');
  app.mount(container);
  apps.push(app);
  containers.push(container);

  return container;
}

it('lets an embedded wrapper add owner parameters at execution time', async () => {
  const perform = vi.fn(async (_item, run) => run({ownerId: 73}));
  const container = mount(
    {
      key: 'plugin\\Download',
      label: 'Download',
      action: {
        type: 'download',
        method: 'POST',
        url: '/download',
        body: {format: 'zip'},
      },
    },
    {},
    {params: {ownerId: 31, ownerSiteId: 1}, perform}
  );
  await nextTick();

  container.querySelector<HTMLElement>('craft-action-item')!.click();
  await vi.waitFor(() => expect(actions.run).toHaveBeenCalledOnce());

  expect(actions.run.mock.calls[0]![0]).toEqual({
    type: 'download',
    method: 'POST',
    url: '/download',
    body: {
      format: 'zip',
      elementType: 'Entry',
      source: '*',
      context: 'index',
      elementIds: [11],
      ownerId: 73,
      ownerSiteId: 1,
    },
  });
});

it('copies the selected nested-element metadata', async () => {
  const container = mount(
    {
      key: 'Copy',
      label: 'Copy',
      selectionAttribute: 'copyable',
      action: {type: 'event', name: 'craft:copy-elements'},
    },
    {},
    {
      selectedElements: [
        {
          id: 11,
          siteId: 2,
          entryTypeId: 9,
          ownerId: 73,
          capabilities: {copyable: true},
          cardAttributes: {
            data: {
              'field-id': 7,
              'draft-id': 5,
              'revision-id': 3,
            },
          },
        },
      ],
    }
  );
  await nextTick();
  const trigger = container.querySelector<HTMLElement>('craft-action-item')!;

  window.dispatchEvent(
    new CustomEvent('craft:copy-elements', {
      detail: {trigger, elementIds: [11], elementType: 'Entry'},
    })
  );

  expect(copyElements).toHaveBeenCalledWith([
    {
      type: 'Entry',
      id: 11,
      siteId: 2,
      ownerId: 73,
      fieldId: 7,
      draftId: 5,
      revisionId: 3,
      data: {entryTypeId: 9},
    },
  ]);
});

it('omits actions when any selected row lacks the required capability', async () => {
  const container = mount(
    {
      key: 'Delete',
      label: 'Delete',
      selectionAttribute: 'deletable',
      action: {type: 'http', url: '/delete'},
    },
    {},
    {
      selectedIds: [11, 12],
      selectedElements: [
        {id: 11, capabilities: {deletable: true}},
        {id: 12, capabilities: {deletable: false}},
      ],
    }
  );
  await nextTick();

  expect(container.querySelector('craft-action-item')).toBeNull();
});

describe('a Delete action', () => {
  const deleteItem: BulkActionItem = {
    key: 'CraftCms\\Cms\\Element\\Actions\\Delete',
    label: 'Delete',
    deletionBlockers: true,
    action: {
      type: 'http',
      method: 'POST',
      url: '/perform',
      body: {elementAction: 'Delete', hard: false},
      confirm: 'Are you sure?',
    },
  };

  function mockBlockers(blockers: unknown[]) {
    return vi.spyOn(actionClient, 'post').mockResolvedValue({
      data: {
        blockers,
        elementPreview: '<strong>Blocked</strong>',
        totalElements: 1,
        headHtml: '',
        bodyHtml: '',
      },
    } as never);
  }

  it('shows the selected elements’ deletion blockers and isn’t performed when the modal is closed', async () => {
    const post = mockBlockers([
      {summary: 'This entry is still needed.', details: null, actions: []},
    ]);
    const container = mount(deleteItem, {}, {siteId: 2});
    await nextTick();

    container.querySelector<HTMLElement>('craft-action-item')!.click();
    await vi.waitFor(() =>
      expect(document.querySelector('.edm-blocker')).not.toBeNull()
    );

    expect(post).toHaveBeenCalledWith(
      'delete-elements/deletion-blockers',
      expect.objectContaining({
        elementType: 'Entry',
        elementIds: [11],
        siteId: 2,
        hardDelete: false,
      })
    );
    expect(
      document.querySelector('.element-deletion-modal')?.textContent
    ).toContain('This entry is still needed.');

    // Close
    document.querySelector<HTMLElement>('.edm-footer craft-button')!.click();
    await vi.waitFor(() =>
      expect(document.querySelector('.element-deletion-modal')).toBeNull()
    );
    expect(actions.run).not.toHaveBeenCalled();
  });

  it('deletes the elements whose blockers were checked, even if the selection changes meanwhile', async () => {
    mockBlockers([
      {
        summary: 'The entry has authors.',
        details: null,
        actions: [{label: 'Reassign', callback: "resolve('Reassigned.')"}],
      },
    ]);
    const props = reactive({selectedIds: [11]});
    const container = mount(deleteItem, {}, props);
    await nextTick();

    container.querySelector<HTMLElement>('craft-action-item')!.click();
    await vi.waitFor(() =>
      expect(document.querySelector('.edm-actions craft-button')).not.toBeNull()
    );

    props.selectedIds = [12];
    await nextTick();
    document.querySelector<HTMLElement>('.edm-actions craft-button')!.click();
    const submit = document.querySelector<HTMLElement & {disabled: boolean}>(
      '.edm-footer craft-button[variant="danger"]'
    )!;
    await vi.waitFor(() => expect(submit.disabled).toBe(false));
    submit.click();

    await vi.waitFor(() => expect(actions.run).toHaveBeenCalledOnce());
    expect(actions.run.mock.calls[0]![0]).toMatchObject({
      body: {elementIds: [11]},
    });
  });

  it('is left out when every result is selected, as the rows that weren’t loaded can’t be checked', async () => {
    const container = mount(
      deleteItem,
      {},
      {selectedCount: 250, selectsAll: true}
    );
    await nextTick();

    expect(container.querySelector('craft-action-item')).toBeNull();
  });

  it('is performed with its confirmation when nothing blocks the deletion', async () => {
    mockBlockers([]);
    const container = mount(deleteItem);
    await nextTick();

    container.querySelector<HTMLElement>('craft-action-item')!.click();
    await vi.waitFor(() => expect(actions.run).toHaveBeenCalledOnce());

    expect(actions.run.mock.calls[0]![0]).toMatchObject({
      url: '/perform',
      confirm: 'Are you sure?',
      body: {elementAction: 'Delete', elementIds: [11]},
    });
  });
});

it('shows the message of an action that fails', async () => {
  const container = mount({
    key: 'Restore',
    label: 'Restore',
    action: {type: 'http', url: '/perform'},
  });
  await nextTick();

  container.querySelector('craft-action-item')!.dispatchEvent(
    new CustomEvent('craft-state-change', {
      bubbles: true,
      detail: {
        state: 'error',
        actionType: 'http',
        message: 'Could not restore 1 entry.',
      },
    })
  );

  expect(messages.showError).toHaveBeenCalledWith('Could not restore 1 entry.');
});

it('copies the selected element with its site ID', async () => {
  vi.stubGlobal('Craft', {siteId: 1});
  const container = mount(
    {
      key: 'Copy',
      label: 'Copy',
      selectionAttribute: 'copyable',
      action: {type: 'event', name: 'craft:copy-elements'},
    },
    {},
    {selectedElements: [{id: 11, siteId: 2, capabilities: {copyable: true}}]}
  );
  await nextTick();

  window.dispatchEvent(
    new CustomEvent('craft:copy-elements', {
      detail: {
        trigger: container.querySelector('craft-action-item'),
        elementIds: [11],
        elementType: 'Entry',
      },
    })
  );

  expect(copyElements).toHaveBeenCalledWith([
    {type: 'Entry', id: 11, siteId: 2},
  ]);
});

it('previews the selected asset', async () => {
  const PreviewFileModal = vi.fn();
  vi.stubGlobal('Craft', {PreviewFileModal});
  const container = mount({
    key: 'PreviewAsset',
    label: 'Preview file',
    bulk: false,
    action: {type: 'event', name: 'craft:preview-file'},
  });
  await nextTick();

  window.dispatchEvent(
    new CustomEvent('craft:preview-file', {
      detail: {
        trigger: container.querySelector('craft-action-item'),
        elementIds: ['11'],
        elementType: 'Asset',
      },
    })
  );

  expect(PreviewFileModal).toHaveBeenCalledWith(11);
});

it('opens a new element placed by the selected one', async () => {
  const assign = vi.fn();
  vi.stubGlobal('location', {...window.location, assign});
  const container = mount({
    key: 'new-child',
    label: 'Create a new child entry',
    bulk: false,
    action: {
      type: 'event',
      name: 'craft:new-element',
      detail: {
        url: 'https://example.com/admin/entries/blog/new?site=en',
        param: 'parentId',
      },
    },
  });
  await nextTick();

  container.querySelector('craft-action-item')!.click();

  expect(assign).toHaveBeenCalledWith(
    'https://example.com/admin/entries/blog/new?site=en&parentId=11'
  );
});

it.each(['edit', 'view'] as const)(
  'emits %s only from the bulk bar that triggered it',
  async (type) => {
    const globalAction = vi.fn();
    const eventName = `craft:${type}-element`;
    window.addEventListener(eventName, globalAction);
    const firstAction = vi.fn();
    const secondAction = vi.fn();
    const action: BulkActionItem = {
      key: type,
      label: type,
      action: {type: 'event', name: `craft:${type}-element`},
    };
    const first = mount(action, {
      [type === 'edit' ? 'onEdit' : 'onView']: firstAction,
    });
    mount(action, {[type === 'edit' ? 'onEdit' : 'onView']: secondAction});
    await nextTick();
    first.querySelector('craft-action-item')!.click();

    expect(firstAction).toHaveBeenCalledExactlyOnceWith({
      elementIds: [11],
      elementType: 'Entry',
      trigger: first.querySelector('craft-button[slot="invoker"]'),
    });
    expect(secondAction).not.toHaveBeenCalled();
    window.removeEventListener(eventName, globalAction);
    expect(globalAction).not.toHaveBeenCalled();
  }
);

it.each([
  [100, false, true],
  [101, false, false],
  [101, true, true],
])(
  'with %i selected, an action that can be queued (%s) is listed: %s',
  async (selectedCount, queueable, listed) => {
    const container = mount(
      {
        key: 'plugin\\Archive',
        label: 'Archive',
        syncLimit: 100,
        queueable,
        action: {type: 'http', url: '/perform', body: {}},
      },
      {},
      {selectedCount}
    );
    await nextTick();

    expect(container.querySelector('craft-action-item') !== null).toBe(listed);
  }
);

it('links Compare to the two selected elements in the index’s site, when their rows don’t name one', async () => {
  const container = mount(
    {
      key: 'compare',
      label: 'Compare',
      selectionAttribute: 'comparable',
      selectionCount: 2,
      action: {type: 'event', name: 'craft:compare-elements'},
    },
    {},
    {
      selectedIds: [11, 12],
      selectedElements: [
        {id: 11, capabilities: {comparable: true}},
        {id: 12, siteId: 3, capabilities: {comparable: true}},
      ],
      siteId: 2,
    }
  );
  await nextTick();

  const item = container.querySelector<HTMLElement & {href?: string}>(
    'craft-action-item'
  )!;
  const href = new URL(
    item.href ?? item.getAttribute('href')!,
    window.location.href
  );

  expect(href.pathname).toMatch(/\/compare\/11\/12$/);
  expect(href.searchParams.get('fromSiteId')).toBe('2');
  expect(href.searchParams.get('siteId')).toBe('3');
});

it.each([
  ['the same field layout', 1, 1, true],
  ['different field layouts', 1, 2, false],
  ['no field layouts', null, null, false],
  ['rows without field layout data', undefined, undefined, true],
])(
  'offers Compare only for two elements with the same field layout: %s',
  async (_case, fromLayoutId, toLayoutId, listed) => {
    const container = mount(
      {
        key: 'compare',
        label: 'Compare',
        selectionAttribute: 'comparable',
        selectionCount: 2,
        action: {type: 'event', name: 'craft:compare-elements'},
      },
      {},
      {
        selectedIds: [11, 12],
        selectedElements: [
          {
            id: 11,
            capabilities: {comparable: true},
            fieldLayoutId: fromLayoutId,
          },
          {
            id: 12,
            capabilities: {comparable: true},
            fieldLayoutId: toLayoutId,
          },
        ],
      }
    );
    await nextTick();

    expect(container.querySelector('craft-action-item') !== null).toBe(listed);
  }
);
