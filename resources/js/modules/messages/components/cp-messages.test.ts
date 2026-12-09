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

it('builds the heading and both live regions when connected', async () => {
  document.body.innerHTML = '<cp-messages></cp-messages>';
  const element = document.querySelector('cp-messages')!;
  await element.updateComplete;

  expect(element.id).toBe('messages');
  expect(element.classList.contains('cp-messages')).toBe(true);
  expect(element.querySelector('h2')?.textContent?.trim()).toBe('Messages');
  expect(
    [...element.querySelectorAll('.messages-stack > .message-region')].map(
      (region) => region.getAttribute('role')
    )
  ).toEqual(['alert', 'status']);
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
    element.querySelector('[role="alert"] > .notification')
  ).not.toBeNull();
  expect(
    element.querySelector('[role="status"] > .notification')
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
