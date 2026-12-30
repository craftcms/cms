import {Base} from '@craftcms/garnish';
import $ from 'jquery';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {ElementActionTrigger} from './element-action-trigger';

afterEach(() => {
  vi.unstubAllGlobals();
  document.body.replaceChildren();
});

// Nested element indexes allow Duplicate only while the total is under the
// field's max, and the total loads in its own request after the elements.
it('revalidates once the element count loads after the selection', () => {
  vi.stubGlobal('$', $);

  const trigger = document.createElement('div');
  trigger.id = 'index-duplicate-actiontrigger';
  trigger.innerHTML = '<button type="button" class="btn">Duplicate</button>';
  document.body.append(trigger);

  const selected = document.createElement('div');
  selected.dataset.id = '1';

  class ElementIndex extends Base {
    triggers: ElementActionTrigger[] = [];
    total: number | null = null;
    namespaceId = (id: string) => `index-${id}`;
    getSelectedElements = () => $(selected);
  }
  const elementIndex = new ElementIndex();
  vi.stubGlobal('Craft', {currentElementIndex: elementIndex});

  new ElementActionTrigger({
    type: 'duplicate',
    validateSelection: () =>
      elementIndex.total !== null && elementIndex.total < 2,
  });

  const button = trigger.querySelector('button')!;
  expect(button.classList.contains('disabled')).toBe(true);

  elementIndex.total = 1;
  elementIndex.trigger('countResults', {total: 1});

  expect(button.classList.contains('disabled')).toBe(false);
});
