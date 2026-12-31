import '@craftcms/ui';
import {
  computeAccessibleDescription,
  computeAccessibleName,
} from 'dom-accessibility-api';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import type CraftSlidePickerButton from '@craftcms/ui/components/slide-picker-button/slide-picker-button';
import {Element} from './element';
import {fldElementData} from './support';
import type {Tab} from './tab';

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

it('moves elements into and out of layout groups’ boxes with Move up and Move down', () => {
  const $tab = document.createElement('div');
  document.body.append($tab);
  const syncElementOrder = vi.fn();
  const tab = {syncElementOrder} as unknown as Tab;
  const make = (uid: string, attrs: Record<string, string> = {}) => {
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
  };
  const group = make('group', {
    'data-type': 'CraftCms-Cms-FieldLayout-LayoutElements-LayoutGroup',
    'data-ends-group': '',
  });
  group.$container.classList.add('fld-group');
  group.$body = document.createElement('div');
  group.$body.className = 'fld-group__body';
  group.$container.append(group.$body);
  const field = make('field');
  const heading = make('heading', {'data-ends-group': ''});
  const inGroup = make('in-group');
  group.$body.append(inGroup.$container);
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
