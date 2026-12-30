import '../../../../css/cp.css';
import '../../../../css/messages.css';
import '@craftcms/ui/components/dialog/dialog';
import {afterEach, beforeEach, expect, it, vi} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser/context';
import './cp-messages';
import {Notification} from '../notification';

vi.mock('@/common/craft/icon-svg', () => ({iconSvg: async () => null}));
vi.mock('@/modules/element-thumb-loader/globals', () => ({
  loadElementThumbs: () => {},
}));

let opener: HTMLButtonElement;

beforeEach(async () => {
  vi.stubGlobal('Craft', {notificationDuration: 1000});
  document.body.innerHTML =
    '<main id="content-main" tabindex="-1"><h1>Local Filesystem</h1><button>Upload files</button></main><cp-messages></cp-messages>';
  opener = document.querySelector('main button')!;
  await new Notification('notice', 'Saved', {
    animate: false,
    persist: true,
  }).show();
  opener.focus();
});

afterEach(() => {
  vi.unstubAllGlobals();
  document.body.innerHTML = '';
});

it('moves focus to the messages with Alt+Shift+M, and Escape goes back', async () => {
  await userEvent.keyboard('{Alt>}{Shift>}{KeyM}{/Shift}{/Alt}');

  const messages = document.querySelector('cp-messages')!;
  expect(document.activeElement).toBe(messages);
  expect(messages.getAttribute('aria-keyshortcuts')).toBe('Alt+Shift+M');

  await userEvent.keyboard('{Escape}');
  expect(document.activeElement).toBe(opener);
});

it('moves focus to the messages from a text field, where announcements also point to the shortcut', async () => {
  const field = document.createElement('input');
  document.querySelector('main')!.append(field);
  field.focus();

  await userEvent.keyboard('{Alt>}{Shift>}{KeyM}{/Shift}{/Alt}');

  expect(document.activeElement).toBe(document.querySelector('cp-messages'));
});

it('takes the press as macOS reports it, where Option+Shift+M types another letter', () => {
  opener.dispatchEvent(
    new KeyboardEvent('keydown', {
      key: 'Â',
      code: 'KeyM',
      altKey: true,
      shiftKey: true,
      bubbles: true,
      cancelable: true,
    })
  );

  expect(document.activeElement).toBe(document.querySelector('cp-messages'));
});

it('announces a notification inside an open dialog, which hides the page behind it', async () => {
  const dialog = document.createElement('craft-dialog');
  dialog.setAttribute('label', 'Compare');
  dialog.innerHTML = '<p>Comparison</p>';
  document.body.append(dialog);
  dialog.setAttribute('open', '');

  await new Notification('notice', 'Upload complete.', {animate: false}).show();

  await vi.waitFor(() =>
    expect(
      [...dialog.querySelectorAll('[role="status"] > *')].map(
        (line) => line.textContent
      )
    ).toEqual(['Upload complete.'])
  );
  expect(
    document.querySelector('cp-messages [data-messages-announcements]')!
      .textContent
  ).not.toContain('Upload complete.');
});
