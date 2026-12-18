import {createApp, h, nextTick, ref} from 'vue';
import {afterEach, describe, expect, it, vi} from 'vite-plus/test';

const draggableCleanups: Array<ReturnType<typeof vi.fn>> = [];
const draggable = vi.fn((_args: {element: HTMLElement}) => {
  const cleanup = vi.fn();
  draggableCleanups.push(cleanup);

  return cleanup;
});
const monitorCleanup = vi.fn();

vi.mock('@atlaskit/pragmatic-drag-and-drop/adapter/element-adapter', () => ({
  draggable,
  dropTargetForElements: () => () => {},
  monitorForElements: () => monitorCleanup,
}));

const {useDragAndDrop} = await import('./useDragAndDrop');

type Reorder = ReturnType<typeof useDragAndDrop>;

describe('useDragAndDrop', () => {
  let app: ReturnType<typeof createApp> | undefined;
  let container: HTMLElement | undefined;

  afterEach(() => {
    app?.unmount();
    app = undefined;
    container?.remove();
    draggable.mockClear();
    draggableCleanups.length = 0;
    monitorCleanup.mockClear();
  });

  async function settle() {
    await nextTick();
    await nextTick();
  }

  it('refreshes registrations when handles and enabled state change', async () => {
    const busy = ref(false);
    let reorder!: Reorder;

    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      setup() {
        reorder = useDragAndDrop({
          getItemIds: () => ['entry'],
          onReorder: vi.fn(),
          enabled: () => !busy.value,
        });

        return () =>
          h('table', [
            h(
              'tr',
              {ref: (el) => reorder.setItemRef(el as Element, 'entry')},
              busy.value
                ? []
                : [
                    h('button', {
                      ref: (el) => reorder.setHandleRef(el as Element, 'entry'),
                    }),
                  ]
            ),
          ]);
      },
    });
    app.mount(container);
    await settle();

    const firstHandle = container.querySelector('button');
    expect(draggable).toHaveBeenCalledTimes(1);
    expect(draggable.mock.lastCall![0].element).toBe(firstHandle);

    busy.value = true;
    await settle();
    expect(draggableCleanups[0]).toHaveBeenCalledOnce();
    expect(draggable).toHaveBeenCalledTimes(1);

    busy.value = false;
    await settle();

    const replacementHandle = container.querySelector('button');
    expect(replacementHandle).not.toBe(firstHandle);
    expect(draggable).toHaveBeenCalledTimes(2);
    expect(draggable.mock.lastCall![0].element).toBe(replacementHandle);

    app.unmount();
    app = undefined;
    expect(draggableCleanups[1]).toHaveBeenCalledOnce();
    expect(monitorCleanup).toHaveBeenCalledOnce();
  });

  it('places items by the list’s ids, even ones it doesn’t render', async () => {
    let reorder!: Reorder;

    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      setup() {
        reorder = useDragAndDrop({
          getItemIds: () => ['parent', 'child', 'sibling'],
          onReorder: vi.fn(),
        });

        // Only the top-level items have elements of their own here, as with
        // nested chips.
        return () =>
          h(
            'ul',
            ['parent', 'sibling'].map((id) =>
              h('li', {
                key: id,
                ref: (el) => reorder.setItemRef(el as Element, id),
              })
            )
          );
      },
    });
    app.mount(container);
    await settle();

    expect(reorder.getPosition(0)).toBe('first');
    expect(reorder.getPosition(1)).toBe('middle');
    expect(reorder.getPosition(2)).toBe('last');
  });

  it('places a lone item as the only one', async () => {
    let reorder!: Reorder;

    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      setup() {
        reorder = useDragAndDrop({
          getItemIds: () => ['solo'],
          onReorder: vi.fn(),
        });

        return () => h('ul');
      },
    });
    app.mount(container);

    expect(reorder.getPosition(0)).toBe('only');
  });

  it('moves a tree item from the keyboard, through the drops a pointer would make', async () => {
    const levels: Record<string, number> = {x: 1, a: 1, b: 2};
    const onDrop = vi.fn();
    let reorder!: Reorder;

    container = document.createElement('div');
    document.body.append(container);
    app = createApp({
      setup() {
        reorder = useDragAndDrop({
          getItemIds: () => ['x', 'a', 'b'],
          tree: {getLevel: (id) => levels[id]!, indentPerLevel: 10, onDrop},
        });

        return () => h('ul');
      },
    });
    app.mount(container);

    const button = document.createElement('button');
    container.append(button);
    const press = (key: string) => {
      button.dispatchEvent(new KeyboardEvent('keydown', {key}));
      button.dispatchEvent(new KeyboardEvent('keyup', {key}));
    };
    reorder.startKeyboardMove({
      index: 0,
      button: button as never,
      label: 'X',
    });

    // After the last row, b, at x's own level: out past b's parent.
    press('End');
    expect(reorder.getInstruction('b')).toEqual({
      type: 'reparent',
      currentLevel: 1,
      indentPerLevel: 10,
      desiredLevel: 0,
    });
    press('ArrowRight');
    expect(reorder.getInstruction('b')).toMatchObject({type: 'reorder-below'});
    press('ArrowRight');
    expect(reorder.getInstruction('b')).toMatchObject({type: 'make-child'});
    press('ArrowRight');
    expect(reorder.getInstruction('b')).toMatchObject({type: 'make-child'});
    // Between a and its child b, x can only be a's first child.
    press('ArrowUp');
    expect(reorder.getInstruction('a')).toBeNull();
    expect(reorder.getInstruction('b')).toMatchObject({
      type: 'reorder-above',
      currentLevel: 1,
    });
    press('Enter');

    expect(onDrop).toHaveBeenCalledExactlyOnceWith('x', 'b', {
      type: 'reorder-above',
      currentLevel: 1,
      indentPerLevel: 10,
    });
    expect(reorder.getInstruction('b')).toBeNull();
  });
});
