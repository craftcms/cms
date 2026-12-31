import '@craftcms/ui';
import {
  computeAccessibleDescription,
  computeAccessibleName,
} from 'dom-accessibility-api';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import type CraftSlidePickerButton from '@craftcms/ui/components/slide-picker-button/slide-picker-button';
import {Element, GROUP_END_TYPE} from './element';
import {fldElementData} from './support';
import {Tab} from './tab';

vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ok: false}));

afterEach(() => {
  delete window.Craft;
  document.body.innerHTML = '';
});

function widthButton(width: number): {
  button: CraftSlidePickerButton;
  config: {uid: string; width: number};
} {
  window.Craft = Object.assign(Object.create(null), {
    t: (_category: string, message: string) => message,
  });
  const container = document.createElement('div');
  container.className = 'fld-element fld-field';
  container.dataset.uid = 'body-uid';
  container.dataset.attribute = 'body';
  container.dataset.hasCustomWidth = '';
  container.innerHTML = '<span class="fld-element-label">Body</span>';
  document.body.append(container);
  const config = {uid: 'body-uid', width};
  const tab = {
    designer: {settings: {customizableUi: true, readOnly: false}},
    config: {elements: [config]},
  } as unknown as Tab;

  new Element(tab, container);

  const button = container.querySelector(
    'craft-slide-picker-button'
  ) as CraftSlidePickerButton;
  return {button, config};
}

it('names the width button by its width, describes it by the field it sizes, and names its choices', async () => {
  const {button} = widthButton(50);
  await button.updateComplete;
  await button.shadowRoot!.querySelector('craft-tooltip')!.updateComplete;
  const invoker =
    button.shadowRoot!.querySelector<HTMLElement>('craft-button')!;
  const group =
    button.shadowRoot!.querySelector<HTMLElement>('craft-radio-group')!;

  expect(computeAccessibleName(invoker)).toBe('50% width');
  expect(computeAccessibleDescription(invoker)).toBe('Body');
  expect(computeAccessibleName(group)).toBe('Width');
});

it('offers every width in the FieldWidth enum', () => {
  const {button} = widthButton(33);

  expect(button.choices!.map(({value}) => value)).toEqual([
    25, 33, 50, 66, 75, 100,
  ]);
  expect(button.value).toBe(33);
});

/** A designer element, without the UI that `initUi()` adds. */
function makeElement(
  tab: Tab,
  uid: string,
  attrs: Record<string, string> = {}
): Element {
  const element = Object.create(Element.prototype) as Element;
  element.tab = tab;
  element.uid = uid;
  element.$container = document.createElement('div');
  element.$container.className = 'fld-element';
  element.$container.dataset.uid = uid;
  for (const [name, value] of Object.entries(attrs)) {
    element.$container.setAttribute(name, value);
  }
  fldElementData.set(element.$container, element);
  return element;
}

/** A layout group with its box, as `initGroupUi()` builds it. */
function makeGroup(tab: Tab, uid: string, endUid: string | null = null) {
  const group = makeElement(tab, uid, {
    'data-type': 'CraftCms-Cms-FieldLayout-LayoutElements-LayoutGroup',
    'data-ends-group': '',
  });
  group.$container.classList.add('fld-group');
  group.$body = document.createElement('div');
  group.$body.className = 'fld-group__body';
  group.$container.append(group.$body);
  group.endUid = endUid;
  return group;
}

it('moves elements into and out of layout groups’ boxes with Move up and Move down', () => {
  const $tab = document.createElement('div');
  document.body.append($tab);
  const syncElementOrder = vi.fn();
  const tab = {syncElementOrder} as unknown as Tab;
  const group = makeGroup(tab, 'group');
  const field = makeElement(tab, 'field');
  const heading = makeElement(tab, 'heading', {'data-ends-group': ''});
  const inGroup = makeElement(tab, 'in-group');
  group.$body!.append(inGroup.$container);
  $tab.append(field.$container, group.$container, heading.$container);
  const order = () =>
    Array.from($tab.querySelectorAll('.fld-element')).map(
      (el) =>
        `${(el as HTMLElement).dataset.uid}${el.parentElement === group.$body ? '*' : ''}`
    );

  field.moveDown();
  expect(order()).toEqual(['group', 'field*', 'in-group*', 'heading']);

  inGroup.moveDown();
  expect(order()).toEqual(['group', 'field*', 'in-group', 'heading']);

  field.moveUp();
  expect(order()).toEqual(['field', 'group', 'in-group', 'heading']);

  heading.moveUp();
  expect(order()).toEqual(['field', 'group', 'heading', 'in-group']);

  // Headings can't go in a group, so they move past it.
  heading.moveUp();
  expect(order()).toEqual(['field', 'heading', 'group', 'in-group']);
  expect(syncElementOrder).toHaveBeenCalledTimes(5);
});

it('saves a layout group’s elements, then its end, after it as they move', () => {
  const designer: any = {
    config: {
      tabs: [
        {
          uid: 'one',
          name: 'One',
          // Saved out of order, and without the group's end
          elements: [{uid: 'b'}, {uid: 'group'}, {uid: 'a'}, {uid: 'in-group'}],
        },
        {uid: 'two', name: 'Two', elements: [{uid: 'c'}]},
      ],
    },
    tabElements: () => [one.$container, two.$container],
  };
  const makeTab = (uid: string): Tab => {
    const tab = Object.create(Tab.prototype) as Tab;
    tab.designer = designer;
    tab.uid = uid;
    tab.$container = document.createElement('div');
    tab.$tabContent = document.createElement('div');
    tab.$container.append(tab.$tabContent);
    document.body.append(tab.$container);
    return tab;
  };
  const one = makeTab('one');
  const two = makeTab('two');
  const group = makeGroup(one, 'group');
  const [a, inGroup, b] = ['a', 'in-group', 'b'].map((uid) =>
    makeElement(one, uid)
  );
  const c = makeElement(two, 'c');
  group.$body!.append(inGroup!.$container);
  one.$tabContent.append(a!.$container, group.$container, b!.$container);
  two.$tabContent.append(c.$container);
  const uids = (tab: Tab) =>
    tab.config.elements.map((config: any) =>
      config.type === GROUP_END_TYPE ? 'end' : config.uid
    );

  b!.moveUp();
  expect(uids(one)).toEqual(['a', 'group', 'in-group', 'b', 'end']);

  inGroup!.moveUp();
  expect(uids(one)).toEqual(['a', 'in-group', 'group', 'b', 'end']);

  // Dragged to the other tab, after its field
  two.$tabContent.append(group.$container);
  group.moveToTab(two);
  two.syncElementOrder();
  expect(uids(one)).toEqual(['a', 'in-group']);
  expect(uids(two)).toEqual(['c', 'group', 'b', 'end']);
  expect(group.tab).toBe(two);
  expect(b!.tab).toBe(two);

  // Removed, leaving its elements where it was
  Object.assign(designer, {
    settings: {},
    elementDrag: {removeItems: vi.fn()},
    $uiLibraryElements: [],
  });
  two.$addBtn = document.createElement('button');
  // Garnish's own teardown, which `makeElement()` doesn't set up
  const baseDestroy = vi
    .spyOn(Object.getPrototypeOf(Element.prototype), 'destroy')
    .mockImplementation(() => {});
  group.destroy();
  baseDestroy.mockRestore();
  expect(uids(two)).toEqual(['c', 'b']);
  expect(
    Array.from(two.$tabContent.children).map(
      (el) => (el as HTMLElement).dataset.uid
    )
  ).toEqual(['c', 'b']);
});
