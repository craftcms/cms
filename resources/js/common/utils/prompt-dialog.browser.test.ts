import '@craftcms/ui/components/button/button';
import '@craftcms/ui/components/dialog/dialog';
import '@craftcms/ui/components/input/input';
import {afterEach, expect, it, vi} from 'vite-plus/test';
import {page} from 'vite-plus/test/browser/context';
import {promptInDialog} from './prompt-dialog';

const craft = window.Craft;
const browser = vi.hoisted(() => ({mobile: false}));
vi.mock('@craftcms/garnish', async (importOriginal) => ({
  ...(await importOriginal<typeof import('@craftcms/garnish')>()),
  isMobileBrowser: () => browser.mobile,
}));

afterEach(() => {
  window.Craft = craft;
  browser.mobile = false;
  document.body.innerHTML = '';
});

function preferAutofocus(preferred: boolean) {
  window.Craft = {...craft, autofocusPreferred: preferred} as typeof craft;
}

/** The focused element, looking inside shadow roots. */
function deepActiveElement(): Element | null {
  let active = document.activeElement;
  while (active?.shadowRoot?.activeElement) {
    active = active.shadowRoot.activeElement;
  }
  return active;
}

function ask(): void {
  void promptInDialog({
    label: 'New tab',
    inputLabel: 'Name',
    submitLabel: 'Add',
  });
}

it('focuses the field, even when autofocus is turned off', async () => {
  preferAutofocus(false);
  ask();

  await expect.element(page.getByRole('textbox', {name: 'Name'})).toHaveFocus();
});

it('focuses the title on phones and tablets', async () => {
  preferAutofocus(true);
  browser.mobile = true;
  ask();

  await expect
    .element(page.getByRole('dialog', {name: 'New tab'}))
    .toBeVisible();
  await expect
    .poll(() => {
      const active = deepActiveElement();
      return `${active?.localName} ${active?.textContent?.trim()}`;
    })
    .toBe('h2 New tab');
});
