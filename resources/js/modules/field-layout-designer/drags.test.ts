import {afterEach, expect, it, vi} from 'vite-plus/test';
import {Garnish} from '@craftcms/garnish';
import {BaseDrag, TabDrag} from './drags';

afterEach(() => {
  vi.restoreAllMocks();
  delete (HTMLElement.prototype as any).animate;
  document.body.innerHTML = '';
  Garnish.scrollContainer = window;
});

it('finds the item under the pointer when the page content is scrolled', () => {
  // The control panel scrolls its content pane rather than the window.
  const $pane = document.createElement('main');
  document.body.append($pane);
  Object.defineProperty($pane, 'scrollTop', {value: 300});
  Garnish.scrollContainer = $pane;

  const items = [0, 60, 120].map((top) => {
    const $item = document.createElement('div');
    vi.spyOn($item, 'getBoundingClientRect').mockReturnValue(
      new DOMRect(0, top, 200, 50)
    );
    $pane.append($item);
    return $item;
  });

  const drag = new BaseDrag({} as any);
  Object.assign(drag, {$items: items, mouseX: 100, mouseY: 145});
  drag.setMidpoints();

  expect(drag.getClosestItem()).toBe(items[2]);
});

/** Starts dragging a tab, ready for `onDragStop()`. */
function startTabDrag(): {drag: TabDrag; $tab: HTMLElement} {
  const $content = document.createElement('div');
  const $tab = document.createElement('div');
  $tab.className = 'fld-tab';
  $tab.innerHTML =
    '<div class="tabs"><div class="tab"></div></div><div class="fld-tabcontent"></div>';
  $content.append($tab);
  document.body.append($content);

  const drag = new TabDrag({
    tabElements: () => [$tab],
    $contentTabContainer: $content,
    $sidebarTabContainer: document.createElement('div'),
  } as any);
  Object.assign(drag, {
    $targetItem: $tab,
    draggeeDisplay: 'block',
    mouseX: 0,
    mouseY: 0,
    mouseOffsetX: 0,
    mouseOffsetY: 0,
  });
  drag.setDraggee([$tab]);
  expect($tab.style.visibility).toBe('hidden');

  return {drag, $tab};
}

function preferReducedMotion(matches: boolean): void {
  vi.spyOn(window, 'matchMedia').mockImplementation(
    (media) => ({matches, media}) as MediaQueryList
  );
}

it('shows a dropped tab again when its helper lands with reduced motion', () => {
  preferReducedMotion(true);
  const {drag, $tab} = startTabDrag();
  // Somewhere on the page, so the helper returns to it.
  vi.spyOn($tab, 'getBoundingClientRect').mockReturnValue(
    new DOMRect(40, 60, 200, 100)
  );

  drag.onDragStop();

  expect(drag.helpers).toEqual([]);
  expect($tab.style.visibility).toBe('');
});

it('shows a dropped element again after it fades in where it was dropped', () => {
  preferReducedMotion(false);
  const animations: Animation[] = [];
  HTMLElement.prototype.animate = function () {
    const animation = new EventTarget() as Animation;
    animations.push(animation);
    return animation;
  };
  // At the page origin, like an element in the closed field library, so it
  // fades in where it is instead of the helper returning to it.
  const {drag, $tab} = startTabDrag();

  drag.onDragStop();
  expect($tab.style.visibility).toBe('hidden');
  animations.forEach((animation) =>
    animation.dispatchEvent(new Event('finish'))
  );

  expect(drag.helpers).toEqual([]);
  expect($tab.style.visibility).toBe('');
});

it('lets tabs be dropped at the end of either column', () => {
  const $content = document.createElement('div');
  const $sidebar = document.createElement('div');
  document.body.append($content, $sidebar);
  const tabGrid = {addItems: vi.fn(), removeItems: vi.fn()};

  const drag = Object.create(TabDrag.prototype) as TabDrag;
  Object.assign(drag, {
    designer: {
      $contentTabContainer: $content,
      $sidebarTabContainer: $sidebar,
      tabGrid,
    },
    $items: [],
  });

  const cabooses = drag.createCaboose();

  expect(cabooses.map(($caboose) => $caboose.parentElement)).toEqual([
    $content,
    $sidebar,
  ]);
  // Only the content column's caboose joins the grid.
  expect(tabGrid.addItems).toHaveBeenCalledOnce();
  expect([tabGrid.addItems.mock.calls[0]![0]].flat()).toEqual([cabooses[0]]);
});
