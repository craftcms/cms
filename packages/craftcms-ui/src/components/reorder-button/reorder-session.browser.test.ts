import {afterEach, beforeEach, expect, it} from 'vite-plus/test';
import {userEvent} from 'vite-plus/test/browser';
import './reorder-button.js';
import type CraftReorderButton from './reorder-button.js';
import {ReorderSession} from '../../utilities/reorder-session.js';

let button: CraftReorderButton;
let previews: Array<number | null>;
let commits: number[];
let messages: string[];
let ended: number;

beforeEach(async () => {
  document.body.innerHTML = '<craft-reorder-button></craft-reorder-button>';
  button = document.querySelector('craft-reorder-button')!;
  await button.updateComplete;
  previews = [];
  commits = [];
  messages = [];
  ended = 0;
});

afterEach(() => {
  document.body.innerHTML = '';
});

function start(from: number, count: number, span = 1): ReorderSession {
  button.shadowRoot!.querySelector<HTMLElement>('craft-button')!.focus();
  const session = new ReorderSession({
    button,
    from,
    count,
    span,
    label: 'Bravo',
    onPreview: (gap) => previews.push(gap),
    onCommit: (gap) => commits.push(gap),
    onEnd: () => ended++,
    announce: (message) => messages.push(message),
  });
  session.start();

  return session;
}

it('steps over the item’s own gaps and drops it with Enter', async () => {
  start(1, 4);

  await userEvent.keyboard('{ArrowDown}');
  // Gap 2 would leave the item where it is, so the first step goes to 3.
  expect(previews.at(-1)).toBe(3);
  await userEvent.keyboard('{ArrowDown}{ArrowDown}');
  expect(previews.at(-1)).toBe(4);
  await userEvent.keyboard('{ArrowUp}{ArrowUp}{ArrowUp}');
  // Back past its own slot to the gap before the first item.
  expect(previews.slice(-3)).toEqual([3, null, 0]);
  await userEvent.keyboard('{Enter}');

  expect(commits).toEqual([0]);
  expect(messages.at(-1)).toBe('Moved Bravo to position 1');
  expect(button.moving).toBe(false);
  expect(ended).toBe(1);
});

it('counts positions by the places the item can be, with Home and End', async () => {
  start(0, 5, 2);

  await userEvent.keyboard('{End}');
  expect(previews.at(-1)).toBe(5);
  expect(messages.at(-1)).toBe('Position 4 of 4');
  await userEvent.keyboard('{Home}');
  expect(previews.at(-1)).toBe(null);
  expect(messages.at(-1)).toBe('Position 1 of 4');
});

it('puts the item back on Escape, and opens no menu', async () => {
  start(1, 3);

  await userEvent.keyboard('{ArrowDown}{Escape}');

  expect(commits).toEqual([]);
  expect(previews.at(-1)).toBe(null);
  expect(messages.at(-1)).toBe('Canceled moving Bravo');
  expect(button.moving).toBe(false);
});

it('puts the item back when focus leaves the button', async () => {
  const outside = document.createElement('button');
  document.body.append(outside);
  start(1, 3);

  await userEvent.keyboard('{ArrowDown}');
  outside.focus();

  expect(commits).toEqual([]);
  expect(ended).toBe(1);
});

it('swallows the release of a key pressed before it started', async () => {
  start(1, 3);

  // The Enter that chose Move from the menu is released after the session
  // starts; it mustn't drop the item where it is.
  button.dispatchEvent(new KeyboardEvent('keyup', {key: 'Enter'}));

  expect(ended).toBe(0);
  expect(button.moving).toBe(true);
});

it('changes a tree item’s level with left and right, skipping gaps it can’t take', async () => {
  button.shadowRoot!.querySelector<HTMLElement>('craft-button')!.focus();
  const levelPreviews: Array<[number | null, number | undefined]> = [];
  const committed: Array<[number, number | undefined]> = [];
  new ReorderSession({
    button,
    from: 1,
    count: 4,
    label: 'Bravo',
    levels: {from: 1, at: (gap) => (gap === 3 ? [] : gap === 1 ? [1, 2] : [1])},
    onPreview: (gap, level) => levelPreviews.push([gap, level]),
    onCommit: (gap, level) => committed.push([gap, level]),
    announce: (message) => messages.push(message),
  }).start();

  await userEvent.keyboard('{ArrowRight}');
  // In its own place, a deeper level is still a move.
  expect(levelPreviews.at(-1)).toEqual([1, 2]);
  expect(messages.at(-1)).toBe('Position 2 of 4, level 2');
  await userEvent.keyboard('{ArrowDown}');
  // Gap 3 offers no level, and gap 4 only level 1.
  expect(levelPreviews.at(-1)).toEqual([4, 1]);
  await userEvent.keyboard('{ArrowRight}{ArrowUp}');
  // Back in its own place, it starts from its own level again.
  expect(levelPreviews.at(-1)).toEqual([null, 1]);
  await userEvent.keyboard('{ArrowRight}{Enter}');

  expect(committed).toEqual([[1, 2]]);
  expect(messages.at(-1)).toBe('Moved Bravo to position 2, level 2');
});

it('leaves a popover it’s in open when Escape cancels the move', async () => {
  await import('../popover/popover.js');
  await import('../button/button.js');
  document.body.innerHTML = `
    <craft-popover>
      <craft-button slot="invoker" type="button">Open</craft-button>
      <div slot="content"><craft-reorder-button></craft-reorder-button></div>
    </craft-popover>
  `;
  const popover = document.querySelector<any>('craft-popover')!;
  await popover.updateComplete;
  popover.open = true;
  await popover.updateComplete;
  button = document.querySelector('craft-reorder-button')!;
  await button.updateComplete;
  start(1, 3);

  await userEvent.keyboard('{ArrowDown}{Escape}');
  await popover.updateComplete;

  expect(commits).toEqual([]);
  expect(button.moving).toBe(false);
  expect(popover.open).toBe(true);

  // A later Escape still closes it.
  await userEvent.keyboard('{Escape}');
  await expect.poll(() => popover.open).toBe(false);
});
