import {afterEach, expect, it} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser/context';
import {TabSort} from './tab-sort';

let sort: TabSort | null = null;

afterEach(() => {
  sort?.destroy();
  sort = null;
  document.body.innerHTML = '';
});

/**
 * Two content tabs, and a sidebar column with no tabs, in panes sized as the
 * designer's are. A lifted tab leaves the layout, as the control panel's drag
 * styles have it.
 */
function mount() {
  const tab = (name: string) => `
    <div class="fld-tab" data-name="${name}">
      <div class="tabs"><div class="tab" style="block-size: 40px">${name}<craft-reorder-button></craft-reorder-button></div></div>
    </div>`;
  document.body.innerHTML = `
    <style>.cp-drag-lifted { display: none !important; } .cp-drag-helper { position: fixed; inset: 0 auto auto 0; }</style>
    <div style="display: flex; gap: 24px">
      <div class="fld-pane" style="inline-size: 400px; block-size: 300px">
        <div class="fld-tabs__content" style="display: flex; gap: 8px">${tab('One')}${tab('Two')}</div>
      </div>
      <div class="fld-pane" style="inline-size: 300px; block-size: 300px">
        <div class="fld-tabs__sidebar"></div>
      </div>
    </div>
  `;

  const content = document.querySelector<HTMLElement>('.fld-tabs__content')!;
  const sidebar = document.querySelector<HTMLElement>('.fld-tabs__sidebar')!;
  sort = new TabSort({
    $contentTabContainer: content,
    $sidebarTabContainer: sidebar,
    tabElements: () =>
      Array.from(
        document.querySelectorAll<HTMLElement>(
          ':is(.fld-tabs__content, .fld-tabs__sidebar) > .fld-tab'
        )
      ),
    tabGrid: null,
    refreshReorderPositions: () => sort?.updatePositions(),
  } as any);

  return {content, sidebar};
}

const tab = (name: string) =>
  document.querySelector<HTMLElement>(`[data-name="${name}"]`)!;
const position = (name: string) =>
  tab(name).querySelector('craft-reorder-button')!.getAttribute('position');

it('offers to move the last content tab on into an empty sidebar', () => {
  mount();

  expect(position('One')).toBe('first');
  expect(position('Two')).toBe('middle');
});

it('drops a tab into an empty sidebar column', async () => {
  const {sidebar} = mount();

  await userEvent.dragAndDrop(
    tab('Two').querySelector('.tab')!,
    sidebar.closest('.fld-pane')!,
    {targetPosition: {x: 20, y: 150}}
  );

  expect(sidebar.querySelector('.fld-tab')).toBe(tab('Two'));
});

it('drops a tab where it’s let go, even before a frame shows it there', async () => {
  const {content} = mount();
  const label = tab('One').querySelector<HTMLElement>('.tab')!;
  const target = tab('Two');
  const fire = (el: Element, type: string, x: number, y: number) =>
    el.dispatchEvent(
      new DragEvent(type, {
        bubbles: true,
        cancelable: true,
        composed: true,
        clientX: x,
        clientY: y,
        dataTransfer: new DataTransfer(),
      })
    );
  const frame = () => new Promise((resolve) => requestAnimationFrame(resolve));
  const y = target.getBoundingClientRect().top + 10;

  label.dispatchEvent(new PointerEvent('pointerdown', {bubbles: true}));
  fire(label, 'dragstart', label.getBoundingClientRect().left + 5, y);
  await frame();
  await frame();
  // Over Two's left half, which puts the slot before it…
  let rect = target.getBoundingClientRect();
  fire(target, 'dragenter', rect.left + 5, y);
  fire(target, 'dragover', rect.left + 5, y);
  await frame();
  await frame();
  // …then let go over its right half within the same frame.
  rect = target.getBoundingClientRect();
  fire(target, 'dragover', rect.right - 5, y);
  fire(target, 'drop', rect.right - 5, y);
  await frame();

  expect(
    Array.from(
      content.children as HTMLCollectionOf<HTMLElement>,
      (el) => el.dataset.name
    )
  ).toEqual(['Two', 'One']);
});
