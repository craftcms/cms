import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import type CraftReorderButton from '@craftcms/ui/components/reorder-button/reorder-button';
import {announce} from '@/common/announcer';
import {SortableList} from './sortable-list';

vi.mock('@/common/announcer', () => ({announce: vi.fn()}));

let container: HTMLElement;

beforeEach(() => {
  const item = (name: string) =>
    `<li data-name="${name}"><craft-reorder-button></craft-reorder-button></li>`;
  container = document.createElement('div');
  container.innerHTML = `
    <ul data-list="Content">${item('Alpha')}${item('Bravo')}<li class="end"></li></ul>
    <ul data-list="Media">${item('Charlie')}<li class="end"></li></ul>
  `;
  document.body.append(container);
});

afterEach(() => {
  container.remove();
  vi.mocked(announce).mockClear();
});

it('moves an item from the keyboard into the end of another list', () => {
  const onSort = vi.fn();
  const sortable = new SortableList({
    list: container,
    getItems: () => Array.from(container.querySelectorAll('li')),
    handle: 'craft-reorder-button',
    getLabel: (li) => li.dataset.name!,
    lists: {
      isEnd: (li) => li.classList.contains('end'),
      getLabel: (end) => end.parentElement!.dataset.list!,
    },
    onSort,
  });
  const alpha = container.querySelector<HTMLElement>('[data-name="Alpha"]')!;
  const button = alpha.querySelector<CraftReorderButton>(
    'craft-reorder-button'
  )!;
  const press = (key: string) => {
    button.dispatchEvent(new KeyboardEvent('keydown', {key}));
    button.dispatchEvent(new KeyboardEvent('keyup', {key}));
  };

  sortable.startKeyboardMove(alpha, button);
  press('ArrowDown');
  press('ArrowDown');
  // The end items don't count as positions.
  expect(vi.mocked(announce).mock.lastCall?.[0]).toBe(
    'Position 1 of 2 in Media'
  );
  // Past Media's end item is outside every list.
  press('End');
  press('Enter');

  const names = (list: string) =>
    Array.from(
      container.querySelectorAll<HTMLElement>(
        `[data-list="${list}"] > li:not(.end)`
      ),
      (li) => li.dataset.name
    );
  expect(names('Content')).toEqual(['Bravo']);
  expect(names('Media')).toEqual(['Charlie', 'Alpha']);
  expect(
    container.querySelector('[data-list="Media"]')!.lastElementChild!.classList
  ).toContain('end');
  expect(vi.mocked(announce).mock.lastCall?.[0]).toBe(
    'Moved Alpha to position 2 in Media'
  );
  expect(onSort).toHaveBeenCalledTimes(1);

  sortable.destroy();
});
