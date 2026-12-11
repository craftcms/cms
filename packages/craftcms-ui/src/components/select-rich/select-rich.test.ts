import {beforeEach, describe, expect, it} from 'vite-plus/test';

import {html} from 'lit';
import CraftSelectRich from './select-rich.js';
import type CraftOption from '../option/option.js';
import {mutate} from '../../../test/mutations';

class TestSelectRich extends CraftSelectRich {
  protected override _selectedTemplate(option: CraftOption | undefined) {
    return html`<b>${option?.value ?? 'none'}</b>`;
  }
}
customElements.define('test-select-rich', TestSelectRich);

async function createSelectRich(
  attrs: Record<string, string> = {}
): Promise<CraftSelectRich> {
  const element = document.createElement(
    'craft-select-rich'
  ) as CraftSelectRich;
  for (const [name, value] of Object.entries(attrs)) {
    element.setAttribute(name, value);
  }
  element.innerHTML = '<label slot="label">Favorite Fruit</label>';
  document.body.append(element);
  await element.updateComplete;
  return element;
}

beforeEach(() => {
  document.body.innerHTML = '';
});

describe('craft-select-rich', () => {
  it('leaves keyboard shortcuts out of type-ahead', async () => {
    const element = await createSelectRich();
    await mutate(element, () => {
      element.insertAdjacentHTML(
        'beforeend',
        '<craft-option value="apple">Apple</craft-option>' +
          '<craft-option value="strawberry">Strawberry</craft-option>'
      );
    });
    const invoker = element.querySelector('craft-select-invoker')!;
    const press = (init: KeyboardEventInit) =>
      invoker.dispatchEvent(
        new KeyboardEvent('keydown', {bubbles: true, ...init})
      );

    // ⌘S while the select has focus must not jump to an "S" option.
    press({key: 's', metaKey: true});
    press({key: 's', ctrlKey: true});
    expect(element.value).toBe('apple');

    press({key: 's'});
    expect(element.value).toBe('strawberry');
  });

  it('lets a subclass choose what the field shows for the selection', async () => {
    const element = document.createElement(
      'test-select-rich'
    ) as TestSelectRich;
    element.innerHTML =
      '<craft-option value="apple">Apple</craft-option>' +
      '<craft-option value="pear" selected>Pear</craft-option>';
    document.body.append(element);
    await element.updateComplete;
    await element.querySelector('craft-select-invoker')!.updateComplete;

    expect(element.querySelector('craft-select-invoker')?.textContent).toBe(
      'pear'
    );
  });
});
