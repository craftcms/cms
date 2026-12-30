import {afterEach, beforeEach, expect, it} from 'vite-plus/test';
import {page, userEvent} from 'vite-plus/test/browser/context';
import {HUD} from '@craftcms/garnish';
import '../../../css/cp.css';
import '@/common/slideouts/panel-stack.css';
import {keepLibraryHudTopEdge} from './library-hud';

const huds: HUD[] = [];

beforeEach(async () => {
  await page.viewport(1200, 800);
});

afterEach(() => {
  while (huds.length) {
    huds.pop()!.destroy();
  }
  document.body.innerHTML = '';
});

async function frames(count = 4): Promise<void> {
  for (let i = 0; i < count; i++) {
    await new Promise((resolve) => requestAnimationFrame(resolve));
  }
}

function field(i: number): HTMLButtonElement {
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'fld-element';
  button.style.cssText = 'display: block; inline-size: 100%; block-size: 40px';
  button.textContent = `Field ${i}`;
  return button;
}

/**
 * A library HUD set up as `Tab` does, opened from a trigger at `triggerTop`,
 * near the window's start edge, or its end edge with `atEnd`.
 */
async function openLibrary(triggerTop: number, fields: number, atEnd = false) {
  const trigger = document.createElement('button');
  trigger.type = 'button';
  trigger.textContent = 'Add';
  trigger.style.cssText = `position: absolute; inset-block-start: ${triggerTop}px; ${atEnd ? 'inset-inline-end' : 'inset-inline-start'}: 20px`;
  document.body.append(trigger);

  const library = document.createElement('div');
  library.className = 'fld-library';
  const search = document.createElement('input');
  search.type = 'search';
  search.ariaLabel = 'Search';
  const list = document.createElement('div');
  list.className = 'fld-field-library';
  for (let i = 1; i <= fields; i++) {
    list.append(field(i));
  }
  const footer = document.createElement('div');
  footer.className = 'fld-library-footer';
  const newField = document.createElement('button');
  newField.type = 'button';
  newField.textContent = 'New field';
  footer.append(newField);
  library.append(search, list, footer);

  const hud = new HUD(trigger, {
    hudClass: 'hud fld-library-hud',
    showOnInit: false,
    orientations: ['right', 'bottom', 'left'],
  });
  huds.push(hud);
  keepLibraryHudTopEdge(hud);
  hud.on('show', () => {
    hud.$main!.appendChild(library);
  });
  hud.show();
  await frames();

  return {hud, trigger, search, list, newField};
}

it('shrinks to fit the library without moving the search input', async () => {
  const {hud, search, list} = await openLibrary(400, 40);
  const opened = hud.$hud!.getBoundingClientRect();
  const searchTop = search.getBoundingClientRect().top;
  expect(opened.height).toBeGreaterThan(700);

  while (list.children.length > 3) {
    list.lastElementChild!.remove();
  }
  await frames();

  expect(hud.$hud!.getBoundingClientRect().height).toBeLessThan(400);
  expect(search.getBoundingClientRect().top).toBe(searchTop);
});

it('keeps the search input in place when the library is opened again', async () => {
  const {hud, search, list} = await openLibrary(400, 40);
  hud.hide();
  await frames();
  // Already in the HUD, so opening it again doesn't resize it.
  hud.show();
  await frames();
  const searchTop = search.getBoundingClientRect().top;

  while (list.children.length > 3) {
    list.lastElementChild!.remove();
  }
  await frames();

  expect(hud.$hud!.getBoundingClientRect().height).toBeLessThan(400);
  expect(search.getBoundingClientRect().top).toBe(searchTop);
});

it('stays beside a trigger near the window’s end edge as it shrinks', async () => {
  const {hud, search, list} = await openLibrary(400, 40, true);
  expect(hud.orientation).toBe('left');
  const searchTop = search.getBoundingClientRect().top;

  while (list.children.length > 3) {
    list.lastElementChild!.remove();
  }
  await frames();

  expect(hud.$hud!.getBoundingClientRect().height).toBeLessThan(400);
  expect(hud.orientation).toBe('left');
  expect(search.getBoundingClientRect().top).toBe(searchTop);
});

it('keeps the HUD in the window as the library grows again', async () => {
  const {hud, search, list} = await openLibrary(400, 3);
  const searchTop = search.getBoundingClientRect().top;

  for (let i = 4; i <= 40; i++) {
    list.append(field(i));
  }
  await frames();

  const grown = hud.$hud!.getBoundingClientRect();
  expect(grown.height).toBeGreaterThan(700);
  expect(grown.top).toBeGreaterThanOrEqual(hud.settings!.windowSpacing);
  expect(grown.bottom).toBeLessThanOrEqual(
    window.innerHeight - hud.settings!.windowSpacing
  );
  expect(search.getBoundingClientRect().top).toBeLessThan(searchTop);
});

it('hides the tip only while the trigger is out of its reach', async () => {
  const {hud, list} = await openLibrary(400, 40);
  expect(hud.$tip!.style.visibility).toBe('');

  while (list.children.length > 2) {
    list.lastElementChild!.remove();
  }
  await frames();

  const hudRect = hud.$hud!.getBoundingClientRect();
  const triggerRect = hud.$trigger!.getBoundingClientRect();
  expect(triggerRect.top).toBeGreaterThan(hudRect.bottom);
  expect(hud.$tip!.style.visibility).toBe('hidden');

  for (let i = 3; i <= 40; i++) {
    list.append(field(i));
  }
  await frames();

  expect(hud.$tip!.style.visibility).toBe('');
});

it('keeps New field in view, and focused fields clear of it', async () => {
  const {hud, search, newField} = await openLibrary(400, 40);
  const hudRect = hud.$hud!.getBoundingClientRect();
  const buttonRect = newField.getBoundingClientRect();

  expect(buttonRect.bottom).toBeLessThanOrEqual(hudRect.bottom);
  expect(
    document.elementFromPoint(
      buttonRect.left + buttonRect.width / 2,
      buttonRect.top + buttonRect.height / 2
    )
  ).toBe(newField);

  // Tab to the first field that starts out under the button.
  const fields = Array.from(
    hud.$hud!.querySelectorAll<HTMLElement>('.fld-element')
  );
  const hidden = fields.find(
    (el) => el.getBoundingClientRect().bottom > buttonRect.top
  )!;
  search.focus();
  for (let i = 0; i <= fields.indexOf(hidden); i++) {
    await userEvent.tab();
  }
  expect(document.activeElement).toBe(hidden);
  await frames();

  const rect = hidden.getBoundingClientRect();
  for (const [x, y] of [
    [rect.left + 2, rect.top + 2],
    [rect.right - 2, rect.bottom - 2],
  ] as const) {
    expect(document.elementFromPoint(x, y)).toBe(hidden);
  }
});
