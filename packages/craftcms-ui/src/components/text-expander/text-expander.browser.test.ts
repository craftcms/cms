import {afterEach, expect, it, vi} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser';
import {InputRange} from 'dom-input-range';
import '../textarea/textarea.js';
import './text-expander.js';
import '../../styles/cp.css';

afterEach(() => {
  document.body.innerHTML = '';
});

it('keeps caret measurements from obscuring a slotted textarea while expanding and typing', async () => {
  document.body.innerHTML = `
    <craft-textarea label="Template">
      <textarea id="template" slot="input"></textarea>
    </craft-textarea>
    <craft-text-expander for="template"></craft-text-expander>`;
  const control = document.querySelector('craft-textarea')!;
  const textarea = document.querySelector('textarea')!;
  const expander = document.querySelector('craft-text-expander')!;
  expander.triggers = [
    {
      trigger: '{',
      boundary: 'anywhere',
      options: [{label: 'Email', value: '{email}'}],
    },
  ];
  await control.updateComplete;
  await expander.updateComplete;
  await userEvent.fill(textarea, '{');
  await vi.waitFor(() =>
    expect(
      expander.querySelector('craft-option')?.getAttribute('aria-selected')
    ).toBe('true')
  );

  const measurement = new InputRange(textarea).getStyleClone().element
    .parentElement!;
  expect(getComputedStyle(measurement).visibility).toBe('hidden');
  expect(measurement.getBoundingClientRect().width).toBeGreaterThan(0);

  await userEvent.keyboard('{Enter}');
  await userEvent.keyboard('x');
  expect(textarea.value).toBe('{email}x');
  expect(document.activeElement).toBe(textarea);
});

it('keeps its popup’s events inside the expander, and reports its own selection', async () => {
  document.body.innerHTML = `
    <input id="field" type="text" aria-label="Template">
    <craft-text-expander for="field"></craft-text-expander>`;
  const input = document.querySelector('input')!;
  const expander = document.querySelector('craft-text-expander')!;
  expander.triggers = [
    {
      trigger: '{',
      boundary: 'anywhere',
      options: [{label: 'Email', value: '{email}'}],
    },
  ];
  await expander.updateComplete;

  const reached: string[] = [];
  const events = [
    'craft-show',
    'craft-hide',
    'craft-after-show',
    'craft-after-hide',
    'craft-select',
  ];
  const record = (event: Event) =>
    reached.push(`${event.type} from ${(event.target as Element).localName}`);
  events.forEach((type) => document.addEventListener(type, record));

  try {
    await userEvent.fill(input, '{');
    await vi.waitFor(() =>
      expect(expander.querySelector('craft-option')).not.toBeNull()
    );
    await userEvent.keyboard('{Enter}');
    await vi.waitFor(() => expect(input.value).toBe('{email}'));
    await expander.updateComplete;
    await expander.shadowRoot!.querySelector('craft-popover')!.updateComplete;

    expect(reached).toEqual(['craft-select from craft-text-expander']);
  } finally {
    events.forEach((type) => document.removeEventListener(type, record));
  }
});

it('highlights the suggestion that Enter will insert, and moves the highlight with the arrow keys', async () => {
  document.body.innerHTML = `
    <input id="field" type="text" aria-label="Template">
    <craft-text-expander for="field"></craft-text-expander>`;
  const input = document.querySelector('input')!;
  const expander = document.querySelector('craft-text-expander')!;
  expander.triggers = [
    {
      trigger: '{',
      boundary: 'anywhere',
      options: [
        {label: 'Email', value: '{email}'},
        {label: 'Name', value: '{name}'},
      ],
    },
  ];
  await expander.updateComplete;
  await userEvent.fill(input, '{');
  await vi.waitFor(() =>
    expect(expander.querySelectorAll('craft-option')).toHaveLength(2)
  );
  const options = expander.querySelectorAll('craft-option');
  const email = options[0]!;
  const name = options[1]!;
  const fill = (option: Element) => getComputedStyle(option).backgroundColor;

  await vi.waitFor(() => expect(fill(email)).not.toBe(fill(name)));
  const highlighted = fill(email);

  await userEvent.keyboard('{ArrowDown}');
  await vi.waitFor(() => expect(fill(name)).toBe(highlighted));
  expect(fill(email)).not.toBe(highlighted);
});

it.each([
  [
    'above the caret, short of room below and with more above',
    'bottom',
    'above',
  ],
  ['below the caret, with room there', 'top', 'below'],
])('opens its popup %s', async (_, edge, side) => {
  document.body.innerHTML = `
      <input id="field" type="text" aria-label="Template"
        style="position: fixed; inset-inline-start: 20px; ${edge}: 120px">
      <craft-text-expander for="field"></craft-text-expander>`;
  const input = document.querySelector('input')!;
  const expander = document.querySelector('craft-text-expander')!;
  expander.triggers = [
    {
      trigger: '{',
      boundary: 'anywhere',
      options: [{label: 'Email', value: '{email}'}],
    },
  ];
  await expander.updateComplete;
  await userEvent.fill(input, '{');
  await vi.waitFor(() =>
    expect(expander.querySelector('craft-option')).not.toBeNull()
  );

  const popup = expander
    .shadowRoot!.querySelector('craft-popover')!
    .shadowRoot!.querySelector<HTMLElement>('[part~="popup"]')!;
  await vi.waitFor(() => {
    const pane = popup.getBoundingClientRect();
    const field = input.getBoundingClientRect();
    const middle = field.top + field.height / 2;
    if (side === 'above') {
      expect(pane.bottom).toBeLessThan(middle);
    } else {
      expect(pane.top).toBeGreaterThan(middle);
    }
  });
});
