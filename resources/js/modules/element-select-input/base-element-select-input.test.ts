import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';
import {BaseElementSelectInput} from './base-element-select-input';

vi.mock('@/common/craft/icon-svg', () => ({
  iconSvg: async () => document.createElement('svg'),
}));

type ChipMarkup = 'legacy' | 'craft-chip';

function chip(id: number, markup: ChipMarkup = 'legacy'): string {
  const input = `<input type="hidden" name="related[]" value="${id}">`;

  // The `<craft-chip>` structure `ElementHtml::chipHtml()` renders, with its actions in `[slot="suffix"]`.
  if (markup === 'craft-chip') {
    return `<li><craft-chip class="element small" data-id="${id}" data-site-id="1">
      ${input}
      <craft-truncate class="label">Entry ${id}</craft-truncate>
      <div slot="suffix"></div>
    </craft-chip></li>`;
  }

  return `<li><div class="element chip small" data-id="${id}" data-site-id="1">
    ${input}
    <div class="chip-content"><span class="label">Entry ${id}</span><div class="chip-actions"></div></div>
  </div></li>`;
}

function boot(
  settings = {},
  markup: ChipMarkup = 'legacy'
): BaseElementSelectInput {
  document.body.innerHTML = `
    <div id="related" class="elementselect">
      <ul class="elements">${chip(1, markup)}${chip(2, markup)}</ul>
      <div class="flex"><button type="button" class="btn add">Add</button></div>
    </div>`;

  return new BaseElementSelectInput({
    id: 'related',
    name: 'related',
    elementType: 'CraftCms\\Cms\\Entry\\Elements\\Entry',
    ...settings,
  });
}

const container = () => document.getElementById('related')!;
const addButton = () => container().querySelector('.btn.add')!;
const postedIds = () =>
  [
    ...container().querySelectorAll<HTMLInputElement>(
      'input[name="related[]"]'
    ),
  ].map((input) => input.value);

beforeEach(() => {
  expect(window.jQuery).toBeUndefined();
});

afterEach(() => {
  document.body.innerHTML = '';
  vi.restoreAllMocks();
});

it('reads its chips and hides Add once the limit is reached', () => {
  const input = boot({limit: 2});

  expect(input.getSelectedElementIds()).toEqual([1, 2]);
  expect(addButton().classList.contains('hidden')).toBe(true);
});

it('gives a full field’s modal its container to return to', () => {
  // Without action menus, its chips have nothing to take focus
  const input = boot({limit: 2, showActionMenu: false});

  expect(input.getModalSettings().triggerElement()).toBe(container());
});

it("moves focus to the last chip's action menu once the field is full", () => {
  const input = boot({limit: 2});
  const invoker = input
    .getElementById(2)!
    .querySelector('craft-action-menu > [slot="invoker"]');

  expect(invoker).not.toBeNull();
  expect(input.getNextLogicalFocusElement()).toBe(invoker);
});

it('removes a chip from the value and frees its slot', async () => {
  const input = boot({limit: 2});
  const change = vi.fn();
  container().addEventListener('change', change);

  input.removeElement(input.getElementById(1)!);

  expect(input.getSelectedElementIds()).toEqual([2]);
  expect(postedIds()).toEqual(['2']);
  expect(addButton().classList.contains('hidden')).toBe(false);
  expect(change).toHaveBeenCalled();
});

it('adds the modal selection as chips posted with the field', async () => {
  vi.spyOn(actionClient, 'post').mockResolvedValue({
    data: {
      elements: {
        3: [
          '<div class="element chip small" data-id="3" data-site-id="1"><div class="chip-content"><div class="chip-actions"></div></div></div>',
        ],
      },
      headHtml: '',
      bodyHtml: '',
    },
  } as never);
  const input = boot();

  await input.onModalSelect([{id: 3, siteId: 1}]);

  expect(input.getSelectedElementIds()).toEqual([1, 2, 3]);
  expect(postedIds()).toEqual(['1', '2', '3']);
});

function bootWithModal(): BaseElementSelectInput {
  vi.spyOn(actionClient, 'post').mockResolvedValue({
    data: {
      elements: {
        5: [
          '<div class="element chip small" data-id="5" data-site-id="1"><div class="chip-content"><div class="chip-actions"></div></div></div>',
        ],
      },
      headHtml: '',
      bodyHtml: '',
    },
  } as never);
  const input = boot();
  vi.spyOn(input, 'createModal').mockResolvedValue({
    show: vi.fn(),
    hide: vi.fn(),
    setDisabledElementIds: vi.fn(),
  });

  return input;
}

it('swaps the chip staged for replacement with a selection made after the modal closed', async () => {
  const input = bootWithModal();

  input.showReplaceModal(input.getElementById(1)!);
  input.onModalHide();
  await input.onModalSelect([{id: 5, siteId: 1}]);

  expect(input.getSelectedElementIds()).toEqual([2, 5]);
});

it('adds rather than replaces once a replacement is abandoned', async () => {
  const input = bootWithModal();

  input.showReplaceModal(input.getElementById(1)!);
  input.onModalHide();
  (addButton() as HTMLElement).click();
  await input.onModalSelect([{id: 5, siteId: 1}]);

  expect(input.getSelectedElementIds()).toEqual([1, 2, 5]);
});

it('adds a search result even after a replacement is abandoned', async () => {
  const input = bootWithModal();
  const option = document.createElement('div');
  option.dataset.id = '5';

  input.showReplaceModal(input.getElementById(1)!);
  input.onModalHide();
  await input.selectSearchResult(option);

  expect(input.getSelectedElementIds()).toEqual([1, 2, 5]);
});

it.each<ChipMarkup>(['legacy', 'craft-chip'])(
  'moves a %s chip when its reorder button asks to',
  (markup) => {
    const input = boot({}, markup);
    const button = input
      .getElementById(2)!
      .querySelector('craft-reorder-button')!;

    button.dispatchEvent(
      new CustomEvent('craft-reorder', {
        detail: {direction: 'up'},
        bubbles: true,
      })
    );

    expect(input.getSelectedElementIds()).toEqual([2, 1]);
    expect(postedIds()).toEqual(['2', '1']);
  }
);

it('moves a chip from the keyboard with its reorder button’s Move', () => {
  const input = boot();
  const button = input
    .getElementById(1)!
    .querySelector<HTMLElement>('craft-reorder-button')!;
  const press = (key: string) => {
    button.dispatchEvent(new KeyboardEvent('keydown', {key}));
    button.dispatchEvent(new KeyboardEvent('keyup', {key}));
  };

  button.dispatchEvent(
    new CustomEvent('craft-reorder-start', {bubbles: true, composed: true})
  );
  press('ArrowDown');
  press('Enter');

  expect(input.getSelectedElementIds()).toEqual([2, 1]);
  expect(postedIds()).toEqual(['2', '1']);
});

it("opens its chips' Edit items with its own settings, ahead of the global listener", () => {
  const openSlideout = vi.fn();
  vi.stubGlobal('Craft', {...window.Craft, openSlideout});
  const globalListener = vi.fn();
  window.addEventListener('craft:edit-element', globalListener);
  const input = boot({prevalidate: true});

  const editFrom = (trigger: Element) =>
    window.dispatchEvent(
      new CustomEvent('craft:edit-element', {detail: {trigger}})
    );

  editFrom(input.getElementById(2)!.querySelector('.chip-actions')!);
  expect(openSlideout).toHaveBeenCalledOnce();
  expect(openSlideout.mock.calls[0]![0]).toMatch(/elementId=2.*prevalidate=1/);
  expect(globalListener).not.toHaveBeenCalled();

  editFrom(addButton());
  expect(globalListener).toHaveBeenCalledOnce();

  input.destroy();
  editFrom(document.querySelector('.chip-actions')!);
  expect(openSlideout).toHaveBeenCalledOnce();
  expect(globalListener).toHaveBeenCalledTimes(2);

  window.removeEventListener('craft:edit-element', globalListener);
  vi.unstubAllGlobals();
});
