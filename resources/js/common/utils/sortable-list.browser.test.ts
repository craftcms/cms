import {afterEach, expect, it, vi} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser/context';
import {SortableList} from './sortable-list';

let sortable: SortableList | null = null;

afterEach(() => {
  sortable?.destroy();
  sortable = null;
  document.body.innerHTML = '';
});

it('drops an item in the closest slot when it’s let go past the items', async () => {
  document.body.innerHTML = `
    <style>.cp-drag-lifted { display: none !important; } .cp-drag-helper { position: fixed; inset: 0 auto auto 0; }</style>
    <ul style="display: grid; gap: 24px; padding: 0 0 80px; margin: 0; list-style: none">
      <li data-name="Alpha" style="block-size: 40px"><span class="handle">Alpha</span></li>
      <li data-name="Bravo" style="block-size: 40px"><span class="handle">Bravo</span></li>
      <li data-name="Charlie" style="block-size: 40px"><span class="handle">Charlie</span></li>
    </ul>
  `;
  const list = document.querySelector<HTMLElement>('ul')!;
  const onSort = vi.fn();
  sortable = new SortableList({
    list,
    getItems: () => Array.from(list.querySelectorAll('li')),
    handle: '.handle',
    onSort,
  });

  // Below Charlie, in the list's padding, which isn't any item.
  await userEvent.dragAndDrop(list.querySelector('.handle')!, list, {
    targetPosition: {x: 20, y: list.offsetHeight - 20},
  });

  expect(
    Array.from(list.querySelectorAll('li'), (li) => li.dataset.name)
  ).toEqual(['Bravo', 'Charlie', 'Alpha']);
  expect(onSort).toHaveBeenCalledOnce();
});
