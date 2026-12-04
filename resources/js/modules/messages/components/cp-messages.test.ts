import {afterEach, expect, it, vi} from 'vitest';
import './cp-messages';

vi.mock('@craftcms/ui/utilities/translate', () => ({
  t: (message: string) => message,
}));

afterEach(() => {
  document.body.innerHTML = '';
  document.documentElement.removeAttribute('data-cp-messages');
  delete (window as {Craft?: unknown}).Craft;
});

it('builds the heading, the stack and its live region when connected', () => {
  document.body.innerHTML = '<cp-messages></cp-messages>';
  const element = document.querySelector('cp-messages')!;

  expect(element.id).toBe('messages');
  expect(element.classList.contains('cp-messages')).toBe(true);
  expect(element.querySelector('h2')?.textContent).toBe('Messages');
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

it('moves messages added before it was upgraded into their regions', () => {
  document.body.innerHTML = '<cp-messages></cp-messages>';
  const element = document.querySelector('cp-messages')!;
  element.remove();
  element.innerHTML =
    '<div class="notification" data-type="error"></div><div class="notification" data-type="success"></div>';
  element.querySelector('.messages-stack')?.remove();
  document.body.append(element);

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
