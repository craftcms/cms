import {afterEach, expect, it, vi} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser/context';
import {ElementSort} from './element-sort';
import {fldElementData, fldTabData} from './support';

let sort: ElementSort | null = null;

afterEach(() => {
  sort?.destroy();
  sort = null;
  document.body.innerHTML = '';
});

/**
 * Two tabs, a mandatory element in the first, and room outside them in the
 * workspace. Each element and tab is a stub that records what the sorter
 * asks of it. A lifted element leaves the layout, and the drag helper stays
 * out of it, as the control panel's drag styles have them.
 */
function mount() {
  document.body.innerHTML = `
    <style>.cp-drag-lifted { display: none !important; } .cp-drag-helper { position: fixed; inset: 0 auto auto 0; }</style>
    <div class="designer" style="padding-block-end: 200px">
      <div class="fld-tab" data-name="One">
        <div class="fld-tabcontent" style="display: grid; gap: 8px; padding: 16px">
          <div class="fld-element" data-name="Alpha" style="block-size: 40px">Alpha</div>
          <div class="fld-element" data-name="Bravo" data-mandatory style="block-size: 40px">Bravo</div>
          <button command="--add-field">Add</button>
        </div>
      </div>
      <div class="fld-tab" data-name="Two">
        <div class="fld-tabcontent" style="display: grid; gap: 8px; padding: 16px">
          <div class="fld-element" data-name="Charlie" style="block-size: 40px">Charlie</div>
          <button command="--add-field">Add</button>
        </div>
      </div>
    </div>
  `;

  const tabs = new Map<string, any>();
  for (const tabEl of document.querySelectorAll<HTMLElement>('.fld-tab')) {
    const tab = {
      name: tabEl.dataset.name,
      config: {name: tabEl.dataset.name},
      updateConfig: vi.fn(),
    };
    tabs.set(tab.name!, tab);
    fldTabData.set(tabEl, tab as any);
  }

  const elements = new Map<string, any>();
  for (const el of document.querySelectorAll<HTMLElement>('.fld-element')) {
    const element = {
      tab: tabs.get(el.closest<HTMLElement>('.fld-tab')!.dataset.name!),
      config: {uid: el.dataset.name},
      index: 0,
      getLabel: () => el.dataset.name,
      updatePositionInConfig: vi.fn(),
      destroy: vi.fn(() => el.remove()),
    };
    elements.set(el.dataset.name!, element);
    fldElementData.set(el, element as any);
  }

  const designer = document.querySelector<HTMLElement>('.designer')!;
  sort = new ElementSort({
    settings: {readOnly: false},
    tabElements: () =>
      Array.from(document.querySelectorAll<HTMLElement>('.fld-tab')),
    $libraryContainer: null,
    $container: designer,
  } as any);

  return {tabs, elements, designer};
}

const el = (name: string) =>
  document.querySelector<HTMLElement>(`[data-name="${name}"].fld-element`)!;
const names = (tab: string) =>
  Array.from(
    document.querySelectorAll<HTMLElement>(`[data-name="${tab}"] .fld-element`),
    (element) => element.dataset.name
  );

it('moves an element into another tab, and moves its config with it', async () => {
  const {tabs, elements} = mount();
  await userEvent.dragAndDrop(el('Alpha'), el('Charlie'), {
    targetPosition: {x: 20, y: 35},
  });

  expect(names('One')).toEqual(['Bravo']);
  expect(names('Two')).toEqual(['Charlie', 'Alpha']);
  const alpha = elements.get('Alpha');
  expect(tabs.get('One').updateConfig).toHaveBeenCalledOnce();
  expect(alpha.tab).toBe(tabs.get('Two'));
  expect(alpha.updatePositionInConfig).toHaveBeenCalledOnce();
  expect(document.querySelector('.cp-drag-shadow')).toBeNull();
});

it('drops an element beside the closest element anywhere in a tab', async () => {
  mount();
  const two = document.querySelector<HTMLElement>('[data-name="Two"]')!;
  // In the tab's padding, above its first element.
  await userEvent.dragAndDrop(el('Alpha'), two, {
    targetPosition: {x: two.offsetWidth - 4, y: 4},
  });

  expect(names('Two')).toEqual(['Alpha', 'Charlie']);
});

it('takes an element out of the layout when it’s dropped outside the tabs', async () => {
  const {elements, designer} = mount();
  await userEvent.dragAndDrop(el('Alpha'), designer, {
    targetPosition: {x: 20, y: designer.offsetHeight - 20},
  });

  expect(elements.get('Alpha').destroy).toHaveBeenCalledOnce();
  expect(names('One')).toEqual(['Bravo']);
});

it('keeps a mandatory element in the layout when it’s dropped outside the tabs', async () => {
  const {elements, designer} = mount();
  await userEvent.dragAndDrop(el('Bravo'), designer, {
    targetPosition: {x: 20, y: designer.offsetHeight - 20},
  });

  expect(elements.get('Bravo').destroy).not.toHaveBeenCalled();
  expect(names('One')).toEqual(['Alpha', 'Bravo']);
});

it('moves an element from the keyboard into the next tab, past its own tab’s end', async () => {
  const {tabs, elements} = mount();
  const button = document.createElement('craft-reorder-button');
  el('Alpha').append(button);
  const press = (key: string) => {
    button.dispatchEvent(new KeyboardEvent('keydown', {key}));
    button.dispatchEvent(new KeyboardEvent('keyup', {key}));
  };

  sort!.startKeyboardMove(el('Alpha'), button as any);
  // Past Bravo, then past One's end, to the start of Two.
  press('ArrowDown');
  press('ArrowDown');
  press('Enter');

  expect(names('One')).toEqual(['Bravo']);
  expect(names('Two')).toEqual(['Alpha', 'Charlie']);
  expect(elements.get('Alpha').tab).toBe(tabs.get('Two'));
  expect(tabs.get('One').updateConfig).toHaveBeenCalledOnce();
});

it('moves a tab’s last element down into the next tab', () => {
  const {elements} = mount();

  sort!.moveBy(el('Bravo'), 1);

  expect(names('One')).toEqual(['Alpha']);
  expect(names('Two')).toEqual(['Bravo', 'Charlie']);
  expect(elements.get('Bravo').updatePositionInConfig).toHaveBeenCalledOnce();
});

it('offers to move a lone field down into an empty tab after it', () => {
  mount();
  el('Bravo').remove();
  el('Charlie').remove();
  const button = document.createElement('craft-reorder-button');
  el('Alpha').append(button);

  sort!.updatePositions();

  expect(button.getAttribute('position')).toBe('first');
});

it('places a library field unfaded', async () => {
  const {tabs, designer} = mount();
  sort!.destroy();
  const library = document.createElement('div');
  library.innerHTML = `<div class="fld-element unused" data-name="Delta" style="block-size: 40px">Delta</div>`;
  designer.append(library);
  tabs.get('Two').initElement = vi.fn(() => ({
    onSelect: vi.fn(),
    updatePositionInConfig: vi.fn(),
  }));
  sort = new ElementSort({
    settings: {readOnly: false},
    tabElements: () =>
      Array.from(document.querySelectorAll<HTMLElement>('.fld-tab')),
    $libraryContainer: library,
    $container: designer,
    cloneLibraryElementForSelection: (element: HTMLElement) => {
      const clone = element.cloneNode(true) as HTMLElement;
      clone.classList.remove('unused');
      return clone;
    },
  } as any);

  await userEvent.dragAndDrop(library.firstElementChild!, el('Charlie'), {
    targetPosition: {x: 20, y: 35},
  });

  expect(names('Two')).toEqual(['Charlie', 'Delta']);
  expect(el('Delta').classList.contains('cp-drag-source')).toBe(false);
});
