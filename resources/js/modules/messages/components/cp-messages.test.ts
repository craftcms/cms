import {afterEach, expect, it, vi} from 'vite-plus/test';
import './cp-messages';
import type {CpMessages} from './cp-messages';

vi.mock('@craftcms/ui/utilities/translate', () => ({
  t: (message: string) => message,
}));

afterEach(() => {
  document.body.innerHTML = '';
  document.documentElement.removeAttribute('data-cp-messages');
  delete (window as {Craft?: unknown}).Craft;
});

it('builds the heading, the stack and its live region when connected', async () => {
  document.body.innerHTML = '<cp-messages></cp-messages>';
  const element = document.querySelector('cp-messages')!;
  await element.updateComplete;

  expect(element.id).toBe('messages');
  expect(element.classList.contains('cp-messages')).toBe(true);
  expect(element.querySelector('h2')?.textContent?.trim()).toBe('Messages');
  expect(
    [...element.querySelectorAll('.messages-stack > .message-region')].map(
      (region) => [
        region.getAttribute('data-type'),
        region.getAttribute('role'),
      ]
    )
  ).toEqual([
    ['error', null],
    ['notice', null],
  ]);
  expect(
    element.querySelector('[data-messages-announcements]')?.getAttribute('role')
  ).toBe('status');
});

it('moves messages added before it was upgraded into their regions', async () => {
  // a document without a window doesn't upgrade custom elements
  const inert = document.implementation.createHTMLDocument('');
  inert.body.innerHTML =
    '<cp-messages><div class="notification" data-type="error"></div><div class="notification" data-type="success"></div></cp-messages>';
  const element = document.adoptNode(
    inert.querySelector('cp-messages')!
  ) as CpMessages;
  document.body.append(element);
  await element.updateComplete;

  expect(
    element.querySelector('[data-type="error"] > .notification')
  ).not.toBeNull();
  expect(
    element.querySelector('[data-type="notice"] > .notification')
  ).not.toBeNull();
  expect(document.documentElement.hasAttribute('data-cp-messages')).toBe(true);
});

it('takes its position from the user’s preference unless one is given', () => {
  (window as {Craft?: unknown}).Craft = {notificationPosition: 'start-end'};
  document.body.innerHTML =
    '<cp-messages></cp-messages><cp-messages id="other" position="end-end"></cp-messages>';
  const [preferred, given] = document.querySelectorAll('cp-messages');

  expect(preferred!.position).toBe('start-end');
  expect(given!.position).toBe('end-end');
});
