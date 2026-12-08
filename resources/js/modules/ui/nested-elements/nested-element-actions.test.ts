import {createApp, h, nextTick, ref} from 'vue';
import {afterEach, describe, expect, it, vi} from 'vite-plus/test';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import type {NestedElement, NestedElementsManager} from './nested-elements';
import type {NestedElementOperations} from './useNestedElementOperations';
import type {Selectable} from '@/common/composables/useSelectable';
import {
  nestedElementActions,
  useNestedElementActionEvents,
  useNestedElementActions,
} from './nested-element-actions';
import {
  COPY_ACTION,
  DELETE_ACTION,
  nestedElementAction,
  nestedElement,
  standardElementAction,
} from './nested-index.fixture';

const copy = vi.hoisted(() => ({copyElements: vi.fn()}));
vi.mock('@/modules/elements/index/copy-elements', () => copy);

it('disables a row action when any selected entry lacks its capability', () => {
  const deleteAction = standardElementAction(
    DELETE_ACTION,
    'Delete',
    'deletable',
    'http'
  );
  const first = nestedElement(11, {
    actionMenuItems: [nestedElementAction(11, deleteAction)],
  });
  const permittedSecond = nestedElement(12);
  const forbiddenSecond = nestedElement(12, {
    capabilities: {
      copyable: true,
      duplicatable: true,
      deletable: false,
    },
  });
  const options = {
    element: first,
    ids: [11, 12],
    index: 0,
    count: 2,
    editable: true,
    busy: false,
    canPaste: false,
    canReorder: false,
    canAdd: () => true,
  };
  const permittedActions = nestedElementActions({
    ...options,
    selectedElements: [first, permittedSecond],
  });
  const forbiddenActions = nestedElementActions({
    ...options,
    selectedElements: [first, forbiddenSecond],
  });

  expect(permittedActions).toHaveLength(1);
  expect(
    permittedActions[0] &&
      'disabled' in permittedActions[0] &&
      permittedActions[0].disabled
  ).toBe(false);
  expect(forbiddenActions).toHaveLength(1);
  expect(
    forbiddenActions[0] &&
      'disabled' in forbiddenActions[0] &&
      forbiddenActions[0].disabled
  ).toBe(true);
});

function rowActions(
  operations: Partial<NestedElementOperations>,
  busy = false
) {
  return useNestedElementActions({
    elements: [nestedElement(11)],
    manager: {
      elementType: 'Entry',
      ownerId: 31,
      ownerSiteId: 2,
    } as NestedElementsManager,
    selection: {clear: vi.fn()} as unknown as Selectable<number>,
    operations: operations as NestedElementOperations,
    busy,
  });
}

it('checks a row’s Delete action against the owner prepared for it, and doesn’t delete when the blockers are closed', async () => {
  const post = vi.spyOn(actionClient, 'post').mockResolvedValue({
    data: {
      blockers: [
        {summary: 'This entry is still needed.', details: null, actions: []},
      ],
      elementPreview: '<strong>Blocked</strong>',
      totalElements: 1,
      headHtml: '',
      bodyHtml: '',
    },
  } as never);
  let resolveOperation!: (result: void | false) => void;
  const operation = new Promise<void | false>((resolve) => {
    resolveOperation = resolve;
  });
  const {performRow} = rowActions({
    mutate: async (run) => {
      resolveOperation(await run(77));
    },
  });

  void performRow(
    {
      ...standardElementAction(DELETE_ACTION, 'Delete', 'deletable', 'http'),
      deletionBlockers: true,
    },
    [11],
    document.body
  );
  await vi.waitFor(() =>
    expect(document.querySelector('.edm-blocker')).not.toBeNull()
  );

  expect(post).toHaveBeenCalledWith(
    'delete-elements/deletion-blockers',
    expect.objectContaining({
      elementType: 'Entry',
      elementIds: [11],
      siteId: 2,
      ownerId: 77,
    })
  );

  document.querySelector<HTMLElement>('.edm-footer craft-button')!.click();

  expect(await operation).toBe(false);
  expect(post).not.toHaveBeenCalledWith(
    expect.stringContaining('perform-action'),
    expect.anything()
  );
  document.querySelector('.element-deletion-modal')?.remove();
  post.mockRestore();
});

it('copies a row while another change is busy', async () => {
  const {performRow} = rowActions({mutate: vi.fn()}, true);

  await performRow(
    standardElementAction(COPY_ACTION, 'Copy', 'copyable', 'event'),
    [11],
    document.body
  );

  expect(copy.copyElements).toHaveBeenCalledWith(
    'Entry',
    [11],
    [expect.objectContaining({id: 11})]
  );
});

describe('useNestedElementActionEvents', () => {
  let app: ReturnType<typeof createApp> | undefined;
  let root: HTMLElement | undefined;

  afterEach(() => {
    app?.unmount();
    root?.remove();
  });

  function mount(options: {editable: boolean; busy: boolean}) {
    const editable = ref(options.editable);
    const busy = ref(options.busy);
    const handlers = {
      perform: vi.fn(),
      paste: vi.fn(),
      move: vi.fn(),
    };
    const elements = [{id: 11}, {id: 12}] as NestedElement[];

    root = document.createElement('div');
    document.body.append(root);
    app = createApp({
      setup() {
        const container = ref<HTMLElement>();
        useNestedElementActionEvents(container, {
          elements,
          actionIds: () => [11, 12],
          editable,
          busy,
          handlers,
        });

        return () => h('div', {ref: container}, [h('button')]);
      },
    });
    app.mount(root);

    return {editable, busy, handlers};
  }

  function dispatch(
    action: string,
    trigger: HTMLElement,
    item?: {
      key: string;
      label: string;
      action: {type: 'event'; name: string};
    }
  ): void {
    window.dispatchEvent(
      new CustomEvent('craft:nested-element-action', {
        detail: {action, elementId: 11, trigger, item},
      })
    );
  }

  it('scopes an action to its container and dispatches the active selection', async () => {
    const {handlers} = mount({editable: true, busy: false});
    await nextTick();

    const item = {
      key: 'Delete',
      label: 'Delete',
      action: {type: 'event' as const, name: 'test:delete'},
    };
    const trigger = root!.querySelector('button')!;
    dispatch('element-action', trigger, item);
    dispatch('element-action', document.createElement('button'), item);

    expect(handlers.perform).toHaveBeenCalledOnce();
    expect(handlers.perform).toHaveBeenCalledWith(item, [11, 12], trigger);
  });

  it.each([
    {label: 'busy', editable: true, busy: true},
    {label: 'read-only', editable: false, busy: false},
  ])(
    'allows copy while $label and blocks mutation actions',
    async (options) => {
      const {busy, editable, handlers} = mount(options);
      await nextTick();
      const trigger = root!.querySelector('button')!;
      const copy = {
        key: 'Copy',
        label: 'Copy',
        action: {type: 'event' as const, name: 'craft:copy-elements'},
      };
      const duplicate = {
        key: 'Duplicate',
        label: 'Duplicate',
        action: {type: 'event' as const, name: 'test:duplicate'},
      };

      dispatch('element-action', trigger, copy);
      dispatch('element-action', trigger, duplicate);
      dispatch('paste', trigger);
      dispatch('move-backward', trigger);

      expect(handlers.perform).toHaveBeenCalledExactlyOnceWith(
        copy,
        [11, 12],
        trigger
      );
      expect(handlers.paste).not.toHaveBeenCalled();
      expect(handlers.move).not.toHaveBeenCalled();

      busy.value = false;
      editable.value = true;
      dispatch('move-backward', trigger);

      expect(handlers.move).toHaveBeenCalledWith(0, 1);
    }
  );
});
