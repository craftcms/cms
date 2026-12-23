import {afterEach, describe, expect, it} from 'vite-plus/test';

import {Select} from '../src/select';

// happy-dom has no layout, so the 2D-geometry navigation (`getClosestItem`,
// which reads `getBoundingClientRect`/`offset*`) isn't exercised here — these
// tests cover the pointer-driven selection model (click / shift / ctrl), item
// membership, filtering, and teardown, which is what `<craft-component-select>`
// relies on.

function makeItem(): HTMLElement {
  const el = document.createElement('div');
  document.body.appendChild(el);
  return el;
}

function fireMouse(
  el: EventTarget,
  type: string,
  opts: MouseEventInit = {}
): void {
  el.dispatchEvent(new MouseEvent(type, {bubbles: true, button: 0, ...opts}));
}

/** A plain click = mousedown then mouseup (Select resolves clicks across both). */
function click(el: HTMLElement, opts: MouseEventInit = {}): void {
  fireMouse(el, 'mousedown', opts);
  fireMouse(el, 'mouseup', opts);
}

describe('Select', () => {
  afterEach(() => {
    document.body.innerHTML = '';
  });

  it('checks a native checkbox inside an item with its selection, and keeps its own click from toggling it', () => {
    const a = makeItem();
    a.innerHTML = '<span class="checkbox"><input type="checkbox"></span>';
    const input = a.querySelector('input')!;
    const select = new Select({multi: true, checkboxMode: true});
    select.addItems([a]);

    fireMouse(input, 'mousedown');
    expect(select.isSelected(a)).toBe(true);
    expect(input.checked).toBe(true);

    input.click();
    fireMouse(input, 'mouseup');
    expect(input.checked).toBe(true);

    select.deselectItem(a);
    expect(input.checked).toBe(false);
  });

  it('marks a selected card active, and only cards', () => {
    const card = document.createElement('craft-card');
    const row = makeItem();
    document.body.append(card);
    const select = new Select({multi: true, checkboxMode: true});
    select.addItems([card, row]);

    select.selectItem(card);
    select.selectItem(row);
    expect(card.hasAttribute('active')).toBe(true);
    expect(row.hasAttribute('active')).toBe(false);

    select.deselectItem(card);
    expect(card.hasAttribute('active')).toBe(false);

    select.selectItem(card);
    select.removeItems([card]);
    expect(card.hasAttribute('active')).toBe(false);
  });

  it('follows a selectable card’s checkbox, extending a range when shifted', () => {
    const cards = [0, 1, 2].map(() => {
      const card = document.createElement('craft-card');
      document.body.append(card);
      return card;
    });
    const toggle = (card: Element, selected: boolean, shiftKey = false) =>
      card.dispatchEvent(
        new CustomEvent('craft-selection-change', {
          bubbles: true,
          composed: true,
          detail: {selected, shiftKey},
        })
      );
    const select = new Select({multi: true, checkboxMode: true});
    select.addItems(cards);

    toggle(cards[0]!, true);
    toggle(cards[2]!, true, true);
    expect(select.getSelectedItems()).toEqual(cards);
    expect(cards.every((card) => card.hasAttribute('active'))).toBe(true);

    toggle(cards[1]!, false);
    expect(select.getSelectedItems()).toEqual([cards[0], cards[2]]);
    expect(cards[1]!.hasAttribute('active')).toBe(false);

    select.destroy();
  });

  it('leaves a card nested in a card’s body to its own list', () => {
    const item = document.createElement('craft-card');
    const nested = document.createElement('craft-card');
    item.append(nested);
    document.body.append(item);
    const select = new Select({multi: true});
    select.addItems([item]);

    nested.dispatchEvent(
      new CustomEvent('craft-selection-change', {
        bubbles: true,
        detail: {selected: true, shiftKey: false},
      })
    );

    expect(select.getSelectedItems()).toEqual([]);
    select.destroy();
  });

  it('marks the card an item wraps active, and not one nested in its body', () => {
    const item = document.createElement('li');
    const card = document.createElement('craft-card');
    const nested = document.createElement('craft-card');
    card.append(nested);
    item.append(card);
    document.body.append(item);
    const select = new Select({multi: true, checkboxMode: true});
    select.addItems([item]);

    select.selectItem(item);
    expect([
      card.hasAttribute('active'),
      nested.hasAttribute('active'),
    ]).toEqual([true, false]);

    select.deselectItem(item);
    expect(card.hasAttribute('active')).toBe(false);
    select.destroy();
  });

  it('keeps focus on a card’s checkbox when it selects the card', () => {
    const cards = [0, 1].map(() => {
      const card = document.createElement('craft-card');
      card.innerHTML = '<button type="button">Edit</button>';
      card.attachShadow({mode: 'open'}).innerHTML = '<input type="checkbox">';
      document.body.append(card);
      return card;
    });
    const checkbox = (card: HTMLElement) =>
      card.shadowRoot!.querySelector('input')!;
    const toggle = (card: HTMLElement, shiftKey = false) => {
      checkbox(card).focus();
      card.dispatchEvent(
        new CustomEvent('craft-selection-change', {
          bubbles: true,
          composed: true,
          detail: {selected: true, shiftKey},
        })
      );
    };
    const select = new Select({multi: true, makeFocusable: false});
    select.addItems(cards);

    toggle(cards[0]!);
    expect(cards[0]!.shadowRoot!.activeElement).toBe(checkbox(cards[0]!));

    toggle(cards[1]!, true);
    expect(cards[1]!.shadowRoot!.activeElement).toBe(checkbox(cards[1]!));
    expect(select.getSelectedItems()).toEqual(cards);
    select.destroy();
  });

  it('selects an item on click', () => {
    const a = makeItem();
    const select = new Select({multi: true});
    select.addItems([a]);

    click(a);

    expect(a.classList.contains('sel')).toBe(true);
    expect(select.getSelectedItems()).toEqual([a]);

    select.destroy();
  });

  it('extends a contiguous range with shift-click (multi)', () => {
    const a = makeItem();
    const b = makeItem();
    const c = makeItem();
    const select = new Select({multi: true});
    select.addItems([a, b, c]);

    click(a);
    click(c, {shiftKey: true});

    expect(select.getSelectedItems()).toEqual([a, b, c]);

    select.destroy();
  });

  it('toggles individual items with ⌘/ctrl-click (multi)', () => {
    const a = makeItem();
    const b = makeItem();
    const select = new Select({multi: true});
    select.addItems([a, b]);

    click(a);
    click(b, {metaKey: true, ctrlKey: true});
    expect(select.getSelectedItems()).toEqual([a, b]);

    click(b, {metaKey: true, ctrlKey: true});
    expect(select.getSelectedItems()).toEqual([a]);

    select.destroy();
  });

  it('replaces the selection when multi is off', () => {
    const a = makeItem();
    const b = makeItem();
    const select = new Select({multi: false});
    select.addItems([a, b]);

    click(a);
    click(b);

    expect(select.getSelectedItems()).toEqual([b]);
    expect(a.classList.contains('sel')).toBe(false);

    select.destroy();
  });

  it('drops removed items from the selection and item list', () => {
    const a = makeItem();
    const b = makeItem();
    const select = new Select({multi: true});
    select.addItems([a, b]);

    click(a);
    click(b, {shiftKey: true});
    expect(select.getSelectedItems()).toEqual([a, b]);

    select.removeItems(b);

    expect(select.getSelectedItems()).toEqual([a]);
    expect(select.$items).toEqual([a]);

    select.destroy();
  });

  it('honors a function filter (clicks on excluded targets do not select)', () => {
    const a = makeItem();
    const btn = document.createElement('button');
    a.appendChild(btn);

    const select = new Select({
      multi: true,
      filter: (target) =>
        !(target instanceof Element && target.closest('button')),
    });
    select.addItems([a]);

    // A click originating on the button is filtered out.
    click(btn);
    expect(select.getSelectedItems()).toEqual([]);

    // A click on the item body selects it.
    click(a);
    expect(select.getSelectedItems()).toEqual([a]);

    select.destroy();
  });

  it('deselectAll clears the selection and its classes', () => {
    const a = makeItem();
    const b = makeItem();
    const select = new Select({multi: true});
    select.addItems([a, b]);

    click(a);
    click(b, {shiftKey: true});

    select.deselectAll();

    expect(select.getSelectedItems()).toEqual([]);
    expect(a.classList.contains('sel')).toBe(false);
    expect(b.classList.contains('sel')).toBe(false);

    select.destroy();
  });

  it('does not re-add an item this select already owns', () => {
    const a = makeItem();
    const select = new Select({multi: true});
    select.addItems([a]);
    select.addItems([a]);

    expect(select.$items).toEqual([a]);

    select.destroy();
  });
});
