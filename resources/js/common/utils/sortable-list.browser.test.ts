import '../../../css/cp.css';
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

it.each([
  {
    item: 'border: 1px solid; box-sizing: border-box',
    inner: 'display: inline-block; inline-size: 100px',
    width: 400,
  },
  {item: '', inner: 'display: inline-block; inline-size: 100px', width: 100},
])(
  'draws the drop line as wide as what an item draws ($width px)',
  async ({item, inner, width}) => {
    await import('@craftcms/ui/components/reorder-button/reorder-button');
    const {userEvent: user} = await import('vite-plus/test/browser');
    const row = (name: string) =>
      `<li data-name="${name}" style="${item}"><span style="${inner}"><craft-reorder-button></craft-reorder-button>${name}</span></li>`;
    document.body.innerHTML = `
      <ul style="display: grid; gap: 24px; inline-size: 400px; padding: 0; margin: 0; list-style: none">
        ${row('Alpha')}${row('Bravo')}${row('Charlie')}
      </ul>
    `;
    const list = document.querySelector<HTMLElement>('ul')!;
    sortable = new SortableList({
      list,
      getItems: () => Array.from(list.querySelectorAll('li')),
      handle: 'craft-reorder-button',
      onSort: () => {},
    });
    const button = list.querySelector<any>('craft-reorder-button')!;
    await button.updateComplete;
    button.focus();

    sortable.startKeyboardMove(list.querySelector('li')!, button);
    await user.keyboard('{ArrowDown}{ArrowDown}');

    const line = document.querySelector<HTMLElement>('.cp-drop-line')!;
    // The line overhangs the item's start by half its ring.
    expect(
      line.getBoundingClientRect().width - line.offsetHeight / 2
    ).toBeCloseTo(width, 0);
    await user.keyboard('{Escape}');
  }
);
