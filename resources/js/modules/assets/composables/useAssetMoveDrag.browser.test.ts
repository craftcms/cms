import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser/context';
import {createApp, defineComponent, h} from 'vue';
import {
  getMoveInfo,
  moveAssets,
  moveFolders,
} from '@/modules/assets/assetMover';
import {useAssetMoveDrag} from './useAssetMoveDrag';

vi.mock('@/modules/assets/assetMover', () => ({
  getMoveInfo: vi.fn(),
  isLargeMove: () => false,
  moveAssets: vi.fn(),
  moveFolders: vi.fn(),
}));
vi.mock('@/modules/messages/messages', () => ({
  showNotice: vi.fn(),
  showError: vi.fn(),
}));

let teardown: () => void;

beforeEach(() => {
  vi.mocked(getMoveInfo).mockResolvedValue({count: 1, totalSize: 1});
  vi.mocked(moveFolders).mockResolvedValue({
    movedCount: 0,
    cancelledCount: 0,
    conflictedCount: 0,
    movedFolders: [],
    movedFolderUrls: [],
  });
  vi.mocked(moveAssets).mockImplementation(async (assetIds) => ({
    movedCount: assetIds.length,
    cancelledCount: 0,
    conflictedCount: 0,
    movedAssetIds: assetIds,
  }));
});

afterEach(() => {
  teardown?.();
  document.body.innerHTML = '';
  vi.clearAllMocks();
});

/** A listing with two assets and a folder, beside a sidebar folder. */
function mount() {
  const selected = new Set<string>();
  const row = (id: string) =>
    h(
      'div',
      {
        'data-movable-item': '',
        'data-row-id': id,
        style: 'padding: 20px; inline-size: 300px',
      },
      [h('span', `Asset ${id}`), h('button', {type: 'button'}, 'Edit')]
    );
  const app = createApp(
    defineComponent({
      setup() {
        useAssetMoveDrag({
          findRow: (id: string | number) => ({id: String(id), folderId: 1}),
          clearSelection: () => selected.clear(),
          refresh: async () => {},
          captureSelection: () => {
            const before = new Set(selected);
            return () => {
              selected.clear();
              before.forEach((id) => selected.add(id));
            };
          },
          view: {
            selection: {
              selectedIds: {
                get value() {
                  return [...selected];
                },
              },
              selection: {select: (id: string) => selected.add(id)},
            },
          },
        } as never);

        return () =>
          h('div', {class: 'element-index'}, [
            h(
              'div',
              {
                'data-folder-drop-target': '',
                'data-can-move-to': '',
                'data-folder-id': '7',
                style: 'padding: 20px; inline-size: 300px',
              },
              'Sidebar folder'
            ),
            h('div', {class: 'element-index__body'}, [row('5'), row('6')]),
          ]);
      },
    })
  );
  const host = document.createElement('div');
  document.body.append(host);
  app.mount(host);
  teardown = () => app.unmount();

  return {selected};
}

const folder = () =>
  document.querySelector<HTMLElement>('[data-folder-drop-target]')!;
const rowEl = (id: string) =>
  document.querySelector<HTMLElement>(`[data-row-id="${id}"]`)!;

it('moves the grabbed row and the rest of the selection into a folder', async () => {
  const {selected} = mount();
  selected.add('6');
  await new Promise(requestAnimationFrame);

  await userEvent.dragAndDrop(rowEl('5').querySelector('span')!, folder());

  await vi.waitFor(() => expect(moveAssets).toHaveBeenCalled());
  expect(vi.mocked(moveAssets).mock.calls[0]!.slice(0, 2)).toEqual([[5, 6], 7]);
});

it('doesn’t start a drag from a button within a row', async () => {
  mount();
  await new Promise(requestAnimationFrame);

  await userEvent.dragAndDrop(rowEl('5').querySelector('button')!, folder());

  await new Promise((resolve) => setTimeout(resolve, 100));
  expect(getMoveInfo).not.toHaveBeenCalled();
  expect(moveAssets).not.toHaveBeenCalled();
});
