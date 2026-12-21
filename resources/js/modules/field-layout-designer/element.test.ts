import '@craftcms/ui';
import {
  computeAccessibleDescription,
  computeAccessibleName,
} from 'dom-accessibility-api';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import type CraftSlidePickerButton from '@craftcms/ui/components/slide-picker-button/slide-picker-button';
import {Element} from './element';
import type {Tab} from './tab';
import {actionClient} from '@craftcms/ui/utilities/api/actionClient';

vi.mock('@craftcms/ui/utilities/api/actionClient', () => ({
  actionClient: {post: vi.fn()},
}));

vi.stubGlobal('fetch', vi.fn().mockResolvedValue({ok: false}));

afterEach(() => {
  delete window.Craft;
  document.body.innerHTML = '';
});

it('names the width button by its width, describes it by the field it sizes, and names its slider Width', async () => {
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
  const tab = {
    designer: {settings: {customizableUi: true, readOnly: false}},
    config: {elements: [{uid: 'body-uid', width: 50}]},
  } as unknown as Tab;

  new Element(tab, container);

  const button = container.querySelector(
    'craft-slide-picker-button'
  ) as CraftSlidePickerButton;
  await button.updateComplete;
  await button.shadowRoot!.querySelector('craft-tooltip')!.updateComplete;
  const invoker =
    button.shadowRoot!.querySelector<HTMLElement>('craft-button')!;
  const slider = button.shadowRoot!.querySelector<HTMLElement>(
    'craft-slide-picker-slider'
  )!;

  expect(computeAccessibleName(invoker)).toBe('50% width');
  expect(computeAccessibleDescription(invoker)).toBe('Body');
  expect(computeAccessibleName(slider)).toBe('Width');
});

it('leaves focus where it moved while applying settings', async () => {
  window.Craft = Object.assign(Object.create(null), {
    t: (_category: string, message: string) => message,
  });
  const fieldHtml =
    '<div class="fld-element fld-field" data-uid="phone-uid"><span class="fld-element-label">Phone</span></div>';
  const container = document.createElement('div');
  container.innerHTML = fieldHtml;
  const elsewhere = document.createElement('input');
  document.body.append(container, elsewhere);
  const tab = {
    designer: {
      settings: {customizableUi: true, readOnly: false},
      refreshSelectedFields: () => {},
      elementDrag: {removeItems: () => {}, addItems: () => {}},
    },
    config: {elements: [{uid: 'phone-uid'}]},
  } as unknown as Tab;
  const element = new Element(tab, container.firstElementChild!);
  await element.$actionBtn.updateComplete;
  element.$actionBtn
    .querySelector(':scope > craft-button[slot="invoker"]')!
    .focus();
  expect(element.$container.contains(document.activeElement)).toBe(true);

  let respond!: (response: unknown) => void;
  vi.mocked(actionClient.post).mockReturnValueOnce(
    new Promise((resolve) => (respond = resolve)) as never
  );
  const applying = element.applyConfig((config: any) => config, {});
  elsewhere.focus();
  respond({data: {config: {uid: 'phone-uid'}, selectorHtml: fieldHtml}});
  await applying;
  await element.$actionBtn.updateComplete;

  expect(document.activeElement).toBe(elsewhere);
});
