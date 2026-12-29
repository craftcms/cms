import '@craftcms/ui';
import {
  computeAccessibleDescription,
  computeAccessibleName,
} from 'dom-accessibility-api';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import type CraftSlidePickerButton from '@craftcms/ui/components/slide-picker-button/slide-picker-button';
import {Element} from './element';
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

it('names the width button by its width, describes it by the field it sizes, and names its sliders Width', async () => {
  const {button} = widthButton(50);
  await button.updateComplete;
  await button.shadowRoot!.querySelector('craft-tooltip')!.updateComplete;
  const invoker =
    button.shadowRoot!.querySelector<HTMLElement>('craft-button')!;
  const sliders = [
    ...button.shadowRoot!.querySelectorAll<HTMLElement>(
      'craft-slide-picker-slider'
    ),
  ];

  expect(computeAccessibleName(invoker)).toBe('50% width');
  expect(computeAccessibleDescription(invoker)).toBe('Body');
  expect(sliders.map((slider) => computeAccessibleName(slider))).toEqual([
    'Width Quarters',
    'Width Thirds',
  ]);
});

it('offers every width in the FieldWidth enum', () => {
  const {button} = widthButton(33);
  const widths = button.scales!.flatMap(({values}) => values);

  expect([...new Set(widths)].sort((a, b) => a - b)).toEqual([
    25, 33, 50, 66, 75, 100,
  ]);
  expect(button.value).toBe(33);
});
